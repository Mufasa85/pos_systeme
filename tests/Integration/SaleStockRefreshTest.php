<?php

namespace Tests\Integration;

use App\Core\Database;
use App\Models\Shop;
use PHPUnit\Framework\TestCase;

/**
 * La réponse de `POST /api/vente` porte l'état de stock des produits vendus.
 *
 * La caisse ne recharge plus TOUT son catalogue après une vente
 * (25 requêtes, 24 Mo, ~10 s à 50 000 produits — mesuré). Le serveur
 * renvoie dans sa réponse l'état de stock des SEULS produits vendus
 * (`produits_modifies`), et le client met son catalogue à jour en place.
 *
 * Ces tests verrouillent le comportement :
 *   - la réponse contient `produits_modifies` avec les bons ids ;
 *   - le stock renvoyé est celui APRÈS déduction (assertion numérique) ;
 *   - un produit dont le stock tombe à 0 est renvoyé avec 0 ;
 *   - une RECHARGE renvoie une liste VIDE (elle ne touche pas au stock) ;
 *   - les champs existants de la réponse ne changent pas (le client mobile
 *     et le front en dépendent).
 */
class SaleStockRefreshTest extends TestCase
{
    private static $pdo;
    private $shopId;
    private $vendeurId;
    private $categoryId;
    private array $productIds = [];

    private array $sessionBackup = [];

    public static function setUpBeforeClass(): void
    {
        self::$pdo = Database::getInstance()->getConnection();
    }

    protected function setUp(): void
    {
        $this->sessionBackup = $_SESSION ?? [];

        $code = 'SSTV_' . strtoupper(bin2hex(random_bytes(3)));
        $this->shopId = (int)(new Shop())->create([
            'nom'   => 'Boutique Test Vente Stock',
            'code'  => $code,
            'actif' => 1,
        ]);

        $username = 'sstv_' . strtolower(bin2hex(random_bytes(4)));
        self::$pdo->prepare(
            'INSERT INTO utilisateurs (nom_utilisateur, mot_de_passe, nom_complet, role, shop_id, actif, acces_caisse)
             VALUES (?, \'x\', \'Test Vente Stock\', \'vendeur\', ?, 1, 1)'
        )->execute([$username, $this->shopId]);
        $this->vendeurId = (int)self::$pdo->lastInsertId();

        self::$pdo->prepare(
            'INSERT INTO categories (category, shop_id) VALUES (?, ?)'
        )->execute(['Catégorie Vente Stock', $this->shopId]);
        $this->categoryId = (int)self::$pdo->lastInsertId();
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

        // Les ventes créées par les tests.
        self::$pdo->prepare(
            'DELETE FROM details_vente WHERE vente_id IN (SELECT id FROM ventes WHERE vendeur_id = ?)'
        )->execute([$this->vendeurId]);
        self::$pdo->prepare('DELETE FROM ventes WHERE vendeur_id = ?')->execute([$this->vendeurId]);

        if ($this->vendeurId) {
            self::$pdo->prepare('DELETE FROM utilisateurs WHERE id = ?')->execute([$this->vendeurId]);
            $this->vendeurId = 0;
        }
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
     * Crée un produit avec un lot (FIFO), pour que la déduction de stock
     * fonctionne comme en production.
     */
    private function creerProduitAvecLot(float $stock): int
    {
        $username = 'SSTV' . bin2hex(random_bytes(5));

        $stmt = self::$pdo->prepare(
            'INSERT INTO produits
                (nom, code_barres, prix, stock, available_stock, category_id, shop_id, taxe_id)
             VALUES (?, ?, 10.00, ?, ?, ?, ?, 1)'
        );
        $stmt->execute([
            'Produit Vente Stock ' . $username,
            $username,
            $stock,
            $stock,
            $this->categoryId,
            $this->shopId,
        ]);
        $id = (int)self::$pdo->lastInsertId();
        $this->productIds[] = $id;

        // Un lot unique, sans péremption : la déduction FIFO sera triviale.
        $lot = self::$pdo->prepare(
            'INSERT INTO product_batches (product_id, shop_id, batch_number, stock, date_expiration)
             VALUES (?, ?, ?, ?, NULL)'
        );
        $lot->execute([$id, $this->shopId, 'LOT-' . $username, $stock]);

        return $id;
    }

    /**
     * Appelle `POST /api/vente` via le controleur.
     *
     * @return array{status: int, payload: array<string, mixed>}
     */
    private function vendre(array $payload): array
    {
        $_SESSION = [
            'user_id' => $this->vendeurId,
            'role'    => 'vendeur',
            'shop_id' => $this->shopId,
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

        return [
            'status'  => $status ?: 200,
            'payload' => json_decode($body, true) ?? [],
            'body'    => $body,
        ];
    }

    private function panier(array $articles): array
    {
        return [
            'articles'      => $articles,
            'sous_total_ht' => 100,
            'tva'           => 16,
            'total'         => 116,
            'type_facture'  => 'FV',
        ];
    }

    // ── Tests ────────────────────────────────────────────────────────────

    public function testLaReponseContientLesProduitsVendus(): void
    {
        $idA = $this->creerProduitAvecLot(50);
        $idB = $this->creerProduitAvecLot(20);

        $result = $this->vendre($this->panier([
            ['produit_id' => $idA, 'nom' => 'A', 'quantite' => 1, 'prix' => 50],
            ['produit_id' => $idB, 'nom' => 'B', 'quantite' => 1, 'prix' => 50],
        ]));

        $this->assertSame(200, $result['status'], $result['body']);
        $this->assertTrue($result['payload']['success'], $result['body']);

        $this->assertArrayHasKey(
            'produits_modifies',
            $result['payload'],
            'La reponse doit porter les produits modifies.'
        );
        $this->assertCount(2, $result['payload']['produits_modifies']);

        $ids = array_column($result['payload']['produits_modifies'], 'id');
        sort($ids);
        $expected = [$idA, $idB];
        sort($expected);
        $this->assertSame($expected, $ids);
    }

    public function testLeStockRenoyeEstCeluiApresLaDeduction(): void
    {
        $id = $this->creerProduitAvecLot(10);

        $result = $this->vendre($this->panier([
            ['produit_id' => $id, 'nom' => 'A', 'quantite' => 3, 'prix' => 10],
        ]));

        $this->assertSame(200, $result['status'], $result['body']);

        $snapshot = $result['payload']['produits_modifies'][0] ?? null;
        $this->assertNotNull($snapshot, 'Le produit vendu doit etre dans le snapshot.');
        $this->assertSame($id, (int)$snapshot['id']);

        // ASSERTION NUMERIQUE : 10 − 3 = 7.
        $this->assertEquals(7.0, (float)$snapshot['stock'], 'Le stock doit etre 10 - 3 = 7.');
        $this->assertEquals(7.0, (float)$snapshot['available_stock']);

        // Et la base doit dire la même chose.
        $row = self::$pdo->prepare('SELECT stock, available_stock FROM produits WHERE id = ?');
        $row->execute([$id]);
        $inDb = $row->fetch();
        $this->assertEquals((float)$inDb['stock'], (float)$snapshot['stock']);
    }

    public function testUnProduitDontLeStockTombeAZeroEstRenoyeAvecZero(): void
    {
        $id = $this->creerProduitAvecLot(2);

        $result = $this->vendre($this->panier([
            ['produit_id' => $id, 'nom' => 'A', 'quantite' => 2, 'prix' => 10],
        ]));

        $snapshot = $result['payload']['produits_modifies'][0] ?? null;
        $this->assertNotNull($snapshot);
        $this->assertEquals(0.0, (float)$snapshot['stock'], 'Le stock doit etre tombe a 0.');
        $this->assertEquals(0.0, (float)$snapshot['available_stock']);
    }

    public function testUneRechargeNeRenvoieAucunProduitModifie(): void
    {
        $id = $this->creerProduitAvecLot(10);

        $payload = $this->panier([
            ['produit_id' => $id, 'nom' => 'Recharge', 'quantite' => 1, 'prix' => 100],
        ]);
        // Les recharges passent par la meme route, avec `providerService`.
        $payload['providerService'] = 'snelregideso';

        $result = $this->vendre($payload);

        $this->assertSame(200, $result['status'], $result['body']);
        $this->assertTrue($result['payload']['success'], $result['body']);
        $this->assertSame(
            [],
            $result['payload']['produits_modifies'],
            'Une recharge ne touche pas au stock produits : la liste doit etre vide.'
        );
    }

    public function testLesChampsExistantsDeLaReponseSontInchanges(): void
    {
        $id = $this->creerProduitAvecLot(10);

        $result = $this->vendre($this->panier([
            ['produit_id' => $id, 'nom' => 'A', 'quantite' => 1, 'prix' => 10],
        ]));

        $payload = $result['payload'];
        // Le front (caisse, recharges) et le client mobile dependent de
        // ces champs : le nouveau champ est ADDITIF.
        $this->assertArrayHasKey('success', $payload);
        $this->assertArrayHasKey('numero_facture', $payload);
        $this->assertArrayHasKey('vente_id', $payload);
        $this->assertArrayHasKey('type_facture', $payload);
        $this->assertArrayHasKey('should_negate', $payload);
        $this->assertArrayHasKey('sejour_id', $payload);
        $this->assertArrayHasKey('extra_imputed', $payload);
    }

    public function testUnAvoirRestitueLeStock(): void
    {
        // Quantité NÉGATIVE : le stock doit être RESTAURÉ, et le snapshot
        // doit refléter l'état APRÈS restauration.
        $id = $this->creerProduitAvecLot(10);

        $result = $this->vendre($this->panier([
            ['produit_id' => $id, 'nom' => 'A', 'quantite' => -2, 'prix' => 10],
        ]));

        $this->assertSame(200, $result['status'], $result['body']);

        $snapshot = $result['payload']['produits_modifies'][0] ?? null;
        $this->assertNotNull($snapshot);
        // 10 + 2 = 12.
        $this->assertEquals(12.0, (float)$snapshot['stock'], 'Un avoir doit restaurer le stock.');
    }
}
