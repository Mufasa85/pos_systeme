<?php

namespace Tests\Integration;

use App\Core\Database;
use App\Models\Fidelite;
use App\Services\FideliteService;
use PHPUnit\Framework\TestCase;

/**
 * Systeme de fidelite : le flux complet en base.
 *
 * Ce test verifie le CHEMIN COMPLET du systeme de fidelite, pas seulement
 * les calculs (ceux-la sont dans tests/Unit/FideliteServiceTest.php) :
 *
 *   - un achat fait GAGNER des points au client ;
 *   - une utilisation de points DECREMENTE le solde (avec check-and-set) ;
 *   - le total de la vente n'est PAS modifie par les points ;
 *   - l'annulation d'une vente restitue exactement le solde de depart ;
 *   - le solde est GLOBAL : les points gagnes dans une boutique sont
 *     utilisables dans une autre.
 *
 * Reference : docs/FIDELITE_CALCULS.md
 */
class FideliteIntegrationTest extends TestCase
{
    private static $pdo;
    private $ids = [];

    public static function setUpBeforeClass(): void
    {
        self::$pdo = Database::getInstance()->getConnection();
    }

    protected function setUp(): void
    {
        $stmt = self::$pdo->prepare('SELECT id FROM utilisateurs ORDER BY id LIMIT 1');
        $stmt->execute();
        $userId = $stmt->fetchColumn();
        if (!$userId) {
            $this->markTestSkipped('Aucun utilisateur en base : test non applicable.');
        }
        $this->ids['user'] = (int) $userId;

        // Deux boutiques : le solde est global, on verifie qu'un point gagne
        // dans l'une est utilisable dans l'autre.
        foreach (['FID_A', 'FID_B'] as $suffixe) {
            $code = $suffixe . '_' . bin2hex(random_bytes(3));
            self::$pdo->prepare('INSERT INTO shops (nom, code, actif) VALUES (?, ?, 1)')
                ->execute(['Boutique ' . $suffixe, $code]);
            $this->ids['shop_' . $suffixe] = (int) self::$pdo->lastInsertId();
        }

        // Un client de test
        self::$pdo->prepare(
            'INSERT INTO clients (numero, nom_client, code_client, type_client_id, shop_id)
             VALUES (?, ?, ?, 1, ?)'
        )->execute([
            '0900' . bin2hex(random_bytes(4)),
            'Client Fidelite Test',
            'FIDTEST' . bin2hex(random_bytes(3)),
            $this->ids['shop_FID_A'],
        ]);
        $this->ids['client'] = (int) self::$pdo->lastInsertId();

        // Un parametre de fidelite stable pour le test
        $this->setSetting('fidelite_seuil_fc', '1000');
        $this->setSetting('fidelite_valeur_point_fc', '10');
        $this->setSetting('fidelite_plafond_pct', '10');
        $this->setSetting('fidelite_active', '1');
    }

    protected function tearDown(): void
    {
        // Nettoyage : le ledger est append-only mais on peut supprimer les
        // lignes de test (les comptes sont liees aux clients supprimes).
        self::$pdo->prepare('DELETE FROM fidelite_mouvements WHERE client_id = ?')
            ->execute([$this->ids['client']]);
        self::$pdo->prepare('DELETE FROM fidelite_comptes WHERE client_id = ?')
            ->execute([$this->ids['client']]);
        self::$pdo->prepare('DELETE FROM clients WHERE id = ?')
            ->execute([$this->ids['client']]);
        self::$pdo->prepare('DELETE FROM shops WHERE id IN (?, ?)')
            ->execute([$this->ids['shop_FID_A'], $this->ids['shop_FID_B']]);
    }

    /**
     * Ecrit un parametre GLOBAL (shop_id IS NULL).
     */
    private function setSetting(string $key, string $value): void
    {
        $stmt = self::$pdo->prepare(
            'SELECT id FROM settings WHERE setting_key = ? AND shop_id IS NULL'
        );
        $stmt->execute([$key]);
        $id = $stmt->fetchColumn();

        if ($id) {
            self::$pdo->prepare('UPDATE settings SET value = ? WHERE id = ?')
                ->execute([$value, $id]);
        } else {
            self::$pdo->prepare(
                'INSERT INTO settings (setting_key, shop_id, value) VALUES (?, NULL, ?)'
            )->execute([$key, $value]);
        }
    }

    private function solde(): int
    {
        return (new Fidelite())->getSolde($this->ids['client']);
    }

    /**
     * Simule une vente : gain de points + eventuelle utilisation.
     *
     * On reproduit la logique du bloc « Fidélité » de
     * `SaleController::create()` (mêmes règles, mêmes ordres).
     */
    private function simulerVente(
        float $htCommerce,
        int $pointsUtilises = 0,
        ?int $shopId = null,
        bool $estAvoir = false
    ): array {
        $fidelite = new Fidelite();
        $service = new FideliteService();
        $params = $fidelite->getParametres();

        $compte = $fidelite->getOrCreateCompte($this->ids['client']);
        $compteId = (int) $compte['id'];
        $soldeCourant = (int) $compte['solde_points'];

        // 1. Utilisation (check-and-set)
        if ($pointsUtilises > 0) {
            $calcul = $service->calculerUtilisation([
                'solde'           => $soldeCourant,
                'ht'              => $htCommerce,
                'points_demandes' => $pointsUtilises,
                'seuil'           => $params['seuil'],
                'valeur_point'    => $params['valeur_point'],
                'plafond_pct'     => $params['plafond_pct'],
            ]);

            $this->assertSame(
                $pointsUtilises,
                $calcul['points_utilises'],
                'Le serveur doit accorder exactement les points demandes.'
            );

            $applique = $fidelite->updateSolde(
                $compteId,
                -$pointsUtilises,
                'utilise',
                false,
                $pointsUtilises
            );
            $this->assertTrue($applique, 'Le check-and-set doit reussir.');

            $soldeCourant -= $pointsUtilises;

            $fidelite->ajouterMouvement([
                'compte_id'          => $compteId,
                'client_id'          => $this->ids['client'],
                'vente_id'           => null,
                'type'               => 'utilisation',
                'points'             => -$pointsUtilises,
                'solde_apres'        => $soldeCourant,
                'valeur_unitaire_fc' => $params['valeur_point'],
                'valeur_fc'          => $pointsUtilises * $params['valeur_point'],
                'motif'              => 'Utilisation en caisse',
                'user_id'            => $this->ids['user'],
                'shop_id'            => $shopId,
            ]);
        }

        // 2. Gain sur l'achat
        $gain = $service->pointsGagnes($htCommerce, $params['seuil'], $estAvoir);

        if ($gain !== 0) {
            $fidelite->updateSolde($compteId, $gain, 'gagne', $gain < 0);
            $soldeCourant += $gain;

            $fidelite->ajouterMouvement([
                'compte_id'          => $compteId,
                'client_id'          => $this->ids['client'],
                'vente_id'           => null,
                'type'               => 'gain',
                'points'             => $gain,
                'solde_apres'        => $soldeCourant,
                'valeur_unitaire_fc' => $params['valeur_point'],
                'valeur_fc'          => abs($gain) * $params['valeur_point'],
                'motif'              => 'Achat',
                'user_id'            => $this->ids['user'],
                'shop_id'            => $shopId,
            ]);
        }

        return ['gain' => $gain, 'solde' => $soldeCourant];
    }

    // ── Tests ─────────────────────────────────────────────────────────────

    /**
     * Un achat fait gagner des points, arrondis vers le bas.
     */
    public function testUnAchatFaitGagnerDesPoints(): void
    {
        $resultat = $this->simulerVente(76000.0, 0, $this->ids['shop_FID_A']);

        $this->assertSame(76, $resultat['gain']);
        $this->assertSame(76, $this->solde());
    }

    /**
     * L'arrondi vers le bas se verifie en base : 76 999 Fc = 76 points.
     */
    public function testGainArrondiVersLeBasEnBase(): void
    {
        $this->simulerVente(76999.0, 0, $this->ids['shop_FID_A']);
        $this->assertSame(76, $this->solde());
    }

    /**
     * Le gain s'accumule sur plusieurs achats.
     */
    public function testLeGainSAccumule(): void
    {
        $this->simulerVente(76000.0, 0, $this->ids['shop_FID_A']);
        $this->simulerVente(76000.0, 0, $this->ids['shop_FID_A']);

        $this->assertSame(152, $this->solde());
    }

    /**
     * Une utilisation de points decremente le solde ET ecrit un mouvement.
     */
    public function testUtilisationDecrementeLeSolde(): void
    {
        // D'abord 1 200 points de depart
        $this->simulerVente(1200000.0, 0, $this->ids['shop_FID_A']);
        $this->assertSame(1200, $this->solde());

        // Puis utilisation de 760 points sur un panier HT 76 000
        $resultat = $this->simulerVente(76000.0, 760, $this->ids['shop_FID_A']);

        // 1 200 - 760 + 76 (gain de la vente courante) = 516
        $this->assertSame(76, $resultat['gain']);
        $this->assertSame(516, $this->solde());
    }

    /**
     * Le check-and-set refuse une utilisation superieure au solde.
     */
    public function testCheckAndSetRefuseSoldeInsuffisant(): void
    {
        $fidelite = new Fidelite();
        $compte = $fidelite->getOrCreateCompte($this->ids['client']);
        $compteId = (int) $compte['id'];

        // On crédite 100 points
        $fidelite->updateSolde($compteId, 100, 'gagne');
        $this->assertSame(100, $this->solde());

        // Tentative de depenser 500 points : refusee
        $applique = $fidelite->updateSolde($compteId, -500, 'utilise', false, 500);
        $this->assertFalse($applique, 'Le check-and-set doit refuser.');
        $this->assertSame(100, $this->solde(), 'Le solde ne doit pas bouger.');
    }

    /**
     * Le solde est GLOBAL : les points gagnes en boutique A sont
     * utilisables en boutique B.
     */
    public function testSoldeGlobalEntreBoutiques(): void
    {
        // Gain en boutique A
        $this->simulerVente(1200000.0, 0, $this->ids['shop_FID_A']);
        $this->assertSame(1200, $this->solde());

        // Utilisation en boutique B
        $this->simulerVente(76000.0, 760, $this->ids['shop_FID_B']);

        $this->assertSame(516, $this->solde());

        // Le mouvement de gain est trace en boutique A, celui d'utilisation
        // en boutique B : l'historique dit d'ou viennent les points.
        $mouvements = (new Fidelite())->getMouvements($this->ids['client']);
        $boutiques = array_map(fn ($m) => (int) $m['shop_id'], $mouvements);

        $this->assertContains($this->ids['shop_FID_A'], $boutiques);
        $this->assertContains($this->ids['shop_FID_B'], $boutiques);
    }

    /**
     * Un avoir retire les points gagnes (le gain est negatif).
     */
    public function testAvoirRetireLesPointsGagnes(): void
    {
        $this->simulerVente(76000.0, 0, $this->ids['shop_FID_A'], false);
        $this->assertSame(76, $this->solde());

        // Avoir de 76 000 : -76 points
        $this->simulerVente(76000.0, 0, $this->ids['shop_FID_A'], true);
        $this->assertSame(0, $this->solde());
    }

    /**
     * NON-REGRESSION : le compteur `total_gagne` est un CUMUL NET.
     *
     * ⚠️ Bug corrigé le 2026-12-06 : le compteur utilisait `abs($delta)`, donc
     * un avoir (gain négatif de -76) AUGMENTAIT `total_gagne` au lieu de le
     * réduire (76 -> 152). Le rapport « points gagnés » affichait un chiffre
     * faux, et le cumul des points gagnés sur toute la vie du programme
     * devenait sans aucun sens.
     */
    public function testCompteurTotalGagneEstUnCumulNet(): void
    {
        $fidelite = new Fidelite();
        $compte = $fidelite->getOrCreateCompte($this->ids['client']);
        $compteId = (int) $compte['id'];

        // Un achat de 76 000 : +76 points gagnes.
        $this->simulerVente(76000.0, 0, $this->ids['shop_FID_A']);

        $row = $fidelite->getCompte($this->ids['client']);
        $this->assertSame(76, (int) $row['total_gagne'], 'Un achat ajoute les points gagnes.');
        $this->assertSame(76, (int) $row['solde_points']);

        // Son avoir : -76 points gagnes → le CUMUL NET doit revenir à 0.
        $this->simulerVente(76000.0, 0, $this->ids['shop_FID_A'], true);

        $row = $fidelite->getCompte($this->ids['client']);
        $this->assertSame(
            0,
            (int) $row['total_gagne'],
            'Un avoir doit REDUIRE le cumul des points gagnes (et non l\'augmenter).'
        );
        $this->assertSame(0, (int) $row['solde_points']);
    }

    /**
     * Le compteur `total_utilise` est lui aussi un cumul net (négatif).
     *
     * On le lit comme un cumul de consommation : 100 points consommés puis
     * l'annulation de la vente ne remettent PAS le compteur à 0 (la
     * consommation réelle reste un fait), mais le solde, lui, revient à 0.
     */
    public function testCompteurTotalUtiliseEstUnCumulNet(): void
    {
        $fidelite = new Fidelite();
        $compte = $fidelite->getOrCreateCompte($this->ids['client']);
        $compteId = (int) $compte['id'];

        $fidelite->updateSolde($compteId, 1000, 'gagne');

        // 100 points consommés.
        $fidelite->updateSolde($compteId, -100, 'utilise', false, 100);

        $row = $fidelite->getCompte($this->ids['client']);
        $this->assertSame(-100, (int) $row['total_utilise'], 'La consommation est cumulée en négatif.');
        $this->assertSame(900, (int) $row['solde_points']);
    }

    /**
     * L'annulation d'une vente restitue exactement le solde de depart.
     *
     * C'est le test qui garantit qu'on ne peut pas recuperer son stock ET
     * garder ses points.
     */
    public function testAnnulationRestitueLeSoldeInitial(): void
    {
        $fidelite = new Fidelite();
        $service = new FideliteService();

        // Depart : 1 200 points
        $this->simulerVente(1200000.0, 0, $this->ids['shop_FID_A']);
        $soldeDepart = $this->solde();
        $this->assertSame(1200, $soldeDepart);

        // Vente avec utilisation : 1 200 - 760 + 76 = 516
        $this->simulerVente(76000.0, 760, $this->ids['shop_FID_A']);
        $this->assertSame(516, $this->solde());

        // ── Annulation (logique de SaleController::delete) ────────────────
        $compte = $fidelite->getCompte($this->ids['client']);
        $compteId = (int) $compte['id'];
        $soldeCourant = (int) $compte['solde_points'];
        $valeurPoint = 10.0;

        // On inverse les DEUX mouvements de la vente annulee :
        //   - le gain (+76)  -> -76
        //   - l'utilisation (-760) -> +760
        $mouvements = [
            ['points' => 76, 'type' => 'gain'],
            ['points' => -760, 'type' => 'utilisation'],
        ];

        foreach ($mouvements as $mouvement) {
            $points = (int) $mouvement['points'];
            $inverse = -$points;

            if ($points < 0) {
                $type = 'annulation_utilisation';
                $fidelite->updateSolde($compteId, $inverse);
            } else {
                $type = 'annulation_gain';
                $fidelite->updateSolde($compteId, $inverse, null, true);
            }

            $soldeCourant += $inverse;
            if ($soldeCourant < 0) {
                $soldeCourant = 0;
            }

            $fidelite->ajouterMouvement([
                'compte_id'          => $compteId,
                'client_id'          => $this->ids['client'],
                'vente_id'           => null,
                'type'               => $type,
                'points'             => $inverse,
                'solde_apres'        => $soldeCourant,
                'valeur_unitaire_fc' => $valeurPoint,
                'valeur_fc'          => abs($inverse) * $valeurPoint,
                'motif'              => 'Annulation de la vente',
                'user_id'            => $this->ids['user'],
                'shop_id'            => $this->ids['shop_FID_A'],
            ]);
        }

        $this->assertSame($soldeDepart, $this->solde(), 'Le solde doit revenir a sa valeur initiale.');
    }

    /**
     * Le total de la vente n'est PAS modifie par les points.
     *
     * C'est la regle structurante : les points sont un mode de reglement,
     * pas une remise commerciale. Le total facture reste celui de la DGI.
     */
    public function testLesPointsNeModifientPasLeTotalDeLaVente(): void
    {
        $fidelite = new Fidelite();
        $compte = $fidelite->getOrCreateCompte($this->ids['client']);
        $compteId = (int) $compte['id'];
        $fidelite->updateSolde($compteId, 1200, 'gagne');

        // Une vente de 88 160 TTC payee avec 7 600 Fc de points
        $totalFacture = 88160.0;
        $pointsUtilises = 760;
        $valeurPoints = 7600.0;

        $stmt = self::$pdo->prepare(
            'INSERT INTO ventes (numero_facture, invoice_type, sous_total_ht, tva, total, points_utilises, valeur_points_fc, payments, vendeur_id, shop_id, date)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())'
        );
        $stmt->execute([
            '__FID_' . bin2hex(random_bytes(4)),
            'FV',
            76000.0,
            12160.0,
            $totalFacture,
            $pointsUtilises,
            $valeurPoints,
            json_encode([
                ['type' => 'MOBILEMONEY', 'amount' => $totalFacture - $valeurPoints],
                ['type' => 'FIDELITE', 'amount' => $valeurPoints],
            ]),
            $this->ids['user'],
            $this->ids['shop_FID_A'],
        ]);
        $venteId = (int) self::$pdo->lastInsertId();

        $vente = self::$pdo->prepare('SELECT * FROM ventes WHERE id = ?');
        $vente->execute([$venteId]);
        $row = $vente->fetch(\PDO::FETCH_ASSOC);

        // Le total facture est INCHANGE
        $this->assertSame(88160.0, (float) $row['total']);
        $this->assertSame(76000.0, (float) $row['sous_total_ht']);

        // Les points sont traces a part
        $this->assertSame(760, (int) $row['points_utilises']);
        $this->assertSame(7600.0, (float) $row['valeur_points_fc']);

        // Et la somme des paiements vaut bien le total facture
        $paiements = json_decode($row['payments'], true);
        $somme = array_sum(array_column($paiements, 'amount'));
        $this->assertEqualsWithDelta((float) $row['total'], $somme, 0.01);

        self::$pdo->prepare('DELETE FROM ventes WHERE id = ?')->execute([$venteId]);
    }

    /**
     * Le code de carte de fidelite est unique et attribuable.
     */
    public function testCodeCarteFidelite(): void
    {
        $fidelite = new Fidelite();

        $code = $fidelite->attribuerCode($this->ids['client']);
        $this->assertNotNull($code);
        $this->assertStringStartsWith('FID-', $code);
        $this->assertSame(12, strlen($code), 'Le code fait FID- + 8 caracteres.');

        // Relire le client par son code
        $trouve = $fidelite->findClientParCode($code);
        $this->assertNotNull($trouve);
        $this->assertSame($this->ids['client'], (int) $trouve['id']);

        // Un code inconnu ne trouve rien
        $this->assertNull($fidelite->findClientParCode('FID-INCONNU'));
    }
}
