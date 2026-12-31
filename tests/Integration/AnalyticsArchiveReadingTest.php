<?php

namespace Tests\Integration;

use App\Core\Database;
use App\Services\AnalyticsService;
use PHPUnit\Framework\TestCase;

/**
 * Décision D2 — la page `/analytics` DOIT lire les archives.
 *
 * ⚠️ POURQUOI CE TEST EXISTE
 *
 * `scripts/archive_data.php` déplace les ventes de plus de 3 mois vers
 * `ventes_archive` / `details_vente_archive`, puis les SUPPRIME des tables
 * courantes. Sans lecture des archives, le chiffre d'affaires de la page
 * baisse tout seul au fil des mois : la page afficherait « 3 mois de CA »
 * en\caption « depuis toujours ». C'est un bug de justesse.
 *
 * ⚠️ LE PIÈGE QUE CE TEST GARDE
 *
 * Fusionner deux top-10 partiels (le top 10 des ventes courantes + le top
 * 10 des archives) est FAUX : un produit peut être 11ᵉ dans chaque partie
 * tout en étant le MEILLEUR produit global, parce que son CA se cumule.
 * Le test le prouve en plaçant un produit « neutre » dans chaque partie.
 */
class AnalyticsArchiveReadingTest extends TestCase
{
    private static $pdo;
    private $shopId;
    private $categoryId;
    private $productId;
    private $vendeurId;
    private $createdProducts = [];

    public static function setUpBeforeClass(): void
    {
        self::$pdo = Database::getInstance()->getConnection();
    }

    protected function setUp(): void
    {
        self::$pdo->prepare(
            'INSERT INTO shops (nom, code, actif) VALUES (?, ?, 1)'
        )->execute(['Boutique Archive', 'ARC' . strtoupper(bin2hex(random_bytes(3)))]);
        $this->shopId = (int) self::$pdo->lastInsertId();

        self::$pdo->prepare(
            'INSERT INTO categories (category, shop_id) VALUES (?, ?)'
        )->execute(['CatArchive', $this->shopId]);
        $this->categoryId = (int) self::$pdo->lastInsertId();

        self::$pdo->prepare(
            'INSERT INTO utilisateurs (nom_utilisateur, mot_de_passe, nom_complet, role, shop_id, actif, acces_caisse)
             VALUES (?, "x", ?, "vendeur", ?, 1, 1)'
        )->execute([
            'ARCV_' . strtoupper(bin2hex(random_bytes(4))),
            'Vendeur Archive',
            $this->shopId,
        ]);
        $this->vendeurId = (int) self::$pdo->lastInsertId();

        // Un produit « neutre » : vendu un peu dans les tables courantes
        // ET un peu dans les archives. C'est le produit qui rend la fusion
        // de top-10 partiels fausse.
        $this->productId = $this->creerProduit('Produit Neutre', 1000.00);
    }

    protected function tearDown(): void
    {
        foreach ($this->createdProducts as $id) {
            self::$pdo->prepare('DELETE FROM product_batches WHERE product_id = ?')->execute([$id]);
            self::$pdo->prepare('DELETE FROM produits WHERE id = ?')->execute([$id]);
        }
        $this->createdProducts = [];

        self::$pdo->exec('DELETE FROM details_vente_archive WHERE vente_id IN (SELECT id FROM ventes_archive WHERE numero_facture LIKE "ARC-%")');
        self::$pdo->exec('DELETE FROM details_vente WHERE vente_id IN (SELECT id FROM ventes WHERE numero_facture LIKE "ARC-%")');
        self::$pdo->exec('DELETE FROM ventes_archive WHERE numero_facture LIKE "ARC-%"');
        self::$pdo->exec('DELETE FROM ventes WHERE numero_facture LIKE "ARC-%"');
        self::$pdo->exec('DELETE FROM utilisateurs WHERE id = ' . (int) $this->vendeurId);
        self::$pdo->exec('DELETE FROM categories WHERE id = ' . (int) $this->categoryId);
        self::$pdo->exec('DELETE FROM shops WHERE id = ' . (int) $this->shopId);
    }

    private function creerProduit(string $nom, float $prix): int
    {
        $code = 'ARC_' . strtoupper(bin2hex(random_bytes(6)));
        self::$pdo->prepare(
            'INSERT INTO produits (code_barres, nom, category_id, shop_id, prix, stock, stock_minimum, product_type, remise_type, remise_value, taxe_specifique_type, taxe_specifique_value, available_stock)
             VALUES (?, ?, ?, ?, ?, 100, 5, "unite", "%", 0, "%", 0, 100)'
        )->execute([$code, $nom, $this->categoryId, $this->shopId, $prix]);
        $id = (int) self::$pdo->lastInsertId();
        $this->createdProducts[] = $id;

        return $id;
    }

    /**
     * Crée une vente dans les tables COURANTES.
     */
    private function creerVente(string $numero, float $total, string $date, int $productId, float $qte = 1.0): int
    {
        self::$pdo->prepare(
            'INSERT INTO ventes (numero_facture, invoice_type, est_hotel, sous_total_ht, tva, total, payments,
                    vendeur_id, shop_id, date, type_vente, store_isf)
             VALUES (?, "FV", 0, ?, 0, ?, NULL, ?, ?, ?, "product", "ARC-ISF")'
        )->execute([$numero, $total, $total, $this->vendeurId, $this->shopId, $date]);
        $venteId = (int) self::$pdo->lastInsertId();

        self::$pdo->prepare(
            'INSERT INTO details_vente (vente_id, ligne_type, libelle, produit_id, quantite, prix,
                    remise_type, remise_value, taxe_specifique_type, taxe_specifique_value, tax_rate, tax_etiquette, tax_groupe)
             VALUES (?, "produit", NULL, ?, ?, ?, "%", 0, "%", 0, 0, "A", "Groupe A")'
        )->execute([$venteId, $productId, $qte, $total / $qte]);

        return $venteId;
    }

    /**
     * Crée une vente ARCHIVÉE (le résultat de `archive_data.php`).
     *
     * ⚠️ `ventes_archive.id` n'est PAS auto-incrémenté : l'archivage
     * COPIE l'id d'origine. Le test doit donc fournir un id explicite,
     * sinon MySQL refuse l'INSERT (« Field 'id' doesn't have a default
     * value »).
     */
    private function creerVenteArchivee(string $numero, float $total, string $date, int $productId, float $qte = 1.0): int
    {
        $idArchive = (int) self::$pdo->lastInsertId() + 1;
        // Un id d'archive ne doit jamais entrer en collision avec un id
        // de vente courante : on part d'un base élevée.
        $idArchive = 900000000 + (int) self::$pdo->query('SELECT COUNT(*) FROM ventes_archive')->fetchColumn();

        self::$pdo->prepare(
            'INSERT INTO ventes_archive (id, numero_facture, invoice_type, est_hotel, sous_total_ht, tva, total, payments,
                    vendeur_id, shop_id, date, type_vente, store_isf)
             VALUES (?, ?, "FV", 0, ?, 0, ?, NULL, ?, ?, ?, "product", "ARC-ISF")'
        )->execute([$idArchive, $numero, $total, $total, $this->vendeurId, $this->shopId, $date]);
        $venteId = $idArchive;

        // ⚠️ `details_vente_archive.id` n'est PAS auto-incrémenté non
        // plus (l'archivage copie l'id du détail d'origine).
        $idDetail = 950000000 + (int) self::$pdo->query('SELECT COUNT(*) FROM details_vente_archive')->fetchColumn();

        self::$pdo->prepare(
            'INSERT INTO details_vente_archive (id, vente_id, ligne_type, libelle, produit_id, quantite, prix,
                    remise_type, remise_value, taxe_specifique_type, taxe_specifique_value, tax_rate, tax_etiquette, tax_groupe)
             VALUES (?, ?, "produit", NULL, ?, ?, ?, "%", 0, "%", 0, 0, "A", "Groupe A")'
        )->execute([$idDetail, $venteId, $productId, $qte, $total / $qte]);

        return $venteId;
    }

    public function testLesKpiIncluentLesArchives(): void
    {
        $service = new AnalyticsService();

        // Une vente courante de 1000.
        $this->creerVente('ARC-C1', 1000.00, date('Y-m-d H:i:s'), $this->productId);

        // Une vente ARCHIVÉE de 5000, datée d'il y a un an.
        $this->creerVenteArchivee('ARC-A1', 5000.00, date('Y-m-d H:i:s', strtotime('-1 year')), $this->productId);

        $kpis = $service->getKpis($this->shopId);

        // ⚠️ Sans la lecture des archives, le CA serait 1 000 au lieu de
        // 6 000 : c'est exactement le bug que D2 corrige.
        $this->assertEqualsWithDelta(
            6000.00,
            $kpis['total'],
            0.01,
            'Le CA doit inclure les ventes archivées'
        );
        $this->assertSame(2, $kpis['count'], 'Le nombre de ventes doit inclure les archives');
    }

    public function testLesSeriesIncluentLesArchives(): void
    {
        $service = new AnalyticsService();

        $jour = date('Y-m-d', strtotime('-1 year'));
        $this->creerVenteArchivee('ARC-A2', 2500.00, $jour . ' 10:00:00', $this->productId);

        $series = $service->getSalesSeries($this->shopId);

        $this->assertArrayHasKey(
            $jour,
            $series['parJour'],
            'Le jour d\'une vente archivée doit apparaître dans la série journalière'
        );
        $this->assertEqualsWithDelta(
            2500.00,
            $series['parJour'][$jour],
            0.01,
            'Le CA du jour archivé doit être correct'
        );
    }

    public function testUnProduitClasseParSonCaCumuleCourantPlusArchive(): void
    {
        $service = new AnalyticsService();

        // Un produit « neutre » : 600 dans les tables courantes.
        $this->creerVente('ARC-C2', 600.00, date('Y-m-d H:i:s'), $this->productId);

        // 10 autres produits à 1000 (dans les tables courantes).
        for ($i = 0; $i < 10; $i++) {
            $pid = $this->creerProduit('Produit Fort ' . $i, 1000.00);
            $this->creerVente('ARC-CF' . $i, 1000.00, date('Y-m-d H:i:s'), $pid);
        }

        // Le produit « neutre » reçoit 900 dans les ARCHIVES : son CA
        // cumulé = 600 + 900 = 1 500, il est donc le PREMIER.
        //
        // ⚠️ Avec une fusion de top-10 partiels, il serait 1ᵉʳ dans les
        // archives (900) mais ABSENT du top 10 courant (600 < 1 000) :
        // la fusion le trouverait quand même. Pour prouver que la fusion
        // est fausse, il faut qu'il soit ABSENT des DEUX top 10 : d'où le
        // test `testUnProduitAbsentDesDeuxTop10NAEstPasTrouve`.
        $this->creerVenteArchivee('ARC-A3', 900.00, date('Y-m-d H:i:s', strtotime('-1 year')), $this->productId);

        $rankings = $service->getRankings($this->shopId, null);

        $premier = $rankings['produits'][0] ?? null;
        $this->assertNotNull($premier, 'Le classement doit être non vide');
        $this->assertSame(
            $this->productId,
            $premier['id'],
            'Le produit au CA cumulé (courant + archive) doit être le premier'
        );
        $this->assertEqualsWithDelta(
            1500.00,
            $premier['ca'],
            0.01,
            'Le CA du premier produit doit cumuler les deux tables'
        );
    }

    public function testUnProduitAbsentDesDeuxTop10NAEstPasTrouve(): void
    {
        $service = new AnalyticsService();

        // 12 produits « forts » à 1 000 dans les tables COURANTES.
        for ($i = 0; $i < 12; $i++) {
            $pid = $this->creerProduit('Produit Fort ' . $i, 1000.00);
            $this->creerVente('ARC-CG' . $i, 1000.00, date('Y-m-d H:i:s'), $pid);
        }

        // 12 autres produits « forts » à 1 000 dans les ARCHIVES.
        for ($i = 0; $i < 12; $i++) {
            $pid = $this->creerProduit('Produit Archive ' . $i, 1000.00);
            $this->creerVenteArchivee('ARC-AG' . $i, 1000.00, date('Y-m-d H:i:s', strtotime('-1 year')), $pid);
        }

        // Le produit « neutre » : 400 dans les tables courantes ET 400 dans
        // les archives. Il est donc 13ᵉ de chaque partie, mais son CA
        // cumulé (800) est MEILLEUR que celui de tous les autres (1 000
        // chacun… non : 800 < 1 000).
        //
        // On le règle à 600 + 600 = 1 200 : il devient le MEILLEUR produit
        // global, et il est ABSENT du top 10 de chaque partie.
        $this->creerVente('ARC-C3', 600.00, date('Y-m-d H:i:s'), $this->productId);
        $this->creerVenteArchivee('ARC-A4', 600.00, date('Y-m-d H:i:s', strtotime('-1 year')), $this->productId);

        $rankings = $service->getRankings($this->shopId, null);

        $ids = array_column($rankings['produits'], 'id');
        $this->assertContains(
            $this->productId,
            $ids,
            'Le meilleur produit global doit être trouvé même absent du top 10 de chaque table'
        );
        $this->assertSame(
            $this->productId,
            $rankings['produits'][0]['id'],
            'Le produit cumulé (1 200) doit être le premier'
        );
        $this->assertEqualsWithDelta(
            1200.00,
            $rankings['produits'][0]['ca'],
            0.01,
            'Le CA cumulé doit être 600 + 600'
        );
    }

    public function testLesCategoriesIncluentLesArchives(): void
    {
        $service = new AnalyticsService();

        $this->creerVenteArchivee('ARC-A5', 777.00, date('Y-m-d H:i:s', strtotime('-1 year')), $this->productId);

        $rankings = $service->getRankings($this->shopId, null);

        $this->assertArrayHasKey(
            'CatArchive',
            $rankings['categories'],
            'La catégorie des ventes archivées doit être présente'
        );
        $this->assertEqualsWithDelta(
            777.00,
            $rankings['categories']['CatArchive'],
            0.01,
            'Le CA par catégorie doit inclure les archives'
        );
    }

    public function testLeSuperAdminAgregeLesArchives(): void
    {
        $service = new AnalyticsService();

        // ⚠️ Le super_admin agrège TOUTES les boutiques : son CA total
        // n'est pas prévisible (la base de test contient d'autres ventes).
        // Ce qui est vérifié ici, c'est l'INCLUSION de l'archive : le CA
        // du super_admin doit être supérieur à celui de la seule boutique
        // du test, et l'écart doit valoir exactement le montant archivé.
        $avant = $service->getKpis(null);

        $this->creerVenteArchivee('ARC-A6', 333.00, date('Y-m-d H:i:s', strtotime('-1 year')), $this->productId);

        $apres = $service->getKpis(null);

        $this->assertEqualsWithDelta(
            $avant['total'] + 333.00,
            $apres['total'],
            0.01,
            'Le super_admin doit voir les ventes archivées'
        );
        $this->assertSame(
            $avant['count'] + 1,
            $apres['count'],
            'Le super_admin doit compter les ventes archivées'
        );
    }
}
