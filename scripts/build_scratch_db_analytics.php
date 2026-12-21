<?php

/**
 * Construit une base JETABLE « supermarché » pour mesurer la page
 * `/analytics` (et le dashboard).
 *
 * Ce que le jeu reproduit :
 *   - 50 000 PRODUITS répartis sur 4 boutiques (le filtre boutique doit
 *     donc être réellement testé) ;
 *   - 66 666 lots (≈ 1,33 par produit) ;
 *   - 60 000 VENTES étalées sur 365 jours, 3 à 8 lignes de détail chacune
 *     (330 000 lignes de détail) ;
 *   - 5 % des ventes sont des RECHARGES (`ventes.service` renseigné) ;
 *   - 5 000 clients répartis sur les 4 boutiques ;
 *   - 20 vendeurs.
 *
 * ⚠️ Ne JAMAIS pointer sur la base de production : le nom est FORCÉ en
 *    `pos_scratch*` et le script refuse tout autre préfixe.
 *
 * Tout le volume est généré EN SQL (CTE récursives) : aucune boucle PHP,
 * le script tourne en quelques secondes.
 *
 * Usage :
 *   php scripts/build_scratch_db_analytics.php
 *   php scripts/build_scratch_db_analytics.php 10000 20000   (autre échelle)
 */
require_once dirname(__DIR__) . '/config/config.php';

$nomBase = 'pos_scratch_analytics';
$nbProduits  = (int)($argv[1] ?? 50000);
$nbVentes    = (int)($argv[2] ?? 60000);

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

$source = new PDO(
    sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', DB_HOST, DB_NAME),
    DB_USER,
    DB_PASS,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

$pdo->exec("DROP DATABASE IF EXISTS `{$nomBase}`");
$pdo->exec("CREATE DATABASE `{$nomBase}` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci");
$pdo->exec("USE `{$nomBase}`");
$pdo->exec('SET SESSION cte_max_recursion_depth = 300000');

echo "Base jetable `{$nomBase}` creee.\n";

// ── Schema (extrait de la base de production, contraintes retirees) ──
$tables = [
    'shops', 'categories', 'taxes', 'type_client', 'utilisateurs', 'clients',
    'produits', 'product_batches', 'ventes', 'details_vente',
    'ventes_archive', 'details_vente_archive',
    'hotel_chambres', 'hotel_sejours',
];
foreach ($tables as $table) {
    $row = $source->query("SHOW CREATE TABLE `{$table}`")->fetch(PDO::FETCH_NUM);
    if (!$row) {
        echo "  (absente) {$table}\n";
        continue;
    }
    // On retire les contraintes de cle etrangere : l'ordre de copie peut
    // ne pas respecter les dependances.
    $create = preg_replace('/,\s*CONSTRAINT\s+`[^`]+`\s+FOREIGN KEY.*$/mi', '', $row[1]);
    $create = preg_replace('/^\s*CONSTRAINT\s+`[^`]+`\s+FOREIGN KEY.*$/mi', '', $create);
    $pdo->exec($create);
}
echo "schema copie.\n";

// ── Referentiels ────────────────────────────────────────────────────
$pdo->exec("INSERT INTO shops (id, nom, code, isf, homologation, actif) VALUES
    (1,'Boutique 1','B1','ISF-1',1,1),(2,'Boutique 2','B2','ISF-2',1,1),
    (3,'Boutique 3','B3','ISF-3',1,1),(4,'Boutique 4','B4','ISF-4',1,1)");
$pdo->exec("INSERT INTO taxes (id, groupe_taxe, etiquette, description, taux) VALUES
    (1,'Groupe A','A','Exonere',0.00),(2,'Groupe B','B','Taxable 16%',16.00)");
$pdo->exec("INSERT INTO type_client (id, code, description) VALUES (1,'PP','Particulier'),(2,'PM','PME')");
// ── Categories : 3 par boutique, et CHAQUE produit a une categorie de
//    SA boutique. Le banc doit comparer l'ancien chemin et le nouveau
//    chemin SUR LE MEME JEU : un jeu volontairement croise (produit d'une
//    boutique, categorie d'une autre) est traite A PART (section E) car il
//    expose le piege B — ce n'est pas un defaut du nouveau code.
// ──────────────────────────────────────────────────────────────────────
$pdo->exec("INSERT INTO categories (id, category, shop_id) VALUES
    (1,'Boissons',1),(2,'Alimentation',1),(3,'Hygiene',1),
    (4,'Boissons',2),(5,'Alimentation',2),(6,'Hygiene',2),
    (7,'Boissons',3),(8,'Alimentation',3),(9,'Hygiene',3),
    (10,'Boissons',4),(11,'Alimentation',4),(12,'Hygiene',4)");
$pdo->exec("INSERT INTO utilisateurs (id, nom_utilisateur, mot_de_passe, nom_complet, role, shop_id, actif,
        acces_caisse, acces_produits, acces_historique, acces_pressing, acces_analytics, acces_paie, two_factor_enabled)
    WITH RECURSIVE s(n) AS (SELECT 1 UNION ALL SELECT n+1 FROM s WHERE n < 20)
    SELECT n, CONCAT('vendeur', n), 'x', CONCAT('Vendeur ', n), 'admin', 1 + (n % 4), 1, 1,1,1,1,1,1, 0 FROM s");
$pdo->exec("INSERT INTO clients (id, numero, nom_client, code_client, type_client_id, shop_id)
    WITH RECURSIVE s(n) AS (SELECT 1 UNION ALL SELECT n+1 FROM s WHERE n < 5000)
    SELECT n, CONCAT('099', LPAD(n,7,'0')), CONCAT('Client ', n), CONCAT('CLI-', LPAD(n,5,'0')), 1, 1 + (n % 4) FROM s");
echo "referentiels poses.\n";

// ── Produits ────────────────────────────────────────────────────────
//
// ⚠️ La categorie d'un produit est ALWAYS celle de SA boutique :
//    `cat = 1 + ((n % 4) * 3) + (n % 3)`.
//
// ⚠️ Le PRIX est derivé de l'id, donc chaque produit a un prix DISTINCT.
//    Sinon tous les produits du top 10 sont a EX-AEQUO (mesuré : 10
//    produits a 92 250 Fc), et la comparaison positionnelle « rang par
//    rang » devient arbitraire : deux tris valides sur le meme jeu donnent
//    des ordres differents. Un jeu sans ex-aequo permet de comparer les
//    RANGS, ce qui est plus fort que de comparer les ensembles.
//
// ⚠️ La boutique d'un produit est CELLE DE SES VENTES : un caissier ne
//    vend pas le catalogue d'une autre boutique. La production contient
//    1 ligne sur 122 qui le fait (vente 2026/000027, boutique 1, produit
//    « Black Label » boutique 2) — c'est une anomalie de donnees, pas la
//    norme, et elle est traitee a part (section E).
$pdo->exec("INSERT INTO produits (id, code_barres, nom, category_id, shop_id, prix, stock, stock_minimum, taxe_id,
        product_type, remise_type, remise_value, taxe_specifique_type, taxe_specifique_value, available_stock)
    WITH RECURSIVE s(n) AS (SELECT 1 UNION ALL SELECT n+1 FROM s WHERE n < {$nbProduits})
    SELECT n, LPAD(3000000000000 + n, 13, '0'), CONCAT('Article ', n),
           1 + ((n % 4) * 3) + (n % 3), 1 + (n % 4), 500 + (n * 37 % 4000), 10 + (n % 90), 5,
           IF(n % 5 = 0, 1, 2), 'unite', '%', 0, '%', 0, 10 + (n % 90)
    FROM s");
echo '  produits : ' . $pdo->query('SELECT COUNT(*) FROM produits')->fetchColumn() . "\n";

// ── Lots : 1 par produit + 1 de plus pour un tiers du catalogue ─────
$pdo->exec("INSERT INTO product_batches (product_id, stock, date_expiration)
    WITH RECURSIVE s(n) AS (SELECT 1 UNION ALL SELECT n+1 FROM s WHERE n < {$nbProduits})
    SELECT n, 5, DATE_ADD(CURDATE(), INTERVAL 30 DAY) FROM s");
$pdo->exec('INSERT INTO product_batches (product_id, stock, date_expiration)
    WITH RECURSIVE s(n) AS (SELECT 1 UNION ALL SELECT n+1 FROM s WHERE n < ' . intdiv($nbProduits, 3) . ')
    SELECT n*3, 5, DATE_ADD(CURDATE(), INTERVAL 90 DAY) FROM s');
echo '  lots : ' . $pdo->query('SELECT COUNT(*) FROM product_batches')->fetchColumn() . "\n";

// ── Ventes ──────────────────────────────────────────────────────────
$pdo->exec("INSERT INTO ventes (id, numero_facture, invoice_type, est_hotel, sous_total_ht, tva, total, payments,
        vendeur_id, shop_id, date, client_id, type_vente, service, store_isf)
    WITH RECURSIVE s(n) AS (SELECT 1 UNION ALL SELECT n+1 FROM s WHERE n < {$nbVentes})
    SELECT n, CONCAT('FAC-', LPAD(n, 6, '0')), 'FV', 0, 0, 0, 0, NULL,
           1 + (n % 20), 1 + (n % 4),
           DATE_ADD(DATE_SUB(NOW(), INTERVAL 365 DAY), INTERVAL FLOOR(n * 365 / {$nbVentes}) DAY),
           1 + (n % 5000), 'product',
           IF(n % 20 = 0, 'Electricite', NULL),
           CONCAT('ISF-', 1 + (n % 4))
    FROM s");
echo '  ventes : ' . $pdo->query('SELECT COUNT(*) FROM ventes')->fetchColumn() . "\n";

// ── Lignes de detail : 3 a 8 par vente ───────────────────────────────
//
// ⚠️ Le produit vendu est celui de LA BOUTIQUE de la vente : le caissier
//    vend le catalogue de SA boutique.
//
//    Les ids de produits sont orientes par la boutique : l'id `p` est dans
//    la boutique `1 + (p % 4)`. Pour vendre un produit de la boutique
//    `1 + (v.n % 4)`, il faut donc un id dont le reste modulo 4 vaut
//    `v.n % 4` — d'ou l'offset `(v.n % 4) + 4 * k`.
//
//    (Un premier jet du generateur ne faisait pas ce decalage : les ventes
//    vendaient alors des produits d'autres boutiques, et l'ancien chemin
//    les classait « Non categorise » — un faux ecart que le banc a revele.)
$pdo->exec("INSERT INTO details_vente (vente_id, ligne_type, libelle, produit_id, quantite, prix,
        remise_type, remise_value, taxe_specifique_type, taxe_specifique_value, tax_rate, tax_etiquette, tax_groupe)
    WITH RECURSIVE v(n) AS (SELECT 1 UNION ALL SELECT n+1 FROM v WHERE n < {$nbVentes}),
                 l(k) AS (SELECT 0 UNION ALL SELECT k+1 FROM l WHERE k < 7),
                 det AS (SELECT v.n, l.k,
                                (v.n % 4) + 4 * (((v.n * 7 + l.k * 13) % " . (intdiv($nbProduits, 4) - 1) . ") + 1) AS pid
                         FROM v JOIN l ON l.k < (3 + (v.n % 6)))
    SELECT det.n, 'produit', CONCAT('Article ', det.pid), det.pid,
           1 + ((det.n + det.k) % 4),
           500 + (det.pid * 37 % 4000),
           '%', 0, '%', 0,
           IF(det.pid % 5 = 0, 0, 16),
           IF(det.pid % 5 = 0, 'A', 'B'),
           IF(det.pid % 5 = 0, 'Groupe A', 'Groupe B')
    FROM det");
echo '  details : ' . $pdo->query('SELECT COUNT(*) FROM details_vente')->fetchColumn() . "\n";

// ── Totaux des ventes recalcules depuis LEURS lignes ────────────────
$pdo->exec('UPDATE ventes v
    JOIN (SELECT dv.vente_id AS vid,
                 SUM(dv.quantite * dv.prix) AS ht,
                 SUM(dv.quantite * dv.prix * dv.tax_rate / 100) AS tva
          FROM details_vente dv GROUP BY dv.vente_id) x ON x.vid = v.id
    SET v.sous_total_ht = ROUND(x.ht, 2), v.tva = ROUND(x.tva, 2), v.total = ROUND(x.ht + x.tva, 2)');
echo "totaux recalcules.\n";

// ── Statistiques finales ────────────────────────────────────────────
foreach (['produits', 'product_batches', 'ventes', 'details_vente', 'clients'] as $t) {
    printf("  %-16s %d\n", $t, (int)$pdo->query("SELECT COUNT(*) FROM `$t`")->fetchColumn());
}
echo "ventes par boutique :\n";
foreach ($pdo->query('SELECT shop_id, COUNT(*) c FROM ventes GROUP BY shop_id ORDER BY shop_id')->fetchAll(PDO::FETCH_ASSOC) as $r) {
    printf("  boutique %s : %d ventes\n", $r['shop_id'], $r['c']);
}

// Les statistiques doivent etre FRAICHES : sans ca, l'optimiseur ignore
// les index fraichement crees (mesure : 133 ms au lieu de 0,67 ms).
foreach (['ventes', 'details_vente', 'produits'] as $t) {
    $pdo->query("ANALYZE TABLE `$t`")->fetchAll();
}

echo "OK — base jetable prete (mesurez avec scripts/perf_bench_analytics.php).\n";
