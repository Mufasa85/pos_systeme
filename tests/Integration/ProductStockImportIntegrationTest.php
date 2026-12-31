<?php

namespace Tests\Integration;

use App\Core\Database;
use App\Services\ProductImportService;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\TestCase;

/**
 * Import de STOCKS (mode `stock`) — réapprovisionnement sans toucher au
 * reste du catalogue.
 *
 * ⚠️ Ce que ce test verrouille :
 *   - le stock du fichier est AJOUTÉ au stock courant (pas remplacé) ;
 *   - un lot est créé, taggé `IMPORT-<date>` ;
 *   - AUCUNE donnée du produit n'est modifiée (nom, prix, catégorie…) ;
 *   - un code-barres inconnu n'est PAS créé (il est ignoré) ;
 *   - le stock d'une AUTRE boutique n'est jamais touché ;
 *   - une quantité nulle ou négative n'écrit rien ;
 *   - le repli par nom fonctionne, et un nom ambigu est écarté ;
 *   - les colonnes dénormalisées (stock, available_stock) suivent les lots ;
 *   - le mode `update` REMPLACE le stock (et ne le touche pas si le
 *     fichier n'a pas de colonne stock).
 */
class ProductStockImportIntegrationTest extends TestCase
{
    private static $pdo;
    private $shopId;
    private $otherShopId;
    private $categoryId;
    private $tmpFiles = [];
    private $createdBarcodes = [];

    public static function setUpBeforeClass(): void
    {
        self::$pdo = Database::getInstance()->getConnection();
    }

    protected function setUp(): void
    {
        $code = 'STK' . strtoupper(bin2hex(random_bytes(3)));
        self::$pdo->prepare(
            'INSERT INTO shops (nom, code, actif) VALUES (?, ?, 1)'
        )->execute(['Boutique Test Stock', $code]);
        $this->shopId = (int)self::$pdo->lastInsertId();

        // Une seconde boutique : sert à prouver que son stock n'est jamais
        // touché par un import ciblant la première.
        $code2 = 'STK' . strtoupper(bin2hex(random_bytes(3)));
        self::$pdo->prepare(
            'INSERT INTO shops (nom, code, actif) VALUES (?, ?, 1)'
        )->execute(['Boutique Test Stock 2', $code2]);
        $this->otherShopId = (int)self::$pdo->lastInsertId();

        self::$pdo->prepare(
            'INSERT INTO categories (category, shop_id) VALUES (?, ?)'
        )->execute(['CatStock', $this->shopId]);
        $this->categoryId = (int)self::$pdo->lastInsertId();
    }

    protected function tearDown(): void
    {
        foreach ($this->tmpFiles as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        $this->tmpFiles = [];

        foreach ($this->createdBarcodes as $barcode) {
            $ids = self::$pdo->prepare('SELECT id FROM produits WHERE code_barres = ?');
            $ids->execute([$barcode]);
            foreach ($ids->fetchAll() as $row) {
                self::$pdo->prepare('DELETE FROM product_batches WHERE product_id = ?')->execute([$row['id']]);
                self::$pdo->prepare('DELETE FROM produits WHERE id = ?')->execute([$row['id']]);
            }
        }
        $this->createdBarcodes = [];

        if ($this->categoryId) {
            self::$pdo->prepare('DELETE FROM categories WHERE id = ?')->execute([$this->categoryId]);
            $this->categoryId = 0;
        }
        if ($this->shopId) {
            self::$pdo->prepare('DELETE FROM shops WHERE id = ?')->execute([$this->shopId]);
            $this->shopId = 0;
        }
        if ($this->otherShopId) {
            self::$pdo->prepare('DELETE FROM shops WHERE id = ?')->execute([$this->otherShopId]);
            $this->otherShopId = 0;
        }
    }

    // MARK: Helpers

    /**
     * Crée un .xlsx temporaire.
     */
    private function makeXlsx(array $headers, array $rows): string
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->fromArray($headers, null, 'A1');
        if (!empty($rows)) {
            $sheet->fromArray($rows, null, 'A2');
        }

        $path = tempnam(sys_get_temp_dir(), 'stock_int_') . '.xlsx';
        $writer = new Xlsx($spreadsheet);
        $writer->save($path);
        $spreadsheet->disconnectWorksheets();

        $this->tmpFiles[] = $path;

        return $path;
    }

    /**
     * Crée un produit en base, avec un lot initial.
     *
     * @return int L'id du produit.
     */
    private function createProduct(string $barcode, string $nom, float $stock, ?int $shopId = null): int
    {
        $this->createdBarcodes[] = $barcode;
        $shopId = $shopId ?? $this->shopId;

        self::$pdo->prepare(
            'INSERT INTO produits (code_barres, nom, category_id, shop_id, prix, stock, stock_minimum, image, taxe_id)
             VALUES (?, ?, ?, ?, 1000, 0, 0, "", 1)'
        )->execute([$barcode, $nom, $this->categoryId, $shopId]);
        $productId = (int)self::$pdo->lastInsertId();

        if ($stock > 0) {
            self::$pdo->prepare(
                'INSERT INTO product_batches (product_id, shop_id, batch_number, stock, date_expiration, date_reception)
                 VALUES (?, ?, NULL, ?, NULL, ?)'
            )->execute([$productId, $shopId, $stock, date('Y-m-d')]);
        }

        // Le recalc des colonnes dénormalisées.
        self::$pdo->prepare(
            'UPDATE produits p
             LEFT JOIN (
                SELECT product_id, SUM(stock) AS total,
                       SUM(CASE WHEN date_expiration IS NULL OR date_expiration >= CURDATE()
                                THEN stock ELSE 0 END) AS available
                FROM product_batches WHERE product_id = ? GROUP BY product_id
             ) agg ON agg.product_id = p.id
             SET p.stock = COALESCE(agg.total, 0), p.available_stock = COALESCE(agg.available, 0)
             WHERE p.id = ?'
        )->execute([$productId, $productId]);

        return $productId;
    }

    private function findProduct(string $barcode): ?array
    {
        $stmt = self::$pdo->prepare('SELECT * FROM produits WHERE code_barres = ?');
        $stmt->execute([$barcode]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    private function batches(int $productId): array
    {
        $stmt = self::$pdo->prepare(
            'SELECT * FROM product_batches WHERE product_id = ? ORDER BY id'
        );
        $stmt->execute([$productId]);

        return $stmt->fetchAll();
    }

    private function stockTotal(int $productId): float
    {
        $stmt = self::$pdo->prepare(
            'SELECT COALESCE(SUM(stock), 0) AS total FROM product_batches WHERE product_id = ?'
        );
        $stmt->execute([$productId]);

        return (float)$stmt->fetch()['total'];
    }

    /**
     * La ligne de rapport correspondant à une ligne de fichier.
     */
    private function reportRow(array $rows, int $line): ?array
    {
        foreach ($rows as $row) {
            if ((int)$row['line'] === $line) {
                return $row;
            }
        }
        return null;
    }

    // MARK: Tests

    /**
     * T1 — le stock du fichier est AJOUTÉ au stock courant.
     */
    public function testLeStockDuFichierEstAjouteAuStockCourant(): void
    {
        $barcode = 'STK' . random_int(1000000000, 9999999999);
        $productId = $this->createProduct($barcode, 'Produit Stock', 10);

        $path = $this->makeXlsx(
            ['code_barres', 'stock'],
            [[$barcode, '15']]
        );

        $service = new ProductImportService();
        $result = $service->importFile($this->shopId, $path, ['mode' => 'stock']);

        $this->assertTrue($result['success'], 'L\'import de stock doit réussir.');
        $this->assertSame(1, $result['summary']['stock_added']);
        $this->assertSame(0, $result['summary']['errors']);
        $this->assertSame(15.0, (float)$result['summary']['stock_quantity']);

        $this->assertSame(25.0, $this->stockTotal($productId), 'Le stock doit passer de 10 à 25.');

        $product = $this->findProduct($barcode);
        $this->assertSame(25.0, (float)$product['stock'], 'La colonne dénormalisée doit suivre les lots.');
    }

    /**
     * T2 — un lot est créé, taggé `IMPORT-<date>`.
     */
    public function testUnLotImportEstCreeEtTaggue(): void
    {
        $barcode = 'STK' . random_int(1000000000, 9999999999);
        $productId = $this->createProduct($barcode, 'Produit Lot', 10);

        $path = $this->makeXlsx(
            ['code_barres', 'stock', 'date_expiration'],
            [[$barcode, '7', '2027-01-31']]
        );

        $service = new ProductImportService();
        $result = $service->importFile($this->shopId, $path, ['mode' => 'stock']);

        $this->assertTrue($result['success']);

        $batches = $this->batches($productId);
        $this->assertCount(2, $batches, 'Un nouveau lot doit avoir été créé.');

        $imported = $batches[1];
        $this->assertSame('IMPORT-' . date('Y-m-d'), $imported['batch_number']);
        $this->assertSame(7.0, (float)$imported['stock']);
        $this->assertSame('2027-01-31', $imported['date_expiration']);
        $this->assertSame(date('Y-m-d'), $imported['date_reception']);
    }

    /**
     * T2bis — AUCUNE donnée du catalogue n'est modifiée.
     */
    public function testAucuneDonneeDuProduitNestModifiee(): void
    {
        $barcode = 'STK' . random_int(1000000000, 9999999999);
        $productId = $this->createProduct($barcode, 'Nom Original', 10);

        // On change le prix pour être sûr qu'il ne bouge pas.
        self::$pdo->prepare('UPDATE produits SET prix = 2500, stock_minimum = 7 WHERE id = ?')
            ->execute([$productId]);

        $path = $this->makeXlsx(
            ['code_barres', 'nom', 'categorie', 'prix', 'stock'],
            [[$barcode, 'Nom Du Fichier', 'Categorie Du Fichier', '999', '20']]
        );

        $service = new ProductImportService();
        $result = $service->importFile($this->shopId, $path, ['mode' => 'stock']);

        $this->assertTrue($result['success']);

        $product = $this->findProduct($barcode);
        $this->assertSame('Nom Original', $product['nom'], 'Le nom ne doit pas être écrasé.');
        $this->assertSame(2500.0, (float)$product['prix'], 'Le prix ne doit pas être écrasé.');
        $this->assertSame(7.0, (float)$product['stock_minimum'], 'Le seuil ne doit pas être écrasé.');
        $this->assertSame((int)$this->categoryId, (int)$product['category_id'], 'La catégorie ne doit pas être écrasée.');
        $this->assertSame(30.0, (float)$product['stock'], 'Seul le stock change.');
    }

    /**
     * T3 — un code-barres inconnu est IGNORÉ, jamais créé.
     */
    public function testUnCodeBarresInconnuEstIgnoreEtJamaisCree(): void
    {
        $barcode = 'STK' . random_int(1000000000, 9999999999);
        $this->createdBarcodes[] = $barcode;

        $path = $this->makeXlsx(
            ['code_barres', 'stock'],
            [[$barcode, '15']]
        );

        $service = new ProductImportService();
        $result = $service->importFile($this->shopId, $path, ['mode' => 'stock']);

        $this->assertSame(0, $result['summary']['stock_added']);
        $this->assertSame(1, $result['summary']['skipped']);
        $this->assertSame(0, $result['summary']['errors']);

        $this->assertNull($this->findProduct($barcode), 'Le produit ne doit PAS être créé.');

        $row = $this->reportRow($result['rows'], 2);
        $this->assertNotNull($row);
        $this->assertSame('skipped', $row['status']);
        $this->assertStringContainsString('introuvable', $row['message']);
    }

    /**
     * T4 — le stock d'une AUTRE boutique n'est jamais touché.
     */
    public function testLeStockDuneAutreBoutiqueNestJamaisTouche(): void
    {
        $barcode = 'STK' . random_int(1000000000, 9999999999);
        $otherId = $this->createProduct($barcode, 'Produit Autre Boutique', 50, $this->otherShopId);

        $path = $this->makeXlsx(
            ['code_barres', 'stock'],
            [[$barcode, '30']]
        );

        $service = new ProductImportService();
        $result = $service->importFile($this->shopId, $path, ['mode' => 'stock']);

        $this->assertSame(0, $result['summary']['stock_added']);
        $this->assertSame(1, $result['summary']['skipped']);
        $this->assertSame(50.0, $this->stockTotal($otherId), 'Le stock de l\'autre boutique doit être intact.');

        $row = $this->reportRow($result['rows'], 2);
        $this->assertStringContainsString('introuvable', $row['message']);
    }

    /**
     * T5 — une quantité nulle n'écrit rien.
     */
    public function testUneQuantiteNulleEcritRien(): void
    {
        $barcode = 'STK' . random_int(1000000000, 9999999999);
        $productId = $this->createProduct($barcode, 'Produit Zero', 10);

        $path = $this->makeXlsx(
            ['code_barres', 'stock'],
            [[$barcode, '0']]
        );

        $service = new ProductImportService();
        $result = $service->importFile($this->shopId, $path, ['mode' => 'stock']);

        $this->assertSame(0, $result['summary']['stock_added']);
        $this->assertSame(1, $result['summary']['skipped']);
        $this->assertSame(0, $result['summary']['errors']);
        $this->assertSame(10.0, $this->stockTotal($productId));
        $this->assertCount(1, $this->batches($productId), 'Aucun lot ne doit être créé.');
    }

    /**
     * T6 — une quantité négative est refusée (erreur, rien n'est écrit).
     */
    public function testUneQuantiteNegativeEstRefusee(): void
    {
        $barcode = 'STK' . random_int(1000000000, 9999999999);
        $productId = $this->createProduct($barcode, 'Produit Negatif', 10);

        $path = $this->makeXlsx(
            ['code_barres', 'stock'],
            [[$barcode, '-5']]
        );

        $service = new ProductImportService();
        $result = $service->importFile($this->shopId, $path, ['mode' => 'stock']);

        $this->assertSame(1, $result['summary']['errors']);
        $this->assertSame(0, $result['summary']['stock_added']);
        $this->assertSame(10.0, $this->stockTotal($productId));
        $this->assertCount(1, $this->batches($productId));
    }

    /**
     * T6bis — une quantité non numérique est refusée.
     */
    public function testUneQuantiteNonNumeriqueEstRefusee(): void
    {
        $barcode = 'STK' . random_int(1000000000, 9999999999);
        $productId = $this->createProduct($barcode, 'Produit Texte', 10);

        $path = $this->makeXlsx(
            ['code_barres', 'stock'],
            [[$barcode, 'beaucoup']]
        );

        $service = new ProductImportService();
        $result = $service->importFile($this->shopId, $path, ['mode' => 'stock']);

        $this->assertSame(1, $result['summary']['errors']);
        $this->assertSame(10.0, $this->stockTotal($productId));
    }

    /**
     * T7 — le repli par nom (code-barres vide).
     */
    public function testLeRepliParNomFonctionne(): void
    {
        $nom = 'Produit Repli Nom ' . random_int(1000, 9999);
        $barcode = 'STK' . random_int(1000000000, 9999999999);
        $productId = $this->createProduct($barcode, $nom, 10);

        $path = $this->makeXlsx(
            ['nom', 'stock'],
            [[$nom, '5']]
        );

        $service = new ProductImportService();
        $result = $service->importFile($this->shopId, $path, ['mode' => 'stock']);

        $this->assertSame(1, $result['summary']['stock_added'], 'Le produit doit être trouvé par son nom.');
        $this->assertSame(15.0, $this->stockTotal($productId));
    }

    /**
     * T7bis — le nom est comparé sans tenir compte de la casse ni des accents.
     */
    public function testLeRepliParNomIgnoreLaCasseEtLesAccents(): void
    {
        $nom = 'Crème Fraîche ' . random_int(1000, 9999);
        $barcode = 'STK' . random_int(1000000000, 9999999999);
        $productId = $this->createProduct($barcode, $nom, 10);

        $path = $this->makeXlsx(
            ['nom', 'stock'],
            [[mb_strtolower($nom), '5']]
        );

        $service = new ProductImportService();
        $result = $service->importFile($this->shopId, $path, ['mode' => 'stock']);

        $this->assertSame(1, $result['summary']['stock_added']);
        $this->assertSame(15.0, $this->stockTotal($productId));
    }

    /**
     * T8 — un nom ambigu est écarté (aucune écriture).
     */
    public function testUnNomAmbiguEstEcarte(): void
    {
        $suffixe = random_int(1000, 9999);
        $nom = 'Produit Ambigu ' . $suffixe;

        $barcodeA = 'STK' . random_int(1000000000, 9999999999);
        $barcodeB = 'STK' . random_int(1000000000, 9999999999);
        $idA = $this->createProduct($barcodeA, $nom, 10);
        $idB = $this->createProduct($barcodeB, $nom, 20);

        $path = $this->makeXlsx(
            ['nom', 'stock'],
            [[$nom, '5']]
        );

        $service = new ProductImportService();
        $result = $service->importFile($this->shopId, $path, ['mode' => 'stock']);

        $this->assertSame(0, $result['summary']['stock_added'], 'Un nom ambigu ne doit rien écrire.');
        $this->assertSame(10.0, $this->stockTotal($idA));
        $this->assertSame(20.0, $this->stockTotal($idB));

        $row = $this->reportRow($result['rows'], 2);
        $this->assertSame('skipped', $row['status']);
        $this->assertStringContainsString('ambigu', $row['message']);
    }

    /**
     * T9 — les colonnes dénormalisées suivent la somme des lots.
     */
    public function testLesColonnesDenormaliseesSuiventLesLots(): void
    {
        $barcode = 'STK' . random_int(1000000000, 9999999999);
        $productId = $this->createProduct($barcode, 'Produit Denormalise', 10);

        $path = $this->makeXlsx(
            ['code_barres', 'stock', 'date_expiration'],
            [
                [$barcode, '5', ''],
                [$barcode . 'X', '1', ''],   // code-barres inconnu : ignoré
            ]
        );

        $service = new ProductImportService();
        $service->importFile($this->shopId, $path, ['mode' => 'stock']);

        $product = $this->findProduct($barcode);
        $total = $this->stockTotal($productId);

        $this->assertSame(15.0, $total);
        $this->assertSame($total, (float)$product['stock'], 'produits.stock doit valoir la somme des lots.');
        $this->assertSame($total, (float)$product['available_stock']);
    }

    /**
     * T9bis — un lot périmé ne compte pas dans le stock disponible.
     */
    public function testUnLotPerimeNeComptePasDansLeStockDisponible(): void
    {
        $barcode = 'STK' . random_int(1000000000, 9999999999);
        $productId = $this->createProduct($barcode, 'Produit Perime', 10);

        $cheminPerime = date('Y-m-d', strtotime('-10 days'));
        self::$pdo->prepare(
            'INSERT INTO product_batches (product_id, shop_id, batch_number, stock, date_expiration, date_reception)
             VALUES (?, ?, NULL, 100, ?, ?)'
        )->execute([$productId, $this->shopId, $cheminPerime, date('Y-m-d')]);

        $path = $this->makeXlsx(
            ['code_barres', 'stock'],
            [[$barcode, '5']]
        );

        $service = new ProductImportService();
        $service->importFile($this->shopId, $path, ['mode' => 'stock']);

        $product = $this->findProduct($barcode);

        $this->assertSame(115.0, (float)$product['stock'], 'Le stock total inclut le lot périmé.');
        $this->assertSame(15.0, (float)$product['available_stock'], 'Le lot périmé est exclu du disponible.');
    }

    /**
     * T10 — l'import par blocs cumule correctement les compteurs.
     *
     * ⚠️ Contrat du protocole par blocs : `done` est vrai quand le bloc
     *    produit MOINS que la limite demandée. Un bloc PLEIN (donc
     *    `rowCount == limit`) n'est pas « terminé » : le client doit
     *    demander un bloc de plus pour savoir que le fichier est épuisé.
     */
    public function testLimportParBlocsCumuleLesCompteurs(): void
    {
        $barcode = 'STK' . random_int(1000000000, 9999999999);
        $productId = $this->createProduct($barcode, 'Produit Blocs', 10);

        $path = $this->makeXlsx(
            ['code_barres', 'stock'],
            [
                [$barcode, '5'],
                [$barcode, '7'],
            ]
        );

        $service = new ProductImportService();

        // Premier bloc : limite 1.
        $r1 = $service->importChunk($this->shopId, $path, ['mode' => 'stock', 'offset' => 0, 'limit' => 1]);
        $this->assertSame(1, $r1['summary']['stock_added']);
        $this->assertSame(1, $r1['next_offset']);
        $this->assertFalse($r1['done'], 'Un bloc PLEIN ne signifie pas que le fichier est épuisé.');

        // Second bloc : la ligne restante.
        $r2 = $service->importChunk($this->shopId, $path, ['mode' => 'stock', 'offset' => 1, 'limit' => 1]);
        $this->assertSame(1, $r2['summary']['stock_added']);
        $this->assertSame(2, $r2['next_offset']);
        $this->assertFalse($r2['done'], 'Le bloc est plein : le client doit demander la suite.');

        // Troisième bloc : vide → le fichier est épuisé, et ce n'est PAS
        // une erreur.
        $r3 = $service->importChunk($this->shopId, $path, ['mode' => 'stock', 'offset' => 2, 'limit' => 1]);
        $this->assertTrue($r3['done'], 'Le fichier est épuisé.');
        $this->assertSame(0, $r3['processed']);
        $this->assertNull($r3['error'], 'Un bloc vide final n\'est pas une erreur.');

        $this->assertSame(22.0, $this->stockTotal($productId), '10 + 5 + 7 = 22.');
    }

    /**
     * T10bis — un bloc vide en fin de fichier n'est pas une erreur.
     */
    public function testUnBlocVideEnFinDeFichierNestPasUneErreur(): void
    {
        $barcode = 'STK' . random_int(1000000000, 9999999999);
        $this->createProduct($barcode, 'Produit Fin', 10);

        $path = $this->makeXlsx(
            ['code_barres', 'stock'],
            [[$barcode, '5']]
        );

        $service = new ProductImportService();
        $r1 = $service->importChunk($this->shopId, $path, ['mode' => 'stock', 'offset' => 0, 'limit' => 10]);
        $this->assertTrue($r1['done']);

        // Le client demande un bloc de plus pour savoir que c'est fini.
        $r2 = $service->importChunk($this->shopId, $path, ['mode' => 'stock', 'offset' => 1, 'limit' => 10]);
        $this->assertTrue($r2['done']);
        $this->assertSame(0, $r2['processed']);
    }

    /**
     * T11 — le mode `update` REMPLACE le stock (au lieu de l'ajouter).
     */
    public function testLeModeUpdateRemplaceLeStock(): void
    {
        $barcode = 'STK' . random_int(1000000000, 9999999999);
        $productId = $this->createProduct($barcode, 'Produit Update', 10);

        // Un second lot : le stock total est 10 + 5 = 15.
        self::$pdo->prepare(
            'INSERT INTO product_batches (product_id, shop_id, batch_number, stock, date_expiration, date_reception)
             VALUES (?, ?, NULL, 5, NULL, ?)'
        )->execute([$productId, $this->shopId, date('Y-m-d')]);

        $path = $this->makeXlsx(
            ['code_barres', 'nom', 'categorie', 'prix', 'stock'],
            [[$barcode, 'Produit Update', 'CatStock', '1500', '20']]
        );

        $service = new ProductImportService();
        $result = $service->importFile($this->shopId, $path, ['mode' => 'update']);

        $this->assertTrue($result['success']);
        $this->assertSame(20.0, $this->stockTotal($productId), 'Le stock doit être 20, pas 15 + 20 = 35.');

        $product = $this->findProduct($barcode);
        $this->assertSame(20.0, (float)$product['stock']);
    }

    /**
     * T12 — le mode `update` sans colonne `stock` ne touche PAS au stock.
     */
    public function testLeModeUpdateSansColonneStockNeTouchePasAuStock(): void
    {
        $barcode = 'STK' . random_int(1000000000, 9999999999);
        $productId = $this->createProduct($barcode, 'Produit Sans Stock', 10);

        // Le fichier ne porte AUCUNE colonne de stock.
        $path = $this->makeXlsx(
            ['code_barres', 'nom', 'categorie', 'prix'],
            [[$barcode, 'Nouveau Nom', 'CatStock', '2000']]
        );

        $service = new ProductImportService();
        $result = $service->importFile($this->shopId, $path, ['mode' => 'update']);

        $this->assertTrue($result['success']);
        $this->assertSame(10.0, $this->stockTotal($productId), 'Le stock doit être INTACT.');

        $product = $this->findProduct($barcode);
        $this->assertSame('Nouveau Nom', $product['nom'], 'Les autres données sont mises à jour.');
        $this->assertSame(10.0, (float)$product['stock']);
    }

    /**
     * T13 — un ré-import du même fichier en mode `update` est idempotent
     *       (le stock ne double pas).
     */
    public function testUnReimportEnModeUpdateEstIdempotent(): void
    {
        $barcode = 'STK' . random_int(1000000000, 9999999999);
        $productId = $this->createProduct($barcode, 'Produit Idempotent', 10);

        $path = $this->makeXlsx(
            ['code_barres', 'nom', 'categorie', 'prix', 'stock'],
            [[$barcode, 'Produit Idempotent', 'CatStock', '1500', '20']]
        );

        $service = new ProductImportService();
        $service->importFile($this->shopId, $path, ['mode' => 'update']);
        $this->assertSame(20.0, $this->stockTotal($productId));

        // Second import : le stock doit rester 20 (et non 40).
        $service->importFile($this->shopId, $path, ['mode' => 'update']);
        $this->assertSame(20.0, $this->stockTotal($productId), 'Le stock ne doit pas doubler.');
    }

    /**
     * T13bis — le mode `stock` reste un DELTA (un ré-import double, par
     *          construction : c'est une entrée de marchandise).
     */
    public function testLeModeStockEstUnDelta(): void
    {
        $barcode = 'STK' . random_int(1000000000, 9999999999);
        $productId = $this->createProduct($barcode, 'Produit Delta', 10);

        $path = $this->makeXlsx(
            ['code_barres', 'stock'],
            [[$barcode, '5']]
        );

        $service = new ProductImportService();
        $service->importFile($this->shopId, $path, ['mode' => 'stock']);
        $this->assertSame(15.0, $this->stockTotal($productId));

        $service->importFile($this->shopId, $path, ['mode' => 'stock']);
        $this->assertSame(20.0, $this->stockTotal($productId), 'Le mode stock ADDITIONNE.');
    }

    /**
     * Un doublon dans le fichier n'est appliqué qu'une fois.
     */
    public function testUnDoublonDansLeFichierNEstAppliqueQuUneFois(): void
    {
        $barcode = 'STK' . random_int(1000000000, 9999999999);
        $productId = $this->createProduct($barcode, 'Produit Doublon', 10);

        $path = $this->makeXlsx(
            ['code_barres', 'stock'],
            [
                [$barcode, '5'],
                [$barcode, '5'],
            ]
        );

        $service = new ProductImportService();
        $result = $service->importFile($this->shopId, $path, ['mode' => 'stock']);

        $this->assertSame(1, $result['summary']['stock_added']);
        $this->assertSame(1, $result['summary']['skipped']);
        $this->assertSame(15.0, $this->stockTotal($productId), 'Le doublon ne doit pas être compté deux fois.');
    }

    /**
     * Le rapport affiche le stock avant → après.
     */
    public function testLeRapportAfficheLeStockAvantEtApres(): void
    {
        $barcode = 'STK' . random_int(1000000000, 9999999999);
        $this->createProduct($barcode, 'Produit Rapport', 10);

        $path = $this->makeXlsx(
            ['code_barres', 'stock'],
            [[$barcode, '5']]
        );

        $service = new ProductImportService();
        $result = $service->importFile($this->shopId, $path, ['mode' => 'stock']);

        $row = $this->reportRow($result['rows'], 2);
        $this->assertNotNull($row);
        $this->assertSame('updated', $row['status']);
        $this->assertStringContainsString('10', $row['message']);
        $this->assertStringContainsString('15', $row['message']);
    }

    /**
     * Un fichier de stocks SANS nom, SANS catégorie et SANS prix est valide.
     *
     * ⚠️ C'est le cœur du besoin du supermarché : le fichier ne porte
     * que `code_barres` + `stock`.
     */
    public function testUnFichierSansNomNiCategorieNiPrixEstValide(): void
    {
        $barcode = 'STK' . random_int(1000000000, 9999999999);
        $productId = $this->createProduct($barcode, 'Produit Minimal', 10);

        $path = $this->makeXlsx(
            ['code_barres', 'stock'],
            [[$barcode, '12']]
        );

        $service = new ProductImportService();
        $result = $service->importFile($this->shopId, $path, ['mode' => 'stock']);

        $this->assertTrue($result['success'], 'Un fichier {code_barres, stock} doit être accepté.');
        $this->assertSame(0, $result['summary']['errors']);
        $this->assertSame(1, $result['summary']['stock_added']);
        $this->assertSame(22.0, $this->stockTotal($productId));
    }
}
