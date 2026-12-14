<!-- Facture Ticket Page - Style like showPreview -->
<?php
// Identifiants pour fetch DGI
$invoiceNumber = $sale['numero_facture'] ?? '';
$storeIsf     = $storeInfo['isf'] ?? '';
$isServiceBill = !empty($sale['service']) && ($sale['service'] === 'EAU' || $sale['service'] === 'ELECTRICITE');
$isDgiRegistered = !empty($sale['counters']) || !empty($sale['codeDEFDGI']) || !empty($sale['nim']);
$localQrData  = $sale['qrCode'] ?? '';
// Statut d'homologation DGI du magasin : masque le Total TVA et le bloc ISF
// dans le rendu de repli local (utilisé uniquement si l'API DGI est
// indisponible), comme pour la version enrichie côté /historique.
$isHomologueeLocal = !empty($storeInfo['homologation']);

// ── Taux de change ──────────────────────────────────────────────
// ⚠️ Page PUBLIQUE : l'etat du taux est resolu COTE SERVEUR
//    (cf. InvoiceController::tauxChange) et passe ici. En mode
//    super_admin, `show_on_invoice` vaut false : les lignes
//    « TAUX DU JOUR » et « Equivalent en USD » ne doivent pas figurer
//    sur un document de facturation (le taux n'est pas officiel).
$tauxChangeRate = (float)($tauxChange['rate'] ?? 0);
$tauxAffiche   = (bool)($tauxChange['show_on_invoice'] ?? true);
?>

<!-- Actions bar - will be hidden during print -->
<div class="no-print"
    style="width: 100%; padding: 1rem; display: flex; justify-content: space-between; align-items: center; max-width: 420px; margin: 0 auto;">
    <h2 style="margin: 0; font-size: 1.125rem; color: #333;">Ticket de caisse</h2>
    <div style="display: flex; gap: 0.5rem; align-items: center;">
        <span id="ticket-loading-badge" style="display:none; font-size:11px; color:#666; align-items:center; gap:6px;">
            <span class="spinner" style="display:inline-block; width:10px; height:10px; border:2px solid #0b5e88; border-top-color:transparent; border-radius:50%; animation: ticket-spin 0.8s linear infinite;"></span>
            Chargement DGI...
        </span>
        <button onclick="window.print()" class="btn btn-primary"
            style="display: inline-flex; align-items: center; gap: 0.375rem;">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <polyline points="6 9 6 2 18 2 18 9"></polyline>
                <path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"></path>
                <rect x="6" y="14" width="12" height="8"></rect>
            </svg>
            Imprimer
        </button>
    </div>
</div>

<style>
    @keyframes ticket-spin {
        to {
            transform: rotate(360deg);
        }
    }
</style>

<!-- Receipt container - sera remplace par la version DGI si disponible -->
<div id="receipt-container"
    data-invoice-number="<?= htmlspecialchars($invoiceNumber) ?>"
    data-store-isf="<?= htmlspecialchars($storeIsf) ?>"
    data-dgi-registered="<?= $isDgiRegistered ? '1' : '0' ?>"
    data-is-service="<?= $isServiceBill ? '1' : '0' ?>">

    <!-- On tente TOUJOURS de recuperer la version enrichie depuis l'API DGI,
         y compris pour les factures generees lorsque le magasin n'etait pas
         homologue (store_homologation = 0) : elles sont bien enregistrees
         cote DGI (seul l'affichage TVA/ISF differe, gere dans renderProforma). -->
    <div id="ticket-loading" style="text-align: center; padding: 40px;">
        <div class="spinner"></div>
        <p style="margin-top: 1rem;">Chargement des donnees DGI...</p>
    </div>
    <div id="ticket-dgi-content"></div>

    <?php
    // Repli local : affiche uniquement si l'API DGI est indisponible
    // (facture non retrouvee, erreur reseau, etc.).
    $vendeur = $sale['nom_vendeur'] ?? 'N/A';
    $clientNom = $sale['client_nom'] ?? $sale['nom_client'] ?? '';
    $clientNumero = $sale['client_numero'] ?? '';
    $clientType = $sale['client_type_code'] ?? $sale['client_type'] ?? '';
    $clientNif = $sale['client_nif'] ?? '';
    ?>
    <div id="ticket-local-fallback" style="display:none;">
        <div class="receipt" id="receipt-ticket">
            <div class="receipt-header">
                <div style="text-align: center; font-weight: 800; font-size: 24px; color: #000; margin-bottom: 10px; border-bottom: 2px solid #000; padding-bottom: 5px;">DUPLICATA</div>
                <?php if (!empty($storeInfo['logo'])): ?>
                    <img src="<?= htmlspecialchars($storeInfo['logo']) ?>" class="receipt-logo" alt="Logo">
                <?php endif; ?>
                <div class="store-name"><?= htmlspecialchars($storeInfo['name'] ?? 'SuperMarche Express') ?></div>
                <div class="store-info">
                    <div><strong>Point de vente :</strong> <?= htmlspecialchars($storeInfo['pdv'] ?? '') ?></div>
                    <div><?= htmlspecialchars($storeInfo['address'] ?? '') ?></div>
                    <div>Tel: <?= htmlspecialchars($storeInfo['phone'] ?? '') ?></div>
                    <?php if (!empty($storeInfo['email'])): ?>
                        <div>Email: <?= htmlspecialchars($storeInfo['email']) ?></div>
                    <?php endif; ?>
                    <div>ID Nat: <?= htmlspecialchars($storeInfo['ice'] ?? '') ?></div>
                    <?php if (!empty($storeInfo['rccm'])): ?>
                        <div>RCCM: <?= htmlspecialchars($storeInfo['rccm']) ?></div>
                    <?php endif; ?>
                    <?php if (!empty($storeInfo['isf'])): ?>
                        <div>Numero Impot: <?= htmlspecialchars($storeInfo['isf']) ?></div>
                    <?php endif; ?>
                    <?php if (!empty($storeInfo['nid'])): ?>
                        <div>NID: <?= htmlspecialchars($storeInfo['nid']) ?></div>
                    <?php endif; ?>
                </div>
                <div style="border-top: 1px dashed #ccc; margin-top: 6px; padding-top: 6px; text-align: left; font-size: 15px; line-height: 1.5;">
                    <div style="display: flex; justify-content: space-between; gap: 10px;">
                        <span><strong>Vendeur:</strong></span>
                        <span><?= htmlspecialchars($vendeur) ?></span>
                    </div>
                    <?php if ($clientNom): ?>
                        <div style="display: flex; justify-content: space-between; gap: 10px;">
                            <span><strong>Client:</strong></span>
                            <span><?= htmlspecialchars($clientNom) ?></span>
                        </div>
                    <?php endif; ?>
                    <?php if ($clientNumero): ?>
                        <div style="display: flex; justify-content: space-between; gap: 10px;">
                            <span><strong>Num:</strong></span>
                            <span><?= htmlspecialchars($clientNumero) ?></span>
                        </div>
                    <?php endif; ?>
                    <?php if ($clientType): ?>
                        <div style="display: flex; justify-content: space-between; gap: 10px;">
                            <span><strong>Type:</strong></span>
                            <span><?= htmlspecialchars($clientType) ?></span>
                        </div>
                    <?php endif; ?>
                    <?php if ($clientNif): ?>
                        <div style="display: flex; justify-content: space-between; gap: 10px;">
                            <span><strong>NIF:</strong></span>
                            <span><?= htmlspecialchars($clientNif) ?></span>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
            <div class="receipt-meta">
                <span><?= htmlspecialchars($sale['numero_facture'] ?? '') ?></span>
                <span><?= htmlspecialchars($sale['invoice_type'] ?? $sale['type_facture'] ?? 'FV') ?></span>
            </div>
            <div class="receipt-items receipt-items-grid">
                <?php foreach (($details ?? []) as $item):
                    $quantity = floatval($item['quantite']);
                    $unitPrice = floatval($item['prix']);
                    $taxRate = floatval($item['tax_rate'] ?? 0);
                    $specificTaxValue = floatval($item['taxe_specifique_value'] ?? 0);
                    $specificTaxType = $item['taxe_specifique_type'] ?? '%';
                    $specificTaxUnit = $specificTaxType === 'CDF' ? $specificTaxValue : ($unitPrice * ($specificTaxValue / 100));
                    $itemHT = $quantity * ($unitPrice + $specificTaxUnit);
                    $itemTax = $itemHT * ($taxRate / 100);
                    $itemTTC = $itemHT + $itemTax;
                    $taxLabel = !empty($item['tax_etiquette']) ? htmlspecialchars($item['tax_etiquette']) : ($taxRate > 0 ? 'TVA ' . $taxRate . '%' : 'Exonere');
                    $specificTaxLabel = $specificTaxValue > 0
                        ? ($specificTaxType === 'CDF'
                            ? ' <span style="color:#b45309;font-weight:700;">[TS]</span> ' . number_format($specificTaxValue, 2, '.', ' ') . ' Fc '
                            : ' <span style="color:#b45309;font-weight:700;">[TS]</span> ' . htmlspecialchars($specificTaxValue) . '% ')
                        : '';
                    $itemDiscount = (!empty($item['remise_value']) && floatval($item['remise_value']) > 0)
                        ? ($item['remise_type'] === 'CDF'
                            ? ' - ' . number_format(floatval($item['remise_value']), 2, '.', ' ') . ' remise'
                            : ' - ' . htmlspecialchars($item['remise_value']) . '% remise')
                        : '';
                    ?>
                    <div class="receipt-item">
                        <span class="item-name">
                            <?= htmlspecialchars($item['produit_nom'] ?? 'Produit') ?>
                            <span class="item-tax-badge"><?= $taxLabel ?></span>
                            <small style="color:var(--success);font-weight:600;"><?= $itemDiscount ?></small>
                            <small style="color:#b45309;font-weight:600;"><?= $specificTaxLabel ?></small>
                        </span>
                        <span class="item-qty"><?= $item['quantite'] ?> × <?= number_format(floatval($item['prix']), 2, '.', ' ') ?> Fc</span>
                        <span class="item-price"><?= number_format($itemHT, 2, '.', ' ') ?> Fc</span>
                    </div>
                <?php endforeach; ?>
            </div>
            <div class="receipt-totals">
                <div class="receipt-total-row">
                    <span>Sous-total HT:</span>
                    <span><?= number_format(floatval($sale['sous_total_ht'] ?? 0), 2, '.', '') ?> Fc</span>
                </div>
                <?php if ($isHomologueeLocal): ?>
                <div class="receipt-total-row">
                    <span>TVA:</span>
                    <span><?= number_format(floatval($sale['tva'] ?? 0), 2, '.', '') ?> Fc</span>
                </div>
                <?php endif; ?>
                <div class="receipt-total-row grand-total">
                    <span>TOTAL TTC:</span>
                    <span><?= number_format(floatval($sale['total'] ?? 0), 2, '.', '') ?> Fc</span>
                </div>
                <?php
                // ── Fidélité ──────────────────────────────────────────────
                // La remise en points est un MODE DE RÈGLEMENT : le TOTAL TTC
                // reste le montant facturé. On affiche la remise et le net
                // à payer À PART (cf. app/views/facture.php pour la version
                // A4/A5).
                $pointsUtilisesTicket = (int) ($sale['points_utilises'] ?? 0);
                $valeurPointsTicket = (float) ($sale['valeur_points_fc'] ?? 0);
                if ($pointsUtilisesTicket > 0 && $valeurPointsTicket > 0):
                    $netAPayerTicket = round(floatval($sale['total'] ?? 0) - $valeurPointsTicket, 2);
                    ?>
                    <div class="receipt-total-row" style="font-size: 11px; color: #166534;">
                        <span>Points fidélité (<?= $pointsUtilisesTicket ?> pts):</span>
                        <span>− <?= number_format($valeurPointsTicket, 2, '.', '') ?> Fc</span>
                    </div>
                    <div class="receipt-total-row" style="font-size: 12px; font-weight: bold; color: #0f172a;">
                        <span>NET À PAYER:</span>
                        <span><?= number_format($netAPayerTicket, 2, '.', '') ?> Fc</span>
                    </div>
                <?php endif; ?>
            </div>
            <div class="receipt-footer">
                <div id="ticket-qrcode" class="qrcode-container"></div>
                <div class="barcode" style="margin: 0.5rem 0;"><?= htmlspecialchars($sale['numero_facture'] ?? '') ?></div>
                <div class="thank-you">Merci de votre visite!</div>
                <p style="margin-top: 5px; color: #555; font-size: 9px; opacity: 0.7;">---Powered By Osat---</p>
                <p style="margin-top: 2px; color: #555; font-size: 9px; opacity: 0.7;"><?= \App\Core\Branding::supportPhoneHtml() ?></p>
            </div>
        </div>
        <?php if (!empty($localQrData)): ?>
            <script src="https://cdn.jsdelivr.net/npm/qr-code-styling@1.5.0/lib/qr-code-styling.js"></script>
            <script>
                document.addEventListener('DOMContentLoaded', function() {
                    var qr = new QRCodeStyling({
                        width: 140,
                        height: 140,
                        type: 'svg',
                        data: <?= json_encode($localQrData) ?>,
                        margin: 0,
                        dotsOptions: {
                            color: '#000000',
                            type: 'rounded'
                        },
                        backgroundOptions: {
                            color: '#ffffff'
                        },
                        cornersSquareOptions: {
                            type: 'extra-rounded'
                        }
                    });
                    var c = document.getElementById('ticket-qrcode');
                    if (c) qr.append(c);
                });
            </script>
        <?php endif; ?>
    </div>
</div>

<!-- QR Code Styling (librairie) -->
<script src="https://cdn.jsdelivr.net/npm/qr-code-styling@1.6.0-rc.1/lib/qr-code-styling.js"></script>

<!-- Script DGI : recupere la facture enregistree depuis l'API DGI et construit la proforma -->
<script>
    (function() {
        'use strict';

        var container = document.getElementById('receipt-container');
        if (!container) return;

        var invoiceNumber = container.getAttribute('data-invoice-number') || '';
        var storeIsf = container.getAttribute('data-store-isf') || '';
        var localQrData = <?= json_encode($localQrData) ?>;
        var storeLogoUrl = <?= json_encode($storeInfo['logo'] ?? '') ?>;

        // Repli local : affiche le rendu serveur (deja present, cache par
        // defaut) et masque le loader, utilise si l'API DGI est indisponible
        // ou si les identifiants necessaires manquent.
        function showLocalFallback() {
            var loading = document.getElementById('ticket-loading');
            if (loading) loading.style.display = 'none';
            var dgiContent = document.getElementById('ticket-dgi-content');
            if (dgiContent) dgiContent.style.display = 'none';
            var fallback = document.getElementById('ticket-local-fallback');
            if (fallback) fallback.style.display = '';
        }

        if (!invoiceNumber || !storeIsf) {
            showLocalFallback();
            return;
        }

        // ==================== Helpers ====================
        function esc(s) {
            if (s === null || s === undefined) return '';
            return String(s).replace(/&/g, '&').replace(/</g, '<').replace(/>/g, '>').replace(/"/g, '"').replace(/'/g, '&#039;');
        }

        function numToFr(n) {
            let sign = 1
            if (n === 0) return 'zéro';
            if (n < 0) {
                sign = -1
                n = n * sign
            }
            var u = ['', 'un', 'deux', 'trois', 'quatre', 'cinq', 'six', 'sept', 'huit', 'neuf', 'dix', 'onze', 'douze', 'treize', 'quatorze', 'quinze', 'seize', 'dix-sept', 'dix-huit', 'dix-neuf'];
            var t = ['', '', 'vingt', 'trente', 'quarante', 'cinquante', 'soixante', 'soixante', 'quatre-vingt', 'nonante'];
            var ip = Math.floor(n),
                dp = Math.round((n - ip) * 100);

            function tdw(x) {
                if (x === 0) return '';
                if (x < 20) return u[x];
                if (x < 100) {
                    var tn = Math.floor(x / 10),
                        un = x % 10;
                    if (tn === 7) {
                        var teen = 10 + un;
                        if (un === 1) return 'soixante-et-' + u[teen];
                        return 'soixante-' + u[teen];
                    }
                    if (tn === 8 && un === 0) return 'quatre-vingts';
                    if (un === 0) return t[tn];
                    return t[tn] + (un === 1 ? '-et-' : '-') + u[un];
                }
                var hu = Math.floor(x / 100),
                    re = x % 100;
                var lbl = ['', 'cent', 'deux cents', 'trois cents', 'quatre cents', 'cinq cents', 'six cents', 'sept cents', 'huit cents', 'neuf cents'];
                if (hu === 1) return re === 0 ? 'cent' : 'cent ' + tdw(re);
                return lbl[hu] + (re ? ' ' + tdw(re) : '');
            }

            function ch(x) {
                if (x === 0) return '';
                if (x < 1000) return tdw(x);
                if (x < 1000000) {
                    var k = Math.floor(x / 1000),
                        r = x % 1000;
                    if (k === 1) return r === 0 ? 'mille' : 'mille ' + tdw(r);
                    return tdw(k) + ' mille' + (r ? ' ' + tdw(r) : '');
                }
                var m = Math.floor(x / 1000000),
                    r = x % 1000000;
                return (m === 1 ? 'un million' : tdw(m) + ' millions') + (r ? ' ' + ch(r) : '');
            }
            var r = ch(ip);
            if (ip > 1) r += ' francs';
            else if (ip === 1) r += ' franc';
            if (dp > 0) r += ' ' + tdw(dp) + ' centimes';
            return r.charAt(0).toUpperCase() + r.slice(1);
        }

        function phoneFmt(p) {
            if (!p || p.length < 6) return p || '';
            return p.substring(0, 6) + '****';
        }

        function invoiceLabel(c) {
            var m = {
                'FV': 'Facture de Vente',
                'EV': "Fac de Vente à l'exportation",
                'FT': "Facture d'acompte",
                'FA': "Facture d'avoir",
                'EA': "Fac d'avoir à l'exportation",
                'ET': "Fac d'acompte à l'exportation"
            };
            return m[c] || c || 'Facture de Vente';
        }

        function clientLabel(c) {
            var m = {
                'PP': 'Personne Physique',
                'PM': 'Personne Morale',
                'PC': 'Personne Physique Commerçante',
                'PL': 'Profession Libérale',
                'AO': 'Ambassades et Organisations Internationales'
            };
            return m[c] || c || 'Type inconnu';
        }

        function exonerationLabel(c) {
            var m = {
                'RAM': 'Avoir suite reprise',
                'RRR': 'Remise,Ristourne,Rabais',
                'RAN': 'Annulation',
                'COR': 'Correction'
            };
            return m[c] || c || '';
        }

        function paymentTypeLabel(c) {
            var m = {
                'ESPECES': 'Espèces',
                'MOBILEMONEY': 'Mobile Money',
                'CARTEBANCAIRE': 'Carte Bancaire',
                'VIREMENT': 'Virement',
                'CREDIT': 'Crédit',
                'CHEQUES': 'Chèques',
                'AUTRE': 'Autres',
                
            };
            return m[c] || c || 'Paiement';
        }

        var TAX_CATS = [{
                key: 'haa',
                label: 'A',
                tax: 0,
                desc: 'EXONERE ET HORS CHAMP',
                ts: 'tsa'
            },
            {
                key: 'hab',
                label: 'B',
                tax: 16,
                desc: 'Taxable',
                ts: 'tsb'
            },
            {
                key: 'hac',
                label: 'C',
                tax: 5,
                desc: 'Taxable',
                ts: 'tsc'
            },
            {
                key: 'had',
                label: 'D',
                tax: 0,
                desc: 'Régimes dérogatoires TVA',
                ts: 'tsd'
            },
            {
                key: 'hae',
                label: 'E',
                tax: 0,
                desc: 'Exportation et opération assimilée',
                ts: 'tse'
            },
            {
                key: 'haf',
                label: 'F',
                tax: 16,
                desc: 'TVA marché public à financement ext.',
                ts: 'tsf'
            },
            {
                key: 'hag',
                label: 'G',
                tax: 5,
                desc: 'TVA marché public à financement ext.',
                ts: 'tsg'
            },
            {
                key: 'hah',
                label: 'H',
                tax: 0,
                desc: 'Consignation/déconsignation emballage',
                ts: 'tsh'
            },
            {
                key: 'hai',
                label: 'I',
                tax: 0,
                desc: 'Garantie et caution',
                ts: 'tsi'
            },
            {
                key: 'haj',
                label: 'J',
                tax: 0,
                desc: 'Débours',
                ts: 'tsj'
            },
            {
                key: 'hak',
                label: 'K',
                tax: 0,
                desc: 'Opérations par les non-assujettis',
                ts: 'tsk'
            },
            {
                key: 'hal',
                label: 'L',
                tax: 0,
                desc: 'Prélèvements sur les ventes',
                ts: 'tsl'
            },
            {
                key: 'ham',
                label: 'M',
                tax: 0,
                desc: 'Ventes réglementées TVA spécifique',
                ts: 'tsm'
            },
            {
                key: 'han',
                label: 'N',
                tax: 0,
                desc: 'TVA spécifique',
                ts: 'tsn'
            },
            {
                key: 'hao',
                label: 'O',
                tax: 1,
                desc: 'Taxable',
                ts: 'tso'
            },
            {
                key: 'hap',
                label: 'P',
                tax: 1,
                desc: 'TVA marché public à financement ext.',
                ts: 'tsp'
            }
        ];

        function parseHtTva(raw, tsRaw) {
            var ha = {},
                va = {},
                ts = {};
            try {
                if (tsRaw) {
                    ts = typeof tsRaw === 'string' ? JSON.parse(tsRaw) : tsRaw;
                }
            } catch (e) {}
            try {
                if (!raw) return {
                    ha: ha,
                    va: va,
                    ts: ts
                };
                var p = typeof raw === 'string' ? JSON.parse(raw) : raw;
                if (p && p.data) {
                    ha = p.data.ha || {};
                    va = p.data.va || {};
                    if (Object.keys(ts).length === 0) {
                        ts = p.data.ts || {};
                    }
                }
            } catch (e) {}
            return {
                ha: ha,
                va: va,
                ts: ts
            };
        }

        function taxBreakdownHtml(raw, tsRaw) {
            var x = parseHtTva(raw, tsRaw);
            var h = '';
            for (var i = 0; i < TAX_CATS.length; i++) {
                var cat = TAX_CATS[i];
                var ht = parseFloat(x.ha[cat.key]) || 0;
                var vat = parseFloat(x.va['va' + cat.key.slice(-1)]) || 0;
                var tsValue = parseFloat(x.ts[cat.ts]) || 0;
                if (Math.abs(ht) > 0 || Math.abs(vat) > 0 || Math.abs(tsValue) > 0) {
                    var htLabel = cat.tax === 0 ? 'TOTAL' : 'HT';
                    var taxRateText = cat.tax === 0 ? '' : (' ' + cat.tax + '%');
                    h += '<div class="receipt-total-row" style="font-size:11px; padding-left:10px;">' +
                        '<span>' + htLabel + '[' + cat.label + '] ' + cat.desc + taxRateText + ' :</span>' +
                        '<span>' + ht.toFixed(2) + ' Fc</span></div>';
                    if (Math.abs(tsValue) > 0) {
                        h += '<div class="receipt-total-row" style="font-size:11px; padding-left:10px; color:#666;">' +
                            '<span>TS[' + cat.label + '] ' + cat.desc + taxRateText + ' :</span>' +
                            '<span>' + tsValue.toFixed(2) + ' Fc</span></div>';
                    }
                    if (Math.abs(vat) > 0) {
                        h += '<div class="receipt-total-row" style="font-size:11px; padding-left:10px; color:#666;">' +
                            '<span>TVA[' + cat.label + '] ' + cat.desc + taxRateText + ' :</span>' +
                            '<span>' + vat.toFixed(2) + ' Fc</span></div>';
                    }
                }
            }
            return h;
        }

        function getTaxRateFromGroup(group) {
            if (!group) return 0;
            var g = String(group).toUpperCase();
            for (var i = 0; i < TAX_CATS.length; i++) {
                if (TAX_CATS[i].label === g) return TAX_CATS[i].tax;
            }
            return 0;
        }

        function getDiscountLabel(article) {
            var value = article.priceModification;
            if (value === null || value === undefined || value === '') {
                if (!article.remise_value || parseFloat(article.remise_value) <= 0) return '';
                if (article.remise_type === 'CDF') {
                    return ' - ' + parseFloat(article.remise_value).toFixed(2) + ' Fc ';
                }
                return ' - ' + article.remise_value + '% ';
            }
            var str = String(value).trim();
            if (str === '') return '';
            if (str.indexOf('%') !== -1) {
                return ' - ' + esc(str) + ' ';
            }
            var num = parseFloat(str);
            if (isNaN(num) || num <= 0) return '';
            return ' - ' + num.toFixed(2) + ' Fc ';
        }

        function getTaxSpecificLabel(article) {
            var value = article.taxSpecificValue;
            if (value === null || value === undefined || value === '') return '';
            var str = String(value).trim();
            if (str === '') return '';
            if (str.indexOf('%') !== -1) {
                return ' <span style="color:#b45309;font-weight:700;">[TS]</span> ' + esc(str) + ' ';
            }
            var num = parseFloat(str);
            if (isNaN(num) || num <= 0) return '';
            return ' <span style="color:#b45309;font-weight:700;">[TS]</span> ' + num.toFixed(2) + ' Fc ';
        }

        function getTaxSpecificUnit(article) {
            var amount = parseFloat(article.taxSpecificAmount);
            if (!isNaN(amount) && amount > 0) return amount;
            var value = article.taxSpecificValue;
            if (value === null || value === undefined || value === '') return 0;
            var str = String(value).trim();
            if (str === '') return 0;
            var price = parseFloat(article.price) || 0;
            if (str.indexOf('%') !== -1) {
                return price * (parseFloat(str) / 100);
            }
            return parseFloat(str) || 0;
        }

        // ==================== Render proforma ====================
        function renderProforma(info) {
            var articles = [];
           
            try {
                if (info.articles) {
                    if (typeof info.articles === 'string') articles = JSON.parse(info.articles);
                    else if (Array.isArray(info.articles)) articles = info.articles;
                }
            } catch (e) {}
            var totalTTC = parseFloat(info.total || 0);
            var tva = parseFloat(info.vtotal || 0);
            // ⚠️ Le taux vient de l'etat resolu COTE SERVEUR (pas d'un
            //    appel `/api/taux-change` : cette page est publique).
            var usdRate = <?= $tauxChangeRate > 0 ? $tauxChangeRate : 0 ?>;
            var invNum = info.invoice_number || invoiceNumber;

            var html = '';
            // Header
            html += '<div class="receipt" id="receipt-ticket">';
            html += '<div class="receipt-header">';
            html += '<div style="text-align:center; font-weight:800; font-size:24px; color:#000; margin-bottom:10px; border-bottom:2px solid #000; padding-bottom:5px;">DUPLICATA</div>';
            var logoUrl = info.store_logo || storeLogoUrl;
            if (logoUrl) html += '<img src="' + esc(logoUrl) + '" class="receipt-logo" alt="Logo">';
            html += '<div class="store-name">' + esc(info.store_name || (window.STORE_INFO && window.STORE_INFO.name) || '') + '</div>';
            html += '<div class="store-info">';
            html += '<div><strong>Point de vente :</strong> ' + esc(info.pdv || (window.STORE_INFO && window.STORE_INFO.pdv) || '') + '</div>';
            html += '<div>Addresse : ' + esc(info.store_address || (window.STORE_INFO && window.STORE_INFO.address) || '') + '</div>';
            html += '<div>Tel: ' + esc(info.store_phone || (window.STORE_INFO && window.STORE_INFO.phone) || '') + '</div>';
            if (info.store_email || (window.STORE_INFO && window.STORE_INFO.email)) html += '<div>Email: ' + esc(info.store_email || window.STORE_INFO.email) + '</div>';
            if (info.store_ice) html += '<div>ID Nat: ' + esc(info.store_ice) + '</div>';
            if (info.store_rccm) html += '<div>RCCM: ' + esc(info.store_rccm) + '</div>';
            if (info.store_isf) html += '<div>Numero Impot: ' + esc(info.store_isf) + '</div>';
            if (info.store_nid || (window.STORE_INFO && window.STORE_INFO.nid)) html += '<div>NID: ' + esc(info.store_nid || (window.STORE_INFO && window.STORE_INFO.nid)) + '</div>';
            html += '</div>';

            // Vendeur / Client
            var vendeur = info.sellerName || 'N/A';
            // NB: font-size 11px pour rester uniforme avec la facture finale
            // (/recharges) et le duplicata /historique (même police, même espacement).
            html += '<div class="client-vendor-info" style="border-top:1px dashed #ccc; margin-top:6px; padding-top:6px; text-align:left; font-size:11px; line-height:1.5;">';
            html += '<div style="display:flex; justify-content:space-between; gap:10px;"><span><strong>VENDEUR:</strong></span><span>' + esc(vendeur) + '</span></div>';
            if (info.client_name) html += '<div style="display:flex; justify-content:space-between; gap:10px;"><span><strong>CLIENT:</strong></span><span>' + esc(info.client_name) + '</span></div>';
            if (info.client_number) html += '<div style="display:flex; justify-content:space-between; gap:10px;"><span><strong>NUM:</strong></span><span>' + esc(phoneFmt(info.client_number)) + '</span></div>';
            if (info.client_type) html += '<div style="display:flex; justify-content:space-between; gap:10px;"><span><strong>TYPE:</strong></span><span>' + esc(clientLabel(info.client_type)) + '</span></div>';
            if (info.client_nif) html += '<div style="display:flex; justify-content:space-between; gap:10px;"><span><strong>NIF:</strong></span><span>' + esc(info.client_nif) + '</span></div>';
            html += '</div></div>';

            // Meta
            html += '<div class="receipt-meta" style="justify-content:center; font-size:14px; font-weight:555; display:flex; flex-direction:column; text-align:center; gap:4px;">';
            html += '<div>' + esc(invoiceLabel(info.invoice_type)) + '</div>';
            // if (info.invoice_ref) html += '<div style="font-size:11px; color:#888; font-style:italic;">Réf: ' + esc(info.invoice_ref) + '</div>';
            if (info.ref_facture) html += '<div style="font-size:11px; color:#888; font-style:italic;">' + esc(info.ref_facture) + '</div>';
            if (info.ref_facture) html += '<div style="font-size:11px; color:#888; font-style:italic;">' + esc(exonerationLabel(info.exoneration).toUpperCase()) + '</div>';
            //if (info.payment_type) html += '<div style="font-size:11px; color:#666;">Paiement: ' + esc(info.payment_type) + '</div>';
            html += '</div>';

            // Articles
            html += '<div class="receipt-items receipt-items-grid"><table class="receipt-table"><thead><tr><th>Article</th><th style="text-align:right">Total HT</th></tr></thead><tbody>';
            var totalQty = 0;
            if (articles.length > 0) {
                for (var j = 0; j < articles.length; j++) {
                    var a = articles[j];
                    var price = parseFloat(a.price) || 0;
                    var qty = parseFloat(a.quantity) || 1;
                    totalQty += qty;
                    var taxRate = getTaxRateFromGroup(a.taxGroup);
                    var specificTaxUnit = getTaxSpecificUnit(a);
                    var vatOnSpecificTax = specificTaxUnit * (taxRate / 100);
                    var totalHt = price * qty + specificTaxUnit + vatOnSpecificTax;
                    var taxLabel = a.taxGroup || 'null';
                    var typeLabel = a.type ? '<span class="item-prod-service">[' + esc(a.type) + ']</span>' : '';
                    var discountLabel = getDiscountLabel(a);
                    var specificTaxLabel = getTaxSpecificLabel(a);
                    // Ligne 1 : nom article (colspan=2)
                    html += '<tr class="item-name-row">';
                    html += '<td colspan="2"><span class="item-name">' + esc(a.name || 'Article') + '<span class="item-tax-badge">' + esc(taxLabel) + '</span>' + typeLabel + '<small style="color:var(--success);font-weight:600;">' + discountLabel + '</small><small style="color:#b45309;font-weight:600;">' + specificTaxLabel + '</small></span></td>';
                    html += '</tr>';
                    // Ligne 2 : qty × prix unitaire | total
                    html += '<tr class="item-detail-row">';
                    html += '<td class="item-qty">' + qty + ' × ' + price.toFixed(2) + ' Fc</td>';
                    html += '<td class="item-total">' + totalHt.toFixed(2) + ' Fc</td>';
                    html += '</tr>';
                }
            } else {
                html += '<tr><td colspan="2" style="text-align:center; color:#888; padding:8px;">Aucun article</td></tr>';
            }
            html += '</tbody></table></div>';

            // Totaux
            var infoHomologationRaw = info.store_homologation;
            var isTvaVisible = !(infoHomologationRaw === 0 || infoHomologationRaw === '0' || infoHomologationRaw === false);
            html += '<div class="receipt-totals">';
            html += taxBreakdownHtml(info.ht_tva, info.ts);
            if (isTvaVisible) {
                html += '<div class="receipt-total-row"><span>Total TVA:</span><span>' + tva.toFixed(2) + ' Fc</span></div>';
            }
            html += '<div class="receipt-total-row grand-total"><span>TOTAL TTC:</span><span>' + totalTTC.toFixed(2) + ' Fc</span></div>';
            if (info.remise != null && parseFloat(info.remise) !== 0) {
                html += '<div class="receipt-total-row" style="font-size:11px; color:#555;"><span>Remise :</span><span>' + parseFloat(info.remise).toFixed(2) + ' Fc</span></div>';
            }
            // ⚠️ Les lignes du taux ne s'affichent que si le taux est
            //    OFFICIEL (source DGI). En mode super_admin, le taux n'est
            //    pas un taux de la DGI : il ne figure pas sur un duplicata.
            if (<?= $tauxAffiche ? 'true' : 'false' ?>) {
                html += '<div class="receipt-total-row" style="font-size:11px; color:#555;"><span>TAUX DU JOUR :</span><span>' + (usdRate || '-') + ' Fc/USD</span></div>';
                html += '<div class="receipt-total-row" style="font-size:11px; color:#555;"><span>Equivalent en USD :</span><span>' + (usdRate ? (totalTTC < 0 ? -totalTTC / usdRate : totalTTC / usdRate).toFixed(2) + ' $' : '-') + '</span></div>';
            }
            // Bloc paiement (support multi-paiements depuis payment_type JSON)
            if (info.payment_type) {
                var paymentList = [];
                try {
                    var parsed = JSON.parse(info.payment_type);
                    if (Array.isArray(parsed)) paymentList = parsed;
                } catch (e) { /* garder la valeur brute ci-dessous */ }
                if (paymentList.length > 0) {
                    paymentList.forEach(function(p) {
                        var label = paymentTypeLabel(p.name) || p.name || 'Paiement';
                        var amount = parseFloat(p.amount) || 0;
                        var curCode = 'Fc';
                        html += '<div class="receipt-total-row" style="font-size:11px; color:#555;"><span>' + esc(label) + ':</span><span>' + amount.toFixed(2) + ' ' + esc(curCode) + '</span></div>';
                    });
                } else {
                    html += '<div class="receipt-total-row" style="font-size:11px; color:#555;"><span>Paiement:</span><span>' + esc(info.payment_type) + '</span></div>';
                }
            }
            html += '<div class="receipt-total-row" style="font-size:11px; color:#555;"><span>Nombre d\'article(s):</span><span>' + totalQty.toFixed(2) + '</span></div>';
            html += '<div style="text-align:center; font-size:12px; color:#888; font-style:italic; margin-top:2px;">Arrêté le présent duplicata à la somme de ' + numToFr(totalTTC) + ' congolais toutes taxes comprises</div>';
            // Si la DGI renvoie homologation:false, le magasin n'est pas
            // homologué : on masque l'ISF et le bloc "Eléments de sécurité"
            // de la facture normalisée (par défaut on les affiche).
            var storeHomologationRaw = info.store_homologation;
            var isHomologuee = !(storeHomologationRaw === 0 || storeHomologationRaw === '0' || storeHomologationRaw === false);
            if (isHomologuee && (info.isf || info.store_isf)) {
                html += '<div style="margin:10px 0; font-size:11px; color:#333; border:1px dashed #ccc; padding:8px; border-radius:4px; text-align:center;">ISF : ' + esc(info.isf || info.store_isf) + '</div>';
            }
            // if (info.comment || info.providerService) {
            //     html += '<div style="margin:10px 0; font-size:11px; color:#333; border:1px dashed #ccc; padding:8px; border-radius:4px; text-align:left;">';
            //     html += '<div style="font-weight:bold; text-decoration:underline; margin-bottom:4px;">Commentaire/Remarque :</div>';
            //     html += '<div>' + esc(info.comment || info.providerService || 'Aucun commentaire') + '</div></div>';
            // }
            html += '</div>';

            // Bloc sécurité DGI
            if (isHomologuee && (info.codeDEFDGI || info.counters || info.nim)) {
                html += '<div style="background:#e8f5e9; border:1px solid #4caf50; border-radius:8px; padding:10px; margin:10px 0; text-align:center;">';
                html += '<div style="color:#2e7d32; font-weight:bold; font-size:11px;">--- Elements de securite de la facture normalisee ---</div>';
                html += '<div style="font-size:12px; color:#555; margin-top:4px;">';
                if (info.codeDEFDGI) html += 'CODE DEF/DGI: ' + esc(info.codeDEFDGI);
                if (info.nim) html += '<br> DEF NID : ' + esc(info.nim);
                if (info.counters) html += '<br> DEF Compteurs: ' + esc(info.counters);
                if (info.dateDGI) html += '<br> DEF Heure : ' + esc(info.dateDGI);
                html += '</div></div>';
            }

            // Footer
            html += '<div class="receipt-footer">';
            if (info.qrCode) html += '<div id="ticket-qrcode-dgi" class="qrcode-container"></div>';
            html += '<div class="barcode" style="margin:0.5rem 0;">FACTURE n°' + esc(invNum) + '</div>';
            if (info.dateDGI) html += '<div style="font-size:10px; color:#666; margin-top:4px;">Date : ' + esc(info.dateDGI) + '</div>';
            html += '<div class="thank-you">Merci de votre visite!</div>';
            html += '<p style="margin-top:5px; color:#555; font-size:9px; opacity:0.7;">---Powered By Osat---</p>';
            html += '<p style="margin-top:2px; color:#555; font-size:9px; opacity:0.7;">' + <?= json_encode(\App\Core\Branding::supportPhone()) ?> + '</p>';
            html += '</div>';

            html += '</div>';
            return html;
        }

        // ==================== QR Code ====================
        function generateQr(qrData, containerId) {
            try {
                if (typeof QRCodeStyling === 'undefined') return;
                var qr = new QRCodeStyling({
                    width: 120,
                    height: 120,
                    type: 'svg',
                    data: qrData,
                    margin: 5,
                    dotsOptions: {
                        color: '#000000',
                        type: 'rounded'
                    },
                    backgroundOptions: {
                        color: '#ffffff'
                    },
                    cornersSquareOptions: {
                        type: 'extra-rounded'
                    }
                });
                var c = document.getElementById(containerId);
                if (c) {
                    c.innerHTML = '';
                    qr.append(c);
                }
            } catch (e) {}
        }

        // ==================== Currency ====================
        async function loadCurrencyRate() {
            // ⚠️ Cette page est PUBLIQUE : `/api/taux-change` exige une
            //    session (401). Le taux a donc deja ete resolu COTE SERVEUR
            //    et injecte dans la page. On ne fait plus d'appel reseau ici.
            window.USD_RATE = <?= $tauxChangeRate > 0 ? $tauxChangeRate : 0 ?>;
        }

        // ==================== Main : fetch DGI ====================
        async function loadDgi() {
            var badge = document.getElementById('ticket-loading-badge');
            if (badge) badge.style.display = 'inline-flex';

            await loadCurrencyRate();

            try {
                var url = (window.APP_URL || '') + '/api/service-bill?store_isf=' + encodeURIComponent(storeIsf) + '&invoice_number=' + encodeURIComponent(invoiceNumber);
                var res = await fetch(url, {
                    method: 'GET',
                    headers: {
                        'Accept': 'application/json'
                    }
                });
                if (!res.ok) throw new Error('HTTP ' + res.status);
                var data = await res.json();
                if (data && data.success && data.data) {
                    var info = data.data;
                    if (info && info.data && info.data.invoice_number) info = info.data;

                    var loading = document.getElementById('ticket-loading');
                    if (loading) loading.style.display = 'none';

                    var target = document.getElementById('ticket-dgi-content');
                    if (target) {
                        target.innerHTML = renderProforma(info);
                    } else {
                        // Si pas de #ticket-dgi-content, remplacer le contenu de #receipt-container
                        container.innerHTML = renderProforma(info);
                    }
                    if (info.qrCode) {
                        setTimeout(function() {
                            generateQr(info.qrCode, 'ticket-qrcode-dgi');
                        }, 100);
                    }
                   
                } else {
                    showLocalFallback();
                }
            } catch (e) {
                showLocalFallback();
            } finally {
                if (badge) badge.style.display = 'none';
            }
        }

        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', loadDgi);
        } else {
            loadDgi();
        }
    })();
</script>