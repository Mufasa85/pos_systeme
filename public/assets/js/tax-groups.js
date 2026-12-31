/**
 * Nomenclature FACNO des groupes de taxation — accès JS.
 *
 * La liste elle-même NE VIT PAS ICI : elle est injectée par le serveur
 * (`app/views/partials/tax-groups.php` → `window.TAX_GROUPS`), qui la lit dans
 * `App\Core\TaxGroups`. Ce fichier n'expose que les accès.
 *
 * Avant la FACNO v2.0, sept fichiers portaient chacun leur copie de la
 * taxonomie A-P. Un groupe ajouté à la nomenclature (Q, R, S) n'apparaissait
 * alors dans aucune ventilation de facture, sans erreur visible.
 *
 * Forme d'une entrée (voir `TaxGroups::forFront()`) :
 *   { code, key, label, tax, description, ts, vaKey }
 *     code        → lettre du groupe ('A'..'S')
 *     key         → clé HT renvoyée par la DGI ('haa', 'hab', …)
 *     label       → la lettre, telle qu'elle est imprimée entre crochets
 *     tax         → taux de TVA attendu par la DGI pour ce groupe
 *     description → libellé officiel imprimé sur la facture
 *     ts          → clé TS ('tsa', 'tsb', …)
 *     vaKey       → clé TVA ('vaa', 'vab', …)
 *
 * ⚠️ PAS DE REPLI EN DUR. Si `window.TAX_GROUPS` est absent, c'est que le
 *    partial n'a pas été inclus : on le signale, on ne réinvente pas une
 *    taxonomie périmée.
 *
 * Testable hors navigateur : `node --test tests/js/tax-groups.test.js`
 * (`require()` renvoie l'API, dont `.create()` pour injecter une liste).
 */
(function (root, factory) {
    if (typeof module === 'object' && module.exports) {
        module.exports = factory();
    } else {
        root.OsatTaxGroups = factory(root);
    }
})(typeof self !== 'undefined' ? self : this, function (root) {
    'use strict';

    /**
     * Construit une API de nomenclature sur une source de liste.
     *
     * La source est une FONCTION, pas une valeur : la liste est relue au
     * moment de l'appel, donc l'ordre de chargement des scripts ne peut pas
     * figer une liste vide.
     *
     * @param {function(): (Array<Object>|undefined)} getInjected
     * @returns {Object}
     */
    function create(getInjected) {
        var warned = false;

        function resolve() {
            var injected = typeof getInjected === 'function' ? getInjected() : undefined;

            if (!Array.isArray(injected) || injected.length === 0) {
                if (!warned) {
                    warned = true;
                    console.error(
                        '[TaxGroups] window.TAX_GROUPS est absent ou vide : la nomenclature ' +
                        'FACNO n\'a pas été injectée (partial app/views/partials/tax-groups.php). ' +
                        'Les ventilations HT/TVA/TS des factures seront vides.'
                    );
                }
                return [];
            }

            return injected;
        }

        function indexByCode(list) {
            var byCode = {};
            list.forEach(function (group) {
                byCode[String(group.code || '').trim().toUpperCase()] = group;
            });
            return byCode;
        }

        return {
            /**
             * La nomenclature complète, dans l'ordre officiel.
             *
             * @returns {Array<Object>}
             */
            all: function () {
                return resolve();
            },

            /**
             * Une entrée par lettre de groupe, ou null si la lettre est inconnue.
             *
             * @param {string} code
             * @returns {Object|null}
             */
            byCode: function (code) {
                if (code === null || code === undefined) {
                    return null;
                }
                var wanted = String(code).trim().toUpperCase();
                return indexByCode(resolve())[wanted] || null;
            },

            /**
             * Taux de TVA officiel d'un groupe (0 si la lettre est inconnue).
             *
             * ⚠️ Un 0 est ambigu (groupe exonéré OU lettre inconnue) : utiliser
             *    `byCode()` pour distinguer les deux cas.
             *
             * @param {string} code
             * @returns {number}
             */
            rate: function (code) {
                var group = this.byCode(code);
                return group ? Number(group.tax) || 0 : 0;
            },

            /**
             * Libellé officiel d'un groupe (chaîne vide si inconnu).
             *
             * @param {string} code
             * @returns {string}
             */
            label: function (code) {
                var group = this.byCode(code);
                return group ? String(group.description || '') : '';
            },

            /**
             * Les articles d'un panier dont l'étiquette est `code`.
             *
             * Sert aux blocs « EXONERE » / « HORS CHAMP » des tickets : depuis la
             * v2.0 ce sont DEUX blocs distincts (A = exonéré, S = hors champ),
             * alors qu'un seul bloc « EXONERE ET HORS CHAMP » les confondait.
             *
             * @param {Array<Object>} items
             * @param {string} code
             * @returns {Array<Object>}
             */
            itemsOfGroup: function (items, code) {
                if (!Array.isArray(items)) {
                    return [];
                }
                var wanted = String(code || '').trim().toUpperCase();
                var wantedKey = ('ha' + wanted.toLowerCase()).toUpperCase();

                return items.filter(function (item) {
                    var etiquette = String((item && item.tax_etiquette) || '')
                        .trim()
                        .toUpperCase();
                    return etiquette === wanted || etiquette === wantedKey;
                });
            }
        };
    }

    var api = create(function () {
        return root ? root.TAX_GROUPS : undefined;
    });

    // Réservé aux tests : permet d'injecter une liste sans `window`.
    api.create = create;

    return api;
});
