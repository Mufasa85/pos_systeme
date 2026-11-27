<?php

/**
 * Verification bout-en-bout du blocage du tableau de bord.
 *
 * SCENARIO : le super_admin bloque `/dashboard` pour un vendeur, puis on
 * verifie que le vendeur est REDIRIGE vers /caisse (et non sur une 403).
 *
 * Le test pilote le VRAI serveur HTTP (php -S) avec une session ecrite
 * a la main dans le fichier de session : c'est la seule facon de
 * verifier une redirection reelle (le `header('Location:')` du serveur).
 *
 * Usage : php scripts/verify_dashboard_block_redirect.php
 */

$base = getenv('APP_URL') ?: 'http://127.0.0.1:8000';

require_once dirname(__DIR__) . '/config/config.php';

$pdo = new PDO(
    'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME,
    DB_USER,
    DB_PASS,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

// ── Utilisateur de test ───────────────────────────────────────────────────
$username = 'verif_dash_' . bin2hex(random_bytes(3));
$shopId = (int)($pdo->query('SELECT id FROM shops ORDER BY id LIMIT 1')->fetch()['id'] ?? 0);

$stmt = $pdo->prepare(
    'INSERT INTO utilisateurs (nom_utilisateur, mot_de_passe, nom_complet, role, shop_id, actif, acces_caisse)
     VALUES (?, "x", "Verif Dashboard", "vendeur", ?, 1, 1)'
);
$stmt->execute([$username, $shopId]);
$userId = (int)$pdo->lastInsertId();

echo "Utilisateur de test : #$userId ($username), boutique #$shopId\n";

// ── Blocage du tableau de bord par le super_admin ─────────────────────────
$superAdminId = (int)$pdo->query("SELECT id FROM utilisateurs WHERE role = 'super_admin' ORDER BY id LIMIT 1")
    ->fetch()['id'];

$pdo->prepare('INSERT INTO user_page_access (user_id, page_key, created_by) VALUES (?, "dashboard", ?)')
    ->execute([$userId, $superAdminId]);
echo "Blocage 'dashboard' enregistre.\n";

// ── Session ecrite a la main ──────────────────────────────────────────────
$sessionId = 'verifdash' . bin2hex(random_bytes(8));
$savePath = session_save_path();
$sessionFile = rtrim($savePath, '/\\') . DIRECTORY_SEPARATOR . 'sess_' . $sessionId;

$sessionData = 'user_id|i:' . $userId . ';'
    . 'nom_utilisateur|s:' . strlen($username) . ':"' . $username . '";'
    . 'full_name|s:15:"Verif Dashboard";'
    . 'nom_complet|s:15:"Verif Dashboard";'
    . 'role|s:7:"vendeur";'
    . 'shop_id|i:' . $shopId . ';'
    . 'agent_code|s:0:"";'
    . 'email|s:0:"";'
    . 'telephone|s:0:"";'
    . 'hotel_role|s:4:"none";'
    . 'last_activity|i:' . time() . ';';

file_put_contents($sessionFile, $sessionData);

// ── Requetes HTTP ──────────────────────────────────────────────────────────
function httpGet(string $url, string $sessionId): array
{
    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL            => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER         => true,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HTTPHEADER     => ['Cookie: PHPSESSID=' . $sessionId],
    ]);
    $raw = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);

    $raw = (string)$raw;
    return [
        'status'  => (int)$status,
        'headers' => substr($raw, 0, $headerSize),
        'body'    => substr($raw, $headerSize),
    ];
}

function locationOf(string $headers): ?string
{
    if (preg_match('/^Location:\s*(.+)$/mi', $headers, $m)) {
        return trim($m[1]);
    }
    return null;
}

$failures = [];

// ── 1. Le tableau de bord est redirige ────────────────────────────────────
$r = httpGet($base . '/dashboard', $sessionId);
$location = locationOf($r['headers']);

echo "\n[1] GET /dashboard (bloque)\n";
echo "    status   : {$r['status']}\n";
echo "    Location : " . ($location ?? '(aucune)') . "\n";

if ($r['status'] !== 302) {
    $failures[] = "Le tableau de bord bloque doit repondre 302 (redirection), pas {$r['status']}.";
}
if ($location === null) {
    $failures[] = 'Aucune entete Location : le blocage ne redirige pas.';
} elseif (!str_contains($location, '/caisse')) {
    $failures[] = "La redirection doit viser /caisse, pas « $location ».";
}
if (str_contains($r['body'], 'Accès refusé')) {
    $failures[] = 'Le corps de la reponse contient « Accès refusé » : la page 403 est servie.';
}

// ── 2. La cible de redirection est accessible ──────────────────────────────
if ($location !== null) {
    $path = parse_url($location, PHP_URL_PATH) ?: '/caisse';
    $r2 = httpGet($base . $path, $sessionId);
    echo "\n[2] GET $path (cible de la redirection)\n";
    echo "    status : {$r2['status']}\n";

    if ($r2['status'] === 403) {
        $failures[] = "La cible $path repond 403 : la redirection pointe vers une page bloquee.";
    }
    if ($r2['status'] === 302) {
        $loc2 = locationOf($r2['headers']);
        echo "    Location : " . ($loc2 ?? '(aucune)') . "\n";
        if ($loc2 !== null && str_contains($loc2, '/dashboard')) {
            $failures[] = "Boucle de redirection : $path renvoie vers /dashboard.";
        }
    }
}

// ── 3. Le lien Tableau de bord est masque dans la sidebar ────────────────
$r3 = httpGet($base . '/caisse', $sessionId);
echo "\n[3] GET /caisse (sidebar)\n";
echo "    status : {$r3['status']}\n";

if ($r3['status'] === 200) {
    if (str_contains($r3['body'], 'href="/dashboard"')) {
        $failures[] = 'Le lien « Tableau de bord » est encore visible dans la sidebar.';
    } else {
        echo "    lien /dashboard : masque (correct)\n";
    }
}

// ── 4. L'API du tableau de bord est refusee ───────────────────────────────
$r4 = httpGet($base . '/api/dashboard/dgi-stats', $sessionId);
echo "\n[4] GET /api/dashboard/dgi-stats (bloque)\n";
echo "    status : {$r4['status']}\n";

if ($r4['status'] !== 403) {
    $failures[] = "L'API du tableau de bord doit repondre 403, pas {$r4['status']}.";
} else {
    $payload = json_decode($r4['body'], true);
    echo "    error   : " . ($payload['error'] ?? '(aucun)') . "\n";
    if (($payload['error'] ?? '') !== 'page_not_allowed') {
        $failures[] = 'L\'API doit renvoyer page_not_allowed.';
    }
}

// ── 5. Le super_admin n'est jamais redirige ───────────────────────────────
$saSessionId = 'verifdashsa' . bin2hex(random_bytes(8));
$saFile = rtrim($savePath, '/\\') . DIRECTORY_SEPARATOR . 'sess_' . $saSessionId;
// ⚠️ La longueur de la chaine doit être EXACTE : une longueur fausse
// casse la deserialisation de la session (et `$_SESSION['user_id']`
// devient illisible → redirection vers la page de connexion).
file_put_contents(
    $saFile,
    'user_id|i:' . $superAdminId . ';'
    . 'role|s:11:"super_admin";'
    . 'shop_id|i:' . $shopId . ';'
);

$r5 = httpGet($base . '/dashboard', $saSessionId);
echo "\n[5] GET /dashboard (super_admin)\n";
echo "    status   : {$r5['status']}\n";
echo "    Location : " . (locationOf($r5['headers']) ?? '(aucune)') . "\n";

if ($r5['status'] === 302) {
    $failures[] = 'Le super_admin ne doit jamais etre redirige.';
}

// ── Nettoyage ──────────────────────────────────────────────────────────────
@unlink($sessionFile);
@unlink($saFile);
$pdo->prepare('DELETE FROM user_page_access WHERE user_id = ?')->execute([$userId]);
$pdo->prepare('DELETE FROM utilisateurs WHERE id = ?')->execute([$userId]);

echo "\n" . str_repeat('=', 60) . "\n";
if (empty($failures)) {
    echo "VERIFICATION REUSSIE : tous les controles sont passes.\n";
    exit(0);
}
echo "ECHEC :\n";
foreach ($failures as $f) {
    echo "  - $f\n";
}
exit(1);
