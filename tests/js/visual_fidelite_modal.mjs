/**
 * Vérification VISUELLE du modal « Informations Facture » avec la
 * fidélité (CDP).
 *
 * Scénario :
 *   1. connexion au POS ;
 *   2. injection d'un panier (TTC 120 000) avec 5 000 points appliqués
 *      (remise 50 000 → net 70 000) ;
 *   3. ouverture du modal « Informations Facture » ;
 *   4. contrôles :
 *      - la ligne de paiement est pré-remplie à 70 000 (pas 120 000) ;
 *      - le bloc « TTC facturé (barré) + NET À PAYER » est visible ;
 *      - le « reste à payer » est ABSENT (la somme == le net) ;
 *   5. on change l'utilisation des points APRÈS l'ouverture du modal →
 *      le montant de la ligne doit se mettre à jour.
 *
 * Usage : node tests/js/visual_fidelite_modal.mjs <base> <user> <pass>
 */
import { writeFileSync } from 'node:fs';

const BASE = process.argv[2] || 'http://127.0.0.1:8393';
const USER = process.argv[3];
const PASS = process.argv[4];
const CDP = process.env.CDP_URL || 'http://127.0.0.1:9333';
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
    for (let i = 0; i < 40; i++) {
        await new Promise(r => setTimeout(r, 150));
        try {
            const ready = await evaluate(`(() => ({
                state: document.readyState, body: !!document.body, url: location.href
            }))()`);
            if (ready && ready.body && (ready.state === 'complete' || ready.state === 'interactive')) {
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
await evaluate(`(async () => { try { await fetch('/logout', { credentials: 'same-origin' }); } catch (e) {} return true; })()`, true);
await goto(BASE + '/');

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

console.log('3. Injection du panier + points');
const setup = await evaluate(`(() => {
    const F = window.Fidelite;
    posCart.currentTotals = { sous_total_ht: 100000, tva: 20000, total: 120000 };
    posCart.currentClient = { id: 1, nom: 'Client Test Points' };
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

console.log('4. Ouverture du modal Informations Facture');
await evaluate(`(() => { openInvoiceInfoModal(); return true; })()`);
await new Promise(r => setTimeout(r, 900));

const etat = await evaluate(`(() => {
    const t = (sel) => { const e = document.querySelector(sel); return e ? e.textContent.trim() : null; };
    const box = document.getElementById('modal-fidelite-totaux');
    const input = document.querySelector('#modal-payments-list .modal-payment-amount');
    const ttc = document.getElementById('modal-fidelite-ttc');
    const net = document.getElementById('modal-fidelite-net');
    const summary = document.getElementById('modal-payment-summary');
    return {
        modalOuvert: document.getElementById('invoice-info-modal')?.classList.contains('active'),
        montantLigne: input ? input.value : null,
        blocVisible: box ? box.style.display !== 'none' : false,
        ttcAffiche: ttc ? ttc.textContent.trim() : null,
        ttcBarre: ttc ? getComputedStyle(ttc).textDecorationLine : null,
        netAffiche: net ? net.textContent.trim() : null,
        resumeVisible: summary ? summary.style.display !== 'none' : null,
        resumeLabel: t('#modal-payment-summary-label'),
        resumeMontant: t('#modal-payment-summary-amount')
    };
})()`);

console.log('   ->', JSON.stringify(etat, null, 2));

console.log('');
console.log('=== CONTRÔLES ===');
verifier('Le modal est ouvert', etat.modalOuvert === true, etat);
verifier('La ligne de paiement est pré-remplie à 70000 (le NET, pas 120000)',
    Math.abs(parseFloat(etat.montantLigne) - 70000) < 0.01, etat.montantLigne);
verifier('Le bloc « TTC facturé + NET À PAYER » est visible', etat.blocVisible === true, etat);
verifier('Le TTC facturé (120 000) est affiché BARRÉ',
    etat.ttcBarre === 'line-through', etat.ttcBarre);
verifier('Le NET À PAYER affiché est 70 000',
    /70\s*000/.test(etat.netAffiche || ''), etat.netAffiche);
verifier('AUCUN « reste à payer » (la somme des paiements == le net)',
    etat.resumeVisible === false, etat);

await screenshot('fidelite-modal-facture-1.png');

console.log('');
console.log('5. Changement de l\'utilisation des points APRÈS l\'ouverture du modal');
// Le vendeur choisit 2 000 points au lieu de 5 000.
await evaluate(`(() => {
    const F = window.Fidelite;
    F.pointsUtilises = 2000;
    F.majAffichage();
    return true;
})()`);
await new Promise(r => setTimeout(r, 700));

const apres = await evaluate(`(() => {
    const t = (sel) => { const e = document.querySelector(sel); return e ? e.textContent.trim() : null; };
    const input = document.querySelector('#modal-payments-list .modal-payment-amount');
    const summary = document.getElementById('modal-payment-summary');
    return {
        montantLigne: input ? input.value : null,
        netAffiche: t('#modal-fidelite-net'),
        resumeVisible: summary ? summary.style.display !== 'none' : null
    };
})()`);
console.log('   ->', JSON.stringify(apres));

verifier('La ligne de paiement suit la nouvelle remise (2000 pts → net 100 000)',
    Math.abs(parseFloat(apres.montantLigne) - 100000) < 0.01, apres.montantLigne);
verifier('Le NET À PAYER affiché est 100 000',
    /100\s*000/.test(apres.netAffiche || ''), apres.netAffiche);
verifier('Toujours aucun « reste à payer »', apres.resumeVisible === false, apres);

await screenshot('fidelite-modal-facture-2-apres-changement.png');

await send('Target.closeTarget', { targetId });
ws.close();

console.log('');
console.log('============================================================');
console.log('  RESULTAT : ' + ok + ' verification(s) OK, ' + ko + ' echec(s)');
console.log('============================================================');
if (ko > 0) process.exit(1);
