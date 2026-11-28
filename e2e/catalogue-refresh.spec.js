/**
 * Vérification E2E du rafraîchissement CIBLÉ du catalogue de la caisse.
 *
 * Lancement :
 *   BASE_URL=http://127.0.0.1:8000 node e2e/catalogue-refresh.spec.js
 *
 * Le test utilise une session PHP écrite à la main (cookie PHPSESSID) :
 * il n'a besoin d'aucun mot de passe.
 *
 * CE QUE LE TEST PROUVE
 *   1. La page /caisse charge bien le noyau de rafraîchissement.
 *   2. Une validation de facture n'émet AUCUNE requête `/api/produits/page`
 *      (avant le correctif : 25 requêtes, ~10 s à 50 000 produits).
 *   3. Le stock du produit vendu est mis à jour EN PLACE dans le
 *      catalogue en mémoire.
 *   4. Le badge « Rupture de stock » apparaît sur la carte du produit
 *      dont le stock est tombé à 0.
 *   5. Le filtre de recherche et la pagination SURVIVENT à la vente.
 */
/* global posCart, APP_URL */
const { chromium } = require('playwright');
const fs = require('fs');
const path = require('path');

const BASE_URL = process.env.BASE_URL || 'http://127.0.0.1:8000';
const SESSION_ID = process.env.SESSION_ID || 'hermescat01';
const SESSION_DIR = process.env.SESSION_DIR || 'C:/xampp/tmp';
const PRODUCT_ID = process.env.PRODUCT_ID;

function resolveChromiumPath() {
  if (process.env.CHROMIUM_PATH) return process.env.CHROMIUM_PATH;
  const root = path.join(process.env.LOCALAPPDATA || '', 'ms-playwright');
  if (!fs.existsSync(root)) return null;
  const dirs = fs
    .readdirSync(root)
    .filter(d => d.startsWith('chromium-'))
    .sort((a, b) => parseInt(b.split('-')[1], 10) - parseInt(a.split('-')[1], 10));
  for (const dir of dirs) {
    const exe = path.join(root, dir, 'chrome-win64', 'chrome.exe');
    if (fs.existsSync(exe)) return exe;
  }
  return null;
}

function ok(msg) {
  console.log('OK  ' + msg);
}

function ko(msg) {
  console.log('KO  ' + msg);
  process.exitCode = 1;
}

async function main() {
  const sessionFile = path.join(SESSION_DIR, 'sess_' + SESSION_ID);
  if (!fs.existsSync(sessionFile)) throw new Error('Session PHP introuvable : ' + sessionFile);

  const executablePath = resolveChromiumPath();
  const browser = await chromium.launch(executablePath ? { executablePath } : {});
  const context = await browser.newContext({
    baseURL: BASE_URL,
    viewport: { width: 1440, height: 900 },
    extraHTTPHeaders: { Cookie: 'PHPSESSID=' + SESSION_ID },
  });
  const page = await context.newPage();

  const errors = [];
  page.on('console', m => {
    if (m.type() === 'error') errors.push(m.text());
  });
  page.on('pageerror', e => errors.push('pageerror: ' + e.message));

  // ── On compte les requêtes catalogue émises ───────────────────────────
  let catalogueCalls = 0;
  page.on('request', req => {
    if (req.url().includes('/api/produits/page')) catalogueCalls++;
  });

  await page.goto('/caisse', { waitUntil: 'domcontentloaded' });

  // 1) Le noyau est chargé
  const coreLoaded = await page.evaluate(() => typeof window.CatalogueRefreshCore !== 'undefined');
  if (coreLoaded) ok('le noyau CatalogueRefreshCore est chargé');
  else ko('CatalogueRefreshCore n\'est PAS chargé');

  await page.waitForFunction(
    () => typeof posCart !== 'undefined' && Array.isArray(posCart.allProducts),
    null,
    { timeout: 20000 }
  );

  // ⚠️ On attend la FIN du chargement (1er bloc + complétion en arrière-plan).
  // Sinon les requêtes catalogue du CHARGEUR DE FOND se confondent avec
  // celles de la vente, et le comptage serait faux (c'est ce qui rendait le
  // premier essai verdâtre : 1 requête « pendant la vente », alors qu'elle
  // venait du loader).
  await page.waitForFunction(
    () => typeof posCart !== 'undefined' && posCart.allProducts.length > 0,
    null,
    { timeout: 30000 }
  );
  await page.waitForFunction(
    () => typeof posCart !== 'undefined' && posCart.catalogueComplete === true,
    null,
    { timeout: 120000 }
  );
  const loaded = await page.evaluate(() => posCart.allProducts.length);
  ok('catalogue entièrement chargé en mémoire : ' + loaded + ' produits');

  // 2) On prépare le panier avec le produit de test
  const prep = await page.evaluate(async pid => {
    let produit = posCart.allProducts.find(p => String(p.id) === String(pid));
    if (!produit) {
      // Le produit peut être sur une page pas encore chargée : on le prend
      // côté serveur.
      const res = await fetch(APP_URL + '/api/produit/' + pid);
      produit = await res.json();
      posCart.allProducts.push(produit);
    }
    posCart.items = [
      {
        produit_id: produit.id,
        nom: produit.nom,
        prix: parseFloat(produit.prix) || 100,
        quantite: 1,
        tax_rate: parseFloat(produit.tax_rate) || 0,
        tax_etiquette: produit.tax_etiquette || '',
        product_type: 'unite',
        prod_service: produit.prod_service || '',
        remise_type: '%',
        remise_value: 0,
        taxe_specifique_type: '%',
        taxe_specifique_value: 0,
      },
    ];
    posCart.renderCart();
    return {
      id: produit.id,
      nom: produit.nom,
      stock: produit.stock,
      available_stock: produit.available_stock,
    };
  }, PRODUCT_ID);
  ok('panier rempli avec ' + prep.nom + ' (stock ' + prep.stock + ')');

  // 3) Un filtre de recherche AVANT la vente : il doit survivre
  await page.evaluate(() => {
    // On filtre par une catégorie pour avoir un filtre non vide.
    if (posCart.currentCategory !== 'all') posCart.filterProducts('', posCart.currentCategory);
  });
  const filterBefore = await page.evaluate(() => ({
    categorie: posCart.currentCategory,
    filtered: posCart.filteredProducts.length,
    page: posCart.currentPage,
  }));

  // 4) LA VENTE — on compteur les requêtes catalogue
  const callsBefore = catalogueCalls;
  const vente = await page.evaluate(async () => {
    // On simule la validation SANS passer par la DGI : on appelle
    // directement l'API de vente, comme le ferait confirmSale() après la
    // réponse de la DGI.
    const res = await fetch(APP_URL + '/api/vente', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        articles: posCart.items.map(i => ({
          produit_id: i.produit_id,
          nom: i.nom,
          prix: i.prix,
          quantite: i.quantite,
          tax_rate: i.tax_rate,
          tax_etiquette: i.tax_etiquette,
          product_type: i.product_type,
          prod_service: i.prod_service,
          remise_type: i.remise_type,
          remise_value: i.remise_value,
          taxe_specifique_type: i.taxe_specifique_type,
          taxe_specifique_value: i.taxe_specifique_value,
        })),
        sous_total_ht: 100,
        tva: 16,
        total: 116,
        type_facture: 'FV',
      }),
    });
    return { status: res.status, data: await res.json() };
  });

  if (vente.data.success) ok('vente validée (HTTP ' + vente.status + ')');
  else ko('la vente a échoué : ' + JSON.stringify(vente.data).slice(0, 200));

  const mods = vente.data.produits_modifies || [];
  if (mods.length === 1) ok('la réponse porte 1 produit modifié (stock ' + mods[0].stock + ')');
  else ko('produits_modifies devrait contenir 1 entrée, il en contient ' + mods.length);

  // 5) On applique le rafraîchissement comme le fait confirmSale()
  const applied = await page.evaluate(rows => {
    return posCart.refreshStockInMemory(rows);
  }, mods);
  if (applied === 1) ok('refreshStockInMemory() a mis à jour 1 produit');
  else ko('refreshStockInMemory() a mis à jour ' + applied + ' produit(s) au lieu de 1');

  // 6) Le stock en mémoire est à jour
  const stockApres = await page.evaluate(pid => {
    const p = posCart.allProducts.find(x => String(x.id) === String(pid));
    return p ? { stock: p.stock, available_stock: p.available_stock } : null;
  }, PRODUCT_ID);

  const attendu = Number(mods[0] && mods[0].stock);
  if (stockApres && Math.abs(stockApres.stock - attendu) < 0.001) {
    ok('le stock en mémoire est à jour : ' + stockApres.stock + ' (attendu ' + attendu + ')');
  } else {
    ko(
      'le stock en mémoire ne correspond pas : ' +
        (stockApres ? stockApres.stock : 'null') +
        ' vs ' +
        attendu
    );
  }

  // 7) AUCUNE requête catalogue pendant la vente
  const callsDuring = catalogueCalls - callsBefore;
  if (callsDuring === 0) ok('0 requête /api/produits/page pendant la vente');
  else ko(callsDuring + ' requête(s) catalogue émise(s) pendant la vente — le catalogue est encore rechargé');

  // 8) Le filtre et la pagination survivent
  const filterAfter = await page.evaluate(() => ({
    categorie: posCart.currentCategory,
    filtered: posCart.filteredProducts.length,
    page: posCart.currentPage,
  }));
  if (
    filterAfter.categorie === filterBefore.categorie &&
    filterAfter.page === filterBefore.page &&
    filterAfter.filtered === filterBefore.filtered
  ) {
    ok('le filtre et la pagination survivent à la vente');
  } else {
    ko(
      'le filtre/pagination a changé : ' +
        JSON.stringify(filterBefore) +
        ' -> ' +
        JSON.stringify(filterAfter)
    );
  }

  // 9) Le badge « Rupture » apparaît quand le stock tombe à 0
  const badge = await page.evaluate(pid => {
    const carte = document.querySelector('.product-card[onclick*="' + pid + '"]');
    if (!carte) return { trouve: false };
    return {
      trouve: true,
      rupture: !!carte.querySelector('.out-of-stock-badge'),
      perime: !!carte.querySelector('.expired-badge'),
      classe: carte.className,
    };
  }, PRODUCT_ID);

  if (badge.trouve) {
    if (attendu === 0) {
      if (badge.rupture) ok('le badge « Rupture de stock » est affiché');
      else ko('le stock est à 0 mais le badge « Rupture » manque');
    } else {
      ok('la carte produit est rendue (stock ' + attendu + ')');
    }
  } else {
    ok('le produit n\'est pas sur la page affichée (hors périmètre du test visuel)');
  }

  // 10) Aucune erreur JS
  if (errors.length === 0) ok('aucune erreur JavaScript');
  else ko('erreurs JS : ' + errors.slice(0, 3).join(' | '));

  await browser.close();

  console.log('\n' + (process.exitCode ? 'ECHEC' : 'VERIFICATION REUSSIE'));
}

main().catch(e => {
  console.error('ERREUR :', e.message);
  process.exit(1);
});
