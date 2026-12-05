<?php

namespace Tests\Integration;

use App\Core\Database;
use App\Services\ProductImportService;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\TestCase;

/**
 * RÉGRESSION — import d'un catalogue dans UNE boutique alors que les
 * MÊMES code-barres existent déjà dans une AUTRE boutique.
 *
 * ⚠️ LE BUG RÉEL (rapporté par l'utilisateur le 2026-12-05) :
 *
 *   L'import d'un fichier fournisseur dans la boutique B levait
 *   « Undefined variable $shopId in ProductImportService.php line 1335 »
 *   — 9 warnings pour 9 lignes du fichier. La cause : `writePending()`
 *   et `writeUpdates()` utilisaient `$shopId` SANS le recevoir en
 *   paramètre (le paramètre n'avait pas été ajouté lors du scoping).
 *
 *   Conséquence observable AVANT le correctif : les 9 produits déjà
 *   présents dans la boutique A étaient « ignorés » (skipped) dans la
 *   boutique B — donc le catalogue de la boutique B restait VIDE, alors
 *   que le gain attendu de P1 est exactement l'inverse : le même EAN
 *   doit pouvoir être importé dans les deux boutiques.
 *
 *   Avec le correctif : les produits sont CRÉÉS dans la boutique B, et
 *   les produits de la boutique A ne sont PAS touché (le prix de A ne
 *   doit jamais être écrasé par l'import fait pour B).
 */
class ProductImportMultiShopTest extends TestCase
{
    private static $pdo;
    private $shopA;
    private $shopB;
    private $categoryIdA;
    private $categoryIdB;
    private $tmpFiles = [];
    private array $productIds = [];

    public static function setUpBeforeClass(): void
    {
        self::$pdo = Database::getInstance()->getConnection();
    }

    protected function setUp(): void
    {
        // La migration doit être appliquée : sinon on ne peut rien tester.
        $hasComposite = (int) self::$pdo->query(
            "SELECT COUNT(*) FROM information_schema.statistics
             WHERE table_schema = DATABASE() AND table_name = 'produits'
               AND index_name = 'uk_produit_shop_code'"
        )->fetchColumn();

        if ($hasComposite === 0) {
            $this->markTestSkipped(
                'La migration 2026_12_05 (code-barres par boutique) n\'est pas '
                . 'appliquée à la base de test (prérequis de déploiement).'
            );
        }

        $this->shopA = $this->creerBoutique('IMPA');
        $this->shopB = $this->creerBoutique('IMPB');

        $this->categoryIdA = $this->creerCategorie('CatImportA', $this->shopA);
        $this->categoryIdB = $this->creerCategorie('CatImportB', $this->shopB);
    }

    protected function tearDown(): void
    {
        foreach ($this->tmpFiles as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        $this->tmpFiles = [];

        foreach ($this->productIds as $id) {
            self::$pdo->prepare('DELETE FROM product_batches WHERE product_id = ?')->execute([$id]);
            self::$pdo->prepare('DELETE FROM produits WHERE id = ?')->execute([$id]);
        }
        $this->productIds = [];

        foreach ([$this->categoryIdA, $this->categoryIdB] as $catId) {
            if ($catId) {
                self::$pdo->prepare('DELETE FROM categories WHERE id = ?')->execute([$catId]);
            }
        }
        $this->categoryIdA = 0;
        $this->categoryIdB = 0;

        foreach ([$this->shopA, $this->shopB] as $shopId) {
            if ($shopId) {
                self::$pdo->prepare('DELETE FROM shops WHERE id = ?')->execute([$shopId]);
            }
        }
        $this->shopA = 0;
        $this->shopB = 0;
    }

    private function creerBoutique(string $prefixe): int
    {
        self::$pdo->prepare(
            'INSERT INTO shops (nom, code, actif) VALUES (?, ?, 1)'
        )->execute(['Boutique ' . $prefixe, $prefixe . '_' . strtoupper(bin2hex(random_bytes(3)))]);
        return (int) self::$pdo->lastInsertId();
    }

    private function creerCategorie(string $nom, int $shopId): int
    {
        self::$pdo->prepare(
            'INSERT INTO categories (category, shop_id) VALUES (?, ?)'
        )->execute([$nom, $shopId]);
        return (int) self::$pdo->lastInsertId();
    }

    /**
     * Crée un produit de la boutique A et renvoie [id, code-barres].
     */
    private function creerProduit(string $barcode, int $shopId, int $categoryId, float $prix = 800.0): int
    {
        self::$pdo->prepare(
            'INSERT INTO produits (code_barres, nom, category_id, shop_id, prix, stock, stock_minimum, taxe_id)
             VALUES (?, ?, ?, ?, ?, 0, 0, 1)'
        )->execute([$barcode, 'Produit ' . $barcode, $categoryId, $shopId, $prix]);
        $id = (int) self::$pdo->lastInsertId();
        $this->productIds[] = $id;
        return $id;
    }

    private function makeXlsx(array $headers, array $rows): string
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->fromArray($headers, null, 'A1');
        if (!empty($rows)) {
            $sheet->fromArray($rows, null, 'A2');
        }

        $path = tempnam(sys_get_temp_dir(), 'import_ms_') . '.xlsx';
        $writer = new Xlsx($spreadsheet);
        $writer->save($path);
        $spreadsheet->disconnectWorksheets();

        $this->tmpFiles[] = $path;

        return $path;
    }

    /**
     * Les produits d'un code-barres donné, par boutique.
     *
     * @return array<int,array> Liste des lignes produits
     */
    private function produitsParCode(string $barcode): array
    {
        $stmt = self::$pdo->prepare('SELECT * FROM produits WHERE code_barres = ? ORDER BY id');
        $stmt->execute([$barcode]);
        return $stmt->fetchAll();
    }

    /**
     * ⚠️ LE CAS DU BUG : le même code-barres existe dans la boutique A,
     *    et le fichier l'importe dans la boutique B.
     *
     *    Le produit doit être CRÉÉ dans B (c'est le gain de P1), et le
     *    produit de A doit être INTACT (son prix ne doit pas être
     *    écrasé par l'import destiné à B).
     */
    public function testLeMemeCodeBarresEstImporteDansLaBoutiqueCibleSansToucherLAutre(): void
    {
        $barcode = 'EAM' . random_int(1000000000, 9999999999);
        $idA = $this->creerProduit($barcode, $this->shopA, $this->categoryIdA, 800.0);

        $path = $this->makeXlsx(
            ['code_barres', 'nom', 'categorie', 'prix', 'stock', 'stock_minimum'],
            [[$barcode, 'Produit importé', 'CatImportB', '1500', '10', '5']]
        );

        $service = new ProductImportService();
        $result = $service->importFile($this->shopB, $path);

        $this->assertTrue($result['success'], 'L\'import doit réussir.');

        // ⚠️ AVANT le correctif : 0 créé, 1 ignoré (le produit de A
        //    « existait déjà » et le catalogue de B restait vide).
        $this->assertSame(1, $result['summary']['created'], 'Le produit doit être CRÉÉ dans la boutique cible.');
        $this->assertSame(0, $result['summary']['skipped'], 'Rien ne doit être ignoré.');
        $this->assertSame(0, $result['summary']['errors']);

        // Deux produits, un par boutique.
        $rows = $this->produitsParCode($barcode);
        $this->assertCount(2, $rows, 'Le code-barres doit exister dans les 2 boutiques.');

        // Le produit de A est INTACT (prix d'origine).
        $rowA = null;
        $rowB = null;
        foreach ($rows as $r) {
            if ((int)$r['shop_id'] === (int)$this->shopA) {
                $rowA = $r;
            } else {
                $rowB = $r;
            }
        }

        $this->assertNotNull($rowA);
        $this->assertNotNull($rowB);

        $this->assertSame((int)$idA, (int)$rowA['id']);
        $this->assertSame(800.0, (float)$rowA['prix'], 'Le prix du produit de l\'autre boutique ne doit pas être écrasé.');

        // Le produit de B porte les données du fichier.
        $this->assertSame((int)$this->shopB, (int)$rowB['shop_id']);
        $this->assertSame('Produit importé', $rowB['nom']);
        $this->assertSame(1500.0, (float)$rowB['prix']);
        $this->assertSame((int)$this->categoryIdB, (int)$rowB['category_id']);
    }

    /**
     * Le même fichier, importé DANS la boutique qui porte déjà le
     * code-barres : le produit doit être IGNORÉ (mode `create`), et le
     * prix ne doit pas changer.
     */
    public function testLeMemeCodeBarresDansLaBoutiqueCibleEstIgnore(): void
    {
        $barcode = 'EAM' . random_int(1000000000, 9999999999);
        $this->creerProduit($barcode, $this->shopB, $this->categoryIdB, 800.0);

        $path = $this->makeXlsx(
            ['code_barres', 'nom', 'categorie', 'prix', 'stock', 'stock_minimum'],
            [[$barcode, 'Produit réimporté', 'CatImportB', '1500', '10', '5']]
        );

        $service = new ProductImportService();
        $result = $service->importFile($this->shopB, $path);

        // ⚠️ `success` vaut `(created + updated) > 0` : un import dont TOUT
        //    est ignoré renvoie donc `success = false` (comportement
        //    préexistant du service, pas un échec d'import). Ce qui compte
        //    ici, c'est le compteur `skipped` et l'absence d'erreur.
        $this->assertSame(0, $result['summary']['created'], 'Le produit existe déjà : il ne doit pas être dupliqué.');
        $this->assertSame(1, $result['summary']['skipped']);
        $this->assertSame(0, $result['summary']['errors'], 'Aucune erreur ne doit être signalée.');

        $rows = $this->produitsParCode($barcode);
        $this->assertCount(1, $rows, 'Il ne doit y avoir qu\'un produit dans cette boutique.');
        $this->assertSame(800.0, (float)$rows[0]['prix'], 'Le prix ne doit pas être modifié en mode `create`.');
    }

    /**
     * ⚠️ RÉGRESSION DU WARNING « Undefined variable $shopId ».
     *
     *    Ce test vérifie qu'aucun warning PHP n'est émis pendant l'import
     *    — c'est exactement ce que l'utilisateur a vu dans la réponse
     *    HTTP (9 warnings pour 9 lignes).
     *
     *    On capture les warnings en installant un handler d'erreur qui
     *    transforme les notices/warnings en exception.
     */
    public function testAucunWarningPendantUnImportQuiDeclencheLeFiletDuplicate(): void
    {
        $barcode = 'EAW' . random_int(1000000000, 9999999999);

        // Boutique A : le produit existe (l'UNIQUE composite va refuser
        // l'INSERT dans B si le code-barres est le même… mais il ne l'est
        // pas : on est dans B). Pour déclencher le filet « Duplicate
        // entry », il faut un code-barres DÉJÀ présent dans la BOUTIQUE
        // CIBLE mais invisible au lookup (boutique inactive).
        $this->creerProduit($barcode, $this->shopB, $this->categoryIdB, 800.0);

        // On rend la boutique B inactive : le lookup ne la voit plus,
        // mais l'UNIQUE composite, lui, refuse l'INSERT → filet.
        self::$pdo->prepare('UPDATE shops SET actif = 0 WHERE id = ?')->execute([$this->shopB]);

        $path = $this->makeXlsx(
            ['code_barres', 'nom', 'categorie', 'prix', 'stock', 'stock_minimum'],
            [[$barcode, 'Produit', 'CatImportB', '1500', '10', '5']]
        );

        $warnings = [];
        set_error_handler(static function (int $errno, string $errstr) use (&$warnings): bool {
            $warnings[] = $errstr;
            return true;
        });

        try {
            $service = new ProductImportService();
            $result = $service->importFile($this->shopB, $path);
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $warnings, 'Aucun warning PHP ne doit être émis pendant l\'import.');
        $this->assertSame(0, $result['summary']['errors'], 'Aucune erreur ne doit être signalée.');
    }

    /**
     * Le filet « Duplicate entry » doit retrouver le produit DANS LA
     * BOUTIQUE CIBLE, pas dans une autre boutique.
     *
     * ⚠️ Avant le scoping, `findIdByBarcodeAnyShop()` était GLOBAL :
     *    il retrouvait le produit d'une AUTRE boutique, et l'import
     *    l'ignorait (au lieu de créer le produit de la boutique cible).
     */
    public function testLeFiletDuplicateRetrouveLeProduitDeLaBoutiqueCible(): void
    {
        $barcode = 'EAD' . random_int(1000000000, 9999999999);

        // Boutique A : produit ACTIF, même code-barres.
        $this->creerProduit($barcode, $this->shopA, $this->categoryIdA, 800.0);

        // Boutique B : on crée le produit de la BOUTIQUE CIBLE.
        $this->creerProduit($barcode, $this->shopB, $this->categoryIdB, 900.0);

        // On désactive A : le lookup global ne voit plus A.
        self::$pdo->prepare('UPDATE shops SET actif = 0 WHERE id = ?')->execute([$this->shopA]);

        $path = $this->makeXlsx(
            ['code_barres', 'nom', 'categorie', 'prix', 'stock', 'stock_minimum'],
            [[$barcode, 'Produit', 'CatImportB', '1500', '10', '5']]
        );

        $service = new ProductImportService();
        $result = $service->importFile($this->shopB, $path);

        $this->assertSame(0, $result['summary']['errors'], 'Aucune erreur ne doit être signalée.');

        // Le produit de B (boutique cible) doit avoir été retrouvé :
        // c'est lui qui est ignoré, pas celui de A.
        $rows = $this->produitsParCode($barcode);
        $this->assertCount(2, $rows, 'Les deux produits doivent exister.');

        foreach ($rows as $r) {
            if ((int)$r['shop_id'] === (int)$this->shopB) {
                $this->assertSame(900.0, (float)$r['prix'],
                    'Le produit de la boutique cible ne doit pas être écrasé.');
            }
        }
    }
}
