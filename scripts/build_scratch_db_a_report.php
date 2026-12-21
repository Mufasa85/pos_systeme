<?php

/**
 * Construit une base JETABLE pour l'A-rapport à l'échelle
 * « 1 000+ produits / 1 000+ ventes ».
 *
 * ⚠️ Ne JAMAIS pointer sur la base de production : la base ciblee est
 *    explicitement nommee et creee ici.
 *
 * Ce que le jeu reproduit :
 *   - 1 500 PRODUITS répartis sur 3 boutiques (le filtre boutique doit
 *     donc être réellement testé) ;
 *   - 1 500 VENTES étalées sur 3 mois, avec 3 à 8 lignes de détail
 *     chacune (~6 500 lignes de détail) ;
 *   - ~10 % des ventes comportent un RETOUR (quantité négative) → le
 *     filtre « mouvement » de l'A-rapport doit les garder ;
 *   - ~20 % du catalogue SANS AUCUNE vente → ce sont les lignes que
 *     l'A-rapport ne doit plus lister ;
 *   - des prix, taxes et stocks réalistes.
 *
 * Usage : php scripts/build_scratch_db_a_report.php [nom_base] [nb_produits] [nb_ventes]
 */
require_once __DIR__ . '/../config/config.php';

$nomBase = $argv[1] ?? 'pos_scratch_a_report';
$nbProduits = (int)($argv[2] ?? 1500);
$nbVentes = (int)($argv[3] ?? 1500);

if (!preg_match('/^pos_scratch[a-z0-9_]*$/', $nomBase)) {
    fwrite(STDERR, "Nom de base refuse : doit commencer par pos_scratch\n");
    exit(1);
}

$pdo = new PDO(
    sprintf('mysql:host=%s;charset=utf8mb4', DB_HOST),
    DB_USER,
    DB_PASS,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

$pdo->exec("DROP DATABASE IF EXISTS `{$nomBase}`");
$pdo->exec("CREATE DATABASE `{$nomBase}` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci");
$pdo->exec("USE `{$nomBase}`");

echo "Base `{$nomBase}` creee.\n";

// ── Schema (extrait de la base de production, contraintes retirees) ──
$source = new PDO(
    sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', DB_HOST, DB_NAME),
    DB_USER,
    DB_PASS,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

// ⚠️ `hotel_chambres` est requise : l'A-rapport lit les NUITEES d'hotel
// (table `details_vente.ligne_type = 'nuit'`). Sans elle, la requete des
// nuitees echoue sur une table manquante.
// ⚠️ `a_reports` est requise : la GENERATION de l'A-rapport y ecrit
// (periode cloturee + totaux), et l'export relit le dernier actif.
foreach (['shops', 'categories', 'taxes', 'utilisateurs', 'produits', 'ventes', 'details_vente', 'hotel_chambres', 'company_info', 'a_reports'] as $table) {
    $row = $source->query("SHOW CREATE TABLE `{$table}`")->fetch(PDO::FETCH_NUM);
    $create = preg_replace('/,\s*CONSTRAINT\s+`[^`]+`\s+FOREIGN KEY.*$/mi', '', $row[1]);
    $create = preg_replace('/^\s*CONSTRAINT\s+`[^`]+`\s+FOREIGN KEY.*$/mi', '', $create);
    $pdo->exec($create);
}

// ── Chambres d'hotel ────────────────────────────────────────────────
// (l'A-rapport lit les nuitees via `details_vente.ligne_type = 'nuit'`)
// ⚠️ `hotel_chambres` n'a PAS de colonne `shop_id` (cf. schema reel).
$pdo->exec("INSERT INTO hotel_chambres (id, numero, type, prix_base, etat, taxe_id) VALUES
    (901, '901', 'simple', 1000, 'disponible', 2),
    (902, '902', 'double', 2000, 'disponible', 2),
    (903, '903', 'simple', 1500, 'disponible', 2)");
echo "  hotel_chambres : 3\n";

// ── Societe (company_info) ───────────────────────────────────────────
// (lue par Report::getShopInfo() quand aucune boutique n'est selectionnee)
$pdo->exec("INSERT INTO company_info (id, name, isf, address, phone, email, ice, rccm)
    VALUES (1, 'Banc A-Rapport', 'ISF-SOCIETE', 'Adresse test', '000 000 000', 'test@test.cd', 'TEST', 'RCCM-TEST')");
echo "  company_info : 1\n";

// ── Boutiques ────────────────────────────────────────────────────────
$pdo->exec("INSERT INTO shops (id, nom, code, isf, actif) VALUES
    (901, 'Boutique Alpha', 'ALPHA', 'ISF-ALPHA', 1),
    (902, 'Boutique Bravo', 'BRAVO', 'ISF-BRAVO', 1),
    (903, 'Boutique Charlie', 'CHARLIE', 'ISF-CHARLIE', 1)");
echo "  shops : 3\n";

// ── Taxes (Groupe B = 16 %, Groupe A = 0 %) ──────────────────────────
$pdo->exec("INSERT INTO taxes (id, groupe_taxe, etiquette, description, taux) VALUES
    (1, 'Groupe A', 'A', 'Exonere', 0.00),
    (2, 'Groupe B', 'B', 'Taxable 16%', 16.00)");
echo "  taxes : 2\n";

// ── Catégories ───────────────────────────────────────────────────────
$pdo->exec("INSERT INTO categories (id, category, shop_id) VALUES
    (901, 'Boissons', 901), (902, 'Alimentation', 901), (903, 'Hygiene', 901),
    (904, 'Boissons', 902), (905, 'Alimentation', 902), (906, 'Hygiene', 902),
    (907, 'Boissons', 903), (908, 'Alimentation', 903), (909, 'Hygiene', 903)");
echo "  categories : 9\n";

// ── Utilisateur (vendeur des ventes) ────────────────────────────────
$pdo->exec("INSERT INTO utilisateurs (id, nom_utilisateur, mot_de_passe, nom_complet, role, shop_id, actif, acces_caisse, two_factor_enabled)
    VALUES (901, 'vendeur_a', 'x', 'Vendeur Test', 'admin', 901, 1, 1, 0)");
echo "  utilisateurs : 1\n";

// ── Produits ─────────────────────────────────────────────────────────
//
// 20 % du catalogue est volontairement SANS aucune vente : ce sont les
// lignes que l'A-rapport (avant le lot R1) listait à zéro.
$produits = [];
$premierIdProduit = 1000;
for ($i = 0; $i < $nbProduits; $i++) {
    $id = $premierIdProduit + $i;
    $shop = 901 + ($i % 3);
    $categorie = 901 + (($i % 9));
    $taxe = ($i % 5 === 0) ? 1 : 2;
    $prix = round(500 + ($i % 40) * 250, 2);
    $stock = round(10 + ($i % 90), 0);
    // Code-barres EAN-13 : 13 chiffres → le piège Excel (date) est exercised.
    $code = sprintf('%013d', 3000000000000 + $i);
    // ⚠️ Variable distincte de `$nom` (le nom de la BASE) : sinon le nom
    // du produit ecrase le nom de la base a la fin du script.
    $nomProduit = 'Article ' . $i . ' categorie ' . $categorie;
    $produits[] = [$id, $code, $nomProduit, $categorie, $shop, $prix, $stock, $taxe];
}

$stmt = $pdo->prepare('INSERT INTO produits
    (id, code_barres, nom, category_id, shop_id, prix, stock, stock_minimum, taxe_id, product_type, remise_type, remise_value, taxe_specifique_type, taxe_specifique_value, available_stock)
    VALUES (?, ?, ?, ?, ?, ?, ?, 5, ?, "unite", "%", 0, "%", 0, ?)');
foreach ($produits as [$id, $code, $nomProduit, $categorie, $shop, $prix, $stock, $taxe]) {
    $stmt->execute([$id, $code, $nomProduit, $categorie, $shop, $prix, $stock, $taxe, $stock]);
}
echo '  produits : ' . count($produits) . "\n";

// ── Ventes + lignes de détail ────────────────────────────────────────
//
// 80 % des produits sont vendus ; 20 % restent invendus.
// Chaque vente porte 3 a 8 lignes ; 10 % des ventes comportent un retour.
$produitsVendus = array_slice($produits, 0, (int)($nbProduits * 0.8));
$nbProduitsVendus = count($produitsVendus);

$stmtVente = $pdo->prepare('INSERT INTO ventes
    (numero_facture, invoice_type, est_hotel, sous_total_ht, tva, total, payments, vendeur_id, shop_id, date, client_id, type_vente, store_isf)
    VALUES (?, "FV", 0, ?, ?, ?, ?, 901, ?, ?, NULL, "product", "ISF-TEST")');

$stmtDetail = $pdo->prepare('INSERT INTO details_vente
    (vente_id, ligne_type, libelle, produit_id, quantite, prix, remise_type, remise_value, taxe_specifique_type, taxe_specifique_value, tax_rate, tax_etiquette, tax_groupe)
    VALUES (?, "produit", ?, ?, ?, ?, "%", 0, "%", 0, ?, ?, ?)');

$totalDetail = 0;
$totalRetours = 0;

// ⚠️ L'id de la vente est celui REELLEMENT attribue par MySQL
// (AUTO_INCREMENT) : on le recupere apres l'INSERT. Inventer un id
// (5000, 5001, …) produirait des lignes de detail orphelines, et
// l'A-rapport ne verrait AUCUNE vente (la jointure ne trouve rien).
$premierIdVente = (int) $pdo->query(
    "SELECT AUTO_INCREMENT FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'ventes'"
)->fetchColumn();

// On force l'AUTO_INCREMENT a cette valeur : sans ca, MySQL attribue
// l'id 1 a la premiere vente et ignore l'id que l'on insere.
$pdo->exec('ALTER TABLE ventes AUTO_INCREMENT = ' . (int) $premierIdVente);

for ($v = 0; $v < $nbVentes; $v++) {
    $idVente = $premierIdVente + $v;
    $shop = 901 + ($v % 3);

    // Date etalee sur 3 mois, du plus ancien au plus recent.
    $jour = intdiv($v * 90, max(1, $nbVentes));
    $date = date('Y-m-d H:i:s', strtotime('-' . (90 - $jour) . ' days') + ($v % 12) * 3600);

    $nbLignes = 3 + ($v % 6);
    $estRetour = ($v % 10 === 0);

    $ht = 0.0;
    $tva = 0.0;
    $lignes = [];

    for ($l = 0; $l < $nbLignes; $l++) {
        $produit = $produitsVendus[($v * 7 + $l * 13) % $nbProduitsVendus];
        // ⚠️ Variable distincte de `$nom` (le nom de la BASE).
        [$idProduit, , $nomProduit, , , $prix, , $taxe] = $produit;

        // La 1re ligne de 10 % des ventes est un RETOUR (quantite negative).
        $quantite = ($estRetour && $l === 0) ? -(1 + ($v % 3)) : (1 + (($v + $l) % 4));

        $lignes[] = [$idProduit, $nomProduit, $quantite, (float)$prix, (float)$taxe];
        $ht += $quantite * (float)$prix;
        $tva += $quantite * (float)$prix * ((float)$taxe === 16.0 ? 0.16 : 0.0);
    }

    $ht = round($ht, 2);
    $tva = round($tva, 2);

    $stmtVente->execute([
        'BENCH-' . str_pad((string)$v, 6, '0', STR_PAD_LEFT),
        $ht,
        $tva,
        round($ht + $tva, 2),
        json_encode([['type' => 'ESPECES', 'amount' => round($ht + $tva, 2)]]),
        $shop,
        $date,
    ]);

    // L'INSERT a reellement utilise $idVente (on l'a impose via l'id
    // AUTO_INCREMENT demarre a $premierIdVente) : on le verifie une fois
    // pour toutes, pas a chaque ligne.
    if ($v === 0) {
        $idReel = (int) $pdo->lastInsertId();
        if ($idReel !== $idVente) {
            fwrite(STDERR, "Erreur : id de vente attendu {$idVente}, obtenu {$idReel}.\n");
            exit(1);
        }
    }

    foreach ($lignes as [$idProduit, $nomProduit, $quantite, $prix, $taxe]) {
        $taux = ((float)$taxe === 16.0) ? 16.0 : 0.0;
        $stmtDetail->execute([
            $idVente,
            $nomProduit,
            $idProduit,
            $quantite,
            $prix,
            $taux,
            $taux === 16.0 ? 'B' : 'A',
            $taux === 16.0 ? 'Groupe B' : 'Groupe A',
        ]);
        $totalDetail++;
        if ($quantite < 0) {
            $totalRetours++;
        }
    }
}

echo '  ventes : ' . $nbVentes . "\n";
echo '  details_vente : ' . $totalDetail . ' (dont ' . $totalRetours . " retours)\n";

// ── Contrôle de volume ──────────────────────────────────────────────
$produitsSansVente = (int)$pdo->query(
    'SELECT COUNT(*) FROM produits p
     LEFT JOIN details_vente dv ON dv.produit_id = p.id
     WHERE dv.id IS NULL'
)->fetchColumn();
$produitsAvecMouvement = (int)$pdo->query(
    'SELECT COUNT(DISTINCT produit_id) FROM details_vente'
)->fetchColumn();

echo "\n--- CONTROLE ---\n";
echo "  produits avec mouvement   : {$produitsAvecMouvement}\n";
echo "  produits SANS mouvement   : {$produitsSansVente}\n";
echo "  (l'A-rapport ne doit lister QUE les " . $produitsAvecMouvement . " premiers)\n";

echo "\nBase scratch prete : `{$nomBase}`\n";
echo "Pour l'interroger : DB_NAME={$nomBase} php scripts/...\n";
