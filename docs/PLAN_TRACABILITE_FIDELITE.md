# PLAN — Traçabilité des points de fidélité

> **Projet** : `sys-pos/pos_systeme` (POS + PMS) · **Date** : 2026-12-09
> **Statut** : plan validé → **implémentation**
> **Priorité absolute** : retracez **quel vendeur a encaissé quels points pour quel client**.

---

## 1. État mesuré (base réelle)

| Mesure | Valeur |
|---|---|
| Mouvements dans le ledger | **29** (21 gains, 8 utilisations) |
| Comptes fidélité | 1 |
| `user_id` renseigné | **29/29** ✅ |
| `shop_id` renseigné | **29/29** ✅ |
| `vente_id` renseigné | **29/29** ✅ |
| `created_at` renseigné | **29/29** ✅ |

Répartition réelle par vendeur :

| Vendeur | Rôle | Mouvements | Points |
|---|---|---|---|
| cesar | admin | 26 | +6 000 |
| mufasa | super_admin | 3 | +139 |

**Conclusion : la donnée de traçabilité EXISTE DÉJÀ.** Le trou n'est pas dans l'écriture,
il est dans la **lecture** :

- `Fidelite::getMouvements()` (`app/models/Fidelite.php:424`) joint `shops` mais **pas**
  `utilisateurs` → le vendeur n'est jamais retourné ;
- la table de la modale `/fidelite` (`app/views/fidelite.php:126-134`) a 7 colonnes
  (Date, Type, Points, Solde après, Valeur, Magasin, Motif) — **pas de vendeur, pas de
  n° de facture** ;
- **aucun rapport** de traçabilité n'existe (les rapports DGI X/Z ne parlent pas de fidélité).

---

## 2. Le piège : deux références qui s'effacent

`fidelite_mouvements` référence deux entités par **clé étrangère**, pas par le fait :

| Référence | FK | Conséquence |
|---|---|---|
| `user_id` | `ON DELETE SET NULL` | **supprimer un vendeur efface son nom** de l'historique |
| `vente_id` | `ON DELETE SET NULL` | **archiver une vente efface le n° de facture** (`scripts/archive_data.php:93` supprime les ventes > 3 mois) |

Une traçabilité doit survivre à ces deux événements. D'où la décision **D1** : figer le
contexte dans le mouvement.

---

## 3. Architecture

### Lot 1 — Exposer le vendeur (lecture)

| Fichier | Action |
|---|---|
| `app/models/Fidelite.php` (`getMouvements`) | `LEFT JOIN utilisateurs` + `COALESCE(u.nom_complet, DELETED_LABEL)` ; ajouter `vendeur_nom`, `vendeur_code` |
| `app/views/fidelite.php` | 2 colonnes dans la modale : **Vendeur**, **N° facture** |

Aucune migration. Réversible.

### Lot 2 — Figer le contexte (d durability)

Migration `migrations/2026_12_09_fidelite_tracabilite.sql` — 3 colonnes sur
`fidelite_mouvements`, idempotentes (`information_schema` + `PREPARE/EXECUTE`, modèle
`migrations/2026_12_05_fidelite.sql:189-244`) :

| Colonne | Contenu | Survit à |
|---|---|---|
| `vendeur_nom` | nom complet au moment du mouvement | la suppression du vendeur |
| `vendeur_code` | code agent (matricule) | l'homonymie |
| `numero_facture` | n° de facture au moment du mouvement | l'archivage de la vente |

Écriture : `Fidelite::ajouterMouvement()` **complète** ces colonnes si elles manquent
(source : `$_SESSION` + la vente). Les 3 points d'écriture de `SaleController` ne
changent pas → pas de risque de régression.

Backfill : les 29 mouvements existants sont complétés depuis `utilisateurs` / `ventes`
(JOIN, dans la migration).

### Lot 3 — Le rapport de traçabilité (le livrable)

**Onglet « Traçabilité » dans `/fidelite`** (décision D2 : pas de nouvelle page, pas de
nouvelle politique de page).

API : `GET /api/fidelite/tracabilite` (lecture) + `GET /api/fidelite/tracabilite/export`
(CSV, décision D3).

4 filtres : **vendeur**, **boutique**, **période**, **type de mouvement**.

3 vues :

1. **Par vendeur** — points gagnés / utilisés, valeur en Fc, nb de tickets, solde net,
   remise moyenne. C'est la **performance** du vendeur.
2. **Chronologique** — date, vendeur, boutique, **client**, points, n° facture, motif.
   C'est la **traçabilité** demandée.
3. **Par client** — qui a fait quoi, dans quel magasin.

### Lot 4 — Garde-fou anti-fraude

Indicateurs en tête du rapport (décision D4 : constatation d'abord, alertes plus tard) :

| Indicateur | Ce qu'il signale |
|---|---|
| points gagnés vs points utilisés par vendeur | un vendeur qui distribue massivement pour accumuler |
| remise moyenne par ticket | une remise anormale |
| taux d'utilisation par boutique | une boutique qui utilise les points d'une autre |

---

## 4. Ce qu'il ne faut PAS faire

- ❌ **Pas de nouvelle table** : le ledger existe, il est append-only, il est déjà correct.
- ❌ **Pas de trigger ni d'ajustement manuel** : le type `ajustement` existe dans l'enum
  mais rien ne l'écrit — c'est une autre feature.
- ❌ **Ne pas modifier le calcul des points** : la traçabilité observe, elle ne change rien.
- ❌ **Ne pas exposer les mouvements à un caissier** : la page `/fidelite` reste
  administrateur (le solde est un passif commercial).

---

## 5. Critères d'acceptation

1. Le rapport « Par vendeur » liste chaque vendeur avec ses points gagnés, utilisés et sa
   valeur en Fc.
2. Le rapport « Chronologique » affiche pour **chaque mouvement** : la date, le
   **vendeur**, la **boutique**, le **client**, les points et le **n° de facture**.
3. Le filtre « vendeur » restreint bien la liste à ce vendeur.
4. Le filtre « période » filtre sur `created_at` (la date du mouvement).
5. Un mouvement dont le vendeur a été supprimé affiche le libellé `DELETED_LABEL`, pas
   une ligne vide.
6. Un mouvement dont la vente a été archivée affiche toujours son n° de facture (colonne
   figée).
7. L'export CSV contient les mêmes colonnes que le rapport à l'écran.
8. `vendor/bin/phpunit` et `node --test tests/js/*.test.js` passent.

---

## 6. Charge

| Lot | Contenu | Charge |
|---|---|---|
| 1 | Join + colonnes | 0,5 soirée |
| 2 | Migration + figage + backfill | 1 soirée |
| 3 | Onglet + API + 3 vues + CSV | 2 soirées |
| 4 | Indicateurs | 0,5 soirée |

**≈ 1 semaine et demie calendaires**, en soirées/week-end. Migration à appliquer par toi.
