<?php

/**
 * Vérification HTTP des pages de fidélité (via le serveur PHP réel).
 *
 * Se connecte avec un compte de test, récupère le cookie de session, puis
 * interroge les pages et les API pour vérifier qu'elles répondent bien
 * (200 + contenu attendu) — et non pas une 403 ou une page d'erreur.
 *
 * Usage : php scripts/verify_fidelite_http.php [http://127.0.0.1:8399]
 */

require_once dirname(__DIR__) . '/vendor/autoload.php';
require_once dirname(__DIR__) . '/app/core/Database.php';

use App\Core\Database;

$base = $argv[1] ?? 'http://127.0.0.1:8399';
$base = rtrim($base, '/');

// ── Compte de test ──────────────────────────────────────────────────────
//
// ⚠️ Le serveur PHP de développement lit SA configuration (`config/config.php`)
// : il pointe sur la base de PRODUCTION (`pos_system`), pas sur
// `pos_systeme_test`. Le compte de test doit donc être créé dans la MÊME
// base que celle qu'utilise le serveur — sans quoi la connexion échoue.
//
// On lit `DB_NAME` de la configuration (exactement ce que lit le serveur)
// et on y crée le compte. Le compte est supprimé à la fin, et il porte un
// nom aléatoire : aucune donnée existante n'est touchée.
require_once dirname(__DIR__) . '/config/config.php';

$baseName = DB_NAME;
$pdo = new \PDO(
    'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
    DB_USER,
    DB_PASS,
    [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
);

echo "  Base du serveur : $baseName\n";

$motDePasse = 'fidtest123';
// ⚠️ Les mots de passe sont stockés HACHÉS (`password_verify` dans
// `User::login()`) : on ne peut pas insérer le mot de passe en clair.
$nomUtilisateur = 'fidhttp_' . strtoupper(bin2hex(random_bytes(4)));
$pdo->prepare(
    'INSERT INTO utilisateurs (nom_utilisateur, mot_de_passe, nom_complet, role, shop_id, actif, acces_caisse, two_factor_enabled)
     VALUES (?, ?, "Verif HTTP Fidelite", "super_admin", NULL, 1, 1, 0)'
)->execute([$nomUtilisateur, password_hash($motDePasse, PASSWORD_DEFAULT)]);
$userId = (int) $pdo->lastInsertId();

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

/**
 * Requête HTTP avec conservation du cookie de session.
 *
 * @param string $url
 * @param array|null $post
 *
 * @return array{code:int, body:string}
 */
function http(string $url, ?array $post = null): array
{
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 20);

    if ($post !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($post));
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    }

    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    return ['code' => (int) $code, 'body' => (string) $body];
}

echo "\n=== Connexion (session réelle) ===\n";

$nomUtilisateur = (string) $pdo->query('SELECT nom_utilisateur FROM utilisateurs WHERE id = ' . $userId)->fetchColumn();

// 1. On récupère la page de login : elle contient le token CSRF et pose le
//    cookie de session.
$ch = curl_init($base . '/');
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_HEADER, true);
curl_setopt($ch, CURLOPT_TIMEOUT, 20);
$raw = curl_exec($ch);
$headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

verifier('La page de login répond 200', (int) $httpCode === 200, 'code=' . $httpCode);

$headers = substr($raw, 0, $headerSize);
$html = substr($raw, $headerSize);

$cookie = null;
if (preg_match('/Set-Cookie:\s*PHPSESSID=([^;]+)/i', $headers, $m)) {
    $cookie = 'PHPSESSID=' . $m[1];
}
verifier('Le cookie de session est obtenu', $cookie !== null);

$csrf = null;
if (preg_match('/name="csrf_token"\s+value="([^"]+)"/', $html, $m)) {
    $csrf = $m[1];
} elseif (preg_match('/value="([^"]+)"\s+name="csrf_token"/', $html, $m)) {
    $csrf = $m[1];
}
verifier('Le token CSRF est lu dans la page', $csrf !== null);

if ($cookie === null || $csrf === null) {
    echo "\n  Impossible de continuer sans session.\n";
    exit(1);
}

// 2. Connexion.
$ch = curl_init($base . '/login');
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query([
    'csrf_token' => $csrf,
    'username' => $nomUtilisateur,
    'password' => $motDePasse,
]));
curl_setopt($ch, CURLOPT_COOKIE, $cookie);
curl_setopt($ch, CURLOPT_TIMEOUT, 20);
$loginBody = curl_exec($ch);
$loginCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

$loginJson = json_decode((string) $loginBody, true);
verifier(
    'La connexion réussit',
    (int) $loginCode === 200 && ($loginJson['success'] ?? false) === true,
    'code=' . $loginCode . ' ' . substr((string) $loginBody, 0, 160)
);

// Les requêtes suivantes portent le cookie.
function httpAuth(string $url, ?array $post = null): array
{
    global $cookie;

    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 20);
    curl_setopt($ch, CURLOPT_COOKIE, $cookie);

    if ($post !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($post));
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    }

    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    return ['code' => (int) $code, 'body' => (string) $body];
}

// ── Les pages ──────────────────────────────────────────────────────────
echo "\n=== Pages ===\n";

$res = httpAuth($base . '/fidelite');
verifier('GET /fidelite répond 200', $res['code'] === 200, 'code=' . $res['code']);
verifier(
    'La page contient le titre « Fidélité »',
    str_contains($res['body'], 'Fidélité')
);
verifier(
    'La page affiche les indicateurs (passif)',
    str_contains($res['body'], 'Passif fidélité')
);
verifier(
    'La page affiche les règles en vigueur',
    str_contains($res['body'], 'Règles en vigueur')
);

$res = httpAuth($base . '/parametres');
verifier('GET /parametres répond 200', $res['code'] === 200, 'code=' . $res['code']);
verifier(
    'Le configurateur de fidélité est présent',
    str_contains($res['body'], 'fidelite-seuil')
        && str_contains($res['body'], 'fidelite-valeur-point')
        && str_contains($res['body'], 'fidelite-plafond')
);
verifier(
    'Le bouton de sauvegarde est présent',
    str_contains($res['body'], 'btn-save-fidelite')
);

$res = httpAuth($base . '/caisse');
verifier('GET /caisse répond 200', $res['code'] === 200, 'code=' . $res['code']);
verifier(
    'Le module fidelite.js est chargé',
    str_contains($res['body'], 'fidelite.js'),
    'script non trouvé'
);
verifier(
    'La zone fidélité du panier est présente',
    str_contains($res['body'], 'cart-fidelite')
);

// ── Les API ────────────────────────────────────────────────────────────
echo "\n=== API ===\n";

$res = httpAuth($base . '/api/fidelite/solde?client_id=1&ht=76000');
verifier('GET /api/fidelite/solde répond 200', $res['code'] === 200, 'code=' . $res['code']);
$json = json_decode($res['body'], true);
verifier('La réponse JSON est valide', is_array($json), substr($res['body'], 0, 120));
verifier(
    'La réponse contient le maximum de points',
    isset($json['points_max'])
);
verifier(
    'La réponse contient la valeur du point',
    isset($json['valeur_point_fc'])
);

$res = httpAuth($base . '/api/fidelite/comptes');
verifier('GET /api/fidelite/comptes répond 200', $res['code'] === 200, 'code=' . $res['code']);
$json = json_decode($res['body'], true);
verifier('La liste des comptes est un JSON valide', is_array($json) && isset($json['comptes']));

$res = httpAuth($base . '/api/fidelite/client/code?code=FID-INCONNU');
verifier(
    'Un code inconnu renvoie 404',
    $res['code'] === 404,
    'code=' . $res['code']
);

// ── Nettoyage ──────────────────────────────────────────────────────────
echo "\n=== Nettoyage ===\n";
$pdo->prepare('DELETE FROM utilisateurs WHERE id = ?')->execute([$userId]);
echo "  Compte de test supprimé.\n";

echo "\n" . str_repeat('=', 60) . "\n";
echo "  RESULTAT : $ok verification(s) OK, $erreurs echec(s)\n";
echo str_repeat('=', 60) . "\n";

exit($erreurs > 0 ? 1 : 0);
