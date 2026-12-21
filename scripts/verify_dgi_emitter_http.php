<?php

/**
 * Vérification de bout en bout de la résolution de l'émetteur DGI.
 *
 * Simule une session super_admin (sans boutique) et une session caissier,
 * puis appelle les VRAIES routes HTTP (`/api/settings`, `/api/me`,
 * `/api/dgi`) via le serveur PHP local, avec une base de données réelle.
 *
 * Lecture de la base : aucune écriture (la session est injectée dans un
 * fichier de session PHP, aucun utilisateur n'est créé).
 *
 * Usage :
 *   php -S 127.0.0.1:8899 -t public &
 *   php scripts/verify_dgi_emitter_http.php
 *
 * ⚠️ Toute la sortie est bufferisée et imprimée à la FIN : une session PHP
 * ne peut pas démarrer après l'envoi d'en-têtes (ce qui arrive dès qu'on
 * écrit quoi que ce soit dans le script).
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../config/config.php';

use App\Core\Database;

const BASE_URL = 'http://127.0.0.1:8899';

$lines = [];

function ligne(string $texte): void
{
    global $lines;
    $lines[] = $texte;
}

/**
 * Appelle une route avec une session forcée.
 *
 * La session PHP est hydratée en écrivant un VRAI fichier de session
 * (via l'API `session_*` : c'est le serveur qui décide du format de
 * sérialisation), puis en envoyant le cookie `PHPSESSID`.
 */
function appeler(string $route, array $session, array $body = null, string $method = 'GET'): array
{
    // 1. On écrit une session PHP réelle (le serveur la relira telle quelle).
    $sessionId = 'dgi' . bin2hex(random_bytes(8));
    session_id($sessionId);
    session_start();
    foreach ($session as $key => $value) {
        $_SESSION[$key] = $value;
    }
    session_write_close();

    // 2. On appelle la route avec le cookie de session.
    $ch = curl_init(BASE_URL . $route);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_COOKIE, 'PHPSESSID=' . $sessionId);
    curl_setopt($ch, CURLOPT_TIMEOUT, 20);

    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    } else {
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
    }

    $raw = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);

    return [
        'http'  => $code,
        'json'  => json_decode((string)$raw, true),
        'raw'   => (string)$raw,
        'error' => $error,
    ];
}

$pdo = Database::getInstance()->getConnection();

ligne('=== BDD: ' . (defined('DB_NAME') ? DB_NAME : '?') . ' ===');

$company = $pdo->query('SELECT id, name, isf, CHAR_LENGTH(token) tl FROM company_info WHERE id = 1')->fetch(\PDO::FETCH_ASSOC);
ligne(sprintf(
    '  société : %s | isf=%s | token_len=%s',
    $company['name'] ?? '?',
    $company['isf'] ?? '?',
    $company['tl'] ?? '?'
));

// ── Un super_admin réel (sans boutique en session) ──────────────────
$admin = $pdo->query(
    "SELECT id, nom_utilisateur FROM utilisateurs WHERE role = 'super_admin' AND actif = 1 ORDER BY id ASC LIMIT 1"
)->fetch(\PDO::FETCH_ASSOC);

if (!$admin) {
    ligne('  (aucun super_admin actif : fin de la vérification)');
    echo implode(PHP_EOL, $lines) . PHP_EOL;
    exit(1);
}

$shopRow = $pdo->query(
    "SELECT id FROM shops WHERE actif = 1 AND token IS NOT NULL AND TRIM(token) <> '' ORDER BY id ASC LIMIT 1"
)->fetch(\PDO::FETCH_ASSOC);
$shopId = (int)($shopRow['id'] ?? 0);

ligne('');
ligne('=== 1. super_admin SANS boutique en session ===');
$sessionAdmin = ['user_id' => (int)$admin['id'], 'role' => 'super_admin'];

$settings = appeler('/api/settings', $sessionAdmin);
ligne(sprintf(
    '  GET /api/settings   -> HTTP %s | emitter_source=%s | store_name=%s | store_isf=%s',
    $settings['http'],
    $settings['json']['emitter_source'] ?? '?',
    $settings['json']['store_name'] ?? '?',
    $settings['json']['store_isf'] ?? '?'
));

// POST /api/dgi : le garde « token non configuré » ne doit plus se déclencher.
$dgi = appeler('/api/dgi', $sessionAdmin, ['amount' => 1.0, 'client_number' => 'TEST']);
ligne(sprintf(
    '  POST /api/dgi       -> HTTP %s | %s',
    $dgi['http'],
    $dgi['http'] === 500 && str_contains($dgi['raw'], 'Token DGI non configuré')
        ? 'ENCORE EN ECHEC (token non configure)'
        : 'le garde token ne s est pas declenche (la requete part vers la DGI)'
));

// ── Un caissier de la boutique 1 : régression ────────────────────────
ligne('');
ligne("=== 2. caissier de la boutique $shopId (regression) ===");
$sessionShop = ['user_id' => (int)$admin['id'], 'role' => 'vendeur', 'shop_id' => $shopId];

$settings2 = appeler('/api/settings', $sessionShop);
ligne(sprintf(
    '  GET /api/settings   -> HTTP %s | emitter_source=%s | store_name=%s | store_isf=%s',
    $settings2['http'],
    $settings2['json']['emitter_source'] ?? '?',
    $settings2['json']['store_name'] ?? '?',
    $settings2['json']['store_isf'] ?? '?'
));

// Le token du caissier doit rester celui de SA boutique (valeur comparée
// via le resolver, jamais renvoyé au client).
$resolved = (new \App\Services\DgiTokenResolver())->resolveToken($shopId, null, false);
$shopToken = trim((string)($pdo->query('SELECT token FROM shops WHERE id = ' . $shopId)->fetch(\PDO::FETCH_ASSOC)['token'] ?? ''));
ligne(sprintf(
    '  token du caissier   -> %s (identique au token boutique : %s)',
    $resolved === '' ? '(vide)' : strlen($resolved) . ' car',
    $resolved === $shopToken ? 'OUI' : 'NON -> REGRESSION'
));

// ── Le contexte /api/me expose l'émetteur ────────────────────────────
ligne('');
ligne('=== 3. GET /api/me (emetteur expose) ===');
$me = appeler('/api/me', $sessionAdmin);
ligne(sprintf(
    '  GET /api/me         -> HTTP %s | emitter.source=%s | emitter.name=%s | emitter.isf=%s',
    $me['http'],
    $me['json']['data']['emitter']['source'] ?? '?',
    $me['json']['data']['emitter']['name'] ?? '?',
    $me['json']['data']['emitter']['isf'] ?? '?'
));

$encoded = (string)json_encode($me['json']);
$leak = str_contains($encoded, '"token"')
    || str_contains($encoded, 'TOKEN_COMPANY')
    || str_contains($encoded, (string)$shopToken);
ligne('  fuite de token       -> ' . ($leak ? 'OUI -> PROBLEME' : 'NON (aucun token dans la payload)'));

// ── L'homologation décide de l'assujétissement à la TVA ─────────────
// `isShopAssujeti()` (app.js) verrouille le type de facture sur FV quand
// `store_homologation` est faux. Un super_admin doit conserver
// l'homologation de sa boutique : sinon le modal « Informations Facture »
// affiche « Ce magasin n'est pas assujéti à la TVA ».
ligne('');
ligne('=== 4. store_homologation (assujetissement TVA) ===');

$homologation = $settings['json']['store_homologation'] ?? null;
ligne(sprintf(
    '  super_admin          -> store_homologation=%s | %s',
    var_export($homologation, true),
    $homologation === true ? 'OK (tous les types de facture disponibles)' : 'KO -> le modal verrouillerait le type sur FV'
));

$homologation2 = $settings2['json']['store_homologation'] ?? null;
ligne(sprintf(
    '  caissier             -> store_homologation=%s | %s',
    var_export($homologation2, true),
    $homologation2 === true ? 'OK' : 'KO -> le modal verrouillerait le type sur FV'
));

echo implode(PHP_EOL, $lines) . PHP_EOL;
