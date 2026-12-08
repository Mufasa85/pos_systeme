/**
 * Calculatrice de caisse — COUCHE INTERFACE.
 *
 * But : aider le vendeur à l'encaissement. Cas d'usage : le client doit
 * 5 000 Fc et donne 10 USD. Le vendeur tape 10 USD et lit :
 *   - ce que ça vaut en francs (au taux DGI du jour) ;
 *   - la monnaie à rendre, en francs et en dollars.
 *
 * Sources de vérité :
 *   - total à payer : `posCart.currentTotals.total` (le TTC du panier) ;
 *   - taux de change : `GET /api/currency` (API DGI du jour via OSAT).
 *
 * ⚠️ FICHIER AUTONOME : `public/assets/js/app.js` est modifié par un autre
 * développeur, on ne le touche pas. Le total du panier est lu à l'ouverture
 * (et non capturé au chargement), donc le module survit à un rechargement
 * de app.js.
 */
(function () {
    'use strict';

    var core = (typeof window !== 'undefined' && window.CaisseCalculatriceCore)
        ? window.CaisseCalculatriceCore
        : (typeof require === 'function' ? require('./caisse-calculatrice-core.js') : null);

    if (!core) {
        console.error('[Calculatrice] Noyau de calcul introuvable (caisse-calculatrice-core.js)');
        return;
    }

    var RATE_CACHE_KEY = 'caisse_calculatrice_taux_dgi';
    var RATE_CACHE_TTL = 30 * 60 * 1000; // 30 min — même durée que app.js

    // État local
    var state = {
        taux: null,      // { rate, date, timestamp, source, label }
        unit: 'usd',     // unité du montant saisi
        ratePromise: null
    };

    function $(sel) { return document.querySelector(sel); }
    function $$(sel) { return document.querySelectorAll(sel); }

    function fmt(amount) {
        var n = Number(amount);
        if (!isFinite(n)) return '0.00';
        return n.toFixed(2);
    }

    function setText(sel, text) {
        var el = $(sel);
        if (el) el.textContent = text;
    }

    // ── Taux effectif ────────────────────────────────────────────────
    function readCachedRate() {
        try {
            var raw = localStorage.getItem(RATE_CACHE_KEY);
            if (!raw) return null;
            var cached = JSON.parse(raw);
            if (!cached || !cached.rate || !cached.timestamp) return null;
            if (Date.now() - cached.timestamp > RATE_CACHE_TTL) return null;
            // ⚠️ Le cache porte la SOURCE du taux. Si le super_admin a
            //    change de source depuis, le cache est perime : on le jette
            //    plutot que d'appliquer un taux d'une autre source.
            //    (Le taux officiel est identifie par sa date : il change
            //    chaque jour. Un taux super_admin n'a pas de date.)
            if (!cached.source || cached.source === 'dgi') {
                if (!cached.date) return null;
                // Le taux officiel du jour : on ne le garde pas plus de 6 h.
                if (Date.now() - cached.timestamp > 6 * 60 * 60 * 1000) return null;
            }
            return cached;
        } catch (e) {
            return null;
        }
    }

    function writeCachedRate(payload) {
        try {
            localStorage.setItem(RATE_CACHE_KEY, JSON.stringify(payload));
        } catch (e) { /* cache indisponible : on continue */ }
    }

    /**
     * Taux EFFECTIF (1 USD = X Fc) : celui du super_admin s'il a choisi son
     * propre taux, sinon le taux officiel de la DGI.
     *
     * ⚠️ On appelle `/api/taux-change` et non `/api/currency` : c'est le
     *    SERVEUR qui sait quelle source le super_admin a choisie. L'API
     *    renvoie le taux effectif, sa source et son libellé.
     *
     * Requête dédupliquée : deux appels concurrents partagent la même
     * promesse, sinon la réponse la plus ancienne peut arriver après la
     * plus récente et l'écraser.
     */
    function getDgiRate(force) {
        if (!force) {
            if (state.taux) return Promise.resolve(state.taux);
            var cached = readCachedRate();
            if (cached) {
                state.taux = cached;
                return Promise.resolve(cached);
            }
            if (state.ratePromise) return state.ratePromise;
        }

        state.ratePromise = fetch(APP_URL + '/api/taux-change', { credentials: 'same-origin' })
            .then(function (res) { return res.json(); })
            .then(function (data) {
                if (!data || !data.success) throw new Error('Taux indisponible');
                var rate = parseFloat(data.rate) || 0;
                if (!rate || rate <= 1) throw new Error('Taux indisponible');
                var payload = {
                    rate: rate,
                    date: data.date || null,
                    source: data.source || 'dgi',
                    label: data.label || 'taux DGI du jour',
                    timestamp: Date.now()
                };
                state.taux = payload;
                writeCachedRate(payload);
                return payload;
            })
            .catch(function (e) {
                console.warn('[Calculatrice] Taux indisponible:', e);
                return null;
            })
            .finally(function () { state.ratePromise = null; });

        return state.ratePromise;
    }

    function formatDate(iso) {
        try {
            var d = new Date(iso);
            if (isNaN(d.getTime())) return iso;
            return d.toLocaleDateString('fr-FR', { day: '2-digit', month: '2-digit', year: 'numeric' });
        } catch (e) {
            return iso;
        }
    }

    /**
     * Arrondit un montant au centime SUPÉRIEUR.
     *
     * ⚠️ Pourquoi pas `round2` (arrondi au plus proche) ? Quand la
     *    calculatrice est en mode USD, le montant saisi est arrondi au
     *    centime, puis reconverti en Fc. L'arrondi au plus proche peut
     *    alors PERDRE quelques Fc : le client a donné exactement le bon
     *    montant, mais la calculatrice affiche « il manque 6,10 Fc ».
     *    Arrondir au centime supérieur garantit que le montant saisi
     *    couvre bien le net à payer.
     *
     * @param {number} value Montant en USD
     * @returns {number} Montant arrondi au centime supérieur
     */
    function ceilCenti(value) {
        var v = core.toNumber(value);
        if (!isFinite(v) || v <= 0) return 0;
        // Le petit epsilon absorb les artefacts de virgule flottante
        // (ex. 0.04 → 4.000000000000001 → on ne veut pas 0.05).
        return Math.ceil(v * 100 - 1e-6) / 100;
    }

    // ── Fidélité : le montant que le client doit réellement donner ────
    /**
     * Renvoie l'état de la remise en points appliquée au panier.
     *
     * ⚠️ Le TTC facturé ne change JAMAIS (`currentTotals.total` part à la
     * DGI et sert de référence au contrôle `Σ paiements == TTC`). Quand des
     * points sont appliqués, le montant que le client donne est le NET À
     * PAYER = TTC − remise.
     *
     * @returns {{active:boolean, remise:number, net:number, total:number}}
     */
    function getFideliteState() {
        var totalFc = (typeof posCart !== 'undefined' && posCart.currentTotals)
            ? (parseFloat(posCart.currentTotals.total) || 0)
            : 0;

        // Sans le module Fidélité, ou sans points appliqués : rien à faire.
        if (typeof Fidelite === 'undefined' || !Fidelite.actif || !(Fidelite.pointsUtilises > 0)) {
            return { active: false, remise: 0, net: totalFc, total: totalFc };
        }

        var remise = core.toNumber(Fidelite.valeurRemise());
        var net = core.toNumber(Fidelite.netAPayer());

        return { active: true, remise: remise, net: net, total: totalFc };
    }

    // ── Calcul ─────────────────────────────────────────────────────────
    /**
     * Garde de séquence : plusieurs appels asynchrones peuvent se répondre
     * dans le désordre ; seul le dernier calcul en cours écrit dans le DOM.
     */
    var calcSeq = 0;

    function updateResults(rate) {
        var totalFc = (typeof posCart !== 'undefined' && posCart.currentTotals)
            ? (parseFloat(posCart.currentTotals.total) || 0)
            : 0;

        var received = core.toNumber($('#calcx-received') ? $('#calcx-received').value : 0);
        var seq = ++calcSeq;

        // ── Fidélité ──────────────────────────────────────────────────
        // Le change se calcule sur le NET À PAYER quand des points sont
        // appliqués (le client ne donne pas le TTC). Sans points, c'est
        // le TTC — le comportement est alors rigoureusement inchangé.
        var fid = getFideliteState();
        var montantDu = fid.active ? fid.net : totalFc;

        // Affichage : TTC facturé (barré) + net à payer
        var recap = $('.calcx-recap');
        var fidBox = $('#calcx-fidelite');
        var recapLabel = $('#calcx-recap-label');
        if (recap) recap.classList.toggle('has-fidelite', fid.active);
        if (fidBox) fidBox.style.display = fid.active ? 'block' : 'none';
        if (recapLabel) {
            recapLabel.textContent = fid.active ? 'Total facturé (TTC)' : 'Total à payer';
        }
        setText('#calcx-total', fmt(totalFc) + ' Fc');
        setText('#calcx-fidelite-remise', fmt(fid.remise) + ' Fc');
        setText('#calcx-fidelite-net', fmt(fid.net) + ' Fc');

        // Le bloc résultat annonce le montant à recevoir : c'est le NET À
        // PAYER quand des points sont appliqués, le TTC sinon.
        var outTotalLabel = $('#calcx-out-total-label');
        if (outTotalLabel) {
            outTotalLabel.textContent = fid.active ? 'Net à payer' : 'Total à payer';
        }

        var hasCart = totalFc > 0;
        var emptyEl = $('#calcx-empty');
        var resultEl = $('#calcx-result');
        if (emptyEl) emptyEl.style.display = hasCart ? 'none' : 'block';
        if (resultEl) resultEl.style.display = hasCart ? 'block' : 'none';

        if (!hasCart) {
            setText('#calcx-total-usd', '—');
            return;
        }

        getDgiRate(false).then(function (payload) {
            if (seq !== calcSeq) return; // un calcul plus récent a pris la main

            var rateLabel = $('#calcx-rate-text');
            if (rateLabel) {
                rateLabel.textContent = payload
                    ? ('1 USD = ' + fmt(payload.rate) + ' Fc' +
                       (payload.source === 'super_admin'
                           ? '  ·  taux super_admin'
                           : (payload.date ? '  ·  taux du ' + formatDate(payload.date) : '  ·  taux DGI du jour')))
                    : 'Taux indisponible — vérifiez la connexion internet.';
            }

            if (!payload) {
                setText('#calcx-total-usd', '—');
                setText('#calcx-out-received', '—');
                setText('#calcx-out-total', fmt(totalFc) + ' Fc');
                setText('#calcx-out-change', '—');
                setText('#calcx-out-change-usd', '—');
                setText('#calcx-out-missing', '—');
                return;
            }

            // ⚠️ Le montant de référence est le NET À PAYER quand des points
            // sont appliqués (`montantDu`), sinon le TTC. Le TTC facturé
            // reste affiché : c'est ce qui part à la DGI.
            setText('#calcx-total-usd', '≈ $' + fmt(montantDu / payload.rate) + ' USD');

            var r = core.computeChange(received, state.unit, payload.rate, montantDu);

            setText('#calcx-out-received',
                state.unit === 'usd' ? (fmt(r.receivedFc) + ' Fc') : (fmt(r.receivedFc) + ' Fc'));
            setText('#calcx-out-total', fmt(r.totalFc) + ' Fc');

            var rowChange = $('#calcx-row-change');
            var rowChangeUsd = $('#calcx-row-change-usd');
            var rowMissing = $('#calcx-row-missing');

            if (r.sufficient) {
                if (rowChange) rowChange.style.display = '';
                if (rowChangeUsd) rowChangeUsd.style.display = '';
                if (rowMissing) rowMissing.style.display = 'none';
                setText('#calcx-out-change', fmt(r.changeFc) + ' Fc');
                setText('#calcx-out-change-usd', '≈ $' + fmt(r.changeUsd) + ' USD');
            } else {
                if (rowChange) rowChange.style.display = 'none';
                if (rowChangeUsd) rowChangeUsd.style.display = 'none';
                if (rowMissing) rowMissing.style.display = '';

                // Si le vendeur n'a rien saisi, on ne dit pas « il manque
                // 70 000 » : on rappelle le montant à encaisser. Le
                // message d'insuffisance n'a de sens qu'une fois un
                // montant saisi.
                var missingLabel = $('#calcx-missing-label');
                var rienSaisi = !(received > 0);
                if (missingLabel) {
                    missingLabel.textContent = rienSaisi
                        ? 'MONTANT À ENCAISSER'
                        : 'MONTANT INSUFFISANT — il manque';
                }
                setText('#calcx-out-missing', fmt(r.missingFc) + ' Fc');
            }
        });
    }

    // ── Unité saisie ───────────────────────────────────────────────────
    function setUnit(unit) {
        state.unit = (unit === 'fc') ? 'fc' : 'usd';

        var usdBtn = $('#calcx-unit-usd');
        var fcBtn = $('#calcx-unit-fc');
        if (usdBtn) usdBtn.classList.toggle('active', state.unit === 'usd');
        if (fcBtn) fcBtn.classList.toggle('active', state.unit === 'fc');

        var input = $('#calcx-received');
        if (input) {
            input.placeholder = (state.unit === 'usd') ? 'Ex: 10' : 'Ex: 5000';
        }

        updateResults();
    }

    // ── Ouverture / fermeture ──────────────────────────────────────────
    var previousBodyOverflow = null;

    function openCalculatrice() {
        var modal = $('#caisse-calculatrice');
        if (!modal) return;

        modal.classList.add('active');
        previousBodyOverflow = document.body.style.overflow;
        document.body.style.overflow = 'hidden';

        // Le montant est saisi à chaque ouverture : on ne laisse pas un
        // ancien montant traîner (il induirait le vendeur en erreur).
        var input = $('#calcx-received');
        if (input) input.value = '';

        setUnit(state.unit);
        updateResults();

        setTimeout(function () {
            if (input) input.focus();
        }, 120);
    }

    function closeCalculatrice() {
        var modal = $('#caisse-calculatrice');
        if (!modal) return;
        modal.classList.remove('active');
        document.body.style.overflow = previousBodyOverflow === null ? '' : previousBodyOverflow;
        previousBodyOverflow = null;
    }

    // ── Initialisation ─────────────────────────────────────────────────
    function init() {
        var modal = $('#caisse-calculatrice');
        if (!modal) return; // pas sur /caisse

        // Bouton « Calculatrice » du panier.
        // ⚠️ `#calculator-toggle` est un <button> : il ne porte plus
        // d'attribut onchange (c'était une case à cocher, qui détournait
        // « Valider la vente » vers l'ancien modal de paiement à taux figé).
        var toggle = $('#calculator-toggle');
        if (toggle) {
            toggle.addEventListener('click', function (e) {
                e.preventDefault();
                openCalculatrice();
            });
        }

        var received = $('#calcx-received');
        if (received) received.addEventListener('input', function () { updateResults(); });

        // ── Fidélité : bouton « Encaisser le net à payer » ─────────────
        // Pré-remplit le montant reçu avec le net à payer (le montant que
        // le client donne réellement). Le vendeur garde la main : il voit
        // le change calculé et valide.
        var fillBtn = $('#calcx-fidelite-fill');
        if (fillBtn) {
            fillBtn.addEventListener('click', function () {
                var fid = getFideliteState();
                if (!fid.active) return;

                var input = $('#calcx-received');
                if (!input) return;

                // Le montant est saisi dans l'unité active : en USD, on
                // convertit le net à payer au taux DGI du jour.
                var value = fid.net;
                if (state.unit === 'usd') {
                    var payload = state.taux;
                    if (!payload || !payload.rate) {
                        getDgiRate(false).then(function (p) {
                            if (!p || !p.rate) {
                                window.alert('Taux indisponible : saisissez le montant en Fc.');
                                return;
                            }
                            state.taux = p;
                            input.value = ceilCenti(fid.net / p.rate);
                            updateResults();
                        });
                        return;
                    }
                    value = fid.net / payload.rate;
                }

                input.value = ceilCenti(value);
                updateResults();
                input.focus();
            });
        }

        var usdBtn = $('#calcx-unit-usd');
        if (usdBtn) usdBtn.addEventListener('click', function () { setUnit('usd'); });

        var fcBtn = $('#calcx-unit-fc');
        if (fcBtn) fcBtn.addEventListener('click', function () { setUnit('fc'); });

        var refresh = $('#calcx-rate-refresh');
        if (refresh) {
            refresh.addEventListener('click', function () {
                state.taux = null;
                getDgiRate(true).then(function () { updateResults(); });
            });
        }

        var reset = $('#calcx-reset');
        if (reset) {
            reset.addEventListener('click', function () {
                var input = $('#calcx-received');
                if (input) input.value = '';
                updateResults();
                if (input) input.focus();
            });
        }

        var validate = $('#calcx-validate');
        if (validate) {
            validate.addEventListener('click', function () {
                var totalFc = (typeof posCart !== 'undefined' && posCart.currentTotals)
                    ? (parseFloat(posCart.currentTotals.total) || 0)
                    : 0;
                if (totalFc <= 0) {
                    alert('Le panier est vide : ajoutez des articles avant d\'encaisser.');
                    return;
                }

                var amount = core.toNumber($('#calcx-received') ? $('#calcx-received').value : 0);
                if (amount <= 0) {
                    alert('Saisissez le montant donné par le client.');
                    return;
                }

                // Le montant encaissé est exprimé en FONDS (c'est l'unité de
                // la facture) : un client qui paie en dollars donne
                // receivedFc, pas receivedUsd.
                var rate = state.taux ? state.taux.rate : 0;
                var amountFc = core.convert(amount, rate, state.unit).amountFc;
                if (!(amountFc > 0)) {
                    alert('Taux indisponible : impossible de calculer le montant encaissé.');
                    return;
                }

                closeCalculatrice();

                // On ouvre le modal d'encaissement et on y pré-remplit le
                // montant donné par le client (en Fc). Le récapitulatif du
                // modal affichera alors la monnaie à rendre.
                if (typeof openInvoiceInfoModal === 'function') {
                    // ⚠️ Si le modal d'informations facture est DÉJÀ ouvert
                    //    (cas du bouton de raccourci « Calculatrice » dans
                    //    ce modal), on ne le rouvre pas : on le refermerait
                    //    pour le rouvrir, ce qui effacerait la saisie du
                    //    caissier (client, NIF, type de facture…).
                    var invoiceModal = document.getElementById('invoice-info-modal');
                    var dejaOuvert = invoiceModal && invoiceModal.classList.contains('active');

                    if (!dejaOuvert) {
                        openInvoiceInfoModal();
                    }

                    // openInvoiceInfoModal() est synchrone : la ligne de
                    // paiement existe déjà quand il rend la main. On
                    // remplace le montant (le total du panier) par le
                    // montant réellement reçu.
                    var amountInput = document.querySelector('#modal-payments-list .modal-payment-amount');
                    if (amountInput) {
                        amountInput.value = amountFc.toFixed(2);
                        amountInput.dispatchEvent(new Event('input', { bubbles: true }));
                    }
                }
            });
        }

        var closeBtn = $('#calcx-close');
        if (closeBtn) closeBtn.addEventListener('click', closeCalculatrice);

        modal.addEventListener('click', function (e) {
            if (e.target === modal) closeCalculatrice();
        });

        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && modal.classList.contains('active')) {
                closeCalculatrice();
            }
        });
    }

    // API publique
    window.CaisseCalculatrice = {
        open: openCalculatrice,
        close: closeCalculatrice,
        getRate: function (force) { return getDgiRate(force); },
        /**
         * Recalcule l'affichage à la demande.
         *
         * ⚠️ À appeler quand le panier ou la remise en points change : le
         * net à payer affiché et le calcul du change en dépendent. Sans
         * cela, la calculatrice pourrait montrer un net à payer périmé si
         * le vendeur modifie les points pendant qu'elle est ouverte.
         */
        refresh: function () { updateResults(); },
        /**
         * Remise à zéro COMPLET de la calculatrice.
         *
         * ⚠️ À appeler après la validation d'une facture : le champ
         *    « Montant donné » et l'unité repartent de zéro, sinon le
         *    vendeur retrouverait le montant de la vente précédente au
         *    moment d'encaisser la suivante.
         */
        reset: function () {
            var input = $('#calcx-received');
            if (input) input.value = '';
            state.unit = 'usd';
            setUnit('usd');
            updateResults();
        }
    };
    window.openCaisseCalculatrice = openCalculatrice;
    window.closeCaisseCalculatrice = closeCalculatrice;

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
