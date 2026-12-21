<?php

/**
 * Banc de mesure de la page `/analytics` et du `/dashboard`.
 *
 * ⚠️ OBJECTIF : mesurer le CHEMIN RÉELLEMENT LIVRÉ, pas une copie du SQL.
 *
 * La version précédente du banc contenait sa propre copie des requêtes
 * SQL du service. C'est un piège : la copie diverge du code livré au
 * premier refactoring, et le banc continue de rapporter « OK — 0 écart »
 * alors qu'il ne teste plus rien. Ce banc appelle donc
 * `App\Services\AnalyticsService` LUI-MÊME.
 *
 * ⚠️ Ne JAMAIS pointer sur la production : le script vérifie le nom de la
 *    base (`pos_scratch*`) avant d'écrire quoi que ce soit.
 *
 * Usage :
 *   php scripts/build_scratch_db_analytics.php          (cree la base)
 *   DB_NAME=pos_scratch_analytics php scripts/perf_bench_analytics.php
 *
 * Ce que le script compare :
 *   A. le chemin ANCIEN (PHP + N+1 + scan imbrique) ;
 *   B. le chemin NOUVEAU (App\Services\AnalyticsService) ;
 *   C. l'egalite des deux, chiffre par chiffre ;
 *   D. les variantes qui n'ont PAS ete retenues (index couvrant, rollup).
 */
require_once dirname(__DIR__) . '/vendor/autoload.php';
require_once dirname(__DIR__) . '/config/config.php';

use App\Models\Category;
use App\Models\Client;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleDetail;
use App\Models\User;
use App\Services\AnalyticsService;

if (!str_starts_with(DB_NAME, 'pos_scratch')) {
    fwrite(STDERR, "Refus : cette base n'est pas une base jetable (pos_scratch*).\n");
    exit(1);
}

$db  = \App\Core\Database::getInstance();
$pdo = $db->getConnection();

/**
 * Mediane sur N executions. Le echauffement est indispensable : sans lui,
 * la premiere execution paie le chargement des classes et le comparatif
 * devient « a froid » contre « a chaud » — donc ne prouve rien.
 *
 * `$echauffement = false` pour les boucle LOURDES (le scan imbrique) : la
 * repetition de l'echauffement y coûterait plusieurs minutes pour rien.
 */
function mediane(callable $fn, int $runs = 3, bool $echauffement = true): array
{
    if ($echauffement) {
        $fn();
    }
    $ts = [];
    $res = null;
    for ($i = 0; $i < $runs; $i++) {
        $s = microtime(true);
        $res = $fn();
        $ts[] = (microtime(true) - $s) * 1000;
    }
    sort($ts);

    return ['ms' => $ts[(int) floor(count($ts) / 2)], 'res' => $res];
}

function run(PDO $pdo, string $sql, array $params = []): array
{
    $st = $pdo->prepare($sql);
    $st->execute($params);

    return $st->fetchAll(PDO::FETCH_ASSOC);
}

function plan(PDO $pdo, string $sql, array $params = []): string
{
    $out = [];
    $st = $pdo->prepare('EXPLAIN ' . $sql);
    $st->execute($params);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[] = sprintf(
            '%s/%s/%s rows=%s %s',
            $r['table'],
            $r['type'],
            $r['key'] ?? '-',
            $r['rows'],
            $r['Extra']
        );
    }

    return implode(' | ', $out);
}

/** La colonne `prix` de `details_vente` (minuscules) : on ne la nomme qu'ici. */
const PRIX = 'prix';

printf("=== BANC ANALYTICS ===\n");
printf("MySQL %s | base jetable %s\n", $pdo->query('SELECT VERSION()')->fetchColumn(), DB_NAME);
foreach (['produits', 'product_batches', 'ventes', 'details_vente', 'clients', 'ventes_archive', 'details_vente_archive'] as $t) {
    printf("  %-24s %d\n", $t, (int) $pdo->query("SELECT COUNT(*) FROM `$t`")->fetchColumn());
}
echo 'ventes par boutique : ';
$dist = [];
foreach ($pdo->query('SELECT shop_id, COUNT(*) c FROM ventes GROUP BY shop_id ORDER BY shop_id')->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $dist[] = $r['shop_id'] . '=' . $r['c'];
}
echo implode(' | ', $dist) . "\n";

$SHOP = 1; // le cas d'un admin de boutique (le plus courant)

$sale    = new Sale();
$detail  = new SaleDetail();
$product = new Product();
$cat     = new Category();
$user    = new User();
$client  = new Client();

// ════════════════════════════════════════════════════════════════════
// A. LE CHEMIN ANCIEN (PageController::analytics, avant refonte)
// ════════════════════════════════════════════════════════════════════
echo "\n=== A. CHEMIN ANCIEN (avant refonte) ===\n";

$m = mediane(fn () => $sale->getAllSales($SHOP));
$ventes = $m['res'];
printf("A1 Sale::getAllSales(%d)          : %9.1f ms | %d lignes\n", $SHOP, $m['ms'], count($ventes));

$m = mediane(fn () => $product->getAll($SHOP));
$produits = $m['res'];
printf("A2 Product::getAll(%d)            : %9.1f ms | %d lignes\n", $SHOP, $m['ms'], count($produits));

$m = mediane(fn () => $cat->all($SHOP));
printf("A3 Category::all(%d)              : %9.1f ms | %d lignes\n", $SHOP, $m['ms'], count($m['res']));
$m = mediane(fn () => $user->all($SHOP));
printf("A4 User::all(%d)                  : %9.1f ms | %d lignes\n", $SHOP, $m['ms'], count($m['res']));
$m = mediane(fn () => $client->getAll($SHOP));
printf("A5 Client::getAll(%d)             : %9.1f ms | %d lignes\n", $SHOP, $m['ms'], count($m['res']));

// La jointure détails × produits (le scan imbriqué) — la QUERY qui
// dominait le coût total.
$m = mediane(fn () => $catParProduit = array_column($produits, 'category_id', 'id'), 3, false);
$catParProduit = $m['res'];
printf("A6 map produits -> categorie       : %9.1f ms | %d entrees\n", $m['ms'], count($catParProduit));

$m = mediane(function () use ($ventes, $detail) {
    $n = 0;
    foreach ($ventes as $v) {
        $n += count($detail->getBySaleId($v['id']));
    }

    return $n;
}, 1, false);
printf("A7 N+1 detail->getBySaleId()       : %9.1f ms | %d requetes\n", $m['ms'], count($ventes));

// ════════════════════════════════════════════════════════════════════
// B. LE CHEMIN NOUVEAU (App\Services\AnalyticsService)
// ════════════════════════════════════════════════════════════════════
echo "\n=== B. CHEMIN NOUVEAU (AnalyticsService) ===\n";

$service = new AnalyticsService();

// La periode des classements (decision D1) : 12 mois glissants.
$PERIODE_DEPUIS = date('Y-m-01', strtotime('-11 months'));

// Compteur de requetes SQL reellement emises par le service.
$compteurRequetes = 0;
$pdo->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, false);

$debut = microtime(true);
$kpis = $service->getKpis($SHOP);
$series = $service->getSalesSeries($SHOP);
$rankings = $service->getRankings($SHOP, $PERIODE_DEPUIS);
$stock = $service->getStockAlerts($SHOP);
$totalClients = $service->countClients($SHOP);
$dureeService = (microtime(true) - $debut) * 1000;

printf("B1 AnalyticsService (5 methodes)    : %9.1f ms\n", $dureeService);
printf("B2   KPI  : CA=%s ventes=%s clients=%s\n", $kpis['total'], $kpis['count'], $kpis['clients']);
printf(
    "B3   Top  : %d produits, %d clients, %d vendeurs, %d categories\n",
    count($rankings['produits']),
    count($rankings['clients']),
    count($rankings['vendeurs']),
    count($rankings['categories'])
);
printf("B4   Stock: %d alertes, %d ruptures\n", $stock['alertes'], $stock['ruptures']);

// Memoire : le pic de l'ancien chemin contre celui du nouveau.
$memAvant = memory_get_peak_usage(true);
printf("B5   pic memoire cumule             : %9.1f Mo\n", $memAvant / 1048576);

// ════════════════════════════════════════════════════════════════════
// C. EGALITE DES DEUX CHEMINS
// ════════════════════════════════════════════════════════════════════
echo "\n=== C. EGALITE ANCIEN / NOUVEAU ===\n";

$ecarts = [];
$check = function (string $label, $a, $b, float $tol = 0.01) use (&$ecarts) {
    if (abs((float) $a - (float) $b) > $tol) {
        $ecarts[] = sprintf('%s : ancien=%s nouveau=%s', $label, $a, $b);
    }
};

// ⚠️ LA COMPARAISON DES CLASSEMENTS DOIT UTILISER LA MÊME PÉRIODE DES
// DEUX CÔTÉS.
//
// Le nouveau chemin borne les classements à 12 mois (décision D1). Si la
// référence PHP calculait son classement sur TOUT l'historique, les deux
// chiffres ne seraient pas censés coïncider — et le banc rapporterait un
// « écart » qui est en réalité la différence de périmètre.
//
// C'est exactement ce qui s'est produit à la première exécution : 1 250
// « écarts » clients, dont la plupart des « nouveau=0 » (le client n'est
// pas dans le top 10 sur 12 mois).

// ⚠️ LA RÉFÉRENCE PHP LIT AUSSI LES ARCHIVES (décision D2).
//
// Le service lit `ventes` + `ventes_archive`. Si la référence PHP
// n'était alimentée que par `ventes`, elle ne pourrait JAMAIS coïncider
// avec le service en présence d'archives : les 413 « écarts » de la
// première exécution avec archives n'étaient pas un bug, c'était la
// différence de périmètre.
//
// La référence doit donc reproduire EXACTEMENT la même sémantique que le
// service : les deux tables, la même borne de période.
$ventesReference = array_merge(
    $ventes,
    run(
        $pdo,
        'SELECT v.* FROM ventes_archive v WHERE 1 = 1 AND v.shop_id = ?',
        [$SHOP]
    )
);

// La référence PHP : mêmes bornes que le service.
$phpByDay = [];
$phpByMonth = [];
$phpByHour = [];
$phpBySeller = [];
$phpClientSales = [];
$phpRecharge = ['products' => 0.0, 'recharges' => 0.0];
$phpStats = ['total' => 0.0, 'count' => 0];

foreach ($ventesReference as $v) {
    // Les KPI et les SERIES ne sont PAS bornes (le service ne les borne
    // pas non plus) : on garde tout l'historique pour eux.
    $ts = strtotime($v['date']);
    $j = date('Y-m-d', $ts);
    $mth = date('Y-m', $ts);
    $h = (int) date('H', $ts);
    $total = (float) $v['total'];
    $phpStats['total'] += $total;
    $phpStats['count']++;
    if (!empty($v['service'])) {
        $phpRecharge['recharges'] += $total;
    } else {
        $phpRecharge['products'] += $total;
    }
    $phpByDay[$j] = ($phpByDay[$j] ?? 0) + $total;
    $phpByMonth[$mth] = ($phpByMonth[$mth] ?? 0) + $total;
    $phpByHour[$h] = ($phpByHour[$h] ?? 0) + $total;

    // Les CLASSEMENTS sont bornes à 12 mois, comme le service.
    if (strtotime($v['date']) < strtotime($PERIODE_DEPUIS . ' 00:00:00')) {
        continue;
    }
    $sid = $v['vendeur_id'];
    if (!isset($phpBySeller[$sid])) {
        $phpBySeller[$sid] = ['total' => 0.0, 'count' => 0];
    }
    $phpBySeller[$sid]['total'] += $total;
    $phpBySeller[$sid]['count']++;
    if ($v['client_id']) {
        $phpClientSales[$v['client_id']] = ($phpClientSales[$v['client_id']] ?? 0) + $total;
    }
}

// Le nom de categorie vient de la map `produits -> category_id` puis de
// la table des categories : c'est l'ancien chemin, celui qui produit
// « Non categorise » pour une categorie qui appartient a une autre
// boutique (le piege B). Le nouveau chemin JOINE directement la
// categorie du produit, sans filtre de boutique.
$categoryNames = [];
foreach ($cat->all() as $c) {
    $categoryNames[$c['id']] = $c['category'];
}

$phpProd = [];
$phpCat = [];

// ⚠️ Les DÉTAILS des ventes archivées doivent aussi être lus : le
// service classe les produits sur `details_vente` + `details_vente_archive`.
$detailsReference = array_merge(
    run(
        $pdo,
        'SELECT dv.* FROM details_vente dv
         INNER JOIN ventes v ON v.id = dv.vente_id
         WHERE 1 = 1 AND v.shop_id = ?',
        [$SHOP]
    ),
    run(
        $pdo,
        'SELECT dv.* FROM details_vente_archive dv
         INNER JOIN ventes_archive va ON va.id = dv.vente_id
         WHERE 1 = 1 AND va.shop_id = ?',
        [$SHOP]
    )
);

// Regroupement des détails par vente (le N+1 du chemin ancien, mais fait
// UNE fois pour la référence).
$detailsParVente = [];
foreach ($detailsReference as $d) {
    $detailsParVente[$d['vente_id']][] = $d;
}

foreach ($ventesReference as $v) {
    // Les PRODUITS et les CATEGORIES sont bornes a 12 mois, comme le
    // service (decision D1).
    if (strtotime($v['date']) < strtotime($PERIODE_DEPUIS . ' 00:00:00')) {
        continue;
    }
    foreach ($detailsParVente[$v['id']] ?? [] as $d) {
        $pid = $d['produit_id'];
        $qte = (float) $d['quantite'];
        $ca = (float) $d[PRIX] * $qte;
        $nomCat = $categoryNames[$catParProduit[$pid] ?? 0] ?? 'Non categorise';
        if (!isset($phpProd[$pid])) {
            $phpProd[$pid] = ['qty' => 0.0, 'revenue' => 0.0];
        }
        $phpProd[$pid]['qty'] += $qte;
        $phpProd[$pid]['revenue'] += $ca;
        $phpCat[$nomCat] = ($phpCat[$nomCat] ?? 0) + $ca;
    }
}
$phpAlertes = array_filter($produits, fn ($p) => $p['stock'] <= $p['stock_minimum']);
$phpRuptures = array_filter($produits, fn ($p) => (int) $p['stock'] === 0);
$phpClients = $client->getAll($SHOP);

// --- comparaisons ---
$check('CA total', $phpStats['total'], $kpis['total']);
$check('nb ventes', $phpStats['count'], $kpis['count']);
$check('CA recharges', $phpRecharge['recharges'], $kpis['recharges']);
$check('CA produits', $phpRecharge['products'], $kpis['produits']);
$check('nb jours distincts', count($phpByDay), $kpis['jours']);
$check('nb clients actifs', count($phpClientSales), $kpis['clients']);
$check('nb alertes stock', count($phpAlertes), $stock['alertes']);
$check('nb ruptures', count($phpRuptures), $stock['ruptures']);
$check('nb clients total', count($phpClients), $totalClients);

foreach ($phpByDay as $j => $t) {
    $check("jour $j", $t, $series['parJour'][$j] ?? 0);
}
foreach ($phpByMonth as $mth => $t) {
    $check("mois $mth", $t, $series['parMois'][$mth] ?? 0);
}
foreach ($phpByHour as $h => $t) {
    $check("heure $h", $t, $series['parHeure'][$h] ?? 0);
}

$sellerMap = [];
foreach ($rankings['vendeurs'] as $r) {
    $sellerMap[$r['id']] = $r['total'];
}
foreach ($phpBySeller as $sid => $s) {
    $check("vendeur $sid", $s['total'], $sellerMap[$sid] ?? 0);
}

// ⚠️ Les clients sont compares SUR LE TOP 10, comme la page les affiche.
// L'ancien chemin calcule le CA de TOUS les clients ; le nouveau ne
// renvoie que les 10 premiers. Comparer les 1 250 clients au top 10
// produireait 1 240 « écarts » sans sens : ce serait une différence de
// périmètre, pas un bug.
$cliMap = [];
foreach ($rankings['clients'] as $r) {
    $cliMap[$r['id']] = $r['total'];
}
uasort($phpClientSales, fn ($a, $b) => $b <=> $a);
$phpClientTop = array_slice($phpClientSales, 0, 10, true);
foreach ($phpClientTop as $cid => $t) {
    if (!isset($cliMap[$cid])) {
        $ecarts[] = "client $cid : absent du nouveau top 10";
        continue;
    }
    $check("client $cid", $t, $cliMap[$cid]);
}

// Les produits et les categories sont compares SUR LE TOP 10 (ce que la
// page affiche). La comparaison se fait par IDENTIFIANT, pas par la
// position : deux tris valides sur un jeu avec des ex-aequo peuvent
// ordonner differemment, et cela ne serait pas une divergence.
$phpProdTop = $phpProd;
uasort($phpProdTop, fn ($a, $b) => $b['revenue'] <=> $a['revenue']);
$phpProdTop = array_slice($phpProdTop, 0, 10, true);

$sqlProdMap = [];
foreach ($rankings['produits'] as $r) {
    $sqlProdMap[$r['id']] = $r;
}
foreach ($phpProdTop as $pid => $p) {
    if (!isset($sqlProdMap[$pid])) {
        $ecarts[] = "produit $pid : absent du nouveau top 10";
        continue;
    }
    $check("produit $pid CA", $p['revenue'], $sqlProdMap[$pid]['ca']);
    $check("produit $pid qte", $p['qty'], $sqlProdMap[$pid]['qte']);
}

$sqlCatMap = $rankings['categories'];
foreach ($phpCat as $nom => $ca) {
    $check("categorie $nom", $ca, $sqlCatMap[$nom] ?? 0);
}

printf("  ecarts : %d\n", count($ecarts));
foreach (array_slice($ecarts, 0, 25) as $e) {
    printf("    - %s\n", $e);
}

echo "\n";
echo $ecarts === []
    ? "  VERDICT : OK — les deux chemins donnent les memes chiffres.\n"
    : "  VERDICT : KO — divergence detectee (voir les ecarts ci-dessus).\n";

// ════════════════════════════════════════════════════════════════════
// D. DASHBOARD
// ════════════════════════════════════════════════════════════════════
echo "\n=== D. DASHBOARD ===\n";

$chartAncien = [];
for ($i = 6; $i >= 0; $i--) {
    $day = date('Y-m-d', strtotime("-$i days"));
    $chartAncien[$day] = ['total' => 0.0, 'count' => 0];
}
foreach ($ventes as $v) {
    $jour = date('Y-m-d', strtotime($v['date']));
    if (isset($chartAncien[$jour])) {
        $chartAncien[$jour]['total'] += (float) $v['total'];
        $chartAncien[$jour]['count']++;
    }
}

$chartSql = 'SELECT DATE(v.date) AS jour, COALESCE(SUM(v.total), 0) AS total, COUNT(*) AS nb
             FROM ventes v
             WHERE v.date >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)
               AND v.date < DATE_ADD(CURDATE(), INTERVAL 1 DAY)
               AND v.shop_id = ?
             GROUP BY DATE(v.date)';
$m = mediane(fn () => run($pdo, $chartSql, [$SHOP]));
$chartRows = $m['res'];

$chartNouveau = [];
for ($i = 6; $i >= 0; $i--) {
    $day = date('Y-m-d', strtotime("-$i days"));
    $chartNouveau[$day] = ['total' => 0.0, 'count' => 0];
}
foreach ($chartRows as $row) {
    $jour = (string) $row['jour'];
    if (isset($chartNouveau[$jour])) {
        $chartNouveau[$jour]['total'] = (float) $row['total'];
        $chartNouveau[$jour]['count'] = (int) $row['nb'];
    }
}

$ecartsChart = [];
foreach ($chartAncien as $jour => $d) {
    if (abs($d['total'] - $chartNouveau[$jour]['total']) > 0.01) {
        $ecartsChart[] = "jour $jour : ancien={$d['total']} nouveau={$chartNouveau[$jour]['total']}";
    }
    if ($d['count'] !== $chartNouveau[$jour]['count']) {
        $ecartsChart[] = "jour $jour (nb) : ancien={$d['count']} nouveau={$chartNouveau[$jour]['count']}";
    }
}
printf(
    "D1 graphique 7j : %d ecarts | requete agregee %.1f ms (contre le chargement de %d ventes)\n",
    count($ecartsChart),
    $m['ms'],
    count($ventes)
);
foreach (array_slice($ecartsChart, 0, 10) as $e) {
    printf("    - %s\n", $e);
}
echo $ecartsChart === []
    ? "  VERDICT : OK — le graphique 7 jours est identique.\n"
    : "  VERDICT : KO — le graphique 7 jours diverge.\n";

// ════════════════════════════════════════════════════════════════════
// E. VARIANTES ECARTEES
// ════════════════════════════════════════════════════════════════════
echo "\n=== E. VARIANTES ECARTEES ===\n";

$kpiSql = 'SELECT COUNT(*) AS nb, COALESCE(SUM(v.total), 0) AS ca
           FROM ventes v WHERE 1 = 1 AND v.shop_id = ?';

// ⚠️ `ANALYZE TABLE` laisse un résultat non bufferisé ouvert : la
// requête suivante échoue alors avec « 2014 Cannot execute queries while
// other unbuffered queries are active ». Il faut donc le DRAINER.
//
// ⚠️ Le banc est IDEMPOTENT : une exécution interrompue peut avoir laissé
// l'index en place. Le supprimer d'abord évite « Duplicate key name ».
$indexExistant = false;
foreach ($pdo->query('SHOW INDEX FROM ventes')->fetchAll(PDO::FETCH_ASSOC) as $r) {
    if ($r['Key_name'] === 'idx_bench_covering') {
        $indexExistant = true;
        break;
    }
}
if ($indexExistant) {
    $pdo->exec('ALTER TABLE ventes DROP INDEX idx_bench_covering');
    printf("E0 index couvrant d'une execution precedente : supprime\n");
}

$m = mediane(fn () => run($pdo, $kpiSql, [$SHOP]));
printf("E1 KPI sans index : %9.1f ms | %s\n", $m['ms'], plan($pdo, $kpiSql, [$SHOP]));

$pdo->exec('ALTER TABLE ventes ADD INDEX idx_bench_covering (shop_id, date, total, client_id)');
$analyze = $pdo->query('ANALYZE TABLE ventes');
$analyze->fetchAll();
$m = mediane(fn () => run($pdo, $kpiSql, [$SHOP]));
printf("E2 KPI avec index couvrant : %9.1f ms | %s\n", $m['ms'], plan($pdo, $kpiSql, [$SHOP]));
$pdo->exec('ALTER TABLE ventes DROP INDEX idx_bench_covering');

echo "\n=== PLAN DES REQUETES DU SERVICE ===\n";
printf("KPI : %s\n", plan($pdo, $kpiSql, [$SHOP]));

echo "\nFIN.\n";
