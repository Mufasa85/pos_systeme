# Plan — Pagination serveur de la page `/historique`

**Statut :** implémenté — en attente de validation en conditions réelles
**Date :** 2026-12-10
**Module :** POS — page Historique des ventes
**Mesures :** MySQL 9.1.0, base `pos_system` (71 ventes) + base scratch `pos_scratch_*` (36 500 ventes, structure réelle copiée)

---

## 0. État de l'implémentation

| Étape | Statut | Livrable |
|---|---|---|
| Migration des 2 index | ✅ | `migrations/2026_12_10_ventes_pagination_index.sql` (appliquée, idempotente) |
| Modèle paginé | ✅ | `app/models/Sale.php` — `getSalesPage()`, `countSales()`, `getVendeurs()`, `searchArchivePage()` |
| Contrôleur | ✅ | `app/controllers/PageController.php` — `historique()` paginée |
| Vue | ✅ | `app/views/historique.php` — `<form GET>`, filtres serveur, barre de pagination |
| JS | ✅ | `public/assets/js/app.js` — `initHistoryFilters()` soumet le formulaire, `exportHistoryCSV()` vise `/api/export/ventes` |
| Archives | ✅ | `app/controllers/SaleController.php` + `app/models/Sale.php` — pagination keyset (au lieu de 100 lignes en un coup) |
| Export CSV | ✅ | `app/controllers/SaleController.php` — plage sargable + filtre vendeur |
| Tests | ✅ | `tests/Integration/SalePaginationTest.php` (13 tests) |
| Docs | ✅ | ce fichier |

**Vérifié :** 641 tests passent (0 échec) · recette navigateur (CDP) sur les 3 modes de
pagination · export CSV : 71 lignes · union des pages = liste complète, 0 doublon ·
migration rejouée 2× sur base scratch.

### Navigation rapide (ajout du 2026-12-10)

Comme sur `/caisse`, la barre de pagination comporte des **boutons numérotés**
avec ellipse (`1 … 11 12 13 … 22`) et un **champ « Aller à la page »**.

⚠️ Sauter à une page impose le **mode offset** : le keyset ne peut pas atteindre
une page arbitraire (il ne connaît que la borne basse de la page précédente).
Les boutons basculent donc l'URL en `?mode=offset&page=N` — mesuré : 43,7 ms à
`OFFSET 4 950`, acceptable pour un saut ponctuel.

Les filtres sont conservés par les deux mécanismes (boutons et champ), et le
numéro de page reste **indicatif** en keyset (transmis par l'URL, pas calculé).

---

## 0. Résumé

La page `/historique` charge **toutes** les ventes de la boutique et les rend
toutes en HTML, puis filtre **dans le navigateur**. Le coût est aujourd'hui
négligeable (71 ventes) mais il croît avec l'activité, pas avec le catalogue :
`ventes` n'est **pas** bornée, car le cron d'archivage n'est pas en place.

La correction est la même que celle déjà faite sur `/produits`,
`/alertes-lots` et `/produits/lots` : **pagination côté serveur**, filtres
côté serveur, tri `(date, id)` avec tie-breaker.

Aucun nouveau chemin d'URL, aucune nouvelle table. Le seul changement de
schéma est **deux index** sur `ventes`.

---

## 1. État mesuré (production)

| Mesure | Valeur | Source |
|---|---|---|
| Ventes en base | **71** (boutique 1 : 68 · boutique 2 : 3) | `SELECT COUNT(*)` |
| `ventes_archive` | **0** ligne | idem |
| Période couverte | 2026-11-18 → 2026-12-10 (22 jours) | `MIN/MAX(date)` |
| Débit observé | ≈ 3,2 ventes / jour | 71 / 22 |
| Vendeurs distincts | 2 | `COUNT(DISTINCT vendeur_id)` |
| `vendeur_id` NULL | 0 | idem |
| `date` NULL | 0 (mais colonne **NULLable**, défaut `CURRENT_TIMESTAMP`) | `SHOW COLUMNS` |
| Doublon `(date, shop_id)` | **1** : `2026-12-08 15:37:17` → ids 1434 + 1435 | `GROUP BY … HAVING` |
| Index `ventes` existants | `idx_vente_shop (shop_id)`, `vendeur_id`, `numero_facture` (UNIQUE), `idx_ventes_dgi_status`, … | `SHOW INDEX` |
| Cron archivage mensuel | **non installé** (`docs/PLAN_EVOLUTION_MULTI_BOUTIQUE.md:768`, case non cochée) | doc |

Conséquence : les ventes s'accumulent indéfiniment dans `ventes`. Le
« archivage » de 3 mois prévu par `scripts/archive_data.php` n'existe pas en
pratique.

**Projections (extrapolation linéaire, à 36 500 lignes pour mesurer) :**

| Débit | 1 an | HTML rendu (1 035 o/ligne) |
|---|---|---|
| 3,2 v/j (aujourd'hui) | 1 175 lignes | ≈ 1,2 Mo |
| 10 v/j | 3 650 lignes | ≈ 3,8 Mo |
| 30 v/j | 10 950 lignes | ≈ 11 Mo |
| 100 v/j | 36 500 lignes | ≈ 36 Mo |

---

## 2. Le problème, couche par couche

### 2.1 SQL — aucune borne

`app/models/Sale.php:63` — `getAllSales($shopId)` :

```sql
SELECT v.*, COALESCE(u.nom_complet, …) as nom_vendeur, c.nom_client, …
FROM ventes v
LEFT JOIN utilisateurs u ON v.vendeur_id = u.id
LEFT JOIN clients c ON v.client_id = c.id
LEFT JOIN type_client tc ON c.type_client_id = tc.id
WHERE v.shop_id = ?
ORDER BY v.date DESC          -- ← aucun LIMIT
```

Appelé par **3** pages : `historique()` (`PageController.php:1317`),
`dashboard()` (`:204`), `analytics()` (`:1458`).

Mesuré sur 36 500 ventes (scratch, structure réelle) :

| Requête | Sans index candidat | Avec les 2 index recommandés |
|---|---|---|
| Page 1 (admin) | **170,5 ms** | **0,67 ms** |
| Page 100 (`OFFSET 4 950`) | 108,7 ms | 17,6 ms |
| Keyset | 69,3 ms | 0,66 ms |
| Filtre date (plage) | 108,7 ms | 0,51 ms |
| Filtre vendeur | 60,8 ms | 0,70 ms |
| Recherche N° facture (préfixe) | 1,1 ms | 0,69 ms |
| `COUNT(*)` + filtres | 18,1 ms | 25,3 ms |
| Super_admin page 1 | 58,5 ms | 0,73 ms |
| Super_admin keyset | 63,0 ms | 0,78 ms |

### 2.2 HTML — tout est rendu

Mesuré sur les lignes réelles (71 ventes, gabarit de la vue) : **1 035
octets par `<tr>`** (9 colonnes + attributs `data-*` + SVG).

| Volume | HTML |
|---|---|
| 50 lignes (page) | 50,5 Ko |
| 29 200 lignes | 28,8 Mo |
| 36 500 lignes | 36,0 Mo |

### 2.3 Navigateur — le filtre parcourt tout le DOM

`public/assets/js/app.js:5313` — `initHistoryFilters()` fait
`$$('#page-history tbody tr[data-invoice]')` puis, **à chaque frappe**,
3 lectures de `dataset` + 1 écriture de `style.display` par ligne.

→ **109 500 opérations DOM par frappe** à 36 500 lignes.

Et le filtre ne peut pas être honoré par une pagination : c'est un filtre
appliqué **après** le tri/limite serveur, donc les résultats hors page
disparaissent sans que l'utilisateur le sache.

### 2.4 Poids de la projection

`SELECT v.*` + 3 jointures = **2 117 octets/ligne** (59 Mo pour 29 200 lignes).
La projection ciblée (10 colonnes réellement affichées) = **368 octets/ligne**
(10,7 Mo pour 29 200 lignes, 18,4 Ko pour 50 lignes).

### 2.5 Export CSV — défaut fonctionnel à corriger dans le même lot

`public/assets/js/app.js:5371` — `exportHistoryCSV()` exporte **les lignes
visibles du DOM**. Avec une pagination serveur, « CSV » ne contiendrait plus
que les 50 lignes de la page courante : un export fiscal **silencieusement
tronqué**.

Il existe déjà un endpoint serveur complet : `GET /api/export/ventes?from=…&to=…`
(`routes/api.php:258` → `SaleController::exportCsv()`), avec le même
requêchage. La vue contient d'ailleurs une copie locale de `exportHistoryCSV`
(`app/views/historique.php:165`) qui pointe vers cet endpoint — mais elle est
**écrasée** par `app.js`, chargé plus tard (ordre de rendu : header → vue →
footer ; `app.js` est dans le footer). Le comportement actuel est donc celui de
`app.js`, pas celui de la vue.

---

## 3. Recommandation

### 3.1 Architecture (5 couches, dans l'ordre)

```
app/models/Sale.php          + getSalesPage(array $filtres, int $limit, int $offset, ?int $shopId)
                             + countSales(array $filtres, ?int $shopId)
                             → une seule source de WHERE, réutilisée par la page ET par le count
app/controllers/PageController.php
                             historique() : lit ?page ?limit ?search ?date ?vendeur_id ?shop_id
                             → passe le contexte à la vue (total, pages, page courante)
app/views/historique.php     <form method="GET"> (filtres) + 1 page de lignes + barre de pagination
public/assets/js/app.js      initHistoryFilters() devient un rechargement de page (GET)
                             exportHistoryCSV() pointe vers /api/export/ventes (filtres transmis)
migrations/2026_12_10_ventes_pagination_index.sql
                             + idx_ventes_shop_date_id (shop_id, date, id, vendeur_id)
                             + idx_ventes_date_id (date, id)
```

**Réutilisation du vocabulaire existant** (ne pas inventer une UI parallèle) :

- barre de pagination : `.products-pagination` / `.pagination-info` /
  `.pagination-buttons` / `.pagination-page` (`public/assets/css/styles.css:1345-1412`),
  markup copié de `app/views/alertes-lots.php:90-118` ;
- filtres en `<form method="GET">` : `app/views/produits.php:65-90` ;
- keyset + pile de bornes : `app/views/produits-lots.php:52-268` et
  `app/controllers/ProductBatchController.php:149-204` ;
- modèle de test : `tests/Integration/ProductBatchKeysetPaginationTest.php`.

### 3.2 Le tri et le tie-breaker

```sql
ORDER BY v.date DESC, v.id DESC
```

`v.id` est **obligatoire** : la production contient déjà un doublon
`(date, shop_id)` (`2026-12-08 15:37:17`, ids 1434 et 1435). Sans tie-breaker,
la pagination saute ou répète une ligne d'une page à l'autre.

### 3.3 Keyset par défaut, OFFSET en option

Même contrat que les lots (`ProductBatch::getPage()`) :

- `mode=keyset` (défaut) : la page suivante est obtenue en envoyant la
  dernière paire `(date, id)` affichée. Coût **constant** (0,66 ms à n'importe
  quelle profondeur).
- `mode=offset` : pour un lien profond « aller à la page N ». Coût mesuré
  super_admin : 37,6 ms à `OFFSET 450`, 43,7 ms à `OFFSET 4 950`,
  64,6 ms à `OFFSET 30 000` — acceptable, mais pas constant.

Le keyset s'implémente en **URL** (paramètre `cursor`), pas en pile JS :
l'URL reste partageable, le bouton « Précédent » du navigateur reste
cohérent, et le « Précédent » se résout avec une **pile de bornes côté
serveur** (session ou paramètre `cursor` dans l'URL). C'est plus simple que
la pile JS des lots et cela rend chaque page directement partageable par URL.

### 3.4 Les filtres passent au serveur

| Filtre | Aujourd'hui | Proposition | Mesure (36 500 lignes) |
|---|---|---|---|
| N° facture | `includes()` (infixe) dans le DOM | **préfixe + exact**, avec repli infixe si le préfixe ne rend rien | préfixe **0,7 ms** (index UNIQUE, `type=range`) · infixe **45–106 ms** (scan) |
| Date | `date === 'YYYY-MM-DD'` dans le DOM | `date >= ? AND date < ?` (sargable) | **0,5–0,7 ms** vs `DATE(v.date) = ?` **33 ms** |
| Vendeur | `data-seller` dans le DOM | `vendeur_id = ?` | **0,7 ms** |
| Liste des vendeurs | `array_unique(array_column($ventes, …))` sur TOUTES les ventes | `SELECT … FROM utilisateurs WHERE shop_id = ? AND EXISTS (…)` | **2,1 ms** vs **57–77 ms** |

Le `COUNT(*)` se calcule **sur le filtre seul** (jamais avec la borne du
cursor), sinon le total annoncé change à chaque page.

### 3.5 Les deux index

```sql
CREATE INDEX idx_ventes_shop_date_id ON ventes (shop_id, date, id, vendeur_id);
CREATE INDEX idx_ventes_date_id       ON ventes (date, id);
```

Pourquoi deux :

- `(shop_id, date, id, vendeur_id)` sert l'admin : le filtre `shop_id` et le
  tri `date` atterrissent sur le même index, le `vendeur_id` est en covering
  pour le filtre et le `COUNT`. → page 1 : 170 ms → **0,67 ms**.
- `(date, id)` sert le super_admin, qui **n filtre pas** par boutique : sans
  lui, la page super_admin reste à 51 ms (le plan ne peut pas utiliser
  l'index `shop_id` en tête). → **0,73 ms**.

La forme `(shop_id, vendeur_id, date, id)` a été **écartée** : elle rend la
page simple 139 ms (le filtre `vendeur_id` en tête casse le tri `date`).

⚠️ `vendeur_id` est en fin d'index, pas en tête : c'est la mesure qui le
dicté, pas l'intuition.

---

## 4. Le piège critique

**Le `COUNT(*)` qui réutilise la borne de pagination.** Si le `WHERE` du
`COUNT` inclut la borne du cursor, le total annoncé devient « les lignes
restantes après le cursor » : 16 244 en page 1, 5 421 en page 2. Le
constructeur du `WHERE` est donc écrit **une seule fois** et reçoit un
drapeau `avecBorne` (cf. `Product::getPage()`, `app/models/Product.php:340-424`,
qui sépare déjà `$whereSql` du count).

**Second piège, mesuré :** `ventes.date` est NULLable. Le keyset
`v.date = :borne` ne matche **jamais** un NULL (`NULL = NULL` → NULL, pas
TRUE) : les lignes NULL sont sautées silencieusement, page après page. Le
comparison doit être NULL-safe : `v.date <=> :borne`.

**Troisième piège :** l'export CSV doit quitter le navigateur (§2.5).

---

## 5. Séquencement (délais en mois calendaires)

| Lot | Contenu | Durée | Dépendance |
|---|---|---|---|
| **0** | Validation de ce document + arbitrage des décisions D1→D8 | ~2 evenings | — |
| **1** | Migration des 2 index + `Sale::getSalesPage()` / `countSales()` + test d'équivalence (page N ≡ liste complète) | ~1 mois calendaire (2-3 soirées + un week-end) | Lot 0 |
| **2** | `historique()` : lecture des paramètres, rendu de 1 page, barre de pagination, filtres en `<form GET>` | ~0,5 mois | Lot 1 |
| **3** | JS : suppression du filtre DOM, export CSV via `/api/export/ventes`, section Archives paginée | ~0,5 mois | Lot 2 |
| **4** | Vérification : parcours de TOUTES les pages vs liste complète (ids identiques, même ordre, aucun trou/doublon) + `npm run lint` + `composer test` | ~0,5 mois | Lot 3 |

Total ≈ **2 mois calendaires** (soirs + week-end), code prêt à commit vers la
fin du lot 3, lot 4 = recette.

---

## 6. Ce qu'il ne faut PAS faire

- ❌ **`LIMIT` dans `getAllSales()`** — cette méthode est partagée par
  `/dashboard` et `/analytics` : la borner tronque silencieusement le
  graphique du dashboard et les agrégats d'analytics. → nouvelle méthode
  `getSalesPage()`, `getAllSales()` **intacte**.
- ❌ **Supprimer `getAllSales()`** — le dashboard et l'analytics en ont besoin
  pour l'instant ; leur passage aux agrégats SQL est un chantier séparé
  (item R6 de `docs/RECOMMANDATIONS_CAS_RESTANTS.md:298`), hors de ce lot.
- ❌ **Garder le filtre N° facture en infixe côté serveur** — 45–106 ms à
  36 500 lignes, contre 0,7 ms en préfixe. Le repli infixe (seulement si le
  préfixe ne rend rien) préserve le comportement actuel sans payer le scan
  à chaque frappe.
- ❌ **Un `COUNT(*)` par page sur `v.*`** — le count porte sur `id` seul.
- ❌ **`DATE(v.date) = ?`** — non sargable, 33 ms ; utiliser une plage.
- ❌ **Réécrire `app.js` en bloc** — le fichier fait 294 Ko ; la modification
  se limite à `initHistoryFilters()` et `exportHistoryCSV()`.
- ❌ **Ajouter une route API** — la pagination passe par des paramètres GET
  sur `/historique` existante, comme `/produits` et `/alertes-lots`.
- ❌ **Toucher à `scripts/archive_data.php`** dans ce lot — le cron
  d'archivage est un chantier séparé (et il faut d'abord vérifier que
  `archive_data.php` copie bien les colonnes DGI).

---

## 7. Décisions — appliquées

| # | Question | Choix retenu | Conséquence mesurée |
|---|---|---|---|
| D1 | Style de pagination | **keyset** par défaut, `mode=offset` en option | keyset 1,04 ms ; offset 43,7 ms à `OFFSET 4 950` |
| D2 | Filtre N° facture | **préfixe + repli infixe** | 0,7 ms (préfixe) ; le repli ne s déclenche que si le préfixe ne rend rien |
| D3 | Taille de page | **50** | aligné sur `/produits` et `/alertes-lots` |
| D4 | Index | **2 index** | `(shop_id,date,id,vendeur_id)` + `(date,id)` — voir §3.5 |
| D5 | Filtre boutique (super_admin) | **oui** (`?shop_id=`) | sans filtre boutique, le super_admin voit toutes les ventes |
| D6 | Export CSV | **endpoint serveur** | 71 lignes exportées (et non 50 : l'export DOM était tronqué) |
| D7 | Section Archives | **paginée en keyset** | au lieu de 100 lignes en un coup (troncature silencieuse) |
| D8 | Périmètre | **`/historique` seul** | `getAllSales()` reste intact pour `/dashboard` et `/analytics` |

---

## 8. Ce qui reste à faire

1. **Recette en conditions réelles** : la page a été vérifiée via CDP (Chrome
   headless) sur les 3 modes, mais pas par l'utilisateur sur son poste.
2. **`/dashboard` et `/analytics`** : ils chargent encore toutes les ventes via
   `getAllSales()`. C'est l'item R6 de `docs/RECOMMANDATIONS_CAS_RESTANTS.md`
   (passage aux agrégats SQL) — chantier séparé, non commencé.
3. **Cron d'archivage** : le plan d'évolution multi-boutique prévoit
   `scripts/archive_data.php` en cron mensuel (case non cochée). Sans lui,
   `ventes` grossit indéfiniment — la pagination rend la page utilisable,
   mais l'archivage est ce qui borne la table.
4. **`warmupCache()`** : chaque rechargement de page appelle l'API OSAT en
   CURL quand le cache de session est froid (mesuré : 2,6 s sur la première
   requête d'une session). Indépendant de la pagination, mais c'est le
   prochain goulot du rendu serveur.

---

*Mesures : scripts de benchmark à base scratch `pos_scratch_*` (créée et
supprimée par le script ; la production n'est jamais modifiée).
Chiffres « sans index candidat » = état de `ventes` avant la migration.*
