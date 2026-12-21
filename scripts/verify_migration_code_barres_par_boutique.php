<?php
/**
 * Vérifie la migration `2026_12_05_produits_code_barres_par_boutique.sql`.
 *
 * Base : pos_scratch_p1 (créée puis supprimée).
 * Ne touche JAMAIS `pos_system` ni `pos_systeme_test`.
 *
 * On construit une base jetable avec le VRAI schéma (CREATE TABLE ... LIKE
 * depuis pos_system) et un jeu de données qui reproduit les 3 cas du plan :
 *   - deux boutiques distinctes ;
 *   - un produit orphelin (shop_id NULL) ;
 *   - un produit et son lot.
 */

const DSN   = 'mysql:host=127.0.0.1;port=3306;charset=utf8mb4';
const USER = 'root';
const PASS = 'root';
const DB   = 'pos_scratch_p1';

function pdo(?string $db = null): PDO
{
    $dsn = $db ? DSN . ';dbname=' . $db : DSN;
    return new PDO($dsn, USER, PASS, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
}

echo "=== 1. Construction de la base jetable ===\n";
$p = pdo();
$p->exec('DROP DATABASE IF EXISTS ' . DB);
$p->exec('CREATE DATABASE ' . DB . ' CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci');
$p = pdo(DB);

foreach (['shops', 'categories', 'taxes', 'type_client', 'produits', 'product_batches'] as $t) {
    $p->exec("CREATE TABLE `{$t}` LIKE pos_system.`{$t}`");
}

// 2 boutiques actives + 1 désactivée (l'état réel de pos_system).
$p->exec("INSERT INTO shops (id, nom, code, actif) VALUES
    (1, 'SuperMarché', 'MAIN', 1),
    (2, 'Mon magasin', 'SHOP01', 1),
    (3, 'test boutique', 'SHOP003', 0)");
$p->exec("INSERT INTO categories (id, category, shop_id) VALUES
    (1, 'Comestible', 1),
    (2, 'Boissons', 2),
    (3, 'Service', 1)");
$p->exec("INSERT INTO taxes (id, groupe_taxe, etiquette, taux) VALUES (1, 'Groupe A', 'A', 0)");

// Produits : un par boutique + un orphelin + un produit à la fois en boutique.
$p->exec("INSERT INTO produits (id, code_barres, nom, category_id, shop_id, prix, stock, stock_minimum, taxe_id) VALUES
    (101, '5400141352573', 'Lait Frais 1L', 1, 1, 800, 10, 2, 1),
    (102, '350900996464',  'Riz parfume 5kg', 1, 1, 800, 10, 2, 1),
    (103, '895889366663',  'Riz parfume 5kg (orphelin)', 1, NULL, 800, 5, 2, 1),
    (104, '162520406996',  'Biere 33cl', 2, 2, 500, 20, 3, 1)");
$p->exec("INSERT INTO product_batches (id, product_id, shop_id, batch_number, stock, date_expiration) VALUES
    (201, 101, 1, 'L-A', 10, NULL),
    (202, 103, NULL, 'L-C', 5, NULL),
    (203, 104, 2, 'L-D', 20, NULL)");

echo "=== 2. AVANT migration : l'UNIQUE global bloque le meme code dans 2 boutiques ===\n";
try {
    $p->exec("INSERT INTO produits (code_barres, nom, category_id, shop_id, prix, stock, stock_minimum, taxe_id)
              VALUES ('5400141352573', 'Lait copie', 2, 2, 800, 0, 0, 1)");
    echo "   ✗ ACCEPTÉ (l'UNIQUE global ne bloque pas ?!)\n";
} catch (Throwable $e) {
    echo "   ✓ REFUSÉ : " . substr($e->getMessage(), 0, 90) . "\n";
}

echo "\n=== 3. Application de la migration (1re fois) ===\n";
$runner = dirname(__DIR__) . '/scripts/apply_migration.php';
$file   = dirname(__DIR__) . '/migrations/2026_12_05_produits_code_barres_par_boutique.sql';

// apply_migration.php lit la base via DB_NAME : on l'appelle avec l'env.
putenv('DB_NAME=' . DB);
$out = [];
$code = 0;
exec('php "' . $runner . '" "' . $file . '" 2>&1', $out, $code);
foreach ($out as $line) {
    echo '   ' . $line . "\n";
}
echo '   exit=' . $code . "\n";

echo "\n=== 4. Verification du schema ===\n";
foreach ($p->query("SHOW INDEX FROM produits") as $row) {
    printf("   %-30s %-14s %-6s seq=%d\n", $row['Key_name'], $row['Column_name'], $row['Non_unique'], $row['Seq_in_index']);
}
$col = $p->query("SELECT is_nullable FROM information_schema.columns
                   WHERE table_schema = DATABASE() AND table_name='produits' AND column_name='shop_id'")->fetchColumn();
echo "   shop_id null-able : " . var_export($col, true) . " (attendu : 'NO')\n";

echo "\n=== 5. Verification des DONNEES ===\n";
foreach ($p->query("SELECT id, code_barres, nom, shop_id FROM produits ORDER BY id") as $r) {
    printf("   #%-4d %-16s shop=%-6s %s\n", $r['id'], $r['code_barres'], $r['shop_id'], $r['nom']);
}
foreach ($p->query("SELECT id, product_id, shop_id, stock FROM product_batches ORDER BY id") as $r) {
    printf("   lot #%-4d produit=%-4d shop=%-6s stock=%s\n", $r['id'], $r['product_id'], $r['shop_id'], $r['stock']);
}

echo "\n=== 6. Le meme code-barres dans 2 boutiques est desormais ACCEPTE ===\n";
try {
    $p->exec("INSERT INTO produits (code_barres, nom, category_id, shop_id, prix, stock, stock_minimum, taxe_id)
              VALUES ('5400141352573', 'Lait copie', 2, 2, 800, 0, 0, 1)");
    echo "   ✓ ACCEPTÉ (shop 2 porte le meme code-barres que shop 1)\n";
} catch (Throwable $e) {
    echo "   ✗ REFUSÉ : " . $e->getMessage() . "\n";
}

echo "\n=== 7. Le doublon dans la MEME boutique est toujours REFUSE ===\n";
try {
    $p->exec("INSERT INTO produits (code_barres, nom, category_id, shop_id, prix, stock, stock_minimum, taxe_id)
              VALUES ('5400141352573', 'Lait doublon', 2, 2, 800, 0, 0, 1)");
    echo "   ✗ ACCEPTÉ (l'UNIQUE composite ne bloque pas ?!)\n";
} catch (Throwable $e) {
    echo "   ✓ REFUSÉ : " . substr($e->getMessage(), 0, 90) . "\n";
}

echo "\n=== 8. Un produit sans boutique est REFUSE par le schema ===\n";
try {
    $p->exec("INSERT INTO produits (code_barres, nom, category_id, shop_id, prix, stock, stock_minimum, taxe_id)
              VALUES ('9999999999999', 'Sans boutique', 2, NULL, 100, 0, 0, 1)");
    echo "   ✗ ACCEPTÉ (shop_id NULL passe ?!)\n";
} catch (Throwable $e) {
    echo "   ✓ REFUSÉ : " . substr($e->getMessage(), 0, 90) . "\n";
}

echo "\n=== 9. Deux lignes NULL ne peuvent plus coexister (fermeture du trou NULL) ===\n";
try {
    $p->exec("INSERT INTO produits (code_barres, nom, category_id, shop_id, prix, stock, stock_minimum, taxe_id)
              VALUES ('895889366663', 'Orphelin bis', 2, NULL, 100, 0, 0, 1)");
    echo "   ✗ ACCEPTÉ (le trou NULL est toujours ouvert ?!)\n";
} catch (Throwable $e) {
    echo "   ✓ REFUSÉ : " . substr($e->getMessage(), 0, 90) . "\n";
}

echo "\n=== 10. Rejouer la migration (idempotence) ===\n";
$out = [];
exec('php "' . $runner . '" "' . $file . '" 2>&1', $out, $code);
foreach ($out as $line) {
    echo '   ' . $line . "\n";
}
echo '   exit=' . $code . "\n";

echo "\n=== 11. Nettoyage ===\n";
pdo()->exec('DROP DATABASE IF EXISTS ' . DB);
echo "   base " . DB . " supprimee\n";
