# Historique des Modifications - pos_systeme

*Document généré le 01/05/2026*

---

## Session de modifications - 12/10/2026

### 1. Lisibilité du ticket 57mm / 80mm (épaisseur du texte)

**Problème :** sur imprimante thermique, les mentions secondaires du ticket
(adresse, client, TVA, paiement, annotations de remise) sont rendues en
**trame de points** : le texte fin et gris paraît pâle et difficile à lire.
L'italique (« Merci de votre visite », « Exonération ») est illisible sur ce
type d'imprimante.

**Solution :**
- Le texte du ticket est imprimé en **gras (700)** par défaut, l'italique est
  neutralisé, et le poids est **configurable par format** (57mm / 80mm).
- Nouveau réglage « Épaisseur du texte » (400 / 500 / 600 / 700) dans
  **Paramètres → Format d'impression**, sur le même modèle que l'existant
  « Espacement des articles ».

**API ajoutée :**
- `GET  /api/settings/receipt-font-weight` → `{ "57mm": 700, "80mm": 700 }`
- `POST /api/settings/receipt-font-weight` → `{ paper_type, font_weight }` (Admin)

**Fichiers modifiés :**
- `app/controllers/SettingsController.php` — endpoints + validation (400/500/600/700)
- `routes/api.php` — 2 routes
- `app/views/parametres.php` — UI + chargement + sauvegarde
- `public/assets/js/paper-type.js` — application du poids à l'impression (iframe + `window.print()`)
- `public/assets/js/app.js` — moteur d'impression legacy
- `public/assets/css/styles.css` — styles `@media print`
- `app/views/layout/header-minimal.php` — page facture publique (résolution serveur)
- `app/Services/MobileAuthService.php` — exposition à l'app mobile
- `tests/js/paper-type-font-weight.test.js` — tests (4)

---

### 2. Résolution CÔTÉ SERVEUR des réglages d'impression (0 requête)

**Problème :** la première version récupérait le format, le padding et le poids
par **3 requêtes HTTP imbriquées (sérielles)** avant chaque impression
(≈ 300 ms de latence sur un chemin critique : le caissier clique et attend).

**Solution :** les réglages sont désormais résolus **côté serveur** et injectés
dans le HTML sous forme d'une constante `PRINT_SETTINGS`, lue par
`paper-type.js` **sans aucune requête**.

**Nouvelle source de vérité :**
- `app/Services/PrintSettingsService.php` — résolution centralisée
  (`paperType()`, `fontWeight()`, `padding()`, `all()`)
- `app/Services/SettingsReader.php` — interface de lecture (permet de tester
  le service sans base de données)
- `app/models/Settings.php` implémente désormais `SettingsReader`

**Fichiers modifiés :**
- `app/controllers/PageController.php` — résolution + injection dans `$data`
- `app/views/layout/header.php` — constante `PRINT_SETTINGS`
- `app/views/layout/header-minimal.php` — idem (page facture publique)
- `public/assets/js/paper-type.js` — `syncFromServerSettings()` + repli API
  **parallélisé** (`Promise.all`) et **mémorisé**
- `app/controllers/SettingsController.php`, `app/Services/MobileAuthService.php`
  — délèguent au service (plus de duplication de logique)

**Résultat :**

| Scénario | Avant | Après |
|----------|-------|-------|
| Impression depuis la caisse | 3 requêtes sérielles (~300 ms) | **0 requête** |
| Page publique `/facture/<id>` | 3 requêtes sérielles | **0 requête** |
| Page sans layout serveur | 3 requêtes sérielles | 3 requêtes **parallèles** (~100 ms) |

**Tests :**
- `tests/Unit/PrintSettingsServiceTest.php` — 11 tests (repli, validation, JSON)
- `tests/Fixtures/InMemorySettingsReader.php` — double de test
- `tests/js/paper-type-font-weight.test.js` — 1 test supplémentaire qui prouve
  l'absence totale de requête HTTP quand `PRINT_SETTINGS` est injecté
- `tests/bootstrap.php` — autoloader des fixtures `Tests\*`

---

## Session de modifications - 01/05/2026 (matin)

### 1. Alignement des actions dans les tableaux

**Fichier:** `public/assets/css/styles.css`

**Problème:** Les boutons d'actions (modifier/supprimer) dans les tableaux des pages produits, utilisateurs et catégories étaient alignés à droite.

**Solution:**
- Ajout d'un style CSS pour aligner les actions à gauche
- Suppression du `text-align: right` dans les fichiers de vue

**Fichiers modifiés:**
- `public/assets/css/styles.css` - Ajout du CSS pour alignement à gauche
- `app/views/produits.php` - Retrait de `text-align:right` sur la colonne actions (ligne 53)
- `app/views/utilisateurs.php` - Retrait de `text-align:right` sur la colonne actions
- `app/views/categories.php` - Retrait de `text-align:right` sur la colonne actions

---

### 2. Cartes de remplacement dans la grille produits (Caisse)

**Fichier:** `public/assets/js/app.js`

**Fonction:** `renderProducts(list)` (ligne ~93-120)

**Problème:** La grille de produits affichait seulement les produits disponibles, laissant un espace vide si moins de 16/20 produits étaient présents.

**Solution:** 
- Si le nombre de produits est inférieur à 20 (PC/Tablette), des cartes grises transparentes sont ajoutées pour compléter la grille
- Ces cartes "placeholder" ne sont pas cliquables et ne sont pas enregistrées en base de données
- Elles servent uniquement à occuper l'espace pour une meilleure présentation visuelle

**Code ajouté:**
```javascript
// Compléter jusqu'à 20 cartes avec des placeholders (PC/Tablette uniquement, pas mobile)
const targetCards = 20;
const currentCards = html.length;
const isMobile = window.matchMedia('(max-width: 767px)').matches;
if (!isMobile && currentCards < targetCards) {
    for (let i = currentCards; i < targetCards; i++) {
        html.push(`<div class="product-card placeholder-card hide-on-mobile" style="opacity: 0.2; cursor: default; min-height: 130px; background: #e8e8e8; border: 2px dashed #bbb; display: flex; align-items: center; justify-content: center; border-radius: 8px;" title="Emplacement réservé"><span style="color: #999; font-size: 11px;">Vide</span></div>`);
    }
}
```

**Conditions:**
- **PC** (>= 768px): 20 cartes max avec placeholders
- **Tablette** (>= 768px): 20 cartes max avec placeholders
- **Mobile** (< 768px): Pas de cartes null

---

### 3. Affichage des cartes vide sur mobile

**Fichier:** `public/assets/css/styles.css`

**Problème:** Les cartes de remplacement s'affichaient également sur mobile.

**Solution:** 
- Ajout d'une classe `.hide-on-mobile` sur les cartes placeholder
- Ajout d'une règle CSS pour masquer ces cartes sur mobile

**Code ajouté:**
```css
/* Hide placeholder cards on mobile */
@media (max-width: 767px) {
    .hide-on-mobile {
        display: none !important;
    }
}
```

---

### 4. Correction du parsing JSON dans loadProducts()

**Fichier:** `public/assets/js/app.js`

**Fonction:** `loadProducts()` (ligne ~73-80)

**Problème:** Erreur `html.join is not a function` car html était une chaîne au lieu d'un tableau.

**Solution:**
- Modification pour que `html` soit un tableau avec `.map()`
- Utilisation de `.push()` pour ajouter les placeholders
- Correction du parsing JSON pour gérer les réponses qui ne sont pas des tableaux

**Code modifié:**
```javascript
async loadProducts() {
    try {
        const res = await fetch(APP_URL + '/api/produits');
        const data = await res.json();
        this.allProducts = Array.isArray(data) ? data : (data.products || []);
        this.renderProducts(this.allProducts);
    } catch (e) {
        console.error('Failed fetching products:', e);
        if ($('#products-grid')) $('#products-grid').innerHTML = '<div class="empty-state">Erreur de chargement</div>';
    }
},
```

---

### 5. Formulaire produit - Nom qui sort du cadre

**Fichier:** `public/assets/css/styles.css`

**Problème:** Le nom du produit dans le modal d'ajout/modification pouvait sortir du cadre de l'input.

**Solution:** Ajout de styles CSS pour forcer le retour à la ligne et maintenir le texte dans le cadre.

**Code ajouté:**
```css
/* Product Modal Form Inputs */
#product-form input[type="text"],
#product-form input[type="number"],
#product-form select {
  width: 100%;
  max-width: 100%;
  min-width: 0;
  word-wrap: break-word;
  overflow-wrap: break-word;
}

/* Product name input specific fix */
#product-name {
  width: 100%;
  max-width: 100%;
  box-sizing: border-box;
}
```

---

## Résumé des fichiers modifiés

| Fichier | Type de modification |
|---------|---------------------|
| `public/assets/css/styles.css` | Ajout de styles CSS |
| `public/assets/js/app.js` | Modification de fonctions JS |
| `app/views/produits.php` | Retrait text-align:right |
| `app/views/utilisateurs.php` | Retrait text-align:right |
| `app/views/categories.php` | Retrait text-align:right |

---

## Commandes pour tester

```bash
# Rafraîchir le cache du navigateur
Ctrl+Shift+R (hard refresh)

# Vérifier les erreurs dans la console
F12 > Console
```

---

*Fin du rapport de modifications*t