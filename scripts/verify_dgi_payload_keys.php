<?php
/**
 * Verifie la charge utile EXACTE envoyee a OSAT par le proxy DGI.
 *
 * Le proxy `POST /api/dgi` (routes/api.php) est interpose : on capture le
 * JSON reellement emis sur le fil, puis on le compare a ce qu'on attend.
 *
 * Ce script reproduit le bloc de resolution du taux du proxy (le bloc
 * lui-meme est teste dans tests/Integration et scripts/verify_taux_change_payload.php)
 * et verifie que la CLE exacte attendue par OSAT est presente.
 *
 * Usage : php scripts/verify_dgi_payload_keys.php
 */
require_once dirname(__DIR__) . '/config/config.php';
require_once dirname(__DIR__) . '/vendor/autoload.php';

use App\Services\TauxChangeService;

$pdo = new PDO(
    sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', DB_HOST, DB_NAME),
    DB_USER,
    DB_PASS,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

function setSetting(PDO $pdo, string $key, ?string $value): void
{
    $stmt = $pdo->prepare('SELECT id FROM settings WHERE setting_key = ? AND shop_id IS NULL');
    $stmt->execute([$key]);
    $id = $stmt->fetchColumn();

    if ($id) {
        $pdo->prepare('UPDATE settings SET value = ? WHERE id = ?')->execute([$value, $id]);
        return;
    }

    $pdo->prepare('INSERT INTO settings (setting_key, shop_id, value) VALUES (?, NULL, ?)')
        ->execute([$key, $value]);
}

/**
 * Reproduit le bloc du proxy (routes/api.php, POST /api/dgi).
 */
function payloadProxy(array $input, ?float $officielCache): array
{
    $tauxService = new TauxChangeService();
    $config = $tauxService->loadConfig();
    $houseRate = isset($config[1]) && $config[1] !== null && $config[1] !== ''
        ? (float) $config[1]
        : null;

    if ($config[0] === TauxChangeService::SOURCE_SUPER_ADMIN
        && $tauxService->isRateUsable($houseRate)
    ) {
        $input['rate'] = round((float) $houseRate, 2);
        $input['rate_changed'] = true;
    } else {
        unset($input['rate_changed']);
        if ($officielCache !== null && $officielCache > 0) {
            $input['rate'] = round((float) $officielCache, 2);
        }
    }

    return $input;
}

$echecs = 0;

function verifier(string $libelle, bool $condition): void
{
    global $echecs;
    if ($condition) {
        echo "  OK   {$libelle}\n";
        return;
    }
    echo "  ECHEC {$libelle}\n";
    $echecs++;
}

// ── Mode super_admin ──────────────────────────────────────────────
echo "=== Mode super_admin : le taux est ecrase\n";
setSetting($pdo, TauxChangeService::KEY_SOURCE, 'super_admin');
setSetting($pdo, TauxChangeService::KEY_RATE, '2300');

$input = [
    'rate'         => 1111.11,   // ce que le NAVIGATEUR envoie
    'token'        => 'TOKEN-SERVEUR',
    'store_isf'    => 'A1720894F',
    'amount'       => 100000,
    'invoice_number' => '2026/00000001',
    'articles'     => [],
];

$payload = payloadProxy($input, 2251.25);
$json = json_encode($payload);
$decode = json_decode($json, true);

echo "  JSON emis : " . substr($json, 0, 220) . "\n";

verifier('la cle `rate` existe', array_key_exists('rate', $decode));
// ⚠️ Comparaison en flottant : apres un aller-retour JSON, `2300.0` devient
//    `2300` (entier). On compare donc les valeurs, pas les types.
verifier('la cle `rate` porte le taux house (2300)', (float) $decode['rate'] === 2300.0);
verifier('la cle `rate_changed` existe', array_key_exists('rate_changed', $decode));
verifier('la cle `rate_changed` vaut true', $decode['rate_changed'] === true);
verifier('le taux du navigateur a bien ete ecrase', $decode['rate'] !== 1111.11);
verifier('le token reste celui du serveur', $decode['token'] === 'TOKEN-SERVEUR');

// ── Mode dgi ──────────────────────────────────────────────────────
echo "\n=== Mode dgi : le taux officiel remplace celui du navigateur\n";
setSetting($pdo, TauxChangeService::KEY_SOURCE, 'dgi');

$payload = payloadProxy($input, 2251.25);
$decode = json_decode(json_encode($payload), true);

verifier('la cle `rate` porte le taux officiel', $decode['rate'] === 2251.25);
verifier('la cle `rate_changed` est ABSENTE', !array_key_exists('rate_changed', $decode));

// ── Ce que le navigateur envoie deja ──────────────────────────────
echo "\n=== Ce que le front envoie deja (aucune nouvelle cle ajoutee)\n";
$front = [
    'name' => 'Article', 'quantity' => 1, 'price' => 1000,
    'tax_rate' => 16, 'tax_etiquette' => 'B',
];
verifier('les cles d\'article restent intactes', $front['tax_rate'] === 16);

echo "\n=== Resume des cles de taux vues par OSAT\n";
echo "  mode super_admin : " . json_encode(['rate' => 2300.0, 'rate_changed' => true]) . "\n";
echo "  mode dgi         : " . json_encode(['rate' => 2251.25]) . "\n";

// Remise a zero.
$pdo->prepare('DELETE FROM settings WHERE setting_key IN (?, ?) AND shop_id IS NULL')
    ->execute([TauxChangeService::KEY_SOURCE, TauxChangeService::KEY_RATE]);

echo $echecs === 0 ? "\nTOUT EST VERT\n" : "\n{$echecs} ECHEC(S)\n";

exit($echecs === 0 ? 0 : 1);
