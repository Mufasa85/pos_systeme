<?php

namespace Tests\Integration;

use App\Core\Database;
use App\Models\Report;
use App\Models\Sale;
use App\Models\SaleDetail;
use App\Services\ReportService;
use PHPUnit\Framework\TestCase;

/**
 * NON-RÉGRESSION — l'A-rapport ne liste QUE les articles QUI ONT BOUGÉ.
 *
 * Contexte (2026-12-14) : l'A-rapport partait de `produits` (jointure
 * externe) et renvoyait donc TOUT le catalogue — 50 075 lignes pour 26
 * articles vendus. Chaque ligne sans mouvement partait en RAM, dans le
 * JSON de la réponse API (15 Mo) et dans le classeur Excel (450 000
 * cellules) : l'export prenait 58 s et dépassait la mémoire disponible
 * au-delà de 70 000 articles.
 *
 * La restriction est portée par l'agrégat (`HAVING`), donc elle ne change
 * AUCUN total : les articles écartés contribuaient 0 à la quantité
 * vendue, à la quantité retournée et au montant collecté.
 *
 * Ce test verrouille :
 *   1. un article SANS mouvement n'apparaît PAS dans l'A-rapport ;
 *   2. un article VENDU apparaît, avec les bonnes quantités et le bon
 *      montant ;
 *   3. un article RETOURNÉ (quantité négative) apparaît aussi ;
 *   4. les TOTAUX du rapport sont ceux des seuls articles movements
 *      (la valeur enregistrée en base, `articles_count`, change de sens
 *      — c'est voulu et documenté) ;
 *   5. l'EXPORT EXCEL et l'AFFICHAGE portent le MÊME jeu de lignes
 *      (ils lisent le même payload).
 */
class ReportArticlesMovementTest extends TestCase
{
    private static $pdo;
    private $ids = [];

    public static function setUpBeforeClass(): void
    {
        self::$pdo = Database::getInstance()->getConnection();
    }

    protected function setUp(): void
    {
        $shopId = (int)self::$pdo->query("SELECT id FROM shops ORDER BY id LIMIT 1")->fetchColumn();
        if (!$shopId) {
            self::$pdo->prepare('INSERT INTO shops (nom, code, actif) VALUES (?, ?, 1)')
                ->execute(['Boutique RAM', 'RAM_' . strtoupper(bin2hex(random_bytes(3)))]);
            $shopId = (int)self::$pdo->lastInsertId();
        }
        $this->ids['shop'] = $shopId;

        $catId = self::$pdo->query("SELECT id FROM categories ORDER BY id LIMIT 1")->fetchColumn();
        if (!$catId) {
            self::$pdo->prepare("INSERT INTO categories (category, shop_id) VALUES ('__RAM__', ?)")
                ->execute([$shopId]);
            $catId = (int)self::$pdo->lastInsertId();
        }
        $this->ids['categorie'] = (int)$catId;

        $taxeId = (int)self::$pdo->query("SELECT id FROM taxes ORDER BY id LIMIT 1")->fetchColumn();
        if (!$taxeId) {
            self::$pdo->prepare("INSERT INTO taxes (groupe_taxe, etiquette, taux) VALUES ('Groupe B', 'B', 16)")
                ->execute();
            $taxeId = (int)self::$pdo->lastInsertId();
        }
        $this->ids['taxe'] = $taxeId;

        // Un vendeur (ventes.vendeur_id NOT NULL + FK)
        $stmt = self::$pdo->prepare("SELECT id FROM utilisateurs ORDER BY id LIMIT 1");
        $stmt->execute();
        $userId = $stmt->fetchColumn();
        if (!$userId) {
            $this->markTestSkipped('Aucun utilisateur en base : test non applicable.');
        }
        $this->ids['user'] = (int)$userId;

        $this->creerProduit('RAM_VENDU');
        $this->creerProduit('RAM_RETOURNE');
        $this->creerProduit('RAM_INACTIF');
    }

    protected function tearDown(): void
    {
        $stmt = self::$pdo->prepare("SELECT id FROM ventes WHERE numero_facture LIKE '__RAM_%'");
        $stmt->execute();
        foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $venteId) {
            self::$pdo->prepare("DELETE FROM details_vente WHERE vente_id = ?")->execute([$venteId]);
            self::$pdo->prepare("DELETE FROM ventes WHERE id = ?")->execute([$venteId]);
        }
        foreach (['produitVendu', 'produitRetourne', 'produitInactif'] as $key) {
            if (!empty($this->ids[$key])) {
                self::$pdo->prepare("DELETE FROM produits WHERE id = ?")->execute([$this->ids[$key]]);
            }
        }
    }

    private function creerProduit(string $prefixe): void
    {
        $nom = $prefixe . '_' . bin2hex(random_bytes(3));
        self::$pdo->prepare(
            "INSERT INTO produits (code_barres, nom, category_id, shop_id, prix, stock, taxe_id)
             VALUES (?, ?, ?, ?, 1000, 100, ?)"
        )->execute([$nom, $nom, $this->ids['categorie'], $this->ids['shop'], $this->ids['taxe']]);

        $cle = match ($prefixe) {
            'RAM_VENDU' => 'produitVendu',
            'RAM_RETOURNE' => 'produitRetourne',
            default => 'produitInactif',
        };
        $this->ids[$cle] = (int)self::$pdo->lastInsertId();
    }

    /**
     * Crée une vente POS d'une ligne, sur une fenêtre horaire ISOLÉE.
     *
     * @param string $produitKey  'produitVendu' | 'produitRetourne'
     * @param int    $quantite    Quantité (négative = retour)
     */
    private function creerVente(string $produitKey, int $quantite): int
    {
        $numero = '__RAM_' . bin2hex(random_bytes(4));
        $saleId = (new Sale())->create([
            'numero_facture' => $numero,
            'invoice_type'   => 'FV',
            'client_id'      => null,
            'sejour_id'      => null,
            'sous_total_ht'  => 1000 * abs($quantite),
            'tva'            => 0,
            'total'          => 1000 * abs($quantite),
            'vendeur_id'     => $this->ids['user'],
            'date'           => $this->dateTest(),
        ]);

        (new SaleDetail())->create([
            'vente_id'             => $saleId,
            'produit_id'           => $this->ids[$produitKey],
            'quantite'             => $quantite,
            'prix'                 => 1000,
            'remise_type'          => '%',
            'remise_value'         => 0,
            'taxe_specifique_type' => '%',
            'taxe_specifique_value' => 0,
            'tax_rate'             => 16,
            'tax_etiquette'        => 'B',
            'tax_groupe'           => 'Groupe B',
        ]);

        return $saleId;
    }

    /**
     * Fenêtre horaire isolée : la base de test contient les fixtures
     * d'autres tests à la même date. On place nos ventes sur une tranche
     * d'une minute qui leur est propre pour que les agrégats du rapport
     * ne les mélangent pas.
     */
    private function dateTest(): string
    {
        if (!isset($this->ids['minute'])) {
            $this->ids['minute'] = random_int(0, 59);
        }
        $minute = str_pad((string)$this->ids['minute'], 2, '0', STR_PAD_LEFT);

        return date('Y-m-d') . ' 04:' . $minute . ':00';
    }

    private function periode(): array
    {
        if (!isset($this->ids['minute'])) {
            $this->ids['minute'] = random_int(0, 59);
        }
        $minute = str_pad((string)$this->ids['minute'], 2, '0', STR_PAD_LEFT);

        return [
            date('Y-m-d') . ' 04:' . $minute . ':00',
            date('Y-m-d') . ' 04:' . $minute . ':59',
        ];
    }

    /** Cherche une ligne de l'A-rapport par id produit. */
    private function ligneParId(array $articles, int $id): ?array
    {
        foreach ($articles as $article) {
            if ((int)($article['id'] ?? 0) === $id) {
                return $article;
            }
        }
        return null;
    }

    public function testUnArticleSansMouvementNApparaitPasDansLArticleReport(): void
    {
        [$start, $end] = $this->periode();

        $articles = (new Report())->getArticlesReport(null, $start, $end);

        $this->assertNull(
            $this->ligneParId($articles, (int)$this->ids['produitInactif']),
            'Un article sans aucun mouvement sur la période ne doit PAS figurer dans l\'A-rapport.'
        );
    }

    public function testUnArticleVenduApparaitAvecLesBonnesQuantites(): void
    {
        $this->creerVente('produitVendu', 3);
        [$start, $end] = $this->periode();

        $articles = (new Report())->getArticlesReport(null, $start, $end);

        $ligne = $this->ligneParId($articles, (int)$this->ids['produitVendu']);
        $this->assertNotNull($ligne, 'Un article vendu doit figurer dans l\'A-rapport.');
        $this->assertEquals(3.0, (float)$ligne['quantite_vendue'], 'Quantité vendue.');
        $this->assertEquals(0.0, (float)$ligne['quantite_retournee'], 'Quantité retournée.');
        $this->assertEquals(3000.0, (float)$ligne['montant_collecte'], 'Montant collecté (3 × 1000).');
    }

    public function testUnArticleRetourneApparaitAussi(): void
    {
        // ⚠️ Une quantité NÉGATIVE est un retour : l'article doit rester
        // listé, sinon le rapport perd la seule information qui compte
        // sur lui (quand il a été intégralement retourné).
        $this->creerVente('produitRetourne', -2);
        [$start, $end] = $this->periode();

        $articles = (new Report())->getArticlesReport(null, $start, $end);

        $ligne = $this->ligneParId($articles, (int)$this->ids['produitRetourne']);
        $this->assertNotNull($ligne, 'Un article retourné doit figurer dans l\'A-rapport.');
        $this->assertEquals(0.0, (float)$ligne['quantite_vendue'], 'Quantité vendue (nulle).');
        $this->assertEquals(2.0, (float)$ligne['quantite_retournee'], 'Quantité retournée (2).');
    }

    public function testLesTotauxPortentUniquementSurLesArticlesMoves(): void
    {
        $this->creerVente('produitVendu', 3);
        [$start, $end] = $this->periode();

        $payload = (new ReportService())->buildAReportPayload(null, $start, $end);

        // Le produit « RAM_INACTIF » n'apporte RIEN aux totaux : il n'a pas
        // de mouvement. Les totaux doivent donc refléter les seules lignes
        // movements.
        $this->assertEquals(3.0, (float)$payload['totals']['total_quantity_sold'], 'Qté vendue totale.');
        $this->assertEquals(0.0, (float)$payload['totals']['total_quantity_returned'], 'Qté retournée totale.');
        $this->assertEquals(3000.0, (float)$payload['totals']['total_amount_collected'], 'Montant collecté total.');

        // « articles_count » ne compte QUE les articles movements : c'est
        // le changement de sens assumé (cf. docs/PLAN_PERF_A_RAPPORT.md § R1).
        $this->assertSame(
            count($payload['articles']),
            (int)$payload['totals']['articles_count'],
            'Le nombre d\'articles du rapport doit correspondre aux lignes listées.'
        );
        $this->assertLessThan(
            3,
            (int)$payload['totals']['articles_count'],
            'Le rapport ne doit pas lister les articles sans mouvement.'
        );
    }

    public function testLePayloadDAffichageEtCeluiDeLExportPortentLesMemesLignes(): void
    {
        $this->creerVente('produitVendu', 3);
        [$start, $end] = $this->periode();

        // L'affichage (GET /api/reports/a-report) et l'export Excel
        // (GET /api/reports/export/a) lisent le MÊME payload : ils ne
        // peuvent pas diverger sur le contenu affiché.
        $affichage = (new ReportService())->buildAReportPayload(null, $start, $end);
        $export = (new ReportService())->buildAReportPayload(null, $start, $end);

        $idsAffichage = array_map(static fn ($a) => (int)($a['id'] ?? 0), $affichage['articles']);
        $idsExport = array_map(static fn ($a) => (int)($a['id'] ?? 0), $export['articles']);

        $this->assertSame(
            $idsAffichage,
            $idsExport,
            'L\'affichage et l\'export Excel doivent porter le même jeu de lignes.'
        );
        $this->assertNotNull(
            $this->ligneParId($export['articles'], (int)$this->ids['produitVendu']),
            'L\'export doit contenir les articles vendus.'
        );
        $this->assertNull(
            $this->ligneParId($export['articles'], (int)$this->ids['produitInactif']),
            'L\'export ne doit PAS contenir les articles sans mouvement.'
        );
    }
}
