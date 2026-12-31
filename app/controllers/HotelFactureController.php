<?php

namespace App\Controllers;

use App\Controllers\Controller;

/**
 * API JSON pour la facturation hôtel.
 *
 * Routes :
 *   GET  /api/hotel/factures/preview?sejour_id=X   → agrège séjour + extras + acomptes
 *   POST /api/hotel/factures                       → émet la facture officielle
 *   GET  /api/hotel/factures/[i:id]                → détail d'une facture émise
 *   GET  /api/hotel/sejours/[i:id]/recu            → reçu imprimable du séjour (check-in)
 *   POST /api/hotel/factures/[i:id]/cancel         → annule (passe statut='annulee')
 *
 * Permissions :
 *   - tous rôles hôtel : GET
 *   - manager + réceptionniste + super_admin/admin : POST, cancel
 *   - gouvernante : lecture seule
 *
 * Notes fiscales :
 *   - Le type de facture est le TYPE FISCAL RÉEL choisi par l'utilisateur
 *     dans le modal « Informations Facture » (FV, EV, FT, FA, EA, ET), whitelisté
 *     côté serveur. Ce n'est plus 'HB' : 'HB' n'existe pas à la DGI et
 *     polluait les regroupements par type de facture des rapports.
 *   - La facture vit dans `ventes` pour réutiliser l'impression / PDF / QR DGI
 *     existants. Le marqueur « c'est une facture hôtel » est porté par
 *     `ventes.est_hotel` (indépendant du type fiscal).
 *   - Le régime TVA est celui de l'hôtellerie (type B) : `tva_montant` reste
 *     à 0 sur les nuitées (TVA non collectée).
 *   - Le contexte hôtelier (nuit(s), extras, acompte) est dans la table
 *     `hotel_factures` qui pointe sur la vente.
 */
class HotelFactureController extends Controller
{
    private function jsonOut($payload, int $status = 200): void
    {
        // ⚠️ PROTECTION DE LA RÉPONSE JSON
        // Avec `display_errors` actif (config PHP de développement), un
        // Warning PHP est imprimé AVANT le JSON → le body n'est plus du JSON
        // valide → le front affiche « Erreur <status> » au lieu de la
        // facture (alors que la facture a bien été créée en base).
        //
        // On purge donc toute sortie parasite déjà produite, et on désactive
        // l'affichage des erreurs pour le reste de la requête.
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        @ini_set('display_errors', '0');

        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($payload, JSON_UNESCAPED_UNICODE);
        exit;
    }

    private function guardRead(): bool
    {
        // Sprint 7 — 2026-10-19 : check API avant check rôle.
        if (!$this->requireFeatureApiAccess('hotel')) return false;
        $appRole   = $_SESSION['role'] ?? '';
        $hotelRole = $_SESSION['hotel_role'] ?? null;
        if ($appRole === 'super_admin') return true;
        if ($appRole === 'admin') return true;
        if (in_array($hotelRole, ['manager', 'receptionniste', 'gouvernante'], true)) return true;
        return false;
    }

    private function guardWrite(): bool
    {
        // Sprint 7 — 2026-10-19 : check API avant check rôle.
        if (!$this->requireFeatureApiAccess('hotel')) return false;
        $appRole   = $_SESSION['role'] ?? '';
        $hotelRole = $_SESSION['hotel_role'] ?? null;
        if ($appRole === 'super_admin') return true;
        if ($appRole === 'admin') return true;
        // La gouvernante n'émet pas de factures
        if (in_array($hotelRole, ['manager', 'receptionniste'], true)) return true;
        return false;
    }

    /**
     * Calcule la taxe spécifique unitaire d'une chambre, alignée sur
     * posCart.calculateSpecificTaxUnit() (cf. app.js ligne ~1015) :
     *   - type 'CDF' : retourne la valeur fixe (par nuitée)
     *   - type '%'   : retourne prix_nuit × (value / 100)
     *   - type/value invalide ou vide : retourne 0 (pas de TS)
     *
     * Utilisée par preview() ET store() pour que les deux vues s'accordent
     * au centime près (le serveur ne fait pas confiance au client, cf. note
     * dans store() sur le recalcul).
     */
    private function computeTaxeSpecifiqueUnit(?string $type, $value, float $prixNuit): float
    {
        $type = (string)$type;
        $val  = (float)$value;
        if (!in_array($type, ['%', 'CDF'], true) || $val <= 0) return 0.0;
        return $type === 'CDF' ? $val : $prixNuit * ($val / 100);
    }

    /**
     * Résout le taux de TVA d'une ligne d'extra à figer sur la facture.
     *
     * Règle (identique à `Report::tauxSql()`) :
     *   - snapshot > 0                        → on garde le taux FIGÉ ;
     *   - snapshot = 0 ET groupe identifié    → ligne réellement exonérée
     *     (groupe A) : on garde 0 ;
     *   - snapshot absent (NULL) ou = 0 sans groupe → on RETOMBE sur le
     *     taux du produit (`$tauxProduit`).
     *
     * ⚠️ Pourquoi ce helper est nécessaire : les colonnes `tax_rate` ont un
     * `DEFAULT 0.00`. La clé existe donc TOUJOURS dans le tableau du résultat
     * SQL, avec la valeur 0 → l'opérateur `??` ne bascule jamais sur le
     * produit. Résultat : un extra d'un produit du Groupe B (16 %) était figé
     * à 0 % (faux exonéré) et sa TVA disparaissait du rapport fiscal.
     *
     * @param float|null $snapshot      Taux déjà figé sur la ligne d'origine
     * @param string|null $etiquette     Étiquette du groupe d'origine
     * @param string|null $groupe        Groupe de taxation d'origine
     * @param float|null $tauxProduit   Taux du produit (repli)
     */
    private function taxRateSnapshot(
        $snapshot,
        $etiquette = null,
        $groupe = null,
        $tauxProduit = null
    ): float {
        $snap = ($snapshot === null || $snapshot === '') ? null : (float)$snapshot;

        if ($snap !== null && $snap > 0) {
            return $snap; // Snapshot exploitable : source de vérité.
        }

        $groupeConnu = (($etiquette !== null && $etiquette !== '') || ($groupe !== null && $groupe !== ''));
        if ($snap !== null && $snap === 0.0 && $groupeConnu) {
            return 0.0; // Exonéré explicite (groupe A) : on garde 0.
        }

        // Pas de snapshot (ou 0 sans groupe) → on retombe sur le produit.
        return (float)($tauxProduit ?? 0);
    }

    /**
     * Résout le numero_facture officiel pour la facture hôtel.
     *
     * ⚠️ MÊME RÈGLE QUE LA CAISSE (2026-12-08) : le numéro n'est plus
     *    « calculé » par un MAX()+1 (course entre deux caisses), il est
     *    RÉSERVÉ de façon atomique.
     *
     *    Ordre de priorité (identique à `SaleController::resoudreNumeroFacture`) :
     *      1. la clé DGI (`dgi_data.dgi_invoice_number`) — c'est celle que
     *         l'AUTORITÉ a mémorisée, elle fait foi ;
     *      2. le numéro transmis par le client (`numero_facture`) — accepté
     *         seulement s'il est valide (format + année + inexistence) ;
     *      3. réservation d'un nouveau numéro.
     *
     *    ⇒ `ventes.numero_facture` et `ventes.dgi_invoice_number` sont
     *      IDENTIQUES : la facture hôtel porte la même clé que celle
     *      déclarée à la DGI.
     *
     *    C'est important pour l'export comptable et les exports DGI
     *    multi-boutique : la facture hôtel est une vente comme une autre
     *    dans `ventes`, et elle partage le compteur annuel officiel.
     *
     * @param array $input Payload de la facture hôtel.
     */
    private function generateNumeroFacture(array $input = []): string
    {
        $sequence = new \App\Models\FactureSequence();

        $dgiData = isset($input['dgi_data']) && is_array($input['dgi_data'])
            ? $input['dgi_data']
            : [];

        // ── 1. La clé DGI : elle prime sur tout le reste ────────────────
        $cleDgi = trim((string)($dgiData['dgi_invoice_number'] ?? ''));
        if ($cleDgi === '') {
            $cleDgi = trim((string)($dgiData['invoice_number'] ?? ''));
        }

        if ($cleDgi !== '') {
            // ⚠️ CONFLIT DE CLÉ DGI — À TESTER EN PREMIER (2026-12-12).
            //
            //    La clé DGI est la clé que l'AUTORITÉ FISCALE a mémorisée :
            //    deux ventes qui la portent sont introuvables l'une de
            //    l'autre, et l'index UNIQUE `uk_ventes_dgi_invoice_number`
            //    la refuse (erreur 1062). On ne peut ni la changer (la
            //    facture deviendrait introuvable) ni la réutiliser (le
            //    ticket mentirait) : on REFUSE la vente.
            //
            //    ⚠️ ON TESTE LA CLÉ DGI, PAS LE NUMÉRO DE FACTURE.
            //
            //    Une vente peut porter une clé DGI DIFFÉRENTE de son numéro
            //    de facture (divergence historique). Tester `numero_facture`
            //    laissait donc passer le doublon : c'est l'origine de
            //    l'erreur 1062 sur `uk_ventes_dgi_invoice_number`.
            if ($sequence->cleDgiExiste($cleDgi)) {
                error_log('[hotel-fac] conflit : cle DGI deja portee par une autre vente : ' . $cleDgi);
                throw new \App\Exceptions\FactureNumberConflictException($cleDgi);
            }

            if ($sequence->valider($cleDgi)) {
                return $cleDgi;
            }

            // Mal formée mais libre : on ne l'écrit PAS dans
            // `ventes.numero_facture` (qui doit toujours respecter le
            // format `AAAA/xxxxxxxx`). On réserve un numéro conforme : la
            // clé DGI reste dans `dgi_invoice_number` (c'est elle que
            // l'autorité connaît), donc la facture reste trouvable.
            error_log('[hotel-fac] cle DGI mal formee, numero conforme reserve : ' . $cleDgi);

            return $sequence->reserver();
        }

        // ── 2. Le numéro réservé par le client ─────────────────────────
        $numeroPayload = trim((string)($input['numero_facture'] ?? ''));
        if ($numeroPayload !== '') {
            if ($sequence->valider($numeroPayload)) {
                return $numeroPayload;
            }

            error_log('[hotel-fac] numero de facture refuse : ' . $numeroPayload);

            return $sequence->reserver();
        }

        // ── 3. Réservation d'un nouveau numéro ─────────────────────────
        return $sequence->reserver();
    }

    /**
     * GET /api/hotel/factures/preview?sejour_id=X
     * Agrège séjour + extras (ventes.type='EX') + acomptes (hotel_paiements)
     * → renvoie un JSON détaillé pour pré-remplir la page de facturation.
     */
    public function preview(): void
    {
        if (!$this->guardRead()) $this->jsonOut(['success' => false, 'message' => 'Accès refusé'], 403);

        $sejourId = (int)($_GET['sejour_id'] ?? 0);
        if ($sejourId <= 0) $this->jsonOut(['success' => false, 'message' => 'sejour_id requis'], 422);

        // ── Garde-fou global (Sprint 6 — 2026-10-18) ──────────────────────────
        // Toute PDOException (ex: colonne manquante) sortait en page HTML
        // d'erreur fatale PHP (status 200 par défaut sous certains setups),
        // ce qui faisait apparaître "Erreur 200" côté UI. On intercepte ici
        // pour renvoyer un JSON propre avec un status 500 et un message
        // lisible. Le log_error() aide au diagnostic côté serveur.
        try {
            $data = $this->buildPreviewData($sejourId);
        } catch (\Throwable $e) {
            error_log('[hotel-fac preview] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
            $this->jsonOut([
                'success' => false,
                'message' => 'Erreur lors du calcul de la prévisualisation : ' . $e->getMessage(),
            ], 500);
        }
        $this->jsonOut(['success' => true, 'data' => $data]);
    }

    /**
     * GET /api/hotel/sejours/[id]/recu
     *
     * Reçu d'un séjour — agrégat strictement identique à la preview
     * (/api/hotel/factures/preview), mais destiné à l'impression d'un
     * reçu de check-in (pas de facture, pas de DGI, pas d'écriture en base).
     *
     * L'agrégation est Factorisée : buildPreviewData() est réutilisé tel
     * quel → le reçu affiche exactement les mêmes montants que la future
     * facture, sans jamais dupliquer la logique de calcul (cf. AGENT.md :
     * ne jamais réinventer la facturation).
     *
     * Le reçu n'est PAS un document fiscal : aucun numéro de facture n'est
     * généré, aucune ligne n'est insérée dans `ventes` / `hotel_factures`.
     * Il porte un numéro de séjour (`SEJOUR n°X`) à la place.
     */
    public function recu($id): void
    {
        if (!$this->guardRead()) $this->jsonOut(['success' => false, 'message' => 'Accès refusé'], 403);

        $sejourId = is_array($id) ? (int)($id['id'] ?? 0) : (int)$id;
        if ($sejourId <= 0) $this->jsonOut(['success' => false, 'message' => 'Séjour invalide'], 422);

        try {
            $data = $this->buildPreviewData($sejourId);
        } catch (\Throwable $e) {
            error_log('[hotel-fac recu] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
            $this->jsonOut([
                'success' => false,
                'message' => 'Erreur lors de la génération du reçu : ' . $e->getMessage(),
            ], 500);
        }

        // Le reçu reprend les mêmes agrégats que la preview. On ajoute
        // seulement les métadonnées utiles à l'impression :
        //  - `recu_ref`  : référence lisible (SEJOUR n°X) — pas un n° fiscal
        //  - `emitted_at` : horodatage d'émission du reçu
        $data['recu_ref']      = 'SEJOUR n°' . $sejourId;
        $data['emitted_at']    = date('Y-m-d H:i:s');
        $data['existing_facture'] = $data['existing_facture'] ?? null;

        $this->jsonOut(['success' => true, 'data' => $data]);
    }

    /**
     * Construit le payload de prévisualisation pour un séjour donné.
     * Méthode extraite de preview() pour pouvoir l'envelopper dans un
     * try/catch global (cf. note dans preview()) ET pour être réutilisée
     * par l'endpoint "reçu" (cf. recu()).
     *
     * Renvoie le tableau 'data' (sans wrapper success).
     *
     * Throw n'importe quel \Throwable pour les erreurs attendues :
     * PDOException, RuntimeException, etc. Le caller (preview() / recu())
     * traduit en JSON 500 lisible.
     */
    private function buildPreviewData(int $sejourId): array
    {
        $db = \App\Core\Database::getInstance();

        // Séjour + guest + client + chambre
        // La chambre porte sa `taxe_id` (FK vers `taxes`) — la jointure LEFT
        // ramène directement `taxe_taux`, `taxe_etiquette` et `taxe_groupe`
        // sans avoir besoin d'un fetch séparé vers /api/taxes côté front.
        // Cela permet à la page de facturation hôtel d'envoyer à la DGI la
        // valeur du taux B (ex: 16%) directement depuis le `previewData`,
        // dans le champ `tax_b_value` (cf. hotel-facturation.js).
        $sejour = $db->fetch(
            "SELECT s.*,
                    g.id AS guest_id, g.nom AS guest_nom, g.prenom AS guest_prenom,
                    g.telephone AS guest_tel, g.client_id AS guest_client_id,
                    c.id AS chambre_id, c.numero AS chambre_numero, c.type AS chambre_type, c.prix_base AS chambre_prix_base,
                    c.taxe_specifique_type  AS chambre_taxe_specifique_type,
                    c.taxe_specifique_value AS chambre_taxe_specifique_value,
                    c.taxe_id               AS chambre_taxe_id,
                    t.taux                  AS chambre_taxe_taux,
                    t.etiquette             AS chambre_taxe_etiquette,
                    t.groupe_taxe           AS chambre_taxe_groupe,
                    cl.code_client AS client_code, cl.nom_client AS client_nom
             FROM hotel_sejours s
             INNER JOIN hotel_guests   g  ON g.id  = s.guest_id
             INNER JOIN hotel_chambres c  ON c.id  = s.chambre_id
             LEFT  JOIN taxes          t  ON t.id  = c.taxe_id
             LEFT  JOIN clients        cl ON cl.id = g.client_id
             WHERE s.id = :id",
            [':id' => $sejourId]
        );
        if (!$sejour) $this->jsonOut(['success' => false, 'message' => 'Séjour introuvable'], 404);

        // Vérifier qu'une facture non-annulée n'existe pas déjà
        $existing = $db->fetch(
            'SELECT id, vente_id, numero_facture, statut, total_final FROM hotel_factures WHERE sejour_id = :sid',
            [':sid' => $sejourId]
        );

        // Calcul des nuits : nb de nuits entre date_arrivee (jour) et date_depart_prevue (jour)
        $start = new \DateTime(date('Y-m-d', strtotime($sejour['date_arrivee'])));
        $end   = new \DateTime($sejour['date_depart_prevue']);
        if ($end <= $start) {
            // séjour d'un seul jour (départ le même jour)
            $end->modify('+1 day');
        }
        $nbNuits = (int)$start->diff($end)->days;
        $prixParNuit = (float)$sejour['prix_par_nuit'];
        $remisePct   = (float)$sejour['remise_pct'];

        // Taxe spécifique chambre (Sprint 6 — 2026-10-18) : alignée sur le
        // pattern produit (cf. posCart.calculateSpecificTaxUnit). On lit
        // explicitement les colonnes de la chambre liée au séjour — le séjour
        // ne stocke pas la TS car celle-ci est une caractéristique de la
        // chambre (pas du séjour client).
        $tsType  = $sejour['chambre_taxe_specifique_type']  ?? null;
        $tsValue = $sejour['chambre_taxe_specifique_value'] ?? null;
        // Si le SELECT ci-dessus n'a pas ramené les colonnes (jointure plus
        // haut), on retombe sur un fetch direct. En pratique la jointure
        // l'a ramené — c'est juste une sécurité.
        if ($tsType === null || $tsValue === null) {
            $chRow = $db->fetch(
                'SELECT taxe_specifique_type, taxe_specifique_value
                 FROM hotel_chambres WHERE id = :cid',
                [':cid' => (int)$sejour['chambre_id']]
            );
            if ($chRow) {
                $tsType  = $chRow['taxe_specifique_type'];
                $tsValue = $chRow['taxe_specifique_value'];
            }
        }

        $nuits = [];
        $totalNuits = 0.0;
        $totalTaxeSpecifique = 0.0;
        for ($d = clone $start; $d < $end; $d->modify('+1 day')) {
            // TS appliquée par nuitée, sur le prix de la nuit (avant remise)
            $unitTs = $this->computeTaxeSpecifiqueUnit($tsType, $tsValue, $prixParNuit);
            $nuits[] = [
                'date'        => $d->format('Y-m-d'),
                'prix'        => $prixParNuit,
                'ts_unitaire' => round($unitTs, 2),
            ];
            $totalNuits += $prixParNuit;
            $totalTaxeSpecifique += $unitTs;
        }
        $totalTaxeSpecifique = round($totalTaxeSpecifique, 2);
        $remiseNuits = round($totalNuits * $remisePct / 100, 2);
        // La TS ne subit PAS la remise pct du séjour (alignement intentionnel :
        // la remise % est une négociation commerciale sur le prix de la nuit,
        // pas sur les taxes associées — cohérent avec les pratiques hôtelières).
        $totalNuitsApresRemise = round($totalNuits - $remiseNuits, 2);
        // Total séjour = prix nuit net + TS (toutes deux dans `nuits` côté UI).
        $totalNuitsAvecTS = round($totalNuitsApresRemise + $totalTaxeSpecifique, 2);

        // TVA théorique sur la TS (pattern app.js : vatOnSpecificTaxUnit) :
        // = TS_cumulée × tax_rate_chambre / 100.
        // C'est la composante incluse dans `lineHT` envoyé à la DGI (cf. calcul
        // front `buildDgiPayload`). On l'expose ici pour que la preview UI
        // affiche le même total que la payload DGI.
        $chTaxRowPreview = $db->fetch(
            'SELECT t.taux FROM hotel_chambres c
             LEFT JOIN taxes t ON t.id = c.taxe_id
             WHERE c.id = :cid',
            [':cid' => (int)$sejour['chambre_id']]
        );
        $chTaxRatePreview = (float)($chTaxRowPreview['taux'] ?? 0);
        $tvaSurTS = round($totalTaxeSpecifique * $chTaxRatePreview / 100, 2);
        // Total séjour aligné sur le pattern app.js (lineHT) : HT + TS + TVA_sur_TS
        $totalNuitsAvecTSetTVA = round($totalNuitsAvecTS + $tvaSurTS, 2);

        // Extras : on lit DEUX sources pour rester compatible avec les deux flux
        // d'imputation :
        //   1. `ventes` filtrées par sejour_id + invoice_type='EX' (flux historique :
        //      la vente POS passe par SaleController::create qui force EX).
        //   2. `hotel_extras` (flux Sprint 5 — l'extra est créé à la sélection du
        //      séjour dans le picker via POST /api/hotel/sejours/[id]/extras-from-cart,
        //      SANS vente POS. vente_id IS NULL pour ces lignes).
        //
        // Pour la source 2 on regroupe par date pour faire une "card" par jour (à
        // défaut d'une vraie vente). Best-effort : on extrait "Nx Nom" de la
        // description pour retrouver qté/nom côté UI.
        //
        // NOTE — Réparation 2026-10-18 : la requête lisait `p.tax_rate` qui
        // n'existe PAS dans `produits`. Le taux vit dans `taxes.taux` via la
        // FK `produits.taxe_id`. La requête foire avec une PDOException qui
        // n'était pas interceptée → l'UI recevait un status 200 avec page
        // HTML d'erreur PHP → message "Erreur 200" incompréhensible pour
        // l'utilisateur. Voir HotelFactureController::preview() try/catch
        // plus bas pour la protection ajoutée.
        $extrasRows = $db->fetchAll(
            "SELECT v.id AS vente_id, v.date, v.total, v.numero_facture,
                    d.produit_id, d.quantite AS d_quantite, d.prix AS d_prix,
                    d.remise_type AS d_remise_type, d.remise_value AS d_remise_value,
                    d.taxe_specifique_type AS d_ts_type, d.taxe_specifique_value AS d_ts_value,
                    p.nom AS produit_nom,
                    p.code_barres AS produit_code_barres,
                    p.prod_service AS produit_prod_service,
                    t.taux AS produit_tax_rate,
                    t.etiquette AS produit_tax_etiquette
             FROM ventes v
             INNER JOIN details_vente d ON d.vente_id = v.id
             LEFT JOIN produits p ON p.id = d.produit_id
             LEFT JOIN taxes   t ON t.id = p.taxe_id
             WHERE v.sejour_id = :sid AND v.invoice_type = 'EX'
             ORDER BY v.date ASC, d.id ASC",
            [':sid' => $sejourId]
        );
        // Source 2 — hotel_extras créés via le picker "Extras" de la caisse.
        // On récupère les snapshots TS/TVA stockés sur la ligne (Sprint 6 —
        // 2026-10-18) pour pouvoir recalculer HT/TS/TVA sans dépendre d'un
        // parsing fragile de la description. Jointure LEFT sur produits/taxes
        // pour les lignes legacy (produit_id NULL).
        $hotelExtrasRows = $db->fetchAll(
            "SELECT he.id, he.description, he.montant, he.date_consommation, he.vente_id,
                    he.produit_id, he.quantite, he.prix_unitaire,
                    he.remise_type, he.remise_value,
                    he.taxe_specifique_type, he.taxe_specifique_value,
                    he.tax_rate,
                    p.nom AS produit_nom,
                    p.code_barres AS produit_code_barres_db,
                    p.prod_service AS produit_prod_service_db,
                    t.taux AS produit_tax_rate_db,
                    t.etiquette AS produit_tax_etiquette_db
             FROM hotel_extras he
             LEFT JOIN produits p ON p.id = he.produit_id
             LEFT JOIN taxes   t ON t.id = p.taxe_id
             WHERE he.sejour_id = :sid
             ORDER BY he.date_consommation ASC, he.id ASC",
            [':sid' => $sejourId]
        );
        // Regroupement côté PHP par vente, pour préserver l'ordre chronologique
        // et donner à l'UI une structure facile à rendre (une card par vente,
        // liste de produits à l'intérieur).
        $extrasParVente = [];
        foreach ($extrasRows as $row) {
            $vid = (int)$row['vente_id'];
            if (!isset($extrasParVente[$vid])) {
                $extrasParVente[$vid] = [
                    'vente_id'    => $vid,
                    'numero'      => (string)$row['numero_facture'],
                    'date'        => (string)$row['date'],
                    'montant'     => (float)$row['total'],
                    'description' => 'Extra #' . $vid . ' — ' . $row['numero_facture'],
                    'produits'    => [],
                ];
            }
            $extrasParVente[$vid]['produits'][] = [
                'produit_id'           => (int)$row['produit_id'],
                'nom'                  => (string)($row['produit_nom'] ?? ('Produit #' . (int)$row['produit_id'])),
                // Code-barres du produit : il doit remonter jusqu'au payload
                // DGI de la facture hôtel (cf. hotel-facturation.js →
                // buildDgiPayload). `null` quand la ligne ne porte pas de
                // produit (extra legacy) : le JS envoie alors ''.
                'code_barres'          => $row['produit_code_barres'] !== null ? (string)$row['produit_code_barres'] : null,
                'quantite'             => (float)$row['d_quantite'],
                'prix_unitaire'        => (float)$row['d_prix'],
                'remise_type'          => (string)($row['d_remise_type'] ?? '%'),
                'remise_value'         => (float)($row['d_remise_value'] ?? 0),
                'taxe_specifique_type' => (string)($row['d_ts_type'] ?? '%'),
                'taxe_specifique_value'=> (float)($row['d_ts_value'] ?? 0),
                'tax_rate'             => (float)($row['produit_tax_rate'] ?? 0),
                'prod_service'         => (string)($row['produit_prod_service'] ?? 'BIE'),
                'taxe_etiquette'       => (string)($row['produit_tax_etiquette'] ?? 'B'),
            ];
        }
        // Regroupement des hotel_extras créés via le picker (source 2).
        // Pour les lignes avec vente_id IS NULL, on les apparie en un seul
        // "groupe picker" par date (granularité à la journée). Avec les
        // snapshots TS/TVA/remise de la migration 2026_10_18, on n'a plus
        // besoin de parser la description : on lit directement les colonnes
        // produit_id, quantite, prix_unitaire, tax_rate, taxe_specifique_*.
        // Fallback sur parsing de la description UNIQUEMENT pour les lignes
        // legacy où produit_id est NULL.
        foreach ($hotelExtrasRows as $row) {
            $dateKey = substr((string)$row['date_consommation'], 0, 10);
            $vid = (int)($row['vente_id'] ?? 0);
            $key = $vid > 0 ? (string)$vid : ('picker-' . $dateKey . '-' . $row['id']);
            if (!isset($extrasParVente[$key])) {
                $extrasParVente[$key] = [
                    'vente_id'    => $vid > 0 ? $vid : null,
                    'numero'      => $vid > 0 ? '' : 'Extras caisse',
                    'date'        => (string)$row['date_consommation'],
                    'montant'     => 0.0,
                    'description' => $vid > 0
                        ? ('Extra #' . $vid)
                        : 'Extras saisis depuis la caisse',
                    'produits'    => [],
                ];
            }
            // Snapshot : qte, prix_unitaire, TS, remise, taux TVA
            $produitId    = (int)($row['produit_id'] ?? 0);
            $qty          = isset($row['quantite']) && $row['quantite'] !== null ? (float)$row['quantite'] : null;
            $prixUnit     = isset($row['prix_unitaire']) && $row['prix_unitaire'] !== null ? (float)$row['prix_unitaire'] : null;
            // BUG FIX 2026-10-30 : on Renomme ces variables (`exTsType` /
            // `exTsValue` au lieu de `tsType` / `tsValue`). Avant, la boucle
            // des extras ÉCRASSAIT les variables de la taxe spécifique de la
            // CHAMBRE ($tsType / $tsValue, utilisées plus bas pour exposer
            // `nuits.taxe_specifique_type` / `nuits.taxe_specifique_value`).
            // Concrètement : sur un séjour avec une TS de chambre (ex: 10 %)
            // et au moins un extra dont la TS est à 0, le reçu / la preview
            // affichait "TS 0" alors que la facture émise en appliquait bien
            // 10 %. On isole donc les variables par préfixe.
            $exTsType     = $row['taxe_specifique_type'] ?? '%';
            $exTsValue    = (float)($row['taxe_specifique_value'] ?? 0);
            $rType        = $row['remise_type'] ?? '%';
            $rValue       = (float)($row['remise_value'] ?? 0);
            $taxRate      = (float)($row['tax_rate'] ?? $row['produit_tax_rate_db'] ?? 0);
            // BUG FIX 2026-10-20 : on expose aussi le code du groupe de
            // taxation (A/B/C/D/E/F/G/H/I/J/K/L/P) pour que le front puisse
            // envoyer le bon `tax_etiquette` à la DGI. Avant on hardcodait
            // 'B' côté JS → les extras des groupes C/F/etc. étaient déclarés
            // à tort au régime B, ce qui faussait le calcul de TVA côté DGI.
            $taxEtiq      = (string)($row['tax_etiquette']
                                  ?? $row['produit_tax_etiquette_db']
                                  ?? 'B');
            $nom          = (string)($row['produit_nom'] ?? '');
            // prod_service vient directement de la table produits (via jointure
            // LEFT). Si pas de produit lié, fallback sur 'BIE' (bien) — l'extra
            // hôtelier est généralement un bien consommé. Le front s'en sert pour
            // afficher `[BIE]` ou `[SER]` dans le libellé de l'article (aligné
            // sur le pattern d'affichage de la caisse POS, cf. app.js ligne 1482).
            $prodService  = (string)($row['produit_prod_service_db'] ?? 'BIE');
            if ($nom === '') {
                // Legacy : on retombe sur le parsing de la description
                $desc = (string)$row['description'];
                $cleanDesc = preg_replace('/^Ch\.\s*\S+\s*[—–-]\s*/u', '', $desc) ?: $desc;
                $qtyParsed = null;
                if (preg_match('/^(\d+)\s*[x×]\s*(.+)$/u', $cleanDesc, $m)) {
                    $qtyParsed = (int)$m[1];
                    $nom = trim($m[2]);
                }
                if ($qty === null) $qty = (float)($qtyParsed ?? 1);
                if ($prixUnit === null) $prixUnit = (float)$row['montant'] / max(1, (float)($qty ?? 1));
            } else {
                if ($qty === null) $qty = 1;
                if ($prixUnit === null) $prixUnit = (float)$row['montant'] / max(1, (float)$qty);
            }

            $extrasParVente[$key]['produits'][] = [
                'produit_id'           => $produitId,
                'nom'                  => $nom,
                // Code-barres du produit (même raison que la source 1).
                // `null` si la ligne ne porte pas de produit.
                'code_barres'          => $row['produit_code_barres_db'] !== null ? (string)$row['produit_code_barres_db'] : null,
                'quantite'             => $qty,
                'prix_unitaire'        => $prixUnit,
                'remise_type'          => $rType,
                'remise_value'         => $rValue,
                'taxe_specifique_type' => $exTsType,
                'taxe_specifique_value'=> $exTsValue,
                'tax_rate'             => $taxRate,
                'taxe_etiquette'       => $taxEtiq,
                'prod_service'         => $prodService,
            ];
            $extrasParVente[$key]['montant'] += (float)$row['montant'];
        }
        // Tri chronologique pour l'affichage
        uasort($extrasParVente, function ($a, $b) {
            return strcmp((string)$a['date'], (string)$b['date']);
        });
        $extras = array_values($extrasParVente);
        $totalExtras = array_sum(array_column($extras, 'montant'));

        // Acomptes
        $acomptesRows = $db->fetchAll(
            'SELECT id, montant, mode_paiement, created_at FROM hotel_paiements WHERE sejour_id = :sid ORDER BY created_at ASC',
            [':sid' => $sejourId]
        );
        $acomptes = array_map(fn($r) => [
            'id'      => (int)$r['id'],
            'montant' => (float)$r['montant'],
            'mode'    => $r['mode_paiement'],
            'date'    => $r['created_at'],
        ], $acomptesRows);
        $acompteTotal = array_sum(array_column($acomptes, 'montant'));

        // Totaux globaux
        // total_final intègre les nuits (avec TS) + extras.
        // Note : avec la TS, l'ancien "total_ht" (= nuitsAprèsRemise) reste
        // exposé tel quel ; le nouveau `total_avec_ts` est la somme à
        // facturer côté "nuits". L'UI additionne : nuits.total_avec_ts + extras.
        $totalBrut     = round($totalNuitsAvecTS + $totalExtras, 2);
        $tvaMontant    = 0.0; // Type B : TVA non collectée
        $totalFinal    = $totalBrut;
        $soldeDu       = round($totalFinal - $acompteTotal, 2);

        return [
            'sejour'            => [
                'id'          => (int)$sejour['id'],
                'statut'      => $sejour['statut'],
                'date_arrivee'   => $sejour['date_arrivee'],
                'date_depart_prevue' => $sejour['date_depart_prevue'],
                'guest' => [
                    'id'       => (int)$sejour['guest_id'],
                    'nom'      => $sejour['guest_nom'],
                    'prenom'   => $sejour['guest_prenom'],
                    'telephone'=> $sejour['guest_tel'],
                ],
                'client' => $sejour['client_code'] ? [
                    'id'         => (int)$sejour['guest_client_id'],
                    'code_client'=> $sejour['client_code'],
                    'nom_client' => $sejour['client_nom'],
                ] : null,
                'chambre' => [
                    'numero'   => $sejour['chambre_numero'],
                    'type'     => $sejour['chambre_type'],
                    'prix_base'=> (float)$sejour['chambre_prix_base'],
                    // Taxe rattachée à la chambre (Sprint 7 — 2026-10-19).
                    // Champs ramenés par la jointure LEFT sur `taxes` dans
                    // la requête SQL plus haut. Le front s'en sert pour
                    // envoyer `tax_b_value` à la DGI sans avoir à fetch
                    // /api/taxes séparément. Si `taxe_id` est NULL, ces
                    // champs sont NULL aussi (la DGI retombe sur son
                    // propre taux par défaut).
                    'taxe_id'      => isset($sejour['chambre_taxe_id']) ? (int)$sejour['chambre_taxe_id'] : null,
                    'taxe_taux'    => isset($sejour['chambre_taxe_taux']) && $sejour['chambre_taxe_taux'] !== null
                        ? (float)$sejour['chambre_taxe_taux'] : null,
                    'taxe_etiquette' => $sejour['chambre_taxe_etiquette'] ?? null,
                    'taxe_groupe'  => $sejour['chambre_taxe_groupe'] ?? null,
                ],
            ],
            'nuits' => [
                'total_ht'           => $totalNuitsApresRemise,
                'taxe_specifique_total' => $totalTaxeSpecifique,
                'total_avec_ts'      => $totalNuitsAvecTS,
                // Sprint 7 — 2026-10-19 : alignement sur le pattern app.js
                // (posCart.calculateItemTTC). `tva_sur_ts` = TVA théorique sur
                // la TS (TS × tax_rate_chambre / 100). `total_avec_ts_et_tva`
                // = HT + TS + TVA_sur_TS (équivalent de `lineHT` cumulé côté
                // front). C'est ce total qui est envoyé à la DGI dans
                // `amount` (= `lineHT` cumulé).
                'tva_sur_ts'         => $tvaSurTS,
                'total_avec_ts_et_tva' => $totalNuitsAvecTSetTVA,
                'remise_pct'         => $remisePct,
                'remise_montant'     => $remiseNuits,
                'lignes'             => $nuits,
                'nb_nuits'           => $nbNuits,
                'taxe_specifique_type'  => $tsType,
                'taxe_specifique_value' => (float)$tsValue,
                // Taux de TVA applicable à la chambre (Sprint 7 — 2026-10-19).
                // Lu depuis la FK chambre.taxe_id → taxes.taux via la jointure
                // plus haut (chambre_taxe_taux). Le front en a besoin pour
                // envoyer le `tax_rate` correct sur chaque ligne de nuit
                // dans la payload DGI (cf. bug fix : avant on envoyait
                // toujours tax_rate=0 même quand la chambre portait un
                // groupe de taxation TVA).
                'tax_rate'           => isset($sejour['chambre_taxe_taux']) && $sejour['chambre_taxe_taux'] !== null
                    ? (float)$sejour['chambre_taxe_taux'] : 0,
                'tax_etiquette'      => $sejour['chambre_taxe_etiquette'] ?? 'B',
            ],
            'extras' => [
                'total_ht'  => round($totalExtras, 2),
                'lignes'    => $extras,
            ],
            'acomptes' => $acomptes,
            'tva'      => [
                'type'    => 'B',
                'montant' => $tvaMontant,
                'note'    => "Régime hôtelier — TVA type B non collectée",
            ],
            'total_brut'      => $totalBrut,
            'total_final'     => $totalFinal,
            'acompte_total'   => round($acompteTotal, 2),
            'solde_du'        => $soldeDu,
            'existing_facture' => $existing ? [
                'id'            => (int)$existing['id'],
                'vente_id'      => (int)$existing['vente_id'],
                'numero_facture'=> $existing['numero_facture'],
                'statut'        => $existing['statut'],
                'total_final'   => (float)$existing['total_final'],
            ] : null,
        ];
    }

    /**
     * POST /api/hotel/factures
     * Body JSON :
     *   {
     *     sejour_id: int,
     *     invoice_type?: string                           // type fiscal choisi (FV, EV, FT, FA, EA, ET)
     *     remise_pct?: float (par défaut: celle du séjour),
     *     extras_manuels?: [{ description, montant }]   // ajoutés à la volée
     *     paiements?: [{ mode, montant }]               // modes de paiement encaissés
     *     check_out?: bool                              // passer le séjour en 'termine'
     *     notes?: string
     *   }
     *
     * Crée la facture officielle (ventes + details_vente) et la ligne
     * hotel_factures qui la complète.
     */
    public function store(): void
    {
        if (!$this->guardWrite()) $this->jsonOut(['success' => false, 'message' => 'Accès refusé'], 403);

        // Lecture du payload JSON.
        // En CLI / tests, `php://input` n'est pas alimenté : on accepte alors
        // une payload injectée via la globale `__HOTEL_STORE_PAYLOAD__`
        // (utilisée par les tests d'intégration pour appeler store() sans
        // passer par HTTP).
        $rawInput = isset($GLOBALS['__HOTEL_STORE_PAYLOAD__'])
            ? (string)$GLOBALS['__HOTEL_STORE_PAYLOAD__']
            : (string)file_get_contents('php://input');
        $input = json_decode($rawInput, true);
        if (!is_array($input)) $this->jsonOut(['success' => false, 'message' => 'Payload invalide'], 422);

        $sejourId = (int)($input['sejour_id'] ?? 0);
        if ($sejourId <= 0) $this->jsonOut(['success' => false, 'message' => 'sejour_id requis'], 422);

        // ── Type fiscal de la facture ──────────────────────────────────────
        // Le type est choisi par l'utilisateur dans le modal « Informations
        // Facture » (window.hotelInvoiceType côté front). On le whitelist
        // strictement : 'HB' n'est PAS un type fiscal DGI valide (FV, EV, FT,
        // FA, EA, ET) — c'était jusqu'ici la source de pollution des
        // rapports. Repli sur 'FV' si absent ou invalide.
        $invoiceType = strtoupper(trim((string)($input['invoice_type'] ?? '')));
        if (!in_array($invoiceType, ['FV', 'EV', 'FT', 'FA', 'EA', 'ET'], true)) {
            $invoiceType = 'FV';
        }

        $db = \App\Core\Database::getInstance();
        $sejour = $db->fetch(
            "SELECT s.*, g.client_id AS guest_client_id, g.id AS guest_id,
                    c.numero AS chambre_numero
             FROM hotel_sejours s
             INNER JOIN hotel_guests g ON g.id = s.guest_id
             INNER JOIN hotel_chambres c ON c.id = s.chambre_id
             WHERE s.id = :id",
            [':id' => $sejourId]
        );
        if (!$sejour) $this->jsonOut(['success' => false, 'message' => 'Séjour introuvable'], 404);

        // Refuser si une facture non-annulée existe déjà
        $existing = $db->fetch(
            "SELECT id FROM hotel_factures WHERE sejour_id = :sid AND statut <> 'annulee'",
            [':sid' => $sejourId]
        );
        if ($existing) {
            $this->jsonOut([
                'success' => false,
                'message' => 'Une facture non annulée existe déjà pour ce séjour (id #' . $existing['id'] . '). Annule-la d\'abord.',
            ], 409);
        }

        // ── Recalcul serveur des totaux (on ne fait pas confiance au client) ──
        $start = new \DateTime(date('Y-m-d', strtotime($sejour['date_arrivee'])));
        $end   = new \DateTime($sejour['date_depart_prevue']);
        if ($end <= $start) $end->modify('+1 day');
        $nbNuits = (int)$start->diff($end)->days;
        $prixParNuit = (float)$sejour['prix_par_nuit'];
        $totalNuitsBrut = $nbNuits * $prixParNuit;

        $remisePct = isset($input['remise_pct']) ? (float)$input['remise_pct'] : (float)$sejour['remise_pct'];
        if ($remisePct < 0) $remisePct = 0;
        if ($remisePct > 100) $remisePct = 100;
        $remiseMontantNuits = round($totalNuitsBrut * $remisePct / 100, 2);
        $totalNuitsNet = round($totalNuitsBrut - $remiseMontantNuits, 2);

        // Taxe spécifique chambre (Sprint 6 — 2026-10-18) :
        // on lit explicitement la TS de la chambre (pas stockée sur le séjour,
        // c'est une propriété de la chambre) et on calcule le total une fois
        // pour toutes les nuits. Aligné sur computeTaxeSpecifiqueUnit() utilisé
        // par preview() — voir la note dans cette méthode.
        $chRow = $db->fetch(
            'SELECT taxe_specifique_type, taxe_specifique_value
             FROM hotel_chambres WHERE id = :cid',
            [':cid' => (int)$sejour['chambre_id']]
        );
        $chTsType  = $chRow['taxe_specifique_type']  ?? '%';
        $chTsValue = $chRow['taxe_specifique_value'] ?? 0;
        $unitTs = $this->computeTaxeSpecifiqueUnit($chTsType, $chTsValue, $prixParNuit);
        $totalTaxeSpecifique = round($unitTs * $nbNuits, 2);

        // ── BUG FIX 2026-10-21 — Source 1 des extras : ventes caisse EX ──
        // Sémantique inchangée : on somme `ventes.total` pour les ventes POS
        // rattachées au séjour via `sejour_id` et forcées `invoice_type='EX'`
        // (cf. SaleController::create — flag `sejourId` qui bascule en EX).
        // Ces ventes représentent un extra facturé côté caisse et déjà inclus
        // dans le total de la note.
        //
        // ⚠️ On récupère le DÉTAIL (lignes `details_vente` + snapshots de
        // taxe) et pas seulement le total : ces lignes seront re-créées dans
        // la facture hôtel comme lignes de détail (voir plus bas), pour que
        // les extras apparaissent dans le rapport « Par groupe de taxation »
        // et dans l'A-rapport.
        $extrasRows = $db->fetchAll(
            "SELECT v.id AS vente_id, v.total,
                    d.produit_id, d.quantite AS d_quantite, d.prix AS d_prix,
                    d.remise_type AS d_remise_type, d.remise_value AS d_remise_value,
                    d.taxe_specifique_type AS d_ts_type, d.taxe_specifique_value AS d_ts_value,
                    d.tax_rate AS d_tax_rate, d.tax_etiquette AS d_tax_etiquette,
                    d.tax_groupe AS d_tax_groupe, d.libelle AS d_libelle,
                    p.nom AS produit_nom,
                    t.taux AS produit_tax_rate,
                    t.etiquette AS produit_tax_etiquette,
                    t.groupe_taxe AS produit_tax_groupe
             FROM ventes v
             LEFT JOIN details_vente d ON d.vente_id = v.id
             LEFT JOIN produits p ON p.id = d.produit_id
             LEFT JOIN taxes   t ON t.id = p.taxe_id
             WHERE v.sejour_id = :sid AND v.invoice_type = 'EX'
             ORDER BY v.id ASC, d.id ASC",
            [':sid' => $sejourId]
        );
        $totalExtrasCaisse = array_sum(array_map(fn($r) => (float)$r['total'], $extrasRows));

        // ── BUG FIX 2026-10-21 — Source 2 des extras : `hotel_extras` picker ──
        // PROBLÈME : avant ce fix, `store()` ne lisait QUE la source 1
        // (`ventes.invoice_type='EX'`), donc les extras imputés depuis la
        // caisse POS via le picker "Imputer sur la chambre X" étaient
        // IGNORÉS côté DB — alors qu'ils étaient bien affichés dans la
        // preview et comptés dans `previewData.extras.total_ht`.
        //
        // Mécanisme (cf. HotelExtrasController::extrasFromCart, lignes
        // 180 + 239) : à la sélection d'un séjour dans le picker, une
        // ligne est insérée dans `hotel_extras` avec `vente_id = NULL`
        // (et non dans `ventes`). Donc ces lignes n'apparaissent pas dans
        // la requête source 1.
        //
        // Pourquoi filtrer `vente_id IS NULL` (et pas tout `hotel_extras`) :
        //   - Quand `SaleController::create` est appelé avec un `sejour_id`,
        //     il insère À LA FOIS une ligne dans `ventes` ET une ligne dans
        //     `hotel_extras` avec `vente_id = saleId` (cf. SaleController.php
        //     lignes 254-268). Si on prenait tout `hotel_extras`, on
        //     double-compterait ces extras (puisque `ventes.total` est déjà
        //     compté via source 1). La preview fait d'ailleurs le même
        //     regroupement par `$key = $vid > 0 ? (string)$vid : ...`
        //     pour éviter ce double-compte.
        //   - En filtrant `vente_id IS NULL`, on ne récupère que les extras
        //     créés via le picker (qui n'existent nulle part ailleurs dans
        //     le système), ce qui comble exactement le trou observé.
        //
        // Cohérence avec la preview : le `montant` stocké sur les lignes
        // picker correspond à `qty × prix_unitaire` (= HT brut, SANS TS,
        // SANS TVA — cf. HotelExtrasController::extrasFromCart ligne 235
        // `$montant = round($qty * $prix, 2)`). C'est exactement ce que
        // la preview utilise pour `extrasParVente[$key]['montant']`
        // (HotelFactureController::preview ligne 409). Donc on reproduit
        // à l'identique la sémantique de la preview → DB et UI convergent.
        $hotelExtrasPickerRows = $db->fetchAll(
            "SELECT he.id, he.description, he.montant, he.produit_id,
                    he.quantite, he.prix_unitaire,
                    he.remise_type, he.remise_value,
                    he.taxe_specifique_type, he.taxe_specifique_value,
                    he.tax_rate,
                    p.nom AS produit_nom,
                    t.taux AS produit_tax_rate,
                    t.etiquette AS produit_tax_etiquette,
                    t.groupe_taxe AS produit_tax_groupe
             FROM hotel_extras he
             LEFT JOIN produits p ON p.id = he.produit_id
             LEFT JOIN taxes   t ON t.id = p.taxe_id
             WHERE he.sejour_id = :sid AND he.vente_id IS NULL
             ORDER BY he.date_consommation ASC, he.id ASC",
            [':sid' => $sejourId]
        );
        $totalExtrasPicker = array_sum(array_map(
            fn($r) => (float)$r['montant'],
            $hotelExtrasPickerRows
        ));

        // Total extras caisse = source 1 (ventes EX) + source 2 (picker)
        $totalExtrasCaisse = round($totalExtrasCaisse + $totalExtrasPicker, 2);

        // Extras saisis à la main depuis la page facturation (ajout direct dans la facture,
        // PAS dans la table ventes — ce sont des one-shot non-stock)
        $extrasManuels = $input['extras_manuels'] ?? [];
        $totalExtrasManuels = 0.0;
        $manuelsNormalises = [];
        if (is_array($extrasManuels)) {
            foreach ($extrasManuels as $e) {
                $desc = trim((string)($e['description'] ?? ''));
                $montant = (float)($e['montant'] ?? 0);
                if ($desc !== '' && $montant > 0) {
                    $manuelsNormalises[] = ['description' => $desc, 'montant' => $montant];
                    $totalExtrasManuels += $montant;
                }
            }
        }

        $totalExtras = round($totalExtrasCaisse + $totalExtrasManuels, 2);

        // ─────────────────────────────────────────────────────────────────
        // LIGNES D'EXTRAS DE LA FACTURE HÔTEL
        // ─────────────────────────────────────────────────────────────────
        // Les extras sont historiquement stockés ailleurs (ventes 'EX',
        // table `hotel_extras`) et n'avaient AUCUNE ligne dans
        // `details_vente` rattachée à la facture hôtel. Conséquence : ils
        // étaient INVISIBLES dans le rapport « Par groupe de taxation » et
        // dans l'A-rapport (qui n'agrège que les lignes de détail).
        //
        // On crée donc, à la facturation, une ligne `details_vente` par extra
        // — avec le snapshot de son groupe de taxation. C'est cette ligne
        // qui fait apparaître les extras dans les rapports, dans le groupe
        // de taxation de leur produit.
        //
        // ⚠️ RÈGLE DE NON-DOUBLE-COMPTE : ces lignes sont la SEULE source
        // retenue par les rapports pour les extras. Les ventes 'EX' et les
        // lignes `hotel_extras` en restent les sources de RÉFÉRENCE (pour la
        // preview et la consolidation), mais les rapports les EXCLURONT
        // (cf. Report::getSalesByTaxGroup et getHotelBreakdown).
        $lignesExtras = [];

        // Source 1 : ventes caisse 'EX' → on reprend les lignes de détail.
        foreach ($extrasRows as $r) {
            // Une vente EX sans ligne de détail (cas dégradé) : on retombe sur
            // une ligne unique au montant de la vente.
            if ($r['d_prix'] === null && (float)$r['total'] > 0) {
                $lignesExtras[] = [
                    'produit_id'    => null,
                    'quantite'      => 1,
                    'prix'          => (float)$r['total'],
                    'libelle'       => 'Extra',
                    'remise_type'   => '%',
                    'remise_value'  => 0,
                    'ts_type'       => '%',
                    'ts_value'      => 0,
                    'tax_rate'      => (float)($r['produit_tax_rate'] ?? 0),
                    'tax_etiquette' => (string)($r['produit_tax_etiquette'] ?? ''),
                    'tax_groupe'    => (string)($r['produit_tax_groupe'] ?? ''),
                ];
                continue;
            }
            $lignesExtras[] = [
                'produit_id'    => $r['produit_id'] !== null ? (int)$r['produit_id'] : null,
                'quantite'      => (float)($r['d_quantite'] ?? 1),
                'prix'          => (float)($r['d_prix'] ?? 0),
                'libelle'       => (string)($r['d_libelle'] ?? $r['produit_nom'] ?? 'Extra'),
                'remise_type'   => (string)($r['d_remise_type'] ?? '%'),
                'remise_value'  => (float)($r['d_remise_value'] ?? 0),
                'ts_type'       => (string)($r['d_ts_type'] ?? '%'),
                'ts_value'      => (float)($r['d_ts_value'] ?? 0),
                // Snapshot de la ligne d'origine, sinon celui du produit.
                //
                // ⚠️ Le `??` seul ne suffit PAS : `details_vente.tax_rate` et
                // `hotel_extras.tax_rate` ont `DEFAULT 0.00` → la clé EXISTE
                // avec la valeur 0 → `??` ne bascule jamais sur le produit.
                // Résultat : un extra d'un produit du Groupe B (16 %) était
                // figé à 0 % (faux exonéré) et disparaissait de la taxe du
                // rapport. On ne bascule sur le produit que si le snapshot
                // est réellement absent (NULL) OU nul SANS groupe identifié.
                'tax_rate'      => $this->taxRateSnapshot(
                                        $r['d_tax_rate'] ?? null,
                                        $r['d_tax_etiquette'] ?? null,
                                        $r['d_tax_groupe'] ?? null,
                                        $r['produit_tax_rate'] ?? null
                                    ),
                'tax_etiquette' => (string)($r['d_tax_etiquette'] ?? $r['produit_tax_etiquette'] ?? ''),
                'tax_groupe'    => (string)($r['d_tax_groupe'] ?? $r['produit_tax_groupe'] ?? ''),
            ];
        }

        // Source 2 : extras du picker (`hotel_extras`, vente_id IS NULL).
        foreach ($hotelExtrasPickerRows as $r) {
            $lignesExtras[] = [
                'produit_id'    => $r['produit_id'] !== null ? (int)$r['produit_id'] : null,
                'quantite'      => (float)($r['quantite'] ?? 1),
                'prix'          => (float)($r['prix_unitaire'] ?? 0),
                'libelle'       => (string)($r['produit_nom'] ?? $r['description'] ?? 'Extra'),
                'remise_type'   => (string)($r['remise_type'] ?? '%'),
                'remise_value'  => (float)($r['remise_value'] ?? 0),
                'ts_type'       => (string)($r['taxe_specifique_type'] ?? '%'),
                'ts_value'      => (float)($r['taxe_specifique_value'] ?? 0),
                // Même correction que ci-dessus : `hotel_extras.tax_rate` a
                // `DEFAULT 0.00` → la clé existe à 0 → le `??` ne basculait
                // jamais sur le produit (faux exonéré à 0 %).
                'tax_rate'      => $this->taxRateSnapshot(
                                        $r['tax_rate'] ?? null,
                                        null,
                                        null,
                                        $r['produit_tax_rate'] ?? null
                                    ),
                'tax_etiquette' => (string)($r['produit_tax_etiquette'] ?? ''),
                'tax_groupe'    => (string)($r['produit_tax_groupe'] ?? ''),
            ];
        }

        // Source 3 : extras saisis à la main depuis la page de facturation.
        // Ils n'étaient stockés NULLE PART : ils disparaissaient totalement
        // des rapports. On les matérialise enfin en lignes de détail.
        foreach ($manuelsNormalises as $m) {
            $lignesExtras[] = [
                'produit_id'    => null,
                'quantite'      => 1,
                'prix'          => (float)$m['montant'],
                'libelle'       => (string)$m['description'],
                'remise_type'   => '%',
                'remise_value'  => 0,
                'ts_type'       => '%',
                'ts_value'      => 0,
                // Pas de produit → pas de taxe rattachée. On laisse le taux
                // à NULL (« pas de snapshot ») et le groupe vide : le rapport
                // retombera sur son groupe par défaut, et la ligne restera
                // distinguishable d'un extra RÉELLEMENT exonéré (groupe A).
                'tax_rate'      => null,
                'tax_etiquette' => '',
                'tax_groupe'    => '',
            ];
        }

        // Total aligné sur le pattern app.js (posCart.calculateItemTTC) :
        //   lineHT  = prix × qty + TS + TVA_sur_TS   (TS affectée par la TVA)
        //   lineTTC = lineHT + TVA_sur_prix × qty
        //
        // Régime B hôtelier : la TVA n'est PAS collectée auprès du client, MAIS
        // on l'inclut dans le total persisté pour rester cohérent avec le
        // calcul front (cf. hotel-facturation.js buildDgiPayload) et avec le
        // pattern de la caisse (app.js). Le client paie donc
        // `totalFinal - TVA_théorique` = HT + TS, et la part TVA est
        // simplement "neutre" sur sa facture (info DGI, pas collectée).
        //
        // Le détail `tvaMontant` (cumul TVA théorique) est calculé ici pour
        // info (cf. payload DGI). On le met dans la réponse JSON finale pour
        // l'aperçu de la facture (affichage du détail TVA).
        $tvaMontant = 0.0;
        // Taux du groupe de taxation de la chambre (Sprint 7 — lu via FK
        // chambre.taxe_id → taxes.taux). Si NULL ou 0, pas de TVA théorique.
        $chTaxRow = $db->fetch(
            'SELECT t.taux, t.etiquette, t.groupe_taxe FROM hotel_chambres c
             LEFT JOIN taxes t ON t.id = c.taxe_id
             WHERE c.id = :cid',
            [':cid' => (int)$sejour['chambre_id']]
        );
        $chTaxRate = (float)($chTaxRow['taux'] ?? 0);
        // Étiquette + groupe de taxation de la chambre : on les FIGE sur la
        // ligne de détail (cf. migration 2026_11_06). C'est ce snapshot qui
        // permet aux NUITÉES d'apparaître dans le rapport « Par groupe de
        // taxation » : une chambre n'a pas de produit, donc la jointure via
        // `produits.taxe_id` ne peut pas donner son taux.
        $chTaxEtiquette = (string)($chTaxRow['etiquette'] ?? '');
        $chTaxGroupe    = (string)($chTaxRow['groupe_taxe'] ?? '');
        // TVA théorique sur la TS (cohérent avec lineHT de app.js) :
        // = TS_cumulé × tax_rate / 100
        $tvaSurTS = round($totalTaxeSpecifique * $chTaxRate / 100, 2);
        // Total = nuits (après remise) + TS + TVA_sur_TS + extras. La TS
        // n'est PAS affectée par la remise pct (cf. commentaire identique
        // dans preview()).
        $totalFinal = round($totalNuitsNet + $totalTaxeSpecifique + $tvaSurTS + $totalExtras, 2);
        // TVA théorique totale (sur prix + sur TS) — info, pas collectée.
        // NB : on ne l'inclut PAS dans $totalFinal, c'est juste pour le détail.
        $tvaTheorique = $tvaSurTS; // minimum (les extras peuvent ajouter leur propre TVA)

        // Acomptes
        $acompteRow = $db->fetch(
            "SELECT COALESCE(SUM(montant), 0) AS t FROM hotel_paiements WHERE sejour_id = :sid",
            [':sid' => $sejourId]
        );
        $acompteTotal = (float)($acompteRow['t'] ?? 0);

        // ── BUG FIX 2026-10-21 — front = source de vérité pour les totaux ──
        // Le front (hotel-facturation.js::postHotelFacture) calcule déjà
        // l'intégralité des totaux via `computeSoldeCourant` /
        // `computeExtrasTotals` / `computeProductTTC` et c'est exactement
        // ce qui est affiché dans la preview. Plutôt que de dupliquer
        // cette logique serveur (avec le risque constant de divergence
        // entre ce que voit l'utilisateur et ce qui est persisté, ce qui
        // a causé plusieurs bugs successifs ces derniers sprints), on
        // accepte ici directement les totaux calculés par le front.
        //
        // En mode nominal, le front envoie systématiquement `total_final`
        // + les composants. Si le champ est absent ou invalide (ancienne
        // version du front, payload incomplet, requête manuelle, tests
        // automatisés), on RETOMBE sur le recalcul serveur historique
        // déjà calculé ci-dessus → rétro-compatibilité garantie.
        //
        // Conséquence : pour les factures émises depuis une version
        // récente de hotel-facturation.js, le contenu de
        // `ventes.total`/`hotel_factures.total_final` correspondra
        // EXACTEMENT au TOTAL TTC affiché dans la preview, sans aucun
        // écart possible.
        $useFrontTotals = isset($input['total_final'])
            && is_numeric($input['total_final'])
            && (float)$input['total_final'] > 0;
        if ($useFrontTotals) {
            // Override des valeurs serveur par celles du front.
            $totalNuitsNet     = round((float)($input['total_nuits'] ?? 0), 2);
            $remisePct         = round((float)($input['remise_pct'] ?? 0), 2);
            $remiseMontantNuits = round((float)($input['remise_montant'] ?? 0), 2);
            // total_extras côté front = caisse + manuels (déjà séparés dans
            // les champs `total_extras` (caisse) et `total_extras_manuels`).
            $frontExtrasCaisse = round((float)($input['total_extras'] ?? 0), 2);
            $frontExtrasManuels = round((float)($input['total_extras_manuels'] ?? 0), 2);
            $totalExtras       = round($frontExtrasCaisse + $frontExtrasManuels, 2);
            $acompteTotal      = round((float)($input['total_acompte'] ?? $acompteTotal), 2);
            $tvaMontant        = round((float)($input['tva_montant'] ?? 0), 2);
            $totalFinal        = round((float)$input['total_final'], 2);
        }

        // Paiements encaissés à la facturation
        $paiements = $input['paiements'] ?? [];
        if (!is_array($paiements)) $paiements = [];
        $paiementsNormalises = [];
        foreach ($paiements as $p) {
            $mode = (string)($p['mode'] ?? 'cash');
            $montant = (float)($p['montant'] ?? 0);
            if ($montant > 0 && in_array($mode, ['cash', 'mobile_money', 'carte', 'autre'], true)) {
                $paiementsNormalises[] = ['mode' => $mode, 'montant' => $montant];
            }
        }

        $userId = (int)($_SESSION['user_id'] ?? 0);
        $shopId = $_SESSION['shop_id'] ?? null;
        if ($userId <= 0) $this->jsonOut(['success' => false, 'message' => 'Session invalide'], 401);

        // ISF boutique (même logique que la caisse POS)
        $storeIsf = null;
        if ($shopId) {
            $shop = (new \App\Models\Shop())->findById((int)$shopId);
            if ($shop && !empty($shop['isf'])) $storeIsf = trim((string)$shop['isf']);
        }
        if (!$storeIsf) {
            $companyInfo = (new \App\Models\CompanyInfo())->get();
            $storeIsf = !empty($companyInfo['isf']) ? trim((string)$companyInfo['isf']) : null;
        }

        // dgi_data fourni par le front (validation DGI déjà faite côté client)
        // On le persiste dans ventes pour permettre la réimpression / duplicata
        // via /api/service-bill (cf. facture.php + InvoiceController existant).
        $dgiData = isset($input['dgi_data']) && is_array($input['dgi_data']) ? $input['dgi_data'] : [];

        // ── Numéro de facture : UNE SEULE IDENTITÉ ────────────────────────
        // ⚠️ La résolution se fait AVANT la transaction, pour la même
        //    raison que dans SaleController::create : un rollback ne doit
        //    JAMAIS libérer un numéro que la DGI a déjà mémorisé.
        try {
            $numeroFacture = $this->generateNumeroFacture($input);
        } catch (\App\Exceptions\FactureNumberConflictException $e) {
            $this->jsonOut([
                'success' => false,
                'error'   => 'facture_number_conflict',
                'message' => $e->getMessage(),
            ], 409);
            return;
        }

        // ── Transaction ──
        $pdo = $db->getConnection();
        try {
            // ── Garde-fou : pas de double facture active pour un même séjour
            // (UNIQUE (sejour_id) sur hotel_factures) — on refuse avec un
            // message clair au lieu de laisser MySQL crasher en 1062.
            $existing = $db->fetch(
                "SELECT id, numero_facture, statut FROM hotel_factures
                 WHERE sejour_id = :sid AND statut != 'annulee'
                 LIMIT 1",
                [':sid' => $sejourId]
            );
            if ($existing) {
                $this->jsonOut([
                    'success'  => false,
                    'message'  => 'Une facture existe déjà pour ce séjour : ' . $existing['numero_facture']
                                 . '. Annulez-la avant d\'en émettre une nouvelle.',
                ], 409);
            }

            $pdo->beginTransaction();

            $clientId = !empty($sejour['guest_client_id']) ? (int)$sejour['guest_client_id'] : null;

            // ── Statut de synchronisation DGI ───────────────────────────────
            // Même logique que la caisse POS (cf. SaleController::create) :
            // quand la DGI est indisponible, OSAT renvoie un fallback
            // (store_homologation = 2) et met la demande en attente de son
            // côté. On fige la clé DGI (invoice_number) ET on note le statut
            // pour que la facture puisse être complétée plus tard, soit par le
            // callback OSAT (POST /api/dgi/update), soit par la relecture
            // automatique (scripts/sync_dgi_pending.php).
            //
            // ⚠️ `generateNumeroFacture()` a DÉJÁ fait le tri : si la DGI
            //    avait mémorisé une clé, c'est ELLE qui a été retenue comme
            //    numéro de facture. Il ne peut donc plus y avoir de
            //    divergence entre `numero_facture` et `dgi_invoice_number`.
            $dgiService = new \App\Services\DgiSyncService();

            $homologation = false;
            if ($shopId) {
                $shopRow = (new \App\Models\Shop())->findById($shopId);
                $homologation = (bool)($shopRow['homologation'] ?? false);
            }

            // Une facture hôtel est bien une facture fiscale et doit donc
            // pouvoir être synchronisée avec la DGI. On passe le type fiscal
            // RÉEL (choisi par l'utilisateur) : `resolveInitialStatus()` ne
            // s'intéresse qu'au cas 'EX' (extra, aucune facture fiscale émise).
            // Avant, on passait 'HB' — ce n'est pas un type fiscal DGI et cela
            // polluait les regroupements par type de facture des rapports.
            $dgiStatus = $dgiService->resolveInitialStatus(
                is_array($dgiData) ? $dgiData : [],
                $invoiceType,
                $homologation
            );

            $dgiInvoiceNumber = trim((string)($dgiData['dgi_invoice_number'] ?? ''));
            if ($dgiInvoiceNumber === '') {
                $dgiInvoiceNumber = trim((string)($dgiData['invoice_number'] ?? ''));
            }
            if ($dgiInvoiceNumber === '') {
                $dgiInvoiceNumber = $numeroFacture;
            }

            // ── Montants : la DGI fait foi ────────────────────────────────
            // Même règle que la caisse POS (cf. SaleController::create) :
            // après validation DGI, les montants enregistrés sont ceux de
            // l'API (total = TTC, tva = vtotal, sous_total_ht = total -
            // vtotal), et non ceux calculés localement par le front.
            //
            // ⚠️ Repli : si la DGI n'a rien renvoyé d'exploitable (fallback
            // « non assujettie », boutique non homologuée…), on conserve les
            // montants calculés par le serveur/front. La facture sera alors
            // marquée 'pending' et ses montants réalignés plus tard par la
            // relève DGI (cf. DgiSyncService::applyDgiData).
            $amounts = (new \App\Services\DgiAmountsService())->apply(
                [
                    'sous_total_ht' => $totalFinal,
                    'tva'           => $tvaMontant,
                    'total'         => $totalFinal,
                ],
                is_array($dgiData) ? $dgiData : [],
                $invoiceType
            );

            $saleSousTotalHt = $amounts['sous_total_ht'];
            $saleTva         = $amounts['tva'];
            $saleTotal       = $amounts['total'];

            // 1. INSERT ventes
            //    - `invoice_type` = type fiscal choisi par l'utilisateur
            //      (FV, EV, FT, FA, EA, ET) : c'est cette valeur qui doit
            //      apparaître dans les rapports.
            //    - `est_hotel` = 1 : marqueur MÉTIER "c'est une facture hôtel",
            //      indépendant du type fiscal (remplace l'ancien 'HB').
            //    - `sejour_id` = $sejourId : rattache la facture à son séjour.
            //      (Colonne déjà utilisée pour les EXTRA hôtel 'EX' — ici c'est
            //      sans ambiguïté : le type 'EX' distingue les deux usages.)
            $saleId = (new \App\Models\Sale())->create([
                'numero_facture' => $numeroFacture,
                'invoice_type'   => $invoiceType,
                'est_hotel'      => 1,
                'client_id'      => $clientId,
                'sejour_id'      => $sejourId,
                'sous_total_ht'  => $saleSousTotalHt,
                'tva'            => $saleTva,
                'total'          => $saleTotal,
                'payments'       => $paiementsNormalises,
                'vendeur_id'     => $userId,
                'shop_id'        => $shopId,
                'store_isf'      => $storeIsf,
                'date'           => date('Y-m-d H:i:s'),
                'comment'        => 'Facture hôtel séjour #' . $sejourId . (!empty($input['notes']) ? ' — ' . $input['notes'] : ''),
                'service'        => null,
                // --- Champs DGI (persistés pour permettre duplicata & impression A4) ---
                'dateDGI'    => $dgiData['dateDGI'] ?? null,
                'qrCode'     => $dgiData['qrCode'] ?? null,
                'codeDEFDGI' => $dgiData['codeDEFDGI'] ?? null,
                'counters'   => $dgiData['counters'] ?? null,
                'nim'        => $dgiData['nim'] ?? null,
                // --- Synchronisation DGI différée ---
                'dgi_invoice_number' => $dgiInvoiceNumber,
                'dgi_status'     => $dgiStatus,
            ]);

            // 1bis. INSERT details_vente — une ligne par nuitée (Sprint 6 — 2026-10-18).
            //
            // Objectif : la TS chambre est portée au niveau détail, comme la TS
            // produit l'est déjà sur la caisse POS (cf. app.js calculateItemTTC).
            // C'est ce qui permet à la vue facture.php (calculant $specificTaxUnit
            // par ligne, voir app/views/facture.php:118) d'afficher la TS chambre
            // automatiquement sur la facture imprimée.
            //
            // Pour une chambre, `produit_id` est NULL (pas de produit stocké) :
            // la colonne `details_vente.produit_id` a été rendue NULLABLE par la
            // migration 2026_10_19_details_vente_nullable_produit_id.sql, alignée
            // sur le pattern `hotel_extras.produit_id` (déjà nullable depuis
            // Sprint 6).
            //
            // TRACABILITÉ HÔTEL (migration 2026_11_05) : on renseigne désormais
            // `sejour_id`, `chambre_id`, `ligne_type` et `libelle` pour que la
            // ligne de détail soit rattachée à son séjour et à sa chambre, et
            // qu'elle porte son propre libellé (« Nuit 05/11 - Chambre 12 »).
            // Le libellé est FIGÉ ici : la facture imprimée ne dépend plus
            // d'un `produits.nom` (qui peut être renommé après coup) ni d'un
            // test fragile sur le type de facture.
            //
            // On évite de gérer la remise ici — remise gérée au niveau séjour.
            $chambreId = (int)$sejour['chambre_id'];
            $chambreNumero = (string)($sejour['chambre_numero'] ?? '');
            if ($chambreNumero === '') {
                $chRowNum = $db->fetch(
                    'SELECT numero FROM hotel_chambres WHERE id = :cid',
                    [':cid' => $chambreId]
                );
                $chambreNumero = (string)($chRowNum['numero'] ?? '');
            }
            $saleDetailModel = new \App\Models\SaleDetail();
            for ($i = 0; $i < $nbNuits; $i++) {
                // Date de la nuitée i (les nuits sont insérées dans l'ordre
                // chronologique, comme dans buildPreviewData()).
                $nuitDate = (clone $start)->modify('+' . $i . ' day')->format('Y-m-d');
                $libelleNuit = 'Nuit ' . date('d/m', strtotime($nuitDate))
                    . ' - Chambre ' . $chambreNumero;
                $saleDetailModel->create([
                    'vente_id'             => $saleId,
                    'produit_id'           => null,
                    'quantite'             => 1,
                    'prix'                 => $prixParNuit,
                    'remise_type'          => '%',
                    'remise_value'         => 0,
                    'taxe_specifique_type' => $chTsType,
                    'taxe_specifique_value' => $chTsValue,
                    'sejour_id'            => $sejourId,
                    'chambre_id'           => $chambreId,
                    'ligne_type'           => 'nuit',
                    'libelle'              => $libelleNuit,
                    // Snapshot du groupe de taxation de la chambre (migration
                    // 2026_11_06) : c'est ce qui fait apparaître les nuitées
                    // dans le rapport « Par groupe de taxation ».
                    'tax_rate'             => $chTaxRate,
                    'tax_etiquette'        => $chTaxEtiquette,
                    'tax_groupe'           => $chTaxGroupe,
                ]);
            }

            // 1ter. INSERT details_vente — une ligne par EXTRA de la facture.
            //
            // C'est ce qui rend les extras visibles dans le rapport « Par
            // groupe de taxation » (dans le groupe de leur produit) et dans
            // l'A-rapport. Avant, les extras vivaient uniquement dans les
            // ventes 'EX' / `hotel_extras` : aucune ligne de détail ne
            // rattachait l'extra à la facture hôtel, donc les rapports ne
            // voyaient que les nuitées.
            foreach ($lignesExtras as $ex) {
                $saleDetailModel->create([
                    'vente_id'             => $saleId,
                    'produit_id'           => $ex['produit_id'],
                    'quantite'             => $ex['quantite'],
                    'prix'                 => $ex['prix'],
                    'remise_type'          => $ex['remise_type'],
                    'remise_value'         => $ex['remise_value'],
                    'taxe_specifique_type' => $ex['ts_type'],
                    'taxe_specifique_value' => $ex['ts_value'],
                    'sejour_id'            => $sejourId,
                    'chambre_id'           => $chambreId,
                    'ligne_type'           => 'extra',
                    'libelle'              => $ex['libelle'],
                    // Snapshot du groupe de taxation de l'extra.
                    'tax_rate'             => $ex['tax_rate'],
                    'tax_etiquette'        => $ex['tax_etiquette'],
                    'tax_groupe'           => $ex['tax_groupe'],
                ]);
            }

            // 2. INSERT hotel_factures
            $stmt = $pdo->prepare(
                'INSERT INTO hotel_factures
                    (sejour_id, vente_id, numero_facture, invoice_type,
                     total_nuits, total_extras, remise_pct, remise_montant,
                     tva_type, tva_montant, total_final, acompte_precedent, solde_du,
                     paiements_json, statut, user_id, shop_id, notes)
                 VALUES
                    (:sejour_id, :vente_id, :numero, :type,
                     :total_nuits, :total_extras, :remise_pct, :remise_montant,
                     :tva_type, :tva_montant, :total_final, :acompte, :solde,
                     :paiements_json, :statut, :user_id, :shop_id, :notes)'
            );
            $stmt->execute([
                ':sejour_id'      => $sejourId,
                ':vente_id'       => $saleId,
                ':numero'         => $numeroFacture,
                // Type fiscal réel choisi par l'utilisateur (FV, EV, FT, FA,
                // EA, ET) — plus le 'HB' qui n'est pas un type DGI valide.
                // Le marqueur "facture hôtel" est porté par `ventes.est_hotel`
                // et par la présence de la ligne dans `hotel_factures`.
                ':type'           => $invoiceType,
                ':total_nuits'    => $totalNuitsNet,
                ':total_extras'   => $totalExtras,
                ':remise_pct'     => $remisePct,
                ':remise_montant' => $remiseMontantNuits,
                ':tva_type'       => 'B',
                // ⚠️ Montants alignés sur ceux RÉELLEMENT enregistrés dans
                // `ventes` (source DGI si la DGI a répondu, sinon le calcul
                // local) : le dashboard hôtel et la liste des réservations
                // lisent `hotel_factures.total_final`, il ne doit donc pas
                // diverger de `ventes.total`.
                ':tva_montant'    => $saleTva,
                ':total_final'    => $saleTotal,
                ':acompte'        => $acompteTotal,
                // Le solde dû se déduit du total facturé : on le recalcule à
                // partir du montant réellement enregistré.
                ':solde'          => round($saleTotal - $acompteTotal, 2),
                ':paiements_json' => json_encode($paiementsNormalises, JSON_UNESCAPED_UNICODE),
                ':statut'         => 'emise',
                ':user_id'        => $userId,
                ':shop_id'        => $shopId,
                ':notes'          => isset($input['notes']) ? trim((string)$input['notes']) : null,
            ]);
            $factureId = (int)$pdo->lastInsertId();

            // 3. Check-out si demandé
            $doCheckOut = !empty($input['check_out']);
            if ($doCheckOut && $sejour['statut'] === 'en_cours') {
                $stmt = $pdo->prepare(
                    "UPDATE hotel_sejours
                     SET statut = 'termine', date_depart_reelle = NOW(), version = version + 1
                     WHERE id = :id AND statut = 'en_cours'"
                );
                $stmt->execute([':id' => $sejourId]);
                // Chambre → a_nettoyer
                $stmt = $pdo->prepare(
                    "UPDATE hotel_chambres SET etat = 'a_nettoyer' WHERE id = :cid"
                );
                $stmt->execute([':cid' => (int)$sejour['chambre_id']]);
                // Tâche housekeeping à faire
                $stmt = $pdo->prepare(
                    "INSERT INTO hotel_housekeeping (chambre_id, sejour_id, type, statut)
                     VALUES (:cid, :chid, 'nettoyage', 'a_faire')"
                );
                $stmt->execute([':cid' => (int)$sejour['chambre_id'], ':chid' => $sejourId]);
            }

            // 4. Audit log
            $this->logAudit('create', 'hotel_facture', $factureId, [
                'sejour_id' => $sejourId,
                'vente_id'  => $saleId,
                // Montant réellement enregistré (source DGI si la DGI a
                // répondu, sinon le calcul local).
                'total'     => $saleTotal,
            ]);

            $pdo->commit();
        } catch (\Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $this->jsonOut([
                'success' => false,
                'message' => 'Erreur lors de l\'émission de la facture : ' . $e->getMessage(),
            ], 500);
        }

        $this->jsonOut([
            'success'         => true,
            'facture_id'      => $factureId,
            'vente_id'        => $saleId,
            'numero_facture'  => $numeroFacture,
            // Montants réellement enregistrés (source DGI si la DGI a répondu,
            // sinon le calcul local).
            'total_final'     => $saleTotal,
            'solde_du'        => round($saleTotal - $acompteTotal, 2),
            'check_out_done'  => $doCheckOut,
            // Statut de synchronisation DGI : 'pending' signifie que la DGI
            // était indisponible au moment de l'émission et que la facture
            // sera complétée plus tard (callback OSAT ou relecture auto).
            'dgi_status'      => $dgiStatus,
            // URL d'impression — réutilise InvoiceController existant
            'print_url'       => '/facture/' . $saleId,
        ], 201);
    }

    /**
     * GET /api/hotel/factures/[i:id]
     */
    public function show($id): void
    {
        if (!$this->guardRead()) $this->jsonOut(['success' => false, 'message' => 'Accès refusé'], 403);
        $id = is_array($id) ? (int)($id['id'] ?? 0) : (int)$id;
        $db = \App\Core\Database::getInstance();
        $facture = $db->fetch(
            "SELECT f.*, s.date_arrivee, s.date_depart_prevue, s.statut AS sejour_statut,
                    g.nom AS guest_nom, g.prenom AS guest_prenom,
                    c.numero AS chambre_numero
             FROM hotel_factures f
             INNER JOIN hotel_sejours s ON s.id = f.sejour_id
             INNER JOIN hotel_guests g ON g.id = s.guest_id
             INNER JOIN hotel_chambres c ON c.id = s.chambre_id
             WHERE f.id = :id",
            [':id' => $id]
        );
        if (!$facture) $this->jsonOut(['success' => false, 'message' => 'Facture introuvable'], 404);
        $facture['paiements'] = $facture['paiements_json'] ? json_decode($facture['paiements_json'], true) : [];
        unset($facture['paiements_json']);
        $this->jsonOut(['success' => true, 'data' => $facture]);
    }

    // BUG FIX 2026-10-20 (round 6) : la méthode public function cancel($id)
    // a été supprimée. L'annulation de facture n'est plus autorisée depuis
    // l'UI de /hotel/facturation (ni via API). L'historique des factures
    // déjà annulées reste préservé en DB pour traçabilité.
}
