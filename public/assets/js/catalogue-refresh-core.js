/**
 * Rafraîchissement CIBLÉ du catalogue de la caisse — NOYAU PUR (aucun accès au DOM).
 *
 * Pourquoi un fichier séparé : la mise à jour du catalogue en mémoire doit
 * être vérifiable SANS navigateur (cf. tests/js/catalogue-refresh.test.js).
 * L'interface, elle, vit dans `public/assets/js/app.js`.
 *
 * LE PROBLÈME QUE CELA RÉSOLVE
 * ----------------------------
 * Après chaque facture validée, la caisse appelait `loadProducts()`, qui
 * repartait de zéro (`catalogueOffset = 0`, `allProducts = []`) et
 * retéléchargeait TOUT le catalogue par blocs de 2 000.
 *
 * Mesuré à 50 000 produits (base jetable) :
 *
 *      requêtes HTTP   25        JSON transféré   24,35 Mo
 *      temps SQL        7,99 s   latence totale  ≈ 10,0 s par facture
 *
 * Or une vente de 20 articles ne modifie que 20 produits sur 50 000
 * (0,04 %). Le rechargement complet retransmettait 99,96 % d'octets
 * identiques.
 *
 * Le correctif : le serveur renvoie l'état de stock des SEULS produits
 * vendus (`produits_modifies` dans la réponse de `POST /api/vente`), et ce
 * noyau applique ces valeurs EN PLACE sur le catalogue déjà chargé.
 * Résultat : 0 requête, ~3 Ko, et le caissier garde son filtre et sa page.
 *
 * Format : CommonJS si disponible (Node / tests), sinon global navigateur.
 */
(function (root, factory) {
    if (typeof module === 'object' && module.exports) {
        module.exports = factory();
    } else {
        root.CatalogueRefreshCore = factory();
    }
})(typeof self !== 'undefined' ? self : this, function () {
    'use strict';

    /**
     * Construit une table de correspondance id → ligne de stock.
     *
     * @param {Array<{id:number, stock:number, available_stock:number}>} rows
     * @returns {Map<number, object>}
     */
    function buildStockMap(rows) {
        var map = new Map();
        if (!Array.isArray(rows)) {
            return map;
        }
        for (var i = 0; i < rows.length; i++) {
            var row = rows[i];
            if (!row || typeof row !== 'object') continue;
            var id = parseInt(row.id, 10);
            if (!isFinite(id) || id <= 0) continue;
            map.set(id, row);
        }
        return map;
    }

    /**
     * Applique les nouvelles valeurs de stock à UN produit.
     *
     * ⚠️ On ne touche QUE les colonnes de stock : le prix, le nom, le
     * code-barres et l'image ne changent pas après une vente. Un payload
     * plus large ferait grossir la réponse sans bénéfice.
     *
     * @param {object} product L'objet produit du catalogue (MUTÉ).
     * @param {object} row     La ligne de stock renvoyée par le serveur.
     * @returns {boolean} true si le produit a été mis à jour.
     */
    function applyStockToProduct(product, row) {
        if (!product || !row) return false;

        var id = parseInt(row.id, 10);
        if (!isFinite(id) || id <= 0) return false;

        // Le stock est numérique : on normalise pour que les comparaisons
        // de la carte produit (`stock === 0`, `available_stock <= 0`) soient
        // fiables.
        var stock = Number(row.stock);
        var available = Number(row.available_stock);

        if (!isFinite(stock)) return false;
        if (!isFinite(available)) available = stock;

        product.stock = stock;
        product.available_stock = available;

        if (row.nearest_expiration_date !== undefined) {
            product.nearest_expiration_date = row.nearest_expiration_date;
        }

        return true;
    }

    /**
     * Met à jour le catalogue EN PLACE.
     *
     * ⚠️ `allProducts` et `filteredProducts` partagent en général les MÊMES
     * instances d'objets (`filteredProducts` est un `filter()` du tableau
     * `allProducts`). Une seule écriture suffit alors — mais ce n'est pas
     * toujours vrai : après une recherche serveur, `filteredProducts` a été
     * REMPLACÉ par des objets différents. On parcourt donc les deux
     * tableaux : le second passage est sans effet quand les instances sont
     * partagées, et il est nécessaire quand elles ne le sont pas.
     *
     * ⚠️ Un produit vendu mais ABSENT du catalogue n'est PAS ajouté : il
     * n'est pas affiché, donc il n'y a rien à rafraîchir. L'ajouter ferait
     * grossir le catalogue hors du budget de blocs.
     *
     * @param {Array<object>} allProducts      Le catalogue chargé.
     * @param {Array<object>} filteredProducts Le catalogue filtré (peut être le même tableau).
     * @param {Array<object>} rows             Les lignes `produits_modifies`.
     * @returns {number} Le nombre de produits effectivement mis à jour.
     */
    function refreshStockInMemory(allProducts, filteredProducts, rows) {
        var map = buildStockMap(rows);
        if (map.size === 0) {
            return 0;
        }

        // On compte les MISE À JOUR RÉELLES (un id absent ne compte pas),
        // en dédupliquant les ids pour ne pas compter deux fois le même
        // produit partagé entre les deux tableaux.
        var updatedIds = new Set();
        var updated = 0;

        var lists = [allProducts, filteredProducts];
        for (var l = 0; l < lists.length; l++) {
            var list = lists[l];
            if (!Array.isArray(list)) continue;

            for (var i = 0; i < list.length; i++) {
                var product = list[i];
                if (!product) continue;

                var id = parseInt(product.id, 10);
                if (!isFinite(id) || id <= 0) continue;

                var row = map.get(id);
                if (!row) continue;

                if (updatedIds.has(id)) {
                    // Déjà traité (instances partagées) : on s'assure que
                    // l'objet de CE tableau porte bien la valeur à jour.
                    applyStockToProduct(product, row);
                    continue;
                }

                if (applyStockToProduct(product, row)) {
                    updatedIds.add(id);
                    updated++;
                }
            }
        }

        return updated;
    }

    return {
        buildStockMap: buildStockMap,
        applyStockToProduct: applyStockToProduct,
        refreshStockInMemory: refreshStockInMemory,
    };
});
