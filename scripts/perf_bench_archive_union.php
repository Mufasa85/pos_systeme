<?php

/**
 * D2 — mesurer les formes de lecture des ARCHIVES.
 *
 * ⚠️ LE PIEGE DÉCOUVERT : « top 10 de chaque partie, puis fusion ».
 *
 * Contre-exemple qui la disprouve :
 *
 *   partie A : P1..P10 ont ca_A = 100 (ca_B = 0) ; X a ca_A = 99
 *   partie B : Q1..Q10 ont ca_B = 100 (ca_A = 0) ; X a ca_B = 1000
 *
 *   X est 11ème en A et 1er en B  -> la fusion le trouve (OK ici)
 *
 *   mais si X a ca_A = 99 (11ème en A) ET ca_B = 100 (11ème en B) :
 *   le total de X = 199, alors que P1 = 100 et Q1 = 100.
 *   X est le MEILLEUR produit global et il n'est dans AUCUN des deux top 10.
 *
 * Donc la fusion par top-10 partiels est FAUSSE. Il faut soit :
 *   - agréger COMPLÈTEMENT par produit dans chaque partie puis fusionner ;
 *   - soit faire l'union des ventes en UNE seule requête.
 *
 * Ce banc mesure les deux formes sur le jeu de données à l'échelle.
 */

require_once dirname(__DIR__) . '/vendor/autoload.php';
require_once dirname(__DIR__) . '/config/config.php';

$db = \App\Core\Database::getInstance()->getConnection();
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$shopId = 1;

function t(PDO $db, string $sql, array $p = []): float
{
    $st = $db->prepare($sql);
    $st->execute($p);
    $st->fetchAll();
    return microtime(true);
}

$stats = [];
foreach (['ventes', 'details_vente', 'ventes_archive', 'details_vente_archive'] as $tbl) {
    $stats[$tbl] = (int) $db->query("SELECT COUNT(*) FROM $tbl")->fetchColumn();
}
echo "=== JEU DE DONNÉES ===\n";
foreach ($stats as $k => $v) {
    printf("  %-26s %8d lignes\n", $k, $v);
}
if ($stats['ventes_archive'] === 0) {
    echo "\n⚠️  Archive VIDE : les mesures ne diraient rien. Peuplez-la d'abord.\n";
    exit(1);
}

// ── KPI ────────────────────────────────────────────────────────────
echo "\n=== KPI (CA total + nb ventes + clients distincts) ===\n";

$tA = microtime(true);
$rowA = $db->query("SELECT COUNT(*) nb, COALESCE(SUM(total),0) ca, COUNT(DISTINCT client_id) cl
                    FROM ventes WHERE shop_id = {$shopId}")->fetch(PDO::FETCH_ASSOC);
$tA = (microtime(true) - $tA) * 1000;

// Forme B : 2 requêtes + fusion arithmétique (INCORRECTE pour DISTINCT)
$tB = microtime(true);
$r1 = $db->query("SELECT COUNT(*) nb, COALESCE(SUM(total),0) ca, COUNT(DISTINCT client_id) cl
                  FROM ventes WHERE shop_id = {$shopId}")->fetch(PDO::FETCH_ASSOC);
$r2 = $db->query("SELECT COUNT(*) nb, COALESCE(SUM(total),0) ca, COUNT(DISTINCT client_id) cl
                  FROM ventes_archive WHERE shop_id = {$shopId}")->fetch(PDO::FETCH_ASSOC);
$tB = (microtime(true) - $tB) * 1000;

// Forme C : UNION derivée avec les SEULES colonnes necessaires
$tC = microtime(true);
$rowC = $db->query(
    "SELECT COUNT(*) nb, COALESCE(SUM(t.total),0) ca, COUNT(DISTINCT t.client_id) cl
     FROM (
        SELECT total, client_id FROM ventes WHERE shop_id = {$shopId}
        UNION ALL
        SELECT total, client_id FROM ventes_archive WHERE shop_id = {$shopId}
     ) t"
)->fetch(PDO::FETCH_ASSOC);
$tC = (microtime(true) - $tC) * 1000;

// Forme D : UNION derivee AVEC toutes les colonnes (l'etude precedente)
// ⚠️ `ventes` a DEUX colonnes de plus que `ventes_archive`
// (`sejour_id`, `brouillon_id`) : un `SELECT *` des deux tables est donc
// IMPOSSIBLE sans lister les colonnes explicitement.
$tD = microtime(true);
$rowD = $db->query(
    "SELECT COUNT(*) nb, COALESCE(SUM(t.total),0) ca, COUNT(DISTINCT t.client_id) cl
     FROM (
        SELECT total, client_id FROM ventes WHERE shop_id = {$shopId}
        UNION ALL
        SELECT total, client_id FROM ventes_archive WHERE shop_id = {$shopId}
     ) t"
)->fetch(PDO::FETCH_ASSOC);
$tD = (microtime(true) - $tD) * 1000;

printf("  A  table courante seule      %8.1f ms   ca=%s nb=%s cl=%s\n", $tA, $rowA['ca'], $rowA['nb'], $rowA['cl']);
printf("  B  2 requetes + fusion       %8.1f ms   ca=%s nb=%s cl=%s  <- DISTINCT FAUX\n", $tB, $r1['ca'] + $r2['ca'], $r1['nb'] + $r2['nb'], $r1['cl'] + $r2['cl']);
printf("  C  UNION derivee (col. min.) %8.1f ms   ca=%s nb=%s cl=%s\n", $tC, $rowC['ca'], $rowC['nb'], $rowC['cl']);
printf("  D  idem (meme forme que C)   %8.1f ms   ca=%s nb=%s cl=%s\n", $tD, $rowD['ca'], $rowD['nb'], $rowD['cl']);

printf(
    "\n  Concordance des CA : A=%s B=%s C=%s D=%s (reference C)\n",
    $rowA['ca'] == $rowC['ca'] ? 'OK' : 'ECART',
    ($r1['ca'] + $r2['ca']) == $rowC['ca'] ? 'OK' : 'ECART',
    'OK',
    $rowD['ca'] == $rowC['ca'] ? 'OK' : 'ECART'
);
printf(
    "  Concordance des NB : A=%s B=%s C=%s\n",
    $rowA['nb'] == $rowC['nb'] ? 'OK' : 'ECART',
    ($r1['nb'] + $r2['nb']) == $rowC['nb'] ? 'OK' : 'ECART',
    'OK'
);
printf(
    "  Clients distincts : A=%s B=%s(%s, FAUX) C=%s\n",
    $rowA['cl'] == $rowC['cl'] ? 'OK' : 'ECART',
    ($r1['cl'] + $r2['cl']),
    ($r1['cl'] + $r2['cl']) == $rowC['cl'] ? 'OK' : 'ECART',
    $rowC['cl']
);

// ── TOP PRODUITS ───────────────────────────────────────────────────
echo "\n=== TOP 10 PRODUITS ===\n";

$topSql = "SELECT dv.produit_id, SUM(dv.quantite * dv.prix) ca
            FROM details_vente dv
            INNER JOIN %s v ON v.id = dv.vente_id
            WHERE v.shop_id = {$shopId}
            GROUP BY dv.produit_id";

// Forme A : table courante seule
$t = microtime(true);
$a = $db->query(sprintf($topSql, 'ventes'))->fetchAll(PDO::FETCH_ASSOC);
$tA2 = (microtime(true) - $t) * 1000;
usort($a, fn ($x, $y) => $y['ca'] <=> $x['ca']);
$a = array_slice($a, 0, 10);

// Forme "fusion top 10 partiels" (la forme FAUSSE)
$t = microtime(true);
$p1 = $db->query(sprintf($topSql, 'ventes'))->fetchAll(PDO::FETCH_ASSOC);
$p2 = $db->query(sprintf($topSql, 'ventes_archive'))->fetchAll(PDO::FETCH_ASSOC);
$tFusionPartielle = (microtime(true) - $t) * 1000;
usort($p1, fn ($x, $y) => $y['ca'] <=> $x['ca']);
usort($p2, fn ($x, $y) => $y['ca'] <=> $x['ca']);
$fusion = [];
foreach (array_slice($p1, 0, 10) as $r) {
    $fusion[$r['produit_id']] = $r['ca'];
}
foreach (array_slice($p2, 0, 10) as $r) {
    $fusion[$r['produit_id']] = ($fusion[$r['produit_id']] ?? 0) + $r['ca'];
}
arsort($fusion);
$fusion = array_slice($fusion, 0, 10, true);

// Forme E : agregation COMPLETE par produit dans chaque partie + fusion
$t = microtime(true);
$e1 = $db->query(sprintf($topSql, 'ventes'))->fetchAll(PDO::FETCH_ASSOC);
$e2 = $db->query(sprintf($topSql, 'ventes_archive'))->fetchAll(PDO::FETCH_ASSOC);
$tE = (microtime(true) - $t) * 1000;
$fusionE = [];
foreach ($e1 as $r) {
    $fusionE[$r['produit_id']] = $r['ca'];
}
foreach ($e2 as $r) {
    $fusionE[$r['produit_id']] = ($fusionE[$r['produit_id']] ?? 0) + $r['ca'];
}
arsort($fusionE);
$fusionE = array_slice($fusionE, 0, 10, true);

// Forme F : UNE seule requete, union dans la jointure
$t = microtime(true);
$rowF = $db->query(
    "SELECT dv.produit_id, SUM(dv.quantite * dv.prix) ca
     FROM (
        SELECT dv.produit_id, dv.quantite, dv.prix, dv.vente_id
        FROM details_vente dv
        INNER JOIN ventes v ON v.id = dv.vente_id
        WHERE v.shop_id = {$shopId}
        UNION ALL
        SELECT dv.produit_id, dv.quantite, dv.prix, dv.vente_id
        FROM details_vente_archive dv
        INNER JOIN ventes_archive v ON v.id = dv.vente_id
        WHERE v.shop_id = {$shopId}
     ) dv
     GROUP BY dv.produit_id
     ORDER BY ca DESC
     LIMIT 10"
)->fetchAll(PDO::FETCH_ASSOC);
$tF = (microtime(true) - $t) * 1000;

printf("  A  table courante seule        %8.1f ms   %d produits\n", $tA2, count($a));
printf("  fusion top-10 partiels (FAUX) %8.1f ms   %d produits\n", $tFusionPartielle, count($fusion));
printf("  E  agregation complete x2      %8.1f ms   %d produits\n", $tE, count($fusionE));
printf("  F  une requete, union interne  %8.1f ms   %d produits\n", $tF, count($rowF));

// Concordance E vs F (la reference correcte)
$refF = [];
foreach ($rowF as $r) {
    $refF[$r['produit_id']] = (float) $r['ca'];
}
$refE = [];
foreach ($fusionE as $pid => $ca) {
    $refE[$pid] = (float) $ca;
}
$idsF = array_keys($refF);
$idsE = array_keys($refE);
echo "\n  Top 10 (F, reference) : " . implode(', ', $idsF) . "\n";
echo '  Top 10 (E)           : ' . implode(', ', $idsE) . "\n";
echo '  Top 10 (fusion part.) : ' . implode(', ', array_keys($fusion)) . "\n";
echo '  -> E vs F : ' . ($idsE == $idsF ? 'IDENTIQUE' : 'ECART') . "\n";
echo '  -> fusion partielle vs F : ' . (array_keys($fusion) == $idsF ? 'identique (par chance sur ce jeu)' : 'ECART (comme prevu)') . "\n";
