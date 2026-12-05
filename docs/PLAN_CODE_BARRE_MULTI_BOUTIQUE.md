# Plan — Code-barres identique dans 2 boutiques

**Date :** 2026-12-05
**État :** ✅ **RÉALISÉ (P1) le 2026-12-05** — migration
`migrations/2026_12_05_produits_code_barres_par_boutique.sql` + scoping
applicatif. Vérifié sur une copie complète de `pos_system`
(50 059 produits, 68 297 lots) : données intactes, 523 tests verts.
**Branche :** `main` (le code ne touche pas l'historique ; le commit est manuel)

> Ce plan traite l'item **A / R9** de `docs/IL_RESTE_A_FAIRE.md`, qui était
> déjà identifié mais pas chiffré sur la base réelle.
>
> **Rappel des décisions prises (le clarify a expiré, les options
> recommandées du §8 ont été retenues) :**
> - **D2** — l'orphelin `id=317` est **rattaché à MAIN** (shop 1) ;
> - **D4** — le super_admin qui scanne un code présent dans 2 boutiques
>   reçoit un **409 + la liste des boutiques** (le scanner affiche un
>   sélecteur, il ne vend pas au hasard) ;
> - **D5** — le super_admin **doit choisir** une boutique pour créer un
>   produit (sélecteur ajouté au modal) ;
> - **D6** — un produit sans boutique **n'est vendable par personne** :
>   `produits.shop_id` est NOT NULL.

---

## 1. Le problème, mesuré sur `pos_system`

Mesures faites le 2026-12-05 sur la base live (50 059 produits, 3 boutiques).

| Boutique | id | Produits | Actif |
|---|---|---|---|
| MAIN (SuperMarché) | 1 | 50 044 | oui |
| SHOP01 (Mon magasin) | 2 | 14 | oui |
| SHOP003 (test boutique) | 3 | 0 | **non** |
| (sans boutique) | NULL | 1 | — |

### 1.1 Le blocage : l'UNIQUE est global

`produits` porte `UNIQUE KEY code_barres (code_barres)`.

Mesuré :

```
INSERT INTO produits (code_barres, …) VALUES ('5400141352573', …, shop_id=2)
→ SQLSTATE[23000]: 1062 Duplicate entry '5400141352573' for key 'produits.code_barres'
```

Conséquence : **deux boutiques ne peuvent pas porter le même code-barres.**
Un EAN est global par nature (le même produit vendu partout porte le même
code) : le premier import d'un catalogue existant dans une 2e boutique
échoue. Le projet a déjà un script `scripts/repair_barcodes_importes.php` —
le problème a donc déjà mordu.

### 1.2 Le danger réel : le scanner n'est PAS scopé

`Product::findByBarcode()` (`app/models/Product.php:524`) filtre sur
« boutique **active** », pas sur « **ma** boutique » :

```php
WHERE p.code_barres = :code_barres
  AND (s.id IS NULL OR s.actif = 1)     ← « actif », pas « la mienne »
```

Mesuré : un caissier de SHOP01 scanne le code d'un produit de MAIN
(`5400141352573` → « Lait Frais 1L », 800,00) → **il obtient le produit de
MAIN**, avec son prix et ses lots MAIN. La vente est enregistrée chez
SHOP01 (`ventes.shop_id` = session) mais le stock décrémenté est celui de
MAIN. **Erreur de vente silencieuse.**

C'est ce point, et non le duplicate, qui est le risque principal.

### 1.3 La duplication « même article, 2 boutiques » existe déjà

15 paires de produits de **même nom** entre MAIN et SHOP01 :

```
MAIN#301 cb=244515108613   ~   SHOP01#325 cb=350900996464   Riz parfumé 5kg
MAIN#323 cb=162520406996   ~   SHOP01#326 cb=542964281911   Riz parfumé 5kg
MAIN#324 cb=801206070748   ~   SHOP01#327 cb=768357234819   Riz parfumé 5kg
… (et 5 fiches MAIN de plus pour le même nom)
```

Prix identique (800,00), stocks unitaires. Ce sont des **fiches
indépendantes**, pas un produit partagé : c'est ce que la proposition P1
conserve (une fiche par boutique).

### 1.4 Le cas `shop_id IS NULL`

1 produit orphelin : `id=317`, « Riz parfumé 5kg », `code_barres=895889366663`,
`shop_id=NULL`. Il existe 4 autres fiches du même nom côté MAIN.

---

## 2. Les propositions

### P1 — Code-barres unique **par boutique** (recommandée)

```sql
ALTER TABLE produits DROP INDEX code_barres;
ALTER TABLE produits ADD UNIQUE KEY uk_produit_shop_code (shop_id, code_barres);
CREATE INDEX idx_produits_code_barres ON produits (code_barres);   -- lookup rapide
```

Le code-barres devient une clé **locale à la boutique** (namespace EAN par
boutique). Chaque boutique a son catalogue, son prix, son stock. Le scanner
n'est plus ambigu **par construction**.

**Coût :** 1 migration d'index + ~10 points d'écriture à scoper.

**Effet secondaire recherché :** le même catalogue fournisseur peut être
importé dans 2 boutiques (aujourd'hui le 2e import échoue).

### P2 — Préfixe interne par boutique, UNIQUE global conservé

On stocke `S2-5400141352573`. Migration BDD quasi nulle, UNIQUE inchangé.

**Inconvénient :** le code imprimé n'est plus stocké tel quel → le scan
physique d'un EAN devient ambigu ; il faut une colonne « code nu » en plus,
ce qui nous ramène à P3.

### P3 — Table de correspondance multi-code

`product_barcodes(id, product_id, code_barres, type, shop_id)` avec
`UNIQUE(shop_id, code_barres)`. Un produit peut porter **plusieurs** codes
(EAN fournisseur, code interne, ancien code).

Seule option qui répond aussi au cas `BarcodeRepairService` (codes réécrits)
et aux rachats de catalogue.

**Coût :** le plus élevé des trois — lecture, écriture, import, export,
réparation à refléter partout (~12 points d'écriture).

### P4 — Produit GLOBAL partagé + prix/stock par boutique

`produits` = article physique (EAN, nom), **sans** boutique ;
`product_shops(product_id, shop_id, prix, actif)` ; lots rattachés à
`(product_id, shop_id)`.

Seule option qui résout la duplication « Riz parfumé 5kg » (1 article,
2 lignes prix/stock). **Refonte large** : ventes, lots, catégories, exports,
rapports, app mobile Android. **Plusieurs mois calendaires**, pas une
correction.

---

## 3. Comparatif

| | P1 | P2 | P3 | P4 |
|---|---|---|---|---|
| Corrige la vente croisée | ✅ | ⚠️ partiel | ✅ | ✅ |
| Deux boutiques, même EAN | ✅ | ✅ | ✅ | ✅ |
| Résout les fiches dupliquées | ❌ | ❌ | ❌ | ✅ |
| Multi-code par article | ❌ | ❌ | ✅ | ✅ |
| Migration BDD | 1 index | nulle | 1 table | 2 tables + refonte |
| Points d'écriture à corriger | ~10 | ~4 | ~12 | refonte complète |
| Effort | **4–6 h** | 2–3 h | 8–12 h | plusieurs mois |

---

## 4. Recommandation

**P1 maintenant**, et garder **P4** ouvert comme évolution à ~1 an si le besoin
« catalogue commun entre boutiques » se confirme (il se constate déjà :
15 paires de même nom).

**P3** ne se justifie que si tu dois gérer plusieurs codes par article.

---

## 5. Coût mesuré de la bascule P1

Base jetable `pos_scratch_bc`, copie des 50 059 lignes, 200 exécutions,
médiane :

| Requête | Temps |
|---|---|
| Actuel : `WHERE code_barres = ?` (UNIQUE global) | 0,155 ms |
| Bascule : `WHERE shop_id = ? AND code_barres = ?` (composite) | **0,131 ms** |
| Bascule : `WHERE code_barres = ? AND shop_id = ?` (ordre inverse) | 0,136 ms |
| Bascule + produits sans boutique inclus (`OR shop_id IS NULL`) | 0,242 ms |

**Pas de régression de performance** : le composite est même plus rapide.

Contraintes vérifiées sur la base de test :

- `(shop2, meme bc)` sur `(shop1, meme bc)` → **accepté** ✅
- doublon dans la **même** boutique → **refusé** ✅ (1062)
- deux lignes `shop_id = NULL` avec le même code → **acceptées** ⚠️
  (`NULL != NULL` en MySQL → l'UNIQUE est contournable pour les orphelins :
  à traiter explicitement, cf. §6)
- lookup global sur un code présent dans 2 boutiques → **2 lignes** (ambigu :
  le code applicatif doit.scope la requête)

---

## 6. Points d'écriture à corriger pour P1

| Fichier | Correction |
|---|---|
| `app/models/Product.php` `findByBarcode()` | **Filtrer par boutique** — c'est LA correction de sécurité (scanner). |
| `app/models/Product.php` `findIdByBarcode()` | Idem. |
| `app/models/Product.php` `findIdsByBarcodes()` | Idem (batch d'import). |
| `app/models/Product.php` `findIdByBarcodeAnyShop()` | Devient inutile (filet de sécurité du duplicate global). |
| `app/models/Product.php` `getPage()` / `buildCatalogWhere()` | La branche `searchMode = 'barcode'` passe en lookup scopé. |
| `app/controllers/ProductController.php` `find()` | Le scanner : scoper à la boutique de session. |
| `app/controllers/ProductController.php` `create()` / `update()` | Unicité vérifiée **par boutique**, plus globalement. |
| `app/Services/ProductImportService.php` | Lookup + `resolveDuplicateBarcode()` + `generateBarcode()` scopés. |
| `app/Services/ProductImportService.php` mode `stock` | Déjà scopé (`findIdsByBarcodesInShop`). |
| `app/Services/BarcodeRepairService.php` | La détection de collision passe de « globale » à « par boutique ». |
| `scripts/repair_barcodes_importes.php` | Devient obsolète ou à adapter. |
| `app/views/scanner.php`, `app/views/new-scanner.php`, `public/assets/js/app.js` | Aucun changement si l'API renvoie 404 : à confirmer. |

---

## 7. Critères d'acceptation (P1)

- [ ] Deux boutiques peuvent créer un produit avec le **même** code-barres
- [ ] Une boutique ne peut pas créer **deux** produits avec le même code-barres
- [ ] `findByBarcode()` est scoped à la boutique de la session
- [ ] Le scanner renvoie **404** pour un code-barres d'une autre boutique
- [ ] La vente d'un produit d'une autre boutique est refusée
- [ ] Les produits `shop_id IS NULL` sont traités explicitement
- [ ] `scripts/repair_barcodes_importes.php` est adapté ou supprimé
- [ ] L'import du même catalogue fournisseur réussit dans 2 boutiques
- [ ] Les 418 tests existants restent verts

---

## 8. Décisions encore ouvertes (à trancher)

| # | Question | Options |
|---|---|---|
| D1 | Modèle de données | **P1** (recommandé) / P2 / P3 / P4 |
| D2 | Produit orphelin `id=317` | rattacher à MAIN / supprimer / garder sans boutique |
| D3 | 15 paires de même nom | ne rien faire (une fiche par boutique) / fusionner en produit global (P4) / voir la liste complète d'abord |
| D4 | Super_admin (sans boutique) qui scanne un code présent dans 2 boutiques | choix explicite à l'écran / premier trouvé / sélecteur de boutique en session |
| D5 | Le super_admin peut-il créer un produit **sans** boutique ? | oui (comme aujourd'hui) / non |
| D6 | Le lookup d'un produit sans boutique est-il possible pour un caissier ? | non (réservé au super_admin) / oui si aucun autre produit ne correspond |

---

## 9. Ordre d'exécution proposé (après validation de D1)

1. Migration d'index + traitement de l'orphelin (D2) — **5 min**, à faire
   par l'utilisateur (accès MySQL_ROOT).
2. Scoping des lectures (`Product.php`) + test de non-régression.
3. Scoping des écritures (`ProductController`, `ProductImportService`).
4. Garde de vente : refuser une vente d'un produit d'une autre boutique.
5. Adaptation `BarcodeRepairService` + `repair_barcodes_importes.php`.
6. Tests : cas « même code-barres dans 2 boutiques » + « scan inter-boutique ».
7. Documentation : `docs/IL_RESTE_A_FAIRE.md` (item A → fait), `docs/README-BDD.md`
   (contrainte `code_barres`).

---

## 10. Ce qui a été fait (2026-12-05)

| Étape | Réalisé | Où |
|---|---|---|
| 1. Migration + orphelin | ✅ | `migrations/2026_12_05_produits_code_barres_par_boutique.sql` |
| 2. Scoping des lectures | ✅ | `app/models/Product.php` : `findProductsByBarcode()`, `findByBarcode()`, `findIdByBarcode()`, `findIdByBarcodeAnyShop()`, `findIdsByBarcodes()` |
| 3. Scoping des écritures | ✅ | `app/controllers/ProductController.php` (`find()`, `create()`, `update()`), `app/Services/ProductImportService.php` (lookup, `resolveDuplicateBarcode()`, `generateBarcode()`) |
| 4. Garde de vente | ✅ | `app/controllers/SaleController.php` (`create()`), `app/controllers/HotelExtrasController.php` (imputation extra), `app/controllers/ProductBatchController.php` (ajout de lot), `app/controllers/ProductController.php` (`show()`) |
| 5. Réparation | ✅ | `app/Services/BarcodeRepairService.php` : la collision de code-barres est désormais **par boutique** |
| 6. Tests | ✅ | `tests/Integration/BarcodeShopScopeTest.php` (9 tests) + `tests/Integration/ProductImportMultiShopTest.php` (4 tests) — 527 tests au total, 0 échec |
| 7. Documentation | ✅ | `docs/IL_RESTE_A_FAIRE.md` (A et F → FAIT), `docs/README-BDD.md` (contrainte `code_barres`) |

**⚠️ Correctif du 2026-12-05 (retour utilisateur) :** `writePending()`
et `writeUpdates()` utilisaient `$shopId` sans le recevoir en paramètre
→ « Undefined variable $shopId » et le filet « Duplicate entry » ne
scopait pas. Corrigé (+ `normalizeShopId()` pour le `shop_id` en texte
du POST).

**Outillage de vérification ajouté :**
- `scripts/verify_migration_code_barres_par_boutique.php` — la migration
  sur une base jetable (idempotence + 4 contraintes).
- `scripts/verify_p1_migration_full_copy.php` — la migration sur une
  **copie complète** de `pos_system` : 50 059 produits, 68 297 lots,
  2,4 s, empreinte des données identique avant/après.
- `scripts/verify_p1_code_barres_scope.php` — lecture seule sur la base
  réelle : état des index, orphans, coût du lookup scopé.
- `scripts/verify_import_multishop.php` — rejoue le cas exact du retour
  utilisateur (10 lignes importées dans une 2e boutique) : aucun
  warning, 10 produits créés, catalogue de la 1re boutique intact.

**Reste à faire par l'utilisateur :** ~~appliquer la migration sur
`pos_system`~~ → **FAIT le 2026-12-05** (migration appliquée, index
vérifiés, données intactes). La commande, pour un autre serveur :

```bash
mysql -u root -p pos_system < migrations/2026_12_05_produits_code_barres_par_boutique.sql
```

**Point de vigilance :** `scripts/perf_bench_r9_barcode_scope.php` décrit
encore l'ANCIEN comportement (il mesure le bug). À mettre à jour ou à
archiver.
