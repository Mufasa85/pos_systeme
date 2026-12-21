<?php

/**
 * Verification de bout en bout de l'import de clients + points de fidelite.
 *
 * Construit un fichier Excel REALISTE (avec les pieges), le fait
 * analyser (dry-run) puis importer, et verifie le resultat.
 *
 * Usage : DB_NAME=pos_scratch php scripts/verify_fidelite_import.php
 */

require_once dirname(__DIR__) . '/config/config.php';
require_once dirname(__DIR__) . '/vendor/autoload.php';

use App\Models\Fidelite;
use App\Services\ClientFideliteImportService;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

$ok = 0;
$ko = 0;

function verifie(string $libelle, bool $condition, string $detail = ''): void
{
    global $ok, $ko;

    if ($condition) {
        $ok++;
        echo "  [OK]   $libelle\n";
    } else {
        $ko++;
        echo "  [KO]   $libelle" . ($detail !== '' ? " -> $detail" : '') . "\n";
    }
}

echo "\n=== 1. Construction du fichier de test ===\n";

$spreadsheet = new Spreadsheet();
$sheet = $spreadsheet->getActiveSheet();
$sheet->setTitle('Clients');
$sheet->fromArray([
    'telephone',
    'nom',
    'points',
    'date_expiration',
    'type_client',
    'adresse',
    'nif',
    'email',
], null, 'A1');

// Lignes avec les pieges:
//  - telephone au format +243 / avec espaces
//  - points avec separateur de milliers
//  - points negatifs
//  - points illisibles
//  - telephone trop court
//  - telephone vide
//  - nom vide
//  - doublon de telephone dans le fichier
//  - date d'expiration illisible
$sheet->fromArray([
    ['0812345678', 'Jean Kaboré', '1500', '', 'PP', 'Goma', '0012345678', 'jean@example.cd'],
    ['+243 99 876 5432', 'Marie Ilunga', '250', '2027-06-30', 'PM', 'Bukavu', '', 'marie@example.cd'],
    ['0811 112 223', 'Pierre Mwamba', '0', '', 'PP', '', '', ''],
    ['0812345679', 'Solde Negatif', '-100', '', 'PP', '', '', ''],
    ['0812345680', 'Solde Illisible', 'abc', '', 'PP', '', '', ''],
    ['08123', 'Telephone Court', '100', '', 'PP', '', '', ''],
    ['', 'Telephone Vide', '100', '', 'PP', '', '', ''],
    ['', 'Nom Vide', '100', '', 'PP', '', '', ''],
    ['0812345678', 'Doublon Fichier', '999', '', 'PP', '', '', ''],
    ['0812345681', 'Date Illisible', '100', '32/13/2027', 'PP', '', '', ''],
    ['0812345682', 'Client Normal', '1 500', '', 'PP', '', '', ''],
], null, 'A2');

$chemin = sys_get_temp_dir() . '/test_import_fidelite_' . getmypid() . '.xlsx';
IOFactory::createWriter($spreadsheet, 'Xlsx')->save($chemin);
verifie('Fichier de test cree', is_file($chemin), $chemin);

echo "\n=== 2. Dry-run (aucune ecriture attendue) ===\n";

$pdo = new PDO(
    'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
    DB_USER,
    DB_PASS,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

$clientsAvant = (int) $pdo->query('SELECT COUNT(*) FROM clients')->fetchColumn();
$mouvementsAvant = (int) $pdo->query('SELECT COUNT(*) FROM fidelite_mouvements')->fetchColumn();

$service = new ClientFideliteImportService();
$analyse = $service->analyser($chemin);

print_r($analyse['summary']);
foreach ($analyse['lignes'] as $ligne) {
    printf(
        "  ligne %-3s %-12s %-18s tel=%-16s msg=%s\n",
        $ligne['ligne'],
        $ligne['statut'],
        substr((string) $ligne['nom'], 0, 18),
        substr((string) $ligne['telephone'], 0, 16),
        $ligne['message']
    );
}

verifie(
    'Le dry-run ne cree AUCUN client',
    (int) $pdo->query('SELECT COUNT(*) FROM clients')->fetchColumn() === $clientsAvant
);
verifie(
    'Le dry-run n ecrit AUCUN mouvement',
    (int) $pdo->query('SELECT COUNT(*) FROM fidelite_mouvements')->fetchColumn() === $mouvementsAvant
);
verifie('11 lignes analysees', $analyse['summary']['total'] === 11, (string) $analyse['summary']['total']);
verifie('Aucune erreur fatale', $analyse['summary']['erreurs'] === 0, (string) $analyse['summary']['erreurs']);

echo "\n=== 3. Import reel ===\n";

$resultat = $service->importer($chemin, 0, null, 'Magasin Test');
print_r($resultat['summary']);

foreach ($resultat['lignes'] as $ligne) {
    printf(
        "  ligne %-3s %-12s %-18s avant=%-6s apres=%-6s msg=%s\n",
        $ligne['ligne'],
        $ligne['statut'],
        substr((string) $ligne['nom'], 0, 18),
        $ligne['solde_avant'] === null ? '-' : $ligne['solde_avant'],
        $ligne['solde_apres'] === null ? '-' : $ligne['solde_apres'],
        $ligne['message']
    );
}

echo "\n=== 4. Verifications ===\n";

$fidelite = new Fidelite();

// Le client valide a ete cree.
$jean = (new \App\Models\Client())->findByNumero('0812345678');
verifie('Client Jean Kaboré cree', $jean !== null);
verifie(
    'Solde de Jean = 1500',
    $jean && (int) $fidelite->getSolde((int) $jean['id']) === 1500,
    $jean ? (string) $fidelite->getSolde((int) $jean['id']) : 'absent'
);
verifie(
    'Code de carte genere automatiquement',
    $jean && !empty($jean['code_fidelite']),
    $jean ? (string) $jean['code_fidelite'] : 'absent'
);

// Le telephone au format +243 a ete normalise.
$marie = (new \App\Models\Client())->findByNumero('0998765432');
verifie('Client Marie Ilunga cree (telephone +243 normalise)', $marie !== null);
verifie(
    'Solde de Marie = 250',
    $marie && (int) $fidelite->getSolde((int) $marie['id']) === 250
);
$expireMarie = null;
if ($marie !== null) {
    $stmt = $pdo->prepare('SELECT expire_le FROM fidelite_comptes WHERE client_id = ?');
    $stmt->execute([$marie['id']]);
    $expireMarie = $stmt->fetchColumn();
}
verifie(
    'Date d expiration posee sur le compte de Marie',
    $expireMarie === '2027-06-30',
    (string) $expireMarie
);

// Les clients rejetes n existent pas.
verifie(
    'Client solde negatif NON cree',
    (new \App\Models\Client())->findByNumero('0812345679') === null
);
verifie(
    'Client solde illisible NON cree',
    (new \App\Models\Client())->findByNumero('0812345680') === null
);
verifie(
    'Client telephone court NON cree',
    (new \App\Models\Client())->findByNumero('08123') === null
);

// Un mouvement de ledger par client importe.
$mouvements = $pdo->query(
    "SELECT client_id, type, points, solde_apres, motif
     FROM fidelite_mouvements
     WHERE motif LIKE 'Import Magasin Test%'
     ORDER BY id"
)->fetchAll(PDO::FETCH_ASSOC);

printf("  mouvements d import : %d\n", count($mouvements));
foreach ($mouvements as $mvt) {
    printf(
        "    client=%-4s type=%-12s points=%-6s apres=%-6s %s\n",
        $mvt['client_id'],
        $mvt['type'],
        $mvt['points'],
        $mvt['solde_apres'],
        $mvt['motif']
    );
}

// 4 mouvements : Jean (1500), Marie (250), Date-illisible (100), Client
// Normal (1500). Le client a 0 point n'ecrit AUCUN mouvement (delta = 0).
verifie(
    '4 mouvements d import ecrits (le client a 0 point n ecrit rien)',
    count($mouvements) === 4,
    (string) count($mouvements)
);

echo "\n=== 5. Re-import : le solde doit etre REMPLACE (decision 3) ===\n";

$resultat2 = $service->importer($chemin, 0, null, 'Magasin Test');
print_r($resultat2['summary']);

$jean2 = (new \App\Models\Client())->findByNumero('0812345678');
verifie(
    'Solde de Jean toujours 1500 apres re-import',
    $jean2 && (int) $fidelite->getSolde((int) $jean2['id']) === 1500,
    $jean2 ? (string) $fidelite->getSolde((int) $jean2['id']) : 'absent'
);

$statutReimport = null;
foreach ($resultat2['lignes'] as $ligne) {
    if ($ligne['ligne'] === 2) {
        $statutReimport = $ligne;
    }
}
verifie(
    'Jean passe en "mis_a_jour" au re-import',
    $statutReimport && $statutReimport['statut'] === 'mis_a_jour',
    $statutReimport ? $statutReimport['statut'] : 'absent'
);

echo "\n=== 6. Remplacement avec un solde DIFFERENT ===\n";

// On modifie le fichier : Jean passe de 1500 a 3000 points.
$sheet2 = new Spreadsheet();
$ws2 = $sheet2->getActiveSheet();
$ws2->setTitle('Clients');
$ws2->fromArray(['telephone', 'nom', 'points'], null, 'A1');
$ws2->fromArray([['0812345678', 'Jean Kaboré', '3000']], null, 'A2');
$chemin2 = sys_get_temp_dir() . '/test_import_fidelite2_' . getmypid() . '.xlsx';
IOFactory::createWriter($sheet2, 'Xlsx')->save($chemin2);

$service->importer($chemin2, 0, null, 'Magasin Test');

$jean3 = (new \App\Models\Client())->findByNumero('0812345678');
verifie(
    'Solde de Jean REMPLACE par 3000',
    $jean3 && (int) $fidelite->getSolde((int) $jean3['id']) === 3000,
    $jean3 ? (string) $fidelite->getSolde((int) $jean3['id']) : 'absent'
);

$stmtMvt = $pdo->prepare(
    "SELECT points, solde_apres FROM fidelite_mouvements
     WHERE client_id = ? AND motif LIKE 'Import Magasin Test%'
     ORDER BY id"
);
$stmtMvt->execute([$jean3['id']]);
$mvtRemplacement = $stmtMvt->fetchAll(PDO::FETCH_ASSOC);

printf("  mouvements de Jean : %d\n", count($mvtRemplacement));
foreach ($mvtRemplacement as $mvt) {
    printf("    points=%-8s solde_apres=%s\n", $mvt['points'], $mvt['solde_apres']);
}

// 1500 (gain initial) puis +1500 (1500 -> 3000).
verifie(
    'Le remplacement est trace dans le ledger (1500 puis +1500)',
    count($mvtRemplacement) === 2
        && (int) $mvtRemplacement[0]['points'] === 1500
        && (int) $mvtRemplacement[1]['points'] === 1500
        && (int) $mvtRemplacement[1]['solde_apres'] === 3000
);

echo "\n=== 7. Nettoyage ===\n";

$pdo->exec('DELETE FROM fidelite_mouvements WHERE motif LIKE "Import Magasin Test%"');
$pdo->exec('DELETE FROM fidelite_comptes WHERE client_id IN (SELECT id FROM clients WHERE nom_client IN ("Jean Kaboré","Marie Ilunga","Pierre Mwamba","Client Normal"))');
$pdo->exec('DELETE FROM clients WHERE nom_client IN ("Jean Kaboré","Marie Ilunga","Pierre Mwamba","Client Normal")');

@unlink($chemin);
@unlink($chemin2);

echo "\n" . str_repeat('=', 60) . "\n";
echo "OK: $ok   KO: $ko\n";
echo str_repeat('=', 60) . "\n";

exit($ko === 0 ? 0 : 1);
