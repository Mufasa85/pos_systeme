<?php
/**
 * Rend la vue /analytics et affiche le bloc <script> Chart.js TEL QU'IL
 * EST ÉMIS — pour voir une erreur de syntaxe qui tuerait les 6 graphiques.
 */
require_once dirname(__DIR__) . '/vendor/autoload.php';
require_once dirname(__DIR__) . '/config/config.php';

use App\Services\AnalyticsService;

// ⚠️ Les avertissements PHP doivent être VISIBLES : un notice émis à
// l'intérieur du bloc <script> casse la syntaxe JS et tue TOUS les
// graphiques, sans qu'aucune erreur n'apparaisse dans la page.
ini_set('display_errors', '1');
error_reporting(E_ALL);

$shopId = 1;
$analytics = new AnalyticsService();

$classementsDepuis = date('Y-m-01', strtotime('-11 months'));
$kpis = $analytics->getKpis($shopId);
$series = $analytics->getSalesSeries($shopId);
$rankings = $analytics->getRankings($shopId, $classementsDepuis);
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

$topProducts = [];
foreach ($rankings['produits'] as $p) {
    $topProducts[] = ['id' => $p['id'], 'name' => $p['nom'], 'qty' => $p['qte'], 'revenue' => $p['ca']];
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
    $stockAlerts[] = ['id' => $a['id'], 'nom' => $a['nom'], 'stock' => $a['stock'], 'stock_minimum' => $a['seuil'], 'total_stock' => $a['stock']];
}

$data = [
    'stats' => ['month' => ['total' => $kpis['mois']['total'], 'count' => $kpis['mois']['count']], 'all_time' => ['total' => $kpis['total'], 'count' => $kpis['count']]],
    'salesByDay' => $series['parJour'],
    'salesByMonth' => $series['parMois'],
    'salesByHour' => $series['parHeure'],
    'topSellers' => $topSellers,
    'topProducts' => $topProducts,
    'topClients' => $topClients,
    'topClientsNames' => $topClientsNames,
    'revenueByCategory' => $revenueByCategory,
    'rechargeVsProducts' => $rechargeVsProducts,
    'classementsPeriode' => '12 derniers mois',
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
    'averageBasket' => $kpis['count'] > 0 ? $kpis['total'] / $kpis['count'] : 0,
    'averageDailySales' => 0,
    'bestDayLabel' => '-',
    'bestDayAmount' => 0,
    'bestSellerName' => $topSellers ? $topSellers[0]['nom'] : '-',
    'bestSellerAmount' => $topSellers ? $topSellers[0]['total'] : 0,
    'bestProductName' => $topProducts ? $topProducts[0]['name'] : '-',
    'bestProductRevenue' => $topProducts ? $topProducts[0]['revenue'] : 0,
    'activeClients' => $kpis['clients'],
    'totalClients' => $totalClients,
    'customerRate' => 0,
    'stockAlerts' => $stockAlerts,
    'stockAlertsTotal' => $stock['alertes'],
    'stockOut' => $stock['ruptures'],
    'shops' => [],
    'page' => 'analytics',
];

extract($data);
ob_start();
require dirname(__DIR__) . '/app/views/analytics.php';
$html = (string) ob_get_clean();

file_put_contents(dirname(__DIR__) . '/analytics_rendered.html', $html);

echo "=== TAILLE HTML : " . strlen($html) . " octets\n\n";

// Les lignes du bloc <script> qui contiennent du PHP interpolé.
echo "=== CE QUE LE JS REÇOIT ===\n";
foreach ([
    'dailyLabels', 'dailyValues', 'monthlyLabels', 'monthlyValues',
    'hourlyLabels', 'hourlyValues', 'categoryLabels', 'categoryValues',
    'sellerLabels', 'sellerValues', 'rechargeValues',
] as $var) {
    $v = $$var;
    printf("  %-16s %s\n", $var, $v === false ? '<<< json_encode A ÉCHOUÉ (false) >>>' : substr($v, 0, 90));
}

echo "\n=== AVERTISSEMENTS PHP DANS LE HTML ===\n";
$nb = preg_match_all('/(Warning|Notice|Deprecated|Fatal error)[^<]{0,160}/i', $html, $m);
if ($nb === 0) {
    echo "  aucun\n";
} else {
    foreach (array_slice($m[0], 0, 10) as $w) {
        echo '  ' . trim($w) . "\n";
    }
}

echo "\n=== EXTRAIT DU BLOC SCRIPT (lignes Chart) ===\n";
foreach (explode("\n", $html) as $n => $ligne) {
    if (str_contains($ligne, 'data: {') || str_contains($ligne, 'labels:')) {
        echo '  ' . trim(substr($ligne, 0, 150)) . "\n";
    }
}
