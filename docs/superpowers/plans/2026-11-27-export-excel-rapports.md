# Export Excel (.xlsx) des rapports X, Z et A — Plan d'implémentation

> **Pour les agents d'implémentation :** SOUS-COMPÉTENCE REQUISE : utiliser `superpowers:subagent-driven-development` (recommandé) ou `superpowers:executing-plans` pour implémenter ce plan tâche par tâche. Les étapes utilisent la syntaxe à cases (`- [ ]`) pour le suivi.

**Objectif :** Permettre d'exporter en Excel (`.xlsx`) les trois rapports de la page `/rapports` : le **X DGI**, le **Z DGI** (période à clôturer) et l'**A-rapport** (détail par article), avec le même périmètre boutique que l'affichage à l'écran.

**Architecture :** Un nouveau service `App\Services\ReportExcelExportService` construit le classeur Excel à partir d'un **payload de rapport déjà normalisé** (celui que renvoie l'API : `ReportService::generateAReport()` pour l'A, `ReportController::buildDgiPayload()` pour le X/Z). Les actions d'export vivent dans `ReportController` (elles réutilisent la résolution de périmètre DGI, qui est délicate : boutique vs agrégat super_admin, contrôle de l'ISF, types de facture). Aucun schéma de base n'est modifié et **l'export A ne clôture rien** : il relit la période du dernier A-rapport déjà enregistré.

**Stack :** PHP 8.1+ (MVC maison, AltoRouter), PhpSpreadsheet 5.11 (déjà installé, cf. `composer.json`), JS vanilla, PHPUnit 11.

**Spécification :** ce document est la spécification (pas de spec séparée).

---

## Règles globales du dépôt

- **Aucun commit automatique** : l'utilisateur commit manuellement (`AGENT.md` §8).
- **Validation sprint par sprint** : chaque tâche ci-dessous est un point de revue.
- **Aucune migration SQL** : la fonctionnalité ne touche à aucun schéma (`a_reports`, `dgi_z_reports` et `z_reports` restent inchangées).
- Commentaires, noms de méthodes et documentation **en français**.
- JS vanilla uniquement (pas de framework), SVG inline pour les icônes.
- Règle de non-double-compte inchangée : les extras hôtel (`invoice_type = 'EX'`) ne sont jamais additionnés.
- Le **NIF n'est jamais imprimé** (seule l'ISF l'est) — c'est déjà la règle du ticket d'impression (`app/views/rapport-ticket.php`) : l'export Excel doit la respecter aussi.

### Conventions de plan

- Les blocs `**Interfaces :**` définissent les signatures exactes. Une tâche ultérieure réutilise ces signatures telles quelles.
- Les étapes sont ordonnées en **TDD** : test rouge → implémentation minimale → test vert.
- Commandes données pour **Windows / PowerShell**, depuis la racine du dépôt.
- Base de test : `pos_systeme_test` (cf. `phpunit.xml`). Ne jamais toucher `pos_system`.

### Commandes de validation globales

```powershell
# Tests ciblés d'une tâche (adapter le chemin)
vendor\bin\phpunit tests\Unit\ReportExcelExportServiceTest.php
vendor\bin\phpunit tests\Integration\ReportExportIntegrationTest.php

# Suites complètes
composer test:unit
composer test:integration

# Qualité
composer static
composer cs:check
npm run lint
```


---

## 0. Cartographie des fichiers

### Fichiers à créer

| Fichier | Responsabilité unique |
|---|---|
| `app/Services/ReportExcelExportService.php` | Construction du classeur `.xlsx` (feuilles DGI, feuille A) + envoi HTTP en téléchargement + nom de fichier |
| `tests/Unit/ReportExcelExportServiceTest.php` | Structure des feuilles, valeurs, totaux, zéros préservés, nom de fichier |
| `tests/Integration/ReportExportIntegrationTest.php` | Les 3 actions d'export : HTTP 200 + XLSX valide, absence de double clôture A, garde boutique |

### Fichiers à modifier

| Fichier | Modification |
|---|---|
| `app/Services/ReportService.php` | Extraction de `resolveAReportPeriod()` et `buildAReportPayload()` ; `generateAReport()` réutilise ces deux méthodes ; ajout de `buildLastAReportPayload()` |
| `app/controllers/ReportController.php` | 3 actions d'export (`exportDgiX`, `exportDgiZ`, `exportA`) + extraction de `requestDgiReport()` (appel provider mutualisé avec l'affichage) |
| `routes/api.php` | 3 routes `GET /api/reports/export/{x,z,a}` avec la clé de politique `rapports` |
| `app/views/rapports.php` | Boutons « Exporter X / Z / A » + CSS de la nouvelle carte |
| `public/assets/js/rapports.js` | Téléchargement du `.xlsx` (fetch + blob + filename de `Content-Disposition`) + gestion d'erreur |
| `app/views/layout/footer.php` | Bump du cache-buster de `rapports.js` (`?v=1.0.2999` → `?v=1.0.3099`) |
| `ROUTES.md` | Documentation des 3 routes d'export + paramètres |

---

## 1. Décisions de conception (à ne pas redécider)

### 1.1 Ce que « X », « Z » et « A » signifient dans cette application

| Rapport | Source de la donnée | Action existante | Période |
|---|---|---|---|
| **X** | Provider DGI/OSAT (`DgiReportService`, rapport type `x`) | `GET /api/reports/dgi/x` | `?from=` / `?to=` (dates `Y-m-d`) |
| **Z** | Provider DGI/OSAT (rapport type `z`) | `GET /api/reports/dgi/z` | Période ouverte (dernière clôture DGI → maintenant) |
| **A** | Base locale (`Report::getArticlesReport()`) | `GET /api/reports/a-report` | Période articles clôturée |

⚠️ Le **Z local** (`/api/reports/z-report`) est désactivé depuis la bascule DGI : il n'y a **pas** d'export Z local à prévoir.

### 1.2 L'export A ne clôture RIEN (règle critique)

`ReportService::generateAReport()` **archive l'A-rapport précédent et en crée un nouveau** : c'est une clôture de période article. Appeler cette méthode depuis un export **clôturerait une seconde période** et produirait un fichier différent de celui affiché à l'écran.

Décision : l'export A relit la période du **dernier A-rapport enregistré** (`a_reports`, `status = 'active'`) et recalcule le détail sur **cette** période, sans aucune écriture.

- Si aucun A-rapport n'existe pour la boutique → HTTP `404`, message : « Aucun A-rapport n'a encore été généré pour cette boutique. Générez d'abord l'A-rapport. »
- Côté `super_admin`, une boutique **doit** être sélectionnée (même règle que `generateAReport()`) → sinon HTTP `400`.

### 1.3 Périmètre boutique

- `admin` : sa boutique (session), paramètre `?shop_id=` ignoré.
- `super_admin` : `?shop_id=` → une boutique ; absent → **agrégat** (ISF de l'entreprise, le provider agrège) pour le X et le Z ; **interdit** pour l'A.

La résolution de périmètre DGI est **déjà implémentée** dans `ReportController` (`resolveDgiScope()`, `resolveDgiShop()`, `resolveDgiZPeriod()`, `resolveDgiAggregateZPeriod()`, `resolveDgiTypes()`) : **ne pas la dupliquer** dans un nouveau contrôleur.

### 1.4 Format des montants et des cellules

- Montants : format d'affichage `#,##0.00` (valeur brute conservée).
- Quantités : `#,##0.###`. Taux : `0.00` (le « % » est dans l'en-tête de colonne).
- ⚠️ `Worksheet::fromArray()` **perd la valeur 0.0** (cellule vide). Tout montant / toute quantité doit être écrit avec `setCellValueExplicit($coord, (float)$v, DataType::TYPE_NUMERIC)` — même règle que `ProductExportService::fillProductsSheet()`.
- Les colonnes textuelles sont écrites avec `DataType::TYPE_STRING`.
- Une valeur `NULL` (ex. `stock_quantity` des nuitées d'hôtel) → cellule vide (chaîne `''`), **jamais** `0`.

### 1.5 Nom de fichier

| Rapport | Nom |
|---|---|
| X | `rapport_x_{from}_{to}.xlsx` (ex. `rapport_x_2026-10-01_2026-11-07.xlsx`) |
| Z | `rapport_z_{periodStart}_{periodEnd}.xlsx` (datetime → `Y-m-d_H-i-s`) |
| A | `rapport_a_{slugBoutique}_{periodEnd}.xlsx` (ex. `rapport_a_hotel_du_royaume_2026-11-27.xlsx`) |

Règles : minuscules, `[a-z0-9_-]` uniquement (accents translittérés, espaces → `_`), suffixe `.xlsx`, jamais d'espace. Périmètre agrégé → slug `toutes_les_boutiques`.

### 1.6 Réponse HTTP

- Succès : `Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet`, `Content-Disposition: attachment; filename="…"`, `Cache-Control: max-age=0`, `Pragma: public` (identique à `ProductExportService::export()`).
- Erreur : **JSON** (`{ "success": false, "message": "…" }`) avec le code HTTP adapté — jamais un `.xlsx` corrompu.

---


---

## Tâche 1 — Service `ReportExcelExportService` : classeur DGI (X / Z)

**Livrable :** un service produit un `.xlsx` valide pour un rapport DGI, testable sans base de données.

### Interfaces

```php
namespace App\Services;

use PhpOffice\PhpSpreadsheet\Spreadsheet;

class ReportExcelExportService
{
    /**
     * Construit le classeur d'un rapport DGI (X ou Z).
     *
     * @param array  $payload    Payload déjà normalisé (cf. ReportController::buildDgiPayload())
     * @param string $reportType 'X' ou 'Z' (libellé du titre)
     */
    public function buildDgiWorkbook(array $payload, string $reportType = 'X'): Spreadsheet;

    /** Envoie le classeur en téléchargement HTTP. */
    public function send(Spreadsheet $spreadsheet, string $filename): void;

    /** Construit un nom de fichier normalisé. */
    public function buildFilename(string $prefix, array $meta = []): string;
}
```

Le payload DGI attendu (extrait de `DgiReportService::normalizePayload()`) :

```php
[
    'header' => ['type' => 'X_DGI', 'denomination' => '…', 'nif' => '…', 'isf' => '…',
                 'adresse' => '…', 'telephone' => '…', 'generated_at' => '…',
                 'aggregate' => false, 'period_start' => '…', 'period_end' => '…',
                 'official_closure' => false],
    'totals' => ['ht' => 0.0, 'tva' => 0.0, 'ts_total' => 0.0, 'ttc' => 0.0,
                 'invoice_count' => 0, 'discount_total' => 0.0],
    'by_invoice_type' => [['type' => 'FV', 'label' => '…', 'totals' => [...], 'payments' => [...]]],
    'tax_groups' => [['code' => 'A', 'label' => '…', 'rate' => 0.0, 'amount' => 0.0, 'tva' => 0.0, 'ts' => 0.0]],
    'payments' => [['code' => 'ESPECES', 'label' => 'Espèces', 'total' => 0.0]],
    'warnings' => ['…'],
]
```

### Structure du classeur (décision figée — ne pas improviser)

**Feuille 1 « Rapport »** (largeurs : A = 30, B = 48) :

| Ligne | A | B |
|---|---|---|
| 1 | `RAPPORT DGI / OSAT — X` (ou `— Z`) | (gras, taille 14) |
| 2 | *(vide)* | |
| 3 | `Dénomination` | `header.denomination` |
| 4 | `ISF` | `header.isf` — **jamais le NIF** |
| 5 | `Adresse` | `header.adresse` |
| 6 | `Téléphone` | `header.telephone` |
| 7 | `Période` | `header.period_start` → `header.period_end` |
| 8 | `Généré le` | `header.generated_at` |
| 9 | `Exporté le` | `date('Y-m-d H:i:s')` (heure de génération du fichier) |
| 10 | `Clôture officielle` | `Oui` / `Non` (uniquement si `official_closure` est présent dans le header) |
| 11 | *(vide)* | |
| 12 | `TOTAUX` (gras, fond `FF0B5E88`, texte blanc) | |
| 13 | `Total HT` | `totals.ht` |
| 14 | `TVA` | `totals.tva` |
| 15 | `TS total` | `totals.ts_total` |
| 16 | `TOTAL TTC` (gras) | `totals.ttc` |
| 17 | `Factures` | `totals.invoice_count` (entier) |
| 18 | `Remises` | `totals.discount_total` |

**Feuille 2 « Par type de facture »** — en-têtes : `Type | Libellé | Factures | HT | TVA | TS | TTC | Remise` ; une ligne par entrée de `by_invoice_type` (`type`, `label`, `totals.ht/tva/ts_total/ttc/invoice_count/discount_total`). Money : colonnes D→H ; entier : colonne C.

**Feuille 3 « Catégories fiscales »** — en-têtes : `Code | Libellé | Taux % | HT | TVA | TS` ; une ligne par entrée de `tax_groups` (`code`, `label`, `rate`, `amount`, `tva`, `ts`).

**Feuille 4 « Paiements »** — en-têtes : `Mode | Libellé | Montant` ; une ligne par entrée de `payments` (`code`, `label`, `total`).

**Feuille 5 « Avertissements »** — **créée uniquement si `warnings` n'est pas vide** : en-tête `Avertissement` en A1, une ligne par avertissement en colonne A.

Sur les feuilles 2, 3 et 4 : en-tête gras + fond `FF0B5E88` + texte blanc, `freezePane('A2')`, `setAutoFilter` sur la plage des données (si au moins une ligne).

### Étapes

- [ ] **1.1 — Écrire le test unitaire rouge**

  Créer `tests/Unit/ReportExcelExportServiceTest.php` (pattern : `tests/Unit/ProductExportServiceTest.php` — pas de base de données, `ReflectionMethod` pour les méthodes privées).

  Tests à écrire :

  | Nom de test | Assertion |
  |---|---|
  | `testLeClasseurDgiContientLesFeuillesAttendues` | feuilles `Rapport`, `Par type de facture`, `Catégories fiscales`, `Paiements` (4 sans avertissements) |
  | `testLaFeuilleAvertissementsNApparaitQueSiNecesaire` | 5 feuilles quand `warnings` est non vide, 4 sinon |
  | `testLaFeuilleRapportContientLesTotaux` | B13 = `totals.ht`, B16 = `totals.ttc`, B17 = `totals.invoice_count` (valeurs numériques, pas des chaînes) |
  | `testLaFeuilleRapportNImprimePasLeNif` | aucune cellule de la colonne B ne contient la valeur de `header.nif` |
  | `testLesEntetesDesFeuillesDeDetailSontCorrects` | ligne 1 des feuilles 2 et 3 exactement `['Type','Libellé','Factures','HT','TVA','TS','TTC','Remise']` et `['Code','Libellé','Taux %','HT','TVA','TS']` |
  | `testLesValeursZeroSontConservees` | une catégorie fiscale à 0 et un paiement à 0 donnent des cellules `0.0` (non vides) |
  | `testLeNomDeFichierEstNormalise` | `buildFilename('rapport_x', ['from' => '2026-10-01', 'to' => '2026-11-07'])` → `rapport_x_2026-10-01_2026-11-07.xlsx` ; un nom de boutique accentué → slug ASCII, sans espace ni accent |

- [ ] **1.2 — Lancer le test et confirmer l'échec**

  ```powershell
  vendor\bin\phpunit tests\Unit\ReportExcelExportServiceTest.php
  ```

  Résultat attendu : `Class "App\Services\ReportExcelExportService" not found`.

- [ ] **1.3 — Implémenter le service**

  Créer `app/Services/ReportExcelExportService.php` en copiant les conventions de `app/Services/ProductExportService.php` (mêmes imports PhpSpreadsheet, même en-tête `Content-Disposition`, même règle `setCellValueExplicit`).

  - `buildDgiWorkbook()` : crée le `Spreadsheet`, feuille active `Rapport`, puis `Par type de facture`, `Catégories fiscales`, `Paiements`, et `Avertissements` si besoin ; `setActiveSheetIndex(0)` à la fin.
  - `send()` : écrit les 4 en-têtes HTTP puis `IOFactory::createWriter($spreadsheet, 'Xlsx')->save('php://output')`, puis `$spreadsheet->disconnectWorksheets()`.
  - `buildFilename()` : assemble `prefix` + `_` + segments, puis `.xlsx` ; segments déjà « safe » pour X/Z, slug à appliquer pour la boutique.
  - Méthodes privées transverses : `writeHeaderCell()`, `writeTableSheet()` (en-têtes + lignes + formats + freeze + autofilter), `slug()` (translittération ASCII + `[a-z0-9_-]`), `moneyFormat()`.

- [ ] **1.4 — Lancer le test et confirmer le succès**

  ```powershell
  vendor\bin\phpunit tests\Unit\ReportExcelExportServiceTest.php
  ```

- [ ] **1.5 — Point de revue utilisateur** (ne pas poursuivre sans validation — `AGENT.md` §8)

---

## Tâche 2 — Service `ReportExcelExportService` : classeur A + flux d'export complet

**Livrable :** le service sait aussi produire le classeur d'un A-rapport, et sait envoyer un classeur en téléchargement.

### Interfaces

```php
class ReportExcelExportService
{
    /** Construit le classeur d'un A-rapport. */
    public function buildAWorkbook(array $payload): Spreadsheet;

    /** Export complet (classeur + envoi HTTP) d'un rapport DGI. */
    public function exportDgi(array $payload, string $reportType = 'X'): void;

    /** Export complet (classeur + envoi HTTP) d'un A-rapport. */
    public function exportA(array $payload): void;
}
```

Payload A attendu (identique à celui renvoyé par `ReportService::generateAReport()`) :

```php
[
    'header' => ['type' => 'A', 'denomination' => '…', 'nif' => '…', 'isf' => '…',
                 'adresse' => '…', 'telephone' => '…', 'generated_at' => '…',
                 'period_start' => '…', 'period_end' => '…'],
    'articles' => [['category_name' => '…', 'article_code' => '…', 'article_name' => '…',
                    'unit_price' => 0.0, 'tax_rate' => 0.0, 'quantite_vendue' => 0.0,
                    'quantite_retournee' => 0.0, 'stock_quantity' => null, 'montant_collecte' => 0.0]],
    'totals' => ['total_quantity_sold' => 0.0, 'total_quantity_returned' => 0.0,
                 'total_amount_collected' => 0.0, 'articles_count' => 0],
]
```

### Structure du classeur A (décision figée)

**Feuille 1 « A-rapport »** (largeurs : A = 30, B = 48) :

| Ligne | A | B |
|---|---|---|
| 1 | `A-RAPPORT — DETAIL DES ARTICLES` (gras, taille 14) | |
| 3 | `Dénomination` | `header.denomination` |
| 4 | `ISF` | `header.isf` — **jamais le NIF** |
| 5 | `Adresse` | `header.adresse` |
| 6 | `Téléphone` | `header.telephone` |
| 7 | `Période` | `header.period_start` → `header.period_end` |
| 8 | `Généré le` | `header.generated_at` |
| 9 | `Exporté le` | `date('Y-m-d H:i:s')` |
| 11 | `TOTAUX` (gras, fond `FF0B5E88`, texte blanc) | |
| 12 | `Articles` | `totals.articles_count` (entier) |
| 13 | `Quantité vendue` | `totals.total_quantity_sold` |
| 14 | `Quantité retournée` | `totals.total_quantity_returned` |
| 15 | `Montant collecté` | `totals.total_amount_collected` |

**Feuille 2 « Articles »** — en-têtes : `Catégorie | Code | Article | Prix unitaire | Taux % | Qté vendue | Qté retournée | Stock | Montant collecté` ; une ligne par article, puis une **ligne TOTAL** (gras, fond `FFE2E8F0`) : `TOTAL` en colonne C, sommes des colonnes F, G et I (le stock n'est pas sommé).

Largeurs : 22, 18, 34, 14, 10, 14, 14, 12, 18. Formats : D `#,##0.00`, E `0.00`, F et G `#,##0.###`, H `#,##0.###` (cellule vide si `NULL`), I `#,##0.00`. En-tête gras + fond, `freezePane('A2')`, `setAutoFilter` sur les données (hors ligne TOTAL).

### Étapes

- [ ] **2.1 — Écrire les tests unitaires rouges**

  Ajouter à `tests/Unit/ReportExcelExportServiceTest.php` :

  | Nom de test | Assertion |
  |---|---|
  | `testLeClasseurAContientLesFeuillesAttendues` | feuilles `A-rapport` et `Articles` (2 feuilles) |
  | `testLaFeuilleArticlesALesEntetesAttendus` | ligne 1 = `['Catégorie','Code','Article','Prix unitaire','Taux %','Qté vendue','Qté retournée','Stock','Montant collecté']` |
  | `testLaFeuilleArticlesContientUneLigneDeTotal` | dernière ligne : `TOTAL` en colonne C, somme des quantités vendues et du montant collecté |
  | `testLeStockNulResteVide` | `stock_quantity = null` → cellule vide (pas `0`) |
  | `testLesQuantitesZeroSontConservees` | quantité vendue = 0 → cellule `0.0` |

- [ ] **2.2 — Lancer les tests et confirmer l'échec**

  ```powershell
  vendor\bin\phpunit tests\Unit\ReportExcelExportServiceTest.php
  ```

  Résultat attendu : erreur sur `buildAWorkbook()` (méthode inexistante).

- [ ] **2.3 — Implémenter `buildAWorkbook()` + `exportDgi()` / `exportA()`**

  - `buildAWorkbook()` : 2 feuilles, largeurs/formats/filtres comme décrits ci-dessus.
  - `exportDgi($payload, 'X'|'Z')` : `buildDgiWorkbook()` puis `send()` avec le nom de fichier §1.5 (X : `from`/`to` de `header.period_start`/`period_end` tronqués à `Y-m-d` ; Z : datetimes formatés `Y-m-d_H-i-s`).
  - `exportA($payload)` : `buildAWorkbook()` puis `send()` avec le nom `rapport_a_{slug(header.denomination)}_{periodEnd Y-m-d}.xlsx`.
  - `send()` : après l'écriture, `unset($spreadsheet)` pour libérer la mémoire (voir `ProductExportService::export()`).

- [ ] **2.4 — Lancer les tests et confirmer le succès**

  ```powershell
  vendor\bin\phpunit tests\Unit\ReportExcelExportServiceTest.php
  ```

- [ ] **2.5 — Point de revue utilisateur**

---

## Tâche 3 — `ReportService` : extraction du calcul de l'A-rapport (sans écriture)

**Livrable :** le payload de l'A-rapport peut être calculé pour une période donnée, **sans** créer d'A-rapport ; `generateAReport()` garde exactement son comportement actuel.

### Interfaces

Dans `app/Services/ReportService.php` :

```php
/** Période articles à clôturer : [periodStart, periodEnd]. */
public function resolveAReportPeriod($shopId): array;

/** Payload A-rapport pour une période donnée — AUCUNE écriture en base. */
public function buildAReportPayload($shopId, string $periodStart, string $periodEnd): array;

/**
 * Payload de l'A-rapport DÉJÀ ENREGISTRÉ (dernier A-rapport actif).
 * @return array|null null si aucun A-rapport n'existe pour cette boutique
 */
public function buildLastAReportPayload($shopId): ?array;
```

`generateAReport($shopId)` devient : `resolveAReportPeriod()` → `buildAReportPayload()` → `createAReport()` → renvoi du payload. **Le comportement observable ne change pas** (mêmes totaux, mêmes articles, même écriture).

### Étapes

- [ ] **3.1 — Écrire le test d'intégration rouge**

  Créer `tests/Integration/ReportExportIntegrationTest.php` (pattern : `tests/Integration/DgiReportControllerTest.php` — session sauvegardée/restaurée, `$_GET` sauvegardé/restauré, boutiques créées puis supprimées en `tearDown`).

  | Nom de test | Assertion |
  |---|---|
  | `testGenerateAReportEnregistreToujoursUnRapport` | après `generateAReport()`, `a_reports` contient une ligne `active` pour la boutique (non-régression) |
  | `testBuildAReportPayloadNEnregistreRien` | `buildAReportPayload()` appelé 2 fois → le nombre de lignes dans `a_reports` est **inchangé** |
  | `testBuildLastAReportPayloadRenvoieNullSansAReport` | `buildLastAReportPayload()` → `null` sur une boutique sans A-rapport |
  | `testBuildLastAReportPayloadRenvoieLaPeriodeDuDernierAReport` | après un `generateAReport()`, `buildLastAReportPayload()` renvoie un payload dont `header.period_start` = `period_start` de la ligne `a_reports` |

- [ ] **3.2 — Lancer le test et confirmer l'échec**

  ```powershell
  vendor\bin\phpunit tests\Integration\ReportExportIntegrationTest.php
  ```

  Résultat attendu : `Call to undefined method …::buildAReportPayload()`.

- [ ] **3.3 — Implémenter l'extraction dans `ReportService`**

  - `resolveAReportPeriod($shopId)` : reprend la logique actuelle de `generateAReport()` (`getLastAReport()` → `period_end`, sinon `date('Y-m-d 00:00:00', strtotime('-1 year'))` ; fin = `date('Y-m-d H:i:s')`).
  - `buildAReportPayload($shopId, $periodStart, $periodEnd)` : reprend le corps actuel de `generateAReport()` **sans** `createAReport()` (en-tête, `articles`, `totaux`). Le NIF reste celui de l'utilisateur connecté (`resolveNif()`).
  - `buildLastAReportPayload($shopId)` : `getLastAReport()` → `null` si absent, sinon `buildAReportPayload()` sur `[period_start, period_end]` de la ligne.
  - `generateAReport()` : compose les trois.

- [ ] **3.4 — Lancer les tests et confirmer le succès**

  ```powershell
  vendor\bin\phpunit tests\Integration\ReportExportIntegrationTest.php
  ```

- [ ] **3.5 — Point de revue utilisateur**

---

## Tâche 4 — Actions d'export dans `ReportController` + routes

**Livrable :** `GET /api/reports/export/{x,z,a}` renvoie un `.xlsx` à l'admin, et un JSON d'erreur sinon.

### Interfaces

Dans `app/controllers/ReportController.php` :

```php
/** GET /api/reports/export/x?from=YYYY-MM-DD&to=YYYY-MM-DD&shop_id= */
public function exportDgiX();

/** GET /api/reports/export/z?shop_id= */
public function exportDgiZ();

/** GET /api/reports/export/a?shop_id= */
public function exportA();

/**
 * Appel provider mutualisé (affichage + export).
 * @throws \App\Exceptions\DgiReportException
 */
private function requestDgiReport(
    array $shop,
    string $periodStart,
    string $periodEnd,
    string $reportType,
    array $types
): array;
```

`requestDgiReport()` factorise le bloc commun de `respondWithDgiReport()` :
`providerReportType = ($reportType === 'Z_DGI') ? DgiReportService::REPORT_TYPE_Z : DgiReportService::REPORT_TYPE_X`,
`$isAggregate = !empty($shop['aggregate'])`,
appel `$this->dgiReportService->getReport($shop['isf'], $periodStart, $periodEnd, $types, null, null, $providerReportType, $isAggregate)`.
`respondWithDgiReport()` est réécrite pour l'utiliser — **sans changement de comportement**.

### Routes (`routes/api.php`)

```php
// Export Excel des rapports fiscaux (X DGI, Z DGI, A-rapport).
Router::get('/api/reports/export/x', [ReportController::class, 'exportDgiX'], 'rapports');
Router::get('/api/reports/export/z', [ReportController::class, 'exportDgiZ'], 'rapports');
Router::get('/api/reports/export/a', [ReportController::class, 'exportA'], 'rapports');
```

La clé de politique est `rapports` (identique aux autres routes de `ReportController`) : un utilisateur sans accès à la page `/rapports` ne peut pas exporter.

### Étapes

- [ ] **4.1 — Écrire les tests d'intégration rouges**

  Ajouter à `tests/Integration/ReportExportIntegrationTest.php`. Le transport provider est **simulé** via le constructeur `new ReportController($transport)` (le transport renvoie le fixture `tests/Fixtures/dgi_report_sample.json`), donc aucun appel réseau.

  | Nom de test | Assertion |
  |---|---|
  | `testLExportXRenvoieUnFichierExcelValide` | sortie HTTP commençant par `PK`, et `IOFactory::load()` ouvre le fichier avec les feuilles `Rapport` + `Par type de facture` |
  | `testLExportZUtiliseLeRapportDeTypeZ` | l'URL provider capturée contient `rapport=z` |
  | `testLExportXUtiliseLeRapportDeTypeX` | l'URL provider capturée contient `rapport=x` |
  | `testUnNonAdminNePeutPasExporter` | session `vendeur` → HTTP 403 et corps JSON (pas de XLSX) |
  | `testUnSuperAdminDoitChoisirUneBoutiquePourLExportA` | session `super_admin` sans `shop_id` → HTTP 400 + message « Veuillez sélectionner une boutique… » |
  | `testLExportARenvoieUneErreurSiAucunARapportExiste` | HTTP 404 + message « Aucun A-rapport n'a encore été généré… » |
  | `testLExportANeCreePasDAReport` | avec un `a_reports` existant : après l'export, **le nombre de lignes de `a_reports` est inchangé** et `status` reste `active` |
  | `testLErreurDuProviderEstRenvoyeeEnJson` | transport qui renvoie HTTP 500 → la réponse est du JSON (pas un XLSX), statut 502 |

  ⚠️ Sous le SAPI CLI, `header()` est sans effet : tester **le corps de la réponse** (binaire `PK…` ou JSON), pas les en-têtes HTTP.

- [ ] **4.2 — Lancer les tests et confirmer l'échec**

  ```powershell
  vendor\bin\phpunit tests\Integration\ReportExportIntegrationTest.php
  ```

- [ ] **4.3 — Implémenter les 3 actions**

  `exportDgiX()` : `requireAdmin()` → validation des dates `from`/`to` (mêmes codes d'erreur que `generateDgiXReport()` : `dgi_report_invalid_date` / `dgi_report_invalid_period`) → `resolveDgiScope()` → `resolveDgiTypes()` → `requestDgiReport()` → `buildDgiPayload()` → `(new ReportExcelExportService())->exportDgi($payload, 'X')`.

  `exportDgiZ()` : `requireAdmin()` → `resolveDgiScope()` → période (`resolveDgiAggregateZPeriod()` si agrégat, sinon `resolveDgiZPeriod()`) → `resolveDgiTypes()` → `requestDgiReport(..., 'Z_DGI', ...)` → `buildDgiPayload()` → `exportDgi($payload, 'Z')`.

  `exportA()` : `requireAdmin()` → `resolveShopId()` → garde super_admin (400 si pas de boutique) → `buildLastAReportPayload()` → 404 si `null` → `exportA($payload)`.

  ⚠️ Une exception `DgiReportException` doit être rattrapée et traduite en JSON (`respondDgiError()`), **jamais** laisser remonter une trace HTML dans le corps d'un `.xlsx`.

- [ ] **4.4 — Enregistrer les routes**

  Insérer les 3 lignes `Router::get(...)` dans `routes/api.php`, dans le bloc « Rapports Fiscaux (A) », **après** `Router::get('/api/reports/print/[i:id]', ...)`.

- [ ] **4.5 — Lancer les tests et confirmer le succès**

  ```powershell
  vendor\bin\phpunit tests\Integration\ReportExportIntegrationTest.php
  vendor\bin\phpunit tests\Integration\ReportHotelIntegrationTest.php
  vendor\bin\phpunit tests\Integration\ReportNifTest.php
  vendor\bin\phpunit tests\Integration\ReportTaxGroupTest.php
  vendor\bin\phpunit tests\Integration\DgiReportControllerTest.php
  ```

- [ ] **4.6 — Point de revue utilisateur**

---

## Tâche 5 — Boutons d'export dans la page `/rapports`

**Livrable :** l'admin peut déclencher les 3 exports depuis l'écran, avec un retour visuel clair en cas d'erreur.

### Étapes

- [ ] **5.1 — Modifier `app/views/rapports.php`**

  **a) Panneau DGI** : dans `.rpt-dgi-actions`, ajouter 2 boutons (classes `rpt-btn-dgi-secondary` existantes) :

  ```html
  <button type="button" id="btn-export-dgi-x" class="rpt-btn-dgi-secondary">
    <svg …>…</svg>
    Exporter X (Excel)
  </button>
  <button type="button" id="btn-export-dgi-z" class="rpt-btn-dgi-secondary">
    <svg …>…</svg>
    Exporter Z (Excel)
  </button>
  ```

  **b) Carte A-rapport** : ajouter une 3ᵉ carte dans `.rpt-cards-row` (même structure que `#btn-a-report`, mais `id="btn-export-a-report"`, titre « Export A-rapport », description « Fichier Excel du dernier A-rapport ») + une règle CSS :

  ```css
  .rpt-card-export .rpt-card-icon {
    background: linear-gradient(135deg, #0ea5e9, #0369a1);
    box-shadow: 0 4px 10px rgba(14, 165, 233, 0.25);
  }
  ```

  ⚠️ La carte est un `<button>` : ne **pas** y imbriquer un autre `<button>` (HTML invalide).

- [ ] **5.2 — Modifier `public/assets/js/rapports.js`**

  Ajouter dans `ReportsManager` :

  ```js
  bindEvents() {
      // …
      document.getElementById('btn-export-dgi-x')?.addEventListener('click', () => this.exportDgiX());
      document.getElementById('btn-export-dgi-z')?.addEventListener('click', () => this.exportDgiZ());
      document.getElementById('btn-export-a-report')?.addEventListener('click', () => this.exportA());
  }
  ```

  Méthodes :

  - `exportDgiX()` : dates `dgi-report-from` / `dgi-report-to` (défaut = aujourd'hui), validation `from <= to`, puis `this.downloadExcel(url)`.
  - `exportDgiZ()` : `this.downloadExcel(this.withShopParam('/api/reports/export/z'))`.
  - `exportA()` : si super_admin et aucune boutique sélectionnée → `showDgiError('Sélectionnez une boutique pour l\'export de l\'A-rapport.')` ; sinon `this.downloadExcel(this.withShopParam('/api/reports/export/a'))`.
  - `downloadExcel(url)` : `fetch(url, { credentials: 'same-origin', cache: 'no-store' })` puis :
    - si `!response.ok` **ou** `Content-Type` ne contient pas `spreadsheetml` → parser le JSON d'erreur et afficher le message via `this.showDgiError(message)` ;
    - sinon `blob = await response.blob()`, `filename = this.filenameFromDisposition(response)` (parse de `Content-Disposition: attachment; filename="…"` ; défaut `rapport.xlsx`), création d'un `<a download>` + `URL.createObjectURL(blob)`, clic, puis `URL.revokeObjectURL(url)`.
    - pendant le téléchargement : message « Export en cours… » dans `#report-content` (ne pas effacer le rapport affiché à la fin).

  ⚠️ Utiliser `fetch` + blob (et non `window.location.href`) : une navigation vers une route d'erreur remplacerait la page par du JSON.

  ⚠️ `rapports.js` utilise des URL **relatives** (`/api/reports/...`) : conserver cette convention (pas de `APP_URL`).

- [ ] **5.3 — Bump du cache-buster**

  Dans `app/views/layout/footer.php` : `<script src="/assets/js/rapports.js?v=1.0.2999"></script>` → `?v=1.0.3099`.

- [ ] **5.4 — Vérification manuelle**

  ```powershell
  php -S localhost:8000 -t public/
  ```

  Scénario : se connecter en admin → `/rapports` → « X rapport DGI » (période par défaut) → « Exporter X (Excel) » → le fichier `rapport_x_…xlsx` se télécharge et s'ouvre avec les feuilles `Rapport` / `Par type de facture` / `Catégories fiscales` / `Paiements`. Répéter avec « Consulter la période Z » puis « Exporter Z (Excel) », puis « A-rapport » puis « Export A-rapport ». Vérifier ensuite qu'un second export A renvoie **le même contenu** (aucune nouvelle clôture).

- [ ] **5.5 — Lint**

  ```powershell
  npm run lint
  ```

- [ ] **5.6 — Point de revue utilisateur**

---

## Tâche 6 — Documentation et vérification finale

**Livrable :** les routes d'export sont documentées, la suite complète est verte.

### Étapes

- [ ] **6.1 — Documenter les routes dans `ROUTES.md`**

  Dans la section « Rapports DGI/OSAT », ajouter un tableau « Export Excel des rapports » :

  | Méthode | Route | Contrôleur | Action | Auth | Description |
  | ------- | ----- | ---------- | ------ | ---- | ----------- |
  | GET | `/api/reports/export/x` | ReportController | exportDgiX | Admin | Export Excel du rapport X DGI (période `from`/`to`) |
  | GET | `/api/reports/export/z` | ReportController | exportDgiZ | Admin | Export Excel de la période Z à clôturer |
  | GET | `/api/reports/export/a` | ReportController | exportA | Admin | Export Excel du dernier A-rapport (sans clôture) |

  Préciser : paramètres `shop_id` (super_admin), `types` (filtre DGI optionnel), et le fait que l'export A **ne clôture pas** la période.

- [ ] **6.2 — Vérification finale**

  ```powershell
  composer test:unit
  composer test:integration
  composer static
  composer cs:check
  npm run lint
  ```

  Tout doit être vert. Si `composer cs:check` signale des écarts **dans les fichiers modifiés par ce plan uniquement**, les corriger (`composer cs:fix` puis re-vérifier) ; ne pas reformater le reste du dépôt.

- [ ] **6.3 — Point de revue utilisateur** (livrable final)

---

## Review Focus — pièges les plus probables

| # | Piège | Test qui le couvre | Tâche |
|---|---|---|---|
| 1 | **L'export A clôture une 2ᵉ période** (double comptage, A-rapport fantôme) | `testLExportANeCreePasDAReport` + `testBuildAReportPayloadNEnregistreRien` | 3, 4 |
| 2 | **Les zéros disparaissent** (`fromArray()` écrit une cellule vide) | `testLesValeursZeroSontConservees`, `testLesQuantitesZeroSontConservees` | 1, 2 |
| 3 | **Le NIF fuit dans le fichier** (il est volontairement masqué sur l'impression) | `testLaFeuilleRapportNImprimePasLeNif` | 1, 2 |
| 4 | **Une erreur DGI renvoie un `.xlsx` corrompu** au lieu d'un JSON | `testLErreurDuProviderEstRenvoyeeEnJson` | 4 |
| 5 | **Un `super_admin` exporte l'A-rapport agrégé** (sans boutique) | `testUnSuperAdminDoitChoisirUneBoutiquePourLExportA` | 4 |
| 6 | **Le nom de fichier contient un accent / un espace** (téléchargement cassé) | `testLeNomDeFichierEstNormalise` | 1, 2 |
| 7 | **Le stock `NULL` des nuitées d'hôtel** s'affiche comme `0` (faux montant) | `testLeStockNulResteVide` | 2 |

---

## Hors périmètre (à ne pas implémenter dans cette feature)

- Export CSV des rapports (le ticket d'impression A4 reste le mode « papier »).
- Export de l'historique des Z/A clôturés (`dgi_z_reports.snapshot` contient bien le payload, mais c'est une feature séparée).
- Export du Z local (route désactivée depuis la bascule DGI).
- Génération d'un X/Z « local » à partir de la base (seul le DGI fait foi).
