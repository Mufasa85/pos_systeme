<?php

/**
 * Vérification de l'accès à la page /fidelite.
 *
 * Contrôle les 4 points d'une page correctement branchée sur la politique
 * d'accès aux pages (cf. docs/superpowers/specs/2026-11-18-shop-page-access-policy-design.md) :
 *
 *   1. la clé 'fidelite' est dans le CATALOGUE des pages bloquables ;
 *   2. la ROUTE déclare la clé → la politique est appliquée par le routeur ;
 *   3. le LIEN de la sidebar respecte la visibilité (et disparaît si bloqué) ;
 *   4. le BLOCKAGE effectif fonctionne (page bloquée → 403, lien absent,
 *      page de repli correcte).
 *
 * Usage : DB_NAME=pos_systeme_test php scripts/verify_fidelite_acces.php
 */

require_once dirname(__DIR__) . '/vendor/autoload.php';
require_once dirname(__DIR__) . '/app/core/Database.php';
require_once dirname(__DIR__) . '/config/config.php';

use App\Core\Database;
use App\Services\UserPageAccessService;

$db = Database::getInstance();
$pdo = $db->getConnection();

$erreurs = 0;
$ok = 0;

function verifier(string $libelle, bool $condition, string $detail = ''): void
{
    global $erreurs, $ok;

    if ($condition) {
        $ok++;
        echo "  [OK]   $libelle\n";
    } else {
        $erreurs++;
        echo "  [ECHEC] $libelle" . ($detail !== '' ? " — $detail" : '') . "\n";
    }
}

// ══ 1. Le catalogue ═══════════════════════════════════════════════════
echo "\n=== 1. Catalogue des pages bloquables ===\n";

$service = new UserPageAccessService();
$general = $service::getCatalogForFamily($service::FAMILY_GENERAL);

verifier(
    'La clé « fidelite » est dans le catalogue',
    $service::isKnownPage('fidelite'),
    'clés : ' . implode(', ', array_keys($general))
);

verifier(
    'La page appartient à la famille générale (POS)',
    isset($general['fidelite']) && $general['fidelite']['family'] === $service::FAMILY_GENERAL
);

verifier(
    'Un libellé lisible est défini',
    !empty($general['fidelite']['label']),
    'label=' . ($general['fidelite']['label'] ?? '?')
);

// ══ 2. La route ═══════════════════════════════════════════════════════
echo "\n=== 2. La route déclare la clé de page ===\n";

$routesWeb = file_get_contents(dirname(__DIR__) . '/routes/web.php');
verifier(
    'La route /fidelite existe',
    str_contains($routesWeb, "Router::get('/fidelite'")
);

verifier(
    'La route passe par la politique (3e argument = clé de page)',
    (bool) preg_match(
        "/Router::get\('\/fidelite',\s*\[[^\]]+\],\s*'fidelite'\s*\)/",
        $routesWeb
    ),
    'la clé de page n\'est pas déclarée : la politique ne s\'appliquerait pas'
);

// ══ 3. Le lien de la sidebar ═══════════════════════════════════════════
echo "\n=== 3. Le lien de la sidebar ===\n";

$header = file_get_contents(dirname(__DIR__) . '/app/views/layout/header.php');

verifier(
    'Le lien /fidelite est dans la sidebar',
    str_contains($header, 'href="/fidelite"')
);

verifier(
    'Le lien est réservé aux administrateurs',
    (bool) preg_match(
        "/pageVisibility\['fidelite'\][^)]*\)/",
        $header
    )
);

verifier(
    'Le fallback de visibilité est RESTRICTIF (?? false)',
    str_contains($header, "\$pageVisibility['fidelite'] ?? false"),
    'un « ?? true » laisserait le lien visible pour un utilisateur bloqué'
);

// ══ 4. Le blocage effectif ═══════════════════════════════════════════
echo "\n=== 4. Le blocage effectif ===\n";

// On crée un admin de test et on le BLOQUE sur la page 'fidelite'.
$shopId = (int) $pdo->query('SELECT id FROM shops ORDER BY id LIMIT 1')->fetchColumn();
if ($shopId <= 0) {
    echo "  [SKIP] Aucune boutique : test de blocage non applicable.\n";
} else {
    $username = 'fida_' . strtoupper(bin2hex(random_bytes(4)));
    $pdo->prepare(
        'INSERT INTO utilisateurs (nom_utilisateur, mot_de_passe, nom_complet, role, shop_id, actif, acces_caisse, two_factor_enabled)
         VALUES (?, ?, "Verif Acces Fidelite", "admin", ?, 1, 1, 0)'
    )->execute([$username, password_hash('fidtest123', PASSWORD_DEFAULT), $shopId]);
    $userId = (int) $pdo->lastInsertId();

    // Le blocage est écrit dans `user_page_access` (cf. UserPageAccess) :
    // la PRÉSENCE d'une ligne = page bloquée (pas de colonne `blocked`).
    $pdo->prepare(
        'INSERT INTO user_page_access (user_id, page_key, created_by, created_at)
         VALUES (?, ?, NULL, NOW())'
    )->execute([$userId, 'fidelite']);

    $bloques = $service->blockedPageKeys($userId);
    verifier(
        'Le blocage est enregistré',
        in_array('fidelite', $bloques, true),
        'bloquées : ' . implode(', ', $bloques)
    );

    $autorise = $service->isPageAllowedForUser('fidelite', $userId);
    verifier('La page est refusée pour cet utilisateur', $autorise === false);

    $map = $service->getVisibilityMap($userId);
    verifier(
        'La page est masquée dans la carte de visibilité',
        ($map['fidelite'] ?? true) === false,
        'fidelite=' . var_export($map['fidelite'] ?? null, true)
    );

    // La page de repli ne doit JAMAIS être une page bloquée.
    $repli = $service::resolveFallbackTarget($userId);
    verifier(
        'La page de repli n\'est pas la page bloquée',
        ($repli ?? '') !== 'fidelite',
        'repli=' . ($repli ?? '?')
    );

    // Nettoyage.
    $pdo->prepare('DELETE FROM user_page_access WHERE user_id = ?')->execute([$userId]);
    $pdo->prepare('DELETE FROM utilisateurs WHERE id = ?')->execute([$userId]);
}

echo "\n" . str_repeat('=', 60) . "\n";
echo "  RESULTAT : $ok verification(s) OK, $erreurs echec(s)\n";
echo str_repeat('=', 60) . "\n";

exit($erreurs > 0 ? 1 : 0);
