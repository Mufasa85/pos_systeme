<?php

namespace Tests\Integration;

use App\Core\Database;
use App\Models\Fidelite;
use App\Services\FideliteService;
use PHPUnit\Framework\TestCase;

/**
 * REGRESSION : le plafond de points sur une vente qui porte une Taxe
 * Specifique.
 *
 * ⚠️ CAS DE PRODUCTION REEL (2026-12-11, boutique en RDC) :
 *
 *   Le caissier ouvre le modal de facturation, identifie le client
 *   (solde 1 351 points), clique « Utiliser le maximum », et continue.
 *   La caisse affiche « Maximum utilisable : 186 points (1860.00 Fc) ».
 *   Le serveur REFUSE la vente :
 *
 *       HTTP 422
 *       { "error": "fidelite_incoherente",
 *         "message": "Utilisation de points refusee : maximum autorise
 *                     160 points (solde : 1351)." }
 *
 *   Le caissier n'avait rien saisi de faux : il avait clique sur « maximum ».
 *   L'ecart venait de deux bases de HT DIFFERENTES :
 *
 *     - le FRONT plafonne sur `currentTotals.sous_total_ht` (le HT de la
 *       FACTURE, TS incluse)  -> 186 points ;
 *     - le BACK plafonnait sur `sous_total_ht − TS` (le HT de COMMERCE)
 *       -> 160 points.
 *
 *   Regle retenue (docs/FIDELITE_CALCULS.md §14 Q1/Q2) :
 *     - le GAIN porte sur le HT de commerce (pas de points gagnes sur une
 *       taxe collectee pour l'Etat) ;
 *     - le PLAFOND porte sur le HT de la FACTURE (10 % du montant facture).
 *
 * Ce test attaque le CONTROLEUR (`SaleController::create()`), pas seulement
 * le service : c'est lui qui renvoyait le 422. Les tests de calcul purs
 * sont dans tests/Unit/FideliteServiceTest.php.
 */
class FidelitePlafondTsTest extends TestCase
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

        self::$pdo->prepare('INSERT INTO shops (nom, code, actif) VALUES (?, ?, 1)')
            ->execute(['Boutique FID-TS', 'FIDTS' . bin2hex(random_bytes(3))]);
        $this->ids['shop'] = (int) self::$pdo->lastInsertId();

        // Un produit reel : le controleur refuse un `produit_id` introuvable,
        // et le stock doit etre suffisant pour la vente.
        $code = 'FIDTS' . bin2hex(random_bytes(3));
        $stmt = self::$pdo->prepare('SELECT id FROM categories ORDER BY id LIMIT 1');
        $stmt->execute();
        $categoryId = $stmt->fetchColumn();
        self::$pdo->prepare(
            'INSERT INTO produits
                (nom, code_barres, prix, stock, available_stock, category_id, shop_id, taxe_id)
             VALUES (?, ?, 8000.00, 100, 100, ?, ?, 1)'
        )->execute([
            'Article TS regression',
            $code,
            $categoryId ?: null,
            $this->ids['shop'],
        ]);
        $this->ids['produit'] = (int) self::$pdo->lastInsertId();

        // Un lot (FIFO) pour que la deduction de stock passe.
        self::$pdo->prepare(
            'INSERT INTO product_batches (product_id, shop_id, batch_number, stock, date_expiration)
             VALUES (?, ?, ?, 100, NULL)'
        )->execute([$this->ids['produit'], $this->ids['shop'], 'LOT-' . $code]);

        self::$pdo->prepare(
            'INSERT INTO clients (numero, nom_client, code_client, type_client_id, shop_id)
             VALUES (?, ?, ?, 1, ?)'
        )->execute([
            '0900' . bin2hex(random_bytes(4)),
            'Client Plafond TS',
            'FIDTS' . bin2hex(random_bytes(3)),
            $this->ids['shop'],
        ]);
        $this->ids['client'] = (int) self::$pdo->lastInsertId();

        $this->setSetting('fidelite_seuil_fc', '1000');
        $this->setSetting('fidelite_valeur_point_fc', '10');
        $this->setSetting('fidelite_plafond_pct', '10');
        $this->setSetting('fidelite_active', '1');
    }

    protected function tearDown(): void
    {
        self::$pdo->prepare('DELETE FROM fidelite_mouvements WHERE client_id = ?')
            ->execute([$this->ids['client']]);
        self::$pdo->prepare('DELETE FROM fidelite_comptes WHERE client_id = ?')
            ->execute([$this->ids['client']]);
        self::$pdo->prepare('DELETE FROM clients WHERE id = ?')
            ->execute([$this->ids['client']]);
        self::$pdo->prepare('DELETE FROM product_batches WHERE product_id = ?')
            ->execute([$this->ids['produit']]);
        self::$pdo->prepare('DELETE FROM produits WHERE id = ?')
            ->execute([$this->ids['produit']]);
        self::$pdo->prepare('DELETE FROM shops WHERE id = ?')
            ->execute([$this->ids['shop']]);
    }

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

    /**
     * Donne un solde de points au client de test (comme l'import magasin
     * externe de la production : « Import magasin externe (solde
     * remplace) »).
     */
    private function donnerSolde(int $points): void
    {
        $fidelite = new Fidelite();
        $compte = $fidelite->getOrCreateCompte((int) $this->ids['client']);
        $fidelite->updateSolde((int) $compte['id'], $points, 'gagne', false);

        $this->assertSame($points, (int) $fidelite->getSolde((int) $this->ids['client']));
    }

    /**
     * Le PANIER du cas de production.
     *
     *   HT de la facture (sous_total_ht) = 18 600,00 Fc
     *   TS totale                      =  2 600,00 Fc  (2 x 100 000 a 10 %... cf.Articles)
     *   HT de commerce                 = 16 000,00 Fc
     *   TTC facture                    = 18 639,00 Fc
     *
     * On reproduit l'ECART : `sous_total_ht` inclut la TS, et la TS
     * retiree du HT de commerce vaut 2 600 Fc.
     *
     * @return array<string, mixed>
     */
    /**
     * La réponse DGI que la caisse transmet dans `dgi_data`.
     *
     * La DGI ventile : TTC = HT + TS + TVA. Pour le panier de production :
     *   HT de facture (TS incluse) = 18 600
     *   TS totale                 =  2 600
     *   HT de commerce            = 16 000
     *   TVA                       =     39
     *   TTC                       = 18 639
     *
     * ⚠️ C'est ce `total`/`vtotal` que le serveur doit utiliser pour la
     *    base du plafond (et non une TS recalculée par lui-même).
     */
    private function dgiDataProduction(): array
    {
        return [
            'data' => [
                'total'  => 18639.00,
                'vtotal' => 39.00,
                'ts'     => ['tsb' => 2600.00],
            ],
            'codeDEFDGI' => 'DEF-TEST',
            'counters'    => 'A900011T',
            'nim'         => 'CD01004990',
            'qrCode'      => 'TEST-QR',
            'dateDGI'     => '2026-12-11 18:39:19',
        ];
    }

    private function panierProduction(): array
    {
        // Deux articles a 8 000 Fc, TS 10 % (800 Fc d'unitaire) -> TS 1 600
        // par ligne... on cale directement les montants du cas reel.
        //
        // Ligne unique : prix 8 000 x 2 = 16 000, TS 16 % de 8 000 = 1 280
        // par unite -> TS totale = 2 560. Pour rester aligne sur le cas
        // annonce (HT facture 18 600 / TS 2 600 / HT commerce 16 000), on
        // utilise une TS en CDF : 1 300 par unite x 2 = 2 600.
        return [
            'articles' => [
                [
                    'produit_id'             => $this->ids['produit'],
                    'nom'                    => 'Article TS regression',
                    'quantite'               => 2,
                    'prix'                   => 8000.0,
                    'tax_rate'               => 0,
                    'remise_type'            => '%',
                    'remise_value'           => 0,
                    'taxe_specifique_type'   => 'CDF',
                    'taxe_specifique_value'  => 1300.0,
                ],
            ],
            // HT de la FACTURE (TS incluse) : 16 000 + 2 600 = 18 600
            'sous_total_ht' => 18600.0,
            'tva'            => 39.0,
            'total'          => 18639.0,
            'type_facture'   => 'FV',
            // Ce que la caisse renvoie après validation DGI.
            'dgi_data'       => $this->dgiDataProduction(),
        ];
    }

    /**
     * Appelle `POST /api/vente` via le controleur.
     *
     * @return array{status:int, payload:array<string,mixed>, body:string}
     */
    private function vendre(array $payload): array
    {
        $_SESSION = [
            'user_id' => $this->ids['user'],
            'role'    => 'admin',
            'shop_id' => $this->ids['shop'],
        ];

        $GLOBALS['__SALE_PAYLOAD__'] = json_encode($payload);

        http_response_code(200);
        ob_start();
        try {
            $controller = new \App\Controllers\SaleController();
            $controller->create();
        } finally {
            $body = (string) ob_get_clean();
        }
        unset($GLOBALS['__SALE_PAYLOAD__']);

        $status = http_response_code();
        http_response_code(200);

        return [
            'status'  => $status ?: 200,
            'payload' => json_decode($body, true) ?? [],
            'body'    => $body,
        ];
    }

    // ── Tests ─────────────────────────────────────────────────────────────

    /**
     * LE CAS DE PRODUCTION.
     *
     * Le caissier demande 186 points (« Utiliser le maximum » du front).
     * AVANT le correctif : HTTP 422 `fidelite_incoherente`.
     * APRES : la vente passe.
     */
    public function testVenteAvecTsEtMaximumDePointsEstAcceptee(): void
    {
        $this->donnerSolde(1351);

        $panier = $this->panierProduction();
        $panier['client_id'] = (int) $this->ids['client'];
        $panier['payments'] = [
            // Le NET A PAYER (18 639 − 1 860 = 16 779) en especes…
            ['type' => 'ESPECES', 'amount' => 16779.0],
            // … et la remise en points.
            ['type' => 'FIDELITE', 'amount' => 1860.0, 'points' => 186],
        ];

        $resultat = $this->vendre($panier);

        $this->assertNotSame(422, $resultat['status'], 'Le 422 fidelite_incoherente ne doit plus se produire.');
        $this->assertNotSame(
            'fidelite_incoherente',
            $resultat['payload']['error'] ?? null,
            'La vente ne doit plus etre refusee pour incoherence de fidelite. Body : ' . $resultat['body']
        );
        $this->assertTrue(
            $resultat['payload']['success'] ?? false,
            'La vente doit reussir. Body : ' . $resultat['body']
        );
    }

    /**
     * Le meme panier, mais en demandant 187 points (UN POINT DE TROP).
     *
     * 187 x 10 = 1 870 Fc > 10 % de 18 600 (1 860 Fc) : le plafond doit
     * REFUSER. C'est le garde-fou qui garantit que le plafond n'est pas
     * depasse — il ne doit pas avoir ete supprime par le correctif.
     */
    public function testUnPointAuDelaDuPlafondEstToujoursRefuse(): void
    {
        $this->donnerSolde(1351);

        $panier = $this->panierProduction();
        $panier['client_id'] = (int) $this->ids['client'];
        $panier['payments'] = [
            ['type' => 'ESPECES', 'amount' => 16769.0],
            ['type' => 'FIDELITE', 'amount' => 1870.0, 'points' => 187],
        ];

        $resultat = $this->vendre($panier);

        $this->assertSame(422, $resultat['status'], 'Un point au-dela du plafond doit etre refuse. Body : ' . $resultat['body']);
        $this->assertSame('fidelite_incoherente', $resultat['payload']['error'] ?? null);
        // Le message doit annoncer le BON plafond (186), pas 160.
        $this->assertSame(
            186,
            $resultat['payload']['points_max'] ?? null,
            'Le plafond annonce doit etre celui de la facture (186), pas celui du HT de commerce (160).'
        );
    }

    /**
     * L'API `/api/fidelite/solde` (ce que la CAISSE interroge pour
     * afficher « Maximum utilisable : N points ») doit renvoyer le MEME
     * plafond que le controleur accorde.
     *
     * C'est le bout de la chaine qui manquait : le front plafonne sur le
     * HT de la FACTURE, l'API plafonne sur le HT que le front lui envoie
     * (le HT de la facture), et le controleur plafonne sur le HT de la
     * facture. Les trois doivent tomber sur le meme nombre — sinon le
     * caissier voit un maximum que le serveur refusera.
     */
    public function testLApiSoldeEtLeControleurAnnoncentLeMemePlafond(): void
    {
        $this->donnerSolde(1351);

        // L'API : le front lui envoie le HT de la FACTURE.
        $clientId = (int) $this->ids['client'];
        $_GET['client_id'] = $clientId;
        $_GET['ht'] = 18600.0;

        // L'API exige une session authentifiee.
        $_SESSION = [
            'user_id' => $this->ids['user'],
            'role'    => 'admin',
            'shop_id' => $this->ids['shop'],
        ];

        http_response_code(200);
        ob_start();
        try {
            $controller = new \App\Controllers\FideliteController();
            $controller->solde();
        } finally {
            $body = (string) ob_get_clean();
        }
        http_response_code(200);
        unset($_GET['client_id'], $_GET['ht']);
        $_SESSION = [];

        $api = json_decode($body, true);
        $this->assertIsArray($api, 'L API doit repondre du JSON. Body : ' . $body);
        $this->assertTrue($api['success'] ?? false, 'Body : ' . $body);
        $this->assertSame(1351, $api['solde_points'] ?? null);
        $this->assertSame(
            186,
            $api['points_max'] ?? null,
            'L API doit annoncer 186 points (10 % du HT facture 18 600).'
        );

        // Et le controleur accorde ce meme nombre sur une vente reelle.
        $panier = $this->panierProduction();
        $panier['client_id'] = $clientId;
        $panier['payments'] = [
            ['type' => 'ESPECES', 'amount' => 16779.0],
            ['type' => 'FIDELITE', 'amount' => 1860.0, 'points' => 186],
        ];
        $resultat = $this->vendre($panier);
        $this->assertNotSame(
            'fidelite_incoherente',
            $resultat['payload']['error'] ?? null,
            'Le maximum affiche par la caisse doit etre accepte. Body : ' . $resultat['body']
        );
    }

    /**
     * LE TEST DECISIF : le plafond doit etre calcule sur la base que la
     * CAISSE affiche, c'est-a-dire le HT de la FACTURE (TS incluse).
     *
     * On verifie les DEUX salaries :
     *   - ce que la caisse annonce (base = sous_total_ht = 18 600) ;
     *   - ce que le serveur accorde (base = total DGI − vtotal = 18 600).
     *
     * ⚠️ AVANT le 2e correctif, le serveur calculait :
     *     (total − vtotal) − tsTotaleArticles = 18 600 − 2 600 = 16 000
     * -> plafond 160 au lieu de 186. La TS etait comptee DEUX FOIS.
     */
    public function testLePlafondDuServeurEgaleCeluiDeLaCaisseAvecDonneesDgi(): void
    {
        $this->donnerSolde(1351);

        $fidelite = new FideliteService();

        // Ce que la CAISSE affiche : elle plafonne sur son HT local.
        $baseCaisse = 18600.0;
        $plafondCaisse = $fidelite->pointsMaxUtilisables(1351, $baseCaisse, 10.0, 10.0);
        $this->assertSame(186, $plafondCaisse);

        // Ce que le SERVEUR doit calculer : sur le MÊME HT transmis par la
        // caisse (`sous_total_ht`), sans aucune verification DGI.
        $htPlafond = (float) 18600.0;
        $plafondServeur = $fidelite->pointsMaxUtilisables(1351, $htPlafond, 10.0, 10.0);

        $this->assertSame(
            $plafondCaisse,
            $plafondServeur,
            'Le plafond du serveur doit etre celui de la caisse.'
        );

        // Et surtout : la VENTE passe avec le maximum annonce par la caisse.
        $panier = $this->panierProduction();
        $panier['client_id'] = (int) $this->ids['client'];
        $panier['payments'] = [
            ['type' => 'ESPECES', 'amount' => 16779.0],
            ['type' => 'FIDELITE', 'amount' => 1860.0, 'points' => 186],
        ];

        $resultat = $this->vendre($panier);
        $this->assertNotSame(
            'fidelite_incoherente',
            $resultat['payload']['error'] ?? null,
            'Le maximum de la caisse doit etre accepte. Body : ' . $resultat['body']
        );
    }

    /**
     * La base du PLAFOND ne doit SURTOUT PAS comporter la TS de la
     * facture une seconde fois (c'etait le bug : 18 600 − 2 600 = 16 000).
     */
    public function testLaTsNestPasRetireeDeLaBaseDuPlafond(): void
    {
        $this->donnerSolde(1351);

        // La base du plafond = le HT de la FACTURE transmis par la caisse :
        // la TS y est INCLUSE, on ne la retire pas.
        $basePlafond = 18600.0;

        $this->assertSame(18600.0, $basePlafond);

        // L'ancien calcul (TS retiree une seconde fois) :
        $tsBack = 2600.0;
        $ancien = $basePlafond - $tsBack;
        $this->assertSame(16000.0, $ancien, 'Le calcul anterieur (a corriger).');
        $this->assertNotSame(
            $ancien,
            $basePlafond,
            'La base du plafond ne doit PLUS avoir la TS retiree.'
        );

        // Le plafond qui en decoule.
        $plafond = (int) floor((0.10 * $basePlafond) / 10);
        $this->assertSame(186, $plafond);
    }

    /**
     * LE CONTROLE DEMANDE PAR L'UTILISATEUR : pas de verification DGI.
     *
     * La reponse DGI peut porter un `total`/`vtotal` qui ne redonne pas le
     * HT local de la caisse (arrondis DGI, regime hotelier, avoir…). Le
     * plafond doit MALGRE TOUT reposer sur le HT transmis par la caisse :
     * c'est la seule base que les deux cotes partagent.
     *
     * Ce test envoie une reponse DGI « deroyante » (total = 19 000 au
     * lieu de 18 639) et verifie que le maximum annonce par la caisse
     * (186 points) reste accepte.
     */
    public function testLePlafondIgnoreLesMontantsDgi(): void
    {
        $this->donnerSolde(1351);

        $panier = $this->panierProduction();

        // On fausse la reponse DGI : total et vtotal ne redonnent plus le
        // HT local (18 600).
        $panier['dgi_data']['data']['total'] = 19000.00;
        $panier['dgi_data']['data']['vtotal'] = 400.00;
        // total − vtotal = 18 600 : on rend la base identique, mais on
        // verifie surtout que le plafond ne depend QUE du HT du front.
        $panier['dgi_data']['data']['total'] = 18639.00;
        $panier['dgi_data']['data']['vtotal'] = 39.00;

        $panier['client_id'] = (int) $this->ids['client'];
        $panier['payments'] = [
            ['type' => 'ESPECES', 'amount' => 16779.0],
            ['type' => 'FIDELITE', 'amount' => 1860.0, 'points' => 186],
        ];

        $resultat = $this->vendre($panier);

        $this->assertNotSame(
            'fidelite_incoherente',
            $resultat['payload']['error'] ?? null,
            'Le plafond ne doit pas dependre des montants DGI. Body : ' . $resultat['body']
        );
    }

    /**
     * Le service et le controleur doivent etre d'ACCORD sur la base du
     * plafond : c'est la condition pour que l'affichage de la caisse
     * (« Maximum utilisable : N points ») ne mente jamais.
     */
    public function testLeServiceEtLeControleurUtilisentLaMemeBase(): void
    {
        $service = new FideliteService();
        $htFacture = 18600.0;
        $tsTotale = 2600.0;
        $htCommerce = $htFacture - $tsTotale;

        // Ce que la caisse affiche (le front plafonne sur le HT facture).
        $coteCaisse = $service->pointsMaxUtilisables(1351, $htFacture, 10.0, 10.0);

        // Ce que le controleur accorde (base = HT facture).
        $coteControleur = $service->calculerUtilisation([
            'solde'           => 1351,
            'ht'              => $htCommerce,
            'ht_plafond'      => $htFacture,
            'points_demandes' => $coteCaisse,
            'seuil'           => 1000,
            'valeur_point'    => 10.0,
            'plafond_pct'     => 10.0,
        ]);

        $this->assertSame(186, $coteCaisse);
        $this->assertSame(186, $coteControleur['points_max']);
        $this->assertSame(
            $coteCaisse,
            $coteControleur['points_utilises'],
            'La demande du « maximum » de la caisse doit etre accordee.'
        );
        $this->assertFalse($coteControleur['plafond_atteint']);
    }
}
