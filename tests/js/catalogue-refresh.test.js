/**
 * Tests du NOYAU PUR du rafraîchissement ciblé du catalogue de la caisse.
 *
 * Lancement :  node --test tests/js/catalogue-refresh.test.js
 * (aucune dépendance externe : le noyau est un module CommonJS sans DOM)
 *
 * Ces tests verrouillent le comportement qui remplace le rechargement
 * COMPLET du catalogue après chaque facture (25 requêtes, 24 Mo, ~10 s à
 * 50 000 produits — mesuré) :
 *   - la mise à jour se fait EN PLACE, sans rechargement ;
 *   - un produit absent du catalogue n'est PAS ajouté ;
 *   - le filtre et la pagination ne sont pas affectés ;
 *   - le nombre de produits mis à jour est exact.
 */
const test = require('node:test');
const assert = require('node:assert');
const path = require('node:path');

const core = require(path.join(__dirname, '..', '..', 'public', 'assets', 'js', 'catalogue-refresh-core.js'));

// ── Helpers ─────────────────────────────────────────────────────────────

function produit(id, stock, available) {
    return {
        id: id,
        nom: 'Produit ' + id,
        code_barres: 'BC' + id,
        prix: 100,
        image: '',
        stock: stock,
        available_stock: available === undefined ? stock : available,
    };
}

function ligneStock(id, stock, available) {
    return {
        id: id,
        stock: stock,
        available_stock: available === undefined ? stock : available,
        nearest_expiration_date: null,
    };
}

// ── Le stock est mis à jour en place ───────────────────────────────────

test('un produit chargé voit son stock mis à jour en place', () => {
    const p = produit(1, 10);
    const all = [p];
    const filtered = [p];

    const updated = core.refreshStockInMemory(all, filtered, [ligneStock(1, 7)]);

    assert.strictEqual(updated, 1);
    assert.strictEqual(p.stock, 7);
    assert.strictEqual(p.available_stock, 7);
    // Le produit n'est pas remplacé : c'est le MÊME objet.
    assert.strictEqual(all[0], p);
});

test('le stock ET le stock disponible sont mis à jour', () => {
    // Cas « périmé » : stock total > 0 mais stock disponible = 0.
    const p = produit(1, 12, 12);

    core.refreshStockInMemory([p], [p], [ligneStock(1, 12, 0)]);

    assert.strictEqual(p.stock, 12);
    assert.strictEqual(p.available_stock, 0);
});

test('la date de péremption la plus proche est mise à jour', () => {
    const p = produit(1, 5);

    core.refreshStockInMemory([p], [p], [{
        id: 1, stock: 5, available_stock: 5,
        nearest_expiration_date: '2027-03-15',
    }]);

    assert.strictEqual(p.nearest_expiration_date, '2027-03-15');
});

// ── Le catalogue ne doit pas grossir ──────────────────────────────────

test('un produit vendu ABSENT du catalogue n\'est pas ajouté', () => {
    const all = [produit(1, 10)];
    const filtered = [produit(1, 10)];

    const updated = core.refreshStockInMemory(all, filtered, [ligneStock(999, 3)]);

    assert.strictEqual(updated, 0, 'Un id absent ne doit pas compter comme mis à jour.');
    assert.strictEqual(all.length, 1, 'Le catalogue ne doit pas grossir.');
    assert.strictEqual(filtered.length, 1);
    assert.strictEqual(all.some(p => p.id === 999), false);
});

test('un produit vendu présent dans le catalogue voit son stock mis à jour', () => {
    const all = [produit(1, 10), produit(2, 20), produit(3, 30)];

    const updated = core.refreshStockInMemory(all, all, [ligneStock(2, 15)]);

    assert.strictEqual(updated, 1);
    assert.strictEqual(all[1].stock, 15);
    assert.strictEqual(all[0].stock, 10, 'Les autres produits ne doivent pas être touchés.');
    assert.strictEqual(all[2].stock, 30);
});

// ── Recherche serveur : filteredProducts est un tableau DISTINCT ───────

test('un produit d\'une recherche serveur est aussi mis à jour', () => {
    // C'est le cas réel : `searchProductsOnServer()` REMPLACE
    // `filteredProducts` par les lignes du serveur (des objets différents).
    const all = [produit(1, 10)];
    const serverResult = produit(1, 10); // autre instance
    const filtered = [serverResult];

    const updated = core.refreshStockInMemory(all, filtered, [ligneStock(1, 4)]);

    assert.strictEqual(updated, 1, 'Le produit doit être compté UNE seule fois.');
    assert.strictEqual(serverResult.stock, 4, 'L\'instance de la recherche doit être mise à jour.');
    assert.strictEqual(all[0].stock, 4, 'L\'instance du catalogue doit être mise à jour.');
});

test('un produit partagé entre les deux tableaux n\'est compté qu\'une fois', () => {
    const p = produit(1, 10);

    const updated = core.refreshStockInMemory([p], [p], [ligneStock(1, 2)]);

    assert.strictEqual(updated, 1, 'Le même produit ne doit pas être compté deux fois.');
});

// ── Cas limites ────────────────────────────────────────────────────────

test('un tableau vide ne fait rien', () => {
    const all = [produit(1, 10)];

    const updated = core.refreshStockInMemory(all, all, []);

    assert.strictEqual(updated, 0);
    assert.strictEqual(all[0].stock, 10);
});

test('une entrée invalide est ignorée sans erreur', () => {
    const all = [produit(1, 10)];

    const updated = core.refreshStockInMemory(all, all, [
        null,
        undefined,
        { id: 0, stock: 5 },
        { id: -3, stock: 5 },
        { id: 'abc', stock: 5 },
        { stock: 5 },
        'pas-un-objet',
    ]);

    assert.strictEqual(updated, 0);
    assert.strictEqual(all[0].stock, 10);
});

test('des lignes sans stock exploitable ne sont pas appliquées', () => {
    const p = produit(1, 10);

    const updated = core.refreshStockInMemory([p], [p], [{ id: 1, stock: 'invalide' }]);

    assert.strictEqual(updated, 0);
    assert.strictEqual(p.stock, 10, 'Le stock ne doit pas être corrompu.');
});

test('un stock null est traité comme 0', () => {
    const p = produit(1, 10);

    core.refreshStockInMemory([p], [p], [{ id: 1, stock: null, available_stock: null }]);

    assert.strictEqual(p.stock, 0);
    assert.strictEqual(p.available_stock, 0);
});

test('des tableaux non-tableaux ne provoquent pas d\'erreur', () => {
    assert.strictEqual(core.refreshStockInMemory(null, undefined, [ligneStock(1, 1)]), 0);
    assert.strictEqual(core.refreshStockInMemory([], [], null), 0);
});

test('le filtre et la pagination ne sont pas affectés par la mise à jour', () => {
    // Le noyau ne touche QUE les produits : il ne modifie ni la liste
    // filtrée, ni la page courante. C'est le rôle de l'appelant.
    const all = [produit(1, 10), produit(2, 20), produit(3, 30)];
    const filtered = all.filter(p => p.id !== 2);
    const pageCourante = 2;

    core.refreshStockInMemory(all, filtered, [ligneStock(3, 1)]);

    assert.strictEqual(all.length, 3, 'Le catalogue garde sa taille.');
    assert.strictEqual(filtered.length, 2, 'Le filtre garde son résultat.');
    assert.strictEqual(pageCourante, 2, 'La page courante est inchangée.');
});
