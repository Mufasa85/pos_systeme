# Panne DGI pendant l'émission d'une facture — analyse et plan de traitement

> **Statut** : document d'analyse — **À TRAITER ULTÉRIEUREMENT**
> **Date de rédaction** : 2026-12-08
> **Auteur** : Hermes Agent
> **Contexte** : discussion utilisateur sur la numérotation atomique des factures
> **Documents liés** : `docs/PLAN_NUMEROTATION_FACTURES_ATOMIQUE.md`

---

## 1. Pourquoi ce document

En implémentant la numérotation atomique (réservation du numéro au moment de
la validation), un cas limite a été mis au jour : **que se passe-t-il quand
l'appel à la DGI échoue au moment où la vente est en cours d'émission ?**

La question a été laissée ouverte de côté à d'autre. Ce document fige :
- le **comportement actuel** (mesuré dans le code, pas supposé) ;
- les **scénarios** possibles et leurs conséquences ;
- les **propositions** de correction ;
- les **décisions à prendre** quand le sujet sera repris.

Aucune correction n'est implémentée à ce jour. Les numéros de ligne cités
ont été vérifiés le 2026-12-08 (ils referont foi à la reprise du sujet — à
revérifier si le code a bougé).

---

## 2. Le comportement actuel

### 2.1 Le flux nominal (tout va bien)

```
[Clic "Valider la facture"]
 ① Réservation du numéro       → 2026/00000065   (compteur = 65)
 ② POST /api/dgi               → ✅ réponse de l'autorité
 ③ POST /api/vente             → ✅ vente enregistrée
 ④ Ticket affiché, stock déduit
```

### 2.2 Le flux d'échec (ce qui se passe aujourd'hui)

```
[Clic "Valider la facture"]
 ① Réservation du numéro       → 2026/00000065   (compteur = 65)
 ② POST /api/dgi               → ❌ ÉCHEC
 ③ validateWithDGI()           → { success: false }
 ④ confirmSale()               → alert("Erreur DGI: …") puis RETURN
                                  → AUCUNE vente enregistrée
                                  → le stock n'est PAS déduit
                                  → 2026/00000065 consommé sans être émis
```

Code concerné :

| Emplacement | Rôle |
|-------------|------|
| `public/assets/js/app.js:1809` | réservation du numéro |
| `public/assets/js/app.js:2676` | `alert('Erreur DGI: …')` puis abandon |
| `public/assets/js/app.js:2681` | cas `codeDEFDGI === "Nul"` → abandon |
| `routes/api.php:700` | le proxy renvoie **503** si la DGI est injoignable |
| `routes/api.php:703` | message `'DGI inaccessible'` |

### 2.3 Le cas que le caissier peut reproduire seul

```
10:00:00  Clic "Valider"
          → réservation 2026/00000065
          → POST /api/dgi → ❌ timeout réseau (la connexion coupe)

10:00:05  Le caissier reclique "Valider" (le preview est resté ouvert,
          le panier est resté rempli)
          → validateWithDGI() utilise this.currentInvoiceNum, qui vaut
            TOUJOURS 2026/00000065 (la variable n'est pas remise à null)
          → POST /api/dgi → ✅ la connexion est revenue
          → l'autorité ENREGISTRE 2026/00000065
          → POST /api/vente → ✅ vente enregistrée avec le même numéro
```

**Dans ce cas, tout se passe bien.** Une seule facture DGI, une seule vente,
aucun trou. C'est un bénéfice direct de la réservation à la validation : le
re-clic réutilise le même numéro au lieu d'en réserver un nouveau.

⚠️ **Mais ce fonctionnement repose sur un détail fragile** : `validateWithDGI()`
réserve un numéro à chaque appel (ligne 1809, inconditionnel). Si la
fonction est appelée deux fois dans le même cycle de vente, **deux numéros
sont réservés** et la 2e tentative utilise un numéro différent. La
réservation doit devenir **idempotente** dans un cycle de vente.

---

## 3. Les deux scénarios à distinguer

C'est la distinction centrale, formulée par l'utilisateur :

> « le plus important c'est la DGI, tant qu'elle n'enregistre pas de son côté
> il n'y a pas souci, mais si elle valide et qu'on n'enregistre pas, ça c'est le
> souci »

| | **A — La DGI n'a rien enregistré** | **B — La DGI a enregistré** |
|---|---|---|
| Symptôme | 503, timeout, connexion coupée | la réponse est perdue (timeout *après* que l'OSAT a enregistré) |
| La DGI connaît la clé `2026/00000065` ? | ❌ non | ✅ **oui** |
| État chez le POS | rien | rien (la vente n'est pas enregistrée) |
| Gravité | faible | **élevée** : une facture fiscale existe, pas de trace comptable |
| Le rattrapage automatique peut-il la retrouver ? | sans objet | ❌ **non** — il ne cherche que dans `ventes`, or il n'y a aucune ligne |

### 3.1 Pourquoi le rattrapage automatique ne peut pas sauver le scénario B

Le projet dispose déjà de tout le dispositif de réconciliation :

| Brique | Fichier | Rôle |
|--------|---------|------|
| Callback OSAT | `app/controllers/DgiWebhookController.php` | OSAT pousse la résolution vers `POST /api/dgi/update` ; répond **202** si la vente n'existe pas encore |
| Relecture OSAT | `app/Services/DgiSyncService.php:432` (`rereadFromOsat`) | relit la facture via `GET /dgi/facture/` (`OSAT_FACTURE_URL`, ligne 48) |
| Synchronisation | `app/Services/DgiSyncService.php:625` (`syncSale`) | écrit les éléments de sécurité récupérés |
| Relève automatique | `scripts/sync_dgi_pending.php` | rejoue les ventes `pending` |
| Recherche par clé | `app/Services/DgiSyncService.php:168` (`findSaleByDgiKey`) | retrouve la vente par `dgi_invoice_number` |

**Mais tout ce dispositif est indexé sur `ventes.dgi_invoice_number`.** Il
rattrape les ventes *qui existent chez le POS* et dont la DGI a été validée
plus tard. Il ne peut **rien** faire d'une vente absente de `ventes` : il n'y
a aucune ligne à rattacher.

**Conséquence du scénario B** :
- l'autorité a la facture `2026/00000065` ;
- le POS n'a rien ;
- le rattrapage automatique ne peut pas la retrouver ;
- la prochaine vente prend `2026/00000066` ;
- `2026/00000065` reste **bloquée côté autorité**, définitivement.

C'est le **trou fiscal réel** — et c'est un trou **muet** : aucun journal, aucune
notification, aucun indicateur.

---

## 4. Le conflit retry automatique ↔ re-clic manuel

Question posée : *« quel délai pour le retry, pour qu'il n'entre pas en
collision avec le fait que le vendeur le fasse seul (recommence l'opération) ? »*

### 4.1 Le conflit, chiffré

```
10:00:00  Clic "Valider"
          → réservation 2026/00000065
          → POST /api/dgi → ❌ timeout réseau

10:00:02  RETRY AUTOMATIQUE (délai = 2 s) avec le MÊME numéro
          → la connexion est revenue
          → la DGI ENREGISTRE 2026/00000065 ✅

10:00:05  Le caissier reclique "Valider" (il ne sait rien du retry)
          → POST /api/dgi avec 2026/00000065
          → la DGI répond : codeDEFDGI = "Nul"   ← clé déjà utilisée
          → app.js:2681 → alert(…) puis RETURN
          → la vente N'EST PAS enregistrée ❌
```

**Résultat** : la DGI a la facture, le POS n'a rien. On retombe dans le
scénario B — **causé par le retry lui-même**.

### 4.2 Ce que confirme le code

`app.js:2681` traite `codeDEFDGI === "Nul"` comme un échec et abandonne.
C'est la preuve que **la DGI rejette un doublon de clé**. Le retry
automatique et le re-clic manuel sont deux appels identiques, et le second
est traité comme une tentative de doublon.

### 4.3 La conclusion

> **Un délai de retry ne peut pas être calé sur le comportement humain du
> caissier.** Si on retente automatiquement à 30 s « pour laisser le temps au
> caissier de recliquer », on ouvre une fenêtre où les deux se disputent la
> même clé.

La bonne propriété n'est pas « un bon délai » mais **« un mécanisme
idempotent »** : que le retry parte à 2 s ou que le caissier reclique à
30 s, le résultat doit être identique — une facture DGI, une vente
enregistrée.

---

## 5. Propositions

### Proposition 1 — Interroger la DGI avant d'émettre (idempotence)

Le projet dispose déjà de l'endpoint nécessaire : `GET
https://osat-energie.com/dgi/facture/` (`DgiSyncService::OSAT_FACTURE_URL`,
ligne 48), déjà utilisé par `rereadFromOsat()` et par `/api/service-bill`.

```
avant d'émettre (ou de réémettre) une clé N :
  1. GET /dgi/facture/?invoice_number=N  → la facture existe-t-elle ?
  2. si OUI  → récupérer ses éléments de sécurité, enregistrer la vente  ✅
  3. si NON  → POST /api/dgi avec N                                        ✅
```

**Bénéfice** : plus jamais de `codeDEFDGI = "Nul"`. Le re-clic du caissier
devient idempotent, et le délai du retry devient **non pertinent** — c'est la
propriété recherchée.

### Proposition 2 — Traiter `"Nul"` comme « déjà émise »

`app.js:2681` abandonne sur `codeDEFDGI === "Nul"`. Or cette valeur signifie
exactement l'inverse de « échec » : **la facture existe déjà**. Le traitement
correct est :

- relire l'état de la facture auprès de l'OSAT (proposition 1) ;
- enregistrer la vente avec les éléments récupérés ;
- ne jamais atteindre ce cas en production si la proposition 1 est en place.

### Proposition 3 — Enregistrer la vente dès que la DGI a répondu

Dès que l'appel DGI renvoie une réponse (même un fallback « non assujettie »,
même une erreur métier), faire le `POST /api/vente` **avec** le numéro
réservé et la clé DGI figée. La vente existe alors, le statut passe à
`pending`, et le rattrapage automatique peut la réconcilier.

**C'est la seule proposition qui rend le scénario B récupérable** : sans
l'enregistrement, il n'y a rien à rattacher.

### Proposition 4 — Distinguer « l'autorité n'a rien vu » de « l'autorité a validé »

Le proxy DGI renvoie **503** (`routes/api.php:700`) quand `curl_exec` échoue
ou que la réponse est vide. C'est le seul signal fiable disponible côté
client.

| Situation | Signal | Action |
|-----------|--------|--------|
| 503 / timeout / réponse vide | l'autorité **n'a rien vu** | réessayer avec le **même** numéro ; si ça rate, **refuser la vente** (aucun dégât : rien n'existe côté autorité) |
| l'OSAT a répondu | l'autorité **a vu** la demande | **enregistrer la vente** (proposition 3) → statut `pending` → réconciliation |

### Proposition 5 — Rendre la réservation idempotente dans le cycle de vente

`validateWithDGI()` réserve un numéro à chaque appel (`app.js:1809`,
inconditionnel). Il faut **un seul numéro par vente**, réutilisé par le
retry automatique et par le re-clic manuel.

### Proposition 6 — Corriger le fallback `dgi_invoice_number`

`app.js:2746` :
```js
dgi_invoice_number: dgiResponse.data?.invoice_number || this.currentInvoiceNum || null
```

Si la DGI a enregistré la facture sous une clé **différente** de celle
envoyée (réécriture de l'autorité, ancien front…), on stocke quand même
`this.currentInvoiceNum`. Résultat : `ventes.dgi_invoice_number` ne
correspond pas à ce que l'autorité connaît → **la facture devient
intradouvable** au moment du rattrapage.

**Correctif** : si la DGI renvoie un `invoice_number`, c'est **lui** qui fait
foi ; sinon on ne met rien et le rattrapage se fera par `numero_facture`.

### Proposition 7 — Rendre l'anomalie visible

Les ventes non résolues sont aujourd'hui **invisibles**. Il faut :
- lister les ventes `pending` anciennes dans `scripts/audit_facture_numbers.php` ;
- notifier les admins (`notifySuperAdmins` existe déjà dans `Controller`) ;
- journaliser côté serveur (`error_log`) les échecs DGI — aujourd'hui, un
  échec DGI ne laisse **aucune trace** (tout passe par un `alert()` navigateur).

---

## 6. Décisions à prendre (à la reprise du sujet)

| # | Question | Options | Impact |
|---|----------|---------|--------|
| **D1** | Quand la DGI est totalement injoignable après les tentatives, on fait quoi ? | **(a)** on refuse la vente — le client ne paie pas, rien n'est créé ; **(b)** on enregistre en `pending` — le client paie, une facture non fiscalisée existe | (a) est fiscalement le plus sûr mais **stoppe la caisse** pendant la panne ; (b) préserve le chiffre d'affaires mais crée des factures non fiscalisées |
| **D2** | Retry automatique, ou re-clic manuel du caissier seulement ? | (a) re-clic seul (plus simple, ~1 jour) ; (b) re-clic + retry automatique (nécessite l'interrogation préalable, ~2 jours) | (b) améliore l'expérience mais ajoute une fenêtre de concurrence — **inoffensive si la proposition 1 est en place** |
| **D3** | Délai du retry (si D2 = b) | court (2 s / 5 s, backoff) — **non critique** dès que la proposition 1 est appliquée | aucun, si idempotent |
| **D4** | Qui tranche les factures `pending` anciennes ? | alerte admins automatique, ou traitement manuel dans `/historique` | sans décision, les `pending` s'accumulent en silence |

---

## 7. Ce qu'il ne faut PAS faire

- ❌ **Ne pas mettre de délai de retry calé sur le comportement du caissier**
  (30 s « pour qu'il ait le temps de recliquer ») : ça ouvre la fenêtre du
  conflit du §4.1.
- ❌ **Ne pas libérer un numéro** quand la vente est abandonnée : il pourrait
  être en cours d'usage côté DGI. Un trou est préférable à un doublon.
- ❌ **Ne pas traiter `codeDEFDGI === "Nul"` comme un échec** : c'est le
  signe que la facture existe déjà.
- ❌ **Ne pas faire confiance au fallback `dgi_invoice_number`** : seule la clé
  renvoyée par l'autorité fait foi.
- ❌ **Ne pas ajouter un timeout plus long côté proxy** pour « éviter les
  échecs » : un timeout plus long retarde l'échec, il ne le supprime pas.
- ❌ **Ne pas rendre expirables les réservations** : une expiration
  automatique peut libérer un numéro en cours d'usage → doublon, pire que le
  trou.

---

## 8. Ordre d'exécution proposé (si le sujet est repris)

| Étape | Contenu | Fichiers | Effort |
|-------|---------|----------|--------|
| 1 | Corriger le fallback `dgi_invoice_number` (bug) | `public/assets/js/app.js` | ~15 min |
| 2 | Rendre la réservation idempotente dans le cycle de vente (bug) | `public/assets/js/app.js`, `public/assets/js/recharges.js`, `public/assets/js/hotel-facturation.js` | ~1 h |
| 3 | Journaliser les échecs DGI + notifier les admins | `public/assets/js/app.js`, `app/controllers/Controller.php` | ~2 h |
| 4 | Interrogation de l'état DGI avant émission (proposition 1) | `app/Services/DgiSyncService.php`, `public/assets/js/app.js` | ~1 jour |
| 5 | Traiter `"Nul"` comme « déjà émise » (proposition 2) | `public/assets/js/app.js` | ~2 h |
| 6 | Enregistrer la vente quand la DGI a répondu (proposition 3) | `public/assets/js/app.js` | ~1 jour |
| 7 | Retry automatique (si D2 = b) | `public/assets/js/app.js` | ~3 h |
| 8 | Audit des `pending` anciennes + alerte | `scripts/audit_facture_numbers.php` | ~3 h |

**Total estimé** : ~4 à 5 jours de développement, hors recette.

Les étapes 1 et 2 sont des **corrections de bugs** (elles n'ouvrent aucune
question de politique métier) ; les étapes 4 à 7 dépendent de D1 et D2.

---

## 9. Références

- `docs/PLAN_NUMEROTATION_FACTURES_ATOMIQUE.md` — la numérotation atomique
  (le présent document en est le complément).
- `docs/FONCTION_CALLBACK_DGI_OSAT.md` — le callback OSAT et la règle
  « renvoyer `invoice_number` **telle quelle** » (un numéro reformaté → 404).
- `app/Services/DgiSyncService.php` — le mécanisme de réconciliation
  (statuts `synced` / `pending` / `not_applicable`).
- `app/Services/DgiAmountsService.php:75` — la liste des éléments de sécurité
  (`codeDEFDGI`, `counters`, `nim`, `qrCode`, `dateDGI`) : leur absence
  signale le fallback « non assujettie » de l'OSAT.
- `scripts/sync_dgi_pending.php` — la relève automatique des ventes en
  attente (à planifier en cron, toutes les 10 minutes).
