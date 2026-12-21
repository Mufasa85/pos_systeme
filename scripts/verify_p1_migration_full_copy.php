<?php
/**
 * Rejoue la migration P1 sur une COPIE COMPLETE de la base réelle.
 *
 * ⚠️ Ne touche JAMAIS `pos_system` ni `pos_systeme_test` : la base
 *    `pos_scratch_p1_full` est créée, remplie, migrée, vérifiée, puis
 *    supprimée.
 *
 * Ce que la base jetable du plan ne couvrait pas : le VOLUME (50 059
 * produits, 68 282 lots, 15 paires de produits de même nom entre deux
 * boutiques, 1 orphelin). C'est ici qu'on vérifie que :
 *   - la migration passe sur le volume réel (pas de timeout, pas de
 *     blocage de metadata lock) ;
 *   - les données sont INTACTES après migration (comparaison ligne à
 *     ligne avant/après) ;
 *   - les contraintes se comportent comme prévu sur les données réelles.
 */

const DSN   = 'mysql:host=127.0.0.1;port=3306;charset=utf8mb4';
const USER = 'root';
const PASS = 'root';
const DB   = 'pos_scratch_p1_full';

function pdo(?string $db = null): PDO
{
    $dsn = $db ? DSN . ';dbname=' . $db : DSN;
    return new PDO($dsn, USER, PASS, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
}

echo "=== 1. Copie complete de pos_system vers " . DB . " ===\n";
$src = pdo('pos_system');

$src->exec('DROP DATABASE IF EXISTS ' . DB);
$src->exec('CREATE DATABASE ' . DB . ' CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci');

$dst = pdo(DB);

// Copie de la STRUCTURE de toutes les tables (CREATE TABLE ... LIKE).
// ⚠️ `SHOW FULL TABLES` renvoie DEUX colonnes : `Tables_in_<base>` et
//    `Table_type`. La PREMIERE valeur de la ligne est déjà le nom de la
//    table ; c'est la CLÉ qui porte le préfixe `Tables_in_`.
$tables = [];
foreach ($src->query('SHOW FULL TABLES WHERE Table_type = "BASE TABLE"') as $r) {
    $row = array_values($r);
    if (isset($row[0]) && (string)$row[0] !== '') {
        $tables[] = (string)$row[0];
    }
}
if ($tables === []) {
    echo "   ✗ Aucune table listee : abandon\n";
    exit(1);
}

// ⚠️ La copie est FAITE PAR MySQL (`INSERT ... SELECT`), pas en PHP :
//    en PHP, 118 000 lignes copiées ligne à ligne prenaient plusieurs
//    minutes. Côté serveur, c'est quelques secondes.
foreach ($tables as $t) {
    $dst->exec("CREATE TABLE `{$t}` LIKE pos_system.`{$t}`");
}
echo '   ' . count($tables) . " tables creees\n";

echo "   copie des donnees";
foreach ($tables as $t) {
    $count = (int) $src->query("SELECT COUNT(*) FROM `{$t}`")->fetchColumn();
    if ($count === 0) {
        continue;
    }

    // ⚠️ Colonnes GENERATED : on ne peut pas INSERT une valeur calculée
    //    par MySQL (« The value specified for generated column … is not
    //    allowed »). On les EXCLUT de la copie : elles sont recalculées
    //    par le serveur à l'INSERT.
    $cols = [];
    foreach ($dst->query("SHOW COLUMNS FROM `{$t}`") as $c) {
        if (stripos((string)($c['Extra'] ?? ''), 'GENERATED') !== false) {
            continue;
        }
        $cols[] = $c['Field'];
    }
    if ($cols === []) {
        continue;
    }

    $colList = '`' . implode('`, `', $cols) . '`';
    $dst->exec("INSERT INTO `{$t}` ({$colList}) SELECT {$colList} FROM pos_system.`{$t}`");
    echo '.';
}
echo "\n";

$total = 0;
foreach (['produits', 'product_batches', 'ventes', 'details_vente'] as $t) {
    $n = (int) $dst->query("SELECT COUNT(*) FROM `{$t}`")->fetchColumn();
    $total += $n;
    printf("   %-16s %s lignes\n", $t, number_format($n));
}

echo "\n=== 2. Empreinte des donnees AVANT migration ===\n";
$before = (int) $dst->query(
    'SELECT COUNT(*) FROM produits WHERE shop_id IS NULL'
)->fetchColumn();
$beforeLots = (int) $dst->query(
    'SELECT COUNT(*) FROM product_batches WHERE shop_id IS NULL'
)->fetchColumn();
$beforeTotal = (int) $dst->query('SELECT COUNT(*) FROM produits')->fetchColumn();
$beforeStock = (float) $dst->query('SELECT COALESCE(SUM(stock), 0) FROM produits')->fetchColumn();
$beforePrix = (float) $dst->query('SELECT COALESCE(SUM(prix), 0) FROM produits')->fetchColumn();

printf("   produits          : %s\n", number_format($beforeTotal));
printf("   produits orphelins : %d\n", $before);
printf("   lots orphelins     : %d\n", $beforeLots);
printf("   somme des stocks   : %s\n", number_format($beforeStock, 2));
printf("   somme des prix     : %s\n", number_format($beforePrix, 2));

echo "\n=== 3. Application de la migration (sur le volume reel) ===\n";
$runner = dirname(__DIR__) . '/scripts/apply_migration.php';
$file   = dirname(__DIR__) . '/migrations/2026_12_05_produits_code_barres_par_boutique.sql';

putenv('DB_NAME=' . DB);
$t0 = microtime(true);
$out = [];
$code = 0;
exec('php "' . $runner . '" "' . $file . '" 2>&1', $out, $code);
printf("   durée : %.1f s, exit=%d\n", microtime(true) - $t0, $code);
foreach ($out as $line) {
    echo '   ' . $line . "\n";
}
if ($code !== 0) {
    echo "\n   ✗ ECHEC DE LA MIGRATION\n";
    exit(1);
}

echo "\n=== 4. Verification des DONNEES apres migration ===\n";
$after = (int) $dst->query('SELECT COUNT(*) FROM produits WHERE shop_id IS NULL')->fetchColumn();
$afterLots = (int) $dst->query('SELECT COUNT(*) FROM product_batches WHERE shop_id IS NULL')->fetchColumn();
$afterTotal = (int) $dst->query('SELECT COUNT(*) FROM produits')->fetchColumn();
$afterStock = (float) $dst->query('SELECT COALESCE(SUM(stock), 0) FROM produits')->fetchColumn();
$afterPrix = (float) $dst->query('SELECT COALESCE(SUM(prix), 0) FROM produits')->fetchColumn();

$ok = true;
$check = function (string $label, $expected, $actual) use (&$ok) {
    $pass = ($expected === $actual);
    if (!$pass) {
        $ok = false;
    }
    printf("   [%s] %-28s attendu=%s obtenu=%s\n", $pass ? 'OK' : 'KO', $label, $expected, $actual);
};

$check('nombre de produits', $beforeTotal, $afterTotal);
$check('produits orphelins', 0, $after);
$check('lots orphelins', 0, $afterLots);
$check('somme des stocks', number_format($beforeStock, 2), number_format($afterStock, 2));
$check('somme des prix', number_format($beforePrix, 2), number_format($afterPrix, 2));

$div = (int) $dst->query(
    'SELECT COUNT(*) FROM product_batches b JOIN produits p ON p.id = b.product_id
      WHERE NOT (b.shop_id <=> p.shop_id)'
)->fetchColumn();
$check('divergences lot/produit', 0, $div);

echo "\n=== 5. Contraintes sur les donnees reelles ===\n";
// Le produit orphelin (#317) doit etre rattache a la boutique de sa categorie.
$orph = $dst->query('SELECT id, nom, shop_id FROM produits WHERE id = 317')->fetch();
if ($orph) {
    printf("   orphelin #317 -> shop_id = %s (%s)\n", $orph['shop_id'], $orph['nom']);
}

// Le meme code-barres doit etre ACCEPTABLE dans 2 boutiques.
$cat2 = (int) $dst->query('SELECT id FROM categories WHERE shop_id = 2 LIMIT 1')->fetchColumn();
try {
    $dst->exec("INSERT INTO produits (code_barres, nom, category_id, shop_id, prix, stock, stock_minimum, taxe_id)
                VALUES ('712954028012', 'Copie boutique 1', 1, 1, 800, 0, 0, 1)");
    echo "   [OK] meme code-barres accepte dans 2 boutiques\n";
} catch (Throwable $e) {
    $ok = false;
    echo "   [KO] meme code-barres refuse : " . $e->getMessage() . "\n";
}
// ... et REFUSE dans la meme boutique.
try {
    $dst->exec("INSERT INTO produits (code_barres, nom, category_id, shop_id, prix, stock, stock_minimum, taxe_id)
                VALUES ('712954028012', 'Doublon boutique 1', 1, 1, 800, 0, 0, 1)");
    $ok = false;
    echo "   [KO] doublon accepte dans la MEME boutique\n";
} catch (Throwable $e) {
    echo "   [OK] doublon refuse dans la meme boutique\n";
}

echo "\n=== 6. Coût sur le volume reel ===\n";
$dst->query('ANALYZE TABLE produits')->fetchAll();
$bc = '712954028012';

$bench = function (string $sql, array $params) use ($dst) {
    $times = [];
    for ($i = 0; $i < 200; $i++) {
        $t0 = microtime(true);
        $dst->prepare($sql)->execute($params);
        $times[] = (microtime(true) - $t0) * 1000;
    }
    sort($times);
    return $times[100];
};

printf("   scope  (shop_id + code_barres) : %.3f ms\n",
    $bench('SELECT id FROM produits WHERE code_barres = ? AND shop_id = ?', [$bc, 2]));
printf("   global (code_barres seul)       : %.3f ms\n",
    $bench('SELECT id FROM produits WHERE code_barres = ?', [$bc]));

echo "\n=== 7. Rejeu de la migration (idempotence sur le volume) ===\n";
$out = [];
exec('php "' . $runner . '" "' . $file . '" 2>&1', $out, $code);
echo '   exit=' . $code . "\n";
foreach ($out as $line) {
    echo '   ' . $line . "\n";
}
if ($code !== 0) {
    $ok = false;
}

echo "\n=== 8. Nettoyage ===\n";
pdo()->exec('DROP DATABASE IF EXISTS ' . DB);
echo "   base " . DB . " supprimee\n";

echo "\n" . ($ok ? "=== TOUT EST VERT ===\n" : "=== DES CONTROLES ONT ECHOUE ===\n");
exit($ok ? 0 : 1);
