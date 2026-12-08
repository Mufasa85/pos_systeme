<?php

namespace Tests\Integration;

use App\Controllers\TauxChangeController;
use App\Core\Database;
use App\Services\TauxChangeService;
use PHPUnit\Framework\TestCase;

/**
 * Source du taux de change : le flux complet en base.
 *
 * Ce test verifie les GARDES (celles qui protegent l'enseigne), pas
 * seulement les calculs (ceux-la sont dans tests/Unit/TauxChangeServiceTest) :
 *
 *   - un `admin` NE PEUT PAS changer le taux de l'enseigne (403) ;
 *   - un `super_admin` PEUT le changer, et l'ecriture est GLOBALE
 *     (`shop_id IS NULL`) : le taux vaut pour toutes les boutiques ;
 *   - la lecture du taux effectif reflects la configuration ;
 *   - une source inconnue ou un taux hors bornes sont refuses.
 *
 * Reference : docs/PLAN_TAUX_CHANGE_SUPER_ADMIN.md
 */
class TauxChangeConfigTest extends TestCase
{
    private static $pdo;
    private array $sessionBackup = [];
    private array $getBackup = [];
    private $settingIds = [];

    public static function setUpBeforeClass(): void
    {
        self::$pdo = Database::getInstance()->getConnection();
    }

    protected function setUp(): void
    {
        $this->sessionBackup = $_SESSION ?? [];
        $this->getBackup = $_GET;

        // On memorise les lignes `settings` existantes pour les restaurer.
        $stmt = self::$pdo->prepare(
            'SELECT id, value FROM settings
             WHERE setting_key IN (?, ?) AND shop_id IS NULL'
        );
        $stmt->execute([TauxChangeService::KEY_SOURCE, TauxChangeService::KEY_RATE]);
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $this->settingIds[$row['id']] = $row['value'];
        }
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->sessionBackup;
        $_GET = $this->getBackup;
        http_response_code(200);

        // Restauration exacte de l'etat initial des parametres.
        foreach ($this->settingIds as $id => $value) {
            self::$pdo->prepare('UPDATE settings SET value = ? WHERE id = ?')
                ->execute([$value, $id]);
        }
        $this->settingIds = [];
    }

    // ── Helpers ─────────────────────────────────────────────────────

    private function ecrireSetting(string $key, ?string $value): void
    {
        $stmt = self::$pdo->prepare(
            'SELECT id FROM settings WHERE setting_key = ? AND shop_id IS NULL'
        );
        $stmt->execute([$key]);
        $id = $stmt->fetchColumn();

        if ($id) {
            self::$pdo->prepare('UPDATE settings SET value = ? WHERE id = ?')
                ->execute([$value, $id]);
            return;
        }

        self::$pdo->prepare(
            'INSERT INTO settings (setting_key, shop_id, value) VALUES (?, NULL, ?)'
        )->execute([$key, $value]);
    }

    private function lireSetting(string $key): ?string
    {
        $stmt = self::$pdo->prepare(
            'SELECT value FROM settings WHERE setting_key = ? AND shop_id IS NULL'
        );
        $stmt->execute([$key]);
        $value = $stmt->fetchColumn();

        return $value === false ? null : (string) $value;
    }

    /**
     * Capture la sortie du controleur (il ecrit en JSON).
     */
    private function appeler(TauxChangeController $controller, string $methode, array $input): array
    {
        $GLOBALS['__BODY__'] = json_encode($input);

        ob_start();
        $controller->$methode();
        $sortie = (string) ob_get_clean();

        $decoded = json_decode($sortie, true);

        return [
            'http'   => http_response_code(),
            'body'   => is_array($decoded) ? $decoded : [],
            'raw'    => $sortie,
        ];
    }

    // ── Tests ───────────────────────────────────────────────────────

    public function testUnAdminNePeutPasChangerLeTaux(): void
    {
        $_SESSION = [
            'user_id'     => 1,
            'role'        => 'admin',
            'shop_id'     => 1,
        ];

        $controller = new TauxChangeController();
        $resultat = $this->appeler($controller, 'update', [
            'source' => 'super_admin',
            'rate'   => 2300,
        ]);

        $this->assertSame(403, $resultat['http'], 'un admin doit etre refuse');
        $this->assertFalse($resultat['body']['success'] ?? true);
    }

    public function testUnSuperAdminPeutChangerLeTaux(): void
    {
        $_SESSION = [
            'user_id'     => 1,
            'role'        => 'super_admin',
            'shop_id'     => 1,
        ];

        $controller = new TauxChangeController();
        $resultat = $this->appeler($controller, 'update', [
            'source' => 'super_admin',
            'rate'   => 2300,
        ]);

        $this->assertSame(200, $resultat['http']);
        $this->assertTrue($resultat['body']['success'] ?? false);
        $this->assertSame('super_admin', $this->lireSetting(TauxChangeService::KEY_SOURCE));
        $this->assertSame('2300', $this->lireSetting(TauxChangeService::KEY_RATE));
    }

    public function testLEcritureEstGlobale(): void
    {
        $_SESSION = [
            'user_id'     => 1,
            'role'        => 'super_admin',
            'shop_id'     => 1,
        ];

        $controller = new TauxChangeController();
        $this->appeler($controller, 'update', [
            'source' => 'super_admin',
            'rate'   => 2300,
        ]);

        // Aucune ligne PAR BOUTIQUE ne doit exister : elle masquerait la
        // valeur globale (cf. Settings::get($key, $shopId)).
        $stmt = self::$pdo->prepare(
            'SELECT COUNT(*) FROM settings
             WHERE setting_key IN (?, ?) AND shop_id IS NOT NULL'
        );
        $stmt->execute([TauxChangeService::KEY_SOURCE, TauxChangeService::KEY_RATE]);

        $this->assertSame(
            0,
            (int) $stmt->fetchColumn(),
            'le taux ne doit pas etre ecrit par boutique : il est global'
        );
    }

    public function testUneSourceInconnueEstRefusee(): void
    {
        $_SESSION = [
            'user_id'     => 1,
            'role'        => 'super_admin',
            'shop_id'     => 1,
        ];

        $controller = new TauxChangeController();
        $resultat = $this->appeler($controller, 'update', [
            'source' => 'n_importe_quoi',
            'rate'   => 2300,
        ]);

        $this->assertSame(400, $resultat['http']);
        $this->assertFalse($resultat['body']['success'] ?? true);
    }

    public function testUnTauxHorsBornesEstRefuse(): void
    {
        $_SESSION = [
            'user_id'     => 1,
            'role'        => 'super_admin',
            'shop_id'     => 1,
        ];

        $controller = new TauxChangeController();

        foreach ([0, -100, 50, 99999] as $taux) {
            $resultat = $this->appeler($controller, 'update', [
                'source' => 'super_admin',
                'rate'   => $taux,
            ]);

            $this->assertSame(422, $resultat['http'], "taux {$taux} : refus attendu");
            $this->assertFalse($resultat['body']['success'] ?? true);
        }
    }

    public function testSourceSuperAdminSansTauxEstRefusee(): void
    {
        $_SESSION = [
            'user_id'     => 1,
            'role'        => 'super_admin',
            'shop_id'     => 1,
        ];

        $controller = new TauxChangeController();
        $resultat = $this->appeler($controller, 'update', [
            'source' => 'super_admin',
        ]);

        $this->assertSame(422, $resultat['http']);
        $this->assertFalse($resultat['body']['success'] ?? true);
    }

    public function testLeTauxEffectifSuitLaConfiguration(): void
    {
        $_SESSION = [
            'user_id'     => 1,
            'role'        => 'admin',
            'shop_id'     => 1,
        ];

        $this->ecrireSetting(TauxChangeService::KEY_SOURCE, 'super_admin');
        $this->ecrireSetting(TauxChangeService::KEY_RATE, '2300');

        $service = new TauxChangeService();
        $config = $service->loadConfig();
        $resolu = $service->resolve($config, 2251.25);

        $this->assertSame('super_admin', $resolu['source']);
        $this->assertSame(2300.0, $resolu['rate']);
        $this->assertFalse($resolu['show_on_invoice'], 'le taux house ne figure pas sur la facture');
    }

    public function testLeTauxOfficielEstLuParUnSimpleAdmin(): void
    {
        $_SESSION = [
            'user_id'     => 1,
            'role'        => 'admin',
            'shop_id'     => 1,
        ];

        $this->ecrireSetting(TauxChangeService::KEY_SOURCE, 'dgi');
        $this->ecrireSetting(TauxChangeService::KEY_RATE, '2300');

        $service = new TauxChangeService();
        $config = $service->loadConfig();
        $resolu = $service->resolve($config, 2251.25);

        $this->assertSame('dgi', $resolu['source']);
        $this->assertSame(2251.25, $resolu['rate']);
        $this->assertTrue($resolu['show_on_invoice']);
    }
}
