<?php

namespace Tests\Integration;

use App\Core\Database;
use App\Models\Report;
use PHPUnit\Framework\TestCase;

/**
 * ÉCHELLE — l'A-rapport sur un volume « 1 000+ produits / 1 000+ ventes ».
 *
 * Ce test ne vérifie pas des CHIFFRES (ils dependent de la machine), il
 * vérifie trois INVARIANTS que l'optimisation de décembre 2026 doit tenir
 * à cette échelle :
 *
 *   1. le rapport ne liste QUE les articles qui ont bougé — le reste du
 *      catalogue (l'essentiel du volume ici) ne doit pas apparaître ;
 *   2. les TOTAUX du rapport portent sur ces seules lignes, et ils sont
 *      recalculables indépendamment (le test les recalcule en SQL) ;
 *   3. le rapport n'est pas plus lent qu'avant de façon pathologique :
 *      on borne le temps de lecture SQL (le seuil est large, c'est un
 *      garde-fou contre une régression type « retour au GROUP BY sur
 *      50 000 produits », pas un test de performance).
 *
 * ⚠️ Le jeu de données est cree ici (et detruit a la fin) : on ne touche
 *    JAMAIS aux ventes des autres tests.
 */
class ReportArticlesScaleTest extends TestCase
{
    private static $pdo;
    private array $ids = [];
    private $periodeDebut;
    private $periodeFin;

    public static function setUpBeforeClass(): void
    {
        self::$pdo = Database::getInstance()->getConnection();
    }

    protected function setUp(): void
    {
        // ── Une boutique de test ────────────────────────────────────
        self::$pdo->prepare('INSERT INTO shops (nom, code, isf, actif) VALUES (?, ?, ?, 1)')
            ->execute(['Boutique Echelle', 'ECH_' . strtoupper(bin2hex(random_bytes(3))), 'ISF-ECH']);
        $this->ids['shop'] = (int)self::$pdo->lastInsertId();

        // ── Une categorie ───────────────────────────────────────────
        self::$pdo->prepare('INSERT INTO categories (category, shop_id) VALUES (?, ?)')
            ->execute(['Echelle', $this->ids['shop']]);
        $this->ids['categorie'] = (int)self::$pdo->lastInsertId();

        // ── Un vendeur ──────────────────────────────────────────────
        $stmt = self::$pdo->prepare('SELECT id FROM utilisateurs ORDER BY id LIMIT 1');
        $stmt->execute();
        $userId = $stmt->fetchColumn();
        if (!$userId) {
            $this->markTestSkipped('Aucun utilisateur en base : test non applicable.');
        }
        $this->ids['user'] = (int)$userId;

        // ── 1 200 PRODUITS ──────────────────────────────────────────
        // 800 seront vendus, 400 resteront SANS MOUVEMENT : c'est la
        // masse que l'A-rapport ne doit plus lister.
        $this->ids['produitsVendus'] = [];
        $this->ids['produitsMuets'] = [];

        $stmt = self::$pdo->prepare(
            'INSERT INTO produits (code_barres, nom, category_id, shop_id, prix, stock, taxe_id)
             VALUES (?, ?, ?, ?, 1000, 100, 1)'
        );
        for ($i = 0; $i < 1200; $i++) {
            $code = 'ECH' . str_pad((string)$i, 8, '0', STR_PAD_LEFT);
            $stmt->execute([$code, 'Produit echelle ' . $i, $this->ids['categorie'], $this->ids['shop']]);
            $id = (int)self::$pdo->lastInsertId();
            if ($i < 800) {
                $this->ids['produitsVendus'][] = $id;
            } else {
                $this->ids['produitsMuets'][] = $id;
            }
        }

        // ── 1 100 VENTES ────────────────────────────────────────────
        // Chaque vente porte 2 a 5 lignes ; 1 vente sur 10 comporte un
        // RETOUR (quantité negative).
        $this->periodeDebut = date('Y-m-d 00:00:00', strtotime('-40 days'));
        $this->periodeFin = date('Y-m-d 23:59:59');

        $stmtVente = self::$pdo->prepare(
            'INSERT INTO ventes
                (numero_facture, invoice_type, est_hotel, sous_total_ht, tva, total, payments, vendeur_id, shop_id, date, client_id, type_vente)
             VALUES (?, "FV", 0, ?, ?, ?, ?, ?, ?, ?, NULL, "product")'
        );
        $stmtDetail = self::$pdo->prepare(
            'INSERT INTO details_vente
                (vente_id, ligne_type, libelle, produit_id, quantite, prix, remise_type, remise_value, taxe_specifique_type, taxe_specifique_value, tax_rate, tax_etiquette, tax_groupe)
             VALUES (?, "produit", ?, ?, ?, 1000, "%", 0, "%", 0, 0, "A", "Groupe A")'
        );

        $nbProduitsVendus = count($this->ids['produitsVendus']);

        for ($v = 0; $v < 1100; $v++) {
            $nbLignes = 2 + ($v % 4);
            $estRetour = ($v % 10 === 0);
            $ht = 0.0;

            $lignes = [];
            for ($l = 0; $l < $nbLignes; $l++) {
                // ⚠️ Le pas DOIT etre premier avec le nombre de produits
                // (c'est un indice premier avec 800 → le tirage parcourt
                // TOUTE la plage ; un pas commun a 800 ne toucherait que
                // 1/5 du catalogue).
                $idProduit = $this->ids['produitsVendus'][($v * 7 + $l * 11) % $nbProduitsVendus];
                $quantite = ($estRetour && $l === 0) ? -2 : (1 + (($v + $l) % 3));
                $lignes[] = [$idProduit, $quantite];
                $ht += $quantite * 1000;
            }

            $date = date('Y-m-d H:i:s', strtotime($this->periodeDebut) + ($v * 600));
            $stmtVente->execute([
                'ECH-' . str_pad((string)$v, 6, '0', STR_PAD_LEFT),
                $ht,
                0,
                $ht,
                json_encode([['type' => 'ESPECES', 'amount' => $ht]]),
                $this->ids['user'],
                $this->ids['shop'],
                $date,
            ]);
            $venteId = (int)self::$pdo->lastInsertId();

            foreach ($lignes as [$idProduit, $quantite]) {
                $stmtDetail->execute([$venteId, 'Produit echelle', $idProduit, $quantite]);
            }
        }
    }

    protected function tearDown(): void
    {
        // Les ventes du test (prefixe ECH-) et leurs lignes.
        $stmt = self::$pdo->prepare("SELECT id FROM ventes WHERE numero_facture LIKE 'ECH-%'");
        $stmt->execute();
        foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $venteId) {
            self::$pdo->prepare('DELETE FROM details_vente WHERE vente_id = ?')->execute([$venteId]);
            self::$pdo->prepare('DELETE FROM ventes WHERE id = ?')->execute([$venteId]);
        }
        // Les produits du test (codes ECH…).
        $stmt = self::$pdo->prepare("SELECT id FROM produits WHERE code_barres LIKE 'ECH%'");
        $stmt->execute();
        foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $produitId) {
            self::$pdo->prepare('DELETE FROM produits WHERE id = ?')->execute([$produitId]);
        }
        self::$pdo->prepare('DELETE FROM categories WHERE id = ?')->execute([$this->ids['categorie']]);
        self::$pdo->prepare('DELETE FROM shops WHERE id = ?')->execute([$this->ids['shop']]);
    }

    /**
     * Les totaux du rapport, recalcules INDEPENDAMMENT en SQL.
     */
    private function totauxAttendus(): array
    {
        $sql = 'SELECT
                    COALESCE(SUM(CASE WHEN dv.quantite > 0 THEN dv.quantite ELSE 0 END), 0) as qv,
                    COALESCE(SUM(CASE WHEN dv.quantite < 0 THEN ABS(dv.quantite) ELSE 0 END), 0) as qr,
                    COALESCE(SUM(CASE WHEN dv.quantite > 0 THEN (dv.quantite * dv.prix) ELSE 0 END), 0) as mc,
                    COUNT(DISTINCT dv.produit_id) as nb
                FROM details_vente dv
                INNER JOIN ventes v ON dv.vente_id = v.id
                WHERE v.date BETWEEN ? AND ? AND v.shop_id = ?';

        $st = self::$pdo->prepare($sql);
        $st->execute([$this->periodeDebut, $this->periodeFin, $this->ids['shop']]);

        return $st->fetch();
    }

    public function testLeRapportNeListeQueLesArticlesAvecMouvement(): void
    {
        $articles = (new Report())->getArticlesReport(
            $this->ids['shop'],
            $this->periodeDebut,
            $this->periodeFin
        );

        $attendus = $this->totauxAttendus();
        $nbAttendu = (int)$attendus['nb'];

        // 1 200 produits au catalogue, ~800 avec mouvement.
        $this->assertGreaterThan(
            700,
            $nbAttendu,
            'Le jeu de test doit contenir plus de 700 articles vendus (sinon il ne teste rien).'
        );
        $this->assertLessThan(
            1200,
            $nbAttendu,
            'Le jeu de test doit contenir des articles SANS mouvement (sinon il ne teste rien).'
        );

        $this->assertCount(
            $nbAttendu,
            $articles,
            'Le rapport doit lister exactement les articles qui ont bougé.'
        );

        // Aucun article muet ne doit apparaitre.
        $idsMuets = array_flip($this->ids['produitsMuets']);
        foreach ($articles as $article) {
            $this->assertArrayNotHasKey(
                (int)$article['id'],
                $idsMuets,
                'Un article SANS mouvement ne doit pas figurer dans l\'A-rapport.'
            );
        }
    }

    public function testLesTotauxDuRapportSontExacts(): void
    {
        $articles = (new Report())->getArticlesReport(
            $this->ids['shop'],
            $this->periodeDebut,
            $this->periodeFin
        );

        $attendus = $this->totauxAttendus();

        $qv = 0.0;
        $qr = 0.0;
        $mc = 0.0;
        foreach ($articles as $article) {
            $qv += (float)$article['quantite_vendue'];
            $qr += (float)$article['quantite_retournee'];
            $mc += (float)$article['montant_collecte'];
        }

        $this->assertEquals((float)$attendus['qv'], $qv, 'Quantité vendue totale.');
        $this->assertEquals((float)$attendus['qr'], $qr, 'Quantité retournée totale.');
        $this->assertEquals((float)$attendus['mc'], $mc, 'Montant collecté total.');
    }

    public function testLesRetoursRestentListes(): void
    {
        $articles = (new Report())->getArticlesReport(
            $this->ids['shop'],
            $this->periodeDebut,
            $this->periodeFin
        );

        $avecRetour = 0;
        foreach ($articles as $article) {
            if ((float)$article['quantite_retournee'] > 0) {
                $avecRetour++;
            }
        }

        $this->assertGreaterThan(
            0,
            $avecRetour,
            'Les articles avec retour doivent rester listés (une vente annulee doit rester visible).'
        );
    }

    /**
     * GARDE-FOU de performance : la lecture SQL ne doit pas dégénérer.
     *
     * Le seuil est volontairement large (10 s) : ce test attrape une
     * régression structurelle (retour au GROUP BY sur tout le catalogue,
     * jointure non indexée), pas une variation de charge de la machine.
     */
    public function testLaLectureSqlResteSousLeSeuil(): void
    {
        $debut = microtime(true);
        $articles = (new Report())->getArticlesReport(
            $this->ids['shop'],
            $this->periodeDebut,
            $this->periodeFin
        );
        $duree = (microtime(true) - $debut) * 1000;

        $this->assertNotEmpty($articles);
        $this->assertLessThan(
            10000,
            $duree,
            sprintf(
                'La lecture de l\'A-rapport a pris %.0f ms : régression de performance ?',
                $duree
            )
        );
    }
}
