<?php

namespace Tests\Integration;

use App\Core\Database;
use App\Models\Fidelite;
use App\Services\ClientFideliteImportService;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PHPUnit\Framework\TestCase;

/**
 * IMPORT DE CLIENTS + POINTS DE FIDELITE (Excel)
 *
 * Ce test verifie les regles metier de l'import :
 *
 *   - le telephone est la cle d'identite (obligatoire) ;
 *   - le code de carte est genere par le systeme ;
 *   - si le client existe deja, son solde est REMPLACE (decision validée) ;
 *   - le solde passe par le LEDGER (jamais d'UPDATE direct) ;
 *   - les cas invalides sont REJETES avec un motif lisible.
 *
 * Reference : docs/PLAN_IMPORT_CLIENTS_FIDELITE.md
 */
class ClientFideliteImportTest extends TestCase
{
    private static $pdo;
    private array $sessionBackup = [];
    private array $clientsCrees = [];

    public static function setUpBeforeClass(): void
    {
        self::$pdo = Database::getInstance()->getConnection();
    }

    protected function setUp(): void
    {
        $this->sessionBackup = $_SESSION ?? [];
        $this->clientsCrees = [];
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->sessionBackup;

        foreach ($this->clientsCrees as $clientId) {
            self::$pdo->prepare('DELETE FROM fidelite_mouvements WHERE client_id = ?')
                ->execute([$clientId]);
            self::$pdo->prepare('DELETE FROM fidelite_comptes WHERE client_id = ?')
                ->execute([$clientId]);
            self::$pdo->prepare('DELETE FROM clients WHERE id = ?')
                ->execute([$clientId]);
        }
    }

    // ── Helpers ──────────────────────────────────────────────────────

    /**
     * Ecrit un fichier Excel de test et renvoie son chemin.
     *
     * @param array $lignes Lignes (tableaux associatifs ou listes)
     * @param array $entetes En-tetes (defaut : le jeu standard)
     */
    private function ecrireFichier(array $lignes, array $entetes = null): string
    {
        $entetes = $entetes ?? ['telephone', 'nom', 'points'];

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Clients');
        $sheet->fromArray($entetes, null, 'A1');

        if ($lignes) {
            $sheet->fromArray($lignes, null, 'A2');
        }

        $chemin = sys_get_temp_dir() . '/test_import_' . bin2hex(random_bytes(6)) . '.xlsx';
        IOFactory::createWriter($spreadsheet, 'Xlsx')->save($chemin);

        return $chemin;
    }

    /**
     * Cree un client de test et le memorise pour le nettoyage.
     */
    private function creerClient(string $numero, string $nom): int
    {
        $client = new \App\Models\Client();
        $id = (int) $client->create([
            'nom_client' => $nom,
            'numero'     => $numero,
            'type_client_id' => 1,
            'shop_id'    => 1,
        ]);

        $this->clientsCrees[] = $id;

        return $id;
    }

    // ── Tests ────────────────────────────────────────────────────────

    public function testLeDryRunNEcritRien(): void
    {
        $chemin = $this->ecrireFichier([['0812000001', 'Client Test 1', '500']]);

        $clientsAvant = (int) self::$pdo->query('SELECT COUNT(*) FROM clients')->fetchColumn();
        $mouvementsAvant = (int) self::$pdo->query('SELECT COUNT(*) FROM fidelite_mouvements')->fetchColumn();

        $service = new ClientFideliteImportService();
        $resultat = $service->analyser($chemin);

        @unlink($chemin);

        $this->assertSame(1, $resultat['summary']['crees']);
        $this->assertSame(
            $clientsAvant,
            (int) self::$pdo->query('SELECT COUNT(*) FROM clients')->fetchColumn(),
            'le dry-run ne doit creer aucun client'
        );
        $this->assertSame(
            $mouvementsAvant,
            (int) self::$pdo->query('SELECT COUNT(*) FROM fidelite_mouvements')->fetchColumn(),
            'le dry-run ne doit ecrire aucun mouvement'
        );
    }

    public function testLImportCreeLeClientLeCompteEtLeMouvement(): void
    {
        $chemin = $this->ecrireFichier([['0812000002', 'Client Test 2', '500']]);

        $service = new ClientFideliteImportService();
        $resultat = $service->importer($chemin, 0, 1, 'Magasin Test');

        @unlink($chemin);

        $this->assertSame(1, $resultat['summary']['crees']);

        $client = (new \App\Models\Client())->findByNumero('0812000002');
        $this->assertNotNull($client, 'le client doit etre cree');
        $this->clientsCrees[] = (int) $client['id'];

        $fidelite = new Fidelite();
        $this->assertSame(
            500,
            (int) $fidelite->getSolde((int) $client['id']),
            'le solde doit etre le montant du fichier'
        );

        // Le code de carte est genere par le systeme.
        $this->assertNotEmpty(
            $client['code_fidelite'] ?? '',
            'le code de carte doit etre genere automatiquement'
        );

        // Le solde passe par le ledger.
        $stmt = self::$pdo->prepare(
            'SELECT type, points, solde_apres FROM fidelite_mouvements WHERE client_id = ?'
        );
        $stmt->execute([$client['id']]);
        $mouvements = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        $this->assertCount(1, $mouvements, 'un mouvement doit avoir ete ecrit');
        $this->assertSame('ajustement', $mouvements[0]['type']);
        $this->assertSame(500, (int) $mouvements[0]['points']);
        $this->assertSame(500, (int) $mouvements[0]['solde_apres']);
    }

    public function testLeSoldeExistantEstRemplaceParCeluiDuFichier(): void
    {
        $clientId = $this->creerClient('0812000003', 'Client Existant');

        // On lui donne un solde de 100.
        $fidelite = new Fidelite();
        $compte = $fidelite->getOrCreateCompte($clientId);
        $fidelite->updateSolde((int) $compte['id'], 100, 'gagne');
        $fidelite->ajouterMouvement([
            'compte_id' => (int) $compte['id'],
            'client_id' => $clientId,
            'type'      => 'ajustement',
            'points'    => 100,
            'solde_apres' => 100,
        ]);

        $this->assertSame(100, (int) $fidelite->getSolde($clientId));

        // Le fichier dit 1200 : le solde doit etre REMPLACE.
        $chemin = $this->ecrireFichier([['0812000003', 'Client Existant', '1200']]);

        $service = new ClientFideliteImportService();
        $resultat = $service->importer($chemin, 0, 1, 'Magasin Test');

        @unlink($chemin);

        $this->assertSame(1, $resultat['summary']['mis_a_jour']);
        $this->assertSame(0, $resultat['summary']['crees'], 'le client ne doit pas etre duplique');
        $this->assertSame(
            1200,
            (int) $fidelite->getSolde($clientId),
            'le solde doit etre REMPLACE par celui du fichier'
        );
    }

    public function testLeRemplacementEstTraceDansLeLedger(): void
    {
        $clientId = $this->creerClient('0812000004', 'Client Trace');

        $fidelite = new Fidelite();
        $compte = $fidelite->getOrCreateCompte($clientId);
        $fidelite->updateSolde((int) $compte['id'], 100, 'gagne');
        $fidelite->ajouterMouvement([
            'compte_id' => (int) $compte['id'],
            'client_id' => $clientId,
            'type'      => 'ajustement',
            'points'    => 100,
            'solde_apres' => 100,
        ]);

        $chemin = $this->ecrireFichier([['0812000004', 'Client Trace', '1200']]);
        $service = new ClientFideliteImportService();
        $service->importer($chemin, 0, 1, 'Magasin Test');
        @unlink($chemin);

        $stmt = self::$pdo->prepare(
            'SELECT points, solde_apres FROM fidelite_mouvements
             WHERE client_id = ? ORDER BY id'
        );
        $stmt->execute([$clientId]);
        $mouvements = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        $this->assertCount(2, $mouvements, 'le remplacement doit laisser une trace');
        $this->assertSame(100, (int) $mouvements[0]['points']);
        $this->assertSame(1100, (int) $mouvements[1]['points'], 'le delta doit etre trace');
        $this->assertSame(1200, (int) $mouvements[1]['solde_apres']);
    }

    public function testLeTelephoneEstLaCleDIdentite(): void
    {
        $clientId = $this->creerClient('0812000005', 'Client Format');

        // Le fichier utilise un format different (+243 et espaces) : c'est
        // le MEME client.
        $chemin = $this->ecrireFichier([['+243 81 200 0005', 'Client Format', '300']]);

        $service = new ClientFideliteImportService();
        $resultat = $service->importer($chemin, 0, 1, 'Magasin Test');

        @unlink($chemin);

        $this->assertSame(1, $resultat['summary']['mis_a_jour']);
        $this->assertSame(0, $resultat['summary']['crees'], 'aucun doublon ne doit etre cree');

        $fidelite = new Fidelite();
        $this->assertSame(300, (int) $fidelite->getSolde($clientId));
    }

    public function testLesCasInvalidesSontRejetesAvecUnMotif(): void
    {
        $chemin = $this->ecrireFichier([
            ['0812000010', 'Solde Negatif', '-100'],
            ['0812000011', 'Solde Illisible', 'abc'],
            ['08123', 'Telephone Court', '100'],
            ['', 'Telephone Vide', '100'],
            ['0812000013', 'Doublon', '100'],
            ['0812000013', 'Doublon 2', '200'],
        ]);

        $service = new ClientFideliteImportService();
        $resultat = $service->analyser($chemin);

        @unlink($chemin);

        $this->assertSame(6, $resultat['summary']['total']);
        $this->assertSame(1, $resultat['summary']['crees'], 'seul le doublon-premier est valide');
        $this->assertSame(5, $resultat['summary']['rejetes']);

        $messages = [];
        foreach ($resultat['lignes'] as $ligne) {
            $messages[$ligne['nom']] = $ligne['message'];
        }

        $this->assertStringContainsString('négatif', $messages['Solde Negatif']);
        $this->assertStringContainsString('illisible', $messages['Solde Illisible']);
        $this->assertStringContainsString('invalide', $messages['Telephone Court']);
        $this->assertStringContainsString('obligatoire', $messages['Telephone Vide']);
        $this->assertStringContainsString('Doublon', $messages['Doublon 2']);
    }

    public function testLeNomVideEstRejete(): void
    {
        // La 2e colonne (nom) est vide : seule la colonne points est
        // renseignee.
        $chemin = $this->ecrireFichier([
            ['0812000020', '', '100'],
        ]);

        $service = new ClientFideliteImportService();
        $resultat = $service->analyser($chemin);

        @unlink($chemin);

        $this->assertSame(1, $resultat['summary']['rejetes']);
        $this->assertSame(0, $resultat['summary']['crees']);
        $this->assertStringContainsString('Nom', $resultat['lignes'][0]['message']);
    }

    public function testUneDateDExpirationEstPoseeEtUneDateAbsenteNeLeTuePas(): void
    {
        $chemin = $this->ecrireFichier(
            [
                ['0812000030', 'Avec Expiration', '100'],
                ['0812000031', 'Sans Expiration', '100'],
            ],
            ['telephone', 'nom', 'points', 'date_expiration']
        );

        // On ajoute la date sur la 1re ligne uniquement.
        $spreadsheet = IOFactory::load($chemin);
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setCellValue('D2', '2027-06-30');
        IOFactory::createWriter($spreadsheet, 'Xlsx')->save($chemin);

        $service = new ClientFideliteImportService();
        $service->importer($chemin, 0, 1, 'Magasin Test');

        $clientAvec = (new \App\Models\Client())->findByNumero('0812000030');
        $clientSans = (new \App\Models\Client())->findByNumero('0812000031');

        $this->clientsCrees[] = (int) $clientAvec['id'];
        $this->clientsCrees[] = (int) $clientSans['id'];

        $stmt = self::$pdo->prepare('SELECT expire_le FROM fidelite_comptes WHERE client_id = ?');

        $stmt->execute([$clientAvec['id']]);
        $this->assertSame('2027-06-30', $stmt->fetchColumn());

        $stmt->execute([$clientSans['id']]);
        $expireSans = $stmt->fetchColumn();
        $this->assertTrue(
            $expireSans === null || $expireSans === '',
            'une date absente ne doit pas poser d expiration (le solde ne doit pas expirer)'
        );

        @unlink($chemin);
    }

    public function testUnClientAvecZeroPointNaEcritPasDeMouvement(): void
    {
        $chemin = $this->ecrireFichier([['0812000040', 'Zero Point', '0']]);

        $service = new ClientFideliteImportService();
        $service->importer($chemin, 0, 1, 'Magasin Test');

        @unlink($chemin);

        $client = (new \App\Models\Client())->findByNumero('0812000040');
        $this->assertNotNull($client);
        $this->clientsCrees[] = (int) $client['id'];

        $stmt = self::$pdo->prepare(
            'SELECT COUNT(*) FROM fidelite_mouvements WHERE client_id = ?'
        );
        $stmt->execute([$client['id']]);

        $this->assertSame(
            0,
            (int) $stmt->fetchColumn(),
            'un solde de 0 ne doit produire aucun mouvement'
        );
    }

    public function testLImportEstIdempotent(): void
    {
        $chemin = $this->ecrireFichier([['0812000050', 'Idempotent', '400']]);

        $service = new ClientFideliteImportService();
        $service->importer($chemin, 0, 1, 'Magasin Test');
        $resultat = $service->importer($chemin, 0, 1, 'Magasin Test');

        @unlink($chemin);

        $this->assertSame(0, $resultat['summary']['crees'], 'le 2e import ne doit rien creer');
        $this->assertSame(1, $resultat['summary']['mis_a_jour']);

        $fidelite = new Fidelite();
        $client = (new \App\Models\Client())->findByNumero('0812000050');
        $this->clientsCrees[] = (int) $client['id'];

        $this->assertSame(400, (int) $fidelite->getSolde((int) $client['id']));

        // Le solde n'a pas ete gonfle par le 2e import.
        $stmt = self::$pdo->prepare(
            'SELECT COUNT(*) FROM fidelite_mouvements WHERE client_id = ?'
        );
        $stmt->execute([$client['id']]);
        $this->assertSame(
            1,
            (int) $stmt->fetchColumn(),
            'le 2e import ne doit pas creer de mouvement (delta nul)'
        );
    }

    public function testUnFichierSansFeuilleClientsEstRefuse(): void
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('AutreFeuille');
        $sheet->fromArray(['telephone', 'nom', 'points'], null, 'A1');
        $sheet->fromArray([['0812000060', 'Test', '100']], null, 'A2');

        $chemin = sys_get_temp_dir() . '/test_import_bad_' . bin2hex(random_bytes(6)) . '.xlsx';
        IOFactory::createWriter($spreadsheet, 'Xlsx')->save($chemin);

        $service = new ClientFideliteImportService();
        $resultat = $service->analyser($chemin);

        @unlink($chemin);

        $this->assertNotEmpty($resultat['erreurs'], 'une feuille mal nommee doit etre signalee');
        $this->assertSame(0, $resultat['summary']['total']);
    }

    public function testDesColonnesObligatoiresManquantesSontSignalees(): void
    {
        $chemin = $this->ecrireFichier(
            [['0812000070', 'Test']],
            ['telephone', 'nom']
        );

        $service = new ClientFideliteImportService();
        $resultat = $service->analyser($chemin);

        @unlink($chemin);

        $this->assertNotEmpty($resultat['erreurs']);
        $this->assertStringContainsString('points', $resultat['erreurs'][0]);
    }

    public function testLesAliasDEntetesSontToleres(): void
    {
        // En-tetes « non canoniques » mais comprehensibles.
        $chemin = $this->ecrireFichier(
            [['0812000080', 'Client Alias', '250']],
            ['Telephone', 'Nom', 'Solde']
        );

        $service = new ClientFideliteImportService();
        $resultat = $service->analyser($chemin);

        @unlink($chemin);

        $this->assertSame(1, $resultat['summary']['crees']);
        $this->assertSame(250, $resultat['lignes'][0]['solde_apres']);
    }
}
