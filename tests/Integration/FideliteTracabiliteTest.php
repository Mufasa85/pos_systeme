<?php

namespace Tests\Integration;

use App\Core\Database;
use App\Models\Fidelite;
use PHPUnit\Framework\TestCase;

/**
 * TRACABILITE des points de fidelite : le trio date / vendeur / client.
 *
 * Ce test verifie ce qui se voit A L'ECRAN et ce qui se conserve en base :
 *
 *   - chaque mouvement porte un VENDEUR, un CLIENT, une DATE et un N° de
 *     facture ;
 *   - le contexte est FIGE dans le mouvement : il survit a la suppression
 *     du vendeur et a l'archivage de la vente (cf. les FK en
 *     `ON DELETE SET NULL`) ;
 *   - le filtre par vendeur porte sur le nom FIGE (donc il continue de
 *     fonctionner apres la suppression du vendeur) ;
 *   - l'agregation par vendeur egale le total du ledger.
 *
 * Reference : docs/PLAN_TRACABILITE_FIDELITE.md
 */
class FideliteTracabiliteTest extends TestCase
{
    private static $pdo;
    private array $sessionBackup = [];
    private $userId;
    private $clientId;
    private $venteId;
    private $shopId;

    public static function setUpBeforeClass(): void
    {
        self::$pdo = Database::getInstance()->getConnection();
    }

    protected function setUp(): void
    {
        $this->sessionBackup = $_SESSION ?? [];

        // Les colonnes figees doivent exister : sans la migration, ce test
        // n'a pas de sens.
        $colonnes = array_column(
            self::$pdo->query('SHOW COLUMNS FROM fidelite_mouvements')->fetchAll(\PDO::FETCH_ASSOC),
            'Field'
        );

        if (!in_array('vendeur_nom', $colonnes, true)) {
            $this->markTestSkipped(
                'Migration 2026_12_09_fidelite_tracabilite.sql non appliquee sur la base de test.'
            );
        }

        // Un vendeur de test.
        $code = 'TRAC_' . strtoupper(bin2hex(random_bytes(3)));
        self::$pdo->prepare(
            'INSERT INTO utilisateurs (nom_utilisateur, mot_de_passe, nom_complet, role, shop_id, actif, acces_caisse, agent_code, two_factor_enabled)
             VALUES (?, ?, ?, "vendeur", 1, 1, 1, ?, 0)'
        )->execute([
            $code,
            password_hash('trace123', PASSWORD_DEFAULT),
            'Vendeur Tracabilite',
            $code,
        ]);
        $this->userId = (int) self::$pdo->lastInsertId();

        // Une boutique de test.
        self::$pdo->prepare('INSERT INTO shops (nom, code, actif) VALUES (?, ?, 1)')
            ->execute(['Boutique Tracabilite', 'TRB_' . strtoupper(bin2hex(random_bytes(3)))]);
        $this->shopId = (int) self::$pdo->lastInsertId();

        // Un client de test.
        self::$pdo->prepare(
            'INSERT INTO clients (numero, nom_client, code_client, type_client_id, shop_id)
             VALUES (?, ?, ?, 1, ?)'
        )->execute([
            '0900' . bin2hex(random_bytes(4)),
            'Client Tracabilite',
            'TRC' . bin2hex(random_bytes(3)),
            $this->shopId,
        ]);
        $this->clientId = (int) self::$pdo->lastInsertId();

        // Une vente de test (pour le n° de facture fige).
        self::$pdo->prepare(
            'INSERT INTO ventes (numero_facture, invoice_type, sous_total_ht, tva, total, shop_id, date)
             VALUES (?, "FV", 1000, 160, 1160, ?, NOW())'
        )->execute(['TRAC/' . strtoupper(bin2hex(random_bytes(3))), $this->shopId]);
        $this->venteId = (int) self::$pdo->lastInsertId();

        $_SESSION = [
            'user_id' => $this->userId,
            'role'    => 'vendeur',
            'shop_id' => $this->shopId,
        ];
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->sessionBackup;

        // Le ledger est append-only : on supprime les lignes de test.
        self::$pdo->prepare('DELETE FROM fidelite_mouvements WHERE client_id = ?')
            ->execute([$this->clientId]);
        self::$pdo->prepare('DELETE FROM fidelite_comptes WHERE client_id = ?')
            ->execute([$this->clientId]);
        self::$pdo->prepare('DELETE FROM clients WHERE id = ?')
            ->execute([$this->clientId]);
        self::$pdo->prepare('DELETE FROM ventes WHERE id = ?')
            ->execute([$this->venteId]);
        self::$pdo->prepare('DELETE FROM shops WHERE id = ?')
            ->execute([$this->shopId]);
        self::$pdo->prepare('DELETE FROM utilisateurs WHERE id = ?')
            ->execute([$this->userId]);
    }

    /**
     * Ecrit un mouvement via le modele (le point d'ecriture reel).
     */
    private function ecrireMouvement(string $type, int $points): int
    {
        $fidelite = new Fidelite();

        $compte = $fidelite->getOrCreateCompte($this->clientId);

        return $fidelite->ajouterMouvement([
            'compte_id'          => (int) $compte['id'],
            'client_id'          => $this->clientId,
            'vente_id'           => $this->venteId,
            'type'               => $type,
            'points'             => $points,
            'solde_apres'        => $points,
            'valeur_unitaire_fc' => 10,
            'valeur_fc'          => abs($points) * 10,
            'motif'              => 'Test de tracabilite',
            'user_id'            => $this->userId,
            'shop_id'            => $this->shopId,
        ]);
    }

    // ── Tests ───────────────────────────────────────────────────────

    public function testLeMouvementFigeLeVendeurLeClientLaDateEtLaFacture(): void
    {
        $id = $this->ecrireMouvement('gain', 100);

        $stmt = self::$pdo->prepare('SELECT * FROM fidelite_mouvements WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        $this->assertSame('Vendeur Tracabilite', $row['vendeur_nom'], 'le nom du vendeur est fige');
        $this->assertNotNull($row['vendeur_code'], 'le code du vendeur est fige');
        $this->assertNotNull($row['numero_facture'], 'le n° de facture est fige');
        $this->assertNotNull($row['created_at'], 'la date est enregistree');
        $this->assertSame($this->clientId, (int) $row['client_id'], 'le client est rattache');
    }

    public function testLaVueChronologiqueRenvoieLeTrioDemande(): void
    {
        $this->ecrireMouvement('gain', 100);
        $this->ecrireMouvement('utilisation', -50);

        $fidelite = new Fidelite();
        $lignes = $fidelite->getTracabilite(['vendeur' => 'Vendeur Tracabilite'], 100, 0);

        $this->assertCount(2, $lignes);

        foreach ($lignes as $ligne) {
            $this->assertSame('Vendeur Tracabilite', $ligne['vendeur_nom']);
            $this->assertSame('Client Tracabilite', $ligne['nom_client']);
            $this->assertNotEmpty($ligne['created_at']);
            $this->assertNotEmpty($ligne['numero_facture']);
            $this->assertNotEmpty($ligne['shop_nom']);
        }
    }

    public function testLeFiltreVendeurNeRenvoieQueSesMouvements(): void
    {
        $this->ecrireMouvement('gain', 100);

        $fidelite = new Fidelite();
        $lignes = $fidelite->getTracabilite(['vendeur' => 'Vendeur Tracabilite'], 100, 0);

        $this->assertCount(1, $lignes);
        $this->assertSame('Vendeur Tracabilite', $lignes[0]['vendeur_nom']);
    }

    public function testLeFiltreTypeEtLeFiltrePeriodeFonctionnent(): void
    {
        $this->ecrireMouvement('gain', 100);
        $this->ecrireMouvement('utilisation', -50);

        $fidelite = new Fidelite();

        $this->assertSame(1, $fidelite->countTracabilite(['type' => 'gain']));
        $this->assertSame(1, $fidelite->countTracabilite(['type' => 'utilisation']));
        $this->assertSame(2, $fidelite->countTracabilite([]));
        $this->assertSame(
            0,
            $fidelite->countTracabilite(['du' => '2099-01-01', 'au' => '2099-12-31']),
            'une periode future ne doit rien retourner'
        );
    }

    public function testLAggregationParVendeurEgaleLeTotalDuLedger(): void
    {
        $this->ecrireMouvement('gain', 100);
        $this->ecrireMouvement('utilisation', -30);

        $fidelite = new Fidelite();
        $parVendeur = $fidelite->getTracabiliteParVendeur([]);

        $this->assertNotEmpty($parVendeur);

        $total = array_sum(array_map(fn($v) => (int) $v['points_nets'], $parVendeur));
        $stmt = self::$pdo->prepare(
            'SELECT COALESCE(SUM(points), 0) FROM fidelite_mouvements WHERE client_id = ?'
        );
        $stmt->execute([$this->clientId]);
        $ledger = (int) $stmt->fetchColumn();

        $this->assertSame($ledger, $total, 'la somme par vendeur egale le total du ledger');
    }

    public function testLeVendeurFigeSurvitASaSaSuppression(): void
    {
        $this->ecrireMouvement('gain', 100);

        // On supprime le vendeur : la FK `user_id` passe a NULL
        // (`ON DELETE SET NULL`), mais le nom FIGE doit rester.
        self::$pdo->prepare('DELETE FROM utilisateurs WHERE id = ?')->execute([$this->userId]);

        $fidelite = new Fidelite();
        $lignes = $fidelite->getTracabilite([], 100, 0);

        $this->assertNotEmpty($lignes);
        $this->assertSame(
            'Vendeur Tracabilite',
            $lignes[0]['vendeur_nom'],
            'le nom fige survit a la suppression du vendeur'
        );

        // Et le filtre par vendeur continue de fonctionner.
        $filtrees = $fidelite->getTracabilite(['vendeur' => 'Vendeur Tracabilite'], 100, 0);
        $this->assertNotEmpty(
            $filtrees,
            'le filtre par vendeur porte sur le nom fige : il doit rester efficace'
        );
    }

    public function testLeNumeroDeFactureFigeSurvitALArchivageDeLaVente(): void
    {
        $this->ecrireMouvement('gain', 100);

        $stmt = self::$pdo->prepare(
            'SELECT numero_facture FROM fidelite_mouvements WHERE client_id = ?'
        );
        $stmt->execute([$this->clientId]);
        $avant = $stmt->fetchColumn();

        $this->assertNotEmpty($avant);

        // L'archivage SUPPRIME la vente (`scripts/archive_data.php:93`) : la FK
        // `vente_id` passe a NULL.
        self::$pdo->prepare('DELETE FROM ventes WHERE id = ?')->execute([$this->venteId]);

        $stmt = self::$pdo->prepare(
            'SELECT numero_facture, vente_id FROM fidelite_mouvements WHERE client_id = ?'
        );
        $stmt->execute([$this->clientId]);
        $apres = $stmt->fetch(\PDO::FETCH_ASSOC);

        $this->assertNull($apres['vente_id'], 'la reference a la vente est bien rompue');
        $this->assertSame(
            $avant,
            $apres['numero_facture'],
            'le n° de facture FIGE survit a l archivage'
        );
    }
}
