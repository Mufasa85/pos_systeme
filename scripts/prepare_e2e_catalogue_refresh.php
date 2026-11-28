<?php

/**
 * Prépare le scénario E2E du rafraîchissement ciblé du catalogue.
 *
 * Crée :
 *   - une boutique / un vendeur de test ;
 *   - un produit avec un lot et un stock de 10 (le stock tombe à 9 après
 *     la vente du scénario E2E) ;
 *   - une session PHP écrite à la main.
 *
 * Affiche le SESSION_ID et le PRODUCT_ID sur stdout : ce sont les
 * variables d'environnement du test E2E.
 *
 * Usage : php scripts/prepare_e2e_catalogue_refresh.php
 */

require_once dirname(__DIR__) . '/vendor/autoload.php';
require_once dirname(__DIR__) . '/config/config.php';

$pdo = new PDO(
    'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME,
    DB_USER,
    DB_PASS,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

$shopId = (int)$pdo->query('SELECT id FROM shops WHERE actif = 1 ORDER BY id LIMIT 1')->fetch()['id'];
$catRow = $pdo->query("SELECT id FROM categories WHERE shop_id = $shopId LIMIT 1")->fetch();
$catId = $catRow ? (int)$catRow['id'] : 0;
if (!$catId) {
    $pdo->exec("INSERT INTO categories (category, shop_id) VALUES ('E2E CAT', $shopId)");
    $catId = (int)$pdo->lastInsertId();
}

// ── Vendeur ──────────────────────────────────────────────────────────────
$username = 'e2ecat_' . strtolower(bin2hex(random_bytes(4)));
$pdo->prepare(
    "INSERT INTO utilisateurs (nom_utilisateur, mot_de_passe, nom_complet, role, shop_id, actif, acces_caisse)
     VALUES (?, 'x', 'E2E Catalogue', 'vendeur', ?, 1, 1)"
)->execute([$username, $shopId]);
$userId = (int)$pdo->lastInsertId();

// ── Produit + lot ────────────────────────────────────────────────────────
$bc = 'E2ECAT' . strtoupper(bin2hex(random_bytes(3)));
$pdo->prepare(
    'INSERT INTO produits (nom, code_barres, prix, stock, available_stock, category_id, shop_id, taxe_id)
     VALUES (?, ?, 100, 10, 10, ?, ?, 1)'
)->execute(['Produit E2E Refresh', $bc, $catId, $shopId]);
$productId = (int)$pdo->lastInsertId();

$pdo->prepare(
    'INSERT INTO product_batches (product_id, shop_id, batch_number, stock, date_expiration)
     VALUES (?, ?, ?, 10, NULL)'
)->execute([$productId, $shopId, 'LOT-' . $bc]);

// ── Session ──────────────────────────────────────────────────────────────
$sessionId = 'hermescat01';
$sessionFile = rtrim(session_save_path(), '/\\') . DIRECTORY_SEPARATOR . 'sess_' . $sessionId;

file_put_contents($sessionFile, implode('', [
    'user_id|i:' . $userId . ';',
    'role|s:7:"vendeur";',
    'shop_id|i:' . $shopId . ';',
    'nom_utilisateur|s:' . strlen($username) . ':"' . $username . '";',
    'nom_complet|s:13:"E2E Catalogue";',
    'hotel_role|s:4:"none";',
    'acces_caisse|i:1;',
    'last_activity|i:' . time() . ';',
]));

echo "SESSION_ID=" . $sessionId . "\n";
echo "PRODUCT_ID=" . $productId . "\n";
echo "SESSION_DIR=" . rtrim(session_save_path(), '/\\') . "\n";
echo "SHOP_ID=" . $shopId . "\n";
echo "USER_ID=" . $userId . "\n";
