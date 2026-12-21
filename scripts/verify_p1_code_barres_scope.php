<?php
/**
 * Vérifie le comportement P1 sur la base RÉELLE (pos_system).
 *
 * ⚠️ Lecture seule : ce script NE MODIFIE PAS les données. Il mesure
 *    l'état AVANT la migration (pour comparer) et vérifie que le code
 *    applicatif lit correctement le catalogue.
 *
 * Usage : php scripts/verify_p1_code_barres_scope.php
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../config/config.php';

$db = \App\Core\Database::getInstance();
$pdo = $db->getConnection();

echo "=== Base : " . DB_NAME . " ===\n\n";

echo "--- 1. Etat de l'index sur `produits` ---\n";
$rows = $pdo->query("SHOW INDEX FROM produits")->fetchAll();
$indexes = [];
foreach ($rows as $r) {
    $indexes[$r['Key_name']][] = $r['Column_name'] . ($r['Non_unique'] == 0 ? ' [UNIQUE]' : '');
}
foreach ($indexes as $name => $cols) {
    printf("   %-30s %s\n", $name, implode(', ', $cols));
}

$hasComposite = isset($indexes['uk_produit_shop_code']);
$hasGlobal = isset($indexes['code_barres']);
echo "\n   UNIQUE composite (shop_id, code_barres) : " . ($hasComposite ? 'OUI' : 'NON — migration à appliquer') . "\n";
echo "   UNIQUE global encore présent           : " . ($hasGlobal ? 'OUI (migration à appliquer)' : 'non') . "\n";

echo "\n--- 2. Produits par boutique ---\n";
foreach ($pdo->query(
    'SELECT p.shop_id, s.nom AS shop, COUNT(*) AS nb
       FROM produits p LEFT JOIN shops s ON s.id = p.shop_id
      GROUP BY p.shop_id, s.nom ORDER BY p.shop_id'
) as $r) {
    printf("   shop=%-6s %-20s %s produits\n", $r['shop_id'] ?? 'NULL', (string)$r['shop'], $r['nb']);
}

echo "\n--- 3. Produits sans boutique (doivent être 0 apres migration) ---\n";
$n = (int) $pdo->query('SELECT COUNT(*) FROM produits WHERE shop_id IS NULL')->fetchColumn();
echo "   orphans : " . $n . "\n";

echo "\n--- 4. Le scanner est-il scope ? (test sur des produits REELS) ---\n";
$model = new \App\Models\Product();

// Deux boutiques reelles qui portent le meme code-barres.
$dup = $pdo->query(
    'SELECT code_barres, COUNT(*) AS nb, GROUP_CONCAT(shop_id ORDER BY shop_id) AS shops
       FROM produits GROUP BY code_barres HAVING nb > 1 LIMIT 5'
)->fetchAll();

if ($dup === []) {
    echo "   (aucun code-barres partage entre boutiques pour l'instant)\n";
} else {
    foreach ($dup as $d) {
        echo "   code-barres {$d['code_barres']} porte par les boutiques {$d['shops']}\n";
    }
}

// Verification du scope sur un code-barres REEL de la boutique 2.
$row = $pdo->query(
    'SELECT code_barres, shop_id FROM produits WHERE shop_id = 2 LIMIT 1'
)->fetch();

if ($row) {
    $fromShop2 = $model->findByBarcode($row['code_barres'], 2);
    $fromShop1 = $model->findByBarcode($row['code_barres'], 1);

    echo "\n   code-barres {$row['code_barres']} (boutique 2) :\n";
    echo "     scoped sur boutique 2 : " . ($fromShop2 ? 'trouvé (#' . $fromShop2['id'] . ')' : 'ABSENT') . "\n";
    echo "     scoped sur boutique 1 : " . ($fromShop1 ? '⚠ TROUVÉ (#' . $fromShop1['id'] . ')' : 'ABSENT (correct)') . "\n";
}

echo "\n--- 5. Coût de la requete scopee (mesure) ---\n";
$bc = $row['code_barres'] ?? null;
if ($bc) {
    $pdo->query('ANALYZE TABLE produits')->fetchAll();

    $times = [];
    for ($i = 0; $i < 200; $i++) {
        $t0 = microtime(true);
        $pdo->query("SELECT id FROM produits WHERE code_barres = " . $pdo->quote($bc) . " AND shop_id = 2")->fetchAll();
        $times[] = (microtime(true) - $t0) * 1000;
    }
    sort($times);
    printf("   scope (shop_id + code_barres) : %.3f ms (mediane)\n", $times[100]);

    $times = [];
    for ($i = 0; $i < 200; $i++) {
        $t0 = microtime(true);
        $pdo->query("SELECT id FROM produits WHERE code_barres = " . $pdo->quote($bc))->fetchAll();
        $times[] = (microtime(true) - $t0) * 1000;
    }
    sort($times);
    printf("   global (code_barres seul)     : %.3f ms (mediane)\n", $times[100]);
}

echo "\n--- 6. Lot sans boutique (doivent etre 0 apres migration) ---\n";
$n = (int) $pdo->query('SELECT COUNT(*) FROM product_batches WHERE shop_id IS NULL')->fetchColumn();
echo "   lots orphelins : " . $n . "\n";

echo "\n--- 7. Divergence lot / produit (doit etre 0) ---\n";
$n = (int) $pdo->query(
    'SELECT COUNT(*) FROM product_batches b JOIN produits p ON p.id = b.product_id
      WHERE NOT (b.shop_id <=> p.shop_id)'
)->fetchColumn();
echo "   divergences : " . $n . "\n";

echo "\n--- 8. Deduplication : memes noms dans 2 boutiques (info) ---\n";
$n = (int) $pdo->query(
    'SELECT COUNT(*) FROM (
        SELECT a.nom FROM produits a JOIN produits b ON a.nom = b.nom AND a.shop_id <> b.shop_id
        GROUP BY a.nom) AS x'
)->fetchColumn();
echo "   noms partages entre boutiques : " . $n . " (P1 les conserve : une fiche par boutique)\n";

echo "\n=== Fin (lecture seule) ===\n";
