/**
 * FIDÉLITÉ — module de la caisse.
 *
 * Règles structurantes (cf. docs/FIDELITE_CALCULS.md) :
 *
 *   1. Le TTC FACTURÉ ne bouge JAMAIS. `posCart.currentTotals.total` reste
 *      le montant de la facture (celui de la DGI). Les points sont un MODE
 *      DE RÈGLEMENT, pas une remise commerciale.
 *   2. Le calcul des points et des plafonds est fait par le SERVEUR
 *      (`/api/fidelite/solde`). Le front ne fait que l'affichage : il ne
 *      décide jamais d'un solde.
 *   3. Le mode de paiement `FIDELITE` est ajouté AUX PAYEMENTS de la vente,
 *      mais il est RETIRÉ du payload DGI : les modes de paiement DGI sont un
 *      enum fermé et le rapport Z vérifie `Σ paiements == TTC`.
 *
 * Le panier affiche le TTC normal, puis une ligne de points, puis le net.
 * Le ticket (et la facture imprimée côté serveur) affichent la même chose.
 */

const Fidelite = {
    // État courant
    actif: false,
    soldePoints: 0,
    pointsMax: 0,
    valeurPointFc: 10,
    seuilFc: 1000,
    plafondPct: 10,

    // Points effectivement retenus par le caissier
    pointsUtilises: 0,

    /**
     * Réinitialise l'état (à la fermeture du modal client).
     */
    reset() {
        this.actif = false;
        this.soldePoints = 0;
        this.pointsMax = 0;
        this.pointsUtilises = 0;
    },

    /**
     * Remise à zéro COMPLET après une vente validée.
     *
     * ⚠️ À appeler après la validation d'une facture : le panier repart
     *    à zéro, donc la remise en points doit repartir de zéro aussi.
     *    Sans ça, la prochaine vente afficherait le NET À PAYER de la
     *    vente précédente (et le solde du client déjà décompté).
     *
     *    On remet aussi le sélecteur du modal sur « Aucun point » : le
     *    vendeur ne doit pas se retrouver avec une remise déjà cochée.
     */
    resetApresVente() {
        this.reset();

        const choix = document.getElementById('modal-fidelite-choix');
        if (choix) choix.value = '0';

        const manuel = document.getElementById('modal-fidelite-manuel');
        if (manuel) manuel.value = '0';

        const manuelWrap = document.getElementById('modal-fidelite-manuel-wrap');
        if (manuelWrap) manuelWrap.style.display = 'none';

        const soldeEl = document.getElementById('modal-fidelite-solde');
        if (soldeEl) soldeEl.textContent = '';

        const infoEl = document.getElementById('modal-fidelite-info');
        if (infoEl) {
            infoEl.textContent = '';
            infoEl.style.color = '';
        }

        // La zone de la remise disparaît du panier.
        const zone = document.getElementById('cart-fidelite');
        if (zone) {
            zone.style.display = 'none';
            zone.innerHTML = '';
        }

        // Le TTC du panier n'est plus barré.
        const totalRow = document.getElementById('cart-total-row');
        if (totalRow) {
            totalRow.classList.remove('has-fidelite');
            const label = totalRow.querySelector('span:first-child');
            if (label) label.textContent = 'TOTAL TTC';
        }
    },

    /**
     * Le HT du panier en cours (base du plafond).
     */
    htPanier() {
        return (posCart.currentTotals?.sous_total_ht) || 0;
    },

    /**
     * Le TTC du panier en cours (le montant facturé, qui ne bouge pas).
     */
    ttcPanier() {
        return (posCart.currentTotals?.total) || 0;
    },

    /**
     * Valeur en Fc d'un nombre de points.
     */
    valeurDe(points) {
        return Math.round((points || 0) * this.valeurPointFc * 100) / 100;
    },

    /**
     * Charge le solde du client et le maximum utilisable sur ce panier.
     *
     * @param {number} clientId
     * @returns {Promise<void>}
     */
    async chargerSolde(clientId) {
        const section = document.getElementById('modal-fidelite-section');
        if (!section) return;

        if (!clientId) {
            this.reset();
            section.style.display = 'none';
            return;
        }

        try {
            const params = new URLSearchParams({
                client_id: String(clientId),
                ht: String(this.htPanier())
            });

            const res = await fetch(APP_URL + '/api/fidelite/solde?' + params.toString());
            const data = await res.json();

            if (!data.success || !data.actif) {
                this.reset();
                section.style.display = 'none';
                return;
            }

            this.actif = true;
            this.soldePoints = data.solde_points || 0;
            this.pointsMax = data.points_max || 0;
            this.valeurPointFc = data.valeur_point_fc || 10;
            this.seuilFc = data.seuil_fc || 1000;
            this.plafondPct = data.plafond_pct || 0;
            this.pointsUtilises = 0;

            section.style.display = 'block';
            this.majAffichage();
        } catch (e) {
            console.warn('[fidelite] chargement du solde impossible:', e);
            this.reset();
            section.style.display = 'none';
        }
    },

    /**
     * Met à jour l'affichage de la zone fidélité (solde, plafond, info).
     */
    majAffichage() {
        const soldeEl = document.getElementById('modal-fidelite-solde');
        const infoEl = document.getElementById('modal-fidelite-info');
        if (!soldeEl || !infoEl) return;

        soldeEl.textContent = this.soldePoints + ' pts (' + formatCurrency(this.valeurDe(this.soldePoints)) + ')';

        // Le maximum depend du HT du panier : on le recalcule a chaque
        // changement de panier.
        this.recalculerMax();

        if (this.soldePoints <= 0) {
            infoEl.textContent = 'Aucun point disponible pour ce client.';
            infoEl.style.color = '#92400e';
        } else if (this.pointsMax <= 0) {
            infoEl.textContent = 'Plafond de ' + this.plafondPct + ' % du HT : aucun point utilisable sur ce panier.';
            infoEl.style.color = '#92400e';
        } else {
            const plafondFc = this.valeurDe(this.pointsMax);
            infoEl.textContent = 'Maximum utilisable : ' + this.pointsMax + ' points ('
                + formatCurrency(plafondFc) + ') — plafond ' + this.plafondPct + ' % du HT.';
            infoEl.style.color = '#78350f';
        }

        // ── La calculatrice doit refléter la nouvelle remise ────────────
        // Elle affiche le net à payer et calcule le change dessus : si
        // elle reste ouverte pendant que le vendeur change les points,
        // elle montrerait un montant périmé.
        if (typeof window.CaisseCalculatrice !== 'undefined'
            && typeof window.CaisseCalculatrice.refresh === 'function') {
            window.CaisseCalculatrice.refresh();
        }

        // ── Le modal de facturation aussi ──────────────────────────────
        // Le vendeur peut changer l'utilisation des points APRÈS
        // l'ouverture du modal (le sélecteur « Utilisation » est dans le
        // modal). Sans cette mise à jour, la ligne de paiement garderait
        // l'ancien montant et le « reste à payer » serait faux.
        //
        // ⚠️ `app.js` est chargé AVANT `fidelite.js` : la fonction est
        //    donc déjà globale au moment de cet appel.
        if (typeof majModalReglementFidelite === 'function') {
            majModalReglementFidelite();
        }
    },

    /**
     * Recalcule le maximum utilisable en fonction du HT courant.
     *
     * ⚠️ Le plafond se calcule EN Fc puis se convertit en points :
     *    `plafond_pct % du HT` ÷ `valeur du point`.
     *    Ne PAS diviser par le seuil de gain : ce sont deux paramètres
     *    sans rapport.
     */
    recalculerMax() {
        const ht = this.htPanier();
        if (ht <= 0 || this.valeurPointFc <= 0) {
            this.pointsMax = 0;
            return;
        }

        const plafondFc = (this.plafondPct / 100) * ht;
        const maxParPlafond = Math.floor(plafondFc / this.valeurPointFc);
        const maxParHt = Math.floor(ht / this.valeurPointFc);

        this.pointsMax = Math.max(0, Math.min(this.soldePoints, maxParPlafond, maxParHt));
    },

    /**
     * Appelé quand le caissier change son choix (aucun / max / manuel).
     */
    onChoixChange() {
        const choix = document.getElementById('modal-fidelite-choix')?.value || '0';
        const manuelWrap = document.getElementById('modal-fidelite-manuel-wrap');

        if (manuelWrap) {
            manuelWrap.style.display = choix === 'manuel' ? 'block' : 'none';
        }

        this.recalculerMax();
        this.calculerPointsRetenus();
        this.majAffichage();
    },

    /**
     * Calcule le nombre de points effectivement retenus.
     */
    calculerPointsRetenus() {
        const choix = document.getElementById('modal-fidelite-choix')?.value || '0';

        if (choix === 'max') {
            this.pointsUtilises = this.pointsMax;
        } else if (choix === 'manuel') {
            const saisi = parseInt(document.getElementById('modal-fidelite-manuel')?.value || '0', 10) || 0;
            // On ne sert JAMAIS plus que le maximum autorise.
            this.pointsUtilises = Math.max(0, Math.min(saisi, this.pointsMax));
        } else {
            this.pointsUtilises = 0;
        }

        return this.pointsUtilises;
    },

    /**
     * Réinitialise le sélecteur quand on change de client.
     */
    reinitialiserChoix() {
        const choix = document.getElementById('modal-fidelite-choix');
        const manuel = document.getElementById('modal-fidelite-manuel');
        const manuelWrap = document.getElementById('modal-fidelite-manuel-wrap');

        if (choix) choix.value = '0';
        if (manuel) manuel.value = '0';
        if (manuelWrap) manuelWrap.style.display = 'none';

        this.pointsUtilises = 0;
    },

    /**
     * Le montant de la remise en points (en Fc).
     */
    valeurRemise() {
        return this.valeurDe(this.pointsUtilises);
    },

    /**
     * Le net à payer (TTC − remise en points).
     */
    netAPayer() {
        return Math.round((this.ttcPanier() - this.valeurRemise()) * 100) / 100;
    }
};

// ── Points d'entrée depuis la vue ─────────────────────────────────────

/**
 * Appelé par la combo box de la vue.
 */
function onFideliteChoixChange() {
    Fidelite.onChoixChange();
}

/**
 * Appelé quand un client est identifié dans le modal.
 */
async function onFideliteClientIdentifie(clientId) {
    Fidelite.reinitialiserChoix();
    await Fidelite.chargerSolde(clientId);
}

// Le module est accessible depuis la page (les fonctions `on*` sont globales).
window.Fidelite = Fidelite;
window.onFideliteChoixChange = onFideliteChoixChange;
window.onFideliteClientIdentifie = onFideliteClientIdentifie;

/**
 * Ligne(s) de fidélité pour le ticket.
 *
 * Affiche :
 *   - la remise en points (distincte de la remise FISCALE DGI, qui est
 *     affichée par ailleurs) ;
 *   - le net à payer ;
 *   - le solde de points restant.
 *
 * ⚠️ Le TOTAL TTC affiché au-dessus reste celui de la DGI : la remise en
 * points est un mode de règlement, pas une remise sur la facture.
 */
posCart.getFideliteReceiptHtml = function () {
    if (typeof Fidelite === 'undefined' || !Fidelite.actif || Fidelite.pointsUtilises <= 0) {
        return '';
    }

    const remise = Fidelite.valeurRemise();
    const net = Fidelite.netAPayer();
    const soldeRestant = Math.max(0, Fidelite.soldePoints - Fidelite.pointsUtilises);

    let html = `<div class="receipt-total-row" style="font-size: 11px; color: #166534;">
        <span>Points fidélité (${Fidelite.pointsUtilises} pts) :</span>
        <span>− ${remise.toFixed(2)} Fc</span>
    </div>`;

    html += `<div class="receipt-total-row" style="font-size: 12px; font-weight: 700; color: #0f172a;">
        <span>NET À PAYER :</span>
        <span>${net.toFixed(2)} Fc</span>
    </div>`;

    html += `<div class="receipt-total-row" style="font-size: 10px; color: #64748b;">
        <span>Solde fidélité restant :</span>
        <span>${soldeRestant} pts</span>
    </div>`;

    return html;
};
