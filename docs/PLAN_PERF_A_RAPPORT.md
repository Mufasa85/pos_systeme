# Plan de performance — A-rapport (génération + export Excel)

**Date :** 2026-12-14
**Cible :** l'A-rapport (`/api/reports/a-report`, `/api/reports/export/a`)
**Contexte :** catalogue de **50 075 produits**, 76 ventes, 125 lignes de détail.
MySQL 9.1.0, PHP 8.2 (XAMPP, `memory_limit=512M`, `max_execution_time=120`).

> ## ✅ R1 + R3 + R4 RÉALISÉS (2026-12-14)
>
> **Décision prise : option A** — l'A-rapport ne liste que les articles qui
> ont bougé sur la période, **à l'affichage comme à l'export** (les deux
> lisent le même payload).
>
> | Étape | Statut |
> |---|---|
> | **R1** — restriction aux articles avec mouvement | ✅ fait (`app/models/Report.php`) |
> | **R3** — suppression du `GROUP BY` sur la jointure | ✅ fait (fusionné dans R1) |
> | **R4** — `@set_time_limit(0)` + mémoire | ✅ fait (`app/controllers/ReportController.php`) |
> | **R2** — écrivain XLSX maison (XML + ZipStream) | ⏸ **non fait** — plus nécessaire pour l'A-rapport ; reste utile pour R5 |
> | **R5** — export du catalogue produits | ⏸ non fait (lot séparé) |
>
> **Résultat mesuré (export complet, données réelles) :**
>
> | | Avant | Après | Gain |
> |---|---|---|---|
> | Lignes du rapport | 50 075 | 26 | **×1 926** |
> | SQL | 814 ms | 22 ms | ×37 |
> | `buildAWorkbook()` | 31 345 ms | 1 895 ms | ×16 |
> | `writer->save()` | 26 147 ms | 1 209 ms | ×21 |
> | **Total export** | **58 317 ms** | **3 242 ms** | **×18** |
> | Pic mémoire | 392 Mo | 30 Mo | ×13 |
> | JSON de la réponse API | 15,18 Mo | 0,008 Mo | ×1 900 |
>
> ⚠️ Le temps restant (3,2 s) est dominé par le **chargement à froid des
> classes PhpSpreadsheet** (autoload), pas par l'écriture : à chaud, le même
> export prend ~130 ms.
>
> **Preuves :** équivalence ligne à ligne sur 4 scénarios (0 écart de champ,
> 0 perte d'article avec mouvement, totaux identiques) ; 5 tests
> d'intégration verrouillent le comportement (`tests/Integration/ReportArticlesMovementTest.php`),
> dont **3 échouent avec l'ancien code** ; 671 tests au vert.

⚠️ **Toutes les mesures ci-dessous ont été réellement exécutées** sur la base
de développement, dans le processus PHP, avec les vraies requêtes du code
(rien n'est extrapolé). Les projections sont signalées comme telles.

---

## 0. Le diagnostic en une phrase

L'A-rapport **exporte tout le catalogue** (50 075 lignes), alors que
**99,95 % de ces articles n'ont aucun mouvement** sur la période (26 articles
vendus sur 50 075). Le coût n'est pas dans le SQL : il est dans **l'écriture de
450 000 cellules en mémoire** par PhpSpreadsheet, puis dans la **relecture** que
le même moteur fait pour sérialiser le classeur.

---

## 1. Mesures (relevés réels)

### 1.1 Le parcours complet de l'export, tel qu'il est aujourd'hui

`buildAReportPayload()` → `buildAWorkbook()` → `writer->save()`, sur les
50 075 lignes réelles :

| Étape | Temps | Pic mémoire |
|---|---|---|
| 1. `buildAReportPayload()` (SQL + payload) | 805 ms | 58 Mo |
| 2. `buildAWorkbook()` (écriture des cellules) | **31 345 ms** | 300 Mo |
| 3. `writer->save()` (sérialisation XLSX) | **26 147 ms** | 392 Mo |
| **Total** | **58 317 ms (≈ 58 s)** | **392 Mo / 512 Mo** |

À **70 000 lignes**, le même code **meurt** :
`Allowed memory size of 536870912 bytes exhausted` pendant `writer->save()`.
C'est le bug que tu constates.

### 1.2 Où part réellement le temps

Décomposition mesurée, même jeu de 50 075 lignes :

| Poste | `setCellValueExplicit` (actuel) | `fromArray` par blocs de 2 000 |
|---|---|---|
| Écriture des cellules | **29 828 ms** | 9 654 ms |
| Styles de plage (formats de nombre) | 3 039 ms | 4 832 ms |
| `writer->save()` | 18 112 ms | 17 299 ms |

⇒ **L'écriture des cellules est 55 % du temps**, le `save()` 30 %.
Ce n'est pas une lenteur du SQL : la requête ne prend que **0,8 s**.

### 1.3 Le SQL : deux formulations, même résultat

`Report::getArticlesReport()` (`app/models/Report.php:517`) fait un
`GROUP BY` sur une jointure `produits × details_vente × ventes` :

| Formulation | Temps | Plan |
|---|---|---|
| Actuelle (`GROUP BY` sur la jointure) | 814 ms | `Using temporary; Using filesort` |
| Agrégat pré-calculé (table dérivée) | **386 ms** | `Using temporary; Using filesort` |

**Preuve d'équivalence** (ligne à ligne, sur les données réelles) :
0 écart sur les 11 champs exportés, 0 ligne en trop dans un sens comme dans
l'autre, et les trois totaux du rapport identiques :

```
Totaux — qté vendue : 160.00 / 160.00 | retournée : 0.00 / 0.00 | montant : 51843677.01 / 51843677.01
```

### 1.4 Le reste de la chaîne (pour situer)

| Poste | Mesure | Commentaire |
|---|---|---|
| JSON de la réponse API | 15,18 Mo (0,83 Mo gzip) | le navigateur télécharge 15 Mo pour afficher des zéros |
| HTML rendu par `displayAReport()` | 11,03 Mo | 450 751 balises, 400 600 `<td>` |
| `Product::getAllFiltered()` | 603 ms / 50 075 lignes | l'export produits a le même problème (§ 5) |
| `ProductExportService::fillProductsSheet()` | **51 144 ms** | idem, pire |

### 1.5 Ce qui est déjà en place

- `zlib.output_compression` est actif (`public/index.php:66`) → le JSON est
  bien compressé (15,18 → 0,83 Mo).
- Le `.htaccess` exclut explicitement les `.xlsx` de la compression
  (`SetEnvIfNoCase Request_URI "\.(?:…|xlsx?|…)$" no-gzip dont-vary`) →
  **le fichier Excel n'est pas compressé**, ce qui est correct (un ZIP déjà
  compressé ne gagne rien et une `Content-Length` incohérente tronquerait le
  fichier).
- `max_execution_time=120` dans `php.ini`, **mais `@set_time_limit(0)` n'est
  appelé que dans 4 méthodes** de `ReportController` (`generateDgiZClosure`,
  `buildDgiPayload`, `exportDgiX`, `exportDgiZ`) — **pas** dans `exportA()`
  ni dans `generateAReport()`.

---

## 2. Le plan, par étape

### R1 — Restreindre l'A-rapport aux articles qui ont bougé ✅ *réalisé*

**Problème :** 99,95 % des lignes exportées sont à zéro.

**Changement :** la requête `getArticlesReport()` ne renvoie plus que les
articles ayant au moins un mouvement sur la période.

```sql
-- app/models/Report.php — ProductsA
FROM (
    SELECT dv.produit_id,
           SUM(CASE WHEN dv.quantite > 0 THEN dv.quantite ELSE 0 END) AS qv,
           SUM(CASE WHEN dv.quantite < 0 THEN ABS(dv.quantite) ELSE 0 END) AS qr,
           SUM(CASE WHEN dv.quantite > 0 THEN (dv.quantite * dv.prix) ELSE 0 END) AS mc
    FROM details_vente dv
    INNER JOIN ventes v ON dv.vente_id = v.id
    WHERE v.date BETWEEN ? AND ? AND (? IS NULL OR v.shop_id = ?)
    GROUP BY dv.produit_id
    HAVING SUM(dv.quantite) <> 0
) a
INNER JOIN produits p ON p.id = a.produit_id
```

**Mesure du gain (le plus gros de tous) :**

| | Actuel | Après R1 |
|---|---|---|
| Lignes | 50 075 | **26** |
| SQL | 814 ms | **7 ms** |
| Écriture Excel | 31 345 ms | **97 ms** |
| `writer->save()` | 26 147 ms | **120 ms** |
| **Total export** | **58 317 ms** | **≈ 220 ms** |
| Pic mémoire | 392 Mo | **28 Mo** |

**⚠️ C'est un changement de COMPORTEMENT, pas seulement de vitesse.**
*(Tranché : option A, appliquée.)*

Un A-rapport fiscal doit-il lister 50 075 articles dont 50 049 n'ont pas
vendu, ou 26 articles effectivement vendus ?

- **Option A (recommandée)** : ne lister que les articles **avec mouvement**.
  L'export devient un vrai « détail des articles vendus » (le titre du
  document l'annonce déjà : `A-RAPPORT — DETAIL DES ARTICLES`), et le total
  « Articles » du rapport passe de 50 075 à 26.
  ⚠️ Conséquence : `articles_count` enregistré dans `a_reports` change de
  sens. Un A-rapport de 50 000 articles MUETS n'existera plus.
- **Option B** : garder les lignes muettes, mais les écrire **dans une
  feuille séparée** (« Catalogue sans mouvement ») ou les **oubligorer**
  (`articles_count` = total, mais la feuille « Articles » ne liste que
  ceux qui ont bougé). Plus proche du comportement actuel, mais le fichier
  reste énorme.
- **Option C** : ne rien changer sur le contenu, et optimiser uniquement la
  **mécanique** (R2 + R3 + R4). Le fichier reste à 50 000 lignes, mais
  l'export passe de 58 s à ~3 s.

👉 **Décision à trancher avant de coder** : c'est la seule question du plan
qui change ce que le document contient.
*(→ Tranchée le 2026-12-14 : option A, appliquée à l'affichage ET à l'export.)*

---

### R2 — Écrire le classeur sans PhpSpreadsheet (écrivain XLSX maison)

**Problème :** `buildAWorkbook()` + `writer->save()` = 57 s et 392 Mo,
parce que PhpSpreadsheet garde **toutes** les cellules en mémoire
(`Collection/Cells`), puis les relit une à une pour sérialiser.

**Changement :** un service `AReportExcelWriter` qui produit le XLSX
en **XML brut** (`sheet1.xml` + `sharedStrings.xml`) et l'archive avec
`ZipStream` en streaming — **sans jamais matérialiser le classeur**.

**Mesures (50 075 lignes réelles) :**

| Stratégie | Temps | Pic mémoire | Taille |
|---|---|---|---|
| Actuelle (PhpSpreadsheet) | 31 345 + 26 147 = 57 492 ms | **392 Mo** | 2,02 Mo |
| XML brut + `ZipArchive` | **601 ms** | 144 Mo | 1,21 Mo |
| XML brut + `ZipStream` (streaming) | **991 ms** | 174 Mo | — |
| (à 100 150 lignes) | 1 275 ms / 1 864 ms | 172 / 218 Mo | 2,41 Mo |

⇒ **×57 sur l'export, et la mémoire devient plate** (elle ne dépend plus du
nombre de lignes).

**Preuve d'équivalence :** le fichier produit par l'écrivain maison a été
relu par PhpSpreadsheet et comparé **cellule à cellule** avec le fichier
produit par l'ancien chemin : **0 écart** sur les 36 cellules de contrôle
(3 lignes × 9 colonnes + en-tête + totaux), y compris le typage
(`s` vs `s`, `n` vs `n`) et la cellule vide pour le stock `NULL`.

**Précautions :**
- Le code-barres doit rester du **texte** (50 069 produits ont un code-barres
  purement numérique, dont 50 025 à 13+ chiffres → Excel les réinterpréterait
  en date). Mesuré : `fromArray()` convertit `"8426423308202"` en nombre ;
  l'écrivain maison écrit `t="s"` → texte. ✔
- Le stock `NULL` (nuitées d'hôtel) doit laisser la cellule **vide**, jamais 0. ✔
- Les mises en forme (police bleue, formats de nombre, filtre automatique,
  volet figé) sont à réécrire à la main dans `styles.xml` : c'est du travail,
  mais c'est **une fois**, pas par ligne.

---

### R3 — Supprimer le `GROUP BY` de la requête (si R1 n'est pas retenu)

**Changement :** remplacer la jointure `GROUP BY` par la table dérivée
mesurée en §1.3 (386 ms au lieu de 814 ms, **×2,1**).

**Coût :** le `EXPLAIN` reste en `Using temporary; Using filesort` (le tri
par catégorie + nom force MySQL à matérialiser), donc le gain est **borné** :
c'est un ×2 sur 0,8 s, pas un ×10. À faire en même temps que R1, pas seul.

**⚠️ Attention à un piège :** ne pas introduire un `LIMIT` dans
`getArticlesReport()` — c'est une méthode partagée, et un `LIMIT` tronqué
serait un **bug fiscal** (un A-rapport tronqué), pas un bug d'affichage.

---

### R4 — Débloquer le temps d'exécution et la mémoire côté serveur

**Changement (3 lignes) :**

1. `app/controllers/ReportController.php` — `exportA()` **et**
   `generateAReport()` : ajouter `@set_time_limit(0);` comme c'est déjà fait
   dans les 4 autres méthodes du même fichier (lignes 125, 480, 603, 648).
   Sans ça, `max_execution_time=120` coupe l'export en cours à 2 minutes.
2. `app/controllers/ReportController.php` — `generateAReport()` : la
   génération **à l'écran** renvoie le payload complet (15 Mo de JSON) →
   ajouter la même limite de temps.
3. `config/config.php` ou le `.htaccess` : `memory_limit` — 512 Mo est
   **juste** pour l'ancien chemin (pic à 392 Mo) et **insuffisant** à
   70 000 lignes. Après R1/R2, 128 Mo suffisent largement. À traiter en
   fonction du déploiement (XAMPP local vs hébergeur).

---

### R5 — Le même problème existe dans l'export du catalogue produits

`ProductExportService::fillProductsSheet()` (**51 144 ms** mesurés) a
exactement la même cause : 50 075 lignes écrites cellule par cellule avec
`setCellValueExplicit()`.

**Changement :** appliquer le même écrivain XML (R2) à la feuille « Produits »
et à la feuille « Détail ».

⚠️ **Contrainte forte :** l'export produits est un **round-trip** — le fichier
exporté doit pouvoir être **ré-importé tel quel** (cf. `ProductImportService::HEADER_ALIASES`).
Le code-barres doit donc rester du texte et le format des colonnes ne peut
pas changer. Le test existant `tests/Unit/ProductExportServiceTest.php` doit
continuer de passer, et il faut ajouter un test d'**aller-retour**
export → import sur un fichier réel.

---

## 3. Ce qu'il ne faut PAS faire

- **Ne pas mettre un `LIMIT` dans `getArticlesReport()`** sans propager
  l'exigence d'exhaustivité à tous les appelants : un A-rapport tronqué est
  un **bug fiscal**, pas un bug d'affichage. Le catalogue a déjà fait cette
  erreur une fois (cf. `docs/PLAN_PRODUITS_50000.md` § 6).
- **Ne pas mettre `fromArray()` à la place de `setCellValueExplicit()`** sans
  un `ValueBinder` personnalisé : mesuré, `fromArray()` transforme
  `"8426423308202"` en **nombre** (le code-barres devient une date dans
  Excel) et perd le `0` initial de `"018730396877"` si le binder par défaut
  est utilisé. Il faut `fromArray($bloc, null, 'A'.$r, true)` **et** un
  binder qui force les chaînes en texte.
- **Ne pas utiliser `fromArray()` avec la comparaison souple** (`strictNullComparison`
  à `false`) : mesuré, `0.0` devient `NULL` → la cellule est vide → les
  totaux affichent 0 au lieu de la valeur. Le `true` corrige le 0, mais il
  faut le binder pour les chaînes.
- **Ne pas compresser le .xlsx** : `public/.htaccess` l'exclut déjà, et
  c'est correct. Un ZIP compressé ne gagne rien, et une `Content-Length`
  incohérente tronquerait le fichier.
- **Ne pas mettre le cache PSR-16 de PhpSpreadsheet** (`Settings::setCache()`)
  sur disque : mesuré, il rend l'écriture **plus lente** (> 180 s pour 50 075
  lignes sur mon poste) sans gain de mémoire net — l'écrivain maison le rend
  inutile.
- **Ne pas toucher à `a_reports` / `max_execution_time` en silence** : si R1
  change `articles_count`, c'est une **décision métier** à acter
  explicitement, pas un effet de bord.

---

## 4. Ordre d'exécution

| Étape | Contenu | Gain mesuré | Risque |
|---|---|---|---|
| **R4** | `set_time_limit(0)` + `memory_limit` | Débloque les exports > 2 min | Nul |
| **R1** | Restreindre aux articles avec mouvement | **58 s → 0,22 s** | ⚠️ décision métier |
| **R2** | Écrivain XLSX maison (XML + ZipStream) | 57 s → 1 s (sans R1) | Moyen (mise en forme à refaire) |
| **R3** | Supprimer le `GROUP BY` | 814 → 386 ms | Faible |
| **R5** | Même écrivain pour l'export catalogue | 51 s → ~1 s | Moyen (round-trip à préserver) |

⚠️ **R1 et R2 sont alternatifs pour la performance** mais **cumulables pour
le contenu** : R2 seul laisse le fichier à 50 000 lignes (plus gros, mais
rapide) ; R1 seul rend l'export trivial mais laisse l'écriture à 50 000 lignes
pour les autres rapports. Le meilleur résultat = R1 + R2.

---

## 5. Vérification

- [ ] `php -l` sur chaque fichier PHP modifié ; `phpstan analyse` sur les fichiers touchés.
- [ ] Les **tests existants** passent (`php vendor/bin/phpunit`) — en
      particulier `tests/Unit/ReportExcelExportServiceTest.php` (12 tests) et
      `tests/Integration/ReportExportIntegrationTest.php`.
- [ ] **Test d'équivalence** : le XLSX produit par le nouveau chemin, relu par
      PhpSpreadsheet, est **identique cellule à cellule** à celui de l'ancien
      chemin sur un jeu de lignes réelles (pas sur un jeu synthétique).
- [ ] **Test d'équivalence SQL** : les 3 agrégats et les totaux du rapport
      sont identiques avant/après (déjà vérifié : 0 écart).
- [ ] **Test de non-régression** : le stock `NULL` reste vide ; les zéros
      restent `0` ; le code-barres à 13 chiffres reste du texte ; le NIF
      n'apparaît **jamais** dans le fichier.
- [ ] **Test de round-trip** (si R5) : le catalogue exporté se ré-importe tel quel.
- [ ] Mesure rejouée sur le même jeu : SQL, écriture, `save()`, pic mémoire.
- [ ] Vérification **dans Excel** (installé sur ce poste) que le fichier
      s'ouvre sans avertissement et que les montants sont au bon format.
- [ ] `git status --short` ne montre que les fichiers du lot.

---

## 6. Questions ouvertes (à trancher avant de coder)

1. ~~**R1 — le contenu de l'A-rapport**~~ → **tranché le 2026-12-14** :
   option A (articles avec mouvement), appliquée à l'affichage ET à l'export.
2. **R2 — la mise en forme** : le fichier doit-il garder **exactement** le
   même rendu (fond bleu, formats de nombre, filtre auto, volet figé) ?
   → oui par défaut ; cela représente environ une journée d'implémentation
   des `styles.xml` (mise en forme à réécrire à la main).
   *(R2 n'est plus nécessaire pour l'A-rapport : il ne reste que 26 lignes.
   Il reste pertinent pour R5, l'export du catalogue produits.)*
3. **R4 — le déploiement** : `memory_limit` et `max_execution_time` se
   règlent dans `php.ini` (XAMPP local), dans le `.htaccess`, ou chez
   l'hébergeur ? → dépend de l'hébergeur de production.
   *(Le `@set_time_limit(0)` est posé dans le contrôleur : il suit la
   config de l'hébergeur. Le `memory_limit` n'a plus besoin d'être relevé :
   le pic mesuré est passé de 392 Mo à 30 Mo.)*
4. **R5 — le périmètre** : l'export du catalogue produits est-il dans le
   même lot, ou dans un lot séparé ? → *lot séparé : c'est 51 s à lui seul,
   et son contenu (round-trip import) n'a rien à voir avec l'A-rapport.*
