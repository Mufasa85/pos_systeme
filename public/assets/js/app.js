// Banner console
console.log('%cPowered by', 'color: #00bcd4; font-size: 14px; font-weight: bold; font-family: monospace;');
console.log('%c' + String.raw`
 ██████   ██████   █████  ████████
██    ██ ██       ██   ██    ██
██    ██ ███████  ███████    ██
██    ██      ██  ██   ██    ██
 ██████  ███████  ██   ██    ██

`, 'color: #00bcd4; font-size: 16px; font-weight: bold; font-family: monospace;');

const $ = (s) => document.querySelector(s);
const $$ = (s) => document.querySelectorAll(s);

const formatCurrency = (amount) => amount.toFixed(2) + ' Fc';
const PHONE_NUMBER_REGEX = /^0[89]\d{8}$/;

// Types de factures et leurs significations
const INVOICE_TYPES = {
    'FV': 'Facture de Vente',
    'EV': "Fac de Vente à l'exportation",
    'FT': "Facture d'acompte",
    'FA': "Facture d'avoir",
    'EA': "Fac d'avoir à l'exportation",
    'ET': "Fac d'acompte à l'exportation",
};

// Types de clients et leurs descriptions complètes
const CLIENT_TYPES = {
    'PP': 'Personne Physique',
    'PM': 'Personne Morale',
    'PC': 'Personne Physique Commerçante',
    'PL': 'Profession Libérale',
    'AO': 'Ambassades et Organisations Internationales',
};

// Obtenir la description complète du type de client
function getClientTypeLabel(code) {
    return CLIENT_TYPES[code] || code || 'Type inconnu';
}

// Obtenir le label complet du type de facture
function getInvoiceTypeLabel(code) {
    return INVOICE_TYPES[code] || code || 'Facture de Vente';
}

// Types d'exonération et leurs descriptions complètes
const EXONERATION_TYPES = {
    'RAM': 'Avoir suite reprise',
    'RRR': 'Remise,Ristourne,Rabais',
    'RAN': 'Annulation',
    'COR': 'Correction',
};

function getExonerationLabel(code) {
    return EXONERATION_TYPES[code] || code || 'Exonération inconnue';
}

// Libellés des services fournisseurs (recharges Electricité/Eau)
const PROVIDER_SERVICE_LABELS = {
    'ELECTRICITE': 'Electricité',
    'EAU': 'Eau',
};

function getProviderServiceLabel(code) {
    return PROVIDER_SERVICE_LABELS[code] || code || '';
}

// Taux de change USD (sera mis à jour depuis l'API)
let USD_RATE = 0; // Valeur par défaut
let ren = {}

// ── Source du taux de change ─────────────────────────────────────
//
// Le super_admin decide si le POS utilise le taux officiel de la DGI ou un
// taux qu'il fixe pour toute l'enseigne (cf. TauxChangeService).
//
// `window.TAUX_CHANGE` porte l'ETAT EFFECTIF :
//   { rate, source, show_on_invoice, rate_changed, date, label }
//
// `show_on_invoice` = false => le taux n'est PAS officiel : les lignes
// « TAUX DU JOUR » et « Equivalent en USD » sont MASQUEES sur les documents
// (un taux house n'a rien a faire sur une facture).
//
// ⚠️ Ce bloc remplace l'appel direct a `/api/currency` : la source du taux
//    est une decision du super_admin, elle ne se devine pas.
let TAUX_CHANGE = {
    rate: 0,
    source: 'dgi',
    show_on_invoice: true,
    rate_changed: false,
    date: null,
    label: 'taux DGI du jour'
};

// Cache du taux de change: on ne refetch que si le cache a plus de 30 min
const CURRENCY_CACHE_KEY = 'currency_rate_cache';
const CURRENCY_CACHE_TTL = 30 * 60 * 1000; // 30 minutes

function getCachedCurrencyRate() {
    try {
        const raw = localStorage.getItem(CURRENCY_CACHE_KEY);
        if (!raw) return null;
        const cached = JSON.parse(raw);
        if (!cached || !cached.rate || !cached.timestamp) return null;
        if (Date.now() - cached.timestamp > CURRENCY_CACHE_TTL) return null;
        // ⚠️ On renvoie l'ETAT COMPLET (taux + source + masquage), pas
        //    seulement la valeur : le cache doit savoir si le taux doit
        //    figurer sur les documents.
        return cached;
    } catch (e) {
        return null;
    }
}

function setCachedCurrencyRate(rate, source, extra) {
    try {
        // ⚠️ La SOURCE fait partie du cache : un basculement
        //    super_admin <-> dgi doit etre visible tout de suite, pas dans
        //    30 minutes. Sans elle, on garde un taux d'une source périmée.
        localStorage.setItem(CURRENCY_CACHE_KEY, JSON.stringify({
            rate: rate,
            source: source || 'dgi',
            show_on_invoice: (extra && extra.show_on_invoice !== undefined)
                ? extra.show_on_invoice !== false
                : true,
            rate_changed: !!(extra && extra.rate_changed),
            date: (extra && extra.date) || null,
            timestamp: Date.now()
        }));
    } catch (e) {
        // ignore
    }
}

/**
 * Le taux de change EFFECTIF, tel que les ecrans doivent l'afficher.
 *
 * - `show_on_invoice` : faut-il afficher le taux sur les documents ?
 * - `source`         : 'dgi' ou 'super_admin'
 */
function tauxAfficheSurFacture() {
    return TAUX_CHANGE.show_on_invoice !== false;
}

// Charger le taux de change depuis l'API (utilise le cache si valide, sauf si force=true)
async function loadCurrencyRate(force = false) {
    // Si un taux valide est en cache, on l'utilise sans refaire de requête
    if (!force) {
        const cached = getCachedCurrencyRate();
        if (cached) {
            USD_RATE = cached.rate;
            TAUX_CHANGE = {
                rate: cached.rate,
                source: cached.source || 'dgi',
                show_on_invoice: cached.show_on_invoice !== false,
                rate_changed: cached.rate_changed === true,
                date: cached.date || null,
                label: cached.source === 'super_admin' ? 'taux super_admin' : 'taux DGI du jour'
            };
            if (typeof updateCartUSDDisplay === 'function') {
                updateCartUSDDisplay();
            }
            return;
        }
    }

    // Afficher le loader pendant le chargement
    const loaderEl = $('#currency-loader');
    const statusEl = $('#currency-status');
    const totalUsdEl = $('#total-usd');
    if (loaderEl) {
        loaderEl.style.display = 'flex';
        loaderEl.style.minWidth = '80px';
    }

    try {
        // ⚠️ `/api/taux-change` et non `/api/currency` : c'est le SERVEUR
        //    qui sait quelle source le super_admin a choisie (taux officiel
        //    DGI ou taux house). L'API renvoie le taux EFFECTIF et son
        //    origine. `/api/currency` reste le proxy brut de l'API OSAT.
        const res = await fetch(APP_URL + '/api/taux-change', { credentials: 'same-origin' });
        const data = await res.json();

        if (data.success && data.rate > 0) {
            USD_RATE = data.rate;
            TAUX_CHANGE = {
                rate: data.rate,
                source: data.source || 'dgi',
                show_on_invoice: data.show_on_invoice !== false,
                rate_changed: data.rate_changed === true,
                date: data.date || null,
                label: data.label || 'taux DGI du jour'
            };
            setCachedCurrencyRate(data.rate, TAUX_CHANGE.source, {
                show_on_invoice: TAUX_CHANGE.show_on_invoice,
                rate_changed: TAUX_CHANGE.rate_changed,
                date: TAUX_CHANGE.date
            });
        }
    } catch (e) {
        alert("Impossible de charger le taux, veillez verifier votre connexion internet")
        console.warn('[CURRENCY] Impossible de charger le taux, utilisation par défaut:', e);
    } finally {
        // Cacher le loader une fois terminé
        if (loaderEl) {
            loaderEl.style.display = 'none';
        }
        // Afficher l'icône de validation
        if (statusEl) {
            statusEl.style.display = 'inline-flex';
            // Hide it after 2 seconds
            setTimeout(() => {
                statusEl.style.display = 'none';
            }, 2000);
        }
        // Update USD display if cart has items
        if (typeof updateCartUSDDisplay === 'function') {
            updateCartUSDDisplay();
        }
    }
}
const formatPhoneNumber = (phone) => {
    if (!phone || phone.length < 6) return phone;
    const visible = phone.substring(0, 6);
    return visible + '****';
};

// Tronque un nombre à N décimales sans arrondir (gère les erreurs de précision flottante)
const truncateDecimals = (n, decimals = 3) => {
    const sign = n < 0 ? -1 : 1;
    const factor = Math.pow(10, decimals);
    return sign * Math.floor((Math.abs(n) + 1e-9) * factor) / factor;
};

// Formate une quantité pour affichage: 2 décimales si produit au poids, entier sinon
const formatQty = (q, isPoids) => isPoids ? truncateDecimals(q).toFixed(3) : q;

// DGI API Configuration - utilise le proxy local pour eviter CORS
const DGI_API_URL = APP_URL + '/api/dgi';

// ---------------------------------------------------------------------------
// NUMÉRO DE FACTURE — source de vérité unique
// ---------------------------------------------------------------------------
// Le numéro de facture est attribué par le SERVEUR. Il ne doit JAMAIS être
// fabriqué côté client :
//   - un numéro bidon (`FAC-xxxxxx` aléatoire) ne correspond à aucun
//     enregistrement en base ;
//   - c'est la clé `invoice_number` que l'API OSAT mémorise : sans clé
//     stable et valide, la facture devient introuvable côté DGI.
//
// ⚠️ DEUX ÉTAPES, DEUX ENDROITS (2026-12-08)
// ---------------------------------------------------------------------------
// 1. APERÇU — `GET /api/vente/invoice-preview`
//    Sert à AFFICHER un numéro dans la preview, AVANT validation.
//    ⚠️ Ce numéro n'est PAS réservé : il ne consomme pas la séquence.
//    C'est ce qui supprime les TROUS : avant, la preview réservait un
//    numéro définitif, et chaque preview abandonnée en laissait un
//    (mesuré : 4 trous sur 65 numéros, soit 6,2 %, pour 61 factures).
//
// 2. RÉSERVATION — `GET /api/vente/next-invoice`
//    Attribue le numéro DÉFINITIF, de façon ATOMIQUE (table
//    `facture_sequences`). Appelé au moment de la VALIDATION, juste avant
//    l'appel à la DGI — jamais avant, sinon le numéro serait consommé pour
//    une vente qui n'a pas lieu.
//
// ⚠️ Pourquoi la réservation doit précéder l'appel DGI : la clé
//    `invoice_number` est celle que l'OSAT mémorise. Deux caisses
//    simultanées qui partiraient vers la DGI avec la MÊME clé créeraient
//    deux factures introuvables. La réservation atomique les sérialise.
//
// ⚠️ Le numéro réservé DOIT être transmis à POST /api/vente
//    (`numero_facture`) : sans lui, le serveur en réserve un autre et la
//    clé DGI diverge du numéro imprimé.
//
// Donc : si l'API ne renvoie pas de numéro, on remonte une ERREUR explicite
// et l'appelant abandonne l'opération (aucune vente n'est enregistrée).

/**
 * Numéro d'APERÇU — affiché dans la preview, NON réservé.
 *
 * @param {string} flow 'caisse' | 'recharges' | 'hotel'
 * @returns {Promise<string>} Le numéro indicatif
 */
async function fetchInvoicePreview(flow = 'caisse') {
    let res;
    try {
        res = await fetch(APP_URL + '/api/vente/invoice-preview?flow=' + encodeURIComponent(flow));
    } catch (e) {
        console.error('[Facture] Échec réseau /api/vente/invoice-preview:', e);
        throw new Error('Impossible de contacter le serveur pour préparer la facture. Vérifiez la connexion puis réessayez.');
    }

    if (!res.ok) {
        console.error('[Facture] /api/vente/invoice-preview → HTTP ' + res.status);
        throw new Error('Le serveur n\'a pas pu préparer la facture (erreur ' + res.status + ').');
    }

    let data;
    try {
        data = await res.json();
    } catch (e) {
        console.error('[Facture] Réponse non-JSON de /api/vente/invoice-preview:', e);
        throw new Error('Réponse invalide du serveur pour la facture.');
    }

    const invoiceNumber = data && data.invoice_number ? String(data.invoice_number).trim() : '';
    if (!invoiceNumber) {
        console.error('[Facture] /api/vente/invoice-preview n\'a renvoyé aucun numéro :', data);
        throw new Error('Aucun numéro de facture disponible. Réessayez dans un instant.');
    }

    // ⚠️ Ce numéro n'est PAS réservé : il ne doit jamais être transmis à
    //    l'autorité ni enregistré en base. Il est remplacé par le numéro
    //    définitif au moment de la validation.

    return invoiceNumber;
}

/**
 * RÉSERVE un numéro de facture définitif (atomique).
 *
 * À appeler AU MOMENT DE LA VALIDATION, juste avant l'appel à la DGI.
 *
 * @param {string} flow 'caisse' | 'recharges' | 'hotel'
 * @returns {Promise<string>} Le numéro réservé
 */
async function fetchNextInvoiceNumber(flow = 'caisse') {
    let res;
    try {
        res = await fetch(APP_URL + '/api/vente/next-invoice?flow=' + encodeURIComponent(flow));
    } catch (e) {
        console.error('[Facture] Échec réseau /api/vente/next-invoice:', e);
        throw new Error('Impossible de contacter le serveur pour obtenir le numéro de facture. Vérifiez la connexion puis réessayez.');
    }

    if (!res.ok) {
        console.error('[Facture] /api/vente/next-invoice → HTTP ' + res.status);
        throw new Error('Le serveur n\'a pas pu générer de numéro de facture (erreur ' + res.status + ').');
    }

    let data;
    try {
        data = await res.json();
    } catch (e) {
        console.error('[Facture] Réponse non-JSON de /api/vente/next-invoice:', e);
        throw new Error('Réponse invalide du serveur pour le numéro de facture.');
    }

    const invoiceNumber = data && data.invoice_number ? String(data.invoice_number).trim() : '';
    if (!invoiceNumber) {
        console.error('[Facture] /api/vente/next-invoice n\'a renvoyé aucun numéro :', data);
        throw new Error('Aucun numéro de facture disponible. Réessayez dans un instant.');
    }

    return invoiceNumber;
}

// Affiche une erreur « numéro de facture indisponible » à l'utilisateur.
// Utilise le toast de la caisse quand il est présent (page /caisse), sinon
// un alert() — les autres pages (/recharges, /hôtel) n'ont pas ce conteneur.
function showInvoiceNumberError(message) {
    const msg = message || 'Impossible d\'obtenir le numéro de facture.';
    console.error('[Facture] ' + msg);
    const hasToastContainer = typeof document !== 'undefined'
        && document.getElementById('caisse-toast-container');
    if (hasToastContainer && typeof showCaisseToast === 'function') {
        showCaisseToast(msg, 'error', 6000);
    }
    alert(msg);
}

// Fonction pour jouer un beep lors du scan
function playScanBeep() {
    try {
        const audioCtx = new (window.AudioContext || window.webkitAudioContext)();
        const oscillator = audioCtx.createOscillator();
        const gainNode = audioCtx.createGain();

        oscillator.connect(gainNode);
        gainNode.connect(audioCtx.destination);

        oscillator.type = 'sine';
        oscillator.frequency.value = 1000; // 1kHz
        gainNode.gain.setValueAtTime(0.5, audioCtx.currentTime);
        gainNode.gain.exponentialRampToValueAtTime(0.01, audioCtx.currentTime + 0.1);

        oscillator.start();
        oscillator.stop(audioCtx.currentTime + 0.1);
    } catch (e) {
        console.warn('Audio feedback failed:', e);
    }
}

// Variables globales pour les informations du magasin
let STORE_INFO = {
    name: 'SuperMarche Express',
    address: '123 Rue Mohammed V, Casablanca',
    phone: '+212 522 123 456',
    email: '',
    pdv: '',
    ice: '001234567890123',
    rccm: '',
    isf: '',
    nid: '',
    homologation: false,
    logo: ''
};

// Charger les informations du magasin depuis les paramètres
async function loadStoreInfo() {
    try {
        const res = await fetch(APP_URL + '/api/settings');
        if (!res.ok) throw new Error('HTTP ' + res.status);
        const data = await res.json();
        if (!data || data.error) throw new Error(data && data.error ? data.error : 'Reponse invalide');

        STORE_INFO = {
            pdv: data.pdv || STORE_INFO.pdv || '',
            name: data.store_name || STORE_INFO.name,
            address: data.store_address || STORE_INFO.address,
            phone: data.store_phone || STORE_INFO.phone,
            email: data.store_email || STORE_INFO.email || '',
            ice: data.store_ice || STORE_INFO.ice,
            rccm: data.store_rccm || STORE_INFO.rccm || '',
            isf: data.store_isf || STORE_INFO.isf || '',
            nid: data.nid || STORE_INFO.nid || '',
            homologation: data.store_homologation ?? STORE_INFO.homologation ?? false,
            logo: data.store_logo ? (APP_URL + data.store_logo) : (STORE_INFO.logo || '')
        };


    } catch (e) {
        console.warn('Impossible de charger les informations du magasin:', e.message);
    }

    // Charger aussi les types de clients pour le select
    loadClientTypes();
}

// Charger les types de clients depuis l'API
async function loadClientTypes() {
    const typeSelect = document.getElementById('client-type');
    if (!typeSelect) return;

    try {
        const res = await fetch(APP_URL + '/api/client/types');
        const types = await res.json();

        if (Array.isArray(types) && types.length > 0) {
            // Garder la première option "Type client"
            const firstOption = typeSelect.querySelector('option[value=""]');
            typeSelect.innerHTML = '';
            if (firstOption) {
                typeSelect.appendChild(firstOption);
            } else {
                const defaultOpt = document.createElement('option');
                defaultOpt.value = '';
                defaultOpt.textContent = 'Type client';
                typeSelect.appendChild(defaultOpt);
            }

            // Ajouter les types de clients
            types.forEach(type => {
                const option = document.createElement('option');
                option.value = type.id;
                option.textContent = `${type.code} `;
                typeSelect.appendChild(option);
            });
        }
    } catch (e) {
        console.warn('Impossible de charger les types de clients:', e);
    }
}

const posCart = {
    items: [],
    taxRate: 16,
    currentSaleData: null,
    dgiResponse: null,
    allProducts: [],
    currentCategory: 'all',
    viewMode: 'cards',
    currentPage: 1,
    itemsPerPage: 20,
    filteredProducts: [],

    // ⚠️ PAGINATION CÔTÉ SERVEUR (correctif P5).
    // Le catalogue n'est PLUS chargé en entier : à 50 000 produits, cela
    // faisait 3,2 Mo de JSON et 50 000 objets JS en mémoire (≈ 200 Mo de
    // RAM dans le V8). On charge par blocs de `catalogueChunkSize`, et on
    // complète en arrière-plan pendant que le caissier travaille.
    /**
     * Le nombre de produits par bloc dans le catalogue de la caisse.
     *
     * ⚠️ MESURÉ à 50 000 produits dans un magasin (base jetable) :
     * le coût dominant est le NOMBRE de requêtes HTTP, pas le SQL.
     *
     *      limit   requêtes   SQL total   avec réseau (~80 ms/req.)
     *        200       250     77,8 s       97,8 s
     *      1 000        50     15,9 s       19,9 s
     *      2 000        25      8,2 s       10,2 s
     *
     *    2 000 correspond au plafond serveur (`Product::MAX_PAGE_SIZE`).
     *    Au-delà, le serveur plafonnerait et renverrait moins de lignes
     *    que demandé : le client tournerait alors en rond sans
     *    avancer.
     *
     *    Le poids d'une réponse (0,73 Mo de JSON, ~1,6 Mo de RAM PHP)
     *    reste sans danger avec le `memory_limit` de 512 Mo.
     */
    catalogueChunkSize: 2000,
    catalogueOffset: 0,
    catalogueTotal: 0,
    catalogueComplete: false,
    catalogueLoading: false,
    catalogueSearchTerm: '',

    // Nombre de requêtes `/api/produits/page` EN COURS. Le loader du
    // catalogue (à côté du compteur) reste visible tant qu'une requête est
    // en cours OU que le catalogue se complète en arrière-plan : plusieurs
    // requêtes peuvent se chevaucher (chargement initial, complétion en
    // arrière-plan, recherche serveur).
    cataloguePending: 0,

    // Vrai tant que le catalogue n'est pas entièrement chargé (1er bloc +
    // complétion en arrière-plan). Évite un clignotement du loader entre
    // le premier bloc et la suite.
    catalogueBackgroundActive: false,

    // Vrai quand le stock affiché peut être PERIMÉ : le rafraîchissement
    // ciblé a échoué, le serveur ne renvoyait pas `produits_modifies`, ou
    // une vente a été refusée pour stock insuffisant.
    //
    // On ne recharge PAS tout le catalogue à chaque vente (25 requêtes,
    // 24 Mo, ~10 s à 50 000 produits — mesuré) : on le recharge UNE fois,
    // au retour du focus de l'onglet (cf. `scheduleStaleCatalogueReload()`).
    catalogueStale: false,

    init() {
        if ($('#category-filter')) {
            $('#category-filter').addEventListener('change', (e) => {
                if ($('#product-search')) {
                    this.filterProducts($('#product-search').value, e.target.value);
                } else {
                    this.filterProducts('', e.target.value);
                }
            });

            // Charger les produits quand on est sur la page caisse
            if ($('#products-grid')) {
                this.loadProducts();
            }
        }

        // ── Relecture du catalogue au retour du focus ────────────────
        // ⚠️ Le catalogue n'est PLUS rechargé après chaque facture : seul
        // le stock des produits vendus est mis à jour, en place (cf.
        // `refreshStockInMemory()`).
        //
        // Mais si ce rafraîchissement a échoué (réseau coupé, serveur d'une
        // version antérieure, vente refusée pour stock insuffisant), le
        // stock affiché peut être périmé. On NE recharge pas tout à chaque
        // vente (cela coûterait ≈ 10 s à 50 000 produits) : on attend le
        // retour au focus de l'onglet, où le caissier est susceptible de
        // relancer une vente.
        //
        // ⚠️ `header.php` a son propre listener `visibilitychange` (pour la
        // réhydratation de la boutique) : les deux sont indépendants.
        document.addEventListener('visibilitychange', () => {
            if (document.hidden) return;
            if (!this.catalogueStale) return;
            if (this.catalogueLoading) return; // un chargement est déjà en cours
            this.catalogueStale = false;
            this.loadProducts();
        });

        if ($('#product-search')) {
            $('#product-search').addEventListener('input', (e) => {
                const category = $('#category-filter') ? $('#category-filter').value : 'all';
                this.filterProducts(e.target.value, category);
            });

            // Scanner code-barres USB : le scanner agit comme un clavier,
            // tape le code rapidement puis envoie Enter. Si le texte saisi
            // correspond exactement au code-barres d'un produit, on l'ajoute
            // directement au panier sans ouvrir le modal caméra.
            $('#product-search').addEventListener('keydown', (e) => {
                if (e.key !== 'Enter') return;
                const barcode = e.target.value.trim();
                if (!barcode) return;
                // ⚠️ Le produit peut être sur une page du catalogue qui n'a
                // pas encore été chargée : on interroge alors le serveur
                // (le code-barres est indexé → 0,2 ms).
                //
                // ⚠️ ATTENTION (migration 2026_12_05) : le code-barres
                //    n'est plus unique globalement. Le catalogue en mémoire
                //    ne contient QUE les produits de MA boutique, donc
                //    `known` ne peut être qu'un produit de ma boutique :
                //    le risque de vendre le produit d'une autre boutique
                //    est écarté ici aussi.
                const known = this.allProducts.find(p => p.code_barres === barcode);
                if (known) {
                    e.preventDefault();
                    this.addToCart(known.id);
                    e.target.value = '';
                    const category = $('#category-filter') ? $('#category-filter').value : 'all';
                    this.filterProducts('', category);
                    // Feedback sonore
                    if (typeof playScanBeep === 'function') playScanBeep();
                    if ('vibrate' in navigator) navigator.vibrate(80);
                } else {
                    this.addToCartByBarcode(barcode);
                }
            });
        }

        if ($('#client-number')) {
            $('#client-number').addEventListener('keypress', (e) => {
                if (e.key === 'Enter') {
                    e.preventDefault();
                    searchClientByNumero();
                }
            });
        }

        if ($('#products-table')) {
            initProductsTabs();
        }
    },

    /**
     * Affiche le loader du catalogue (à côté du compteur de produits).
     *
     * @param {string} [text] Libellé affiché à côté du spinner
     * @param {boolean} [resetProgress] Vide la progression (X / Y) : la
     *        progression ne concerne que le téléchargement du catalogue,
     *        pas une recherche serveur.
     */
    showCatalogueLoader(text, resetProgress = false) {
        this.cataloguePending++;
        const el = $('#products-loader');
        if (!el) return;
        const label = el.querySelector('.products-loader-text');
        if (label && text) label.textContent = text;
        if (resetProgress) {
            const progress = el.querySelector('.products-loader-progress');
            if (progress) progress.textContent = '';
        }
        el.classList.add('active');
        el.setAttribute('aria-hidden', 'false');
    },

    /**
     * Met à jour le libellé du loader du catalogue (sans le masquer).
     *
     * @param {string} text
     */
    updateCatalogueLoaderText(text) {
        const el = $('#products-loader');
        if (!el) return;
        const label = el.querySelector('.products-loader-text');
        if (label) label.textContent = text;
    },

    /**
     * Met à jour la progression (X / Y) affichée à côté du spinner.
     * Purement visuelle : elle n'est pas annoncée aux lecteurs d'écran.
     *
     * @param {number} loaded
     * @param {number} total
     */
    updateCatalogueLoaderProgress(loaded, total) {
        const el = $('#products-loader');
        if (!el) return;
        const progress = el.querySelector('.products-loader-progress');
        if (progress) progress.textContent = total ? ` ${loaded}/${total}` : '';
    },

    /**
     * Masque le loader du catalogue — UNIQUEMENT quand la dernière
     * requête en cours est terminée.
     */
    hideCatalogueLoader() {
        this.cataloguePending = Math.max(0, this.cataloguePending - 1);
        // La complétion en arrière-plan garde le loader visible : on ne le
        // masque que si PLUS AUCUNE requête n'est en cours ET que le
        // catalogue est complet.
        if (this.cataloguePending > 0 || this.catalogueBackgroundActive) return;
        const el = $('#products-loader');
        if (!el) return;
        el.classList.remove('active');
        el.setAttribute('aria-hidden', 'true');
        const progress = el.querySelector('.products-loader-progress');
        if (progress) progress.textContent = '';
    },

    async loadProducts() {
        try {
            // ⚠️ On charge le catalogue PAR BLOCS (pagination serveur).
            // L'ancien code faisait `fetch('/api/produits')` et chargeait
            // TOUT le catalogue en mémoire : à 50 000 produits, 3,2 Mo de
            // JSON et ≈ 200 Mo de RAM dans le V8.
            this.catalogueOffset = 0;
            this.catalogueTotal = 0;
            this.catalogueComplete = false;
            this.allProducts = [];
            // Le loader reste affiché du 1er bloc jusqu'à la fin de la
            // complétion en arrière-plan : il ne doit pas clignoter entre
            // les deux phases.
            this.catalogueBackgroundActive = true;

            await this.loadCatalogueChunk();

            this.currentPage = 1;
            this.filteredProducts = this.allProducts;
            this.renderProducts(this.allProducts);

            // La suite est chargée en arrière-plan : le caissier peut
            // travailler pendant que les pages arrivent.
            this.loadCatalogueInBackground();
        } catch (e) {
            console.error('Failed fetching products:', e);
            this.catalogueBackgroundActive = false;
            this.hideCatalogueLoader();
            if ($('#products-grid')) $('#products-grid').innerHTML = '<div class="empty-state">Erreur de chargement</div>';
        }
    },

    /**
     * Met à jour le stock des produits vendus, EN PLACE.
     *
     * ⚠️ C'est le remplacement du rechargement COMPLET du catalogue après
     * chaque facture. Avant, `confirmSale()` appelait `loadProducts()`,
     * qui repartait de zéro et retéléchargeait tout le catalogue par blocs
     * de 2 000 : 25 requêtes, 24 Mo et ≈ 10 s de latence à 50 000
     * produits (mesuré, base jetable).
     *
     * Le serveur renvoie dans sa réponse de vente (`produits_modifies`)
     * l'état de stock des SEULS produits vendus : on l'applique ici, sans
     * requête, et le caissier garde son filtre, sa recherche et sa page.
     *
     * @param {Array<{id:number, stock:number, available_stock:number}>} rows
     *   Lignes `produits_modifies` de la réponse de vente.
     * @returns {number} Le nombre de produits effectivement mis à jour.
     */
    refreshStockInMemory(rows) {
        if (!Array.isArray(rows) || rows.length === 0) {
            // Rien à rafraîchir : on ne touche à rien (et le catalogue
            // reste chargé, ce qui est le but).
            return 0;
        }

        // Le noyau pur (testable sans navigateur) porte la logique.
        // cf. public/assets/js/catalogue-refresh-core.js
        const core = (typeof window !== 'undefined' && window.CatalogueRefreshCore)
            ? window.CatalogueRefreshCore
            : null;

        let updated = 0;
        if (core) {
            updated = core.refreshStockInMemory(
                this.allProducts,
                this.filteredProducts,
                rows
            );
        } else {
            // Repli : le noyau n'est pas chargé (script manquant). On applique
            // la mise à jour directement — mieux vaut un stock à jour qu'un
            // stock faux.
            console.warn('CatalogueRefreshCore absent : mise à jour du stock en repli.');
            const map = new Map();
            rows.forEach(r => {
                if (r && r.id) map.set(parseInt(r.id, 10), r);
            });
            const apply = (list) => {
                (list || []).forEach(p => {
                    if (!p) return;
                    const row = map.get(parseInt(p.id, 10));
                    if (!row) return;
                    p.stock = Number(row.stock) || 0;
                    p.available_stock = Number(row.available_stock) || 0;
                    updated++;
                });
            };
            apply(this.allProducts);
            apply(this.filteredProducts);
        }

        if (updated > 0) {
            // On re-rend la page AFFICHÉE pour que le badge « Rupture » /
            // « Périmé » suive immédiatement. `renderProducts()` conserve
            // `currentPage` et le filtre courant.
            this.renderProducts(this.filteredProducts.length ? this.filteredProducts : this.allProducts);
        }

        return updated;
    },

    /**
     * Marque le catalogue comme « à relire ».
     *
     * ⚠️ Cette méthode ne recharge RIEN tout de suite : le rechargement
     * complet coûte 25 requêtes et ≈ 10 s à 50 000 produits — exactement
     * le problème qu'on corrige. La relecture se fait au RETOUR DU FOCUS de
     * l'onglet (cf. le listener `visibilitychange` dans `init()`), donc une
     * seule fois et au moment où ça ne bloque pas le caissier.
     *
     * On ne pré-charge PAS non plus en tâche de fond : 25 requêtes en
     * arrière-plan pendant que le caissier travaille, c'est le même coût
     * que la latence qu'on cherche à supprimer.
     */
    scheduleStaleCatalogueReload() {
        this.catalogueStale = true;
    },

    /**
     * Charge UN bloc du catalogue (pagination serveur).
     *
     * @param {string} search Terme de recherche ('' = tout le catalogue)
     * @returns {Promise<Array>} Les produits chargés
     */
    async loadCatalogueChunk(search = '') {
        if (this.catalogueLoading) {
            return [];
        }
        this.catalogueLoading = true;
        this.showCatalogueLoader(
            this.allProducts.length ? 'Chargement...' : 'Chargement des produits...'
        );

        try {
            const params = new URLSearchParams({
                limit: String(this.catalogueChunkSize),
                offset: String(this.catalogueOffset),
            });
            if (search) {
                params.set('search', search);
            }

            const res = await fetch(APP_URL + '/api/produits/page?' + params.toString());
            const data = await res.json();
            const rows = Array.isArray(data.rows) ? data.rows : [];

            this.catalogueTotal = Number(data.total) || 0;
            this.allProducts = this.allProducts.concat(rows);
            this.catalogueOffset += rows.length;
            this.catalogueComplete = this.catalogueOffset >= this.catalogueTotal;

            const countEl = $('#products-count');
            if (countEl) {
                const suffix = this.catalogueComplete
                    ? ''
                    : ` (${this.allProducts.length} / ${this.catalogueTotal} chargés)`;
                countEl.textContent = `${this.catalogueTotal} produit${this.catalogueTotal > 1 ? 's' : ''}${suffix}`;
            }

            // Le loader affiche la progression du téléchargement quand
            // le catalogue n'est pas encore complet.
            if (!this.catalogueComplete) {
                this.updateCatalogueLoaderText('Chargement...');
                this.updateCatalogueLoaderProgress(
                    this.allProducts.length,
                    this.catalogueTotal
                );
            } else {
                this.updateCatalogueLoaderProgress(0, 0);
            }

            return rows;
        } catch (e) {
            console.error('Failed fetching catalogue chunk:', e);
            return [];
        } finally {
            this.catalogueLoading = false;
            this.hideCatalogueLoader();
        }
    },

    /**
     * Charge le reste du catalogue en arrière-plan, bloc par bloc.
     *
     * ⚠️ La recherche du caissier ne filtre QUE les produits déjà
     * chargés : si le terme ne donne rien en mémoire, `filterProducts()`
     * interroge le serveur (repli). C'est ce qui permet de trouver un
     * produit situé sur une page jamais chargée.
     */
    async loadCatalogueInBackground() {
        // Le loader reste visible PENDANT toute la complétion en
        // arrière-plan : il ne doit pas clignoter entre deux blocs.
        // (`catalogueBackgroundActive` est déjà à `true` depuis
        // `loadProducts()` : le loader ne disparaît pas entre les blocs.)
        this.updateCatalogueLoaderText('Chargement...');
        try {
            while (!this.catalogueComplete) {
                const rows = await this.loadCatalogueChunk(this.catalogueSearchTerm);
                if (rows.length === 0) {
                    // Plus rien à charger : on évite une boucle infinie si le
                    // total annoncé ne correspond pas à ce qui est renvoyé.
                    this.catalogueComplete = true;
                    break;
                }
                // On ne ré-affiche que si l'utilisateur n'a pas saisi de filtre
                // (sinon on écraserait sa recherche en cours).
                if (!this.catalogueSearchTerm) {
                    this.filteredProducts = this.allProducts;
                    this.renderProducts(this.allProducts);
                }
            }
        } finally {
            this.catalogueBackgroundActive = false;
            this.hideCatalogueLoader();
        }
    },

    filterProducts(search, category = null) {
        if (category) this.currentCategory = category;
        const q = search.toLowerCase();
        const filtered = this.allProducts.filter(p => {
            const matchQuery = p.nom.toLowerCase().includes(q) || p.code_barres.includes(q);
            const matchCat = this.currentCategory === 'all' || p.categorie === this.currentCategory;
            return matchQuery && matchCat;
        });
        this.currentPage = 1;
        this.filteredProducts = filtered;
        this.renderProducts(filtered);

        // ⚠️ REPLI SERVEUR : si la recherche ne donne rien en mémoire, le
        // produit est peut-être sur une page du catalogue qui n'a pas
        // encore été chargée (à 50 000 produits, c'est le cas le plus
        // fréquent). On interroge alors le serveur.
        if (search && search.length >= 2 && filtered.length === 0 && !this.catalogueLoading) {
            this.searchProductsOnServer(search);
        }
    },

    /**
     * Recherche un produit sur le serveur (repli de `filterProducts()`).
     *
     * ⚠️ N'affiche QUE les résultats de la recherche : le caissier doit
     *    voir le produit qu'il cherche, pas la liste filtrée en mémoire.
     */
    async searchProductsOnServer(search) {
        this.catalogueSearchTerm = search;
        this.showCatalogueLoader('Recherche...', true);
        try {
            const params = new URLSearchParams({
                limit: '50',
                offset: '0',
                search: search,
            });
            const res = await fetch(APP_URL + '/api/produits/page?' + params.toString());
            const data = await res.json();
            const rows = Array.isArray(data.rows) ? data.rows : [];

            if (rows.length > 0) {
                this.currentPage = 1;
                this.filteredProducts = rows;
                this.renderProducts(rows);
            }
        } catch (e) {
            console.error('Server search failed:', e);
        } finally {
            this.hideCatalogueLoader();
        }
    },

    renderProducts(list) {
        const grid = $('#products-grid');
        const countEl = $('#products-count');
        if (!grid) return;

        this.filteredProducts = list;
        const total = list.length;
        if (countEl) {
            // ⚠️ Quand la grille affiche TOUT le catalogue, le compteur
            // principal annonce le TOTAL du catalogue (pas le nombre de
            // produits déjà chargé) : le suffixe précise l'avancement.
            // Avec une recherche filtrée, le compte reste celui du filtre.
            const isFullCatalogue = list === this.allProducts;
            if (isFullCatalogue) {
                const suffix = !this.catalogueComplete
                    ? ` (${this.allProducts.length} / ${this.catalogueTotal} chargés)`
                    : '';
                countEl.textContent = `${this.catalogueTotal} produit${this.catalogueTotal > 1 ? 's' : ''}${suffix}`;
            } else {
                countEl.textContent = `${total} produit${total > 1 ? 's' : ''}`;
            }
        }

        const start = (this.currentPage - 1) * this.itemsPerPage;
        const pageItems = list.slice(start, start + this.itemsPerPage);

        let html = this.buildProductList(pageItems);
        grid.innerHTML = html || '<div class="empty-state">Aucun produit trouvé</div>';
        this.renderPagination(total);
    },

    buildProductList(list) {
        const isCardView = this.viewMode === 'cards';
        const isMobile = window.matchMedia('(max-width: 767px)').matches;
        let html = '';

        if (isCardView) {
            html = list.map(p => this.productCardHtml(p)).join('');
            if (!isMobile && list.length < this.itemsPerPage) {
                for (let i = list.length; i < this.itemsPerPage; i++) {
                    html += `<div class="product-card placeholder-card hide-on-mobile" style="opacity: 0.2; cursor: default; min-height: 130px; background: #e8e8e8; border: 2px dashed #bbb; display: flex; align-items: center; justify-content: center; border-radius: 8px;" title="Emplacement réservé"><span style="color: #999; font-size: 11px;">Vide</span></div>`;
                }
            }
        } else {
            html = list.map(p => this.productRowHtml(p)).join('');
        }
        return html;
    },

    productCardHtml(p) {
        const name = p.nom || 'Sans nom';
        const price = parseFloat(p.prix) || 0;
        const barcode = p.code_barres || 'N/A';
        const stock = parseInt(p.stock) || 0;
        const image = p.image || '';
        const isOutOfStock = stock === 0;
        const availableStock = parseFloat(p.available_stock !== undefined ? p.available_stock : stock);
        const isExpired = stock > 0 && availableStock <= 0;
        const isBlocked = isOutOfStock || isExpired;
        const badge = isExpired
            ? '<div class="stock-badge expired-badge">Périmé</div>'
            : (isOutOfStock ? '<div class="stock-badge out-of-stock-badge">Rupture de stock</div>' : '');

        return `
        <div class="product-card ${isBlocked ? 'out-of-stock' : ''}"
             onclick="${isBlocked ? 'event.stopPropagation()' : 'posCart.addToCart(' + p.id + ')'}">
          <div class="product-image">
            ${image ? `<img src="${image}" alt="${name}" loading="lazy">` : '<svg width="40" height="50" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><path d="M6 2L3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4z"></path><line x1="3" y1="6" x2="21" y2="6"></line><path d="M16 10a4 4 0 0 1-8 0"></path></svg>'}
          </div>
          <div class="product-info">
            <div class="name">${name}</div>
            <div class="price">${formatCurrency(price)}</div>
            <div class="barcode-display">${barcode}</div>
            ${badge}
          </div>
        </div>
        `;
    },

    productRowHtml(p) {
        const name = p.nom || 'Sans nom';
        const price = parseFloat(p.prix) || 0;
        const barcode = p.code_barres || 'N/A';
        const stock = parseInt(p.stock) || 0;
        const category = p.categorie || '';
        const isOutOfStock = stock === 0;
        const availableStock = parseFloat(p.available_stock !== undefined ? p.available_stock : stock);
        const isExpired = stock > 0 && availableStock <= 0;
        const isBlocked = isOutOfStock || isExpired;
        const badge = isExpired
            ? '<span class="stock-badge expired-badge">Périmé</span>'
            : (isOutOfStock ? '<span class="stock-badge out-of-stock-badge">Rupture</span>' : '');

        return `
        <div class="product-row ${isBlocked ? 'out-of-stock' : ''}"
             onclick="${isBlocked ? 'event.stopPropagation()' : 'posCart.addToCart(' + p.id + ')'}">
          <div class="product-row-main">
            <div class="product-row-name">${name}</div>
            <div class="product-row-meta">
              <span class="product-row-barcode">${barcode}</span>
              ${category ? `<span class="product-row-category">${category}</span>` : ''}
              ${badge}
            </div>
          </div>
          <div class="product-row-price">${formatCurrency(price)}</div>
        </div>
        `;
    },

    setViewMode(mode) {
        this.viewMode = mode === 'rows' ? 'rows' : 'cards';
        const grid = $('#products-grid');
        if (grid) {
            grid.classList.toggle('list-view', this.viewMode === 'rows');
            grid.classList.toggle('grid-view', this.viewMode === 'cards');
        }
        this.currentPage = 1;
        const list = this.filteredProducts.length ? this.filteredProducts : this.allProducts;
        this.renderProducts(list);
    },

    goToPage(page) {
        const totalPages = Math.ceil(this.filteredProducts.length / this.itemsPerPage) || 1;
        if (page < 1 || page > totalPages) return;
        this.currentPage = page;
        this.renderProducts(this.filteredProducts);
    },

    renderPagination(total) {
        const pagEl = $('#products-pagination');
        if (!pagEl) return;
        const totalPages = Math.ceil(total / this.itemsPerPage) || 1;
        if (totalPages <= 1) {
            pagEl.innerHTML = '';
            return;
        }

        let html = '<button type="button" class="page-btn" onclick="posCart.goToPage(' + (this.currentPage - 1) + ')"' + (this.currentPage === 1 ? ' disabled' : '') + '>&laquo;</button>';

        // Construire une liste intelligente : 1, ..., voisinage, ..., totalPages
        const pages = [1, totalPages];
        const start = Math.max(2, this.currentPage - 1);
        const end = Math.min(totalPages - 1, this.currentPage + 1);
        for (let i = start; i <= end; i++) {
            if (!pages.includes(i)) pages.push(i);
        }
        pages.sort((a, b) => a - b);

        let lastPage = 0;
        pages.forEach(i => {
            if (i - lastPage > 1) {
                html += '<span class="page-ellipsis">...</span>';
            }
            html += '<button type="button" class="page-btn' + (i === this.currentPage ? ' active' : '') + '" onclick="posCart.goToPage(' + i + ')">' + i + '</button>';
            lastPage = i;
        });

        html += '<button type="button" class="page-btn" onclick="posCart.goToPage(' + (this.currentPage + 1) + ')"' + (this.currentPage === totalPages ? ' disabled' : '') + '>&raquo;</button>';
        pagEl.innerHTML = html;
    },

    __oldRenderProducts(list) {
        const grid = $('#products-grid');
        if (!grid) return;

        let html = list.map(p => {
            const name = p.nom || 'Sans nom';
            const price = parseFloat(p.prix) || 0;
            const barcode = p.code_barres || 'N/A';
            const stock = parseInt(p.stock) || 0;
            const image = p.image || '';
            const isOutOfStock = stock === 0;
            const availableStock = parseFloat(p.available_stock !== undefined ? p.available_stock : stock);
            const isExpired = stock > 0 && availableStock <= 0;
            const isBlocked = isOutOfStock || isExpired;
            const badge = isExpired
                ? '<div class="stock-badge expired-badge">Périmé</div>'
                : (isOutOfStock ? '<div class="stock-badge out-of-stock-badge">Rupture de stock</div>' : '');

            return `
            <div class="product-card ${isBlocked ? 'out-of-stock' : ''}" 
                 onclick="${isBlocked ? 'event.stopPropagation()' : 'posCart.addToCart(' + p.id + ')'}">
              <div class="product-image">
                ${image ? `<img src="${image}" alt="${name}" onerror="this.parentElement.innerHTML='<svg width=\\'40\\\' height=\\'50\\\' viewBox=\\'0 0 24 24\\\' fill=\\'none\\\' stroke=\\'currentColor\\\' stroke-width=\\'1.5\\\'><path d=\\'M6 2L3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4z\\\'></path><line x1=\\'3\\\' y1=\\'6\\\' x2=\\'21\\\' y2=\\'6\\\'></line><path d=\\'M16 10a4 4 0 0 1-8 0\\\'></path></svg>'">` : '<svg width="40" height="50" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><path d="M6 2L3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4z"></path><line x1="3" y1="6" x2="21" y2="6"></line><path d="M16 10a4 4 0 0 1-8 0"></path></svg>'}
              </div>
              <div class="product-info">
                <div class="name">${name}</div>
                <div class="price">${formatCurrency(price)}</div>
                <div class="barcode-display">${barcode}</div>
                ${badge}
              </div>
            </div>
            `;
        });

        // Compléter jusqu'à 20 cartes avec des placeholders (PC/Tablette uniquement, pas mobile)
        const targetCards = 20;
        const currentCards = html.length;
        const isMobile = window.matchMedia('(max-width: 767px)').matches;
        if (!isMobile && currentCards < targetCards) {
            for (let i = currentCards; i < targetCards; i++) {
                html.push(`<div class="product-card placeholder-card hide-on-mobile" style="opacity: 0.2; cursor: default; min-height: 130px; background: #e8e8e8; border: 2px dashed #bbb; display: flex; align-items: center; justify-content: center; border-radius: 8px;" title="Emplacement réservé"><span style="color: #999; font-size: 11px;">Vide</span></div>`);
            }
        }

        grid.innerHTML = html.join('') || '<div class="empty-state">Aucun produit trouvé</div>';
    },

    // Variable pour suivre le produit en attente de poids
    pendingPoidsProduct: null,

    /**
     * Récupère un produit par son id (repli quand il n'est pas en mémoire).
     *
     * @param {number} id
     * @returns {Promise<object|null>}
     */
    async fetchProductById(id) {
        try {
            const res = await fetch(APP_URL + '/api/produit/' + encodeURIComponent(id));
            if (!res.ok) {
                return null;
            }
            const product = await res.json();
            if (product && product.id) {
                this.allProducts.push(product);
                return product;
            }
            return null;
        } catch (e) {
            console.error('fetchProductById failed:', e);
            return null;
        }
    },

    /**
     * Ajoute au panier un produit identifié par son code-barres.
     *
     * ⚠️ Utilisé quand le produit n'est pas encore en mémoire : le
     * catalogue est chargé par blocs, donc un article scanné peut
     * appartenir à une page pas encore téléchargée.
     *
     * ⚠️ SCOPÉ À LA BOUTIQUE (migration 2026_12_05) : le code-barres
     *    n'est plus unique globalement. Le serveur renvoie :
     *      - 404 : le code n'existe PAS dans ma boutique (il peut exister
     *        dans une autre) → message explicite, RIEN n'est ajouté au
     *        panier ;
     *      - 409 : le code existe dans PLUSIEURS boutiques (cas du
     *        super_admin) → un CHOIX est demandé, on ne devine pas.
     */
    async addToCartByBarcode(barcode) {
        try {
            const res = await fetch(APP_URL + '/api/produit?code_barres=' + encodeURIComponent(barcode));
            const data = await res.json().catch(() => ({}));

            if (res.status === 409 && data.error === 'code_barres_ambigu') {
                // Le super_admin doit choisir la boutique : on ne vend pas
                // le produit d'une boutique au hasard.
                this.handleAmbiguousBarcode(data, barcode);
                return;
            }

            if (!res.ok) {
                if (typeof showCaisseToast === 'function') {
                    showCaisseToast(
                        'Code-barres introuvable dans votre boutique',
                        'error',
                        4000
                    );
                } else {
                    alert('Code-barres introuvable dans votre boutique');
                }
                return;
            }

            const product = data;
            if (!product || !product.id) {
                return;
            }

            // On le mémorise : les recherches suivantes le trouveront
            // sans repasser par le serveur.
            this.allProducts.push(product);

            const input = $('#product-search');
            if (input) {
                input.value = '';
            }
            this.addToCart(product.id);
            const category = $('#category-filter') ? $('#category-filter').value : 'all';
            this.filterProducts('', category);
            if (typeof playScanBeep === 'function') playScanBeep();
            if ('vibrate' in navigator) navigator.vibrate(80);
        } catch (e) {
            console.error('addToCartByBarcode failed:', e);
        }
    },

    /**
     * Cas « le code-barres existe dans plusieurs boutiques » (super_admin).
     *
     * ⚠️ Aucun produit n'est ajouté au panier tant que le choix n'est
     *    pas fait : deviner la boutique, c'est risquer de vendre le
     *    mauvais produit (le bug que la migration 2026_12_05 corrige).
     *
     * @param {object} data    Réponse 409 du serveur (`matches`)
     * @param {string} barcode Code-barres scanné
     */
    handleAmbiguousBarcode(data, barcode) {
        const matches = Array.isArray(data.matches) ? data.matches : [];

        if (typeof showCaisseToast !== 'function') {
            alert('Ce code-barres existe dans plusieurs boutiques : ' +
                matches.map(m => m.shop_name || ('boutique ' + m.shop_id)).join(', '));
            return;
        }

        const liste = matches
            .map(m => (m.shop_name || 'Boutique ' + m.shop_id) + ' — ' + m.nom)
            .join(' | ');

        showCaisseToast('Code-barres présent dans plusieurs boutiques : ' + liste, 'error', 8000);
    },

    // Ajouter un produit au panier (gère le cas des produits au poids)
    addToCart(id) {
        const product = this.allProducts.find(p => p.id == id);
        if (!product) {
            // ⚠️ Le produit n'est pas en mémoire : le catalogue est chargé
            // par blocs, il peut être sur une page pas encore téléchargée.
            // On le récupère au lieu d'échouer en silence.
            this.fetchProductById(id).then((p) => {
                if (p) {
                    this.addToCart(p.id);
                }
            });
            return;
        }

        // Vérifier le stock avant d'ajouter
        const currentStock = parseInt(product.stock) || 0;
        const availableStock = parseFloat(product.available_stock !== undefined ? product.available_stock : currentStock);
        const existingInCart = this.items.find(i => i.produit_id == id);
        const currentQtyInCart = existingInCart ? existingInCart.quantite : 0;

        // Si stock épuisé ou quantité au panier dépasse le stock
        if (currentStock === 0) {
            // Afficher une notification visuelle
            this.showStockNotification(product.nom, 0);
            return;
        }

        // Si le produit est périmé (stock total > 0 mais stock disponible = 0)
        if (currentStock > 0 && availableStock <= 0) {
            this.showStockNotification(product.nom + ' (produit périmé)', 0);
            return;
        }

        // Si le produit est au poids (pas "unite"), ouvrir le modal de poids
        if (product.product_type === 'coupe') {
            // Vérifier aussi le stock pour les produits au poids
            if (currentStock <= 0) {
                this.showStockNotification(product.nom, 0);
                return;
            }
            this.pendingPoidsProduct = product;
            openPoidsModal(product);
            return;
        }

        // Vérifier si on ne dépasse pas le stock disponible
        if (currentQtyInCart >= currentStock) {
            this.showStockNotification(product.nom, currentStock);
            return;
        }

        // Produit standard (à l'unité)
        if (existingInCart) {
            existingInCart.quantite++;
        } else {
            this.items.push({
                produit_id: product.id,
                nom: product.nom,
                prix: parseFloat(product.prix),
                quantite: 1,
                maxStock: product.stock,
                tax_rate: parseFloat(product.tax_rate) || 0,
                tax_etiquette: product.tax_etiquette || '',
                product_type: product.product_type || 'unite',
                prod_service: product.prod_service || '',
                remise_type: product.remise_type || '%',
                remise_value: parseFloat(product.remise_value) || 0,
                taxe_specifique_type: product.taxe_specifique_type || '%',
                taxe_specifique_value: parseFloat(product.taxe_specifique_value) || 0,
            });
        }
        this.renderCart();
    },

    // Afficher une notification quand le stock est épuisé
    showStockNotification(productName, availableStock) {
        // Créer ou mettre à jour la notification
        let notification = document.getElementById('stock-notification');
        if (!notification) {
            notification = document.createElement('div');
            notification.id = 'stock-notification';
            notification.style.cssText = 'position: fixed; top: 20px; right: 20px; background: linear-gradient(135deg, #f44336 0%, #c62828 100%); color: white; padding: 12px 20px; border-radius: 8px; font-size: 14px; font-weight: 500; box-shadow: 0 4px 12px rgba(0,0,0,0.3); z-index: 10000; display: flex; align-items: center; gap: 8px; animation: slideIn 0.3s ease;';
            document.body.appendChild(notification);
        }

        notification.innerHTML = `
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <circle cx="12" cy="12" r="10"></circle>
                <line x1="12" y1="8" x2="12" y2="12"></line>
                <line x1="12" y1="16" x2="12.01" y2="16"></line>
            </svg>
            <span>Stock épuisé: ${productName}</span>
        `;

        notification.style.display = 'flex';

        // Auto-hide après 3 secondes
        setTimeout(() => {
            if (notification) {
                notification.style.animation = 'fadeOut 0.3s ease';
                setTimeout(() => {
                    if (notification) notification.style.display = 'none';
                }, 300);
            }
        }, 3000);
    },

    // Ajouter un produit au poids après confirmation du modal
    addPoidsToCart(quantite) {
        if (!this.pendingPoidsProduct) return;

        const product = this.pendingPoidsProduct;
        this.pendingPoidsProduct = null;

        // Chercher si le produit existe déjà dans le panier
        const existing = this.items.find(i => i.produit_id == product.id);
        if (existing) {
            existing.quantite += parseFloat(quantite);
        } else {
            this.items.push({
                produit_id: product.id,
                nom: product.nom,
                prix: parseFloat(product.prix),
                quantite: parseFloat(quantite),
                maxStock: product.stock,
                tax_rate: parseFloat(product.tax_rate) || 0,
                tax_etiquette: product.tax_etiquette || '',
                product_type: 'poids',
                prod_service: product.prod_service || '',
                remise_type: product.remise_type || '%',
                remise_value: parseFloat(product.remise_value) || 0,
                taxe_specifique_type: product.taxe_specifique_type || '%',
                taxe_specifique_value: parseFloat(product.taxe_specifique_value) || 0,
            });
        }
        this.renderCart();
    },

    updateQty(id, delta) {
        const item = this.items.find(i => i.produit_id == id);
        if (!item) return;
        item.quantite += delta;
        if (item.quantite <= 0) {
            this.items = this.items.filter(i => i.produit_id != id);
        }
        this.renderCart();
    },

    removeFromCart(id) {
        this.items = this.items.filter(i => i.produit_id != id);
        this.renderCart();
    },

    clearCart() {
        this.items = [];
        this.clientNumber = '';
        this.currentClient = null;
        this.currentSejour = null;

        // ⚠️ Les totaux repartent de zéro : sans ça, le panier vide
        //    afficherait encore le TTC et le NET À PAYER de la vente
        //    précédente (et le Total à payer de la calculatrice).
        //    La forme est celle de `calculateCartTotals()`.
        this.currentTotals = {
            sous_total_ht: 0,
            tva: 0,
            total: 0,
            taxe_specifique: 0
        };

        // ⚠️ La remise en points repart de zéro aussi : le client de la
        //    vente précédente ne doit pas « laisser » une remise appliquée
        //    sur la vente suivante. cf. Fidelite.resetApresVente().
        if (typeof Fidelite !== 'undefined' && typeof Fidelite.resetApresVente === 'function') {
            Fidelite.resetApresVente();
        }

        // ⚠️ La calculatrice repart de zéro : sans ça, le vendeur
        //    retrouverait le montant encaissé de la vente précédente dans
        //    le champ « Montant donné par le client ».
        if (typeof window.CaisseCalculatrice !== 'undefined'
            && typeof window.CaisseCalculatrice.reset === 'function') {
            window.CaisseCalculatrice.reset();
        }

        // Le panier repart de zéro : le brouillon restauré n'est plus le
        // contexte de la prochaine vente (il reste 'ouvert' côté serveur,
        // donc toujours reprenable).
        // cf. caisse-brouillons.js → resetCurrentBrouillon()
        if (typeof resetCurrentBrouillon === 'function') {
            resetCurrentBrouillon();
        }
        const clientInput = $('#client-number');
        if (clientInput) clientInput.value = '';
        const clientDisplay = $('#client-name-display');
        if (clientDisplay) clientDisplay.remove();
        this.renderCart();
    },

    /**
     * Sélectionne un séjour hôtelier pour imputer la prochaine vente comme extra.
     * Appelée depuis le bouton "Imputer à un séjour" dans l'UI de la caisse.
     *
     * Comportement : on stocke le séjour dans this.currentSejour, puis on
     * affiche un toast en haut de la page (showCaisseToast) plutôt qu'un
     * bloc persistant dans le panier (ancien #cart-sejour-indicator qui
     * était juste au-dessus de "Valider la vente"). Pour annuler, on
     * re-passe null et un second toast s'affiche.
     */
    setCurrentSejour(sejour) {
        this.currentSejour = sejour;
        if (typeof showCaisseToast === 'function') {
            if (sejour) {
                const chambre = sejour.chambre_numero || '?';
                const client = (sejour.guest_prenom ? sejour.guest_prenom + ' ' : '') + (sejour.guest_nom || '');
                const line = `Séjour imputé sur la chambre ${chambre} — ${client.trim() || 'client'} (séjour #${sejour.id})`;
                showCaisseToast(line, 'info');
            } else {
                showCaisseToast('Séjour désélectionné', 'info');
            }
        }
        // Compat descendante : si l'ancien indicateur existe
        // encore dans le DOM, on le masque pour éviter qu'il
        // reste visible.
        const ind = $('#cart-sejour-indicator');
        if (ind) ind.style.display = 'none';
    },

    toggleCalcMode(enabled) {
        this.calcMode = enabled;
        const toggle = $('#calculator-toggle');
        if (enabled) {
            toggle.classList.add('active');
        } else {
            toggle.classList.remove('active');
        }
    },

    updateClientNumber(number) {
        this.clientNumber = number;
        // Recherche automatique du client
        if (number && number.length >= 8) {
            this.lookupClient(number);
        } else {
            // Effacer le nom affiché si le numéro est vide ou trop court
            const clientDisplay = $('#client-name-display');
            if (clientDisplay) clientDisplay.remove();
        }
    },

    async lookupClient(numero) {
        try {
            const res = await fetch(APP_URL + '/api/client/lookup?numero=' + encodeURIComponent(numero));
            const data = await res.json();

            if (data.found && data.client) {
                // Client trouvé - remplir automatiquement les champs
                this.currentClient = data.client;

                // Remplir le champ nom avec le nom du client
                const nomInput = $('#client-nom');
                if (nomInput) {
                    nomInput.value = data.client.nom || '';
                    nomInput.style.borderColor = '#10b981';
                    nomInput.style.background = '#f0fdf4';
                }

                this.displayClientName(data.client);
            } else {
                // Client non trouvé - ouvrir le modal pour créer
                this.currentClient = null;
                openNewClientModal(numero);
            }
        } catch (e) {
            console.error('Erreur lookup client:', e);
        }
    },

    displayClientName(client) {
        // Remplir le champ nom avec le nom du client
        const nomInput = $('#client-nom');
        if (nomInput) {
            nomInput.value = client.nom || '';
            nomInput.style.borderColor = '#10b981';
            nomInput.style.background = '#f0fdf4';
        }

        // Ajouter badge de confirmation
        const existing = $('#client-name-display');
        if (existing) existing.remove();

        const clientNumberSection = $('.client-number-section');
        if (clientNumberSection) {
            const display = document.createElement('div');
            display.id = 'client-name-display';
            display.style.cssText = 'margin-top: 0.5rem; padding: 0.4rem 0.6rem; background: linear-gradient(135deg, #10b981 0%, #059669 100%); border-radius: 6px; font-size: 0.75rem; color: white; display: flex; align-items: center; gap: 0.4rem; font-weight: 500;';
            display.innerHTML = `
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path>
                    <polyline points="22 4 12 14.01 9 11.01"></polyline>
                </svg>
                <span>${client.nom} <span style="opacity: 0.7;">â€¢ ${client.code_client}</span></span>
            `;
            clientNumberSection.appendChild(display);
        }
    },

    calculateSpecificTaxUnit(item) {
        const price = parseFloat(item.prix) || 0;
        const value = parseFloat(item.taxe_specifique_value) || 0;
        return item.taxe_specifique_type === 'CDF' ? value : price * (value / 100);
    },

    calculateItemTTC(item, quantityOverride = null) {
        const price = parseFloat(item.prix) || 0;
        const quantity = quantityOverride !== null ? quantityOverride : (parseFloat(item.quantite) || 0);
        const taxRate = parseFloat(item.tax_rate) || 0;
        const specificTaxUnit = this.calculateSpecificTaxUnit(item);
        const vatOnPriceUnit = price * (taxRate / 100);
        const vatOnSpecificTaxUnit = specificTaxUnit * (taxRate / 100);
        const lineHT = price * quantity + specificTaxUnit + vatOnSpecificTaxUnit;
        const unitTTC = price + specificTaxUnit + vatOnPriceUnit + vatOnSpecificTaxUnit;

        return {
            priceHT: price,
            quantity,
            specificTaxUnit,
            specificTaxTotal: specificTaxUnit,
            vatOnPriceTotal: vatOnPriceUnit * quantity,
            vatOnSpecificTaxTotal: vatOnSpecificTaxUnit * quantity,
            taxTotal: (vatOnPriceUnit + vatOnSpecificTaxUnit) * quantity,
            lineHT,
            lineTTC: lineHT,
            unitTTC
        };
    },

    getSpecificTaxLabel(item) {
        const value = parseFloat(item.taxe_specifique_value) || 0;
        if (value <= 0) return '';
        return item.taxe_specifique_type === 'CDF'
            ? ` <span style="color:#b45309;font-weight:700;">[TS]</span> ${formatCurrency(value)} `
            : ` <span style="color:#b45309;font-weight:700;">[TS]</span> ${value}% `;
    },

    calculateCartTotals() {
        let sousTotalHT = 0;
        let tva = 0;
        let total = 0;
        let taxeSpecifique = 0;

        for (const item of this.items) {
            const calc = this.calculateItemTTC(item);
            sousTotalHT += calc.lineHT;
            tva += calc.taxTotal;
            total += calc.lineTTC;
            taxeSpecifique += calc.specificTaxTotal;
        }

        return {
            sous_total_ht: Math.round(sousTotalHT * 100) / 100,
            tva: Math.round(tva * 100) / 100,
            total: Math.round(total * 100) / 100,
            taxe_specifique: Math.round(taxeSpecifique * 100) / 100
        };
    },

    renderCart() {
        const cartItems = $('#cart-items');
        if (!cartItems) return;
        if (this.items.length === 0) {
            cartItems.innerHTML = `
              <div class="cart-empty">
                <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="opacity: 0.3;">
                  <circle cx="9" cy="21" r="1"></circle>
                  <circle cx="20" cy="21" r="1"></circle>
                  <path d="M1 1h4l2.68 13.39a2 2 0 0 0 2 1.61h9.72a2 2 0 0 0 2-1.61L23 6H6"></path>
                </svg>
                <span>Ajoutez des produits au panier</span>
              </div>
            `;
            $('#show-preview').disabled = true;
        } else {
            cartItems.innerHTML = this.items.map(item => {
                const isPoids = (item.product_type === 'coupe' || item.product_type === 'poids');
                const unitLabel = isPoids ? 'Unite' : 'Unite';
                const step = isPoids ? 0.5 : 1;
                const discountLabel = item.remise_value > 0
                    ? (item.remise_type === 'CDF'
                        ? ` - ${formatCurrency(item.remise_value)} `
                        : ` - ${item.remise_value}% `)
                    : '';
                const specificTaxLabel = this.getSpecificTaxLabel(item);
                const itemCalc = this.calculateItemTTC(item);
                return `
              <div class="cart-item">
                <div class="info">
                  <div class="name">${item.nom}</div>
                  <div class="price">${formatCurrency(item.prix)} / ${unitLabel}<small style="color:var(--success);font-weight:600;">${discountLabel}</small><small style="color:#b45309;font-weight:600;">${specificTaxLabel}</small></div>
                </div>
                <div class="quantity-controls">
                  <button onclick="posCart.updateQty(${item.produit_id}, -${step})">-</button>
                <span>${formatQty(item.quantite, isPoids)}</span>
                  <button onclick="posCart.updateQty(${item.produit_id}, ${step})">+</button>
                </div>
                <div class="item-total">${formatCurrency(itemCalc.lineTTC)}</div>
                <button class="remove-item" onclick="posCart.removeFromCart(${item.produit_id})">
                  <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <line x1="18" y1="6" x2="6" y2="18"></line>
                    <line x1="6" y1="6" x2="18" y2="18"></line>
                  </svg>
                </button>
              </div>
            `;
            }).join('');
            $('#show-preview').disabled = false;

            this.currentTotals = this.calculateCartTotals();

            $('#subtotal').textContent = formatCurrency(this.currentTotals.sous_total_ht);
            $('#total').textContent = formatCurrency(this.currentTotals.total);

            // Afficher l'équivalent USD (taux dynamique depuis API)
            const totalUsd = this.currentTotals.total / USD_RATE;
            const totalUsdEl = $('#total-usd');
            if (totalUsdEl) {
                totalUsdEl.textContent = '≈ $' + totalUsd.toFixed(2) + ' USD';
            }

            // ── Fidélité : lignes de remise et de net à payer ───────────────
            // ⚠️ `this.currentTotals.total` n'est JAMAIS modifié : c'est le
            //    montant FACTURÉ (celui de la DGI). Les points sont un mode
            //    de règlement : ils s'affichent à côté, pas à la place.
            this.majAffichageFidelite();
        }
    },

    /**
     * Affiche la remise en points et le net à payer dans le panier.
     *
     * ⚠️ Ne modifie JAMAIS `currentTotals.total` : ce montant part dans le
     * payload DGI (`amount`) et sert de référence au contrôle de la somme des
     * paiements. C'est le TTC facturé, pas le net à payer.
     */
    majAffichageFidelite() {
        const zone = document.getElementById('cart-fidelite');
        if (!zone) return;

        if (typeof Fidelite === 'undefined' || !Fidelite.actif || Fidelite.pointsUtilises <= 0) {
            zone.style.display = 'none';
            zone.innerHTML = '';

            // On retire le barrage du TTC : sans points, le TTC affiché est
            // bien le montant à payer (comportement d'origine).
            const row = document.getElementById('cart-total-row');
            if (row) {
                row.classList.remove('has-fidelite');
                const label = row.querySelector('span:first-child');
                if (label) label.textContent = 'TOTAL TTC';
            }
            return;
        }

        const remise = Fidelite.valeurRemise();
        const net = Fidelite.netAPayer();

        // ── Le TTC facturé est BARRÉ en rouge ──────────────────────────
        // Il reste le montant facturé (DGI), mais le vendeur doit voir
        // d'un coup d'œil que ce n'est PAS ce que le client donne.
        const totalRow = document.getElementById('cart-total-row');
        if (totalRow) {
            totalRow.classList.add('has-fidelite');
            const label = totalRow.querySelector('span:first-child');
            if (label) label.textContent = 'TOTAL TTC (facturé)';
        }

        zone.style.display = 'block';
        zone.innerHTML = `
            <div style="display: flex; justify-content: space-between; align-items: center; font-size: 0.8rem; color: #166534; margin-top: 6px;">
                <span>Points fidélité (${Fidelite.pointsUtilises} pts)</span>
                <span style="font-weight: 600;">− ${formatCurrency(remise)}</span>
            </div>
            <div style="display: flex; justify-content: space-between; align-items: center; font-size: 0.9rem; font-weight: 700; color: #0f172a; border-top: 1px solid #e2e8f0; margin-top: 6px; padding-top: 6px;">
                <span>NET À PAYER</span>
                <span style="font-size: 1.05rem; color: #0B5E88;">${formatCurrency(net)}</span>
            </div>
        `;
    },

    // Appeler l'API DGI pour valider la facture
    async validateWithDGI() {
        try {
            // S'assurer qu'on dispose d'un numéro de facture stable AVANT
            // d'appeler OSAT. C'est cette clé (invoice_number) que l'API OSAT
            // mémorise : si la DGI est indisponible, OSAT met la demande en
            // attente et la rejoue plus tard sous cette même clé. Sans clé
            // stable, la facture devient introuvable côté DGI.
            //
            // ⚠️ RÉSERVATION DU NUMÉRO DÉFINITIF — c'est le SEUL moment où
            //    la séquence est consommée.
            //
            //    Le numéro d'aperçu de la preview ne vaut rien : il n'est
            //    pas réservé. On réserve donc ICI, au moment de la
            //    validation, juste avant l'appel à OSAT. C'est ce qui :
            //      - évite les TROUS (une preview abandonnée ne consomme
            //        rien) ;
            //      - garantit que deux caisses simultanées partent vers la
            //        DGI avec deux clés DIFFÉRENTES (la réservation est
            //        atomique) ;
            //      - assure que la clé OSAT est celle qui sera imprimée
            //        et enregistrée.
            //
            // ⚠️ Aucun numéro de secours n'est fabriqué ici : si le serveur
            //    n'attribue pas de numéro, on remonte une erreur et la vente
            //    est abandonnée (jamais de facture fantôme côté DGI).
            try {
                this.currentInvoiceNum = await fetchNextInvoiceNumber('caisse');
            } catch (e) {
                console.error('[DGI] Numéro de facture indisponible:', e);
                return { success: false, message: e.message };
            }

            // Obtenir le nom du vendeur
            const sellerName = (typeof CURRENT_USER !== 'undefined' && CURRENT_USER.fullName) ? CURRENT_USER.fullName : STORE_INFO.name;

            // Récupérer les infos client pour la DGI
            const clientNom = $('#client-nom')?.value || (this.currentClient?.nom || '');
            const acheteurTypeText = $('#modal-client-type option:checked')?.textContent || (this.currentClient?.type_description || '');
            // Extraire juste les initiales (ex: "PP - Particulier" -> "PP")
            const acheteurTypeInitiales = acheteurTypeText.split(' - ')[0].trim() || '';

            const clientNif = $('#client-nif')?.value || (this.currentClient?.nif || '');
            const clientNumero = $('#client-number')?.value || (this.clientNumber || '');
            const clientAddress = $('#client-address')?.value || (this.currentClient?.adresse || '');

            // Récupérer le type de facture et les références documents
            const invoiceType = document.getElementById('invoice-type')?.value || 'FV';
            const invoiceRefs = getModalRefDocs();
            const refFacture = document.getElementById('modal-invoice-num')?.value || '';
            const exoneration = document.getElementById('modal-exoneration')?.value || '';

            // Logique de négation: si la facture N'est PAS FA ou EA, on envoie
            // les quantités et le total en négatif à l'API DGI
            const shouldNegate = invoiceType === 'FA' || invoiceType === 'EA';
            const sign = shouldNegate ? -1 : 1;

            // Récupérer les paiements (multi-paiements depuis le modal ou fallback)
            const payments = this.currentPayments?.length > 0 ? this.currentPayments : [{ type: (document.getElementById('modal-payment-type') || document.getElementById('payment-type'))?.value || 'ESPECES', amount: this.currentTotals.total }];
            const paymentType = payments[0]?.type || 'ESPECES';

            // ⚠️ FIDÉLITÉ — RETRAIT DE LA LIGNE « FIDELITE » DU PAYLOAD DGI
            //
            // Les modes de paiement acceptés par la DGI sont un ENUM FERMÉ
            // (ESPECES, MOBILEMONEY, CARTEBANCAIRE, VIREMENT, CREDIT,
            // CHEQUES — cf. tests/Fixtures/dgi_report_sample.json) et le
            // rapport Z vérifie `Σ paiements == TTC` : un mode inconnu y
            // déclencherait un warning (« La somme des paiements ... diffère
            // du total global »).
            //
            // La remise en points est donc tracée UNIQUEMENT côté POS : la
            // DGI voit un encaissement normal du montant total de la
            // facture, et le client règle la différence avec ses points.
            const dgiPayments = payments.filter(p => String(p.type).toUpperCase() !== 'FIDELITE');

            // Récupérer le type de client (via le modal ou les champs directs)
            const clientTypeSelect = document.getElementById('modal-client-type');
            console.warn(acheteurTypeInitiales)
            let clientTypeValue = acheteurTypeInitiales;
            if (!clientTypeValue && clientTypeSelect) {
                const selectedOption = clientTypeSelect.querySelector('option:checked');
                if (selectedOption) {
                    clientTypeValue = selectedOption.textContent.split(' - ')[0].trim() || '';
                }
            }

            // Construire le payload DGI
            // Si la facture N'est PAS FA ou EA, les quantités et le total
            // sont envoyés en négatif (multipliés par sign = -1)
            const dgiPayload = {

                store_phone: STORE_INFO.phone,
                store_address: STORE_INFO.address,
                store_pdv: STORE_INFO.pdv,
                store_email: STORE_INFO.email || '',
                store_ice: STORE_INFO.ice,
                store_isf: STORE_INFO.isf,
                store_nid: STORE_INFO.nid || '',
                store_rccm: STORE_INFO.rccm,
                store_homologation: !!STORE_INFO.homologation,
                seller_name: sellerName,
                seller_agent_code: (typeof CURRENT_USER !== 'undefined' && CURRENT_USER.agentCode) ? CURRENT_USER.agentCode : '',
                store_name: STORE_INFO.name,
                amount: this.currentTotals.total,
                client_number: clientNumero,
                // Clé de la facture chez OSAT. Elle doit être stable : c'est la
                // clé que l'API OSAT mémorise pour pouvoir rejouer la demande
                // plus tard (cas "update", store_homologation = 2) et c'est
                // celle qu'OSAT renverra lors de la mise à jour.
                // Elle a été obtenue via /api/vente/next-invoice juste au-dessus
                // (jamais fabriquée ici) : le champ ne peut pas être vide.
                invoice_number: this.currentInvoiceNum,
                invoice_type: invoiceType,
                invoice_refs: invoiceRefs,
                invoice_ref: invoiceRefs[0] || '',
                ref_facture: refFacture,
                exoneration: exoneration,
                // payment_type: paymentType,
                // ⚠️ `dgiPayments` et non `payments` : la ligne FIDELITE est
                // retirée (cf. le commentaire juste au-dessus).
                payments: dgiPayments,
                rate: (typeof USD_RATE !== 'undefined') ? USD_RATE : 0,
                articles: this.items.map(item => {
                    const itemPrice = parseFloat(item.prix) || 0;

                    const remiseType = item.remise_type || '%';
                    const rawRemiseValue = parseFloat(item.remise_value) || 0;
                    const remiseValue = remiseType === '%'
                        ? itemPrice * (rawRemiseValue / 100)
                        : rawRemiseValue;

                    const specificTaxType = item.taxe_specifique_type || '%';
                    const rawSpecificTaxValue = parseFloat(item.taxe_specifique_value) || 0;
                    const specificTaxValue = specificTaxType === '%'
                        ? itemPrice * (rawSpecificTaxValue / 100)
                        : rawSpecificTaxValue;

                    return {
                        name: item.nom,
                        quantity: item.quantite,
                        price: item.prix,
                        tax_rate: item.tax_rate || 0,
                        tax_etiquette: item.tax_etiquette || '',
                        prod_service: item.prod_service || '',
                        remise_type: remiseType,
                        remise_value: remiseValue,
                        taxe_specifique_type: specificTaxType,
                        taxe_specifique_value: specificTaxValue,
                    };
                }),
                client_name: clientNom,
                client_type: acheteurTypeInitiales,
                client_type_val: getClientTypeLabel(acheteurTypeInitiales),
                client_nif: clientNif,
                client_address: clientAddress
            };

            // Envoyer les donnees en POST a l'API DGI
            const res = await fetch(DGI_API_URL, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(dgiPayload)
            });

            // Vérifier si la réponse estOK
            if (!res.ok) {
                console.warn('[DGI] Réponse non OK:', res.status, res.statusText);
                return { success: false, message: 'Erreur serveur DGI: ' + res.status };
            }

            // Lire le texte de la réponse
            const text = await res.text();

            // Vérifier si le texte est vide
            if (!text || text.trim() === '') {
                console.warn('[DGI] Réponse vide du serveur');
                return { success: false, message: 'Réponse vide du serveur DGI' };
            }

            // Parser le JSON
            try {
                return JSON.parse(text);
            } catch (jsonErr) {
                console.warn('[DGI] Réponse non-JSON:', text.substring(0, 200));
                return { success: false, message: 'Réponse invalide du serveur DGI' };
            }
        } catch (e) {
            console.error('Erreur appel DGI:', e);
            return { success: false, message: 'Erreur de connexion DGI: ' + e.message };
        }
    },

    // Charger la bibliotheque QR Code si necessaire
    loadQRCodeLibrary() {
        return new Promise((resolve, reject) => {
            if (document.querySelector('script[src*="qr-code-styling"]')) {
                resolve();
                return;
            }
            const script = document.createElement('script');
            script.src = 'https://cdn.jsdelivr.net/npm/qr-code-styling@1.5.0/lib/qr-code-styling.js';
            script.onload = resolve;
            script.onerror = reject;
            document.head.appendChild(script);
        });
    },

    // Generer le code QR avec le contenu DGI
    async generateDGIQRCode(qrCodeContent, containerId) {
        try {
            await this.loadQRCodeLibrary();
            const qrCode = new QRCodeStyling({
                width: 250,
                height: 250,
                type: "svg",
                data: qrCodeContent,
                margin: 10,
                qrOptions: {
                    typeNumber: 0,
                    mode: 'Byte',
                    errorCorrectionLevel: 'M'
                },
                dotsOptions: {
                    color: "#000000",
                    type: "rounded"
                },
                cornersSquareOptions: {
                    color: "#000000",
                    type: "extra-rounded"
                },
                backgroundOptions: {
                    color: "#ffffff"
                }
            });
            const container = document.getElementById(containerId);
            if (container) {
                container.innerHTML = '';
                qrCode.append(container);
            }
        } catch (e) {
            console.error('Erreur generation QR:', e);
            const container = document.getElementById(containerId);
            if (container) {
                container.innerHTML = '<div style="text-align:center;font-size:12px;color:#666;">QR Code DGI</div>';
            }
        }
    },

    // Helper function to calculate totals by tax category
    calculateTaxBreakdown() {
        const breakdown = {};
        for (const item of this.items) {
            const taxKey = item.tax_etiquette || (item.tax_rate > 0 ? 'TVA ' + item.tax_rate + '%' : 'Exonere');
            const taxRate = item.tax_rate || 0;

            if (!breakdown[taxKey]) {
                breakdown[taxKey] = { ht: 0, tax: 0, rate: taxRate };
            }

            const itemCalc = this.calculateItemTTC(item);

            breakdown[taxKey].ht += itemCalc.lineHT;
            breakdown[taxKey].tax += itemCalc.taxTotal;
        }
        return breakdown;
    },

    // Convert number to French words (for currency) - handles up to billions
    numberToFrenchWords(num) {
        let sign = 1
        const units = ['', 'un', 'deux', 'trois', 'quatre', 'cinq', 'six', 'sept', 'huit', 'neuf', 'dix',
            'onze', 'douze', 'treize', 'quatorze', 'quinze', 'seize', 'dix-sept', 'dix-huit', 'dix-neuf'];
        const tens = ['', '', 'vingt', 'trente', 'quarante', 'cinquante', 'soixante', 'soixante', 'quatre-vingt', 'nonante'];

        if (num === 0) return 'zéro';
        if (num < 0) {
            sign = -1
            num = num * sign
        }

        const intPart = Math.floor(num);
        const decPart = Math.round((num - intPart) * 100);

        function threeDigitsToWords(n) {
            if (n === 0) return '';
            if (n < 20) return units[n];
            if (n < 100) {
                const ten = Math.floor(n / 10);
                const unit = n % 10;
                if (ten === 7) {
                    const teen = 10 + unit;
                    if (unit === 1) return 'soixante-et-' + units[teen];
                    return 'soixante-' + units[teen];
                }
                if (ten === 8 && unit === 0) return 'quatre-vingts';
                if (unit === 0) return tens[ten];
                return tens[ten] + (unit === 1 ? '-et-' : '-') + units[unit];
            }
            if (n < 1000) {
                const hundreds = Math.floor(n / 100);
                const remainder = n % 100;
                if (hundreds === 1) return remainder === 0 ? 'cent' : 'cent ' + threeDigitsToWords(remainder);
                if (hundreds === 2) return remainder === 0 ? 'deux cents' : 'deux cent ' + threeDigitsToWords(remainder);
                if (hundreds === 3) return remainder === 0 ? 'trois cents' : 'trois cent ' + threeDigitsToWords(remainder);
                if (hundreds === 4) return remainder === 0 ? 'quatre cents' : 'quatre cent ' + threeDigitsToWords(remainder);
                if (hundreds === 5) return remainder === 0 ? 'cinq cents' : 'cinq cent ' + threeDigitsToWords(remainder);
                if (hundreds === 6) return remainder === 0 ? 'six cents' : 'six cent ' + threeDigitsToWords(remainder);
                if (hundreds === 7) return remainder === 0 ? 'sept cents' : 'sept cent ' + threeDigitsToWords(remainder);
                if (hundreds === 8) return remainder === 0 ? 'huit cents' : 'huit cent ' + threeDigitsToWords(remainder);
                if (hundreds === 9) return remainder === 0 ? 'neuf cents' : 'neuf cent ' + threeDigitsToWords(remainder);
                return units[hundreds] + ' cents ' + threeDigitsToWords(remainder);
            }
            return n.toString();
        }

        function convertChunk(n) {
            if (n === 0) return '';
            if (n < 1000) return threeDigitsToWords(n);
            if (n < 1000000) {
                const thousands = Math.floor(n / 1000);
                const remainder = n % 1000;
                if (thousands === 1) return remainder === 0 ? 'mille' : 'mille ' + threeDigitsToWords(remainder);
                return threeDigitsToWords(thousands) + ' mille' + (remainder > 0 ? ' ' + threeDigitsToWords(remainder) : '');
            }
            if (n < 1000000000) {
                const millions = Math.floor(n / 1000000);
                const remainder = n % 1000000;
                const millionsText = millions === 1 ? 'un million' : threeDigitsToWords(millions) + ' millions';
                return millionsText + (remainder > 0 ? ' ' + convertChunk(remainder) : '');
            }
            // Billions
            const billions = Math.floor(n / 1000000000);
            const remainder = n % 1000000000;
            const billionsText = billions === 1 ? 'un milliard' : threeDigitsToWords(billions) + ' milliards';
            return billionsText + (remainder > 0 ? ' ' + convertChunk(remainder) : '');
        }

        let result = convertChunk(intPart);
        if (intPart > 1) result += ' francs';
        else if (intPart === 1) result += ' franc';

        if (decPart > 0) {
            result += ' ' + threeDigitsToWords(decPart) + ' centimes';
        }

        return result.charAt(0).toUpperCase() + result.slice(1);
    },

    // Generate tax breakdown HTML from DGI API response
    // Only show exonerated items in final invoice (when dgiResponse is provided)
    getTaxBreakdownHtml(dgiResponse) {
        let html = '';

        // Logique de négation visuelle pour le détail des taxes
        // (cohérent avec le reste du fichier : signe = -1 quand le type EST FA ou EA)
        const taxBreakdownTypeFacture = document.getElementById('invoice-type')?.value || 'FV';
        const taxBreakdownShouldNegate = taxBreakdownTypeFacture === 'FA' || taxBreakdownTypeFacture === 'EA';
        const taxBreakdownSign = taxBreakdownShouldNegate ? -1 : 1;

        // Try to parse ht_tva_group and top-level ts from DGI response
        let haData = {};
        let vaData = {};
        let tsData = {};

        try {
            if (dgiResponse?.data?.ts) {
                tsData = typeof dgiResponse.data.ts === 'string'
                    ? JSON.parse(dgiResponse.data.ts)
                    : dgiResponse.data.ts;
            }
        } catch (e) {
            console.warn('Error parsing data.ts:', e);
        }

        try {
            if (dgiResponse?.data?.ht_tva_group) {
                const parsed = typeof dgiResponse.data.ht_tva_group === 'string'
                    ? JSON.parse(dgiResponse.data.ht_tva_group)
                    : dgiResponse.data.ht_tva_group;

                if (parsed?.data) {
                    haData = parsed.data.ha || {};
                    vaData = parsed.data.va || {};
                    if (Object.keys(tsData).length === 0) {
                        tsData = parsed.data.ts || {};
                    }
                }
            }
        } catch (e) {
            console.warn('Error parsing ht_tva_group:', e);
        }

        // Display each category (a=standard, b, c, d, e, f=reduced, g, h, i, j, k, l, m, n, o, p)
        const TAX_CATEGORIES = [
            { key: 'haa', label: 'A', tax: 0, description: 'EXONERE ET HORS CHAMP', ts: 'tsa' },
            { key: 'hab', label: 'B', tax: 16, description: 'Taxable', ts: 'tsb' },
            { key: 'hac', label: 'C', tax: 5, description: 'Taxable', ts: 'tsc' },
            { key: 'had', label: 'D', tax: 0, description: 'Régimes dérogatoires TVA', ts: 'tsd' },
            { key: 'hae', label: 'E', tax: 0, description: 'Exportation et opération assimilées', ts: 'tse' },
            { key: 'haf', label: 'F', tax: 16, description: 'TVA marché public à financement exterieur ', ts: 'tsf' },
            { key: 'hag', label: 'G', tax: 5, description: 'TVA marché public à financement exterieur ', ts: 'tsg' },
            { key: 'hah', label: 'H', tax: 0, description: 'consignation/déconsignation emballage', ts: 'tsh' },
            { key: 'hai', label: 'I', tax: 0, description: 'Garantie et caution', ts: 'tsi' },
            { key: 'haj', label: 'J', tax: 0, description: 'Débours', ts: 'tsj' },
            { key: 'hak', label: 'K', tax: 0, description: 'Opérations réalisées par les non-assujettis', ts: 'tsk' },
            { key: 'hal', label: 'L', tax: 0, description: 'Prélèvements sur les ventes', ts: 'tsl' },
            { key: 'ham', label: 'M', tax: 0, description: 'Ventes réglemntées TVA spécifique', ts: 'tsm' },
            { key: 'han', label: 'N', tax: 0, description: 'TVA spécifique', ts: 'tsn' },
            { key: 'hao', label: 'O', tax: 1, description: 'Taxable', ts: 'tso' },
            { key: 'hap', label: 'P', tax: 1, description: 'TVA marché public à financement extérieur', ts: 'tsp' }
        ];

        TAX_CATEGORIES.forEach(cat => {
            // Appliquer le signe de négation (sign = -1 quand le type EST FA ou EA)
            const ht = (parseFloat(haData[cat.key]) || 0);
            const va = (parseFloat(vaData['va' + cat.key.slice(-1)]) || 0);
            const ts = (parseFloat(tsData[cat.ts]) || 0);

            if (Math.abs(ht) > 0 || Math.abs(va) > 0 || Math.abs(ts) > 0) {
                const htLabel = cat.tax === 0 ? 'TOTAL' : 'HT';
                const taxRateText = cat.tax === 0 ? '' : ` ${cat.tax} %`;
                html += `<div class="receipt-total-row" style="font-size: 11px; padding-left: 10px;">
                    <span>${htLabel}[${cat.label}] ${cat.description}${taxRateText} :</span>
                    <span>${ht.toFixed(2)} Fc</span>
                </div>`;
                if (Math.abs(ts) > 0) {
                    html += `<div class="receipt-total-row" style="font-size: 11px; padding-left: 10px; color: #666;">
                        <span>TS[${cat.label}] ${cat.description}${taxRateText} :</span>
                        <span>${ts.toFixed(2)} Fc</span>
                    </div>`;
                }
                if (Math.abs(va) > 0) {
                    html += `<div class="receipt-total-row" style="font-size: 11px; padding-left: 10px; color: #666;">
                        <span>TVA[${cat.label}] ${cat.description}${taxRateText} :</span>
                        <span>${va.toFixed(2)} Fc</span>
                    </div>`;
                }
            }
        });

        // Only show exonerated items when tax_etiquette is "A" (haa)
        if (dgiResponse) {
            const exoneratedItems = this.items.filter(item => item.tax_etiquette === 'A' || item.tax_etiquette === 'haa');
            const exoneratedTotal = exoneratedItems.reduce((sum, item) => sum + this.calculateItemTTC(item).lineHT, 0) * taxBreakdownSign;
            if (exoneratedItems.length > 0 && Math.abs(exoneratedTotal) > 0) {
                html += `<div class="receipt-total-row" style="font-size: 11px; padding-left: 5px; color: #888;">
                    <span>EXONERE ET HORS CHAMP:</span>
                    <span>${exoneratedTotal.toFixed(2)} Fc</span>
                </div>`;
            }
        }

        return html;
    },

    // Generate payment info HTML for receipts (called after TOTAL TTC)
    getPaymentInfoHtml(dgiResponse = null) {
        const invoiceType = document.getElementById('invoice-type')?.value || 'FV';
        const shouldNegate = invoiceType === 'FA' || invoiceType === 'EA';
        const sign = shouldNegate ? -1 : 1;
        const totalItems = this.items.length;
        const totalTTC = this.currentTotals.total;

        // Build payments HTML: use stored payments if available, otherwise fall back to legacy type
        let paymentsHtml = '';
        const payments = this.currentPayments?.length > 0 ? this.currentPayments : null;
        if (payments) {
            const paymentsTotal = payments.reduce((sum, p) => sum + p.amount, 0);
            paymentsHtml += `<div style="border-top: 1px dashed #ccc; margin-top: 6px; padding-top: 6px;">`;
            payments.forEach(p => {
                // La ligne « Points fidélité » porte le nombre de points :
                // le client doit voir ce qu'il a dépensé, pas seulement la
                // contrepartie en Fc.
                const detail = String(p.type).toUpperCase() === 'FIDELITE' && p.points
                    ? ` (${p.points} pts)`
                    : '';
                paymentsHtml += `<div class="receipt-total-row" style="font-size: 11px; color: #555;">
                    <span>${getPaymentTypeLabel(p.type)}${detail} :</span>
                    <span>${p.amount.toFixed(2)} Fc</span>
                </div>`;
            });
            if (paymentsTotal > totalTTC + 0.001) {
                paymentsHtml += `<div class="receipt-total-row" style="font-size: 11px; color: #2e7d32;">
                    <span>Monnaie rendue :</span>
                    <span>${(paymentsTotal - totalTTC).toFixed(2)} Fc</span>
                </div>`;
            }

            // ── Fidélité : le NET À PAYER ───────────────────────────────
            // Le TOTAL TTC facturé reste affiché tel quel (c'est le
            // montant de la DGI). On rappelle ici ce que le client a
            // réellement donné, déduit de la remise en points.
            const remiseFidelite = payments
                .filter(p => String(p.type).toUpperCase() === 'FIDELITE')
                .reduce((s, p) => s + (p.amount || 0), 0);

            if (remiseFidelite > 0) {
                const netAPayer = totalTTC - remiseFidelite;
                paymentsHtml += `<div class="receipt-total-row" style="font-size: 11px; color: #0B5E88; font-weight: 700; border-top: 1px solid #ddd; margin-top: 3px; padding-top: 3px;">
                    <span>NET À PAYER :</span>
                    <span>${netAPayer.toFixed(2)} Fc</span>
                </div>`;
            }

            paymentsHtml += `</div>`;
        } else {
            const paymentTypeSelect = document.getElementById('modal-payment-type') || document.getElementById('payment-type');
            const paymentType = paymentTypeSelect?.value || 'ESPECES';
            const paymentLabel = getPaymentTypeLabel(paymentType);
            paymentsHtml += `<div class="receipt-total-row" style="font-size: 11px; color: #555;">
                <span>Paiment : </span>
                <span>${paymentLabel}</span>
            </div>`;
        }

        const amountInWords = this.numberToFrenchWords(totalTTC * sign);

        // ⚠️ Les deux lignes du taux ne s'affichent que si le taux est
        //    OFFICIEL (source DGI). En mode super_admin, le taux n'est pas
        //    un taux de la DGI : il ne figure pas sur une facture.
        //    (Les MONTANTS en francs ne sont pas concernes : ils viennent
        //    de la DGI, cf. DgiAmountsService.)
        const tauxHtml = tauxAfficheSurFacture() ? `
            <div class="receipt-total-row" style="font-size: 11px; color: #555">
                <span>TAUX DU JOUR :</span>
                <span>${USD_RATE} Fc/USD</span>
            </div>
            <div class="receipt-total-row" style="font-size: 11px; color: #555">
                <span>Equivalent en USD :</span>
                <span> ${USD_RATE > 0 ? (this.currentTotals.total / USD_RATE).toFixed(2) : '-'}$ </span>
            </div>` : '';

        return `
            ${tauxHtml}
            ${paymentsHtml}
            <div class="receipt-total-row" style="font-size: 11px; color: #555;">
                <span>Nombre d'article(s):</span>
                <span>${totalItems}</span>
            </div>
            
            <div style="text-align: center; font-size: 12px; color: #888; font-style: italic; margin-top: 2px;">
                Arrêté la présente facture à la somme de ${amountInWords} congolais toutes taxes comprises
            </div>
        `;
    },

    // Afficher le récapitulatif de la vente (ticket final avec DGI)
    async showPreview() {
        if (this.items.length === 0) return;

        // Fermer le panier mobile (sidebar) avant d'afficher la validation
        const cart = document.getElementById('caisse-cart');
        const overlay = document.getElementById('cart-sidebar-overlay');
        if (cart) {
            cart.classList.remove('open');
            cart.classList.remove('mobile-open');
        }
        if (overlay) {
            overlay.classList.remove('active');
        }
        document.body.style.overflow = '';

        // Si le mode calculatrice est activé, ouvrir le modal de paiement
        if (this.calcMode) {
            this.showPaymentModal();
            return;
        }

        // Numéro d'APERÇU pour la preview — NON RÉSERVÉ.
        // ⚠️ Il ne consomme PAS la séquence : si le caissier ferme la
        //    preview sans valider, aucun trou n'est laissé dans la
        //    numérotation. Le numéro définitif est réservé au moment de
        //    la VALIDATION (cf. validateWithDGI).
        //
        // ⚠️ Pas de numéro de repli : sans numéro préparé par le serveur,
        //    on interrompt l'opération et on previent l'utilisateur.
        try {
            this.currentInvoiceNum = await fetchInvoicePreview('caisse');
        } catch (e) {
            console.error('[Caisse] Numéro de facture indisponible:', e);
            showInvoiceNumberError(e.message);
            return;
        }

        const formattedDate = new Date().toLocaleString('fr-FR', {
            day: '2-digit', month: '2-digit', year: 'numeric',
            hour: '2-digit', minute: '2-digit'
        });

        const invoiceNum = this.currentInvoiceNum;

        // Logique de négation visuelle: si la facture N'est PAS FA ou EA, on
        // affiche les quantités et le total en négatif dans la preview
        const previewTypeFacture = document.getElementById('invoice-type')?.value || 'FV';
        const previewShouldNegate = previewTypeFacture === 'FA' || previewTypeFacture === 'EA';
        const previewSign = previewShouldNegate ? -1 : 1;

        // Construire les items du reçu
        let itemsHtml = '<table class="receipt-table"><thead><tr><th>Article</th><th style="text-align:right">Total HT</th></tr></thead><tbody>';
        for (let i = 0; i < this.items.length; i++) {
            const item = this.items[i];
            const itemPrice = parseFloat(item.prix) || 0;
            const itemQty = (parseFloat(item.quantite) || 0) * previewSign;
            const itemCalc = this.calculateItemTTC(item, itemQty);
            const itemTotalHT = itemCalc.lineHT;
            const taxLabel = item.tax_etiquette || (item.tax_rate > 0 ? 'TVA ' + item.tax_rate + '%' : 'Exonere');
            const prodService = item.prod_service ? `<span class="item-prod-service">[${item.prod_service}]</span>` : '';
            const discountLabel = item.remise_value > 0
                ? (item.remise_type === 'CDF'
                    ? ` - ${formatCurrency(item.remise_value)} remise`
                    : ` - ${item.remise_value}% remise`)
                : '';
            const specificTaxLabel = this.getSpecificTaxLabel(item);
            const isPoidsItem = (item.product_type === 'coupe' || item.product_type === 'poids');
            const qtyDisplay = formatQty(itemQty, isPoidsItem);
            itemsHtml += `
                <tr class="item-name-row">
                    <td colspan="2"><span class="item-name"> ${item.nom}<span class="item-tax-badge">${taxLabel}</span>${prodService}<small style="color:var(--success);font-weight:600;">${discountLabel}</small><small style="color:#b45309;font-weight:600;">${specificTaxLabel}</small></span></td>
                </tr>
                <tr class="item-detail-row">
                    <td class="item-qty">${qtyDisplay} x ${formatCurrency(itemPrice)} </td>
                    <td class="item-total">${truncateDecimals(itemTotalHT).toFixed(3)} Fc</td>
                </tr>
            `;
        }
        itemsHtml += '</tbody></table>';

        // Récupérer le code agent de l'utilisateur connecté
        const agentCode = (typeof CURRENT_USER !== 'undefined' && CURRENT_USER.agentCode) ? CURRENT_USER.agentCode : '';

        // Ajouter les infos RCCM, ISF et NID si disponibles (chacun sur sa propre ligne)
        let storeExtraInfo = '';
        if (STORE_INFO.rccm) {
            storeExtraInfo += `<div>RCCM: ${STORE_INFO.rccm}</div>`;
        }
        if (agentCode) {
            storeExtraInfo += `<div>Numero impot: ${STORE_INFO.isf}</div>`;
        }
        if (STORE_INFO.nid) {
            storeExtraInfo += `<div>NID: ${STORE_INFO.nid}</div>`;
        }


        // Récupérer les infos de l'acheteur depuis les inputs du panier
        const acheteurNom = $('#client-nom')?.value || (this.currentClient?.nom || '');
        const acheteurTypeText = $('#modal-client-type option:checked')?.textContent || (this.currentClient?.type_description || '');
        // Extraire juste les initiales (ex: "PP - Particulier" -> "PP")
        const acheteurTypeInitiales = acheteurTypeText.split(' - ')[0].trim() || '';
        const acheteurNif = $('#client-nif')?.value || (this.currentClient?.nif || '');
        const acheteurNumero = $('#client-number')?.value || (this.clientNumber || '');
        const acheteurAddress = $('#client-address')?.value || (this.currentClient?.adresse || '');
        const vendeur = (typeof CURRENT_USER !== 'undefined' && CURRENT_USER.fullName) ? CURRENT_USER.fullName : STORE_INFO.name;

        // Construire les infos en une seule section sans separarer vendeur/acheteur
        let infoSection = `<div style="border-top: 1px dashed #ccc; margin-top: 6px; padding-top: 6px; text-align: left; font-size: 11px; line-height: 1.5;">
                           <div style="display: flex; justify-content: space-between; gap: 10px;"><span><strong>VENDEUR:</strong></span><span>${vendeur}</span></div>
                           ${acheteurNom ? `<div style="display: flex; justify-content: space-between; gap: 10px;"><span><strong>CLIENT:</strong></span><span>${acheteurNom}</span></div>` : ''}
                           ${acheteurNumero ? `<div style="display: flex; justify-content: space-between; gap: 10px;"><span><strong>NUM:</strong></span><span>${acheteurNumero}</span></div>` : ''}
                           ${acheteurAddress ? `<div style="display: flex; justify-content: space-between; gap: 10px;"><span><strong>ADRESSE:</strong></span><span>${acheteurAddress}</span></div>` : ''}
                           ${acheteurTypeInitiales ? `<div style="display: flex; justify-content: space-between; gap: 10px;"><span><strong>TYPE:</strong></span><span>${getClientTypeLabel(acheteurTypeInitiales)}</span></div>` : ''}
                           ${acheteurNif ? `<div style="display: flex; justify-content: space-between; gap: 10px;"><span><strong>NIF:</strong></span><span>${acheteurNif}</span></div>` : ''}
                           ${agentCode ? `<div style="display: flex; justify-content: space-between; gap: 10px;"><span><strong>Numero Agent:</strong></span><span>${agentCode}</span></div>` : ''}
                        </div>`;

        $('#preview-content').innerHTML = `
            <div class="receipt">
                <div class="receipt-header">
                    ${STORE_INFO.logo ? '<img src="' + STORE_INFO.logo + '" class="receipt-logo" alt="Logo">' : ''}
                    <div class="store-name">${STORE_INFO.name}</div>
                    <div class="store-info">
                        <div><strong>Point de vente :</strong> ${STORE_INFO.pdv}</div>
                        <div>Adresse : ${STORE_INFO.address}</div>
                        <div>Tel: ${STORE_INFO.phone}</div>
                        ${STORE_INFO.email ? `<div>Email: ${STORE_INFO.email}</div>` : ''}
                        <div>ID Nat: ${STORE_INFO.ice}</div>

                        <!--<div>RCCM: ${STORE_INFO.rccm}</div>-->
                        ${storeExtraInfo}

                    </div>
                    ${infoSection}
                </div>

                <div class="receipt-meta" style="justify-content: center; font-size: 14px; font-weight: 555;">
                    ${getInvoiceTypeLabel(document.getElementById('invoice-type')?.value)}
                </div>
                
                ${document.getElementById('invoice-ref')?.value ?? `<div style="text-align: center; font-size: 12px; color: #666;">Réf: ${document.getElementById('invoice-ref').value}</div>`}
                ${document.getElementById('invoice-ref')?.value ?? document.getElementById('modal-exoneration')?.value ? `<div style="text-align: center; font-size: 11px; color: #888; font-style: italic;">Exonération: ${getExonerationLabel(document.getElementById('modal-exoneration').value)}</div>` : ''}

                <div class="receipt-items">
                    ${itemsHtml}
                </div>

                    <div class="receipt-totals">
                        ${this.getTaxBreakdownHtml()}

                        <div class="receipt-total-row grand-total">
                            <span>TOTAL TTC:</span>
                            <span>${truncateDecimals(this.currentTotals.total * previewSign).toFixed(2)} Fc</span>
                        </div>
                        ${this.getPaymentInfoHtml()}
                    </div>

                <div class="receipt-footer">
                    <div class="thank-you">FACTURE n°${invoiceNum}</div>
                    <div class="thank-you">Merci de votre visite!</div>
                    <div style="margin-top: 5px; font-size: 9px; font-style: italic;">---Powered By Osat----</div>
                </div>
            </div>
        `;

        $('#preview-modal').classList.add('active');

        // Ajouter le bouton de confirmation après le reçu
        const previewFooter = document.querySelector('#preview-modal .modal-footer');
        if (previewFooter) {
            previewFooter.innerHTML = `
                <button class="btn btn-secondary" onclick="posCart.closePreview()">Fermer</button>
                <button class="btn btn-primary" onclick="posCart.confirmSale()">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <polyline points="20 6 9 17 4 12"></polyline>
                    </svg>
                    Valider la facture
                </button>
            `;
        }
    },

    // Afficher le modal de paiement (popup séparé)
    async showPaymentModal() {
        if (this.items.length === 0) return;

        // Numéro d'APERÇU pour le modal de paiement — NON RÉSERVÉ.
        // ⚠️ Le modal de paiement précède la validation : on n'y réserve
        //    donc aucun numéro définitif (sinon un abandon laisserait un
        //    trou). Le numéro définitif est réservé par `validateWithDGI`.
        //
        // ⚠️ Pas de numéro de repli : le modal n'est ouvert que si le serveur
        // a préparé un numéro, sinon on interrompt et on previent l'utilisateur.
        try {
            this.currentInvoiceNum = await fetchInvoicePreview('caisse');
        } catch (e) {
            console.error('[Caisse] Numéro de facture indisponible:', e);
            showInvoiceNumberError(e.message);
            return;
        }

        // Afficher le modal
        const modal = $('#payment-modal');
        const totalFc = this.currentTotals.total;
        const tauxChange = 2300; // Taux fixe: 1 USD = 2300 Fc
        const totalUsd = totalFc / tauxChange;

        // Mettre à jour les totaux affichés
        $('#payment-total').textContent = formatCurrency(totalFc);
        $('#payment-total-usd').textContent = '($' + totalUsd.toFixed(2) + ' USD)';

        // Réinitialiser le champ et le mode
        $('#payment-received').value = '';
        $('#payment-result').style.display = 'none';
        this.currentPaymentMode = 'usd';

        // Reset radio buttons
        const usdRadio = $('input[name="payment-mode"][value="usd"]');
        const fcRadio = $('input[name="payment-mode"][value="fc"]');
        if (usdRadio) usdRadio.checked = true;
        if (fcRadio) fcRadio.checked = false;

        // Mettre à jour le label
        const label = $('#payment-received-label');
        if (label) label.innerHTML = ' Montant reçu (USD)';

        modal.classList.add('active');
        $('#payment-received').focus();
    },

    // Mode de paiement (USD ou FC)
    currentPaymentMode: 'usd',

    togglePaymentMode(mode) {
        this.currentPaymentMode = mode;
        const input = $('#payment-received');
        const label = $('#payment-received-label');

        if (mode === 'usd') {
            label.innerHTML = ' Montant reçu (USD)';
            input.placeholder = 'Entrez en dollars...';
            input.value = '';
        } else {
            label.innerHTML = ' Montant reçu (Fc)';
            input.placeholder = 'Entrez en francs...';
            input.value = '';
        }

        // Cacher le résultat
        $('#payment-result').style.display = 'none';
        input.focus();
    },

    // Calculer la monnaie à rendre dans le modal (supporte USD et FC)
    calculateChange() {
        const totalFc = this.currentTotals.total;
        const inputValue = parseFloat($('#payment-received').value) || 0;

        // Taux de change constant
        const TAUX_CHANGE = 2300; // 1 USD = 2300 Fc

        // Mode de paiement actuel (USD ou FC)
        const paymentMode = $('input[name="payment-mode"]:checked')?.value || 'usd';

        let restFc, restUsd;

        if (paymentMode === 'usd') {
            // Client paie en USD
            const receivedFc = inputValue * TAUX_CHANGE;
            restFc = receivedFc - totalFc;
            restUsd = inputValue - (totalFc / TAUX_CHANGE);
        } else {
            // Client paie en Fc
            restFc = inputValue - totalFc;
            restUsd = restFc / TAUX_CHANGE;
        }

        // Eviter les erreurs de précision flottante (ex: 0.30000000000000004)
        restFc = Math.round(restFc * 100) / 100;
        restUsd = Math.round(restUsd * 100) / 100;

        const resultDiv = $('#payment-result');
        const changeLabel = $('#payment-change-label');
        const changeFcEl = $('#payment-change-fc');
        const changeUsdEl = $('#payment-change-usd');

        if (inputValue <= 0) {
            resultDiv.style.display = 'none';
            this.paymentAmount = 0;
            this.paymentStatus = 'pending';
        } else if (restFc < 0) {
            // Montant insuffisant - Rouge
            resultDiv.style.display = 'block';
            resultDiv.style.background = '#ffebee';
            resultDiv.style.border = '2px solid #f44336';
            changeLabel.textContent = 'MONTANT INSUFFISANT';
            changeLabel.style.color = '#c62828';
            changeFcEl.textContent = 'Il manque ' + Math.abs(restFc).toFixed(2) + ' Fc';
            changeFcEl.style.color = '#c62828';
            changeUsdEl.textContent = '($' + Math.abs(restUsd).toFixed(2) + ' USD)';
            changeUsdEl.style.color = '#c62828';
            this.paymentAmount = 0;
            this.paymentStatus = 'insufficient';
        } else {
            // Monnaie à rendre - Vert
            resultDiv.style.display = 'block';
            resultDiv.style.background = '#e8f5e9';
            resultDiv.style.border = '2px solid #4caf50';
            changeLabel.textContent = 'MONNAIE Ã€ RENDRE';
            changeLabel.style.color = '#2e7d32';
            changeFcEl.textContent = formatCurrency(Math.abs(restFc));
            changeFcEl.style.color = '#2e7d32';
            changeUsdEl.textContent = '(' + restUsd.toFixed(2) + ' USD)';
            changeUsdEl.style.color = '#2e7d32';
            this.paymentAmount = inputValue;
            this.paymentStatus = 'ok';
        }
    },

    // Fermer le modal de prévisualisation
    closePreview() {
        $('#preview-modal').classList.remove('active');
    },

    // Confirmer et traiter la vente (appel DGI + sauvegarde)
    async confirmSale() {
        $('#confirm-sale').disabled = true;
        $('#confirm-sale').innerHTML = '<span class="spinner"></span> Traitement...';

        try {
            // Sprint 5 — Pont hôtel : si la vente est imputée à un séjour,
            // on NE PASSE PAS par la DGI (pas d'encaissement, pas de facture
            // fiscale : c'est un extra interne rattaché à la note de la
            // chambre). Le backend SaleController::create force
            // invoice_type='EX' et insère automatiquement la ligne
            // hotel_extras associée. On simule juste une réponse DGI "vide"
            // pour ne pas casser le flux en aval.
            const isHotelExtra = !!(this.currentSejour && this.currentSejour.id);
            let dgiResponse;
            if (isHotelExtra) {
                dgiResponse = { success: true, data: { codeDEFDGI: null, qrCode: null, nim: null, counters: null, dateDGI: null, isf: null }, comment: null };
            } else {
                // Etape 1: Appeler l'API DGI
                dgiResponse = await this.validateWithDGI();
                this.dgiResponse = dgiResponse;

                if (!dgiResponse.success) {
                    alert('Erreur DGI: ' + (dgiResponse.message || 'Impossible de valider la facture'));
                    $('#confirm-sale').disabled = false;
                    $('#confirm-sale').innerHTML = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="20 6 9 17 4 12"></polyline></svg> Valider la facture';
                    return;
                }
                if (dgiResponse.data && dgiResponse.data.codeDEFDGI === "Nul") {
                    alert("Imposible de valider cette facture de ****, elle a deja ete ...")
                    $('#confirm-sale').disabled = false;
                    $('#confirm-sale').innerHTML = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="20 6 9 17 4 12"></polyline></svg> Valider la facture';
                    return;
                }
            }

            // Etape 2: Sauvegarder la vente
            // Si la facture N'est PAS FA ou EA, on envoie les quantités et
            // les totaux en négatif au backend (cohérent avec la DGI)
            const saveTypeFacture = document.getElementById('invoice-type')?.value || 'FV';
            const saveShouldNegate = saveTypeFacture === 'FA' || saveTypeFacture === 'EA';
            const saveSign = saveShouldNegate ? -1 : 1;
            const saleRes = await fetch(APP_URL + '/api/vente', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    articles: this.items.map(item => ({
                        ...item,
                        quantite: item.quantite * saveSign
                    })),
                    client_id: this.currentClient ? this.currentClient.id : null,
                    sejour_id: this.currentSejour ? this.currentSejour.id : null,
                    sous_total_ht: this.currentTotals.sous_total_ht * saveSign,
                    tva: this.currentTotals.tva * saveSign,
                    total: this.currentTotals.total * saveSign,
                    type_facture: saveTypeFacture,
                    // ⚠️ Numéro de facture RÉSERVÉ par le serveur pour CE
                    // cycle de vente. Il DOIT être transmis : sans lui, le
                    // serveur réserve un autre numéro et la clé DGI
                    // (`dgi_invoice_number`) diverge du numéro imprimé.
                    // C'est ce qui garantissait l'identité
                    // base = DGI = ticket.
                    numero_facture: this.currentInvoiceNum,
                    // Traçabilité : si ce panier vient d'un brouillon restauré,
                    // on le signale au backend. Le brouillon sera alors marqué
                    // « converti ». ⚠️ Purement informatif : aucune règle de
                    // facturation (stock, TVA, DGI) n'en dépend.
                    // cf. caisse-brouillons.js → getCurrentBrouillonId()
                    brouillon_id: (typeof getCurrentBrouillonId === 'function' ? getCurrentBrouillonId() : 0) || null,
                    // ISF réellement utilisé pour l'enregistrement DGI : c'est la
                    // clé de recherche de la facture, il doit être figé tel quel.
                    store_isf: STORE_INFO.isf || '',
                    // ⚠️ Les paiements ici INCLUENT la ligne FIDELITE (le
                    // module Fidelite l'ajoute dans `getModalPayments()`).
                    // C'est voulu : le serveur recalcule et valide les points
                    // utilisés, et `Σ payments == total` doit rester vrai.
                    // Le payload DGI, lui, ne contient QUE l'argent
                    // (cf. `dgiPayments` dans validateWithDGI).
                    payments: this.currentPayments?.length > 0 ? this.currentPayments : [{ type: (document.getElementById('modal-payment-type') || document.getElementById('payment-type'))?.value || 'ESPECES', amount: this.currentTotals.total }],
                    dgi_data: {
                        dateDGI: dgiResponse.data ? dgiResponse.data.dateDGI : null,
                        qrCode: dgiResponse.data ? dgiResponse.data.qrCode : '',
                        codeDEFDGI: dgiResponse.data ? dgiResponse.data.codeDEFDGI : '',
                        counters: dgiResponse.data ? dgiResponse.data.counters : null,
                        nim: dgiResponse.data ? dgiResponse.data.nim : null,
                        total: dgiResponse.data ? dgiResponse.data.total : null,
                        vtotal: dgiResponse.data ? dgiResponse.data.vtotal : null,
                        isf: dgiResponse.data ? dgiResponse.data.isf : null,
                        comment: dgiResponse.comment || (dgiResponse.data ? dgiResponse.data.comment : null),
                        // Clé DGI figée : c'est l'invoice_number envoyé à OSAT.
                        // Le serveur la stocke dans ventes.dgi_invoice_number
                        // pour pouvoir retrouver la vente quand OSAT revient
                        // avec la résolution (cas "update", store_homologation=2).
                        dgi_invoice_number: dgiResponse.data?.invoice_number || this.currentInvoiceNum || null,
                        // Drapeau OSAT : 1 = homologué, 2 = cas d'update
                        // (DGI indisponible au moment de l'émission), 0 = non
                        // homologué. Permet au serveur de classer la vente.
                        store_homologation: dgiResponse.data?.store_homologation ?? null
                    }
                })
            });
            const saleData = await saleRes.json();

            if (!saleData.success) {
                // Cas particulier : boutique désactivée par le super_admin pendant
                // la session â†’ on déconnecte l'utilisateur immédiatement avec un
                // message clair et on bloque toute autre action.
                if (saleData.error === 'shop_disabled' || saleRes.status === 403) {
                    alert(saleData.message || 'Votre boutique a été désactivée. Vous ne pouvez plus émettre de factures.');
                    window.location.href = '/logout?reason=shop_disabled';
                    return;
                }
                alert(saleData.error);
                $('#confirm-sale').disabled = false;
                $('#confirm-sale').innerHTML = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="20 6 9 17 4 12"></polyline></svg> Valider la facture';
                return;
            }

            // Fermer le modal de prévisualisation
            this.closePreview();

            // Le brouillon (s'il y en avait un) est désormais converti en
            // facture : on décroche le contexte et on rafraîchit le badge.
            // ⚠️ Le brouillon reste en base (statut 'converti') : il n'est
            // jamais purgé, c'est la trace du panier d'origine.
            // cf. caisse-brouillons.js → resetCurrentBrouillon()
            if (typeof getCurrentBrouillonId === 'function' && getCurrentBrouillonId()) {
                if (typeof resetCurrentBrouillon === 'function') {
                    resetCurrentBrouillon();
                }
                if (typeof refreshBrouillonBadge === 'function') {
                    refreshBrouillonBadge();
                }
            }

            // Stocker les donnees de vente
            this.currentSaleData = {
                invoiceNumber: saleData.numero_facture,
                date: new Date().toISOString(),
                total: this.currentTotals.total,
                items: [...this.items]
            };

            // Métadonnées pour l'envoi SMS depuis le modal d'impression

            // Si la DGI renvoie homologation:false, le magasin n'est pas
            // homologué : on masque l'ISF et le bloc "Eléments de sécurité"
            // de la facture normalisée (par défaut on les affiche).
            const storeHomologationRaw = dgiResponse?.data?.store_homologation;
            const isHomologuee = !(storeHomologationRaw === 0 || storeHomologationRaw === '0' || storeHomologationRaw === false);

            // Construire le HTML du recap DGI
            let dgiInfoHtml = '';
            if (isHomologuee) {
                dgiInfoHtml = '<div style="background: #e8f5e9; border: 1px solid #4caf50; border-radius: 8px; padding: 10px; margin: 10px 0; text-align: center;"><div style="color: #2e7d32; font-weight: bold; font-size: 11px;">--- Elements de securite de la facture normalisee ---</div>';
                if (dgiResponse.data) {
                    dgiInfoHtml += '<div style="font-size: 12px; color: #555; margin-top: 4px;">';
                    if (dgiResponse.data.codeDEFDGI) dgiInfoHtml += 'CODE DEF/DGI: ' + dgiResponse.data.codeDEFDGI;
                    if (dgiResponse.data.nim) dgiInfoHtml += '<br> DEF NID : ' + dgiResponse.data.nim;
                    if (dgiResponse.data.counters) dgiInfoHtml += '<br> DEF Compteurs: ' + dgiResponse.data.counters;
                    if (dgiResponse.data.dateTime) dgiInfoHtml += '<br> DEF Heure : ' + dgiResponse.data.dateTime + '\n';
                    //if (dgiResponse.data.isf) dgiInfoHtml += '<br> ISF : ' + dgiResponse.data.isf;
                    else dgiInfoHtml += '';
                    dgiInfoHtml += '</div>';
                }
                dgiInfoHtml += '</div>';
            }

            ren = { ...dgiResponse.data }

            // Contenu du QR code
            const qrContainerId = 'dgi-qrcode-container';
            const qrCodeContent = (dgiResponse.data && dgiResponse.data.qrCode) ? dgiResponse.data.qrCode : saleData.numero_facture;

            const formattedDate = new Date().toLocaleString('fr-FR', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' });

            // Récupérer les infos client pour le reçu
            const acheteurNom = $('#client-nom')?.value || (this.currentClient?.nom || '');
            const acheteurTypeText = $('#modal-client-type option:checked')?.textContent || (this.currentClient?.type_description || '');
            // Extraire juste les initiales (ex: "PP - Particulier" -> "PP")
            const acheteurTypeInitiales = acheteurTypeText.split(' - ')[0].trim() || '';
            const acheteurNif = $('#client-nif')?.value || (this.currentClient?.nif || '');
            const acheteurNumero = $('#client-number')?.value || (this.clientNumber || '');
            const acheteurAddress = $('#client-address')?.value || (this.currentClient?.adresse || '');
            const vendeur = (typeof CURRENT_USER !== 'undefined' && CURRENT_USER.fullName) ? CURRENT_USER.fullName : STORE_INFO.name;
            const ticketDateTime = new Date().toLocaleString('fr-FR', {
                day: '2-digit',
                month: '2-digit',
                year: 'numeric',
                hour: '2-digit',
                minute: '2-digit'
            });

            // Récupérer le code agent de l'utilisateur connecté
            const agentCode = (typeof CURRENT_USER !== 'undefined' && CURRENT_USER.agentCode) ? CURRENT_USER.agentCode : '';

            console.warn(acheteurTypeText)

            // Ajouter les infos RCCM, Agent Code et NID si disponibles (chacun sur sa propre ligne)
            let storeExtraInfo = '';
            if (STORE_INFO.rccm) {
                storeExtraInfo += `<div>RCCM: ${STORE_INFO.rccm}</div>`;
            }
            if (agentCode) {
                storeExtraInfo += `<div>Numero Impot: ${STORE_INFO.isf}</div>`;
            }
            if (STORE_INFO.nid) {
                storeExtraInfo += `<div>NID: ${STORE_INFO.nid}</div>`;
            }


            // Construire les infos en une seule section
            // NB: font-size 11px pour rester uniforme avec la facture finale
            // (/recharges) et l'aperçu /caisse (même police, même espacement).
            let infoSection = `<div class="client-vendor-info" style="border-top: 1px dashed #ccc; margin-top: 6px; padding-top: 6px; text-align: left; font-size: 11px; line-height: 1.5;">
                               <div style="display: flex; justify-content: space-between; gap: 10px;"><span><strong>VENDEUR:</strong></span><span>${vendeur}</span></div>
                               ${acheteurNom ? `<div style="display: flex; justify-content: space-between; gap: 10px;"><span><strong>CLIENT:</strong></span><span>${acheteurNom}</span></div>` : ''}
                               ${acheteurNumero ? `<div style="display: flex; justify-content: space-between; gap: 10px;"><span><strong>NUM:</strong></span><span>${formatPhoneNumber(acheteurNumero)}</span></div>` : ''}
                               ${acheteurAddress ? `<div style="display: flex; justify-content: space-between; gap: 10px;"><span><strong>ADRESSE:</strong></span><span>${acheteurAddress}</span></div>` : ''}
                               ${acheteurTypeInitiales ? `<div style="display: flex; justify-content: space-between; gap: 10px;"><span><strong>TYPE:</strong></span><span>${getClientTypeLabel(acheteurTypeInitiales)}</span></div>` : ''}
                               ${acheteurNif ? `<div style="display: flex; justify-content: space-between; gap: 10px;"><span><strong>NIF:</strong></span><span>${acheteurNif}</span></div>` : ''}
                               ${agentCode ? `<div style="display: flex; justify-content: space-between; gap: 10px;"><span><strong>Numero Agent:</strong></span><span>${agentCode}</span></div>` : ''}
                            </div>`;

            // Logique de négation visuelle: si la facture N'est PAS FA ou EA, on
            // affiche les quantités et le total en négatif dans la facture finale
            const ticketTypeFacture = document.getElementById('invoice-type')?.value || 'FV';
            const ticketShouldNegate = ticketTypeFacture === 'FA' || ticketTypeFacture === 'EA';
            const ticketSign = ticketShouldNegate ? -1 : 1;


            // Construire les items du reçu avec les taxes par produit
            let itemsHtml = '<table class="receipt-table"><thead><tr><th>Article</th><th style="text-align:right">Total HT</th></tr></thead><tbody>';
            for (let i = 0; i < this.items.length; i++) {
                const item = this.items[i];
                const itemPrice = parseFloat(item.prix) || 0;
                const itemQty = (parseFloat(item.quantite) || 0) * ticketSign;
                const itemCalc = this.calculateItemTTC(item, itemQty);
                const itemTotalHT = itemCalc.lineHT;

                const taxLabel = item.tax_etiquette || (item.tax_rate > 0 ? 'TVA ' + item.tax_rate + '%' : 'Exonere');
                const prodService = item.prod_service ? `<span class="item-prod-service">[${item.prod_service}]</span>` : '';
                const discountLabel = item.remise_value > 0
                    ? (item.remise_type === 'CDF'
                        ? ` - ${formatCurrency(item.remise_value)} `
                        : ` - ${item.remise_value}% `)
                    : '';
                const specificTaxLabel = this.getSpecificTaxLabel(item);
                const isPoidsItem = (item.product_type === 'coupe' || item.product_type === 'poids');

                itemsHtml += `
                    <tr class="item-name-row">
                        <td colspan="2"><span class="item-name">${item.nom}<span class="item-tax-badge">${taxLabel}</span>${prodService}<small style="color:var(--success);font-weight:600;">${discountLabel}</small><small style="color:#b45309;font-weight:600;">${specificTaxLabel}</small></span></td>
                    </tr>
                    <tr class="item-detail-row">
                        <td class="item-qty">${formatQty(itemQty, isPoidsItem)} x ${formatCurrency(itemPrice)} </td>
                        <td class="item-total">${truncateDecimals(itemTotalHT).toFixed(3)} Fc</td>
                    </tr>
                `;
            }
            itemsHtml += '</tbody></table>';

            // Afficher le recu complet (identique au preview mais avec QR code)
            $('#receipt-content').innerHTML = `
                <div class="receipt">
                    <div class="receipt-header">
                        ${STORE_INFO.logo ? '<img src="' + STORE_INFO.logo + '" class="receipt-logo" alt="Logo">' : ''}
                        <div class="store-name">${STORE_INFO.name}</div>
                        <div class="store-info">
                            <div><strong>Point de vente :</strong> ${STORE_INFO.pdv}</div>
                            <div>Adresse : ${STORE_INFO.address}</div>
                            <div>Tel: ${STORE_INFO.phone}</div>
                            ${STORE_INFO.email ? `<div>Email: ${STORE_INFO.email}</div>` : ''}
                            <div>ID Nat: ${STORE_INFO.ice}</div>

                            <!--<div>RCCM: ${STORE_INFO.rccm}</div>-->
                            ${storeExtraInfo}

                        </div>
                        ${infoSection}
                    </div>
                    <div class="receipt-meta" style="justify-content: center; font-size: 14px; font-weight: 555; display: flex; flex-direction: column; text-align: center; gap: 4px;">
                        <div>${getInvoiceTypeLabel(saleData.type_facture || document.getElementById('invoice-type')?.value)}</div>
                        ${dgiResponse.data?.refDocument ? `<div style="text-align: center; font-size: 11px; color: #888; font-style: italic;">${dgiResponse.data.actionFacture || ''}</div>` : ''}
                       
                        ${dgiResponse.data?.refDocument ? `<div style="text-align: center; font-size: 11px; color: #888; font-style: italic;">${dgiResponse.data.refFacture || ''}</div>` : ''}
                         ${/*dgiResponse.data?.refDocument ? `<div style="text-align: center; font-size: 11px; color: #888; font-style: italic;">${dgiResponse.data.refDocument}</div>` : '' */ ''}
                       
                    </div>
                    
                   
                    <div class="receipt-items">
                        ${itemsHtml}
                    </div>

                    <div class="receipt-totals">
                        ${this.getTaxBreakdownHtml(dgiResponse)}
                        ${isHomologuee ? `<div class="receipt-total-row">
                            <span>Total TVA:</span>
                            <span>${dgiResponse.data.vtotal.toFixed(2)} Fc</span>
                        </div>` : ''}
                        <div class="receipt-total-row grand-total">
                            <span>TOTAL TTC:</span>
                            <span>${(dgiResponse.data.total).toFixed(2)} Fc</span>
                        </div>

                        ${(dgiResponse.data?.remise != null && parseFloat(dgiResponse.data.remise) !== 0) ? `<div class="receipt-total-row" style="font-size: 11px; color: #555;"><span>Remise :</span><span>${parseFloat(dgiResponse.data.remise).toFixed(2)} Fc</span></div>` : ''}
                        ${this.getFideliteReceiptHtml()}
                        ${this.getPaymentInfoHtml(dgiResponse)}
                         ${isHomologuee ? `<div style="margin: 10px 0; font-size: 11px; color: #333; border: 1px dashed #ccc; padding: 8px; border-radius: 4px; text-align: center;">
                            ISF : ${dgiResponse.data?.isf}
                         </div>` : ''}
                    </div>

                    ${dgiInfoHtml}

                    <div class="receipt-footer">
                    
                        <div id="${qrContainerId}" class="qrcode-container"></div>
                        <div class="thank-you">FACTURE n°${saleData.numero_facture}</div>
                        <div class="thank-you" style="font-size: 10px;">Date: ${ticketDateTime}</div>
                        
                       
                        <div class="thank-you">Merci de votre visite!</div>
                        <div style="margin-top: 5px; font-size: 9px; font-style: italic;">---Powered By Osat---</div>
                    </div>
                </div>
            `;

            // Generer le QR code
            this.generateDGIQRCode(qrCodeContent, qrContainerId);

            // Afficher le modal du ticket
            $('#receipt-modal').classList.add('active');

            // Reinitialiser le bouton
            $('#confirm-sale').innerHTML = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="20 6 9 17 4 12"></polyline></svg> Valider la facture';

            // Vider le panier et rafraîchir le stock des produits vendus.
            //
            // ⚠️ On ne recharge PLUS tout le catalogue ici : à 50 000
            // produits, cela faisait 25 requêtes, 24 Mo et ≈ 10 s de
            // latence À CHAQUE FACTURE (mesuré). Le serveur renvoie
            // `produits_modifies` (l'état de stock des seuls produits
            // vendus) : on l'applique en place.
            //
            // Le caissier garde ainsi son filtre, sa recherche et sa page.
            this.clearCart();

            // ⚠️ Le cycle de vente est terminé : on efface le numéro courant.
            //    Il reste CONSOMMÉ côté serveur (il a été réservé, pas
            //    rendu) — la prochaine vente en réservera un autre.
            this.currentInvoiceNum = null;

            if (Array.isArray(saleData.produits_modifies) && saleData.produits_modifies.length > 0) {
                this.refreshStockInMemory(saleData.produits_modifies);
            } else {
                // Le serveur n'a rien renvoyé (version antérieure, ou vente
                // de recharge) : le stock affiché peut être périmé → on
                // programme UNE relecture au retour du focus.
                this.scheduleStaleCatalogueReload();
            }
            window._currentReceiptMetadata = {
                phone: acheteurNumero,
                invoiceNumber: saleData.numero_facture,
                isf: STORE_INFO.isf || ''
            };

        } catch (e) {
            console.error('Erreur confirmSale:', e);
            alert('Erreur serveur: ' + e.message);
        }

        $('#confirm-sale').disabled = false;
    },

    async saveProduct() {
        const isEdit = !!$('#product-id').value;
        const priceValue = parseFloat($('#product-price').value);
        if (!Number.isFinite(priceValue) || priceValue <= 0) {
            alert('Le prix du produit doit être supérieur à 0 pour enregistrer.');
            return;
        }

        const remiseType = $('#product-remise-type').value || '%';
        const remiseValue = parseFloat($('#product-remise-value').value) || 0;
        if (remiseType === '%' && (remiseValue < 0 || remiseValue > 100)) {
            alert('La remise en pourcentage doit être comprise entre 0 et 100.');
            return;
        }
        if (remiseType === 'CDF' && (remiseValue < 0 || remiseValue > priceValue)) {
            alert('La remise en montant fixe doit être comprise entre 0 et le prix du produit.');
            return;
        }

        const taxeSpecifiqueType = $('#product-taxe-specifique-type').value || '%';
        const taxeSpecifiqueValue = parseFloat($('#product-taxe-specifique-value').value) || 0;
        if (taxeSpecifiqueType === '%' && (taxeSpecifiqueValue < 0 || taxeSpecifiqueValue > 100)) {
            alert('La taxe spécifique en pourcentage doit être comprise entre 0 et 100.');
            return;
        }
        if (taxeSpecifiqueType === 'CDF' && (taxeSpecifiqueValue < 0 || taxeSpecifiqueValue > priceValue)) {
            alert('La taxe spécifique en montant fixe doit être comprise entre 0 et le prix du produit.');
            return;
        }

        const url = isEdit ? APP_URL + '/api/produit/update' : APP_URL + '/api/produit';
        const formData = new FormData();
        formData.append('id', $('#product-id').value);
        formData.append('code_barres', $('#product-barcode').value);
        formData.append('nom', $('#product-name').value);
        formData.append('category_id', $('#product-category').value);
        formData.append('prix', $('#product-price').value);
        formData.append('stock', $('#product-stock').value);
        formData.append('stock_minimum', $('#product-min-stock').value);
        formData.append('taxe_id', $('#product-tax').value);
        formData.append('product_type', $('#product-type').value);
        formData.append('prod_service', $('#product-prod-service').value || '');
        formData.append('remise_type', $('#product-remise-type').value || '%');
        formData.append('remise_value', $('#product-remise-value').value || 0);
        formData.append('taxe_specifique_type', $('#product-taxe-specifique-type').value || '%');
        formData.append('taxe_specifique_value', $('#product-taxe-specifique-value').value || 0);
        formData.append('date_expiration', $('#product-expiration-date').value || '');

        // ⚠️ BOUTIQUE DE DESTINATION (migration 2026_12_05) : un produit
        //    doit être rattaché à une boutique. Le sélecteur n'est affiché
        //    que pour le super_admin (les autres ont leur boutique de
        //    session), donc on ne l'envoie que s'il est renseigné.
        const shopSelect = $('#product-shop');
        if (shopSelect && shopSelect.value) {
            formData.append('shop_id', shopSelect.value);
        }
        if ($('#product-image').files[0]) {
            formData.append('image', $('#product-image').files[0]);
        }

        try {
            const res = await fetch(url, {
                method: 'POST',
                body: formData
            });
            const data = await res.json();
            if (data.success) {
                alert(isEdit ? "Produit modifie !" : "Produit ajoute !");
                closeProductModal();
                window.location.reload();
            } else {
                alert(data.error || "Erreur reseau");
            }
        } catch (e) {
            alert('Erreur serveur');
        }
    }
};

// Verrouille le select "Type de taxe" sur le groupe A lorsque le magasin
// n'est pas homologue DGI (store_homologation = 0) : ces magasins doivent
// obligatoirement facturer en exonere (groupe A), l'utilisateur ne peut
// donc pas choisir un autre groupe.
function applyTaxGroupHomologationLock() {
    const taxSelect = $('#product-tax');
    if (!taxSelect) return;

    const isHomologuee = !(STORE_INFO.homologation === 0 || STORE_INFO.homologation === '0' || STORE_INFO.homologation === false);

    if (!isHomologuee) {
        // Le groupe A est identifie via l'attribut data-etiquette (colonne
        // `etiquette` de la table taxes, ex: "A"), et non via le texte
        // affiche qui commence par `groupe_taxe` (ex: "Groupe A - A (0%)").
        const groupAOption = Array.from(taxSelect.options).find(opt => (opt.dataset.etiquette || '').trim().toUpperCase() === 'A');
        if (groupAOption) {
            taxSelect.value = groupAOption.value;
        }
        taxSelect.disabled = true;
        taxSelect.title = 'Magasin non homologue DGI : le groupe de taxe est fige sur A (exonere).';
    } else {
        taxSelect.disabled = false;
        taxSelect.title = '';
    }
}

function editProduct(product) {
    // Recharger les categories si necessaire pour le select
    if (categoriesCache.length === 0) {
        loadCategories().then(() => {
            setProductForm(product);
        });
    } else {
        setProductForm(product);
    }
}

function setProductForm(product) {
    $('#product-id').value = product.id;
    $('#product-modal-title').innerHTML = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="margin-right: 8px; vertical-align: middle;"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V7"></path><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"></path></svg>Modifier le produit';

    // ⚠️ BOUTIQUE (migration 2026_12_05) : en MODIFICATION, la boutique du
    //    produit est IMMUABLE (c'est elle qui porte l'unicité du
    //    code-barres et le rattachement des lots). Le sélecteur est donc
    //    masqué, et le produit courant est préselectionné pour l'affichage.
    const shopSection = $('#product-shop-section');
    const shopSelect = $('#product-shop');
    if (shopSection && shopSelect) {
        shopSection.style.display = 'none';
        shopSelect.disabled = true;
        shopSelect.value = product.shop_id || '';
    }

    $('#product-barcode').value = product.code_barres;
    $('#product-name').value = product.nom;
    $('#product-price').value = product.prix;
    const stockInput = $('#product-stock');
    stockInput.value = product.total_stock !== undefined ? product.total_stock : product.stock;
    stockInput.setAttribute('readonly', 'readonly');
    stockInput.placeholder = 'Stock total';
    stockInput.title = 'Le stock est calcule automatiquement depuis les lots.';

    $('#product-min-stock').value = product.stock_minimum;
    $('#product-expiration-date').value = product.date_expiration || '';
    $('#product-image').value = '';

    // Afficher la section de gestion des lots et charger les lots existants
    $('#batch-management-section').style.display = 'block';
    loadProductBatches(product.id);

    // Afficher l'image existante si elle existe
    const preview = $('#product-image-preview');
    const fileNameDisplay = $('#product-image-name');
    const clearBtn = $('#clear-image-btn');

    if (product.image && product.image.trim() !== '') {
        preview.innerHTML = '<img src="' + APP_URL + '/' + product.image + '" style="width: 100%; height: 100%; object-fit: cover;" onerror="this.parentElement.innerHTML=\'<div style=\\\'text-align:center; color:var(--muted); padding:1rem;\\\'><svg width=\\\'40\\\' height=\\\'40\\\' viewBox=\\\'0 0 24 24\\\' fill=\\\'none\\\' stroke=\\\'currentColor\\\' stroke-width=\\\'1.5\\\' style=\\\'opacity:0.4;\\\'><rect x=\\\'3\\\' y=\\\'3\\\' width=\\\'18\\\' height=\\\'18\\\' rx=\\\'2\\\' ry=\\\'2\\\'></rect><circle cx=\\\'8.5\\\' cy=\\\'8.5\\\' r=\\\'1.5\\\'></circle><polyline points=\\\'21 15 16 10 5 21\\\'></polyline></svg><p style=\\\'font-size:0.75rem; margin-top:0.5rem;\\\'>Image introuvable</p></div>\'">';
        fileNameDisplay.textContent = 'Image actuelle';
        clearBtn.style.display = 'inline-flex';
    } else {
        preview.innerHTML = '<div style="text-align: center; color: var(--muted); padding: 1rem;"><svg width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" style="opacity: 0.4;"><rect x="3" y="3" width="18" height="18" rx="2" ry="2"></rect><circle cx="8.5" cy="8.5" r="1.5"></circle><polyline points="21 15 16 10 5 21"></polyline></svg><p style="font-size: 0.75rem; margin-top: 0.5rem;">Aucune image</p></div>';
        fileNameDisplay.textContent = '';
        clearBtn.style.display = 'none';
    }

    // Selectionner la bonne categorie
    const categorySelect = $('#product-category');
    categorySelect.value = product.category_id;

    // Selectionner le type de taxe
    const taxSelect = $('#product-tax');
    if (taxSelect && product.taxe_id) {
        taxSelect.value = product.taxe_id;
    }
    // Fige sur le groupe A si le magasin n'est pas homologue DGI
    applyTaxGroupHomologationLock();

    // Selectionner le type de vente (unite ou poids)
    const typeSelect = $('#product-type');
    if (typeSelect && product.product_type) {
        typeSelect.value = product.product_type;
    }

    // Selectionner le type de service (BIE, SER, TAX)
    const prodServiceSelect = $('#product-prod-service');
    if (prodServiceSelect && product.prod_service) {
        prodServiceSelect.value = product.prod_service;
    }

    // Selectionner la remise
    const remiseTypeSelect = $('#product-remise-type');
    const remiseValueInput = $('#product-remise-value');
    if (remiseTypeSelect && product.remise_type !== undefined) {
        remiseTypeSelect.value = product.remise_type || '%';
    }
    if (remiseValueInput && product.remise_value !== undefined) {
        remiseValueInput.value = product.remise_value || 0;
    }

    const taxeSpecifiqueTypeSelect = $('#product-taxe-specifique-type');
    const taxeSpecifiqueValueInput = $('#product-taxe-specifique-value');
    if (taxeSpecifiqueTypeSelect && product.taxe_specifique_type !== undefined) {
        taxeSpecifiqueTypeSelect.value = product.taxe_specifique_type || '%';
    }
    if (taxeSpecifiqueValueInput && product.taxe_specifique_value !== undefined) {
        taxeSpecifiqueValueInput.value = product.taxe_specifique_value || 0;
    }

    $('#product-modal').classList.add('active');
}

function deleteProduct(id) {
    if (confirm('Supprimer definitivement ce produit ?')) {
        const formData = new FormData();
        formData.append('id', id);
        fetch(APP_URL + '/api/produit/delete', {
            method: 'POST',
            body: formData
        })
            .then(res => res.json())
            .then(data => {
                if (data.success) {
                    alert('Produit supprime !');
                    window.location.reload();
                } else {
                    alert(data.error || 'Erreur suppression');
                }
            })
            .catch(() => alert('Erreur serveur'));
    }
}

// ==================== USER MANAGEMENT ====================

/**
 * Génère un code agent aléatoire au format AFxxxx (« AF » + 4 chiffres).
 *
 * Le code est purely indicatif côté interface : le serveur reste l'autorité
 * (utilisateurs.agent_code est UNIQUE) et réattribue un code libre si celui
 * proposé est déjà pris.
 */
function generateAgentCode() {
    const random = Math.floor(Math.random() * 10000).toString().padStart(4, '0');
    return 'AF' + random;
}

/** Applique un nouveau code agent aléatoire dans le champ du modal. */
function refreshAgentCode() {
    const field = document.getElementById('user-agent-code');
    if (field) field.value = generateAgentCode();
}

function openAddUserModal() {
    document.getElementById('user-modal-title').innerHTML = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="margin-right: 8px; vertical-align: middle;"><path d="M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path><circle cx="8.5" cy="7" r="4"></circle><line x1="20" y1="8" x2="20" y2="14"></line><line x1="23" y1="11" x2="17" y2="11"></line></svg>Ajouter un utilisateur';
    document.getElementById('user-id').value = '';
    document.getElementById('user-username').value = '';
    document.getElementById('user-fullname').value = '';
    document.getElementById('user-password').value = '';
    document.getElementById('user-password').required = true;
    // Code agent généré aléatoirement (AFxxxx)
    refreshAgentCode();
    const roleSelect = document.getElementById('user-role1');
    if (roleSelect) roleSelect.value = 'vendeur';
    document.getElementById('user-actif').value = '1';
    const emailEl = document.getElementById('user-email');
    const telEl = document.getElementById('user-telephone');
    const tfaEl = document.getElementById('user-2fa');
    if (emailEl) emailEl.value = '';
    if (telEl) telEl.value = '';
    if (tfaEl) tfaEl.checked = false;
    const shopEl = document.getElementById('user-shop');
    if (shopEl) shopEl.selectedIndex = 0;
    document.getElementById('password-hint').style.display = 'none';
    document.getElementById('user-modal').style.display = 'flex';
}

function openEditUserModal(id, username, fullname, role, actif, agentCode, email, telephone, twoFactor, shopId) {
    const modal = document.getElementById('user-modal');
    const roleSelect = document.getElementById('user-role1');
    const actifSelect = document.getElementById('user-actif');

    document.getElementById('user-modal-title').innerHTML = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="margin-right: 8px; vertical-align: middle;"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"></path><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"></path></svg>Modifier l\'utilisateur';
    document.getElementById('user-id').value = id;
    document.getElementById('user-username').value = username;
    document.getElementById('user-fullname').value = fullname;
    document.getElementById('user-agent-code').value = agentCode || generateAgentCode();
    document.getElementById('user-password').value = '';
    document.getElementById('user-password').required = false;
    document.getElementById('password-hint').style.display = 'inline';

    // New fields
    const emailEl = document.getElementById('user-email');
    const telEl = document.getElementById('user-telephone');
    const tfaEl = document.getElementById('user-2fa');
    const shopEl = document.getElementById('user-shop');
    if (emailEl) emailEl.value = email || '';
    if (telEl) telEl.value = telephone || '';
    if (tfaEl) tfaEl.checked = !!twoFactor;
    if (shopEl && shopId) shopEl.value = shopId;

    // Role select
    if (roleSelect) roleSelect.value = role;

    if (actif == 1) {
        actifSelect.selectedIndex = 0;
    } else {
        actifSelect.selectedIndex = 1;
    }

    modal.style.display = 'flex';
}

function closeUserModal() {
    document.getElementById('user-modal').style.display = 'none';
}

function saveUser(event) {
    event.preventDefault();
    const formData = new FormData();
    const userId = document.getElementById('user-id').value;
    const username = document.getElementById('user-username').value;
    const fullname = document.getElementById('user-fullname').value;
    const password = document.getElementById('user-password').value;
    const agentCode = document.getElementById('user-agent-code').value;

    // Get role value directly from the select element
    const roleSelect = document.getElementById('user-role1');
    const role = roleSelect ? roleSelect.value : 'vendeur';
    const actif = document.getElementById('user-actif').value;


    const url = userId ? APP_URL + '/api/update/user' : APP_URL + '/api/create/user';

    const email = document.getElementById('user-email') ? document.getElementById('user-email').value : '';
    const telephone = document.getElementById('user-telephone') ? document.getElementById('user-telephone').value : '';
    const twoFactor = document.getElementById('user-2fa') ? (document.getElementById('user-2fa').checked ? '1' : '0') : '0';
    const shopSelect = document.getElementById('user-shop');
    const shopId = shopSelect ? shopSelect.value : '';

    if (userId) {
        formData.append('id', userId);
        formData.append('nom_utilisateur', username);
        formData.append('nom_complet', fullname);
        formData.append('role', role);
        formData.append('actif', actif);
        formData.append('agent_code', agentCode);
        formData.append('email', email);
        formData.append('telephone', telephone);
        formData.append('two_factor_enabled', twoFactor);
        if (shopId) formData.append('shop_id', shopId);
        if (password) {
            formData.append('mot_de_passe', password);
        }
        // Handle profile image upload
        const profileImageInput = document.getElementById('user-profile-image');
        if (profileImageInput && profileImageInput.files.length > 0) {
            formData.append('profile_image', profileImageInput.files[0]);
        }
    } else {
        formData.append('username', username);
        formData.append('fullname', fullname);
        formData.append('password', password);
        formData.append('role', role);
        formData.append('actif', actif);
        formData.append('agent_code', agentCode);
        formData.append('email', email);
        formData.append('telephone', telephone);
        // La 2FA est un choix explicite du formulaire (unchecked = 0).
        formData.append('two_factor_enabled', twoFactor);
        if (shopId) formData.append('shop_id', shopId);
    }

    fetch(url, {
        method: 'POST',
        body: formData
    })
        .then(res => {
            return res.json();
        })
        .then(data => {
            if (data.success) {
                alert(userId ? 'Utilisateur modifie !' : 'Utilisateur cree !');
                closeUserModal();
                window.location.reload();
            } else if (data.code === 'shop_required') {
                // Aucune boutique de rattachement : message métier explicite
                // (le compte ne peut pas exister sans boutique).
                alert(data.message || 'Boutique non selectionnee : un utilisateur doit etre rattache a une boutique.');
            } else {
                // Show detailed error
                let errorMsg = 'Erreur: ';
                if (data.error) {
                    errorMsg += data.error;
                    // Le serveur peut compléter l'erreur d'un message métier
                    // (ex. « Boutique non sélectionnée » + explication).
                    if (data.message && data.message !== data.error) {
                        errorMsg += ' — ' + data.message;
                    }
                } else if (data.message) {
                    errorMsg += data.message;
                } else if (data.success === false) {
                    errorMsg += 'La mise a jour a echoue (success=false)';
                } else {
                    errorMsg += JSON.stringify(data);
                }
                alert(errorMsg);
            }
        })
        .catch((err) => {
            console.error('Fetch error:', err);
            alert('Erreur serveur: ' + err.message);
        });

    return false;
}

function deleteUser(id) {
    if (confirm('Supprimer definitivement cet utilisateur ?\n\nSes ventes, bulletins de paie et lignes hotel seront CONSERVES (seul son nom sera affiche "Utilisateur supprime").')) {
        const formData = new FormData();
        formData.append('id', id);
        fetch(APP_URL + '/api/delete/user', {
            method: 'POST',
            body: formData
        })
            .then(res => res.json())
            .then(data => {
                if (data.success) {
                    alert('Utilisateur supprime !');
                    window.location.reload();
                } else {
                    alert(data.error || 'Erreur suppression');
                }
            })
            .catch(() => alert('Erreur serveur'));
    }
}

// ==================== CATEGORY MANAGEMENT ====================

// Load categories from API into select elements
let categoriesCache = [];

async function loadCategories() {
    try {
        const res = await fetch(APP_URL + '/api/categories');
        categoriesCache = await res.json();
        populateCategorySelect('product-category', categoriesCache);
        // Ne pas écraser category-filter car il est déjà rempli côté PHP
    } catch (e) {
        console.error('Erreur chargement categories:', e);
    }
}

function populateCategorySelect(selectId, categories) {
    const select = document.getElementById(selectId);
    if (!select) return;

    select.innerHTML = '<option value="">Sélectionner...</option>';
    categories.forEach(cat => {
        const option = document.createElement('option');
        option.value = cat.id;
        option.textContent = cat.category || cat.nom || cat.name;
        select.appendChild(option);
    });
}

function openCategoryModal() {
    document.getElementById('category-modal-title').textContent = 'Ajouter une catégorie';
    document.getElementById('category-id').value = '';
    document.getElementById('category-name').value = '';
    document.getElementById('category-modal').style.display = 'flex';
}

function editCategory(category) {
    document.getElementById('category-modal-title').textContent = 'Modifier la catégorie';
    document.getElementById('category-id').value = category.id;
    document.getElementById('category-name').value = category.nom;
    document.getElementById('category-modal').style.display = 'flex';
}

function closeCategoryModal() {
    document.getElementById('category-modal').style.display = 'none';
}

function saveCategory(event) {
    event.preventDefault();
    const formData = new FormData();
    formData.append('category', document.getElementById('category-name').value);
    const categoryId = document.getElementById('category-id').value;
    const url = categoryId ? APP_URL + '/api/categories/update' : APP_URL + '/api/categories';

    if (categoryId) {
        formData.append('id', categoryId);
    }

    fetch(url, {
        method: 'POST',
        body: formData
    })
        .then(res => res.json())
        .then(data => {
            if (data.success) {
                alert(categoryId ? 'Catégorie modifiée !' : 'Catégorie créée !');
                closeCategoryModal();
                window.location.reload();
            } else {
                alert(data.error || 'Erreur');
            }
        })
        .catch(() => alert('Erreur serveur'));

    return false;
}

function deleteCategory(id) {
    if (confirm('Supprimer definitivement cette catégorie ?')) {
        const formData = new FormData();
        formData.append('id', id);
        fetch(APP_URL + '/api/delete/category', {
            method: 'POST',
            body: formData
        })
            .then(res => res.text())
            .then(data => {
                alert('Catégorie supprimée !');
                window.location.reload();
            })
            .catch(() => alert('Erreur serveur'));
    }
}


// ==================== SERVICE BILL FETCHER (DGI - facture enregistrée) ====================
// Service Bill API proxy URL (évite CORS)
// GET https://osat-energie.com/dgi/facture/?store_isf=...&invoice_number=...
const SERVICE_BILL_API_URL = APP_URL + '/api/service-bill';

async function fetchServiceBillData(invoice_number, store_isf) {

    try {
        const url = SERVICE_BILL_API_URL
            + '?store_isf=' + encodeURIComponent(store_isf || '')
            + '&invoice_number=' + encodeURIComponent(invoice_number || '');
        const resp = await fetch(url, {
            method: 'GET',
            headers: { 'Accept': 'application/json' }
        });
        if (resp.ok) {
            const data = await resp.json();
            return data.success ? data : null;
        }
        console.warn('Service bill API non-OK:', resp.status);
    } catch (e) {
        console.warn('Service bill API error:', e);
    }
    return null;
}

// Catégories de taxes (DGI) pour le détail HT/TVA
const PROFORMA_TAX_CATEGORIES = [
    { key: 'haa', label: 'A', tax: 0, description: 'EXONERE ET HORS CHAMP', ts: 'tsa' },
    { key: 'hab', label: 'B', tax: 16, description: 'Taxable', ts: 'tsb' },
    { key: 'hac', label: 'C', tax: 5, description: 'Taxable', ts: 'tsc' },
    { key: 'had', label: 'D', tax: 0, description: 'Régimes dérogatoires TVA', ts: 'tsd' },
    { key: 'hae', label: 'E', tax: 0, description: 'Exportation et opération assimilée', ts: 'tse' },
    { key: 'haf', label: 'F', tax: 16, description: 'TVA marché public à financement ext.', ts: 'tsf' },
    { key: 'hag', label: 'G', tax: 5, description: 'TVA marché public à financement ext.', ts: 'tsg' },
    { key: 'hah', label: 'H', tax: 0, description: 'Consignation/déconsignation emballage', ts: 'tsh' },
    { key: 'hai', label: 'I', tax: 0, description: 'Garantie et caution', ts: 'tsi' },
    { key: 'haj', label: 'J', tax: 0, description: 'Débours', ts: 'tsj' },
    { key: 'hak', label: 'K', tax: 0, description: 'Opérations par les non-assujettis', ts: 'tsk' },
    { key: 'hal', label: 'L', tax: 0, description: 'Prélèvements sur les ventes', ts: 'tsl' },
    { key: 'ham', label: 'M', tax: 0, description: 'Ventes réglementées TVA spécifique', ts: 'tsm' },
    { key: 'han', label: 'N', tax: 0, description: 'TVA spécifique', ts: 'tsn' },
    { key: 'hao', label: 'O', tax: 1, description: 'Taxable', ts: 'tso' },
    { key: 'hap', label: 'P', tax: 1, description: 'TVA marché public à financement ext.', ts: 'tsp' }
];

function parseHtTva(htTvaRaw, tsRaw) {
    // Le champ ht_tva est une chaîne JSON imbriquée:
    // { success, message, data: { ha: {hab, hac, ...}, va: {vab, vac, ...}, ts: {tsb, tsc, ...} } }
    let haData = {};
    let vaData = {};
    let tsData = {};
    try {
        if (tsRaw) {
            tsData = typeof tsRaw === 'string' ? JSON.parse(tsRaw) : tsRaw;
        }
    } catch (e) {
        console.warn('parseHtTva ts error:', e);
    }
    try {
        if (!htTvaRaw) return { ha: {}, va: {}, ts: tsData };
        const parsed = typeof htTvaRaw === 'string' ? JSON.parse(htTvaRaw) : htTvaRaw;
        if (parsed && parsed.data) {
            haData = parsed.data.ha || {};
            vaData = parsed.data.va || {};
            if (Object.keys(tsData).length === 0) {
                tsData = parsed.data.ts || {};
            }
        }
    } catch (e) {
        console.warn('parseHtTva error:', e);
    }
    return { ha: haData, va: vaData, ts: tsData };
}

function buildProformaTaxBreakdownHtml(htTvaRaw, tsRaw) {
    const { ha, va, ts } = parseHtTva(htTvaRaw, tsRaw);
    let html = '';
    PROFORMA_TAX_CATEGORIES.forEach(cat => {
        const ht = parseFloat(ha[cat.key]) || 0;
        const vaKey = 'va' + cat.key.slice(-1); // haa -> vaa, hab -> vab
        const vat = parseFloat(va[vaKey]) || 0;
        const tsValue = parseFloat(ts[cat.ts]) || 0;
        if (Math.abs(ht) > 0 || Math.abs(vat) > 0 || Math.abs(tsValue) > 0) {
            const htLabel = cat.tax === 0 ? 'TOTAL' : 'HT';
            const taxRateText = cat.tax === 0 ? '' : (' ' + cat.tax + '%');
            html += '<div class="receipt-total-row" style="padding-left:10px;">'
                + '<span>' + htLabel + '[' + cat.label + '] ' + cat.description + taxRateText + ' :</span>'
                + '<span>' + ht.toFixed(2) + ' Fc</span>'
                + '</div>';
            if (Math.abs(tsValue) > 0) {
                html += '<div class="receipt-total-row" style="padding-left:10px;">'
                    + '<span>TS[' + cat.label + '] ' + cat.description + taxRateText + ' :</span>'
                    + '<span>' + tsValue.toFixed(2) + ' Fc</span>'
                    + '</div>';
            }
            if (Math.abs(vat) > 0) {
                html += '<div class="receipt-total-row" style="padding-left:10px;">'
                    + '<span>TVA[' + cat.label + '] ' + cat.description + taxRateText + ' :</span>'
                    + '<span>' + vat.toFixed(2) + ' Fc</span>'
                    + '</div>';
            }
        }
    });
    return html;
}

function getTaxRateFromGroup(group) {
    if (!group) return 0;
    const g = String(group).toUpperCase();
    const cat = PROFORMA_TAX_CATEGORIES.find(c => c.label === g);
    return cat ? cat.tax : 0;
}

function getDiscountLabelForArticle(article) {
    const value = article.priceModification;
    if (value === null || value === undefined || value === '') {
        if (!article.remise_value || parseFloat(article.remise_value) <= 0) return '';
        if (article.remise_type === 'CDF') {
            return ' - ' + parseFloat(article.remise_value).toFixed(2) + 'Fc';
        }
        return ' - ' + article.remise_value + '% ';
    }
    const str = String(value).trim();
    if (str === '') return '';
    if (str.indexOf('%') !== -1) {
        return ' - ' + str + '';
    }
    const num = parseFloat(str);
    if (isNaN(num) || num <= 0) return '';
    return ' - ' + num.toFixed(2) + 'Fc';
}

function getTaxSpecificLabelForArticle(article) {
    const value = article.taxSpecificValue;
    if (value === null || value === undefined || value === '') return '';
    const str = String(value).trim();
    if (str === '') return '';
    if (str.indexOf('%') !== -1) {
        return ' <span style="color:#b45309;font-weight:700;">[TS]</span> ' + str;
    }
    const num = parseFloat(str);
    if (isNaN(num) || num <= 0) return '';
    return ' <span style="color:#b45309;font-weight:700;">[TS]</span> ' + num.toFixed(2) + 'Fc';
}

function getTaxSpecificUnitForArticle(article) {
    const amount = parseFloat(article.taxSpecificAmount);
    if (!isNaN(amount) && amount > 0) return amount;
    const value = article.taxSpecificValue;
    if (value === null || value === undefined || value === '') return 0;
    const str = String(value).trim();
    if (str === '') return 0;
    const price = parseFloat(article.price) || 0;
    if (str.indexOf('%') !== -1) {
        return price * (parseFloat(str) / 100);
    }
    return parseFloat(str) || 0;
}

function renderServiceBillContent(data, sale) {
    // data = { success, data: { id, store_phone, ..., ht_tva: "{...}", ... } }
    // (la nouvelle API renvoie directement la facture dans data)
    let info = data && data.data ? data.data : data;

    // Si l'API a renvoyé un wrapper supplémentaire { data: {...} }, on l'aplatit
    if (info && info.data && info.data.invoice_number) {
        info = info.data;
    }

    // Parser les articles si c'est une chaîne JSON
    let articlesList = [];
    if (info.articles) {
        if (typeof info.articles === 'string') {
            try { articlesList = JSON.parse(info.articles); } catch (e) { console.warn('Articles parse error:', e); }
        } else if (Array.isArray(info.articles)) {
            articlesList = info.articles;
        }
    }

    // Numéro de facture (fallback sur la vente locale)
    const invoiceNumber = info.invoice_number || (sale && sale.numero_facture) || '';

    // ============= Construction du HTML =============
    let html = '<div class="receipt">';

    // ----- Header -----
    html += '<div class="receipt-header">';
    // Bandeau PROFORMA
    html += '<div style="text-align:center; font-weight:800; font-size:24px; color:#000; margin-bottom:10px; border-bottom:2px solid #000; padding-bottom:5px;">DUPLICATA</div>';
    if (STORE_INFO.logo) html += '<img src="' + STORE_INFO.logo + '" class="receipt-logo" alt="Logo">';
    html += '<div class="store-name">' + (info.store_name || STORE_INFO.name) + '</div>';
    html += '<div class="store-info">';

    html += '<div><strong>Point de vente :</strong> ' + (info.pdv || STORE_INFO.pdv) + '</div>';
    html += '<div>Addresse : ' + (info.store_address || STORE_INFO.address) + '</div>';
    html += '<div>Tel: ' + (info.store_phone || STORE_INFO.phone) + '</div>';
    if (info.store_email || STORE_INFO.email) html += '<div>Email: ' + (info.store_email || STORE_INFO.email) + '</div>';
    if (info.store_ice) html += '<div>ID Nat: ' + info.store_ice + '</div>';
    if (info.store_rccm) html += '<div>RCCM: ' + info.store_rccm + '</div>';
    if (info.store_isf) html += '<div>Numero Impot: ' + info.store_isf + '</div>';
    html += '</div>';

    // Section Vendeur / Client
    const vendeur = info.sellerName || (sale && sale.nom_vendeur) || 'N/A';
    const agentNumber = (sale && sale.agent_code) || (typeof CURRENT_USER !== 'undefined' && CURRENT_USER.agentCode) || '';
    const clientNom = info.client_name || '';
    const clientNumero = info.client_number || '';
    const clientAddress = info.client_address || (sale && sale.client_adresse) || '';
    const clientType = info.client_type || '';
    const clientNif = info.client_nif || '';
    // Facture de recharge (paiement Electricité/Eau) : la DGI renvoie le
    // service demandé et le numéro de compteur utilisé pour la recherche.
    const providerService = info.providerService || (sale && sale.service) || '';
    const numeroCompteur = info.deviceId || '';

    // NB: font-size 11px pour rester uniforme avec la facture finale
    // (/recharges) et l'aperçu /caisse (même police, même espacement).
    html += '<div class="client-vendor-info" style="border-top:1px dashed #ccc; margin-top:6px; padding-top:6px; text-align:left; font-size:11px; line-height:1.5;">';
    html += '<div style="display:flex; justify-content:space-between; gap:10px;"><span><strong>VENDEUR:</strong></span><span>' + vendeur + '</span></div>';
    if (agentNumber) html += '<div style="display:flex; justify-content:space-between; gap:10px;"><span><strong>Numero Agent:</strong></span><span>' + agentNumber + '</span></div>';
    if (clientNom) html += '<div style="display:flex; justify-content:space-between; gap:10px;"><span><strong>CLIENT:</strong></span><span>' + clientNom + '</span></div>';
    if (clientNumero) html += '<div style="display:flex; justify-content:space-between; gap:10px;"><span><strong>NUM:</strong></span><span>' + formatPhoneNumber(clientNumero) + '</span></div>';
    if (clientAddress) html += '<div style="display:flex; justify-content:space-between; gap:10px;"><span><strong>ADRESSE:</strong></span><span>' + clientAddress + '</span></div>';
    if (clientType) html += '<div style="display:flex; justify-content:space-between; gap:10px;"><span><strong>TYPE:</strong></span><span>' + getClientTypeLabel(clientType) + '</span></div>';
    if (providerService === 'ELECTRICITE' || providerService === 'EAU') {
        html += '<div style="display:flex; justify-content:space-between; gap:10px;"><span><strong>SERVICE:</strong></span><span>' + getProviderServiceLabel(providerService) + '</span></div>';
        if (numeroCompteur) html += '<div style="display:flex; justify-content:space-between; gap:10px;"><span><strong>N° COMPTEUR:</strong></span><span>' + numeroCompteur + '</span></div>';
    }
    if (clientNif) html += '<div style="display:flex; justify-content:space-between; gap:10px;"><span><strong>NIF:</strong></span><span>' + clientNif + '</span></div>';
    html += '</div>';
    html += '</div>'; // fin receipt-header

    // ----- Meta (type + référence) -----
    html += '<div class="receipt-meta" style="justify-content:center; font-size:14px; font-weight:555; display:flex; flex-direction:column; text-align:center; gap:4px;">';
    html += '<div>' + getInvoiceTypeLabel(info.invoice_type) + '</div>';
    // if (info.invoice_ref) html += '<div style="font-size:11px; color:#888; font-style:italic;">Réf: ' + info.invoice_ref + '</div>';
    if (info.ref_facture) html += '<div style="font-size:11px; color:#888; font-style:italic;">' + info.ref_facture + '</div>';
    if (info.ref_facture) html += '<div style="font-size:11px; color:#888; font-style:italic;">' + getExonerationLabel(info.exoneration).toUpperCase() + '</div>';
    //if (info.payment_type) html += '<div style="font-size:11px; color:#666;">Paiement: ' + info.payment_type + '</div>';
    html += '</div>';

    // ----- Articles -----
    html += '<div class="receipt-items"><table class="receipt-table"><thead><tr><th>Article</th><th style="text-align:right">Total HT</th></tr></thead><tbody>';
    let totalQty = 0;
    if (articlesList.length > 0) {
        articlesList.forEach(article => {
            const price = parseFloat(article.price) || 0;
            const quantity = parseFloat(article.quantity) || 1;
            const taxRate = getTaxRateFromGroup(article.taxGroup);
            const specificTaxUnit = getTaxSpecificUnitForArticle(article);
            const vatOnSpecificTax = specificTaxUnit * (taxRate / 100);
            const articleTotal = price * quantity + specificTaxUnit + vatOnSpecificTax;
            totalQty += quantity;
            const taxLabel = article.taxGroup || 'null';
            const prodService = article.type ? '<span class="item-prod-service">[' + article.type + ']</span>' : '';
            const discountLabel = getDiscountLabelForArticle(article);
            const specificTaxLabel = getTaxSpecificLabelForArticle(article);
            html += '<tr class="item-name-row">';
            html += '<td colspan="2"><span class="item-name">' + (article.name || 'Article') + '<span class="item-tax-badge">' + taxLabel + '</span>' + prodService + '<small style="color:var(--success);font-weight:600;">' + discountLabel + '</small><small style="color:#b45309;font-weight:600;">' + specificTaxLabel + '</small></span></td>';
            html += '</tr>';
            html += '<tr class="item-detail-row">';
            html += '<td class="item-qty">' + quantity + ' x ' + price.toFixed(2) + ' Fc</td>';
            html += '<td class="item-total">' + articleTotal.toFixed(2) + ' Fc</td>';
            html += '</tr>';
        });
    } else {
        html += '<tr><td colspan="2" style="text-align:center; color:#888; padding:8px;">Aucun article</td></tr>';
    }
    html += '</tbody></table></div>';

    // ----- Totaux -----
    const total = parseFloat(info.total || 0);
    const tva = parseFloat(info.vtotal || 0);
    const sousTotalHT = total - tva;

    html += '<div class="receipt-totals">';

    // Détail HT/TVA/TS par catégorie (depuis ht_tva et ts)
    html += buildProformaTaxBreakdownHtml(info.ht_tva, info.ts);

    // Total TVA + TOTAL TTC
    const infoHomologationRaw = info.store_homologation;
    const isTvaVisible = !(infoHomologationRaw === 0 || infoHomologationRaw === '0' || infoHomologationRaw === false);
    if (isTvaVisible) {
        html += '<div class="receipt-total-row"><span>Total TVA:</span><span>' + tva.toFixed(2) + ' Fc</span></div>';
    }
    html += '<div class="receipt-total-row grand-total"><span>TOTAL TTC:</span><span>' + total.toFixed(2) + ' Fc</span></div>';

    // Bloc paiement (taux + USD + nb articles + montant en lettres)
    const amountInWords = posCart && posCart.numberToFrenchWords ? posCart.numberToFrenchWords(total) : '';
    const usdRate = (typeof USD_RATE !== 'undefined' && USD_RATE > 0) ? USD_RATE : 0;
    if (info.remise != null && parseFloat(info.remise) !== 0) {
        html += '<div class="receipt-total-row" style="font-size:11px; color:#555;"><span>Remise :</span><span>' + parseFloat(info.remise).toFixed(2) + ' Fc</span></div>';
    }
    // ⚠️ Les lignes du taux ne s'affichent que si le taux est OFFICIEL
    //    (source DGI). En mode super_admin, le taux n'est pas un taux de
    //    la DGI : il ne figure pas sur un duplicata.
    //    Rappel : le taux affiché est celui du MOMENT (le duplicata est
    //    relu auprès de la DGI au moment de l'impression).
    if (typeof tauxAfficheSurFacture === 'function' ? tauxAfficheSurFacture() : true) {
        html += '<div class="receipt-total-row">'
            + '<span>TAUX DU JOUR :</span><span>' + (usdRate || '-') + ' Fc/USD</span>'
            + '</div>';
        html += '<div class="receipt-total-row">'
            + '<span>Equivalent en USD :</span><span>' + (usdRate ? (total < 0 ? -total / usdRate : total / usdRate).toFixed(2) + ' $' : '-') + '</span>'
            + '</div>';
    }
    // Bloc paiement (support multi-paiements depuis payment_type JSON)
    if (info.payment_type) {
        let paymentList = [];
        try {
            const parsed = JSON.parse(info.payment_type);
            if (Array.isArray(parsed)) paymentList = parsed;
        } catch (e) { /* garder la valeur brute ci-dessous */ }
        if (paymentList.length > 0) {
            paymentList.forEach(p => {
                const label = getPaymentTypeLabel(p.name) || p.name || 'Paiement';
                const amount = parseFloat(p.amount) || 0;
                const curCode = 'Fc';
                html += '<div class="receipt-total-row" style="font-size:11px; color:#555;">'
                    + '<span>' + label + ':</span><span>' + amount.toFixed(2) + ' ' + curCode + '</span>'
                    + '</div>';
            });
        } else {
            html += '<div class="receipt-total-row" style="font-size:11px; color:#555;">'
                + '<span>Paiement:</span><span>' + info.payment_type + '</span>'
                + '</div>';
        }
    }
    html += '<div class="receipt-total-row" style="font-size:12px; color:#000; font-weight:700;">'
        + '<span>Nombre d\'article(s):</span><span>' + totalQty.toFixed(2) + '</span>'
        + '</div>';

    if (amountInWords) {
        html += '<div style="text-align:center; font-size:13px; color:#000; margin-top:2px;">Arrêté le présent duplicata à la somme de ' + amountInWords + ' congolais toutes taxes comprises</div>';
    }
    // Si la DGI renvoie homologation:false, le magasin n'est pas homologué :
    // on masque l'ISF et le bloc "Eléments de sécurité" de la facture
    // normalisée (par défaut on les affiche).
    const storeHomologationRaw = info.store_homologation;
    const isHomologuee = !(storeHomologationRaw === 0 || storeHomologationRaw === '0' || storeHomologationRaw === false);
    if (isHomologuee && (info.isf || info.store_isf)) {
        html += '<div style="margin:10px 0; font-size:13px; color:#000; border:1px solid #000; padding:8px; border-radius:4px; text-align:center;">ISF : ' + (info.isf || info.store_isf) + '</div>';
    }

    // Commentaire
    // if (info.comment || info.providerService) {
    //     html += '<div style="margin:10px 0; font-size:11px; color:#333; border:1px dashed #ccc; padding:8px; border-radius:4px; text-align:left;">';
    //     html += '<div style="font-weight:bold; text-decoration:underline; margin-bottom:4px;">Commentaire/Remarque :</div>';
    //     html += '<div>' + (info.comment || info.providerService || 'Aucun commentaire') + '</div>';
    //     html += '</div>';
    // }
    html += '</div>'; // fin receipt-totals

    // ----- Bloc sécurité DGI -----
    // IMPORTANT : le style de ce bloc (background vert + bordure verte)
    // est utilisé par paper-type.js pour détecter le bloc DGI lors de la
    // transformation du ticket en facture A4 (cf. recherche des couleurs
    // `e8f5e9` / `4caf50` dans public/assets/js/paper-type.js). Tout
    // changement de style ici DOIT être reporté dans paper-type.js pour
    // que les éléments DGI continuent à être regroupés correctement dans
    // la zone "Eléments de sécurité" de la preview A4.
    if (isHomologuee && (info.codeDEFDGI || info.counters || info.nim)) {
        html += '<div style="background: #e8f5e9; border: 1px solid #4caf50; border-radius: 8px; padding: 10px; margin: 10px 0; text-align: center;">';
        html += '<div style="color: #2e7d32; font-weight: bold; font-size: 11px;">--- Elements de securite de la facture normalisee ---</div>';
        html += '<div style="font-size: 12px; color: #555; margin-top: 4px;">';
        if (info.codeDEFDGI) html += 'CODE DEF/DGI: ' + info.codeDEFDGI;
        if (info.nim) html += '<br> DEF NID : ' + info.nim;
        if (info.counters) html += '<br> DEF Compteurs: ' + info.counters;
        if (info.dateDGI) html += '<br> DEF Heure : ' + info.dateDGI;
        html += '</div></div>';
    }

    // ----- Footer (QR + barcode + facture n°) -----
    html += '<div class="receipt-footer">';
    if (info.qrCode) html += '<div id="service-bill-qrcode" class="qrcode-container"></div>';
    html += '<div class="barcode">FACTURE n°' + invoiceNumber + '</div>';
    if (info.dateDGI) html += '<div style="font-size:13px; color:#000; margin-top:4px;">Date : ' + info.dateDGI + '</div>';
    html += '<div class="thank-you">Merci de votre visite!</div>';
    html += '<div style="margin-top:5px; font-size:9px; font-style:italic;">---Powered By Osat---</div>';
    html += '</div></div>';

    // Génération du QR code DGI
    if (info.qrCode) {
        setTimeout(() => posCart.generateDGIQRCode(info.qrCode, 'service-bill-qrcode'), 100);
    }

    return html;
}

// ==================== SALE DETAILS ====================

// Relance la synchronisation DGI d'une vente en attente.
// La DGI était indisponible au moment de l'émission : OSAT a mis la demande
// en attente de son côté et reviendra vers nous. Cette action relit la
// facture auprès d'OSAT et écrit les éléments de sécurité en base.
async function resyncDgi(saleId, badgeEl) {
    const previous = badgeEl ? badgeEl.innerHTML : '';
    if (badgeEl) {
        badgeEl.innerHTML = '⏳ Synchronisation...';
        badgeEl.style.pointerEvents = 'none';
    }

    try {
        const res = await fetch(APP_URL + '/api/vente/' + saleId + '/dgi-sync', {
            method: 'POST',
            headers: { 'Accept': 'application/json' }
        });
        const data = await res.json();

        if (data.success && data.status === 'synced') {
            alert('Facture synchronisée avec la DGI.');
            // Recharger la page pour afficher le compteur / code DEF/DGI
            window.location.reload();
            return;
        }

        const message = data.message || 'La facture est toujours en attente de résolution DGI.';
        alert(message);

        if (badgeEl) {
            badgeEl.innerHTML = previous;
            badgeEl.style.pointerEvents = '';
        }
    } catch (e) {
        console.error('[DGI SYNC] Erreur:', e);
        alert('Erreur lors de la synchronisation DGI : ' + e.message);
        if (badgeEl) {
            badgeEl.innerHTML = previous;
            badgeEl.style.pointerEvents = '';
        }
    }
}

// Affiche le contenu d'un détail de vente (PROFORMA via DGI uniquement)
async function viewSaleDetails(saleId) {
    const response = await fetch(APP_URL + '/api/vente/' + saleId + '/details');
    const data = await response.json();

    if (data.error) {
        alert(data.error);
        return;
    }

    const sale = data.sale;

    // On tente TOUJOURS de récupérer la version enrichie depuis l'API DGI
    // (/api/service-bill), y compris pour les factures générées lorsque le
    // magasin n'était pas homologué (store_homologation = 0) : elles sont
    // bel et bien enregistrées côté DGI (seul l'affichage TVA/ISF diffère,
    // géré dans renderServiceBillContent). On ne se repose plus sur
    // sale.service/sale.counters côté client pour décider s'il faut fetch,
    // car ces champs peuvent être absents localement même si la facture
    // existe côté DGI.
    document.getElementById('sale-details-content').innerHTML = '<div style="text-align:center; padding:40px;"><div class="spinner"></div><p style="margin-top:1rem;">Chargement des donnees DGI...</p></div>';
    document.getElementById('sale-details-modal').classList.add('active');

    const serviceData = await fetchServiceBillData(sale.numero_facture, STORE_INFO.isf);

    if (serviceData && serviceData.data) {
        document.getElementById('sale-details-content').innerHTML = renderServiceBillContent(serviceData, sale);

        // Métadonnées pour l'envoi SMS depuis le modal d'impression
        window._currentReceiptMetadata = {
            phone: sale.client_numero,
            invoiceNumber: sale.numero_facture,
            isf: STORE_INFO.isf || ''
        };

        // Réautoriser le bouton Imprimer au cas où il aurait été désactivé
        // lors d'un précédent échec (cf. branche else ci-dessous).
        const printBtnSale = document.getElementById('print-sale-btn');
        if (printBtnSale) {
            printBtnSale.disabled = false;
            printBtnSale.style.opacity = '';
            printBtnSale.style.cursor = '';
        }
        document.getElementById('print-sale-btn').onclick = () => printSaleReceipt(saleId);
    } else {
        // Échec du fetch DGI : on ne reconstruit plus le duplicata à partir
        // des données locales (les blocs TVA/ISF/QR DGI/Compteurs risquaient
        // d'être incohérents ou incomplets sans la version enrichie). On
        // affiche un message d'erreur clair et on désactive l'impression
        // puisqu'il n'y a rien à imprimer.
        const errorHtml = '<div style="text-align: center; padding: 60px 20px; color: #c62828;">' +
            '<svg width="64" height="64" viewBox="0 0 24 24" fill="none" stroke="#c62828" stroke-width="1.5" style="margin: 0 auto 16px; display: block;">' +
            '<circle cx="12" cy="12" r="10"></circle>' +
            '<line x1="12" y1="8" x2="12" y2="13"></line>' +
            '<circle cx="12" cy="16.5" r="0.8" fill="#c62828"></circle>' +
            '</svg>' +
            '<div style="font-size: 16px; font-weight: 600; margin-bottom: 8px; color: #b71c1c;">Impossible de joindre les serveurs</div>' +
            '<div style="font-size: 13px; color: #555; max-width: 420px; margin: 0 auto; line-height: 1.5;">' +
            'Le duplicata de la facture n°' + (sale.numero_facture || '') + ' n\u2019a pas pu être récupéré depuis le service DGI. ' +
            'Vérifiez votre connexion internet puis réessayez.' +
            '</div>' +
            '</div>';

        document.getElementById('sale-details-content').innerHTML = errorHtml;

        // Désactiver le bouton Imprimer : il n'y a rien à imprimer tant que
        // la facture n'a pas pu être récupérée depuis la DGI.
        const printBtnSale = document.getElementById('print-sale-btn');
        if (printBtnSale) {
            printBtnSale.disabled = true;
            printBtnSale.style.opacity = '0.4';
            printBtnSale.style.cursor = 'not-allowed';
            printBtnSale.onclick = (e) => { e.preventDefault(); e.stopImmediatePropagation(); return false; };
        }
        document.getElementById('sale-details-modal').classList.add('active');
    }
}

function printSaleReceipt(saleId) {
    const content = $('#sale-details-content').innerHTML;
    _printReceiptContent(content);
}

function closeProductModal() {
    $('#product-modal').classList.remove('active');
    $('#product-form').reset();
    $('#product-id').value = '';
    $('#product-modal-title').textContent = 'Ajouter un produit';
    $('#batch-management-section').style.display = 'none';
    $('#batch-list').innerHTML = '<p style="color: var(--muted); font-size: 0.85rem;">Aucun lot enregistre.</p>';
    $('#batch-new-stock').value = '';
    $('#batch-new-expiration').value = '';
    $('#batch-new-number').value = '';

    const stockInput = $('#product-stock');
    stockInput.removeAttribute('readonly');
    stockInput.placeholder = 'Stock initial';
    stockInput.title = "En creation, c'est le stock initial. En modification, le stock est calcule automatiquement depuis les lots.";
}

async function loadProductBatches(productId) {
    try {
        const res = await fetch(APP_URL + '/api/product-batches?product_id=' + encodeURIComponent(productId));
        const data = await res.json();
        if (data.success) {
            renderProductBatches(data.data);
        }
    } catch (e) {
        console.error('Erreur chargement lots:', e);
    }
}

function renderProductBatches(batches) {
    const container = $('#batch-list');
    if (!batches || batches.length === 0) {
        container.innerHTML = '<p style="color: var(--muted); font-size: 0.85rem;">Aucun lot enregistre.</p>';
        return;
    }

    let html = '<table style="width:100%; border-collapse:collapse; font-size:0.85rem;"><thead><tr>';
    html += '<th style="text-align:left; padding:0.5rem; border-bottom:1px solid var(--border);">Lot</th>';
    html += '<th style="text-align:center; padding:0.5rem; border-bottom:1px solid var(--border);">Stock</th>';
    html += '<th style="text-align:left; padding:0.5rem; border-bottom:1px solid var(--border);">Expiration</th>';
    html += '<th style="text-align:center; padding:0.5rem; border-bottom:1px solid var(--border);">Action</th>';
    html += '</tr></thead><tbody>';

    const today = new Date();
    today.setHours(0, 0, 0, 0);

    batches.forEach(batch => {
        let expColor = '';
        let expText = '—';
        if (batch.date_expiration) {
            const expDate = new Date(batch.date_expiration);
            const diffDays = Math.floor((expDate - today) / (1000 * 60 * 60 * 24));
            expColor = diffDays < 0 ? 'red' : (diffDays <= 7 ? 'orange' : 'green');
            expText = new Date(batch.date_expiration).toLocaleDateString('fr-FR') + (diffDays < 0 ? ' (p&eacute;rim&eacute;)' : ' (' + diffDays + 'j)');
        }
        html += '<tr>';
        html += '<td style="padding:0.5rem; border-bottom:1px solid #eee;">' + (batch.batch_number || '—') + '</td>';
        html += '<td style="text-align:center; padding:0.5rem; border-bottom:1px solid #eee;">' + parseFloat(batch.stock).toFixed(2) + '</td>';
        html += '<td style="padding:0.5rem; border-bottom:1px solid #eee; color:' + expColor + '">' + expText + '</td>';
        html += '<td style="text-align:center; padding:0.5rem; border-bottom:1px solid #eee;">';
        html += '<button type="button" class="btn btn-ghost btn-small" style="color:red;" onclick="deleteProductBatch(' + batch.id + ')" title="Supprimer le lot">Supprimer</button>';
        html += '</td>';
        html += '</tr>';
    });

    html += '</tbody></table>';
    container.innerHTML = html;
}

async function addProductBatch() {
    const productId = $('#product-id').value;
    if (!productId) {
        alert('Veuillez d\'abord enregistrer le produit.');
        return;
    }

    const stock = parseFloat($('#batch-new-stock').value);
    if (!Number.isFinite(stock) || stock <= 0) {
        alert('La quantite du lot doit etre superieure a 0.');
        return;
    }

    const formData = new FormData();
    formData.append('product_id', productId);
    formData.append('stock', stock);
    formData.append('date_expiration', $('#batch-new-expiration').value || '');
    formData.append('batch_number', $('#batch-new-number').value || '');

    try {
        const res = await fetch(APP_URL + '/api/product-batches', {
            method: 'POST',
            body: formData
        });
        const data = await res.json();
        if (data.success) {
            $('#batch-new-stock').value = '';
            $('#batch-new-expiration').value = '';
            $('#batch-new-number').value = '';
            await loadProductBatches(productId);
            // Rafraichir le stock affiche
            const productRes = await fetch(APP_URL + '/api/produit?code_barres=' + encodeURIComponent($('#product-barcode').value));
            const product = await productRes.json();
            if (product && product.id) {
                $('#product-stock').value = product.total_stock !== undefined ? product.total_stock : product.stock;
            }
        } else {
            alert(data.error || 'Erreur lors de l\'ajout du lot');
        }
    } catch (e) {
        alert('Erreur reseau');
    }
}

async function deleteProductBatch(batchId) {
    if (!confirm('Supprimer ce lot ? Le stock total sera recalcule.')) {
        return;
    }

    const formData = new FormData();
    formData.append('id', batchId);

    try {
        const res = await fetch(APP_URL + '/api/product-batches/delete', {
            method: 'POST',
            body: formData
        });
        const data = await res.json();
        if (data.success) {
            const productId = $('#product-id').value;
            await loadProductBatches(productId);
            const productRes = await fetch(APP_URL + '/api/produit?code_barres=' + encodeURIComponent($('#product-barcode').value));
            const product = await productRes.json();
            if (product && product.id) {
                $('#product-stock').value = product.total_stock !== undefined ? product.total_stock : product.stock;
            }
        } else {
            alert(data.error || 'Erreur lors de la suppression du lot');
        }
    } catch (e) {
        alert('Erreur reseau');
    }
}

function closeReceiptModal() {
    // Fermer le modal du reçu
    const receiptModal = document.getElementById('receipt-modal');
    if (receiptModal) {
        receiptModal.classList.remove('active');
    }
    // Fermer le panier mobile (sidebar) si on est sur mobile
    const cart = document.getElementById('caisse-cart');
    const overlay = document.getElementById('cart-sidebar-overlay');
    if (cart) {
        cart.classList.remove('open');
        cart.classList.remove('mobile-open');
        cart.classList.remove('active');
    }
    if (overlay) {
        overlay.classList.remove('active');
    }
    document.body.style.overflow = '';
    // Cacher le bouton flottant si le panier est vide
    const floatingBtn = document.getElementById('cart-floating-btn');
    if (floatingBtn && posCart && posCart.items.length === 0) {
        floatingBtn.style.display = 'none';
    }
}

function generateBarcode() {
    const timestamp = Date.now().toString().slice(-8);
    const random = Math.floor(Math.random() * 10000).toString().padStart(4, '0');
    $('#product-barcode').value = timestamp + random;
}

function openProductModal() {
    // Mode création : le stock est saisissable (stock initial)
    const stockInput = $('#product-stock');
    stockInput.removeAttribute('readonly');
    stockInput.placeholder = 'Stock initial';
    stockInput.value = '';

    // ⚠️ BOUTIQUE DE DESTINATION (migration 2026_12_05) : un produit
    //    DOIT être rattaché à une boutique (`produits.shop_id` NOT NULL).
    //    Le super_admin n'a pas de boutique de session : il doit choisir.
    //    Un admin simple n'a rien à choisir (c'est SA boutique).
    const shopSection = $('#product-shop-section');
    const shopSelect = $('#product-shop');
    if (shopSection && shopSelect) {
        const isSuperAdmin = CURRENT_USER && CURRENT_USER.role === 'super_admin';
        shopSection.style.display = isSuperAdmin ? 'flex' : 'none';
        if (isSuperAdmin) {
            shopSelect.disabled = false;
            loadShopsForProductForm();
        } else {
            shopSelect.disabled = true;
            shopSelect.value = '';
        }
    }

    // Fige sur le groupe A si le magasin n'est pas homologue DGI
    applyTaxGroupHomologationLock();

    // Charger les catégories si nécessaire avant d'afficher le modal
    if (categoriesCache.length === 0) {
        loadCategories().then(() => {
            $('#product-modal').classList.add('active');
        });
    } else {
        $('#product-modal').classList.add('active');
    }
}

// ⚠️ Renseigne le sélecteur « Boutique de destination » du modal produit.
// La route /api/shops est réservée au super_admin : c'est le seul cas
// où le sélecteur est affiché.
let productFormShopsLoaded = false;

async function loadShopsForProductForm() {
    if (productFormShopsLoaded) return;
    const select = $('#product-shop');
    if (!select) return;

    try {
        const res = await fetch(APP_URL + '/api/shops');
        if (!res.ok) return;

        const shops = await res.json();
        if (!Array.isArray(shops)) return;

        select.innerHTML = '<option value="">— Choisir une boutique —</option>';
        shops.forEach(shop => {
            const option = document.createElement('option');
            option.value = shop.id;
            option.textContent = shop.nom + (shop.actif ? '' : ' (désactivée)');
            option.disabled = !shop.actif;
            select.appendChild(option);
        });

        productFormShopsLoaded = true;
    } catch (e) {
        console.error('Erreur chargement boutiques (modal produit):', e);
    }
}

// ==================== PAYMENT MODAL ====================

function closePaymentModal() {
    const modal = $('#payment-modal');
    if (modal) {
        modal.classList.remove('active');
    }
    // Reset payment amount
    if (posCart) {
        posCart.paymentAmount = 0;
        posCart.paymentStatus = 'pending';
    }
}

// ==================== TOAST NOTIFICATIONS (page /caisse) ====================
// Affiche un toast éphémère en haut de la page (/caisse). Remplace l'ancien
// bloc persistant "Séjour sélectionné" qui était rendu dans le panier juste
// au-dessus du bouton "Valider la vente".
//
// Usage :
//   showCaisseToast('Séjour imputé sur la chambre 12 — M. Dupont', 'info');
//   showCaisseToast('Séjour désélectionné',                  'info');
//   showCaisseToast('Erreur réseau',                          'error');
//
// Types supportés : 'info' (défaut), 'success', 'error'. Le toast disparaît
// automatiquement après `duration` ms (défaut 3000) ou au clic sur la croix.

function showCaisseToast(message, type, duration) {
    const container = document.getElementById('caisse-toast-container');
    if (!container) return; // pas sur /caisse

    type = type || 'info';
    duration = (typeof duration === 'number' && duration > 0) ? duration : 3000;

    // Icônes SVG inline (légères, pas de dépendance externe)
    const icons = {
        info: '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"></circle><line x1="12" y1="16" x2="12" y2="12"></line><line x1="12" y1="8" x2="12.01" y2="8"></line></svg>',
        success: '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"></polyline></svg>',
        error: '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"></circle><line x1="15" y1="9" x2="9" y2="15"></line><line x1="9" y1="9" x2="15" y2="15"></line></svg>',
    };

    const el = document.createElement('div');
    el.className = 'caisse-toast ' + (type === 'success' ? 'success' : type === 'error' ? 'error' : 'info');
    el.setAttribute('role', type === 'error' ? 'alert' : 'status');
    el.innerHTML =
        '<span class="toast-icon">' + (icons[type] || icons.info) + '</span>' +
        '<span class="toast-text"></span>' +
        '<button type="button" class="toast-close" aria-label="Fermer">&times;</button>';
    // Sécurité XSS : on force le texte via textContent
    el.querySelector('.toast-text').textContent = String(message);

    container.appendChild(el);
    // Déclenche l'animation d'apparition au prochain frame
    requestAnimationFrame(function () { el.classList.add('show'); });

    function dismiss() {
        el.classList.remove('show');
        // Retire l'élément après la transition CSS pour ne pas bloquer les
        // animations des toasts suivants.
        setTimeout(function () {
            if (el && el.parentNode) el.parentNode.removeChild(el);
        }, 220);
    }

    el.querySelector('.toast-close').addEventListener('click', dismiss);
    setTimeout(dismiss, duration);
}

// ==================== SEJOUR PICKER (Sprint 5 — imputation d'un extra) ====================
// Ouvre le modal qui liste les séjours statut='en_cours' et permet au caissier
// d'en sélectionner un. La vente est ensuite envoyée avec sejour_id → le backend
// (SaleController::create) crée la ligne hotel_extras correspondante.
// Aucune DGI n'est émise : pas d'encaissement, le client paiera au check-out.

async function openSejourPicker() {
    // ── Garde d'accès « Extras » (configuration par boutique) ──
    // Le picker de séjours hôteliers est conditionné par la configuration de
    // la boutique (`shops.acces_extras`, cochée par le super_admin dans
    // /shops) — et NON par le feature flag API « hotel ».
    // Le bouton est déjà masqué côté serveur (caisse.php, $showHotelExtras),
    // mais cette garde couvre les cas où :
    //   - le HTML est servi depuis le cache du navigateur (page mise en cache
    //     avant le changement de configuration) ;
    //   - le super_admin retire l'accès alors que l'onglet est déjà ouvert ;
    //   - la fonction est appelée programmatiquement (console, autre script).
    // Le backend refuse de toute façon (HotelExtrasController → 403), mais on
    // évite d'ouvrir un modal qui ne pourra pas aboutir.
    if (typeof FEATURE_FLAGS !== 'undefined' && FEATURE_FLAGS && !FEATURE_FLAGS.extras) {
        if (typeof showCaisseToast === 'function') {
            showCaisseToast('Les Extras ne sont pas activés pour votre boutique.', 'error');
        } else {
            alert('Les Extras ne sont pas activés pour votre boutique.');
        }
        return;
    }

    const modal = $('#sejour-picker-modal');
    const list = $('#sejour-picker-list');
    const empty = $('#sejour-picker-empty');
    const err = $('#sejour-picker-error');
    if (!modal || !list) {
        console.warn('[sejour-picker] modal introuvable dans le DOM');
        return;
    }

    // Reset UI
    list.innerHTML = '<div style="padding:1rem;text-align:center;color:#94a3b8;font-size:0.85rem;">Chargement des séjours en cours…</div>';
    if (empty) empty.style.display = 'none';
    if (err) { err.style.display = 'none'; err.textContent = ''; }
    // Force l'affichage : on ajoute 'active' ET on pose un display inline
    // pour court-circuiter toute spécificité CSS ou ancêtre en display:none
    // qui pourrait masquer le modal (bug rencontré : modal niché ou CSS
    // .modal { display:none } plus spécifique que .modal.active).
    modal.classList.add('active');
    modal.style.display = 'flex';

    try {
        const res = await fetch(APP_URL + '/api/hotel/sejours/en-cours');
        const data = await res.json();
        if (!res.ok || !data.success) {
            throw new Error(data.message || ('HTTP ' + res.status));
        }
        const sejours = data.data || [];
        // ── Double contrôle « déjà facturé » (le backend filtre déjà) ──────
        // Le backend (HotelExtrasController::enCours) retire les séjours
        // déjà facturés, même s'ils sont toujours `en_cours` (facture émise
        // sans check-out). On refiltre côté client pour être sûr qu'un
        // séjour avec une note close n'apparaisse jamais dans le picker,
        // même en cas de réponse API inattendue (cache, ancien backend).
        const sejoursImputables = sejours.filter(function (s) {
            return !s.facture_id;
        });
        if (sejoursImputables.length === 0) {
            list.innerHTML = '';
            if (empty) empty.style.display = 'block';
            return;
        }
        // Génération de la liste
        list.innerHTML = sejoursImputables.map(function (s) {
            const chambre = escapeHtml(String(s.chambre_numero || '?'));
            const nom = escapeHtml(((s.guest_prenom ? s.guest_prenom + ' ' : '') + (s.guest_nom || '')).trim() || 'Client');
            const tel = s.guest_telephone ? escapeHtml(s.guest_telephone) : '';
            const type = s.chambre_type === 'double' ? '🛏️🛏️ Double' : '🛏️ Simple';
            // data-sejour-id permet de retrouver l'objet sejour au clic.
            const safe = JSON.stringify(s).replace(/"/g, '&quot;');
            return ''
                + '<button type="button" class="sejour-picker-row" data-sejour="' + safe + '" '
                + 'style="text-align:left;padding:0.75rem;border:1px solid var(--border,#e2e8f0);border-radius:10px;background:var(--card,#fff);cursor:pointer;transition:all 0.15s;" '
                + 'onmouseenter="this.style.background=\'#f1f5f9\'" onmouseleave="this.style.background=\'var(--card,#fff)\'">'
                + '<div style="display:flex;justify-content:space-between;align-items:center;gap:8px;">'
                + '<div style="font-weight:700;color:#0B5E88;">Chambre ' + chambre + '</div>'
                + '<div style="font-size:0.7rem;color:#64748b;">' + type + '</div>'
                + '</div>'
                + '<div style="margin-top:0.25rem;font-size:0.9rem;color:#1a1a2e;">' + nom + '</div>'
                + (tel ? '<div style="margin-top:0.15rem;font-size:0.75rem;color:#64748b;">📞 ' + tel + '</div>' : '')
                + '</button>';
        }).join('');
        // Bind clic
        list.querySelectorAll('.sejour-picker-row').forEach(function (btn) {
            btn.addEventListener('click', function () {
                const sejour = JSON.parse(btn.getAttribute('data-sejour'));
                // Imputation IMMÉDIATE des produits du panier sur le séjour.
                // On envoie un POST à l'endpoint hôtel qui crée les lignes dans
                // `hotel_extras` à la sélection (pas seulement à la validation
                // finale). Si le panier est vide, on retombe sur l'ancien
                // comportement (juste mémoriser le séjour pour la vente à venir).
                imputeCartToSejour(sejour, function () {
                    closeSejourPicker();
                });
            });
        });
    } catch (e) {
        list.innerHTML = '';
        if (err) {
            err.textContent = 'Erreur chargement séjours : ' + (e.message || e);
            err.style.display = 'block';
        }
    }
}

function closeSejourPicker() {
    const modal = $('#sejour-picker-modal');
    if (modal) {
        modal.classList.remove('active');
        modal.style.display = '';  // retire le display:flex inline posé par openSejourPicker
    }
}

/**
 * Imputation immédiate des produits du panier sur un séjour hôtelier.
 *
 * Appelée quand le caissier sélectionne un séjour dans le picker "Extras".
 * Envoie un POST à /api/hotel/sejours/{id}/extras-from-cart avec la liste
 * des produits du panier. Le backend crée une ligne par produit dans
 * `hotel_extras` (vente_id=NULL ; sera rempli par SaleController::create).
 *
 * Si le panier est vide : on retombe sur l'ancien comportement — on
 * mémorise juste le séjour pour la prochaine vente via setCurrentSejour.
 *
 * Comportement UX :
 *   - Sur succès : affiche un toast "X produits imputés au séjour de la
 *     chambre Y (Total : Z Fc)", vide le panier, désactive le bouton
 *     "Extras" (le séjour est déjà imputé), puis appelle onDone().
 *   - Sur erreur : affiche un toast d'erreur, NE ferme PAS le modal pour
 *     laisser l'utilisateur corriger ou annuler.
 */
async function imputeCartToSejour(sejour, onDone) {
    onDone = typeof onDone === 'function' ? onDone : function () { };

    const items = (posCart && posCart.items) ? posCart.items : [];

    // 1. Mémoriser le séjour dans tous les cas (utile pour la vente finale
    //    à venir : SaleController::create enverra sejour_id et liera la vente).
    if (posCart && typeof posCart.setCurrentSejour === 'function') {
        posCart.setCurrentSejour(sejour);
    }

    // 2. Si le panier est vide → rien à imputer, on sort proprement.
    if (!items.length) {
        if (typeof showCaisseToast === 'function') {
            showCaisseToast(
                'Séjour de la chambre ' + (sejour.chambre_numero || '?') +
                ' sélectionné. Ajoutez des produits puis cliquez Extras pour les imputer.',
                'info'
            );
        }
        onDone();
        return;
    }

    // 3. Sinon → POST vers le nouvel endpoint API.
    const payload = {
        articles: items.map(function (it) {
            return {
                produit_id: it.produit_id,
                nom: it.nom || '',
                quantite: Number(it.quantite) || 0,
                prix: Number(it.prix) || 0,
                // Snapshots TS / TVA / remise du produit (au moment de l'extra).
                // Côté backend on retombe sur produits/taxes si manquants, mais
                // on les envoie quand même depuis la caisse pour éviter une
                // jointure SQL par ligne.
                taxe_specifique_type: it.taxe_specifique_type || '%',
                taxe_specifique_value: Number(it.taxe_specifique_value) || 0,
                remise_type: it.remise_type || '%',
                remise_value: Number(it.remise_value) || 0,
                tax_rate: Number(it.tax_rate) || 0,
            };
        }),
    };

    const url = (typeof APP_URL !== 'undefined' ? APP_URL : '')
        + '/api/hotel/sejours/' + encodeURIComponent(sejour.id)
        + '/extras-from-cart';

    try {
        const response = await fetch(url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
            credentials: 'same-origin',
            body: JSON.stringify(payload),
        });

        let data = null;
        try { data = await response.json(); } catch (_) { /* pas JSON */ }

        if (response.ok && data && data.success) {
            const chambre = sejour.chambre_numero || '?';
            const totalLabel = typeof formatCurrency === 'function'
                ? formatCurrency(data.total)
                : (data.total + ' Fc');
            if (typeof showCaisseToast === 'function') {
                showCaisseToast(
                    data.count + ' extra(s) imputé(s) au séjour chambre ' + chambre +
                    ' (Total : ' + totalLabel + ')',
                    'success'
                );
            }
            // Vider le panier — les produits sont désormais sur la note du séjour.
            if (posCart && typeof posCart.clearCart === 'function') {
                posCart.clearCart();
            }
            // Désactiver le bouton "Extras" tant qu'on n'a pas retiré le séjour courant
            const btn = document.getElementById('btn-imputer-sejour');
            if (btn) {
                btn.disabled = true;
                btn.title = 'Séjour déjà imputé — réinitialisez la caisse pour changer';
            }
            onDone();
        } else {
            const msg = (data && data.message) ? data.message : ('HTTP ' + response.status);
            if (typeof showCaisseToast === 'function') {
                // ── Stock insuffisant (2026-11-04) ──────────────────────
                // Le backend refuse l'imputation si un produit est en
                // rupture (HTTP 409 / error='stock_insuffisant') et
                // indique le stock réellement disponible. On affiche un
                // message dédié + on recharge les produits pour que le
                // stock affiché dans la caisse soit à jour.
                if (data && data.error === 'stock_insuffisant') {
                    showCaisseToast('Stock insuffisant — ' + msg, 'error');
                    // ⚠️ Pas de rechargement COMPLET du catalogue ici : la
                    // vente a été REFUSÉE, donc le stock n'a pas bougé.
                    // Le rechargement ne servirait qu'à gonfler le compteur
                    // de requêtes — et il coûterait ≈ 10 s à 50 000 produits.
                    //
                    // En revanche, le stock affiché peut être différent de
                    // celui du serveur (autre poste a vendu) : on marque le
                    // catalogue « à relire », et la relecture se fera AU
                    // RETOUR DU FOCUS de l'onglet (une seule fois).
                    if (posCart && typeof posCart.scheduleStaleCatalogueReload === 'function') {
                        posCart.scheduleStaleCatalogueReload();
                    }
                } else {
                    showCaisseToast('Erreur : ' + msg, 'error');
                }
            }
            // On ne ferme PAS le modal pour que le caissier puisse réessayer ou
            // choisir un autre séjour. Mais on reset le séjour mémorisé pour
            // éviter un état incohérent.
            if (posCart && typeof posCart.setCurrentSejour === 'function') {
                posCart.setCurrentSejour(null);
            }
        }
    } catch (e) {
        if (typeof showCaisseToast === 'function') {
            showCaisseToast('Erreur réseau : ' + (e.message || e), 'error');
        }
        if (posCart && typeof posCart.setCurrentSejour === 'function') {
            posCart.setCurrentSejour(null);
        }
    }
}

// Petite fonction utilitaire d'échappement HTML (le fichier n'en exporte pas une stable).
function escapeHtml(str) {
    if (str === null || str === undefined) return '';
    return String(str)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}

function confirmPayment() {
    // Vérifier que le montant est suffisant
    if (!posCart || !posCart.paymentAmount || posCart.paymentStatus === 'insufficient') {
        alert('Le montant reçu est insuffisant!');
        return;
    }

    if (!posCart.paymentAmount || posCart.paymentAmount <= 0) {
        alert('Veuillez entrer le montant reçu du client');
        return;
    }

    // Fermer le modal de paiement
    closePaymentModal();

    // Appeler confirmSale pour finaliser la vente
    posCart.confirmSale();
}

// ==================== SCANNER MODAL ====================

let scannerHtml5QrCode = null;
let isScannerActive = false;
let scannerLastCode = null;
let scannerProcessing = false;
let scannerRearmTimer = null;

// Cooldown (ms) entre deux scans : assez court pour un scan en continu type supermarché,
// assez long pour ne pas compter plusieurs fois la même image de la caméra.
const SCANNER_COOLDOWN_MS = 900;

// Réarme TOUJOURS le scanner pour permettre un scan/ajout à l'infini,
// même si une erreur survient pendant le traitement d'un code.
function rearmScanner() {
    clearTimeout(scannerRearmTimer);
    scannerRearmTimer = setTimeout(() => {
        scannerProcessing = false;
        scannerLastCode = null;
    }, SCANNER_COOLDOWN_MS);
}

function openScannerModal() {
    const modal = document.getElementById('scanner-modal');

    if (!modal) return;

    modal.classList.add('active');
    document.body.style.overflow = 'hidden';

    // Démarrer le scanner après l'affichage du modal
    setTimeout(() => {
        startInlineScanner();
    }, 300);
}

function closeScannerModal() {
    const modal = document.getElementById('scanner-modal');
    if (!modal) return;

    modal.classList.remove('active');
    document.body.style.overflow = '';

    // Arrêter le scanner
    stopInlineScanner();
}

async function startInlineScanner() {
    // Charger la bibliothèque si nécessaire
    if (typeof Html5Qrcode === 'undefined') {
        await loadHtml5QrCode();
    }

    const readerEl = document.getElementById('scanner-reader');
    if (!readerEl) return;

    // Reset UI
    document.getElementById('scanner-loading').classList.remove('loading');
    document.getElementById('scanner-loading').style.display = 'none';
    document.getElementById('scanner-result').className = 'scanner-status';
    document.getElementById('scanner-result').style.display = 'none';
    document.getElementById('scanner-product').classList.remove('show');
    document.getElementById('scanner-rescan-btn').style.display = 'none';
    document.getElementById('scanner-reader').style.display = 'block';
    readerEl.innerHTML = '';

    scannerHtml5QrCode = new Html5Qrcode('scanner-reader');
    isScannerActive = true;
    scannerLastCode = null;
    scannerProcessing = false;

    try {
        await scannerHtml5QrCode.start(
            { facingMode: 'environment' },
            { fps: 10, qrbox: { width: 250, height: 250 } },
            onInlineScanSuccess,
            onInlineScanFailure
        );
    } catch (err) {
        console.error('[SCANNER MODAL] Erreur:', err);
        readerEl.innerHTML = '<div style="text-align:center;padding:20px;color:#dc3545;">Erreur caméra: ' + err.message + '</div>';
    }
}

function onInlineScanSuccess(code) {
    if (scannerProcessing || code === scannerLastCode) return;

    scannerLastCode = code;
    scannerProcessing = true;

    // Feedback sonore et tactile
    if (typeof playScanBeep === 'function') {
        playScanBeep();
    }
    if ('vibrate' in navigator) {
        navigator.vibrate(100);
    }

    // Afficher le chargement
    const loadingEl = document.getElementById('scanner-loading');
    if (loadingEl) {
        loadingEl.style.display = 'flex';
        loadingEl.classList.add('loading');
    }

    const resultEl = document.getElementById('scanner-result');
    if (resultEl) resultEl.style.display = 'none';
    const productEl = document.getElementById('scanner-product');
    if (productEl) productEl.classList.remove('show');

    // Rechercher le produit. On réarme TOUJOURS le scanner ensuite (finally),
    // pour que le scan/ajout reste possible à l'infini même en cas d'erreur.
    try {
        searchProductForCart(code);
    } catch (err) {
        console.error('[SCANNER MODAL] Erreur traitement code:', err);
    } finally {
        rearmScanner();
    }
}

function onInlineScanFailure(error) {
    // Ne rien faire - c'est normal
}

function searchProductForCart(barcode) {
    // Rechercher dans les produits déjà chargés
    const loadingEl = document.getElementById('scanner-loading');
    if (loadingEl) loadingEl.style.display = 'none';

    const product = posCart.allProducts.find(p => p.code_barres === barcode);

    if (product) {
        // Produit trouvé - ajouter au panier
        onInlineProductFound(product, barcode);
    } else {
        onInlineProductNotFound(barcode);
    }
}

function onInlineProductFound(product, barcode) {
    // Vérifier si le produit est périmé avant l'ajout
    const stock = parseInt(product.stock) || 0;
    const availableStock = parseFloat(product.available_stock !== undefined ? product.available_stock : stock);
    const isExpired = stock > 0 && availableStock <= 0;

    if (stock === 0 || isExpired) {
        const resultEl = document.getElementById('scanner-result');
        if (resultEl) {
            resultEl.className = 'scanner-status error';
            resultEl.textContent = isExpired
                ? 'âœ— ' + product.nom + ' : produit périmé'
                : 'âœ— ' + product.nom + ' : rupture de stock';
            resultEl.style.display = 'block';
        }
        setTimeout(() => {
            if (resultEl) resultEl.style.display = 'none';
        }, 2000);
        return;
    }

    // Ajouter au panier (le réarmement du scanner est géré par rearmScanner via finally)
    //
    // ⚠️ Le produit vient du serveur : il n'est peut-être pas encore dans
    // `posCart.allProducts` (le catalogue est chargé par blocs). On le
    // mémorise pour que `addToCart()` le retrouve — sinon l'ajout au
    // panier échouerait en silence.
    const known = posCart.allProducts.find(p => p.id == product.id);
    if (!known) {
        posCart.allProducts.push(product);
    }
    posCart.addToCart(product.id);

    const resultEl = document.getElementById('scanner-result');
    if (resultEl) {
        resultEl.className = 'scanner-status success';
        resultEl.textContent = 'âœ“ ' + product.nom + ' ajouté !';
        resultEl.style.display = 'block';
    }

    // Afficher les infos
    const productEl = document.getElementById('scanner-product');
    if (productEl) productEl.classList.add('show');
    const nameEl = document.getElementById('scanned-name');
    if (nameEl) nameEl.textContent = product.nom;
    const priceEl = document.getElementById('scanned-price');
    if (priceEl) priceEl.textContent = formatCurrency(product.prix);

    // NE PAS fermer le modal, NE PAS arrêter le scanner : scan en continu.
    // On masque seulement le message de confirmation après un court instant.
    setTimeout(() => {
        if (resultEl) resultEl.style.display = 'none';
        if (productEl) productEl.classList.remove('show');
    }, SCANNER_COOLDOWN_MS);
}

function onInlineProductNotFound(barcode) {
    const resultEl = document.getElementById('scanner-result');
    resultEl.className = 'scanner-status error';
    resultEl.textContent = 'âœ— Code-barres introuvable dans la base';
    resultEl.style.display = 'block';

    setTimeout(() => {
        if (resultEl) resultEl.style.display = 'none';
    }, 3000);
}

async function restartScanner() {
    await startInlineScanner();
}

async function stopInlineScanner() {
    if (scannerHtml5QrCode && isScannerActive) {
        try {
            await scannerHtml5QrCode.stop();
        } catch (err) {
            console.warn('[SCANNER MODAL] Erreur arrêt:', err);
        }
        isScannerActive = false;
    }
}

function loadHtml5QrCode() {
    return new Promise((resolve, reject) => {
        if (typeof Html5Qrcode !== 'undefined') {
            resolve();
            return;
        }
        const script = document.createElement('script');
        script.src = 'https://unpkg.com/html5-qrcode@2.3.8/html5-qrcode.min.js';
        script.onload = resolve;
        script.onerror = reject;
        document.head.appendChild(script);
    });
}

// ==================== NEW CLIENT MODAL ====================

function openNewClientModal(numero) {
    const modal = document.getElementById('new-client-modal');
    if (!modal) return;

    // Reset form
    document.getElementById('new-client-nom').value = '';
    document.getElementById('new-client-numero').value = numero || '';
    document.getElementById('new-client-numero-hidden').value = numero || '';
    document.getElementById('new-client-type').value = '1';

    // Show modal
    modal.classList.add('active');
    document.getElementById('new-client-nom').focus();
}

function closeNewClientModal() {
    const modal = document.getElementById('new-client-modal');
    if (modal) {
        modal.classList.remove('active');
    }
}

// Handle new client form submission
document.addEventListener('DOMContentLoaded', () => {
    const form = document.getElementById('new-client-form');
    if (form) {
        form.addEventListener('submit', async (e) => {
            e.preventDefault();

            const nom = document.getElementById('new-client-nom').value.trim();
            const numero = document.getElementById('new-client-numero').value.trim();
            const typeClientId = document.getElementById('new-client-type').value;

            if (!nom || !numero) {
                alert('Veuillez remplir tous les champs');
                return;
            }

            try {
                const res = await fetch(APP_URL + '/api/client', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        nom: nom,
                        numero: numero,
                        type_client_id: typeClientId
                    })
                });

                const data = await res.json();

                if (data.success && data.client) {
                    // Client créé avec succès
                    closeNewClientModal();

                    // Mettre à jour le panier avec le nouveau client
                    posCart.currentClient = data.client;
                    posCart.clientNumber = numero;
                    posCart.displayClientName(data.client);

                    // Mettre à jour le champ de numéro
                    const clientInput = document.getElementById('client-number');
                    if (clientInput) clientInput.value = numero;
                } else {
                    alert(data.message || 'Erreur lors de la création du client');
                }
            } catch (e) {
                console.error('Erreur création client:', e);
                alert('Erreur de connexion');
            }
        });
    }
});

// ==================== QUICK CLIENT SAVE ====================

async function saveClientQuick() {
    const nom = document.getElementById('client-nom').value.trim();
    const numero = document.getElementById('client-number').value.trim();
    const typeClientId = document.getElementById('client-type').value;
    const nif = document.getElementById('client-nif').value.trim();

    if (!nom || !numero) {
        alert('Veuillez remplir le nom et le numéro du client');
        return;
    }

    if (!typeClientId) {
        alert('Veuillez sélectionner le type de client');
        return;
    }

    try {
        const res = await fetch(APP_URL + '/api/client', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                nom: nom,
                numero: numero,
                type_client_id: typeClientId,
                nif: nif
            })
        });

        const data = await res.json();

        if (data.success && data.client) {
            // Client créé avec succès
            posCart.currentClient = data.client;
            posCart.clientNumber = numero;
            posCart.displayClientName(data.client);

            // Afficher une confirmation visuelle
            const btn = document.getElementById('btn-save-client');
            if (btn) {
                btn.classList.remove('btn-secondary');
                btn.classList.add('btn-success');
                btn.innerHTML = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="20 6 9 17 4 12"></polyline></svg> Client enregistré!';
                setTimeout(() => {
                    btn.classList.remove('btn-success');
                    btn.classList.add('btn-secondary');
                    btn.innerHTML = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path><circle cx="8.5" cy="7" r="4"></circle><line x1="20" y1="8" x2="20" y2="14"></line><line x1="23" y1="11" x2="17" y2="11"></line></svg> Enregistrer client';
                }, 2000);
            }
        } else {
            // Client existe déjà - l'utiliser
            if (data.client) {
                posCart.currentClient = data.client;
                posCart.clientNumber = numero;
                posCart.displayClientName(data.client);
                alert('Client déjà enregistré: ' + data.client.nom);
            } else {
                alert(data.message || 'Erreur lors de l\'enregistrement');
            }
        }
    } catch (e) {
        console.error('Erreur saveClientQuick:', e);
        alert('Erreur de connexion');
    }
}

// Main initialization
document.addEventListener('DOMContentLoaded', () => {
    // Load currency rate from API first
    loadCurrencyRate();

    // Initialize cart
    posCart.init();

    // Badge « Brouillon » : nombre de brouillons 'ouvert' du caissier.
    // Uniquement sur la page /caisse (le bouton n'existe pas ailleurs).
    // cf. caisse-brouillons.js → refreshBrouillonBadge()
    if ($('#btn-brouillon') && typeof refreshBrouillonBadge === 'function') {
        refreshBrouillonBadge();
    }

    // Load store info
    loadStoreInfo();

    // Load categories for product modal
    loadCategories();

    // Initialize products tabs if on products page
    if ($('#products-table')) {
        initProductsTabs();
    }

    // Initialize history filters if on history page
    if ($('#invoice-search')) {
        initHistoryFilters();
    }

    // Print button
    const printBtn = $('#print-receipt');
    if (printBtn) {
        printBtn.addEventListener('click', () => {
            const content = $('#receipt-content').innerHTML;
            _printReceiptContent(content);
        });
    }

    // Initialize sidebar
    initSidebar();

    // Product form submit - UNIQUEMENT si le formulaire existe
    const productForm = $('#product-form');
    if (productForm) {
        productForm.addEventListener('submit', async (e) => {
            e.preventDefault();
            await posCart.saveProduct();
        });
    }
});

// Mobile sidebar
function initSidebar() {
    const menuToggle = $('#menu-toggle');
    const closeSidebar = $('#close-sidebar');
    const sidebarOverlay = $('#sidebar-overlay');

    if (menuToggle) {
        menuToggle.addEventListener('click', () => {
            $('#sidebar').classList.add('open');
            sidebarOverlay.classList.add('active');
        });
    }

    if (closeSidebar) {
        closeSidebar.addEventListener('click', () => {
            $('#sidebar').classList.remove('open');
            sidebarOverlay.classList.remove('active');
        });
    }

    if (sidebarOverlay) {
        sidebarOverlay.addEventListener('click', () => {
            $('#sidebar').classList.remove('open');
            sidebarOverlay.classList.remove('active');
        });
    }

    // Fermer la sidebar mobile sur clic d'un lien, SAUF pour le trigger du
    // dropdown Hôtel (sinon le menu se ferme immédiatement sur mobile).
    // Pour les liens enfants du dropdown on ferme la sidebar manuellement
    // après l'ouverture de la cible.
    $$('.nav-item').forEach(item => {
        if (item.classList.contains('nav-dropdown-trigger')) return;
        item.addEventListener('click', () => {
            const sidebar = $('#sidebar');
            const overlay = sidebarOverlay;
            if (sidebar) sidebar.classList.remove('open');
            if (overlay) overlay.classList.remove('active');
        });
    });

    // Dropdown Hôtel : clic sur un sous-item ferme la sidebar.
    $$('.nav-dropdown-item').forEach(item => {
        item.addEventListener('click', () => {
            const sidebar = $('#sidebar');
            const overlay = sidebarOverlay;
            if (sidebar) sidebar.classList.remove('open');
            if (overlay) overlay.classList.remove('active');
        });
    });
}

// ==================== CART SIDEBAR TOGGLE (Mobile) ====================

function toggleCartSidebar() {
    const cart = $('#caisse-cart');
    const overlay = $('#cart-sidebar-overlay');

    if (!cart) return;

    const isOpen = cart.classList.contains('open');

    if (isOpen) {
        cart.classList.remove('open');
        if (overlay) overlay.classList.remove('active');
        document.body.style.overflow = '';
    } else {
        cart.classList.add('open');
        if (overlay) overlay.classList.add('active');
        document.body.style.overflow = 'hidden';
    }
}

function updateCartFloatingButton() {
    const badge = $('#cart-badge');
    const total = $('#cart-floating-total');

    if (!badge || !total) return;

    const itemCount = posCart.items.reduce((sum, item) => sum + item.quantite, 0);
    const totalAmount = posCart.currentTotals ? posCart.currentTotals.total : posCart.calculateCartTotals().total;

    badge.textContent = itemCount.toFixed(2);
    total.textContent = totalAmount.toFixed(2) + ' Fc';
}

// Intercept posCart methods to update floating button
const originalRenderCart = posCart.renderCart.bind(posCart);
posCart.renderCart = function () {
    originalRenderCart();
    updateCartFloatingButton();
};

const originalClearCart = posCart.clearCart.bind(posCart);
posCart.clearCart = function () {
    originalClearCart();
    updateCartFloatingButton();
};

const originalAddToCart = posCart.addToCart.bind(posCart);
posCart.addToCart = function (id) {
    originalAddToCart(id);
    updateCartFloatingButton();
};

const originalUpdateQty = posCart.updateQty.bind(posCart);
posCart.updateQty = function (id, delta) {
    originalUpdateQty(id, delta);
    updateCartFloatingButton();
};

const originalRemoveFromCart = posCart.removeFromCart.bind(posCart);
posCart.removeFromCart = function (id) {
    originalRemoveFromCart(id);
    updateCartFloatingButton();
};

// Initialize floating button on load
document.addEventListener('DOMContentLoaded', () => {
    updateCartFloatingButton();
});

// ==================== PRODUCTS TABS ====================

function initProductsTabs() {
    const filterInput = $('#products-filter');
    const categoryFilter = $('#category-filter');
    const shopFilter = $('#shop-filter');
    const refreshBtn = $('#refresh-products');
    const filtersForm = $('#products-filters');

    // ⚠️ PAGINATION SERVEUR : le filtre n'est PLUS appliqué en JS sur le
    // DOM. L'ancien code parcourait chaque <tr> (3 querySelector par
    // ligne) à CHAQUE frappe : à 50 000 produits, cela signifie 150 000
    // parcours du DOM par caractère tapé, et le navigateur gelait.
    //
    // Le formulaire (#products-filters) est en GET : on le soumet au
    // serveur, qui recharge la page avec le filtre appliqué et la page
    // courante remise à 0.
    if (!filtersForm) {
        return;
    }

    // Soumission automatique avec anti-rebond sur la saisie texte.
    let searchTimer = null;
    if (filterInput) {
        filterInput.addEventListener('input', () => {
            clearTimeout(searchTimer);
            searchTimer = setTimeout(() => {
                // Un changement de filtre ramène toujours à la page 1 :
                // l'offset courant n'aurait aucun sens avec un autre filtre.
                const offsetInput = filtersForm.querySelector('input[name="offset"]');
                if (offsetInput) {
                    offsetInput.value = '0';
                }
                filtersForm.submit();
            }, 450);
        });
    }

    // Les <select> se soumettent immédiatement.
    [categoryFilter, shopFilter].forEach((select) => {
        if (!select) return;
        select.addEventListener('change', () => {
            const offsetInput = filtersForm.querySelector('input[name="offset"]');
            if (offsetInput) {
                offsetInput.value = '0';
            }
            filtersForm.submit();
        });
    });

    // Toggle "Inclure boutiques inactives" : recharge la page en transmettant
    // le flag au contrôleur qui rechargera les produits via le bon filtre SQL.
    const includeInactiveToggle = $('#include-inactive-shops');
    if (includeInactiveToggle) {
        includeInactiveToggle.addEventListener('change', (e) => {
            const url = new URL(window.location.href);
            if (e.target.checked) {
                url.searchParams.set('include_inactive', '1');
            } else {
                url.searchParams.delete('include_inactive');
            }
            window.location.href = url.toString();
        });
    }

    if (refreshBtn) {
        refreshBtn.addEventListener('click', () => {
            window.location.reload();
        });
    }
}

// ==================== HISTORY FILTERS ====================

function initHistoryFilters() {
    const invoiceSearch = $('#invoice-search');
    const dateFilter = $('#date-filter');
    const sellerFilter = $('#seller-filter');

    function filterHistory() {
        const invoiceQuery = invoiceSearch ? invoiceSearch.value.toLowerCase().trim() : '';
        const dateQuery = dateFilter ? dateFilter.value : '';
        const sellerQuery = sellerFilter ? sellerFilter.value : 'all';

        const rows = $$('#page-history tbody tr[data-invoice]');
        let visibleCount = 0;

        rows.forEach(row => {
            const invoice = row.dataset.invoice ? row.dataset.invoice.toLowerCase() : '';
            const date = row.dataset.date || '';
            const seller = row.dataset.seller || '';

            const matchInvoice = !invoiceQuery || invoice.includes(invoiceQuery);
            const matchDate = !dateQuery || date === dateQuery;
            const matchSeller = sellerQuery === 'all' || seller === sellerQuery;

            if (matchInvoice && matchDate && matchSeller) {
                row.style.display = '';
                visibleCount++;
            } else {
                row.style.display = 'none';
            }
        });

        let emptyMsg = $('#history-empty-message');
        if (!emptyMsg && visibleCount === 0 && rows.length > 0) {
            const tbody = document.querySelector('#page-history tbody');
            const tr = document.createElement('tr');
            tr.id = 'history-empty-message';
            tr.innerHTML = '<td colspan="9" style="text-align:center; padding:2rem; color:#888;">Aucune vente trouvée</td>';
            tbody.appendChild(tr);
        } else if (emptyMsg && visibleCount > 0) {
            emptyMsg.remove();
        }
    }

    if (invoiceSearch) {
        invoiceSearch.addEventListener('input', filterHistory);
        invoiceSearch.addEventListener('keyup', filterHistory);
    }
    if (dateFilter) {
        dateFilter.addEventListener('change', filterHistory);
    }
    if (sellerFilter) {
        sellerFilter.addEventListener('change', filterHistory);
    }

    filterHistory();
}

// ==================== EXPORT HISTORY CSV ====================

function exportHistoryCSV() {
    const table = document.querySelector('#page-history table.data-table');
    if (!table) return;

    const headers = Array.from(table.querySelectorAll('thead th'))
        .map(th => th.textContent.trim())
        .filter(h => h !== 'Actions');

    const rows = Array.from(table.querySelectorAll('tbody tr[data-invoice]'))
        .filter(row => row.style.display !== 'none');

    const lines = [headers];
    rows.forEach(row => {
        const cells = Array.from(row.querySelectorAll('td'))
            .filter((td, index) => headers[index] !== 'Actions');
        const values = cells.map(td => {
            let text = td.textContent.trim().replace(/\s+/g, ' ');
            if (text.includes(';') || text.includes('"') || text.includes('\n')) {
                text = '"' + text.replace(/"/g, '""') + '"';
            }
            return text;
        });
        lines.push(values);
    });

    if (lines.length <= 1) {
        alert('Aucune vente a exporter.');
        return;
    }

    const csv = lines.map(line => line.join(';')).join('\n');
    const blob = new Blob(['\uFEFF' + csv], { type: 'text/csv;charset=utf-8;' });
    const link = document.createElement('a');
    const date = new Date().toISOString().split('T')[0];
    link.href = URL.createObjectURL(blob);
    link.download = 'historique_ventes_' + date + '.csv';
    document.body.appendChild(link);
    link.click();
    document.body.removeChild(link);
    URL.revokeObjectURL(link.href);
}

// ==================== PRINT RECEIPT ====================

function _printReceiptContent(content) {
    const oldFrame = document.getElementById('_print-frame');
    if (oldFrame) oldFrame.remove();

    const iframe = document.createElement('iframe');
    iframe.id = '_print-frame';
    iframe.style.cssText = 'position:fixed;top:-9999px;left:-9999px;width:80mm;height:1px;border:none;overflow:hidden;';
    document.body.appendChild(iframe);

    const printStyles = `
        <style>
            @page { margin: 1mm 2mm; size: 80mm auto; }
            * { box-sizing: border-box; margin: 0; padding: 0; }
            body {
                font-family: 'Courier New', Courier, monospace;
                font-size: 9px;
                line-height: 1.05;
                width: 100%;
                max-width: 76mm;
                margin: 0 auto;
                color: #000;
                background: #fff;
            }
            .receipt { width: 100%; }
            /* Sur imprimante thermique, tout texte non pur noir (gris,
               couleurs) est restitue en trame de points et parait flou :
               on force donc le texte en noir pur, meme si une couleur est
               definie en style inline (ex: color:#555, #888, #b45309...). */
            .receipt, .receipt * { color: #000 !important; }
            /* Sur imprimante thermique, l'italique et les textes fins
               (gris, balises small) sont restitues en trame de points : ils
               paraissent pale et illisibles. On force donc un style
               normal et le gras pour tout le ticket. */
            .receipt, .receipt * { font-style: normal !important; font-weight: 700 !important; }
            .receipt-header .store-name, .receipt-total-row.grand-total, .barcode { font-weight: 700 !important; }
            /* Ticket ultra-compact : marges/espacements reduits au strict
               minimum pour diviser la longueur du ticket imprime (papier
               thermique). */
            .receipt-header { text-align: center; border-bottom: 1px solid #000; padding-bottom: 2px; margin-bottom: 2px; }
            .receipt-logo { max-width: 120px; max-height: 60px; margin: 0 auto 2px; display: block; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
            .receipt-header .store-name { font-size: 12px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.2px; margin-bottom: 1px; }
            .receipt-header .store-info { font-size: 8.5px; line-height: 1.1; color: #222; }
            .receipt-header .store-info > div { margin: 0; }
            div[style*="border-top:1px dashed #ccc"], div[style*="border-top: 1px dashed #ccc"] {
                margin-top: 1px !important; padding-top: 1px !important; font-size: 8.5px !important; line-height: 1.1 !important;
            }
            .receipt-meta { display: flex; justify-content: space-between; font-size: 8.5px; font-weight: 600; padding: 1px 0; margin-bottom: 2px; border-bottom: 1px solid #000; }
            .receipt-items { margin-bottom: 2px; }
            .receipt-table { width: 100%; border-collapse: collapse; }
            .receipt-table th { text-align: left; padding: 1px 1px; border-bottom: 1px solid #000; font-size: 8.5px; }
            .receipt-table th:last-child { text-align: right; }
            .receipt-table .item-name-row td { padding: 0 1px 0; border-bottom: none; font-size: 9px; vertical-align: top; line-height: 1.1; }
            .receipt-table .item-detail-row td { padding: 0 1px 1px; border-bottom: 1px dashed #ccc; font-size: 8px; color: #555; font-style: italic; vertical-align: top; word-break: break-word; overflow-wrap: anywhere; line-height: 1.1; }
            .receipt-table .item-detail-row .item-total { text-align: right; font-weight: 700; color: #000; word-break: break-all; overflow-wrap: anywhere; }
            .receipt-totals { margin-bottom: 1px; }
            .receipt-total-row { display: flex; justify-content: space-between; font-size: 8.5px; margin-bottom: 0; line-height: 1.15; }
            .receipt-total-row.grand-total { font-size: 12px; font-weight: 700; border-top: 2px solid #000; border-bottom: 2px solid #000; padding: 2px 0; margin-top: 1px; }
            div[style*="e8f5e9"], div[style*="4caf50"] { border-radius: 3px; padding: 2px 4px !important; margin: 2px 0 !important; font-size: 8.5px !important; }
            div[style*="e8f5e9"] div, div[style*="4caf50"] div { line-height: 1.1 !important; }
            div[style*="border:1px dashed #ccc"], div[style*="border: 1px dashed #ccc"],
            div[style*="border:2px solid #000"], div[style*="border: 2px solid #000"] {
                margin: 2px 0 !important; padding: 2px 4px !important; font-size: 8.5px !important; line-height: 1.1 !important;
            }
            .receipt-footer { text-align: center; margin-top: 2px; padding-top: 2px; border-top: 1px solid #000; font-size: 8.5px; }
            .vendeur-info { margin-bottom: 1px; }
            .qrcode-container { width: 100%; text-align: center; margin: 2px 0; overflow: visible; }
            .qrcode-container > div { display: inline-block; overflow: visible; }
            .qrcode-container svg, .qrcode-container img { display: block; margin: 0 auto; max-width: 120px; height: auto; overflow: visible; }
            .barcode { font-size: 12px; letter-spacing: 1.5px; font-weight: 700; margin: 2px 0; text-align: center; }
            .thank-you { font-style: italic; margin-top: 1px; font-size: 8.5px; }
        </style>
    `;

    const doc = iframe.contentDocument || iframe.contentWindow.document;
    doc.open();
    doc.write(`<!DOCTYPE html><html><head><meta charset="UTF-8">${printStyles}</head><body>${content}</body></html>`);
    doc.close();

    iframe.onload = function () {
        setTimeout(() => {
            try {
                const iDoc = iframe.contentDocument;
                iDoc.querySelectorAll('.qrcode-container svg').forEach(svg => {
                    const origW = parseInt(svg.getAttribute('width') || 250);
                    const origH = parseInt(svg.getAttribute('height') || 250);
                    if (!svg.getAttribute('viewBox')) {
                        svg.setAttribute('viewBox', `0 0 ${origW} ${origH}`);
                    }
                    svg.setAttribute('width', '120');
                    svg.setAttribute('height', '120');
                    svg.style.width = '120px';
                    svg.style.height = '120px';
                    svg.style.display = 'block';
                    svg.style.margin = '0 auto';
                    svg.style.overflow = 'visible';
                });

                iframe.contentWindow.focus();
                iframe.contentWindow.print();
            } catch (e) {
                console.error('Erreur impression iframe:', e);
            }
            setTimeout(() => { if (iframe.parentNode) iframe.remove(); }, 2000);
        }, 400);
    };
}

// ==================== CLIENT SEARCH ====================

async function searchClientByNumero() {
    const numeroInput = document.getElementById('client-number');
    const nomInput = document.getElementById('client-nom');
    const typeInput = document.getElementById('client-type');
    const messageDiv = document.getElementById('client-search-message');

    if (!numeroInput) return;

    const numero = numeroInput.value.trim();

    if (!numero) {
        showClientMessage('Veuillez entrer un numéro de téléphone', 'error');
        return;
    }

    // Afficher le loader
    const searchBtn = document.getElementById('btn-search-client');
    if (searchBtn) {
        searchBtn.disabled = true;
        searchBtn.innerHTML = '<div class="loader-spinner" style="width:16px;height:16px;border-width:2px;"></div>';
    }

    try {
        const res = await fetch(APP_URL + '/api/client/search?numero=' + encodeURIComponent(numero));
        const data = await res.json();

        if (data.success && data.client) {
            // Client trouvé - remplir les champs
            if (nomInput) {
                nomInput.value = data.client.nom_client || '';
                nomInput.style.borderColor = '#10b981';
                nomInput.style.background = '#f0fdf4';
            }

            if (typeInput) {
                // Essayer de trouver le type par ID d'abord, puis par code
                const typeOptions = typeInput.querySelectorAll('option');
                let found = false;

                for (let i = 0; i < typeOptions.length; i++) {
                    if (data.client.type_id && typeOptions[i].value == data.client.type_id) {
                        typeInput.value = data.client.type_id;
                        found = true;
                        break;
                    }
                }

                if (!found && data.client.type_code) {
                    for (let i = 0; i < typeOptions.length; i++) {
                        if (typeOptions[i].textContent.includes(data.client.type_code)) {
                            typeInput.value = typeOptions[i].value;
                            found = true;
                            break;
                        }
                    }
                }

                if (found) {
                    typeInput.style.borderColor = '#10b981';
                    typeInput.style.background = '#f0fdf4';
                }
            }

            // Afficher le NIF
            const nifInput = document.getElementById('client-nif');
            if (nifInput) {
                nifInput.value = data.client.nif || '';
                nifInput.style.borderColor = '#10b981';
                nifInput.style.background = '#f0fdf4';
            }

            // Sauvegarder le client dans le panier
            if (posCart) {
                posCart.currentClient = data.client;
                posCart.clientNumber = numero;
            }

            showClientMessage('Client trouvé: ' + data.client.nom_client, 'success');
        } else {
            // Client non trouvé
            if (nomInput) {
                nomInput.value = '';
                nomInput.style.borderColor = '#f44336';
                nomInput.style.background = '#ffebee';
            }

            if (typeInput) {
                typeInput.value = '';
                typeInput.style.borderColor = '#f44336';
                typeInput.style.background = '#ffebee';
            }

            const nifInput = document.getElementById('client-nif');
            if (nifInput) {
                nifInput.value = '';
                nifInput.style.borderColor = '#f44336';
                nifInput.style.background = '#ffebee';
            }

            if (posCart) {
                posCart.currentClient = null;
            }

            showClientMessage('Client non trouvé. Vous pouvez l\'enregistrer.', 'error');
        }
    } catch (e) {
        console.error('Erreur recherche client:', e);
        showClientMessage('Erreur de connexion', 'error');
    } finally {
        // Retirer le loader
        if (searchBtn) {
            searchBtn.disabled = false;
            searchBtn.innerHTML = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>';
        }
    }
}

function showClientMessage(message, type) {
    const messageDiv = document.getElementById('client-search-message');
    if (!messageDiv) return;

    messageDiv.textContent = message;
    messageDiv.style.display = 'block';

    if (type === 'success') {
        messageDiv.style.color = '#10b981';
        messageDiv.style.background = '#f0fdf4';
        messageDiv.style.border = '1px solid #10b981';
    } else {
        messageDiv.style.color = '#f44336';
        messageDiv.style.background = '#ffebee';
        messageDiv.style.border = '1px solid #f44336';
    }

    // Masquer après 3 secondes
    setTimeout(() => {
        messageDiv.style.display = 'none';
    }, 3000);
}

// ==================== CALCULATOR MODE ====================

function toggleCalcMode(enabled) {
    if (posCart) {
        posCart.calcMode = enabled;
        const toggle = $('#calculator-toggle');
        if (toggle) {
            if (enabled) {
                toggle.classList.add('active');
            } else {
                toggle.classList.remove('active');
            }
        }
    }
}

// ==================== POIDS MODAL (Produits au kilo) ====================

function openPoidsModal(product) {
    const modal = $('#poids-modal');
    if (!modal) return;

    // Remplir les infos du produit
    $('#poids-product-name').textContent = product.nom;
    $('#poids-product-price').textContent = formatCurrency(parseFloat(product.prix));

    // Réinitialiser le champ
    $('#poids-quantity').value = '';
    $('#poids-total').textContent = '0.00 Fc';

    // Afficher le modal
    modal.classList.add('active');

    // Focus sur le champ de poids
    setTimeout(() => {
        $('#poids-quantity').focus();
    }, 100);
}

function closePoidsModal() {
    const modal = $('#poids-modal');
    if (modal) {
        modal.classList.remove('active');
    }
    // Réinitialiser le produit en attente
    if (posCart) {
        posCart.pendingPoidsProduct = null;
    }
}

function updatePoidsTotal() {
    const quantity = parseFloat($('#poids-quantity').value) || 0;
    const product = posCart.pendingPoidsProduct;
    if (!product) return;

    const total = quantity * parseFloat(product.prix);
    $('#poids-total').textContent = formatCurrency(total);
}

function confirmAddPoids() {
    const quantity = parseFloat($('#poids-quantity').value) || 0;

    if (quantity <= 0) {
        alert('Veuillez entrer un poids valide');
        return;
    }

    // Ajouter au panier
    posCart.addPoidsToCart(quantity);

    // Fermer le modal
    closePoidsModal();
}

// ==================== INVOICE INFO MODAL ====================

// Un magasin est "assujeti" (soumis a la TVA) lorsque store_homologation
// est vrai (magasin homologue DGI). Les magasins non assujetis ne peuvent
// emettre que des factures de type FV (facture de vente) : on verrouille
// donc le selecteur de type du modal "Informations Facture" sur FV pour eux.
function isShopAssujeti() {
    return !!(STORE_INFO && STORE_INFO.homologation);
}

// Verrouille le selecteur de type de facture sur FV lorsque le magasin
// n'est pas assujeti. Retourne true si le verrouillage a ete applique.
function lockInvoiceTypeIfNonAssujeti() {
    const select = document.getElementById('modal-invoice-type');
    if (!select) return false;

    if (isShopAssujeti()) {
        // Magasin assujeti : on retablit toutes les options disponibles.
        Array.from(select.options).forEach(opt => { opt.disabled = false; });
        select.style.backgroundColor = '';
        const note = document.getElementById('modal-invoice-type-note');
        if (note) note.remove();
        return false;
    }

    // Magasin non assujeti : seul FV est autorise.
    Array.from(select.options).forEach(opt => {
        opt.disabled = opt.value !== 'FV';
    });
    select.value = 'FV';
    select.style.backgroundColor = '#f1f5f9';

    // Petite note explicative sous le selecteur (une seule fois).
    if (!document.getElementById('modal-invoice-type-note')) {
        const note = document.createElement('div');
        note.id = 'modal-invoice-type-note';
        note.style.cssText = 'grid-column: 1 / -1; font-size: 0.7rem; color: #b45309; margin-top: 4px;';
        note.textContent = "Ce magasin n'est pas assujeti a la TVA : seul le type FV est disponible.";
        select.closest('div').appendChild(note);
    }
    return true;
}

// Ouvrir le modal d'informations facture
function openInvoiceInfoModal() {
    const modal = $('#invoice-info-modal');
    if (!modal || posCart.items.length === 0) return;

    // Fermer le panier mobile si ouvert
    const cart = document.getElementById('caisse-cart');
    const overlay = document.getElementById('cart-sidebar-overlay');
    if (cart) {
        cart.classList.remove('open');
        cart.classList.remove('mobile-open');
    }
    if (overlay) {
        overlay.classList.remove('active');
    }
    document.body.style.overflow = '';

    // Récupérer TOUTES les infos depuis les champs du panier
    const invoiceType = document.getElementById('invoice-type')?.value || 'FV';
    const invoiceRef = document.getElementById('invoice-ref')?.value || '';

    // ⚠️ Le client de RÉFÉRENCE est `posCart.currentClient` : c'est celui
    //    pour lequel le caissier a identifié la fiche et appliqué les
    //    points de fidélité. Les champs de la barre du panier
    //    (`#client-nom`, `#client-number`…) ne sont pas toujours
    //    renseignés — notamment quand le client a été choisi dans le
    //    modal de recherche (le cas du vendeur qui ouvre la calculatrice
    //    après avoir appliqué des points).
    //
    //    On donne donc la PRIORITÉ au client sélectionné, et on ne se
    //    rabat sur les champs du panier que s'il n'y en a pas.
    const clientCourant = posCart.currentClient || null;

    const clientNom = clientCourant?.nom_client || clientCourant?.nom
        || document.getElementById('client-nom')?.value || '';
    const clientNumero = clientCourant?.numero
        || document.getElementById('client-number')?.value
        || posCart.clientNumber || '';
    const clientTypeId = clientCourant?.type_id
        || document.getElementById('client-type')?.value || '';
    const clientNif = clientCourant?.nif
        || document.getElementById('client-nif')?.value || '';
    const clientAddress = clientCourant?.adresse
        || document.getElementById('client-address')?.value || '';

    const isAdmin = typeof CURRENT_USER !== 'undefined' && ['admin', 'super_admin'].includes(CURRENT_USER.role);
    if (isAdmin) {
        // Verrouiller le type sur FV pour les magasins non assujetis a la TVA.
        lockInvoiceTypeIfNonAssujeti();
        document.getElementById('modal-invoice-type').value = invoiceType;
        document.getElementById('modal-invoice-ref').value = invoiceRef;
        initModalRefDocs();
        const extraRefs = (posCart.currentRefDocs || []).slice(1);
        extraRefs.forEach(ref => addModalRefDocLine(ref));
    }
    document.getElementById('modal-client-name').value = clientNom;
    document.getElementById('modal-client-number').value = clientNumero;
    document.getElementById('modal-client-type').value = clientTypeId;
    document.getElementById('modal-client-nif').value = clientNif;
    document.getElementById('modal-client-address').value = clientAddress;

    // Remplir la liste des articles
    const itemsList = document.getElementById('invoice-items-list');
    const itemsCount = document.getElementById('invoice-items-count');
    const modalTotal = document.getElementById('invoice-modal-total');

    if (itemsList) {
        let html = '';
        posCart.items.forEach(item => {
            const itemTotal = posCart.calculateItemTTC(item).lineTTC;
            html += `<div style="display: flex; justify-content: space-between; padding: 4px 0; border-bottom: 1px solid #e2e8f0;">
                <span>${item.nom} x${item.quantite}</span>
                <span style="font-weight: 500;">${formatCurrency(itemTotal)}</span>
            </div>`;
        });
        itemsList.innerHTML = html;
    }

    if (itemsCount) {
        itemsCount.textContent = posCart.items.length;
    }

    if (modalTotal && posCart.currentTotals) {
        modalTotal.textContent = formatCurrency(posCart.currentTotals.total);
    }

    // Initialiser la liste des modes de paiement
    initModalPayments();

    // Afficher le modal
    modal.classList.add('active');
}

// Fermer le modal d'informations facture
function closeInvoiceInfoModal() {
    const modal = $('#invoice-info-modal');
    if (modal) {
        modal.classList.remove('active');
    }
}

// ==================== MODAL MULTI-PAIEMENT ====================

/**
 * Le montant de référence du règlement dans le modal de facturation.
 *
 * ⚠️ Le TTC facturé ne change JAMAIS. Quand des points sont appliqués,
 *    le montant que le client donne est le NET À PAYER (TTC − remise) :
 *    c'est sur ce montant que le vendeur saisit l'encaissement, et c'est
 *    sur ce montant que le modal compare la somme des paiements.
 *
 *    Sans points appliqués, c'est le TTC : le comportement d'origine est
 *    alors rigoureusement inchangé.
 *
 * @returns {{reference:number, total:number, remise:number, net:number, actif:boolean}}
 */
function getMontantReferenceReglement() {
    const total = posCart.currentTotals?.total || 0;

    if (typeof Fidelite === 'undefined' || !Fidelite.actif || !(Fidelite.pointsUtilises > 0)) {
        return { reference: total, total: total, remise: 0, net: total, actif: false };
    }

    const remise = Fidelite.valeurRemise();
    const net = Fidelite.netAPayer();

    return { reference: net, total: total, remise: remise, net: net, actif: true };
}

/**
 * Affiche le bloc « TTC facturé (barré) + NET À PAYER » du modal.
 *
 * @param {{total:number, remise:number, net:number, actif:boolean}} m
 */
function majModalFideliteTotaux(m) {
    const box = document.getElementById('modal-fidelite-totaux');
    if (!box) return;

    box.style.display = m.actif ? 'block' : 'none';
    if (!m.actif) return;

    const ttc = document.getElementById('modal-fidelite-ttc');
    const net = document.getElementById('modal-fidelite-net');
    if (ttc) ttc.textContent = formatCurrency(m.total);
    if (net) net.textContent = formatCurrency(m.net);
}

/**
 * Le montant « automatique » de la ligne de paiement, c'est-à-dire
 * celui que le SYSTÈME propose au vendeur (le TTC, ou le net à payer si
 * des points sont appliqués).
 *
 * ⚠️ On le MÉMORISE : c'est la seule façon de savoir si le vendeur a
 *    modifié la ligne à la main. Au moment où la remise change, le net à
 *    payer est déjà le nouveau — on ne peut donc pas le recomparer à la
 *    saisie. On compare à la valeur d'AUTORD.
 *
 * @type {number|null}
 */
let modalMontantAuto = null;

/**
 * Recalcule le règlement du modal après un changement de remise.
 *
 * ⚠️ Le montant de la ligne de paiement est MIS À JOUR sur le net à
 *    payer quand des points sont appliqués. Sans cela, le vendeur qui
 *    choisit « Utiliser le maximum » après l'ouverture du modal
 *    verrait « reste à payer : 50 000 Fc » alors que le client ne doit
 *    donner que le net.
 *
 *    ⚠️ On n'écrase PAS une saisie faite à la main : si le montant
 *    saisi diffère du montant auto, le vendeur l'a corrigé — on se
 *    contente alors de recalculer le « reste à payer ».
 */
function majModalReglementFidelite() {
    const list = document.getElementById('modal-payments-list');
    if (!list) return;

    const m = getMontantReferenceReglement();
    majModalFideliteTotaux(m);

    const lines = list.querySelectorAll('.modal-payment-line');

    // Une seule ligne, encore à son montant automatique → on la met à
    // jour. Sinon (plusieurs lignes, ou montant saisi à la main), on ne
    // touche à rien : seul le « reste à payer » est recalculé.
    if (lines.length === 1) {
        const input = lines[0].querySelector('.modal-payment-amount');
        if (input) {
            const saisie = parseFloat(input.value) || 0;
            const autoAvant = modalMontantAuto;
            const toucheParLeVendeur = autoAvant === null
                || Math.abs(saisie - autoAvant) > 0.001;

            if (!toucheParLeVendeur) {
                input.value = m.reference > 0 ? m.reference.toFixed(2) : '';
                modalMontantAuto = m.reference;
            }
        }
    }

    calculateModalPayments();
}

function initModalPayments() {
    const list = document.getElementById('modal-payments-list');
    if (!list) return;
    list.innerHTML = '';

    // Le montant proposé au vendeur est le NET À PAYER quand des points
    // sont appliqués (c'est ce que le client donne), le TTC sinon.
    const m = getMontantReferenceReglement();
    majModalFideliteTotaux(m);

    // On mémorise le montant « automatique » : c'est la référence pour
    // détecter une saisie manuelle du vendeur (cf. majModalReglementFidelite).
    modalMontantAuto = m.reference;

    addModalPaymentLine('ESPECES', m.reference);
}

function addModalPaymentLine(type = 'ESPECES', amount = 0) {
    const list = document.getElementById('modal-payments-list');
    if (!list) return;
    const maxLines = 6;
    if (list.children.length >= maxLines) return;

    // ⚠️ Une ligne ajoutée à la main : il n'y a plus de montant
    // « automatique » unique — on invalide la référence (cf.
    // majModalReglementFidelite), sinon une remise qui changerait
    // écraserait la saisie du vendeur.
    if (list.children.length > 0) {
        modalMontantAuto = null;
    }

    const line = document.createElement('div');
    line.className = 'modal-payment-line';
    line.style.cssText = 'display: grid; grid-template-columns: 1fr 100px 28px; gap: 8px; align-items: end;';
    line.innerHTML = `
        <div>
            <label style="font-size: 0.7rem; color: #166534; display: block; margin-bottom: 4px;">Type</label>
            <select class="modal-payment-type client-number-input" style="width: 100%; background: #fff;" onchange="calculateModalPayments()">
                <option value="ESPECES" ${type === 'ESPECES' ? 'selected' : ''}>Espèces</option>
                <option value="MOBILEMONEY" ${type === 'MOBILEMONEY' ? 'selected' : ''}>Mobile Money</option>
                <option value="CARTEBANCAIRE" ${type === 'CARTEBANCAIRE' ? 'selected' : ''}>Carte Bancaire</option>
                <option value="VIREMENT" ${type === 'VIREMENT' ? 'selected' : ''}>Virement</option>
                <option value="CREDIT" ${type === 'CREDIT' ? 'selected' : ''}>Crédit</option>
                <option value="CHEQUES" ${type === 'CHEQUES' ? 'selected' : ''}>Chèques</option>
                <option value="AUTRE" ${type === 'AUTRE' ? 'selected' : ''}>Autres</option>
            </select>
        </div>
        <div>
            <label style="font-size: 0.7rem; color: #166534; display: block; margin-bottom: 4px;">Montant</label>
            <input type="number" class="modal-payment-amount client-number-input" step="0.01" min="0" placeholder="0.00" value="${amount > 0 ? amount.toFixed(2) : ''}" style="width: 100%;" oninput="calculateModalPayments()">
        </div>
        <button type="button" onclick="removeModalPaymentLine(this)" style="background: #fee2e2; color: #dc2626; border: none; border-radius: 6px; width: 28px; height: 28px; display: flex; align-items: center; justify-content: center; cursor: pointer; font-size: 1rem;">x</button>
    `;
    list.appendChild(line);
    updateModalPaymentRemoveButtons();
    updateAddPaymentButton();
    calculateModalPayments();
}

function updateAddPaymentButton() {
    const list = document.getElementById('modal-payments-list');
    const btn = document.getElementById('add-payment-line-btn');
    if (!list || !btn) return;
    const maxLines = 6;
    btn.style.display = list.children.length >= maxLines ? 'none' : 'flex';
}

function removeModalPaymentLine(btn) {
    const line = btn.closest('.modal-payment-line');
    if (line) line.remove();

    // La structure a changé : plus de montant « automatique » unique.
    modalMontantAuto = null;

    updateModalPaymentRemoveButtons();
    updateAddPaymentButton();
    calculateModalPayments();
}

function updateModalPaymentRemoveButtons() {
    const lines = document.querySelectorAll('.modal-payment-line');
    lines.forEach(line => {
        const btn = line.querySelector('button[onclick^="removeModalPaymentLine"]');
        if (btn) btn.style.display = lines.length > 1 ? 'flex' : 'none';
    });
}

function calculateModalPayments() {
    const lines = document.querySelectorAll('.modal-payment-line');
    let total = 0;
    const payments = [];
    lines.forEach(line => {
        const type = line.querySelector('.modal-payment-type')?.value || 'ESPECES';
        const amount = parseFloat(line.querySelector('.modal-payment-amount')?.value) || 0;
        total += amount;
        payments.push({ type, amount });
    });

    // ⚠️ La référence est le NET À PAYER quand des points sont appliqués :
    //    le vendeur encaisse le net (la différence est réglée en points).
    //    Sans points, c'est le TTC (comportement d'origine).
    const m = getMontantReferenceReglement();
    const diff = total - m.reference;

    // On garde le bloc « TTC barré + net à payer » à jour.
    majModalFideliteTotaux(m);

    const summary = document.getElementById('modal-payment-summary');
    const summaryLabel = document.getElementById('modal-payment-summary-label');
    const summaryAmount = document.getElementById('modal-payment-summary-amount');
    if (summary && summaryLabel && summaryAmount) {
        if (Math.abs(diff) < 0.001) {
            summary.style.display = 'none';
        } else if (diff < 0) {
            summary.style.display = 'block';
            summaryLabel.textContent = 'Reste à payer:';
            summaryLabel.style.color = '#c62828';
            summaryAmount.textContent = Math.abs(diff).toFixed(2) + ' Fc';
            summaryAmount.style.color = '#c62828';
        } else {
            summary.style.display = 'block';
            summaryLabel.textContent = 'Monnaie à rendre:';
            summaryLabel.style.color = '#166534';
            summaryAmount.textContent = diff.toFixed(2) + ' Fc';
            summaryAmount.style.color = '#0B5E88';
        }
    }
    const hiddenType = document.getElementById('modal-payment-type');
    if (hiddenType && payments.length > 0) hiddenType.value = payments[0].type;
    return payments;
}

function getModalPayments() {
    const lines = document.querySelectorAll('.modal-payment-line');
    const payments = [];
    lines.forEach(line => {
        const type = line.querySelector('.modal-payment-type')?.value || 'ESPECES';
        const amount = parseFloat(line.querySelector('.modal-payment-amount')?.value) || 0;
        if (amount > 0) payments.push({ type, amount });
    });

    // ── Fidélité : la ligne de règlement en points ──────────────────────
    // Elle n'est PAS dans la liste des lignes du modal : elle est calculée
    // par le module Fidelite (à partir du solde du client et du plafond).
    // On l'ajoute ici pour que la somme des paiements reste égale au TTC.
    if (typeof Fidelite !== 'undefined' && Fidelite.actif && Fidelite.pointsUtilises > 0) {
        payments.push({
            type: 'FIDELITE',
            amount: Fidelite.valeurRemise(),
            points: Fidelite.pointsUtilises
        });
    }

    return payments;
}

function initModalRefDocs() {
    const list = document.getElementById('modal-ref-docs-list');
    if (!list) return;
    list.innerHTML = '';
    updateAddRefDocButton();
}

function addModalRefDocLine(value = '') {
    const list = document.getElementById('modal-ref-docs-list');
    if (!list) return;
    const maxLines = 8;
    const mainInput = document.getElementById('modal-invoice-ref');
    const totalLines = (mainInput ? 1 : 0) + list.children.length;
    if (totalLines >= maxLines) return;

    const line = document.createElement('div');
    line.className = 'modal-ref-doc-line';
    line.style.cssText = 'display: flex; gap: 8px; align-items: center;';
    line.innerHTML = `
        <input type="text" class="modal-ref-doc-input client-number-input" placeholder="Réf..." value="${value}" style="width: 100%;" oninput="syncRefDocsCount()">
        <button type="button" onclick="removeModalRefDocLine(this)" style="background: #fee2e2; color: #dc2626; border: none; border-radius: 6px; width: 28px; height: 28px; display: flex; align-items: center; justify-content: center; cursor: pointer; font-size: 1rem;">x</button>
    `;
    list.appendChild(line);
    updateAddRefDocButton();
    syncRefDocsCount();
}

function removeModalRefDocLine(btn) {
    const line = btn.closest('.modal-ref-doc-line');
    if (line) line.remove();
    updateAddRefDocButton();
    syncRefDocsCount();
}

function updateAddRefDocButton() {
    const list = document.getElementById('modal-ref-docs-list');
    const btn = document.getElementById('add-ref-doc-btn');
    const mainInput = document.getElementById('modal-invoice-ref');
    if (!list || !btn) return;
    const maxLines = 8;
    const totalLines = (mainInput ? 1 : 0) + list.children.length;
    btn.style.display = totalLines >= maxLines ? 'none' : 'flex';
}

function syncRefDocsCount() {
    const list = document.getElementById('modal-ref-docs-list');
    const countInput = document.getElementById('modal-ref-docs-count');
    const mainInput = document.getElementById('modal-invoice-ref');
    if (countInput) {
        const totalLines = (mainInput ? 1 : 0) + (list ? list.children.length : 0);
        countInput.value = totalLines;
    }
}

function getModalRefDocs() {
    const refs = [];
    const mainInput = document.getElementById('modal-invoice-ref');
    if (mainInput && mainInput.value.trim()) refs.push(mainInput.value.trim());
    const list = document.getElementById('modal-ref-docs-list');
    if (list) {
        list.querySelectorAll('.modal-ref-doc-input').forEach(input => {
            if (input.value.trim()) refs.push(input.value.trim());
        });
    }
    return refs;
}

function getPaymentTypeLabel(type) {
    const labels = {
        ESPECES: 'Espèces',
        MOBILEMONEY: 'Mobile Money',
        CARTEBANCAIRE: 'Carte Bancaire',
        VIREMENT: 'Virement',
        CREDIT: 'Crédit',
        CHEQUES: 'Chèques',
        AUTRE: 'Autres',
        // Fidélité : la remise en points est un mode de règlement (pas une
        // remise fiscale). Elle n'est jamais envoyée à la DGI.
        FIDELITE: 'Points fidélité'
    };
    return labels[type] || type;
}

function highlightModalField(fieldId) {
    const el = document.getElementById(fieldId);
    if (!el) return;
    const originalBoxShadow = el.style.boxShadow;
    const originalBorderColor = el.style.borderColor;
    el.style.boxShadow = '0 0 0 3px rgba(220, 38, 38, 0.5)';
    el.style.borderColor = '#dc2626';
    const clearHighlight = () => {
        el.style.boxShadow = originalBoxShadow;
        el.style.borderColor = originalBorderColor;
        el.removeEventListener('input', clearHighlight);
        el.removeEventListener('change', clearHighlight);
        el.removeEventListener('focus', clearHighlight);
    };
    el.addEventListener('input', clearHighlight, { once: true });
    el.addEventListener('change', clearHighlight, { once: true });
    el.addEventListener('focus', clearHighlight, { once: true });
    el.focus();
}

// Confirmer les informations facture et passer au preview
function confirmInvoiceInfo() {
    const isAdmin = typeof CURRENT_USER !== 'undefined' && ['admin', 'super_admin'].includes(CURRENT_USER.role);
    let invoiceType = isAdmin ? document.getElementById('modal-invoice-type').value : 'FV';
    // Garde-fou : un magasin non assujeti ne peut emettre que des factures FV.
    if (!isShopAssujeti()) {
        invoiceType = 'FV';
    }
    const invoiceRefs = getModalRefDocs();
    const invoiceRef = invoiceRefs[0] || '';
    const clientName = document.getElementById('modal-client-name').value;
    const clientNumber = document.getElementById('modal-client-number').value.trim();
    const clientType = document.getElementById('modal-client-type').value;
    const clientNif = document.getElementById('modal-client-nif').value;
    const clientAddress = document.getElementById('modal-client-address').value;

    if (clientNumber && !PHONE_NUMBER_REGEX.test(clientNumber)) {
        alert('Le numéro de téléphone doit respecter le format 08xxxxxxxx ou 09xxxxxxxx.');
        highlightModalField('modal-client-number');
        return;
    }

    // Extraire le code client depuis le texte de l'option sélectionnée (ex: "PP - Particulier")
    const clientTypeSelect = document.getElementById('modal-client-type');
    const clientTypeText = clientTypeSelect?.options?.[clientTypeSelect.selectedIndex]?.textContent || '';
    const clientTypeCode = clientTypeText.split(' - ')[0].trim() || '';

    // Validation selon le type de client avant d'ouvrir la preview
    if (['PM', 'PL', 'PC', 'AO'].includes(clientTypeCode)) {
        if (!clientAddress.trim()) {
            alert("L'adresse est obligatoire pour ce type de client.");
            highlightModalField('modal-client-address');
            return;
        }
    }

    // Le NIF est obligatoire pour tous les types de client sauf PP (Particulier)
    if (clientTypeCode !== 'PP' && !clientNif.trim()) {
        alert("Le NIF est obligatoire pour ce type de client.");
        highlightModalField('modal-client-nif');
        return;
    }

    if (clientTypeCode === 'AO') {
        if (invoiceRefs.length === 0 || invoiceRefs.every(r => !r.trim())) {
            alert("La référence document est obligatoire pour les ambassades et organisations internationales.");
            highlightModalField('modal-invoice-ref');
            return;
        }
    }

    // Récupérer et valider les paiements
    const payments = getModalPayments();
    const cartTotal = posCart.currentTotals?.total || 0;
    const paymentsTotal = payments.reduce((sum, p) => sum + p.amount, 0);
    if (payments.length === 0 || paymentsTotal < cartTotal - 0.001) {
        alert('Le montant total des paiements est insuffisant par rapport au total de la facture.');
        const firstAmount = document.querySelector('#modal-payments-list .modal-payment-amount');
        if (firstAmount) {
            highlightModalField(firstAmount.id || 'modal-payments-list');
        }
        return;
    }

    // Mettre à jour les champs originaux
    document.getElementById('invoice-type').value = invoiceType;
    document.getElementById('invoice-ref').value = invoiceRef;
    document.getElementById('client-nom').value = clientName;
    document.getElementById('client-number').value = clientNumber;
    document.getElementById('client-type').value = clientType;
    document.getElementById('client-nif').value = clientNif;
    document.getElementById('client-address').value = clientAddress;

    // Mémoriser les paiements, les références documents et l'adresse sur le client courant
    posCart.currentPayments = payments;
    posCart.currentRefDocs = invoiceRefs;
    if (posCart.currentClient) {
        posCart.currentClient.adresse = clientAddress;
    }

    // Fermer ce modal
    closeInvoiceInfoModal();

    // Ouvrir le modal de preview
    posCart.showPreviewFromModal();
}

// Ajouter la méthode showPreviewFromModal à posCart
const originalShowPreview = posCart.showPreview.bind(posCart);
posCart.showPreviewFromModal = async function () {
    await originalShowPreview();
};

// ==================== INVOICE MODAL PAYMENT CALCULATION ====================

function calculateModalChange() {
    const received = parseFloat(document.getElementById('modal-payment-amount')?.value) || 0;
    const total = posCart.currentTotals?.total || 0;
    const change = received - total;

    const changeDiv = document.getElementById('modal-payment-change');
    const changeAmount = document.getElementById('modal-change-amount');

    if (changeDiv && changeAmount) {
        if (received > 0) {
            changeDiv.style.display = 'block';
            if (change >= 0) {
                changeDiv.style.background = '#dcfce7';
                changeAmount.textContent = change.toFixed(2) + ' Fc';
                changeAmount.style.color = '#166534';
            } else {
                changeDiv.style.background = '#fee2e2';
                changeAmount.textContent = 'Manque ' + Math.abs(change).toFixed(2) + ' Fc';
                changeAmount.style.color = '#dc2626';
            }
        } else {
            changeDiv.style.display = 'none';
        }
    }
}

// ==================== MODAL CLIENT SEARCH & SAVE ====================

async function searchClientFromModal() {
    const numero = document.getElementById('modal-client-number')?.value?.trim();
    const messageDiv = document.getElementById('modal-client-search-message');

    if (!numero) {
        showModalClientMessage('Veuillez entrer un numéro de téléphone', 'error');
        return;
    }

    try {
        const res = await fetch(APP_URL + '/api/client/search?numero=' + encodeURIComponent(numero));
        const data = await res.json();

        if (data.success && data.client) {
            document.getElementById('modal-client-name').value = data.client.nom_client || '';
            document.getElementById('modal-client-type').value = data.client.type_id || '';
            document.getElementById('modal-client-nif').value = data.client.nif || '';
            document.getElementById('modal-client-address').value = data.client.adresse || '';
            // Mémoriser le client pour permettre l'édition ensuite
            if (typeof posCart !== 'undefined' && posCart) {
                posCart.currentClient = data.client;
                posCart.clientNumber = data.client.numero;
            }

            // ⚠️ On synchronise les champs de la BARRE DU PANIER : sans
            //    ça, le ticket et la facture imprimée montreraient un
            //    client vide (ces champs sont lus au moment de l'émission,
            //    pas depuis `posCart.currentClient`).
            const barreNumero = document.getElementById('client-number');
            if (barreNumero) barreNumero.value = data.client.numero || '';
            const barreNom = document.getElementById('client-nom');
            if (barreNom) barreNom.value = data.client.nom_client || '';
            const barreNif = document.getElementById('client-nif');
            if (barreNif) barreNif.value = data.client.nif || '';
            const barreAdresse = document.getElementById('client-address');
            if (barreAdresse) barreAdresse.value = data.client.adresse || '';
            const barreType = document.getElementById('client-type');
            if (barreType) barreType.value = data.client.type_id || '';

            // Fidélité : charger le solde du client identifié.
            // Le module `Fidelite` est chargé après app.js : on teste donc
            // sa présence avant de l'appeler.
            if (typeof Fidelite !== 'undefined') {
                await onFideliteClientIdentifie(data.client.id);
            }
            showModalClientMessage('Client trouvé: ' + data.client.nom_client, 'success');
        } else {
            showModalClientMessage('Client non trouvé. Créez-en un nouveau.', 'error');
        }
    } catch (e) {
        showModalClientMessage('Erreur de connexion', 'error');
    }
}

async function saveClientFromModal() {
    const nom = document.getElementById('modal-client-name')?.value?.trim();
    const numero = document.getElementById('modal-client-number')?.value?.trim();
    const typeId = document.getElementById('modal-client-type')?.value;
    const nif = document.getElementById('modal-client-nif')?.value?.trim();
    const adresse = document.getElementById('modal-client-address')?.value?.trim();

    if (!nom || !numero) {
        showModalClientMessage('Veuillez remplir le nom et le numéro', 'error');
        return;
    }

    if (!PHONE_NUMBER_REGEX.test(numero)) {
        alert('Le numéro de téléphone doit respecter le format 08xxxxxxxx ou 09xxxxxxxx.');
        return;
    }

    try {
        const res = await fetch(APP_URL + '/api/client', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ nom, numero, type_client_id: typeId, nif, adresse })
        });
        const data = await res.json();

        if (data.success && data.client) {
            showModalClientMessage('Client enregistré: ' + data.client.nom_client, 'success');
        } else {
            showModalClientMessage(data.message || 'Erreur lors de l\'enregistrement', 'error');
        }
    } catch (e) {
        showModalClientMessage('Erreur de connexion', 'error');
    }
}

async function editClientFromModal() {
    const currentClient = posCart?.currentClient;
    const clientNumberInput = document.getElementById('modal-client-number');
    const clientNameInput = document.getElementById('modal-client-name');
    const clientTypeSelect = document.getElementById('modal-client-type');
    const clientNifInput = document.getElementById('modal-client-nif');

    if (!clientNameInput || !clientNumberInput) return;

    if (!currentClient || !currentClient.id) {
        showModalClientMessage('Aucun client sélectionné. Recherchez d\'abord.', 'error');
        return;
    }

    const nom = clientNameInput.value?.trim();
    const numero = clientNumberInput.value?.trim();
    const typeId = clientTypeSelect?.value;
    const nif = clientNifInput?.value?.trim();

    if (!nom || !numero) {
        showModalClientMessage('Veuillez remplir le nom et le numéro', 'error');
        return;
    }

    if (!PHONE_NUMBER_REGEX.test(numero)) {
        alert('Le numéro de téléphone doit respecter le format 08xxxxxxxx ou 09xxxxxxxx.');
        return;
    }

    try {
        const res = await fetch(APP_URL + '/api/client/' + currentClient.id, {
            method: 'PUT',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ nom, numero, type_client_id: typeId, nif })
        });
        const data = await res.json();

        if (data.success && data.client) {
            if (posCart) {
                posCart.currentClient = data.client;
                posCart.clientNumber = data.client.numero;
                posCart.displayClientName(data.client);
            }
            showModalClientMessage('Client modifié: ' + data.client.nom_client, 'success');
            const nomField = document.getElementById('client-nom');
            const numberField = document.getElementById('client-number');
            const typeField = document.getElementById('client-type');
            const nifField = document.getElementById('client-nif');
            if (nomField) nomField.value = data.client.nom_client || '';
            if (numberField) numberField.value = data.client.numero || '';
            if (typeField) typeField.value = data.client.type_id || '';
            if (nifField) nifField.value = data.client.nif || '';
        } else {
            showModalClientMessage(data.message || 'Erreur lors de la modification', 'error');
        }
    } catch (e) {
        showModalClientMessage('Erreur de connexion', 'error');
    }
}

function showModalClientMessage(message, type) {
    const messageDiv = document.getElementById('modal-client-search-message');
    if (!messageDiv) return;

    messageDiv.textContent = message;
    messageDiv.style.display = 'block';

    if (type === 'success') {
        messageDiv.style.color = '#10b981';
        messageDiv.style.background = '#f0fdf4';
        messageDiv.style.border = '1px solid #10b981';
    } else {
        messageDiv.style.color = '#f44336';
        messageDiv.style.background = '#ffebee';
        messageDiv.style.border = '1px solid #f44336';
    }

    setTimeout(() => { messageDiv.style.display = 'none'; }, 3000);
}



