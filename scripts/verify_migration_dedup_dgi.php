<?php

/**
 * Verifie la migration `2026_12_12_dedup_dgi_invoice_number.sql`.
 *
 * Base : pos_scratch_dedup (creee puis supprimee).
 * Ne touche JAMAIS `pos_system` ni `pos_systeme_test`.
 *
 * La base jetable est construite avec le VRAI schema (CREATE TABLE ... LIKE
 * depuis `pos_system`) puis on y injecte les cas de corruption :
 *
 *   1. DIVERGENCE      : `nf != dgi` (la vente porte une cle DGI declaree
 *                        qui n'est pas son numero de facture) ;
 *   2. DOUBLON INTRA  : deux ventes de `ventes` portent la meme cle ;
 *   3. DOUBLON CROSS  : une vente et une vente archivee portent la meme
 *                        cle (l'archive existe encore fiscalement) ;
 *   4. CANONIQUE      : `nf == dgi` (base = DGI = ticket) ;
 *   5. NON DUPLIQUEE  : ne doit pas etre touchee.
 *
 * La migration est appliquee DEUX FOIS pour prouver qu'elle est rejouable.
 */

const DSN   = 'mysql:host=127.0.0.1;port=3306;charset=utf8mb4';
const USER = 'root';
const PASS = 'root';
const DB   = 'pos_scratch_dedup';

$failures = 0;

function pdo(?string $db = null): PDO
{
    $dsn = $db ? DSN . ';dbname=' . $db : DSN;
    return new PDO($dsn, USER, PASS, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
}

function check(string $label, bool $ok, string $detail = ''): void
{
    global $failures;
    if (!$ok) {
        $failures++;
    }
    printf("   [%s] %s%s\n", $ok ? 'OK' : 'KO', $label, $detail !== '' ? " — $detail" : '');
}

function appliquerMigration(string $fichier): array
{
    $runner = dirname(__DIR__) . '/scripts/apply_migration.php';

    putenv('DB_NAME=' . DB);
    $out  = [];
    $code = 0;
    exec('php "' . $runner . '" "' . $fichier . '" 2>&1', $out, $code);

    return [$code, $out];
}

function compterDoublons(PDO $pdo): int
{
    return (int) $pdo->query(
        "SELECT COUNT(*) FROM (
            SELECT `dgi_invoice_number` FROM (
                SELECT `dgi_invoice_number` FROM `ventes`
                 WHERE `dgi_invoice_number` IS NOT NULL AND `dgi_invoice_number` <> ''
                UNION ALL
                SELECT `dgi_invoice_number` FROM `ventes_archive`
                 WHERE `dgi_invoice_number` IS NOT NULL AND `dgi_invoice_number` <> ''
            ) u GROUP BY `dgi_invoice_number` HAVING COUNT(*) > 1
         ) d"
    )->fetchColumn();
}

echo "=== 1. Construction de la base jetable (schema REEL) ===\n";

$p = pdo();
$p->exec('DROP DATABASE IF EXISTS ' . DB);
$p->exec('CREATE DATABASE ' . DB . ' CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci');

$pdo = pdo(DB);
$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
foreach (['ventes', 'ventes_archive', 'audit_logs'] as $t) {
    $pdo->exec("CREATE TABLE `{$t}` LIKE pos_system.`{$t}`");
}
$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
echo "    tables copiees : ventes, ventes_archive, audit_logs\n";

// On retire l'index UNIQUE d'origine : on veut reproduire l'etat AVANT
// la migration du 2026-12-08 (c'est elle qui echoue en 1062).
$pdo->exec('ALTER TABLE `ventes` DROP INDEX `uk_ventes_dgi_invoice_number`');
$pdo->exec('ALTER TABLE `ventes_archive` DROP INDEX `uk_archive_dgi_invoice_number`');
echo "    index UNIQUE retires (etat avant la migration du 2026-12-08)\n";

// ── Jeu de donnees de corruption ──────────────────────────────────────────
// id 1 : DIVERGENCE  — la cle DGI '2026/000036' est declaree, mais le numero
//        de facture de la vente est '2026/000099'. C'est l'origine du
//        doublon : le compteur ne regardait que `numero_facture`.
// id 2 : DOUBLON INTRA — porte la MEME cle que le id 1.
// id 3 : CANONIQUE    — `nf == dgi`, ne doit pas etre touchee.
// id 4 : NON DUPLIQUEE — ne doit pas etre touchee.
$pdo->exec("INSERT INTO `ventes` (`id`, `numero_facture`, `dgi_invoice_number`, `shop_id`, `dgi_status`, `dgi_last_error`, `sous_total_ht`, `tva`, `total`, `date`)
            VALUES (1, '2026/000099', '2026/000036', 1, 'synced', NULL, 100.00, 16.00, 116.00, NOW()),
                   (2, '2026/000036', '2026/000036', 1, 'not_applicable', NULL, 100.00, 16.00, 116.00, NOW()),
                   (3, '2026/000050', '2026/000050', 1, 'synced', NULL, 100.00, 16.00, 116.00, NOW()),
                   (4, '2026/000060', '2026/000060', 2, 'pending', NULL, 100.00, 16.00, 116.00, NOW())");

// id 20 : DOUBLON CROSS — la meme cle que le id 3, mais dans l'archive
//         (l'archive existe encore fiscalement).
$pdo->exec("INSERT INTO `ventes_archive` (`id`, `numero_facture`, `dgi_invoice_number`, `shop_id`, `dgi_status`, `dgi_last_error`, `sous_total_ht`, `tva`, `total`, `date`)
            VALUES (20, '2026/000050', '2026/000050', 1, 'synced', NULL, 100.00, 16.00, 116.00, NOW())");

echo "\n=== 2. AVANT migration : le doublon est la ===\n";

// Deux groupes en doublon : '2026/000036' (intra `ventes`) et '2026/000050'
// (croise `ventes` / `ventes_archive`).
check(
    'les doublons de cle DGI sont presents avant migration',
    compterDoublons($pdo) === 2,
    'doublons=' . compterDoublons($pdo)
);
// La migration du 2026-12-08 doit ECHOUER sur cette base (c'est le bug
// signale) : on le prouve avant de le corriger.
echo "\n--- La migration du 2026-12-08 echoue-t-elle bien ? ---\n";
[$code, $out] = appliquerMigration(
    dirname(__DIR__) . '/migrations/2026_12_08_facture_sequences.sql'
);
$texte = implode("\n", $out);
check(
    'la migration du 2026-12-08 echoue avec une erreur 1062',
    $code !== 0 && strpos($texte, '1062') !== false,
    'code=' . $code . ' / ' . substr(str_replace("\n", ' ', $texte), -110)
);

echo "\n=== 3. Application de la migration de de-duplication ===\n";
[$code, $out] = appliquerMigration(
    dirname(__DIR__) . '/migrations/2026_12_12_dedup_dgi_invoice_number.sql'
);
foreach ($out as $line) {
    if (trim($line) !== '') {
        echo '   ' . $line . "\n";
    }
}
check('la migration s\'execute sans erreur', $code === 0, 'code=' . $code);

echo "\n=== 4. Verification des DONNEES ===\n";

check('plus aucun doublon de cle DGI', compterDoublons($pdo) === 0, 'doublons=' . compterDoublons($pdo));

// Le GARDIEN : la ligne 'synced' (id 1) garde sa cle.
$gardien = $pdo->query('SELECT `dgi_invoice_number` FROM `ventes` WHERE `id` = 1')->fetchColumn();
check(
    'le gardien (statut synced) CONSERVE sa cle DGI',
    $gardien === '2026/000036',
    var_export($gardien, true)
);

// La ligne non-gardienne (id 2) est neutralisee, PAS supprimee.
$ligne2 = $pdo->query('SELECT `dgi_invoice_number`, `numero_facture`, `dgi_last_error` FROM `ventes` WHERE `id` = 2')->fetch();
check(
    'la ligne en doublon est NEUTRALISEE (cle DGI = NULL)',
    $ligne2 !== false && $ligne2['dgi_invoice_number'] === null,
    var_export($ligne2['dgi_invoice_number'] ?? 'ABSENTE', true)
);
check(
    'la vente neutralisee N\'EST PAS SUPPRIMEE (numero de facture intact)',
    $ligne2 !== false && $ligne2['numero_facture'] === '2026/000036',
    var_export($ligne2['numero_facture'] ?? 'ABSENTE', true)
);
check(
    'la neutralisation est tracee dans dgi_last_error',
    $ligne2 !== false && strpos((string)$ligne2['dgi_last_error'], 'doublon') !== false,
    var_export($ligne2['dgi_last_error'] ?? null, true)
);

// Les lignes canoniques et non dupliquees sont intactes.
foreach ([3 => '2026/000050', 4 => '2026/000060'] as $id => $cle) {
    $v = $pdo->query('SELECT `dgi_invoice_number` FROM `ventes` WHERE `id` = ' . $id)->fetchColumn();
    check(
        'la vente #' . $id . ' (non dupliquee) est INTACTE',
        $v === $cle,
        var_export($v, true)
    );
}

// Le doublon cross-table : le gardien est le id 3 ('ventes'), l'archive perd la cle.
$archive = $pdo->query('SELECT `dgi_invoice_number` FROM `ventes_archive` WHERE `id` = 20')->fetchColumn();
check(
    'l\'archive perd la cle en doublon (le gardien est dans `ventes`)',
    $archive === null,
    var_export($archive, true)
);

echo "\n=== 5. Verification du JOURNAL (audit_logs) ===\n";

$logs = $pdo->query(
    "SELECT `entity`, `entity_id`, `details` FROM `audit_logs`
      WHERE `action` = 'facture_dgi_doublon_neutralise' ORDER BY `id`"
)->fetchAll();
check('la neutralisation est tracee dans audit_logs', count($logs) === 2, count($logs) . ' ligne(s)');

foreach ($logs as $log) {
    $details = json_decode((string)$log['details'], true);
    check(
        'le journal conserve la cle DGI d\'origine (ligne ' . $log['entity_id'] . ')',
        is_array($details) && !empty($details['cle_dgi']),
        json_encode($details)
    );
    check(
        'le journal indique le gardien (ligne ' . $log['entity_id'] . ')',
        is_array($details) && isset($details['id_gardien']),
        json_encode($details)
    );
}

echo "\n=== 6. Verification du SCHEMA (index UNIQUE) ===\n";

foreach ([
    ['ventes', 'uk_ventes_dgi_invoice_number'],
    ['ventes_archive', 'uk_archive_dgi_invoice_number'],
] as [$table, $index]) {
    $nb = (int) $pdo->query(
        "SELECT COUNT(*) FROM information_schema.statistics
          WHERE table_schema = DATABASE() AND table_name = '$table'
            AND index_name = '$index' AND non_unique = 0"
    )->fetchColumn();
    check("l'index UNIQUE $index existe sur $table", $nb > 0);
}

// L'UNIQUE refuse maintenant l'insertion d'un doublon.
try {
    $pdo->exec("INSERT INTO `ventes` (`numero_facture`, `dgi_invoice_number`, `shop_id`, `sous_total_ht`, `tva`, `total`)
                VALUES ('2026/000200', '2026/000036', 1, 100.00, 16.00, 116.00)");
    check('l\'UNIQUE refuse un doublon de cle DGI', false, 'l\'INSERT a reussi : l\'UNIQUE ne joue pas');
} catch (Throwable $e) {
    check(
        'l\'UNIQUE refuse un doublon de cle DGI',
        strpos($e->getMessage(), '1062') !== false,
        substr($e->getMessage(), 0, 90)
    );
}

echo "\n=== 7. Rejouabilite (2e application) ===\n";
[$code] = appliquerMigration(
    dirname(__DIR__) . '/migrations/2026_12_12_dedup_dgi_invoice_number.sql'
);
check('la 2e application ne plante pas', $code === 0, 'code=' . $code);

$logs2 = (int) $pdo->query(
    "SELECT COUNT(*) FROM `audit_logs` WHERE `action` = 'facture_dgi_doublon_neutralise'"
)->fetchColumn();
check('le rejeu ne duplique pas le journal', $logs2 === 2, 'journal=' . $logs2);
check('toujours aucun doublon apres rejeu', compterDoublons($pdo) === 0, 'doublons=' . compterDoublons($pdo));

echo "\n=== 8. Nettoyage ===\n";
pdo()->exec('DROP DATABASE IF EXISTS ' . DB);
echo '   base ' . DB . " supprimee\n";
echo "   (pos_system et pos_systeme_test n'ont pas ete touchees)\n";

echo "\n" . ($failures === 0
    ? "=== TOUS LES CONTROLES PASSENT ===\n"
    : "=== $failures ECHEC(S) ===\n");

exit($failures === 0 ? 0 : 1);
