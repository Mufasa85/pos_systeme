/**
 * Tests du module d'accès à la nomenclature FACNO des groupes de taxation.
 *
 * Lancement :  node --test tests/js/tax-groups.test.js
 * (aucune dépendance externe : le module est un noyau sans DOM)
 *
 * Ce qui est verrouillé ici :
 *   - les 19 groupes officiels A..S sont exposés dans l'ordre ;
 *   - une étiquette inconnue ne renvoie NI taux NI libellé inventés ;
 *   - `itemsOfGroup()` sépare A (exonéré) de S (hors champ) ;
 *   - une liste ABSENTE est signalée, pas remplacée par une taxonomie périmée.
 */
const test = require('node:test');
const assert = require('node:assert');
const path = require('node:path');

const TaxGroups = require(path.join(__dirname, '..', '..', 'public', 'assets', 'js', 'tax-groups.js'));

// Nomenclature telle que `App\Core\TaxGroups::forFront()` l'injecte.
function nomenclature() {
    const definitions = [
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
    ];

    return definitions.map(([code, tax, description]) => {
        const lower = code.toLowerCase();
        return {
            code: code,
            key: 'ha' + lower,
            label: code,
            tax: tax,
            description: description,
            ts: 'ts' + lower,
            vaKey: 'va' + lower,
        };
    });
}

function api(liste) {
    return TaxGroups.create(() => liste);
}

// ── Nomenclature exposée ────────────────────────────────────────────────

test('all() expose les 19 groupes officiels dans l\'ordre A..S', () => {
    const groupes = api(nomenclature()).all();

    assert.strictEqual(groupes.length, 19);
    assert.deepStrictEqual(
        groupes.map((g) => g.code),
        ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'I', 'J', 'K', 'L', 'M', 'N', 'O', 'P', 'Q', 'R', 'S']
    );
});

test('les clés DGI suivent la convention du provider (ha/va/ts + lettre)', () => {
    const groupes = api(nomenclature()).all();

    for (const groupe of groupes) {
        const lettre = groupe.code.toLowerCase();
        assert.strictEqual(groupe.key, 'ha' + lettre);
        assert.strictEqual(groupe.vaKey, 'va' + lettre);
        assert.strictEqual(groupe.ts, 'ts' + lettre);
        assert.strictEqual(groupe.label, groupe.code);
    }
});

// ── Lecture d'un groupe ─────────────────────────────────────────────────

test('les groupes ajoutés par la FACNO v2.0 sont lisibles', () => {
    const tax = api(nomenclature());

    assert.strictEqual(tax.rate('Q'), 8);
    assert.strictEqual(tax.label('Q'), 'Taxable 8%');
    assert.strictEqual(tax.rate('R'), 8);
    assert.strictEqual(tax.label('R'), 'TVA marché public à financement extérieur (8%)');
    assert.strictEqual(tax.rate('S'), 0);
    assert.strictEqual(tax.label('S'), 'Hors champ');
});

test('le groupe A ne porte plus que l\'exonéré', () => {
    const tax = api(nomenclature());

    assert.strictEqual(tax.label('A'), 'Exonéré');
    assert.strictEqual(tax.rate('A'), 0);
    assert.notStrictEqual(tax.label('A'), tax.label('S'));
});

test('byCode() ignore la casse et les espaces, et renvoie null si inconnu', () => {
    const tax = api(nomenclature());

    assert.strictEqual(tax.byCode('q').code, 'Q');
    assert.strictEqual(tax.byCode(' Q ').code, 'Q');
    assert.strictEqual(tax.byCode(null), null);
    assert.strictEqual(tax.byCode(undefined), null);
    assert.strictEqual(tax.byCode('CUST1'), null);
});

// ── Étiquette inconnue : aucun montant inventé ───────────────────────────

test('une étiquette inconnue renvoie un taux à 0 et un libellé vide', () => {
    const tax = api(nomenclature());

    assert.strictEqual(tax.rate('CUST1'), 0);
    assert.strictEqual(tax.label('CUST1'), '');
    assert.strictEqual(tax.rate(null), 0);
    assert.strictEqual(tax.label(null), '');
});

test('une étiquette réservée (T..Z) n\'est pas un groupe officiel', () => {
    const tax = api(nomenclature());

    for (const code of ['T', 'U', 'V', 'W', 'X', 'Y', 'Z']) {
        assert.strictEqual(tax.byCode(code), null, `${code} doit rester réservé`);
        assert.strictEqual(tax.rate(code), 0);
    }
});

// ── Filtrage des articles d'un panier ───────────────────────────────────

test('itemsOfGroup() sépare les articles exonérés (A) des hors champ (S)', () => {
    const tax = api(nomenclature());
    const panier = [
        { nom: 'Coca', tax_etiquette: 'A' },
        { nom: 'Riz', tax_etiquette: 'B' },
        { nom: 'Don', tax_etiquette: 'S' },
        { nom: 'Eau', tax_etiquette: 'haa' },
    ];

    assert.deepStrictEqual(
        tax.itemsOfGroup(panier, 'A').map((i) => i.nom),
        ['Coca', 'Eau']
    );
    assert.deepStrictEqual(
        tax.itemsOfGroup(panier, 'S').map((i) => i.nom),
        ['Don']
    );
    assert.deepStrictEqual(
        tax.itemsOfGroup(panier, 'B').map((i) => i.nom),
        ['Riz']
    );
});

test('itemsOfGroup() renvoie un tableau vide sur une entrée invalide', () => {
    const tax = api(nomenclature());

    assert.deepStrictEqual(tax.itemsOfGroup(null, 'A'), []);
    assert.deepStrictEqual(tax.itemsOfGroup([], 'A'), []);
    assert.deepStrictEqual(tax.itemsOfGroup([{ nom: 'X' }], 'A'), []);
});

// ── Liste absente : signalée, jamais remplacée ───────────────────────────

test('une nomenclature absente renvoie une liste vide, pas une taxonomie périmée', () => {
    const erreurs = [];
    const originalError = console.error;
    console.error = (...args) => erreurs.push(args.join(' '));

    let tax;
    try {
        tax = TaxGroups.create(() => undefined);
        assert.deepStrictEqual(tax.all(), []);
        assert.strictEqual(tax.byCode('B'), null);
        assert.strictEqual(tax.rate('B'), 0);
    } finally {
        console.error = originalError;
    }

    assert.strictEqual(erreurs.length, 1, 'l\'absence doit être signalée une fois');
    assert.match(erreurs[0], /TAX_GROUPS/);
});

test('la liste est relue à chaque appel (pas figée au chargement)', () => {
    let source = [];
    const tax = TaxGroups.create(() => source);

    assert.deepStrictEqual(tax.all(), []);

    source = nomenclature();
    assert.strictEqual(tax.all().length, 19);
    assert.strictEqual(tax.rate('Q'), 8);
});
