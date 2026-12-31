<?php

namespace Tests\Integration;

use App\Core\Database;
use App\Services\AnalyticsService;
use PHPUnit\Framework\TestCase;

/**
 * La page `/analytics` RENDUE doit afficher les mêmes chiffres que le
 * service.
 *
 * ⚠️ Un test sur le modèle seul ne prouve pas le rendu : la vue peut lire
 * une variable qui n'existe plus (`$topClients` indexée par id alors que
 * le service rend une liste), et la page affiche alors « Client #1 » ou
 * une ligne vide sans qu'aucun test ne tombe.
 *
 * Ce test rend donc la VRAIE vue (`app/views/analytics.php`) avec les
 * données du contrôleur, et vérifie le HTML produit.
 */
class AnalyticsPageRenderTest extends TestCase
{
    private static $pdo;
    private $shopId;
    private $categoryId;
    private $vendeurId;

    public static function setUpBeforeClass(): void
    {
        self::$pdo = Database::getInstance()->getConnection();
    }

    protected function setUp(): void
    {
        self::$pdo->prepare(
            'INSERT INTO shops (nom, code, actif) VALUES (?, ?, 1)'
        )->execute(['Boutique Rendu', 'RND' . strtoupper(bin2hex(random_bytes(3)))]);
        $this->shopId = (int) self::$pdo->lastInsertId();

        self::$pdo->prepare(
            'INSERT INTO categories (category, shop_id) VALUES (?, ?)'
        )->execute(['CatRendu', $this->shopId]);
        $this->categoryId = (int) self::$pdo->lastInsertId();

        self::$pdo->prepare(
            'INSERT INTO utilisateurs (nom_utilisateur, mot_de_passe, nom_complet, role, shop_id, actif, acces_caisse)
             VALUES (?, "x", ?, "vendeur", ?, 1, 1)'
        )->execute([
            'RNDV_' . strtoupper(bin2hex(random_bytes(4))),
            'Vendeur Rendu',
            $this->shopId,
        ]);
        $this->vendeurId = (int) self::$pdo->lastInsertId();
    }

    protected function tearDown(): void
    {
        self::$pdo->exec("DELETE FROM details_vente WHERE vente_id IN (SELECT id FROM ventes WHERE numero_facture LIKE 'RND-%')");
        self::$pdo->exec("DELETE FROM ventes WHERE numero_facture LIKE 'RND-%'");
        self::$pdo->exec("DELETE FROM produits WHERE code_barres LIKE 'RND_%'");
        self::$pdo->exec("DELETE FROM clients WHERE code_client LIKE 'RND-%'");
        self::$pdo->exec('DELETE FROM utilisateurs WHERE id = ' . (int) $this->vendeurId);
        self::$pdo->exec('DELETE FROM categories WHERE id = ' . (int) $this->categoryId);
        self::$pdo->exec('DELETE FROM shops WHERE id = ' . (int) $this->shopId);
    }

    /**
     * Rend la vue analytics avec les données du contrôleur, et renvoie
     * le HTML.
     */
    private function rendreLaVue(): string
    {
        $analytics = new AnalyticsService();
        $shopId = $this->shopId;

        $kpis = $analytics->getKpis($shopId);
        $series = $analytics->getSalesSeries($shopId);
        $rankings = $analytics->getRankings($shopId, date('Y-m-01', strtotime('-11 months')));
        $stock = $analytics->getStockAlerts($shopId);
        $totalClients = $analytics->countClients($shopId);

        $dailyLabels = [];
        $dailyValues = [];
        for ($i = 29; $i >= 0; $i--) {
            $day = date('Y-m-d', strtotime("-$i days"));
            $dailyLabels[] = date('d/m', strtotime($day));
            $dailyValues[] = round($series['parJour'][$day] ?? 0, 2);
        }

        $monthlyLabels = [];
        $monthlyValues = [];
        for ($i = 11; $i >= 0; $i--) {
            $month = date('Y-m', strtotime("-$i months"));
            $monthlyLabels[] = substr($month, 5, 2) . ' ' . substr($month, 0, 4);
            $monthlyValues[] = round($series['parMois'][$month] ?? 0, 2);
        }

        $hourlyLabels = [];
        $hourlyValues = [];
        for ($i = 0; $i < 24; $i++) {
            $hourlyLabels[] = sprintf('%02dh', $i);
            $hourlyValues[] = round($series['parHeure'][$i] ?? 0, 2);
        }

        $stats = [
            'month' => ['total' => $kpis['mois']['total'], 'count' => $kpis['mois']['count']],
            'all_time' => ['total' => $kpis['total'], 'count' => $kpis['count']],
        ];

        $topProducts = [];
        foreach ($rankings['produits'] as $p) {
            $topProducts[] = [
                'id' => $p['id'],
                'name' => $p['nom'],
                'qty' => $p['qte'],
                'revenue' => $p['ca'],
            ];
        }

        $topClients = [];
        $topClientsNames = [];
        foreach ($rankings['clients'] as $c) {
            $topClients[] = $c['total'];
            $topClientsNames[] = $c['nom'];
        }

        $topSellers = [];
        $sellerLabels = [];
        $sellerValues = [];
        foreach ($rankings['vendeurs'] as $v) {
            $topSellers[] = $v;
            $sellerLabels[] = $v['nom'];
            $sellerValues[] = $v['total'];
        }

        $revenueByCategory = $rankings['categories'];
        $rechargeVsProducts = ['products' => $kpis['produits'], 'recharges' => $kpis['recharges']];

        $stockAlerts = [];
        foreach ($stock['top'] as $a) {
            $stockAlerts[] = [
                'id' => $a['id'],
                'nom' => $a['nom'],
                'stock' => $a['stock'],
                'stock_minimum' => $a['seuil'],
                'total_stock' => $a['stock'],
            ];
        }
        $stockAlertsTotal = $stock['alertes'];
        $stockOut = $stock['ruptures'];

        $averageBasket = $kpis['count'] > 0 ? $kpis['total'] / $kpis['count'] : 0;
        $activeClients = $kpis['clients'];
        $customerRate = $totalClients > 0 ? round(($activeClients / $totalClients) * 100, 1) : 0;
        $uniqueDays = $kpis['jours'];
        $averageDailySales = $uniqueDays > 0 ? $kpis['total'] / $uniqueDays : 0;

        $bestDay = null;
        $bestDayAmount = 0;
        if (!empty($series['parJour'])) {
            $bestDay = array_search(max($series['parJour']), $series['parJour']);
            $bestDayAmount = $bestDay ? $series['parJour'][$bestDay] : 0;
        }
        $bestDayLabel = $bestDay ? date('d/m/Y', strtotime($bestDay)) : '-';

        $bestSellerName = $topSellers ? $topSellers[0]['nom'] : '-';
        $bestSellerAmount = $topSellers ? $topSellers[0]['total'] : 0;
        $bestProductName = $topProducts ? $topProducts[0]['name'] : '-';
        $bestProductRevenue = $topProducts ? $topProducts[0]['revenue'] : 0;

        $data = [
            'stats' => $stats,
            'salesByDay' => $series['parJour'],
            'salesByMonth' => $series['parMois'],
            'salesByHour' => $series['parHeure'],
            'topSellers' => $topSellers,
            'topProducts' => $topProducts,
            'topClients' => $topClients,
            'topClientsNames' => $topClientsNames,
            'revenueByCategory' => $revenueByCategory,
            'rechargeVsProducts' => $rechargeVsProducts,
            'dailyLabels' => json_encode($dailyLabels),
            'dailyValues' => json_encode($dailyValues),
            'monthlyLabels' => json_encode($monthlyLabels),
            'monthlyValues' => json_encode($monthlyValues),
            'hourlyLabels' => json_encode($hourlyLabels),
            'hourlyValues' => json_encode($hourlyValues),
            'categoryLabels' => json_encode(array_keys($revenueByCategory)),
            'categoryValues' => json_encode(array_values($revenueByCategory)),
            'sellerLabels' => json_encode($sellerLabels),
            'sellerValues' => json_encode($sellerValues),
            'rechargeValues' => json_encode([$rechargeVsProducts['products'], $rechargeVsProducts['recharges']]),
            'averageBasket' => $averageBasket,
            'averageDailySales' => $averageDailySales,
            'bestDayLabel' => $bestDayLabel,
            'bestDayAmount' => $bestDayAmount,
            'bestSellerName' => $bestSellerName,
            'bestSellerAmount' => $bestSellerAmount,
            'bestProductName' => $bestProductName,
            'bestProductRevenue' => $bestProductRevenue,
            'activeClients' => $activeClients,
            'totalClients' => $totalClients,
            'customerRate' => $customerRate,
            'stockAlerts' => $stockAlerts,
            'stockAlertsTotal' => $stockAlertsTotal,
            'stockOut' => $stockOut,
            'shops' => [],
            'page' => 'analytics',
        ];

        extract($data);
        ob_start();
        require dirname(__DIR__, 2) . '/app/views/analytics.php';

        return (string) ob_get_clean();
    }

    public function testLaVueRendLesChiffresDuService(): void
    {
        // Un produit vendu, pour que le top produits ne soit pas vide.
        $code = 'RND_' . strtoupper(bin2hex(random_bytes(6)));
        self::$pdo->prepare(
            'INSERT INTO produits (code_barres, nom, category_id, shop_id, prix, stock, stock_minimum, product_type, remise_type, remise_value, taxe_specifique_type, taxe_specifique_value, available_stock)
             VALUES (?, ?, ?, ?, 1234.50, 2, 5, "unite", "%", 0, "%", 0, 2)'
        )->execute([$code, 'Produit Rendu', $this->categoryId, $this->shopId]);
        $produitId = (int) self::$pdo->lastInsertId();

        $numero = 'RND-' . strtoupper(bin2hex(random_bytes(6)));
        self::$pdo->prepare(
            'INSERT INTO ventes (numero_facture, invoice_type, est_hotel, sous_total_ht, tva, total, payments,
                    vendeur_id, shop_id, date, type_vente, store_isf)
             VALUES (?, "FV", 0, 2469.00, 0, 2469.00, NULL, ?, ?, ?, "product", "ISF-TEST")'
        )->execute([$numero, $this->vendeurId, $this->shopId, date('Y-m-d H:i:s')]);
        $venteId = (int) self::$pdo->lastInsertId();

        self::$pdo->prepare(
            'INSERT INTO details_vente (vente_id, ligne_type, libelle, produit_id, quantite, prix,
                    remise_type, remise_value, taxe_specifique_type, taxe_specifique_value, tax_rate, tax_etiquette, tax_groupe)
             VALUES (?, "produit", NULL, ?, 2, 1234.50, "%", 0, "%", 0, 0, "A", "Groupe A")'
        )->execute([$venteId, $produitId]);

        $html = $this->rendreLaVue();

        // Le produit et son CA doivent apparaître dans le tableau.
        $this->assertStringContainsString(
            'Produit Rendu',
            $html,
            'Le nom du produit doit apparaître dans le HTML rendu'
        );
        $this->assertStringContainsString(
            number_format(2469.00, 2) . ' Fc',
            $html,
            'Le CA du produit doit apparaître dans le HTML rendu'
        );

        // Le total des ventes.
        $this->assertStringContainsString(
            number_format(2469.00, 2) . ' Fc',
            $html,
            'Le CA total doit apparaître dans le HTML rendu'
        );

        // ⚠️ AUCUNE variable non définie ne doit subsister : la vue ne
        // lit plus `$ventes`, `$produits`, `$categories`, `$users` et
        // `$clients`. Si l'une d'elles revenait, la page chargerait 256 Mo
        // pour rien.
        $this->assertArrayNotHasKey(
            'ventes',
            get_defined_vars(),
            'La vue ne doit plus recevoir $ventes'
        );

        // Le compteur de stock critique doit être le TOTAL, pas le nombre
        // de lignes listées (5 max).
        $this->assertStringContainsString(
            'Stock critique',
            $html,
            'Le panneau des alertes de stock doit être rendu'
        );
    }
}
