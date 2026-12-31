/**
 * Non-régression : le taux ne doit apparaître QU'UNE FOIS sur les lignes de
 * ventilation HT/TVA/TS des factures.
 *
 * Lancement :  node --test tests/js/tax-breakdown-no-duplicate-rate.test.js
 *
 * LE BUG
 * -------
 * Les libellés officiels de la FACNO v2.0 portent déjà leur taux
 * (« Taxable 16% », « TVA marché public à financement extérieur (5%) »). Six
 * boucles de rendu — qui dataient de l'époque où les libellés n'en portaient
 * pas — ajoutaient ENCORE le taux derrière :
 *
 *      HT[B] Taxable 16% 16 % :      ← taux en double
 *
 * Ce test verrouille les deux moitiés du contrat :
 *   1. aucun fichier de rendu ne concatène un libellé avec un taux ;
 *   2. rejouée avec la VRAIE nomenclature serveur, la boucle de rendu ne
 *      produit jamais deux pourcentages sur une même ligne.
 *
 * Pourquoi un test STATIQUE (lecture des fichiers) : les boucles vivent dans
 * `app.js` et dans des vues PHP, hors de portée d'un test unitaire. Le jour où
 * quelqu'un rajoute `+ cat.tax + '%'`, ce test tombe.
 */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');

const RACINE = path.join(__dirname, '..', '..');

// Les fichiers qui impriment une ventilation par groupe de taxation.
const FICHIERS_RENDU = [
    'public/assets/js/app.js',
    'public/assets/js/hotel-facturation.js',
    'public/assets/js/recharges.js',
    'app/views/facture.php',
    'app/views/facture-ticket.php',
];

// Nomenclature officielle (mêmes valeurs que app/core/TaxGroups.php).
const GROUPES = [
    ['A', 0, 'Exonéré'],
    ['B', 16, 'Taxable 16%'],
    ['C', 5, 'Taxable 5%'],
    ['D', 0, 'Régimes dérogatoires TVA'],
    ['E', 0, 'Exportation et opérations assimilées'],
    ['F', 16, 'TVA marché public à financement extérieur (16%)'],
    ['G', 5, 'TVA marché public à financement extérieur (5%)'],
    ['H', 0, "Consignation / déconsignation d'emballage"],
    ['I', 0, 'Garantie et caution'],
    ['J', 0, 'Débours'],
    ['K', 0, 'Opérations réalisées par les non-assujettis'],
    ['L', 0, 'Prélèvements sur ventes'],
    ['M', 0, 'Ventes réglementées avec TVA spécifique'],
    ['N', 0, 'TVA spécifique'],
    ['O', 1, 'Taxable 1%'],
    ['P', 1, 'TVA marché public à financement extérieur (1%)'],
    ['Q', 8, 'Taxable 8%'],
    ['R', 8, 'TVA marché public à financement extérieur (8%)'],
    ['S', 0, 'Hors champ'],
].map(([code, tax, description]) => {
    const lower = code.toLowerCase();
    return {
        code,
        key: 'ha' + lower,
        label: code,
        tax,
        description,
        ts: 'ts' + lower,
        vaKey: 'va' + lower,
    };
});

// ── 1. Garde statique ───────────────────────────────────────────────────

// Une ligne de RENDU qui concatène un libellé et un taux.
const LIBELLE = /cat\.(description|desc)\b/;
const TAUX = /cat\.tax|taxRateText|rateTxt/;

test('aucun fichier de rendu ne concatène un libellé avec un taux', () => {
    const fautives = [];

    for (const relatif of FICHIERS_RENDU) {
        const chemin = path.join(RACINE, relatif);
        const lignes = fs.readFileSync(chemin, 'utf8').split('\n');

        lignes.forEach((ligne, index) => {
            // On ignore les commentaires : ils EXPLIQUENT la règle.
            const code = ligne.replace(/\/\/.*$/, '').replace(/<!--.*?-->/g, '');
            if (LIBELLE.test(code) && TAUX.test(code)) {
                fautives.push(`${relatif}:${index + 1}  ${ligne.trim()}`);
            }
        });
    }

    assert.deepStrictEqual(
        fautives,
        [],
        'Ces lignes impriment le taux une 2e fois (le libellé officiel le porte déjà) :\n'
            + fautives.join('\n')
    );
});

test('les fichiers de rendu existent tous (le test statique ne doit pas être vert à vide)', () => {
    for (const relatif of FICHIERS_RENDU) {
        assert.ok(
            fs.existsSync(path.join(RACINE, relatif)),
            `Fichier introuvable : ${relatif}`
        );
    }
});

// ── 2. Garde fonctionnelle ──────────────────────────────────────────────

/**
 * Reproduit la boucle de rendu de `app.js` APRÈS correctif.
 *
 * `mode: 'total'` : étiquette « HT » ou « TOTAL » selon le taux (app.js,
 * facture-ticket.php, hotel-facturation.js).
 * `mode: 'ht'`    : toujours « HT » (recharges.js, facture.php).
 */
function rendre(ha, va, ts, mode) {
    const lignes = [];

    for (const cat of GROUPES) {
        const ht = parseFloat(ha[cat.key]) || 0;
        const vat = parseFloat(va[cat.vaKey]) || 0;
        const tsValue = parseFloat(ts[cat.ts]) || 0;

        if (Math.abs(ht) === 0 && Math.abs(vat) === 0 && Math.abs(tsValue) === 0) {
            continue;
        }

        const prefixe = mode === 'total' && cat.tax === 0 ? 'TOTAL' : 'HT';
        lignes.push(`${prefixe}[${cat.label}] ${cat.description} :`);
        if (Math.abs(tsValue) > 0) {
            lignes.push(`TS[${cat.label}] ${cat.description} :`);
        }
        if (Math.abs(vat) > 0) {
            lignes.push(`TVA[${cat.label}] ${cat.description} :`);
        }
    }

    return lignes;
}

function compterPourcentages(ligne) {
    return (ligne.match(/\d+\s*%/g) || []).length;
}

test('la ventilation ne produit jamais deux pourcentages sur une même ligne', () => {
    // Tous les groupes à la fois, avec des montants non nuls partout.
    const ha = {};
    const va = {};
    const ts = {};
    for (const cat of GROUPES) {
        ha[cat.key] = 1000;
        va[cat.vaKey] = 100;
        ts[cat.ts] = 50;
    }

    for (const mode of ['total', 'ht']) {
        for (const ligne of rendre(ha, va, ts, mode)) {
            assert.ok(
                compterPourcentages(ligne) <= 1,
                `Taux en double (${mode}) : « ${ligne} »`
            );
        }
    }
});

test('un groupe taxable affiche exactement une fois son taux', () => {
    const lignes = rendre({ hab: 40965.52 }, { vab: 7314.8 }, { tsb: 4752 }, 'total');

    assert.deepStrictEqual(lignes, [
        'HT[B] Taxable 16% :',
        'TS[B] Taxable 16% :',
        'TVA[B] Taxable 16% :',
    ]);

    for (const ligne of lignes) {
        assert.strictEqual(compterPourcentages(ligne), 1, `« ${ligne} »`);
    }
});

test('un groupe sans TVA facturée n\'affiche aucun pourcentage', () => {
    const lignes = rendre({ has: 6554.34 }, { vas: 0 }, { tss: 1092.39 }, 'total');

    assert.deepStrictEqual(lignes, [
        'TOTAL[S] Hors champ :',
        'TS[S] Hors champ :',
    ]);

    for (const ligne of lignes) {
        assert.strictEqual(compterPourcentages(ligne), 0, `« ${ligne} »`);
    }
});

test('un groupe à 8 % (Q, nouveau dans la v2.0) affiche bien 8 % une seule fois', () => {
    const lignes = rendre({ haq: 1000 }, { vaq: 80 }, {}, 'total');

    assert.deepStrictEqual(lignes, [
        'HT[Q] Taxable 8% :',
        'TVA[Q] Taxable 8% :',
    ]);
});
