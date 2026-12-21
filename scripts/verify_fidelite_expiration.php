<?php

/**
 * Vérification de l'expiration des points de fidélité.
 *
 * Scénario :
 *   1. un client accumule des points ;
 *   2. sa date d'expiration est repoussée dans le passé ;
 *   3. le job `scripts/expire_fidelite.php` s'exécute ;
 *   4. le solde passe à 0 et un mouvement 'expiration' est écrit au ledger ;
 *   5. le job est idempotent (une 2e exécution ne fait rien de plus).
 *
 * Usage : DB_NAME=pos_systeme_test php scripts/verify_fidelite_expiration.php
 */

require_once dirname(__DIR__) . '/vendor/autoload.php';
require_once dirname(__DIR__) . '/app/core/Database.php';

use App\Core\Database;
use App\Models\Fidelite;

$db = Database::getInstance();
$pdo = $db->getConnection();
$fidelite = new Fidelite();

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

// ── Paramètre d'expiration ──────────────────────────────────────────────
echo "\n=== Préparation ===\n";

$settings = new \App\Models\Settings();
$settings->set('fidelite_expire_mois', '12', null);
$settings->set('fidelite_valeur_point_fc', '10', null);

$pdo->prepare(
    'INSERT INTO clients (numero, nom_client, code_client, type_client_id) VALUES (?, ?, ?, 1)'
)->execute(['0900' . bin2hex(random_bytes(4)), 'Client Expiration', 'EXPF' . bin2hex(random_bytes(3))]);
$clientId = (int) $pdo->lastInsertId();

$compte = $fidelite->getOrCreateCompte($clientId);
$compteId = (int) $compte['id'];

// 500 points gagnés, avec un mouvement écrit (pour dater l'expiration).
$fidelite->updateSolde($compteId, 500, 'gagne');
$fidelite->ajouterMouvement([
    'compte_id'          => $compteId,
    'client_id'          => $clientId,
    'vente_id'           => null,
    'type'               => 'gain',
    'points'             => 500,
    'solde_apres'        => 500,
    'valeur_unitaire_fc' => 10,
    'valeur_fc'          => 5000.00,
    'motif'              => 'Achat (test expiration)',
    'user_id'            => null,
    'shop_id'            => null,
]);

verifier('Le solde de départ est 500 points', $fidelite->getSolde($clientId) === 500);

// ── 1. La date d'expiration est posée ───────────────────────────────────
echo "\n=== 1. Pose de la date d'expiration ===\n";

$expireLe = $fidelite->poserExpiration($compteId, 12);
verifier('Une date d\'expiration est posée', $expireLe !== null, (string) $expireLe);

$attendu = date('Y-m-d', strtotime('+12 months'));
verifier(
    'La date est à 12 mois du dernier mouvement',
    $expireLe === $attendu,
    $expireLe . ' != ' . $attendu
);

// ── 2. On simule le passage du temps ────────────────────────────────────
echo "\n=== 2. Simulation : la date d'expiration est dépassée ===\n";

$pdo->prepare('UPDATE fidelite_comptes SET expire_le = ? WHERE id = ?')
    ->execute([date('Y-m-d', strtotime('-1 day')), $compteId]);

verifier(
    'Le solde lu est déjà 0 (point expiré non utilisable)',
    $fidelite->getSolde($clientId) === 0,
    'solde=' . $fidelite->getSolde($clientId)
);

$expired = $fidelite->getComptesExpires();
verifier(
    'Le compte est listé parmi les comptes à expirer',
    count($expired) === 1,
    'nb=' . count($expired)
);

/**
 * Lance le job d'expiration dans un sous-processus PHP.
 *
 * ⚠️ Deux pièges Windows, contournés ici :
 *   1. `exec()` passe par `cmd.exe`, qui ne connaît pas la syntaxe
 *      `VAR=valeur` (il faut `set VAR=valeur`) → on passe par `putenv()`
 *      dans un processus PHP enfant.
 *   2. Un code `php -r` contenant des quotes imbriquées est un enfer à
 *      escaping → on écrit un fichier temporaire, ce qui est lisible et
 *      sans ambiguïté.
 *
 * @return array{sortie:array, code:int}
 */
function lancerJob(): array
{
    // ⚠️ Les chemins sont passés par l'ENVIRONNEMENT, pas dans le code PHP
    //    du runner : `var_export()` produit une chaîne à simple quote
    //    contenant des backslashes Windows (`C:\Users\CESAR PAYSAYO\...`),
    //    qui casse le parsing du fichier runner.
    $runner = tempnam(sys_get_temp_dir(), 'fidjob') . '.php';
    file_put_contents($runner, '<?php' . "\n"
        . 'putenv("FIDELITE_JOB=" . getenv("FIDELITE_JOB_PATH"));' . "\n"
        . 'putenv("DB_NAME=" . getenv("FIDELITE_DB_NAME"));' . "\n"
        . 'passthru(getenv("PHP_BINARY_PATH") . " " . escapeshellarg(getenv("FIDELITE_JOB")) . " 2>&1", $c);' . "\n"
        . 'exit($c);' . "\n");

    putenv('FIDELITE_JOB_PATH=' . dirname(__DIR__) . '/scripts/expire_fidelite.php');
    putenv('FIDELITE_DB_NAME=' . DB_NAME);
    putenv('PHP_BINARY_PATH=' . PHP_BINARY);

    $sortie = [];
    $codeExec = 0;
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($runner) . ' 2>&1', $sortie, $codeExec);

    @unlink($runner);

    return ['sortie' => $sortie, 'code' => $codeExec];
}

// ── 3. Le job s'exécute ─────────────────────────────────────────────────
echo "\n=== 3. Exécution du job d'expiration ===\n";

$resultat = lancerJob();
echo '  ' . implode("\n  ", array_slice($resultat['sortie'], -6)) . "\n";

verifier('Le job se termine sans erreur', $resultat['code'] === 0, 'code=' . $resultat['code']);

$compteApres = $fidelite->getCompte($clientId);
verifier(
    'Le solde en base passe à 0',
    (int) $compteApres['solde_points'] === 0,
    'solde=' . $compteApres['solde_points']
);

$mvt = $pdo->prepare(
    'SELECT type, points, solde_apres FROM fidelite_mouvements WHERE compte_id = ? AND type = "expiration"'
);
$mvt->execute([$compteId]);
$expiration = $mvt->fetch(\PDO::FETCH_ASSOC);

verifier('Un mouvement « expiration » est écrit au ledger', $expiration !== false);
verifier(
    'Le mouvement retire les 500 points',
    (int) ($expiration['points'] ?? 0) === -500,
    json_encode($expiration ?? [])
);
verifier(
    'Le solde après le mouvement est 0',
    (int) ($expiration['solde_apres'] ?? -1) === 0
);

// ── 4. Idempotence ──────────────────────────────────────────────────────
echo "\n=== 4. Idempotence (2e exécution) ===\n";

$avant = (int) $pdo->query(
    'SELECT COUNT(*) FROM fidelite_mouvements WHERE compte_id = ' . $compteId
)->fetchColumn();

$resultat2 = lancerJob();

$apres = (int) $pdo->query(
    'SELECT COUNT(*) FROM fidelite_mouvements WHERE compte_id = ' . $compteId
)->fetchColumn();

verifier(
    'Aucun mouvement supplémentaire n\'est écrit',
    $avant === $apres,
    $avant . ' -> ' . $apres
);
verifier(
    'Le solde reste à 0',
    (int) $fidelite->getCompte($clientId)['solde_points'] === 0
);

// ── 5. Un achat prolonge la validité ───────────────────────────────────
echo "\n=== 5. Un achat prolonge la validité ===\n";

$pdo->prepare('UPDATE fidelite_comptes SET expire_le = ? WHERE id = ?')
    ->execute([date('Y-m-d', strtotime('-1 day')), $compteId]);

$fidelite->prolongerExpiration($compteId);

$compteFinal = $fidelite->getCompte($clientId);
verifier(
    'La date d\'expiration est repoussée dans le futur',
    ($compteFinal['expire_le'] ?? '') > date('Y-m-d'),
    (string) $compteFinal['expire_le']
);

// ── Nettoyage ───────────────────────────────────────────────────────────
echo "\n=== Nettoyage ===\n";

$pdo->prepare('DELETE FROM fidelite_mouvements WHERE client_id = ?')->execute([$clientId]);
$pdo->prepare('DELETE FROM fidelite_comptes WHERE client_id = ?')->execute([$clientId]);
$pdo->prepare('DELETE FROM clients WHERE id = ?')->execute([$clientId]);
$settings->set('fidelite_expire_mois', '0', null);
echo "  Données de test supprimées.\n";

echo "\n" . str_repeat('=', 60) . "\n";
echo "  RESULTAT : $ok verification(s) OK, $erreurs echec(s)\n";
echo str_repeat('=', 60) . "\n";

exit($erreurs > 0 ? 1 : 0);
