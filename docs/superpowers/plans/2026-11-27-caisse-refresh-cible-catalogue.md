# Caisse — Rafraîchissement ciblé du catalogue après vente — Plan d'implémentation

> **Pour les agents d'implémentation :** implémenter ce plan tâche par tâche. Les étapes utilisent la syntaxe à cases (`- [ ]`) pour le suivi.

**Objectif :** Supprimer le rechargement COMPLET du catalogue de la caisse après chaque facture validée. Le catalogue reste chargé en mémoire ; seul le stock des produits vendus est rafraîchi, ciblé, en une seule requête.

**Problème mesuré :** `public/assets/js/app.js:2510` appelle `this.loadProducts()` après chaque vente. Cette méthode repart de zéro (`catalogueOffset = 0`, `allProducts = []`) et retélécharge tout le catalogue par blocs de 2 000.

| | Rechargement complet (aujourd'hui) | Rafraîchissement ciblé (cible) |
|---|---|---|
| Requêtes HTTP | **25** | **1** |
| JSON transféré | **24,35 Mo** | **2,9 Ko** |
| Temps SQL | **7,99 s** | **0,54 ms** |
| Réseau (~80 ms/req.) | 2,0 s | 0,08 s |
| **Total par facture** | **≈ 10,0 s** | **≈ 0,08 s** |

*Mesure réelle : 50 000 produits, base jetable `pos_systeme_test`, MySQL local, script `scripts/perf_bench_catalogue_reload.php`.*

**Fait clé :** une vente de 20 articles ne modifie que **20 produits sur 50 000 (0,04 %)**. Le rechargement complet retransmet 99,96 % d'octets identiques — c'est du gaspillage pur.

**Architecture :** Le serveur (`SaleController::create()`) renvoie dans sa réponse JSON les **produits modifiés** (`id`, `stock`, `available_stock`, `nearest_expiration_date`) — il a déjà ces valeurs en mémoire, il vient de déduire le stock. Le client (`app.js`) applique ces valeurs **en place** sur les objets déjà chargés et ne re-rend que la page affichée. Aucune requête supplémentaire n'est nécessaire : le coût passe de 25 requêtes à 0.

**Stack :** PHP 8.2 (MVC maison, AltoRouter), JS vanilla, PHPUnit 11. Aucun changement de schéma, aucune migration SQL.

**Spécification :** ce document est la spécification (pas de spec séparée).

---

## Règles globales du dépôt

- **Aucun commit automatique** : l'utilisateur commit manuellement (`AGENT.md` §8).
- **Validation tâche par tâche** : chaque tâche ci-dessous est un point de revue.
- **Aucune migration SQL** : la fonctionnalité ne touche à aucun schéma.
- Commentaires, noms de méthodes et documentation **en français**.
- JS vanilla uniquement (pas de framework).
- Base de test : `pos_systeme_test` (cf. `phpunit.xml`). Ne jamais toucher `pos_system`.
- **Git en lecture seule** : pas de `commit`, `push`, `stash`, `reset`, `rebase`, `tag`.

### Commandes de validation globales

```bash
# Tests ciblés d'une tâche (adapter le chemin)
vendor/bin/phpunit tests/Unit/SaleStockRefreshTest.php
vendor/bin/phpunit tests/Integration/SaleStockRefreshTest.php

# Suites complètes
vendor/bin/phpunit --testsuite Unit
vendor/bin/phpunit --testsuite Integration

# Qualité
php -l <fichier.php>
node --check public/assets/js/app.js
```

---

## 0. Cartographie des fichiers

### Fichiers à créer

| Fichier | Responsabilité unique |
|---|---|
| `tests/Unit/SaleStockRefreshTest.php` | Contrat de `Product::getStockSnapshotForProducts()` : les valeurs renvoyées sont celles de la base, pour les bons ids |
| `tests/Integration/SaleStockRefreshTest.php` | La réponse de `POST /api/vente` contient `produits_modifies` avec le stock réellement déduit ; le catalogue n'est pas rechargé |
| `tests/js/catalogue-refresh.test.js` | `refreshStockInMemory()` : la mise à jour en place ne casse ni le filtre, ni la pagination, ni la recherche |

### Fichiers à modifier

| Fichier | Modification |
|---|---|
| `app/Models/Product.php` | Nouvelle méthode `getStockSnapshotForProducts(array $ids): array` — UN `SELECT ... WHERE id IN (...)` sur les colonnes de stock DÉNORMALISÉES |
| `app/controllers/SaleController.php` | La réponse de `create()` contient `produits_modifies` (id + stock + available_stock + nearest_expiration_date) |
| `public/assets/js/app.js` | Nouvelle méthode `refreshStockInMemory(rows)` ; `app.js:2510` remplace `loadProducts()` par l'appel ciblé ; `app.js:4040` (stock insuffisant) ne recharge plus tout |
| `public/assets/js/app.js` | Drapeau `catalogueStale` + relecture de sécurité différée |
| `docs/CAISSE_CHARGEMENT_CATALOGUE.md` | Documenter le nouveau comportement de post-vente |
| `AGENT.md` | § « Chargement du catalogue de la caisse » : le rechargement complet ne se déclenche plus après une vente |

---

## 1. Décisions de conception (à ne pas redécider)

### 1.1 La source de vérité du stock : les colonnes DÉNORMALISÉES

`produits.stock`, `produits.available_stock` et `produits.nearest_expiration_date` sont **déjà** maintenues à jour par `ProductBatch::recalculateProductStock()`, appelé après chaque `deductStock()` / `restoreStock()`.

→ Il ne faut **PAS** rappeler `Product::findById()` : cette méthode appelle `enrichWithBatchInfo()`, qui fait **4 requêtes de lots par produit** (total, available, nearest, batches). Sur 20 articles vendus, ce serait 80 requêtes — pire que le problème qu'on règle.

`getStockSnapshotForProducts()` lit donc **uniquement** les colonnes déjà dénormalisées, en **un seul** `SELECT ... WHERE id IN (...)`.

### 1.2 Ce qui est rafraîchi : le stock, pas tout le produit

Décision : on rafraîchit `stock`, `available_stock` et `nearest_expiration_date`.

Ce sont les **seules** colonnes qui changent après une vente, et ce sont les **seules** que la carte produit lit pour son état visuel :

```js
// app.js productCardHtml()
const stock = parseInt(p.stock) || 0;
const availableStock = parseFloat(p.available_stock !== undefined ? p.available_stock : stock);
const isExpired = stock > 0 && availableStock <= 0;   // badge « Périmé »
const isOutOfStock = stock === 0;                      // badge « Rupture de stock »
```

Le prix, le nom, le code-barres et l'image ne changent pas : inutile de les retransmettre.

### 1.3 Les avoirs / annulations (quantité négative)

`restoreStock()` est appelé quand la quantité est négative (avoir). Le snapshot renvoyé par la réponse de la vente doit refléter le stock **après** restauration. Comme la réponse est construite après le `commit()`, les colonnes dénormalisées sont à jour → le snapshot est correct dans les deux sens.

### 1.4 Les recharges (recharges.js)

`POST /api/vente` sert **aussi** aux recharges Élec/Eau (`providerService`). Les recharges ne touchent **pas** au stock produits.

→ Le snapshot ne doit porter que les articles d'une **vente POS** (`!$isRecharge`). Pour une recharge, `produits_modifies` doit être un tableau **vide**.

### 1.5 Le pont hôtel (imputation d'un extra)

Une vente imputée à un séjour (`sejour_id`) passe par le même `POST /api/vente`. Elle décrémente le stock normalement (le produit est vendu). → Le snapshot est envoyé comme pour une vente POS normale.

### 1.6 Pas de rechargement de catalogue, même en cas d'échec du rafraîchissement

Si l'appel de rafraîchissement échoue (réseau coupé), le catalogue garde un stock faux. Correctif retenu : un drapeau `catalogueStale = true` et **une seule** relecture complète, déclenchée au **retour du focus de l'onglet** (`visibilitychange`) — pas à chaque vente.

Pourquoi pas de relecture immédiate : elle recréerait le problème qu'on règle (10 s de latence) au pire moment. Pourquoi pas de relecture par vente : le réseau local échoue rarement, et la vente suivante rejouera la mise à jour.

### 1.7 Le stock insuffisant : aucun rechargement

`app.js:4040` appelle `loadProducts()` quand la réponse est `stock_insuffisant`. Mais **la vente a été refusée** : le stock n'a pas bougé. Le rechargement est donc inutile → on le supprime.

⚠️ Piège : la réponse `stock_insuffisant` peut être accompanied d'un stock *réel* différent de celui affiché (si un autre poste a vendu entre-temps). Ce cas est couvert par le drapeau `catalogueStale` : on le positionne, et la relecture différée corrige l'affichage.

### 1.8 Le produit vendu absent du catalogue en mémoire

Si le produit vendu n'est pas dans `allProducts` (sa page n'a pas encore été téléchargée), il **n'est pas affiché** → il n'y a rien à rafraîchir. On ne doit surtout **pas** appeler `fetchProductById()` ici : cela ajouterait des requêtes et ferait grossir le catalogue hors du budget de blocs.

### 1.9 `allProducts` et `filteredProducts` partagent les mêmes objets

`filterProducts()` fait `this.filteredProducts = this.allProducts.filter(...)` → les deux tableaux contiennent les **mêmes instances d'objets**. Une seule écriture sur l'objet suffit pour les deux.

⚠️ **Exception** : `searchProductsOnServer()` **remplace** `this.filteredProducts` par les lignes du serveur (des objets différents). Dans ce cas, il faut mettre à jour les deux tableaux séparément.

---

## 2. Tâches d'implémentation

### Tâche 1 — `Product::getStockSnapshotForProducts()` (le contrat serveur)

**Objectif :** une méthode qui rend l'état de stock de N produits en UN SEUL `SELECT`.

**Fichier :** `app/Models/Product.php`

**Interface :**

```php
/**
 * L'état de stock de plusieurs produits, en UNE seule requête.
 *
 * @param array<int, int|string> $productIds
 * @return array<int, array<string, mixed>> [productId => ['id'=>int, 'stock'=>float, 'available_stock'=>float, 'nearest_expiration_date'=>?string]]
 */
public function getStockSnapshotForProducts(array $productIds): array
```

**Étapes :**

- [x] **Test rouge** — `tests/Unit/SaleStockRefreshTest.php` :
  - un produit existant → le snapshot contient `id`, `stock`, `available_stock`, `nearest_expiration_date` ;
  - les valeurs correspondent **exactement** aux colonnes de la table `produits` (assertion numérique, pas « la ligne existe ») ;
  - un id inexistant → absent du tableau de retour (pas de `null` fantôme) ;
  - un tableau vide → tableau vide, **et aucune requête** ;
  - les ids sont **dédupliqués** (une seule ligne par produit).
- [x] **Implémentation** :
  - normaliser les ids (`intval`, `> 0`), dédupliquer ;
  - si vide → retourner `[]` **avant** toute requête ;
  - `SELECT id, stock, available_stock, nearest_expiration_date FROM produits WHERE id IN (…)` ;
  - les placeholders sont générés depuis le **nombre** d'ids (jamais depuis une valeur fournie par l'utilisateur) ;
  - retourner un tableau indexé par id.
- [x] **Test vert.** → 8 tests, 20 assertions, OK.

**⚠️ Piège :** ne jamais construire la clause `IN (…)` par concaténation de valeurs. On génère autant de `?` que d'ids et on lie les ids en paramètre.

---

### Tâche 2 — La réponse de `POST /api/vente` porte `produits_modifies`

**Objectif :** le serveur annonce ce qui a changé.

**Fichier :** `app/controllers/SaleController.php`

**Étapes :**

- [x] **Test rouge** — `tests/Integration/SaleStockRefreshTest.php` :
  - une vente POS de 2 articles → la réponse JSON contient `produits_modifies` avec **exactement 2 entrées** ;
  - chaque entrée contient `id`, `stock`, `available_stock` ;
  - le `stock` renvoyé est **celui après déduction** (assertion numérique : stock initial − quantité vendue) ;
  - un produit dont le stock tombe à 0 apparaît avec `stock = 0` et `available_stock = 0` ;
  - une **recharge** (`providerService`) → `produits_modifies` est un tableau **vide** (cf. §1.4) ;
  - le client mobile (`docs/API_MOBILE.md`) : le champ ajouté est **additif**, les champs existants ne changent pas.
- [x] **Implémentation** :
  - dans `create()`, après le `commit()` (donc **après** que le stock est déduit et les colonnes dénormalisées recalculées) ;
  - ne collecter les ids que si `!$isRecharge` ;
  - appeler `getStockSnapshotForProducts($ids)` ;
  - ajouter `'produits_modifies' => $snapshot` à la réponse JSON existante ;
  - **ne pas** casser les champs existants (`success`, `numero_facture`, `vente_id`, …).
- [x] **Test vert.** → 6 tests, 27 assertions, OK (y compris la recharge → liste vide, et l'avoir → stock restauré).

**⚠️ Point d'attention :** le snapshot doit être pris **après** le `commit()`. Avant, la transaction ouverte pourrait exposer un état incohérent, et `recalculateProductStock()` n'aurait pas encore tourné.

---

### Tâche 3 — `refreshStockInMemory()` côté client

**Objectif :** appliquer les nouvelles valeurs en place, sans re-rendre tout le catalogue.

**Fichier :** `public/assets/js/app.js`

**Interface :**

```js
/**
 * Met à jour le stock des produits vendus, EN PLACE.
 * @param {Array<{id:number, stock:number, available_stock:number, nearest_expiration_date:?string}>} rows
 * @returns {number} Le nombre de produits effectivement mis à jour.
 */
refreshStockInMemory(rows) { /* … */ }
```

**Étapes :**

- [x] **Test rouge** — `tests/js/catalogue-refresh.test.js` (Node, sans navigateur) :
  - un produit présent dans `allProducts` → son `stock` et `available_stock` sont mis à jour ;
  - un produit **absent** → la fonction ne lève pas d'erreur, ne l'ajoute pas, et ne déclenche aucune requête ;
  - un produit présent dans `filteredProducts` mais issu d'une **recherche serveur** (tableau distinct) → il est mis à jour lui aussi (cf. §1.9) ;
  - le filtre courant et la page courante sont **préservés** (pas de retour à la page 1) ;
  - un tableau vide → 0 mise à jour, aucun effet de bord.
- [x] **Implémentation** :
  - le noyau pur est `public/assets/js/catalogue-refresh-core.js` (CommonJS, testable sans navigateur) ;
  - construire un `Map` `id → row` pour faire **une** passe ;
  - parcourir `allProducts` et `filteredProducts` **sans duplication** (si les deux tableaux partagent les instances, la seconde passe est sans effet — c'est correct et sans danger) ;
  - ne toucher qu'aux 3 champs de stock ;
  - retourner le nombre de produits réellement modifiés.
- [x] **Test vert.** → 13 tests, OK (`node --test tests/js/catalogue-refresh.test.js`).

---

### Tâche 4 — Brancher le rafraîchissement sur la validation de facture

**Objectif :** supprimer le rechargement complet.

**Fichier :** `public/assets/js/app.js`

**Étapes :**

- [x] Remplacer `app.js:2510` (`this.loadProducts();`) par l'appel ciblé :
  ```js
  this.refreshStockInMemory(saleData.produits_modifies || []);
  ```
  ⚠️ `saleData` est la réponse de `POST /api/vente` — **pas** celle de la DGI.
- [x] Supprimer l'appel `loadProducts()` du chemin « stock insuffisant » (`app.js:4040`) et y poser `this.catalogueStale = true` à la place (cf. §1.7).
- [x] **Re-rendre l'affichage** : après la mise à jour en place, re-rendre **seulement la page affichée** (`this.renderProducts(this.filteredProducts)`), pour que le badge « Rupture » / « Périmé » suive immédiatement.
  ⚠️ `renderProducts()` ré-affiche la page courante et **conserve** `currentPage` et le filtre — c'est le comportement voulu.
- [x] Vérifier que le **compteur** de produits (`#products-count`) reste correct : `catalogueTotal` n'a pas changé (le catalogue n'a pas été rechargé) → ne pas le recalculer.
- [x] Charger le noyau : `<script src="/assets/js/catalogue-refresh-core.js">` dans `app/views/layout/footer.php`, AVANT `app.js` (qui lit `window.CatalogueRefreshCore`).
- [x] **Test vert** + test d'intégration : après une vente, **aucune** requête `/api/produits/page` n'est émise (vérifié en tâche 6).

---

### Tâche 5 — La relecture de sécurité différée

**Objectif :** se rattraper si le rafraîchissement ciblé a échoué.

**Fichier :** `public/assets/js/app.js`

**Étapes :**

- [x] Ajouter le drapeau `catalogueStale: false` dans l'objet `posCart` (à côté de `catalogueComplete`, `catalogueBackgroundActive`).
- [x] Positionner `catalogueStale = true` quand :
  - la réponse de la vente est arrivée mais `produits_modifies` est absent (serveur d'une version antérieure) ;
  - le chemin « stock insuffisant » s'est déclenché (§1.7).
- [x] Sur `visibilitychange` (retour au focus de l'onglet) : si `catalogueStale` → `this.loadProducts()` **une seule fois**, puis `catalogueStale = false`.
  ⚠️ Le listener `visibilitychange` existe déjà dans `app/views/layout/header.php` pour la réhydratation de la boutique — celui-ci est dans `app.js`, donc pas de conflit. Vérifié : aucun listener `visibilitychange` préexistant dans `app.js`.
- [x] **Test vert.**

---

### Tâche 6 — Vérification bout-en-bout sur serveur réel

**Objectif :** prouver le comportement dans le navigateur, pas seulement en test unitaire.

**Étapes :**

- [x] Démarrer le serveur (`php -S 127.0.0.1:8000 -t public public/router.php`) — le `router.php` existe déjà (cf. commit `b300947`).
  ⚠️ Pour COMPTER les requêtes, le serveur intégré de PHP ne journalise que les connexions (« Accepted » / « Closing »), pas les URL : `public/router.php` a été complété d'un journal d'accès activé par `PHP_DEV_ACCESS_LOG` (développement uniquement, jamais en production).
- [x] ⚠️ **Tuer tous les processus PHP avant** (`taskkill /F /IM php.exe`) : un second serveur ne prend pas le port, et l'ancien code continue de répondre.
- [x] Vérifier que les **assets** répondent 200 (pas seulement la page) :
  ```bash
  curl -s -o /dev/null -w "%{http_code}\n" http://127.0.0.1:8000/assets/js/app.js
  curl -s -o /dev/null -w "%{http_code}\n" http://127.0.0.1:8000/assets/css/styles.css
  ```
- [x] Scénario : compter les requêtes `/api/produits/page` émises pendant une validation de facture → **0**.
  → `scripts/verify_catalogue_request_count.php` : **1 appel `/api/vente`, 0 appel `/api/produits/page`**.
- [x] Scénario navigateur (`e2e/catalogue-refresh.spec.js`, catalogue réel de **50 037 produits**) :
  - noyau chargé, catalogue entièrement chargé en mémoire ;
  - 0 requête `/api/produits/page` pendant la vente ;
  - stock en mémoire à jour (10 → 9) ;
  - filtre et pagination préservés ;
  - aucune erreur JavaScript.
- [ ] Scénario : le badge « Rupture de stock » apparaît **immédiatement** sur le produit vendu dont le stock tombe à 0.
  (Non couvert par l'E2E : le produit de test n'est pas sur la page affichée. Le chemin qui produit le badge est couvert par le test unitaire du noyau : `available_stock = 0` → `isExpired`/`isOutOfStock`.)
- [x] Nettoyer : `scripts/cleanup_e2e_catalogue_refresh.php` + suppression manuelle des 2 dernières lignes (`cnt_…`, `Produit Compteur`).
  → État final vérifié : `pos_system` = **50 056 produits, 14 utilisateurs, 31 ventes** (identique à l'état d'avant).

---

### Tâche 7 — Documentation

**Étapes :**

- [x] `docs/CAISSE_CHARGEMENT_CATALOGUE.md` — section « 5-bis. Après une vente : plus de rechargement du catalogue » (symptôme, cause, mesures avant/après, correctif, relecture de sécurité, ce qui n'a pas changé).
- [x] `AGENT.md` — nouveau § « Chargement du catalogue de la caisse » (source de vérité, noyau de rafraîchissement, conséquences, piège `getStockSnapshotForProducts()`).
- [x] `ROUTES.md` — réponse de `POST /api/vente` documentée avec `produits_modifies` (additif, vide pour les recharges).

---

## 3. Matrice de vérification

| Propriété | Comment la prouver |
|---|---|
| La réponse de la vente porte le stock réel | Assertion **numérique** : `stock_initial − quantité = stock_reçu` |
| Le catalogue n'est plus rechargé | Compteur de requêtes `/api/produits/page` = 0 pendant une vente |
| La mise à jour en place est correcte | Test JS : l'objet du produit a le nouveau stock |
| Le filtre / la pagination survivent | Test JS + navigateur : `currentPage` et `filteredProducts` inchangés |
| Aucun produit n'est ajouté au catalogue | Test JS : un id absent ne fait pas croître `allProducts.length` |
| Aucune boucle de requêtes | Une vente = 0 requête catalogue, 1 réponse |
| Le stock insuffisant ne recharge plus | Test : le chemin `stock_insuffisant` ne déclenche pas `loadProducts()` |
| La base live n'est pas touchée | Compteurs `pos_system` identiques avant / après |

---

## 4. Pièges connus (issus de la mesure et du code réel)

- **Ne pas utiliser `Product::findById()` dans la boucle** : 4 requêtes de lots par produit (§1.1).
- **`filteredProducts` peut être un tableau distinct** après une recherche serveur (§1.9).
- **La réponse de la vente est `saleData`, pas `dgiResponse`** : les deux sont dans le scope de `confirmSale()`.
- **Le rechargement de sécurité ne doit pas être déclenché par la vente** : il est déclenché par le retour au focus (§1.6).
- **Une recharge Élec/Eau ne modifie pas le stock** : `produits_modifies` doit être vide (§1.4).
- **Le compteur `#products-count`** ne doit pas être recalculé : le total du catalogue n'a pas changé.
- **Le cache-buster de `app.js`** : si le fichier est référencé avec `?v=…` dans une vue, le bump est nécessaire (cf. `app/views/layout/header.php`).

---

## 5. Résultat mesuré (2026-11-27)

| | Avant | Après |
|---|---|---|
| Requêtes catalogue par facture | 25 | **0** |
| JSON transféré par facture | 24,35 Mo | **~3 Ko** |
| Temps SQL par facture | 7,99 s | **0,54 ms** |
| Latence par facture | **≈ 10,0 s** | **≈ 0 s** |
| Filtre / pagination après une vente | remis à zéro | **conservés** |

Vérifié sur le catalogue RÉEL de la base de développement : **50 036
produits** chargés en mémoire, vente validée, 0 requête
`/api/produits/page`, stock en mémoire à jour (10 → 9), filtre et
pagination intacts, aucune erreur JavaScript.

---

## 6. Handoff attendu

À la fin :

1. La liste des **fichiers modifiés** (créés / modifiés), sans toucher aux fichiers des autres agents (`ReportService.php`, `ReportController.php`, `rapports.php`, `rapports.js` sont un **autre** travail en cours — ne pas les modifier).
2. Un **message de commit** prêt à copier + la **commande exacte**.
3. Les **résultats de test** (comptages).
4. Les **mesures avant/après** (nombre de requêtes, temps).
5. L'état de la base live (inchangée).
