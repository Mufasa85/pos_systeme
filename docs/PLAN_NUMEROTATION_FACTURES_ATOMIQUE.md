# Plan d'implémentation — Numérotation atomique des factures

> **Statut** : plan validé, implémentation en cours
> **Date** : 2026-12-08
> **Auteur** : Hermes Agent
> **Référence** : diagnostic reproduit le 2026-12-08 (base `pos_systeme_test`, MySQL 9.1.0)

---

## 1. Le problème, mesuré

### 1.1 Symptôme

Deux caisses qui ouvrent une prévisualisation en même temps obtiennent le
**même numéro de facture**. Le second `INSERT` est refusé par MySQL
(`1062 Duplicate entry`), donc `POST /api/vente` renvoie un **500** — après
encaissement et après appel à la DGI. La vente est perdue.

### 1.2 La cause

`SaleController::genererNumeroFacture()` (app/controllers/SaleController.php:98)
calcule le prochain numéro par **lecture** :

```sql
SELECT COALESCE(MAX(CAST(SUBSTRING(numero_facture, 6) AS UNSIGNED)), 0) AS max_seq
  FROM ventes WHERE numero_facture LIKE 'AAAA/%'
```

Un `MAX()` n'est **pas une réservation**. Le code le documente lui-même
(lignes 87-92) : « ce numéro n'est PAS réservé : deux caisses qui demandent
un numéro au même instant peuvent obtenir la même valeur ».

### 1.3 Reproduction (mesurée, pas déduite)

Script de reproduction sur `pos_systeme_test`, 8 processus PHP concurrents
chacun appelant `genererNumeroFacture('2088')` :

```
=== 1. DEUX APPELS SANS INSERT ENTRE LES DEUX ===
  caisse 1 -> 2088/00000001
  caisse 2 -> 2088/00000001
  => DOUBLON CONFIRMÉ

=== 2. 8 PROCESSUS CONCURRENTS (vrai simultanéité) ===
  numéros obtenus : 2088/00000001 x8
  distincts : 1 / 8
  => COURSE CONFIRMÉE : 7 doublon(s)

=== 3. INSERT DE 2 VENTES AVEC LE MÊME NUMÉRO ===
  insert 1 : OK
  insert 2 : REFUSÉ par MySQL → SQLSTATE[23000]: 1062 Duplicate entry
```

**Ce n'est pas un cas rare : c'est le cas normal.** Toute vente qui passe
par la prévisualisation (donc toutes) est exposée.

### 1.4 Les deux aggravants

| # | Problème | Preuve |
|---|----------|--------|
| A | La clé DGI peut diverger du numéro en base | Le front envoie à OSAT le numéro reçu de `next-invoice` ; `SaleController::create` (ligne 346) **régénère** le sien. Les deux peuvent différer → facture introuvable côté DGI. Documenté en `HotelFactureController.php:1126-1130`. |
| B | Le numéro est demandé 2 à 3 fois par vente | `app.js:2193` (preview), `app.js:2353` (modal paiement), `app.js:1655` (DGI), `hotel-facturation.js:1455` + `:1565`, `recharges.js:1195` + `:443`. → 3 chances de collision par vente, et des trous. |
| C | La preview réservait un numéro définitif | Chaque preview abandonnée consommait un numéro → trou dans la séquence (mesuré : 6,2 % de la séquence). **Corrigé le 2026-12-08** : l'aperçu ne réserve plus (§2.3). |

### 1.5 État des données au moment du diagnostic

| Base | `ventes` | Doublons `numero_facture` | Doublons `dgi_invoice_number` | Divergence DB/DGI |
|------|----------|---------------------------|------------------------------|-------------------|
| `pos_system` (live) | 55 | 0 | 0 | 0 |
| `pos_systeme_test` | 200 | 0 | 0 | 0 |

⇒ **Les données ne sont pas corrompues.** Le doublon est *refusé* à l'INSERT,
pas *accepté*. Le risque est la **perte de ventes**, pas la duplication
silencieuse. C'est une bonne nouvelle : aucune reprise de données n'est
nécessaire.

---

## 2. La solution

> **Principe** : le numéro est **réservé** au moment où on le réclame, et la
> clé réservée est **la seule qui existe** — base = DGI = ticket imprimé.

### 2.1 Table de compteurs

`facture_sequences (annee, derniere_seq)` — une ligne par année. C'est la
source de vérité du compteur, **écrite** et non recalculée.

### 2.2 Attribution atomique

```sql
UPDATE facture_sequences
   SET derniere_seq = LAST_INSERT_ID(derniere_seq + 1)
 WHERE annee = ?
```

L'`UPDATE` prend un verrou de ligne sur la PK : deux caisses concurrentes
sont **sérialisées** par MySQL. `LAST_INSERT_ID(expr)` renvoie la valeur
attribuée dans la connexion — c'est l'idiome standard pour récupérer une
valeur générée par un `UPDATE`.

**Validé par la mesure** (10 processus concurrents sur la table de test) :

```
obtenus  : 0, 1, 2, 3, 4, 5, 6, 7, 8, 9
distincts : 10 / 10
=> ATOMICITE CONFIRMEE (aucun doublon)
```

Année inconnue → `INSERT` avec un plancher calculé depuis
`MAX(ventes)` + `MAX(ventes_archive)` (une seule fois par année).

### 2.3 Deux étapes : APERÇU puis RÉSERVATION

> ⚠️ **Correction du 2026-12-08, suite au retour utilisateur.**
> La première version réservait le numéro à l'OUVERTURE DE LA PREVIEW.
> Conséquence mesurée : chaque preview abandonnée (fermée sans valider)
> consommait un numéro définitif → **TROU dans la séquence**. Mesuré sur la
> base live : 4 trous sur 65 numéros (6,2 %) pour 61 factures émises.
>
> La DGI **ne contrôle pas** la continuité de la séquence (confirmé par
> l'utilisateur) : un trou n'a donc aucune incidence fiscale. Mais une
> numérotation trouée est illisible et fausse dans les contrôles.
>
> **La correction : la réservation se fait à la VALIDATION, pas à la
> preview.**

| Étape | Route | Consomme la séquence ? | Usage |
|-------|-------|------------------------|-------|
| **Aperçu** | `GET /api/vente/invoice-preview` | **NON** | Afficher un numéro dans la preview |
| **Réservation** | `GET /api/vente/next-invoice` | **OUI** | Numéro définitif, au moment de la validation |

**Pourquoi la réservation doit précéder l'appel DGI** (et pas être
remplacée par un simple calcul) : la clé `invoice_number` est celle que
l'OSAT mémorise. Deux caisses simultanées qui partiraient vers la DGI avec
la **même** clé créeraient deux factures introuvables. La réservation
atomique les sérialise. C'est le point non négociable.

**Pourquoi l'aperçu peut être non réservé** : il ne part jamais à
l'autorité et n'est jamais enregistré en base. Il ne sert qu'à l'affichage.

Preuve (mesurée) :

```
3 aperçus + 1 vente
  compteur après 3 aperçus    : 0   → les aperçus ne consomment RIEN
  compteur après validation   : 1   → exactement 1 numéro consommé
  BILAN : 1 numéro consommé, 1 facture émise, 0 TROU
```

### 2.4 Une seule identité de facture

Le numéro réservé est transporté jusqu'à `POST /api/vente` et **écrit tel
quel**. Le serveur ne le régénère plus. Conséquence : `ventes.numero_facture`
et `ventes.dgi_invoice_number` sont **identiques par construction**.

---

## 3. Ordre d'exécution

| Lot | Contenu | Fichiers | Dépend de |
|-----|---------|----------|-----------|
| **1** | Table + modèle d'attribution | `migrations/2026_12_08_facture_sequences.sql`, `app/Models/FactureSequence.php` | — |
| **2** | Réservation + identité unique | `app/controllers/SaleController.php`, `app/controllers/HotelFactureController.php`, `public/assets/js/app.js`, `public/assets/js/recharges.js`, `public/assets/js/hotel-facturation.js` | Lot 1 |
| **3** | Audit + garde-fou UNIQUE | `migrations/2026_12_08_facture_sequences.sql` (index UNIQUE), `scripts/audit_facture_numbers.php` | Lot 1 |
| **4** | Preuve | `tests/Integration/InvoiceNumberingTest.php`, `tests/Integration/InvoiceNumberConcurrencyTest.php` | Lots 1-3 |

---

## 4. Lot 1 — la table de compteurs

### 4.1 Migration

`migrations/2026_12_08_facture_sequences.sql`

1. **CREATE TABLE `facture_sequences`** (gardé par `information_schema.tables`)
   - `annee SMALLINT UNSIGNED NOT NULL` — PK
   - `derniere_seq INT UNSIGNED NOT NULL DEFAULT 0` — dernier numéro attribué
   - `updated_at DATETIME` — horodatage de la dernière attribution

2. **Backfill** depuis `ventes` + `ventes_archive` :
   `INSERT … SELECT … ON DUPLICATE KEY UPDATE derniere_seq = GREATEST(derniere_seq, VALUES(derniere_seq))`
   → **rejouable** sans jamais doubler la valeur.

3. **Index UNIQUE `dgi_invoice_number`** sur `ventes` et `ventes_archive`
   (gardé par `information_schema.statistics`). C'est la clé que l'autorité
   fiscale retient : elle doit être unique par construction.

### 4.2 Modèle

`app/Models/FactureSequence.php`

```php
public function reserver(?string $annee = null): string   // numéro attribué
public function valider(?string $numero): bool             // format + année + libre
public function synchroniser(string $numero): void         // aligne le compteur
public function maxSequence(string $annee): int            // MAX réel (ventes + archive)
```

---

## 5. Lot 2 — réserver au lieu de deviner

### 5.1 Backend

| Emplacement | Avant | Après |
|-------------|-------|-------|
| `SaleController::genererNumeroFacture()` | `MAX()+1` (lecture) | **réservation** atomique |
| `SaleController::create()` | `genererNumeroFacture()` (régénère) | `resoudreNumeroFacture($data)` |
| `HotelFactureController::store()` | `generateNumeroFacture()` (régénère) | idem |

**Ordre de priorité dans `resoudreNumeroFacture()`** :

1. `dgi_data.dgi_invoice_number` — la clé que **l'autorité** a mémorisée
   (source de vérité absolue) ;
2. `numero_facture` du payload — le numéro que le client a réservé ;
3. **réservation** d'un nouveau numéro (client ancien, ou recharges sans DGI).

Un numéro fourni par le client n'est accepté que s'il est **valide** :
format `AAAA/xxxxxxxx`, année courante, et **inexistant** en base
(`ventes` **et** `ventes_archive`). Un numéro arbitraire est refusé.

### 5.2 Front

Un numéro réservé **par cycle de vente**, mis en cache par flux.

| Fichier | Flux | Écran |
|---------|------|-------|
| `public/assets/js/app.js` | `caisse` | preview / calculatrice / DGI |
| `public/assets/js/recharges.js` | `recharges` | preview recharge |
| `public/assets/js/hotel-facturation.js` | `hotel` | preview + émission hôtel |

Le cache est indexé par flux : une recharge ouverte en parallèle de la
caisse ne vole pas son numéro.

`POST /api/vente` et `POST /api/hotel/factures` transportent désormais le
numéro dans le payload (`numero_facture`).

---

## 6. Lot 3 — audit et garde-fou

### 6.1 `scripts/audit_facture_numbers.php`

Lecture seule. Sortie :

- doublons `numero_facture` et `dgi_invoice_number` ;
- lignes où `numero_facture <> dgi_invoice_number` (divergence) ;
- **trous** : numéros attribués mais jamais émis ;
- compteur `facture_sequences` vs maximum réellement émis (désynchronisation) ;
- factures orphelines (clé DGI absente).

### 6.2 Index UNIQUE

`UNIQUE (dgi_invoice_number)` — transforme un doublon silencieux en erreur
explicite **avant** l'envoi à l'autorité.

---

## 7. Lot 4 — la preuve

| Test | Ce qu'il prouve |
|------|------------------|
| `InvoiceNumberingTest` (adapté) | Le contrat « 8 chiffres, annuel, archive comptée » tient toujours. |
| `InvoiceNumberConcurrencyTest` | N processus concurrents → N numéros **distincts**. |
| Test d'égalité | `numero_facture === dgi_invoice_number` sur 100 % des lignes. |
| Test de validation | Un numéro arbitraire, d'une autre année, ou déjà pris est **refusé**. |

---

## 8. Critères d'acceptation

- [ ] `php scripts/audit_facture_numbers.php` ne signale **aucun** doublon.
- [ ] 20 processus concurrents → 20 numéros distincts (mesuré, pas supposé).
- [ ] `ventes.numero_facture === ventes.dgi_invoice_number` sur toutes les lignes.
- [ ] Le format reste `AAAA/xxxxxxxx` (8 chiffres) — le `InvoiceNumberingTest` existant passe.
- [ ] Le compteur repart à 1 au 1er janvier **sans intervention**.
- [ ] Après archivage (3 mois), le compteur ne repart **pas** à 1.
- [ ] La migration est **rejouable** (appliquée 2 fois, même résultat).
- [ ] Un client qui n'envoie pas de numéro continue de fonctionner (fallback).

---

## 9. Risques

| Risque | Probabilité | Impact | Parade |
|--------|-------------|--------|---------|
| Un numéro est réservé mais jamais émis → **trou** dans la séquence | **Certaine** | Moyen | Le trou est tracé par le script d'audit ; un numéro non émis n'est pas une facture et ne peut pas être réutilisé (il serait déclaré à l'autorité). |
| Un ancien client envoie un numéro arbitraire | Faible | Élevé | Validation stricte (format + année + inexistence) avant tout usage. |
| Le client mobile Android n'envoie pas `numero_facture` | **Certaine** | Aucun | Fallback : le serveur réserve un numéro. Le contrat est rétrocompatible. |
| Le cache front garde un numéro après abandon | Certaine | Faible | `clearCart()` libère le cache ; le numéro est consommé (trou, pas doublon). |
| L'UNIQUE `dgi_invoice_number` refuse une insertion légitime | Très faible | Moyen | Vérifié en base : 0 doublon, 0 `NULL`, 0 chaîne vide sur les bases `pos_system` et `pos_systeme_test`. |

---

## 10. Décisions prises (et leur conséquence)

| # | Décision | Conséquence |
|---|----------|-------------|
| 1 | **Réservation ferme, pas d'expiration automatique** | Aucun risque de doublon par course avec un timeout DGI (30 s). |
| 2 | **Aperçu non réservé, réservation à la validation** | Une preview abandonnée ne consomme RIEN → pas de trou. La réservation reste atomique et précède l'appel DGI. |
| 3 | **Identité unique : base = DGI = ticket** | `POST /api/vente` accepte un numéro ; le serveur ne le régénère plus. Le client mobile continue de fonctionner sans l'envoyer (fallback). |
| 4 | **La DGI ne contrôle pas la continuité** (confirmé par l'utilisateur) | Un trou n'a aucune incidence fiscale. La continuité est donc un confort de lecture, pas une obligation — mais elle est atteinte par la décision n°2. |
| 5 | **`BillPaymentController` hors périmètre** | Il utilise un compteur séparé au format `FAC-000001`, sans UNIQUE, et **n'est plus routé** (aucune route ne l'appelle). À supprimer dans un lot de nettoyage. |

---

## 11. Ce qu'il ne faut **PAS** faire

- ❌ Ne pas mettre un `sleep()` ou un verrou applicatif (`flock`) : l'atomicité
  doit venir de la base, pas du code PHP.
- ❌ Ne pas recalculer `MAX()` à chaque attribution : c'est une lecture, c'est
  exactement le bug d'origine. La table est la source de vérité.
- ❌ Ne pas rendre expirables les réservations : une expiration automatique
  peut libérer un numéro en cours d'usage → doublon, pire que le trou.
- ❌ Ne pas `DROP TABLE` sur `facture_sequences` dans une migration de
  correction : la table contient l'état du compteur fiscal.
- ❌ Ne pas committer : le commit est manuel (cf. règles du projet).

---

## 12. Effort estimé

| Lot | Durée |
|-----|-------|
| Lot 1 — migration + modèle | ~3 jours |
| Lot 2 — backend + front | ~8 jours |
| Lot 3 — audit + UNIQUE | ~3 jours |
| Lot 4 — tests + recette | ~5 jours |
| Déploiement + observation | ~1 mois |
| **Total** | **~1,5 mois calendaires** |
