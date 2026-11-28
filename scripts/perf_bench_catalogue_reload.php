<?php

/**
 * MESURE du coût du rechargement du catalogue apres une vente.
 *
 * Le probleme : `app.js` appelle `loadProducts()` apres chaque facture
 * validee. A 50 000 produits, c'est un rechargement COMPLET du catalogue
 * (25 blocs de 2 000) — pendant que le caissier attend.
 *
 * Ce script mesure, sur la base de JEU (jamais la base de production) :
 *   1. le nombre de requetes HTTP qu'un rechargement complet declenche ;
 *   2. le temps SQL total de ces requetes ;
 *   3. le nombre de produits reellement MODIFIES par une vente (donc le
 *      nombre de lignes qui justifieraient un rafraichissement cible).
 *
 * Usage : php scripts/perf_bench_catalogue_reload.php [N]
 *   N = nombre de produits a semer (defaut : 50 000)
 */

// Autoloader (les classes App\... ne sont pas chargees par config.php).
require_once dirname(__DIR__) . '/vendor/autoload.php';
require_once dirname(__DIR__) . '/config/config.php';

use App\Core\Database;

// ⚠️ BASE JETABLE : ce script SEME des produits pour mesurer. Il ne doit
// JAMAIS tourner sur la base de production (`pos_system`). On force donc
// la base de test, et on refuse de démarrer si la variable d'environnement
// ne confirme pas le mode bac à sable.
$dbName = getenv('DB_NAME') ?: 'pos_systeme_test';
if ($dbName === 'pos_system' || $dbName === 'pos_systeme') {
    fwrite(STDERR, "REFUS : ce script ecrit en base. Positionnez DB_NAME sur une base jetable.\n");
    exit(1);
}
putenv('DB_NAME=' . $dbName);

$n = (int)($argv[1] ?? 50000);

$db = Database::getInstance();
$pdo = $db->getConnection();

echo "=== Catalogue reload apres vente ===\n";
echo "Produits vises : " . number_format($n, 0, ',', ' ') . "\n\n";

$shopId = (int)$pdo->query('SELECT id FROM shops ORDER BY id LIMIT 1')->fetch()['id'];
if ($shopId <= 0) {
    // La base jetable est vide : on cree une boutique minimal.
    $pdo->exec("INSERT INTO shops (nom, code, actif) VALUES ('Boutique Perf Reload', 'PERFRELOAD', 1)");
    $shopId = (int)$pdo->lastInsertId();
    echo "Boutique jetable creee : #$shopId\n";
}

$cat = (new \App\Models\Category())->all($shopId);
$catId = $cat ? (int)$cat[0]['id'] : null;
if (!$catId) {
    // Le catalogue fait un INNER JOIN sur `categories` : il en faut au
    // moins une, sinon les pages sont vides et la mesure ne vaut rien.
    $pdo->exec("INSERT INTO categories (category, shop_id) VALUES ('PERF', " . $shopId . ")");
    $catId = (int)$pdo->lastInsertId();
    echo "Categorie jetable creee : #$catId\n";
}

// ── Semence ────────────────────────────────────────────────────────────────
$existing = (int)$pdo->query('SELECT COUNT(*) c FROM produits')->fetch()['c'];
echo "Produits deja presents : " . number_format($existing, 0, ',', ' ') . "\n";

$seeded = 0;
if ($existing < $n) {
    $missing = $n - $existing;
    echo "Semence de " . number_format($missing, 0, ',', ' ') . " produits jetables...\n";
    $pdo->beginTransaction();
    $stmt = $pdo->prepare(
        'INSERT INTO produits (nom, code_barres, prix, stock, available_stock, category_id, shop_id, taxe_id)
         VALUES (?, ?, ?, ?, ?, ?, ?, 1)'
    );
    for ($i = 0; $i < $missing; $i++) {
        $stmt->execute([
            'PERF_RELOAD_' . $i . '_' . bin2hex(random_bytes(3)),
            'PERF' . $i . '_' . bin2hex(random_bytes(3)),
            1.0 + ($i % 1000) / 100,
            100,
            100,
            $catId,
            $shopId,
        ]);
        $seeded++;
        if ($i % 5000 === 0 && $i > 0) {
            $pdo->commit();
            $pdo->beginTransaction();
            echo "  ... " . number_format($i, 0, ',', ' ') . "\n";
        }
    }
    $pdo->commit();
    echo "Semence terminee : " . number_format($seeded, 0, ',', ' ') . " ajoutes\n\n";
}

// ── 1. Cout d'un rechargement COMPLET (le comportement actuel) ────────────
echo "--- 1. Rechargement COMPLET (comportement actuel) ---\n";

$total = (int)$pdo->query('SELECT COUNT(*) c FROM produits')->fetch()['c'];
$chunk = 2000;
$requests = (int)ceil($total / $chunk);

$sqlStart = microtime(true);
$rowsFetched = 0;
$bytes = 0;
for ($offset = 0; $offset < $total; $offset += $chunk) {
    $page = (new \App\Models\Product())->getPage([], $chunk, $offset, $shopId, false);
    $rowsFetched += count($page['rows']);
    $bytes += strlen(json_encode($page['rows']));
}
$sqlTime = microtime(true) - $sqlStart;

printf("  requetes HTTP      : %d blocs de %d\n", $requests, $chunk);
printf("  lignes recuperees  : %s\n", number_format($rowsFetched, 0, ',', ' '));
printf("  JSON transfere     : %.2f Mo\n", $bytes / 1048576);
printf("  temps SQL total    : %.2f s\n", $sqlTime);
printf("  temps reseau estime: %.1f s  (~80 ms/req., mesure du projet)\n", $requests * 0.08);
printf("  => TOTAL ESTIME    : %.1f s de latence ajoutee apres chaque facture\n\n", $sqlTime + $requests * 0.08);

// ── 2. Ce qui change REALLYMENT apres une vente ───────────────────────────
// Une vente de N articles ne modifie que N produits (stock, available_stock,
// nearest_expiration_date). Le reste du catalogue est identique.
echo "--- 2. Ce qui change reellement apres une vente ---\n";

$panier = 20; // articles dans le panier
$changed = $pdo->query(
    'SELECT id, nom, stock, available_stock FROM produits ORDER BY id LIMIT ' . $panier
)->fetchAll();

$t0 = microtime(true);
foreach ($changed as $row) {
    $pdo->prepare(
        'UPDATE produits SET available_stock = available_stock - 1 WHERE id = ?'
    )->execute([$row['id']]);
}
$tUpdate = microtime(true) - $t0;

printf("  produits modifies par la vente : %d sur %s (%s du catalogue)\n",
    count($changed),
    number_format($total, 0, ',', ' '),
    number_format(count($changed) / max(1, $total) * 100, 2) . ' %'
);
printf("  temps de la mise a jour ciblee : %.2f ms\n\n", $tUpdate * 1000);

// ── 3. Cout d'un rafraichissement CIBLE ───────────────────────────────────
// Une requete qui rend les N produits modifies (stock + available_stock).
echo "--- 3. Rafraichissement CIBLE (le correctif propose) ---\n";

$ids = array_column($changed, 'id');
$placeholders = implode(',', array_fill(0, count($ids), '?'));
$t0 = microtime(true);
$stmtTarget = $pdo->prepare(
    "SELECT id, nom, code_barres, prix, stock, available_stock, nearest_expiration_date
     FROM produits WHERE id IN ($placeholders)"
);
$stmtTarget->execute($ids);
$rows = $stmtTarget->fetchAll();
$tTarget = microtime(true) - $t0;

printf("  requetes HTTP      : 1 (au lieu de %d)\n", $requests);
printf("  lignes             : %d\n", count($rows));
printf("  JSON transfere     : %.1f Ko\n", strlen(json_encode($rows)) / 1024);
printf("  temps SQL          : %.2f ms\n", $tTarget * 1000);
printf("  temps reseau estime: 0.08 s\n");
printf("  => TOTAL ESTIME    : %.2f s  (au lieu de %.1f s)\n\n",
    $tTarget + 0.08,
    $sqlTime + $requests * 0.08);

$gain = ($sqlTime + $requests * 0.08) - ($tTarget + 0.08);
printf("  GAIN               : %.1f s par facture validee (%.0fx plus rapide)\n",
    $gain,
    ($sqlTime + $requests * 0.08) / max(0.001, $tTarget + 0.08)
);

// ── Nettoyage ──────────────────────────────────────────────────────────────
if ($seeded > 0) {
    echo "\nNettoyage des " . number_format($seeded, 0, ',', ' ') . " produits jetables...\n";
    $pdo->exec("DELETE FROM produits WHERE nom LIKE 'PERF_RELOAD_%'");
    $restant = (int)$pdo->query("SELECT COUNT(*) c FROM produits WHERE nom LIKE 'PERF_RELOAD_%'")->fetch()['c'];
    echo "Restants : " . number_format($restant, 0, ',', ' ') . "\n";
    $final = (int)$pdo->query('SELECT COUNT(*) c FROM produits')->fetch()['c'];
    echo "Total produits apres nettoyage : " . number_format($final, 0, ',', ' ') . "\n";
}
