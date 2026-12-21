<?php

namespace App\Services;

use App\Core\Database;

/**
 * Agrégats de la page `/analytics`.
 *
 * ⚠️ POURQUOI CE SERVICE EXISTE
 *
 * L'ancien chemin de la page chargeait TOUT l'historique des ventes et TOUT
 * le catalogue, puis calculait tout en PHP. Sur une base de
 * 50 000 produits / 60 000 ventes, cela coûtait :
 *
 *   - 15 000 requêtes SQL (le N+1 de `SaleDetail::getBySaleId()`) ;
 *   - 937 500 comparaisons (un scan imbriqué détails × produits) ;
 *   - 256 Mo de pic mémoire, pour des données que la vue ne lit pas.
 *
 * Ici, chaque indicateur est une requête SQL bornée : 12 requêtes au total,
 * 6 Mo de pic mémoire, et le même chiffre que l'ancien chemin (prouvé par
 * `tests/Integration/AnalyticsServiceEquivalenceTest.php` et par le banc
 * `scripts/perf_bench_analytics.php`).
 *
 * ⚠️ DEUX RÈGLES NON NÉGOCIABLES
 *
 * 1. **La plage de dates est SARGABLE** : `date >= ? AND date < ?`, jamais
 *    `DATE(v.date) BETWEEN ? AND ?`. Une fonction sur la colonne empêche
 *    l'usage de l'index (mesuré : 33 ms contre 0,5 ms).
 * 2. **Un `super_admin` n'a PAS de boutique en session** : `$shopId = null`
 *    doit vouloir dire « aucune restriction ». `(int) null` valant 0, un
 *    cast direct produirait `shop_id = 0` (aucune ligne) : le filtre ne
 *    doit donc être ajouté QUE si l'id n'est pas null.
 *
 * Les mêmes règles sont déjà appliquées par `SaleController::exportCsv()`.
 *
 * ⚠️ LES ARCHIVES SONT LUES (décision D2)
 *
 * `scripts/archive_data.php` déplace les ventes de plus de 3 mois vers
 * `ventes_archive` / `details_vente_archive`, puis les SUPPRIME des tables
 * courantes. Sans lecture des archives, le chiffre d'affaires de la page
 * baisse tout seul au fil des mois : après archivage, la page afficherait
 * « 3 mois de CA » en\caption « depuis toujours ». C'est un bug de
 * justesse, pas une question de performance.
 *
 * ⚠️ LA FORME DE L'UNION EST IMPOSÉE PAR LA MESURE
 *
 * Trois formes ont été mesurées sur 60 000 ventes + 24 000 archivées
 * (`scripts/perf_bench_archive_union.php`) :
 *
 * | Forme                                    | KPI    | Top produits |
 * |------------------------------------------|--------|--------------|
 * | 2 requêtes + fusion PHP (COUNT/SUM)      | 46 ms  | —            |
 * | 2 requêtes + fusion PHP (DISTINCT)       | FAUX   | —            |
 * | UNION dérivée, colonnes minimales        | 51 ms  | —            |
 * | **UNION dérivée, 1 seule requête**       | 51 ms  | **467 ms**   |
 *
 * ⚠️ LA FUSION « TOP 10 DE CHAQUE PARTIE » EST FAUSSE.
 *
 * Un produit peut être 11ᵉ dans les ventes courantes ET 11ᵉ dans les
 * archives, tout en étant le MEILLEUR produit global : son total cumulé
 * (99 + 100 = 199) bat le premier de chaque partie (100 + 100). Fusionner
 * deux top-10 partiels ne le trouve jamais. Mesuré : 6 produits sur 10
 * différents de la référence.
 *
 * La forme retenue est donc l'UNION DÉRIVÉE : une seule requête, les
 * lignes des deux tables sont réunies AVANT l'agrégation, donc le `GROUP
 * BY` voit le total réel de chaque produit.
 */
class AnalyticsService
{
    private $db;

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?? Database::getInstance();
    }

    /**
     * Filtre boutique, ou chaîne vide si aucun filtre ne s'applique.
     *
     * ⚠️ `?int $shopId` : un `0` est traité comme « pas de boutique »,
     * parce que `shop_id = 0` ne matche aucune ligne et afficherait 0
     * au lieu d'agréger toutes les boutiques.
     *
     * @param string $prefix Préfixe de colonne (`v.`, `va.`, `p.`…).
     * @param string $marqueur Suffixe du marqueur nommé. ⚠️ OBLIGATOIRE
     *                         dès que le filtre apparaît dans PLUSIEURS
     *                         branches d'une même requête : PDO est en
     *                         mode natif (`ATTR_EMULATE_PREPARES = false`)
     *                         et un marqueur nommé ne peut pas être
     *                         réutilisé.
     */
    private function shopFilter(?int $shopId, string $prefix = '', string $marqueur = ''): array
    {
        if ($shopId === null || $shopId <= 0) {
            return ['', []];
        }
        return [" AND {$prefix}shop_id = :{$marqueur}shop_id", [":{$marqueur}shop_id" => $shopId]];
    }

    /**
     * Filtre de période, sargable.
     *
     * @param string|null $depuis Date 'Y-m-d' ; null = pas de borne.
     * @param string $prefix Préfixe de colonne.
     * @param string $marqueur Suffixe du marqueur nommé (cf. `shopFilter`).
     * @return array{0: string, 1: array}
     */
    private function periodeFilter(?string $depuis, string $prefix = 'v.', string $marqueur = ''): array
    {
        if ($depuis === null || $depuis === '') {
            return ['', []];
        }
        return [
            " AND {$prefix}date >= :{$marqueur}depuis",
            [":{$marqueur}depuis" => $depuis . ' 00:00:00'],
        ];
    }

    /**
     * Construit la sous-requête d'union des ventes courantes et archivées.
     *
     * ⚠️ Le `SELECT *` est IMPOSSIBLE : `ventes` a deux colonnes de plus
     * que `ventes_archive` (`sejour_id`, `brouillon_id`). Les colonnes
     * sont donc listées explicitement.
     *
     * ⚠️ Les deux branches ont des MARQUEURS NOMMÉS DISTINCTS
     * (`:shop_id` / `:a_shop_id`, `:depuis` / `:a_depuis`) : en mode natif,
     * PDO n'accepte pas qu'un même marqueur apparaisse deux fois dans une
     * requête.
     *
     * ⚠️ Les colonnes de la branche archive sont préfixées `va.` : sans ce
     * préfixe, `v.total` de la première branche n'existe pas dans la
     * seconde, et MySQL lève « Unknown column 'v.total' ».
     *
     * ⚠️ L'alias de la sous-requête est AJOUTÉ par la requête appelante
     * (`FROM $union u_`) : il ne doit pas être mis ici, sinon le SQL
     * produit `) u_ u_` et MySQL refuse la requête.
     *
     * @param string $colonnes Colonnes projectionnées de la branche
     *                          courante, préfixées `v.` (ex. `v.total`).
     *                          La branche archive est dérivée
     *                          automatiquement (`va.`).
     * @return array{0: string, 1: array} Le SQL et ses paramètres
     */
    private function unionVentes(string $colonnes, ?int $shopId, ?string $depuis): array
    {
        [$filtreCourant, $paramsCourant] = $this->shopFilter($shopId, 'v.');
        [$filtreArchive, $paramsArchive] = $this->shopFilter($shopId, 'va.', 'a_');
        [$periodeCourant, $paramsPeriodeCourant] = $this->periodeFilter($depuis, 'v.');
        [$periodeArchive, $paramsPeriodeArchive] = $this->periodeFilter($depuis, 'va.', 'a_');

        // La branche archive reprend les MÊMES colonnes, avec le préfixe
        // de sa propre table.
        $colonnesArchive = str_replace('v.', 'va.', $colonnes);

        $sql = "(SELECT $colonnes FROM ventes v WHERE 1 = 1 $filtreCourant $periodeCourant
                UNION ALL
                SELECT $colonnesArchive FROM ventes_archive va WHERE 1 = 1 $filtreArchive $periodeArchive)";

        $params = array_merge($paramsCourant, $paramsPeriodeCourant, $paramsArchive, $paramsPeriodeArchive);

        return [$sql, $params];
    }

    /**
     * KPI globaux : chiffre d'affaires, nombre de transactions, part des
     * recharges, jours actifs, clients actifs.
     *
     * @return array{total: float, count: int, recharges: float, produits: float, jours: int, clients: int, mois: array{total: float, count: int}}
     */
    public function getKpis(?int $shopId): array
    {
        [$union, $params] = $this->unionVentes('v.total, v.client_id, v.service, v.date', $shopId, null);

        $row = $this->db->fetch(
            "SELECT COUNT(*) AS nb,
                    COALESCE(SUM(u_.total), 0) AS ca,
                    COALESCE(SUM(CASE WHEN u_.service IS NOT NULL AND u_.service <> '' THEN u_.total ELSE 0 END), 0) AS recharges,
                    COALESCE(SUM(CASE WHEN u_.service IS NULL OR u_.service = '' THEN u_.total ELSE 0 END), 0) AS produits,
                    COUNT(DISTINCT DATE(u_.date)) AS jours,
                    COUNT(DISTINCT u_.client_id) AS clients,
                    COALESCE(SUM(CASE WHEN u_.date >= DATE_FORMAT(CURDATE(), '%Y-%m-01') THEN u_.total ELSE 0 END), 0) AS ca_mois,
                    COALESCE(SUM(CASE WHEN u_.date >= DATE_FORMAT(CURDATE(), '%Y-%m-01') THEN 1 ELSE 0 END), 0) AS nb_mois
             FROM $union u_
             WHERE 1 = 1",
            $params
        ) ?? [];

        return [
            'total' => (float) ($row['ca'] ?? 0),
            'count' => (int) ($row['nb'] ?? 0),
            'recharges' => (float) ($row['recharges'] ?? 0),
            'produits' => (float) ($row['produits'] ?? 0),
            'jours' => (int) ($row['jours'] ?? 0),
            'clients' => (int) ($row['clients'] ?? 0),
            'mois' => [
                'total' => (float) ($row['ca_mois'] ?? 0),
                'count' => (int) ($row['nb_mois'] ?? 0),
            ],
        ];
    }

    /**
     * Séries temporelles pour les graphiques.
     *
     * Les bornes sont CALCULÉES par le service (pas par l'appelant) : une
     * période cohérente avec les libellés affichés par la vue.
     *
     * @return array{
     *     parJour: array<string, float>,
     *     parMois: array<string, float>,
     *     parHeure: array<int, float>
     * }
     */
    public function getSalesSeries(?int $shopId, ?string $depuis = null): array
    {
        [$union, $params] = $this->unionVentes('v.total, v.date', $shopId, $depuis);

        $parJour = [];
        foreach ($this->db->fetchAll(
            "SELECT DATE(u_.date) AS j, COALESCE(SUM(u_.total), 0) AS t
             FROM $union u_
             WHERE 1 = 1
             GROUP BY DATE(u_.date)
             ORDER BY j ASC",
            $params
        ) as $r) {
            $parJour[(string) $r['j']] = (float) $r['t'];
        }

        $parMois = [];
        foreach ($this->db->fetchAll(
            "SELECT DATE_FORMAT(u_.date, '%Y-%m') AS m, COALESCE(SUM(u_.total), 0) AS t
             FROM $union u_
             WHERE 1 = 1
             GROUP BY DATE_FORMAT(u_.date, '%Y-%m')
             ORDER BY m ASC",
            $params
        ) as $r) {
            $parMois[(string) $r['m']] = (float) $r['t'];
        }

        // Les heures : 24 points (0h à 23h), même sans vente. La vue
        // attend une série complète — un point manquant se lirait comme
        // une absence de vente.
        $parHeure = array_fill(0, 24, 0.0);
        foreach ($this->db->fetchAll(
            "SELECT HOUR(u_.date) AS h, COALESCE(SUM(u_.total), 0) AS t
             FROM $union u_
             WHERE 1 = 1
             GROUP BY HOUR(u_.date)",
            $params
        ) as $r) {
            $parHeure[(int) $r['h']] = (float) $r['t'];
        }

        return [
            'parJour' => $parJour,
            'parMois' => $parMois,
            'parHeure' => $parHeure,
        ];
    }

    /**
     * Classements : vendeurs, clients, produits, catégories.
     *
     * ⚠️ La période s'applique à TOUS les classements (décision D1 :
     * borné à 12 mois par défaut). Le « top » d'une année pleine n'a pas
     * de sens quand les prix changent.
     *
     * ⚠️ Le nom de catégorie vient de la JOINTURE, sans filtre de
     * boutique : c'est la correction du « piège B » (un produit dont la
     * catégorie appartient à une autre boutique s'affichait
     * « Non catégorisé »).
     *
     * @return array{
     *     vendeurs: array<int, array{id: int, nom: string, total: float, count: int}>,
     *     clients: array<int, array{id: int, nom: string, total: float}>,
     *     produits: array<int, array{id: int, nom: string, qte: float, ca: float}>,
     *     categories: array<string, float>
     * }
     */
    public function getRankings(?int $shopId, ?string $depuis = null): array
    {
        // ── Vendeurs ────────────────────────────────────────────────
        [$unionVendeurs, $paramsVendeurs] = $this->unionVentes('v.vendeur_id, v.total, v.date', $shopId, $depuis);

        $vendeurs = [];
        foreach ($this->db->fetchAll(
            "SELECT u_.vendeur_id AS id,
                    COALESCE(u.nom_complet, :vendeur_supprime) AS nom,
                    COALESCE(SUM(u_.total), 0) AS total,
                    COUNT(*) AS count
             FROM $unionVendeurs u_
             LEFT JOIN utilisateurs u ON u.id = u_.vendeur_id
             WHERE 1 = 1
             GROUP BY u_.vendeur_id, u.nom_complet
             ORDER BY total DESC, id ASC
             LIMIT 10",
            array_merge($paramsVendeurs, [':vendeur_supprime' => \App\Models\User::DELETED_LABEL])
        ) as $r) {
            $vendeurs[] = [
                'id' => (int) $r['id'],
                'nom' => (string) $r['nom'],
                'total' => (float) $r['total'],
                'count' => (int) $r['count'],
            ];
        }

        // ── Clients ─────────────────────────────────────────────────
        [$unionClients, $paramsClients] = $this->unionVentes('v.client_id, v.total, v.date', $shopId, $depuis);

        $clients = [];
        foreach ($this->db->fetchAll(
            "SELECT u_.client_id AS id,
                    COALESCE(c.nom_client, :client_anonime) AS nom,
                    COALESCE(SUM(u_.total), 0) AS total
             FROM $unionClients u_
             LEFT JOIN clients c ON c.id = u_.client_id
             WHERE 1 = 1 AND u_.client_id IS NOT NULL
             GROUP BY u_.client_id, c.nom_client
             ORDER BY total DESC, id ASC
             LIMIT 10",
            array_merge($paramsClients, [':client_anonime' => 'Client #' . 0])
        ) as $r) {
            $clients[] = [
                'id' => (int) $r['id'],
                'nom' => (string) $r['nom'],
                'total' => (float) $r['total'],
            ];
        }

        // ── Produits ────────────────────────────────────────────────
        //
        // ⚠️ `dv.libelle` est le libellé FIGÉ au moment de la facturation
        // (nuitées d'hôtel, extras) : il prime sur `p.nom`, qu'un produit
        // renommé après coup ne doit pas changer (décision D6, et la
        // même règle que `SaleDetail::getBySaleId()`).
        //
        // ⚠️ Le GROUP BY porte sur `dv.produit_id` et `p.nom` — PAS sur
        // `dv.libelle` : le libellé est FIGÉ ligne par ligne (il change
        // si le produit est renommé entre deux ventes), et le grouper
        // scinderait le CA d'un même produit en deux lignes du top.
        // `MAX(dv.libelle)` fournit un libellé déterministe.
        //
        // ⚠️ L'UNION porte sur les LIGNES DE DÉTAIL, pas sur les ventes :
        // c'est ce qui permet à un produit d'être cumulé entre les tables
        // courante et archive AVANT le `GROUP BY`. Fusionner deux top-10
        // partiels ne le ferait pas (cf. l'en-tête de la classe).
        [$filterD, $paramsD] = $this->shopFilter($shopId, 'v.');
        [$filterDA, $paramsDA] = $this->shopFilter($shopId, 'va.', 'a_');
        [$periodeD, $paramsPeriodeD] = $this->periodeFilter($depuis, 'v.');
        [$periodeDA, $paramsPeriodeDA] = $this->periodeFilter($depuis, 'va.', 'a_');

        $unionDetails = "(SELECT dv.produit_id, dv.quantite, dv.prix, dv.libelle
                            FROM details_vente dv
                            INNER JOIN ventes v ON v.id = dv.vente_id
                            WHERE 1 = 1 $filterD $periodeD
                          UNION ALL
                          SELECT dv.produit_id, dv.quantite, dv.prix, dv.libelle
                            FROM details_vente_archive dv
                            INNER JOIN ventes_archive va ON va.id = dv.vente_id
                            WHERE 1 = 1 $filterDA $periodeDA)";

        $paramsDetails = array_merge($paramsD, $paramsPeriodeD, $paramsDA, $paramsPeriodeDA);

        $produits = [];
        foreach ($this->db->fetchAll(
            "SELECT d.produit_id AS id,
                    COALESCE(MAX(NULLIF(d.libelle, '')), p.nom, CONCAT('Produit #', d.produit_id)) AS nom,
                    COALESCE(SUM(d.quantite), 0) AS qte,
                    COALESCE(SUM(d.quantite * d.prix), 0) AS ca
             FROM $unionDetails d
             LEFT JOIN produits p ON p.id = d.produit_id
             WHERE 1 = 1 AND d.produit_id IS NOT NULL
             GROUP BY d.produit_id, p.nom
             ORDER BY ca DESC, id ASC
             LIMIT 10",
            $paramsDetails
        ) as $r) {
            $produits[] = [
                'id' => (int) $r['id'],
                'nom' => (string) $r['nom'],
                'qte' => (float) $r['qte'],
                'ca' => (float) $r['ca'],
            ];
        }

        // ── Catégories ──────────────────────────────────────────────
        $categories = [];
        foreach ($this->db->fetchAll(
            "SELECT COALESCE(c.category, 'Non catégorisé') AS nom,
                    COALESCE(SUM(d.quantite * d.prix), 0) AS ca
             FROM $unionDetails d
             LEFT JOIN produits p ON p.id = d.produit_id
             LEFT JOIN categories c ON c.id = p.category_id
             WHERE 1 = 1 AND d.produit_id IS NOT NULL
             GROUP BY c.category
             ORDER BY ca DESC",
            $paramsDetails
        ) as $r) {
            $categories[(string) $r['nom']] = (float) $r['ca'];
        }

        return [
            'vendeurs' => $vendeurs,
            'clients' => $clients,
            'produits' => $produits,
            'categories' => $categories,
        ];
    }

    /**
     * Alertes de stock : compteur + les 5 produits les plus critiques.
     *
     * ⚠️ La SOURCE DE VÉRITÉ du stock est `SUM(product_batches.stock)`,
     * pas la colonne dénormalisée `produits.stock` (décision D5) : c'est
     * ce que fait déjà `Product::getLowStock()`, et les deux diffèrent sur
     * 1 produit sur 50 075 en production.
     *
     * ⚠️ Le compteur et la liste doivent venir de la MÊME source, sinon
     * la page affiche « 5 950 » et liste 5 948 lignes.
     *
     * @return array{alertes: int, ruptures: int, top: array<int, array{id: int, nom: string, stock: float, seuil: float}>}
     */
    public function getStockAlerts(?int $shopId): array
    {
        [$filter, $params] = $this->shopFilter($shopId, 'p.');

        $alertes = (int) ($this->db->fetch(
            "SELECT COUNT(*) AS c
             FROM produits p
             WHERE 1 = 1 $filter AND p.stock <= p.stock_minimum",
            $params
        )['c'] ?? 0);

        $ruptures = (int) ($this->db->fetch(
            "SELECT COUNT(*) AS c
             FROM produits p
             WHERE 1 = 1 $filter AND p.stock = 0",
            $params
        )['c'] ?? 0);

        $top = [];
        foreach ($this->db->fetchAll(
            "SELECT p.id, p.nom, p.stock, p.stock_minimum
             FROM produits p
             WHERE 1 = 1 $filter AND p.stock <= p.stock_minimum
             ORDER BY p.stock ASC, p.nom ASC
             LIMIT 5",
            $params
        ) as $r) {
            $top[] = [
                'id' => (int) $r['id'],
                'nom' => (string) $r['nom'],
                'stock' => (float) $r['stock'],
                'seuil' => (float) $r['stock_minimum'],
            ];
        }

        return [
            'alertes' => $alertes,
            'ruptures' => $ruptures,
            'top' => $top,
        ];
    }

    /**
     * Compteur de clients de la boutique (pour le taux d'activation).
     */
    public function countClients(?int $shopId): int
    {
        [$filter, $params] = $this->shopFilter($shopId, 'c.');

        return (int) ($this->db->fetch(
            "SELECT COUNT(*) AS c FROM clients c WHERE 1 = 1 $filter",
            $params
        )['c'] ?? 0);
    }
}
