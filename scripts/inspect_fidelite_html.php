<?php

/**
 * Inspecte le HTML rendu par le serveur pour les pages de fidélité.
 *
 * Se connecte avec un compte de test jetable et affiche les marqueurs
 * attendus dans la réponse de chaque page. Sert au diagnostic quand une
 * page répond 200 mais ne contient pas le contenu attendu.
 *
 * Usage : php scripts/inspect_fidelite_html.php [http://127.0.0.1:8398]
 */

require_once dirname(__DIR__) . '/config/config.php';

$base = rtrim($argv[1] ?? 'http://127.0.0.1:8398', '/');

$pdo = new \PDO(
    'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
    DB_USER,
    DB_PASS,
    [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
);

$motDePasse = 'fidtest123';
$nomUtilisateur = 'fidinsp_' . strtoupper(bin2hex(random_bytes(4)));
$pdo->prepare(
    'INSERT INTO utilisateurs (nom_utilisateur, mot_de_passe, nom_complet, role, shop_id, actif, acces_caisse, two_factor_enabled)
     VALUES (?, ?, "Inspect Fidelite", "super_admin", NULL, 1, 1, 0)'
)->execute([$nomUtilisateur, password_hash($motDePasse, PASSWORD_DEFAULT)]);

/**
 * Requête curl avec cookie.
 */
function req(string $url, string $cookie, ?array $post = null): array
{
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HEADER, true);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
    curl_setopt($ch, CURLOPT_TIMEOUT, 20);
    curl_setopt($ch, CURLOPT_COOKIE, $cookie);

    if ($post !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
    }

    $raw = curl_exec($ch);
    $size = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    return [
        'code' => (int) $code,
        'headers' => substr((string) $raw, 0, $size),
        'body' => substr((string) $raw, $size),
    ];
}

$r = req($base . '/', '');
$cookie = '';
if (preg_match('/Set-Cookie:\s*PHPSESSID=([^;]+)/i', $r['headers'], $m)) {
    $cookie = 'PHPSESSID=' . $m[1];
}

preg_match('/name="csrf_token"[^>]*value="([^"]+)"/', $r['body'], $m);
$csrf = $m[1] ?? '';

$r = req($base . '/login', $cookie, [
    'csrf_token' => $csrf,
    'username' => $nomUtilisateur,
    'password' => $motDePasse,
]);
echo "LOGIN : " . trim($r['body']) . "\n";

/**
 * Contrôle une page : HTTP 200 + marqueurs attendus.
 */
function controler(string $url, array $marqueurs): void
{
    global $cookie;

    $r = req($url, $cookie);
    printf("\n=== %s : HTTP %d, %d octets ===\n", $url, $r['code'], strlen($r['body']));

    foreach ($marqueurs as $m) {
        printf("  %-32s %s\n", $m, str_contains($r['body'], $m) ? 'PRESENT' : 'ABSENT');
    }

    if (str_contains($r['body'], 'Fatal error')) {
        echo "  ⚠️  ERREUR PHP :\n";
        preg_match('/<b>Fatal error<\/b>:(.{0,600})/s', $r['body'], $m);
        echo '     ' . strip_tags($m[1] ?? '?') . "\n";
    }
}

controler($base . '/fidelite', [
    'Fidélité',
    'Passif fidélité',
    'Règles en vigueur',
    'page-fidelite',
    'Clients fidélité',
    'Points en circulation',
]);

controler($base . '/parametres', [
    'fidelite-seuil',
    'fidelite-valeur-point',
    'fidelite-plafond',
    'fidelite-expire',
    'fidelite-actif',
    'btn-save-fidelite',
    'Fc dépensés pour 1 point',
    'Validité des points',
]);

controler($base . '/caisse', [
    'fidelite.js',
    'cart-fidelite',
    'modal-fidelite-section',
    'modal-fidelite-choix',
    'modal-fidelite-solde',
    'onFideliteChoixChange',
]);

// Nettoyage.
$pdo->prepare('DELETE FROM utilisateurs WHERE nom_utilisateur = ?')->execute([$nomUtilisateur]);
echo "\n";
