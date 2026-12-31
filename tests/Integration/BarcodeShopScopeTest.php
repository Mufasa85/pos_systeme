<?php

namespace Tests\Integration;

use App\Core\Database;
use App\Models\Product;
use App\Models\Shop;
use PHPUnit\Framework\TestCase;

/**
 * NON-RÉGRESSION de la bascule P1 : le code-barres devient unique PAR
 * BOUTIQUE (migration 2026_12_05).
 *
 * ⚠️ CE QUI ÉTAIT LE BUG (mesuré sur la base réelle, 50 059 produits) :
 *
 *   1. `produits.code_barres` portait un UNIQUE GLOBAL : deux boutiques ne
 *      pouvaient pas partager le même code-barres. Or un EAN est global
 *      par nature — le premier import d'un catalogue fournisseur dans une
 *      2e boutique échouait.
 *
 *   2. `Product::findByBarcode()` NE FILTRAIT PAS sur la boutique
 *      (`s.id IS NULL OR s.actif = 1` = « actif », pas « le mien ») : un
 *      caissier de SHOP01 qui scannait le code d'un produit de MAIN
 *      obtenait le produit de MAIN, avec son prix et ses lots MAIN. La
 *      vente était enregistrée chez SHOP01, mais le STOCK décrémenté
 *      était celui de MAIN. Erreur de vente SILENCIEUSE.
 *
 * Ces tests verrouillent le comportement corrigé :
 *   - le scanner est scopé à la boutique de session (404 sinon) ;
 *   - le même code-barres peut coexister dans 2 boutiques ;
 *   - le doublon dans la MÊME boutique reste interdit ;
 *   - une vente d'un produit d'une autre boutique est REFUSÉE ;
 *   - un produit sans boutique n'existe plus (NOT NULL).
 */
class BarcodeShopScopeTest extends TestCase
{
    private static $pdo;
    private $shopA;
    private $shopB;
    private $categoryIdA;
    private $categoryIdB;
    private $vendeurIdA;
    private array $productIds = [];
    private array $sessionBackup = [];

    public static function setUpBeforeClass(): void
    {
        self::$pdo = Database::getInstance()->getConnection();
    }

    protected function setUp(): void
    {
        $this->sessionBackup = $_SESSION ?? [];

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

        $this->shopA = $this->creerBoutique('SCOPE_A');
        $this->shopB = $this->creerBoutique('SCOPE_B');

        $this->categoryIdA = $this->creerCategorie('Catégorie Scope A', $this->shopA);
        $this->categoryIdB = $this->creerCategorie('Catégorie Scope B', $this->shopB);

        $username = 'scope_' . strtolower(bin2hex(random_bytes(4)));
        self::$pdo->prepare(
            'INSERT INTO utilisateurs (nom_utilisateur, mot_de_passe, nom_complet, role, shop_id, actif, acces_caisse)
             VALUES (?, \'x\', \'Test Scope\', \'vendeur\', ?, 1, 1)'
        )->execute([$username, $this->shopA]);
        $this->vendeurIdA = (int) self::$pdo->lastInsertId();
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->sessionBackup;
        http_response_code(200);
        unset($GLOBALS['__SALE_PAYLOAD__']);

        foreach ($this->productIds as $id) {
            self::$pdo->prepare('DELETE FROM product_batches WHERE product_id = ?')->execute([$id]);
            self::$pdo->prepare('DELETE FROM produits WHERE id = ?')->execute([$id]);
        }
        $this->productIds = [];

        self::$pdo->prepare(
            'DELETE FROM details_vente WHERE vente_id IN (SELECT id FROM ventes WHERE vendeur_id = ?)'
        )->execute([$this->vendeurIdA]);
        self::$pdo->prepare('DELETE FROM ventes WHERE vendeur_id = ?')->execute([$this->vendeurIdA]);

        if ($this->vendeurIdA) {
            self::$pdo->prepare('DELETE FROM utilisateurs WHERE id = ?')->execute([$this->vendeurIdA]);
            $this->vendeurIdA = 0;
        }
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
        $code = $prefixe . '_' . strtoupper(bin2hex(random_bytes(3)));
        self::$pdo->prepare(
            'INSERT INTO shops (nom, code, actif) VALUES (?, ?, 1)'
        )->execute(['Boutique ' . $prefixe, $code]);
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
     * Crée un produit avec un lot, pour que la déduction de stock fonctionne.
     */
    private function creerProduit(string $barcode, int $shopId, int $categoryId, float $stock = 10.0): int
    {
        self::$pdo->prepare(
            'INSERT INTO produits (code_barres, nom, category_id, shop_id, prix, stock, stock_minimum, available_stock, taxe_id)
             VALUES (?, ?, ?, ?, 1000, ?, 5, ?, 1)'
        )->execute([
            $barcode,
            'Produit ' . $barcode,
            $categoryId,
            $shopId,
            $stock,
            $stock,
        ]);
        $id = (int) self::$pdo->lastInsertId();
        $this->productIds[] = $id;

        self::$pdo->prepare(
            'INSERT INTO product_batches (product_id, shop_id, batch_number, stock, date_expiration)
             VALUES (?, ?, ?, ?, NULL)'
        )->execute([$id, $shopId, 'LOT-' . $barcode, $stock]);

        return $id;
    }

    private function codeBarresUnique(): string
    {
        return 'SCOPE' . random_int(1000000000, 9999999999);
    }

    // ── 1. Le scanner est scopé à la boutique ─────────────────────────────

    /**
     * Le cas qui PROVOQUE le bug : le caissier de A scanne le code d'un
     * produit de B. Il ne doit PAS obtenir le produit de B.
     */
    public function testLeScannerNeRetournePasUnProduitDUneAutreBoutique(): void
    {
        $barcode = $this->codeBarresUnique();
        $idB = $this->creerProduit($barcode, $this->shopB, $this->categoryIdB);

        $product = (new Product())->findByBarcode($barcode, $this->shopA);

        $this->assertNull(
            $product,
            'Le scanner de la boutique A ne doit pas trouver le produit de la boutique B.'
        );
        $this->assertNotSame(
            $idB,
            (int)($product['id'] ?? 0),
            'Le produit de l\'autre boutique ne doit jamais être renvoyé.'
        );
    }

    /**
     * Le scanner trouve bien le produit de SA boutique.
     */
    public function testLeScannerTrouveLeProduitDeSaBoutique(): void
    {
        $barcode = $this->codeBarresUnique();
        $idA = $this->creerProduit($barcode, $this->shopA, $this->categoryIdA);

        $product = (new Product())->findByBarcode($barcode, $this->shopA);

        $this->assertNotNull($product, 'Le scanner doit trouver le produit de sa boutique.');
        $this->assertSame($idA, (int)$product['id']);
    }

    /**
     * Le même code-barres dans DEUX boutiques : chaque boutique voit SON
     * produit, jamais celui de l'autre.
     */
    public function testLeMemeCodeBarresDansDeuxBoutiquesResteSepare(): void
    {
        $barcode = $this->codeBarresUnique();
        $idA = $this->creerProduit($barcode, $this->shopA, $this->categoryIdA);
        $idB = $this->creerProduit($barcode, $this->shopB, $this->categoryIdB);

        $this->assertNotSame($idA, $idB, 'Les deux produits doivent être distincts.');

        $fromA = (new Product())->findByBarcode($barcode, $this->shopA);
        $fromB = (new Product())->findByBarcode($barcode, $this->shopB);

        $this->assertSame($idA, (int)$fromA['id'], 'La boutique A doit voir son produit.');
        $this->assertSame($idB, (int)$fromB['id'], 'La boutique B doit voir son produit.');
    }

    /**
     * Le super_admin voit les DEUX correspondances (c'est son catalogue
     * entier) : c'est au contrôleur de proposer un choix.
     */
    public function testLeSuperAdminVoitLesCorrespondancesDeToutesLesBoutiques(): void
    {
        $barcode = $this->codeBarresUnique();
        $this->creerProduit($barcode, $this->shopA, $this->categoryIdA);
        $this->creerProduit($barcode, $this->shopB, $this->categoryIdB);

        $matches = (new Product())->findProductsByBarcode($barcode);

        $this->assertCount(2, $matches, 'Le super_admin doit voir les 2 correspondances.');
    }

    // ── 2. L'unicité par boutique ────────────────────────────────────────

    /**
     * Le MÊME code-barres est refusé dans la MÊME boutique (l'UNIQUE
     * composite `(shop_id, code_barres)` le refuse).
     */
    public function testLeDoublonDansLaMemeBoutiqueEstRefuse(): void
    {
        $barcode = $this->codeBarresUnique();
        $this->creerProduit($barcode, $this->shopA, $this->categoryIdA);

        $this->expectException(\PDOException::class);
        $this->creerProduit($barcode, $this->shopA, $this->categoryIdA);
    }

    /**
     * Le MÊME code-barres dans deux boutiques est ACCEPTÉ (le gain
     * métier de P1 : un catalogue fournisseur peut être importé dans
     * 2 boutiques).
     */
    public function testLeMemeCodeBarresEstAccepteDansDeuxBoutiques(): void
    {
        $barcode = $this->codeBarresUnique();

        $idA = $this->creerProduit($barcode, $this->shopA, $this->categoryIdA);
        $idB = $this->creerProduit($barcode, $this->shopB, $this->categoryIdB);

        $this->assertGreaterThan(0, $idA);
        $this->assertGreaterThan(0, $idB);
    }

    // ── 3. Plus de produit sans boutique ─────────────────────────────────

    /**
     * `produits.shop_id` est NOT NULL : c'est ce qui ferme le trou
     * « deux lignes NULL avec le même code-barres » (en MySQL, `NULL != NULL`).
     */
    public function testUnProduitSansBoutiqueEstRefuseParLeSchema(): void
    {
        $this->expectException(\PDOException::class);
        self::$pdo->prepare(
            'INSERT INTO produits (code_barres, nom, category_id, shop_id, prix, stock, stock_minimum, taxe_id)
             VALUES (?, ?, ?, NULL, 100, 0, 0, 1)'
        )->execute([$this->codeBarresUnique(), 'Sans boutique', $this->categoryIdA]);
    }

    // ── 4. La garde de vente ─────────────────────────────────────────────

    /**
     * Une vente d'un produit d'une AUTRE boutique est REFUSÉE, et le
     * stock de l'autre boutique n'est PAS décrémenté.
     *
     * ⚠️ C'est la garde qui Empêche l'erreur de vente silencieuse : le
     *    panier et l'API de vente acceptent un `produit_id` arbitraire.
     */
    public function testLaVenteDUnProduitDUneAutreBoutiqueEstRefusee(): void
    {
        $barcode = $this->codeBarresUnique();
        $idB = $this->creerProduit($barcode, $this->shopB, $this->categoryIdB, 10.0);

        $_SESSION = [
            'user_id' => $this->vendeurIdA,
            'role'    => 'vendeur',
            'shop_id' => $this->shopA,
        ];

        $payload = [
            'articles'      => [
                ['produit_id' => $idB, 'nom' => 'Produit B', 'quantite' => 1, 'prix' => 1000],
            ],
            'sous_total_ht' => 1000,
            'tva'           => 0,
            'total'         => 1000,
            'type_facture'  => 'FV',
        ];

        $GLOBALS['__SALE_PAYLOAD__'] = json_encode($payload);

        http_response_code(200);
        ob_start();
        try {
            $controller = new \App\Controllers\SaleController();
            $controller->create();
        } finally {
            $body = (string)ob_get_clean();
        }
        unset($GLOBALS['__SALE_PAYLOAD__']);

        $status = http_response_code();
        http_response_code(200);

        $this->assertSame(400, $status, 'La vente doit être REFUSÉE. Corps : ' . $body);
        $this->assertStringContainsString('autre boutique', $body);

        // Le stock de la boutique B doit être INTACT.
        $stock = (float) self::$pdo->query(
            'SELECT COALESCE(SUM(stock), 0) FROM product_batches WHERE product_id = ' . $idB
        )->fetchColumn();

        $this->assertSame(10.0, $stock, 'Le stock de l\'autre boutique ne doit pas être décrémenté.');

        // Et aucune vente ne doit avoir été enregistrée.
        $ventes = (int) self::$pdo->query(
            'SELECT COUNT(*) FROM ventes WHERE vendeur_id = ' . $this->vendeurIdA
        )->fetchColumn();
        $this->assertSame(0, $ventes, 'Aucune vente ne doit être enregistrée.');
    }

    /**
     * La vente NORMALE (produit de sa propre boutique) passe : la garde
     * ne doit pas casser la caisse.
     */
    public function testLaVenteDUnProduitDeSaBoutiqueEstAccepted(): void
    {
        $barcode = $this->codeBarresUnique();
        $idA = $this->creerProduit($barcode, $this->shopA, $this->categoryIdA, 10.0);

        $_SESSION = [
            'user_id' => $this->vendeurIdA,
            'role'    => 'vendeur',
            'shop_id' => $this->shopA,
        ];

        $payload = [
            'articles'      => [
                ['produit_id' => $idA, 'nom' => 'Produit A', 'quantite' => 1, 'prix' => 1000],
            ],
            'sous_total_ht' => 1000,
            'tva'           => 0,
            'total'         => 1000,
            'type_facture'  => 'FV',
        ];

        $GLOBALS['__SALE_PAYLOAD__'] = json_encode($payload);

        http_response_code(200);
        ob_start();
        try {
            $controller = new \App\Controllers\SaleController();
            $controller->create();
        } finally {
            $body = (string)ob_get_clean();
        }
        unset($GLOBALS['__SALE_PAYLOAD__']);

        $status = http_response_code();
        http_response_code(200);

        $this->assertSame(200, $status, 'La vente doit passer. Corps : ' . $body);
        $this->assertTrue((bool)(json_decode($body, true)['success'] ?? false), $body);
    }
}
