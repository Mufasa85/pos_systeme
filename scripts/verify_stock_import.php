<?php

/**
 * Vérification bout-en-bout du mode « import de stocks ».
 *
 * Ce script n'est PAS un test PHPUnit : c'est une preuve exécutée sur une
 * base JETABLE (pos_systeme_test), qui montre le comportement réel du
 * chemin complet :
 *
 *   1. génération du modèle .xlsx « stocks » ;
 *   2. import de ce modèle tel quel (round-trip) ;
 *   3. import d'un fichier `{code_barres, stock}` minimal ;
 *   4. preuve que le stock d'une autre boutique n'est pas touché ;
 *   5. preuve que le mode `update` REMPLACE le stock.
 *
 * Usage : php scripts/verify_stock_import.php
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../config/config.php';

use App\Core\Database;
use App\Services\ProductImportService;

$pdo = Database::getInstance()->getConnection();

$shopSuffix = strtoupper(bin2hex(random_bytes(3)));
$barcode = '301762' . random_int(1000000, 9999999);
$otherBarcode = '405874' . random_int(1000000, 9999999);

$shopId = 0;
$otherShopId = 0;
$categoryId = 0;
$tmpFiles = [];

function out(string $label, $value = null): void
{
    if ($value === null) {
        echo $label . PHP_EOL;
        return;
    }
    echo str_pad($label, 46, '.') . ' ' . $value . PHP_EOL;
}

function makeXlsx(array $headers, array $rows): string
{
    $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
    $sheet = $spreadsheet->getActiveSheet();
    $sheet->fromArray($headers, null, 'A1');
    if (!empty($rows)) {
        $sheet->fromArray($rows, null, 'A2');
    }
    $path = tempnam(sys_get_temp_dir(), 'verify_stock_') . '.xlsx';
    $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);
    $writer->save($path);
    $spreadsheet->disconnectWorksheets();

    return $path;
}

function stockOf(PDO $pdo, string $barcode): float
{
    $stmt = $pdo->prepare(
        'SELECT COALESCE(SUM(b.stock), 0) AS total
         FROM product_batches b
         INNER JOIN produits p ON p.id = b.product_id
         WHERE p.code_barres = ?'
    );
    $stmt->execute([$barcode]);

    return (float)$stmt->fetch()['total'];
}

function productOf(PDO $pdo, string $barcode): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM produits WHERE code_barres = ?');
    $stmt->execute([$barcode]);
    $row = $stmt->fetch();

    return $row === false ? null : $row;
}

try {
    // ── Mise en place ─────────────────────────────────────────────
    $pdo->prepare('INSERT INTO shops (nom, code, actif) VALUES (?, ?, 1)')
        ->execute(['Boutique Verify Stock', 'VS' . $shopSuffix]);
    $shopId = (int)$pdo->lastInsertId();

    $pdo->prepare('INSERT INTO shops (nom, code, actif) VALUES (?, ?, 1)')
        ->execute(['Boutique Verify Stock 2', 'VS2' . $shopSuffix]);
    $otherShopId = (int)$pdo->lastInsertId();

    $pdo->prepare('INSERT INTO categories (category, shop_id) VALUES (?, ?)')
        ->execute(['CatVerify', $shopId]);
    $categoryId = (int)$pdo->lastInsertId();

    // ── 1. Le modèle .xlsx « stocks » ─────────────────────────────
    // ⚠️ AUCUNE sortie avant l'appel : `sendStockTemplate()` envoie des
    //    en-têtes HTTP, et PHP refuse de les modifier si la sortie a
    //    déjà commencé (« headers already sent »). Le binaire est donc
    //    écrit DIRECTEMENT dans un fichier, sans `ob_start()`.
    $service = new ProductImportService();
    $modelPath = tempnam(sys_get_temp_dir(), 'verify_model_') . '.xlsx';

    ob_start();
    $service->sendStockTemplate();
    $modelBinary = ob_get_clean();

    file_put_contents($modelPath, $modelBinary);
    $tmpFiles[] = $modelPath;

    out('1. Modèle stocks généré', strlen($modelBinary) . ' octets');

    echo PHP_EOL . '=== VÉRIFICATION IMPORT DE STOCKS ===' . PHP_EOL . PHP_EOL;

    $spreadsheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($modelPath);
    $sheet = $spreadsheet->getActiveSheet();
    $headers = [];
    for ($c = 1; $c <= 4; $c++) {
        $headers[] = $sheet->getCell([$c, 1])->getValue();
    }
    out('   Colonnes du modèle', implode(', ', $headers));
    out('   Format code_barres', $sheet->getStyle('A:A')->getNumberFormat()->getFormatCode());
    $spreadsheet->disconnectWorksheets();

    // ── 2. Produit de référence ───────────────────────────────────
    $pdo->prepare(
        'INSERT INTO produits (code_barres, nom, category_id, shop_id, prix, stock, stock_minimum, image, taxe_id)
         VALUES (?, ?, ?, ?, 2500, 0, 5, "", 1)'
    )->execute([$barcode, 'Lait Frais 1L', $categoryId, $shopId]);
    $productId = (int)$pdo->lastInsertId();

    $pdo->prepare(
        'INSERT INTO product_batches (product_id, shop_id, batch_number, stock, date_expiration, date_reception)
         VALUES (?, ?, NULL, 10, NULL, ?)'
    )->execute([$productId, $shopId, date('Y-m-d')]);

    // Produit d'une AUTRE boutique.
    $pdo->prepare(
        'INSERT INTO produits (code_barres, nom, category_id, shop_id, prix, stock, stock_minimum, image, taxe_id)
         VALUES (?, ?, ?, ?, 1000, 0, 0, "", 1)'
    )->execute([$otherBarcode, 'Produit Autre Boutique', $categoryId, $otherShopId]);
    $otherProductId = (int)$pdo->lastInsertId();
    $pdo->prepare(
        'INSERT INTO product_batches (product_id, shop_id, batch_number, stock, date_expiration, date_reception)
         VALUES (?, ?, NULL, 50, NULL, ?)'
    )->execute([$otherProductId, $otherShopId, date('Y-m-d')]);

    out('2. Produit de référence', $barcode . ' (stock 10)');

    // ── 3. Import d'un fichier MINIMAL {code_barres, stock} ──────
    $minimalPath = makeXlsx(
        ['code_barres', 'stock'],
        [
            [$barcode, '15'],
            [$otherBarcode, '30'],        // autre boutique : doit être ignoré
            ['9999999999999', '99'],      // inconnu : doit être ignoré
            [$barcode, '-5'],             // négatif : doit être refusé
            [$barcode, '0'],              // nul : ignoré
        ]
    );
    $tmpFiles[] = $minimalPath;

    $result = $service->importFile($shopId, $minimalPath, ['mode' => 'stock']);

    out('3. Import {code_barres, stock}');
    out('   success', var_export($result['success'], true));
    out('   stock_added (produits mis à jour)', $result['summary']['stock_added']);
    out('   stock_quantity (quantité totale)', $result['summary']['stock_quantity']);
    out('   skipped', $result['summary']['skipped']);
    out('   errors', $result['summary']['errors']);

    echo PHP_EOL . '   Rapport ligne à ligne :' . PHP_EOL;
    foreach ($result['rows'] as $row) {
        out(
            '     L' . $row['line'] . ' [' . $row['status'] . ']',
            ($row['nom'] !== '' ? $row['nom'] . ' — ' : '') . $row['message']
        );
    }

    // ── 4. Vérifications ──────────────────────────────────────────
    echo PHP_EOL . '4. Contrôles :' . PHP_EOL;

    $product = productOf($pdo, $barcode);
    out('   Stock du produit (10 + 15)', stockOf($pdo, $barcode));
    out('   → attendu 25', stockOf($pdo, $barcode) == 25.0 ? 'OK' : 'ÉCHEC');

    out('   Nom du produit (doit rester inchangé)',
        $product['nom'] === 'Lait Frais 1L' ? 'OK (' . $product['nom'] . ')' : 'ÉCHEC (' . $product['nom'] . ')');
    out('   Prix du produit (doit rester 2500)',
        (float)$product['prix'] == 2500.0 ? 'OK' : 'ÉCHEC (' . $product['prix'] . ')');
    out('   Seuil d\'alerte (doit rester 5)',
        (float)$product['stock_minimum'] == 5.0 ? 'OK' : 'ÉCHEC (' . $product['stock_minimum'] . ')');
    out('   produits.stock dénormalisé (doit suivre les lots)',
        (float)$product['stock'] == stockOf($pdo, $barcode) ? 'OK' : 'ÉCHEC');

    out('   Stock de l\'autre boutique (doit rester 50)',
        stockOf($pdo, $otherBarcode) == 50.0 ? 'OK' : 'ÉCHEC (' . stockOf($pdo, $otherBarcode) . ')');
    out('   Produit inconnu créé ?',
        productOf($pdo, '9999999999999') === null ? 'NON (OK)' : 'OUI (ÉCHEC)');

    $batchStmt = $pdo->prepare(
        'SELECT batch_number, stock, date_reception FROM product_batches WHERE product_id = ? ORDER BY id'
    );
    $batchStmt->execute([$productId]);
    $batches = $batchStmt->fetchAll();
    out('   Nombre de lots', count($batches));
    out('   Dernier lot : batch_number / stock / date_reception',
        $batches[count($batches) - 1]['batch_number'] . ' / '
        . $batches[count($batches) - 1]['stock'] . ' / '
        . $batches[count($batches) - 1]['date_reception']);
    out('   → tag attendu IMPORT-' . date('Y-m-d'),
        $batches[count($batches) - 1]['batch_number'] === 'IMPORT-' . date('Y-m-d') ? 'OK' : 'ÉCHEC');

    // ── 5. Le mode `update` REMPLACE le stock ─────────────────────
    echo PHP_EOL . '5. Mode update (remplace le stock) :' . PHP_EOL;

    $updatePath = makeXlsx(
        ['code_barres', 'nom', 'categorie', 'prix', 'stock'],
        [[$barcode, 'Lait Frais 1L', 'CatVerify', '2600', '20']]
    );
    $tmpFiles[] = $updatePath;

    $before = stockOf($pdo, $barcode);
    $service->importFile($shopId, $updatePath, ['mode' => 'update']);
    $after = stockOf($pdo, $barcode);

    out('   Stock avant', $before);
    out('   Stock après (doit être 20, pas ' . $before . ' + 20)', $after);
    out('   → remplacé, pas ajouté', $after == 20.0 ? 'OK' : 'ÉCHEC');

    $product = productOf($pdo, $barcode);
    out('   Prix mis à jour (2600)', (float)$product['prix'] == 2600.0 ? 'OK' : 'ÉCHEC');

    // ── 6. Un fichier SANS colonne stock ne touche pas au stock ──
    echo PHP_EOL . '6. Mode update sans colonne stock :' . PHP_EOL;

    $noStockPath = makeXlsx(
        ['code_barres', 'nom', 'categorie', 'prix'],
        [[$barcode, 'Lait Frais 1L', 'CatVerify', '2700']]
    );
    $tmpFiles[] = $noStockPath;

    $service->importFile($shopId, $noStockPath, ['mode' => 'update']);
    out('   Stock (doit rester 20)', stockOf($pdo, $barcode));
    out('   → intact', stockOf($pdo, $barcode) == 20.0 ? 'OK' : 'ÉCHEC');

    echo PHP_EOL . '=== FIN ===' . PHP_EOL . PHP_EOL;
} catch (\Throwable $e) {
    echo PHP_EOL . 'ERREUR : ' . $e->getMessage() . PHP_EOL;
    echo $e->getTraceAsString() . PHP_EOL;
} finally {
    // Nettoyage : la base de test doit rester comme on l'a trouvée.
    foreach ($tmpFiles as $file) {
        if (is_file($file)) {
            @unlink($file);
        }
    }

    try {
        foreach ([$barcode, $otherBarcode, '9999999999999'] as $bc) {
            $ids = $pdo->prepare('SELECT id FROM produits WHERE code_barres = ?');
            $ids->execute([$bc]);
            foreach ($ids->fetchAll() as $row) {
                $pdo->prepare('DELETE FROM product_batches WHERE product_id = ?')->execute([$row['id']]);
                $pdo->prepare('DELETE FROM produits WHERE id = ?')->execute([$row['id']]);
            }
        }
        if ($categoryId) {
            $pdo->prepare('DELETE FROM categories WHERE id = ?')->execute([$categoryId]);
        }
        if ($shopId) {
            $pdo->prepare('DELETE FROM shops WHERE id = ?')->execute([$shopId]);
        }
        if ($otherShopId) {
            $pdo->prepare('DELETE FROM shops WHERE id = ?')->execute([$otherShopId]);
        }
    } catch (\Throwable $e) {
        echo 'ERREUR lors du nettoyage : ' . $e->getMessage() . PHP_EOL;
    }
}
