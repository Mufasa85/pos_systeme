<?php

/**
 * Compte les requêtes `/api/produits/page` RÉELLEMENT émises pendant une
 * validation de facture, sur le serveur de développement (`php -S`).
 *
 * Le journal d'accès du serveur intégré de PHP est lu AVANT et APRÈS la
 * vente : la différence donne le nombre exact de requêtes catalogue émises
 * par la validation.
 *
 * AVANT le correctif : 25 requêtes (rechargement COMPLET du catalogue).
 * APRÈS              : 0 requête (rafraîchissement ciblé en place).
 *
 * Usage : php scripts/verify_catalogue_request_count.php [chemin_du_log]
 */

$base = getenv('APP_URL') ?: 'http://127.0.0.1:8000';

// ⚠️ Le chemin par défaut est celui de PHP (`sys_get_temp_dir()`), en
// séparateurs NATIFS : sous Windows/MSYS, un chemin mixte
// (« C:\\Users\\…\\Local/Temp/… ») n'est pas reconnu de la même façon
// par le shell et par PHP — le fichier est trouvé par l'un et pas l'autre.
$logPath = $argv[1] ?? (sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'access.log');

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
    $pdo->exec("INSERT INTO categories (category, shop_id) VALUES ('VERIF CNT', $shopId)");
    $catId = (int)$pdo->lastInsertId();
}

// ── Produit + lot ────────────────────────────────────────────────────────
$bc = 'CNT' . strtoupper(bin2hex(random_bytes(3)));
$pdo->prepare(
    'INSERT INTO produits (nom, code_barres, prix, stock, available_stock, category_id, shop_id, taxe_id)
     VALUES (?, ?, 100, 50, 50, ?, ?, 1)'
)->execute(['Produit Compteur', $bc, $catId, $shopId]);
$productId = (int)$pdo->lastInsertId();

$pdo->prepare(
    'INSERT INTO product_batches (product_id, shop_id, batch_number, stock) VALUES (?, ?, ?, 50)'
)->execute([$productId, $shopId, 'LOT-' . $bc]);

// ── Vendeur ──────────────────────────────────────────────────────────────
$username = 'cnt_' . strtolower(bin2hex(random_bytes(4)));
$pdo->prepare(
    "INSERT INTO utilisateurs (nom_utilisateur, mot_de_passe, nom_complet, role, shop_id, actif, acces_caisse)
     VALUES (?, 'x', 'Compteur', 'vendeur', ?, 1, 1)"
)->execute([$username, $shopId]);
$userId = (int)$pdo->lastInsertId();

// ── Session ──────────────────────────────────────────────────────────────
$sessionId = 'cnt' . bin2hex(random_bytes(8));
$sessionFile = rtrim(session_save_path(), '/\\') . DIRECTORY_SEPARATOR . 'sess_' . $sessionId;
file_put_contents($sessionFile, implode('', [
    'user_id|i:' . $userId . ';',
    'role|s:7:"vendeur";',
    'shop_id|i:' . $shopId . ';',
    'nom_utilisateur|s:' . strlen($username) . ':"' . $username . '";',
    'hotel_role|s:4:"none";',
    'acces_caisse|i:1;',
]));

// ── helpers HTTP ─────────────────────────────────────────────────────────
function httpPost(string $url, string $sessionId, array $payload): array
{
    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL            => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($payload),
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'Cookie: PHPSESSID=' . $sessionId,
        ],
        CURLOPT_TIMEOUT        => 30,
    ]);
    $body = (string)curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['status' => (int)$status, 'body' => $body];
}

function logSize(string $path): int
{
    clearstatcache(true, $path);
    return is_file($path) ? (int)filesize($path) : 0;
}

function logSince(string $path, int $offset): string
{
    if (!is_file($path)) {
        return '';
    }
    $fh = fopen($path, 'rb');
    fseek($fh, $offset);
    $content = stream_get_contents($fh);
    fclose($fh);
    return (string)$content;
}

$failures = [];

if (!is_file($logPath)) {
    fwrite(STDERR, "Journal d'accès introuvable : $logPath\n");
    fwrite(STDERR, "Relancez le serveur ainsi (le journal d'URL est indispensable\n");
    fwrite(STDERR, "pour COMPTER les requêtes) :\n");
    fwrite(STDERR, "  cd public\n");
    fwrite(STDERR, "  PHP_DEV_ACCESS_LOG='C:\\...\\Temp\\access.log' \\\n");
    fwrite(STDERR, "    php -S 127.0.0.1:8000 -t . router.php\n");
    fwrite(STDERR, "\n(⚠️ sous Windows/MSYS, la variable doit etre posee SUR LA LIGNE\n");
    fwrite(STDERR, "DE COMMANDE : depuis un script bash, elle n'est pas transmise.)\n");
    exit(1);
}

// ── [A] Chargement initial (hors comptage) ──────────────────────────────
$ch = curl_init();
curl_setopt_array($ch, [
    CURLOPT_URL            => $base . '/api/produits/page?limit=2000&offset=0',
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER     => ['Cookie: PHPSESSID=' . $sessionId],
    CURLOPT_TIMEOUT        => 30,
]);
curl_exec($ch);
curl_close($ch);

usleep(400000);

// ── [B] Position de départ dans le journal ──────────────────────────────
$offset = logSize($logPath);

// ── [C] LA VENTE ─────────────────────────────────────────────────────────
$t0 = microtime(true);
$r = httpPost($base . '/api/vente', $sessionId, [
    'articles' => [
        ['produit_id' => $productId, 'nom' => 'Produit Compteur', 'quantite' => 2, 'prix' => 100],
    ],
    'sous_total_ht' => 200,
    'tva'           => 32,
    'total'         => 232,
    'type_facture'  => 'FV',
]);
$elapsed = (microtime(true) - $t0) * 1000;

usleep(800000);
$newLog = logSince($logPath, $offset);

$catalogueCalls = preg_match_all('#/api/produits/page#', $newLog);
$venteCalls = preg_match_all('#/api/vente\b#', $newLog);

echo "=== Requêtes émises pendant la validation d'une facture ===\n";
echo "  temps de la vente (round trip)   : " . round($elapsed) . " ms\n";
echo "  appels /api/vente                : {$venteCalls}\n";
echo "  appels /api/produits/page        : {$catalogueCalls}\n";
echo "  (avant le correctif : 25 appels, ~10 s de latence à 50 000 produits)\n";

echo "\n--- journal du serveur pendant la vente ---\n";
foreach (explode("\n", $newLog) as $line) {
    if (strpos($line, '[') !== false) {
        echo '  ' . trim($line) . "\n";
    }
}

if (($json = json_decode($r['body'], true)) === null) {
    $failures[] = 'La réponse de la vente n\'est pas du JSON : ' . substr($r['body'], 0, 200);
} else {
    if (($json['success'] ?? false) !== true) {
        $failures[] = 'La vente a échoué.';
    }
    $mods = $json['produits_modifies'] ?? [];
    echo "\n  produits_modifies : " . count($mods) . " entrée(s)\n";
    foreach ($mods as $m) {
        echo "    - id={$m['id']} stock={$m['stock']}\n";
    }
    if (count($mods) !== 1) {
        $failures[] = '`produits_modifies` devrait porter 1 entrée.';
    } else {
        $m = $mods[0];
        if (abs((float)$m['stock'] - 48.0) > 0.001) {
            $failures[] = 'Le stock devrait être 48 (50 - 2), il vaut ' . $m['stock'] . '.';
        }
    }
}

if ($catalogueCalls !== 0) {
    $failures[] = "La validation a émis {$catalogueCalls} requête(s) catalogue : le catalogue est encore rechargé.";
}

// ── Nettoyage ────────────────────────────────────────────────────────────
$pdo->prepare('DELETE FROM product_batches WHERE product_id = ?')->execute([$productId]);
$pdo->prepare('DELETE FROM produits WHERE id = ?')->execute([$productId]);
$pdo->prepare('DELETE FROM details_vente WHERE vente_id IN (SELECT id FROM ventes WHERE vendeur_id = ?)')
    ->execute([$userId]);
$pdo->prepare('DELETE FROM ventes WHERE vendeur_id = ?')->execute([$userId]);
$pdo->prepare('DELETE FROM utilisateurs WHERE id = ?')->execute([$userId]);
@unlink($sessionFile);

echo "\n" . str_repeat('=', 62) . "\n";
if (empty($failures)) {
    echo "VERIFICATION REUSSIE : 0 requête catalogue pendant la validation.\n";
    exit(0);
}
echo "ECHEC :\n";
foreach ($failures as $f) {
    echo "  - $f\n";
}
exit(1);
