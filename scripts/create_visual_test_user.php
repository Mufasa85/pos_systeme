<?php

/**
 * Crée un compte de test ET affiche directement la ligne de commande
 * `node scripts/verify_fidelite_visual.mjs <user> <pass> <base>` prête
 * à copier.
 *
 * Usage : php scripts/create_visual_test_user.php [motDePasse] [baseUrl]
 */

require_once dirname(__DIR__) . '/config/config.php';

$motDePasse = $argv[1] ?? 'fidvisual123';
$base = $argv[2] ?? 'http://127.0.0.1:8000';
$nomUtilisateur = 'fidvis_' . strtolower(bin2hex(random_bytes(4)));

$pdo = new PDO(
    'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
    DB_USER,
    DB_PASS,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

$pdo->prepare(
    'INSERT INTO utilisateurs (nom_utilisateur, mot_de_passe, nom_complet, role, shop_id, actif, acces_caisse, two_factor_enabled)
     VALUES (?, ?, "Verification visuelle Fidelite", "super_admin", NULL, 1, 1, 0)'
)->execute([$nomUtilisateur, password_hash($motDePasse, PASSWORD_DEFAULT)]);

echo "USER=" . $nomUtilisateur . "\n";
echo "PASS=" . $motDePasse . "\n";
echo "ID=" . $pdo->lastInsertId() . "\n";
echo "RUN=node scripts/verify_fidelite_visual.mjs " . $nomUtilisateur . " " . $motDePasse . " " . $base . "\n";
