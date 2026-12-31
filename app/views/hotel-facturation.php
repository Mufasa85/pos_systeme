<?php

/**
 * Page Hôtel > Facturation.
 *
 * Affiche le récap complet d'un séjour (nuits + extras + acomptes) et permet
 * d'émettre la facture officielle (régime TVA type B hôtellerie).
 *
 * URL : /hotel/facturation?sejour_id=X
 *
 * Modes :
 *  - séjour sélectionné via query param : on charge preview() et on affiche
 *    les blocs + bouton "Émettre la facture"
 *  - séjour non sélectionné : sélecteur de séjour (chambres + nom guest + dates)
 *
 * Permissions : manager + réceptionniste pour émettre ; gouvernante en lecture seule.
 *
 * ⚠️ Le design system de cette page vit dans
 *    `public/assets/css/hotel-facturation.css` (scopé sur
 *    `#page-hotel-facturation`) — comme `fidelite.css` pour /fidelite.
 *    `styles.css` et `mobile-caisse.css` sont PARTAGÉS : on n'y touche pas.
 */
$page = 'hotel-facturation';
?>
<link rel="stylesheet" href="/assets/css/hotel-facturation.css?v=1.0.0">

<div id="page-hotel-facturation" class="page active">

  <div class="page-header hft-head">
    <div>
      <h2 class="hft-title">
        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
          <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
          <polyline points="14 2 14 8 20 8"></polyline>
          <line x1="16" y1="13" x2="8" y2="13"></line>
          <line x1="16" y1="17" x2="8" y2="17"></line>
          <line x1="10" y1="9" x2="8" y2="9"></line>
        </svg>
        Facturation hôtel
      </h2>
      <p class="hft-sub">Facture officielle du séjour — régime TVA type B (non collectée).</p>
    </div>
    <a href="/hotel/reception" class="hft-btn hft-btn--ghost hft-btn--sm hft-back-link">
      <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
        <polyline points="15 18 9 12 15 6"></polyline>
      </svg>
      Retour à la réception
    </a>
  </div>

  <div id="hotel-ft-alert-page" class="hft-banner" style="display:none;"></div>

  <!-- Sélecteur de séjour -->
  <div id="hotel-ft-sejours-picker" class="hft-picker">
    <label class="hft-picker-label" for="hotel-ft-sejour-search">Rechercher le séjour à facturer</label>
    <input type="text" id="hotel-ft-sejour-search" class="hft-input" placeholder="N° de chambre, nom du client ou dates…" autocomplete="off">
    <div id="hotel-ft-sejour-results" class="hft-results"></div>
  </div>

  <!-- Bloc de facturation (chargé quand sejour_id présent) -->
  <div id="hotel-ft-bloc" style="display:none;"></div>

  <!-- Modal Informations Facture — pattern identique à /caisse et /recharges.
       Pré-rempli avec les infos du guest. Voir openHotelInvoiceInfoModal(). -->
  <div id="invoice-info-modal" class="modal">
    <div class="modal-content hft-modal">
      <div class="modal-header">
        <h3>
          <svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
            <polyline points="14 2 14 8 20 8"></polyline>
          </svg>
          Informations facture
        </h3>
        <button class="close-modal" type="button" onclick="closeHotelInvoiceInfoModal()" aria-label="Fermer">&times;</button>
      </div>

      <div class="hft-modal-body">
        <!-- Type de facture + référence document -->
        <div class="hft-section">
          <div class="hft-grid2">
            <div class="hft-field">
              <label for="modal-invoice-type">Type</label>
              <select id="modal-invoice-type" class="hft-input client-number-input">
                <option value="FV">FV</option>
                <option value="EV">EV</option>
                <option value="FT">FT</option>
                <option value="FA">FA</option>
                <option value="EA">EA</option>
                <option value="ET">ET</option>
              </select>
            </div>
            <div class="hft-field">
              <label for="modal-invoice-ref">Réf. document</label>
              <div class="hft-inline-add">
                <input type="text" id="modal-invoice-ref" class="hft-input client-number-input" placeholder="Référence…" oninput="syncHotelRefDocsCount()">
                <button id="add-ref-doc-btn" type="button" class="hft-icon-btn" onclick="addHotelRefDocLine()" aria-label="Ajouter une référence document">+</button>
              </div>
              <div id="modal-ref-docs-list" class="hft-list"></div>
              <input type="hidden" id="modal-ref-docs-count" value="1">
            </div>
          </div>
        </div>

        <!-- Réf facture + exonération -->
        <div class="hft-section">
          <div class="hft-grid2 is-wide-first">
            <div class="hft-field">
              <label for="modal-invoice-num">Réf. facture</label>
              <input type="text" id="modal-invoice-num" class="hft-input client-number-input" placeholder="Optionnel">
            </div>
            <div class="hft-field">
              <label for="modal-exoneration">Exonération</label>
              <select id="modal-exoneration" class="hft-input client-number-input">
                <option value="">—</option>
                <option value="RAM">RAM — Avoir suite reprise</option>
                <option value="RRR">RRR — Remise, ristourne, rabais</option>
                <option value="RAN">RAN — Annulation</option>
                <option value="COR">COR — Correction</option>
              </select>
            </div>
          </div>
        </div>

        <!-- Extras manuels ajoutés au séjour -->
        <div class="hft-section">
          <div class="hft-section-head">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
              <line x1="12" y1="5" x2="12" y2="19"></line>
              <line x1="5" y1="12" x2="19" y2="12"></line>
            </svg>
            Extras manuels du séjour
          </div>
          <div id="hotel-ft-preview-extras"></div>
        </div>

        <!-- Mode de paiement (multi-lignes — pattern /caisse) -->
        <div class="hft-section">
          <div class="hft-pay-panel">
            <div class="hft-section-head">
              <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <rect x="1" y="4" width="22" height="16" rx="2" ry="2"></rect>
                <line x1="1" y1="10" x2="23" y2="10"></line>
              </svg>
              Mode de paiement (encaissement final)
              <button id="add-payment-line-btn" type="button" class="hft-icon-btn" style="margin-left:auto;" onclick="addHotelModalPaymentLine()" aria-label="Ajouter un mode de paiement">+</button>
            </div>
            <div id="modal-payments-list"></div>
            <div id="modal-payment-summary" class="hft-pay-summary" style="display:none;">
              <span id="modal-payment-summary-label"></span>
              <span id="modal-payment-summary-amount"></span>
            </div>
            <input type="hidden" id="modal-payment-type" value="ESPECES">
          </div>
        </div>

        <!-- Info Client (pré-rempli par JS depuis previewData.sejour.guest) -->
        <div class="hft-section">
          <div class="hft-client-panel">
            <div class="hft-section-head">
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path>
                <circle cx="12" cy="7" r="4"></circle>
              </svg>
              Informations client
            </div>
            <div class="hft-client-grid">
              <div class="hft-field">
                <label for="modal-client-name">Nom complet</label>
                <input type="text" id="modal-client-name" class="hft-input client-number-input" placeholder="Nom du client">
              </div>
              <div class="hft-field">
                <label for="modal-client-number">Téléphone</label>
                <input type="text" id="modal-client-number" class="hft-input client-number-input" placeholder="08xxxxxxxx" maxlength="10">
              </div>
              <div class="hft-field">
                <label for="modal-client-type">Type client</label>
                <select id="modal-client-type" class="hft-input client-number-input">
                  <option value="">Type client</option>
                </select>
              </div>
              <div class="hft-field">
                <label for="modal-client-nif">NIF</label>
                <input type="text" id="modal-client-nif" class="hft-input client-number-input" placeholder="NIF (optionnel si PP)">
              </div>
              <div class="hft-field" style="grid-column:1 / -1;">
                <label for="modal-client-address">Adresse</label>
                <input type="text" id="modal-client-address" class="hft-input client-number-input" placeholder="Obligatoire si PM / PL / PC / AO">
              </div>
            </div>
            <input type="hidden" id="modal-checkout" value="0">
          </div>
        </div>

        <!-- Message d'erreur -->
        <div id="modal-invoice-error" class="hft-banner is-warn" style="display:none;"></div>
      </div>

      <div class="modal-actions">
        <button type="button" class="hft-btn hft-btn--ghost" onclick="closeHotelInvoiceInfoModal()">Annuler</button>
        <button type="button" class="hft-btn hft-btn--primary" onclick="confirmHotelInvoiceInfo()">
          <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <polyline points="20 6 9 17 4 12"></polyline>
          </svg>
          Prévisualiser la facture
        </button>
      </div>
    </div>
  </div>

  <!-- Loader overlay pendant la validation DGI -->
  <div id="hotel-ft-overlay-loader" style="display:none;position:fixed;inset:0;z-index:9999;background:rgba(15,23,42,.55);align-items:center;justify-content:center;">
    <div style="background:var(--card);padding:26px 38px;border-radius:14px;text-align:center;box-shadow:var(--shadow-lg);">
      <div style="width:38px;height:38px;border:3px solid var(--border);border-top-color:var(--primary);border-radius:50%;animation:spin 1s linear infinite;margin:0 auto 14px;"></div>
      <div style="color:var(--foreground);font-weight:600;font-size:.9rem;">Validation DGI…</div>
    </div>
  </div>

  <!-- Bloc "Nouvelle facture (autre séjour)" injecté dans #receipt-modal-actions -->
  <div id="hotel-ft-receipt-extra-actions" style="display:none;">
    <button id="hotel-ft-reset-btn" class="btn btn-ghost" type="button" style="margin-right:8px;">
      <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="vertical-align:middle;">
        <polyline points="1 4 1 10 7 10"></polyline>
        <path d="M3.51 15a9 9 0 1 0 2.13-9.36L1 10"></path>
      </svg>
      Nouvelle facture (autre séjour)
    </button>
  </div>

</div>

<!-- ================================================================== -->
<!-- Zone d'injection des modals preview & receipt — on RÉUTILISE les modals -->
<!-- globaux du footer.php (#preview-modal et #receipt-modal) exactement -->
<!-- comme le fait recharges.js (#preview-modal / #receipt-modal).        -->
<!-- Le contenu est injecté via JS dans #preview-content et #receipt-content. -->
<!-- ================================================================== -->

<script src="/assets/js/hotel-facturation.js?v=13999"></script>