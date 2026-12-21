<?php

/**
 * Expiration des points de fidélité.
 *
 * Le solde de points est une DETTE COMMERCIALE (un passif) : sans une
 * règle de validité, il grossit sans fin et la boutique ne sait plus ce
 * qu'elle doit à ses clients. Ce job applique la règle :
 *
 *   - un compte dont la date d'expiration est dépassée ET dont le solde est
 *     positif perd ses points (le solde passe à 0) ;
 *   - l'opération est écrite au LEDGER (type 'expiration') : l'historique
 *     reste complet et traçable, on n'efface jamais un mouvement.
 *
 * ⚠️ Règles :
 *   - Seuls les comptes avec un solde POSITIF sont concernés : un client
 *     sans points n'a rien à perdre.
 *   - La durée de validité vient du paramètre GLOBAL `fidelite_expire_mois`
 *     (0 = pas d'expiration → le job ne fait rien).
 *   - Un achat prolonge la validité du client (cf. `Fidelite::prolongerExpiration()`,
 *     appelé par SaleController) : le points « du client actif » ne
 *     Dartmouth pas pendant qu'il achète.
 *   - Le job est IDEMPOTENT : le relancer dix fois expire le compte une
 *     seule fois (le solde passe à 0, et 0 n'est plus selectionnable).
 *
 * Usage :
 *   php scripts/expire_fidelite.php
 *   php scripts/expire_fidelite.php --simulation
 *
 * Cron (quotidien, à 2h du matin) :
 *   0 2 * * * php /chemin/vers/scripts/expire_fidelite.php
 */

require_once dirname(__DIR__) . '/vendor/autoload.php';

use App\Core\Database;
use App\Models\Fidelite;

$simulation = in_array('--simulation', $argv, true);

$db = Database::getInstance();
$pdo = $db->getConnection();
$fidelite = new Fidelite();

$params = $fidelite->getParametres();

echo '[' . date('Y-m-d H:i:s') . "] Expiration des points de fidelite\n";

// ── Parametre d'expiration ──────────────────────────────────────────────
if ($params['expire_mois'] <= 0) {
    echo "  → Expiration desactivee (fidelite_expire_mois = 0).\n";
    echo "  → Le passif fidelite n'est pas borne : suivez-le sur la page /fidelite.\n";
    exit(0);
}

echo "  → Duree de validite : {$params['expire_mois']} mois\n";

// ── Comptes a expirer ───────────────────────────────────────────────────
$comptes = $fidelite->getComptesExpires();

if (empty($comptes)) {
    echo "  → Aucun compte a expirer.\n";
    exit(0);
}

echo '  → ' . count($comptes) . " compte(s) a expirer\n\n";

$expires = 0;
$pointsPerdus = 0;
$valeurPerdue = 0.0;

foreach ($comptes as $compte) {
    $compteId = (int) $compte['id'];
    $clientId = (int) $compte['client_id'];
    $solde = (int) $compte['solde_points'];
    $expireLe = (string) $compte['expire_le'];

    if ($simulation) {
        echo sprintf(
            "  [SIMULATION] %s (client #%d) : %d points = %s Fc — expire le %s\n",
            $compte['nom_client'] ?? '?',
            $clientId,
            $solde,
            number_format($solde * $params['valeur_point'], 2, ',', ' '),
            $expireLe
        );
        $expires++;
        $pointsPerdus += $solde;
        $valeurPerdue += $solde * $params['valeur_point'];
        continue;
    }

    try {
        $pdo->beginTransaction();

        // 1. Le solde passe à 0 (décrément du solde exact).
        $applique = $fidelite->updateSolde($compteId, -$solde, null, true);

        if (!$applique) {
            $pdo->rollBack();
            echo '  [IGNORE] ' . ($compte['nom_client'] ?? '?') . " : solde déjà modifié (concurrence)\n";
            continue;
        }

        // 2. Le mouvement est écrit au ledger (l'historique reste complet).
        $fidelite->ajouterMouvement([
            'compte_id'          => $compteId,
            'client_id'          => $clientId,
            'vente_id'           => null,
            'type'               => 'expiration',
            'points'             => -$solde,
            'solde_apres'        => 0,
            'valeur_unitaire_fc' => $params['valeur_point'],
            'valeur_fc'          => round($solde * $params['valeur_point'], 2),
            'motif'              => 'Expiration des points (validite depassee le ' . $expireLe . ')',
            'user_id'            => null,
            'shop_id'            => $compte['shop_id'] ?? null,
        ]);

        // 3. La date d'expiration est repoussee : le client repart avec un
        //    solde nul et une nouvelle periode de validite.
        $fidelite->poserExpiration($compteId, $params['expire_mois']);

        $pdo->commit();

        $expires++;
        $pointsPerdus += $solde;
        $valeurPerdue += $solde * $params['valeur_point'];

        echo sprintf(
            "  [EXPIRE] %s (client #%d) : -%d points (%s Fc)\n",
            $compte['nom_client'] ?? '?',
            $clientId,
            $solde,
            number_format($solde * $params['valeur_point'], 2, ',', ' ')
        );
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[fidelite] expiration error: ' . $e->getMessage());
        echo '  [ERREUR] ' . ($compte['nom_client'] ?? '?') . ' : ' . $e->getMessage() . "\n";
    }
}

echo "\n" . str_repeat('-', 60) . "\n";
printf(
    "  %s : %d compte(s), %d points perdus, %s Fc de passif libere\n",
    $simulation ? 'SIMULATION' : 'RESULTAT',
    $expires,
    $pointsPerdus,
    number_format($valeurPerdue, 2, ',', ' ')
);
echo str_repeat('-', 60) . "\n";
