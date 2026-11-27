<?php

/**
 * Verification des CAS DE REPLI de la redirection.
 *
 * Le repli doit toujours viser une page REELLEMENT accessible :
 *   - vendeur avec acces_caisse      → /caisse
 *   - vendeur sans acces_caisse      → /mon-profil (pas de boucle)
 *   - admin (role applicatif)        → /caisse
 *   - super_admin                    → /dashboard (jamais redirige)
 *
 * Usage : php scripts/verify_dashboard_block_fallbacks.php
 */

$base = getenv('APP_URL') ?: 'http://127.0.0.1:8000';

require_once dirname(__DIR__) . '/config/config.php';

$pdo = new PDO(
    'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME,
    DB_USER,
    DB_PASS,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

$shopId = (int)($pdo->query('SELECT id FROM shops ORDER BY id LIMIT 1')->fetch()['id'] ?? 0);
$savePath = rtrim(session_save_path(), '/\\');

/**
 * Cree un utilisateur de test et sa session PHP ecrite a la main.
 *
 * @return array{userId: int, sessionId: string, sessionFile: string}
 */
function creerUtilisateur(PDO $pdo, int $shopId, string $role, int $accesCaisse, ?string $hotelRole): array
{
    $username = 'veriffall_' . bin2hex(random_bytes(3));
    $stmt = $pdo->prepare(
        'INSERT INTO utilisateurs (nom_utilisateur, mot_de_passe, nom_complet, role, shop_id, actif, acces_caisse, hotel_role)
         VALUES (?, "x", "Verif Fallback", ?, ?, 1, ?, ?)'
    );
    $stmt->execute([$username, $role, $shopId, $accesCaisse, $hotelRole]);
    $userId = (int)$pdo->lastInsertId();

    $sessionId = 'veriffall' . bin2hex(random_bytes(8));
    $sessionFile = rtrim(session_save_path(), '/\\') . DIRECTORY_SEPARATOR . 'sess_' . $sessionId;

    // La longueur de chaque chaine doit etre EXACTE.
    $data = 'user_id|i:' . $userId . ';'
        . 'role|s:' . strlen($role) . ':"' . $role . '";'
        . 'shop_id|i:' . $shopId . ';'
        . 'acces_caisse|i:' . $accesCaisse . ';';

    if ($hotelRole !== null) {
        $data .= 'hotel_role|s:' . strlen($hotelRole) . ':"' . $hotelRole . '";';
    }

    file_put_contents($sessionFile, $data);

    return ['userId' => $userId, 'sessionId' => $sessionId, 'sessionFile' => $sessionFile];
}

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
    $raw = (string)curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);

    $raw = (string)$raw;
    $headers = substr($raw, 0, $headerSize);

    $location = null;
    if (preg_match('/^Location:\s*(.+)$/mi', $headers, $m)) {
        $location = trim($m[1]);
    }

    return ['status' => (int)$status, 'location' => $location, 'body' => substr($raw, $headerSize)];
}

$superAdminId = (int)$pdo->query("SELECT id FROM utilisateurs WHERE role = 'super_admin' ORDER BY id LIMIT 1")
    ->fetch()['id'];

$failures = [];
$created = [];

// ── Cas 1 : vendeur AVEC acces_caisse → /caisse ──────────────────────────
$u = creerUtilisateur($pdo, $shopId, 'vendeur', 1, null);
$created[] = $u;
$pdo->prepare('INSERT INTO user_page_access (user_id, page_key, created_by) VALUES (?, "dashboard", ?)')
    ->execute([$u['userId'], $superAdminId]);

$r = httpGet($base . '/dashboard', $u['sessionId']);
$loc = $r['location'] ? (parse_url($r['location'], PHP_URL_PATH) ?: '') : '';
echo "[1] vendeur avec acces_caisse → status={$r['status']} Location=" . ($loc ?: '(aucune)') . "\n";
if ($loc !== '/caisse') {
    $failures[] = "[1] attendu /caisse, obtenu « $loc »";
}

// ── Cas 2 : vendeur SANS acces_caisse → pas de boucle ─────────────────────
// Le repli ne doit PAS viser /caisse (elle redirigerait a son tour).
$u2 = creerUtilisateur($pdo, $shopId, 'vendeur', 0, null);
$created[] = $u2;
$pdo->prepare('INSERT INTO user_page_access (user_id, page_key, created_by) VALUES (?, "dashboard", ?)')
    ->execute([$u2['userId'], $superAdminId]);

$r2 = httpGet($base . '/dashboard', $u2['sessionId']);
$loc2 = $r2['location'] ? (parse_url($r2['location'], PHP_URL_PATH) ?: '') : '';
echo "[2] vendeur sans acces_caisse → status={$r2['status']} Location=" . ($loc2 ?: '(aucune)') . "\n";

if ($loc2 === '/caisse') {
    $failures[] = '[2] le repli vise /caisse alors que la caisse est fermee : boucle de redirection';
}
if ($loc2 === '/dashboard') {
    $failures[] = '[2] le repli vise /dashboard alors qu il est bloque';
}

// La cible doit repondre 200 (pas 403, pas 302 vers /dashboard).
if ($loc2 !== '') {
    $r2b = httpGet($base . $loc2, $u2['sessionId']);
    echo "    cible $loc2 → status={$r2b['status']}\n";
    if ($r2b['status'] === 403) {
        $failures[] = "[2] la cible $loc2 repond 403 : elle est bloquee";
    }
    if ($r2b['status'] === 302) {
        $loc2b = $r2b['location'] ? (parse_url($r2b['location'], PHP_URL_PATH) ?: '') : '';
        if ($loc2b === '/dashboard') {
            $failures[] = "[2] boucle : $loc2 renvoie vers /dashboard";
        }
    }
}

// ── Cas 3 : admin (role applicatif) → /caisse ─────────────────────────────
$u3 = creerUtilisateur($pdo, $shopId, 'admin', 1, null);
$created[] = $u3;
$pdo->prepare('INSERT INTO user_page_access (user_id, page_key, created_by) VALUES (?, "dashboard", ?)')
    ->execute([$u3['userId'], $superAdminId]);

$r3 = httpGet($base . '/dashboard', $u3['sessionId']);
$loc3 = $r3['location'] ? (parse_url($r3['location'], PHP_URL_PATH) ?: '') : '';
echo "[3] admin → status={$r3['status']} Location=" . ($loc3 ?: '(aucune)') . "\n";
if ($loc3 !== '/caisse') {
    $failures[] = "[3] attendu /caisse, obtenu « $loc3 »";
}

// ── Cas 4 : super_admin → jamais redirige ─────────────────────────────────
$u4 = creerUtilisateur($pdo, $shopId, 'super_admin', 1, null);
$created[] = $u4;

$r4 = httpGet($base . '/dashboard', $u4['sessionId']);
echo "[4] super_admin → status={$r4['status']} Location=" . ($r4['location'] ?? '(aucune)') . "\n";
if ($r4['status'] === 302) {
    $failures[] = '[4] le super_admin ne doit jamais etre redirige';
}
if ($r4['status'] !== 200) {
    $failures[] = "[4] le super_admin doit voir le tableau de bord (200), pas {$r4['status']}";
}

// ── Nettoyage ──────────────────────────────────────────────────────────────
foreach ($created as $c) {
    @unlink($c['sessionFile']);
    $pdo->prepare('DELETE FROM user_page_access WHERE user_id = ?')->execute([$c['userId']]);
    $pdo->prepare('DELETE FROM utilisateurs WHERE id = ?')->execute([$c['userId']]);
}

echo "\n" . str_repeat('=', 60) . "\n";
if (empty($failures)) {
    echo "VERIFICATION REUSSIE : tous les cas de repli sont corrects.\n";
    exit(0);
}
echo "ECHEC :\n";
foreach ($failures as $f) {
    echo "  - $f\n";
}
exit(1);
