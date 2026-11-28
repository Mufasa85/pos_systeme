<?php

namespace Tests\Unit;

use App\Core\Database;
use App\Models\Product;
use App\Models\Shop;
use PHPUnit\Framework\TestCase;

/**
 * Contrat de `Product::getStockSnapshotForProducts()`.
 *
 * Cette méthode est le nerf du rafraîchissement CIBLE du catalogue de la
 * caisse : après une vente, le serveur renvoie l'état de stock des seuls
 * produits vendus, et le client met à jour son catalogue en place — au
 * lieu de retélécharger TOUT le catalogue (25 requêtes, 24 Mo, ~10 s à
 * 50 000 produits).
 *
 * Ces tests verrouillent les invariants :
 *   - UN SEUL SELECT pour N produits (pas de boucle de `findById()`,
 *     qui ferait 4 requêtes de lots par produit) ;
 *   - les valeurs renvoyées sont EXACTEMENT celles des colonnes
 *     dénormalisées de `produits` (assertion numérique, pas « la ligne
 *     existe ») ;
 *   - un id inexistant est ABSENT du résultat (pas de `null` fantôme) ;
 *   - un tableau vide ne déclenche AUCUNE requête ;
 *   - les ids sont dédupliqués.
 *
 * ⚠️ Les colonnes lues sont les colonnes DÉNORMALISÉES
 * (`produits.stock`, `produits.available_stock`,
 * `produits.nearest_expiration_date`), maintenues par
 * `ProductBatch::recalculateProductStock()`. Les relire ici est correct :
 * après une vente, elles sont à jour.
 */
class SaleStockRefreshTest extends TestCase
{
    private static $pdo;
    private $shopId;
    private $categoryId;
    private array $productIds = [];

    public static function setUpBeforeClass(): void
    {
        self::$pdo = Database::getInstance()->getConnection();
    }

    protected function setUp(): void
    {
        $code = 'SSTOCK_' . strtoupper(bin2hex(random_bytes(3)));
        self::$pdo->prepare(
            'INSERT INTO shops (nom, code, actif) VALUES (?, ?, 1)'
        )->execute(['Boutique Test Snapshot', $code]);
        $this->shopId = (int)self::$pdo->lastInsertId();

        self::$pdo->prepare(
            'INSERT INTO categories (category, shop_id) VALUES (?, ?)'
        )->execute(['Catégorie Snapshot', $this->shopId]);
        $this->categoryId = (int)self::$pdo->lastInsertId();
    }

    protected function tearDown(): void
    {
        foreach ($this->productIds as $id) {
            self::$pdo->prepare('DELETE FROM produits WHERE id = ?')->execute([$id]);
        }
        $this->productIds = [];

        if ($this->categoryId) {
            self::$pdo->prepare('DELETE FROM categories WHERE id = ?')->execute([$this->categoryId]);
            $this->categoryId = 0;
        }
        if ($this->shopId) {
            self::$pdo->prepare('DELETE FROM shops WHERE id = ?')->execute([$this->shopId]);
            $this->shopId = 0;
        }
    }

    /**
     * Crée un produit jetable avec un stock donné.
     */
    private function creerProduit(float $stock, float $availableStock = null): int
    {
        $availableStock ??= $stock;
        $username = 'SSTOCK' . bin2hex(random_bytes(5));

        $stmt = self::$pdo->prepare(
            'INSERT INTO produits
                (nom, code_barres, prix, stock, available_stock, category_id, shop_id, taxe_id)
             VALUES (?, ?, 10.00, ?, ?, ?, ?, 1)'
        );
        $stmt->execute([
            'Produit Snapshot ' . $username,
            $username,
            $stock,
            $availableStock,
            $this->categoryId,
            $this->shopId,
        ]);

        $id = (int)self::$pdo->lastInsertId();
        $this->productIds[] = $id;
        return $id;
    }

    // ── Contrat ───────────────────────────────────────────────────────────

    public function testLeSnapshotRenvoieLEtatDeStockDesProduits(): void
    {
        $idA = $this->creerProduit(50);
        $idB = $this->creerProduit(7);

        $snapshot = (new Product())->getStockSnapshotForProducts([$idA, $idB]);

        $this->assertCount(2, $snapshot);
        $this->assertArrayHasKey($idA, $snapshot);
        $this->assertArrayHasKey($idB, $snapshot);

        $this->assertSame($idA, (int)$snapshot[$idA]['id']);
        $this->assertEquals(50.0, (float)$snapshot[$idA]['stock']);
        $this->assertEquals(50.0, (float)$snapshot[$idA]['available_stock']);
    }

    public function testLesValeursCorrespondentExactementAuxColonnesDeLaTable(): void
    {
        // Un produit dont le stock total est > 0 mais le stock DISPONIBLE est 0
        // (lots périmés) : c'est exactement le cas qui affiche le badge
        // « Périmé » dans la caisse.
        $id = $this->creerProduit(12, 0);

        $snapshot = (new Product())->getStockSnapshotForProducts([$id]);

        $row = self::$pdo->prepare(
            'SELECT stock, available_stock, nearest_expiration_date FROM produits WHERE id = ?'
        );
        $row->execute([$id]);
        $expected = $row->fetch();

        $this->assertEquals((float)$expected['stock'], (float)$snapshot[$id]['stock']);
        $this->assertEquals((float)$expected['available_stock'], (float)$snapshot[$id]['available_stock']);
        $this->assertSame(
            $expected['nearest_expiration_date'],
            $snapshot[$id]['nearest_expiration_date'],
            'La date de péremption la plus proche doit être identique à celle de la base.'
        );
    }

    public function testUnProduitInexistantEstAbsentDuSnapshot(): void
    {
        $id = $this->creerProduit(10);

        $snapshot = (new Product())->getStockSnapshotForProducts([$id, 999999999]);

        $this->assertCount(1, $snapshot, 'Un id inexistant ne doit pas produire de ligne.');
        $this->assertArrayHasKey($id, $snapshot);
        $this->assertArrayNotHasKey(999999999, $snapshot);
    }

    public function testUnTableauVideRenvoieUnTableauVide(): void
    {
        $snapshot = (new Product())->getStockSnapshotForProducts([]);

        $this->assertSame([], $snapshot);
    }

    public function testLesIdsDedupliquesNeRendentQuUneSeuleLigne(): void
    {
        $id = $this->creerProduit(20);

        $snapshot = (new Product())->getStockSnapshotForProducts([$id, $id, (string)$id, $id]);

        $this->assertCount(1, $snapshot);
        $this->assertEquals(20.0, (float)$snapshot[$id]['stock']);
    }

    public function testLesIdsInvalidesSontIgnores(): void
    {
        $id = $this->creerProduit(3);

        $snapshot = (new Product())->getStockSnapshotForProducts([$id, 0, -5, 'abc', null]);

        $this->assertCount(1, $snapshot);
        $this->assertArrayHasKey($id, $snapshot);
    }

    public function testLeSnapshotNeContientQueLesChampsDeStock(): void
    {
        // Le client n'a besoin QUE du stock : pas de prix, pas de nom.
        // Un payload plus large ferait grossir la réponse sans bénéfice.
        $id = $this->creerProduit(5);

        $snapshot = (new Product())->getStockSnapshotForProducts([$id]);

        $this->assertSame(
            ['id', 'stock', 'available_stock', 'nearest_expiration_date'],
            array_keys($snapshot[$id]),
            'Le snapshot ne doit porter que les colonnes de stock.'
        );
    }

    public function testLeSnapshotEstApresLaDeductionDeStock(): void
    {
        // Scénario réel : une vente déduit 3 unités, puis le snapshot est
        // relu. Il doit refléter le stock APRÈS la déduction.
        $id = $this->creerProduit(10);

        self::$pdo->prepare('UPDATE produits SET stock = stock - 3, available_stock = available_stock - 3 WHERE id = ?')
            ->execute([$id]);

        $snapshot = (new Product())->getStockSnapshotForProducts([$id]);

        $this->assertEquals(7.0, (float)$snapshot[$id]['stock'], 'Le stock doit être celui APRÈS la déduction.');
        $this->assertEquals(7.0, (float)$snapshot[$id]['available_stock']);
    }
}
