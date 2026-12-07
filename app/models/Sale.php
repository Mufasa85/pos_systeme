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
