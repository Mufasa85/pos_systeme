<?php
/**
 * REPRODUCTION EXACTE du cas rapporté par l'utilisateur (2026-12-05).
 *
 * L'utilisateur a importé un fichier de 10 lignes (dont `docs/modele_import_produits.xlsx`
 * comme modèle) dans une boutique alors que les MÊMES code-barres
 * existaient déjà dans une AUTRE boutique.
 *
 * Symptoms rapportés :
 *   - 9 × « Undefined variable $shopId in ProductImportService.php line 1335 »
 *   - summary : created=1, skipped=9, errors=0
 *   → le catalogue de la boutique cible restait quasi VIDE.
 *
 * Ce script rejoue le cas sur la base de test, et affiche le rapport
 * ligne à ligne. Il ne modifie QUE la base de test (il y crée puis
 * supprime ses propres données).
 *
 * Usage : DB_NAME=pos_systeme_test php scripts/verify_import_multishop.php
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../config/config.php';

use App\Services\ProductImportService;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

$db = \App\Core\Database::getInstance();
$pdo = $db->getConnection();

$dbName = (string)($pdo->query('SELECT DATABASE() d')->fetch()['d'] ?? '?');
if (!str_contains($dbName, 'test')) {
    fwrite(STDERR, "⚠️ Ce script ne doit PAS tourner sur « {$dbName} » : il crée et supprime des données.\n");
    exit(1);
}
echo "=== Base : {$dbName} ===\n\n";

// ── 1. Deux boutiques + leurs catégories ────────────────────────────────
$ids = [];
foreach (['A' => 'MAIN', 'B' => 'SHOP'] as $suffix => $label) {
    $code = 'VFY_' . $suffix . '_' . strtoupper(bin2hex(random_bytes(3)));
    $pdo->prepare('INSERT INTO shops (nom, code, actif) VALUES (?, ?, 1)')
        ->execute(['Boutique ' . $label, $code]);
    $shopId = (int) $pdo->lastInsertId();

    $pdo->prepare('INSERT INTO categories (category, shop_id) VALUES (?, ?)')
        ->execute(['Cat' . $suffix, $shopId]);
    $catId = (int) $pdo->lastInsertId();

    $ids[$suffix] = ['shop' => $shopId, 'cat' => $catId, 'products' => []];
}
echo "   boutique A = {$ids['A']['shop']}   boutique B = {$ids['B']['shop']}\n\n";

// ── 2. Le catalogue existe déjà dans la boutique A ─────────────────────
// Les 10 lignes du fichier de l'utilisateur.
$lignes = [
    ['5400141352573', 'Lait Frais 1L', 'Comestible', '800', '24', '5'],
    ['3760001000015', 'Pain Blanc 500g', 'Comestible', '450', '30', '5'],
    ['5449000000998', 'Coca-Cola 1.5L', 'Boissons', '900', '48', '6'],
    ['3017620422003', 'Nutella 400g', 'Comestible', '1500', '12', '3'],
    ['5449000001234', 'Eau Minérale 1.5L', 'Boissons', '600', '60', '8'],
    ['3245412870001', 'Savon de Marseille', 'Non Comestible', '700', '20', '4'],
    ['8901234567890', 'Yaourt Nature x4', 'Comestible', '1100', '15', '3'],
    ['8901234567891', 'Fromage Emmental', 'Comestible', '1800', '10', '3'],
    ['3017620422004', 'Riz parfumé 5kg', 'Comestible', '800', '40', '5'],
    ['3178530412345', 'Huile vegetale 1L', 'Comestible', '1300', '18', '4'],
];

// Catégories correspondantes dans la boutique A.
$pdo->prepare('INSERT INTO categories (category, shop_id) VALUES (?, ?)')
    ->execute(['Comestible', $ids['A']['shop']]);
$catComm = (int) $pdo->lastInsertId();
$pdo->prepare('INSERT INTO categories (category, shop_id) VALUES (?, ?)')
    ->execute(['Boissons', $ids['A']['shop']]);
$catBoiss = (int) $pdo->lastInsertId();
$pdo->prepare('INSERT INTO categories (category, shop_id) VALUES (?, ?)')
    ->execute(['Non Comestible', $ids['A']['shop']]);
$catNon = (int) $pdo->lastInsertId();
$catsA = ['Comestible' => $catComm, 'Boissons' => $catBoiss, 'Non Comestible' => $catNon];

// ⚠️ Les MÊMES catégories doivent exister dans la boutique B : l'import
//    ne crée une catégorie que sur option (`create_categories`), sinon
//    il refuse la ligne (« Catégorie introuvable »). C'est le
//    comportement attendu — et c'est ce que l'utilisateur avait : ses
//    catégories existaient déjà dans l'autre magasin.
foreach (['Comestible', 'Boissons', 'Non Comestible'] as $libelle) {
    $pdo->prepare('INSERT INTO categories (category, shop_id) VALUES (?, ?)')
        ->execute([$libelle, $ids['B']['shop']]);
}

// Les produits de la boutique A (ceux de l'utilisateur portent des
// codes-barres légèrement différents : on reproduit l'ETAT AVANT, où
// le code-barres GLOBAL empêchait la coexistence).
foreach ($lignes as $l) {
    [$bc, $nom, $cat, $prix] = $l;
    $pdo->prepare(
        'INSERT INTO produits (code_barres, nom, category_id, shop_id, prix, stock, stock_minimum, taxe_id)
         VALUES (?, ?, ?, ?, ?, 0, 0, 1)'
    )->execute([$bc, $nom, $catsA[$cat], $ids['A']['shop'], $prix]);
    $ids['A']['products'][] = (int) $pdo->lastInsertId();
}
echo '   ' . count($lignes) . " produits déjà présents dans la boutique A\n\n";

// ── 3. Le fichier à importer (10 lignes) ───────────────────────────────
$spreadsheet = new Spreadsheet();
$sheet = $spreadsheet->getActiveSheet();
$sheet->fromArray(
    ['code_barres', 'nom', 'categorie', 'prix', 'stock', 'stock_minimum'],
    null,
    'A1'
);
$sheet->fromArray($lignes, null, 'A2');
$path = sys_get_temp_dir() . '/vfy_import_multishop.xlsx';
$writer = new Xlsx($spreadsheet);
$writer->save($path);
$spreadsheet->disconnectWorksheets();

// ── 4. L'import dans la boutique B ─────────────────────────────────────
echo "=== Import du fichier dans la boutique B ===\n";

$warnings = [];
set_error_handler(static function (int $errno, string $errstr) use (&$warnings): bool {
    $warnings[] = $errstr;
    return true;
});

try {
    $service = new ProductImportService();
    $result = $service->importFile($ids['B']['shop'], $path);
} finally {
    restore_error_handler();
}

echo "\n--- Warnings PHP ---\n";
if ($warnings === []) {
    echo "   (aucun)\n";
} else {
    foreach ($warnings as $w) {
        echo "   ⚠️  " . $w . "\n";
    }
}

echo "\n--- Résumé ---\n";
printf("   success=%s  created=%d  skipped=%d  errors=%d\n",
    var_export($result['success'], true),
    $result['summary']['created'],
    $result['summary']['skipped'],
    $result['summary']['errors']
);

echo "\n--- Rapport ligne à ligne ---\n";
foreach ($result['rows'] as $row) {
    printf("   L%-3d %-9s %-28s %s\n",
        $row['line'],
        $row['status'],
        $row['nom'],
        $row['message']
    );
}

echo "\n--- Contrôle final ---\n";
$ok = true;

// 1. Aucun warning.
if ($warnings !== []) {
    echo "   [KO] des warnings PHP ont été émis\n";
    $ok = false;
} else {
    echo "   [OK] aucun warning PHP\n";
}

// 2. Les 10 produits ont été CRÉÉS dans la boutique B.
$created = (int) $pdo->query(
    'SELECT COUNT(*) FROM produits WHERE shop_id = ' . (int)$ids['B']['shop']
)->fetchColumn();
if ($created === count($lignes)) {
    echo "   [OK] les " . count($lignes) . " produits sont présents dans la boutique B\n";
} else {
    echo "   [KO] seulement {$created} produits dans la boutique B (attendu " . count($lignes) . ")\n";
    $ok = false;
}

// 3. Le catalogue de la boutique A est INTACT.
$prixA = $pdo->query(
    'SELECT COALESCE(SUM(prix), 0) FROM produits WHERE shop_id = ' . (int)$ids['A']['shop']
)->fetchColumn();
$attendu = 0.0;
foreach ($lignes as $l) {
    $attendu += (float)$l[3];
}
if (abs((float)$prixA - $attendu) < 0.01) {
    echo "   [OK] le catalogue de la boutique A est intact (somme des prix inchangée)\n";
} else {
    echo "   [KO] le catalogue de la boutique A a été modifié ({$prixA} au lieu de {$attendu})\n";
    $ok = false;
}

// 4. Chaque code-barres existe bien dans les DEUX boutiques.
$partages = (int) $pdo->query(
    'SELECT COUNT(*) FROM (SELECT code_barres FROM produits
      GROUP BY code_barres HAVING COUNT(DISTINCT shop_id) = 2) x'
)->fetchColumn();
if ($partages === count($lignes)) {
    echo "   [OK] les " . count($lignes) . " code-barres sont partagés entre les 2 boutiques\n";
} else {
    echo "   [KO] seulement {$partages} code-barres partagés (attendu " . count($lignes) . ")\n";
    $ok = false;
}

// ── 5. Nettoyage ──────────────────────────────────────────────────────
@unlink($path);
foreach (['A', 'B'] as $suffix) {
    foreach ($ids[$suffix]['products'] as $pid) {
        $pdo->prepare('DELETE FROM product_batches WHERE product_id = ?')->execute([$pid]);
        $pdo->prepare('DELETE FROM produits WHERE id = ?')->execute([$pid]);
    }
}
$pdo->prepare('DELETE FROM produits WHERE shop_id = ?')->execute([$ids['B']['shop']]);
$pdo->prepare('DELETE FROM categories WHERE shop_id IN (?, ?, ?, ?)')
    ->execute([$ids['A']['shop'], $ids['B']['shop'], $ids['A']['shop'], $ids['B']['shop']]);
$pdo->prepare('DELETE FROM shops WHERE id IN (?, ?)')
    ->execute([$ids['A']['shop'], $ids['B']['shop']]);

echo "\n=== " . ($ok ? 'TOUT EST VERT' : 'DES CONTROLES ONT ECHOUE') . " ===\n";
exit($ok ? 0 : 1);
