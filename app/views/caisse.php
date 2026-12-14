<!-- Caisse Page -->
<?php
// ── Bouton « Extras » — accès configuré par boutique ────────────────────
// Le bouton « Extras » de la caisse ouvre le picker de séjours hôteliers et
// appelle /api/hotel/sejours/... . Son accès est désormais piloté par la
// configuration de la BOUTIQUE (`shops.acces_extras`), cochée par le
// super_admin dans /shops — et NON plus par le feature flag API « hotel ».
//
// L'authentification reste obligatoire : « public » ici signifie accessible
// aux utilisateurs authentifiés de la boutique cochée, y compris via l'API.
//
// Pattern de calcul : la valeur est calculée par PageController::render()
// (la boutique y est déjà chargée) et injectée dans la vue sous le nom
// `shopHasExtrasAccess`. Le backend protège déjà l'API (HotelExtrasController
// + SaleController → requireShopExtrasAccess()), mais ce masque évite à
// l'utilisateur de cliquer sur un bouton qui ne peut aboutir qu'à un 403.
//
// NB : aucun filtre de rôle hôtelier ici — les extras sont un outil de caisse,
// accessible aux caissiers (vendeur) comme aux réceptionnistes.
$showHotelExtras = !empty($shopHasExtrasAccess);
?>
<style>
  .products-toolbar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.75rem;
    margin: 0.75rem 0;
    flex-wrap: wrap;
  }
  .products-count {
    font-size: 0.85rem;
    color: var(--muted, #64748b);
  }
  /* ── Loader du catalogue ────────────────────────────────────────────
     Affiché À CÔTÉ du compteur de produits pendant les requêtes
     `/api/produits/page` : chargement initial, complétion en arrière-plan
     et recherche serveur. La progression en arrière-plan est déjà donnée
     par le suffixe « (X / Y chargés) » du compteur.
     Les classes sont préfixées `products-`/`loader-` pour ne pas entrer
     en collision avec les autres vues (cf. .scanner-spinner, etc.). */
  .products-toolbar-info {
    display: flex;
    align-items: center;
    gap: 0.6rem;
    flex-wrap: wrap;
  }
  .products-loader {
    display: none;
    align-items: center;
    gap: 0.35rem;
    font-size: 0.8rem;
    font-weight: 500;
    color: var(--primary, #0B5E88);
    white-space: nowrap;
  }
  .products-loader.active {
    display: inline-flex;
  }
  .products-loader .loader-spinner {
    width: 14px;
    height: 14px;
    flex-shrink: 0;
    border: 2px solid var(--border, #e2e8f0);
    border-top-color: var(--primary, #0B5E88);
    border-radius: 50%;
    animation: products-loader-spin 0.8s linear infinite;
  }
  /* Progression (X / Y) : purement visuelle, elle n'est pas annoncée
     par les lecteurs d'écran (aria-hidden) pour ne pas les saturer. */
  .products-loader-progress {
    color: var(--muted, #64748b);
    font-weight: 500;
  }
  @keyframes products-loader-spin {
    to { transform: rotate(360deg); }
  }
  .products-pagination {
    display: flex;
    align-items: center;
    justify-content: flex-start;
    gap: 0.4rem;
    margin: 1rem 0;
    flex-wrap: wrap;
  }
  .page-btn {
    min-width: 32px;
    height: 32px;
    padding: 0 0.5rem;
    border: 1px solid var(--border, #e2e8f0);
    border-radius: 6px;
    background: #fff;
    color: var(--text, #1a1a2e);
    cursor: pointer;
    font-size: 0.85rem;
    transition: all 0.2s;
  }
  .page-btn.active {
    background: var(--primary, #0B5E88);
    border-color: var(--primary, #0B5E88);
    color: #fff;
  }
  .page-btn:disabled {
    opacity: 0.4;
    cursor: not-allowed;
  }
  .page-ellipsis {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-width: 32px;
    height: 32px;
    color: var(--muted, #64748b);
    font-size: 0.85rem;
    user-select: none;
  }
  .products-grid.list-view {
    display: flex;
    flex-direction: column;
    gap: 0.5rem;
  }
  .product-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 1rem;
    padding: 0.75rem 1rem;
    background: var(--surface, #fff);
    border: 1px solid var(--border, #e2e8f0);
    border-radius: 10px;
    cursor: pointer;
    transition: background 0.2s, box-shadow 0.2s;
  }
  .product-row:hover {
    background: #f8fafc;
    box-shadow: 0 2px 6px rgba(0,0,0,0.05);
  }
  .product-row-main {
    flex: 1;
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: 0.25rem;
  }
  .product-row-name {
    font-weight: 600;
    color: var(--text, #1a1a2e);
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
  }
  .product-row-meta {
    display: flex;
    align-items: center;
    gap: 0.5rem;
    flex-wrap: wrap;
    font-size: 0.75rem;
    color: var(--muted, #64748b);
  }
  .product-row-barcode {
    font-family: 'JetBrains Mono', monospace;
  }
  .product-row-category {
    background: #f1f5f9;
    padding: 2px 6px;
    border-radius: 4px;
    color: var(--primary, #0B5E88);
  }
  .product-row-price {
    font-weight: 700;
    color: var(--primary, #0B5E88);
    white-space: nowrap;
  }
  @media (max-width: 480px) {
    .product-row {
      padding: 0.6rem;
      gap: 0.5rem;
    }
    .product-row-price {
      font-size: 0.9rem;
    }
    }

  /* Rangée d'affectation : deux raccourcis côte à côte (client | extras).
     Placée sous le cart-header pour que le caissier choisisse le contexte
     de la vente (client direct vs séjour hôtel en cours) avant la composition
     du panier. */
  .cart-affect-row {
    display: flex;
    gap: 0.5rem;
    padding: 0 0.5rem 0.5rem 0.5rem;
  }
  .cart-affect-btn {
    flex: 1;
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 0.4rem;
    padding: 0.5rem 0.6rem;
    font-size: 0.8rem;
    font-weight: 600;
    border-radius: 8px;
    cursor: pointer;
    border: 1px solid var(--border, #e2e8f0);
    background: var(--background, #f8fafc);
    color: var(--foreground, #1a1a2e);
    transition: background 0.15s, border-color 0.15s, color 0.15s;
  }
  .cart-affect-btn:hover {
    background: var(--card, #fff);
    border-color: var(--primary, #0B5E88);
    color: var(--primary, #0B5E88);
  }
  .cart-affect-btn-extras:hover {
    background: #ecfeff;
    border-color: #0891b2;
    color: #155e75;
  }

  /* Toast notifications en haut de la page /caisse.
     Remplace l'ancien indicateur "Séjour sélectionné" qui était dans le panier
     à côté du bouton "Valider la vente". */
  #caisse-toast-container {
    position: fixed;
    top: 16px;
    left: 50%;
    transform: translateX(-50%);
    z-index: 1100;
    display: flex;
    flex-direction: column;
    gap: 8px;
    pointer-events: none;
    width: min(560px, calc(100vw - 32px));
  }
  .caisse-toast {
    pointer-events: auto;
    background: #0f172a;
    color: #fff;
    padding: 0.75rem 1rem;
    border-radius: 10px;
    box-shadow: 0 8px 24px rgba(0,0,0,.18);
    font-size: 0.85rem;
    display: flex;
    align-items: center;
    gap: 10px;
    opacity: 0;
    transform: translateY(-12px);
    transition: opacity .2s ease, transform .2s ease;
  }
  .caisse-toast.show {
    opacity: 1;
    transform: translateY(0);
  }
  .caisse-toast.success { background: #065f46; }
  .caisse-toast.info    { background: #0B5E88; }
  .caisse-toast.error   { background: #991b1b; }
  .caisse-toast .toast-icon {
    flex-shrink: 0;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 22px; height: 22px;
    border-radius: 50%;
    background: rgba(255,255,255,.18);
  }
  .caisse-toast .toast-text { flex: 1; line-height: 1.3; }
  .caisse-toast .toast-close {
    background: transparent;
    border: 0;
    color: rgba(255,255,255,.85);
    cursor: pointer;
    font-size: 1.1rem;
    line-height: 1;
    padding: 0 4px;
    border-radius: 4px;
  }
  .caisse-toast .toast-close:hover { background: rgba(255,255,255,.15); color: #fff; }

  /* ── Brouillons de panier ────────────────────────────────────────
     Badge du bouton « Brouillon » : nombre de brouillons 'ouvert'
     du caissier (mis à jour par refreshBrouillonBadge). */
  .brouillon-badge {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-width: 18px;
    height: 18px;
    padding: 0 5px;
    margin-left: 4px;
    border-radius: 9px;
    background: var(--primary, #0B5E88);
    color: #fff;
    font-size: 0.68rem;
    font-weight: 700;
    line-height: 1;
  }

  /* Liste des brouillons dans le modal */
  .brouillon-item {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.75rem;
    padding: 0.7rem 0.85rem;
    border: 1px solid var(--border, #e2e8f0);
    border-radius: 10px;
    background: var(--surface, #fff);
    transition: border-color 0.2s, background 0.2s;
  }
  .brouillon-item:hover { border-color: var(--primary, #0B5E88); }
  .brouillon-item-main { flex: 1; min-width: 0; }
  .brouillon-item-libelle {
    font-weight: 600;
    font-size: 0.85rem;
    color: var(--text, #1a1a2e);
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }
  .brouillon-item-meta {
    font-size: 0.72rem;
    color: var(--muted, #64748b);
    margin-top: 2px;
  }
  .brouillon-item-actions { display: flex; gap: 0.35rem; flex-shrink: 0; }
  .brouillon-item-actions .btn { padding: 0.35rem 0.6rem; font-size: 0.75rem; }

  /* ── Fidélité : le TTC facturé est barré quand des points sont
        appliqués. Il reste le montant FACTURÉ (DGI) ; le NET À PAYER
        est affiché juste en dessous par le module Fidelite. ─────────── */
  #cart-total-row.has-fidelite span:first-child {
    color: #b91c1c !important;
  }
  #cart-total-row.has-fidelite span:last-child {
    color: #b91c1c !important;
    text-decoration: line-through;
    text-decoration-thickness: 2px;
  }
</style>
<div id="page-caisse" class="page <?= $page == 'caisse' ? 'active' : '' ?>">
  <!-- Conteneur de toasts en haut de la page.
       Les toasts sont ajoutés dynamiquement par showCaisseToast(msg, type).
       z-index 1100 > modaux (1000) pour rester visibles même si un modal est ouvert. -->
  <div id="caisse-toast-container" aria-live="polite" aria-atomic="true"></div>

  <!-- Overlay pour le panier mobile -->
  <div class="cart-sidebar-overlay" id="cart-sidebar-overlay" onclick="toggleCartSidebar()"></div>

  <div class="caisse-container">
  <!-- Products Section -->
  <div class="caisse-products">
    <div class="search-bar">
      <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
        <circle cx="11" cy="11" r="8"></circle>
        <line x1="21" y1="21" x2="16.65" y2="16.65"></line>
      </svg>
      <input type="text" id="product-search" placeholder="Rechercher un produit..." autofocus>
      <button class="scanner-btn" onclick="openScannerModal()" title="Scanner code-barres">
        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
          <path d="M3 7V5a2 2 0 0 1 2-2h2"></path>
          <path d="M17 3h2a2 2 0 0 1 2 2v2"></path>
          <path d="M21 17v2a2 2 0 0 1-2 2h-2"></path>
          <path d="M7 21H5a2 2 0 0 1-2-2v-2"></path>
          <line x1="7" y1="12" x2="17" y2="12"></line>
          <line x1="7" y1="8" x2="10" y2="8"></line>
          <line x1="7" y1="16" x2="10" y2="16"></line>
          <line x1="14" y1="8" x2="17" y2="8"></line>
          <line x1="14" y1="16" x2="17" y2="16"></line>
        </svg>
      </button>
    </div>
    <!-- Select moderne pour les catégories -->
    <div class="category-select-wrapper">
      <div class="category-select-container">
        <label for="category-filter" class="category-select-label">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"></path>
          </svg>
          Catégorie
        </label>
        <div class="select-wrapper">
          <select id="category-filter" class="modern-select">
            <option value="">-- Sélectionner une catégorie --</option>
            <option value="all">Toutes les catégories</option>
            <?php foreach ($categories as $cat): ?>
              <option value="<?= htmlspecialchars($cat['category']) ?>"><?= htmlspecialchars($cat['category']) ?></option>
            <?php endforeach; ?>
          </select>
          <div class="select-arrow">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
              <polyline points="6 9 12 15 18 9"></polyline>
            </svg>
          </div>
        </div>
      </div>
    </div>
    <div class="products-toolbar">
      <div class="products-toolbar-info">
        <div class="products-count" id="products-count"></div>
        <!-- Loader du chargement du catalogue : visible À CÔTÉ du compteur
             pendant les requêtes /api/produits/page (chargement initial,
             complétion en arrière-plan, recherche serveur).
             Piloté par posCart.showCatalogueLoader()/hideCatalogueLoader()
             (cf. public/assets/js/app.js). -->
        <span id="products-loader" class="products-loader" role="status" aria-live="polite" aria-hidden="true">
          <span class="loader-spinner" aria-hidden="true"></span>
          <span class="products-loader-text">Chargement des produits...</span>
          <span class="products-loader-progress" aria-hidden="true"></span>
        </span>
      </div>
    </div>
    <div id="products-grid" class="products-grid">
      <div class="empty-state">Chargement des produits...</div>
    </div>
    <div class="products-pagination" id="products-pagination"></div>
  </div>

  <!-- Cart Section (Sidebar sur mobile) -->
    <div class="caisse-cart" id="caisse-cart">
    <div class="cart-header">
      <h3>Panier</h3>
      <button id="close-cart-sidebar" class="btn btn-ghost btn-small cart-close-btn" onclick="toggleCartSidebar()">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
          <line x1="18" y1="6" x2="6" y2="18"></line>
          <line x1="6" y1="6" x2="18" y2="18"></line>
        </svg>
      </button>
      <!-- Bouton Brouillon : sauvegarde le panier en cours côté serveur.
           Le badge affiche le nombre de brouillons 'ouvert' du caissier.
           cf. docs/PLAN_BROUILLONS_CAISSE.md -->
      <button id="btn-brouillon" class="btn btn-ghost btn-small" onclick="openBrouillonModal()" title="Enregistrer / reprendre un brouillon">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
          <path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"></path>
          <polyline points="17 21 17 13 7 13 7 21"></polyline>
          <polyline points="7 3 7 8 15 8"></polyline>
        </svg>
        Brouillon
        <span id="brouillon-badge" class="brouillon-badge" style="display: none;">0</span>
      </button>
      <button id="clear-cart" class="btn btn-ghost btn-small" onclick="posCart.clearCart()">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
          <polyline points="3 6 5 6 21 6"></polyline>
          <path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path>
        </svg>
        Vider
      </button>
    </div>
    <!-- Hidden fields pour compatibilite JS (sera mis a jour depuis le modal) -->
    <input type="hidden" id="invoice-type" value="FV">
    <input type="hidden" id="invoice-ref" value="">
    <input type="hidden" id="client-nom" value="">
    <input type="hidden" id="client-number" value="0000">
    <input type="hidden" id="client-type" value="">
    <input type="hidden" id="client-nif" value="">
    <input type="hidden" id="client-address" value="">
    <!-- Rangée d'affectation : client | extras (séjour hôtel).
         Deux raccourcis d'affectation placés sous le header, avant la liste
         d'articles, pour que le caissier choisisse le contexte de la vente
         avant de scanner/ajouter des produits. -->
    <div class="cart-affect-row">
      <button type="button" class="cart-affect-btn cart-affect-btn-client"
              onclick="openInvoiceInfoModal()"
              title="Ajouter client / facture">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
          <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path>
          <circle cx="12" cy="7" r="4"></circle>
        </svg>
        <span>Client</span>
      </button>
      <!-- Sprint 5 — Imputer la vente sur un séjour hôtel en cours.
           Ouvre un picker (séjours statut='en_cours'), met posCart.currentSejour
           et change la couleur du bouton "Valider" pour le confirmer.
           Déplacé depuis btn-group-valider pour être accessible avant la
           composition du panier.

           Accès conditionné par la configuration de la boutique
           (`shops.acces_extras`, cochée par le super_admin dans /shops). -->
      <?php if ($showHotelExtras): ?>
      <button id="btn-imputer-sejour"
              type="button"
              class="cart-affect-btn cart-affect-btn-extras"
              onclick="openSejourPicker()"
              title="Imputer la vente sur le séjour d'une chambre">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
          <path d="M3 7v10a4 4 0 0 0 4 4h10a4 4 0 0 0 4-4V7"></path>
          <path d="M3 7l9-4 9 4"></path>
          <path d="M9 11h6"></path>
        </svg>
        <span>Extras</span>
      </button>
      <?php endif; ?>
    </div>
    <div id="cart-items" class="cart-items">
      <div class="cart-empty">Le panier est vide</div>
    </div>
    <div class="cart-totals">
      <div class="total-row">
        <span>Sous-total HT</span>

        <span id="subtotal">0.00 Fc</span>
      </div>
      <div class="total-row total-final" id="cart-total-row">
        <span>TOTAL TTC</span>
        <span id="total">0.00 Fc</span>
      </div>
      <!-- Fidélité : remise en points + net à payer.
           ⚠️ Le TTC ci-dessus reste le montant FACTURÉ (celui de la DGI) :
           il ne bouge jamais. Les points sont un mode de règlement, pas une
           remise commerciale. cf. public/assets/js/fidelite.js -->
      <div id="cart-fidelite" style="display: none;"></div>
      <div class="total-row" style="font-size: 0.8rem; color: #64748b; justify-content: center; margin-top: 4px; min-height: 24px;">
        <span id="currency-loader" style="display: none; align-items: center; justify-content: center;">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="var(--primary)" stroke-width="2" style="animation: spin 1s linear infinite;">
            <circle cx="12" cy="12" r="10" stroke-opacity="0.25"></circle>
            <path d="M12 2a10 10 0 0 1 10 10" stroke-opacity="1"></path>
          </svg>
          <span style="margin-left: 4px; font-size: 11px; color: var(--muted);">Chargement...</span>
        </span>
        <span id="currency-status" style="display: none; margin-right: 4px;">
          <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="#10b981" stroke-width="3">
            <polyline points="20 6 9 17 4 12"></polyline>
          </svg>
        </span>
        <span id="total-usd">≈ $0.00 USD</span>
      </div>
    </div>
    <div class="btn-group-valider">
            <!-- Bouton CALCULATRICE : aide à l'encaissement.
                 Ouvre la modale « Calculatrice » (conversion du montant donné
                 par le client au taux DGI du jour, par rapport au total du
                 panier). cf. app/views/partials/caisse-calculatrice.php
                 → docs/CALCULATRICE_CAISSE.md

                 ⚠️ Ce contrôle était une CASE À COCHER : cochée, elle
                 détournait « Valider la vente » vers l'ancien modal de
                 paiement (monnaie à rendre à taux FIGE de 2 300 Fc —
                 cf. docs/CALCUL_TTC_TS.md, constat n°10). C'est désormais un
                 simple BOUTON : le taux de change est celui de l'API DGI du
                 jour, et le total de la facture n'est pas modifié par la
                 calculatrice (elle ne fait que l'informer). -->
            <button type="button" id="calculator-toggle" class="calculator-radio" onclick="openCaisseCalculatrice()" title="Calculatrice : convertir le montant donné par le client (taux DGI du jour)">
              <span class="calc-label">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                  <rect x="4" y="2" width="16" height="20" rx="2"></rect>
                  <line x1="8" y1="6" x2="16" y2="6"></line>
                  <line x1="8" y1="10" x2="16" y2="10"></line>
                  <line x1="8" y1="14" x2="12" y2="14"></line>
                  <line x1="8" y1="18" x2="10" y2="18"></line>
                </svg>
                Calculatrice
              </span>
            </button>
            <!-- L'indicateur visuel du séjour sélectionné a été retiré du panier.
                 À la place, un toast en haut de la page (#caisse-toast) est affiché
                 via posCart.setCurrentSejour() → showCaisseToast(). -->
            <button id="show-preview" class="btn btn-primary btn-full" disabled onclick="openInvoiceInfoModal()">
              <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <polyline points="20 6 9 17 4 12"></polyline>
              </svg>
              Valider la vente
            </button>
          </div>
  </div>
  </div>

  <!-- MODAL PAIEMENT (Popup séparé pour calculer la monnaie) -->
  <div id="payment-modal" class="modal">
  <div class="modal-content" style="max-width: 400px; padding: 0;">
    <div class="modal-header">
      <h3>
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="vertical-align: middle; margin-right: 8px;">
          <rect x="1" y="4" width="22" height="16" rx="2" ry="2"></rect>
          <line x1="1" y1="10" x2="23" y2="10"></line>
        </svg>
        PAIEMENT
      </h3>
      <button class="close-modal" onclick="closePaymentModal()" style="color: white;">&times;</button>
    </div>

    <div style="padding: 1.5rem;">
      <!-- Total à payer -->
      <div style="background: linear-gradient(135deg, #f8fafc 0%, #e2e8f0 100%); border-radius: 12px; padding: 1.25rem; text-align: center; margin-bottom: 1rem;">
        <div style="font-size: 0.8rem; color: #64748b; margin-bottom: 0.5rem; text-transform: uppercase; letter-spacing: 1px;">TOTAL À PAYER</div>
        <div id="payment-total" style="font-size: 2rem; font-weight: 700; color: #0B5E88;">0.00 Fc</div>
        <div id="payment-total-usd" style="font-size: 0.9rem; color: #64748b; margin-top: 0.25rem;">($0.00 USD)</div>
      </div>

      <!-- Taux de change fixe -->
      <div style="background: #fff3cd; border: 1px solid #ffc107; border-radius: 8px; padding: 0.75rem; text-align: center; margin-bottom: 1rem;">
        <span style="font-size: 0.8rem; color: #856404;">💱 Taux: 1 USD = <strong>2 300 Fc</strong></span>
      </div>

      <!-- Mode de paiement (Radio) -->
      <div style="margin-bottom: 1rem;">
        <label style="display: block; font-size: 0.875rem; font-weight: 600; color: #1a1a2e; margin-bottom: 0.5rem;">
          Mode de paiement
        </label>
        <div style="display: flex; gap: 1rem; margin-bottom: 0.75rem;">
          <label style="flex: 1; cursor: pointer;">
            <input type="radio" name="payment-mode" value="usd" checked onchange="posCart.togglePaymentMode('usd')" style="margin-right: 0.5rem;">
            <span style="font-weight: 500;"> Dollars (USD)</span>
          </label>
          <label style="flex: 1; cursor: pointer;">
            <input type="radio" name="payment-mode" value="fc" onchange="posCart.togglePaymentMode('fc')" style="margin-right: 0.5rem;">
            <span style="font-weight: 500;"> Francs (Fc)</span>
          </label>
        </div>
      </div>

      <!-- Entrée montant reçu -->
      <div style="margin-bottom: 1rem;">
        <label for="payment-received" id="payment-received-label" style="display: block; font-size: 0.875rem; font-weight: 600; color: #1a1a2e; margin-bottom: 0.5rem;">
          Montant reçu (USD)
        </label>
        <input type="number" id="payment-received"
          placeholder="Entrez le montant..."
          step="0.01"
          min="0"
          style="width: 100%; padding: 1rem; border: 2px solid #e2e8f0; border-radius: 10px; font-size: 1.25rem; text-align: center; font-weight: 600; outline: none; transition: border-color 0.2s;"
          oninput="posCart.calculateChange()">
      </div>

      <!-- Résultat -->
      <div id="payment-result" style="display: none; border-radius: 12px; padding: 1.25rem; text-align: center;">
        <div id="payment-change-label" style="font-size: 0.8rem; text-transform: uppercase; letter-spacing: 1px; margin-bottom: 0.5rem;"></div>
        <div id="payment-change-fc" style="font-size: 2rem; font-weight: 700;"></div>
        <div id="payment-change-usd" style="font-size: 0.9rem; margin-top: 0.25rem;"></div>
      </div>

      <!-- Boutons -->
      <div style="display: flex; gap: 0.75rem; margin-top: 1.5rem;">
        <button onclick="closePaymentModal()" class="btn btn-secondary" style="flex: 1; padding: 0.875rem;">
          Annuler
        </button>
        <button id="btn-confirm-payment" onclick="confirmPayment()" class="btn btn-success" style="flex: 2; padding: 0.875rem; font-size: 1rem; font-weight: 600;">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <polyline points="20 6 9 17 4 12"></polyline>
          </svg>
          Continuer
        </button>
      </div>
    </div>
  </div>
  </div>

  <!-- Bouton flottant du panier (visible sur mobile) -->
  <button class="cart-floating-btn" id="cart-floating-btn" onclick="toggleCartSidebar()">
  <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
    <circle cx="9" cy="21" r="1"></circle>
    <circle cx="20" cy="21" r="1"></circle>
    <path d="M1 1h4l2.68 13.39a2 2 0 0 0 2 1.61h9.72a2 2 0 0 0 2-1.61L23 6H6"></path>
  </svg>
  <span class="cart-badge" id="cart-badge">0</span>
  <span class="cart-floating-total" id="cart-floating-total">0.00 Fc</span>
  </button>

  <!-- MODAL POIDS (Pour produits vendus au kilo) -->
  <div id="poids-modal" class="modal">
  <div class="modal-content" style="max-width: 380px; padding: 0;">
    <div class="modal-header">
      <h3>
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="vertical-align: middle; margin-right: 8px;">
          <path d="M6 2L3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4z"></path>
          <line x1="3" y1="6" x2="21" y2="6"></line>
          <path d="M16 10a4 4 0 0 1-8 0"></path>
        </svg>
        Produit au poids
      </h3>
      <button class="close-modal" onclick="closePoidsModal()" style="color: white;">&times;</button>
    </div>
    <div style="padding: 1.5rem;">
      <div style="background: #f8fafc; border-radius: 12px; padding: 1rem; margin-bottom: 1rem; text-align: center;">
        <div id="poids-product-name" style="font-size: 1.1rem; font-weight: 600; color: #1a1a2e; margin-bottom: 0.5rem;">-</div>
        <div style="font-size: 0.9rem; color: #64748b;">Prix: <strong id="poids-product-price">0.00 Fc</strong>/L'unite</div>
      </div>
      <div style="margin-bottom: 1rem;">
        <label for="poids-quantity" style="display: block; font-size: 0.875rem; font-weight: 600; color: #1a1a2e; margin-bottom: 0.5rem;">
          Quantité ( ex : kg)
        </label>
        <input type="number" id="poids-quantity"
          placeholder="Ex: 0.500"
          step="0.001"
          min="0.001"
          style="width: 100%; padding: 1rem; border: 2px solid #e2e8f0; border-radius: 10px; font-size: 1.25rem; text-align: center; font-weight: 600; outline: none; transition: border-color 0.2s;"
          oninput="updatePoidsTotal()">
        <small style="color: #64748b; font-size: 0.75rem;">Entrez le poids en kilogrammes (ex: 0.500 pour 500g)</small>
      </div>
      <div style="background: linear-gradient(135deg, #f0fdf4 0%, #dcfce7 100%); border-radius: 12px; padding: 1rem; text-align: center; margin-bottom: 1rem;">
        <div style="font-size: 0.8rem; color: #166534; margin-bottom: 0.25rem;">TOTAL</div>
        <div id="poids-total" style="font-size: 1.75rem; font-weight: 700; color: #166534;">0.00 Fc</div>
      </div>
      <div style="display: flex; gap: 0.75rem;">
        <button onclick="closePoidsModal()" class="btn btn-secondary" style="flex: 1; padding: 0.875rem;">
          Annuler
        </button>
        <button id="btn-add-poids" onclick="confirmAddPoids()" class="btn btn-success" style="flex: 2; padding: 0.875rem; font-size: 1rem; font-weight: 600;">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <circle cx="9" cy="21" r="1"></circle>
            <circle cx="20" cy="21" r="1"></circle>
            <path d="M1 1h4l2.68 13.39a2 2 0 0 0 2 1.61h9.72a2 2 0 0 0 2-1.61L23 6H6"></path>
          </svg>
          Ajouter au panier
        </button>
      </div>
    </div>
  </div>
  </div>

  <!-- MODAL INVOICE INFO (Résumé facture avant validation) -->
  <div id="invoice-info-modal" class="modal">
  <div class="modal-content" style="max-width: 500px; padding: 0;">
    <div class="modal-header">
      <h3>
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="vertical-align: middle; margin-right: 8px;">
          <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
          <polyline points="14 2 14 8 20 8"></polyline>
          <line x1="16" y1="13" x2="8" y2="13"></line>
          <line x1="16" y1="17" x2="8" y2="17"></line>
          <polyline points="10 9 9 9 8 9"></polyline>
        </svg>
        Informations Facture
      </h3>
      <button class="close-modal" onclick="closeInvoiceInfoModal()">&times;</button>
    </div>
    <div style="padding: 1.5rem;">
      <?php if (isset($_SESSION['role']) && in_array($_SESSION['role'], ['admin', 'super_admin'], true)): ?>
        <!-- Type et Référence Document -->
        <div style="display: grid; grid-template-columns: 80px 1fr; gap: 12px; margin-bottom: 0.75rem; align-items: flex-end;">
          <div>
            <label for="modal-invoice-type" style="font-size: 0.7rem; font-weight: 600; color: #64748b; display: block; margin-bottom: 4px;">TYPE</label>
            <select id="modal-invoice-type" class="client-number-input" style="width: 100%; padding: 6px 8px; font-size: 0.8rem;">
              <option value="FV">FV</option>
              <option value="EV">EV</option>
              <option value="FT">FT</option>
              <option value="FA">FA</option>
              <option value="EA">EA</option>
              <option value="ET">ET</option>
            </select>
          </div>
          <div>
            <label style="font-size: 0.7rem; font-weight: 600; color: #64748b; display: block; margin-bottom: 4px;">RÉF DOCUMENT</label>
            <div style="display: flex; align-items: center; justify-content: space-between; gap: 6px;">
              <input type="text" id="modal-invoice-ref" class="client-number-input" placeholder="Réf..." style="width: 100%;" oninput="syncRefDocsCount()">
              <button id="add-ref-doc-btn" type="button" onclick="addModalRefDocLine()" style="background: #0B5E88; color: #fff; border: none; border-radius: 6px; width: 24px; height: 24px; display: flex; align-items: center; justify-content: center; cursor: pointer; font-size: 1rem; line-height: 1;">+</button>
            </div>
            <div id="modal-ref-docs-list" style="display: flex; flex-direction: column; gap: 0.5rem; margin-top: 0.5rem;">
              <!-- additional reference document lines will be inserted here -->
            </div>
            <input type="hidden" id="modal-ref-docs-count" value="0">
          </div>
        </div>
        <!-- Ref Facture et Exonération -->
        <div style="display: grid; grid-template-columns: 1fr 80px; gap: 12px; margin-bottom: 1rem; align-items: flex-end;">
          <div>
            <label for="modal-invoice-num" style="font-size: 0.7rem; font-weight: 600; color: #64748b; display: block; margin-bottom: 4px;">REF FACTURE</label>
            <input type="text" id="modal-invoice-num" class="client-number-input" placeholder="N° facture..." style="width: 100%;">
          </div>
          <div>
            <label for="modal-exoneration" style="font-size: 0.7rem; font-weight: 600; color: #64748b; display: block; margin-bottom: 4px;"></label>
            <select id="modal-exoneration" class="client-number-input" style="width: 100%; padding: 6px 4px; font-size: 0.75rem;">
              <option value="RAM">RAM</option>
              <option value="RRR">RRR</option>
              <option value="RAN">RAN</option>
              <option value="COR">COR</option>
            </select>
          </div>
        </div>
      <?php endif; ?>

      <!-- Mode de Paiement -->
      <div style="background: linear-gradient(135deg, #f0fdf4 0%, #dcfce7 100%); border: 1px solid #86efac; border-radius: 12px; padding: 1rem; margin-bottom: 1rem;">
        <div style="font-size: 0.75rem; font-weight: 600; color: #166534; margin-bottom: 0.75rem; text-transform: uppercase; display: flex; align-items: center; justify-content: space-between; gap: 6px;">
          <span style="display: flex; align-items: center; gap: 6px;">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
              <rect x="1" y="4" width="22" height="16" rx="2" ry="2"></rect>
              <line x1="1" y1="10" x2="23" y2="10"></line>
            </svg>
            Mode de Paiement
          </span>
          <span style="display: flex; align-items: center; gap: 0.5rem;">
            <!-- Raccourci vers la calculatrice : le caissier peut convertir
                 le montant reçu (USD → Fc) sans perdre sa saisie. -->
            <button id="modal-calculator-btn" type="button" onclick="openCaisseCalculatrice()"
                    title="Ouvrir la calculatrice (taux DGI du jour)"
                    style="display: flex; align-items: center; gap: 4px; background: #fff; color: #0B5E88; border: 1px solid #86efac; border-radius: 6px; padding: 3px 8px; cursor: pointer; font-size: 0.7rem; font-weight: 700; text-transform: none;">
              <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <rect x="4" y="2" width="16" height="20" rx="2" ry="2"></rect>
                <line x1="8" y1="6" x2="16" y2="6"></line>
                <line x1="8" y1="10" x2="16" y2="10"></line>
                <line x1="8" y1="14" x2="16" y2="14"></line>
                <line x1="8" y1="18" x2="12" y2="18"></line>
              </svg>
              Calculatrice
            </button>
            <button id="add-payment-line-btn" type="button" onclick="addModalPaymentLine()" style="background: #0B5E88; color: #fff; border: none; border-radius: 6px; width: 24px; height: 24px; display: flex; align-items: center; justify-content: center; cursor: pointer; font-size: 1rem; line-height: 1;">+</button>
          </span>
        </div>
        <div id="modal-payments-list" style="display: flex; flex-direction: column; gap: 0.5rem;">
          <!-- payment lines will be inserted here -->
        </div>

        <!-- ── Fidélité : montants de référence du règlement ────────────
             Quand des points sont appliqués, le montant à encaisser est le
             NET À PAYER (TTC − remise). Le TTC reste le montant FACTURÉ
             (DGI) : il est barré, pas modifié.

             ⚠️ Ce bloc est masqué si aucun point n'est appliqué (le
                comportement d'origine : un seul montant, le TTC). -->
        <div id="modal-fidelite-totaux" style="display: none; margin-top: 0.75rem; padding: 0.6rem 0.75rem; background: #fffbeb; border: 1px solid #fcd34d; border-radius: 8px;">
          <div style="display: flex; align-items: baseline; justify-content: space-between; gap: 0.75rem;">
            <span style="font-size: 0.72rem; color: #92400e; font-weight: 600;">Total facturé (TTC)</span>
            <span id="modal-fidelite-ttc" style="font-size: 0.95rem; color: #b91c1c; text-decoration: line-through; text-decoration-thickness: 2px; font-weight: 700;"></span>
          </div>
          <div style="display: flex; align-items: baseline; justify-content: space-between; gap: 0.75rem; margin-top: 0.35rem; padding-top: 0.35rem; border-top: 1px solid #fcd34d;">
            <span style="font-size: 0.72rem; color: #92400e; font-weight: 700; text-transform: uppercase; letter-spacing: 1px;">NET À PAYER</span>
            <span id="modal-fidelite-net" style="font-size: 1.2rem; color: #0B5E88; font-weight: 800;"></span>
          </div>
        </div>

        <div id="modal-payment-summary" style="margin-top: 0.75rem; padding: 0.5rem; background: #fff; border-radius: 8px; text-align: center; font-weight: 600; display: none;">
          <span id="modal-payment-summary-label" style="color: #166534;"></span>
          <span id="modal-payment-summary-amount" style="color: #0B5E88; font-size: 1.1rem;"></span>
        </div>
        <input type="hidden" id="modal-payment-type" value="ESPECES">
      </div>

      <!-- Info Client avec recherche -->
      <div style="background: #fff; border: 1px solid #e2e8f0; border-radius: 10px; padding: 1rem; margin-bottom: 1rem;">
        <div style="font-size: 0.75rem; font-weight: 600; color: #64748b; margin-bottom: 0.75rem; text-transform: uppercase; display: flex; align-items: center; gap: 6px;">
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path>
            <circle cx="12" cy="7" r="4"></circle>
          </svg>
          Informations Client
          <div class="modal-client-actions" style="margin-left: auto; display: flex; gap: 6px;">
            <button type="button" class="btn btn-secondary btn-tiny" onclick="editClientFromModal()" style="padding: 4px 8px; font-size: 0.65rem;">
              <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"></path>
                <path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"></path>
              </svg>
              Modifier
            </button>
            <button type="button" class="btn btn-success btn-tiny" onclick="saveClientFromModal()" style="padding: 4px 8px; font-size: 0.65rem;">
              <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <line x1="12" y1="5" x2="12" y2="19"></line>
                <line x1="5" y1="12" x2="19" y2="12"></line>
              </svg>
              Nouveau
            </button>
          </div>
        </div>
        <!-- Recherche client -->
        <div style="margin-bottom: 8px;">
          <label for="modal-client-number" style="font-size: 0.7rem; color: #94a3b8; display: block; margin-bottom: 4px;">N° Téléphone</label>
          <div style="position: relative;">
            <input type="text" id="modal-client-number" class="client-number-input" placeholder="N° téléphone pour rechercher..." style="width: 100%; padding-right: 40px;" onkeypress="if(event.key==='Enter') searchClientFromModal()">
            <button type="button" onclick="searchClientFromModal()" style="position: absolute; right: 8px; top: 50%; transform: translateY(-50%); background: none; border: none; cursor: pointer; padding: 4px; color: #0B5E88;">
              <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <circle cx="11" cy="11" r="8"></circle>
                <line x1="21" y1="21" x2="16.65" y2="16.65"></line>
              </svg>
            </button>
          </div>
          <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 8px;">
            <div>
              <label for="modal-client-name" style="font-size: 0.7rem; color: #94a3b8; display: block; margin-bottom: 2px;">Nom</label>
              <input type="text" id="modal-client-name" class="client-number-input" placeholder="Nom du client" style="width: 100%;">
            </div>
            <div>
              <label for="modal-client-type" style="font-size: 0.7rem; color: #94a3b8; display: block; margin-bottom: 2px;">Type</label>
              <select id="modal-client-type" class="client-number-input" style="width: 100%;" onchange="updateClientTypeDisplay(this)">
                <option value="">Type client</option>
                <?php if (isset($clientTypes)): foreach ($clientTypes as $type): ?>
                    <option value="<?= $type['id'] ?>"><?= htmlspecialchars($type['code']) ?> - <?= htmlspecialchars($type['description'] ?? $type['nom'] ?? '') ?></option>
                <?php endforeach;
                endif; ?>
              </select>
            </div>
            <div style="grid-column: span 2;">
              <label for="modal-client-nif" style="font-size: 0.7rem; color: #94a3b8; display: block; margin-bottom: 2px;">NIF</label>
              <input type="text" id="modal-client-nif" class="client-number-input" placeholder="NIF client" style="width: 100%;">
            </div>
            <div style="grid-column: span 2;">
              <label for="modal-client-address" style="font-size: 0.7rem; color: #94a3b8; display: block; margin-bottom: 2px;">Adresse</label>
              <input type="text" id="modal-client-address" class="client-number-input" placeholder="Adresse du client" style="width: 100%;">
            </div>
          </div>
          <!-- Message de recherche -->
          <div id="modal-client-search-message" style="font-size: 0.7rem; margin-top: 6px; display: none;"></div>
        </div>

        <!-- ── Fidélité ────────────────────────────────────────────────
             La zone de fidélité n'apparaît qu'après avoir identifié un
             client (le solde est porté par la fiche client).

             ⚠️ Les points n'entrent PAS dans les montants de la facture :
                le TTC facturé reste inchangé. Les points sont un MODE DE
                RÈGLEMENT : le ticket affiche le TTC, puis la remise en
                points, puis le net à payer.
        -->
        <div id="modal-fidelite-section" style="display: none; margin-top: 12px; padding: 12px; background: linear-gradient(135deg, #fffbeb 0%, #fef3c7 100%); border: 1px solid #fcd34d; border-radius: 10px;">
          <div style="display: flex; align-items: center; justify-content: space-between; gap: 8px; margin-bottom: 8px;">
            <span style="font-size: 0.7rem; font-weight: 700; color: #92400e; text-transform: uppercase; letter-spacing: 0.03em;">Fidélité</span>
            <span id="modal-fidelite-solde" style="font-size: 0.75rem; font-weight: 700; color: #166534;"></span>
          </div>

          <div style="display: flex; gap: 8px; align-items: flex-end;">
            <div style="flex: 1;">
              <label for="modal-fidelite-choix" style="font-size: 0.7rem; color: #92400e; display: block; margin-bottom: 4px;">Utilisation</label>
              <select id="modal-fidelite-choix" class="client-number-input" style="width: 100%;" onchange="onFideliteChoixChange()">
                <option value="0">Aucun point</option>
                <option value="max">Utiliser le maximum</option>
                <option value="manuel">Nombre précis</option>
              </select>
            </div>
            <div id="modal-fidelite-manuel-wrap" style="display: none; width: 110px;">
              <label for="modal-fidelite-manuel" style="font-size: 0.7rem; color: #92400e; display: block; margin-bottom: 4px;">Points</label>
              <input type="number" id="modal-fidelite-manuel" class="client-number-input" min="0" step="1" value="0" style="width: 100%;" oninput="onFideliteChoixChange()">
            </div>
          </div>

          <div id="modal-fidelite-info" style="font-size: 0.7rem; margin-top: 8px; color: #78350f;"></div>
        </div>

        <!-- Boutons -->
        <div class="modal-actions" style="display: flex; gap: 0.75rem;">
          <button onclick="closeInvoiceInfoModal()" class="btn btn-secondary" style="flex: 1; padding: 0.875rem;">
            Retour
          </button>
          <button onclick="confirmInvoiceInfo()" class="btn btn-primary" style="flex: 2; padding: 0.875rem; font-size: 1rem; font-weight: 600;">
                      <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <polyline points="20 6 9 17 4 12"></polyline>
                      </svg>
                      Continuer vers Preview
                    </button>
                  </div>
                </div>
              </div>
            </div>
  </div>

  <!-- MODAL PICKER SÉJOUR (Sprint 5 — imputation d'un extra sur une chambre)
       Liste uniquement les séjours statut='en_cours' (cf. HotelExtrasController::enCours).
       Au clic sur un séjour : posCart.setCurrentSejour(sejour), fermeture du modal.
       IMPORTANT : ce modal est désormais sibling (frère) de invoice-info-modal
       et NON plus son enfant, pour qu'il s'ouvre indépendamment du modal
       "Valider facture". Auparavant imbriqué par erreur, il s'ouvrait
       uniquement quand invoice-info-modal s'ouvrait. -->
  <div id="sejour-picker-modal" class="modal">
    <div class="modal-content" style="max-width: 480px; padding: 0;">
      <div class="modal-header">
        <h3>
          <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="vertical-align: middle; margin-right: 8px;">
            <path d="M3 7v10a4 4 0 0 0 4 4h10a4 4 0 0 0 4-4V7"></path>
            <path d="M3 7l9-4 9 4"></path>
          </svg>
          Imputer sur un séjour
        </h3>
        <button class="close-modal" onclick="closeSejourPicker()" style="color: white;">&times;</button>
      </div>

      <div style="padding: 1.25rem;">
        <p style="font-size: 0.85rem; color: #475569; margin-bottom: 0.75rem;">
          Sélectionnez le séjour auquel imputer cette vente. Le client paiera au check-out.
          <br>
          <span style="font-size: 0.78rem; color: #94a3b8;">
            Les séjours déjà facturés n'apparaissent pas : leur note est close.
          </span>
        </p>

        <div id="sejour-picker-list" style="max-height: 360px; overflow-y: auto; display: flex; flex-direction: column; gap: 0.5rem;">
          <!-- Liste injectée par JS (openSejourPicker) -->
        </div>

        <div id="sejour-picker-empty" style="display: none; padding: 1.5rem; text-align: center; color: #94a3b8; font-size: 0.85rem;">
          Aucun séjour imputable actuellement.<br>
          <span style="font-size: 0.78rem;">
            Soit aucun séjour n'est en cours, soit tous les séjours en cours sont déjà facturés.
          </span>
        </div>

        <div id="sejour-picker-error" style="display: none; padding: 0.75rem; background: #fef2f2; border: 1px solid #fecaca; border-radius: 8px; color: #b91c1c; font-size: 0.8rem; margin-top: 0.5rem;"></div>

        <div style="display: flex; gap: 0.75rem; margin-top: 1rem;">
          <button onclick="closeSejourPicker()" class="btn btn-secondary" style="flex: 1; padding: 0.75rem;">
            Annuler
          </button>
        </div>
      </div>
    </div>
  </div>

  <!-- MODAL BROUILLONS (sauvegarde / reprise du panier)
       sibling de invoice-info-modal et de sejour-picker-modal : il s'ouvre
       indépendamment. La liste est injectée par JS (openBrouillonModal).
       cf. docs/PLAN_BROUILLONS_CAISSE.md -->
  <div id="brouillon-modal" class="modal">
    <div class="modal-content" style="max-width: 560px; padding: 0;">
      <div class="modal-header">
        <h3>
          <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="vertical-align: middle; margin-right: 8px;">
            <path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"></path>
            <polyline points="17 21 17 13 7 13 7 21"></polyline>
            <polyline points="7 3 7 8 15 8"></polyline>
          </svg>
          Brouillons de panier
        </h3>
        <button class="close-modal" onclick="closeBrouillonModal()" style="color: white;">&times;</button>
      </div>

      <div style="padding: 1.25rem;">
        <!-- ── Zone « enregistrer le panier courant » ────────────── -->
        <div style="background: var(--surface, #fff); border: 1px solid var(--border, #e2e8f0); border-radius: 10px; padding: 0.85rem; margin-bottom: 1rem;">
          <label for="brouillon-libelle" style="display: block; font-size: 0.72rem; font-weight: 600; color: var(--muted, #64748b); margin-bottom: 4px;">
            Enregistrer le panier actuel
          </label>
          <div style="display: flex; gap: 0.5rem;">
            <input type="text" id="brouillon-libelle" class="client-number-input" style="flex: 1;" placeholder="Libellé (ex. Coca x3 + Pain) — vide = auto" maxlength="120">
            <button type="button" class="btn btn-primary" onclick="saveBrouillon()" id="btn-save-brouillon">
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"></path>
                <polyline points="17 21 17 13 7 13 7 21"></polyline>
                <polyline points="7 3 7 8 15 8"></polyline>
              </svg>
              Enregistrer
            </button>
          </div>
          <div id="brouillon-save-error" style="display: none; font-size: 0.75rem; color: #b91c1c; margin-top: 6px;"></div>
        </div>

        <!-- ── Liste des brouillons existants ───────────────────── -->
        <div style="display:flex;align-items:center;justify-content:space-between;gap:0.75rem;margin-bottom:0.4rem;flex-wrap:wrap;">
          <div style="font-size:0.72rem;font-weight:600;color:var(--muted,#64748b);">
            Paniers enregistrés
          </div>
          <!-- ⚠️ FILTRE DE PÉRIODE : par défaut, seuls les brouillons des
               2 DERNIERS JOURS sont listés. Un caissier retrouve son
               panier du jour ou de la veille ; les vieux brouillons
               (la purge automatique ne passe qu'à 30 jours) resteraient
               sinon hors de vue.

               Le filtre est appliqué CÔTÉ SERVEUR (`?depuis_jours=`) :
               filtrer dans le navigateur tronquerait la liste sans
               prévenir, et le total affiché mentirait.

               `0` = tous les brouillons (sans filtre). -->
          <div style="display:flex;align-items:center;gap:0.5rem;">
            <label for="brouillon-periode" style="font-size:0.72rem;color:var(--muted,#64748b);">
              Afficher
            </label>
            <select id="brouillon-periode"
                    style="padding:0.3rem 0.5rem;font-size:0.75rem;border:1px solid var(--border,#e2e8f0);border-radius:6px;background:var(--card,#fff);color:var(--foreground,#1a1a2e);">
              <option value="0">tous</option>
              <option value="1">aujourd'hui</option>
              <option value="2" selected>2 derniers jours</option>
              <option value="7">7 derniers jours</option>
              <option value="30">30 derniers jours</option>
            </select>
            <span id="brouillon-compteur" style="font-size:0.72rem;color:var(--muted,#64748b);"></span>
          </div>
        </div>
        <div id="brouillon-list" style="max-height: 320px; overflow-y: auto; display: flex; flex-direction: column; gap: 0.5rem;">
          <!-- Liste injectée par JS (openBrouillonModal) -->
        </div>

        <div id="brouillon-empty" style="display: none; padding: 1.5rem; text-align: center; color: #94a3b8; font-size: 0.85rem;">
          Aucun brouillon enregistré.
          <br>
          <span style="font-size: 0.78rem;">Enregistrez le panier actuel pour le retrouver plus tard.</span>
        </div>

        <div id="brouillon-error" style="display: none; padding: 0.75rem; background: #fef2f2; border: 1px solid #fecaca; border-radius: 8px; color: #b91c1c; font-size: 0.8rem; margin-top: 0.75rem;"></div>

        <div style="display: flex; gap: 0.75rem; margin-top: 1rem;">
          <button onclick="closeBrouillonModal()" class="btn btn-secondary" style="flex: 1; padding: 0.75rem;">
            Fermer
          </button>
        </div>
      </div>
    </div>
  </div>

  <!-- MODAL SCANNER (EN DEHORS de invoice-info-modal) -->
  <div id="scanner-modal" class="scanner-modal">
  <div class="scanner-modal-content">
    <div class="scanner-modal-header">
      <h3> Scanner Code-barres</h3>
      <button class="scanner-close-btn" onclick="closeScannerModal()">
        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
          <line x1="18" y1="6" x2="6" y2="18"></line>
          <line x1="6" y1="6" x2="18" y2="18"></line>
        </svg>
      </button>
    </div>

    <!-- État de chargement -->
    <div id="scanner-loading" class="scanner-status loading">
      <div class="scanner-spinner"></div>
      <span>Recherche du produit...</span>
    </div>

    <!-- Résultat -->
    <div id="scanner-result" class="scanner-status"></div>

    <!-- Info produit -->
    <div id="scanner-product" class="scanner-product-info">
      <div class="scanner-product-name" id="scanned-name">-</div>
      <div class="scanner-product-price" id="scanned-price">-</div>
    </div>

    <!-- Zone de scan -->
    <div id="scanner-reader"></div>

    <!-- Actions -->
    <div class="scanner-actions">
      <button id="scanner-cancel-btn" class="btn btn-secondary" style="width: 100%;" onclick="closeScannerModal()">Fermer</button>
      <button id="scanner-rescan-btn" class="scanner-btn-rescan" onclick="restartScanner()" style="display:none;">Scanner à nouveau</button>
    </div>
  </div>
  </div>

  <!-- MODAL CALCULATRICE (aide à l'encaissement : conversion au taux DGI
       du jour par rapport au total du panier).
       Partial autonome — chargé UNIQUEMENT sur la page /caisse.
       cf. docs/CALCULATRICE_CAISSE.md -->
  <?php require_once __DIR__ . '/partials/caisse-calculatrice.php'; ?>

  <!-- Scripts de la calculatrice (chargés ici, sur /caisse uniquement).
       ⚠️ Le NOYAU doit précéder l'INTERFACE : celle-ci lit
       `window.CaisseCalculatriceCore` au chargement. -->
  <script src="/assets/js/caisse-calculatrice-core.js?v=1.0.0"></script>
  <script src="/assets/js/caisse-calculatrice.js?v=1.0.3"></script>