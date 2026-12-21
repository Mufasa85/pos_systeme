<?php
/**
 * Verifie ce que l'API OSAT REELLEMENT fait d'un taux non officiel.
 *
 * Constat : le proxy `POST /api/dgi` transmet `rate` + `rate_changed` a OSAT.
 * Question : OSAT accepte-t-il un taux fixe par le super_admin, ou
 * exige-t-il le taux officiel du jour ?
 *
 * Ce script appelle l'API OSAT DIRECTEMENT (sans passer par le proxy) avec
 * deux taux : le taux officiel du jour, puis un taux different. Il compare
 * les reponses.
 *
 * ⚠️ APPEL REEL A L'API OSAT : une facture peut etre creee cote DGI. Le
 *    script utilise un numero de facture bidon et ne conserve rien.
 *
 * Usage : php scripts/verify_dgi_rate_acceptance.php
 */
require_once dirname(__DIR__) . '/config/config.php';

$pdo = new PDO(
    sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', DB_HOST, DB_NAME),
    DB_USER,
    DB_PASS,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

// Emetteur : la boutique 1 (SuperMarché) porte un token.
$boutique = $pdo->query('SELECT nom, token, isf FROM shops WHERE id = 1')->fetch(PDO::FETCH_ASSOC);

if (!$boutique || empty($boutique['token'])) {
    echo "Aucune boutique avec token : test non applicable.\n";
    exit(0);
}

// Taux officiel du jour.
$officiel = null;
$body = @file_get_contents('https://osat-energie.com/dgi/currency/index.php');
if ($body !== false) {
    $decode = json_decode($body, true);
    foreach ((array) $decode as $entry) {
        if (is_array($entry) && strtoupper((string)($entry['type'] ?? '')) === 'USD') {
            $officiel = (float) ($entry['rate'] ?? 0);
            break;
        }
    }
}

echo "Taux officiel du jour : " . ($officiel ?: '(indisponible)') . " Fc\n";
echo "Boutique emettrice      : {$boutique['nom']} (ISF {$boutique['isf']})\n\n";

/**
 * Envoie une facture a OSAT avec un taux donne.
 */
function envoyer(float $taux, array $boutique, bool $rateChanged): array
{
    $payload = [
        'rate'          => $taux,
        'token'         => $boutique['token'],
        'store_isf'     => $boutique['isf'],
        'amount'        => 1000,
        'invoice_number' => 'TEST-RATE-' . substr(md5((string) $taux . microtime(true)), 0, 8),
        'invoice_type'  => 'FV',
        'exoneration'   => '',
        'payments'      => [['type' => 'ESPECES', 'amount' => 1000]],
        'articles'      => [[
            'name' => 'Article de test', 'quantity' => 1, 'price' => 1000,
            'tax_rate' => 16, 'tax_etiquette' => 'B',
        ]],
        'client_name'   => 'TEST', 'client_type' => 'PP', 'client_type_val' => 'PP',
        'client_nif'    => '', 'client_address' => '',
        'store_homologation' => true,
    ];

    if ($rateChanged) {
        $payload['rate_changed'] = true;
    }

    $ch = curl_init('https://osat-energie.com/dgi/');
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 30);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    $response = curl_exec($ch);
    $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $decode = json_decode((string) $response, true);

    return [
        'http'   => $http,
        'success'=> (bool) ($decode['success'] ?? false),
        'message'=> (string) ($decode['message'] ?? ''),
        'brut'    => substr((string) $response, 0, 300),
    ];
}

$echecs = 0;

echo "=== 1) Taux OFFICIEL du jour (reference)\n";
$r1 = envoyer((float) $officiel, $boutique, false);
echo "   HTTP {$r1['http']} | success=" . var_export($r1['success'], true) . "\n";
echo "   message : " . ($r1['message'] ?: '-') . "\n";
echo "   brut    : " . $r1['brut'] . "\n\n";

echo "=== 2) Taux DIFFERENT de l'officiel, AVEC rate_changed=true\n";
$tauxMaison = (float) $officiel + 50;
$r2 = envoyer($tauxMaison, $boutique, true);
echo "   taux transmis : {$tauxMaison} Fc\n";
echo "   HTTP {$r2['http']} | success=" . var_export($r2['success'], true) . "\n";
echo "   message : " . ($r2['message'] ?: '-') . "\n";
echo "   brut    : " . $r2['brut'] . "\n\n";

echo "=== 3) Taux DIFFERENT de l'officiel, SANS rate_changed\n";
$r3 = envoyer($tauxMaison, $boutique, false);
echo "   HTTP {$r3['http']} | success=" . var_export($r3['success'], true) . "\n";
echo "   message : " . ($r3['message'] ?: '-') . "\n";
echo "   brut    : " . $r3['brut'] . "\n\n";

echo "=== Conclusion\n";
if ($r1['success'] && !$r2['success'] && !$r3['success']) {
    echo "   OSAT REFUSE un taux different du taux officiel du jour,\n";
    echo "   AVEC ou SANS le flag `rate_changed`.\n";
    echo "   => Le flag ne change rien cote OSAT : c'est un simple marqueur.\n";
    echo "   => Pour que le taux house soit pris en consideration, OSAT doit\n";
    echo "      etre modifie (cote distant) ou l'emetteur doit signer avec\n";
    echo "      un taux different du taux du jour.\n";
} elseif ($r1['success'] && $r2['success']) {
    echo "   OSAT ACCEPTE un taux different du taux officiel du jour.\n";
    echo "   => Le flag `rate_changed` n'est pas necessaire pour l'acceptation,\n";
    echo "      mais reste utile comme marqueur.\n";
} else {
    echo "   Resultat inattendu : a lire dans les sorties ci-dessus.\n";
    $echecs++;
}
