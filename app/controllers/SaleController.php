<?php

namespace App\Controllers;

use App\Models\Client;
use App\Models\Fidelite;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\Sale;
use App\Models\SaleDetail;
use App\Services\FideliteService;

class SaleController extends Controller
{
    /**
     * Taxe Spécifique totale d'un panier (payload `articles`).
     *
     * La TS est UNITAIRE dans `details_vente` et appliquée à chaque unité
     * vendue. La formule est identique à celle de `Report::tsTotaleSql()`.
     *
     * @param array $articles Lignes de panier (payload de POST /api/vente)
     *
     * @return float TS totale en Fc
     */
    private function tsTotaleArticles(array $articles): float
    {
        $total = 0.0;

        foreach ($articles as $item) {
            $quantite = (float) ($item['quantite'] ?? 0);
            $prix     = (float) ($item['prix'] ?? 0);
            $valeur   = (float) ($item['taxe_specifique_value'] ?? 0);

            if ($valeur <= 0) {
                continue;
            }

            // Le type 'CDF' est déjà un MONTANT : on ne le multiplie pas par
            // le prix. Le type '%' s'applique au prix unitaire.
            $tsUnitaire = ($item['taxe_specifique_type'] ?? '%') === 'CDF'
                ? $valeur
                : $prix * $valeur / 100;

            $total += $tsUnitaire * abs($quantite);
        }

        return round($total, 2);
    }

    // ── Numérotation des factures ────────────────────────────────────
    //
    // Format : `AAAA/xxxxxxxx` (ex. `2026/00000195`) — 8 chiffres TOUJOURS.
    //
    // - L'ANNÉE vient de l'heure courante : le compteur repart donc TOUT
    //   SEUL à 1 au 1er janvier (2026 → 2027 → …). Aucun code à modifier
    //   au changement d'année. La première facture de 2027 est donc
    //   `2027/00000001`.
    // - La SÉQUENCE est TOUJOURS sur 8 chiffres, sans exception : elle est
    //   complétée à gauche de zéros (`2026/00000042`). Au-delà de
    //   99 999 999 factures dans la même année, on REFUSE d'émettre
    //   plutôt que de tronquer un numéro (8 chiffres = plafond).
    // - Le compteur est GLOBAL (toutes boutiques) et porte sur l'ANNÉE DU
    //   NUMÉRO, pas sur la date de la vente : une facture antidatée ne
    //   peut pas faire basculer le compteur d'une année sur l'autre.
    //
    // ⚠️ Les factures DÉJÀ émises gardent leur numéro (il est déclaré à
    // la DGI : il est immuable). Le passage de 6 à 8 chiffres se fait donc
    // au fil de l'eau : les nouvelles factures sont sur 8 chiffres, les
    // anciennes restent sur 6. Le compteur reste NUMÉRIQUE (et non
    // alphanumérique) : `2026/000049` et `2026/00000050` se suivent
    // correctement, sans trou ni collision sur l'UNIQUE.
    //
    // ⚠️ `ventes_archive` est également lue : après archivage (3 mois), les
    // factures de l'année précédente quittent `ventes`. Sans elle, le
    // compteur repartirait de 1 et réattribuerait un numéro DÉJÀ émis à la
    // DGI — ce qui est fiscalement interdit.

    /** Largeur de la séquence : 8 chiffres, toujours. */
    public const FACTURE_SEQ_WIDTH_MIN = 8;

    /** Plafond de la séquence (8 chiffres) : au-delà, on refuse d'émettre. */
    public const FACTURE_SEQ_WIDTH_MAX = 8;

    /**
     * Prochain numéro de facture à attribuer.
     *
     * ⚠️ Ce numéro n'est PAS réservé : deux caisses qui demandent un
     * numéro au même instant peuvent obtenir la même valeur (le front
     * appelle `GET /api/vente/next-invoice`, puis la vente est enregistrée
     * plus tard). D'où le contrôle d'existence ci-dessous, qui écarte un
     * numéro déjà pris — mais la course reste possible entre deux requêtes
     * simultanées (cf. rapport de fin de lot).
     *
     * @param string|null $annee Année du compteur (null = année courante).
     *                          Paramétrable pour les tests et pour un
     *                          rattrapage d'une année antérieure.
     */
    public function genererNumeroFacture(?string $annee = null): string
    {
        $annee = trim((string)($annee ?? date('Y')));
        if (!preg_match('/^[0-9]{4}$/', $annee)) {
            throw new \InvalidArgumentException('Année de facturation invalide : ' . $annee);
        }

        $seq = $this->maxSequenceFacture($annee) + 1;

        // Nombre de tentatives : on écarte un numéro déjà pris (course
        // entre deux caisses, ou numéro dont le maximum a été mal calculé).
        for ($tentative = 0; $tentative < 10; $tentative++, $seq++) {
            $largeur = max(self::FACTURE_SEQ_WIDTH_MIN, strlen((string)$seq));
            if ($largeur > self::FACTURE_SEQ_WIDTH_MAX) {
                throw new \RuntimeException(
                    'Sequence de facturation epuisee pour ' . $annee . ' (maximum '
                        . self::FACTURE_SEQ_WIDTH_MAX . ' chiffres atteint).'
                );
            }

            $numero = $annee . '/' . str_pad((string)$seq, $largeur, '0', STR_PAD_LEFT);
            if (!$this->numeroFactureExiste($numero)) {
                return $numero;
            }
        }

        throw new \RuntimeException('Impossible d\'attribuer un numero de facture pour ' . $annee . '.');
    }

    /**
     * Séquence maximale DÉJÀ utilisée pour une année donnée.
     *
     * La séquence est lue à partir du NUMÉRO (`SUBSTRING(..., 6)` : le
     * suffixe après `AAAA/`), quelle que soit sa largeur — les factures
     * déjà émises en 6 chiffres et les nouvelles en 7 ou 8 chiffres sont
     * donc comptées ensemble.
     */
    private function maxSequenceFacture(string $annee): int
    {
        $db = \App\Core\Database::getInstance();

        $prefixe = $annee . '/%';
        $motif = '^' . $annee . '/[0-9]+$';

        $max = 0;

        // Tables lues : `ventes` (factures courantes) puis `ventes_archive`
        // (factures archivées). Liste en dur : aucun nom de table ne
        // provient d'une entrée utilisateur.
        foreach (['ventes', 'ventes_archive'] as $table) {
            try {
                $row = $db->fetch(
                    'SELECT COALESCE(MAX(CAST(SUBSTRING(numero_facture, 6) AS UNSIGNED)), 0) AS max_seq
                       FROM ' . $table . '
                      WHERE numero_facture LIKE ? AND numero_facture REGEXP ?',
                    [$prefixe, $motif]
                );
            } catch (\Throwable $e) {
                // `ventes_archive` peut ne pas exister sur une base qui
                // n'a jamais archivé : on continue avec les tables
                // restantes plutôt que de faire échouer la vente.
                error_log('[facturation] lecture ' . $table . ' impossible : ' . $e->getMessage());
                continue;
            }

            $max = max($max, (int)($row['max_seq'] ?? 0));
        }

        return $max;
    }

    /**
     * Un numéro de facture est-il déjà attribué ? (collision)
     */
    private function numeroFactureExiste(string $numero): bool
    {
        $row = \App\Core\Database::getInstance()->fetch(
            'SELECT id FROM ventes WHERE numero_facture = ? LIMIT 1',
            [$numero]
        );

        return !empty($row);
    }

    public function create()
    {
        if (!$this->requireAuth()) {
            return;
        }

        // ⚠️ Protection boutique désactivée :
        // requireAuth() → requireActiveShop() vérifie que le shop est actif.
        // Si non, exit() avec 403. Aucun traitement ci-dessous ne s'exécute.
        // Cette protection est automatique et s'applique à TOUTES les routes
        // qui passent par requireAuth() (donc toutes les écritures de vente).
        //
        // On ajoute une vérification explicite supplémentaire (defense in depth)
        // au cas où requireActiveShop serait modifié par erreur dans le futur :
        if (!$this->isShopActive()) {
            // Si on arrive ici, c'est que requireActiveShop n'a pas fait exit
            // (ne devrait jamais arriver). On log et on bloque.
            $this->logAudit('create', 'vente_blocked_shop_disabled', null, [
                'shop_id' => $this->getShopId(),
                'reason'  => 'shop_desactive',
                'ip'      => $_SERVER['REMOTE_ADDR'] ?? null,
            ]);
            $this->status(403)->json([
                'success' => false,
                'error'   => 'shop_disabled',
                'message' => 'Votre boutique a été désactivée. Vous ne pouvez pas émettre de factures.',
            ]);
            return;
        }

        // Lecture du payload JSON.
        // En CLI / tests, `php://input` n'est pas alimenté : on accepte alors
        // une payload injectée via la globale `__SALE_PAYLOAD__` (même pattern
        // que `HotelFactureController::store()`).
        $rawInput = isset($GLOBALS['__SALE_PAYLOAD__'])
            ? (string)$GLOBALS['__SALE_PAYLOAD__']
            : (string)file_get_contents('php://input');
        $data = json_decode($rawInput, true);
        if (empty($data) || empty($data['articles'])) {
            $this->status(400)->json(['error' => 'Panier vide ou données invalides']);
            return;
        }

        // ── Contrôle d'accès au point de vente ─────────────────────────
        // Le droit est porté par `utilisateurs.acces_caisse` (migration
        // 2026_11_14_user_caisse_access.sql) : un utilisateur retiré
        // du POS (gouvernante, etc.) ne doit pas pouvoir émettre de
        // facture, même en appelant l'API directement.
        //
        // ⚠️ Les RECHARGES Élec/Eau passent par cette MÊME route
        // (cf. recharges.js) : elles ne sont PAS concernées par le
        // blocage du POS. Le discriminant `providerService` est
        // déjà utilisé plus bas (ligne ~225 : `$isRecharge`) — on
        // s'appuie dessus plutôt que d'inventer un second marqueur.
        $isRecharge = !empty($data['providerService']);
        //
        // ── Politique d'accès aux pages (super_admin) ─────────────────────
        // Cette route est une MUTATION PARTAGÉE : elle sert la caisse ET
        // les recharges. On ne peut donc pas l'autoriser dès qu'une seule
        // page est ouverte : il faut vérifier la page RÉELLEMENT utilisée.
        //
        // Le contexte métier (`providerService`) détermine cette page :
        //   - contexte `caisse`    -> politique de la page « Caisse » ;
        //   - contexte `recharges` -> politique de la page « Recharges ».
        //
        // Un utilisateur autorisé uniquement sur les recharges ne peut donc
        // PAS emprunter le contexte `caisse` pour contourner une restriction.
        $contextPageKey = $isRecharge ? 'recharges' : 'caisse';
        if (!$this->requirePagePolicy($contextPageKey)) {
            return;
        }

        // Le droit individuel `acces_caisse` reste ajouté (il ne concerne
        // que la caisse, pas les recharges).
        if (!$isRecharge && !$this->requireCaisseAccess()) {
            return;
        }

        $saleModel = new Sale();
        $detailModel = new SaleDetail();
        $productModel = new Product();

        // Si pas de client_id, utiliser null (pas de client sélectionné)
        // Pour les recharges, on n'a pas besoin de client dans la table clients
        $clientId = $data['client_id'] ?? null;

        // Logique de négation (cohérent avec le frontend):
        // Si la facture N'est PAS FA ou EA, les quantités et les totaux
        // sont négatifs. Le SQL `stock - :quantite` ajoutera au stock
        // quand :quantite est négatif (ce qui correspond aux avoirs/annulations).
        $typeFacture = $data['type_facture'] ?? 'FV';
        $shouldNegate = $typeFacture !== 'FA' && $typeFacture !== 'EA';

        // ── Pont hôtel : imputation d'un extra à un séjour ─────────────
        // Si la caisse envoie sejour_id, on force invoice_type='EX' (extra
        // hôtelier) et on vérifie que le séjour existe et n'est pas clôturé.
        // On récupère aussi le client_id lié au guest si non fourni.
        // La ligne correspondante dans hotel_extras est créée après l'INSERT
        // de la vente (voir bloc "Pont hôtel — INSERT hotel_extras" plus bas),
        // dans la même transaction pour rester atomique.
        $sejourId = isset($data['sejour_id']) && $data['sejour_id'] !== '' ? (int)$data['sejour_id'] : null;
        $sejourChambreNumero = null; // pour la description human-friendly de l'extra
        if ($sejourId !== null) {
            // ── Accès aux Extras : configuration par boutique ──────
            // Imputer une vente sur un séjour = fonctionnalité « Extras ».
            // L'accès dépend désormais de `shops.acces_extras`, cochée par
            // le super_admin dans /shops (et NON du feature flag API
            // « hotel »). Un client ne peut donc pas créer d'extras
            // en postant directement `sejour_id` si sa boutique n'a
            // pas l'accès : le bouton « Extras » est masqué côté
            // serveur, mais l'API reste le vrai point de contrôle.
            if (!$this->requireShopExtrasAccess()) {
                return;
            }
            $sejour = \App\Core\Database::getInstance()->fetch(
                'SELECT s.id, s.guest_id, s.statut, s.date_arrivee, c.numero AS chambre_numero
                                         FROM hotel_sejours s
                                         INNER JOIN hotel_chambres c ON c.id = s.chambre_id
                                         WHERE s.id = :id',
                [':id' => $sejourId]
            );
            if (!$sejour) {
                $this->status(422)->json(['error' => 'Séjour introuvable']);
                return;
            }
            if (in_array($sejour['statut'], ['termine', 'annule'], true)) {
                $this->status(422)->json(['error' => 'Séjour clôturé — impossible d\'ajouter un extra']);
                return;
            }
            // ── Séjour déjà facturé : la note est close ─────────────
            // Une facture hôtel peut être émise SANS check-out : le
            // séjour reste alors `en_cours` mais sa note est close.
            // Aucun extra ne peut donc plus lui être imputé, sinon
            // le total de la facture déjà émise serait faux.
            // (Le picker de la caisse ne liste plus ces séjours :
            //  HotelExtrasController::enCours().)
            $factureSejour = (new \App\Models\HotelReservation())->factureActive($sejourId);
            if ($factureSejour) {
                $this->status(422)->json([
                    'error'   => 'sejour_deja_facture',
                    'message' => 'Ce séjour est déjà facturé (' . $factureSejour['numero_facture']
                        . ') — impossible d\'ajouter un extra.',
                ]);
                return;
            }
            // Forcer le type EX (extra hôtel) — pas de DGI à émettre (pas
            // d'encaissement, le client paiera au check-out).
            $typeFacture = 'EX';
            $sejourChambreNumero = (string)($sejour['chambre_numero'] ?? '');
            // Si pas de client POS fourni, on remonte au client lié au guest
            // (la facture extra sera imputée au même client que la facture finale)
            if (!$clientId) {
                $guestRow = \App\Core\Database::getInstance()->fetch(
                    'SELECT client_id FROM hotel_guests WHERE id = :gid',
                    [':gid' => (int)$sejour['guest_id']]
                );
                $clientId = $guestRow && !empty($guestRow['client_id']) ? (int)$guestRow['client_id'] : null;
            }
        }

        try {
            $db = \App\Core\Database::getInstance()->getConnection();
            $db->beginTransaction();

            $invoiceNum = $this->genererNumeroFacture();

            // Récupérer les données DGI (si présentes)
            $dgiData = $data['dgi_data'] ?? [];

            // ISF figé sur la vente : c'est la clé de recherche de la facture
            // auprès de la DGI. On conserve exactement l'ISF utilisé lors de
            // l'enregistrement DGI, sinon la facture devient introuvable.
            $shopId = $this->getShopId();

            // 1. ISF envoyé par le client (STORE_INFO.isf) : c'est celui utilisé
            //    pour l'enregistrement DGI, donc la clé de recherche fiable.
            // 2. ISF renvoyé par la DGI en repli.
            $storeIsf = trim((string)($data['store_isf'] ?? ''));
            if ($storeIsf === '') {
                $storeIsf = trim((string)($dgiData['isf'] ?? ''));
            }

            // 3. Repli serveur : boutique rattachée, puis société (super_admin)
            if ($storeIsf === '') {
                $shop = $shopId ? (new \App\Models\Shop())->findById($shopId) : null;
                $storeIsf = trim((string)($shop['isf'] ?? ''));
            }
            if ($storeIsf === '') {
                $companyInfo = (new \App\Models\CompanyInfo())->get();
                $storeIsf = trim((string)($companyInfo['isf'] ?? ''));
            }

            // ── Statut de synchronisation DGI ───────────────────────────────
            // Quand la DGI est indisponible, OSAT renvoie un fallback (la
            // réponse a la forme d'une facture "non assujettie") et signale un
            // cas d'update via `store_homologation = 2`. OSAT met alors la
            // demande en attente de son côté et reviendra nous chercher la
            // mise à jour (POST /api/dgi/update).
            //
            // On mémorise dès maintenant :
            //   - la clé DGI (invoice_number) EXACTEMENT envoyée à OSAT, pour
            //     pouvoir retrouver la vente plus tard (cf. la divergence
            //     possible avec numero_facture, regénéré côté serveur) ;
            //   - le statut, pour lister les factures à resynchroniser.
            $dgiService = new \App\Services\DgiSyncService();

            $homologation = false;
            if ($shopId) {
                $shopRow = (new \App\Models\Shop())->findById($shopId);
                $homologation = (bool)($shopRow['homologation'] ?? false);
            }

            $dgiStatus = $dgiService->resolveInitialStatus(
                is_array($dgiData) ? $dgiData : [],
                $typeFacture,
                $homologation
            );

            // La clé DGI est celle qu'OSAT a mémorisée : on la fige. Le front
            // la transmet dans dgi_data.dgi_invoice_number ; en son absence
            // on retombe sur le numéro de facture du serveur.
            $dgiInvoiceNumber = trim((string)($dgiData['dgi_invoice_number'] ?? ''));
            if ($dgiInvoiceNumber === '') {
                $dgiInvoiceNumber = trim((string)($dgiData['invoice_number'] ?? ''));
            }
            if ($dgiInvoiceNumber === '') {
                $dgiInvoiceNumber = $invoiceNum;
            }

            // ── Brouillon de panier (traçabilité) ───────────────────────
            // Si la vente provient d'un brouillon restauré, on mémorise son
            // ID pour pouvoir remonter du brouillon vers la facture.
            // ⚠️ Ce n'est qu'une TRAÇABILITÉ : le brouillon ne modifie
            //    aucune règle de facturation (stock, TVA, DGI). Un brouillon
            //    inconnu ou d'une autre boutique est IGNORÉ (pas d'erreur) :
            //    la vente doit aboutir dans tous les cas.
            $brouillonId = isset($data['brouillon_id']) ? (int)$data['brouillon_id'] : 0;
            if ($brouillonId > 0) {
                $brouillon = (new \App\Models\CaisseBrouillon())->findById($brouillonId, $shopId);
                if (!$brouillon) {
                    $brouillonId = 0;
                }
            } else {
                $brouillonId = 0;
            }

            // ── Montants : la DGI fait foi ────────────────────────────────
            // Les totaux reçus du front sont une APPROXIMATION locale
            // (prix × quantité + TS + TVA recalculés dans le navigateur).
            // Après validation DGI, c'est l'API qui détient les montants
            // réels de la facture :
            //     total         = data.total
            //     tva           = data.vtotal
            //     sous_total_ht = total - vtotal
            // On aligne donc la vente sur la réponse DGI (cf.
            // DgiAmountsService).
            //
            // ⚠️ Si la DGI n'a rien renvoyé d'exploitable (fallback « non
            // assujettie » quand la DGI est hors service, boutique non
            // homologuée, extra hôtel sans facture fiscale…), on CONSERVE
            // les montants du front : on ne remplace jamais une donnée
            // comptable par un zéro. Dans ce cas, la vente est marquée
            // 'pending' et les montants DGI seront appliqués plus tard par
            // la relève (cf. DgiSyncService::applyDgiData).
            $amounts = (new \App\Services\DgiAmountsService())->apply(
                [
                    'sous_total_ht' => (float)($data['sous_total_ht'] ?? 0),
                    'tva'           => (float)($data['tva'] ?? 0),
                    'total'         => (float)($data['total'] ?? 0),
                ],
                is_array($dgiData) ? $dgiData : [],
                $typeFacture
            );

            $saleSousTotalHt = $amounts['sous_total_ht'];
            $saleTva         = $amounts['tva'];
            $saleTotal       = $amounts['total'];

            // ── Fidélité : points utilisés ────────────────────────────────
            // Le client peut régler une partie de sa facture avec ses points.
            //
            // ⚠️ Les points n'entrent PAS dans les montants de la vente :
            //    `sous_total_ht`, `tva` et `total` restent ceux de la DGI. La
            //    remise en points est un MODE DE RÈGLEMENT (comme Mobile
            //    Money), pas une remise commerciale : le total facturé ne
            //    change pas.
            //
            //    On lit les points dans `payments` (le champ que la caisse
            //    envoie déjà) : c'est la source unique, et `Σ payments ==
            //    total` reste vrai.
            //
            // ⚠️ Le mode `FIDELITE` n'est PAS envoyé à la DGI : les modes de
            //    paiement DGI sont un enum fermé et le rapport Z vérifie
            //    `Σ paiements == TTC`. La remise en points est tracée
            //    uniquement côté POS.
            $fidelite = new Fidelite();
            $fideliteService = new FideliteService();
            $fideliteParams = $fidelite->getParametres();

            $pointsDemandes = 0;
            $valeurPointsFc = 0.0;
            $recharges = $isRecharge ? 1 : 0;

            if (!empty($data['payments']) && is_array($data['payments'])) {
                foreach ($data['payments'] as $payment) {
                    if (strtoupper((string)($payment['type'] ?? '')) === 'FIDELITE') {
                        $pointsDemandes = (int) ($payment['points'] ?? 0);
                        $valeurPointsFc = (float) ($payment['amount'] ?? 0);
                        break;
                    }
                }
            }

            // Le serveur ne fait PAS confiance au front : il recalcule tout
            // (solde réel, plafond, taux) et refuse si la demande est
            // incohérente avec ce qu'il autorise.
            $fideliteExigible = $fideliteParams['actif']
                && $clientId
                && $pointsDemandes > 0
                && !$recharges
                && $sejourId === null
                && $typeFacture !== 'EX';

            $pointsUtilises = 0;
            $compteFidelite = null;
            // HT de COMMERCE : le HT de la facture moins la Taxe Spécifique
            // (qui est une taxe collectée pour l'État, pas du commerce). La TS
            // est unitaire par ligne, cf. la formule existante dans
            // Report::tsTotaleSql(). On la calcule sur le PAYLOAD (la source
            // des lignes de détail : le backend snapshotte ces valeurs).
            $htCommerce = (float) $saleSousTotalHt - $this->tsTotaleArticles($data['articles']);

            if ($fideliteExigible) {
                $compteFidelite = $fidelite->getOrCreateCompte((int) $clientId);
                $solde = (int) $compteFidelite['solde_points'];

                $calcul = $fideliteService->calculerUtilisation([
                    'solde'           => $solde,
                    'ht'              => $htCommerce,
                    'points_demandes' => $pointsDemandes,
                    'seuil'           => $fideliteParams['seuil'],
                    'valeur_point'    => $fideliteParams['valeur_point'],
                    'plafond_pct'     => $fideliteParams['plafond_pct'],
                ]);

                // Si le front demande plus que le serveur n'accorde, on
                // refuse la vente : encaisser moins que le TTC facturé
                // laisserait un ticket faux.
                if ($calcul['points_utilises'] !== $pointsDemandes) {
                    $db->rollBack();
                    $this->status(422)->json([
                        'error'   => 'fidelite_incoherente',
                        'message' => 'Utilisation de points refusee : maximum autorise '
                            . $calcul['points_max'] . ' points (solde : ' . $solde . ').',
                        'points_max' => $calcul['points_max'],
                    ]);
                    return;
                }

                $pointsUtilises = (int) $calcul['points_utilises'];
                $valeurPointsFc = (float) $calcul['valeur_fc'];
            }

            $saleId = $saleModel->create([
                'numero_facture' => $invoiceNum,
                'invoice_type'   => $typeFacture,
                'client_id'      => $clientId,
                'sejour_id'      => $sejourId,
                'sous_total_ht'  => $saleSousTotalHt,
                'tva'            => $saleTva,
                'total'          => $saleTotal,
                'points_utilises' => $pointsUtilises,
                'valeur_points_fc' => $valeurPointsFc,
                'payments'       => $data['payments'] ?? null,
                'vendeur_id'     => $_SESSION['user_id'],
                'shop_id'        => $shopId,
                'store_isf'      => $storeIsf !== '' ? $storeIsf : null,
                'date'           => date('Y-m-d H:i:s'),
                'dateDGI'        => $dgiData['dateDGI'] ?? null,
                'qrCode'         => $dgiData['qrCode'] ?? null,
                'codeDEFDGI'     => $dgiData['codeDEFDGI'] ?? null,
                'counters'       => $dgiData['counters'] ?? null,
                'nim'            => $dgiData['nim'] ?? null,
                'comment'        => $dgiData['comment'] ?? null,
                'service'        => $data['providerService'] ?? null,
                'dgi_invoice_number' => $dgiInvoiceNumber,
                'dgi_status'     => $dgiStatus,
                'brouillon_id'   => $brouillonId > 0 ? $brouillonId : null,
            ]);

            // Si providerService existe (recharges), ne pas enregistrer dans details_vente
            // ⚠️ `$isRecharge` est déjà calculé plus haut (garde d'accès POS) :
            // on ne le redéfinit pas ici pour garder une source de vérité unique.

            // ── Produits vendus (pour le rafraîchissement ciblé) ─────────────
            // La caisse ne recharge plus TOUT son catalogue après une vente
            // (25 requêtes / 24 Mo / ~10 s à 50 000 produits, mesuré) : le
            // serveur lui renvoie l'état de stock des SEULS produits vendus,
            // et elle met son catalogue à jour en place.
            //
            // ⚠️ Les RECHARGES ne touchent pas au stock produits : pour
            // elles, la liste reste VIDE (cf. §1.4 du plan).
            $produitsVendus = [];

            if (!$isRecharge) {
                foreach ($data['articles'] as $item) {
                    $produitId = $item['produit_id'] ?? 0;
                    $quantite = $item['quantite'] ?? 0;

                    // Vérifier le stock uniquement pour les ventes positives
                    // (pour les avoirs/annulations avec quantité négative, on ne vérifie pas)
                    $batchModel = new ProductBatch();

                    // On charge TOUJOURS le produit : il porte le groupe de
                    // taxation (tax_rate / tax_etiquette) qu'on fige dans la
                    // ligne de détail. Sans cela, la ligne aurait un taux à 0
                    // et le rapport « Par groupe de taxation » l'afficherait
                    // sans taxe. (Le produit est aussi nécessaire pour les
                    // avoirs, où le stock n'est pas vérifié.)
                    $product = $productModel->findById($produitId);
                    if (!$product) {
                        $db->rollBack();
                        $this->status(400)->json(['error' => 'Produit introuvable: ' . $item['produit_id']]);
                        return;
                    }

                    /*
                     * ⚠️ GARDE DE BOUTIQUE (correction R9, migration
                     *    2026_12_05).
                     *
                     *    Le code-barres n'est plus unique globalement : le
                     *    scanner est scopé, mais le PANIER et l'API de vente
                     *    acceptent un `produit_id` arbitraire. Sans cette
                     *    garde, un caissier de la boutique A peut faire
                     *    vendre le produit de la boutique B — la vente est
                     *    enregistrée chez A, mais le STOCK décrémenté est
                     *    celui de B. Erreur de vente silencieuse.
                     *
                     *    Le super_admin (aucune boutique de session) n'est
                     *    pas contraint : il agit pour le compte d'une
                     *    boutique qu'il choisit au moment de la vente.
                     */
                    $sessionShopId = $this->getShopId();
                    if ($sessionShopId) {
                        $productShopId = (int)($product['shop_id'] ?? 0);
                        if ($productShopId !== (int)$sessionShopId) {
                            $db->rollBack();
                            $this->status(400)->json([
                                'error' => 'Produit d\'une autre boutique : vente refusée (' .
                                    ($product['nom'] ?? $item['produit_id']) . ')',
                            ]);
                            return;
                        }
                    }

                    // On retient les ids vendus : leur stock sera relu en
                    // un seul SELECT après le commit (cf. plus bas).
                    $produitsVendus[(int)$produitId] = (int)$produitId;

                    if ($quantite > 0) {
                        if (!$batchModel->hasEnoughStock($produitId, $quantite)) {
                            $db->rollBack();
                            $this->status(400)->json([
                                'error' => 'Stock insuffisant pour le produit: ' . ($product['nom'] ?? $item['produit_id']),
                            ]);
                            return;
                        }
                    }

                    // Mettre à jour le stock par lots (FIFO) pour les ventes positives,
                    // restaurer le stock pour les avoirs/annulations (quantité négative)
                    if ($quantite > 0) {
                        $deductSuccess = $batchModel->deductStock($produitId, $quantite);
                        if (!$deductSuccess) {
                            $db->rollBack();
                            $this->status(400)->json([
                                'error' => 'Erreur lors de la deduction du stock pour: ' . ($product['nom'] ?? $item['produit_id']),
                            ]);
                            return;
                        }
                    } else {
                        $batchModel->restoreStock($produitId, -$quantite);
                    }

                    // Vérifier si le stock passe sous le minimum → notification
                    if ($quantite > 0) {
                        $updatedProduct = $productModel->findById($produitId);
                        if ($updatedProduct && $updatedProduct['stock'] <= ($updatedProduct['stock_minimum'] ?? 0)) {
                            $this->notifyShopAdmins(
                                $this->getShopId(),
                                'stock_low',
                                'Stock faible : ' . $updatedProduct['nom'],
                                "Le produit \"{$updatedProduct['nom']}\" n'a plus que {$updatedProduct['stock']} unités (minimum: {$updatedProduct['stock_minimum']})",
                                '/produits'
                            );
                        }
                    }

                    // Créer le détail avec la quantité (négative ou positive selon le type)
                    $detailModel->create([
                        'vente_id'   => $saleId,
                        'produit_id' => $produitId,
                        'quantite'   => $quantite,
                        'prix'       => $item['prix'],
                        'remise_type' => $item['remise_type'] ?? '%',
                        'remise_value' => $item['remise_value'] ?? 0,
                        'taxe_specifique_type' => $item['taxe_specifique_type'] ?? '%',
                        'taxe_specifique_value' => $item['taxe_specifique_value'] ?? 0,
                        // Snapshot du groupe de taxation (migration
                        // 2026_11_06) : sans lui, le rapport « Par
                        // groupe de taxation » ne pouvait pas
                        // retrouver le taux du produit (le
                        // produit peut être re-taxé après coup,
                        // la facture émise ne doit pas changer).
                        'tax_rate'      => (float)($product['tax_rate'] ?? 0),
                        'tax_etiquette' => (string)($product['tax_etiquette'] ?? ''),
                        'tax_groupe'    => (string)($product['tax_groupe'] ?? ''),
                    ]);
                }
            }

            // ── Pont hôtel — INSERT hotel_extras ─────────────────────────────
            // Si la vente a été rattachée à un séjour (invoice_type='EX'), on crée
            // ici la ligne correspondante dans hotel_extras. C'est ce qui permet
            // à la fiche séjour et à la facturation hôtel d'agréger le montant de
            // cet extra. On reste dans la même transaction pour que tout soit
            // atomique : si l'INSERT échoue, on rollback la vente aussi.
            if ($sejourId !== null) {
                // Description human-friendly : "Ch. 103 — 2× Coca-Cola, 1× Bière"
                // Si on a un nom de produit via la jointure, on le récupère ;
                // sinon on retombe sur la désignation générique "Produit #X".
                $parts = [];
                foreach ($data['articles'] as $item) {
                    $pid = (int)($item['produit_id'] ?? 0);
                    $qty = (float)($item['quantite'] ?? 0);
                    if ($pid <= 0 || $qty <= 0) {
                        continue;
                    }
                    $nomRow = \App\Core\Database::getInstance()->fetch(
                        'SELECT nom FROM produits WHERE id = :id',
                        [':id' => $pid]
                    );
                    $nom = $nomRow['nom'] ?? ('Produit #' . $pid);
                    $parts[] = sprintf('%s× %s', (int)$qty, $nom);
                }
                $descParts = $parts ?: ['Consommation'];
                $chambreLabel = $sejourChambreNumero !== null && $sejourChambreNumero !== ''
                    ? 'Ch. ' . $sejourChambreNumero . ' — '
                    : '';
                $extraDescription = $chambreLabel . implode(', ', $descParts);

                $stmtExtra = $db->prepare(
                    'INSERT INTO hotel_extras
                                    (sejour_id, vente_id, description, montant, date_consommation, user_id)
                                 VALUES (:sid, :vid, :desc, :montant, NOW(), :uid)'
                );
                $stmtExtra->execute([
                    ':sid'    => $sejourId,
                    ':vid'    => $saleId,
                    ':desc'   => $extraDescription,
                    // Le montant HT de l'extra correspond au total de la vente
                    // (pas le TTC : c'est ce qui agrège proprement dans la note).
                    // On utilise la valeur absolue pour rester compatible avec
                    // d'éventuelles négations futures (avoirs d'extra).
                    // ⚠️ $saleTotal = montant RÉELLEMENT enregistré (celui de
                    // la DGI quand elle a répondu, celui du front sinon).
                    ':montant' => abs((float)$saleTotal),
                    ':uid'    => (int)$_SESSION['user_id'],
                ]);
            }

            // ── Fidélité : écritures des mouvements de points ───────────────
            // Tout se passe DANS la transaction de la vente : si l'écriture
            // des points échoue, la vente est annulée avec (et inversement).
            //
            // Deux mouvements possibles sur une même vente :
            //   1. l'UTILISATION (points consommés par le client) ;
            //   2. le GAIN (points gagnés sur cet achat).
            //
            // ⚠️ L'ordre compte : on UTILISE d'abord, on GAGNE ensuite. Le
            //    solde final est donc `solde - utilisés + gagnés`, ce qui
            //    correspond au cas d'usage (le client paie avec ses points,
            //    et le même achat lui en rapporte de nouveaux).
            //
            // ⚠️ EXCLUSIONS VOLONTAIRES (cf. docs/FIDELITE_CALCULS.md §7) :
            //   - HOTEL : la facture hôtel est écrite par
            //     `HotelFactureController` via `Sale::create()` DIRECTEMENT
            //     (jamais par ce contrôleur) → elle ne passe pas ici et ne
            //     gagne donc aucun point. C'est voulu : une nuit vaut
            //     50 000 Fc et le régime TVA B fausse la base de calcul.
            //   - RECHARGES : ce ne sont pas des achats de goods (anti
            //     gift-card farming). `$isRecharge` filtre déjà l'accès à
            //     la page ; ici on filtre l'octroi de points.
            //   - EXTRA HOTEL (invoice_type='EX') : même raison que l'hôtel.
            if ($clientId && $fideliteParams['actif'] && !$recharges && $sejourId === null) {
                $compteFidelite = $fidelite->getOrCreateCompte((int) $clientId);
                $compteId = (int) $compteFidelite['id'];

                if ($compteId > 0) {
                    $soldeCourant = (int) $compteFidelite['solde_points'];

                    // ── 1. UTILISATION ───────────────────────────────────────
                    // Check-and-set atomique : `WHERE solde_points >= :plancher`
                    // est évalué par MySQL au moment de l'UPDATE. Deux
                    // caisses qui dépensent le même solde en même temps ne
                    // peuvent pas passer toutes les deux.
                    if ($pointsUtilises > 0) {
                        $applique = $fidelite->updateSolde(
                            $compteId,
                            -$pointsUtilises,
                            'utilise',
                            false,
                            $pointsUtilises
                        );

                        if (!$applique) {
                            $db->rollBack();
                            $this->status(422)->json([
                                'error'   => 'solde_points_insuffisant',
                                'message' => 'Solde de points insuffisant : la vente est refusee.',
                            ]);
                            return;
                        }

                        $soldeCourant -= $pointsUtilises;

                        $fidelite->ajouterMouvement([
                            'compte_id'          => $compteId,
                            'client_id'          => (int) $clientId,
                            'vente_id'           => (int) $saleId,
                            'type'               => 'utilisation',
                            'points'             => -$pointsUtilises,
                            'solde_apres'        => $soldeCourant,
                            'valeur_unitaire_fc' => $fideliteParams['valeur_point'],
                            'valeur_fc'          => $valeurPointsFc,
                            'motif'              => 'Utilisation en caisse',
                            'user_id'            => (int) $_SESSION['user_id'],
                            'shop_id'            => $shopId,
                        ]);
                    }

                    // ── 2. GAIN sur cet achat ────────────────────────────────
                    // Le gain est calculé sur le HT de COMMERCE (HT de la
                    // facture − Taxe Spécifique) et arrondi VERS LE BAS.
                    // Sur un avoir (FA/EA), il est NEGATIF.
                    $estAvoir = $fideliteService->estAvoir($typeFacture);
                    $gain = $fideliteService->pointsGagnes(
                        $htCommerce,
                        $fideliteParams['seuil'],
                        $estAvoir
                    );

                    if ($gain !== 0) {
                        $fidelite->updateSolde($compteId, $gain, 'gagne', $gain < 0);
                        $soldeCourant += $gain;

                        $fidelite->ajouterMouvement([
                            'compte_id'          => $compteId,
                            'client_id'          => (int) $clientId,
                            'vente_id'           => (int) $saleId,
                            'type'               => 'gain',
                            'points'             => $gain,
                            'solde_apres'        => $soldeCourant,
                            'valeur_unitaire_fc' => $fideliteParams['valeur_point'],
                            'valeur_fc'          => round(abs($gain) * $fideliteParams['valeur_point'], 2),
                            'motif'              => $estAvoir ? 'Avoir (retrait des points)' : 'Achat',
                            'user_id'            => (int) $_SESSION['user_id'],
                            'shop_id'            => $shopId,
                        ]);
                    }

                    // ── 3. Validité du solde ─────────────────────────────────
                    // Un achat REPOUSSE la date d'expiration du client :
                    // ses points « en cours d'utilisation » n'expirent pas
                    // pendant qu'il achète. C'est ce qui rend la règle
                    // d'expiration acceptable par le client.
                    //
                    // ⚠️ L'appel se fait APRÈS les mouvements : la date de
                    //    référence est le dernier mouvement (celui qu'on vient
                    //    d'écrire).
                    $fidelite->prolongerExpiration($compteId);
                }
            }

            $db->commit();

            // ── Brouillon → converti en facture ───────────────
            // On marque le brouillon APRÈS le commit : si la
            // transaction avait été annulée, le brouillon
            // resterait 'ouvert' et donc reprenable.
            // ⚠️ Un brouillon 'converti' n'est jamais purgé
            // (cf. CaisseBrouillon::PURGE_JOURS) : c'est la
            // trace du panier d'origine de la facture.
            if ($brouillonId > 0) {
                try {
                    (new \App\Models\CaisseBrouillon())->markConverted($brouillonId, (int)$saleId);
                } catch (\Exception $e) {
                    error_log('[caisse-brouillons] markConverted error: ' . $e->getMessage());
                }
            }

            $this->logAudit('create', 'vente', $saleId, [
                'numero_facture' => $invoiceNum,
                // Montant réellement enregistré (source DGI si la
                // DGI a répondu, sinon celui du front).
                'total' => $saleTotal,
                'type_facture' => $typeFacture,
                'sejour_id' => $sejourId,
                'brouillon_id' => $brouillonId > 0 ? $brouillonId : null,
            ]);

            // ── Rafraîchissement ciblé du catalogue (caisse) ───────────────
            // On renvoie l'état de stock des SEULS produits vendus, relu
            // en UN SEUL SELECT sur les colonnes dénormalisées.
            //
            // ⚠️ C'est fait APRÈS le commit() : c'est à ce moment que
            // `recalculateProductStock()` a fini de mettre `produits.stock`
            // et `produits.available_stock` à jour. Avant le commit, le
            // snapshot exposerait un état incohérent.
            //
            // Le client s'en sert pour mettre son catalogue à jour EN PLACE
            // (cf. `refreshStockInMemory()` dans app.js) au lieu de
            // retélécharger tout le catalogue.
            $produitsModifies = [];
            if (!empty($produitsVendus)) {
                try {
                    $snapshot = $productModel->getStockSnapshotForProducts(array_values($produitsVendus));
                    // On renvoie une LISTE (et non une map indexée par id) :
                    // c'est ce que le client parcourt.
                    $produitsModifies = array_values($snapshot);
                } catch (\Throwable $e) {
                    // Un échec ici ne doit JAMAIS faire échouer la vente :
                    // la facture est émise, le stock est déduit. Le client
                    // marquera son catalogue comme « à relire ».
                    error_log('[SaleController] getStockSnapshotForProducts error: ' . $e->getMessage());
                    $produitsModifies = [];
                }
            }

            $this->json([
                'success' => true,
                'numero_facture' => $invoiceNum,
                'vente_id' => $saleId,
                'type_facture' => $typeFacture,
                'should_negate' => $shouldNegate,
                // Champs spécifiques au pont hôtel (null si pas d'imputation)
                'sejour_id' => $sejourId,
                'extra_imputed' => $sejourId !== null,
                // État de stock des produits vendus — permet à la caisse de
                // rafraîchir son catalogue CIBLÉ après la vente.
                // Vide pour les recharges (elles ne touchent pas au stock).
                'produits_modifies' => $produitsModifies,
            ]);
        } catch (\Exception $e) {
            $db->rollBack();
            $this->status(500)->json(['error' => 'Erreur lors de la vente: ' . $e->getMessage()]);
        }
    }

    public function delete($id)
    {
        if (!$this->requireAdmin()) {
            return;
        }

        if (!$id) {
            $this->status(400)->json(['error' => 'ID de vente manquant']);
            return;
        }

        $saleModel   = new Sale();
        $productModel = new Product();
        $detailModel = new SaleDetail();

        try {
            $db = \App\Core\Database::getInstance()->getConnection();
            $db->beginTransaction();

            // Vérifier si la vente existe
            $sale = $saleModel->exist($id);
            if (!$sale) {
                $db->rollBack();
                $this->status(404)->json(['error' => 'Vente inexistante']);
                return;
            }

            // Vérifier que la vente appartient à la boutique (sauf super_admin)
            if (!$this->isSuperAdmin() && $sale['shop_id'] != $this->getShopId()) {
                $db->rollBack();
                $this->status(403)->json(['error' => 'Cette vente ne fait pas partie de votre boutique']);
                return;
            }

            // Restaurer le stock avant suppression (via lots FIFO)
            $batchModel = new ProductBatch();
            $details = $detailModel->getBySaleId($id);
            foreach ($details as $detail) {
                $batchModel->restoreStock($detail['produit_id'], $detail['quantite']);
            }

            // ── Fidélité : annulation des mouvements de points ──────────────
            // Si on supprime la vente sans annuler les points, le client
            // pourrait récupérer son stock ET garder ses points.
            //
            // Deux mouvements compensatoires (append-only, on n'efface
            // jamais l'historique) :
            //   - annulation_utilisation : +points consommés (restitués) ;
            //   - annulation_gain        : −points gagnés (retirés).
            $fidelite = new Fidelite();
            $mouvements = $fidelite->getMouvementsParVente((int) $id);

            if ($mouvements) {
                $compteId = (int) ($mouvements[0]['compte_id'] ?? 0);

                if ($compteId > 0) {
                    $compte = $fidelite->getCompte(
                        (int) ($mouvements[0]['client_id'] ?? 0)
                    );
                    $soldeCourant = (int) ($compte['solde_points'] ?? 0);
                    $valeurPoint = (float) ($mouvements[0]['valeur_unitaire_fc'] ?? 0);

                    foreach ($mouvements as $mouvement) {
                        $points = (int) $mouvement['points'];
                        if ($points === 0) {
                            continue;
                        }

                        // On inverse le signe du mouvement d'origine.
                        $inverse = -$points;

                        if ($points < 0) {
                            // C'était une UTILISATION : on restitue les points.
                            // Le solde augmente : pas de plancher necessaire.
                            // ⚠️ On NE touche pas a `total_utilise` : le compteur
                            //    des points consommes reflects la consommation
                            //    reelle, pas son annulation.
                            $type = 'annulation_utilisation';
                            $fidelite->updateSolde($compteId, $inverse);
                        } else {
                            // C'était un GAIN : on retire les points gagnes.
                            // ⚠️ Le solde peut etre plus bas que les points a
                            //    retirer (le client a pu les consommer entre-temps) :
                            //    on ne descend JAMAIS sous 0. La condition
                            //    `solde_points + :delta >= 0` du modele le garantit.
                            $type = 'annulation_gain';
                            $fidelite->updateSolde($compteId, $inverse, null, true);
                        }

                        $soldeCourant += $inverse;
                        if ($soldeCourant < 0) {
                            $soldeCourant = 0;
                        }

                        $fidelite->ajouterMouvement([
                            'compte_id'          => $compteId,
                            'client_id'          => (int) $mouvement['client_id'],
                            'vente_id'           => (int) $id,
                            'type'               => $type,
                            'points'             => $inverse,
                            'solde_apres'        => $soldeCourant,
                            'valeur_unitaire_fc' => $valeurPoint,
                            'valeur_fc'          => round(abs($inverse) * $valeurPoint, 2),
                            'motif'              => 'Annulation de la vente #' . ($sale['numero_facture'] ?? ''),
                            'user_id'            => (int) ($_SESSION['user_id'] ?? 0),
                            'shop_id'            => $sale['shop_id'] ?? null,
                        ]);
                    }
                }
            }

            // Supprimer la vente (les détails sont supprimés en cascade)
            $db->prepare('DELETE FROM ventes WHERE id = ?')->execute([$id]);

            $db->commit();

            $this->logAudit('delete', 'vente', $id, [
                'numero_facture' => $sale['numero_facture'],
                'total' => $sale['total'],
            ]);

            // Notification action suspecte
            $this->notifySuperAdmins(
                'suspicious_action',
                'Suppression de vente',
                "La vente #{$sale['numero_facture']} (total: {$sale['total']}) a été supprimée par " . ($_SESSION['nom_complet'] ?? 'inconnu'),
                '/historique'
            );

            $this->json(['success' => true, 'message' => 'Vente supprimée avec succès (stock restauré)']);
        } catch (\Exception $e) {
            $db->rollBack();
            $this->status(500)->json(['error' => 'Erreur lors de la suppression: ' . $e->getMessage()]);
        }
    }

    public function details($params)
    {
        if (!$this->requireAuth()) {
            return;
        }

        $id = $params['id'] ?? null;

        if (!$id) {
            $this->status(400)->json(['error' => 'ID manquant']);
            return;
        }

        $saleModel = new Sale();
        $detailModel = new SaleDetail();

        $sale = $saleModel->exist($id);
        if (!$sale) {
            $this->status(404)->json(['error' => 'Vente inexistante']);
            return;
        }

        $details = $detailModel->getBySaleId($id);

        $this->json([
            'sale' => $sale,
            'details' => $details,
        ]);
    }

    public function nextInvoice()
    {
        if (!$this->requireAuth()) {
            return;
        }

        $invoiceNum = $this->genererNumeroFacture();
        $this->json(['invoice_number' => $invoiceNum]);
    }

    // ── Archives ─────────────────────────────────────────────────

    public function archives()
    {
        if (!$this->requireAdmin()) {
            return;
        }

        $shopId = $this->isSuperAdmin() ? ($_GET['shop_id'] ?? null) : $this->getShopId();
        $saleModel = new Sale();
        $archives = $saleModel->searchArchive($shopId, 100, 0);

        $this->json(['data' => $archives]);
    }

    // ── Rapport de clôture ──────────────────────────────────────

    public function cloture()
    {
        if (!$this->requireAdmin()) {
            return;
        }

        $date = $_GET['date'] ?? date('Y-m-d');
        $shopId = $this->isSuperAdmin() ? ($_GET['shop_id'] ?? null) : $this->getShopId();

        $db = \App\Core\Database::getInstance();

        $where = 'WHERE DATE(v.date) = ?';
        $params = [$date];
        if ($shopId) {
            $where .= ' AND v.shop_id = ?';
            $params[] = $shopId;
        }

        // Total ventes du jour
        $sql = "SELECT COUNT(*) as nb_ventes, COALESCE(SUM(v.total),0) as total_ventes,
                       COALESCE(SUM(v.tva),0) as total_tva, COALESCE(SUM(v.sous_total_ht),0) as total_ht
                FROM ventes v $where";
        $totals = $db->fetch($sql, $params);

        // Ventes par vendeur
        // LEFT JOIN + COALESCE : `ventes.vendeur_id` peut être NULL si le
        // vendeur a été supprimé (cf. migration
        // 2026_10_25_user_delete_fk_set_null.sql) — la facture est conservée.
        $sql = "SELECT COALESCE(u.nom_complet, '" . \App\Models\User::DELETED_LABEL . "') AS nom_complet,
                       COUNT(*) as nb, COALESCE(SUM(v.total),0) as total
                FROM ventes v LEFT JOIN utilisateurs u ON v.vendeur_id = u.id
                $where GROUP BY v.vendeur_id ORDER BY total DESC";
        $byVendeur = $db->fetchAll($sql, $params);

        // Ventes par méthode de paiement
        $sql = "SELECT v.payments, COUNT(*) as nb, COALESCE(SUM(v.total),0) as total
                FROM ventes v $where GROUP BY v.payments";
        $byPaymentRaw = $db->fetchAll($sql, $params);

        // payments est stocké en JSON (tableau de {type, amount}) : on agrège par type
        $byPayment = [];
        // ⚠️ La remise en points (mode FIDELITE) n'est PAS un encaissement :
        // c'est une monnaie de règlement interne. La compter dans les
        // encaissements ferait croire au manager que la caisse contient
        // 7 600 Fc qu'elle n'a pas (cf. docs/FIDELITE_CALCULS.md).
        $pointsUtilisesTotal = 0.0;
        foreach ($byPaymentRaw as $row) {
            $decoded = json_decode($row['payments'] ?? '[]', true);
            if (is_array($decoded) && count($decoded)) {
                foreach ($decoded as $payment) {
                    $type = strtoupper($payment['type'] ?? $payment['mode'] ?? '');
                    $amount = (float) ($payment['amount'] ?? 0);
                    if (!$type) {
                        continue;
                    }
                    if ($type === 'FIDELITE') {
                        $pointsUtilisesTotal += $amount;
                        continue;
                    }
                    if (!isset($byPayment[$type])) {
                        $byPayment[$type] = ['type' => $type, 'nb' => 0, 'total' => 0];
                    }
                    $byPayment[$type]['nb'] += 1;
                    $byPayment[$type]['total'] += $amount;
                }
            } else {
                $type = strtoupper($row['payments'] ?: 'CASH');
                if ($type === 'FIDELITE') {
                    $pointsUtilisesTotal += (float) $row['total'];
                    continue;
                }
                if (!isset($byPayment[$type])) {
                    $byPayment[$type] = ['type' => $type, 'nb' => 0, 'total' => 0];
                }
                $byPayment[$type]['nb'] += (int)$row['nb'];
                $byPayment[$type]['total'] += (float)$row['total'];
            }
        }
        usort($byPayment, fn($a, $b) => $b['total'] <=> $a['total']);

        // Top 5 produits vendus
        $sql = "SELECT p.nom, SUM(dv.quantite) as qty, SUM(dv.prix * dv.quantite) as revenue
                FROM details_vente dv
                INNER JOIN ventes v ON dv.vente_id = v.id
                LEFT JOIN produits p ON dv.produit_id = p.id
                $where GROUP BY dv.produit_id ORDER BY qty DESC LIMIT 5";
        $topProducts = $db->fetchAll($sql, $params);

        $this->json([
            'date' => $date,
            'shop_id' => $shopId,
            'totals' => $totals,
            'by_vendeur' => $byVendeur,
            'by_payment' => $byPayment,
            // Fidélité : montant réglé en points. Ce n'est PAS de la
            // trésorerie — c'est affiché à part pour que le manager ne
            // croie pas que la caisse ne cuadre pas.
            'points_utilises_total' => $pointsUtilisesTotal,
            'top_products' => $topProducts,
        ]);
    }

    // ── Export CSV des ventes ────────────────────────────────────

    public function exportCsv()
    {
        if (!$this->requireAdmin()) {
            return;
        }

        $from = $_GET['from'] ?? date('Y-m-01');
        $to = $_GET['to'] ?? date('Y-m-d');
        $shopId = $this->isSuperAdmin() ? ($_GET['shop_id'] ?? null) : $this->getShopId();

        $where = 'WHERE DATE(v.date) BETWEEN ? AND ?';
        $params = [$from, $to];
        if ($shopId) {
            $where .= ' AND v.shop_id = ?';
            $params[] = $shopId;
        }

        $db = \App\Core\Database::getInstance();
        // LEFT JOIN + COALESCE : `ventes.vendeur_id` peut être NULL si le
        // vendeur a été supprimé (cf. migration
        // 2026_10_25_user_delete_fk_set_null.sql).
        $sql = "SELECT v.numero_facture, v.date,
                       COALESCE(u.nom_complet, '" . \App\Models\User::DELETED_LABEL . "') as vendeur,
                       c.nom_client as client, v.sous_total_ht, v.tva, v.total, v.payments
                FROM ventes v
                LEFT JOIN utilisateurs u ON v.vendeur_id = u.id
                LEFT JOIN clients c ON v.client_id = c.id
                $where ORDER BY v.date ASC";
        $rows = $db->fetchAll($sql, $params);

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="ventes_' . $from . '_' . $to . '.csv"');

        $out = fopen('php://output', 'w');
        fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF)); // BOM UTF-8
        fputs($out, "sep=;\n"); // Indiquer à Excel d'utiliser le point-virgule comme séparateur

        fputcsv($out, ['N° Facture', 'Date', 'Vendeur', 'Client', 'Sous-total HT', 'TVA', 'Total', 'Paiement'], ';');

        $labels = [
            'ESPECES' => 'Espèces',
            'MOBILEMONEY' => 'Mobile Money',
            'CARTEBANCAIRE' => 'Carte Bancaire',
            'VIREMENT' => 'Virement',
            'CREDIT' => 'Crédit',
            'CHEQUES' => 'Chèques',
            'AUTRE' => 'Autres',
        ];

        foreach ($rows as $r) {
            $payments = json_decode($r['payments'] ?? '[]', true);
            if (!is_array($payments) || empty($payments)) {
                $paymentText = 'Espèces';
            } else {
                $parts = [];
                foreach ($payments as $p) {
                    $type = $p['type'] ?? ($p['mode'] ?? 'ESPECES');
                    $amount = floatval($p['amount'] ?? 0);
                    // Fidélité : la remise en points est marquée comme telle
                    // (elle n'est pas un encaissement).
                    $libelle = strtoupper((string)$type) === 'FIDELITE'
                        ? 'Points fidélité'
                        : ($labels[$type] ?? $type);
                    $parts[] = $libelle . ' : ' . number_format($amount, 2, ',', ' ');
                }
                $paymentText = implode(' | ', $parts);
            }

            fputcsv($out, [
                $r['numero_facture'],
                date('d/m/Y H:i', strtotime($r['date'])),
                $r['vendeur'] ?? '',
                $r['client'] ?? 'Anonyme',
                number_format($r['sous_total_ht'], 2, ',', ' '),
                number_format($r['tva'], 2, ',', ' '),
                number_format($r['total'], 2, ',', ' '),
                $paymentText,
            ], ';');
        }
        fclose($out);
        exit;
    }
}
