<?php

namespace Tests\Integration;

use App\Core\Database;
use App\Models\Category;
use App\Models\Client;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleDetail;
use App\Services\AnalyticsService;
use PHPUnit\Framework\TestCase;

/**
 * Égalité entre le NOUVEAU chemin (`AnalyticsService`) et l'ANCIEN chemin
 * (le code PHP de `PageController::analytics()`, reimplémenté ici).
 *
 * ⚠️ C'est le test qui définit le « correct » : si le service et l'ancien
 * chemin divergent, c'est l'ancien chemin qui fait référence — sauf si le
 * test le déclare explicitement (voir `testCategorieDuneAutreBoutique`).
 *
 * Le test d'égalité s'écrit AVANT le correctif, et compare les DEUX
 * implémentations sur le MÊME jeu : « la ligne existe » ne prouve rien,
 * « les chiffres coïncident » non plus — « les chiffres coïncident, ligne
 * par ligne » oui.
 *
 * Base : `pos_systeme_test` (cf. `phpunit.xml`). Jamais `pos_system`.
 */
class AnalyticsServiceEquivalenceTest extends TestCase
{
    private static $pdo;
    private $shopId;
    private $otherShopId;
    private $categoryId;
    private $otherCategoryId;
    private $createdProductIds = [];
    private $createdClientIds = [];
    private $createdSaleIds = [];
    private $vendeurId;

    public static function setUpBeforeClass(): void
    {
        self::$pdo = Database::getInstance()->getConnection();
    }

    protected function setUp(): void
    {
        self::$pdo->prepare(
            'INSERT INTO shops (nom, code, actif) VALUES (?, ?, 1)'
        )->execute(['Boutique Analytics', 'ANA' . strtoupper(bin2hex(random_bytes(3)))]);
        $this->shopId = (int) self::$pdo->lastInsertId();

        self::$pdo->prepare(
            'INSERT INTO shops (nom, code, actif) VALUES (?, ?, 1)'
        )->execute(['Boutique Analytics Autre', 'ANAO' . strtoupper(bin2hex(random_bytes(3)))]);
        $this->otherShopId = (int) self::$pdo->lastInsertId();

        self::$pdo->prepare(
            'INSERT INTO categories (category, shop_id) VALUES (?, ?)'
        )->execute(['CatAnalytics', $this->shopId]);
        $this->categoryId = (int) self::$pdo->lastInsertId();

        self::$pdo->prepare(
            'INSERT INTO categories (category, shop_id) VALUES (?, ?)'
        )->execute(['CatAnalyticsAutre', $this->otherShopId]);
        $this->otherCategoryId = (int) self::$pdo->lastInsertId();

        // Un VRAI vendeur : `ventes.vendeur_id` peut être NULL (vendeur
        // supprimé), et l'ancien chemin indexait alors le classement par
        // `null` — une clé que le service ne peut pas reconstruire à
        // l'identique. Le test porte donc sur un vendeur nommé.
        self::$pdo->prepare(
            'INSERT INTO utilisateurs (nom_utilisateur, mot_de_passe, nom_complet, role, shop_id, actif, acces_caisse)
             VALUES (?, "x", ?, "vendeur", ?, 1, 1)'
        )->execute([
            'ANAV_' . strtoupper(bin2hex(random_bytes(4))),
            'Vendeur Analytics',
            $this->shopId,
        ]);
        $this->vendeurId = (int) self::$pdo->lastInsertId();
    }

    protected function tearDown(): void
    {
        if ($this->createdSaleIds) {
            $ids = implode(',', array_map('intval', $this->createdSaleIds));
            self::$pdo->exec("DELETE FROM details_vente WHERE vente_id IN ($ids)");
            self::$pdo->exec("DELETE FROM ventes WHERE id IN ($ids)");
        }
        if ($this->createdProductIds) {
            $ids = implode(',', array_map('intval', $this->createdProductIds));
            self::$pdo->exec("DELETE FROM produits WHERE id IN ($ids)");
        }
        if ($this->createdClientIds) {
            $ids = implode(',', array_map('intval', $this->createdClientIds));
            self::$pdo->exec("DELETE FROM clients WHERE id IN ($ids)");
        }
        self::$pdo->exec('DELETE FROM categories WHERE id IN ('
            . (int) $this->categoryId . ', ' . (int) $this->otherCategoryId . ')');
        self::$pdo->exec('DELETE FROM utilisateurs WHERE id = ' . (int) $this->vendeurId);
        self::$pdo->exec('DELETE FROM shops WHERE id IN ('
            . (int) $this->shopId . ', ' . (int) $this->otherShopId . ')');
    }

    /**
     * Crée un produit de la boutique courante.
     */
    private function creerProduit(string $nom, float $prix, float $stock, float $seuil, ?int $categoryId = null): int
    {
        $code = 'ANAP_' . strtoupper(bin2hex(random_bytes(6)));
        self::$pdo->prepare(
            'INSERT INTO produits (code_barres, nom, category_id, shop_id, prix, stock, stock_minimum, product_type, remise_type, remise_value, taxe_specifique_type, taxe_specifique_value, available_stock)
             VALUES (?, ?, ?, ?, ?, ?, ?, "unite", "%", 0, "%", 0, ?)'
        )->execute([
            $code,
            $nom,
            $categoryId ?? $this->categoryId,
            $this->shopId,
            $prix,
            $stock,
            $seuil,
            $stock,
        ]);
        $id = (int) self::$pdo->lastInsertId();
        $this->createdProductIds[] = $id;

        return $id;
    }

    /**
     * Crée un client de la boutique courante.
     */
    private function creerClient(string $nom): int
    {
        $numero = '09' . str_pad((string) random_int(1000000, 9999999), 8, '0', STR_PAD_LEFT);
        self::$pdo->prepare(
            'INSERT INTO clients (numero, nom_client, code_client, type_client_id, shop_id)
             VALUES (?, ?, ?, 1, ?)'
        )->execute([$numero, $nom, 'CLI-' . strtoupper(bin2hex(random_bytes(4))), $this->shopId]);
        $id = (int) self::$pdo->lastInsertId();
        $this->createdClientIds[] = $id;

        return $id;
    }

    /**
     * Crée une vente avec ses lignes de détail.
     *
     * @param array<int, array{produit_id: int, qte: int, prix: float}> $lignes
     */
    private function creerVente(array $lignes, string $date, ?int $clientId = null, ?string $service = null): int
    {
        $ht = 0.0;
        foreach ($lignes as $l) {
            $ht += $l['qte'] * $l['prix'];
        }
        $ht = round($ht, 2);

        self::$pdo->prepare(
            'INSERT INTO ventes (numero_facture, invoice_type, est_hotel, sous_total_ht, tva, total, payments,
                    vendeur_id, shop_id, date, client_id, type_vente, service, store_isf)
             VALUES (?, "FV", 0, ?, 0, ?, NULL, ?, ?, ?, ?, "product", ?, "ISF-TEST")'
        )->execute([
            'ANA-' . strtoupper(bin2hex(random_bytes(6))),
            $ht,
            $ht,
            $this->vendeurId,
            $this->shopId,
            $date,
            $clientId,
            $service,
        ]);
        $venteId = (int) self::$pdo->lastInsertId();
        $this->createdSaleIds[] = $venteId;

        foreach ($lignes as $l) {
            self::$pdo->prepare(
                'INSERT INTO details_vente (vente_id, ligne_type, libelle, produit_id, quantite, prix,
                        remise_type, remise_value, taxe_specifique_type, taxe_specifique_value, tax_rate, tax_etiquette, tax_groupe)
                 VALUES (?, "produit", NULL, ?, ?, ?, "%", 0, "%", 0, 0, "A", "Groupe A")'
            )->execute([$venteId, $l['produit_id'], $l['qte'], $l['prix']]);
        }

        return $venteId;
    }

    /**
     * L'ANCIEN CHEMIN — réimplémentation fidèle de
     * `PageController::analytics()` (HEAD).
     *
     * ⚠️ Cette méthode est la RÉFÉRENCE : elle encode ce que la page
     * affichait avant le correctif. Ne la modifie que si la décision
     *concernée le justifie explicitement.
     */
    private function ancienChemin(?int $shopId): array
    {
        $sale = new Sale();
        $detail = new SaleDetail();
        $product = new Product();
        $cat = new Category();
        $clientModel = new Client();

        $ventes = $sale->getAllSales($shopId);
        $produits = $product->getAll($shopId);
        $categories = $cat->all($shopId);
        $clients = $clientModel->getAll($shopId);

        $categoryNames = [];
        foreach ($categories as $c) {
            $categoryNames[$c['id']] = $c['category'];
        }
        $catParProduit = [];
        foreach ($produits as $p) {
            $catParProduit[$p['id']] = $p['category_id'];
        }

        $stats = ['total' => 0.0, 'count' => 0];
        $byDay = [];
        $byMonth = [];
        $byHour = [];
        $bySeller = [];
        $clientSales = [];
        $recharge = ['products' => 0.0, 'recharges' => 0.0];

        foreach ($ventes as $v) {
            $ts = strtotime($v['date']);
            $d = date('Y-m-d', $ts);
            $mo = date('Y-m', $ts);
            $h = (int) date('H', $ts);
            $total = (float) $v['total'];
            $stats['total'] += $total;
            $stats['count']++;
            if (!empty($v['service'])) {
                $recharge['recharges'] += $total;
            } else {
                $recharge['products'] += $total;
            }
            $byDay[$d] = ($byDay[$d] ?? 0) + $total;
            $byMonth[$mo] = ($byMonth[$mo] ?? 0) + $total;
            $byHour[$h] = ($byHour[$h] ?? 0) + $total;
            $sid = $v['vendeur_id'];
            if (!isset($bySeller[$sid])) {
                $bySeller[$sid] = ['total' => 0.0, 'count' => 0];
            }
            $bySeller[$sid]['total'] += $total;
            $bySeller[$sid]['count']++;
            if ($v['client_id']) {
                $clientSales[$v['client_id']] = ($clientSales[$v['client_id']] ?? 0) + $total;
            }
        }

        $prodAgg = [];
        $catAgg = [];
        foreach ($ventes as $v) {
            foreach ($detail->getBySaleId($v['id']) as $d) {
                $pid = $d['produit_id'];
                $qte = (float) $d['quantite'];
                $ca = (float) $d['prix'] * $qte;
                $nomCat = $categoryNames[$catParProduit[$pid] ?? 0] ?? 'Non catégorisé';
                if (!isset($prodAgg[$pid])) {
                    $prodAgg[$pid] = ['qty' => 0.0, 'revenue' => 0.0];
                }
                $prodAgg[$pid]['qty'] += $qte;
                $prodAgg[$pid]['revenue'] += $ca;
                $catAgg[$nomCat] = ($catAgg[$nomCat] ?? 0) + $ca;
            }
        }
        uasort($prodAgg, fn ($a, $b) => $b['revenue'] <=> $a['revenue']);
        uasort($bySeller, fn ($a, $b) => $b['total'] <=> $a['total']);
        arsort($clientSales);

        $stockAlertes = array_filter($produits, fn ($p) => $p['stock'] <= $p['stock_minimum']);
        $stockOut = count(array_filter($produits, fn ($p) => (int) $p['stock'] === 0));

        return [
            'stats' => $stats,
            'ventes' => $ventes,
            'recharge' => $recharge,
            'byDay' => $byDay,
            'byMonth' => $byMonth,
            'byHour' => $byHour,
            'bySeller' => $bySeller,
            'clientSales' => $clientSales,
            'prodAgg' => $prodAgg,
            'catAgg' => $catAgg,
            'nbClients' => count($clients),
            'alertes' => count($stockAlertes),
            'ruptures' => $stockOut,
        ];
    }

    /**
     * Le service doit rendre EXACTEMENT les mêmes chiffres que l'ancien
     * chemin, sur un jeu de ventes et de produits réaliste.
     */
    public function testServiceEtAncienCheminCoincident(): void
    {
        $p1 = $this->creerProduit('Produit Alpha', 1000.0, 50.0, 5.0);
        $p2 = $this->creerProduit('Produit Beta', 2500.0, 3.0, 5.0);
        $p3 = $this->creerProduit('Produit Gamma', 500.0, 0.0, 5.0);
        $p4 = $this->creerProduit('Produit Delta', 150.0, 80.0, 5.0);

        $c1 = $this->creerClient('Client Un');
        $c2 = $this->creerClient('Client Deux');

        $jour1 = date('Y-m-d', strtotime('-10 days')) . ' 09:15:00';
        $jour2 = date('Y-m-d', strtotime('-3 days')) . ' 14:45:00';
        $jour3 = date('Y-m-d', strtotime('-1 day')) . ' 18:30:00';

        $this->creerVente([
            ['produit_id' => $p1, 'qte' => 2, 'prix' => 1000.0],
            ['produit_id' => $p2, 'qte' => 1, 'prix' => 2500.0],
        ], $jour1, $c1);

        $this->creerVente([
            ['produit_id' => $p3, 'qte' => 3, 'prix' => 500.0],
        ], $jour2, $c2, 'Electricite');

        $this->creerVente([
            ['produit_id' => $p4, 'qte' => 7, 'prix' => 150.0],
            ['produit_id' => $p1, 'qte' => 1, 'prix' => 1000.0],
        ], $jour3, $c1);

        $ancien = $this->ancienChemin($this->shopId);
        $ventesAnciens = $ancien['ventes'];
        $service = new AnalyticsService();

        // ── KPI ───────────────────────────────────────────────────────
        $kpis = $service->getKpis($this->shopId);
        $this->assertEqualsWithDelta(
            $ancien['stats']['total'],
            $kpis['total'],
            0.01,
            'Le CA total doit être identique'
        );
        $this->assertEquals($ancien['stats']['count'], $kpis['count'], 'Le nombre de ventes doit être identique');

        // Le CA du mois (affiché dans le KPI « Ce mois »).
        $moisAttendu = 0.0;
        $nbMois = 0;
        foreach ($ventesAnciens as $v) {
            if (date('Y-m', strtotime($v['date'])) === date('Y-m')) {
                $moisAttendu += (float) $v['total'];
                $nbMois++;
            }
        }
        $this->assertEqualsWithDelta(
            $moisAttendu,
            $kpis['mois']['total'],
            0.01,
            'Le CA du mois doit être identique'
        );
        $this->assertEquals($nbMois, $kpis['mois']['count'], 'Le nombre de ventes du mois doit être identique');

        $this->assertEqualsWithDelta(
            $ancien['recharge']['recharges'],
            $kpis['recharges'],
            0.01,
            'Le CA des recharges doit être identique'
        );
        $this->assertEqualsWithDelta(
            $ancien['recharge']['products'],
            $kpis['produits'],
            0.01,
            'Le CA des produits doit être identique'
        );

        // ── Séries ────────────────────────────────────────────────────
        $series = $service->getSalesSeries($this->shopId);

        // ⚠️ La comparaison porte sur le CONTENU des mapps, pas sur
        // l'ORDRE de leurs clés : l'ancien chemin héritait l'ordre
        // `date DESC` de `getAllSales()`, le service rend l'ordre
        // croissant. La vue relit ces mapps par CLÉ
        // (`$salesByDay[$jour] ?? 0`), donc l'ordre n'a aucun effet
        // affiché — mais l'ordre croissant du service est une propriété
        // desirable, on la vérifie donc explicitement.
        $this->assertMemeContenu(
            $ancien['byDay'],
            $series['parJour'],
            'La série journalière doit avoir les mêmes valeurs'
        );
        $this->assertMemeContenu(
            $ancien['byMonth'],
            $series['parMois'],
            'La série mensuelle doit avoir les mêmes valeurs'
        );

        $joursService = array_keys($series['parJour']);
        $joursTries = $joursService;
        sort($joursTries);
        $this->assertSame(
            $joursTries,
            $joursService,
            'La série journalière doit être rendue dans l\'ordre chronologique'
        );

        // Les heures : l'ancien chemin n'a que les heures vendues, le
        // service rend les 24 points (une heure sans vente vaut 0).
        foreach ($ancien['byHour'] as $h => $t) {
            $this->assertEqualsWithDelta($t, $series['parHeure'][$h] ?? 0, 0.01, "Heure $h");
        }
        $this->assertCount(24, $series['parHeure'], 'La série horaire doit avoir 24 points');

        // ── Classements ───────────────────────────────────────────────
        $rankings = $service->getRankings($this->shopId);

        $ancienVendeurs = array_map(fn ($s) => $s['total'], $ancien['bySeller']);
        $this->assertCount(count($ancienVendeurs), $rankings['vendeurs'], 'Le nombre de vendeurs doit correspondre');
        foreach ($ancienVendeurs as $sid => $t) {
            $trouve = null;
            foreach ($rankings['vendeurs'] as $v) {
                if ($v['id'] === $sid) {
                    $trouve = $v;
                    break;
                }
            }
            $this->assertNotNull($trouve, "Vendeur $sid absent du classement");
            $this->assertEqualsWithDelta($t, $trouve['total'], 0.01, "Vendeur $sid");
        }

        $this->assertCount(count($ancien['clientSales']), $rankings['clients'], 'Le nombre de clients doit correspondre');
        foreach ($ancien['clientSales'] as $cid => $t) {
            $trouve = null;
            foreach ($rankings['clients'] as $c) {
                if ($c['id'] === $cid) {
                    $trouve = $c;
                    break;
                }
            }
            $this->assertNotNull($trouve, "Client $cid absent du classement");
            $this->assertEqualsWithDelta($t, $trouve['total'], 0.01, "Client $cid");
        }

        // Le top 10 produits : mêmes produits, mêmes quantités, mêmes CA.
        $ancienTop = array_slice($ancien['prodAgg'], 0, 10, true);
        $this->assertCount(count($ancienTop), $rankings['produits'], 'Le top produits doit avoir le même nombre de lignes');
        foreach ($ancienTop as $pid => $p) {
            $trouve = null;
            foreach ($rankings['produits'] as $np) {
                if ($np['id'] === (int) $pid) {
                    $trouve = $np;
                    break;
                }
            }
            $this->assertNotNull($trouve, "Produit $pid absent du top");
            $this->assertEqualsWithDelta($p['qty'], $trouve['qte'], 0.01, "Produit $pid : quantité");
            $this->assertEqualsWithDelta($p['revenue'], $trouve['ca'], 0.01, "Produit $pid : CA");
        }

        // Les catégories : mêmes CA par nom de catégorie.
        $this->assertSame($ancien['catAgg'], $rankings['categories'], 'Le CA par catégorie doit être identique');

        // ── Stock ─────────────────────────────────────────────────────
        $alertes = $service->getStockAlerts($this->shopId);
        $this->assertEquals($ancien['alertes'], $alertes['alertes'], 'Le nombre d\'alertes de stock doit être identique');
        $this->assertEquals($ancien['ruptures'], $alertes['ruptures'], 'Le nombre de ruptures doit être identique');
        $this->assertLessThanOrEqual(5, count($alertes['top']), 'La liste des alertes est bornée à 5');

        // ── Clients ───────────────────────────────────────────────────
        $this->assertEquals(
            $ancien['nbClients'],
            $service->countClients($this->shopId),
            'Le nombre de clients doit être identique'
        );
    }

    /**
     * Un `super_admin` n'a PAS de boutique en session : le service doit
     * agréger TOUTES les boutiques.
     *
     * ⚠️ Le piège : `(int) null` valant 0, un filtre `shop_id = 0` ne
     * matche aucune ligne et afficherait 0 au lieu du total.
     */
    public function testSuperAdminAgregeToutesLesBoutiques(): void
    {
        $produit = $this->creerProduit('Produit Partage', 1000.0, 10.0, 5.0);
        $this->creerVente(
            [['produit_id' => $produit, 'qte' => 1, 'prix' => 1000.0]],
            date('Y-m-d', strtotime('-2 days')) . ' 10:00:00'
        );

        $service = new AnalyticsService();

        $kpisBoutique = $service->getKpis($this->shopId);
        $kpisToutes = $service->getKpis(null);

        $this->assertGreaterThan(
            0,
            $kpisToutes['total'],
            'Sans filtre boutique, le CA agrégé ne doit pas être nul'
        );
        $this->assertGreaterThanOrEqual(
            $kpisBoutique['total'],
            $kpisToutes['total'],
            'L\'agrégat toutes boutiques doit être >= celui d\'une boutique'
        );

        // Le filtre `shop_id = 0` ne doit pas être confondu avec « pas de filtre ».
        $kpisZero = $service->getKpis(0);
        $this->assertEquals(
            $kpisToutes['total'],
            $kpisZero['total'],
            'shop_id = 0 doit être traité comme « aucune restriction »'
        );
    }

    /**
     * Le PIÈGE B : un produit dont la catégorie appartient à une AUTRE
     * boutique.
     *
     * L'ancien chemin affiche « Non catégorisé » (il ne lit que les
     * catégories de la boutique affichée) ; le nouveau chemin affiche la
     * VRAIE catégorie (la jointure ne filtre pas la boutique).
     *
     * C'est une CORRECTION, pas une divergence : le test le déclare.
     */
    public function testCategorieDuneAutreBoutique(): void
    {
        $produit = $this->creerProduit(
            'Produit Categorie Etrangere',
            1000.0,
            10.0,
            5.0,
            $this->otherCategoryId
        );
        $this->creerVente(
            [['produit_id' => $produit, 'qte' => 2, 'prix' => 1000.0]],
            date('Y-m-d', strtotime('-1 day')) . ' 11:00:00'
        );

        $ancien = $this->ancienChemin($this->shopId);
        $service = new AnalyticsService();
        $rankings = $service->getRankings($this->shopId);

        // L'ancien chemin classe ce CA dans « Non catégorisé ».
        $this->assertArrayHasKey(
            'Non catégorisé',
            $ancien['catAgg'],
            'L\'ancien chemin doit classer ce produit en « Non catégorisé »'
        );

        // Le nouveau chemin affiche la vraie catégorie.
        $this->assertArrayHasKey(
            'CatAnalyticsAutre',
            $rankings['categories'],
            'Le nouveau chemin doit afficher la vraie catégorie'
        );
        $this->assertArrayNotHasKey(
            'Non catégorisé',
            $rankings['categories'],
            'Le nouveau chemin ne doit plus produire de « Non catégorisé » pour ce cas'
        );

        // Le CA total reste identique : seule la ventilation change.
        $this->assertEqualsWithDelta(
            $ancien['catAgg']['Non catégorisé'],
            $rankings['categories']['CatAnalyticsAutre'],
            0.01,
            'Le CA doit être le même, ventilé dans la bonne catégorie'
        );
    }

    /**
     * Compare deux tableaux associatifs par leur CONTENU, pas par l'ordre
     * de leurs clés.
     *
     * ⚠️ Indispensable : l'ancien chemin héritait l'ordre `date DESC` de
     * `getAllSales()`, le service rend l'ordre croissant. La vue relit ces
     * mapps par CLÉ, donc l'ordre n'a aucun effet affiché.
     */
    private function assertMemeContenu(array $attendu, array $obtenu, string $message): void
    {
        $this->assertEqualsCanonicalizing($attendu, $obtenu, $message);
    }

    /**
     * La période borne les classements (décision D1).
     */
    public function testLaPeriodeBorneLesClassements(): void
    {
        $produit = $this->creerProduit('Produit Ancien', 1000.0, 10.0, 5.0);
        $this->creerVente(
            [['produit_id' => $produit, 'qte' => 1, 'prix' => 1000.0]],
            '2020-01-15 10:00:00'
        );

        $service = new AnalyticsService();

        $sansBorne = $service->getRankings($this->shopId);
        $this->assertNotEmpty(
            $sansBorne['produits'],
            'Sans borne, le produit ancient doit apparaître'
        );

        $borne = $service->getRankings($this->shopId, date('Y-m-d', strtotime('-1 year')));
        foreach ($borne['produits'] as $p) {
            $this->assertNotSame(
                $produit,
                $p['id'],
                'Un produit hors période ne doit pas apparaître dans le top borné'
            );
        }
    }
}
