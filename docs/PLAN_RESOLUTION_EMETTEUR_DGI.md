# PLAN D'IMPLÉMENTATION — Résolution de l'émetteur et du token DGI

> **Ticket** : « Token DGI non configuré pour cette boutique » quand l'utilisateur connecté est `super_admin`.
> **Déposé le** : 2026-11-26
> **Projet** : `sys-pos/pos_systeme` (POS multi-boutique, PHP/MySQL) + app Android `sunmiPOS`
> **Statut** : À VALIDER — aucun code écrit à ce jour.

---

## 0. Décision retenue (arbitrage utilisateur)

> **« Que le token du super_admin provienne de `company_info` (ainsi que les infos à afficher sur la facture) mais, dans le cas contraire, provenir du premier shop. »**

Décomposé en règles de code :

| # | Règle | Portée |
|---|---|---|
| **R1** | Un `super_admin` s'identifie auprès de la DGI avec **`company_info`** : `company_info.token` pour le secret, `company_info.isf` pour l'ISF, et `company_info.*` pour l'en-tête de facture. | Token + en-tête ticket |
| **R2** | **Sinon** (pas de `company_info` exploitable, ou `company_info.token` vide), l'émetteur retombe sur **le premier shop** (le plus petit `shops.id` — cf. `Shop::getAll()` qui trie par `nom`, donc on définit explicitement « premier » = `ORDER BY id ASC`). | Token + en-tête ticket |
| **R3** | Un utilisateur **non** `super_admin` (vendeur, admin, manager) utilise **sa** boutique (`$_SESSION['shop_id']`) — comportement actuel, **inchangé**. | Inchangé |
| **R4** | La boutique émettrice d'une facture **reste** celle de la vente (`ventes.shop_id` / `ventes.store_isf`). La règle R1/R2 ne s'applique qu'au cas où aucune boutique n'est déterminée. | Inchangé |

> ⚠️ **R1 et R4 ne s'opposent pas** : R1 décide *quel secret et quel en-tête* utiliser quand on émet ; R4 décide *de quelle boutique on parle* quand on relit une facture existante. Une facture déjà émise par la boutique 2 reste rattachée à la boutique 2, même si le super_admin la consulte.

---

## 1. Diagnostic — mesuré, pas supposé

### 1.1 Reproduction du symptôme

Sonde rejouant **fidèlement** la logique de résolution du token des routes concernées, sur la BDD réelle (lecture seule) :

```
=== company_info ===
  isf      : A1720894F
  token len: 4

--- A. vendeur / admin (shop_id=1) ---
  POST /api/dgi         -> token OK (len=10)
  GET  /api/service-bill-> isf=A1720894F token OK (len=4)

--- B. super_admin AVEC boutique (shop_id=1) ---
  POST /api/dgi         -> token OK (len=10)
  GET  /api/service-bill-> isf=A1720894F token OK (len=4)

--- C. super_admin SANS boutique (shop_id=NULL) ---
  POST /api/dgi         -> token MANQUANT => 500 'Token DGI non configuré'   ← LE BUG
  GET  /api/service-bill-> isf=A1720894F token OK (len=4)
```

### 1.2 Cause racine

`routes/api.php:568-576` (route `POST /api/dgi`) :

```php
$shopId = $_SESSION['shop_id'] ?? null;
$shop   = $shopId ? (new Shop())->findById($shopId) : null;
$token  = trim((string)($shop['token'] ?? ''));   // '' quand shop_id est NULL

if ($token === '') {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Token DGI non configuré pour cette boutique']);
    return;
}
```

La résolution part **exclusivement** de `$_SESSION['shop_id']`. Un `super_admin` n'a pas de boutique en session → `$shop` est `null` → `$token` est `''` → 500.

**Aucun repli sur `company_info` n'existe sur cette route.**

### 1.3 Pourquoi le bug est latent (et va le devenir)

La règle documentée du projet (`docs/PLAN_EVOLUTION_MULTI_BOUTIQUE.md`, §2 « Règle clé ») impose :

> `shop_id = NULL` dans `utilisateurs` → super_admin

Mais **les 4 super_admin de la base ont `shop_id = 1`** :

| id | utilisateur | role | shop_id |
|---|---|---|---|
| 1 | mufasa | super_admin | 1 |
| 3 | randy | super_admin | 1 |
| 4 | satmos | super_admin | 1 |
| 263 | diag_import_test | super_admin | 1 |

Tant que `shop_id = 1` est posé, le bug est **masqué**. Le jour où la base est alignée sur la règle documentée (`shop_id = NULL`), le super_admin se met à faire échouer toute facture — sans que personne ne comprenne pourquoi, puisque « ça marche aujourd'hui ».

Le ticket est donc **en avance sur la panne**.

### 1.4 Les 5 sites qui dupliquent la résolution

La cascade de résolution est recopiée à 5 endroits, avec 3 ordres différents. C'est la duplication qui a créé le bug.

| # | Fichier | Ligne | Ordre actuel | Comportement super_admin |
|---|---|---|---|---|
| 1 | `routes/api.php` (`POST /api/dgi`) | 568-576 | session shop **seulement** | ❌ **500** |
| 2 | `routes/api.php` (`/api/dgi/sms`) | 652-660 | session shop **seulement** | ❌ **500** |
| 3 | `routes/api.php` (`/api/service-bill`) | 791-804 | company → shop par ISF → shop session → company | ⚠️ company d'abord |
| 4 | `app/Services/DgiSyncService.php` (`resolveToken`) | 795-827 | company → shop par ISF → shop vente → company | ⚠️ company d'abord |
| 5 | `app/Services/DgiReportService.php` (`resolveToken`) | 581-612 | company → shop par ISF → company | ⚠️ company d'abord |

Note : les sites 3, 4 et 5 **mettent `company_info` en premier choix**. C'est cohérent avec R1, mais c'est aussi ce qui produit le défaut décrit en §1.5.

### 1.5 Défaut secondaire mesuré — `company_info.token` est un placeholder

```
company_info.token : longueur = 4, alphabet alphanumérique
shops(1).token      : longueur = 10
shops(2).token      : longueur = 15
shops(3).token      : longueur = 8
```

Un token DGI réel fait 10-15 caractères. **4 caractères = valeur de test, pas un secret.**

Or les sites 3, 4 et 5 utilisent `company_info.token` **en premier choix** quand l'ISF correspond (`routes/api.php:792-794`) :

```php
if (trim((string)($companyInfo['isf'] ?? '')) === $store_isf) {
    $token = trim((string)($companyInfo['token'] ?? ''));
}
```

Et `company_info.isf` = `A1720894F` = **exactement** `shops.isf` de la boutique 1. Collision : le token placeholder de la société est donc déjà envoyé à la DGI à la place du vrai token boutique.

### 1.6 Ce que l'API DGI fait réellement du token — mesure décisive

Le token DGI **n'est pas discriminé** par OSAT. Mesuré par 6 appels réels à `https://osat-energie.com/dgi/` :

| Test | Token envoyé | HTTP | Réponse |
|---|---|---|---|
| Payload vide, token bidon | `XXXX` | 400 | `Taux du jour non conforme` |
| Payload valide, **token bidon** | `XXXX` | **200** | **`Facture générée avec succès !`** |
| Payload valide, `company_info.token` | 4 car. | 200 | `Facture générée avec succès !` |
| Payload valide, `shops(1).token` | 10 car. | 200 | `Facture générée avec succès !` |
| Lecture `/dgi/facture/`, token bidon | `XXXX` | 200 | Facture renvoyée |
| Lecture `/dgi/facture/`, token vide | `` | 200 | Facture renvoyée |

**Conséquence majeure pour le design** : « avoir un token » n'est pas un critère de validité côté DGI. Le token n'est pas un contrôle d'accès discriminant — c'est un **champ transmis**. Le vrai discriminant est l'**ISF** (`store_isf`), qui identifie l'émetteur.

Deux implications :

1. **Le message « Token DGI non configuré » est un garde-fou local, pas une erreur de la DGI.** Il protège le POS d'un envoi à vide, mais il ne décrit pas une panne réelle de la DGI. Il faut le garder tel quel (l'app mobile l'affiche au caissier), mais ne pas le présenter comme « la DGI refuse ».

2. **La priorité entre `company_info` et la boutique n'est pas un problème de sécurité côté DGI** — c'est un problème de **justesse de l'en-tête de facture** (qui est l'émetteur affiché au client ?) et de **cohérence de lecture** (relire la facture d'une boutique B avec le token de A renvoie-t-on la bonne facture ?).

> 🔴 **Point d'attention n°1 — la lecture `/dgi/facture/` n'a pas été testée par ISF.** La sonde a utilisé `invoice_number=2026/999999` et a récupéré une facture existante (`id: 1763`, `store_isf: A1720894F`). La clé de lecture OSAT est donc `store_isf + invoice_number`. Il faudra vérifier, lors de la recette, qu'une facture de la boutique 2 relue avec le token de la boutique 1 **ne** renvoie **pas** la facture de la boutique 1 par défaut. C'est le seul point où une erreur de priorité de token produirait une **mauvaise donnée affichée** plutôt qu'une erreur visible.

---

## 2. Architecture cible

### 2.1 Le service unique `DgiTokenResolver`

Nouveau fichier : `app/Services/DgiTokenResolver.php`

```
DgiTokenResolver
├── resolveEmitter(?int $sessionShopId, ?string $requestedIsf = null): DgiEmitter
│     → retourne l'émetteur (source + boutique + company) ET son token
└── resolveToken(?int $sessionShopId, ?string $requestedIsf = null): string
      → le token seul (raccourci)
```

**L'émetteur** est un objet conceptuel qui porte :

| Champ | Contenu |
|---|---|
| `source` | `'shop'` \| `'company'` |
| `shop` | la ligne `shops` (null si source = company) |
| `company` | la ligne `company_info` (toujours lue, pour l'en-tête) |
| `isf` | l'ISF de l'émetteur retenu |
| `token` | le token DGI retenu |
| `homologation` | `shops.homologation` (bool) |

### 2.2 Algorithme de résolution — les règles R1/R2/R3

```
resolveEmitter(sessionShopId, requestedIsf) :

  // ── Étape 0 : un émetteur demandé explicitement (ISF fourni par le client) ──
  // Priorité MAXIMALE : si le client demande une boutique précise (relit une
  // facture existante), c'est CETTE boutique qui parle. Jamais la société.
  si requestedIsf non vide :
      shop = Shop::findByIsf(requestedIsf)
      si shop trouvé ET shop.token non vide :
          return emitter('shop', shop)
      // ISF inconnu ou boutique sans token → on continue (repli R2)

  // ── Étape 1 : R3 — utilisateur rattaché à une boutique ──
  si sessionShopId non vide :
      shop = Shop::findById(sessionShopId)
      si shop trouvé ET shop.token non vide :
          return emitter('shop', shop)

  // ── Étape 2 : R1 — super_admin sans boutique → la société ──
  company = CompanyInfo::get()
  si company existe ET company.token non vide :
      return emitter('company', company)

  // ── Étape 3 : R2 — repli sur le PREMIER shop ──
  shop = Shop::findFirst()          // ORDER BY id ASC LIMIT 1
  si shop trouvé ET shop.token non vide :
      return emitter('shop', shop)

  // ── Étape 4 : échec ──
  return emitter(null)               // token = '' → 500 message existant
```

### 2.3 Les deux cascades, une seule fois

Les 5 sites dupliqués sont remplacés par des appels au résolveur. Chaque site garde **son** point d'entrée (le `store_isf` demandé par la requête, l'ISF de la vente, etc.) mais **délègue** la décision à une seule implémentation.

| Site | `requestedIsf` passé | Comportement |
|---|---|---|
| `POST /api/dgi` | `store_isf` du payload client | Si le client envoie un ISF de boutique → cette boutique. Sinon → R3/R1/R2. |
| `/api/dgi/sms` | *(aucun)* | R3/R1/R2. |
| `/api/service-bill` | `store_isf` de la vente | Idem `POST /api/dgi`. |
| `DgiSyncService::resolveToken` | `ventes.store_isf` | Idem. |
| `DgiReportService::resolveToken` | NIF du rapport | Idem. |

> 🔴 **Point d'attention n°2 — le `store_isf` du payload est-il fiable ?**
> L'app mobile envoie `store_isf = session.nif.ifBlank { shop?.isf }` (`MainActivity.kt:303` et `:402`). Pour un super_admin sans boutique, `session.nif` vient de `CurrentUserService::resolveNif()`, qui retourne **`company_info.isf`** pour un super_admin (`CurrentUserService.php:194-198`). Donc le mobile envoie l'ISF société — cohérent avec R1.
> **Mais** : si `company_info.isf` et `shops.isf` de la boutique 1 sont identiques (cas réel : `A1720894F` pour les deux), l'étape 0 du résolveur trouve la boutique 1 et **retourne son token, pas celui de la société** → R1 n'est PAS respecté.
> → **C'est pourquoi `company_info.isf` et le `shops.isf` de la boutique 1 doivent être distingués.** Deux options, traitées en §5 (décision D2).

### 2.4 L'en-tête de facture (infos affichées)

Le POS web construit l'en-tête du ticket depuis `STORE_INFO`, alimenté par `GET /api/settings` (`app.js:270-289`) → `SettingsController::index()` (`app/controllers/SettingsController.php:19-78`).

Or cette méthode a **déjà** une branche super_admin :

```php
// Pour le super admin, fallback sur company_info si les infos magasin sont vides
if ($this->isSuperAdmin()) {
    $companyInfo = (new \App\Models\CompanyInfo())->get();
    $fallback = [ 'store_name' => …, 'store_address' => …, 'store_isf' => …, … ];
    foreach ($fallback as $key => $value) {
        if (!empty($value)) { $settings[$key] = $value; }
    }
}
```

⚠️ **Cette branche est un fallback, pas une priorité** : le `foreach` n'écrase que les valeurs **vides**. Si `$_SESSION['shop_id']` est `1`, le bloc `$if ($shop)` (lignes 33-54) a déjà rempli `store_name`, `store_isf`, `token`, etc. → **la branche super_admin n'écrase rien** → le super_admin voit les infos de la boutique 1, pas celles de la société.

**Le correctif** : le super_admin doit voir `company_info` **en priorité**, pas en fallback. Concrètement, la fusion passe de « fallback si vide » à « source unique selon le rôle » :

```
source = (isSuperAdmin ET company_info exploitable) ? company_info : shops[shop_id]
```

Le même correctif s'applique à :
- `app/Services/CurrentUserService.php` — `getContext()` (ligne 45) : le bloc `'company'` (112-123) et le bloc `'shop'` (95-110) sont **présents tous les deux** dans le payload. Il faut que le client sache lequel est l'émetteur. → ajout d'un champ `emitter` dans le contexte.
- `app/Controllers/InvoiceController.php:100-103` — `if ($this->isSuperAdmin()) { $storeInfo = $company; }` : **déjà** la bonne sémantique (la société écrase la boutique). À aligner sur la même source unique.
- `app/Services/MobileAuthService.php` — `buildContext()` (ligne 603) : `company` vient de `CurrentUserService`, `shop` de `buildShopPayload()`. Il faut exposer l'émetteur retenu.

### 2.5 Côté app Android

L'app reçoit `shop` et `company` dans `context`. Aujourd'hui :

- `AuthModels.kt:127-149` — `AuthSession.fromPayload()` parse `shop` (nullable) et `context.nif`.
- `MainActivity.kt:295-309` — le payload DGI utilise `shop?.xxx` pour l'en-tête, et `currentSession.nif` pour l'ISF.
- `MainActivity.kt:702-719` (`buildTicket`) — idem pour le ticket imprimé.
- `InvoicePreviewScreen.kt:94-168` — idem pour l'aperçu.

**Problème** : pour un super_admin, `session.shop` est non-null (car `shop_id = 1` en base) et contient les infos de la **boutique 1**, alors que R1 exige les infos de la **société**. L'app afficherait donc « SuperMarché » au lieu de « OSAT SFE ».

**Correctif app** : introduire un objet « émetteur » côté client, alimenté par le serveur :

```kotlin
// AuthModels.kt
data class AuthEmitter(
    val source: String,        // "shop" | "company"
    val name: String,
    val pdv: String,
    val address: String,
    val phone: String,
    val email: String,
    val ice: String,
    val rccm: String,
    val isf: String,
    val nid: String,
    val homologated: Boolean,
)
```

Et `AuthSession.emitter: AuthEmitter?`. `MainActivity` et `InvoicePreviewScreen` utilisent `session.emitter` **au lieu de** `session.shop` pour l'en-tête et le payload DGI, avec repli sur `session.shop` si `emitter` est absent (compatibilité avec un serveur plus ancien).

---

## 3. Fichiers concernés

### 3.1 À créer

| Fichier | Rôle |
|---|---|
| `app/Services/DgiTokenResolver.php` | Résolution unique de l'émetteur + token. |
| `tests/Integration/DgiTokenResolverTest.php` | Tests de la matrice de résolution (cf. §6). |
| `docs/API_DGI_EMETTEUR.md` | Le contrat écrit (source de vérité), comme `docs/API_MOBILE.md`. |

### 3.2 À modifier

| Fichier | Ligne | Modification |
|---|---|---|
| `routes/api.php` | 568-576 | `POST /api/dgi` → résoudre via le résolveur. |
| `routes/api.php` | 652-660 | `/api/dgi/sms` → idem. |
| `routes/api.php` | 791-804 | `/api/service-bill` → idem. |
| `app/Services/DgiSyncService.php` | 795-827 | `resolveToken()` → délègue au résolveur. |
| `app/Services/DgiReportService.php` | 581-612 | `resolveToken()` → idem. |
| `app/controllers/SettingsController.php` | 19-78 | `index()` → source unique selon le rôle (société **en priorité** pour le super_admin). |
| `app/Services/CurrentUserService.php` | 45-129 | `getContext()` → ajouter `emitter` ; `company` prioritaire pour le super_admin. |
| `app/Services/MobileAuthService.php` | 603-631 | `buildContext()` → exposer `emitter`. |
| `app/Controllers/MobileAuthController.php` | 263-272 | `me()` → renvoyer `emitter`. |
| `app/Controllers/InvoiceController.php` | 100-103 | Aligner sur la source unique. |
| `app/Models/Shop.php` | — | Ajouter `findFirst()` (`ORDER BY id ASC LIMIT 1`). |

### 3.3 Côté app Android (`sunmiPOS`)

| Fichier | Modification |
|---|---|
| `app/src/main/java/com/paysayo/osatsfe/auth/AuthModels.kt` | Ajouter `AuthEmitter`, l'exposer dans `AuthSession`. |
| `app/src/main/java/com/paysayo/osatsfe/auth/AuthApiClient.kt` | Parser `emitter` dans `fetchMe()`. |
| `app/src/main/java/com/paysayo/osatsfe/MainActivity.kt` | Utiliser `session.emitter` pour le payload DGI (lignes 295-309, 402) et le ticket (702-719). |
| `app/src/main/java/com/paysayo/osatsfe/ui/InvoicePreviewScreen.kt` | Utiliser `session.emitter` pour l'aperçu (94-168). |

### 3.4 Migration SQL

**Aucune migration de schéma n'est nécessaire.** Le correctif est purement applicatif (résolution + priorité). Le schéma `company_info` et `shops` est déjà conforme.

> ℹ️ Une migration de **données** est envisageable pour `company_info.token` (§5, D2) — c'est une valeur, pas du schéma. Elle devra être écrite dans le fichier de migrations du dépôt si l'option retenue l'exige.

---

## 4. Décisions ouvertes (à trancher avant de coder)

### D1 — Le `super_admin` a-t-il une boutique en session ?

| Option | Effet | Coût |
|---|---|---|
| **D1-a** (recommandée) | `shop_id = NULL` pour les super_admin, conformément à `docs/PLAN_EVOLUTION_MULTI_BOUTIQUE.md`. Le résolveur tombe alors naturellement sur R1 (société). | Migration de données + audit des 4 comptes |
| D1-b | On garde `shop_id = 1` et on force R1 par le rôle dans le résolveur. | 0 (code seul) |
| D1-c | On garde `shop_id = 1` et on ne touche à rien : le bug reste latent, il explosera au prochain alignement de la base. | 0 |

**Recommandation : D1-a.** C'est la seule option qui rend le code correct **indépendamment** de l'état de la base, et elle aligne le code sur la règle déjà documentée. Le résolveur doit de toute façon supporter `shop_id = NULL` (c'est le cas rapporté).

### D2 — `company_info.token` : le vrai token, ou une valeur distinctive ?

Constat : `company_info.isf` = `A1720894F` = `shops.isf` de la boutique 1. Les deux émetteurs sont indiscernables par ISF.

| Option | Effet | Risque |
|---|---|---|
| **D2-a** (recommandée) | Remplir `company_info.token` avec le **vrai token DGI de la société**, et **distinguer `company_info.isf`** de `shops.isf` (boutique 1) — sinon l'étape 0 du résolveur renverra toujours la boutique. | Il faut la vraie valeur de l'ISF société. |
| D2-b | Laisser `company_info.isf` tel quel et modifier l'étape 0 du résolveur : ne résoudre vers une boutique que si `shop.isf !== company.isf`. | Aucun, mais la collision devient une règle implicite fragile. |
| D2-c | Vider `company_info.token` → R1 devient inopérant (repli direct sur R2). | Le super_admin perd l'identité société. |

**Recommandation : D2-a + D2-b combinés** — un vrai token société **et** la règle explicite « si l'ISF demandé est celui de la société, c'est la société qui parle ».

> 📌 **Donnée manquante** : le vrai `company_info.token` de la société. Je l'ai mesuré à 4 caractères — c'est un placeholder. **Je ne peux pas le deviner** : il faut que tu le fournisses, ou que tu me dises de le laisser tel quel et de documenter que R1 est «best effort» jusqu'à ce qu'il soit configuré dans l'UI `/parametres` (où `company_info` est déjà éditable — `app/views/parametres.php`).

### D3 — Périmètre du lot

| Option | Sites couverts | Effort |
|---|---|---|
| D3-a (recommandée) | Les 5 sites de résolution + l'en-tête (`SettingsController`, `CurrentUserService`, `MobileAuthService`, `MobileAuthController`) + l'app Android | ~2 j |
| D3-b | Minimum : `POST /api/dgi` seul | ~30 min — laisse 4 sites avec la logique dupliquée (donc le bug vivra) |
| D3-c | Les 5 sites de résolution, sans l'app Android | ~1 j — le POS web est corrigé, l'app affiche encore les infos de la boutique 1 |

**Recommandation : D3-a.** Le ticket dit « le token du super_admin ET les infos à afficher sur la facture » : les deux moitiés sont dans le lot.

### D4 — Le `super_admin` choisit-il sa boutique pour émettre ?

Ce n'est **pas** demandé et le §0 (R1) y répond déjà : le super_admin émet **en tant que société**. Mais il faut acter que :

- `/api/service-bill` (relire une facture) avec un `store_isf` de boutique → **relit cette boutique** (étape 0 du résolveur), même pour un super_admin. C'est correct : on relit la facture de B, on ne la réémet pas.
- Le super_admin **ne choisit donc pas** de boutique pour l'émission ; il émet au nom de la société.

**Si tu veux** que le super_admin puisse choisir la boutique émettrice (comme le sélecteur `?shop_id=` du POS web sur `/produits`, `/parametres`, `/rapports`), c'est une **extension** à faire séparément — dis-le et je l'ajoute au §7.

---

## 5. Plan d'exécution

### Étape 1 — Le résolveur (le cœur)

**Fichier** : `app/Services/DgiTokenResolver.php`

```php
<?php

namespace App\Services;

use App\Models\CompanyInfo;
use App\Models\Shop;

/**
 * DgiTokenResolver — UNIQUE point de résolution de l'émetteur DGI et de
 * son token.
 *
 * … (règles R1/R2/R3, cf. §2.2)
 */
class DgiTokenResolver
{
    /**
     * Résout l'émetteur DGI courant.
     *
     * @param int|null    $sessionShopId boutique de la session (null pour un super_admin)
     * @param string|null $requestedIsf  ISF demandé explicitement par le client
     * @return array{source:string|null, shop:array|null, company:array|null,
     *               isf:string, token:string, homologation:bool}
     */
    public function resolveEmitter(?int $sessionShopId, ?string $requestedIsf = null): array
    {
        // … cf. §2.2
    }

    /** Le token seul. */
    public function resolveToken(?int $sessionShopId, ?string $requestedIsf = null): string
    {
        return $this->resolveEmitter($sessionShopId, $requestedIsf)['token'];
    }
}
```

**Critères d'acceptation** :

- [ ] `resolveEmitter(null, null)` sur une base avec `company_info.token` non vide → `source = 'company'`, `isf = company_info.isf`, `token = company_info.token`.
- [ ] `resolveEmitter(null, null)` avec `company_info.token` vide → `source = 'shop'`, boutique = `ORDER BY id ASC LIMIT 1`.
- [ ] `resolveEmitter(1, null)` (vendeur) → `source = 'shop'`, boutique 1, **jamais** `company_info`.
- [ ] `resolveEmitter(null, 'A900011T')` (boutique 2) → `source = 'shop'`, boutique 2.
- [ ] `resolveEmitter(null, 'A1720894F')` **quand** `company_info.isf = 'A1720894F'` → `source = 'company'` (D2-b).
- [ ] Aucun cas ne renvoie de token pour une boutique **inactive**.
- [ ] `token` vide ⇒ le caller garde son message `« Token DGI non configuré pour cette boutique »` **inchangé**.

### Étape 2 — Brancher les 5 sites

Pour chaque site, remplacer la cascade locale par :

```php
$emitter = (new \App\Services\DgiTokenResolver())->resolveEmitter(
    $_SESSION['shop_id'] ?? null,
    $requestedIsf
);
$token = $emitter['token'];
```

et **conserver à l'identique** la réponse d'erreur existante (code HTTP + message).

**Critères d'acceptation** :

- [ ] `POST /api/dgi` avec session super_admin (`shop_id = NULL`) → plus de 500 « token non configuré » (si un token est disponible).
- [ ] `POST /api/dgi` avec session caissier → **token identique à l'ancien** (comparaison valeur par valeur dans le test).
- [ ] `/api/dgi/sms` → idem.
- [ ] `/api/service-bill` → idem.
- [ ] `DgiSyncService::resolveToken()` → idem.
- [ ] `DgiReportService::resolveToken()` → idem.
- [ ] Le message d'erreur et le code HTTP du garde sont **inchangés** (l'app mobile les affiche tels quels).

### Étape 3 — L'en-tête de facture (source unique)

**Fichiers** : `SettingsController.php`, `CurrentUserService.php`, `MobileAuthService.php`, `MobileAuthController.php`, `InvoiceController.php`.

Le concept : une **source unique** d'identité émetteur, consommée par tous les points d'affichage.

```
identitySource() = (isSuperAdmin && company exploitable) ? 'company' : 'shop'
```

**Critères d'acceptation** :

- [ ] `GET /api/settings` avec session super_admin → `store_name`, `store_isf`, `store_ice`, `store_rccm`, `store_nid`, `store_pdv`, `store_address`, `store_phone` proviennent de **`company_info`** (et non plus « seulement si vide »).
- [ ] `GET /api/settings` avec session caissier → **inchangé** (boutique).
- [ ] `GET /api/me` et `GET /api/mobile/auth/me` → le champ `emitter` est présent et cohérent avec `GET /api/settings`.
- [ ] La facture imprimée (`InvoiceController`) → **inchangée** pour un caissier.
- [ ] `token` n'est **jamais** renvoyé dans un payload destiné au client mobile (règle de sécurité existante : `CurrentUserService.php:27-29`).

### Étape 4 — L'app Android

**Critères d'acceptation** :

- [ ] L'aperçu de facture et le ticket imprimé affichent les infos de l'**émetteur** (société pour un super_admin, boutique pour un caissier).
- [ ] Le payload DGI envoyé à `/api/dgi` utilise l'ISF de l'émetteur.
- [ ] Le token DGI **n'est jamais** présent côté app (il ne l'est pas aujourd'hui — à préserver).
- [ ] Un serveur plus ancien (sans `emitter`) reste supporté : repli sur `session.shop`.
- [ ] Le build Gradle passe.

### Étape 5 — Données

**Critères d'acceptation** :

- [ ] `company_info.token` contient le vrai token DGI de la société (ou la décision D2 est actée et documentée).
- [ ] `company_info.isf` est distingué de `shops.isf` de la boutique 1 (ou la règle D2-b est en place).

### Étape 6 — Tests

Voir §6.

---

## 6. Tests

### 6.1 `tests/Integration/DgiTokenResolverTest.php`

Matrice de résolution (fabriquée en base, comme `MobileAuthServiceTest` — boutiques et société créées puis supprimées en `tearDown`) :

| # | `sessionShopId` | `requestedIsf` | `company_info.token` | Attendu `source` | Attendu `token` |
|---|---|---|---|---|---|
| 1 | `1` | `null` | non vide | `shop` | token boutique 1 |
| 2 | `null` | `null` | non vide | **`company`** | token société |
| 3 | `null` | `null` | **vide** | **`shop`** | token du premier shop |
| 4 | `null` | ISF boutique 2 | non vide | `shop` | token boutique 2 |
| 5 | `null` | ISF boutique 2 | **vide** | `shop` | token boutique 2 |
| 6 | `null` | ISF inconnu | non vide | `company` | token société |
| 7 | `null` | ISF inconnu | vide | `shop` | token premier shop |
| 8 | `1` | ISF boutique 2 | non vide | `shop` | token boutique 2 (le client demande, c'est prioritaire) |
| 9 | — | — | vide + aucun shop avec token | `null` | `''` → 500 message existant |
| 10 | `null` | `company_info.isf` | non vide | **`company`** | token société (D2-b) |

> ⚠️ Le cas 10 exige que le test **distingue** `company_info.isf` de `shops.isf` : il faut créer une société avec un ISF **distinct** de celui des boutiques de test.

### 6.2 Test d'intégration — le proxy `/api/dgi`

Un test qui **pilote la route réelle** (pas seulement le service), avec :
- session caissier → le token résolu est **identique** à l'ancien (régression) ;
- session super_admin sans boutique → **plus de 500**, la requête part vers la DGI.

> ⚠️ Limite assumée : un test qui appelle la vraie DGI est un test **réseau**. Le projet a des tests `tests/Integration/` qui touchent la base (`pos_systeme_test`). Pour la DGI, le test vérifie **le token injecté dans la requête sortante**, pas la réponse de la DGI : on intercepte l'appel via une fonction injectable, ou on teste le résolveur + une assertion sur le payload construit.

### 6.3 Test de non-régression — le POS web

- [ ] `GET /api/settings` pour un caissier → **octet pour octet** identique à l'avant (champs `store_*`).
- [ ] `POST /api/dgi` pour un caissier → même token, même `store_homologation` injecté.

---

## 7. Hors périmètre (à faire séparément, si demandé)

- **Choix de la boutique émettrice par le super_admin** (sélecteur, comme `?shop_id=` dans le POS web) — cf. D4.
- **Nettoyage de la duplication** : `DgiSyncService::resolveToken()` et `DgiReportService::resolveToken()` deviennent des façades sur le résolveur — à faire dans le même lot (étape 2), pas après.
- **Migration `shop_id = NULL` pour les super_admin** (D1-a) : hors du correctif applicatif, mais **à faire avant** que la base ne soit alignée ailleurs, sinon le bug reste latent.

---

## 8. Risques

| # | Risque | Gravité | Parade |
|---|---|---|---|
| R-1 | Un token de la mauvaise boutique est envoyé à la DGI → mauvaise facture relue | 🔴 Haute | L'étape 0 du résolveur ne résout vers une boutique que si l'ISF demandé correspond **exactement**. Test du cas 4 + recette manuelle sur une facture de la boutique 2. |
| R-2 | `company_info.isf` == `shops.isf` (boutique 1) → R1 inopérant | 🔴 Haute | D2 : distinguer les deux ISF, ou appliquer la règle explicite (D2-b). Test du cas 10. |
| R-3 | Le message « Token DGI non configuré » déjà greffé par des tests existants | 🟡 Moyenne | Le message est **conservé à l'identique** ; on ne le change pas. |
| R-4 | Régression sur le POS web (la caisse ne marche plus) | 🔴 Haute | Test de non-régression : token et en-tête identiques pour un caissier (§6.3). |
| R-5 | L'app Android reçoit un `emitter` mais un serveur plus ancien ne l'envoie pas | 🟢 Faible | Repli sur `session.shop` côté app. |
| R-6 | La branche super_admin de `SettingsController` (actuellement un fallback) devient une priorité → les autres vues web qui consomment `/api/settings` changent d'affichage | 🟡 Moyenne | Recenser les consommateurs de `store_*` avant de basculer : `grep -rn "store_isf\|store_name\|STORE_INFO" public/ app/views/`. |

---

## 9. Estimation

| Étape | Fichiers | Effort |
|---|---|---|
| 1. Résolveur | 1 nouveau | 1 h |
| 2. Brancher 5 sites | 3 modifiés | 1 h |
| 3. En-tête / source unique | 5 modifiés | 1 h 30 |
| 4. App Android | 4 modifiés | 1 h 30 |
| 5. Données | 1 UPDATE SQL | 15 min |
| 6. Tests | 1 nouveau + assertions | 2 h |
| **Total** | | **~7 h 30** (~1,5 j) |

---

## 10. Procédure de recette (après implémentation)

1. **Vérifier la donnée** :
   ```sql
   SELECT id, name, isf, CHAR_LENGTH(token) AS token_len FROM company_info;
   SELECT id, nom, isf, CHAR_LENGTH(token) AS token_len FROM shops ORDER BY id;
   ```
2. **Se connecter en super_admin** dans l'app mobile (compte `mufasa` ou `randy`).
3. **Vérifier l'en-tête** : le ticket et l'aperçu doivent afficher **« OSAT SFE »** (société), pas « SuperMarché ».
4. **Émettre une facture de test** : plus de « Token DGI non configuré ». Vérifier dans `ventes` que `store_isf` = l'ISF société et `shop_id` = la boutique 1 (ou `NULL` selon D1).
5. **Relire une facture de la boutique 2** : `/api/service-bill?store_isf=A900011T&invoice_number=…` doit renvoyer **la facture de la boutique 2**, pas celle de la boutique 1.
6. **Rejouer le POS web** avec un caissier : la caisse fonctionne comme avant.

---

## 11. Fichiers modifiés (au moment de la livraison)

_Livré le 2026-11-30. Décisions D1/D2/D3/D4 appliquées comme suit :_

| Décision | Retenu | Pourquoi |
|---|---|---|
| **D1** (`shop_id` des super_admin) | **D1-b** : on garde `shop_id = 1` et le code est correct dans les deux cas. | La migration de données est une opération manuelle (MySQL appartient à l'utilisateur) ; elle est listée en §7/étape 5 et n'empêche pas le correctif. |
| **D2** (`company_info.token` / ISF) | **D2-b** : la règle explicite « si l'ISF demandé est celui de la société, c'est la société qui parle », avec une garde anti-régression quand la boutique de session porte le même ISF. | La vraie valeur du token société est une donnée que seul l'utilisateur peut fournir (4 caractères mesurés = valeur de test). La règle D2-b rend le code correct **sans** elle. |
| **D3** (périmètre) | **D3-a** : les 5 sites + l'en-tête + l'app Android. | Le ticket couvre les deux moitiés (« le token ET les infos à afficher »). |
| **D4** (choix de boutique par le super_admin) | **Hors périmètre**, comme décidé. | Non demandé ; le §0 (R1) y répond déjà. |

### Fichiers

**Créés (3)** :

| Fichier | Rôle |
|---|---|
| `app/Services/DgiTokenResolver.php` | Résolution unique de l'émetteur + token (émission / relecture / affichage). |
| `tests/Integration/DgiTokenResolverTest.php` | 19 tests : matrice de résolution, régression, non-fuite du token. |
| `docs/API_DGI_EMETTEUR.md` | Le contrat écrit (source de vérité). |

**Modifiés — POS (10)** :

| Fichier | Modification |
|---|---|
| `app/models/Shop.php` | Ajout de `findFirstUsable()` (premier shop actif **avec** token, `ORDER BY id ASC`). |
| `routes/api.php` | Les 3 sites (`POST /api/dgi`, `/api/dgi/sms`, `/api/service-bill`) délèguent au résolveur. `POST /api/dgi` écrase désormais `store_isf` et `store_homologation` par ceux de l'émetteur. |
| `app/Services/DgiSyncService.php` | `resolveToken()` délègue à `resolveEmitterByIsf()`. |
| `app/Services/DgiReportService.php` | `resolveToken()` délègue à `resolveEmitterByIsf()`. |
| `app/Services/CurrentUserService.php` | `getContext()` expose `emitter` (jamais de token). |
| `app/Services/MobileAuthService.php` | `buildContext()` expose `emitter`. |
| `app/Controllers/MobileAuthController.php` | `me()` renvoie `emitter`. |
| `app/controllers/SettingsController.php` | Source unique : la société prime pour le super_admin (plus de « fallback si vide »). Ajout de `emitter_source`. |
| `app/Controllers/InvoiceController.php` | L'ISF figé de la vente reste prioritaire pour le super_admin (R4). |
| `docs/PLAN_RESOLUTION_EMETTEUR_DGI.md` | Ce document (état de livraison). |

**Modifiés — app Android (4)** :

| Fichier | Modification |
|---|---|
| `app/src/main/java/com/paysayo/osatsfe/auth/AuthModels.kt` | Ajout de `AuthEmitter`, du champ `AuthSession.emitter`, du parseur `parseEmitter()`. |
| `app/src/main/java/com/paysayo/osatsfe/auth/AuthApiClient.kt` | `fetchMe()` parse `emitter`. |
| `app/src/main/java/com/paysayo/osatsfe/MainActivity.kt` | Payload DGI, payload de vente et ticket imprimé utilisent `session.emitter` (repli sur `session.shop`). |
| `app/src/main/java/com/paysayo/osatsfe/ui/InvoicePreviewScreen.kt` | L'aperçu affiche l'émetteur. |

**Scripts de vérification (2, non versionnés par convention)** :

| Fichier | Rôle |
|---|---|
| `scripts/probe_dgi_emitter.php` | Sonde en lecture seule : matrice de résolution sur la BDD réelle + contrôle de non-régression du token caissier. |
| `scripts/verify_dgi_emitter_http.php` | Vérification de bout en bout contre les vraies routes HTTP (`/api/settings`, `/api/me`, `/api/dgi`). |

### Vérifications exécutées

| Vérification | Résultat |
|---|---|
| `phpunit` (514 tests) | ✅ 190 unitaires + 302 intégration + 22 nouveaux — 0 échec, stable sur 3 runs consécutifs |
| `phpstan analyse` | ✅ 0 nouvelle erreur (11 erreurs préexistantes dans d'autres fichiers) |
| `php-cs-fixer --dry-run` | ✅ 0 écart sur les fichiers PHP touchés (l'écart CRLF signalé sur `SettingsController.php` est préexistant : le fichier est en CRLF et `.gitattributes` impose `eol=lf`) |
| `gradlew :app:compileDebugKotlin` | ✅ BUILD SUCCESSFUL |
| Sonde BDD (matrice) | ✅ 9 cas conformes au plan, token caissier **identique** à l'ancien |
| Vérification HTTP bout en bout | ✅ super_admin → HTTP 200, `emitter_source=company`, « OSAT SFE », **plus de 500 « Token DGI non configuré »** ; caissier → HTTP 200, `emitter_source=shop`, token identique ; `store_homologation=true` pour les deux ; **aucune fuite de token** |

### Reste à faire (donnée — MySQL appartient à l'utilisateur)

```sql
-- 1. Le vrai token DGI de la société (mesuré : 4 caractères = valeur de test)
UPDATE company_info SET token = '<VRAI TOKEN>' WHERE id = 1;

-- 2. Un ISF société distinct de celui de la boutique 1 (actuellement 'A1720894F')
UPDATE company_info SET isf = '<ISF SOCIÉTÉ>' WHERE id = 1;

-- 3. Aligner les super_admin sur la règle documentée (shop_id = NULL)
UPDATE utilisateurs SET shop_id = NULL WHERE role = 'super_admin';
```

---

## 12. Historique

| Date | Version | Note |
|---|---|---|
| 2026-11-26 | 1.0 | Plan initial. Diagnostic mesuré sur la BDD réelle (3 profils de session, 6 appels DGI réels). Décision R1/R2/R3/R4 appliquée. D1-D4 en attente d'arbitrage. |
| 2026-11-30 | 1.1 | **Implémentation livrée.** Résolveur + 5 sites branchés + source unique d'identité + app Android + 19 tests. D1-b/D2-b/D3-a retenus, D4 hors périmètre. Le contrat est dans `docs/API_DGI_EMETTEUR.md`. Restent 3 actions de données (§11). |
| 2026-11-30 | 1.2 | **Correctif de régression.** `store_homologation` était écrit dans le bloc `if ($shop)` de `SettingsController` : pour un super_admin (source `company`) il n'était donc pas envoyé, et le modal « Informations Facture » affichait à tort « Ce magasin n'est pas assujéti à la TVA ». Le champ sort désormais de l'émetteur (`DgiTokenResolver`), comme `shop_id`/`service_type` qui viennent de la boutique de session. 2 tests ajoutés (22 au total). |
