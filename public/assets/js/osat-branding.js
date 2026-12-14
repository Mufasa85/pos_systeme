/**
 * osat-branding.js — éléments de marque OSAT pour les documents imprimés.
 *
 * La mention « Powered By Osat » figure au pied de TOUS les documents
 * imprimés par le POS (ticket de caisse, facture, proforma DGI, facture A4,
 * reçu de séjour, recharges). Elle est suivie du numéro de support OSAT.
 *
 * ⚠️ SOURCE UNIQUE DE VÉRITÉ : le numéro est défini dans
 *    `config/config.php` (constante `OSAT_SUPPORT_PHONE`) et injecté dans la
 *    page par `layout/header.php` et `layout/header-minimal.php` sous
 *    `window.OSAT_SUPPORT_PHONE`.
 *    Ne JAMAIS le recopier en dur ici ni dans un autre script : le changer
 *    dans `config/config.php` le change partout.
 *
 * Chargé par les deux layouts (header.php / header-minimal.php), donc
 * disponible AVANT app.js, recharges.js, paper-type.js, hotel-facturation.js
 * et hotel-recu.js — tous chargés après le header.
 */
(function (global) {
    'use strict';

    /**
     * Numéro de support OSAT, brut (non échappé).
     * @returns {string}
     */
    function supportPhone() {
        return String(global.OSAT_SUPPORT_PHONE || '').trim();
    }

    /**
     * Échappement HTML (le numéro provient d'une constante de config, mais
     * il est injecté dans des chaînes HTML construites en JS).
     * @param {string} value
     * @returns {string}
     */
    function escapeHtml(value) {
        return String(value == null ? '' : value)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    /**
     * Numéro de support OSAT, échappé pour un contexte HTML.
     * @returns {string}
     */
    function supportPhoneHtml() {
        return escapeHtml(supportPhone());
    }

    global.OsatBranding = {
        supportPhone: supportPhone,
        supportPhoneHtml: supportPhoneHtml,
        escapeHtml: escapeHtml,
    };
})(window);
