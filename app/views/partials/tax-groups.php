<?php
/**
 * Injection de la nomenclature FACNO des groupes de taxation.
 *
 * SOURCE UNIQUE : `App\Core\TaxGroups` (serveur) → `window.TAX_GROUPS` (JS).
 *
 * Avant la FACNO v2.0, la même liste de groupes vivait en dur dans 7 fichiers
 * (app.js ×2, hotel-facturation.js, recharges.js, facture.php,
 * facture-ticket.php, DgiReportService). Une évolution fiscale devait être
 * répliquée à la main partout, et un oubli était SILENCIEUX : une ligne en Q,
 * R ou S n'apparaissait dans aucune ventilation de facture.
 *
 * Ce partial est inclus par `layout/header.php` (pages authentifiées) et par
 * `layout/header-minimal.php` (page publique `/facture?ref=`) : ce sont les
 * deux seuls points d'entrée des scripts qui consomment la nomenclature.
 *
 * ⚠️ Ne PAS mettre de repli en dur dans le JS : une liste absente doit se voir
 *    (erreur console), pas se dégrader silencieusement en une taxonomie périmée.
 */
?>
<script>
    // Nomenclature FACNO des groupes de taxation (v2.0, octobre 2026).
    // Source unique côté serveur : App\Core\TaxGroups.
    window.TAX_GROUPS = <?= json_encode(
        \App\Core\TaxGroups::forFront(),
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    ) ?>;
</script>
<script src="/assets/js/tax-groups.js?v=1"></script>
