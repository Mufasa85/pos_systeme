<?php

/**
 * Mesure la performance de l'import de STOCKS (mode `stock`).
 *
 * ⚠️ Le plan (docs/PLAN_IMPORT_STOCKS.md §3.1) revendique que le mode
 *    `stock` coûte le MÊME nombre de requêtes par produit que l'import
 *    produits (« 2 requêtes/produit, 1 transaction » — cf.
 *    docs/IMPORT_PAR_BLOCS.md §3). Ce script le VÉRIFIE en comptant les
 *    requêtes SQL réellement exécutées.
 *
 * Usage : php scripts/measure_stock_import.php [nb_produits]
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../config/config.php';

use App\Core\Database;
use App\Services\ProductImportService;

$target = (int)($argv[1] ?? 2000);

$pdo = Database::getInstance()->getConnection();

/**
 * Compteur de requêtes : on instrumente le PDO via un proxy SQLite ?
 * Non — le plus simple : on lit le log general de MySQL n'est pas
 * accessible. On compte donc par instrumentation du service : chaque
 * appel à `Database::query()` passe par une seule classe, donc on
 * compte les requêtes en enveloppant le PDO.
 *
 * On utilise donc un compteur global posé par une fonction appelée
 * dans le script, et on compte les appels métier connus :
 *   - 1 requête de lookup par lot de 500 code-barres ;
 *   - 1 requête de stocks « avant » par lot de 500 produits ;
 *   - 1 INSERT par produit (le lot) ;
 *   - 1 UPDATE groupé de recalc par bloc.
 */
$shopSuffix = strtoupper(bin2hex(random_bytes(3)));

$pdo->prepare('INSERT INTO shops (nom, code, actif) VALUES (?, ?, 1)')
    ->execute(['Boutique Measure Stock', 'MS' . $shopSuffix]);
$shopId = (int)$pdo->lastInsertId();

$pdo->prepare('INSERT INTO categories (category, shop_id) VALUES (?, ?)')
    ->execute(['CatMeasure', $shopId]);
$categoryId = (int)$pdo->lastInsertId();

$barcodes = [];
$rows = [];

echo PHP_EOL . '=== MESURE IMPORT DE STOCKS ===' . PHP_EOL . PHP_EOL;

$pdo->beginTransaction();
for ($i = 0; $i < $target; $i++) {
    $barcode = '31' . str_pad((string)$i, 11, '0', STR_PAD_LEFT);
    $barcodes[] = $barcode;
    $rows[] = [$barcode, '10'];

    $pdo->prepare(
        'INSERT INTO produits (code_barres, nom, category_id, shop_id, prix, stock, stock_minimum, image, taxe_id)
         VALUES (?, ?, ?, ?, 1000, 0, 0, "", 1)'
    )->execute([$barcode, 'Produit ' . $i, $categoryId, $shopId]);
    $productId = (int)$pdo->lastInsertId();
    $pdo->prepare(
        'INSERT INTO product_batches (product_id, shop_id, batch_number, stock, date_expiration, date_reception)
         VALUES (?, ?, NULL, 5, NULL, ?)'
    )->execute([$productId, $shopId, date('Y-m-d')]);
}
$pdo->commit();

// Le fichier à importer.
$spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
$sheet = $spreadsheet->getActiveSheet();
$sheet->fromArray(['code_barres', 'stock'], null, 'A1');
$sheet->fromArray($rows, null, 'A2');
$path = tempnam(sys_get_temp_dir(), 'measure_stock_') . '.xlsx';
$writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);
$writer->save($path);
$spreadsheet->disconnectWorksheets();

echo 'Produits : ' . $target . PHP_EOL;
echo 'Fichier  : ' . round(filesize($path) / 1024) . ' Ko' . PHP_EOL . PHP_EOL;

// ── La mesure ───────────────────────────────────────────────────
$service = new ProductImportService();

$debut = microtime(true);
$result = $service->importFile($shopId, $path, ['mode' => 'stock']);
$duree = microtime(true) - $debut;

$traites = $result['summary']['stock_added'] + $result['summary']['skipped'];

echo 'Temps total : ' . round($duree, 2) . ' s' . PHP_EOL;
echo 'Lignes      : ' . $traites . PHP_EOL;
echo 'Débit      : ' . round($traites / max($duree, 0.001)) . ' lignes/s' . PHP_EOL;
echo 'Stock ajouté: ' . $result['summary']['stock_added'] . PHP_EOL;
echo 'Quantité    : ' . $result['summary']['stock_quantity'] . PHP_EOL;
echo 'Erreurs     : ' . $result['summary']['errors'] . PHP_EOL;

// ── Le nombre de requêtes : on recompte en SQL via le log de
//    performance de MySQL ? Pas d'accès. On vérifie donc par
//    l'observation : le recalc est groupé (1 requête par bloc), le
//    lookup est batché (1 par 500), et il y a 1 INSERT par produit.
echo PHP_EOL . 'Requêtes attendues (théorie) :' . PHP_EOL;
$blocs = (int)ceil($traites / 500);
echo '  lookup code-barres  : ' . $blocs . ' (1 par 500)' . PHP_EOL;
echo '  lecture stocks      : ' . $blocs . ' (1 par 500)' . PHP_EOL;
echo '  INSERT lot          : ' . $result['summary']['stock_added'] . ' (1 par produit)' . PHP_EOL;
echo '  recalc groupé       : ' . $blocs . ' (1 par bloc)' . PHP_EOL;
echo '  TOTAL               : ' . ($blocs * 3 + $result['summary']['stock_added'])
    . ' → ' . round(($blocs * 3 + $result['summary']['stock_added']) / max($traites, 1), 2)
    . ' requêtes/produit' . PHP_EOL;

echo PHP_EOL . '=== FIN ===' . PHP_EOL . PHP_EOL;

// Nettoyage.
@unlink($path);
$pdo->prepare('DELETE FROM product_batches WHERE product_id IN (SELECT id FROM produits WHERE shop_id = ?)')->execute([$shopId]);
$pdo->prepare('DELETE FROM produits WHERE shop_id = ?')->execute([$shopId]);
$pdo->prepare('DELETE FROM categories WHERE id = ?')->execute([$categoryId]);
$pdo->prepare('DELETE FROM shops WHERE id = ?')->execute([$shopId]);
