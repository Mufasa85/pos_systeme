# Taux de change décidé par le super_admin

> **Projet** : `sys-pos/pos_systeme` (POS + PMS) · **Date** : 2026-12-08
> **Référence** : `docs/PLAN_TAUX_CHANGE_SUPER_ADMIN.md`

---

## 1. Ce que fait la feature

Le `super_admin` décide, pour **toute l'enseigne**, si le POS utilise :

- le **taux officiel de la DGI** (publié chaque jour par l'API OSAT) — comportement
  historique du POS ;
- ou **son propre taux** (ex. 2 300 Fc/USD).

En mode « mon taux » :

- la caisse, la calculatrice et le panier convertissent au taux du super_admin ;
- le champ `rate` envoyé à la DGI porte ce taux, **accompagné de `rate_changed: true`**
  (le serveur le pose, jamais le navigateur) ;
- **aucune ligne de taux ni d'équivalent en USD n'apparaît** sur les factures, les
  tickets, les duplicatas et les pages publiques : un taux non officiel ne figure
  pas sur un document fiscal.

**Les montants en francs ne changent jamais** : le TTC facturé reste celui que la DGI
renvoie (`DgiAmountsService::apply`). Le taux ne touche que l'équivalent USD et le
champ `rate` transmis.

---

## 2. Qui peut changer le taux

| Acteur | Lecture (`GET /api/taux-change`) | Écriture (`POST /api/taux-change`) |
|---|---|---|
| `super_admin` | ✅ | ✅ |
| `admin` | ✅ | ❌ 403 |
| caissier | ✅ | ❌ 403 |

L'écriture est **globale** (`settings.shop_id IS NULL`) : le taux vaut pour toutes les
boutiques. La porte d'écriture est `TauxChangeController::update()`, qui appelle
`requireSuperAdmin()` et journalise l'action (`Controller::logAudit`).

Les deux clés sont listées dans `SettingsController::PARAMETRES_GLOBAUX` : sans cela, un
`admin` pourrait écrire une ligne **par boutique** qui masquerait la valeur globale
(`Settings::get($key, $shopId)` lit d'abord la ligne de boutique).

---

## 3. Où c'est branché

### Serveur

| Fichier | Rôle |
|---|---|
| `app/Services/TauxChangeService.php` | **Résolveur pur** (aucune BDD dans `resolve()`) : source, repli, masquage, bornes de saisie |
| `app/Services/OfficialCurrencyService.php` | Taux **officiel** : API OSAT + cache session 6 h |
| `app/controllers/TauxChangeController.php` | `GET` (lecture) + `POST` (écriture, super_admin) |
| `routes/api.php` | `GET /api/taux-change` (hors politique) · `POST /api/taux-change` (politique `parametres`) |
| `routes/api.php` (POST `/api/dgi`) | **Le serveur écrase `rate`** et pose `rate_changed` |
| `app/controllers/InvoiceController.php` | `tauxChange()` : état du taux pour les pages de facture |
| `app/controllers/PageController.php` | passe la config à `/parametres` |
| `app/Services/PayrollExchangeRateService.php` | délègue à `OfficialCurrencyService` — **la paie reste sur le taux officiel** (barème IRT) |

### Client

| Fichier | Rôle |
|---|---|
| `public/assets/js/app.js` | `TAUX_CHANGE` + `tauxAfficheSurFacture()` ; `loadCurrencyRate()` appelle `/api/taux-change` ; masquage aperçu + duplicata |
| `public/assets/js/caisse-calculatrice.js` | taux effectif + libellé « taux super_admin » |
| `public/assets/js/hotel-facturation.js` | masquage |
| `public/assets/js/recharges.js` | masquage |
| `app/views/parametres.php` | carte « Taux de change » (super_admin) |
| `app/views/facture.php`, `app/views/facture-ticket.php` | taux injecté par le serveur + masquage |

---

## 4. Configuration

Deux lignes dans la table `settings` (`shop_id IS NULL`) :

| Clé | Valeur | Défaut |
|---|---|---|
| `taux_change_source` | `dgi` \| `super_admin` | `dgi` |
| `taux_change_super_admin` | le taux saisi (1 USD = X Fc) | — |

Le taux saisi est **borné à 1 000 – 10 000 Fc** (garde-fou anti-typo : un `0` provoquerait
une division par zéro sur l'affichage, un `1` des montants absurdes).

**Fail-safe** : une source inconnue retombe sur `dgi`, et un mode `super_admin` dont le
taux est absent ou hors bornes retombe sur le taux officiel. Une configuration
corrompue ne peut pas faire apparaître un taux non officiel sur un document.

---

## 5. Ce qui a été vérifié

| Vérification | Résultat |
|---|---|
| `vendor/bin/phpunit` | 597 tests, 0 échec (2 skipped préexistants) |
| `node --test tests/js/*.test.js` | 25 tests, 0 échec |
| `php scripts/verify_taux_change_payload.php` | 4 branches du payload DGI : OK |
| API réelle (session super_admin créée puis supprimée) | GET 200, POST 200, bascule DGI → super_admin → DGI |
| API réelle (session admin) | GET 200 (lecture), POST 403 (écriture) |
| `/parametres` avec un admin | carte « Taux de change » absente |
| `/facture?ref=` et `/facture?id=` | garde injecté `if (false)` en mode super_admin, `if (true)` en mode DGI |
| Taux injecté dans les vues | 2 300 (mode super_admin) / 2 251,25 (mode DGI) |

---

## 6. Points de vigilance

- **Cache navigateur 30 min** : la source fait partie du cache (le taux ET sa source
  sont enregistrés), donc un basculement super_admin ↔ DGI est visible tout de suite.
  La calculatrice a une règle supplémentaire : un taux officiel sans date est jeté.
- **`/api/currency` n'a pas été modifié** : le payroll IRT s'y accrochait. Le nouveau
  service `OfficialCurrencyService` lit l'API OSAT en direct et le payroll délègue.
- **Le taux du duplicata vient de l'API** au moment de l'impression (décision D4) :
  aucune colonne n'a été ajoutée à `ventes`, donc **aucune migration n'est nécessaire**
  et `scripts/archive_data.php` n'est pas impacté.
- **La trace « quel taux était appliqué à cette vente » n'existe pas en base** :
  elle faudrait une colonne `ventes.taux_change` + `ventes_archive` + `archive_data.php`.
  Décision_reportée.
- **`rate_changed` prévient, il ne change rien côté OSAT** : le proxy forwarde le JSON
  complet. Si OSAT ignore le flag, le comportement est celui de D1 sans le flag ; s'il
  le refuse, on le verra en observation et on repassera à « on continue d'envoyer le
  taux officiel ».
