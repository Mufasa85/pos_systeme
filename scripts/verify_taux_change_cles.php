<?php
/**
 * Verification du cycle de vie des DEUX cles de configuration du taux.
 *
 * Question a laquelle ce script repond : « quand le super_admin coche
 * "utiliser mon taux", combien de cles sont ecrites en base ? »
 *
 * Repontee attendue : 2 cles GLOBALES (shop_id IS NULL)
 *   - taux_change_source      = 'super_admin'
 *   - taux_change_super_admin = le taux saisi (ex. 2300)
 *
 * Et : repasser en mode DGI NE SUPPRIME PAS la 2e cle (elle est conservee
 * pour pouvoir revenir en mode super_admin sans ressaisir le taux).
 *
 * Usage : php scripts/verify_taux_change_cles.php
 */
require_once dirname(__DIR__) . '/config/config.php';

$pdo = new PDO(
    sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', DB_HOST, DB_NAME),
    DB_USER,
    DB_PASS,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

$cles = ['taux_change_source', 'taux_change_super_admin'];

function listerCles(PDO $pdo, string $titre): void
{
    echo "-- {$titre}\n";
    $rows = $pdo->query(
        'SELECT id, setting_key, shop_id, value FROM settings
         WHERE setting_key LIKE "taux%" ORDER BY setting_key'
    )->fetchAll(PDO::FETCH_ASSOC);

    if (!$rows) {
        echo "   (aucune ligne)\n";
        return;
    }

    foreach ($rows as $r) {
        printf(
            "   %-22s shop_id=%-4s value=%s\n",
            $r['setting_key'],
            $r['shop_id'] === null ? 'NULL' : $r['shop_id'],
            $r['value']
        );
    }
}

function ecrire(PDO $pdo, string $key, string $value): void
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

// Etat initial : on part d'une base propre pour ces 2 cles.
$pdo->prepare('DELETE FROM settings WHERE setting_key IN ("taux_change_source", "taux_change_super_admin")')
    ->execute();

echo "=== 1) Base neuve (avant toute configuration)\n";
listerCles($pdo, 'etat initial');

echo "\n=== 2) Le super_admin coche « Mon taux » et saisit 2300\n";
ecrire($pdo, 'taux_change_source', 'super_admin');
ecrire($pdo, 'taux_change_super_admin', '2300');
listerCles($pdo, 'mode super_admin');

echo "\n=== 3) Le super_admin repasse en mode « Taux officiel DGI »\n";
ecrire($pdo, 'taux_change_source', 'dgi');
listerCles($pdo, 'mode dgi (le taux house est conserve)');

echo "\n=== 4) Nombre de lignes par cle (toutes doivent etre globales)\n";
foreach (['taux_change_source', 'taux_change_super_admin'] as $k) {
    $stmtGlobales = $pdo->prepare('SELECT COUNT(*) FROM settings WHERE setting_key = ? AND shop_id IS NULL');
    $stmtGlobales->execute([$k]);

    $stmtBoutique = $pdo->prepare('SELECT COUNT(*) FROM settings WHERE setting_key = ? AND shop_id IS NOT NULL');
    $stmtBoutique->execute([$k]);

    printf(
        "   %-22s globales=%d  par_boutique=%d\n",
        $k,
        (int) $stmtGlobales->fetchColumn(),
        (int) $stmtBoutique->fetchColumn()
    );
}

// Remise a zero : ces 2 cles n'ont pas vocation a rester en base apres le test.
$pdo->prepare('DELETE FROM settings WHERE setting_key IN ("taux_change_source", "taux_change_super_admin")')
    ->execute();

echo "\n(cles de test supprimees)\n";
