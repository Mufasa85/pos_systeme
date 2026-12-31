# Contrat d'API — Émetteur DGI

> **Source de vérité** de la règle « qui parle à la DGI » et « qui est imprimé en
> tête de la facture ».
> Implémentation : `app/Services/DgiTokenResolver.php`.
> Plan d'origine : `docs/PLAN_RESOLUTION_EMETTEUR_DGI.md`.
> Mis à jour le 2026-11-30.

---

## 1. Le concept d'« émetteur »

L'**émetteur** est l'entité dont les informations légales sont imprimées en
tête de la facture et dont le secret (`token`) est transmis à l'API DGI/OSAT.

Deux entités peuvent être émettrices :

| Source | Table | Identité légale |
|---|---|---|
| `company` | `company_info` (id = 1) | la société (OSAT SFE) |
| `shop` | `shops` | une boutique |

Le serveur est seul juge : le client ne choisit **jamais** l'émetteur d'une
facture qu'il émet. C'est ce qui rend le `token` inapplicable par le client
(il est réinjecté par le serveur après résolution).

---

## 2. Trois règles distinctes (ne pas les confondre)

| Règle | Méthode | Question à laquelle elle répond | Point d'entrée |
|---|---|---|---|
| **ÉMISSION** | `resolveEmitter()` | « Quand j'émets une facture, qui parle ? » | `POST /api/dgi`, `/api/dgi/sms` |
| **RELECTURE** | `resolveEmitterByIsf()` | « Quand je relis une facture déjà émise, qui avait parlé ? » | `/api/service-bill`, `DgiSyncService`, `DgiReportService` |
| **AFFICHAGE** | `resolveIdentityEmitter()` | « Quelles informations légales sont imprimées ? » | `GET /api/settings`, `/api/me`, `InvoiceController`, app mobile |

> ⚠️ Les trois règles ne sont **pas** identiques. Les confondre est l'erreur
> qui a créé le bug d'origine : la relecture d'une facture de la boutique B ne
> doit jamais utiliser le token de la société.

---

## 3. Règles métier

| # | Règle | Portée |
|---|---|---|
| **R1** | Un `super_admin` s'identifie auprès de la DGI avec `company_info` : `company_info.token` (secret), `company_info.isf` (ISF), `company_info.*` (en-tête de facture). | Émission + affichage |
| **R2** | Sinon (société sans token exploitable), l'émetteur retombe sur le **premier shop utilisable** (le plus petit `shops.id`, actif ET avec token). | Émission |
| **R3** | Un utilisateur non `super_admin` utilise **sa** boutique (`$_SESSION['shop_id']`). Si sa boutique n'a pas de token, le token reste **vide** et le message « Token DGI non configuré pour cette boutique » est renvoyé tel quel. | Émission |
| **R4** | La boutique émettrice d'une facture **reste** celle de la vente (`ventes.shop_id` / `ventes.store_isf`). R1/R2 ne concernent que le cas où aucune boutique n'est déterminée. | Relecture |

---

## 4. Cascade d'EMISSION (`resolveEmitter`)

```
resolveEmitter(sessionShopId, requestedIsf, isSuperAdmin) :

  // ── Étape 0 : un ISF est demandé par le client ──
  si requestedIsf ≠ '' :
      si la société porte cet ISF ET a un token :
          si la boutique de session porte le MÊME ISF ET que l'utilisateur
             n'est PAS super_admin → la boutique de session gagne
             (protection anti-régression, cf. §6)
          sinon → la société (R1)
      si une boutique ACTIVE porte cet ISF ET a un token :
          si super_admin OU boutique == boutique de session → cette boutique
          // sinon : ignoré — un caissier ne peut pas faire émettre au nom
          //         d'une autre boutique
      si la boutique de session porte cet ISF → elle (token éventuellement vide)

  // ── Étape 1 : R3 — la boutique de la session ──
  si l'utilisateur n'est PAS super_admin ET sessionShopId ≠ null :
      si la boutique est introuvable → échec (aucun token emprunté)
      sinon → la boutique de session (token éventuellement VIDE)

  // ── Étape 2 : R1 — la société ──
  si company_info.token ≠ '' → la société

  // ── Étape 3 : R2 — le premier shop utilisable ──
  → le plus petit shops.id, actif, avec token

  // ── Étape 4 : échec ──
  → token = '' → l'appelant renvoie 500 « Token DGI non configuré pour cette
    boutique » (message INCHANGÉ, l'app mobile l'affiche tel quel)
```

---

## 5. Cascade de RELECTURE (`resolveEmitterByIsf`)

```
resolveEmitterByIsf(isf, fallbackShopId) :

  si isf = '' → échec

  si la société porte cet ISF ET a un token → la société
  sinon si une boutique ACTIVE porte cet ISF ET a un token → cette boutique
  sinon si la boutique émettrice de la vente (fallbackShopId) est utilisable
       → cette boutique
  sinon si company_info.token ≠ '' → la société (dernier recours historique)
  sinon → échec
```

> Le dernier recours sur `company_info.token` est un comportement **historique**
> conservé : l'API OSAT ne discrimine pas le token (cf. §1.6 du plan), le
> discriminant réel est l'ISF.

---

## 6. ⚠️ Collision `company_info.isf` == `shops.isf`

C'est le cas **réel** en base : `company_info.isf = 'A1720894F'` et la
boutique 1 porte le même ISF.

Sans garde, l'étape 0 de l'émission remplacerait le token du caissier de la
boutique 1 par celui de la société : **régression d'émission** (le caissier
n'émettrait plus au nom de sa boutique).

La règle appliquée :

> Quand la boutique de session porte **exactement** l'ISF demandé et que
> l'utilisateur n'est **pas** super_admin, c'est la boutique de session qui
> parle — même si la société porte le même ISF.

Le super_admin, lui, émet toujours au nom de la société (R1).

**Correctif durable** : distinguer `company_info.isf` de `shops.isf` de la
boutique 1 (donnée à corriger dans `/parametres` → Informations Entreprise).

---

## 7. Contrat d'API

### `GET /api/settings`

Champs `store_*` : ce sont ceux de l'**émetteur d'affichage**.

| Champ | Super_admin | Caissier |
|---|---|---|
| `store_name`, `store_address`, `store_phone`, `store_email` | société | boutique |
| `store_ice`, `store_rccm`, `store_isf` | société | boutique |
| `pdv`, `nid`, `token`, `port` | société | boutique |
| `store_homologation` | boutique de session | boutique de session |
| `store_logo` | boutique de session | boutique de session |
| `shop_id`, `service_type` | boutique de session | boutique de session |
| `emitter_source` | `company` | `shop` |

> ⚠️ **`store_homologation` n'est JAMAIS absent de la réponse.** Il décide de
> l'assujétissement à la TVA : côté POS web, `isShopAssujeti()` verrouille le
> type de facture sur « FV » quand il est faux, et le modal « Informations
> Facture » affiche alors « Ce magasin n'est pas assujéti à la TVA ».
>
> Ce champ sort de l'**émetteur** (`DgiTokenResolver`), pas du bloc
> « boutique » : pour un super_admin (source `company`), il n'y a pas de
> boutique émettrice, mais l'homologation de sa boutique reste opposable.
> ⚠️ Le mettre dans le bloc `if ($shop)` produit exactement ce message à tort.

> ⚠️ `token` est renvoyé au POS web (usage historique : la page
> `/parametres` l'affiche et le permet de modifier). Il **n'est jamais**
> renvoyé à l'app mobile.

### `GET /api/me` et `GET /api/mobile/auth/me`

Ajout du champ `emitter` (même structure que ci-dessous), dans `data` pour
`/api/me` et dans `data` + `context` pour le mobile.

```json
{
  "source": "company",
  "name": "OSAT SFE",
  "pdv": "PDV0004",
  "address": "bandal , 10 av ",
  "phone": "0810000100",
  "email": "satmos@mailtest.com",
  "ice": "001234567890124",
  "rccm": "2025",
  "isf": "A1720894F",
  "nid": "NID900011",
  "homologated": true
}
```

> 🔒 Le champ `token` n'y figure **jamais** : c'est un secret API.

### `POST /api/dgi`

Le serveur :

1. résout l'émetteur (`resolveEmitter`) ;
2. **écrase** `token` par le token résolu ;
3. **écrase** `store_isf` par l'ISF de l'émetteur retenu ;
4. **écrase** `store_homologation` par l'homologation de l'émetteur ;
5. forwarde vers `https://osat-energie.com/dgi/`.

Si le token résolu est vide → **HTTP 500** avec le message
`« Token DGI non configuré pour cette boutique »` (inchangé).

### `POST /api/dgi/sms`

Même résolution. L'ISF demandé est le paramètre `isf` de la requête.

---

## 8. Contrat côté app Android (`sunmiPOS`)

`context.emitter` est exposé dans la payload de login et de `/me`.

```kotlin
data class AuthEmitter(
    val source: String,      // "shop" | "company"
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

Règles d'usage :

- l'en-tête de la preview et du ticket imprimé utilise `session.emitter` ;
- le payload DGI utilise `session.emitter.isf` ;
- **repli sur `session.shop`** si le serveur n'envoie pas d'émetteur
  (compatibilité avec un serveur plus ancien) ;
- le token DGI **n'existe pas** côté app : il reste sur le serveur.

---

## 9. Test de non-régression

`tests/Integration/DgiTokenResolverTest.php` couvre la matrice :

| # | Cas | Attendu |
|---|---|---|
| 1 | super_admin sans boutique | `company` |
| 2 | super_admin rattaché à une boutique | `company` (plus le token de sa boutique) |
| 3 | société sans token | repli sur le premier shop |
| 4 | premier shop désactivé | il est ignoré |
| 5 | caissier | sa boutique |
| 6 | caissier sans token | token **vide** (jamais celui de la société) |
| 7 | caissier demande l'ISF d'une autre boutique | **sa** boutique |
| 8 | collision d'ISF | le caissier garde son token |
| 9 | relecture d'une facture | le token de l'émetteur de la vente |
| 10 | payload `emitter` | aucun token |
| 11 | super_admin (source `company`) | l'homologation de sa boutique est conservée |
| 12 | caissier (source `shop`) | son homologation |

---

## 10. Ce qui reste à faire (donnée, pas code)

| # | Action | Où |
|---|---|---|
| 1 | Renseigner le **vrai** token DGI de la société (mesuré : 4 caractères = valeur de test). | `/parametres` → Informations Entreprise |
| 2 | Donner à `company_info.isf` un ISF **distinct** de celui de la boutique 1 (`A1720894F`). | idem |
| 3 | Aligner `utilisateurs.shop_id` sur `NULL` pour les super_admin (règle documentée dans `docs/PLAN_EVOLUTION_MULTI_BOUTIQUE.md`). Les 4 comptes ont actuellement `shop_id = 1`. | migration de données |

Le point 3 est **indispensable** : tant que les super_admin restent rattachés à
la boutique 1, le masque reste posé (le bug ne se manifeste pas) — mais le code
est désormais correct dans les deux cas.
