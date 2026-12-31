/**
 * Vérification VISUELLE des 4 corrections de la caisse (CDP).
 *
 *   1. « Encaisser ce montant » pré-remplit le modal avec le CLIENT
 *      sélectionné (celui pour lequel les points ont été pris).
 *   2. Après validation : le panier, la remise et la calculatrice
 *      repartent de zéro.
 *   3. Plus de « net à payer » périmé dans le panier après validation.
 *   4. Bouton de raccourci « Calculatrice » dans le modal Informations
 *      Facture.
 *
 * Usage : node tests/js/visual_fidelite_corrections.mjs <base> <user> <pass>
 */
import { writeFileSync } from 'node:fs';

const BASE = process.argv[2] || 'http://127.0.0.1:8392';
const USER = process.argv[3];
const PASS = process.argv[4];
const CDP = process.env.CDP_URL || 'http://127.0.0.1:9335';
const OUT = process.env.OUT_DIR || 'C:/Users/CESAR PAYSAYO/AppData/Local/Temp';

async function jsonRpc(path, body) {
    const res = await fetch(CDP + path, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(body)
    });
    return res.json();
}

let msgId = 0;
const pending = new Map();

const { ws, send } = await (async () => {
    const { webSocketDebuggerUrl } = await jsonRpc('/json/version', {});
    const ws = new WebSocket(webSocketDebuggerUrl);
    await new Promise((resolve, reject) => {
        ws.addEventListener('open', resolve, { once: true });
        ws.addEventListener('error', reject, { once: true });
    });
    ws.addEventListener('message', (ev) => {
        const data = JSON.parse(ev.data);
        if (data.id && pending.has(data.id)) {
            const { resolve, reject } = pending.get(data.id);
            pending.delete(data.id);
            if (data.error) reject(new Error(JSON.stringify(data.error)));
            else resolve(data.result);
        }
    });
    const send = (method, params = {}, sessionId) => new Promise((resolve, reject) => {
        const id = ++msgId;
        pending.set(id, { resolve, reject });
        const payload = { id, method, params };
        if (sessionId) payload.sessionId = sessionId;
        ws.send(JSON.stringify(payload));
    });
    return { ws, send };
})();

const { targetId } = await send('Target.createTarget', { url: 'about:blank' });
const { sessionId } = await send('Target.attachToTarget', { targetId, flatten: true });

await send('Page.enable', {}, sessionId);
await send('Runtime.enable', {}, sessionId);
await send('Network.enable', {}, sessionId);
await send('Network.setCacheDisabled', { cacheDisabled: true }, sessionId);
await send('Emulation.setDeviceMetricsOverride', {
    width: 1440, height: 900, deviceScaleFactor: 1, mobile: false
}, sessionId);

async function evaluate(expression, awaitPromise = false) {
    const r = await send('Runtime.evaluate', { expression, awaitPromise, returnByValue: true }, sessionId);
    if (r.exceptionDetails) {
        throw new Error('JS: ' + JSON.stringify(r.exceptionDetails.exception?.description || r.exceptionDetails));
    }
    return r.result.value;
}

async function goto(url) {
    await send('Page.navigate', { url }, sessionId);
    for (let i = 0; i < 60; i++) {
        await new Promise(r => setTimeout(r, 150));
        try {
            const ready = await evaluate(`(() => ({
                state: document.readyState,
                body: !!document.body,
                url: location.href
            }))()`);
            // On attend le DOM COMPLET : `document.body` peut être encore
            // null juste après une navigation (readyState 'loading').
            if (ready && ready.body && ready.state === 'complete') {
                await new Promise(r => setTimeout(r, 400));
                return ready;
            }
        } catch (e) { /* navigation en cours */ }
    }
    return null;
}

async function screenshot(name) {
    const { data } = await send('Page.captureScreenshot', { format: 'png' }, sessionId);
    const path = `${OUT}/${name}`;
    writeFileSync(path, Buffer.from(data, 'base64'));
    console.log('  capture : ' + path);
}

let ok = 0;
let ko = 0;
function verifier(libelle, condition, detail) {
    if (condition) { ok++; console.log('  [OK]   ' + libelle); }
    else { ko++; console.log('  [ECHEC] ' + libelle + ' — ' + (detail === undefined ? '' : JSON.stringify(detail))); }
}

// ═══════════════════════════════════════════════════════════════════════
console.log('1. Connexion');
await goto(BASE + '/');

// ⚠️ Le profil Chrome peut avoir conservé une session : on se
// déconnecte d'abord, puis on RE-CHARGE la page pour avoir le CSRF.
await evaluate(`(async () => {
    try { await fetch('/logout', { credentials: 'same-origin' }); } catch (e) {}
    return true;
})()`, true);
await goto(BASE + '/');

const diag = await evaluate(`(() => ({
    url: location.href,
    titre: document.title,
    body: !!document.body,
    inputs: Array.from(document.querySelectorAll('input')).map(i => i.name).filter(Boolean).slice(0, 10),
    htmlStart: document.body ? document.body.innerHTML.slice(0, 200) : null
}))()`);
console.log('   diagnostic :', JSON.stringify(diag, null, 2));

const csrf = await evaluate(`(() => {
    const el = document.querySelector('input[name="csrf_token"]');
    return el ? el.value : null;
})()`);
if (!csrf) { console.log('ECHEC : pas de CSRF'); process.exit(1); }

const login = await evaluate(`(async () => {
    const body = new URLSearchParams();
    body.set('csrf_token', ${JSON.stringify(csrf)});
    body.set('username', ${JSON.stringify(USER)});
    body.set('password', ${JSON.stringify(PASS)});
    const r = await fetch('/login', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: body.toString(),
        credentials: 'same-origin'
    });
    const j = await r.json().catch(() => ({}));
    return { code: r.status, success: !!j.success };
})()`, true);
console.log('   ->', JSON.stringify(login));
if (!login.success) { console.log('ECHEC : connexion'); process.exit(1); }

console.log('2. Ouverture de la caisse');
await goto(BASE + '/caisse');
const pret = await evaluate(`(async () => {
    for (let i = 0; i < 60; i++) {
        if (typeof posCart !== 'undefined'
            && typeof window.Fidelite !== 'undefined'
            && typeof window.openInvoiceInfoModal === 'function') return { ok: true };
        await new Promise(r => setTimeout(r, 150));
    }
    return { ok: false, posCart: typeof posCart, fidelite: typeof window.Fidelite };
})()`, true);
console.log('   scripts chargés :', JSON.stringify(pret));
if (!pret.ok) process.exit(1);

console.log('3. Panier + client avec points');
const setup = await evaluate(`(() => {
    const F = window.Fidelite;
    posCart.currentTotals = { sous_total_ht: 100000, tva: 20000, total: 120000, taxe_specifique: 0 };
    // Un article factice : openInvoiceInfoModal() exige des items.
    posCart.items = [{ id: 1, nom: 'Article test', prix: 100000, quantite: 1, tax_rate: 20, tax_etiquette: 'TVA 20%', remise_value: 0, remise_type: 'CDF', prod_service: '' }];

    // Client sélectionné (comme après une recherche dans le modal) :
    // c'est LUI qui a les points.
    posCart.currentClient = {
        id: 42, nom_client: 'JEAN KABASILE', numero: '0812345678',
        type_id: 'PP', nif: 'NIF-TEST-001', adresse: 'Av. de la Paix, Goma'
    };
    posCart.clientNumber = '0812345678';

    // ⚠️ On laisse les champs de la BARRE DU PANIER VIDE : c'est le
    // cas réel quand le client a été choisi dans le modal de recherche.
    ['client-nom', 'client-number', 'client-nif', 'client-address'].forEach(id => {
        const el = document.getElementById(id);
        if (el) el.value = '';
    });

    F.actif = true;
    F.soldePoints = 10000;
    F.valeurPointFc = 10;
    F.plafondPct = 10;
    F.pointsUtilises = 5000;
    F.pointsMax = 5000;
    posCart.majAffichageFidelite();
    return { total: posCart.currentTotals.total, net: F.netAPayer() };
})()`);
console.log('   ->', JSON.stringify(setup));

console.log('');
console.log('=== 1. « Encaisser ce montant » pré-remplit le CLIENT ===');
// ⚠️ On neutralise les `alert()` : un.alert() bloquait le thread de la
// page (et donc le harness CDP) pendant toute la vérification.
await evaluate(`(() => {
    window.__alerts = [];
    window.alert = function (m) { window.__alerts.push(String(m)); };
    window.confirm = function () { return true; };
    return true;
})()`);

// On ouvre la calculatrice, on saisit le net à payer, on clique
// « Encaisser ce montant » : le modal doit s'ouvrir AVEC le client.
await evaluate(`(() => { openCaisseCalculatrice(); return true; })()`);
await new Promise(r => setTimeout(r, 900));
await evaluate(`(() => {
    document.querySelector('#calcx-unit-fc').click();
    return true;
})()`);
await new Promise(r => setTimeout(r, 500));
await evaluate(`(() => {
    const b = document.querySelector('#calcx-fidelite-fill');
    if (b) b.click();
    return true;
})()`);
await new Promise(r => setTimeout(r, 600));
await evaluate(`(() => {
    const b = document.querySelector('#calcx-validate');
    if (b) b.click();
    return true;
})()`);
await new Promise(r => setTimeout(r, 900));

const alertes = await evaluate(`(() => window.__alerts || [])()`);
if (alertes.length) console.log('   alertes déclenchées :', JSON.stringify(alertes));

const modal = await evaluate(`(() => {
    const t = (sel) => { const e = document.querySelector(sel); return e ? e.value.trim() : null; };
    return {
        ouvert: document.getElementById('invoice-info-modal')?.classList.contains('active'),
        nom: t('#modal-client-name'),
        numero: t('#modal-client-number'),
        nif: t('#modal-client-nif'),
        adresse: t('#modal-client-address'),
        montantPaiement: document.querySelector('#modal-payments-list .modal-payment-amount')?.value
    };
})()`);
console.log('   ->', JSON.stringify(modal, null, 2));

verifier('Le modal Informations Facture est ouvert', modal.ouvert === true, modal);
verifier('Le NOM du client est pré-rempli (JEAN KABASILE)',
    modal.nom === 'JEAN KABASILE', modal.nom);
verifier('Le N° de téléphone est pré-rempli (0812345678)',
    modal.numero === '0812345678', modal.numero);
verifier('Le NIF est pré-rempli', modal.nif === 'NIF-TEST-001', modal.nif);
verifier('L\'adresse est pré-remplie', /Goma/.test(modal.adresse || ''), modal.adresse);

await screenshot('fidelite-correction-1-client-pre-rempli.png');

console.log('');
console.log('=== 4. Bouton de raccourci « Calculatrice » dans le modal ===');
const btnCalc = await evaluate(`(() => {
    const b = document.getElementById('modal-calculator-btn');
    if (!b) return { existe: false };
    const cs = getComputedStyle(b);
    return {
        existe: true,
        visible: b.offsetParent !== null,
        texte: b.textContent.trim(),
        zIndexModal: getComputedStyle(document.getElementById('invoice-info-modal')).zIndex,
        zIndexCalc: getComputedStyle(document.getElementById('caisse-calculatrice')).zIndex
    };
})()`);
console.log('   ->', JSON.stringify(btnCalc));
verifier('Le bouton « Calculatrice » existe dans le modal', btnCalc.existe === true, btnCalc);
verifier('Le bouton est visible', btnCalc.visible === true, btnCalc);
verifier('La calculatrice est au-dessus du modal (z-index)',
    parseInt(btnCalc.zIndexCalc) > parseInt(btnCalc.zIndexModal), btnCalc);

console.log('');
console.log('=== 2 & 3. Remise à zéro après validation ===');
// On simule la vente validée : c'est `clearCart()` qui est appelé.
const apres = await evaluate(`(() => {
    // Avant : on remplit la calculatrice et on garde des points.
    document.querySelector('#calcx-received').value = '70000';
    const calc = window.CaisseCalculatrice;

    // La vente est validée → le panier est vidé.
    posCart.clearCart();

    const zone = document.getElementById('cart-fidelite');
    const row = document.getElementById('cart-total-row');
    return {
        totalPanier: posCart.currentTotals.total,
        sousTotal: posCart.currentTotals.sous_total_ht,
        pointsUtilises: window.Fidelite.pointsUtilises,
        fideliteActif: window.Fidelite.actif,
        zoneVisible: zone ? zone.style.display !== 'none' : null,
        zoneTexte: zone ? zone.innerText.trim() : null,
        ttcBarre: row ? row.classList.contains('has-fidelite') : null,
        labelTtc: row ? row.querySelector('span:first-child').textContent.trim() : null,
        choixModal: document.getElementById('modal-fidelite-choix')?.value,
        calcRecu: document.getElementById('calcx-received')?.value,
        totalAffichePanier: document.getElementById('total')?.textContent.trim()
    };
})()`);
console.log('   ->', JSON.stringify(apres, null, 2));

verifier('Le TTC du panier est remis à zéro', apres.totalPanier === 0 && apres.sousTotal === 0, apres);
verifier('Les points utilisés sont remis à zéro', apres.pointsUtilises === 0, apres);
verifier('Le module Fidélité est désactivé', apres.fideliteActif === false, apres);
verifier('La zone de remise du panier disparaît', apres.zoneVisible === false, apres);
verifier('Le TTC n\'est plus barré', apres.ttcBarre === false, apres);
verifier('Le libellé du TTC redevient « TOTAL TTC »', apres.labelTtc === 'TOTAL TTC', apres.labelTtc);
verifier('Le sélecteur du modal revient à « Aucun point »', apres.choixModal === '0', apres.choixModal);
verifier('La calculatrice est remise à zéro', apres.calcRecu === '', apres.calcRecu);
verifier('Le panier affiche 0.00 Fc', /0\.00/.test(apres.totalAffichePanier || ''), apres.totalAffichePanier);

await screenshot('fidelite-correction-2-apres-vente.png');

await send('Target.closeTarget', { targetId });
ws.close();

console.log('');
console.log('============================================================');
console.log('  RESULTAT : ' + ok + ' verification(s) OK, ' + ko + ' echec(s)');
console.log('============================================================');
if (ko > 0) process.exit(1);
