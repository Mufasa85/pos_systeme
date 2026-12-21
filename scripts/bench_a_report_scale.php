<?php

/**
 * Banc de mesure de l'A-rapport à l'échelle « 1 000+ produits /
 * 1 000+ ventes ».
 *
 * ⚠️ La base visée est la base JETABLE (pos_scratch_*), jamais la
 *    production : le script vérifie le nom avant d'écrire quoi que ce soit.
 *
 * Usage :
 *   DB_NAME=pos_scratch_a_report php scripts/bench_a_report_scale.php [label]
 *
 * Le label est written dans le tableau de résultats : on compare ainsi
 * « AVANT » (le code de HEAD, par reimplementation locale de l'ancienne
 * requete) et « APRES » (le code livre) sur le MÊME jeu de donnees.
 */
require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../app/models/Report.php';
require __DIR__ . '/../app/core/Database.php';
require __DIR__ . '/../app/Services/ReportExcelExportService.php';
require __DIR__ . '/../app/Services/ReportService.php';
require_once __DIR__ . '/../config/config.php';

use App\Services\ReportExcelExportService;
use App\Services\ReportService;

$label = $argv[1] ?? 'APRES';

// ⚠️ Garde-fou : on refuse toute base qui n'est pas une base jetable.
if (!str_starts_with(DB_NAME, 'pos_scratch')) {
    fwrite(STDERR, "Refus : cette base n'est pas une base jetable (pos_scratch*).\n");
    exit(1);
}

$db = \App\Core\Database::getInstance();
$pdo = $db->getConnection();

// ── Periode : toutes les ventes de la base ──────────────────────────
$bornes = $pdo->query('SELECT MIN(date) a, MAX(date) b FROM ventes')->fetch();
$start = (string)$bornes['a'];
$end = (string)$bornes['b'];

printf("=== BANC A-RAPPORT — %s ===\n", $label);
printf("Base jetable : %s\n", DB_NAME);
printf("Periode : %s -> %s\n", $start, $end);
foreach (['produits', 'ventes', 'details_vente'] as $t) {
    printf("  %-14s : %d lignes\n", $t, (int)$pdo->query("SELECT COUNT(*) c FROM `$t`")->fetchColumn());
}
echo "\n";

// ════════════════════════════════════════════════════════════════════
// 1. L'ANCIENNE requete (GROUP BY sur la jointure, tout le catalogue)
// ════════════════════════════════════════════════════════════════════
$ancienSql = 'SELECT
            p.id, p.code_barres as article_code, p.nom as article_name,
            p.prix as unit_price, p.stock as stock_quantity,
            COALESCE(t.taux, 0) as tax_rate, t.groupe_taxe, t.etiquette as tax_etiquette,
            c.id as category_id, c.category as category_name,
            COALESCE(SUM(CASE WHEN v.date BETWEEN ? AND ? AND (? IS NULL OR v.shop_id = ?) AND dv.quantite > 0
                      THEN dv.quantite ELSE 0 END), 0) as quantite_vendue,
            COALESCE(SUM(CASE WHEN v.date BETWEEN ? AND ? AND (? IS NULL OR v.shop_id = ?) AND dv.quantite < 0
                      THEN ABS(dv.quantite) ELSE 0 END), 0) as quantite_retournee,
            COALESCE(SUM(CASE WHEN v.date BETWEEN ? AND ? AND (? IS NULL OR v.shop_id = ?) AND dv.quantite > 0
                      THEN (dv.quantite * dv.prix) ELSE 0 END), 0) as montant_collecte
        FROM produits p
        LEFT JOIN categories c ON p.category_id = c.id
        LEFT JOIN taxes t ON p.taxe_id = t.id
        LEFT JOIN details_vente dv ON dv.produit_id = p.id
        LEFT JOIN ventes v ON dv.vente_id = v.id
        WHERE (? IS NULL OR p.shop_id = ?)
        GROUP BY p.id, p.code_barres, p.nom, p.prix, p.stock,
                 t.taux, t.groupe_taxe, t.etiquette, c.id, c.category';

$paramsAncien = [
    $start, $end, null, null,
    $start, $end, null, null,
    $start, $end, null, null,
    null, null,
];

$t = microtime(true);
$st = $pdo->prepare($ancienSql);
$st->execute($paramsAncien);
$articlesAncien = $st->fetchAll();
$msAncien = (microtime(true) - $t) * 1000;
printf("AVANT  SQL (GROUP BY jointure) : %7.0f ms | %d lignes\n", $msAncien, count($articlesAncien));

// ════════════════════════════════════════════════════════════════════
// 2. Le code LIVRE (agregat pre-calcule + restriction)
// ════════════════════════════════════════════════════════════════════
$model = new \App\Models\Report();

$t = microtime(true);
$articlesNouveau = $model->getArticlesReport(null, $start, $end);
$msNouveau = (microtime(true) - $t) * 1000;
printf("APRES  SQL (agregat derive)   : %7.0f ms | %d lignes\n", $msNouveau, count($articlesNouveau));

// ════════════════════════════════════════════════════════════════════
// 3. Equivalence des agregats
// ════════════════════════════════════════════════════════════════════
$champs = ['quantite_vendue', 'quantite_retournee', 'montant_collecte'];

$index = [];
foreach ($articlesAncien as $l) {
    $index[(string)$l['id']] = $l;
}

$ecarts = 0;
$perdusAvecMouvement = 0;
$total = ['qv' => 0.0, 'qr' => 0.0, 'mc' => 0.0];
$totalAncien = ['qv' => 0.0, 'qr' => 0.0, 'mc' => 0.0];

foreach ($articlesAncien as $l) {
    $totalAncien['qv'] += (float)$l['quantite_vendue'];
    $totalAncien['qr'] += (float)$l['quantite_retournee'];
    $totalAncien['mc'] += (float)$l['montant_collecte'];
}

foreach ($articlesNouveau as $l) {
    $cle = (string)$l['id'];
    if (!isset($index[$cle])) {
        $ecarts++;
        printf("  ABSENT de l'ancien : %s\n", $cle);
        continue;
    }
    foreach ($champs as $c) {
        $a = (float)$index[$cle][$c];
        $b = (float)$l[$c];
        if (abs($a - $b) > 0.000001) {
            $ecarts++;
            printf("  ECART %s.%s : ancien=%s nouveau=%s\n", $cle, $c, $a, $b);
        }
        $total['qv'] += ($c === 'quantite_vendue') ? $b : 0;
        $total['qr'] += ($c === 'quantite_retournee') ? $b : 0;
        $total['mc'] += ($c === 'montant_collecte') ? $b : 0;
    }
    unset($index[$cle]);
}

foreach ($index as $cle => $l) {
    if ((float)$l['quantite_vendue'] != 0.0 || (float)$l['quantite_retournee'] != 0.0) {
        $perdusAvecMouvement++;
        printf("  PERTE avec mouvement : %s\n", $cle);
    }
}

printf("\n--- EQUIVALENCE ---\n");
printf("  ecarts de champ        : %d\n", $ecarts);
printf("  pertes avec mouvement  : %d\n", $perdusAvecMouvement);
printf(
    "  totaux ancien          : qv=%.2f qr=%.2f mc=%.2f\n",
    $totalAncien['qv'],
    $totalAncien['qr'],
    $totalAncien['mc']
);
printf(
    "  totaux nouveau         : qv=%.2f qr=%.2f mc=%.2f\n",
    $total['qv'],
    $total['qr'],
    $total['mc']
);
$totauxEgalaux = abs($totalAncien['qv'] - $total['qv']) < 0.01
    && abs($totalAncien['qr'] - $total['qr']) < 0.01
    && abs($totalAncien['mc'] - $total['mc']) < 0.01;
printf("  totaux identiques      : %s\n", $totauxEgalaux ? 'OUI' : 'NON');

// ════════════════════════════════════════════════════════════════════
// 4. Le parcours COMPLET : payload + classeur + fichier Excel
// ════════════════════════════════════════════════════════════════════
echo "\n--- PARCOURS COMPLET (payload + classeur + .xlsx) ---\n";

// ⚠️ ECHAUFFEMENT : la premiere execution paie le chargement AUTOMATIQUE
// des classes PhpSpreadsheet (1 a 2 s). Sans echauffement, la premiere
// mesure est 3 fois plus lente que les suivantes et le comparatif
// AVANT/APRES devient un comparatif « a froid » vs « a chaud » —
// c'est-a-dire une comparaison qui ne prouve rien.
$export = new ReportExcelExportService();
$export->buildAWorkbook([
    'header' => ['type' => 'A'],
    'articles' => [],
    'totals' => [],
]);
$writerChaud = \PhpOffice\PhpSpreadsheet\IOFactory::createWriter(
    (new ReportExcelExportService())->buildAWorkbook([
        'header' => ['type' => 'A'], 'articles' => [], 'totals' => [],
    ]),
    'Xlsx'
);
$tmpChaud = tempnam(sys_get_temp_dir(), 'bench_a_');
$writerChaud->save($tmpChaud);
@unlink($tmpChaud);
echo "  (echauffement fait : classes PhpSpreadsheet chargees)\n";

/**
 * Mesure mediane sur N executions : le bruit du systeme (autres
 * processus, cache disque) ne doit pas decider du resultat.
 */
$mesurer = static function (callable $fn, int $runs = 3): array {
    $temps = [];
    $pic = 0;
    for ($i = 0; $i < $runs; $i++) {
        $t = microtime(true);
        $fn();
        $temps[] = (microtime(true) - $t) * 1000;
        $pic = max($pic, memory_get_peak_usage(true));
    }
    sort($temps);
    return [
        'median' => $temps[(int) floor(count($temps) / 2)],
        'min' => $temps[0],
        'pic' => $pic / 1048576,
    ];
};

$service = new ReportService();

$payload = $service->buildAReportPayload(null, $start, $end);
$m = $mesurer(static function () use ($service, $start, $end) {
    $service->buildAReportPayload(null, $start, $end);
});
printf("  buildAReportPayload : %7.0f ms (mediane) | %d articles\n", $m['median'], count($payload['articles']));

$t = microtime(true);
$json = json_encode($payload);
printf("  json_encode         : %7.0f ms | %.3f Mo\n", (microtime(true) - $t) * 1000, strlen($json) / 1048576);

$m = $mesurer(static function () use ($export, $payload) {
    $export->buildAWorkbook($payload);
});
$msWorkbook = $m['median'];
printf("  buildAWorkbook      : %7.0f ms (mediane) | pic %.0f Mo\n", $m['median'], $m['pic']);

$m = $mesurer(static function () use ($payload) {
    $sp = (new ReportExcelExportService())->buildAWorkbook($payload);
    $tmp = tempnam(sys_get_temp_dir(), 'bench_a_');
    \PhpOffice\PhpSpreadsheet\IOFactory::createWriter($sp, 'Xlsx')->save($tmp);
    @unlink($tmp);
});
$msSave = $m['median'];
printf("  writer->save()      : %7.0f ms (mediane) | pic %.0f Mo\n", $m['median'], $m['pic']);

$sp = $export->buildAWorkbook($payload);
$tmp = tempnam(sys_get_temp_dir(), 'bench_a_');
\PhpOffice\PhpSpreadsheet\IOFactory::createWriter($sp, 'Xlsx')->save($tmp);
printf("  fichier .xlsx       : %.2f Mo\n", filesize($tmp) / 1048576);
@unlink($tmp);

printf(
    "  TOTAL export        : %7.0f ms (mediane) | pic %.0f Mo\n",
    $msPayload + $msWorkbook + $msSave,
    memory_get_peak_usage(true) / 1048576
);

// ════════════════════════════════════════════════════════════════════
// 5. Le meme parcours avec l'ANCIEN payload (tout le catalogue)
// ════════════════════════════════════════════════════════════════════
echo "\n--- PARCOURS AVEC L'ANCIEN PAYLOAD (tout le catalogue) ---\n";

$ancienPayload = [
    'header' => ['type' => 'A', 'denomination' => 'Banc', 'period_start' => $start, 'period_end' => $end],
    'articles' => $articlesAncien,
    'totals' => [
        'total_quantity_sold' => $totalAncien['qv'],
        'total_quantity_returned' => $totalAncien['qr'],
        'total_amount_collected' => $totalAncien['mc'],
        'articles_count' => count($articlesAncien),
    ],
];

// Meme protocole que le parcours « APRES » : mediane sur 3 runs, apres
// echauffement. Sans cela, la comparaison des deux colonnes n'est pas
// scientifique.
$m = $mesurer(static function () use ($export, $ancienPayload) {
    $export->buildAWorkbook($ancienPayload);
});
$msWorkbook2 = $m['median'];
printf("  buildAWorkbook      : %7.0f ms (mediane) | pic %.0f Mo\n", $m['median'], $m['pic']);

$m = $mesurer(static function () use ($ancienPayload) {
    $sp = (new ReportExcelExportService())->buildAWorkbook($ancienPayload);
    $tmp = tempnam(sys_get_temp_dir(), 'bench_a_');
    \PhpOffice\PhpSpreadsheet\IOFactory::createWriter($sp, 'Xlsx')->save($tmp);
    @unlink($tmp);
});
$msSave2 = $m['median'];
printf("  writer->save()      : %7.0f ms (mediane) | pic %.0f Mo\n", $m['median'], $m['pic']);

$sp2 = $export->buildAWorkbook($ancienPayload);
$tmp = tempnam(sys_get_temp_dir(), 'bench_a_');
\PhpOffice\PhpSpreadsheet\IOFactory::createWriter($sp2, 'Xlsx')->save($tmp);
printf("  fichier .xlsx       : %.2f Mo\n", filesize($tmp) / 1048576);
@unlink($tmp);

printf(
    "  TOTAL (ancien)      : %7.0f ms (mediane) | pic %.0f Mo\n",
    $msWorkbook2 + $msSave2,
    memory_get_peak_usage(true) / 1048576
);

echo "\n";
printf($ecarts === 0 && $perdusAvecMouvement === 0 && $totauxEgalaux
    ? "VERDICT : OK — agregats identiques, aucune perte.\n"
    : "VERDICT : KO — divergence detectee.\n");
