<?php
/**
 * Verification du bloc de resolution du taux dans le payload DGI.
 *
 * Ce script reproduit EXACTEMENT la logique du bloc insere dans
 * `routes/api.php` (POST /api/dgi) et verifie les deux branches :
 *   - mode super_admin : `rate` = taux house + `rate_changed` = true ;
 *   - mode dgi        : `rate` = taux officiel, pas de `rate_changed`.
 *
 * Il n'appelle JAMAIS l'API DGI : seule la resolution du taux est testee.
 *
 * Usage : php scripts/verify_taux_change_payload.php
 */
require_once dirname(__DIR__) . '/config/config.php';
require_once dirname(__DIR__) . '/vendor/autoload.php';

use App\Services\OfficialCurrencyService;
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
 * Reproduit le bloc de `routes/api.php` (POST /api/dgi).
 *
 * @return array<string, mixed> Le payload tel qu'il partirait vers l'API.
 */
function resoudrePayload(array $input, ?float $tauxOfficielCache): array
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
        if ($tauxOfficielCache !== null && $tauxOfficielCache > 0) {
            $input['rate'] = round((float) $tauxOfficielCache, 2);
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

$payloadNavigateur = ['rate' => 1111.11, 'articles' => [], 'amount' => 1000];

echo "=== Mode super_admin (taux house = 2300)\n";
setSetting($pdo, TauxChangeService::KEY_SOURCE, 'super_admin');
setSetting($pdo, TauxChangeService::KEY_RATE, '2300');

$payload = resoudrePayload($payloadNavigateur, 2251.25);
verifier('rate = 2300 (le taux house remplace celui du navigateur)', $payload['rate'] === 2300.0);
verifier('rate_changed = true', ($payload['rate_changed'] ?? false) === true);
verifier('le navigateur ne peut pas imposer son rate', $payload['rate'] !== 1111.11);

echo "=== Mode dgi (taux officiel = 2251.25)\n";
setSetting($pdo, TauxChangeService::KEY_SOURCE, 'dgi');

$payload = resoudrePayload($payloadNavigateur, 2251.25);
verifier('rate = 2251.25 (taux officiel)', $payload['rate'] === 2251.25);
verifier('pas de rate_changed', !isset($payload['rate_changed']));

echo "=== Mode dgi, cache officiel vide (API OSAT hors service)\n";
$payload = resoudrePayload($payloadNavigateur, null);
verifier('on conserve la valeur du navigateur (comportement historique)', $payload['rate'] === 1111.11);
verifier('pas de rate_changed', !isset($payload['rate_changed']));

echo "=== Mode super_admin, taux house invalide (hors bornes)\n";
setSetting($pdo, TauxChangeService::KEY_SOURCE, 'super_admin');
setSetting($pdo, TauxChangeService::KEY_RATE, '50');

$payload = resoudrePayload($payloadNavigateur, 2251.25);
verifier('repli sur le taux officiel', $payload['rate'] === 2251.25);
verifier('pas de rate_changed', !isset($payload['rate_changed']));

// Remise a zero : la configuration ne doit pas rester en base.
$pdo->prepare('DELETE FROM settings WHERE setting_key IN (?, ?) AND shop_id IS NULL')
    ->execute([TauxChangeService::KEY_SOURCE, TauxChangeService::KEY_RATE]);

echo $echecs === 0 ? "\nTOUT EST VERT\n" : "\n{$echecs} ECHEC(S)\n";

exit($echecs === 0 ? 0 : 1);
