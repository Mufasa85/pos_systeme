<?php

/**
 * Sonde de vérification du `DgiTokenResolver` sur la BDD réelle.
 *
 * Lecture seule : aucune écriture. La sonde rejoue la matrice de résolution
 * du plan (docs/PLAN_RESOLUTION_EMETTEUR_DGI.md §6.1) sur les données
 * actuelles et affiche la source + le token retenu (longueur seule).
 *
 * Usage : php scripts/probe_dgi_emitter.php
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../config/config.php';

use App\Core\Database;
use App\Models\CompanyInfo;
use App\Models\Shop;
use App\Services\DgiTokenResolver;

$db = Database::getInstance();
$pdo = $db->getConnection();

echo '=== BDD: ' . (defined('DB_NAME') ? DB_NAME : '?') . " ===\n\n";

$company = (new CompanyInfo())->get();
$companyIsf = trim((string)($company['isf'] ?? ''));

echo "=== company_info ===\n";
printf(
    "  name=%s | isf=%s | token_len=%d\n",
    (string)($company['name'] ?? ''),
    $companyIsf,
    strlen((string)($company['token'] ?? ''))
);

echo "\n=== shops ===\n";
foreach ($pdo->query('SELECT id, nom, isf, CHAR_LENGTH(token) AS token_len, actif FROM shops ORDER BY id ASC LIMIT 10')->fetchAll(\PDO::FETCH_ASSOC) as $s) {
    printf(
        "  id=%-4s nom=%-22s isf=%-12s token_len=%-3s actif=%s\n",
        $s['id'],
        $s['nom'],
        (string)$s['isf'],
        (string)$s['token_len'],
        (string)$s['actif']
    );
}

echo "\n=== matrice de résolution (DgiTokenResolver) ===\n";
printf("%-46s | %-8s | %-6s | %s\n", 'cas', 'source', 'token', 'isf');
echo str_repeat('-', 100) . "\n";

$resolver = new DgiTokenResolver();

// Shop 2 : ISF distinct, boutique active avec token.
$shop2 = $pdo->query("SELECT id, isf FROM shops WHERE isf <> '' ORDER BY id ASC LIMIT 1 OFFSET 1")->fetch(\PDO::FETCH_ASSOC);
$shop2Isf = (string)($shop2['isf'] ?? '');
$shop1 = $pdo->query('SELECT id, isf FROM shops ORDER BY id ASC LIMIT 1')->fetch(\PDO::FETCH_ASSOC);
$shop1Id = (int)($shop1['id'] ?? 0);
$shop1Isf = (string)($shop1['isf'] ?? '');

$cases = [
    ['A. caissier (shop_id=' . $shop1Id . ')', $shop1Id, null, false],
    ['B. super_admin SANS boutique (shop_id=NULL)', null, null, true],
    ['C. super_admin AVEC boutique (shop_id=' . $shop1Id . ')', $shop1Id, null, true],
    ['D. super_admin, ISF boutique 2 demandé', null, $shop2Isf, true],
    ['E. caissier, ISF boutique 2 demandé', $shop1Id, $shop2Isf, false],
    ['F. super_admin, ISF société demandé', null, $companyIsf, true],
    ['G. caissier, ISF société demandé (collision)', $shop1Id, $companyIsf, false],
    ['H. ISF inconnu', null, 'INCONNU999', true],
    ['I. boutique inexistante en session', 999999, null, false],
];

foreach ($cases as [$label, $shopId, $isf, $isSuperAdmin]) {
    $emitter = $resolver->resolveEmitter($shopId, $isf, $isSuperAdmin);
    printf(
        "%-46s | %-8s | %-6s | %s\n",
        $label,
        (string)($emitter['source'] ?? 'null'),
        strlen((string)($emitter['token'] ?? '')) . ' car',
        (string)($emitter['isf'] ?? '')
    );
}

echo "\n=== régression : token attendu par le caissier de la boutique 1 ===\n";
$shop1 = (new Shop())->findById($shop1Id);
$expected = trim((string)($shop1['token'] ?? ''));
$actual = $resolver->resolveToken($shop1Id, null, false);
printf(
    "  attendu=%s | obtenu=%s | %s\n",
    $expected === '' ? '(vide)' : strlen($expected) . ' car',
    $actual === '' ? '(vide)' : strlen($actual) . ' car',
    $expected === $actual ? 'IDENTIQUE' : 'DIFFERENT -> REGRESSION'
);
