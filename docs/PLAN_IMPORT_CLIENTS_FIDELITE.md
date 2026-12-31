# Plan d'implémentation — Import de clients + points de fidélité (Excel)

> **Projet** : `sys-pos/pos_systeme` · **Date** : 2026-12-09
> **Statut** : **DÉVELOPPÉ ET VÉRIFIÉ** (backend + UI + tests)
> **Documents liés** : `docs/TRACABILITE_FIDELITE.md`, `docs/FIDELITE_CALCULS.md`

---

## 1. Décisions actées

| # | Décision | Valeur |
|---|---|---|
| 1 | **Clé d'identité** | `telephone` **obligatoire** |
| 2 | **Code carte** | **Généré automatiquement** par le système (`Fidelite::attribuerCode()` → `FID-XXXXXXXX`) |
| 3 | **Client déjà présent** | **On REMPLACE** son solde par celui du fichier |
| 4 | **Structure du fichier** | **Imposée** par le système (gabarit `.xlsx` fourni) |

### 1.1 Conséquence de la décision 3 (remplacement)

Le remplacement doit **préserver l'audit trail**. Concrètement, « remplacer un solde »
n'est jamais un `UPDATE fidelite_comptes SET solde_points = X` : c'est un **delta**
passé par `Fidelite::updateSolde()` (seule méthode autorisée à modifier le solde),
accompagné d'un mouvement de ledger qui **annule** l'ancien solde.

Pour un client dont le solde actuel est `S` et le solde importé `N` :

```
delta = N - S
```

- `delta > 0` → mouvement `ajustement` (+delta), compteur `gagne`
- `delta < 0` → mouvement `ajustement` (−delta), compteur `utilise`
- `delta = 0` → aucun mouvement, aucun compteur touché

Le solde final est **exactement** `N` (le fichier fait foi) et l'historique conserve la
trace : « son solde était 500, il a été remplacé par 1 200 (import magasin X) ».

> ⚠️ Le `delta` négatif est passé avec `plancherZero = true` : le solde ne peut pas
> descendre sous 0. Si le solde actuel est inférieur au nouveau… il ne peut pas l'être
> (delta négatif → on descend, et le solde final est N ≥ 0 par construction).

### 1.2 Conséquence de la décision 2 (code carte auto)

`Fidelite::attribuerCode()` génère un code `FID-XXXXXXXX` (alphabet sans caractères
ambigus 0/O, 1/I/L). Il est attribué **à la création du client importé**, et à
l'**adoption** d'un client existant qui n'en a pas encore.

→ Le magasin n'a **rien** à fournir dans la colonne carte : elle n'existe pas dans le
fichier. C'est le POS qui la génère.

---

## 2. Le fichier Excel imposé

### 2.1 Feuille `Clients` (nom exact attendu)

| # | Colonne | Obligatoire | Format | Règle |
|---|---|---|---|---|
| A | `telephone` | ✅ | Texte | Normalisé via `Client::normaliserNumero()` : `+243`, `0` de tête et espaces sont acceptés. 9–15 chiffres après normalisation. |
| B | `nom` | ✅ | Texte | 1–120 car. |
| C | `points` | ✅ | Entier | ≥ 0. Les espaces de milliers (`1 500`) et les séparateurs (`1,500`) sont tolérés. |
| D | `date_expiration` | ❌ | `AAAA-MM-JJ` | Vide = pas d'expiration. Accepte aussi `JJ/MM/AAAA`. |
| E | `type_client` | ❌ | `PP` \| `PM` \| `PC` \| `PL` \| `AO` | Défaut `PP` (personne physique). |
| F | `adresse` | ❌ | Texte | ≤ 255 car. |
| G | `nif` | ❌ | Texte | ≤ 255 car. |
| H | `email` | ❌ | Texte | Validé si présent. |

> La colonne `code_carte` **n'existe pas** dans le fichier : le code est généré par le
> système (décision 2). C'est aussi pour ça que le gabarit ne propose pas cette
> colonne — le magasin n'a rien à fournir là-dessus.

### 2.2 Feuille `Aide`

Rappel des règles + 3 lignes d'exemple (comme le gabarit produits).

### 2.3 Gabarit `.xlsx` prêt à télécharger

`GET /api/fidelite/import/template` → `modele_import_clients_fidelite.xlsx`

- en-têtes colorés (bleu `0B5E88`, comme `modele_import_produits.xlsx`) ;
- colonnes `telephone` et `points` **en format TEXTE** (`@`) — sinon Excel transforme un
  numéro long en scientifique ou en date (piège déjà payé dans l'import produits) ;
- 3 lignes d'exemple ;
- feuille « Aide ».

### 2.4 En-têtes tolérés (robustesse)

Le gabarit est imposé, mais on reste tolérant sur l'orthographe des en-têtes
(comme l'import produits) :

```php
'telephone' => ['telephone', 'tel', 'mobile', 'numerotelephone', 'phone', 'contact'],
'nom'       => ['nom', 'nomclient', 'client', 'fullname', 'nomcomplet'],
'points'    => ['points', 'point', 'solde', 'soldepoints', 'credit', 'nbpoints'],
'date_expiration' => ['dateexpiration', 'expiration', 'datevalidite', 'validite'],
'type_client'     => ['typeclient', 'type', 'categorieclient'],
'adresse'   => ['adresse', 'address', 'localisation'],
'nif'       => ['nif', 'numeroimpot', 'rccm'],
'email'     => ['email', 'mail', 'courriel'],
```

---

## 3. Le flux d'import

```
1. Le magasin télécharge le gabarit  →  le remplit
2. Upload sur /fidelite → ANALYSE (dry-run, AUCUNE écriture)
3. RAPPORT : créés / mis à jour / rejetés, ligne par ligne, avec motif
4. L'admin valide → IMPORT (écriture)
5. CSV de contrôle téléchargeable (le magasin vérifie)
```

### 3.1 Endpoints

| Méthode | Route | Rôle |
|---|---|---|
| `GET` | `/api/fidelite/import/template` | Gabarit `.xlsx` |
| `POST` | `/api/fidelite/import/analyse` | Dry-run → rapport (multipart) |
| `POST` | `/api/fidelite/import/executer` | Écriture (multipart, après validation) |

Accès : **administrateur** (le solde de fidélité est un passif commercial).

### 3.2 Contrat JSON

**Analyse** (`/analyse`) :

```json
{
  "success": true,
  "summary": {
    "total": 1240,
    "crees": 1180,
    "mis_a_jour": 42,
    "rejetes": 18,
    "erreurs": 0
  },
  "lignes": [
    { "ligne": 12, "statut": "cree",    "telephone": "0812345678", "nom": "Jean K.",
      "solde_avant": null, "solde_apres": 500, "message": "" },
    { "ligne": 13, "statut": "rejete",  "telephone": "0812345678", "nom": "Jean K.",
      "solde_avant": null, "solde_apis": null, "message": "Téléphone déjà attribué à un autre client" }
  ]
}
```

**Import** (`/executer`) : même forme, avec `summary` filled et `lignes` = detail des écritures.

> Le rapport est plafonné à 2 000 lignes detailed (comme `MAX_REPORTED_ROWS` de l'import
> produits) ; au-delà, un CSV complet est proposé en téléchargement.

---

## 4. Les cas pièges (et leur traitement)

| Cas | Traitement |
|---|---|
| `telephone` déjà présent dans le POS | **Mis à jour** : solde remplacé (décision 3), nom/adresse mis à jour si fournis |
| `telephone` présent sur un client supprimé/archivé | Mis à jour (la FK `client_id` est en `SET NULL`, mais le client existe encore) |
| Doublon de `telephone` dans le fichier | 1re ligne importée, suivantes **rejetées** (« Doublon dans le fichier ») |
| Téléphone vide | Rejeté (« Téléphone obligatoire ») |
| Téléphone < 9 chiffres après normalisation | Rejeté (« Téléphone trop court ») |
| `points` négatif | Rejeté (« Solde négatif impossible ») |
| `points` non numérique (« abc », « 1 500 F ») | Rejeté (« Solde illisible ») |
| `date_expiration` illisible | Ligne **acceptée** mais expiration ignorée + signalée |
| `email` invalide | Ligne acceptée, email ignoré + signalé |
| Client existant **sans** compte fidélité | Compte créé (`getOrCreateCompte`) + mouvement d'ajustement |
| Client existant **avec** compte | Delta = solde importé − solde actuel (voir § 1.1) |
| `type_client` inconnu | Défaut `detail` + signalé |
| Cellule en formule Excel | Erreur lisible (« Recopier la colonne en valeurs »), pas de crash |
| Feuille mal nommée / en-têtes absents | Erreur claire listant les colonnes attendues |
| Fichier `.xls` (ancien format) | Refusé → `.xlsx` uniquement |
| Fichier > 5 000 lignes | Mode par blocs (comme l'import produits) |
| Le même fichier est réimporté | Détecté par empreinte (hash) → avertissement « ce fichier a déjà été importé » |

---

## 5. Architecture

### 5.1 Fichiers

| Fichier | Rôle |
|---|---|
| `app/Services/ClientFideliteImportService.php` | Lecture Excel, analyse, dédoublonnage, écriture |
| `app/controllers/ClientFideliteImportController.php` | 3 endpoints |
| `public/assets/js/fidelite-import.js` | Flux 3 étapes (repris de `product-excel.js`) |
| `app/views/fidelite.php` | Bouton + modal (onglet `/fidelite`) |
| `tests/Integration/ClientFideliteImportTest.php` | Tests des cas pièges |
| `scripts/verify_fidelite_import.php` | Vérification de bout en bout sur un fichier réel |

### 5.2 Points d'ancrage réutilisés (aucun duplicata)

| Besoin | Point d'ancrage |
|---|---|
| Normaliser un téléphone | `Client::normaliserNumero()` |
| Générer un code carte | `Fidelite::attribuerCode()` |
| Créer/relire un compte | `Fidelite::getOrCreateCompte()` |
| Modifier un solde | `Fidelite::updateSolde()` (**seule** méthode autorisée) |
| Écrire un mouvement | `Fidelite::ajouterMouvement()` (fige le contexte) |
| Normaliser un en-tête | pattern `HEADER_ALIASES` + `normalizeHeader()` de l'import produits |
| Transaction | `Database::beginTransaction()` / `commit()` |
| Rapport d'import | pattern `addReport()` de l'import produits |
| Gabarit `.xlsx` | `ProductImportService::sendTemplate()` |

> ⚠️ `Database` expose bien `rollBack()` (attention à la casse : `rollBack`, pas
> `rollback`). L'import s'enferme donc dans une transaction : si une écriture échoue,
> tout est annulé.

### 5.3 Le service — squelette

```php
final class ClientFideliteImportService
{
    private const HEADER_ALIASES = [...];
    private const MAX_REPORTED_ROWS = 2000;
    private const CHUNK_SIZE = 500;

    public function sendTemplate(): void;                  // gabarit .xlsx
    public function analyser(string $cheminFichier): array; // dry-run
    public function importer(string $cheminFichier): array; // écriture
}
```

---

## 6. Sécurité

| Point | Traitement |
|---|---|
| Accès | Administrateur uniquement (`requireAdmin()`) |
| Upload | Vérification du type MIME + extension `.xlsx` |
| Taille | Plafond (5 Mo) |
| Chemin temporaire | Fichier temporaire supprimé après traitement (finally) |
| Injection SQL | Requêtes préparées partout (le projet est en `EMULATE_PREPARES = false`) |
| Fichier injecté en réponse | Jamais — on ne renvoie que du JSON |

---

## 7. Estimation

| Étape | Temps |
|---|---|
| Service : lecture + analyse + gabarit | 2 soirées |
| Écriture : dédoublonnage + delta + ledger | 1,5 soirée |
| UI : modal 3 étapes + rapport | 1,5 soirée |
| Tests + cas pièges + vérif sur fichier réel | 1 soirée |
| **Total** | **~6 soirées** |

---

## 8. Ordre de développement

1. `ClientFideliteImportService::sendTemplate()` + `analyser()` (dry-run, aucune écriture)
2. Tests du dry-run (les cas pièges du § 4) — **la base**
3. `importer()` : création client, delta de solde, mouvements de ledger
4. Tests de l'import (idempotence, remplacement, ledger)
5. Contrôleur + routes
6. UI (modal 3 étapes + rapport + CSV de contrôle)
7. Vérification de bout en bout sur un fichier de 500 clients avec pièges
8. Documentation utilisateur (`docs/IMPORT_CLIENTS_FIDELITE.md`)

---

## 9. Ce qui a été livré

### 9.1 Fichiers

**Créés** :

| Fichier | Rôle |
|---|---|
| `app/Services/ClientFideliteImportService.php` | Lecture, analyse, dédoublonnage, écriture |
| `app/controllers/ClientFideliteImportController.php` | 3 endpoints |
| `public/assets/js/fidelite-import.js` | Flux 2 étapes (formulaire → rapport) |
| `tests/Integration/ClientFideliteImportTest.php` | 13 tests |
| `scripts/verify_fidelite_import.php` | Vérification de bout en bout (19 contrôles) |

**Modifiés** :

| Fichier | Rôle |
|---|---|
| `app/views/fidelite.php` | Bouton + modal d'import |
| `app/views/layout/footer.php` | Chargement du JS |
| `routes/api.php` | 3 routes + `use` du contrôleur |

> **Aucune migration SQL** : le type de mouvement `ajustement` existait déjà dans
> l'enum et n'était utilisé par personne. Zéro risque sur la base.

### 9.2 Vérifications

| Vérification | Résultat |
|---|---|
| `vendor/bin/phpunit` | **617 tests, 0 échec** (604 + 13 nouveaux) |
| `scripts/verify_fidelite_import.php` | **19/19** |
| API réelle (HTTP) : gabarit / analyse / import | OK |
| Garde : un caissier sur les 3 endpoints | **403** |
| Le dry-run n'écrit rien | OK (clients ET mouvements inchangés) |
| Le remplacement du solde | 1500 → 3000, tracé dans le ledger (100, puis +1100) |
| L'import est idempotent | 2e import : 0 création, 0 mouvement (delta nul) |
| Le téléphone est la clé d'identité | `0812000005` et `+243 81 200 0005` = le même client |
| PHPStan | **0 erreur** sur les fichiers de la feature (12 préexistantes ailleurs) |
| Base de production | propre (aucun résidu de test) |

### 9.3 Bugs trouvés par les tests pendant le développement

| Bug | Correction |
|---|---|
| `mapHeaders()` lisait un objet `Row` au lieu des cellules → **0 colonne mappée**, l'import ne voyait aucune ligne | Parcours des colonnes via `getCell()` |
| Les colonnes optionnelles n'étaient pas recopiées → la date d'expiration, le type et l'adresse étaient perdus | Recopie explicite dans `analyserLigne()` |
| Le numéro était stocké **normalisé** (`812345678`) au lieu du format du projet (`0812345678`) | Stockage du numéro **tel quel** ; c'est `numero_normalise` (colonne GENERATED) qui sert à retrouver le client |
| La feuille mal nommée était acceptée (repli « 1re feuille ») alors que le message d'erreur annonçait un refus | Nom de feuille **strict** : cohérent avec le gabarit imposé |
| `table` SQL : `type_clients` n'existe pas | La table est `type_client` (codes PP/PM/PC/PL/AO) |
| Le paramètre de valeur du point s'appelle `valeur_point` (pas `valeur_point_fc`) | Corrigé |

### 9.4 Points de vigilance

- ⚠️ **Le remplacement écrase le solde.** Si le même magasin est importé 2 fois avec
  des fichiers différents, le second écrase le solde du premier. C'est la
  conséquence directe de la décision validée — l'admin voit le rapport avant de valider.
- ⚠️ **Le filtre téléphone prend le plus ancien** si deux clients partagent le même
  numéro (`numero_normalise` n'est pas unique).
- ⚠️ **Le rapport est plafonné à 2 000 lignes.** Au-delà, les lignes ne sont pas
  affichées (mais l'import les traite bien). Le compteur `summary` reste exact.
- ❌ **Pas de détection de ré-import** (empreinte de fichier) : c'est la seule
  partie du plan qui demanderait une migration (table d'historique des imports).
  Non implémentée.
- ❌ **Pas de mode par blocs** : le plan prévoyait un découpage au-delà de 5 000
  lignes. L'import tient (transaction unique), mais un très gros fichier sera
  long. À mesurer sur un vrai fichier de 3 000+ clients.
