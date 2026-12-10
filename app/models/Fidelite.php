<?php

namespace App\Models;

use App\Core\Database;

/**
 * Fidelite
 *
 * Couche BDD du systeme de fidelite.
 *
 * Le calcul (combien de points, quel plafond) vit dans
 * `App\Services\FideliteService` (pur, teste unitairement). Cette classe ne
 * fait que la PERSISTANCE :
 *
 *   - le compte (`fidelite_comptes`) : un par client, solde GLOBAL ;
 *   - le ledger (`fidelite_mouvements`) : journal APPEND-ONLY des mouvements ;
 *   - le check-and-set atomique qui empeche deux caisses de depenser le
 *     meme solde en meme temps.
 *
 * ⚠️ Le solde de `fidelite_comptes.solde_points` est un CACHE. La source de
 * verite est la somme des mouvements. Toute modification du solde passe par
 * `appliquerMouvement()`, qui ecrit les deux dans la meme transaction.
 */
class Fidelite
{
    private $db;

    public function __construct()
    {
        $this->db = Database::getInstance();
    }

    // ── Parametres ────────────────────────────────────────────────────────
    //
    /**
     * Parametres du programme de fidelite.
     *
     * Les parametres sont GLOBAUX (societe) : les points sont utilisables dans
     * tous les magasins, donc la valeur du point doit etre identique partout.
     *
     * ⚠️ On lit toujours avec `shopId = null` (valeur globale) : lire avec le
     * shop_id de la session ferait dependre le calcul de la boutique
     * courante. `Settings::get($key, null)` lit la ligne `shop_id IS NULL`.
     *
     * @return array{
     *   actif:bool, seuil:int, valeur_point:float, plafond_pct:float,
     *   expire_mois:int
     * }
     */
    public function getParametres(): array
    {
        $settings = new Settings();

        $actif = (string) $settings->get('fidelite_active', null);
        $expireMois = (int) ($settings->get('fidelite_expire_mois', null) ?? 0);

        return [
            'actif'        => $actif === '' ? true : $actif === '1',
            'seuil'        => max(1, (int) ($settings->get('fidelite_seuil_fc', null) ?? 1000)),
            'valeur_point' => max(0.01, (float) ($settings->get('fidelite_valeur_point_fc', null) ?? 10)),
            'plafond_pct'  => max(0.0, (float) ($settings->get('fidelite_plafond_pct', null) ?? 10)),
            // 0 = pas d'expiration (le passif n'est pas borne).
            'expire_mois'  => max(0, $expireMois),
        ];
    }

    // ── Comptes ───────────────────────────────────────────────────────────

    /**
     * Recupere le compte de fidelite d'un client, ou null.
     *
     * @param int $clientId
     *
     * @return array|null
     */
    public function getCompte(int $clientId)
    {
        if ($clientId <= 0) {
            return null;
        }

        return $this->db->fetch(
            'SELECT * FROM fidelite_comptes WHERE client_id = ? LIMIT 1',
            [$clientId]
        );
    }

    /**
     * Recupere (ou cree) le compte de fidelite d'un client.
     *
     * La creation est en base (pas en PHP) pour eviter la course entre deux
     * caisses qui assureraient le meme client : l'UNIQUE sur `client_id`
     * tranche, et on relit ensuite la ligne victorieuse.
     *
     * @param int $clientId
     *
     * @return array
     */
    public function getOrCreateCompte(int $clientId): array
    {
        $compte = $this->getCompte($clientId);
        if ($compte) {
            return $compte;
        }

        if ($clientId <= 0) {
            // Compte « vide » : le caller n'a pas de client, on ne persiste rien.
            return [
                'id'           => 0,
                'client_id'    => 0,
                'solde_points' => 0,
                'total_gagne'  => 0,
                'total_utilise' => 0,
            ];
        }

        $this->db->execute(
            'INSERT IGNORE INTO fidelite_comptes (client_id, solde_points, total_gagne, total_utilise)
             VALUES (?, 0, 0, 0)',
            [$clientId]
        );

        $compte = $this->getCompte($clientId);

        return $compte ?: [
            'id'            => 0,
            'client_id'     => $clientId,
            'solde_points'  => 0,
            'total_gagne'   => 0,
            'total_utilise' => 0,
        ];
    }

    /**
     * Solde de points d'un client (0 s'il n'a pas de compte).
     *
     * ⚠️ Les points EXPIRES ne sont PAS comptabilises : si la date
     *    d'expiration du compte est dépassée, le solde est considéré nul
     *    (le job `scripts/expire_fidelite.php` écrira la correction dans le
     *    ledger). On filtre donc ICI aussi, pour qu'un point expiré ne
     *    puisse jamais être utilisé entre le passage du job et la lecture.
     *
     * @param int $clientId
     *
     * @return int
     */
    public function getSolde(int $clientId): int
    {
        $compte = $this->getCompte($clientId);

        if (!$compte) {
            return 0;
        }

        if ($this->estExpire($compte)) {
            return 0;
        }

        return (int) $compte['solde_points'];
    }

    /**
     * Le compte a-t-il depasse sa date d'expiration ?
     *
     * @param array $compte
     *
     * @return bool
     */
    public function estExpire(array $compte): bool
    {
        $expireLe = trim((string) ($compte['expire_le'] ?? ''));

        if ($expireLe === '') {
            return false;
        }

        return $expireLe < date('Y-m-d');
    }

    /**
     * Pose (ou repousse) la date d'expiration d'un compte.
     *
     * La date est calculee a partir du DERNIER MOUVEMENT : c'est l'activite
     * recente du client qui determine la validite de son solde, pas la
     * creation du compte.
     *
     * @param int $compteId
     * @param int $mois  Duree de validite en mois (0 = pas d'expiration)
     *
     * @return string|null La date d'expiration posee (ou null si pas d'expiration)
     */
    public function poserExpiration(int $compteId, int $mois): ?string
    {
        if ($compteId <= 0) {
            return null;
        }

        if ($mois <= 0) {
            $this->db->execute(
                'UPDATE fidelite_comptes SET expire_le = NULL WHERE id = ?',
                [$compteId]
            );
            return null;
        }

        // Reference : le dernier mouvement du compte.
        $row = $this->db->fetch(
            'SELECT MAX(created_at) AS dernier FROM fidelite_mouvements WHERE compte_id = ?',
            [$compteId]
        );
        $reference = $row['dernier'] ?? null;
        if (empty($reference)) {
            $reference = date('Y-m-d H:i:s');
        }

        $expireLe = date('Y-m-d', strtotime($reference . ' +' . $mois . ' months'));

        $this->db->execute(
            'UPDATE fidelite_comptes SET expire_le = ? WHERE id = ?',
            [$expireLe, $compteId]
        );

        return $expireLe;
    }

    /**
     * Comptes dont le solde est expire (solde > 0 et date depassee).
     *
     * @return array
     */
    public function getComptesExpires(): array
    {
        return $this->db->fetchAll(
            'SELECT fc.*, c.nom_client
             FROM fidelite_comptes fc
             INNER JOIN clients c ON c.id = fc.client_id
             WHERE fc.solde_points > 0
               AND fc.expire_le IS NOT NULL
               AND fc.expire_le < CURDATE()'
        );
    }

    /**
     * Prolonge la validite d'un compte (le client vient d'acheter : son
     * solde repart pour une nouvelle periode).
     *
     * @param int $compteId
     *
     * @return void
     */
    public function prolongerExpiration(int $compteId): void
    {
        $params = $this->getParametres();

        if ($params['expire_mois'] <= 0) {
            return;
        }

        $this->poserExpiration($compteId, $params['expire_mois']);
    }

    /**
     * Met a jour le solde d'un compte (check-and-set atomique).
     *
     * ⚠️ C'est la SEULE methode autorisee a modifier `solde_points`.
     *
     * @param int    $compteId
     * @param int    $delta        Variation du solde (peut etre negative)
     * @param string $compteur     Compteur a alimenter : 'gagne' | 'utilise'
     *                            | null (aucun compteur)
     * @param bool   $plancherZero  true = le solde ne doit pas descendre sous 0
     *                            (condition `solde_points + :delta >= 0`)
     * @param int|null $plancher  Solde minimum autorise (check-and-set).
     *                            NULL = pas de contrainte de solde.
     *
     * @return bool true si la mise a jour a ete appliquee
     */
    public function updateSolde(
        int $compteId,
        int $delta,
        ?string $compteur = null,
        bool $plancherZero = false,
        ?int $plancher = null
    ): bool {
        if ($compteId <= 0 || $delta === 0) {
            return $delta === 0;
        }

        // Le compteur alimente depend du SENS du mouvement :
        //   - points gagnes  -> total_gagne
        //   - points consommes -> total_utilise
        //
        // ⚠️ On cumule le SIGNE (`+ :delta`), PAS la valeur absolue.
        //    `total_gagne` est un cumul net : un avoir (gain négatif, ex. -76)
        //    doit le REDUIRE. Avec un `abs()`, le compteur augmenterait au
        //    lieu de diminuer (76 -> 152 apres un avoir de 76) et le rapport
        //    « points gagnes » afficherait un chiffre faux.
        //
        // ⚠️ Le compteur utilise UN SECOND paramètre (`:delta_compteur`) et
        //    non `:delta` une seconde fois : la connexion PDO du projet est en
        //    `EMULATE_PREPARES = false` (cf. app/core/Database.php) et MySQL
        //    refuse un placeholder nommé utilisé deux fois (« Invalid parameter
        //    number »).
        $sql = 'UPDATE fidelite_comptes SET solde_points = solde_points + :delta';

        if ($compteur === 'gagne') {
            $sql .= ', total_gagne = total_gagne + :delta_compteur';
        } elseif ($compteur === 'utilise') {
            $sql .= ', total_utilise = total_utilise + :delta_compteur';
        }

        $sql .= ' WHERE id = :id';

        $params = [
            ':delta' => $delta,
            ':id'    => $compteId,
        ];

        if ($compteur === 'gagne' || $compteur === 'utilise') {
            $params[':delta_compteur'] = $delta;
        }

        // Le solde ne doit jamais descendre sous 0 (cas d'une annulation de
        // gain alors que le client a deja consomme ses points).
        //
        // ⚠️ On utilise UN SECOND paramètre (`:delta_zero`) et non `:delta` une
        //    seconde fois : la connexion PDO du projet est en
        //    `EMULATE_PREPARES = false` (cf. app/core/Database.php) et MySQL
        //    refuse un placeholder nommé utilisé deux fois (« Invalid parameter
        //    number »).
        if ($plancherZero) {
            $sql .= ' AND solde_points + :delta_zero >= 0';
            $params[':delta_zero'] = $delta;
        }

        // Check-and-set : `solde_points >= :plancher` est evalue par MySQL AU
        // MOMENT de l'UPDATE. Deux caisses qui depensent le meme solde en
        // meme temps ne peuvent pas passer : la seconde voit le solde deja
        // decromente et son UPDATE ne touche aucune ligne (rowCount = 0).
        if ($plancher !== null) {
            $sql .= ' AND solde_points >= :plancher';
            $params[':plancher'] = $plancher;
        }

        // ⚠️ On utilise `prepare()` + `rowCount()` et NON `Database::execute()` :
        //    `execute()` renvoie toujours true (cf. app/core/Database.php), on
        //    ne pourrait donc pas detecter l'echec du check-and-set.
        $stmt = $this->db->getConnection()->prepare($sql);
        $stmt->execute($params);

        return $stmt->rowCount() > 0;
    }

    // ── Mouvements ────────────────────────────────────────────────────────

    /**
     * Ecrit un mouvement dans le ledger (append-only).
     *
     * ⚠️ TRACABILITE : le CONTEXTE est FIGE dans le mouvement. Les colonnes
     *    `vendeur_nom`, `vendeur_code` et `numero_facture` sont completees
     *    ici, si elles sont absentes, a partir de l'utilisateur de la
     *    session et de la vente concernee.
     *
     *    Pourquoi figer plutot que referencer ?
     *      - `user_id` est en `ON DELETE SET NULL` : supprimer un vendeur
     *        effacerait son nom de l'historique ;
     *      - `vente_id` est en `ON DELETE SET NULL` : archiver une vente
     *        (cf. `scripts/archive_data.php`, ventes de plus de 3 mois)
     *        effacerait le numero de facture.
     *
     *    Le fige garantit que « quel vendeur a encaisse quels points pour
     *    quel client » reste vrai meme apres ces deux evenements.
     *
     * @param array $data
     *   - compte_id       int
     *   - client_id       int
     *   - vente_id        int|null
     *   - type            string  gain|utilisation|annulation|ajustement
     *   - points          int     (signé)
     *   - solde_apres     int
     *   - valeur_unitaire_fc float
     *   - valeur_fc       float
     *   - motif           string|null
     *   - user_id         int|null
     *   - shop_id         int|null
     *
     * @return int Id du mouvement
     */
    public function ajouterMouvement(array $data): int
    {
        // ── Contexte fige ────────────────────────────────────────────
        // On ne fige QUE ce qui manque : un appelant qui fournit deja
        // un contexte (backfill, reprise) garde la main.
        $vendeurNom = $data['vendeur_nom'] ?? null;
        $vendeurCode = $data['vendeur_code'] ?? null;
        $numeroFacture = $data['numero_facture'] ?? null;

        if ($vendeurNom === null || $vendeurCode === null) {
            $vendeur = $this->resoudreVendeur($data['user_id'] ?? null);
            $vendeurNom = $vendeurNom ?? $vendeur['nom'];
            $vendeurCode = $vendeurCode ?? $vendeur['code'];
        }

        if ($numeroFacture === null && !empty($data['vente_id'])) {
            $numeroFacture = $this->resoudreNumeroFacture((int) $data['vente_id']);
        }

        $this->db->execute(
            'INSERT INTO fidelite_mouvements
                (compte_id, client_id, vente_id, type, points, solde_apres,
                 valeur_unitaire_fc, valeur_fc, motif, user_id, shop_id,
                 vendeur_nom, vendeur_code, numero_facture)
             VALUES (:compte_id, :client_id, :vente_id, :type, :points, :solde_apres,
                 :valeur_unitaire_fc, :valeur_fc, :motif, :user_id, :shop_id,
                 :vendeur_nom, :vendeur_code, :numero_facture)',
            [
                ':compte_id'         => (int) ($data['compte_id'] ?? 0),
                ':client_id'         => (int) ($data['client_id'] ?? 0),
                ':vente_id'          => ($data['vente_id'] ?? null) !== null ? (int) $data['vente_id'] : null,
                ':type'              => (string) ($data['type'] ?? 'ajustement'),
                ':points'            => (int) ($data['points'] ?? 0),
                ':solde_apres'       => (int) ($data['solde_apres'] ?? 0),
                ':valeur_unitaire_fc' => (float) ($data['valeur_unitaire_fc'] ?? 0),
                ':valeur_fc'         => (float) ($data['valeur_fc'] ?? 0),
                ':motif'             => $data['motif'] ?? null,
                ':user_id'           => ($data['user_id'] ?? null) !== null ? (int) $data['user_id'] : null,
                ':shop_id'           => ($data['shop_id'] ?? null) !== null ? (int) $data['shop_id'] : null,
                ':vendeur_nom'       => $vendeurNom,
                ':vendeur_code'      => $vendeurCode,
                ':numero_facture'    => $numeroFacture,
            ]
        );

        return (int) $this->db->lastInsertId();
    }

    /**
     * Resout le contexte d'un vendeur : nom complet + code agent.
     *
     * ⚠️ On lit `utilisateurs` AU MOMENT de l'ecriture : c'est le moment
     *    ou le nom est le bon. Si l'utilisateur a deja ete supprime, on
     *    renvoie le libelle conventionnel du projet
     *    (`User::DELETED_LABEL`) plutot que NULL : la trace reste lisible.
     *
     * @param int|null $userId
     *
     * @return array{nom:string|null, code:string|null}
     */
    private function resoudreVendeur($userId): array
    {
        $userId = (int) ($userId ?? 0);

        if ($userId <= 0) {
            // Pas de vendeur identifie (ajustement manuel, import) : on ne
            // fige rien plutot que d'inventer un nom.
            return ['nom' => null, 'code' => null];
        }

        $row = $this->db->fetch(
            'SELECT nom_complet, nom_utilisateur, agent_code FROM utilisateurs WHERE id = ?',
            [$userId]
        );

        if (!$row) {
            return ['nom' => User::DELETED_LABEL, 'code' => null];
        }

        $nom = trim((string) ($row['nom_complet'] ?? ''));
        if ($nom === '') {
            $nom = User::DELETED_LABEL;
        }

        $code = trim((string) ($row['agent_code'] ?? ''));
        if ($code === '') {
            $code = (string) ($row['nom_utilisateur'] ?? '');
        }

        return [
            'nom'  => $nom,
            'code' => $code !== '' ? $code : null,
        ];
    }

    /**
     * Resout le numero de facture d'une vente.
     *
     * @param int $venteId
     *
     * @return string|null
     */
    private function resoudreNumeroFacture(int $venteId): ?string
    {
        if ($venteId <= 0) {
            return null;
        }

        $row = $this->db->fetch(
            'SELECT numero_facture FROM ventes WHERE id = ?',
            [$venteId]
        );

        $numero = trim((string) ($row['numero_facture'] ?? ''));

        return $numero !== '' ? $numero : null;
    }

    /**
     * Historique des mouvements d'un client (du plus recent au plus ancien).
     *
     * ⚠️ Le VENDEUR est joint (et pas seulement la boutique) : c'est la
     *    trace demandee (« quel vendeur a encaisse ces points »). Le nom
     *    fige `m.vendeur_nom` prime sur le nom courant `u.nom_complet` :
     *    il survit a la suppression du vendeur (cf. migration
     *    2026_12_09_fidelite_tracabilite.sql), alors que la FK `user_id`
     *    est en `ON DELETE SET NULL`.
     *
     * @param int   $clientId
     * @param int   $limit
     * @param int   $offset
     * @param int|null $shopId Filtre optionnel sur la boutique d'origine
     *
     * @return array
     */
    public function getMouvements(int $clientId, int $limit = 100, int $offset = 0, ?int $shopId = null): array
    {
        $where = 'WHERE m.client_id = ?';
        $params = [$clientId];

        if ($shopId !== null) {
            $where .= ' AND m.shop_id = ?';
            $params[] = $shopId;
        }

        $params[] = (int) $limit;
        $params[] = (int) $offset;

        // ⚠️ Le nom fige d'abord, le nom courant en repli : pour les
        //    mouvements AVANT la migration (colonne vide), on lit la table
        //    `utilisateurs`.
        $sql = "SELECT m.*, s.nom AS shop_nom,
                       COALESCE(m.vendeur_nom, u.nom_complet, '" . User::DELETED_LABEL . "') AS vendeur_nom,
                       COALESCE(m.vendeur_code, u.nom_utilisateur, '') AS vendeur_code,
                       COALESCE(m.numero_facture, v.numero_facture, '') AS numero_facture
                FROM fidelite_mouvements m
                LEFT JOIN shops s ON m.shop_id = s.id
                LEFT JOIN utilisateurs u ON m.user_id = u.id
                LEFT JOIN ventes v ON m.vente_id = v.id
                $where
                ORDER BY m.created_at DESC, m.id DESC
                LIMIT ? OFFSET ?";

        return $this->db->fetchAll($sql, $params);
    }

    /**
     * Nombre de mouvements d'un client (pour la pagination).
     *
     * @param int $clientId
     *
     * @return int
     */
    public function countMouvements(int $clientId): int
    {
        $row = $this->db->fetch(
            'SELECT COUNT(*) AS c FROM fidelite_mouvements WHERE client_id = ?',
            [$clientId]
        );

        return (int) ($row['c'] ?? 0);
    }

    /**
     * Construit le WHERE commun aux requetes de tracabilite.
     *
     * ⚠️ Le filtre VENDEUR porte sur `vendeur_nom` (le nom FIGE) et non
     *    sur `user_id` : il doit continuer a fonctionner apres la
     *    suppression d'un vendeur (son `user_id` devient NULL, mais le nom
     *    fige reste). Sinon, le rapport perdrait les mouvements d'un
     *    vendeur parti.
     *
     * @param array $filtres [vendeur, boutique, du, au, type]
     *
     * @return array{0:string, 1:array}
     */
    private function whereTracabilite(array $filtres): array
    {
        $where = 'WHERE 1 = 1';
        $params = [];

        if (!empty($filtres['vendeur'])) {
            $where .= ' AND m.vendeur_nom = ?';
            $params[] = (string) $filtres['vendeur'];
        }

        if (!empty($filtres['boutique'])) {
            $where .= ' AND m.shop_id = ?';
            $params[] = (int) $filtres['boutique'];
        }

        if (!empty($filtres['du'])) {
            $where .= ' AND DATE(m.created_at) >= ?';
            $params[] = (string) $filtres['du'];
        }

        if (!empty($filtres['au'])) {
            $where .= ' AND DATE(m.created_at) <= ?';
            $params[] = (string) $filtres['au'];
        }

        if (!empty($filtres['type'])) {
            $where .= ' AND m.type = ?';
            $params[] = (string) $filtres['type'];
        }

        return [$where, $params];
    }

    /**
     * Expression SQL du nom du vendeur, utilisee partout.
     *
     * ⚠️ Elle doit etre IDENTIQUE dans le SELECT et le GROUP BY : MySQL
     *    en `only_full_group_by` refuse un GROUP BY sur un ALIAS qui
     *    contient une expression (cf. le correctif applique ici).
     */
    private function exprVendeurNom(): string
    {
        return "COALESCE(m.vendeur_nom, u.nom_complet, '" . User::DELETED_LABEL . "')";
    }

    private function exprVendeurCode(): string
    {
        return "COALESCE(m.vendeur_code, u.nom_utilisateur, '')";
    }

    /**
     * Colonnes communes aux vues de tracabilite.
     *
     * Le JOIN `utilisateurs` sert au REPLI : pour les mouvements anterieurs
     * a la migration (colonnes figees vides), on lit le nom courant.
     */
    private function selectTracabilite(): string
    {
        return "SELECT m.id, m.type, m.points, m.solde_apres, m.valeur_fc,
                       m.valeur_unitaire_fc, m.motif, m.created_at,
                       m.compte_id, m.client_id, m.vente_id, m.user_id, m.shop_id,
                       " . $this->exprVendeurNom() . " AS vendeur_nom,
                       " . $this->exprVendeurCode() . " AS vendeur_code,
                       COALESCE(m.numero_facture, v.numero_facture, '') AS numero_facture,
                       s.nom AS shop_nom,
                       c.nom_client, c.numero AS client_numero, c.code_client
                FROM fidelite_mouvements m
                LEFT JOIN utilisateurs u ON m.user_id = u.id
                LEFT JOIN ventes v ON m.vente_id = v.id
                LEFT JOIN shops s ON m.shop_id = s.id
                LEFT JOIN clients c ON m.client_id = c.id";
    }

    /**
     * TRACABILITE : liste chronologique des mouvements.
     *
     * C'est la vue qui repond a « quel vendeur a encaisse quels points
     * pour quel client ».
     *
     * @param array $filtres [vendeur, boutique, du, au, type]
     * @param int   $limit
     * @param int   $offset
     *
     * @return array
     */
    public function getTracabilite(array $filtres = [], int $limit = 200, int $offset = 0): array
    {
        [$where, $params] = $this->whereTracabilite($filtres);

        $params[] = (int) $limit;
        $params[] = (int) $offset;

        $sql = $this->selectTracabilite()
            . " $where
               ORDER BY m.created_at DESC, m.id DESC
               LIMIT ? OFFSET ?";

        return $this->db->fetchAll($sql, $params);
    }

    /**
     * TRACABILITE : nombre de mouvements correspondant aux filtres.
     *
     * @param array $filtres
     *
     * @return int
     */
    public function countTracabilite(array $filtres = []): int
    {
        [$where, $params] = $this->whereTracabilite($filtres);

        $sql = "SELECT COUNT(*) AS c
                FROM fidelite_mouvements m
                LEFT JOIN utilisateurs u ON m.user_id = u.id
                $where";

        $row = $this->db->fetch($sql, $params);

        return (int) ($row['c'] ?? 0);
    }

    /**
     * TRACABILITE : agregation par vendeur.
     *
     * ⚠️ L'agregation porte sur le nom FIGE : regrouper par `user_id`
     *    eclaterait un meme vendeur en plusieurs lignes des qu'il change de
     *    nom, ou perdrait ses mouvements apres sa suppression.
     *
     * @param array $filtres
     *
     * @return array
     */
    public function getTracabiliteParVendeur(array $filtres = []): array
    {
        [$where, $params] = $this->whereTracabilite($filtres);

        $exprNom = $this->exprVendeurNom();
        $exprCode = $this->exprVendeurCode();

        $sql = "SELECT $exprNom AS vendeur_nom,
                       $exprCode AS vendeur_code,
                       COUNT(*) AS nb_mouvements,
                       COUNT(DISTINCT m.vente_id) AS nb_tickets,
                       COUNT(DISTINCT m.client_id) AS nb_clients,
                       SUM(CASE WHEN m.points > 0 THEN m.points ELSE 0 END) AS points_gagnes,
                       SUM(CASE WHEN m.points < 0 THEN -m.points ELSE 0 END) AS points_utilises,
                       SUM(CASE WHEN m.points > 0 THEN m.valeur_fc ELSE 0 END) AS valeur_gagnee_fc,
                       SUM(CASE WHEN m.points < 0 THEN -m.valeur_fc ELSE 0 END) AS valeur_utilisee_fc,
                       SUM(m.points) AS points_nets,
                       MAX(m.created_at) AS dernier_mouvement
                FROM fidelite_mouvements m
                LEFT JOIN utilisateurs u ON m.user_id = u.id
                $where
                GROUP BY $exprNom, $exprCode
                ORDER BY points_gagnes DESC, points_utilises DESC";

        return $this->db->fetchAll($sql, $params);
    }

    /**
     * TRACABILITE : agregation par client.
     *
     * @param array $filtres
     *
     * @return array
     */
    public function getTracabiliteParClient(array $filtres = []): array
    {
        [$where, $params] = $this->whereTracabilite($filtres);

        $sql = "SELECT m.client_id,
                       c.nom_client, c.numero AS client_numero, c.code_client,
                       COUNT(*) AS nb_mouvements,
                       SUM(CASE WHEN m.points > 0 THEN m.points ELSE 0 END) AS points_gagnes,
                       SUM(CASE WHEN m.points < 0 THEN -m.points ELSE 0 END) AS points_utilises,
                       SUM(m.points) AS points_nets,
                       COUNT(DISTINCT " . $this->exprVendeurNom() . ") AS nb_vendeurs,
                       GROUP_CONCAT(DISTINCT s.nom ORDER BY s.nom SEPARATOR ', ') AS boutiques,
                       MAX(m.created_at) AS dernier_mouvement
                FROM fidelite_mouvements m
                LEFT JOIN utilisateurs u ON m.user_id = u.id
                LEFT JOIN shops s ON m.shop_id = s.id
                LEFT JOIN clients c ON m.client_id = c.id
                $where
                GROUP BY m.client_id, c.nom_client, c.numero, c.code_client
                ORDER BY points_gagnes DESC, points_nets DESC";

        return $this->db->fetchAll($sql, $params);
    }

    /**
     * TRACABILITE : la liste des vendeurs ayant au moins un mouvement.
     *
     * ⚠️ La liste est dedoublonnee sur le nom FIGE : deux homonymes
     *    seraient confondus, mais c'est le prix de la durabilite (le nom
     *    survit a la suppression du vendeur). Le code agent (`vendeur_code`)
     *    permet de les distinguer si besoin.
     *
     * @param array $filtres
     *
     * @return array
     */
    public function getVendeursTracabilite(array $filtres = []): array
    {
        [$where, $params] = $this->whereTracabilite($filtres);

        $exprNom = $this->exprVendeurNom();
        $exprCode = $this->exprVendeurCode();

        $sql = "SELECT DISTINCT $exprNom AS vendeur_nom, $exprCode AS vendeur_code
                FROM fidelite_mouvements m
                LEFT JOIN utilisateurs u ON m.user_id = u.id
                $where
                ORDER BY vendeur_nom";

        return $this->db->fetchAll($sql, $params);
    }

    /**
     * Les mouvements rattaches a une vente (pour l'annulation).
     *
     * @param int $venteId
     *
     * @return array
     */
    public function getMouvementsParVente(int $venteId): array
    {
        return $this->db->fetchAll(
            'SELECT * FROM fidelite_mouvements WHERE vente_id = ? ORDER BY id ASC',
            [$venteId]
        );
    }

    /**
     * Liste des comptes de fidelite (page de suivi), du plus gros solde au
     * plus petit.
     *
     * @param int|null $shopId Filtre optionnel : une boutique n'a pas de
     *                          boutique (le solde est global), ce parametre
     *                          filtre sur la boutique du DERNIER mouvement.
     * @param int      $limit
     * @param int      $offset
     *
     * @return array
     */
    public function getComptes(?int $shopId = null, int $limit = 50, int $offset = 0): array
    {
        $where = '';
        $params = [];

        if ($shopId !== null) {
            // On ne garde que les clients ayant un mouvement dans CETTE
            // boutique (le solde reste global).
            $where = 'WHERE EXISTS (
                SELECT 1 FROM fidelite_mouvements m
                WHERE m.compte_id = fc.id AND m.shop_id = ?
            )';
            $params[] = $shopId;
        }

        $params[] = (int) $limit;
        $params[] = (int) $offset;

        $sql = "SELECT fc.*, c.nom_client, c.numero, c.code_client,
                       c.code_fidelite,
                       (SELECT MAX(m.created_at) FROM fidelite_mouvements m WHERE m.compte_id = fc.id) AS dernier_mouvement
                FROM fidelite_comptes fc
                INNER JOIN clients c ON c.id = fc.client_id
                $where
                ORDER BY fc.solde_points DESC, fc.id ASC
                LIMIT ? OFFSET ?";

        return $this->db->fetchAll($sql, $params);
    }

    /**
     * Nombre de comptes de fidelite.
     *
     * @param int|null $shopId
     *
     * @return int
     */
    public function countComptes(?int $shopId = null): int
    {
        if ($shopId === null) {
            $row = $this->db->fetch('SELECT COUNT(*) AS c FROM fidelite_comptes');
            return (int) ($row['c'] ?? 0);
        }

        $row = $this->db->fetch(
            'SELECT COUNT(DISTINCT fc.id) AS c
             FROM fidelite_comptes fc
             WHERE EXISTS (
                SELECT 1 FROM fidelite_mouvements m
                WHERE m.compte_id = fc.id AND m.shop_id = ?
             )',
            [$shopId]
        );

        return (int) ($row['c'] ?? 0);
    }

    /**
     * Indicateurs globaux du programme (pour le tableau de bord).
     *
     * ⚠️ Sémantique des compteurs (cumul NET, signe conservé) :
     *   - `points_gagnes`   = Σ des gains, avoirs compris en négatif.
     *                       Un achat de 76 000 puis son avoir donne 0.
     *   - `points_utilises` = Σ des utilisations, en négatif.
     *                       L'annulation d'une utilisation NE touche pas
     *                       ce compteur : la consommation réelle reste un
     *                       fait historique.
     *
     *   Ce sont donc des cumuls nets, pas des totaux bruts : le solde
     *   (`points_en_circulation`) reste toujours positif ou nul, les
     *   compteurs de flux peuvent être négatifs.
     *
     * @return array{
     *   clients:int, points_en_circulation:int, valeur_passif_fc:float,
     *   points_gagnes:int, points_utilises:int
     * }
     */
    public function getStats(?int $shopId = null): array
    {
        $stats = [
            'clients'               => 0,
            'points_en_circulation'  => 0,
            'valeur_passif_fc'       => 0.0,
            'points_gagnes'          => 0,
            'points_utilises'        => 0,
        ];

        $compte = $this->db->fetch(
            'SELECT COUNT(*) AS clients,
                    COALESCE(SUM(solde_points), 0) AS points_en_circulation,
                    COALESCE(SUM(total_gagne), 0) AS points_gagnes,
                    COALESCE(SUM(total_utilise), 0) AS points_utilises
             FROM fidelite_comptes'
        );

        if ($compte) {
            $stats['clients']              = (int) ($compte['clients'] ?? 0);
            $stats['points_en_circulation'] = (int) ($compte['points_en_circulation'] ?? 0);
            $stats['points_gagnes']         = (int) ($compte['points_gagnes'] ?? 0);
            $stats['points_utilises']       = (int) ($compte['points_utilises'] ?? 0);
        }

        // Le passif se mesure avec la valeur du point ACTUELLE : c'est ce que
        // la boutique doit provisionner aujourd'hui.
        $params = $this->getParametres();
        $stats['valeur_passif_fc'] = round(
            $stats['points_en_circulation'] * $params['valeur_point'],
            2
        );

        return $stats;
    }

    /**
     * Attribue (ou regenere) un code de carte de fidelite a un client.
     *
     * @param int $clientId
     *
     * @return string|null Le code attribue
     */
    public function attribuerCode(int $clientId): ?string
    {
        if ($clientId <= 0) {
            return null;
        }

        $row = $this->db->fetch(
            'SELECT code_fidelite FROM clients WHERE id = ? LIMIT 1',
            [$clientId]
        );

        if (!$row) {
            return null;
        }

        $code = (string) ($row['code_fidelite'] ?? '');
        if ($code !== '') {
            return $code;
        }

        // Alphabet sans caractères ambigus (0/O, 1/I/L) : le code sera lu a la
        // main au comptoir ou scanne par un lecteur.
        $alphabet = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';
        for ($tentative = 0; $tentative < 10; $tentative++) {
            $suffixe = '';
            for ($i = 0; $i < 8; $i++) {
                $suffixe .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            $code = 'FID-' . $suffixe;

            $dejaPris = $this->db->fetch(
                'SELECT id FROM clients WHERE code_fidelite = ? LIMIT 1',
                [$code]
            );

            if (!$dejaPris) {
                $this->db->execute(
                    'UPDATE clients SET code_fidelite = ? WHERE id = ? AND (code_fidelite IS NULL OR code_fidelite = \'\')',
                    [$code, $clientId]
                );

                return $code;
            }
        }

        return null;
    }

    /**
     * Trouve un client par son code de carte de fidelite.
     *
     * @param string $code
     *
     * @return array|null
     */
    public function findClientParCode(string $code): ?array
    {
        $code = strtoupper(trim($code));
        if ($code === '') {
            return null;
        }

        // ⚠️ `Database::fetch()` renvoie `false` (et non `null`) quand aucune
        //    ligne ne correspond : on normalise pour que le type de retour
        //    respecte `?array`.
        $row = $this->db->fetch(
            'SELECT c.*, tc.code as type_code, tc.description as type_description
             FROM clients c
             LEFT JOIN type_client tc ON c.type_client_id = tc.id
             WHERE UPPER(c.code_fidelite) = ?
             LIMIT 1',
            [$code]
        );

        return $row ?: null;
    }
}
