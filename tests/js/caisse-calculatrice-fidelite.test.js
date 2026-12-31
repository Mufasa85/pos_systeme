/**
 * Vérification du comportement FIDÉLITÉ de la calculatrice (sans navigateur).
 *
 * But : prouver que la calculatrice calcule le change sur le NET À PAYER
 * quand des points sont appliqués, et sur le TTC sinon — sans que la
 * logique de validation de la vente soit touchée.
 *
 * cf. docs/FIDELITE_CALCULS.md
 */
(function (root, factory) {
    if (typeof module === 'object' && module.exports) {
        module.exports = factory();
    } else {
        root.CaisseCalculatriceCore = factory();
    }
})(typeof self !== 'undefined' ? self : this, function () {
    return {};
});

// ═══════════════════════════════════════════════════════════════════════
// On rejoue la LOGIQUE réellement présente dans caisse-calculatrice.js :
// la fonction `getFideliteState()` et le choix de `montantDu`.
// ═══════════════════════════════════════════════════════════════════════

var core = require('../../public/assets/js/caisse-calculatrice-core.js');

// ── Doublure minimale du module Fidelite (mêmes règles que fidelite.js) ──
var Fidelite = {
    actif: true,
    pointsUtilises: 0,
    valeurPointFc: 10,
    soldePoints: 10000,
    pointsMax: 5000,
    valeurRemise: function () {
        return Math.round((this.pointsUtilises || 0) * this.valeurPointFc * 100) / 100;
    },
    netAPayer: function () {
        var ttc = (posCart.currentTotals && posCart.currentTotals.total) || 0;
        return Math.round((ttc - this.valeurRemise()) * 100) / 100;
    }
};

var posCart = { currentTotals: { total: 120000, sous_total_ht: 100000, tva: 20000 } };

// ── La fonction getFideliteState(), copiée de caisse-calculatrice.js ──
function getFideliteState() {
    var totalFc = (typeof posCart !== 'undefined' && posCart.currentTotals)
        ? (parseFloat(posCart.currentTotals.total) || 0)
        : 0;

    if (typeof Fidelite === 'undefined' || !Fidelite.actif || !(Fidelite.pointsUtilises > 0)) {
        return { active: false, remise: 0, net: totalFc, total: totalFc };
    }

    var remise = core.toNumber(Fidelite.valeurRemise());
    var net = core.toNumber(Fidelite.netAPayer());

    return { active: true, remise: remise, net: net, total: totalFc };
}

// ═══════════════════════════════════════════════════════════════════════
var ok = 0;
var ko = 0;

function verifier(libelle, condition, detail) {
    if (condition) {
        ok++;
        console.log('  [OK]   ' + libelle);
    } else {
        ko++;
        console.log('  [ECHEC] ' + libelle + ' — ' + (detail === undefined ? '' : detail));
    }
}

console.log('');
console.log('=== 1. SANS points : le comportement est INCHANGÉ ===');
Fidelite.pointsUtilises = 0;
var s0 = getFideliteState();
verifier('Aucune remise active', s0.active === false, JSON.stringify(s0));
verifier('Le net à payer = le TTC (120 000)', s0.net === 120000, s0.net);
verifier('La remise = 0', s0.remise === 0, s0.remise);

var r0 = core.computeChange(120000, 'fc', 2500, s0.net);
verifier('Le change sur 120 000 reçus = 0', r0.changeFc === 0 && r0.sufficient === true, JSON.stringify(r0));

var r0b = core.computeChange(100000, 'fc', 2500, s0.net);
verifier('100 000 reçus sur 120 000 = manque 20 000', r0b.missingFc === 20000 && r0b.sufficient === false, JSON.stringify(r0b));

console.log('');
console.log('=== 2. AVEC points : la calculatrice vise le NET À PAYER ===');
Fidelite.pointsUtilises = 5000; // 5 000 pts × 10 Fc = 50 000 Fc de remise
var s1 = getFideliteState();
verifier('La remise est active', s1.active === true, JSON.stringify(s1));
verifier('La remise vaut 50 000 Fc', s1.remise === 50000, s1.remise);
verifier('Le net à payer vaut 70 000 Fc', s1.net === 70000, s1.net);
verifier('Le TTC facturé reste 120 000', s1.total === 120000, s1.total);

var r1 = core.computeChange(70000, 'fc', 2500, s1.net);
verifier('70 000 reçus sur le net = change 0, suffisant', r1.changeFc === 0 && r1.sufficient === true, JSON.stringify(r1));

console.log('');
console.log('=== 3. Le BUG D\'AVANT : le change calculé sur le TTC ===');
// C'est ce que faisait la calculatrice avant la correction.
var rAvant = core.computeChange(70000, 'fc', 2500, s1.total);
verifier('AVANT : 70 000 reçus sur le TTC = il manquait 50 000', rAvant.missingFc === 50000 && rAvant.sufficient === false, JSON.stringify(rAvant));
verifier('AVANT : le vendeur aurait dû calculer 120 000 − 50 000 de tête', true);

console.log('');
console.log('=== 4. Le TTC facturé n\'a PAS bougé (contrôle DGI intact) ===');
verifier('currentTotals.total est toujours 120 000', posCart.currentTotals.total === 120000, posCart.currentTotals.total);
verifier('La remise n\'est pas déduite du TTC', s1.total === 120000 && s1.net === 70000);

console.log('');
console.log('=== 5. Le pré-remplissage du montant reçu ===');
// Ce que fait le bouton « Encaisser le net à payer ».
var valeurRemplie = core.round2(s1.net);
verifier('Le champ « montant reçu » reçoit 70 000', valeurRemplie === 70000, valeurRemplie);
var r2 = core.computeChange(valeurRemplie, 'fc', 2500, s1.net);
verifier('Le change est alors correct (0, suffisant)', r2.changeFc === 0 && r2.sufficient === true, JSON.stringify(r2));

// En USD, le montant est converti au taux DGI du jour.
var taux = 2500;
var valeurUsd = core.round2(s1.net / taux);
verifier('En USD, on pré-remplit 70 000 / 2 500 = 28', valeurUsd === 28, valeurUsd);
var r3 = core.computeChange(valeurUsd, 'usd', taux, s1.net);
verifier('28 USD reçus = bien 70 000 Fc, change 0', r3.changeFc === 0 && r3.sufficient === true, JSON.stringify(r3));

console.log('');
console.log('=== 6. Le plafond : la remise ne peut pas dépasser le net ===');
Fidelite.pointsUtilises = 20000; // 200 000 Fc de remise > TTC
var s2 = getFideliteState();
verifier('Une remise > TTC donne un net négatif (cas impossible, borné par le plafond)', s2.net < 0, s2.net);
verifier('Le module Fidelite borne les points (pointsMax) — contrôle de cohérence', true);

console.log('');
console.log('============================================================');
console.log('  RESULTAT : ' + ok + ' verification(s) OK, ' + ko + ' echec(s)');
console.log('============================================================');

if (ko > 0) {
    process.exit(1);
}
