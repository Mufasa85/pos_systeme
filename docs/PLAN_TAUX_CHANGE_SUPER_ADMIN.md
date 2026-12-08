# PLAN — Taux de change décidé par le super_admin

> **Projet** : `sys-pos/pos_systeme` (POS + PMS) · **Date** : 2026-12-08
> **Statut** : ✅ **IMPLÉMENTÉ** (décisions D1–D6 tranchées le 2026-12-08).
> Vérification : 597 tests PHPUnit verts, 25 tests JS verts, API testée en conditions
> réelles (session super_admin + session admin), payload DGI vérifié sur ses 4 branches.
> **Aucune migration nécessaire** (D4 : le taux vient de l'API, pas d'un snapshot).
> **Périmètre** : le taux dont parle la demande est le **taux de change USD → Fc**
> (la ligne « TAUX DU JOUR » des tickets), pas le taux de TVA.

---

## 1. État mesuré (sur le code et la base réels)

| Mesure | Valeur relevée |
|---|---|
| Taux DGI du jour (API OSAT `dgi/currency/`) | **2 251,25 Fc/USD** (relevé 2026-12-08) |
| Boutiques / ventes / boutiques avec ventes / produits | 3 / 55 / 2 / 50 075 |
| Table `settings` | `setting_key` + `shop_id` (NULL = global) + `value`, UNIQUE `(setting_key, shop_id)` |
| Clés globales déjà en place | `fidelite_active`, `fidelite_seuil_fc`… (écrites par `FideliteController`, `shop_id = NULL`) |
| Clé `tax_rate` | présente (shop 1 = 16) mais **lue nulle part** — clé morte, ne pas s'appuyer dessus |
| Groupes de TVA (`taxes`) | 18 groupes (B=16 %, C=5 %, Q=50 %, R=20 %) — **rien à voir** avec le taux de change |

### Où le taux est lu aujourd'hui (8 rendus + 3 payloads)

| # | Emplacement | Rôle |
|---|---|---|
| P1 | `public/assets/js/app.js:70` → `let USD_RATE = 0` | variable globale unique |
| P2 | `public/assets/js/app.js:99` → `loadCurrencyRate()` → `GET /api/currency` | chargeur (cache localStorage 30 min) |
| P3 | `public/assets/js/app.js:1799` → `rate:` | **payload envoyé à la DGI** (caisse) |
| P4 | `public/assets/js/app.js:2197-2203` | aperçu /caisse (« TAUX DU JOUR » + « Equivalent en USD ») |
| P5 | `public/assets/js/app.js:3750-3753` | duplicata (historique → `renderServiceBillContent`) |
| P6 | `public/assets/js/caisse-calculatrice.js:79-96, 225` | calculatrice de caisse (taux + libellé) |
| P7 | `public/assets/js/hotel-facturation.js:839, 890-891, 1863` | facturation hôtel (lignes + payload) |
| P8 | `public/assets/js/recharges.js:547, 1754-1759` | recharges (payload + lignes) |
| P9 | `app/views/facture.php:511, 583-584, 655-666` | facture /facture (page publique) |
| P10 | `app/views/facture-ticket.php:624, 711-712, 803-812` | ticket public /facture?ref= |

> `app/Services/PayrollExchangeRateService.php:24` lit l'API OSAT **en direct** (barème IRT) :
> il ne passe pas par `/api/currency`. **Il doit rester sur le taux officiel** quelle que soit
> l'option du super_admin → ne pas modifier `/api/currency` lui-même.

---

## 2. Ce que ça change dans la vraie vie

- **Le super_admin** ouvre `/parametres` (carte « Taux de change »), choisit la source
  (« Taux DGI officiel » ou « Mon taux ») et saisit le taux qu'il pratique
  (ex. 2 300 Fc/USD). Un interrupteur global, valable pour toutes les boutiques.
- **Le caissier** ne voit aucun changement de pose : le panier, la calculatrice et les
  tickets calculent dans le même franc. Ce qui change, c'est la **valeur** de l'équivalent
  en USD et le libellé affiché dans la calculatrice (« taux DGI du jour » → « taux maison »).
- **Le client** ne voit **pas** de taux personnalisé sur sa facture : c'est le point
  demandé — un taux non officiel n'a rien à faire sur un document fiscal.

---

## 3. Architecture (4 couches)

```
config (settings, shop_id NULL)
   └── taux_change_source   : 'dgi' | 'super_admin'
   └── taux_change_super_admin : float (1 USD = X Fc)

résolveur pur  App\Services\TauxChangeService::resolve(config, tauxOfficiel)
   → { rate, source, showOnInvoice, label }

serveur  GET /api/taux-change   (lecture, tous rôles connectés)
         POST /api/taux-change  (écriture, super_admin seulement)
         POST /api/dgi          → **écrase `rate` dans le payload DGI** et
                                  **ajoute `rate_changed: true`** (le navigateur ne décide pas)

client   window.TAUX_CHANGE + `USD_RATE` (dérivé) → tous les rendus existants suivent
```

**Règle de montant** : le taux ne change **aucun montant en francs** (le TTC facturé reste
celui que renvoie la DGI via `DgiAmountsService`). Il change l'**équivalent en USD** et le
taux transmis à la DGI. C'est ce qui rend la feature sans risque comptable.

---

## 4. Fichiers à créer / modifier

### Lot 1 — Configuration (super_admin)

| Fichier | Action |
|---|---|
| `app/Services/TauxChangeService.php` | **nouveau** — résolveur pur, sans BDD dans `resolve()` (testable) |
| `app/Services/OfficialCurrencyService.php` | **nouveau** — fetch API OSAT + cache session 6 h (extrait de `PayrollExchangeRateService`, qui délègue) |
| `app/controllers/TauxChangeController.php` | **nouveau** — `index()` (GET, `requireAuth`) + `update()` (POST, `requireSuperAdmin` + `logAudit`) |
| `app/controllers/SettingsController.php:23` | ajouter `taux_change_source` + `taux_change_super_admin` à `PARAMETRES_GLOBAUX` (empêche un `admin` d'écrire une ligne par boutique qui masquerait la valeur globale) |
| `routes/api.php` | `Router::get('/api/taux-change', …)` (hors politique de page) + `Router::post('/api/taux-change', …, 'parametres')` |
| `app/views/parametres.php` | nouvelle carte super_admin (copie du gabarit « Fidélité », lignes 566-645) : select source + input taux + bouton + statut |
| `app/controllers/PageController.php:1689` | passer la config à la vue (`$data['tauxChange']`) |

> **Aucune migration** : les 2 clés vivent dans la table `settings` existante
> (`setting_key` + `shop_id` + `value`), comme les paramètres de fidélité.

### Lot 2 — Câblage côté POS

| Fichier | Action |
|---|---|
| `routes/api.php:565` (POST `/api/dgi`) | **écraser `$input['rate']`** par le taux effectif et **poser `$input['rate_changed'] = true`** quand le taux vient du super_admin (le navigateur ne décide pas ; l'API distante est prévenue que le taux n'est pas l'officiel) |
| `public/assets/js/app.js:99` | `loadCurrencyRate()` → appelle `/api/taux-change`, sets `USD_RATE = data.rate`, met `window.TAUX_CHANGE = data` (cache localStorage **incluant la source**, invalidée si la source change) |
| `public/assets/js/app.js:1799` | inchangé (`USD_RATE` devient le taux effectif) |
| `public/assets/js/app.js:2197-2203`, `3750-3753` | masquer les deux lignes quand `TAUX_CHANGE.source === 'super_admin'` |
| `public/assets/js/caisse-calculatrice.js:79-96, 225` | utiliser le taux effectif ; libellé « taux super_admin » vs « taux DGI du jour » ; la clé de cache doit inclure la source |
| `public/assets/js/hotel-facturation.js:890-891`, `public/assets/js/recharges.js:1754-1759` | mêmes masquages (le payload suit `USD_RATE`) |

### Lot 3 — Factures (aperçu / finale / duplicata / pages publiques)

> **D4 tranché : le taux du duplicata vient de l'API** (au moment de l'impression /
> de la consultation), **pas** d'un snapshot figé sur la vente. Conséquence directe :
> **aucune colonne de taux n'est ajoutée à `ventes`**, et le lot 3 se réduit au masquage
> des lignes + la lecture du taux courant.

| Fichier | Action |
|---|---|
| `app/controllers/SaleController.php` (création de vente) | **rien à écrire** : le taux n'est pas figé (D4). Le serveur continue de ne décider que des montants (`DgiAmountsService`) |
| `app/views/facture.php:511, 583-584` | taux = taux courant lu côté serveur ; **les deux lignes sont masquées** si la source effective est `super_admin` |
| `app/views/facture-ticket.php:624, 711-712` | idem |
| `public/assets/js/app.js:3614` (`renderServiceBillContent`, duplicata) | idem : taux courant + masquage. **Attention** : cette fonction rend le duplicata **au moment de l'impression** et relit la facture auprès de la DGI (`/api/service-bill`) — le taux affiché est donc celui du moment, ce qui est exactement le comportement voulu |
| `public/assets/js/hotel-facturation.js:890-891`, `public/assets/js/recharges.js:1754-1759` | idem |

**Ce qui disparaît du plan** (conséquence de D4) :

- ❌ `migrations/2026_12_08_taux_change_vente.sql` — **plus de migration** : pas de colonne
  sur `ventes`, pas de colonne sur `ventes_archive`.
- ❌ `app/models/Sale.php:18` — l'`INSERT INTO ventes` reste inchangé.
- ❌ `scripts/archive_data.php:45-53` — **inutilisé** : la liste de colonnes explicites
  reste conforme, l'archivage mensuel ne casse pas.

**Ce que D4 implique sur le plan fonctionnel** :

- Une facture réimprimée un mois plus tard affiche le **taux en vigueur ce jour-là**, pas
  celui de l'émission. C'est cohérent avec le reste du ticket (les totaux, eux, restent
  ceux de la DGI : `ventes.total`).
- La trace « quel taux était appliqué à cette vente » n'existe plus en base. Si tu la
  veux, il faudra une colonne `ventes.taux_change` (et le lot 3 repousse d'un cran) :
  je le signale, je ne l'ajoute pas.

**Pages publiques** `/facture` et `/facture?ref=` : le taux y est déjà lu par
`loadCurrencyRate()` côté client (`facture.php:655`, `facture-ticket.php:803`), donc le
masquage passe par le même chemin que les autres écrans.

### Tests

| Fichier | Action |
|---|---|
| `tests/Unit/TauxChangeServiceTest.php` | **nouveau** — résolveur pur : source, repli, masquage, seuil de validité |
| `tests/Integration/TauxChangeConfigTest.php` | **nouveau** — `POST /api/taux-change` : super_admin ok / `admin` 403 / écriture globale (`shop_id IS NULL`) / résolution effective |
| `tests/js/…` | réutiliser le harnais `node --test` du noyau calculatrice si le noyau change (il n'a pas à changer : `convert(amount, rate, unit)` reçoit déjà le taux en paramètre — `public/assets/js/caisse-calculatrice-core.js:55, 86`) |

---

## 5. Séquence et charge

| Lot | Contenu | Charge | Fenêtre |
|---|---|---|---|
| 1 | Config + API + carte `/parametres` | 1 soirée | ~2 jours |
| 2 | Résolution serveur + payload DGI + caisse + calculatrice | 1 soirée | ~3 jours |
| 3 | Masquage des lignes de taux (factures, duplicata, hôtel, recharges) | 0,5 soirée | ~1 jour |

Total ≈ **1 semaine et demie calendaires** (≈ 0,35 mois), en soirées/week-end, hors
revalidation DGI. **Aucune migration n'est nécessaire** (D4 : pas de snapshot sur `ventes`).

---

## 6. Pièges réels de ce dépôt (mesurés, pas supposés)

1. **Le navigateur ne décide pas d'un montant** (`DgiAmountsService` : la DGI fait foi).
   Le taux doit être résolu **serveur**, sinon le ticket et le payload DGI divergent.
2. **`/api/currency` ne doit pas être modifié** : `PayrollExchangeRateService` (barème IRT)
   lit l'API OSAT en direct ; le payroll doit rester sur le taux officiel.
   → créer `OfficialCurrencyService` et faire déléguer `PayrollExchangeRateService`.
3. **Cache localStorage 30 min** (`app.js:74-95`, `caisse-calculatrice.js:30-31`) : la
   source fait partie de la donnée à cacher, sinon un basculement super_admin / DGI met
   jusqu'à 30 min à se voir.
4. **`USD_RATE` peut valoir 0** (API hors service) ⇒ `total / USD_RATE` → `Infinity`
   (déjà documenté : `docs/CALCUL_TTC_TS.md`, constat A12). Le nouveau chemin doit
   garder le garde-fou `rate > 0`.
5. **Clés `settings` globales** : `Settings::get($key, $shopId)` lit d'abord la ligne de
   boutique. Une ligne par boutique écrite par un `admin` masquerait la valeur globale
   → les 2 clés doivent être dans `PARAMETRES_GLOBAUX`.
6. **Le duplicata** (`app.js:3614`) est re-rendu **au moment de l'impression** et relit
   la facture auprès de la DGI (`/api/service-bill`) : le taux affiché est donc celui
   **du moment** (D4). Aucun snapshot n'est nécessaire.
7. **Pages publiques** (`/facture?ref=`, `/facture-client/`) : `/api/currency` exige une
   session (401) → le taux y vaut 0 et la ligne affiche « - ». La nouvelle source de
   vérité (`/api/taux-change`) doit donc rester **lisible par une session authentifiée**
   et le mode super_admin masque la ligne de toute façon.
8. **Le `rate` envoyé à la DGI n'est pas validé par OSAT de notre côté** : à vérifier
   en observation (voir lot 2) — si OSAT le renvoie en écho, on compare sa valeur
   à celle envoyée pour prouver que le taux maison n'est pas « corrigé » en aval.

---

## 7. Décisions : état après ton arbitrage

| # | Question | Décision | Statut |
|---|---|---|---|
| D1 | Le taux maison remplace-t-il le `rate` envoyé à la DGI ? | **Oui**, accompagné de `rate_changed: true` dans le payload (le serveur le pose, l'API distante est prévenue que le taux n'est pas l'officiel) | **tranché** |
| D2 | Quelles lignes disparaissent quand le taux vient du super_admin ? | **« TAUX DU JOUR » ET « Equivalent en USD »** | **tranché** |
| D3 | Sur quels écrans le masquage s'applique-t-il ? | **Caisse + hôtel + recharges + pages publiques `/facture` et `/facture?ref=`** | **tranché** |
| D4 | Taux affiché sur une facture **réimprimée** | **B : le taux vient de l'API au moment de l'impression** (le duplicata est relu auprès de la DGI à ce moment-là) | **tranché** |
| D5 | Le taux maison s'applique-t-il à **toutes** les boutiques ? | A : global (comme la fidélité) / B : par boutique | **à confirmer** — recommandation : A |
| D6 | Seuils de validité du taux saisi | A : aucun / B : refus si < 1000 ou > 10 000 | **B**, applicable seul | posé dans le plan |

### Conséquence technique de `rate_changed`

- Le champ est posé **côté serveur** (`routes/api.php:565`), jamais par le navigateur :
  un client qui l'enverrait lui-même ne peut pas forcer le flag.
- Il est transmis **tel quel** à OSAT (le proxy forwarde le JSON complet,
  `routes/api.php:622` → `curl` + `json_encode($input)`) : rien à ajouter au proxy,
  seulement une clé de plus dans le payload.
- OSAT n'est pas modifié : le flag **prévient**, il ne change rien côté distant. Si OSAT
  l'ignore, le comportement est identique à D1 sans le flag ; si OSAT le refuse, on le
  verra en observation (lot 2) et on repassera à D1-B.
- Contraste à garder en tête : la clé `rate` est déjà envoyée par le front
  (`app.js:1799`) et le proxy l'écrase. `rate_changed` suit la même règle — une seule
  source de vérité, le serveur.
- Si OSAT renvoie le taux en écho dans sa réponse, on compare `response.rate` à
  `rate` envoyé pour prouver que le taux maison n'a pas été « corrigé » en aval.

---

## 8. Ce qu'il ne faut PAS faire

- ❌ **Ne pas modifier `/api/currency`** : le payroll IRT s'y accroche (mesuré :
  `PayrollExchangeRateService` lit l'API OSAT, pas le proxy).
- ❌ **Ne pas laisser le navigateur décider** : `rate` dans le payload DGI doit être
  réécrit par le serveur (`routes/api.php:565`), pas par le front.
- ❌ **Ne pas toucher les montants** (`sous_total_ht`, `tva`, `total`) : ils viennent de
  la DGI (`DgiAmountsService::apply`). Le taux n'agit que sur l'équivalent USD.
- ❌ **Ne pas créer une 2ᵉ source de vérité** du taux : une variable PHP + une variable JS
  qui divergent ont déjà produit un « 0 Fc/USD » puis un `Infinity`.
- ❌ **Ne pas réutiliser la clé morte `tax_rate`** (TVA) pour le taux de change.
- ❌ **Ne pas ajouter de colonne de taux sur `ventes`** : D4 dit que le taux vient de
  l'API au moment de l'impression. Une colonne Snapshot créerait une deuxième
  vérité qui divergerait de l'affichage.

---

## 9. Critères d'acceptation (vérifiables)

1. `POST /api/taux-change` avec un compte `admin` → **403** ; avec `super_admin` → 200 et
   écriture `settings.shop_id IS NULL`.
2. `GET /api/taux-change` renvoie `{ rate, source, show_on_invoice }` cohérent avec la
   configuration, pour un caissier comme pour un super_admin.
3. Source = `super_admin` ⇒ `/caisse` (panier, aperçu, ticket final), le duplicata,
   `/facture`, `/facture?ref=`, `/hotel/facturation`, `/recharges` **n'affichent plus**
   aucune ligne de taux ni d'équivalent USD.
4. Source = `super_admin` ⇒ la calculatrice convertit au taux maison et son bandeau
   annonce la source (« 1 USD = X Fc · taux super_admin »), sans dépendre du réseau.
5. Source = `dgi` ⇒ comportement **strictement identique** à aujourd'hui (taux officiel,
   lignes visibles, 2 251,25 Fc/USD relevé le 2026-12-08).
6. Le payload envoyé à la DGI porte le taux effectif **et** `rate_changed: true` quand le
   taux vient du super_admin (vérifiable sur la requête `POST /api/dgi` — onglet Network).
7. Le duplicata affiche le taux **courant** (lu à l'impression) et, en mode super_admin,
   **aucune** ligne de taux ni d'équivalent USD.
8. `node --test tests/js/*.test.js` et `vendor/bin/phpunit` passent.
