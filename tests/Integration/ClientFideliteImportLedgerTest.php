<?php

namespace Tests\Integration;

use App\Models\Client;
use App\Models\Fidelite;
use App\Services\ClientFideliteImportService;
use App\Core\Database;
use PHPUnit\Framework\TestCase;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * L'import « magasin externe » — ce qui peut encore le casser.
 *
 * ⚠️ Le service est deja bien concu : il ne ecrit JAMAIS `solde_points`
 *    en UPDATE direct, il passe par un DELTA (`updateSolde`) et ecrit un
 *    mouvement `ajustement` dans le ledger. La reconciliation
 *    « somme des mouvements = solde du compte » tient.
 *
 *    Ces tests couvrent les points qui restent fragiles :
 *
 *    1. Le compteur `total_gagne` est pollue par l'import. Un ajustement
 *       n'est NI un gain NI une utilisation reelle, mais il passe par le
 *       compteur `gagne`/`utilise` -> l'ecran affiche
 *       « +1 690 points gagnes » alors que le client n'a gagne que 190.
 *
 *    2. Le retour de `updateSolde()` est IGNORE. Si l'UPDATE n'a pas ete
 *       applique (plancher, concurrence, check-and-set), le service ecrit
 *       QUAND MEME un mouvement : le ledger et le compte divergent, et
 *       rien ne le signale.
 */
final class ClientFideliteImportLedgerTest extends TestCase
{
    private static ?\PDO $pdo = null;

    /** @var int[] */
    private array $clientsCrees = [];

    public static function setUpBeforeClass(): void
    {
        self::$pdo = Database::getInstance()->getConnection();
    }

    protected function tearDown(): void
    {
        foreach ($this->clientsCrees as $clientId) {
            self::$pdo->prepare('DELETE FROM fidelite_mouvements WHERE client_id = ?')
                ->execute([$clientId]);
            self::$pdo->prepare('DELETE FROM fidelite_comptes WHERE client_id = ?')
                ->execute([$clientId]);
            self::$pdo->prepare('DELETE FROM clients WHERE id = ?')
                ->execute([$clientId]);
        }
        $this->clientsCrees = [];
    }

    // ── Helpers ──────────────────────────────────────────────────────

    private function ecrireFichier(array $lignes): string
    {
        $chemin = sys_get_temp_dir() . '/import_fidelite_' . uniqid() . '.xlsx';

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Clients');
        $sheet->fromArray(['telephone', 'nom', 'points'], null, 'A1');

        if ($lignes) {
            $sheet->fromArray($lignes, null, 'A2');
        }

        $writer = new Xlsx($spreadsheet);
        $writer->save($chemin);

        return $chemin;
    }

    private function creerClient(string $numero, string $nom): int
    {
        $client = new Client();
        $id = (int) $client->create([
            'nom_client'     => $nom,
            'numero'         => $numero,
            'type_client_id' => 1,
            'shop_id'        => 1,
        ]);

        $this->clientsCrees[] = $id;

        return $id;
    }

    /** Pose un solde initial en passant par le ledger (comme la caisse). */
    private function poserSolde(int $clientId, int $points, string $compteur = 'gagne'): void
    {
        $fidelite = new Fidelite();
        $compte = $fidelite->getOrCreateCompte($clientId);
        $fidelite->updateSolde((int) $compte['id'], $points, $compteur);
        $fidelite->ajouterMouvement([
            'compte_id'   => (int) $compte['id'],
            'client_id'   => $clientId,
            'type'        => 'gain',
            'points'      => $points,
            'solde_apres' => $points,
        ]);
    }

    private function mouvements(int $clientId): array
    {
        $stmt = self::$pdo->prepare(
            'SELECT id, type, points, solde_apres, motif
             FROM fidelite_mouvements WHERE client_id = ? ORDER BY id'
        );
        $stmt->execute([$clientId]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    private function compte(int $clientId): array
    {
        $stmt = self::$pdo->prepare(
            'SELECT solde_points, total_gagne, total_utilise
             FROM fidelite_comptes WHERE client_id = ?'
        );
        $stmt->execute([$clientId]);
        return $stmt->fetch(\PDO::FETCH_ASSOC) ?: [];
    }

    private function importer(string $numero, int $points): void
    {
        $chemin = $this->ecrireFichier([[$numero, 'Client Import', (string) $points]]);
        $service = new ClientFideliteImportService();
        $service->importer($chemin, 0, 1, 'Magasin Test');
        @unlink($chemin);
    }

    // ── Test 1 : le ledger reste reconcilie ─────────────────────────

    public function testLeLedgerResteReconcilieApresUnRemplacement(): void
    {
        $numero = '0899' . random_int(100000, 999999);
        $clientId = $this->creerClient($numero, 'Client Reconcilie');

        $this->poserSolde($clientId, 500);

        // Le fichier impose un solde DIFFERENT de l'actuel : l'import doit
        // REMPLACER, et le ledger doit rester reconcilie.
        $this->importer($numero, 200);

        $c = $this->compte($clientId);
        $somme = 0;
        foreach ($this->mouvements($clientId) as $m) {
            $somme += (int) $m['points'];
        }

        $this->assertSame(200, (int) $c['solde_points'], 'le solde doit valoir celui du fichier');
        $this->assertSame(
            $somme,
            (int) $c['solde_points'],
            'le solde du compte doit rester EGAL a la somme des mouvements'
        );
    }

    // ── Test 2 : le remplacement NEGATIF est trace correctement ──────

    public function testUnRemplacementNegatifEstTraceAvecSonDelta(): void
    {
        $numero = '0898' . random_int(100000, 999999);
        $clientId = $this->creerClient($numero, 'Client Negatif');

        $this->poserSolde($clientId, 500);

        $this->importer($numero, 200);

        $mouvements = $this->mouvements($clientId);
        $dernier = end($mouvements);

        $this->assertSame('ajustement', $dernier['type']);
        $this->assertSame(
            -300,
            (int) $dernier['points'],
            'le delta doit etre NEGATIF et de la valeur du remplacement'
        );
        $this->assertSame(200, (int) $dernier['solde_apres']);
    }

    // ── Test 3 : le compteur « points gagnes » ne doit pas compter
    //            l'import comme un gain ───────────────────────────────

    public function testLImportNeComptePasCommeUnGainReel(): void
    {
        $numero = '0897' . random_int(100000, 999999);
        $clientId = $this->creerClient($numero, 'Client Compteur');

        $this->poserSolde($clientId, 500);

        $this->importer($numero, 200);

        $c = $this->compte($clientId);

        // Le client a reellement gagne 500 points (un gain en caisse).
        // L'import n'est PAS un gain : il ne doit pas polluer le compteur.
        $this->assertSame(
            500,
            (int) $c['total_gagne'],
            'l import ne doit pas etre compte comme des points gagnes'
        );
    }

    // ── Test 5 : le cas de PRODUCTION — client NOUVEAU importe ─────
    //
    // Client absent du POS, importe avec 1 270 points.
    // Le solde passe de 0 a 1 270 : le DELTA est positif, donc l'import
    // passe par le compteur `gagne`.
    //
    // Le client n'a gagne AUCUN point en caisse : l'ecran ne doit donc
    // pas afficher « +1 270 points gagnes ».
    public function testUnClientNouveauImporteNeComptePasDeGain(): void
    {
        $numero = '0895' . random_int(100000, 999999);

        // On trace le client pour le nettoyage.
        $client = new Client();
        $id = (int) $client->create([
            'nom_client'     => 'Client Neuf',
            'numero'         => $numero,
            'type_client_id' => 1,
            'shop_id'        => 1,
        ]);
        $this->clientsCrees[] = $id;
        // On le supprime : l'import doit le recreer (c'est le cas reel).
        self::$pdo->prepare('DELETE FROM clients WHERE id = ?')->execute([$id]);
        array_pop($this->clientsCrees);

        $chemin = $this->ecrireFichier([[$numero, 'Client Neuf', '1270']]);
        $service = new ClientFideliteImportService();
        $resultat = $service->importer($chemin, 0, 1, 'Magasin Externe');
        @unlink($chemin);

        $clientId = (int) $resultat['lignes'][0]['client_id'];
        $this->clientsCrees[] = $clientId;

        $c = $this->compte($clientId);

        $this->assertSame(
            1270,
            (int) $c['solde_points'],
            'le solde doit valoir celui du fichier'
        );
        $this->assertSame(
            0,
            (int) $c['total_gagne'],
            'un client importe n a pas gagne de points : le compteur ne doit pas bouger'
        );
    }

    // ── Test 4 : l'import ne doit pas ecrire un mouvement si le solde
    //            n'a pas bouge ────────────────────────────────────────

    public function testAucunMouvementSiLeSoldeNeBougePas(): void
    {
        $numero = '0896' . random_int(100000, 999999);
        $clientId = $this->creerClient($numero, 'Client Inchange');

        $this->poserSolde($clientId, 500);

        // Le fichier porte EXACTEMENT le solde courant : delta nul.
        $this->importer($numero, 500);

        $ajustements = array_values(array_filter(
            $this->mouvements($clientId),
            fn($m) => $m['type'] === 'ajustement'
        ));

        $this->assertCount(
            0,
            $ajustements,
            'un delta nul ne doit produire aucun mouvement d ajustement'
        );
    }
}
