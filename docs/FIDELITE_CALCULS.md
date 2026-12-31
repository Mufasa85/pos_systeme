# Fidélité — les calculs, ligne par ligne

> **Objet** : document de référence expliquant **comment les points se calculent**
> et **quelles règles d'utilisation s'appliquent**, avec des exemples chiffrés.
>
> **Projet** : `sys-pos/pos_systeme` (POS + PMS)
> **Date** : 2026-12-05
> **Statut** : conception — en attente de validation

Ce document ne décrit pas encore du code. Il fixe les **règles** que le code
implémentera. Chaque formule est donnée sous trois formes : l'énoncé en
français, la formule mathématique, et le code correspondant.

---

## 0. Résumé en 5 lignes

```
1 point se gagne tous les 1 000 Fc HT DÉPENSÉS
1 point vaut 10 Fc au moment de l'UTILISATION
le client ne peut pas NON PLUS utiliser plus que 10 % du HT de sa facture
les points sont ARRONDIS VERS LE BAS (jamais au plus proche)
les points sont valables dans TOUTES les boutiques (solde unique)
```

---

## 1. Les 4 paramètres

| Paramètre | Clé `settings` | Valeur | Rôle |
|---|---|---|---|
| Seuil de gain | `fidelite_seuil_fc` | `1000` | Fc HT dépensés pour gagner **1 point** |
| Valeur du point | `fidelite_valeur_point_fc` | `10` | Ce que vaut **1 point** quand on l'utilise |
| Plafond du ticket | `fidelite_plafond_pct` | `10` | % du HT qu'un client peut payer en points |
| Activation | `fidelite_active` | `1` | Interrupteur général |

Les deux premiers paramètres sont **indépendants** et c'est volontaire :

- `fidelite_seuil_fc` = à quel rythme on **gagne** des points
- `fidelite_valeur_point_fc` = ce que les points **valent** quand on les dépense

Taux de retour effectif = `valeur_point_fc / seuil_fc` = `10 / 1000` = **1 %**.

> ⚠️ Ces paramètres sont **globaux (société)**, pas par boutique. Voir §9.

---

## 2. Le HT : de quoi on parle exactement

Le **gain** de points se calcule sur le **HT de commerce**, c'est-à-dire le
HT **sans** la Taxe Spécifique. Le **plafond** de points, lui, se calcule
sur le **HT de la facture** (TS incluse). Il faut donc distinguer
3 montants :

| Montant | Où il vit | Ce que c'est | Sert à |
|---|---|---|---|
| `ventes.sous_total_ht` | base | HT officiel de la facture = `TTC − TVA` | **PLAFOND** |
| **TS totale** | `details_vente` | somme des taxes spécifiques des lignes | — |
| **HT de commerce** | calculé | `sous_total_ht − TS totale` | **GAIN** |

> ⚠️ **Les deux bases ne sont PAS la même chose** dès que la vente porte
> une TS. C'est la source d'un bug de production (2026-12-11) : la caisse
> affichait « Maximum utilisable : 186 points » (plafond sur le HT de la
> facture) et le serveur refusait la vente avec
> `422 fidelite_incoherente` en annonçant 160 points (plafond sur le HT de
> commerce). Le caissier avait simplement cliqué sur « Utiliser le
> maximum ».
>
> Cf. §5.0 pour la règle appliquée et son application dans le code.

### 2.1 Pourquoi on exclut la TS du GAIN

La **TS (Taxe Spécifique)** est une taxe collectée pour l'État, comme la TVA.
4 549 produits du catalogue en portent une (`taxe_specifique_value > 0`).

Or `ventes.sous_total_ht` = `TTC − TVA` (voir `DgiAmountsService::fromDgiPayload()`,
ligne 112) — la TS y est donc **incluse**.

Si on calculait les points sur `sous_total_ht`, on ferait gagner des points au
client **sur de la taxe**, pas sur du commerce. Le client « gagnerait » des
points sans avoir acheté plus de marchandises.

⚠️ Ce raisonnement concerne le **gain** uniquement. Le **plafond** est un
pourcentage du **montant de la facture** : c'est le montant que le client
règle, TS comprise. Exclure la TS du plafond donnerait au client un droit
de remise inférieur à ce que l'écran annonce — et surtout, ferait diverger
l'affichage de la caisse et la décision du serveur.

### 2.2 Comment calculer la TS totale d'une vente

La TS est **unitaire** dans `details_vente` (snapshot par ligne), et appliquée
à chaque unité vendue. La formule existe déjà dans le projet — `Report.php`,
ligne 274, `tsTotaleSql()` :

```sql
COALESCE(SUM(dv.quantite * CASE
    WHEN dv.taxe_specifique_type = 'CDF' THEN dv.taxe_specifique_value
    ELSE dv.prix * dv.taxe_specifique_value / 100
END), 0)
```

⚠️ Deux précautions :

1. **Multiplier par `quantite`** : la TS s'applique à chaque unité (une nuitée
   = 1 unité, un extra de 3 unités = 3 TS).
2. **Le type `CDF` est déjà un montant**, pas un pourcentage : on ne le
   multiplie pas par `prix`.

### 2.3 Le cas des produits au poids

`quantite` est un `float` pour les produits `product_type IN ('coupe','poids')`
(quantité au poids, pas au pièce). La formule `quantite * CASE ...` fonctionne
tel quel : pas d'arrondi, la division par 1 000 se fait après.

---

## 3. La règle de GAIN

### 3.1 La formule

```
points gagnés = ⌊ HT_commerce / seuil_fc ⌋
```

En mathématique :

$$
\text{points} = \left\lfloor \frac{\text{HT}_{commerce}}{\text{seuil}_{fc}} \right\rfloor
$$

En PHP :

```php
$points = (int) floor($htCommerce / $seuil);
```

> ⚠️ `(int)` après `floor()` n'est pas un détail cosmétique : sans le `floor`,
> PHP **arrondit** (3.7 → 4). Avec `floor`, 3.7 → 3. Le `floor` doit être
> **explicite**, sinon PHP fait un arrondi au plus proche et le taux de retour
> effectif dépasse le taux nominal.

### 3.2 Pourquoi l'arrondi vers le bas

Le `floor` est la **seule** règle qui protège la marge :

| Arrondi | Panier de 1 500 Fc, seuil 1 000 | Taux de retour effectif | Verdict |
|---|---|---|---|
| `ceil` (plafond) | 2 points → 20 Fc | 1,33 % | ❌ toujours plus que le taux nominal |
| `round` (au plus proche) | 2 points → 20 Fc | 1,33 % | ❌ parfois plus que le taux nominal |
| **`floor`** | **1 point → 10 Fc** | **0,67 %** | ✅ **jamais plus que le taux nominal** |

Un `round()` donnerait au client plus que ce que la boutique a gagné. Sur un
panier de 1 500 Fc, le client recevrait 20 Fc de remise pour 1 500 Fc
d'achat — soit 1,33 % au lieu des 1 % annoncés. Multiplié sur des milliers de
ventes, c'est la différence entre un programme rentable et un programme qui
draine la trésorerie.

> ⚠️ **Piège PHP** : `floor()` sur une valeur négative. Pour un avoir,
> `floor(-76.9)` donne `-77`, pas `-76`. Il faut **toujours** travailler sur la
> valeur absolue puis appliquer le signe (§6).

### 3.3 Exemples de gain

| Panier HT commerce | ÷ 1 000 | Points gagnés |
|---|---|---|
| 999 | 0,999 | **0** |
| 1 000 | 1,0 | **1** |
| 1 500 | 1,5 | **1** (pas 2) |
| 76 000 | 76,0 | **76** |
| 76 999 | 76,999 | **76** (pas 77) |

---

## 4. La règle d'UTILISATION

### 4.1 La formule

```
valeur des points = points utilisés × valeur_point_fc
```

En mathématique :

$$
\text{valeur}_{fc} = \text{points}_{utilisés} \times \text{valeur}_{point}
$$

En PHP :

```php
$valeurFc = $pointsUtilises * $valeurPointFc;
```

C'est un **multiplicateur** simple, pas une proportion. Si la valeur du point
passe de 10 à 12 Fc, tous les soldes existants changent de valeur brute. C'est
un choix assumé — voir §10 (la valeur unitaire est figée dans le ledger).

### 4.2 Exemples

| Points utilisés | × 10 Fc | Valeur en Fc |
|---|---|---|
| 1 | 10 | 10,00 |
| 100 | 10 | 1 000,00 |
| 760 | 10 | 7 600,00 |
| 1 000 | 10 | 10 000,00 |

---

## 5. Les règles du PLAFOND

Un client ne peut pas utiliser plus de points qu'il n'en a. Il y a **trois
bornes**, et **la plus petite l'emporte** :

$$
\text{points}_{max} = \min\Big( \underbrace{\text{solde}}_{\text{A}}, \; \underbrace{\Big\lfloor \frac{\text{plafond}_{pct} \times \text{HT}_{\text{facture}}}{\text{valeur}_{point}} \Big\rfloor}_{\text{B}}, \; \underbrace{\Big\lfloor \frac{\text{HT}_{\text{facture}}}{\text{valeur}_{point}} \Big\rfloor}_{\text{C}} \Big)
$$

### 5.0 Sur quel HT ? — la règle qui a provoqué un bug de production

Le plafond porte sur le **HT de la FACTURE** (`ventes.sous_total_ht`, TS
incluse) — **pas** sur le HT de commerce.

| | Base du plafond | Base du gain |
|---|---|---|
| HT de commerce (TS retirée) | ❌ | ✅ |
| **HT de la facture (TS incluse)** | ✅ | ❌ |

**Pourquoi.** Le plafond est un pourcentage du **montant que le client
règle**. C'est ce que la caisse affiche (« Maximum utilisable : N points »
— le front plafonne sur `posCart.currentTotals.sous_total_ht`), et c'est ce
que le caissier croit avoir le droit d'utiliser. Si le serveur plafonne sur
une autre base, l'écran ment et la vente est refusée au moment de la
valider — pour une raison que le caissier ne peut pas deviner.

**Bug du 2026-12-11.** Le serveur plafonnait sur le HT de commerce. Sur une
vente portant 2 600 Fc de TS, la caisse annonçait 186 points et le serveur
n'en acceptait que 160 : le caissier cliquait sur « Utiliser le maximum »
et la vente était refusée en `422 fidelite_incoherente`. Corrigé en donnant
au service **deux bases distinctes** :

- `ht` → HT de commerce, pour le **gain** ;
- `ht_plafond` → HT de la facture, pour le **plafond**.

`FideliteService::calculerUtilisation()` utilise `ht_plafond` s'il est
présent, et retombe sur `ht` sinon (compatibilité avec les appelants qui ne
distinguent pas les deux bases). `SaleController::create()` fournit les
deux.

### La base à prendre : celle que la CAISSE transmet

Le plafond repose sur **`$data['sous_total_ht']`** — le HT transmis par la
caisse — et **PAS** sur `$saleSousTotalHt` (qui peut être dérivé de la
réponse DGI via `total − vtotal`), et **PAS** sur le HT de commerce.

Raison : le plafond doit reposer sur l'**unique montant que les deux côtés
partagent**. La caisse plafonne sur `posCart.currentTotals.sous_total_ht`
(son HT local, TS comprise) et l'affiche tel quel dans « Maximum
utilisable : N points ». Toute autre base — DGI ou HT de commerce — fait
mentir l'écran et bloque la vente en 422 alors que le caissier n'a rien
saisi de faux.

> ⚠️ **Aucune vérification DGI n'intervient dans le calcul de la fidélité.**
> La réponse DGI ventile la facture (`TTC = HT + TS + TVA`) : son
> `total − vtotal` n'est pas la même base que le HT local de la caisse
> (arrondis DGI, régime hôtelier, avoirs…). La fidélité a sa propre base,
> celle de l'écran du caissier.

### Mesuré sur un produit réel

`Agneau 200g Lot 102` (#191889) : prix 5 461,95 Fc, **TS 20 %**, TVA 16 %.

| Quantité | HT facture (base du plafond) | Plafond | Ancienne base (HT commerce) | Ancien plafond |
|---|---|---|---|---|
| 1 | 6 729,12 | **67 pts** | 5 636,73 | 56 pts |
| 2 | 12 191,07 | **121 pts** | 10 006,29 | 100 pts |
| 3 | 17 653,02 | **176 pts** | 14 375,85 | 143 pts |

L'écart vaut 10 % de la TS de la ligne — c'est exactement l'écart entre
ce que la caisse annonce et ce que le serveur acceptait.

### 5.1 Borne A — le solde disponible

Ce qu'il a. C'est la seule borne **garantie par le SQL** (check-and-set), et
la seule qui compte en cas de concurrence entre deux caisses.

### 5.2 Borne B — le plafond du ticket (10 % du HT)

C'est le garde-fou principal. Un client avec 500 000 points ne peut pas payer
un panier de 30 000 Fc entièrement en points : il est plafonné à 10 %, soit
3 000 Fc = 300 points.

**Pourquoi 10 % ?**

- C'est un taux de retour commercialement soutenable (marge sur l'alimentaire
  en RDC : 10-20 %).
- Au-delà, la remise érode la marge sur les petits paniers.
- Ça limite l'abus : on ne peut pas accumuler puis vider son solde en une fois.

> ⚠️ La formule est `⌊plafond_pct × HT / valeur_point_fc⌋`. Le `floor` est
> encore nécessaire ici : sans lui, `plafond_pct × HT / valeur_point` peut
> donner 760,8 points et on arrondirait à 761 → une remise de 7 610 Fc pour un
> plafond de 7 600 Fc. Le `floor` garantit que **le plafond n'est jamais
> dépassé**.

### 5.3 Borne C — la remise ne peut pas dépasser le HT

Sans cette borne, un client pourrait « payer » 20 000 Fc de points un panier de
15 000 Fc et **recevoir 5 000 Fc**. Interdit : la remise en points ne peut
jamais dépasser le montant facturé.

### 5.4 Worked example — les trois bornes

**Client** : solde 1 200 points. Panier : HT 76 000, TVA 12 160, TTC 88 160.

```
A. solde disponible      = 1 200 pts
B. plafond 10 % du HT    = ⌊(0,10 × 76 000) / 10⌋ = ⌊7 600 / 10⌋ = 760 pts
C. max sans dépassement  = ⌊76 000 / 10⌋ = 7 600 pts

→ points_max = min(1 200, 760, 7 600) = 760 points
```

**Contrôle** : 760 × 10 = 7 600 Fc ≤ 76 000 HT ✓

### 5.5 Worked example — le solde est le facteur limitant

**Client** : solde 516 points. Même panier (HT 76 000).

```
A. solde                = 516 pts      ← limitant
B. plafond 10 % du HT  = 760 pts
C. max sans dépassement = 7 600 pts

→ points_max = 516 points
→ valeur = 516 × 10 = 5 160,00 Fc
→ net à payer = 88 160,00 − 5 160,00 = 83 000,00 Fc
```

---

## 6. Les avoirs (FA / EA) — le signe

Un avoir est une vente à **montants négatifs**. Le gain de points doit donc
être **négatif** sur un avoir, sinon le client achète, se fait avoir, et
conserve les points.

```
Achat : HT 76 000 → +76 points
Avoir : HT 76 000 → −76 points   (PAS +76)
```

### 6.1 La formule signée

```php
// $estAvoir = in_array($typeFacture, ['FA', 'EA'], true)
$points = (int) (floor(abs($htCommerce) / $seuil) * ($estAvoir ? -1 : 1));
```

> ⚠️ **Le `abs()` est obligatoire.** `floor(-76.999 / 1000)` = `floor(-76.999)`
> = `-77`, alors que le client n'a perdu que 76 points de valeur. Avec le
> `abs()`, on calcule 76 puis on applique le signe → `-76`. Correct.

### 6.2 L'annulation d'une vente

Quand le manager supprime une vente (`SaleController::delete()`), il faut
**2 mouvements compensatoires** dans le ledger :

| Action | Type | Points | Effet |
|---|---|---|---|
| Utilisation annulée | `annulation` | **+**760 | rend les points utilisés |
| Gain annulé | `annulation` | **−**76 | retire les points gagnés |

Solde avant : 516 → après annulation : 516 + 760 − 76 = **1 200** (identique au
départ).

---

## 7. Les exclusions

Toutes les règles ci-dessous sont appliquées **côté serveur**, jamais côté
front.

| Cas | Condition technique | Pourquoi |
|---|---|---|
| **Avoirs** | `type_facture IN ('FA','EA')` | gain négatif (§6) |
| **Extras hôtel** | `sejour_id IS NOT NULL` | une nuit vaut 50 000 Fc → +50 points d'un coup. Régime TVA B |
| **Recharges** | `providerService` présent | ce n'est pas un achat de goods → anti gift-card farming |
| **Vente sans client** | `client_id IS NULL` | pas de compte, pas de points |
| **Suppression** | `SaleController::delete()` | 2 mouvements compensatoires (§6.2) |

---

## 8. Le flux complet en un exemple

**Situation** : Marie (`clients.id = 42`), solde **1 200 points**.
Panier : 1 × Pagneau 45 000 + 2 × Bière 3 000 + 1 × Riz 5kg 25 000.
Tous les produits sont sans TS.

### Étape 1 — le HT de commerce

```
Σ lignes HT (hors TVA)   = 45 000 + 6 000 + 25 000 = 76 000,00
TVA 16 %                  = 12 160,00
TTC facturé               = 88 160,00
TS totale                 = 0,00
HT de commerce            = 76 000,00 − 0,00 = 76 000,00
```

### Étape 2 — le plafond

```
A. solde                = 1 200 pts
B. plafond 10 % du HT  = ⌊0,10 × 76 000 / 10⌋ = 760 pts   ← limitant
C. max sans dépassement = ⌊76 000 / 10⌋ = 7 600 pts
→ points_max = 760
```

### Étape 3 — la remise en points

```
valeur = 760 × 10 = 7 600,00 Fc
net à payer = 88 160,00 − 7 600,00 = 80 560,00 Fc
```

### Étape 4 — le gain sur la vente courante

```
gain = ⌊76 000 / 1 000⌋ = 76 points
```

### Étape 5 — le solde final

```
1 200 − 760 (utilisés) + 76 (gagnés) = 516 points
```

### Étape 6 — le contrôle de cohérence

```
somme(payments) = 80 560 (Mobile Money) + 7 600 (FIDELITE) = 88 160 = TTC ✓
```

### Étape 7 — la DGI ne voit pas les points

```
POST /api/dgi → payments: [{ type: "MOBILEMONEY", amount: 80 560 }]
```

Les modes de paiement DGI sont un **enum fermé** (`ESPECES`, `MOBILEMONEY`,
`CARTEBANCAIRE`, `VIREMENT`, `CREDIT`, `CHEQUES`) et le rapport Z vérifie
`Σ paiements == TTC` en émettant un warning au-delà de 0,01 d'écart. Un mode
`FIDELITE` dans le payload DGI déclencherait ce warning.

⇒ Le payload DGI ne contient **que l'argent**. Les points sont tracés
uniquement côté POS.

---

## 9. Les paramètres sont globaux (société)

Puisque les points sont utilisables dans **toutes** les boutiques, la valeur du
point doit être **identique partout**. Sinon le client voit son solde valoir
10 000 Fc à la boutique A et 5 000 Fc à la boutique B — incompréhensible et
inexploitable.

```php
// Settings::set() SANS shopId → settings.shop_id IS NULL
(new Settings())->set('fidelite_seuil_fc', '1000', null);
(new Settings())->set('fidelite_valeur_point_fc', '10', null);
(new Settings())->set('fidelite_plafond_pct', '10', null);
(new Settings())->set('fidelite_active', '1', null);
```

> ⚠️ **Piège** : `Settings::get($key, $shopId)` retombe sur la ligne globale si
> aucune valeur boutique n'existe. Donc si on crée par erreur une ligne
> boutique, le fallback **cesse de fonctionner** et chaque boutique aurait sa
> propre valeur → les points ne vaudraient pas la même partout.
> **Il faut donc interdire la création de lignes boutique pour ces clés** (le
> configurateur écrit toujours avec `shopId = null`).

---

## 10. La valeur unitaire est figée dans le ledger

Si la valeur du point change (10 → 12 Fc), les soldes existants changent de
valeur brute. Pour que l'historique reste interprétable, **chaque mouvement
enregistre la valeur unitaire au moment de l'opération** :

```
fidelite_mouvements.valeur_unitaire_fc = 10   (au moment du mouvement)
```

On peut ainsi reconstituer « 500 points gagnés à 10 Fc = 5 000 Fc » même après
un changement de paramètre.

---

## 10 bis. L'import « magasin externe » : le solde est juste, le compteur mentait

`ClientFideliteImportService` applique le delta de points par le **ledger**
(jamais d'`UPDATE` direct sur `solde_points`) et ecrit un mouvement
`ajustement`. **Le solde est donc juste** et la reconciliation
« somme des mouvements = solde du compte » tient.

Ce qui etait faux, c'est le **compteur d'affichage** : l'import passait par
le compteur `gagne` / `utilise`, alors qu'un ajustement d'import n'est ni
un gain ni une utilisation reelle.

| Client | Import | Achat | Affiche avant | Reel |
|---|---|---|---|---|
| Jean Kabore (#170) | +1 500 | +190 | « +1 690 points gagnes » | **190** |
| Marie Ilunga (#171) | +250 | +4 280 | « +4 530 points gagnes » | **4 280** |

Le client importe avec 1 270 points puis ayant achete pour 136 points
affichait « +1 406 points gagnes » — l'ecran mentait sur son engagement.

**Corrige** : l'ajustement ne touche plus aucun compteur (`updateSolde()`
est appelé avec `$compteur = null`). Le solde bouge toujours — c'est le
delta qui est applique — et le ledger garde la trace complete.

**Le retour de `updateSolde()` est desormais controle** : s'il renvoie
`false` (plancher, check-and-set, concurrence), le service leve une
exception au lieu d'ecrire un mouvement pour un solde qui n'a pas bouge.
Sans cela, le ledger et le compte divergeaient en silence.

**Reparation des donnees deja importees** :
`scripts/repair_fidelite_compteurs_import.php` recalcule les compteurs
depuis le ledger. Dry-run par defaut, `--yes` pour appliquer, sauvegarde SQL
dans `backups/` avant toute ecriture.

> ⚠️ Le script ne touche QUE les compteurs. Le solde est verifie et
> signale s'il diverge — une divergence du solde demande un traitement
> du ledger, pas un recalcul de compteur.

> 📌 **Un compteur d'AFFICHAGE n'est pas un fait metier.** `total_gagne`
> veut dire « points gagnes en caisse », pas « points recus ». Un import,
> un ajustement manuel ou une regularisation ne sont pas des gains : les
> compter comme tels gonfle artificiellement le classement des meilleurs
> clients. Corriger le compteur n'exige pas de toucher au solde — ce sont
> deux chiffres differents, et seul le solde est un passif commercial.

## 11. L'expiration des points

Les points expirent-ils ? C'est une vraie question de gestion du passif.

| Option | Effet | Commentaire |
|---|---|---|
| **Aucune expiration** (`expire_mois = 0`) | Le passif grossit sans fin | Simple, mais le client cumule et vide en une fois (le plafond 10 % limite le dégât, mais pas le passif) |
| **Expire après 12 mois** (`expire_mois = 12`) | Passif borné | Un job cron applique la règle chaque nuit |
| **Expire après 24 mois** | Compromis | Moins de pression sur le client, passif borné à 2 ans |

**Implémentation (v1) :** le paramètre `fidelite_expire_mois` existe, la
colonne `fidelite_comptes.expire_le` est posée, et le job
`scripts/expire_fidelite.php` applique la règle. La valeur par défaut est
**0 (pas d'expiration)** : c'est un choix prudent — on n'impose pas une règle
qui fait perdre des points à des clients sans les avoir prévenus.

### Comment ça marche

1. **La date de référence est le DERNIER MOUVEMENT**, pas la création du
   compte : c'est l'activité récente du client qui détermine la validité de
   son solde.
2. **Un achat prolonge la validité** (`Fidelite::prolongerExpiration()`,
   appelé par `SaleController` après les mouvements). Les points « en cours
   d'utilisation » n'expirent pas pendant que le client achète — c'est ce qui
   rend la règle acceptable par le client.
3. **Le solde expiré n'est jamais utilisable** : `Fidelite::getSolde()`
   renvoie 0 si la date est dépassée, même avant que le job ne soit passé.
4. **Le job écrit dans le ledger** (type `expiration`) : l'historique reste
   complet, on n'efface jamais un mouvement.
5. **Le job est idempotent** : le relancer dix fois expire le compte une
   seule fois.

### Lancer le job

```bash
# Simulation (rien n'est écrit) : pour voir ce qui serait expiré
php scripts/expire_fidelite.php --simulation

# Application réelle
php scripts/expire_fidelite.php

# Cron (quotidien, à 2h du matin)
0 2 * * * php /chemin/vers/scripts/expire_fidelite.php
```

### Pour l'activer

Dans `/parametres` → section « Fidélité » → « Validité des points (mois) » :
mettre `12` (ou `0` pour ne pas expirer).

> ⚠️ **Passif à provisionner** : les points en circulation sont une **dette
> commerciale**. L'indicateur « Passif fidélité » de la page `/fidelite` donne
> le montant à provisionner (`points en circulation × valeur du point`).

---

## 12. Récapitulatif

```
GAIN        points = ⌊ HT_commerce / 1000 ⌋          (arrondi vers le bas, JAMAIS round)
            HT_commerce = sous_total_ht − TS
            négatif sur les avoirs (FA/EA)

UTILISATION valeur = points × 10
            max points = min(solde, ⌊10% × HT / 10⌋, ⌊HT / 10⌋)

PLAFOND     10 % du HT de la vente (paramétrable)

EXCLUSIONS  avoirs (négatif), hôtel, recharges, ventes sans client

GLOBAL      valeur du point identique dans toutes les boutiques
             (paramètres société, settings.shop_id IS NULL)

JOURNAL     chaque mouvement au ledger, avec la valeur unitaire du moment
```

---

## 13. Ce qui est implémenté (v1 — 2026-12-06)

### Fichiers

| Fichier | Rôle |
|---|---|
| `migrations/2026_12_05_fidelite.sql` | Tables `fidelite_comptes` + `fidelite_mouvements`, colonnes `clients.code_fidelite`, `ventes.points_utilises` / `ventes.valeur_points_fc` (+ `ventes_archive`), paramètres globaux |
| `app/Services/FideliteService.php` | Moteur de calcul **pur** (sans BDD) : `pointsGagnes()`, `valeurPoints()`, `pointsMaxUtilisables()`, `calculerUtilisation()`, `calculerGain()` |
| `app/models/Fidelite.php` | Couche BDD : comptes, ledger, check-and-set atomique, stats, code de carte |
| `app/controllers/FideliteController.php` | API : `/api/fidelite/solde`, `/comptes`, `/client/code`, `/client/[id]/mouvements`, `/carte/[id]`, `/parametres` |
| `app/views/fidelite.php` | Page de suivi (comptes, mouvements, passif) |
| `public/assets/js/fidelite.js` | Module front : lecture du solde, combo box, panier, ticket |
| `tests/Unit/FideliteServiceTest.php` | 17 tests unitaires sur les calculs |
| `tests/Integration/FideliteIntegrationTest.php` | 10 tests d'intégration (ledger, solde global, annulation) |
| `scripts/verify_fidelite.php` | Vérification CLI du flux complet (35 contrôles) |
| `scripts/verify_fidelite_http.php` | Vérification HTTP des pages et API (21 contrôles) |
| `scripts/expire_fidelite.php` | Job d'expiration des points (cron quotidien, `--simulation` pour prévisualiser) |
| `scripts/verify_fidelite_expiration.php` | Vérification CLI de l'expiration (13 contrôles) |

### Points d'intégration

| Point | Fichier | Ce qui se passe |
|---|---|---|
| Gain + utilisation | `SaleController::create()` | Dans la **transaction de la vente** : utilisation d'abord (check-and-set), gain ensuite |
| Annulation | `SaleController::delete()` | 2 mouvements compensatoires (`annulation_utilisation`, `annulation_gain`) |
| Clôture de caisse | `SaleController::cloture()` | `FIDELITE` **exclu** des encaissements, sorti à part (`points_utilises_total`) |
| Rapport Z | `ReportService` | `FIDELITE` exclu de `by_payment_method`, sorti à part (`points_utilises`) |
| Archivage | `scripts/archive_data.php` | Les 2 colonnes de fidélité sont copiées dans `ventes_archive` |
| Expiration | `scripts/expire_fidelite.php` | Job cron : le solde expiré passe à 0, mouvement `expiration` au ledger |
| Validité | `SaleController::create()` | Chaque achat prolonge la date d'expiration du client |
| Ticket JS | `public/assets/js/app.js` | Ligne « Points fidélité » + net à payer + solde restant |
| Ticket serveur | `app/views/facture.php`, `facture-ticket.php` | Ligne lue **depuis la base** (pas recalculée) |
| **Aide au vendeur (net à payer)** | `public/assets/js/caisse-calculatrice.js`, `public/assets/js/app.js`, `app/views/partials/caisse-calculatrice.php`, `app/views/caisse.php` | La calculatrice affiche le TTC facturé **barré** + le **NET À PAYER** et calcule le change sur le net ; le panier barre le TTC en rouge ; un bouton pré-remplit le montant reçu |
| Payload DGI | `public/assets/js/app.js` | La ligne `FIDELITE` est **retirée** avant l'envoi à la DGI |
| Configurateur | `app/views/parametres.php` | Section « Fidélité » (seuil, valeur du point, plafond, validité, activation) |
| **Accès à la page** | `UserPageAccessService` + `routes/web.php` + `header.php` | La clé `fidelite` est dans le catalogue des pages bloquables ; la route déclare la clé (la politique est appliquée par le routeur) ; le lien de la sidebar disparaît si la page est bloquée |
| **Portée de la config** | `FideliteController::updateParametres()` + `SettingsController` | Écriture **super_admin uniquement** ; les paramètres sont **globaux** (`shop_id IS NULL`) ; l'API générique `/api/settings` ne peut pas créer de ligne par boutique |

### Vérifications passées

```
phpunit                                    556 tests OK (29 nouveaux)
phpstan analyse                           12 erreurs, IDENTIQUES à HEAD (aucune nouvelle)
php-cs-fixer (fichiers fidélité)          0 à corriger
scripts/verify_fidelite.php               35/35 OK
scripts/verify_fidelite_http.php          21/21 OK
scripts/verify_fidelite_expiration.php    13/13 OK
scripts/verify_fidelite_acces.php         12/12 OK
scripts/verify_fidelite_perimetre.php     12/12 OK
node --check fidelite.js / app.js         OK
```

### La PORTÉE de la configuration (super_admin vs admin)

Le programme de fidélité est **global** (societe) : les points sont
utilisables dans tous les magasins, donc la valeur du point doit être
identique partout. Les paramètres sont donc écrits avec `shop_id IS NULL`
(valeur société) et la lecture se fait toujours avec `shopId = null`.

| Acteur | Peut lire | Peut écrire | Portée |
|---|---|---|---|
| **super_admin** | ✅ | ✅ | **Toute l'enseigne** — les 5 paramètres, stockés globalement |
| **admin** (auto-manager d'une boutique) | ✅ | ❌ (403) | Aucune : il voit les règles en vigueur mais ne les change pas |
| **vendeur** | ✅ (solde du client en caisse) | ❌ | Aucune |

Les 4 paramètres (`fidelite_seuil_fc`, `fidelite_valeur_point_fc`,
`fidelite_plafond_pct`, `fidelite_expire_mois`, `fidelite_active`) sont
tous de portée identique : **globale**.

> ⚠️ **Piège fermé** : l'API générique `POST /api/settings` écrit les clés
> inconnues avec le `shop_id` de la session. Un admin aurait donc pu créer
> une ligne `fidelite_valeur_point_fc` pour SON magasin — ce qui
> court-circuite le fallback de `Settings::get()` et rend le solde global
> incohérent d'un magasin à l'autre. Ces clés sont désormais exclues de
> cette API (`SettingsController::PARAMETRES_GLOBAUX`).

Vérifié par `scripts/verify_fidelite_perimetre.php` (12 contrôles).

---

## 15. L'aide au vendeur : le net à payer à l'écran

> ⚠️ **Règle structurante** : la remise en points est un mode de
> règlement, pas une remise sur la facture. Le **TTC facturé ne change
> JAMAIS** (`currentTotals.total` part à la DGI et sert de référence au
> contrôle `Σ paiements == TTC`). Ce qui change, c'est l'**affichage** :
> le vendeur doit voir sans calculer de tête ce que le client donne.

### Ce qui a été mis en place

| Écran | Affichage |
|---|---|
| **Panier** | `TOTAL TTC (facturé)` **barré en rouge** + ligne « Points fidélité » + **NET À PAYER** en gros |
| **Calculatrice** | `TOTAL FACTURÉ (TTC)` **barré en rouge** + « Points fidélité » + **NET À PAYER** + bouton « Encaisser le net à payer » |
| **Bloc résultat** | « Montant reçu » / « **Net à payer** » / « MONNAIE À RENDRE » |

Le **change est calculé sur le net à payer** (70 000), pas sur le TTC
(120 000). Sans points appliqués, le code est **rigoureusement inchangé**
(le montant de référence redevient le TTC).

### Le bouton « Encaisser le net à payer »

Il pré-remplit le champ « Montant donné par le client » avec le net à
payer, converti dans l'unité active :

- en **Fc** : le montant exact (70 000) ;
- en **USD** : le net à payer converti au taux DGI du jour, arrondi au
  **centime supérieur** (`ceilCenti`) — un arrondi au plus proche
  perdait quelques Fc et la calculatrice affichait « il manque 6,10 Fc »
  alors que le client avait donné le bon montant.

Le vendeur garde la main : le bouton ne valide rien, il pré-remplit
seulement. La calculatrice se rafraîchit aussi quand le panier ou la
remise change (`CaisseCalculatrice.refresh()`), pour ne jamais montrer
un net à payer périmé.

### Vérifications

```
tests/js/caisse-calculatrice-fidelite.test.js    20/20  (logique, sans navigateur)
tests/js/visual_fidelite_calculatrice.mjs         CDP   (rendu réel dans Chrome)
```

La vérification CDP ouvre une vraie session POS, injecte un panier à
120 000 Fc avec 5 000 points appliqués, ouvre la calculatrice, clique le
bouton et contrôle le DOM (montants, `text-decoration: line-through`,
couleur `rgb(185,28,28)`, message d'insuffisance absent) + capture
d'écran.

---

## 16. Les quatre corrections de la caisse

### 1. « Encaisser ce montant » pré-remplit le CLIENT

Le bouton « Encaisser ce montant » de la calculatrice ouvre le modal
« Informations Facture ». Celui-ci lisait le client dans les champs de
la **barre du panier** (`#client-nom`, `#client-number`…) — qui ne sont
pas renseignés quand le client a été choisi dans le modal de recherche
(c'est exactement le cas du vendeur qui applique des points).

→ `openInvoiceInfoModal()` donne désormais la **priorité à
`posCart.currentClient`** (le client pour lequel les points ont été
pris), et ne se rabat sur les champs du panier qu'à défaut.

En complément, la recherche client dans le modal **synchronise** les
champs de la barre du panier : sans ça, le ticket imprimé affichait un
client vide (ces champs sont lus au moment de l'émission, pas depuis
`posCart.currentClient`).

### 2 & 3. Remise à zéro complète après validation

`posCart.clearCart()` (appelé après une vente validée) remet maintenant
à zéro :

| Élément | Avant | Après |
|---|---|---|
| `currentTotals` | TTC de la vente précédente | `{sous_total_ht:0, tva:0, total:0, taxe_specifique:0}` |
| `Fidelite` (points, solde, actif) | remise de la vente précédente | `resetApresVente()` |
| Sélecteur du modal | « Aucun point » coché | remis à « Aucun point » |
| Zone de remise du panier | visible avec le net à payer | masquée |
| TTC du panier | barré en rouge | normal, libellé « TOTAL TTC » |
| Champ « Montant donné » (calculatrice) | montant de la vente précédente | vide |

C'est `Fidelite.resetApresVente()` qui fait le gros du travail : elle
remet l'état du module ET l'affichage du panier à zéro.

### 4. Bouton de raccourci « Calculatrice » dans le modal

Un bouton « Calculatrice » a été ajouté à l'en-tête « Mode de Paiement »
du modal « Informations Facture ». La calculatrice passe au-dessus du
modal (`z-index: 1050` > 1000) et, quand elle est ouverte **depuis** ce
modal, « Encaisser ce montant » ne le referme plus (il le rouvrirait et
effacerait la saisie du caissier).

### Vérifications

```
tests/js/visual_fidelite_corrections.mjs   17/17  (CDP, rendu réel)
```

Le test CDP simule une vente complète : panier à 120 000 Fc, client avec
5 000 points, ouverture de la calculatrice, clic sur « Encaisser ce
montant », contrôle du client pré-rempli dans le modal, puis
`clearCart()` et contrôle de la remise à zéro complète.

### ⚠️ La page `/fidelite` est dans le catalogue des pages bloquables

La clé `fidelite` fait partie des 14 pages générales de
`UserPageAccessService::CATALOG`. Le super_admin peut donc la bloquer pour un
administrateur précis depuis `/pages-bloquees` :

- la route `Router::get('/fidelite', [...], 'fidelite')` déclare la clé → le
  **routeur** applique la politique (403 si bloquée) ;
- le lien de la sidebar disparaît pour un utilisateur bloqué ;
- la page de repli ne peut jamais être la page bloquée.

Vérifié par `scripts/verify_fidelite_acces.php` (12 contrôles).

### Migration à appliquer

```bash
mysql -u <user> -p<pass> pos_system < migrations/2026_12_05_fidelite.sql
```

---

## 14. Le point qui reste à trancher

| # | Question | Mon avis |
|---|---|---|
| Q1 | Base du gain : `sous_total_ht` (simple, inclut la TS) ou HT − TS (précis) ? | **HT − TS** — sinon on fait gagner des points sur une taxe. Le surcoût est un `SUM()` sur `details_vente`, pattern déjà existant (`Report::tsTotaleSql()`) |
| Q2 | Plafond : 10 % du HT ou du TTC ? | **HT de la FACTURE** (TS incluse) — c'est la seule base qui protège 10 % de ton vrai CA, et la seule qui corresponde à ce que la caisse affiche au caissier (cf. §5.0) |
| Q3 | Plafond à 10 %, 15 % ou 20 % ? | **10 %** — au-delà, sur les petits paniers, la remise ronge la marge. On peut monter à 15 % après 2-3 mois de données réelles |
| Q4 | Durée de validité des points ? | **12 mois**, mais **désactivé par défaut** (`expire_mois = 0`) tant que tu n'as pas communiqué la règle à tes clients. Le job est prêt. |

> ⚠️ Q1 et Q2 sont **déjà appliqués** dans le code : le GAIN sur le HT de
> commerce (HT − TS), le PLAFOND sur le HT de la facture (cf. §5.0 — les
> deux bases sont distinctes depuis le correctif du 2026-12-11). Q3 et Q4
> sont des réglages, modifiables à chaud dans `/parametres` **sans
> redéploiement** (les paramètres sont en base).
