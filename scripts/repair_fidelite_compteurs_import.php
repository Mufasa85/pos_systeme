<?php

/**
 * Répare les compteurs de fidélité pollues par l'import « magasin externe ».
 *
 * CONTEXTE
 *   L'import de clients (ClientFideliteImportService) applique le delta de
 *   points via `Fidelite::updateSolde()` en passant par le compteur
 *   `gagne` / `utilise`. Or un ajustement d'import n'est NI un gain NI une
 *   utilisation RÉELLE : c'est un report de solde repris d'un autre magasin.
 *
 *   Conséquence observée en production :
 *
 *     Jean Kaboré  : import +1 500 puis achat +190
 *                    → l'écran affiche « +1 690 points gagnés »
 *                    → le client n'en a réellement gagné que 190
 *
 *     Marie Ilunga : import +250 puis achat +4 280
 *                    → l'écran affiche « +4 530 points gagnés »
 *                    → le client n'en a réellement gagné que 4 280
 *
 *   Le SOLDE, lui, est juste : l'import passe par le ledger et la
 *   réconciliation « somme des mouvements = solde du compte » tient. Seul le
 *   compteur d'affichage est faussé.
 *
 * CE QUE FAIT CE SCRIPT
 *   Recalcule `total_gagne` et `total_utilise` de chaque compte à partir
 *   des mouvements RÉELS du ledger :
 *
 *     total_gagne   = somme des mouvements de type 'gain'
 *     total_utilise = somme des mouvements de type 'utilisation'
 *
 *   Les mouvements de type 'ajustement' (imports) sont donc EXCLUSS des
 *   compteurs — c'est exactement le comportement corrigé côté application.
 *
 * ⚠️ Le SOLDE n'est PAS touché : il est déjà juste, et le recalculer
 *    à partir du ledger reviendrait à écraser la vérité du terrain.
 *    Le script VERIFIE sa cohérence et le signale s'il diverge.
 *
 * USAGE
 *   php scripts/repair_fidelite_compteurs_import.php              # rapport seul (dry-run)
 *   php scripts/repair_fidelite_compteurs_import.php --yes        # applique la réparation
 *   php scripts/repair_fidelite_compteurs_import.php --yes --backup=backup_compteurs.sql
 *
 * Le code applicatif est corrigé côté
 * ClientFideliteImportService::ecrireClient() : ce script ne sert qu'à
 * réparer les données DÉJÀ importées.
 */

require_once dirname(__DIR__) . '/vendor/autoload.php';
require_once dirname(__DIR__) . '/config/config.php';

use App\Core\Database;

// ---------------------------------------------------------------------------
// Options CLI
// ---------------------------------------------------------------------------

$execute = false;
$backupFile = null;

foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--yes') {
        $execute = true;
    } elseif ($arg === '--dry-run') {
        $execute = false;
    } elseif (preg_match('/^--backup=(.+)$/', $arg, $m)) {
        $backupFile = $m[1];
    } else {
        fwrite(STDERR, "Option inconnue : {$arg}\n");
        fwrite(STDERR, "Usage : php scripts/repair_fidelite_compteurs_import.php [--yes] [--backup=fichier.sql]\n");
        exit(1);
    }
}

// ---------------------------------------------------------------------------
// Connexion
// ---------------------------------------------------------------------------

$pdo = Database::getInstance()->getConnection();

// ---------------------------------------------------------------------------
// Analyse
// ---------------------------------------------------------------------------

/**
 * Compare les compteurs du compte aux mouvements réels du ledger.
 *
 * @return array<int,array<string,mixed>>
 */
function analyserComptes(\PDO $pdo): array
{
    $sql = <<<SQL
        SELECT
            f.id                AS compte_id,
            f.client_id         AS client_id,
            c.nom_client        AS nom_client,
            f.solde_points      AS solde_compte,
            f.total_gagne       AS total_gagne,
            f.total_utilise     AS total_utilise,
            COALESCE(SUM(CASE WHEN m.type = 'gain'        THEN m.points END), 0) AS ledger_gain,
            COALESCE(SUM(CASE WHEN m.type = 'utilisation' THEN m.points END), 0) AS ledger_utilise,
            COALESCE(SUM(CASE WHEN m.type = 'ajustement'  THEN m.points END), 0) AS ledger_ajustement,
            COALESCE(SUM(m.points), 0) AS ledger_total
        FROM fidelite_comptes f
        JOIN clients c ON c.id = f.client_id
        LEFT JOIN fidelite_mouvements m ON m.client_id = f.client_id
        GROUP BY f.id, f.client_id, c.nom_client, f.solde_points,
                 f.total_gagne, f.total_utilise
        ORDER BY f.client_id
    SQL;

    $lignes = $pdo->query($sql)->fetchAll(\PDO::FETCH_ASSOC);

    foreach ($lignes as &$ligne) {
        $ligne['ecart_gagne']   = (int) $ligne['total_gagne']   - (int) $ligne['ledger_gain'];
        $ligne['ecart_utilise'] = (int) $ligne['total_utilise'] - (int) $ligne['ledger_utilise'];
        $ligne['ecart_solde']   = (int) $ligne['solde_compte']  - (int) $ligne['ledger_total'];
    }
    unset($ligne);

    return $lignes;
}

$lignes = analyserComptes($pdo);

$aReparer = array_values(array_filter($lignes, function (array $l) {
    return $l['ecart_gagne'] !== 0 || $l['ecart_utilise'] !== 0;
}));

// ---------------------------------------------------------------------------
// Rapport
// ---------------------------------------------------------------------------

echo "\n=== Compteurs de fidélité — diagnostic ===\n\n";

printf("%-8s %-24s %12s %12s %12s\n", 'CLIENT', 'NOM', 'COMPTEUR', 'LEDGER', 'ECART');
echo str_repeat('-', 74) . "\n";

foreach ($aReparer as $l) {
    printf(
        "%-8s %-24s %12s %12s %12s\n",
        '#' . $l['client_id'],
        mb_substr((string) $l['nom_client'], 0, 24),
        $l['ecart_gagne'] !== 0 ? (int) $l['total_gagne'] : (int) $l['total_utilise'],
        $l['ecart_gagne'] !== 0 ? (int) $l['ledger_gain'] : (int) $l['ledger_utilise'],
        $l['ecart_gagne'] !== 0 ? $l['ecart_gagne'] : $l['ecart_utilise']
    );
}

echo "\n";

if (!$aReparer) {
    echo "✅ Aucun compteur à corriger.\n";
    exit(0);
}

echo "⚠️  " . count($aReparer) . " compte(s) à corriger.\n";

// ── Le solde ne doit JAMAIS diverger ───────────────────────────────────
//
// Si le solde du compte ne correspond pas à la somme des mouvements, la
// réparation des compteurs ne suffirait pas : il faudrait traiter le
// ledger lui-même. On le signale et on n'y touche pas.
$soldesDivergents = array_values(array_filter($lignes, function (array $l) {
    return $l['ecart_solde'] !== 0;
}));

if ($soldesDivergents) {
    echo "\n🚨 ATTENTION : " . count($soldesDivergents) . " compte(s) ont un SOLDE\n";
    echo "   qui diverge du ledger (écart different d'un ajustement d'import).\n";
    echo "   Ce script ne touche QUE les compteurs d'affichage : ces soldes\n";
    echo "   doivent être traités séparément.\n";
    foreach ($soldesDivergents as $l) {
        printf("      client #%s (%s) : solde=%s, somme ledger=%s, ecart=%+d\n",
            $l['client_id'],
            mb_substr((string) $l['nom_client'], 0, 24),
            $l['solde_compte'],
            $l['ledger_total'],
            $l['ecart_solde']
        );
    }
}

// ---------------------------------------------------------------------------
// Sauvegarde
// ---------------------------------------------------------------------------

if ($execute && $backupFile === null) {
    // La sauvegarde va dans `backups/` : c'est une donnée d'exploitation
    // (retour arrière), jamais versionnée (cf. .gitignore).
    $backupDir = dirname(__DIR__) . '/backups';
    if (!is_dir($backupDir)) {
        @mkdir($backupDir, 0775, true);
    }
    $backupFile = $backupDir . '/backup_fidelite_compteurs_' . date('Ymd_His') . '.sql';
}

if ($execute) {
    $sauvegarde = "-- Sauvegarde des compteurs de fidélité avant réparation\n";
    $sauvegarde .= "-- Généré le " . date('Y-m-d H:i:s') . "\n\n";

    foreach ($aReparer as $l) {
        $sauvegarde .= "UPDATE fidelite_comptes SET total_gagne = " . (int) $l['total_gagne']
            . ", total_utilise = " . (int) $l['total_utilise']
            . " WHERE id = " . (int) $l['compte_id'] . ";\n";
    }

    if (file_put_contents($backupFile, $sauvegarde) === false) {
        fwrite(STDERR, "❌ Impossible d'écrire la sauvegarde {$backupFile}.\n");
        exit(1);
    }

    echo "💾 Sauvegarde : {$backupFile}\n";
}

// ---------------------------------------------------------------------------
// Application
// ---------------------------------------------------------------------------

if (!$execute) {
    echo "\n(DRY-RUN — aucune écriture. Relancer avec --yes pour appliquer.)\n";
    exit(0);
}

echo "\n=== Application ===\n";

$pdo->beginTransaction();

try {
    foreach ($aReparer as $l) {
        $stmt = $pdo->prepare(
            'UPDATE fidelite_comptes
             SET total_gagne = :gagne, total_utilise = :utilise
             WHERE id = :id'
        );
        $stmt->execute([
            ':gagne'   => (int) $l['ledger_gain'],
            ':utilise' => (int) $l['ledger_utilise'],
            ':id'      => (int) $l['compte_id'],
        ]);

        printf(
            "   client #%s (%s) : total_gagne %+d → %+d | total_utilise %+d → %+d\n",
            $l['client_id'],
            mb_substr((string) $l['nom_client'], 0, 24),
            (int) $l['total_gagne'],
            (int) $l['ledger_gain'],
            (int) $l['total_utilise'],
            (int) $l['ledger_utilise']
        );
    }

    $pdo->commit();
} catch (\Throwable $e) {
    $pdo->rollBack();
    fwrite(STDERR, "❌ Erreur, restauration : " . $e->getMessage() . "\n");
    exit(1);
}

// ---------------------------------------------------------------------------
// Vérification
// ---------------------------------------------------------------------------

echo "\n=== Vérification ===\n";

$reste = array_values(array_filter(analyserComptes($pdo), function (array $l) {
    return $l['ecart_gagne'] !== 0 || $l['ecart_utilise'] !== 0;
}));

if ($reste) {
    echo "❌ " . count($reste) . " compte(s) restent incohérents.\n";
    exit(1);
}

echo "✅ Tous les compteurs sont cohérents avec le ledger.\n";
