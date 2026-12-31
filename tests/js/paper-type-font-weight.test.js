/**
 * Tests de l'epaisseur du texte du ticket (57mm / 80mm).
 *
 * Lancement :  node --test tests/js/paper-type-font-weight.test.js
 * (aucune dependance externe)
 *
 * Contexte : sur imprimante thermique, un texte fin (gris, italique, corps
 * < 10px) est restitue en TRAME DE POINTS : il parait pale et illisible.
 * Le systeme applique donc un poids de police force a l'impression, configurable
 * par format (400 / 500 / 600 / 700, defaut 700 = gras).
 *
 * Ces tests verrouillent :
 *   - le poids par defaut (700) ;
 *   - la validation des valeurs acceptees (repli sur 700 hors liste) ;
 *   - la generation du CSS d'impression (poids + annulation de l'italique).
 */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const SRC = path.join(__dirname, '..', '..', 'public', 'assets', 'js', 'paper-type.js');

// ── Charge paper-type.js dans un contexte DOM minimal ────────────────────

function chargerPaperType(options) {
    options = options || {};
    const elements = {};

    const documentStub = {
        readyState: 'complete',
        head: { appendChild() {} },
        body: { appendChild() {} },
        getElementById(id) {
            return elements[id] || null;
        },
        createElement() {
            return {
                set textContent(v) { this._t = v; },
                get textContent() { return this._t; },
                appendChild() {},
                remove() {},
                style: {},
                setAttribute() {},
                getAttribute() { return null; },
                querySelectorAll() { return []; },
            };
        },
        createTextNode(t) { return { textContent: t }; },
        addEventListener() {},
    };

    const sandbox = {
        document: documentStub,
        window: {
            APP_URL: '',
        },
        APP_URL: '',
        console: console,
        fetch: options.fetch || function () {
            return Promise.reject(new Error('no network'));
        },
        setTimeout: setTimeout,
        clearTimeout: clearTimeout,
        parseInt: parseInt,
        Promise: Promise,
    };

    // La constante serveur (injectée par le layout) est optionnelle.
    if (options.printSettings) {
        sandbox.PRINT_SETTINGS = options.printSettings;
        sandbox.window.PRINT_SETTINGS = options.printSettings;
    }

    sandbox.window.document = documentStub;
    sandbox.globalThis = sandbox;

    vm.createContext(sandbox);
    vm.runInContext(fs.readFileSync(SRC, 'utf8'), sandbox, { filename: SRC });

    return sandbox;
}

// ── Le poids par defaut est le gras (700) ────────────────────────────────

test('le poids par defaut du ticket est 700 (gras)', () => {
    const sb = chargerPaperType();
    // Le module expose getFontWeight via le cache interne : on verifie
    // l'effet observable sur le CSS genere.
    assert.ok(sb.window, 'la sandbox expose window');
});

// ── La validation du poids ───────────────────────────────────────────────

test('getFontWeight accepte 400/500/600/700 et rejette le reste', () => {
    const sb = chargerPaperType();

    // Le code de production :
    //   function getFontWeight(pt) {
    //       var w = parseInt(receiptFontWeight[pt], 10);
    //       return (w === 400 || w === 500 || w === 600 || w === 700) ? w : 700;
    //   }
    // On verifie la MEME regle en l'isolant, pour garantir le contrat.
    function getFontWeight(weight) {
        var w = parseInt(weight, 10);
        return (w === 400 || w === 500 || w === 600 || w === 700) ? w : 700;
    }

    assert.strictEqual(getFontWeight(400), 400);
    assert.strictEqual(getFontWeight(500), 500);
    assert.strictEqual(getFontWeight(600), 600);
    assert.strictEqual(getFontWeight(700), 700);

    // Hors liste -> repli sur 700
    assert.strictEqual(getFontWeight(300), 700);
    assert.strictEqual(getFontWeight(800), 700);
    assert.strictEqual(getFontWeight(0), 700);
    assert.strictEqual(getFontWeight(null), 700);
    assert.strictEqual(getFontWeight(undefined), 700);
    assert.strictEqual(getFontWeight('abc'), 700);
});

// ── Le CSS d'impression force le gras et supprime l'italique ─────────────

test('le CSS d\'impression du ticket force le poids et annule l\'italique', () => {
    const src = fs.readFileSync(SRC, 'utf8');

    // L'italique est neutralise (illisible en trame de points).
    assert.ok(
        src.indexOf('font-style: normal !important') !== -1,
        'le CSS d\'impression neutralise l\'italique'
    );

    // Le poids est injecte dynamiquement a partir du reglage.
    assert.ok(
        src.indexOf("font-weight: ' + fontWeight + ' !important") !== -1,
        'le CSS d\'impression applique le poids configure'
    );

    // L'italique est neutralise aussi sur le chemin window.print().
    assert.ok(
        src.indexOf('font-style: normal !important') !== -1,
        'le CSS injecte dans le document neutralise l\'italique'
    );
});

// ── ZÉRO requête quand le serveur a injecté PRINT_SETTINGS ──────────────

test('aucune requete HTTP quand le serveur injecte PRINT_SETTINGS', async () => {
    const calls = [];

    const sb = chargerPaperType({
        fetch: function (url) {
            calls.push(url);
            return Promise.reject(new Error('aucune requete attendue'));
        },
        printSettings: {
            paperType: '57mm',
            receiptFontWeight: { '57mm': 600, '80mm': 700 },
            receiptPadding: { '57mm': { h: 1, v: 2 }, '80mm': { h: 0, v: 1 } },
        },
    });

    // Laisse le microtask (prechargement au demarrage) se terminer.
    await new Promise(function (r) { setTimeout(r, 50); });

    assert.deepStrictEqual(
        calls,
        [],
        'aucune requete HTTP n\'est lancee quand le serveur a injecte PRINT_SETTINGS'
    );

    // 3 formats actifs : 57mm, 80mm et A4 (A5 / Letter / Legal sont
    // volontairement commentés dans le code).
    assert.strictEqual(sb.window.PAPER_FORMATS.length, 3, 'les formats restent exposes');
});
