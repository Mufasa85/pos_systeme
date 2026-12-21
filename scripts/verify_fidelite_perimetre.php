<?php

/**
 * Vérification de la PORTÉE des paramètres de fidélité par rôle.
 *
 * Le programme de fidélité est GLOBAL (societe) : les points sont
 * utilisables dans tous les magasins. Ce script vérifie que :
 *
 *   1. un SUPER_ADMIN peut écrire les paramètres, et ils sont stockés
 *      GLOBAUX (`shop_id IS NULL`) ;
 *   2. un simple ADMIN ne peut PAS les écrire (403) ;
 *   3. un simple ADMIN ne voit PAS la section dans /parametres ;
 *   4. l'API générique `/api/settings` ne peut PAS créer de ligne de
 *      fidélité par boutique (ce qui casserait le solde global).
 *
 * Usage : DB_NAME=pos_systeme_test php scripts/verify_fidelite_perimetre.php
 */

require_once dirname(__DIR__) . '/vendor/autoload.php';
require_once dirname(__DIR__) . '/app/core/Database.php';
require_once dirname(__DIR__) . '/config/config.php';

use App\Core\Database;
use App\Models\Fidelite;
use App\Models\Settings;

// ⚠️ Les contrôleurs appellent `header()` : en CLI, PHP avertit
// « Cannot modify header information » dès que la sortie a commencé.
// On masque ces avertissements (ils n'ont aucun sens en CLI) ET on
// bufferise la sortie du script.
@ini_set('display_errors', '0');
error_reporting(E_ALL & ~E_WARNING & ~E_NOTICE);
ob_start();

$db = Database::getInstance();
$pdo = $db->getConnection();

$erreurs = 0;
$ok = 0;

/**
 * Émet un texte ET vide le buffer de sortie (cf. verify_fidelite.php).
 */
function emit(string $texte): void
{
    echo $texte;
    while (ob_get_level() > 1) {
        ob_end_flush();
    }
    if (ob_get_level() > 0) {
        ob_flush();
        flush();
    }
}

function verifier(string $libelle, bool $condition, string $detail = ''): void
{
    global $erreurs, $ok;

    if ($condition) {
        $ok++;
        emit("  [OK]   $libelle\n");
    } else {
        $erreurs++;
        emit("  [ECHEC] $libelle" . ($detail !== '' ? " — $detail" : '') . "\n");
    }
}

/**
 * Appelle un controleur avec une session simulee et capture la sortie.
 */
function capturer(callable $fn): array
{
    ob_start();
    try {
        $fn();
    } catch (\Throwable $e) {
        ob_end_clean();
        return ['success' => false, 'exception' => $e->getMessage()];
    }
    $out = ob_get_clean();
    $json = json_decode($out, true);

    return is_array($json) ? $json : ['success' => false, 'raw' => substr($out, 0, 300)];
}

// ── Jeu de données ─────────────────────────────────────────────────────
emit("\n=== Préparation ===\n");

$shopId = (int) $pdo->query('SELECT id FROM shops ORDER BY id LIMIT 1')->fetchColumn();
if ($shopId <= 0) {
    emit("  [SKIP] Aucune boutique.\n");
    exit(0);
}

$adminName = 'fida_' . strtoupper(bin2hex(random_bytes(4)));
$pdo->prepare(
    'INSERT INTO utilisateurs (nom_utilisateur, mot_de_passe, nom_complet, role, shop_id, actif, acces_caisse, two_factor_enabled)
     VALUES (?, ?, "Admin Test Fidelite", "admin", ?, 1, 1, 0)'
)->execute([$adminName, password_hash('x', PASSWORD_DEFAULT), $shopId]);
$adminId = (int) $pdo->lastInsertId();

$superName = 'fids_' . strtoupper(bin2hex(random_bytes(4)));
$pdo->prepare(
    'INSERT INTO utilisateurs (nom_utilisateur, mot_de_passe, nom_complet, role, shop_id, actif, acces_caisse, two_factor_enabled)
     VALUES (?, ?, "Super Admin Test Fidelite", "super_admin", ?, 1, 1, 0)'
)->execute([$superName, password_hash('x', PASSWORD_DEFAULT), $shopId]);
$superId = (int) $pdo->lastInsertId();

emit("  Boutique #$shopId · Admin #$adminId · Super admin #$superId\n");

// Sauvegarde de la valeur initiale
$settings = new Settings();
$valeurInitiale = $settings->get('fidelite_valeur_point_fc', null);

// ══ 1. Le super_admin peut écrire ═════════════════════════════════════
emit("\n=== 1. Le super_admin peut configurer le programme ===\n");

$_SESSION['user_id'] = $superId;
$_SESSION['role'] = 'super_admin';
$_SESSION['shop_id'] = $shopId;
$_SESSION['nom_complet'] = 'Super Admin Test';

$GLOBALS['__BODY__'] = json_encode([
    'seuil_fc' => 1000,
    'valeur_point_fc' => 12,
    'plafond_pct' => 10,
    'expire_mois' => 12,
    'actif' => true,
]);

$res = capturer(function () {
    (new \App\Controllers\FideliteController())->updateParametres();
});

verifier('L\'écriture est acceptée', ($res['success'] ?? false) === true, json_encode($res));
verifier(
    'La valeur du point enregistrée est 12',
    abs((float) ($res['parametres']['valeur_point'] ?? 0) - 12.0) < 0.01,
    'valeur=' . ($res['parametres']['valeur_point'] ?? '?')
);

$row = $pdo->query(
    'SELECT shop_id FROM settings WHERE setting_key = "fidelite_valeur_point_fc"'
)->fetch(\PDO::FETCH_ASSOC);
verifier(
    'La valeur est stockée GLOBALEMENT (shop_id IS NULL)',
    $row !== false && $row['shop_id'] === null,
    'shop_id=' . var_export($row['shop_id'] ?? 'absent', true)
);

verifier(
    'Le super_admin lit bien la valeur qu\'il a écrite',
    abs((float) (new Fidelite())->getParametres()['valeur_point'] - 12.0) < 0.01
);

// ══ 2. Un simple admin ne peut PAS écrire ═════════════════════════════
emit("\n=== 2. Un simple admin ne peut PAS configurer le programme ===\n");

$_SESSION['user_id'] = $adminId;
$_SESSION['role'] = 'admin';
$_SESSION['shop_id'] = $shopId;
$_SESSION['nom_complet'] = 'Admin Test';

$GLOBALS['__BODY__'] = json_encode([
    'seuil_fc' => 999,
    'valeur_point_fc' => 999,
    'plafond_pct' => 50,
]);

$res = capturer(function () {
    (new \App\Controllers\FideliteController())->updateParametres();
});

verifier(
    'L\'écriture est REFUSÉE',
    ($res['success'] ?? true) === false,
    json_encode($res)
);
// ⚠️ On compare la valeur DÉCODÉE : `json_encode()` échappe les accents
//    en \uXXXX, donc une recherche sur 'Accès refusé' échouerait.
$message = (string) ($res['error'] ?? '');
verifier(
    'Le motif est un refus d\'accès (super_admin requis)',
    str_contains($message, 'refusé'),
    $message
);

// La valeur n'a pas bougé.
verifier(
    'La valeur du point est INCHANGÉE (12 Fc)',
    abs((float) (new Fidelite())->getParametres()['valeur_point'] - 12.0) < 0.01,
    'valeur=' . (new Fidelite())->getParametres()['valeur_point']
);

// ══ 3. La porte dérobée /api/settings ════════════════════════════════
emit("\n=== 3. L'API générique /api/settings ne peut pas créer de ligne par boutique ===\n");

// Un admin tente d'injecter une clé de fidélité via l'API générique.
// `SettingsController::update()` filtre désormais les paramètres globaux.
$_POST = ['fidelite_valeur_point_fc' => 777];
$_SESSION['user_id'] = $adminId;
$_SESSION['role'] = 'admin';
$_SESSION['shop_id'] = $shopId;

$res = capturer(function () {
    (new \App\Controllers\SettingsController())->update();
});
$_POST = [];

verifier(
    'L\'API générique répond (elle n\'échoue pas)',
    ($res['success'] ?? false) === true,
    json_encode($res)
);

$lignesBoutique = $pdo->query(
    'SELECT COUNT(*) FROM settings WHERE setting_key LIKE "fidelite%" AND shop_id IS NOT NULL'
)->fetchColumn();

verifier(
    'Aucune ligne de fidélité par boutique n\'a été créée',
    (int) $lignesBoutique === 0,
    'lignes par boutique = ' . $lignesBoutique
);

verifier(
    'La valeur globale n\'a pas été modifiée par l\'admin',
    abs((float) (new Fidelite())->getParametres()['valeur_point'] - 12.0) < 0.01,
    'valeur=' . (new Fidelite())->getParametres()['valeur_point']
);

// ══ 4. La section est masquée pour un admin ═══════════════════════════
emit("\n=== 4. La section est masquée pour un simple admin ===\n");

$vue = file_get_contents(dirname(__DIR__) . '/app/views/parametres.php');

// La section doit être encadrée par une condition super_admin ouverte
// AVANT « fidelite-seuil » et fermée APRÈS.
// La condition d'ouverture exacte, telle qu'ecrite dans la vue.
$posOuverture = strpos($vue, "=== 'super_admin'): ?>");
$posChamps    = strpos($vue, 'fidelite-seuil');
$posFermeture = strpos($vue, 'endif; /* super_admin */');

verifier(
    'La section est encadrée par une condition super_admin',
    $posOuverture !== false && $posFermeture !== false
        && $posOuverture < $posChamps && $posFermeture > $posChamps,
    "ouverture={$posOuverture} champs={$posChamps} fermeture={$posFermeture}"
);

verifier(
    'La condition est appliquée AVANT la section',
    strpos($vue, "super_admin') : ?>") < strpos($vue, 'fidelite-seuil'),
    'l\'ouverture du bloc est après la section'
);

// ── Nettoyage ──────────────────────────────────────────────────────────
emit("\n=== Nettoyage ===\n");

$settings->set('fidelite_valeur_point_fc', (string) $valeurInitiale, null);
$pdo->prepare('DELETE FROM utilisateurs WHERE id IN (?, ?)')->execute([$adminId, $superId]);
emit("  Données de test supprimées.\n");

emit("\n" . str_repeat('=', 60) . "\n");
emit("  RESULTAT : $ok verification(s) OK, $erreurs echec(s)\n");
emit(str_repeat('=', 60) . "\n");

exit($erreurs > 0 ? 1 : 0);
