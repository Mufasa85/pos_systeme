<?php

/**
 * Banc de mesure de la page `/analytics` et du `/dashboard`.
 *
 * Reproduit fidèlement le chemin de HEAD (`PageController::analytics()` et
 * `PageController::dashboard()`), puis mesure les candidats de
 * remplacement — et PROUVE que les deux chemins donnent les mêmes chiffres.
 *
 * ⚠️ Ne JAMAIS pointer sur la production : le script vérifie le nom de la
 *    base (`pos_scratch*`) avant d'écrire quoi que ce soit.
 *
 * Usage :
 *   php scripts/build_scratch_db_analytics.php          (cree la base)
 *   DB_NAME=pos_scratch_analytics php scripts/perf_bench_analytics.php
 *
 * Ce que le script compare :
 *   A. le chemin ACTUEL (PHP + N+1 + scan imbrique) ;
 *   B. le chemin NOUVEAU (agregats SQL) ;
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

function plan(PDO $pdo, string $sql): string
{
    $out = [];
    foreach ($pdo->query('EXPLAIN ' . $sql)->fetchAll(PDO::FETCH_ASSOC) as $r) {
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
foreach (['produits', 'product_batches', 'ventes', 'details_vente', 'clients'] as $t) {
    printf("  %-16s %d\n", $t, (int) $pdo->query("SELECT COUNT(*) FROM `$t`")->fetchColumn());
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
// A. LE CHEMIN ACTUEL (PageController::analytics, HEAD)
// ════════════════════════════════════════════════════════════════════
echo "\n=== A. CHEMIN ACTUEL (HEAD) ===\n";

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

// A6 : le N+1 des details
$m = mediane(function () use ($ventes, $detail) {
    $n = 0;
    foreach ($ventes as $v) {
        $n += count($detail->getBySaleId($v['id']));
    }
    return $n;
}, 1, false);
printf("A6 boucle getBySaleId()          : %9.1f ms | %d requetes | %d lignes\n", $m['ms'], count($ventes), $m['res']);

// A7 : le scan imbrique du controleur (le vrai tueur)
$details = [];
foreach ($ventes as $v) {
    foreach ($detail->getBySaleId($v['id']) as $d) {
        $details[] = $d;
    }
}
$m = mediane(function () use ($details, $produits) {
    $hits = 0;
    foreach ($details as $d) {
        foreach ($produits as $p) {
            if ($p['id'] == $d['produit_id']) {
                $hits++;
                break;
            }
        }
    }
    return $hits;
}, 1, false);
printf("A7 scan produits par ligne       : %9.1f ms | %d details x %d produits\n", $m['ms'], count($details), count($produits));

// A8 : le cout du scan a l'echelle d'UNE boutique qui holds tout
$m = mediane(function () use ($details, $produits) {
    $map = [];
    foreach ($produits as $p) {
        $map[$p['id']] = $p['category_id'];
    }
    $hits = 0;
    foreach ($details as $d) {
        if (isset($map[$d['produit_id']])) {
            $hits++;
        }
    }
    return $hits;
}, 1, false);
printf("A8 le meme scan via table de hachage : %9.1f ms | %d resultats\n", $m['ms'], $m['res']);

// A9 : la agregation PHP des ventes
$m = mediane(function () use ($ventes) {
    $stats = ['total' => 0.0, 'count' => 0];
    $byDay = [];
    $bySeller = [];
    $clientSales = [];
    $recharge = ['products' => 0.0, 'recharges' => 0.0];
    foreach ($ventes as $v) {
        $ts = strtotime($v['date']);
        $total = (float) $v['total'];
        $stats['total'] += $total;
        $stats['count']++;
        if (!empty($v['service'])) {
            $recharge['recharges'] += $total;
        } else {
            $recharge['products'] += $total;
        }
        $byDay[date('Y-m-d', $ts)] = ($byDay[date('Y-m-d', $ts)] ?? 0) + $total;
        $sid = $v['vendeur_id'];
        if (!isset($bySeller[$sid])) {
            $bySeller[$sid] = ['name' => $v['nom_vendeur'] ?? 'Inconnu', 'total' => 0.0, 'count' => 0];
        }
        $bySeller[$sid]['total'] += $total;
        $bySeller[$sid]['count']++;
        if ($v['client_id']) {
            $clientSales[$v['client_id']] = ($clientSales[$v['client_id']] ?? 0) + $total;
        }
    }
    return count($byDay);
}, 1);
printf("A9 agregation PHP des ventes      : %9.1f ms\n", $m['ms']);

// A10 : le poids du payload
printf("A10 payload JSON des ventes       : %9.2f Mo\n", strlen(json_encode($ventes)) / 1048576);
printf("A10 pic memoire apres les charges : %9.1f Mo (memory_limit %s)\n", memory_get_peak_usage(true) / 1048576, ini_get('memory_limit'));

// ════════════════════════════════════════════════════════════════════
// B. LE CHEMIN NOUVEAU (agregats SQL)
// ════════════════════════════════════════════════════════════════════
echo "\n=== B. CHEMIN NOUVEAU (SQL) ===\n";

$q = [
    'KPIs' => "SELECT COUNT(*) nb, COALESCE(SUM(total),0) ca,
        COALESCE(SUM(CASE WHEN service IS NOT NULL AND service <> '' THEN total ELSE 0 END),0) cr,
        COALESCE(SUM(CASE WHEN service IS NULL OR service = '' THEN total ELSE 0 END),0) cp,
        COUNT(DISTINCT DATE(date)) nj, COUNT(DISTINCT client_id) nc
        FROM ventes WHERE shop_id = ?",
    'par jour' => 'SELECT DATE(date) j, SUM(total) t FROM ventes WHERE shop_id = ? GROUP BY DATE(date)',
    'par mois' => "SELECT DATE_FORMAT(date,'%Y-%m') m, SUM(total) t FROM ventes WHERE shop_id = ? GROUP BY DATE_FORMAT(date,'%Y-%m')",
    'par heure' => 'SELECT HOUR(date) h, SUM(total) t FROM ventes WHERE shop_id = ? GROUP BY HOUR(date)',
    'vendeurs' => "SELECT v.vendeur_id, COALESCE(u.nom_complet,'Utilisateur supprime') n, SUM(v.total) t, COUNT(*) c
        FROM ventes v LEFT JOIN utilisateurs u ON u.id = v.vendeur_id
        WHERE v.shop_id = ? GROUP BY v.vendeur_id, u.nom_complet ORDER BY t DESC LIMIT 10",
    'clients' => 'SELECT v.client_id, c.nom_client, SUM(v.total) t
        FROM ventes v LEFT JOIN clients c ON c.id = v.client_id
        WHERE v.shop_id = ? AND v.client_id IS NOT NULL
        GROUP BY v.client_id, c.nom_client ORDER BY t DESC LIMIT 10',
    // La page n'affiche que 10 clients, mais la COMPARAISON porte sur
    // TOUS les clients actifs : c'est pourquoi cette requete n'a pas de
    // LIMIT. Comparer un jeu complet a un jeu tronque donnerait des
    // ecarts qui n'existent pas.
    'clients (tous)' => 'SELECT v.client_id, SUM(v.total) t
        FROM ventes v WHERE v.shop_id = ? AND v.client_id IS NOT NULL
        GROUP BY v.client_id',
    'produits' => 'SELECT dv.produit_id, COALESCE(p.nom, dv.libelle) n, SUM(dv.quantite) q, SUM(dv.quantite * dv.' . PRIX . ') ca
        FROM details_vente dv
        INNER JOIN ventes v ON v.id = dv.vente_id
        LEFT JOIN produits p ON p.id = dv.produit_id
        WHERE v.shop_id = ? AND dv.produit_id IS NOT NULL
        GROUP BY dv.produit_id, p.nom, dv.libelle ORDER BY ca DESC LIMIT 10',
    'categories' => "SELECT COALESCE(c.category,'Non categorise') n, SUM(dv.quantite * dv." . PRIX . ') ca
        FROM details_vente dv
        INNER JOIN ventes v ON v.id = dv.vente_id
        LEFT JOIN produits p ON p.id = dv.produit_id
        LEFT JOIN categories c ON c.id = p.category_id
        WHERE v.shop_id = ? GROUP BY c.category ORDER BY ca DESC',
    'alertes stock' => 'SELECT COUNT(*) c FROM produits WHERE shop_id = ? AND stock <= stock_minimum',
    'ruptures' => 'SELECT COUNT(*) c FROM produits WHERE shop_id = ? AND stock = 0',
    'top alertes' => 'SELECT id, nom, stock, stock_minimum FROM produits WHERE shop_id = ? AND stock <= stock_minimum ORDER BY stock ASC LIMIT 5',
    'clients total' => 'SELECT COUNT(*) c FROM clients WHERE shop_id = ?',
];

$totalB = 0.0;
foreach ($q as $label => $sql) {
    $m = mediane(fn () => run($pdo, $sql, [$SHOP]));
    $totalB += $m['ms'];
    printf("B %-14s : %9.1f ms | %d lignes\n", $label, $m['ms'], count($m['res']));
}
printf("B TOTAL (12 requetes)            : %9.1f ms | pic %.1f Mo\n", $totalB, memory_get_peak_usage(true) / 1048576);

echo "\n  plans :\n";
printf("    top produits : %s\n", plan($pdo, str_replace('?', (string) $SHOP, $q['produits'])));
printf("    categories   : %s\n", plan($pdo, str_replace('?', (string) $SHOP, $q['categories'])));
printf("    KPIs         : %s\n", plan($pdo, str_replace('?', (string) $SHOP, $q['KPIs'])));

// ════════════════════════════════════════════════════════════════════
// C. EGALITE DES DEUX CHEMINS
// ════════════════════════════════════════════════════════════════════
echo "\n=== C. EGALITE ANCIEN CHEMIN / NOUVEAU CHEMIN ===\n";

// --- ancien chemin, reexecute ---
$categoryNames = [];
foreach ($cat->all($SHOP) as $c) {
    $categoryNames[$c['id']] = $c['category'];
}
$catParProduit = [];
foreach ($produits as $p) {
    $catParProduit[$p['id']] = $p['category_id'];
}

$phpStats = ['total' => 0.0, 'count' => 0];
$phpByDay = [];
$phpByMonth = [];
$phpByHour = [];
$phpBySeller = [];
$phpClientSales = [];
$phpRecharge = ['products' => 0.0, 'recharges' => 0.0];
foreach ($ventes as $v) {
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
$phpProd = [];
$phpCat = [];
foreach ($ventes as $v) {
    foreach ($detail->getBySaleId($v['id']) as $d) {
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

// --- nouveau chemin ---
$kpi = run($pdo, $q['KPIs'], [$SHOP])[0];
$sqlByDay = run($pdo, $q['par jour'], [$SHOP]);
$sqlByMonth = run($pdo, $q['par mois'], [$SHOP]);
$sqlByHour = run($pdo, $q['par heure'], [$SHOP]);
$sqlSeller = run($pdo, $q['vendeurs'], [$SHOP]);
$sqlCli = run($pdo, $q['clients'], [$SHOP]);
$sqlProd = run($pdo, $q['produits'], [$SHOP]);
$sqlCat = run($pdo, $q['categories'], [$SHOP]);
$sqlAlertes = (int) run($pdo, $q['alertes stock'], [$SHOP])[0]['c'];
$sqlRuptures = (int) run($pdo, $q['ruptures'], [$SHOP])[0]['c'];
$sqlClients = (int) run($pdo, $q['clients total'], [$SHOP])[0]['c'];

$ecarts = [];
$check = function (string $label, $a, $b, float $tol = 0.01) use (&$ecarts) {
    if (abs((float) $a - (float) $b) > $tol) {
        $ecarts[] = sprintf('%s : ancien=%s nouveau=%s', $label, $a, $b);
    }
};

$check('CA total', $phpStats['total'], $kpi['ca']);
$check('nb ventes', $phpStats['count'], $kpi['nb']);
$check('CA recharges', $phpRecharge['recharges'], $kpi['cr']);
$check('CA produits', $phpRecharge['products'], $kpi['cp']);
$check('nb jours distincts', count($phpByDay), $kpi['nj']);
$check('nb clients actifs', count($phpClientSales), $kpi['nc']);
$check('nb alertes stock', count($phpAlertes), $sqlAlertes);
$check('nb ruptures', count($phpRuptures), $sqlRuptures);
$check('nb clients total', count($phpClients), $sqlClients);

$map = fn ($rows, $k, $v) => array_column($rows, $v, $k);
foreach ($phpByDay as $j => $t) {
    $check("jour $j", $t, $map($sqlByDay, 'j', 't')[$j] ?? 0);
}
foreach ($phpByMonth as $mth => $t) {
    $check("mois $mth", $t, $map($sqlByMonth, 'm', 't')[$mth] ?? 0);
}
foreach ($phpByHour as $h => $t) {
    $check("heure $h", $t, $map($sqlByHour, 'h', 't')[$h] ?? 0);
}
$sellerMap = [];
foreach ($sqlSeller as $r) {
    $sellerMap[$r['vendeur_id']] = (float) $r['t'];
}
foreach ($phpBySeller as $sid => $s) {
    $check("vendeur $sid", $s['total'], $sellerMap[$sid] ?? 0);
}
$cliMap = [];
foreach (run($pdo, $q['clients (tous)'], [$SHOP]) as $r) {
    $cliMap[$r['client_id']] = (float) $r['t'];
}
foreach ($phpClientSales as $cid => $t) {
    $check("client $cid", $t, $cliMap[$cid] ?? 0);
}
// Les produits et les categories sont compares SUR LE TOP 10 (ce que la
// page affiche). La comparaison se fait par le RANG, pas par la position
// dans le tableau : deux tris valides sur un jeu avec des ex-aequo
// peuvent ordonner differemment, et cela ne serait pas une divergence.
// Le jeu du banc est genere SANS ex-aequo (prix distincts), donc la
// position et le rang coincident — mais la comparaison par identifiant
// reste la preuve correcte.
$phpProdTop = $phpProd;
uasort($phpProdTop, fn ($a, $b) => $b['revenue'] <=> $a['revenue']);
$phpProdTop = array_slice($phpProdTop, 0, 10, true);
$sqlProdMap = [];
foreach ($sqlProd as $r) {
    $sqlProdMap[(int) $r['produit_id']] = $r;
}
foreach ($phpProdTop as $pid => $p) {
    $sqlRow = $sqlProdMap[(int) $pid] ?? null;
    $check("produit $pid qte", $p['qty'], $sqlRow['q'] ?? 0);
    $check("produit $pid ca", $p['revenue'], $sqlRow['ca'] ?? 0);
}
$catMap = $map($sqlCat, 'n', 'ca');
foreach ($phpCat as $n => $t) {
    $check("categorie $n", $t, $catMap[$n] ?? 0);
}

// Le CLASSEMENT lui-meme doit etre identique : meme produit au meme rang.
$phpRangs = array_keys($phpProdTop);
$sqlRangs = array_map(fn ($r) => (int) $r['produit_id'], $sqlProd);
if ($phpRangs !== $sqlRangs) {
    $ecarts[] = 'classement top 10 produits different : ancien=[' . implode(',', $phpRangs)
        . '] nouveau=[' . implode(',', $sqlRangs) . ']';
}

printf("  produits : %d ancien vs %d nouveau\n", count($phpProdTop), count($sqlProd));
printf("  categories : %d ancien vs %d nouveau\n", count($phpCat), count($sqlCat));
printf("  ECARTS : %d\n", count($ecarts));
foreach (array_slice($ecarts, 0, 20) as $e) {
    echo "    $e\n";
}
echo $ecarts === []
    ? "  VERDICT : OK — les deux chemins donnent les memes chiffres.\n"
    : "  VERDICT : KO — divergence detectee (voir les ecarts ci-dessus).\n";

// ════════════════════════════════════════════════════════════════════
// D. LES VARIANTES ECARTEES (mesurees pour etre sures)
// ════════════════════════════════════════════════════════════════════
echo "\n=== D. VARIANTES ECARTEES (mesurees, pas supposees) ===\n";

// ⚠️ Les variantes sont mesurees EN ALTERNANCE (A, B, A, B...) : la
//    machine est chargee, et une mesure isolee est decidee par le bruit.
//    C'est ainsi qu'un ecart de 1 500 ms a ete observe une fois, puis
//    infirme par une mesure en alternance (rapport reel : 0,86).

/**
 * Compare deux variantes EN ALTERNANCE : le bruit de la machine ne peut
 * pas favoriser l'une d'elles.
 */
function comparer(PDO $pdo, array $variantes, int $tours = 9): array
{
    $params = [1]; // la boutique 1 (la variable $SHOP n'est pas dans le scope d'une fonction)
    foreach ($variantes as $sql) {
        run($pdo, $sql, $params);
    }
    $chronos = array_fill_keys(array_keys($variantes), []);
    for ($t = 0; $t < $tours; $t++) {
        foreach ($variantes as $nom => $sql) {
            $s = microtime(true);
            run($pdo, $sql, $params);
            $chronos[$nom][] = (microtime(true) - $s) * 1000;
        }
    }
    $out = [];
    foreach ($chronos as $nom => $ts) {
        sort($ts);
        $out[$nom] = $ts[(int) floor(count($ts) / 2)];
    }
    return $out;
}

// D1 : index couvrant sur details_vente
$mAvant = mediane(fn () => run($pdo, $q['produits'], [$SHOP]));
$pdo->exec('CREATE INDEX idx_dv_covering ON details_vente (vente_id, produit_id, quantite, prix)');
$pdo->query('ANALYZE TABLE details_vente')->fetchAll();
$mApres = mediane(fn () => run($pdo, $q['produits'], [$SHOP]));
printf(
    "D1 index couvrant (produits)        : %8.1f ms -> %8.1f ms (x%.2f)\n",
    $mAvant['ms'],
    $mApres['ms'],
    $mApres['ms'] / max($mAvant['ms'], 0.001)
);
$pdo->exec('DROP INDEX idx_dv_covering ON details_vente');
$pdo->query('ANALYZE TABLE details_vente')->fetchAll();

// D2 : shop_id denormalise sur details_vente
//
// La comparaison se fait sur la MEME requete logique, avec et sans la
// jointure `ventes` : c'est la seule façon de mesurer ce que la
// denormalisation apporte reellement.
$qDenormalise = 'SELECT dv.produit_id, COALESCE(p.nom, dv.libelle) n, SUM(dv.quantite) q, SUM(dv.quantite * dv.' . PRIX . ') ca
    FROM details_vente dv
    LEFT JOIN produits p ON p.id = dv.produit_id
    WHERE dv.shop_id = ? AND dv.produit_id IS NOT NULL
    GROUP BY dv.produit_id, p.nom, dv.libelle ORDER BY ca DESC LIMIT 10';

$pdo->exec('ALTER TABLE details_vente ADD COLUMN shop_id INT NULL');
$t = microtime(true);
$pdo->exec('UPDATE details_vente dv JOIN ventes v ON v.id = dv.vente_id SET dv.shop_id = v.shop_id');
$backfillMs = (microtime(true) - $t) * 1000;
$pdo->exec('CREATE INDEX idx_dv_shop ON details_vente (shop_id, produit_id, quantite, prix)');
$pdo->query('ANALYZE TABLE details_vente')->fetchAll();

$res = comparer($pdo, [
    'jointure ventes' => $q['produits'],
    'shop_id denormalise' => $qDenormalise,
]);
printf(
    "D2 shop_id denormalise (produits)   : %8.1f ms (jointure ventes : %8.1f ms | x%.2f)\n",
    $res['shop_id denormalise'],
    $res['jointure ventes'],
    $res['shop_id denormalise'] / max($res['jointure ventes'], 0.001)
);
printf("D2 backfill (330 000 lignes)       : %8.1f ms\n", $backfillMs);
$pdo->exec('DROP INDEX idx_dv_shop ON details_vente');
$pdo->exec('ALTER TABLE details_vente DROP COLUMN shop_id');
$pdo->query('ANALYZE TABLE details_vente')->fetchAll();

// D3 : rollup journalier (table d'agregats)
$pdo->exec('DROP TABLE IF EXISTS ventes_jour_rollup');
$pdo->exec('CREATE TABLE ventes_jour_rollup (
    shop_id INT NOT NULL, jour DATE NOT NULL, nb_ventes INT NOT NULL,
    ca_total DECIMAL(14,2) NOT NULL, ca_recharge DECIMAL(14,2) NOT NULL,
    PRIMARY KEY (shop_id, jour)) ENGINE=InnoDB');
$t = microtime(true);
$pdo->exec("INSERT INTO ventes_jour_rollup (shop_id, jour, nb_ventes, ca_total, ca_recharge)
    SELECT shop_id, DATE(date), COUNT(*), SUM(total),
           SUM(CASE WHEN service IS NOT NULL AND service <> '' THEN total ELSE 0 END)
    FROM ventes GROUP BY shop_id, DATE(date)");
printf("D3 construction du rollup           : %8.1f ms | %d lignes\n", (microtime(true) - $t) * 1000, (int) $pdo->query('SELECT COUNT(*) FROM ventes_jour_rollup')->fetchColumn());
$pdo->query('ANALYZE TABLE ventes_jour_rollup')->fetchAll();
$m = mediane(fn () => run($pdo, 'SELECT SUM(ca_total) ca, SUM(nb_ventes) nb, COUNT(*) j FROM ventes_jour_rollup WHERE shop_id = ?', [$SHOP]));
printf("D3 KPIs depuis le rollup            : %8.3f ms\n", $m['ms']);

// D4 : le dashboard — getAllSales complet vs 7 jours agreges
$m = mediane(fn () => $sale->getAllSales($SHOP));
printf("D4 dashboard getAllSales (tout)     : %8.1f ms | %d lignes\n", $m['ms'], count($m['res']));
$m = mediane(fn () => run($pdo, 'SELECT DATE(date) j, SUM(total) t, COUNT(*) c FROM ventes
    WHERE shop_id = ? AND date >= DATE_SUB(CURDATE(), INTERVAL 6 DAY) GROUP BY DATE(date)', [$SHOP]));
printf("D4 dashboard 7 jours agreges        : %8.1f ms | %d lignes\n", $m['ms'], count($m['res']));

// ════════════════════════════════════════════════════════════════════
// E. LE PIEGE B, TRAITE A PART
// ════════════════════════════════════════════════════════════════════
//
// Un produit dont la categorie appartient a une AUTRE boutique : l'ancien
// chemin l'affiche « Non categorise » (il ne lit que les categories de la
// boutique affichee), le nouveau chemin affiche la VRAIE categorie (la
// jointure ne filtre pas la boutique). C'est une CORRECTION, pas une
// divergence : elle se mesure sur un produit volontairement croise.
//
// La production contient 1 ligne sur 122 qui reference un produit d'une
// autre boutique (vente 2026/000027, boutique 1, produit « Black Label »
// boutique 2) : c'est une anomalie de donnees, pas la norme.
//
// Ce test MODIFIE le jeu (il rend une categorie croisee), puis le restaure.
echo "\n=== E. LE PIEGE B : categorie d'une autre boutique ===\n";

$prodId = (int) ($pdo->query('SELECT id FROM produits WHERE shop_id = 1 ORDER BY id LIMIT 1')->fetchColumn());
$catId = (int) ($pdo->query('SELECT id FROM categories WHERE shop_id = 2 ORDER BY id LIMIT 1')->fetchColumn());
// On memorise la CATEGORIE d'origine (pas la boutique) pour restaurer le jeu.
$catBefore = (int) ($pdo->query('SELECT category_id FROM produits WHERE id = ' . $prodId)->fetchColumn());

if (!$prodId || !$catId) {
    echo "  (produit ou categorie introuvable : test non applicable)\n";
} else {
    // On rend TEMPORAIREMENT la categorie du produit etrangere.
    $pdo->exec('UPDATE produits SET category_id = ' . $catId . ' WHERE id = ' . $prodId);
    $pdo->query('ANALYZE TABLE produits')->fetchAll();

    $row = $pdo->query('SELECT p.nom, p.shop_id AS produit_shop, c.category, c.shop_id AS cat_shop
        FROM produits p JOIN categories c ON c.id = p.category_id WHERE p.id = ' . $prodId)->fetch(PDO::FETCH_ASSOC);
    printf(
        "  produit '%s' (boutique %d) -> categorie '%s' (boutique %d)\n",
        $row['nom'],
        $row['produit_shop'],
        $row['category'],
        $row['cat_shop']
    );

    // ANCIEN chemin : la categorie n'est trouvee que si elle appartient a
    // la boutique affichee -> sinon « Non categorise ».
    $ancienNom = null;
    foreach ($cat->all($row['produit_shop']) as $c) {
        if ((int) $c['id'] === $catId) {
            $ancienNom = $c['category'];
            break;
        }
    }
    printf("  ancien chemin  : %s\n", $ancienNom ?? 'Non categorise');

    // NOUVEAU chemin : la jointure ne filtre pas la boutique.
    $nouveau = run($pdo, "SELECT COALESCE(c.category,'Non categorise') n
        FROM produits p LEFT JOIN categories c ON c.id = p.category_id
        WHERE p.id = ?", [$prodId])[0]['n'];
    printf("  nouveau chemin : %s\n", $nouveau);
    echo $ancienNom === null
        ? "  VERDICT : le nouveau chemin corrige le piege B (la VRAIE categorie est affichee).\n"
        : "  VERDICT : les deux chemins concordent sur ce produit.\n";

    // Restauration du jeu.
    $pdo->exec('UPDATE produits SET category_id = ' . (int) $catBefore . ' WHERE id = ' . $prodId);
    $pdo->query('ANALYZE TABLE produits')->fetchAll();
    echo "  (jeu restaure)\n";
}

echo "\nOK\n";
