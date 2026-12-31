/**
 * Vérification VISUELLE du comportement fidélité de la calculatrice (CDP).
 *
 * Scénario :
 *   1. connexion au POS (compte de test) ;
 *   2. injection d'un panier avec un client ayant des points ;
 *   3. application d'une remise de 5 000 points (50 000 Fc) ;
 *   4. ouverture de la calculatrice → capture ;
 *   5. clic sur « Encaisser le net à payer » → capture ;
 *   6. contrôles : le TTC est barré, le net à payer = 70 000, le change = 0.
 *
 * Usage : node tests/js/visual_fidelite_calculatrice.mjs <base> <user> <pass>
 */
import { writeFileSync } from 'node:fs';

const BASE = process.argv[2] || 'http://127.0.0.1:8395';
const USER = process.argv[3];
const PASS = process.argv[4];
const CDP = process.env.CDP_URL || 'http://127.0.0.1:9333';
const OUT = process.argv[5] || 'C:/Users/CESAR PAYSAYO/AppData/Local/Temp';

// ── Client CDP minimal ────────────────────────────────────────────────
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

async function connect(wsUrl) {
    const { WebSocket } = await import('node:worker_threads').then(() => ({ WebSocket: globalThis.WebSocket }));
    const ws = new WebSocket(wsUrl);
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
}

const { ws, send } = await connect((await jsonRpc('/json/version', {})).webSocketDebuggerUrl);

// ── Onglet dédié (indispensable : l'IntersectionObserver ne se
//    déclenche pas sur un onglet annexé → animations bloquées). ──────
const { targetId } = await send('Target.createTarget', { url: 'about:blank' });
const { sessionId } = await send('Target.attachToTarget', { targetId, flatten: true });

await send('Page.enable', {}, sessionId);
await send('Runtime.enable', {}, sessionId);

// ⚠️ Le cache du navigateur garderait l'ancien JS : on le désactive,
//    sinon on teste une version périmée du fichier.
await send('Network.enable', {}, sessionId);
await send('Network.setCacheDisabled', { cacheDisabled: true }, sessionId);

await send('Emulation.setDeviceMetricsOverride', {
    width: 1440, height: 900, deviceScaleFactor: 1, mobile: false
}, sessionId);

async function evaluate(expression, awaitPromise = false) {
    const r = await send('Runtime.evaluate', {
        expression, awaitPromise, returnByValue: true
    }, sessionId);
    if (r.exceptionDetails) {
        throw new Error('JS: ' + JSON.stringify(r.exceptionDetails.exception?.description || r.exceptionDetails));
    }
    return r.result.value;
}

async function goto(url) {
    await send('Page.navigate', { url }, sessionId);

    // On attend le chargement RÉEL de la page (le DOM existe), pas un
    // simple délai : sinon `document.body` peut être encore null.
    for (let i = 0; i < 40; i++) {
        await new Promise(r => setTimeout(r, 150));
        try {
            const ready = await evaluate(`(() => ({
                state: document.readyState,
                body: !!document.body,
                url: location.href
            }))()`);
            if (ready && ready.body && (ready.state === 'complete' || ready.state === 'interactive')) {
                await new Promise(r => setTimeout(r, 400));
                return ready;
            }
        } catch (e) {
            // la page est en cours de navigation : on réessaie
        }
    }
    return null;
}

async function screenshot(name) {
    const { data } = await send('Page.captureScreenshot', { format: 'png' }, sessionId);
    const path = `${OUT}/${name}`;
    writeFileSync(path, Buffer.from(data, 'base64'));
    console.log('  capture : ' + path);
    return path;
}

// ═══════════════════════════════════════════════════════════════════════
console.log('1. Connexion');
await goto(BASE + '/');

// ⚠️ Le profil Chrome peut avoir conservé une session : on se
// déconnecte d'abord pour repartir d'un état propre.
await evaluate(`(async () => {
    try { await fetch('/logout', { credentials: 'same-origin' }); } catch (e) {}
    return true;
})()`, true);
await goto(BASE + '/');

// On lit le token CSRF directement dans le DOM (pas de fetch) : la
// page de login contient le input hidden `csrf_token`.
const csrf = await evaluate(`(() => {
    const el = document.querySelector('input[name="csrf_token"]');
    return el ? el.value : null;
})()`);

console.log('   csrf :', csrf ? csrf.slice(0, 12) + '…' : 'ABSENT');

if (!csrf) {
    console.log('ECHEC : pas de token CSRF dans la page');
    const diag = await evaluate(`(() => ({
        url: location.href,
        titre: document.title,
        inputs: Array.from(document.querySelectorAll('input')).map(i => i.name + ':' + i.type).slice(0, 12),
        bodyStart: document.body.innerHTML.slice(0, 300)
    }))()`);
    console.log(JSON.stringify(diag, null, 2));
    process.exit(1);
}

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
    return { code: r.status, success: !!j.success, error: j.error || null };
})()`, true);

console.log('   ->', JSON.stringify(login));
if (!login.success) {
    console.log('ECHEC : connexion impossible');
    process.exit(1);
}

console.log('2. Ouverture de la caisse');
await goto(BASE + '/caisse');

// On attend que les scripts de la caisse soient chargés ET exécutés
// (les modules sont attachés à `window` par leur script).
const pret = await evaluate(`(async () => {
    for (let i = 0; i < 60; i++) {
        if (typeof posCart !== 'undefined'
            && typeof window.Fidelite !== 'undefined'
            && typeof window.openCaisseCalculatrice === 'function') {
            return { ok: true, i };
        }
        await new Promise(r => setTimeout(r, 150));
    }
    return {
        ok: false,
        posCart: typeof posCart !== 'undefined',
        fidelite: typeof window.Fidelite !== 'undefined',
        calculatrice: typeof window.openCaisseCalculatrice
    };
})()`, true);

console.log('   scripts chargés :', JSON.stringify(pret));
if (!pret.ok) {
    process.exit(1);
}

// ── On simule un panier avec un client qui a des points ──────────────
console.log('3. Injection du panier (client avec points)');

const setup = await evaluate(`(async () => {
    // On utilise le VRAI module Fidelite (window.Fidelite), pas un
    // mock : le script de la calculatrice référence l'identifiant
    // lexical 'Fidelite', donc un simple window.Fidelite = {...} serait
    // ignoré. On le pilote donc comme le ferait l'UI.
    const F = window.Fidelite;
    if (!F) return { erreur: 'module Fidelite absent' };

    // Panier : 2 articles à 120 000 Fc TTC
    posCart.currentTotals = { sous_total_ht: 100000, tva: 20000, total: 120000 };
    posCart.currentClient = { id: 1, nom: 'Client Test Points' };

    // On force l'état du module comme après le chargement du solde
    // d'un client ayant des points.
    F.actif = true;
    F.soldePoints = 10000;
    F.valeurPointFc = 10;
    F.plafondPct = 10;
    F.pointsUtilises = 5000;   // 5 000 pts = 50 000 Fc de remise
    F.pointsMax = 5000;

    // Le panier affiche la zone fidélité
    posCart.majAffichageFidelite();

    return {
        total: posCart.currentTotals.total,
        remise: F.valeurRemise(),
        net: F.netAPayer(),
        actif: F.actif,
        pointsUtilises: F.pointsUtilises
    };
})()`, true);

console.log('   ->', JSON.stringify(setup));

console.log('4. Ouverture de la calculatrice');
await evaluate(`(async () => {
    openCaisseCalculatrice();
    await new Promise(r => setTimeout(r, 900));
    return true;
})()`, true);

// On force le mode Fc : c'est le mode le plus courant en RDC (le client
// paie en francs). Le mode USD fait l'arrondi centime → USD.
await evaluate(`(() => {
    document.querySelector('#calcx-unit-fc').click();
    return true;
})()`);
await new Promise(r => setTimeout(r, 600));

await screenshot('fidelite-calculatrice-1-recap.png');

console.log('5. Contrôles dans la calculatrice');
const calc = await evaluate(`(() => {
    const t = (sel) => { const e = document.querySelector(sel); return e ? e.textContent.trim() : null; };
    const recap = document.querySelector('.calcx-recap');
    const total = document.querySelector('#calcx-total');
    const cs = total ? getComputedStyle(total) : null;
    return {
        label: t('#calcx-recap-label'),
        ttc: t('#calcx-total'),
        remise: t('#calcx-fidelite-remise'),
        net: t('#calcx-fidelite-net'),
        fidVisible: document.querySelector('#calcx-fidelite')?.style.display !== 'none',
        hasFideliteClass: recap ? recap.classList.contains('has-fidelite') : false,
        ttcBarre: cs ? cs.textDecorationLine : null,
        ttcCouleur: cs ? cs.color : null,
        boutonPresent: !!document.querySelector('#calcx-fidelite-fill')
    };
})()`);

console.log('   ->', JSON.stringify(calc, null, 2));

console.log('6. Clic sur « Encaisser le net à payer »');
const diag = await evaluate(`(() => {
    const btn = document.querySelector('#calcx-fidelite-fill');
    const input = document.querySelector('#calcx-received');
    return {
        boutonExiste: !!btn,
        boutonVisible: btn ? btn.offsetParent !== null : false,
        inputExiste: !!input,
        valeurAvant: input ? input.value : null,
        // Le module Fidelity est-il bien dans le scope lexical ?
        moduleActif: typeof Fidelite !== 'undefined' ? Fidelite.actif : 'indefini',
        points: typeof Fidelite !== 'undefined' ? Fidelite.pointsUtilises : 'indefini',
        net: typeof Fidelite !== 'undefined' ? Fidelite.netAPayer() : 'indefini',
        stateTaux: window.CaisseCalculatrice ? 'api presente' : 'api absente'
    };
})()`);
console.log('   diagnostic :', JSON.stringify(diag, null, 2));

// Le script de la calculatrice est-il bien celui du serveur (pas un
// exemplaire en cache) ? On compare un marqueur unique.
const versionJs = await evaluate(`(async () => {
    const r = await fetch('/assets/js/caisse-calculatrice.js?verif=' + Date.now(), { cache: 'no-store' });
    const txt = await r.text();
    return {
        marqueurPresent: txt.includes('calcx-fidelite-fill'),
        taille: txt.length
    };
})()`, true);
console.log('   version JS servie :', JSON.stringify(versionJs));

// On instrumente les erreurs JS pendant le clic : un handler qui lève
// une exception ne fait rien, silencieusement.
await evaluate(`(() => {
    window.__erreurs = [];
    window.addEventListener('error', function (e) {
        window.__erreurs.push(String(e.message));
    });
    return true;
})()`);

await evaluate(`(() => {
    try {
        document.querySelector('#calcx-fidelite-fill').click();
    } catch (e) {
        window.__erreurs.push('clic: ' + e.message);
    }
    return true;
})()`);
await new Promise(r => setTimeout(r, 700));

const erreurs = await evaluate(`(() => window.__erreurs || [])()`);
console.log('   erreurs JS pendant le clic :', JSON.stringify(erreurs));

const apres = await evaluate(`(() => {
    const t = (sel) => { const e = document.querySelector(sel); return e ? e.textContent.trim() : null; };
    const inRecu = document.querySelector('#calcx-received')?.value;
    const rowMissing = document.querySelector('#calcx-row-missing');
    const rowChange = document.querySelector('#calcx-row-change');
    return {
        montantRecu: inRecu,
        outTotal: t('#calcx-out-total'),
        change: t('#calcx-out-change'),
        manqueVisible: rowMissing ? rowMissing.style.display !== 'none' : null,
        changeVisible: rowChange ? rowChange.style.display !== 'none' : null
    };
})()`);

console.log('   ->', JSON.stringify(apres, null, 2));

await screenshot('fidelite-calculatrice-2-remplie.png');

console.log('7. Contrôle du panier (TTC barré)');
const panier = await evaluate(`(() => {
    const row = document.querySelector('#cart-total-row');
    const cs = row ? getComputedStyle(row.querySelector('span:last-child')) : null;
    return {
        label: row?.querySelector('span:first-child')?.textContent.trim(),
        hasClass: row ? row.classList.contains('has-fidelite') : false,
        barree: cs ? cs.textDecorationLine : null,
        couleur: cs ? cs.color : null,
        zoneFid: document.querySelector('#cart-fidelite')?.innerText.replace(/\\s+/g, ' ').trim()
    };
})()`);

console.log('   ->', JSON.stringify(panier, null, 2));

await send('Target.closeTarget', { targetId });
ws.close();

console.log('');
console.log('RESULTATS JSON :');
console.log(JSON.stringify({ calc, apres, panier }, null, 2));
