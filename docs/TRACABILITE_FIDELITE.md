# Traçabilité des points de fidélité

> **Projet** : `sys-pos/pos_systeme` (POS + PMS) · **Date** : 2026-12-09
> **Référence** : `docs/PLAN_TRACABILITE_FIDELITE.md`
> **Objectif** : savoir **quel vendeur a encaissé quels points de fidélité pour quel client**.

---

## 1. Ce que la feature apporte

Un onglet **« Traçabilité »** dans la page `/fidelite`, avec 3 vues et 4 filtres :

| Vue | Ce qu'elle répond |
|---|---|
| **Chronologique** | *Quel vendeur a encaissé quels points pour quel client, quand, sur quelle facture* — ligne par ligne |
| **Par vendeur** | La performance de chaque vendeur : points gagnés / utilisés, valeur en Fc, nombre de tickets, clients touchés |
| **Par client** | Qui a fait quoi, pour quel client, dans quelles boutiques |

Filtres : **vendeur**, **boutique**, **période**, **type de mouvement**. Export **CSV** aux mêmes colonnes que l'écran.

La modale « Historique » d'un client a aussi gagné les colonnes **Vendeur** et **N° facture**.

---

## 2. Le point technique : figer le contexte

La trace existait déjà dans les données (`fidelite_mouvements` porte `user_id`,
`shop_id`, `vente_id`, `created_at` — 29/29 renseignés). Mais ces trois-là sont des
**références**, pas des faits :

| Référence | FK | Ce qui l'efface |
|---|---|---|
| `user_id` | `ON DELETE SET NULL` | supprimer un vendeur (caissier qui part) |
| `vente_id` | `ON DELETE SET NULL` | archiver une vente (`scripts/archive_data.php` supprime les ventes > 3 mois) |

Donc la feature **fige** le contexte dans le mouvement :

| Colonne | Contenu | Survit à |
|---|---|---|
| `vendeur_nom` | nom complet au moment du mouvement | la suppression du vendeur |
| `vendeur_code` | code agent (identifiant stable) | l'homonymie |
| `numero_facture` | n° de facture au moment du mouvement | l'archivage de la vente |

Le fige est fait dans **`Fidelite::ajouterMouvement()`** — un seul endroit, donc les
3 points d'écriture de `SaleController` (gain, utilisation, annulation) n'ont pas
changé et il n'y a pas de risque de régression.

---

## 3. Fichiers

### Créés

| Fichier | Rôle |
|---|---|
| `migrations/2026_12_09_fidelite_tracabilite.sql` | 3 colonnes + backfill + index (idempotent) |
| `tests/Integration/FideliteTracabiliteTest.php` | 7 tests : fige, trio, filtres, durabilité |
| `scripts/verify_tracabilite_fidelite.php` | vérification complète sur une base de scratch |
| `scripts/build_scratch_db.php` | construit une base scratch pour tester une migration |
| `docs/PLAN_TRACABILITE_FIDELITE.md` | le plan de conception |

### Modifiés

| Fichier | Rôle |
|---|---|
| `app/models/Fidelite.php` | joint `utilisateurs` + `ventes` ; fige du contexte ; 6 méthodes de traçabilité |
| `app/controllers/FideliteController.php` | `GET /api/fidelite/tracabilite` + `/export` (CSV) |
| `app/views/fidelite.php` | onglet, filtres, 3 vues, export |
| `routes/api.php` | 2 routes |

---

## 4. API

```
GET /api/fidelite/tracabilite?vue=chronologique|vendeur|client
                          &vendeur=&boutique=&du=&au=&type=
                          &limit=&offset=
GET /api/fidelite/tracabilite/export?...   (CSV, même filtres)
```

Accès **administrateur** : le solde de fidélité est un passif commercial, un caissier
n'a pas à voir la performance des autres vendeurs.

---

## 5. Ce qui a été vérifié

| Vérification | Résultat |
|---|---|
| Migration appliquée 2× sur une base scratch (idempotence) | OK, 22 statements × 2 |
| Backfill des 29 mouvements (3 colonnes) | 29/29 |
| Migration appliquée en production (`pos_system`) + base de test | OK |
| `vendor/bin/phpunit` | **604 tests, 0 échec** (2 skipped préexistants) |
| `node --test tests/js/*.test.js` | 25 tests, 0 échec |
| `scripts/verify_tracabilite_fidelite.php` | 16 vérifications, toutes vertes |
| API réelle (session admin créée puis supprimée) | vue chronologique / par vendeur / par client, 4 filtres, export CSV |
| Garde : un caissier sur `/api/fidelite/tracabilite` | **403** |
| Export CSV | BOM UTF-8 + `;` → s'ouvre dans Excel |

Exemple de ligne retournée par l'API :

```
2026-12-08 18:20:55 | cesar | cesar | SuperMarché | 1000 pts | 2026/00000070
```

---

## 6. Points de vigilance

- **Le filtre vendeur porte sur le nom FIGÉ**, pas sur `user_id` : il continue de
  fonctionner après la suppression d'un vendeur. C'est testé explicitement.
- **La liste des vendeurs est dédupliquée sur le nom** : deux homonymes seraient
  confondus. Le code agent (`vendeur_code`) permet de les distinguer — c'est le prix
  de la durabilité.
- **`GROUP BY` sur l'expression complète** : MySQL en `only_full_group_by` refuse un
  `GROUP BY` sur un alias contenant une expression. Les expressions du vendeur sont
  donc centralisées dans deux méthodes (`exprVendeurNom()` / `exprVendeurCode()`)
  pour rester identiques entre le `SELECT` et le `GROUP BY`.
- **La migration a été appliquée en production** pendant cette session (les 29
  mouvements existants sont compléter). Le fichier reste dans `migrations/` pour la
  traçabilité du changement.

---

## 7. Ce qui n'a pas été fait (et pourquoi)

- ❌ **Pas de triggers ni d'ajustements manuels** : le type `ajustement` existe dans
  l'enum mais rien ne l'écrit. C'est une autre feature.
- ❌ **Pas de modification du calcul des points** : la traçabilité observe, elle ne
  change rien.
- ❌ **Pas d'alertes anti-fraude** : les indicateurs (points gagnés vs utilisés par
  vendeur, remise moyenne, taux d'utilisation par boutique) sont calculables depuis
  la vue « Par vendeur », mais l'alerte automatique est une autre feature.
