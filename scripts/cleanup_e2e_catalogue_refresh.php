<?php

/**
 * Nettoyage du scénario E2E du rafraîchissement ciblé.
 *
 * Supprime les produits, lots, ventes et utilisateurs créés par
 * `scripts/prepare_e2e_catalogue_refresh.php` (préfixe `E2ECAT` / `e2ecat_`).
 * Les lignes jetables du benchmark de perf sont nettoyées aussi.
 *
 * Usage : php scripts/cleanup_e2e_catalogue_refresh.php
 */

require_once dirname(__DIR__) . '/vendor/autoload.php';
require_once dirname(__DIR__) . '/config/config.php';

$pdo = new PDO(
    'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME,
    DB_USER,
    DB_PASS,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

$shopId = (int)($argv[1] ?? 0);

// ── Produits E2E ─────────────────────────────────────────────────────────
// ⚠️ Tous les préfixes utilisés par les scripts de vérification et de
// benchmark doivent être couverts : un reste de test dans la base LIVE
// est invisible dans le diff et serait découvert plus tard comme une
// anomalie.
$ids = $pdo->query(
    "SELECT id FROM produits
      WHERE code_barres LIKE 'E2ECAT%'
         OR code_barres LIKE 'CNT%'
         OR code_barres LIKE 'VERIFC%'
         OR nom LIKE 'Produit E2E%'
         OR nom LIKE 'Produit Compteur%'
         OR nom LIKE 'Produit Verif%'
         OR nom LIKE 'PERF_RELOAD%'"
)->fetchAll(PDO::FETCH_COLUMN);

if ($ids) {
    $in = implode(',', array_map('intval', $ids));
    $pdo->exec("DELETE FROM product_batches WHERE product_id IN ($in)");
    $pdo->exec("DELETE FROM produits WHERE id IN ($in)");
    echo 'Produits E2E supprimés : ' . count($ids) . "\n";
} else {
    echo "Produits E2E : aucun\n";
}

// ── Utilisateurs E2E ─────────────────────────────────────────────────────
$uids = $pdo->query(
    "SELECT id FROM utilisateurs
      WHERE nom_utilisateur LIKE 'e2ecat_%'
         OR nom_utilisateur LIKE 'cnt_%'
         OR nom_utilisateur LIKE 'verifref_%'
         OR nom_utilisateur LIKE 'veriffall_%'
         OR nom_utilisateur LIKE 'verif_dash_%'
         OR nom_utilisateur LIKE 'verifbadge_%'
         OR nom_utilisateur LIKE 'verifbrowser%'
         OR nom_utilisateur LIKE 'verifjs%'"
)->fetchAll(PDO::FETCH_COLUMN);

if ($uids) {
    $in = implode(',', array_map('intval', $uids));
    $pdo->exec("DELETE FROM details_vente WHERE vente_id IN (SELECT id FROM ventes WHERE vendeur_id IN ($in))");
    $pdo->exec("DELETE FROM ventes WHERE vendeur_id IN ($in)");
    $pdo->exec("DELETE FROM utilisateurs WHERE id IN ($in)");
    echo 'Utilisateurs E2E supprimés : ' . count($uids) . "\n";
} else {
    echo "Utilisateurs E2E : aucun\n";
}

// ── Sessions ─────────────────────────────────────────────────────────────
$savePath = rtrim(session_save_path(), '/\\');
foreach (['hermescat01'] as $sid) {
    $f = $savePath . DIRECTORY_SEPARATOR . 'sess_' . $sid;
    if (is_file($f)) {
        @unlink($f);
        echo "Session $sid supprimée\n";
    }
}

// ── Vérification finale ──────────────────────────────────────────────────
echo "\n--- État final ---\n";
echo 'Produits restants  : ' . $pdo->query('SELECT COUNT(*) c FROM produits')->fetch()['c'] . "\n";
echo 'Utilisateurs restants : ' . $pdo->query('SELECT COUNT(*) c FROM utilisateurs')->fetch()['c'] . "\n";
echo 'Lignes de test restantes : ' . $pdo->query(
    "SELECT COUNT(*) c FROM produits
      WHERE code_barres LIKE 'E2ECAT%' OR code_barres LIKE 'CNT%'
         OR code_barres LIKE 'VERIFC%' OR nom LIKE 'Produit E2E%'
         OR nom LIKE 'Produit Compteur%' OR nom LIKE 'Produit Verif%'
         OR nom LIKE 'PERF_RELOAD%'"
)->fetch()['c'] . "\n";
