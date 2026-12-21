<?php
/**
 * Construit une base de SCRATCH pour tester une migration.
 *
 * ⚠️ Ne JAMAIS pointer sur la base de production : la base cibleee est
 *    explicitement nommee et creee ici.
 *
 * Usage : php scripts/build_scratch_db.php <nom_base> [tables...]
 */
require_once dirname(__DIR__) . '/config/config.php';

$nom = $argv[1] ?? 'pos_scratch';
$tables = array_slice($argv, 2);

if (!preg_match('/^pos_scratch[a-z0-9_]*$/', $nom)) {
    fwrite(STDERR, "Nom de base refuse : doit commencer par pos_scratch\n");
    exit(1);
}

$pdo = new PDO(
    sprintf('mysql:host=%s;charset=utf8mb4', DB_HOST),
    DB_USER,
    DB_PASS,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

$pdo->exec("DROP DATABASE IF EXISTS `{$nom}`");
$pdo->exec("CREATE DATABASE `{$nom}` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci");
echo "Base `{$nom}` creee.\n";

// On copie la structure + les donnees des tables demandees depuis la
// base de production (lecture seule).
$source = new PDO(
    sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', DB_HOST, DB_NAME),
    DB_USER,
    DB_PASS,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

foreach ($tables as $table) {
    $row = $source->query("SHOW CREATE TABLE `{$table}`")->fetch(PDO::FETCH_NUM);
    if (!$row) {
        fwrite(STDERR, "Table {$table} introuvable.\n");
        continue;
    }

    // On retire les contraintes de cle etrangere : l'ordre de copie peut
    // ne pas respecter les dependances.
    //
    // ⚠️ On supprime la LIGNE ENTIERE (contrainte + virgule eventuelle) :
    //    sinon il reste une virgule orpheline juste avant `) ENGINE=`,
    //    et MySQL refuse le CREATE.
    $create = preg_replace('/,\s*CONSTRAINT\s+`[^`]+`\s+FOREIGN KEY.*$/mi', '', $row[1]);
    $create = preg_replace('/^\s*CONSTRAINT\s+`[^`]+`\s+FOREIGN KEY.*$/mi', '', $create);

    $pdo->exec("USE `{$nom}`");
    $pdo->exec($create);

    $count = (int) $source->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn();
    if ($count > 0) {
        // ⚠️ On n'insere QUE les colonnes INSERTABLES : une colonne
        //    GENERATED (cf. `clients.numero_normalise`) refuse toute
        //    valeur fournie -> `INSERT ... SELECT *` echouerait.
        $colonnes = [];
        foreach ($source->query("SHOW COLUMNS FROM `{$table}`")->fetchAll(PDO::FETCH_ASSOC) as $col) {
            if (strtoupper((string) $col['Extra']) === 'VIRTUAL GENERATED'
                || strtoupper((string) $col['Extra']) === 'STORED GENERATED'
            ) {
                continue;
            }
            $colonnes[] = '`' . $col['Field'] . '`';
        }

        $pdo->exec("USE `{$nom}`");
        $pdo->exec(
            'INSERT INTO `' . $nom . '`.`' . $table . '` (' . implode(', ', $colonnes) . ')'
            . ' SELECT ' . implode(', ', $colonnes) . ' FROM `' . DB_NAME . '`.`' . $table . '`'
        );
    }

    echo "  {$table} : {$count} ligne(s)\n";
}

echo "Base scratch prete.\n";
