<?php

namespace Tests\Integration;

use App\Controllers\ReportController;
use App\Core\Database;
use App\Services\ReportService;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\TestCase;

/**
 * Tests d'intégration de l'export Excel des rapports (X DGI, Z DGI, A).
 *
 * Règle critique testée ici : l'export A ne doit PAS clôturer une nouvelle
 * période (sinon les mêmes ventes seraient comptées deux fois).
 *
 * Le transport provider DGI est SIMULÉ : aucun appel réseau n'est effectué.
 */
class ReportExportIntegrationTest extends TestCase
{
    private static $pdo;
    private array $sessionBackup = [];
    private array $getBackup = [];
    private array $shopIds = [];
    private array $samplePayload;

    public static function setUpBeforeClass(): void
    {
        self::$pdo = Database::getInstance()->getConnection();
    }

    protected function setUp(): void
    {
        $this->sessionBackup = $_SESSION ?? [];
        $this->getBackup = $_GET;

        $fixture = dirname(__DIR__) . '/Fixtures/dgi_report_sample.json';
        $decoded = json_decode((string)file_get_contents($fixture), true);
        $this->assertIsArray($decoded);
        $this->samplePayload = $decoded;

        $this->shopIds['a'] = $this->creerBoutique('ISF_EXPORT_A');
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->sessionBackup;
        $_GET = $this->getBackup;
        http_response_code(200);

        foreach (array_reverse($this->shopIds) as $shopId) {
            self::$pdo->prepare('DELETE FROM a_reports WHERE shop_id = ?')->execute([$shopId]);
            self::$pdo->prepare('DELETE FROM shops WHERE id = ?')->execute([$shopId]);
        }
        $this->shopIds = [];
    }

    private function creerBoutique(string $isf): int
    {
        $code = 'EXP_' . strtoupper(bin2hex(random_bytes(4)));
        $stmt = self::$pdo->prepare(
            'INSERT INTO shops (nom, code, isf, actif) VALUES (?, ?, ?, 1)'
        );
        $stmt->execute(['Boutique Export Test', $code, $isf !== '' ? $isf : null]);
        return (int)self::$pdo->lastInsertId();
    }

    /**
     * Contrôleur avec un transport provider simulé.
     */
    private function controller(?string &$requestedUrl = null, int $httpStatus = 200): ReportController
    {
        $transport = function (string $url) use (&$requestedUrl, $httpStatus): array {
            $requestedUrl = $url;
            return [
                'status' => $httpStatus,
                'body' => json_encode($this->samplePayload),
            ];
        };
        return new ReportController($transport);
    }

    /**
     * Appelle une action du contrôleur et renvoie le corps + le statut.
     *
     * @return array{raw: string, status: int}
     */
    private function appeler(ReportController $controller, string $method): array
    {
        ob_start();
        try {
            $controller->$method();
        } finally {
            $raw = (string)ob_get_clean();
            $status = http_response_code();
            http_response_code(200);
        }

        return ['raw' => $raw, 'status' => $status];
    }

    /**
     * Session admin sur la boutique de test.
     */
    private function sessionAdmin(): void
    {
        $_SESSION = [
            'user_id' => 101,
            'role' => 'admin',
            'shop_id' => $this->shopIds['a'],
        ];
    }

    // ── ReportService : extraction sans écriture ────────────────────

    public function testGenerateAReportEnregistreToujoursUnRapport(): void
    {
        $this->sessionAdmin();

        (new ReportService())->generateAReport($this->shopIds['a']);

        $stmt = self::$pdo->prepare(
            'SELECT COUNT(*) FROM a_reports WHERE shop_id = ? AND status = "active"'
        );
        $stmt->execute([$this->shopIds['a']]);

        $this->assertSame(1, (int)$stmt->fetchColumn());
    }

    public function testBuildAReportPayloadNEnregistreRien(): void
    {
        $this->sessionAdmin();

        $service = new ReportService();
        $service->buildAReportPayload(
            $this->shopIds['a'],
            date('Y-m-d 00:00:00'),
            date('Y-m-d H:i:s')
        );
        $service->buildAReportPayload(
            $this->shopIds['a'],
            date('Y-m-d 00:00:00'),
            date('Y-m-d H:i:s')
        );

        $stmt = self::$pdo->prepare('SELECT COUNT(*) FROM a_reports WHERE shop_id = ?');
        $stmt->execute([$this->shopIds['a']]);

        $this->assertSame(0, (int)$stmt->fetchColumn());
    }

    public function testBuildLastAReportPayloadRenvoieNullSansAReport(): void
    {
        $this->sessionAdmin();

        $this->assertNull((new ReportService())->buildLastAReportPayload($this->shopIds['a']));
    }

    public function testBuildLastAReportPayloadRenvoieLaPeriodeDuDernierAReport(): void
    {
        $this->sessionAdmin();

        $service = new ReportService();
        $service->generateAReport($this->shopIds['a']);

        $stmt = self::$pdo->prepare(
            'SELECT period_start FROM a_reports WHERE shop_id = ? AND status = "active"'
        );
        $stmt->execute([$this->shopIds['a']]);
        $periodStart = (string)$stmt->fetchColumn();

        $payload = $service->buildLastAReportPayload($this->shopIds['a']);

        $this->assertNotNull($payload);
        $this->assertSame($periodStart, $payload['header']['period_start']);
    }

    // ── Actions d'export ────────────────────────────────────────────

    public function testLExportXRenvoieUnFichierExcelValide(): void
    {
        $this->sessionAdmin();
        $_GET = [
            'from' => '2026-10-01',
            'to' => '2026-11-07',
        ];

        $result = $this->appeler($this->controller(), 'exportDgiX');

        $this->assertSame(200, $result['status']);
        $this->assertSame('PK', substr($result['raw'], 0, 2), 'Le fichier doit être un XLSX valide.');

        // Le classeur doit s'ouvrir et contenir les feuilles attendues.
        $path = tempnam(sys_get_temp_dir(), 'export_rapport_') . '.xlsx';
        file_put_contents($path, $result['raw']);
        $spreadsheet = IOFactory::load($path);
        $this->assertSame('Rapport', $spreadsheet->getSheet(0)->getTitle());
        $this->assertSame('Par type de facture', $spreadsheet->getSheet(1)->getTitle());
        $spreadsheet->disconnectWorksheets();
        @unlink($path);
    }

    public function testLExportXUtiliseLeRapportDeTypeX(): void
    {
        $this->sessionAdmin();
        $_GET = ['from' => '2026-10-01', 'to' => '2026-11-07'];

        $requestedUrl = '';
        $this->appeler($this->controller($requestedUrl), 'exportDgiX');

        $this->assertStringContainsString('rapport=x', $requestedUrl);
    }

    public function testLExportZUtiliseLeRapportDeTypeZ(): void
    {
        $this->sessionAdmin();
        $_GET = [];

        $requestedUrl = '';
        $this->appeler($this->controller($requestedUrl), 'exportDgiZ');

        $this->assertStringContainsString('rapport=z', $requestedUrl);
    }

    public function testUnNonAdminNePeutPasExporter(): void
    {
        $_SESSION = [
            'user_id' => 102,
            'role' => 'vendeur',
            'shop_id' => $this->shopIds['a'],
        ];
        $_GET = ['from' => '2026-10-01', 'to' => '2026-11-07'];

        $result = $this->appeler($this->controller(), 'exportDgiX');

        $this->assertSame(403, $result['status']);
        $this->assertStringNotContainsString('PK', substr($result['raw'], 0, 2));
    }

    public function testUnSuperAdminDoitChoisirUneBoutiquePourLExportA(): void
    {
        $_SESSION = [
            'user_id' => 103,
            'role' => 'super_admin',
        ];
        $_GET = [];

        $result = $this->appeler($this->controller(), 'exportA');

        $this->assertSame(400, $result['status']);
        $this->assertStringContainsString('boutique', (string)$result['raw']);
    }

    public function testLExportARenvoieUneErreurSiAucunARapportExiste(): void
    {
        $this->sessionAdmin();
        $_GET = [];

        $result = $this->appeler($this->controller(), 'exportA');

        $this->assertSame(404, $result['status']);
        $this->assertStringContainsString('A-rapport', (string)$result['raw']);
    }

    public function testLExportANeCreePasDAReport(): void
    {
        $this->sessionAdmin();
        $_GET = [];

        // Un A-rapport existe déjà (généré à la main).
        (new ReportService())->generateAReport($this->shopIds['a']);

        $stmt = self::$pdo->prepare('SELECT COUNT(*) FROM a_reports WHERE shop_id = ?');
        $stmt->execute([$this->shopIds['a']]);
        $avant = (int)$stmt->fetchColumn();

        $result = $this->appeler($this->controller(), 'exportA');

        $this->assertSame(200, $result['status']);
        $this->assertSame('PK', substr($result['raw'], 0, 2));

        $stmt = self::$pdo->prepare('SELECT COUNT(*) FROM a_reports WHERE shop_id = ?');
        $stmt->execute([$this->shopIds['a']]);
        $apres = (int)$stmt->fetchColumn();

        $this->assertSame(
            $avant,
            $apres,
            'L\'export A ne doit créer aucun A-rapport (pas de double clôture).'
        );

        // L'A-rapport existant reste actif (l'export ne l'archive pas).
        $stmt = self::$pdo->prepare(
            'SELECT COUNT(*) FROM a_reports WHERE shop_id = ? AND status = "active"'
        );
        $stmt->execute([$this->shopIds['a']]);
        $this->assertSame(1, (int)$stmt->fetchColumn());
    }

    public function testLErreurDuProviderEstRenvoyeeEnJson(): void
    {
        $this->sessionAdmin();
        $_GET = ['from' => '2026-10-01', 'to' => '2026-11-07'];

        $requestedUrl = '';
        $result = $this->appeler($this->controller($requestedUrl, 500), 'exportDgiX');

        $this->assertSame(502, $result['status']);
        $this->assertStringNotContainsString('PK', substr($result['raw'], 0, 2));

        $payload = json_decode($result['raw'], true);
        $this->assertIsArray($payload, 'La réponse doit être du JSON, pas un XLSX.');
        $this->assertFalse($payload['success']);
    }
}
