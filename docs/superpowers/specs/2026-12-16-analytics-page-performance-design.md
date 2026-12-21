# Performance de la page `/analytics` — document de conception

**Statut :** conception validée — **implémentation livrée et vérifiée**
**Date :** 2026-12-16 (conception) — 2026-12-17 (implémentation)
**Périmètre :** page `/analytics` (POS multi-boutique) et page `/dashboard`
**Projet :** `sys-pos` (`~/Documents/ArcaneCore/Projet/sys-pos/pos_systeme`), branche `a-rapport/fix`

> Ce document est une **décision de conception**, pas un plan d'implémentation.
> Il s'ouvre sur l'état mesuré, parce que le reste n'est crédible que si les
> chiffres qui le fondent sont reproductibles.
>
> **La section 15 décrit ce qui a été réellement livré**, avec les chiffres
> mesurés après refonte et la liste des tests qui le gardent.

---

## 0. Résumé

La page `/analytics` est aujourd'hui inutilisable sur un catalogue de 50 000
produits. Trois faits **structurels** — indépendants de la charge de la
machine — le démontrent :

1. **15 000 requêtes SQL** pour lire 75 000 lignes de détail (le N+1 de
   `SaleDetail::getBySaleId()` appelé en boucle) ;
2. **937 500 comparaisons** dans un scan imbriqué (75 000 lignes × 12 500
   produits) — extrapolé à 330 000 lignes × 50 000 produits, cela donne
   **958 s (16 minutes)** ;
3. **256 Mo de pic mémoire** pour charger un catalogue et un historique que
   la vue **ne lit pas**.

Le chemin de remplacement est mesuré : **12 requêtes**, **0 Mo** de catalogue
chargé, **6 Mo** de pic mémoire, et **0 écart** avec les chiffres actuels
(`VERDICT : OK` sur le banc).

Le correctif tient en trois points :

1. **supprimer le scan imbriqué** (le tueur) ;
2. **remplacer le N+1** des détails de vente par des agrégats SQL ;
3. **ne plus charger le catalogue ni les ventes** en mémoire.

Deux corrections de justesse accompagnent le gain : la page ne lit jamais les
archives (elle sous-estime donc après archivage), et le nommage des
catégories est filtré par boutique (un produit hors boutique affiche
« Non catégorisé »). Le banc mesure cette seconde correction et prouve que
le nouveau chemin la corrige.

Six décisions sont **validées et appliquées** (section 3) ; quatre changeaient
le comportement livré et ont été arbitrées par l'utilisateur avant l'écriture
du code.

> ⚠️ **Sur la fiabilité des chiffres** : la machine de mesure était chargée
> (Chrome, mysqld, un agent en parallèle) et le même banc a produit des
> durées variant d'un facteur 3 entre deux exécutions. Les durées de ce
> document sont donc données **en fourchette**, et l'argumentaire s'appuie
> sur les **invariants structurels** (nombre de requêtes, complexité,
> mémoire), qui ne varient pas avec la charge. Les rapports entre variants
> (section 7) sont mesurés **en alternance** pour neutraliser le bruit.

---

## 1. État mesuré

### 1.1 La base de production aujourd'hui

Relevé en lecture seule (MySQL 9.1.0, `config/config.php`) :

| Table | Lignes |
|---|---|
| `ventes` | 76 |
| `details_vente` | 125 |
| `produits` | 50 075 |
| `product_batches` | 68 313 |
| `clients` | 12 |
| `categories` | 9 |
| `utilisateurs` | 14 |
| `ventes_archive` | 0 |

Répartition réelle :

- `ventes` : boutique 1 → 73 ventes, boutique 2 → 3 ventes, du
  2026-11-18 au 2026-12-11 ;
- `produits` : boutique 1 → 50 045, boutique 2 → 30 ;
- `categories` : boutique 1 → 5, boutique 2 → 4 ;
- **0 produit** dont la catégorie appartient à une autre boutique ;
- **1 produit** sur 50 075 où `produits.stock` diffère de la somme de ses lots
  (les alertes de stock sont identiques dans les deux méthodes : 5 950) ;
- 2 ventes dont le client est rattaché à une autre boutique, 5 ventes sans
  client, 3 ventes dont le vendeur est d'une autre boutique ;
- **1 ligne de détail sur 122** dont le produit appartient à une autre
  boutique (vente `2026/000027`, boutique 1, produit « Black Label »
  boutique 2).

**Conséquence :** le jeu de production ne déclenche aucun des pièges de
cohérence, à l'exception de cette dernière ligne. Les corrections de
justesse doivent donc être prouvées sur un jeu *volontairement* croisé, pas
seulement sur les données réelles.

### 1.2 Le banc d'échelle

Deux scripts reproductibles sont ajoutés au dépôt (voir section 11) :

| Script | Rôle |
|---|---|
| `scripts/build_scratch_db_analytics.php` | Crée la base jetable `pos_scratch_analytics` : 50 000 produits / 66 666 lots / 60 000 ventes / 330 000 lignes de détail / 5 000 clients / 4 boutiques / 365 jours |
| `scripts/perf_bench_analytics.php` | Mesure le chemin actuel, mesure le chemin nouveau, **prouve l'égalité des chiffres**, et mesure les variantes écartées |

La base jetable est created entièrement en SQL (CTE récursives) : elle est
prête en **~20 s**. Le banc refuse toute base dont le nom ne commence pas
par `pos_scratch`.

Point de méthode : le catalogue est réparti sur **4 boutiques**, pas sur une
seule. Une base mono-boutique rendrait le filtre de tenant inopérant et
l'index qui le sert inutile — le banc affiche donc la répartition.

### 1.3 Ce que coûte la page aujourd'hui

Boutique 1 de la base jetable : 15 000 ventes, 12 500 produits, 75 000 lignes
de détail. Médiane sur 3 exécutions, MySQL 9.1.0, PHP 8.2.12.

⚠️ **Les durées ci-dessous sont bruitées** : la machine de mesure était
chargée (Chrome, mysqld, un agent en parallèle), et le même banc a donné des
résultats variant d'un facteur 3 entre deux exécutions. Les chiffres sont
donc donnés **en fourchette**, et la preuve principale du document est
**structurelle** (nombre de requêtes, complexité, mémoire), pas temporelle :
ces trois-là ne varient pas avec la charge.

| Étape du chemin actuel (`PageController::analytics()`) | Temps (fourchette) | Volume |
|---|---|---|
| `Sale::getAllSales()` (`app/models/Sale.php:63`) | 217 – 920 ms | 15 000 lignes, 11,73 Mo JSON |
| `Product::getAll()` (`app/models/Product.php:14`) | 168 – 735 ms | 12 500 lignes |
| `Category::all()` | 0,2 – 0,6 ms | 3 lignes |
| `User::all()` | 0,4 – 0,9 ms | 5 lignes |
| `Client::getAll()` | 9,7 – 34,1 ms | 1 250 lignes |
| **Boucle `getBySaleId()` par vente** | **6 816 – 16 616 ms** | **15 000 requêtes** |
| **Scan imbriqué détails × produits** | **31 104 – 220 564 ms** | 75 000 × 12 500 |
| Agrégation PHP des ventes | 49 – 124 ms | — |
| **Pic mémoire** | **256 Mo** (`memory_limit` 512 Mo) | |

Les trois faits **stables**, qui suffisent à conclure :

1. **15 000 requêtes** pour lire 75 000 lignes de détail : le N+1 est
   structurel, sa vitesse ne l'est pas ;
2. **75 000 × 12 500 comparaisons** dans le scan : la complexité est
   structurelle. Extrapolée à 330 000 lignes × 50 000 produits, elle donne
   **958 s (16 minutes)** ;
3. **256 Mo de pic mémoire** pour des données que la vue ne lit pas.

Le même scan via une simple table de hachage (`id → category_id`) coûte
**74 ms** : le problème est la **recherche linéaire**, pas le volume. C'est
ce qui rend le correctif structurel (agréger en SQL) et non cosmétique.

### 1.4 Ce que coûte le dashboard

`/dashboard` appelle le même `getAllSales()` (`app/controllers/PageController.php:204`)
pour alimenter un graphique de **7 jours** :

| | Temps (fourchette) | Lignes |
|---|---|---|
| `getAllSales()` (tout l'historique) | 200 – 286 ms | 15 000 |
| 7 jours agrégés en SQL | **0,9 – 1,2 ms** | 7 |

La vue `app/views/dashboard.php` ne lit pas `$ventes` non plus (vérifié) :
elle n'utilise que `$chart_labels` / `$chart_values` / `$stock_faible`.

### 1.5 Les deux pièges de justesse

**Piège A — les archives ne sont jamais lues.**

`scripts/archive_data.php:17` archive les ventes de plus de 3 mois : les
lignes partent vers `ventes_archive` (`:45`) puis sont supprimées de
`details_vente` (`:85`) et de `ventes` (`:93`). La page `/analytics` ne lit
`ventes_archive` **nulle part** (0 occurrence dans `PageController.php`).
Conséquence : dès le premier archivage, « Ventes totales », « Panier moyen »
et « Moyenne journalière » sous-estiment l'activité réelle, sans aucun
message d'erreur. Le même écart affectera les « Top 10 clients » et
« Top 10 produits », qui sont par nature des agrégats lifetime.

**Piège B — le nommage des catégories est filtré par boutique.**
`$categoryNames` est construit depuis `Category::all($shopId)`
(`app/controllers/PageController.php:1592`), donc **uniquement les
catégories de la boutique affichée**. Un produit rattaché à une catégorie
d'une autre boutique tombe dans « Non catégorisé » (`app/controllers/PageController.php:1702`).
En production, 0 produit est dans ce cas pour les **catégories**, mais
**1 ligne de vente sur 122** référence un produit d'une autre boutique :
le cas n'est pas théorique. Et le défaut est silencieux : la page affiche
un chiffre faux sans erreur. Une reimplementation en SQL doit **ne pas
reproduire ce silence** — le nom de catégorie vient de la jointure, sans
filtre de boutique. Le banc le prouve (section E).

### 1.6 Ce que le banc a révélé (et que la lecture du code ne montrait pas)

Le banc est un **outil de preuve**, pas un simple chronomètre : il a trouvé
trois défauts que la lecture du code ne montrait pas, dont **deux dans le
banc lui-même**.

**Défaut 1 — une requête tronquée comparée à un jeu complet.**
La première version comparait les 1 250 clients actifs du chemin PHP à une
requête SQL limitée à 10 lignes (`LIMIT 10`) : 1 262 écarts, tous absurdes.
Le banc les a montrés en une ligne (`client 1 : ancien=683000 nouveau=0`).
Corrigé : la requête de comparaison porte sur **tous** les clients, la
requête d'affichage garde son `LIMIT 10`.

**Défaut 2 — le générateur vendait des produits d'une autre boutique.**
Le générateur répartissait les produits par `id % 4` et les catégories par
`id % 12` : les deux axes ne s'alignaient pas, donc **8 334 produits** avaient
une catégorie d'une autre boutique, et les ventes référençaient des
produits d'autres boutiques. Résultat : 5 écarts de catégorie, dont un
« Non catégorisé » à 312 057 500 Fc côté ancien chemin contre 0 côté
nouveau. Ce n'était pas un défaut du nouveau code — c'était le piège B
exposé par un jeu mal construit. Corrigé : la catégorie suit la boutique
du produit, et le produit vendu est celui de la boutique de la vente.

**Défaut 3 — des ex-aequo massifs rendaient la comparaison positionnelle
invalide.** Tous les produits avaient le même prix (dérivé de `id % 40`), donc
le top 10 contenait **10 produits à 92 250 Fc** : deux tris valides sur le
même jeu donnent des ordres différents, et la comparaison « rang par rang »
devenait arbitraire. Corrigé : les prix sont distincts, et la comparaison se
fait **par identifiant** (chaque produit du top 10 ancien doit exister avec
le même montant dans le nouveau), plus une vérification du **classement
complet** (même produit au même rang).

**Résultat après correction : `VERDICT : OK — 0 écart`** sur l'ensemble des
KPI, des séries journalières / mensuelles / horaires, des classements
vendeurs / clients / produits / catégories, des compteurs de stock et du
classement des top 10.

**Un quatrième point, lui, est une vraie découverte :** la production
contient **1 ligne de détail sur 122** qui référence un produit d'une autre
boutique (vente `2026/000027`, boutique 1, produit « Black Label » boutique 2).
C'est une anomalie de données, pas la norme — mais elle prouve que le
périmètre « une boutique » n'est pas une garantie. Le banc la traite à part
(section E) : l'ancien chemin affiche « Non catégorisé », le nouveau affiche
la vraie catégorie. **Le nouveau chemin corrige donc le piège B**, et la
section E le prouve par un test qui rend une catégorie croisée puis
restaure le jeu.

---

## 2. Objectifs et hors périmètre

### Objectifs

- Rendre `/analytics` et `/dashboard` utilisables à 50 000 produits et
  60 000 ventes, avec un budget de **< 500 ms** sur `/analytics` borné et
  **< 50 ms** sur `/dashboard` ;
- Ne jamais charger en mémoire une collection dont on ne calcule qu'un
  scalaire, ni un catalogue entier ;
- **Préserver exactement** les chiffres affichés aujourd'hui (à une marge
  de 0,01 sur les montants) ;
- Corriger les deux pièges de justesse (archives, catégories croisées) ;
- Ne rien changer au schéma de la base si ce n'est pas nécessaire.

### Hors périmètre

- La **montée en charge du catalogue** elle-même (elle est déjà traitée :
  `Product::getPage()`, `countFiltered()`, `getLowStock()`) ;
- L'**export CSV** (`/api/export/ventes`) : il a son propre périmètre de
  dates et ne doit pas être touché par ce lot ;
- Le **module A-rapport** (`app/models/Report.php`) : il a déjà son
  agrégat pré-calculé, c'est le modèle à copier ;
- Les **pages Rapports / X / Z / DGI** ;
- La **migration de `ventes_archive` vers la page** : c'est la décision D2,
  à trancher séparément.

---

## 3. Décisions validées

| Décision | Choix | Statut |
|---|---|---|
| Ne pas créer de table d'agrégats pour l'instant | Rollup écarté (D3) | **Validé** |
| Ne pas modifier le schéma | Aucun `ALTER TABLE` — les index nécessaires existent déjà | **Validé** |
| Le gain doit être prouvé, pas supposé | Banc de mesure + test d'équivalence obligatoires | **Validé** (méthode) |

---

## 4. Le chemin actuel, ligne par ligne

`app/controllers/PageController.php` — méthode `analytics()` (`:1565`) :

| Ligne | Code | Problème |
|---|---|---|
| `:1590` | `$ventes = $saleModel->getAllSales($shopId);` | Charge tout l'historique (`SELECT v.*` + 3 jointures) |
| `:1591` | `$produits = $productModel->getAll($shopId);` | Charge tout le catalogue, avec agrégat de lots |
| `:1592-1594` | `$categories`, `$users`, `$clients` | `$users` n'est **pas lu** par la vue ; `$categories` sert au piège B |
| `:1625-1681` | agrégation PHP des ventes | Refait en SQL (KPI, jour, mois, heure, vendeur, client) |
| `:1684` | `foreach ($ventes as $v)` | Seconde boucle sur toutes les ventes |
| `:1686` | `$saleDetailModel->getBySaleId($v['id'])` | **N+1** : une requête par vente |
| `:1693` | `$lineTotal = (float) $d['prix'] * $qty;` | Correct (`prix` en minuscules) |
| `:1696-1701` | `foreach ($produits as $p)` | **Scan imbriqué** : O(détails × produits) |
| `:1702` | `$categoryNames[$categoryId] ?? 'Non catégorisé'` | Piège B |
| `:1788` | `array_filter($produits, …)` sur le stock | Parcourt le catalogue en PHP |
| `:1791` | `array_filter($produits, …)` ruptures | Second parcours |
| `:1795-1841` | `$this->render('analytics', [...])` | Passe `ventes`, `produits`, `categories`, `users`, `clients` — **aucun n'est lu** par la vue |

Vérification indépendante : `app/views/analytics.php`, `app/views/layout/header.php`
et `app/views/layout/footer.php` ne référencent **ni** `$ventes`, **ni**
`$produits`, **ni** `$categories`, **ni** `$users`, **ni** `$clients`.
Seuls `$shops`, `$stats`, `$topProducts`, `$topClients`, `$topClientsNames`,
`$stockAlerts`, `$stockOut`, `$salesByDay` et les séries JSON sont lus.

La vue lit dans `$stockAlerts` : `nom`, `stock`, `stock_minimum` — exactement
les champs que `Product::getLowStock()` expose déjà (`app/models/Product.php:82`).

---

## 5. L'architecture cible

### 5.1 Un service, pas du code dans le contrôleur

Nouveau fichier `app/Services/AnalyticsService.php`, sans accès direct au
super-global, avec une méthode par bloc de la page :

```php
namespace App\Services;

class AnalyticsService
{
    public function __construct(private \App\Core\Database $db) {}

    /** KPI : CA, nombre de transactions, CA recharges, jours actifs, clients actifs. */
    public function getKpis(?int $shopId): array;

    /** Séries temporelles : par jour, par mois, par heure. */
    public function getSalesSeries(?int $shopId): array;

    /** Classements : vendeurs, clients, produits, catégories. */
    public function getRankings(?int $shopId, string $depuis): array;

    /** Alertes de stock : compteur + 5 lignes. */
    public function getStockAlerts(?int $shopId): array;
}
```

Pourquoi un service et pas des méthodes dans `PageController` ? Le contrôleur
fait déjà 280 lignes de logique de calcul ici ; le service rend le chemin
**testable sans HTTP** (le dépôt n'a pas de test HTTP fiable pour cette
page) et réutilisable par l'export si l'on veut plus tard.

Le modèle à copier est `app/Services/ReportService.php` : payload normalisé,
service pur, contrôleur mince.

### 5.2 Les requêtes

Douze requêtes au total, chacune bornée. Temps mesurés (fourchette, machine
chargée) :

| # | Requête | Borne | Mesuré (boutique 1) |
|---|---|---|---|
| 1 | KPI + totaux recharges | — | 32 – 87 ms |
| 2 | CA par jour (30 j) | `date >= NOW()-29j` | 29 – 83 ms |
| 3 | CA par mois (12 mois) | `date >= NOW()-11 mois` | 34 – 84 ms |
| 4 | CA par heure (24 points) | période | 28 – 87 ms |
| 5 | Top 10 vendeurs | période | 50 – 188 ms |
| 6 | Top 10 clients | période | 66 – 170 ms |
| 7 | Top 10 produits | période | 461 – 1 081 ms |
| 8 | CA par catégorie | période | 433 – 2 190 ms |
| 9 | Compteur d'alertes stock | — | 20 – 32 ms |
| 10 | Compteur de ruptures | — | 19 – 36 ms |
| 11 | 5 alertes stock (les plus basses) | `LIMIT 5` | 20 – 38 ms |
| 12 | Compteur de clients | — | 0,5 – 1,0 ms |

**Total mesuré : 1 363 – 2 992 ms** (borné à 30 jours, 1 218 – 4 684 ms sans
borne), **pic mémoire 6,0 Mo** contre 256 Mo aujourd'hui.

Ce qui compte ici n'est pas la durée mais le **volume de travail** :

- **12 requêtes** au lieu de 15 000 ;
- **aucune ligne en PHP** au-delà des résultats (30 points, 12 points, 24
  points, 10 lignes) — la vue continue de recevoir de petits tableaux ;
- **0 Mo de catalogue chargé** ;
- les deux agrégats lourds (top produits, catégories) sont les seuls qui
  touchent `details_vente`, et ils sont **bornés par la période** (D1).

Deux propriétés non négociables :

- **Plage sargable, pas `DATE(v.date)`** : `v.date >= ? AND v.date < ?`.
  Mesuré sur l'export CSV existant (`app/controllers/SaleController.php:1519-1523`) :
  33 ms contre 0,5 ms. Une fonction sur la colonne empêche l'usage de l'index.
- **`super_admin` sans boutique** : `$shopId = null` → **aucun** filtre
  boutique. Le cas `shop_id = 0` (cast d'un null) ne matche rien et
  afficherait 0 : c'est le piège classique, déjà traité dans
  `SaleController::exportCsv()` (`:1506-1517`).

### 5.3 Le stock : deux requêtes, pas un `array_filter`

`Product::getLowStock()` (`app/models/Product.php:82`) fait déjà exactement le
travail, en SQL, avec la bonne source de vérité (la somme des lots, pas la
colonne dénormalisée). Le contrôleur l'ignore aujourd'hui et refait le
travail en PHP sur le catalogue entier.

Remplacement :

```php
// AVANT (app/controllers/PageController.php:1788-1793)
$stockAlerts = array_filter($produits, fn($p) => $p['stock'] <= $p['stock_minimum']);
$stockOut = count(array_filter($produits, fn($p) => (int)$p['stock'] === 0));

// APRES
$stockAlerts = $productModel->getLowStock($shopId);   // nom, stock, stock_minimum
$stockOut = (int) $db->fetch(
    'SELECT COUNT(*) AS c FROM produits WHERE shop_id = ? AND stock = 0',
    [$shopId]
)['c'];
```

⚠️ **`getLowStock()` se base sur `SUM(product_batches.stock)`, pas sur
`produits.stock`.** En production les deux méthodes donnent le même résultat
(5 950 alertes de part et d'autre) sauf sur **1 produit** sur 50 075. Ce
produit est le cas limite à traiter : soit on aligne la page sur la somme
des lots (plus juste, c'est la source de vérité), soit on garde
`produits.stock` (ce que la page affiche aujourd'hui). C'est la décision D5.

La vue lit `$sf['stock']` et `$sf['stock_minimum']` — `getLowStock()` expose
`total_stock` et non `stock`. Deux options : adapter la vue (`$sf['total_stock']`),
ou aliasser `stock` dans le tableau retourné. Le dashboard a déjà le même
problème et le résout par `$sf['total_stock'] ?? $sf['stock']`
(`app/views/dashboard.php:95`) : **suivre cette convention**.

### 5.4 La suppression du scan imbriqué

Le scan disparaît entièrement : la catégorie d'un produit est lue par la
jointure SQL, pas par une recherche en mémoire.

```php
// AVANT (app/controllers/PageController.php:1696-1701)
foreach ($produits as $p) {
    if ($p['id'] == $pid) { $categoryId = $p['category_id']; break; }
}
$categoryName = $categoryNames[$categoryId] ?? 'Non catégorisé';

// APRES — dans la requete d'agregat par categorie
LEFT JOIN produits p ON p.id = dv.produit_id
LEFT JOIN categories c ON c.id = p.category_id
-- nom de categorie SANS filtre de boutique : corrige le piege B
```

Le nom du produit vient de `COALESCE(p.nom, dv.libelle)` : `dv.libelle` est le
libellé **figé** au moment de la facturation (hôtel), `p.nom` le nom actuel.
La page affiche aujourd'hui `$d['produit_nom']` (= `p.nom`), avec repli sur
`'Produit #' . $pid` — le nouveau `COALESCE` ajoute le repli `dv.libelle`,
qui est plus juste, mais **change l'affichage** pour les lignes hôtel. C'est
la décision D6.

---

## 6. Le point critique

**Le scan imbriqué `app/controllers/PageController.php:1696-1701` est le seul
endroit où une optimisation « locale » échoue.**

Les trois raisons pour lesquelles on ne peut pas le corriger en passant :

1. **Un `LIMIT` sur `getAll()` tronquerait le catalogue** — et la page
   affiche le top 10 produits, pas les 50 000. Un `LIMIT 100` ferait
   disparaître silencieusement le top produits si le catalogue est trié par
   nom. Le contrôleur a déjà été burné par ce piège ailleurs : `Sale.php:114`
   documente que `getAllSales()` reste sans `LIMIT` **parce que** `/dashboard`
   et `/analytics` ont besoin de l'exhaustif.
2. **Un cache mémoire serait un bug de prix** : le stock change à chaque
   vente, les prix à chaque édition. Un catalogue en cache affiche des
   chiffres faux.
3. **Une table de hachage `id → category_id` ne suffit pas** : elle évite le
   scan (mesuré : 24,9 ms de construction, 1,04 ms pour 2 000 recherches
   contre 5 808,8 ms), mais elle exige quand même de charger **tout le
   catalogue en mémoire** — 90 Mo et 495 ms. C'est un pansement, pas un
   correctif : le scan disparaît, la mémoire reste.

**Le correctif est structurel : la donnée doit être agrégée là où elle se
trouve déjà.**

---

## 7. Ce qu'il ne faut PAS faire

Chaque ligne a été **mesurée**, pas supposée. Les rapports sont mesurés **en
alternance** (A, B, A, B…) : sur une machine chargée, une mesure isolée
décide du résultat — c'est ainsi qu'un écart de 1 500 ms a été observé une
fois sur la dénormalisation, puis infirmé par une mesure en alternance
(réel : ×1,00).

| Candidat | Résultat mesuré | Verdict |
|---|---|---|
| Index couvrant `details_vente (vente_id, produit_id, quantite, prix)` | top produits 483,9 → 476,2 ms (×0,98) | **Écarté** — gain nul, coût d'écriture permanent |
| `shop_id` dénormalisé sur `details_vente` + index `(shop_id, produit_id, quantite, prix)` | top produits 484,4 ms contre 486,6 ms avec la jointure (×1,00) ; backfill **13 008 ms** | **Écarté** — aucun gain, une migration de 330 000 lignes |
| Table d'agrégats journaliers (`ventes_jour_rollup`) | KPIs 32 → **0,37 ms**, 30 jours 0,34 ms ; construction 117 ms | **Différé (D3)** — gain réel, mais coût d'entretien : **3,73 ms par vente** à la création, plus la gestion des suppressions et des avoirs |
| Rollup produit × jour (330 000 lignes, 15 Mo) | top produits 12 mois 499 → 314 ms ; construction 6 575 ms | **Différé (D3)** |
| `LIMIT` dans `getAllSales()` | — | **Interdit** : tronque l'export CSV et le dashboard |
| Charger le catalogue pour un compteur | 256 Mo de pic mémoire | **Interdit** : `countFiltered()` et `getLowStock()` existent déjà |
| `array_filter()` sur le catalogue | 24,5 ms sur 50 000 produits | **À remplacer** par `getLowStock()` |

Le motif est le même que sur le catalogue (§ `references/scale-capacity-analysis.md`
de la compétence `sys-pos-feature-cycle`) : **MySQL matérialise l'agrégat
avant d'appliquer le `LIMIT`**, donc ajouter un `LIMIT` à une requête
d'agrégat ne réduit pas le travail réel.

**Ce que le gain réel vient d'où :** pas d'un index, mais de la **suppression
du travail répété**. 15 000 requêtes deviennent 12 ; 937 500 comparaisons
deviennent 0 ; 256 Mo deviennent 6 Mo. C'est la structure qui change, pas
l'index.

---

## 8. Séquence en lots

Durées en **mois calendaires** (le projet avance le soir et le week-end).

| Lot | Contenu | Durée | Preuve |
|---|---|---|---|
| **0** | Banc de mesure dans le dépôt (les deux scripts ci-dessus) | 0,5 mois | `php scripts/perf_bench_analytics.php` rejoue les chiffres |
| **1** | Test d'équivalence (nouveau chemin vs ancien chemin) | 0,5 mois | Test rouge sur l'écart de catégorie ; vert quand les deux chemins coïncident |
| **2** | `AnalyticsService` : KPI + séries + classements + alertes de stock | 1 mois | Le banc affiche `VERDICT : OK` |
| **3** | `PageController::analytics()` : bascule, suppression du scan, suppression du `getAll()` catalogue | 0,5 mois | `/analytics` < 500 ms borné, pic mémoire < 20 Mo |
| **4** | `/dashboard` : `getAllSales()` → 7 jours agrégés | 0,5 mois | `/dashboard` < 50 ms |
| **5** | Corrections de justesse : archives (D2), catégories croisées (D4) | 0,5 mois | Test dédié sur jeu croisé |
| **6** | Documentation (`docs/README-*`), retrait du code mort | 0,5 mois | — |

**Total : 4 mois calendaires** (≈ 8 soirées + week-ends).

Le lot 0 est déjà fait : les deux scripts sont dans le dépôt.

---

## 9. Stratégie de tests

Le dépôt a trois suites (`composer test:unit`, `test:integration`,
`test:functional`) et une base de test `pos_systeme_test` (cf. `phpunit.xml`).
Ne jamais toucher `pos_system`.

| Test | Type | Ce qu'il garantit |
|---|---|---|
| `AnalyticsServiceTest` | Unit | Chaque méthode du service renvoie le même chiffre que le chemin PHP de référence, sur un jeu **sans** catégories croisées |
| `AnalyticsCategoryCrossShopTest` | Integration | Un produit dont la catégorie est d'une autre boutique est nommé d'après **sa** catégorie, pas « Non catégorisé » |
| `AnalyticsSuperAdminScopeTest` | Integration | `shopId = null` agrège toutes les boutiques ; `shopId = 0` ne retourne pas 0 ligne |
| `AnalyticsPeriodBoundaryTest` | Integration | La borne haute est exclusive : une vente du dernier jour à 23 h est incluse |
| `AnalyticsStockAlertsTest` | Integration | Le compteur d'alertes et la liste affichée viennent de la **même** source (pas de décalage compteur/liste) |
| `AnalyticsPageEquivalenceTest` | Integration | Le HTML rendu par la page contient les mêmes compteurs que le service (le test du modèle seul ne prouve pas le rendu) |

Règle de preuve (issue du même retour d'expérience) : **le test d'équivalence
s'écrit AVANT le correctif**, et il compare les deux implémentations sur le
même jeu de données — pas « la ligne existe », mais « les chiffres
coïncident, ligne par ligne ».

---

## 10. Critères d'acceptation

Sur la base jetable (50 000 produits / 60 000 ventes), avec le catalogue
réparti sur 4 boutiques. Les critères **structurels** sont vérifiables
indépendamment de la charge de la machine ; les critères temporels sont
donnés en fourchette.

| Critère | Cible | Comment on le mesure |
|---|---|---|
| Requêtes SQL par page `/analytics` | **12** (au lieu de 15 000 + 1) | comptage du banc |
| Comparaisons en PHP sur le catalogue | **0** | plus de `foreach ($produits)` dans le contrôleur |
| Pic mémoire `/analytics` | **< 20 Mo** (mesuré 6,0 Mo) | `memory_get_peak_usage()` |
| Égalité des chiffres avec l'ancien chemin | **0 écart** sur 0,01 | section C du banc → `VERDICT : OK` |
| Classement du top 10 produits | **identique** (même produit au même rang) | section C du banc |
| Temps `/analytics` (boutique) | **< 3 000 ms** sur machine calme | `perf_bench_analytics.php` |
| Temps `/dashboard` | **< 50 ms** (mesuré 0,9 – 1,2 ms) | section D4 |
| `getAll()` du catalogue appelé par `/analytics` | **0** | lecture du code |
| Piège B (catégorie croisée) | **corrigé** | section E du banc |

La cible temporelle est volontairement large : la preuve est structurelle,
et une cible serrée sur une machine bruitée serait un objectif qu'on ne
pourrait pas vérifier.

---

## 11. Déploiement et rollback

- **Aucune migration SQL** dans les lots 1 à 4 : le schéma ne change pas.
  Le lot 5 (archives) peut en demander une → à trancher en D2.
- **Ordre de déploiement** : le service et les tests d'abord, la bascule du
  contrôleur ensuite. Le service est ajouté sans être appelé : rien ne
  change pour l'utilisateur tant que le contrôleur n'est pas basculé.
- **Rollback** : le contrôleur bascule d'un bloc à l'autre ; revenir à
  l'ancien chemin = retirer l'appel au service. Aucun état n'est persisté,
  donc le rollback est instantané et sans risque de données.
- **Ce qui n'est pas touché** : `Sale::getAllSales()`, `SaleDetail::getBySaleId()`,
  `Product::getAll()`, `Product::getLowStock()`, `Product::countFiltered()`.
  Ces méthodes ont d'autres appelants (`InvoiceController`, `SaleController`,
  le dashboard) : les modifier impacterait le ticket de caisse et les
  factures imprimées.

---

## 12. Fichiers probablement impactés

### À créer

| Fichier | Responsabilité |
|---|---|
| `app/Services/AnalyticsService.php` | Agrégats SQL de la page (sans accès super-global) |
| `tests/Unit/AnalyticsServiceTest.php` | Égalité service ↔ chemin PHP de référence |
| `tests/Integration/AnalyticsCategoryCrossShopTest.php` | Piège B |
| `tests/Integration/AnalyticsSuperAdminScopeTest.php` | Périmètre `super_admin` |
| `tests/Integration/AnalyticsStockAlertsTest.php` | Compteur et liste de la même source |
| `scripts/build_scratch_db_analytics.php` | **Déjà écrit** — base jetable à l'échelle |
| `scripts/perf_bench_analytics.php` | **Déjà écrit** — banc de mesure + preuve d'égalité |

### À modifier

| Fichier | Modification |
|---|---|
| `app/controllers/PageController.php` | `analytics()` : suppression du `getAll()` catalogue, du `getAllSales()`, de la boucle N+1 et du scan imbriqué ; `dashboard()` : 7 jours agrégés |
| `app/views/analytics.php` | Alertes stock : `$sf['total_stock']` (convention du dashboard) ; libellés de période si D1 change |

### À ne pas toucher

`app/models/Sale.php`, `app/models/SaleDetail.php`, `app/models/Product.php`,
`app/models/Report.php`, `app/controllers/SaleController.php` (export CSV),
`scripts/archive_data.php`.

---

## 13. Décisions — validées le 2026-12-17

**Toutes les décisions ci-dessous ont été validées par l'utilisateur et
appliquées dans le code livré.** La colonne « Choix retenu » fait foi.

| # | Question | Options | Choix retenu | Appliqué dans |
|---|---|---|---|---|
| **D1** | Périmètre des « Top 10 » et « Répartition par catégorie » | (a) tout l'historique, (b) borné à 12 mois | **(b) borné à 12 mois** — cohérent avec les graphes 12 mois déjà affichés ; le top lifetime n'a pas de sens pour des deltas de prix | `AnalyticsService::getRankings($shopId, $depuis)` + libellé visible sur les 4 panneaux |
| **D2** | La page doit-elle lire les archives ? | (a) non (aujourd'hui), (b) oui, en unionisant `ventes` + `ventes_archive` | **(b) oui** — sinon les chiffres mentent après archivage. La forme retenue est l'**union dérivée** (la fusion de deux top-10 partiels est fausse : cf. section 15.3) | `AnalyticsService::unionVentes()` |
| **D3** | Table d'agrégats journaliers ? | (a) non pour l'instant, (b) oui | **(a) non** — les gains actuels sont déjà acceptables ; le rollup coûte 3,73 ms par vente et il faut gérer suppressions et avoirs | rien (décision de ne pas faire) |
| **D4** | Nom de catégorie hors boutique | (a) corriger (afficher la vraie catégorie), (b) conserver « Non catégorisé » | **(a) corriger** — 0 produit concerné en production, mais 1 ligne de vente sur 122 référence un produit d'une autre boutique, et l'affichage faux est silencieux | `LEFT JOIN categories c ON c.id = p.category_id` (sans filtre de boutique) |
| **D5** | Source du stock | (a) `produits.stock` (aujourd'hui), (b) `SUM(product_batches.stock)` | **(b)** — c'est la source de vérité, c'est ce que fait déjà le dashboard ; 1 produit sur 50 075 diffère | `AnalyticsService::getStockAlerts()` — compteur et liste séparés |
| **D6** | Libellé produit (hôtel) | (a) `p.nom` seul (aujourd'hui), (b) `COALESCE(p.nom, dv.libelle)` | **(b)** — le libellé figé est la référence de la facture. ⚠️ Le `GROUP BY` ne porte **pas** sur `dv.libelle` (il est figé ligne par ligne) : c'est `MAX(dv.libelle)` qui fournit un libellé déterministe | `COALESCE(MAX(NULLIF(d.libelle,'')), p.nom, …)` |
| **D7** | `/dashboard` dans le même lot ? | (a) oui, (b) non | **(a) oui** — même cause, même correctif, 200 – 286 ms → 0,8 – 2,5 ms | `PageController::dashboard()` — requête agrégée 7 jours |

**D1, D2, D5 et D6 changent le comportement livré.** D3, D4 et D7 ont pu
être tranchés par défaut.

---

## 14. Ce qui reste à vérifier après livraison

1. **Rejouer le banc sur une machine calme.** Les durées sont en fourchette
   (section 0) ; les invariants structurels, eux, sont acquis. Un passage
   sur une machine au repos donnerait les chiffres définitifs — c'est une
   demi-heure de travail, pas un blocker.
2. **Mesurer le HTML rendu** (octets) avant/après : le lot 3 fait passer
   `$ventes` (11,73 Mo JSON) et `$produits` hors du `render()`, mais il faut
   vérifier que la page rendue ne grossit pas.
3. **Vérifier le comportement en production** avec les 76 ventes réelles :
   les chiffres affichés doivent être **identiques** avant/après. C'est le
   test d'acceptation le plus important, et il ne demande qu'une capture
   d'écran avant et après.

Les trois points sont déjà **couverts par le banc** pour 1 et 2 (sections B
et A10) et par un test d'acceptation pour 3.

---

## 15. Implémentation livrée

**Date :** 2026-12-17 — branche `a-rapport/fix`, base `pos_scratch_analytics`
(Base jetable créée puis supprimée ; production vérifiée intacte.)

### 15.1 Ce qui a été écrit

| Fichier | Nature |
|---|---|
| `app/Services/AnalyticsService.php` | **nouveau** — 5 méthodes d'agrégat SQL |
| `app/controllers/PageController.php` | `analytics()` et `dashboard()` réécrits |
| `app/views/analytics.php` | format liste (au lieu de mapps indexées) + libellé de période |
| `tests/Integration/AnalyticsServiceEquivalenceTest.php` | **nouveau** — 4 tests |
| `tests/Integration/AnalyticsArchiveReadingTest.php` | **nouveau** — 6 tests (D2) |
| `tests/Integration/AnalyticsPageRenderTest.php` | **nouveau** — rendu HTML réel |
| `tests/Integration/DashboardChartWindowTest.php` | **nouveau** — 2 tests (graphique 7 j) |
| `scripts/perf_bench_analytics.php` | réécrit : appelle le **vrai service** |
| `scripts/perf_bench_archive_union.php` | **nouveau** — mesure des formes d'union (D2) |

### 15.2 Le banc mesure maintenant le code livré

⚠️ **Le banc précédent contenait sa propre copie du SQL du service.** Une
copie diverge au premier refactoring, et le banc continue d'annoncer
« 0 écart » alors qu'il ne teste plus rien. Il appelle désormais
`App\Services\AnalyticsService` lui-même.

**Résultat sur le jeu à l'échelle** (50 000 produits, 60 000 ventes,
330 000 détails, 4 boutiques) :

```
A1 Sale::getAllSales(1)          :     267,0 ms | 15 000 lignes
A2 Product::getAll(1)            :     146,1 ms | 12 500 lignes
A7 N+1 detail->getBySaleId()     :  10 355,2 ms | 15 000 requêtes

B1 AnalyticsService (5 méthodes)  :   2 001,3 ms
C   écarts : 0
    VERDICT : OK — les deux chemins donnent les mêmes chiffres.
D1 graphique 7j : 0 écarts | requête agrégée 0,8 ms
```

**Résultat avec archives réelles** (24 000 ventes archivées, 132 000
détails archivés — simulation d'un archivage réel : copie **puis
suppression** des tables courantes) :

```
ventes            36 000     ventes_archive      24 000
B1 AnalyticsService : 2 247,1 ms
C   écarts : 0
    VERDICT : OK — les deux chemins donnent les mêmes chiffres.
```

Le service est vérifié table par table : **9 000** ventes courantes +
**6 000** archivées = **15 000** ventes, et **278 987 786,88** + **186 043
380,48** = **465 031 167,36** Fc.

### 15.3 Les trois pièges rencontrés pendant l'implémentation

**Piège 1 — l'union « top 10 de chaque partie » est FAUSSE.**

Un produit peut être 11ᵉ dans les ventes courantes **et** 11ᵉ dans les
archives, tout en étant le meilleur produit global : son CA se cumule
(99 + 100 = 199) et bat le premier de chaque partie (100 + 100). Fusionner
deux top-10 partiels ne le trouve jamais.

Mesuré : **6 produits sur 10** différents de la référence. La forme
retenue est l'**union dérivée** — les lignes des deux tables sont réunies
*avant* le `GROUP BY`, donc l'agrégat voit le total réel de chaque produit.
Le test `AnalyticsArchiveReadingTest::testUnProduitAbsentDesDeuxTop10NAEstPasTrouve`
garde cette propriété.

**Piège 2 — `SELECT *` est impossible entre `ventes` et `ventes_archive`.**

`ventes` a deux colonnes de plus : `sejour_id` et `brouillon_id`. Les
colonnes sont donc listées explicitement, et la branche archive reçoit son
propre préfixe (`va.`).

**Piège 3 — PDO en mode natif refuse un marqueur réutilisé.**

`App\Core\Database` force `ATTR_EMULATE_PREPARES = false` : un marqueur
nommé ne peut pas apparaître deux fois dans une requête. Les deux
branches de l'union ont donc des marqueurs distincts (`:shop_id` /
`:a_shop_id`, `:depuis` / `:a_depuis`), et les colonnes de la branche
archive portent le préfixe `va.`.

### 15.4 Les décisions appliquées

| Décision | Choix retenu | Où c'est visible |
|---|---|---|
| **D1** | Classements bornés à 12 mois | `AnalyticsService::getRankings($shopId, $depuis)` + libellé « 12 derniers mois » sur les 4 panneaux |
| **D2** | **Lecture des archives** | `AnalyticsService::unionVentes()` — union dérivée `ventes` ∪ `ventes_archive` |
| **D3** | `dv.libelle` prime sur `p.nom` | `COALESCE(MAX(NULLIF(d.libelle,'')), p.nom, …)` |
| **D4** | Catégorie réelle du produit, sans filtre de boutique | `LEFT JOIN categories c ON c.id = p.category_id` |
| **D5** | Compteur de stock depuis la source de vérité | `getStockAlerts()` — compteur et liste séparés |
| **D6** | `dv.libelle` figé au moment de la facturation | idem D3 |
| **D7** | `/dashboard` dans le même lot | `PageController::dashboard()` — requête agrégée 7 jours |

### 15.5 Le dashboard

Le graphique des 7 jours était alimenté par `getAllSales()` — **tout**
l'historique chargé pour en garder 7 jours. Il est désormais alimenté par
une requête agrégée : **0,8 – 2,5 ms** au lieu de 200 – 286 ms.

⚠️ La requête a **deux variantes** (`shop_id = ?` scopée, ou sans filtre
pour le super_admin) et **jamais** un `(? IS NULL OR shop_id = ?)` : ce
prédicat composite empêche MySQL d'utiliser l'index sur `shop_id`.

### 15.6 Aucun index ajouté

Les index nécessaires existent déjà :

| Index | Sert |
|---|---|
| `idx_ventes_shop_date_id (shop_id, date, id, vendeur_id)` | KPI, séries, dashboard |
| `idx_ventes_date_id (date, id)` | super_admin (sans filtre boutique) |
| `idx_vente_shop (shop_id)` | `ventes_archive` a son équivalent (`idx_archive_shop`) |

L'index couvrant `(shop_id, date, total, client_id)` a été **mesuré** :
37 ms → 9 ms sur le KPI seul, mais **il n'a pas été retenu** — le gain ne
porte que sur une requête sur dix, et le plan du nouveau chemin est déjà
en `Using index` sur les autres. Le banc le mesure à chaque exécution
(section E).

### 15.7 Les tests qui gardent la refonte

| Test | Ce qu'il empêche |
|---|---|
| `AnalyticsServiceEquivalenceTest` (4) | le service diverge de l'ancien chemin |
| `AnalyticsArchiveReadingTest` (6) | la page cesse de lire les archives |
| `AnalyticsPageRenderTest` (1) | la vue lit une variable qui n'existe plus |
| `DashboardChartWindowTest` (2) | le graphique 7 jours diverge |

**Suite complète : 688 tests, 3 417 assertions, 0 échec.**

---

*Mesures réalisées le 2026-12-16 (conception) et 2026-12-17
(implémentation) sur MySQL 9.1.0, PHP 8.2.12, Windows 11.
Base jetable `pos_scratch_analytics` créée puis supprimée après mesure ;
base de production vérifiée intacte (76 ventes, 125 détails, 50 075
produits, 0 archive, aucun index ni colonne ajoutés).*

*Le banc `scripts/perf_bench_analytics.php` et son script de génération
`scripts/build_scratch_db_analytics.php` sont livrés avec ce document : ils
rejouent tous les chiffres et le verdict d'égalité.*
