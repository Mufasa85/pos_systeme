# Plan d'implémentation — Import de stocks (mode `stock`)

**Date :** 2026-11-28
**Branche :** `main`
**Contexte :** demande d'un supermarché — « mettre à jour JUSTE les stocks des
produits, sans toucher au reste du catalogue ».

**Statut :** ✅ **IMPLÉMENTÉ ET VÉRIFIÉ** (2026-11-28) — voir §12.

---

## 0. Décisions prises avec l'utilisateur

| # | Question | Décision |
|---|---|---|
| D1 | Sens de la valeur « stock » du fichier | **Ajouter** au stock courant (entrée de marchandise) : delta = valeur du fichier |
| D2 | Code-barres absent du catalogue | **Ignoré** et listé dans le rapport d'import (jamais de création de produit) |
| D3 | Périmètre | **Uniquement les produits de la boutique cible** (le stock d'une autre boutique n'est jamais touché) |
| D4 | Stockage en base | **Nouveau lot daté** par import, `batch_number = IMPORT-AAAA-MM-JJ` |
| D5 | Traçabilité | **Défaut retenu** : journal d'audit (`audit_logs`) + tag `batch_number` sur les lots. La table de mouvements de stock est **hors périmètre V1** (voir O2) |
| D6 | Le mode `update` actuel **ajoute** le stock au lieu de le remplacer (§1.3) | **Corrigé** : en mode `update`, le stock du fichier **REMPLACE** le stock courant. ⚠️ Cela change le comportement d'un mode déjà utilisé → voir §3.1 C9 et le garde-fou C10 |
| D7 | Numéro de lot fournisseur (`numero_lot`) dans le fichier | **Ignoré en V1**, aucune migration |
| D8 | `stock` négatif (retour de marchandise) | **Refusé** : la ligne est en `error`, rien n'est écrit |

> Les décisions encore ouvertes sont listées en §8. Elles ne sont pas
> tranchées en silence.

---

## 1. Le problème, mesuré dans le code

### 1.1 Un fichier « stock seul » est rejeté ligne par ligne

`ProductImportService::buildProduct()` (`app/Services/ProductImportService.php:1797`)
exige `nom` + `categorie` + `prix` :

| Ligne | Code | Erreur produite |
|---|---|---|
| `:1801` | nom vide | « Nom du produit manquant » |
| `:1820` | catégorie inconnue | « Catégorie "X" introuvable » |
| `:1826` | prix vide | « Prix manquant ou invalide » |

Un fichier `{code_barres, stock}` échoue donc sur **100 % des lignes**.

### 1.2 Le mode `update` écrase tout le produit

`updateProduct()` (`:2003`) appelle `Product::update()`
(`app/Models/Product.php:816`) : la requête SQL y écrit `code_barres`, `nom`,
`category_id`, `shop_id`, `prix`, `stock_minimum`, `image`, `taxe_id`,
`product_type`, `prod_service`, `remise_*`, `taxe_specifique_*`,
`date_expiration`. **Le prix, le nom et la catégorie du supermarché seraient
écrasés** par les valeurs du fichier. Le mode `update` est donc inutilisable
pour un réapprovisionnement.

### 1.3 ⚠️ Découverte : le mode `update` AJOUTE le stock au lieu de le remplacer

`Product::update()` **ne touche pas** à `produits.stock` (la colonne n'est pas
dans son `UPDATE`, `app/Models/Product.php:826-842`). Puis `updateProduct()`
crée un **lot supplémentaire** avec la valeur du fichier (`:2007-2009`), et
`produits.stock` est recalculé comme la **somme des lots**
(`recalculateStockForProducts()`, `:427`).

Conséquence mesurée dans le code : **ré-importer le même fichier en mode
`update` double le stock**, alors que l'interface annonce « Mettre à jour
(écrase les données) » (`app/views/produits.php:271`). L'intitulé du mode
promet un écrasement, le code fait une addition.

→ **Tranché (D6)** : le mode `update` est **corrigé** pour que le stock du
fichier **remplace** le stock courant. Le mode `stock` (nouveau) reste, lui,
un **delta** (D1) : les deux sémantiques distinctes et non ambiguës.

⚠️ **Conséquence à surveiller** : corriger `update` change le comportement
d'un mode déjà utilisé par d'autres boutiques. Le garde-fou **C10** (ne pas
toucher au stock si le fichier n'a pas de colonne `stock`) est ce qui rend la
correction sûre.

### 1.4 Le stock de 0 ne fait rien

`:1958` et `:2007` : un lot n'est créé que si `stock > 0`. Une ligne à 0 est
silencieusement acceptée sans effet.

### 1.5 Le code-barres est une clé GLOBALE

`UNIQUE KEY code_barres (code_barres)` sur `produits` (dump
`pos_system-2026-11-26_143259-dump.sql`) : un code-barres n'existe qu'une
fois dans tout le catalogue, quelle que soit la boutique. Conséquence
directe pour D3 : un code-barres appartenant à la boutique B, importé pour la
boutique A, **n'existe pas en A** → il est ignoré (D2), pas réassigné.

### 1.6 La clé UNIQUE globale et le lookup

`Product::findIdsByBarcodes()` (`app/Models/Product.php:601`) filtre sur
l'activité de la boutique mais **PAS sur `shop_id`**. Un import de stock doit
donc utiliser une **variante scopée à la boutique** (nouvelle méthode).

---

## 2. Ce qui sera livré

Un **3ᵉ mode d'import** : `mode=stock`.

| | `create` (actuel) | `update` (actuel) | **`stock` (nouveau)** |
|---|---|---|---|
| Produit absent du catalogue | créé | ignoré | **ignoré (D2)** |
| `nom`, `prix`, `catégorie`, `taxe`, `remise` | écrits | **écrasés** | **jamais touchés** |
| `stock_minimum` | écrit | écrasé | jamais touché |
| `stock` | lot initial | **remplacé** (D6) — était *ajouté* avant la correction (§1.3) | **ajouté** (D1), lot `IMPORT-…` |
| Périmètre | boutique cible | catalogue entier (clé globale) | **boutique cible (D3)** |
| Colonnes requises | nom, catégorie, prix | nom, catégorie, prix | **`code_barres` + `stock`** (`nom` facultatif) |

### 2.1 Fichier attendu par le supermarché

| Colonne | Requis | Rôle |
|---|---|---|
| `code_barres` | oui (ou `nom` à défaut) | clé du produit |
| `nom` | non | affichage dans le rapport + **repli** si `code_barres` est vide |
| `stock` | **oui** | quantité **à ajouter** au stock courant (D1) |
| `date_expiration` | non | péremption du lot créé (si absente → lot sans péremption) |
| `numero_lot` | non | ignoré en V1 (voir O3) |

Noms acceptés en en-tête (aliases, insensibles à la casse/accents) :
`code_barres` (code barre, barcode, ean, reference), `nom` (produit,
designation, libellé), `stock` (quantité, qte, **entrée**, **ajout**, delta),
`date_expiration` (expiration, péremption).

⚠️ **La colonne « code_barres » doit être en format TEXTE (`@`)** dans le
fichier du fournisseur : Excel convertit un EAN-13 en date
(« 5/17/23070765319 ») et le produit devient introuvable. C'est déjà la
règle du modèle d'import produit (`ProductImportService::sendTemplate()`,
`:919-924`) — le nouveau modèle « stocks » la reprendra.

### 2.2 Ce que fait le serveur, ligne par ligne

1. Lecture du lot de lignes (moteur en flux, identique à l'existant).
2. Résolution **batchée** des produits **de la boutique cible** (500
   code-barres par requête) → id ou absent.
3. Pour chaque ligne :
   - code-barres inconnu **dans la boutique** → `skipped`, motif
     « Produit introuvable dans la boutique » ;
   - code-barres vide + `nom` fourni → repli sur le **nom exact** ;
     ambiguïté (plusieurs produits du même nom) → `skipped` ;
   - `stock` absent, non numérique ou négatif → `error` ;
   - `stock = 0` → `skipped`, motif « Quantité nulle : aucun lot créé » ;
   - sinon → **création d'un lot** : `stock = valeur du fichier`,
     `batch_number = IMPORT-AAAA-MM-JJ`, `date_reception = aujourd'hui`,
     `date_expiration` = colonne du fichier ou `NULL`.
4. Recalcul groupé des colonnes dénormalisées (`stock`, `available_stock`,
   `nearest_expiration_date`) — la méthode existante
   `recalculateStockForProducts()` (`:575-620`), **une requête pour tout le
   bloc**.
5. Rapport : une ligne par produit traité, avec **stock avant → stock après**.

---

## 3. Modifications de code

### 3.1 `app/Services/ProductImportService.php`

| Point | Changement | Ancre |
|---|---|---|
| C1 | `mode` accepte `'stock'` en plus de `'create'`/`'update'` | `:186` |
| C2 | Nouvelle méthode `buildStockLine()` : lit `code_barres`, `nom`, `stock`, `date_expiration` ; **ne lève pas** sur nom/catégorie/prix absents | à insérer après `buildProduct()` (`:1926`) |
| C3 | Nouvelle méthode `writeStockPending()` : ignorés / erreurs / création de lot ; renvoie les ids de produits touchés | à insérer après `writePending()` (`:862`) |
| C4 | Nouveau `createBatchForProduct()` **avec `batch_number`** — l'existant (`:1980`) passe `NULL` ; on lui ajoute un paramètre `?string $batchNumber = null` | `:1980-1998` |
| C5 | Lookup **scopé à la boutique** au lieu du lookup global | appel `findIdsByBarcodes()` `:380` et `:400` |
| C6 | Compteurs de résumé : `stock_added` (nb produits) et `stock_quantity` (quantité totale ajoutée) | `emptySummary()` `:2434` |
| C7 | Nouveaux alias d'en-tête : `entree`, `ajout`, `delta`, `qteajoutee`, `stockajoute` pour la colonne `stock` | `HEADER_ALIASES` `:56` |

⚠️ **C7 — piège de collision d'alias** : `HEADER_ALIASES['stock']` est
aujourd'hui `['stock','stockinitial','quantite','qte','quantiteinitiale']`.
Ajouter `entree`/`ajout`/`delta` est sans risque pour les modes `create` et
`update` (ce sont des synonymes de « quantité »), **MAIS** `mapHeaders()`
(`:1701`) et `mapHeadersNative()` (`:1522`) attribuent la **première** colonne
qui correspond à un alias, et le premier alias trouvé gagne. Un fichier
fournisseur portant à la fois une colonne « Quantité » (stock actuel) et
une colonne « Entrée » (ajout) serait ambigu. → En V1, on **n'ajoute pas**
d'alias « quantité » concurrent : le mode `stock` lit **la colonne `stock`**
telle quelle (alias `stock` uniquement). Les alias « entrée » seront
ajoutés **seulement** si le besoin se fait sentir, avec un test de
non-collision.
| C8 | `sendTemplate()` : variante « modèle stocks » (2 colonnes + exemple) | `:892-981` |
| C9 | **Mode `update` : le stock REMPLACE** (D6). Au lieu d'ajouter un lot, on met à **0** le stock de tous les lots existants du produit, puis on insère le lot portant la valeur du fichier. La somme des lots vaut alors exactement la valeur du fichier | `updateProduct()` `:2003-2010` |
| C10 | **Garde-fou du mode `update`** : si le fichier n'a **pas** de colonne `stock`, le stock n'est **pas** touché du tout (sinon un fichier produit sans stock **viderait** le stock de tous les produits mis à jour). La présence de la colonne se lit via `isset($cells['stock'])` — `extractCells()` ne renseigne que les colonnes **présentes dans le fichier** | `buildProduct()` `:1797`, `extractCells()` `:1755` |

⚠️ **Détail C9 — pourquoi « mettre à 0 » et non « supprimer »** :
`product_batches` est la **source de vérité** du stock
(`ProductBatch::recalculateProductStock()`), et `produits.stock` en est la
somme dénormalisée. Pour que la valeur du fichier devienne autoritaire, la
somme des lots doit valoir exactement cette valeur. Mettre les lots
existants à `stock = 0` (plutôt que les supprimer) :
  - conserve les lignes de réception dans l'historique (elles sont de toute
    façon filtrées par `stock > 0` sur la page des lots) ;
  - laisse la trace « ce lot a été vidé par un import » ;
  - évite de perdre un `date_expiration` historique.
Le recalc groupé de fin de bloc (`:427`) réaligne alors `produits.stock`,
`available_stock` et `nearest_expiration_date` sur la nouvelle somme.

⚠️ **Asymétrie à connaître entre les deux modes** (volontaire) :
  - mode `stock` : `stock = 0` → ligne `skipped`, **aucun effet** (c'est une
    entrée de marchandise : « ajouter 0 » ne veut rien dire) ;
  - mode `update` : `stock = 0` → le stock courant est **mis à 0** (c'est une
    valeur autoritaire : « le stock est maintenant 0 »).

⚠️ **Performance de C9** : la mise à zéro des lots ne doit PAS être une
requête par produit. Le même découpage que le lookup s'applique : on collecte
les ids de produits mis à jour et on exécute **un**
`UPDATE product_batches SET stock = 0 WHERE product_id IN (…) AND stock <> 0`
par lot de 500 ids. Sinon le mode `update` régresse d'un cran en
performance (le chemin mesuré « 2 requêtes/produit, 1 transaction » de
`docs/IMPORT_PAR_BLOCS.md` §3 redeviendrait 3 requêtes/produit).

⚠️ **Point d'attention C4** : `createBatchForProduct()` est appelé par
`createProduct()` (`:1959`) et `updateProduct()` (`:2008`) avec la valeur
actuelle `NULL`. Le paramètre est ajouté **avec une valeur par défaut** →
les deux appelants existants ne changent pas de comportement.

### 3.2 `app/Models/Product.php`

| Point | Changement |
|---|---|
| M1 | `findIdsByBarcodesInShop(array $barcodes, ?int $shopId)` : copie de `findIdsByBarcodes()` (`:601`) **avec** le filtre `p.shop_id = :shop_id` dans le `LEFT JOIN` |
| M2 | `findIdsByNamesInShop(array $names, ?int $shopId)` : même technique, jointure `p.nom = q.n` (collation MySQL = insensible à la casse et aux accents) ; ne renvoie un id que si le nom est **unique** dans la boutique |

⚠️ Le filtrage « boutique inactive = produit introuvable » de
`findIdsByBarcodes()` (`:645`) est **conservé** dans les deux nouvelles
méthodes.

### 3.3 `app/controllers/ProductImportController.php`

| Point | Changement |
|---|---|
| K1 | `$options['mode']` : `in_array($_POST['mode'], ['update','stock']) ? … : 'create'` | `:149` |
| K2 | Audit : `mode` + compteurs de stock dans le `logAudit()` | `:183-190` et `:290-298` |
| K3 | Le mode `stock` est mémorisé dans l'état du jeton (import par blocs) comme le mode | `:377-389` (déjà générique via `$options`) |
| K4 | `GET /api/produit/import/template?type=stock` → modèle « stocks » | nouveau, à côté de `:590-602` |

### 3.4 `app/views/produits.php`

| Point | Changement |
|---|---|
| V1 | Nouvelle option dans `#product-import-mode` : « **Mettre à jour les stocks uniquement** » (value `stock`) | `:267-273` |
| V2 | Bloc « colonnes attendues » qui s'adapte au mode choisi (JS) | `:303-310` |
| V3 | Un second bouton « Télécharger le modèle STOCKS » (à côté de `:312-319`) | `:312` |

### 3.5 `public/assets/js/product-excel.js`

| Point | Changement |
|---|---|
| J1 | Le `mode` est déjà transmis (`:224`) — il suffit d'ajouter `stock` à la liste des valeurs possibles |
| J2 | Colonnes attendues affichées selon le mode (remplissage dynamique) | + `onProductImportModeChanged()` |
| J3 | Cartes de résumé : en mode stock, « Stock ajouté » (quantité) et « Produits mis à jour » au lieu de « Créés » | `:628-646` |
| J4 | Bouton « modèle stocks » | + `downloadProductStockTemplate()` |

---

## 4. Fichiers à créer / modifier

| Fichier | Action |
|---|---|
| `app/Services/ProductImportService.php` | modifier (C1→C10) |
| `app/Models/Product.php` | modifier (M1, M2) |
| `app/controllers/ProductImportController.php` | modifier (K1→K4) |
| `app/views/produits.php` | modifier (V1→V3) |
| `public/assets/js/product-excel.js` | modifier (J1→J4) |
| `tests/Unit/ProductImportServiceTest.php` | modifier (lecture des en-têtes / valeurs du mode stock) |
| `tests/Integration/ProductStockImportIntegrationTest.php` | **créer** (voir §5) |
| `docs/PLAN_IMPORT_STOCKS.md` | ce document |

**Aucune migration SQL** : `product_batches.batch_number` existe déjà
(`varchar(50)`, dump du 26-11) et `date_reception` existe déjà.

---

## 5. Tests (critères d'acceptation vérifiables)

`tests/Integration/ProductStockImportIntegrationTest.php` (nouveau) :

| # | Test | Attendu |
|---|---|---|
| T1 | fichier `{code_barres, stock}` sur un produit existant | stock du produit **+ valeur du fichier** |
| T2 | idem, vérification en base | un **nouveau lot** existe, `batch_number = IMPORT-<date>`, `stock = valeur`, `date_reception = aujourd'hui` |
| T3 | fichier avec un code-barres **inconnu** | produit **non créé**, ligne `skipped` dans le rapport, message explicite |
| T4 | produit de la **boutique B**, import pour la **boutique A** | stock de B **inchangé**, ligne `skipped` |
| T5 | fichier avec `stock = 0` | **aucun lot créé**, ligne `skipped` (« quantité nulle ») |
| T6 | fichier avec `stock` négatif ou non numérique | ligne `error`, aucun lot créé |
| T7 | ligne sans `code_barres` mais avec `nom` **exact** | produit trouvé par le nom, stock + valeur |
| T8 | ligne sans `code-barres`, `nom` ambigu (2 produits du même nom) | ligne `skipped` (« nom ambigu ») |
| T9 | après import | `produits.stock`, `available_stock`, `nearest_expiration_date` **cohérents avec la somme des lots** (comparaison ligne à ligne avec la requête d'agrégat) |
| T10 | import par blocs (offset/limit) | le cumul `stock_added` est correct, `done` vrai seulement en fin de fichier |
| T11 | **mode `update`** (D6) sur un produit ayant 2 lots (10 + 5) et un fichier `stock = 20` | stock final = **20** (et non 35) ; l'ancien lot est à `stock = 0` ; un nouveau lot porte 20 |
| T12 | **mode `update`** avec un fichier **sans colonne `stock`** (C10) | stock du produit **inchangé** (aucun lot mis à 0, aucun lot créé) |
| T13 | **mode `update`** avec un produit qui n'a **qu'un seul lot** | le stock est remplacé, pas doublé (non-régression du §1.3) |

`tests/Unit/ProductImportServiceTest.php` (modifié) : lecture des en-têtes
`stock`/`entree`/`ajout`, lecture de la valeur de stock (entier, décimal,
chaîne « 1 500,00 »), `code_barres` au format date Excel → lu en valeur
brute.

---

## 6. Ordre d'exécution

1. **M1, M2** (`app/Models/Product.php`) — les lookups scopés, testables seuls.
2. **C1, C2, C4, C5, C6, C7** (service) + **C3** (écriture des lots).
   **C9 + C10** (correction du mode `update`) viennent **après** le mode
   `stock`, dans le même lot : ils partagent `writePending()`.
3. **T1→T13** (tests d'intégration) — la suite doit être verte **avant** l'UI.
4. **K1, K2, K3, K4** (contrôleur).
5. **V1→V3, J1→J4** (interface).
6. **C8** (modèle stocks) + vérif du round-trip (modèle → import réel).
7. Vérification navigateur (page `/produits`, mode stock, import d'un fichier
   de 3 lignes).

---

## 7. Risques

| # | Risque | Parade |
|---|---|---|
| R1 | **Double import** = doublement du stock (D1 est un delta) | le rapport affiche **stock avant → stock après** par ligne ; `batch_number` + `audit_logs` permettent de retrouver l'import ; le mode `update` (D6) est lui **idempotent** — c'est le filet de sécurité si le magasin se trompe de mode |
| R2 | Un code-barres du fournisseur au format date Excel | le modèle `.xlsx` force le format texte (`@`) ; règle rappelée dans l'aide |
| R3 | La clé `code_barres` est globale : deux boutiques ne peuvent pas partager un code-barres | D3 (boutique cible) + T4 |
| R4 | Un fichier de 50 000 lignes de stocks | même protocole par blocs (5 000 lignes/bloc) + transaction par bloc + recalc groupé : **même coût** que l'import actuel |
| R5 | Un lot créé avec `date_expiration = NULL` ne périme jamais (impacte `nearest_expiration_date` et les alertes) | c'est le comportement actuel des imports produits ; le fichier peut fournir la péremption |
| R6 | Le rapport est plafonné à 200 lignes (`MAX_REPORTED_ROWS`) | un fichier de 50 000 lignes ignorées n'affichera que les 200 premières — le **compteur** `skipped` reste exact |

---

## 8. Décisions encore ouvertes (à trancher)

| # | Question | Recommandation |
|---|---|---|
| **O2** | Table de mouvements de stock (entrée/sortie par produit, date, quantité) ? | **Hors V1.** Le couple `batch_number` + `audit_logs` couvre le besoin. Une table dédiée est une feature d'inventaire, à traiter dans le même lot que l'inventaire physique (P3). |
| **O4** | Garde-fou contre le double import (R1) | **Rien pour l'instant** (le rapport avant/après suffit). Sinon : une colonne `reference_livraison` dans le fichier, et un import qui refuse un doublon de référence. |
| **O6** | Produits **sans boutique** (`shop_id = NULL`) dans la boutique cible | **Exclus** (règle stricte D3). Le stock d'un produit orphelin n'est pas modifiable par un import de boutique. |

> **O1, O3 et O5 sont tranchés** → D6, D7 et D8 dans le tableau §0.

---

## 9. Ce qu'il ne faut PAS faire

- ❌ **Ne pas** ajouter un « mode stock » comme page séparée / un second
  endpoint : le protocole par blocs, le rapport, la purge des fichiers
  abandonnés et l'audit sont déjà écrits et testés — on les réutilise.
- ❌ **Ne pas** écrire directement dans `produits.stock` (sans lot) : le
  stock dénormalisé est la **somme des lots**, et le FIFO à la vente
  (`ProductBatch::deductStock()`) en dépend. Écrire dans la colonne
  dénormalisée sans lot crée un écart entre `produits.stock` et
  `SUM(product_batches.stock)`, invisible jusqu'au prochain recalc.
- ❌ **Ne pas** vider le stock en mode `update` si le fichier n'a pas de
  colonne `stock` : un fichier produit classique (sans colonne stock)
  **viderait** le stock de tous les produits mis à jour. D'où le garde-fou
  **C10** (`isset($cells['stock'])`).
- ❌ **Ne pas** réutiliser le mode `update` avec des valeurs par défaut
  (« catégorie = catégorie par défaut, prix = 0 ») : ça écraserait les prix
  du supermarché.
- ❌ **Ne pas** recalculer le stock produit par produit (`recalculateProductStock()`
  fait 2 requêtes par produit) : le recalc groupé existe déjà (`:427`).
- ❌ **Ne pas** lever une exception sur une ligne invalide : le contrat
  actuel est « une ligne invalide n'annule pas les autres ».
- ❌ **Ne pas** commiter (`git` en lecture seule) : l'utilisateur commite.

---

## 10. Effort estimé

| Étape | Temps |
|---|---|
| M1 + M2 (lookups scoppés à la boutique) | 0,5 j |
| Service — mode `stock` (C1→C7 + C3) | 0,75 j |
| Service — correction du mode `update` (C9 + C10) | 0,5 j |
| Tests d'intégration (T1→T13) | 0,75 j |
| Contrôleur (K1→K4) | 0,25 j |
| Interface (V1→V3, J1→J4) | 0,5 j |
| Modèle stocks + vérif navigateur | 0,25 j |
| **Total** | **≈ 3,5 jours** |

> ⚠️ **Si vous ne voulez pas toucher au mode `update`** (D6), retirer C9 +
> C10 et T11→T13 : le lot **retombe à ≈ 2,5 jours**.

---

## 11. Vérification finale (à exécuter avant de rendre)

```bash
# Syntaxe PHP
php -l app/Services/ProductImportService.php
php -l app/Models/Product.php
php -l app/controllers/ProductImportController.php
php -l app/views/produits.php

# Suite de tests ciblée
vendor/bin/phpunit --testsuite Integration --filter ProductStockImport
vendor/bin/phpunit --testsuite Unit --filter ProductImportService

# Suite complète (non-régression)
composer test
```

⚠️ La suite d'intégration suppose la base `pos_systeme_test`
(`phpunit.xml` : `DB_NAME=pos_systeme_test`, `DB_USER=root`, `DB_PASS=root`).
Elle **écrit** dans cette base : ne jamais la pointer sur `pos_system`.

---

## 12. État de l'implémentation (2026-11-28)

### 12.1 Ce qui est fait

| Point | Fichier | État |
|---|---|---|
| M1 | `app/models/Product.php` → `findIdsByBarcodesInShop()` | ✅ |
| M2 | `app/models/Product.php` → `findIdsByNamesInShop()` | ✅ |
| C1 | `ProductImportService::IMPORT_MODES` + dérivation du mode `stock` | ✅ |
| C2 | `buildStockLine()` | ✅ |
| C3 | `writeStockPending()` | ✅ |
| C4 | `createBatchForProduct(..., ?string $batchNumber)` | ✅ |
| C5 | Lookup scopé à la boutique (mode `stock`) | ✅ |
| C6 | Compteurs `stock_added` / `stock_quantity` | ✅ |
| C7 | Alias d'en-tête : **NON ajoutés** (voir §12.3) | ✅ (décision) |
| C8 | `sendStockTemplate()` — modèle .xlsx « stocks » | ✅ |
| C9 | Mode `update` : le stock REMPLACE | ✅ |
| C10 | Garde-fou : pas de colonne `stock` → stock intact | ✅ |
| K1 | Contrôleur : 3 modes acceptés | ✅ |
| K2 | Audit + compteurs stock | ✅ |
| K3 | Mode mémorisé dans l'état du jeton (import par blocs) | ✅ (déjà générique) |
| K4 | `GET /api/produit/import/template?type=stock` | ✅ |
| V1 | Option « Stocks uniquement » dans le modal | ✅ |
| V2 | Colonnes attendues adaptées au mode | ✅ |
| V3 | Bouton « Télécharger le modèle STOCKS » | ✅ |
| J1 | Mode transmis (déjà le cas) | ✅ |
| J2 | `onProductImportModeChanged()` — options produits masquées en mode stock | ✅ |
| J3 | Cartes de résumé adaptées (« Stock ajouté », « Produits mis à jour ») | ✅ |
| J4 | `downloadProductStockTemplate()` | ✅ |

**Écarts assumés par rapport au plan :**

- **C7 (alias d'en-tête) non appliqués.** Le mode `stock` lit la colonne
  `stock` par son alias existant (`stock`, `quantite`, `qte`…). Ajouter
  `entree` / `ajout` / `delta` créerait une **collision d'alias** : un
  fichier portant à la fois « Quantité » et « Entrée » deviendrait
  ambigu (cf. `mapHeaders()` — le premier alias trouvé gagne). Le plan
  lui-même signalait ce piège (§3.1 C7) : la décision est de ne pas
  l'ajouter tant que le besoin ne se fait pas sentir. Le modèle .xlsx
  impose la colonne `stock`, donc le cas nominal est couvert.
- **`writePending()` réorganisé.** Le mode `update` a été extrait dans
  `writeUpdates()` (3 passes : données → mise à zéro → nouveau lot),
  pour que la mise à zéro ne soit faite que pour les produits dont
  l'écriture a RÉUSSI. La branche « filet de sécurité » du mode `create`
  a été simplifiée en conséquence (le mode `create` ne modifie jamais un
  produit existant).
- **`updateProduct()` simplifié** : il n'écrit plus que les DONNÉES du
  produit. Le stock est traité par `writeUpdates()`.

### 12.2 Vérifications exécutées

| Vérification | Résultat |
|---|---|
| `php -l` sur les 4 fichiers PHP modifiés | ✅ aucune erreur de syntaxe |
| `node --check public/assets/js/product-excel.js` | ✅ |
| `vendor/bin/phpunit` (suite complète) | ✅ **493 tests, 1 927 assertions, 0 échec** (2 skips + 1 dépréciation préexistants) |
| `vendor/bin/phpunit --testsuite Integration --filter ProductStockImport` | ✅ **22/22** |
| `vendor/bin/phpunit --testsuite Unit --filter ProductImportService` | ✅ **22/22** |
| `vendor/bin/php-cs-fixer fix --dry-run` sur les fichiers touchés | ✅ 0 fichier à corriger |
| `scripts/verify_stock_import.php` (bout-en-bout, base jetable) | ✅ tous les contrôles OK |
| `scripts/measure_stock_import.php 5000` | ✅ 4,89 s, 1 022 lignes/s, **1,01 requête/produit** |
| Endpoint HTTP réel `POST /api/produit/import` (mode=stock) | ✅ `stock_added: 1`, `stock_quantity: 15`, rapport « Stock 10 → 25 (+15) » |
| Endpoint HTTP réel `GET /api/produit/import/template?type=stock` | ✅ .xlsx valide, format texte, onglet Aide |
| Import par blocs HTTP (`chunked=1` + `/import/chunk`) | ✅ `done: true`, compteurs cumulés |
| Round-trip modèle → import | ✅ le code-barres du modèle (format texte) est lu correctement |
| Page `/produits` rendue (HTTP 200) | ✅ les 3 modes, le bouton modèle stocks et les colonnes adaptatives sont dans le HTML |

**Preuve de performance** (`scripts/measure_stock_import.php`, 5 000
produits, base de test) : **1,01 requête/produit** — identique à l'import
produits (« 2 requêtes/produit » de `docs/IMPORT_PAR_BLOCS.md` §3, le
mode stock étant plus léger : 1 INSERT au lieu de 1 INSERT + 1 UPDATE).

### 12.3 Points laissés ouverts

- **C7** : les alias `entree` / `ajout` / `delta` ne sont pas pris en
  charge (collision d'alias). À ajouter avec un test de non-collision
  si le fournisseur utilise ces libellés.
- **O2 / O4 / O6** : inchangés (table de mouvements de stock, garde-fou
  anti-double-import, produits sans boutique).

### 12.4 Base de données

⚠️ **Aucune migration SQL** : `product_batches.batch_number` et
`date_reception` existaient déjà. Le déploiement ne demande **aucune
commande MySQL**.

Les données de test créées pendant les vérifications ont été supprimées
(contrôle : 0 lot `IMPORT-%`, 0 produit `TSTHTTP%`, 0 boutique de test,
0 catégorie de test ; le stock du produit « Lait Frais 1L » a été
restauré à sa valeur d'origine, 77,667).
