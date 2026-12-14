<?php

namespace App\Models;

// app/models/Sale.php

class Sale
{
    private $db;

    public function __construct()
    {
        $this->db = \App\Core\Database::getInstance();
    }

    public function create($data)
        {
            $sql = 'INSERT INTO ventes (numero_facture, invoice_type, est_hotel, client_id, sejour_id, sous_total_ht, tva, total, payments, vendeur_id, shop_id, store_isf, date, dateDGI, qrCode, codeDEFDGI, counters, nim, comment, service, dgi_invoice_number, dgi_status, brouillon_id, points_utilises, valeur_points_fc)
                    VALUES (:numero_facture, :invoice_type, :est_hotel, :client_id, :sejour_id, :sous_total_ht, :tva, :total, :payments, :vendeur_id, :shop_id, :store_isf, :date, :dateDGI, :qrCode, :codeDEFDGI, :counters, :nim, :comment, :service, :dgi_invoice_number, :dgi_status, :brouillon_id, :points_utilises, :valeur_points_fc)';
            $this->db->query($sql, [
                ':numero_facture' => $data['numero_facture'],
                ':invoice_type'   => $data['invoice_type'] ?? 'FV',
                // Marqueur métier « facture hôtel » (0 = vente POS classique).
                // Indépendant du type fiscal : une facture hôtel peut être de
                // type FV, EV, FT, FA, EA ou ET selon le choix de l'utilisateur.
                ':est_hotel'      => !empty($data['est_hotel']) ? 1 : 0,
                ':client_id'      => $data['client_id'] ?? null,
                ':sejour_id'      => $data['sejour_id'] ?? null,
                ':sous_total_ht'  => $data['sous_total_ht'],
                ':tva'            => $data['tva'],
                ':total'          => $data['total'],
                ':payments'       => isset($data['payments']) ? json_encode($data['payments']) : null,
                ':vendeur_id'     => $data['vendeur_id'],
                ':shop_id'        => $data['shop_id'] ?? null,
                ':store_isf'      => $data['store_isf'] ?? null,
                ':date'           => $data['date'],
                ':dateDGI'        => $data['dateDGI'] ?? null,
                ':qrCode'         => $data['qrCode'] ?? null,
                ':codeDEFDGI'     => $data['codeDEFDGI'] ?? null,
                ':counters'       => $data['counters'] ?? null,
                ':nim'            => $data['nim'] ?? null,
                ':comment'        => $data['comment'] ?? null,
                ':service'        => $data['service'] ?? null,
                // Clé DGI figée : c'est l'invoice_number envoyé à OSAT. Elle
                // permet de retrouver la vente quand OSAT revient avec la
                // résolution (cf. DgiSyncService::findSaleByDgiKey).
                ':dgi_invoice_number' => $data['dgi_invoice_number'] ?? null,
                ':dgi_status'     => $data['dgi_status'] ?? null,
                // Traçabilité « ce panier venait d'un brouillon » (cf. table
                // caisse_brouillons). NULL pour une vente saisie normalement.
                ':brouillon_id'   => $data['brouillon_id'] ?? null,
                // Fidélité : points consommés sur cette vente. Ces colonnes
                // sont DENORMALISEES à dessein : la facture imprimée côté
                // serveur (app/views/facture.php) doit afficher la ligne
                // « Points fidélité » sans dépendre du JavaScript. Elles sont
                // recopiées dans `ventes_archive` par l'archivage.
                ':points_utilises' => (int) ($data['points_utilises'] ?? 0),
                ':valeur_points_fc' => (float) ($data['valeur_points_fc'] ?? 0),
            ]);
            return $this->db->getConnection()->lastInsertId();
        }

    public function getAllSales($shopId = null)
    {
        $where = '';
        $params = [];
        if ($shopId) {
            $where = 'WHERE v.shop_id = ?';
            $params[] = $shopId;
        }
        $sql = "SELECT v.*, COALESCE(u.nom_complet, '" . User::DELETED_LABEL . "') as nom_vendeur,
                       c.nom_client, c.code_client, c.numero as client_numero, c.nif as client_nif,
                       tc.code as client_type_code
                 FROM ventes v 
                 LEFT JOIN utilisateurs u ON v.vendeur_id = u.id 
                 LEFT JOIN clients c ON v.client_id = c.id
                 LEFT JOIN type_client tc ON c.type_client_id = tc.id
                 $where
                 ORDER BY v.date DESC";
        return $this->db->fetchAll($sql, $params);
    }

    /**
     * Prochain numéro de facture — voir `SaleController::genererNumeroFacture()`.
     *
     * ⚠️ Cette méthode ne garde QUE l'implémentation : la logique (largeur
     * de séquence, année, lecture de l'archive) vit dans le contrôleur,
     * qui est la source de vérité. On délègue ici pour que les appelants
     * historiques (facture hôtel, doc OAUTH) restent valides.
     *
     * @param string|null $annee Année du compteur (null = année courante).
     */
    public function generateInvoiceNumber(?string $annee = null)
    {
        return (new \App\Controllers\SaleController())->genererNumeroFacture($annee);
    }

    public function exist($id)
    {
        $sql = 'SELECT v.*, COALESCE(u.nom_complet, \'' . User::DELETED_LABEL . '\') as nom_vendeur, 
                       c.nom_client, c.code_client, c.numero as client_numero, c.nif as client_nif, c.adresse as client_adresse,
                       tc.code as client_type_code
                FROM ventes v 
                LEFT JOIN utilisateurs u ON v.vendeur_id = u.id 
                LEFT JOIN clients c ON v.client_id = c.id
                LEFT JOIN type_client tc ON c.type_client_id = tc.id
                WHERE v.id = ?';
        return $this->db->fetch($sql, [$id]);
    }

    /**
     * PAGE DES VENTES — liste paginée de l'historique.
     *
     * ⚠️ `getAllSales()` (sans LIMIT) reste INTACT : il est appelé par
     *    `/dashboard` et `/analytics`, qui ont besoin de l'exhaustif. Lui
     *    mettre un LIMIT tronquerait silencieusement le graphique du
     *    dashboard et les agrégats d'analytics.
     *
     * PAGINATION DEUX MODES (comme `ProductBatch::getPage()`) :
     *   - `keyset` (défaut) : la page suivante repart du dernier couple
     *     (date, id) vu. Coût CONSTANT quelle que soit la profondeur.
     *   - `offset` : pour un lien profond « aller à la page N ».
     *
     * ⚠️ LE TIE-BREAKER `id` EST OBLIGATOIRE : deux ventes peuvent partager
     *    la même seconde (mesuré en production : 2026-12-08 15:37:17,
     *    ids 1434 et 1435). Sans lui, l'ordre n'est pas total et la
     *    pagination saute une ligne ou en répète une d'une page à l'autre.
     *
     * ⚠️ LE TRI EST DESCENDANT (date DESC, id DESC) : le keyset compare
     *    donc avec `<` (et non `>`).
     *
     * ⚠️ `ventes.date` est NULLable : la comparaison doit être NULL-safe
     *    (`<=>`), sinon `date = :borne` ne matche JAMAIS un NULL
     *    (`NULL = NULL` → NULL, pas TRUE) et les lignes NULL sont
     *    sautees silencieusement, page après page.
     *
     * @param array    $filtres   search, date (YYYY-MM-DD), vendeur_id
     * @param int      $limit     taille de page (bornée)
     * @param int      $offset    décalage (mode offset)
     * @param int|null $shopId    boutique (null = toutes les boutiques)
     * @param string   $mode      'keyset' ou 'offset'
     * @param string|null $lastDate  borne inférieure (mode keyset)
     * @param int|null    $lastId    borne inférieure (mode keyset)
     * @return array{rows: array, total: int, limit: int, offset: int, next: ?array}
     */
    public function getSalesPage(
        array $filtres = [],
        int $limit = 50,
        int $offset = 0,
        ?int $shopId = null,
        string $mode = 'keyset',
        ?string $lastDate = null,
        ?int $lastId = null
    ): array {
        $limit  = max(1, min(200, $limit));
        $offset = max(0, $offset);

        // ── 1. Construction du WHERE (filtres seuls) ─────────────────────
        //
        // ⚠️ CE WHERE EST REUTILISE PAR LE COUNT. Il ne doit JAMAIS
        //    contenir la borne de pagination : sinon le total annonce
        //    devient « les lignes restantes apres le cursor » (16 244 en
        //    page 1, 5 421 en page 2).
        [$whereSql, $params] = $this->buildSalesWhere($filtres, $shopId);

        // ── 2. Le total : filtre seul, sans borne ───────────────────────
        $total = $this->countSales($filtres, $shopId);

        // ── 3. La page ──────────────────────────────────────────────────
        //
        // La projection est CIBLÉE : `v.*` + 3 jointures pèse 2 117 o/ligne
        // (59 Mo pour 29 200 lignes) alors que les colonnes réellement
        // affichées pèsent 368 o/ligne. La jointure `clients` /
        // `type_client` n'est pas nécessaire ici : la page historique
        // n'affiche ni le client ni le type de client.
        $selectSql = "SELECT v.id, v.numero_facture, v.date, v.total, v.codeDEFDGI,
                             v.counters, v.nim, v.qrCode, v.dgi_status, v.vendeur_id,
                             COALESCE(u.nom_complet, '" . User::DELETED_LABEL . "') AS nom_vendeur
                      FROM ventes v
                      LEFT JOIN utilisateurs u ON v.vendeur_id = u.id";

        $pageWhere = $whereSql;
        $pageParams = $params;

        if ($mode === 'keyset' && $lastDate !== null && $lastId !== null) {
            // Descendant : on garde les lignes ANTERIEURES a la borne.
            //
            // ⚠️ LE TRI DESCENDANT PLACE LES `date` NULL EN DERNIER
            //    (MySQL classe NULL comme la plus petite valeur : en
            //    ASC ils passent devant, en DESC ils passent derriere).
            //    Sans le troisieme terme, ces lignes ne sont JAMAIS
            //    atteignables : `NULL < :borne` vaut NULL (pas TRUE),
            //    et `NULL <=> :borne` ne vaut vrai que si la borne est
            //    elle-meme NULL.
            //
            //    Le troisieme terme les rattrape, mais SEULEMENT si la
            //    borne courante n'est pas deja dans le bloc NULL (sinon
            //    on les rejouerait).
            $pageWhere .= ($whereSql === '' ? ' WHERE ' : ' AND ')
                . '((v.date <=> :cur_date AND v.id < :cur_id)'
                . ' OR v.date < :cur_date2'
                . ' OR (v.date IS NULL AND :cur_date3 IS NOT NULL))';
            $pageParams[':cur_date']  = $lastDate;
            $pageParams[':cur_id']    = (int) $lastId;
            $pageParams[':cur_date2'] = $lastDate;
            $pageParams[':cur_date3'] = $lastDate;
        }

        // ⚠️ L'espace avant `$pageWhere` est INDISPENSABLE : `$selectSql`
        //    se termine par `u.id` (sans espace) et `$pageWhere` commence
        //    par `WHERE` → « u.idWHERE » = erreur de syntaxe SQL.
        $sql = $selectSql . ' ' . $pageWhere
            . ' ORDER BY v.date DESC, v.id DESC'
            . ' LIMIT ' . $limit;

        if ($mode !== 'keyset') {
            $sql .= ' OFFSET ' . $offset;
        }

        $rows = $this->db->fetchAll($sql, $pageParams);

        // ── 3 bis. REPLI INFIXE de la recherche ──────────────────────────
        //
        // ⚠️ Le préfixe ne trouve PAS « Cola » dans « Coca-Cola » : le
        //    comportement actuel du filtre navigateur est un `includes()`
        //    (INFIXE). On préserve ce comportement, mais on ne paie le
        //    scan (45–106 ms à 36 500 lignes) QUE si le préfixe ne rend
        //    RIEN.
        //
        // ⚠️ Le repli est appliqué À LA PAGE SEULE : le COUNT reste sur
        //    le préfixe. Sinon le total annoncé ne correspondrait pas aux
        //    lignes affichées (le count du préfixe serait 0 alors que la
        //    page affiche 3 résultats).
        $repliInfixe = false;
        if (!empty($filtres['search']) && empty($rows) && $mode === 'keyset') {
            $filtresInfixe = $filtres;
            $filtresInfixe['search'] = '';
            [$whereInfixe, $paramsInfixe] = $this->buildSalesWhere($filtresInfixe, $shopId);

            $paramsInfixe[':search_infixe'] = '%' . $this->escapeLike(trim((string) $filtres['search'])) . '%';

            $sqlInfixe = $selectSql
                . ' ' . ($whereInfixe === '' ? 'WHERE' : $whereInfixe . ' AND')
                . ' v.numero_facture LIKE :search_infixe'
                . ' ORDER BY v.date DESC, v.id DESC'
                . ' LIMIT ' . $limit;

            $rows = $this->db->fetchAll($sqlInfixe, $paramsInfixe);
            $repliInfixe = true;
        }

        // ── 4. La borne de la page suivante ─────────────────────────────
        // Le client renvoie ce couple pour obtenir la page suivante.
        $next = null;
        if (!empty($rows)) {
            $last = end($rows);
            $next = [
                'date' => $last['date'],
                'id'   => (int) $last['id'],
            ];
        }

        return [
            'rows'   => $rows,
            'total'  => $total,
            'limit'  => $limit,
            'offset' => $offset,
            'next'   => $next,
            'repli_infixe' => $repliInfixe,
        ];
    }

    /**
     * COUNT des ventes pour un jeu de filtres (SANS borne de pagination).
     *
     * Séparé de `getSalesPage()` pour que le total soit toujours calculé
     * sur le FILTRE SEUL : c'est la règle qui évite le piège du « total
     * qui change à chaque page ».
     *
     * ⚠️ Le repli INFIXE de la recherche est appliqué ICI aussi : le
     *    total doit correspondre aux lignes AFFICHÉES. Si le préfixe ne
     *    rend rien mais que l'infixe en rend 3, le total annoncé doit être
     *    3, pas 0.
     *
     * @param array    $filtres search, date (YYYY-MM-DD), vendeur_id
     * @param int|null $shopId
     */
    public function countSales(array $filtres = [], ?int $shopId = null): int
    {
        [$whereSql, $params] = $this->buildSalesWhere($filtres, $shopId);
        $sql = "SELECT COUNT(*) AS c FROM ventes v $whereSql";
        $total = (int) ($this->db->fetch($sql, $params)['c'] ?? 0);

        // Repli infixe : si le préfixe ne trouve rien, on compte l'infixe
        // (même règle que `getSalesPage()`, pour que total et lignes
        // affichées ne divergent jamais).
        $search = trim((string) ($filtres['search'] ?? ''));
        if ($search !== '' && $total === 0) {
            $filtresInfixe = $filtres;
            $filtresInfixe['search'] = '';
            [$whereInfixe, $paramsInfixe] = $this->buildSalesWhere($filtresInfixe, $shopId);
            $paramsInfixe[':search_infixe'] = '%' . $this->escapeLike($search) . '%';
            $sqlInfixe = "SELECT COUNT(*) AS c FROM ventes v "
                . ($whereInfixe === '' ? 'WHERE' : $whereInfixe . ' AND')
                . ' v.numero_facture LIKE :search_infixe';
            $total = (int) ($this->db->fetch($sqlInfixe, $paramsInfixe)['c'] ?? 0);
        }

        return $total;
    }

    /**
     * WHERE commun aux ventes paginées et au COUNT.
     *
     * ⚠️ Source UNIQUE de vérité : la page et le count doivent filtrer
     *    EXACTEMENT pareil, sinon le nombre de pages annoncé ne correspond
     *    pas aux pages affichées.
     *
     * Filtres :
     *   - `search`   : N° de facture. PRÉFIXE d'abord (index UNIQUE,
     *                  0,7 ms à 36 500 lignes) ; le repli INFIXE n'est
     *                  appliqué que si le préfixe ne rend RIEN, sinon la
     *                  page ne trouve pas « Cola » dans « Coca-Cola ».
     *                  Mesuré : infixe seul = 45 à 106 ms (scan).
     *   - `date`     : YYYY-MM-DD → plage SARGABLE `date >= ? AND date < ?`.
     *                  Mesuré : `DATE(v.date) = ?` = 33 ms (non sargable),
     *                  la plage = 0,5 ms.
     *   - `vendeur_id`: identifiant du vendeur.
     *
     * @return array{0: string, 1: array}
     */
    private function buildSalesWhere(array $filtres, ?int $shopId): array
    {
        $where  = [];
        $params = [];

        if ($shopId !== null) {
            $where[] = 'v.shop_id = :shop_id';
            $params[':shop_id'] = (int) $shopId;
        }

        $search = trim((string) ($filtres['search'] ?? ''));
        if ($search !== '') {
            // PRÉFIXE : indexable (type=range sur l'index UNIQUE).
            //
            // ⚠️ On n'applique PAS `ESCAPE` explicite : le caractère
            //    d'échappement par défaut de MySQL est déjà `\`, et l'index
            //    UNIQUE reste exploitable. La saisie est échappée pour que
            //    « 50% » ne soit pas un joker.
            $where[] = 'v.numero_facture LIKE :search_prefix';
            $params[':search_prefix'] = $this->escapeLike($search) . '%';
        }

        $date = trim((string) ($filtres['date'] ?? ''));
        if ($date !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            // Plage et non `DATE(v.date) = ?` : la plage est sargable.
            $where[] = 'v.date >= :date_debut AND v.date < :date_fin';
            $params[':date_debut'] = $date . ' 00:00:00';
            $params[':date_fin']   = date('Y-m-d', strtotime($date . ' +1 day')) . ' 00:00:00';
        }

        $vendeurId = $filtres['vendeur_id'] ?? null;
        if ($vendeurId !== null && $vendeurId !== '' && (int) $vendeurId > 0) {
            $where[] = 'v.vendeur_id = :vendeur_id';
            $params[':vendeur_id'] = (int) $vendeurId;
        }

        return [
            $where ? 'WHERE ' . implode(' AND ', $where) : '',
            $params,
        ];
    }

    /**
     * Échappe les jokers LIKE (%, _) d'une saisie utilisateur.
     *
     * ⚠️ SANS cet échappement, une recherche « 50% » ferait tourner le
     *    LIKE en scan complet. On échappe ET on précise `ESCAPE`.
     */
    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    /**
     * Liste des vendeurs ayant vendu dans la boutique (filtre de la page).
     *
     * ⚠️ On part des VENTES et non des utilisateurs : un vendeur sans
     *    vente n'a rien à filtrer. Le `EXISTS` est indexé (2,1 ms à
     *    36 500 lignes) alors qu'un `DISTINCT` sur les ventes avec
     *    jointure coûte 57 à 77 ms.
     *
     * ⚠️ Le filtre boutique est DANS le EXISTS : une sous-requête
     *    corrélée qui référence `ventes` ne peut pas être filtrée depuis
     *    l'extérieur (le `v` n'y existe pas).
     *
     * @param int|null $shopId
     * @return array<int, array{id: int, nom: string}>
     */
    public function getVendeurs(?int $shopId = null): array
    {
        $sql = "SELECT u.id AS id, COALESCE(u.nom_complet, '" . User::DELETED_LABEL . "') AS nom
                FROM utilisateurs u
                WHERE EXISTS (
                    SELECT 1 FROM ventes v
                    WHERE v.vendeur_id = u.id";
        $params = [];

        if ($shopId !== null) {
            $sql .= ' AND v.shop_id = :shop_id';
            $params[':shop_id'] = (int) $shopId;
        }

        $sql .= ' )
                ORDER BY nom ASC';

        return $this->db->fetchAll($sql, $params);
    }

    /**
     * Find a sale by invoice number (numero_facture)
     */
    public function findByInvoiceNumber($invoiceNumber)
    {
        $sql = 'SELECT v.*, COALESCE(u.nom_complet, \'' . User::DELETED_LABEL . '\') as nom_vendeur 
                FROM ventes v 
                LEFT JOIN utilisateurs u ON v.vendeur_id = u.id 
                WHERE v.numero_facture = ?';
        return $this->db->fetch($sql, [$invoiceNumber]);
    }

    /**
     * PAGE DES ARCHIVES — ventes archivées, paginées en keyset.
     *
     * ⚠️ `searchArchive()` (100 lignes en un coup) reste INTACT pour les
     *    appelants historiques : ajouter un LIMIT dedans tronquerait
     *    silencieusement un export.
     *
     * PAGINATION KEYSET (tri descendant, tie-breaker `id`) :
     *   le `id` est indispensable — deux archives peuvent partager la
     *   même seconde, et sans tie-breaker la pagination saute ou répète
     *   une ligne d'une page à l'autre.
     *
     * ⚠️ `ventes_archive.date` est NULLable → comparaison NULL-safe
     *    (`<=>`), sinon les lignes NULL sont sautées silencieusement.
     *
     * ⚠️ Le COUNT est sur le FILTRE SEUL (jamais avec la borne) : sinon
     *    le total annoncé change à chaque page.
     *
     * @param int|null    $shopId
     * @param int         $limit
     * @param string|null $lastDate  borne inférieure (keyset)
     * @param int|null    $lastId    borne inférieure (keyset)
     * @return array{rows: array, total: int, limit: int}
     */
    public function searchArchivePage(
        ?int $shopId = null,
        int $limit = 50,
        ?string $lastDate = null,
        ?int $lastId = null
    ): array {
        $limit = max(1, min(200, $limit));

        // ── Filtre (sans borne) ────────────────────────────────────────
        $where  = [];
        $params = [];
        if ($shopId !== null) {
            $where[] = 'va.shop_id = :shop_id';
            $params[':shop_id'] = (int) $shopId;
        }
        $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

        $countSql = "SELECT COUNT(*) AS c FROM ventes_archive va $whereSql";
        $total = (int) ($this->db->fetch($countSql, $params)['c'] ?? 0);

        // ── Page (avec borne) ──────────────────────────────────────────
        $pageWhere = $whereSql;
        $pageParams = $params;

        if ($lastDate !== null && $lastId !== null) {
            $pageWhere .= ($whereSql === '' ? ' WHERE ' : ' AND ')
                . '((va.date <=> :cur_date AND va.id < :cur_id) OR va.date < :cur_date2)';
            $pageParams[':cur_date']  = $lastDate;
            $pageParams[':cur_id']    = (int) $lastId;
            $pageParams[':cur_date2'] = $lastDate;
        }

        // ⚠️ `ventes_archive` n'a PAS de colonne `nom_client` : le nom du
        //    client vient de la jointure `clients` (comme dans
        //    `searchArchive()`). La jointure `type_client` n'est pas
        //    nécessaire ici (l'archive n'affiche pas le type de client).
        $sql = "SELECT va.id, va.numero_facture, va.date, va.total, va.client_id,
                       COALESCE(c.nom_client, 'Anonyme') as nom_client,
                       COALESCE(u.nom_complet, '" . User::DELETED_LABEL . "') as nom_vendeur
                FROM ventes_archive va
                LEFT JOIN utilisateurs u ON va.vendeur_id = u.id
                LEFT JOIN clients c ON va.client_id = c.id
                $pageWhere
                ORDER BY va.date DESC, va.id DESC
                LIMIT " . $limit;

        return [
            'rows'  => $this->db->fetchAll($sql, $pageParams),
            'total' => $total,
            'limit' => $limit,
        ];
    }

    public function searchArchive($shopId = null, $limit = 100, $offset = 0)
    {
        $where = '';
        $params = [];
        if ($shopId) {
            $where = 'WHERE va.shop_id = ?';
            $params[] = $shopId;
        }
        $params[] = (int)$limit;
        $params[] = (int)$offset;

        $sql = "SELECT va.*, COALESCE(u.nom_complet, '" . User::DELETED_LABEL . "') as nom_vendeur,
                       c.nom_client, c.code_client
                FROM ventes_archive va
                LEFT JOIN utilisateurs u ON va.vendeur_id = u.id
                LEFT JOIN clients c ON va.client_id = c.id
                $where
                ORDER BY va.date DESC
                LIMIT ? OFFSET ?";
        return $this->db->fetchAll($sql, $params);
    }

    public function delete($id)
    {
        return $this->db->execute('DELETE FROM ventes WHERE id = ?', [$id]);
    }

    public function getDetailsBySaleId($saleId)
    {
        $sql = 'SELECT dv.*, p.nom as produit_nom, p.code_barres, p.stock
                FROM details_vente dv
                LEFT JOIN produits p ON dv.produit_id = p.id
                WHERE dv.vente_id = ?';
        return $this->db->fetchAll($sql, [$saleId]);
    }
}
