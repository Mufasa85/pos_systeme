<?php

namespace Tests\Integration;

use App\Core\Database;
use PHPUnit\Framework\TestCase;

/**
 * Non-régression du graphique du tableau de bord.
 *
 * ⚠️ Le graphique affichait 7 jours. Il était alimenté par
 * `getAllSales()` — TOUT l'historique des ventes chargé en mémoire, puis
 * filtré sur 7 jours en PHP. Sur 15 000 ventes : 200 ms et 11,7 Mo de JSON
 * pour 7 points.
 *
 * Le graphique est maintenant alimenté par une requête agrégée sur 7 jours.
 * Ce test compare les DEUX chemins sur les mêmes données, comme
 * `ProductDashboardCountTest` le fait pour le compteur de produits.
 */
class DashboardChartWindowTest extends TestCase
{
    private static $pdo;
    private $shopId;
    private $otherShopId;
    private $vendeurId;

    public static function setUpBeforeClass(): void
    {
        self::$pdo = Database::getInstance()->getConnection();
    }

    protected function setUp(): void
    {
        self::$pdo->prepare(
            'INSERT INTO shops (nom, code, actif) VALUES (?, ?, 1)'
        )->execute(['Boutique Chart', 'CHT' . strtoupper(bin2hex(random_bytes(3)))]);
        $this->shopId = (int) self::$pdo->lastInsertId();

        self::$pdo->prepare(
            'INSERT INTO shops (nom, code, actif) VALUES (?, ?, 1)'
        )->execute(['Boutique Chart Autre', 'CHA' . strtoupper(bin2hex(random_bytes(3)))]);
        $this->otherShopId = (int) self::$pdo->lastInsertId();

        self::$pdo->prepare(
            'INSERT INTO utilisateurs (nom_utilisateur, mot_de_passe, nom_complet, role, shop_id, actif, acces_caisse)
             VALUES (?, "x", ?, "vendeur", ?, 1, 1)'
        )->execute([
            'CHTV_' . strtoupper(bin2hex(random_bytes(4))),
            'Vendeur Chart',
            $this->shopId,
        ]);
        $this->vendeurId = (int) self::$pdo->lastInsertId();
    }

    protected function tearDown(): void
    {
        self::$pdo->exec("DELETE FROM ventes WHERE numero_facture LIKE 'CHT-%'");
        self::$pdo->exec('DELETE FROM utilisateurs WHERE id = ' . (int) $this->vendeurId);
        self::$pdo->exec('DELETE FROM shops WHERE id IN (' . (int) $this->shopId . ', ' . (int) $this->otherShopId . ')');
    }

    private function creerVente(string $numero, ?int $shopId, string $date, float $total): void
    {
        self::$pdo->prepare(
            'INSERT INTO ventes (numero_facture, invoice_type, est_hotel, sous_total_ht, tva, total, payments,
                    vendeur_id, shop_id, date, type_vente, store_isf)
             VALUES (?, "FV", 0, ?, 0, ?, NULL, ?, ?, ?, "product", "CHT-ISF")'
        )->execute([$numero, $total, $total, $this->vendeurId, $shopId, $date]);
    }

    /**
     * L'ancien chemin : charger tout l'historique puis ne garder que
     * 7 jours.
     */
    private function ancienChemin(?int $shopId): array
    {
        $where = '';
        $params = [];
        if ($shopId) {
            $where = 'WHERE v.shop_id = ?';
            $params[] = $shopId;
        }
        $req = self::$pdo->prepare("SELECT v.* FROM ventes v $where ORDER BY v.date DESC");
        $req->execute($params);
        $ventes = $req->fetchAll(\PDO::FETCH_ASSOC);

        $chart_data = [];
        for ($i = 6; $i >= 0; $i--) {
            $day = date('Y-m-d', strtotime("-$i days"));
            $chart_data[$day] = ['total' => 0, 'count' => 0];
        }
        foreach ($ventes as $v) {
            $jour = date('Y-m-d', strtotime($v['date']));
            if (isset($chart_data[$jour])) {
                $chart_data[$jour]['total'] += $v['total'];
                $chart_data[$jour]['count']++;
            }
        }

        return $chart_data;
    }

    /**
     * Le nouveau chemin : la requête agrégée du contrôleur.
     */
    private function nouveauChemin(?int $shopId): array
    {
        $chart_data = [];
        for ($i = 6; $i >= 0; $i--) {
            $day = date('Y-m-d', strtotime("-$i days"));
            $chart_data[$day] = ['total' => 0, 'count' => 0];
        }

        $rows = self::$pdo->prepare(
            'SELECT DATE(v.date) AS jour, COALESCE(SUM(v.total), 0) AS total, COUNT(*) AS nb
             FROM ventes v
             WHERE v.date >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)
               AND v.date < DATE_ADD(CURDATE(), INTERVAL 1 DAY)'
            . ($shopId !== null ? ' AND v.shop_id = ?' : '') . '
             GROUP BY DATE(v.date)'
        );
        $rows->execute($shopId !== null ? [$shopId] : []);

        foreach ($rows->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $jour = (string) $row['jour'];
            if (isset($chart_data[$jour])) {
                $chart_data[$jour]['total'] = (float) $row['total'];
                $chart_data[$jour]['count'] = (int) $row['nb'];
            }
        }

        return $chart_data;
    }

    public function testLeGraphique7JoursEstIdentiqueALAncienChemin(): void
    {
        // Deux ventes aujourd'hui, une il y a 3 jours, une il y a 6 jours
        // (le bord de la fenêtre), une il y a 10 jours (HORS fenêtre).
        $aujourdhui = date('Y-m-d H:i:s');
        $this->creerVente('CHT-A', $this->shopId, $aujourdhui, 1000.00);
        $this->creerVente('CHT-B', $this->shopId, $aujourdhui, 500.00);
        $this->creerVente('CHT-C', $this->shopId, date('Y-m-d H:i:s', strtotime('-3 days')), 250.00);
        $this->creerVente('CHT-D', $this->shopId, date('Y-m-d H:i:s', strtotime('-6 days')), 125.00);
        $this->creerVente('CHT-E', $this->shopId, date('Y-m-d H:i:s', strtotime('-10 days')), 9999.00);

        // Une vente d'une AUTRE boutique : elle ne doit pas entrer dans le
        // graphique d'une boutique, mais elle doit y entrer pour un
        // super_admin (shopId null).
        $this->creerVente('CHT-F', $this->otherShopId, $aujourdhui, 777.00);

        $ancien = $this->ancienChemin($this->shopId);
        $nouveau = $this->nouveauChemin($this->shopId);

        $this->assertSame(
            $ancien,
            $nouveau,
            'Le graphique de 7 jours doit être strictement identique à l\'ancien chemin'
        );

        // La vente hors fenêtre ne doit apparaître nulle part : la clé du
        // jour à -10 jours n'existe même pas dans la carte.
        $this->assertArrayNotHasKey(
            date('Y-m-d', strtotime('-10 days')),
            $nouveau,
            'Une vente de 10 jours ne doit pas entrer dans la fenêtre de 7 jours'
        );

        // Le jour courant doit cumuler les deux ventes.
        $this->assertEqualsWithDelta(
            1500.00,
            $nouveau[date('Y-m-d')]['total'],
            0.01,
            'Les ventes du jour doivent être cumulées'
        );
        $this->assertSame(2, $nouveau[date('Y-m-d')]['count'], 'Les ventes du jour doivent être comptées');
    }

    /**
     * Le super_admin agrège TOUTES les boutiques.
     *
     * ⚠️ La base de test contient les ventes de PRODUCTION (76 ventes, dont
     * 35 dans la fenêtre de 7 jours). Un montant total n'est donc pas
     * prévisible : on ne compare que les ECARTS.
     *
     * La preuve retenue : l'ancien chemin et le nouveau donnent exactement
     * la même carte, ET le super_admin voit au moins la somme de ses deux
     * boutiques (les ventes du test y figurent).
     */
    public function testLeSuperAdminAgregeToutesLesBoutiques(): void
    {
        $aujourdhui = date('Y-m-d H:i:s');
        $this->creerVente('CHT-G', $this->shopId, $aujourdhui, 100.00);
        $this->creerVente('CHT-H', $this->otherShopId, $aujourdhui, 250.00);

        $ancien = $this->ancienChemin(null);
        $nouveau = $this->nouveauChemin(null);

        $this->assertSame(
            $ancien,
            $nouveau,
            'Pour un super_admin (shopId null), les deux chemins doivent coïncider'
        );

        // Les deux boutiques du test doivent être visibles dans le total
        // du super_admin : on vérifie que le montant du jour agrégé est
        // SUPERIEUR au montant de la seule premiere boutique.
        $shopSeul = 0.0;
        foreach ($this->nouveauChemin($this->shopId) as $d) {
            $shopSeul += $d['total'];
        }
        $autreSeul = 0.0;
        foreach ($this->nouveauChemin($this->otherShopId) as $d) {
            $autreSeul += $d['total'];
        }
        $totalSuper = 0.0;
        foreach ($nouveau as $d) {
            $totalSuper += $d['total'];
        }

        $this->assertGreaterThanOrEqual(
            $shopSeul + $autreSeul,
            $totalSuper,
            'Le super_admin doit voir au moins les ventes des deux boutiques'
        );
        $this->assertGreaterThan(
            $shopSeul,
            $totalSuper - $autreSeul,
            'Le super_admin doit inclure la deuxieme boutique'
        );
    }
}
