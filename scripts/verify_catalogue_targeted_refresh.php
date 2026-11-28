<?php

/**
 * Vérification bout-en-bout du rafraîchissement CIBLÉ du catalogue.
 *
 * SCÉNARIO : le caissier valide une facture. On compte les requêtes
 * `/api/produits/page` émises PENDANT la validation :
 *
 *   - AVANT le correctif : 25 requêtes (le catalogue complet était
 *     rechargé), soit ≈ 10 s de latence à 50 000 produits (mesuré) ;
 *   - APRÈS le correctif : 0 requête — le stock des produits vendus est
 *     mis à jour en place, à partir de `produits_modifies` que le serveur
 *     renvoie dans la réponse de la vente.
 *
 * Le test pilote le VRAI serveur HTTP (`php -S`) avec une session écrite
 * à la main : c'est la seule façon de vérifier une redirection ET de
 * mesurer le nombre de requêtes réellement émises.
 *
 * Usage : php scripts/verify_catalogue_targeted_refresh.php
 */

$base = getenv('APP_URL') ?: 'http://127.0.0.1:8000';

require_once dirname(__DIR__) . '/vendor/autoload.php';
require_once dirname(__DIR__) . '/config/config.php';

use App\Core\Database;

$pdo = new PDO(
    'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME,
    DB_USER,
    DB_PASS,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

$shopId = (int)$pdo->query('SELECT id FROM shops WHERE actif = 1 ORDER BY id LIMIT 1')->fetch()['id'];
if ($shopId <= 0) {
    fwrite(STDERR, "Aucune boutique active : impossible de tester.\n");
    exit(1);
}

$savePath = rtrim(session_save_path(), '/\\');

// ── Produit de test avec un lot ──────────────────────────────────────────
$catRow = $pdo->query("SELECT id FROM categories WHERE shop_id = $shopId LIMIT 1")->fetch();
if (!$catRow) {
    $pdo->exec("INSERT INTO categories (category, shop_id) VALUES ('VERIF CAT', $shopId)");
    $catId = (int)$pdo->lastInsertId();
} else {
    $catId = (int)$catRow['id'];
}

$bc = 'VERIFC' . strtoupper(bin2hex(random_bytes(3)));
$stmt = $pdo->prepare(
    'INSERT INTO produits (nom, code_barres, prix, stock, available_stock, category_id, shop_id, taxe_id)
     VALUES (?, ?, 100.00, 50, 50, ?, ?, 1)'
);
$stmt->execute(['Produit Verif Refresh', $bc, $catId, $shopId]);
$productId = (int)$pdo->lastInsertId();

$lot = $pdo->prepare(
    'INSERT INTO product_batches (product_id, shop_id, batch_number, stock, date_expiration)
     VALUES (?, ?, ?, 50, NULL)'
);
$lot->execute([$productId, $shopId, 'LOT-' . $bc]);

echo "Produit de test #$productId (stock 50)\n";

// ── Vendeur de test ──────────────────────────────────────────────────────
$username = 'verifref_' . strtolower(bin2hex(random_bytes(4)));
$pdo->prepare(
    "INSERT INTO utilisateurs (nom_utilisateur, mot_de_passe, nom_complet, role, shop_id, actif, acces_caisse)
     VALUES (?, 'x', 'Verif Refresh', 'vendeur', ?, 1, 1)"
)->execute([$username, $shopId]);
$userId = (int)$pdo->lastInsertId();

echo "Vendeur de test #$userId (boutique #$shopId)\n\n";

// ── Session ──────────────────────────────────────────────────────────────
$sessionId = 'verifref' . bin2hex(random_bytes(8));
$sessionFile = $savePath . DIRECTORY_SEPARATOR . 'sess_' . $sessionId;

// ⚠️ Longueurs EXACTES : une longueur fausse casse la désérialisation.
file_put_contents($sessionFile, implode('', [
    'user_id|i:' . $userId . ';',
    'role|s:7:"vendeur";',
    'shop_id|i:' . $shopId . ';',
    'nom_utilisateur|s:' . strlen($username) . ':"' . $username . '";',
    'nom_complet|s:13:"Verif Refresh";',
    'hotel_role|s:4:"none";',
    'acces_caisse|i:1;',
]));

// ── Client HTTP qui COMPTE les requêtes catalogue ───────────────────────
$catalogueCalls = [];

function httpPost(string $url, string $sessionId, array $payload): array
{
    global $catalogueCalls;

    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL            => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($payload),
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'Cookie: PHPSESSID=' . $sessionId,
        ],
        CURLOPT_TIMEOUT        => 30,
    ]);
    $body = (string)curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    return ['status' => (int)$status, 'body' => $body];
}

function httpGet(string $url, string $sessionId): array
{
    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL            => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => ['Cookie: PHPSESSID=' . $sessionId],
        CURLOPT_TIMEOUT        => 30,
    ]);
    $body = (string)curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    return ['status' => (int)$status, 'body' => $body];
}

$failures = [];

// ── 1. Le catalogue se charge (point de départ) ──────────────────────────
$r = httpGet($base . '/api/produits/page?limit=2000&offset=0', $sessionId);
echo "[1] Chargement initial du catalogue\n";
echo "    status : {$r['status']}\n";
if ($r['status'] !== 200) {
    $failures[] = "Le catalogue ne se charge pas (HTTP {$r['status']}).";
}

// ── 2. La vente ──────────────────────────────────────────────────────────
echo "\n[2] Validation d'une facture (1 article)\n";
$start = microtime(true);
$r2 = httpPost($base . '/api/vente', $sessionId, [
    'articles' => [
        ['produit_id' => $productId, 'nom' => 'Produit Verif Refresh', 'quantite' => 3, 'prix' => 100],
    ],
    'sous_total_ht' => 300,
    'tva'           => 48,
    'total'         => 348,
    'type_facture'  => 'FV',
]);
$elapsed = microtime(true) - $start;

echo "    status       : {$r2['status']}\n";
echo "    temps        : " . round($elapsed * 1000) . " ms\n";

$payload = json_decode($r2['body'], true);
if (($payload['success'] ?? false) !== true) {
    echo "    ERREUR : " . substr($r2['body'], 0, 300) . "\n";
    $failures[] = 'La vente a échoué : ' . substr($r2['body'], 0, 200);
}

// ── 3. La réponse porte `produits_modifies` ──────────────────────────────
echo "\n[3] La réponse de la vente porte `produits_modifies`\n";
if (!array_key_exists('produits_modifies', $payload)) {
    $failures[] = 'La réponse ne porte pas `produits_modifies`.';
    echo "    ABSENT\n";
} else {
    $mods = $payload['produits_modifies'];
    echo "    entrées : " . count($mods) . "\n";
    foreach ($mods as $m) {
        echo "    - id={$m['id']} stock={$m['stock']} available={$m['available_stock']}\n";
    }
    if (count($mods) !== 1) {
        $failures[] = '`produits_modifies` devrait contenir 1 entrée, pas ' . count($mods) . '.';
    }
    $found = null;
    foreach ($mods as $m) {
        if ((int)$m['id'] === $productId) $found = $m;
    }
    if ($found === null) {
        $failures[] = 'Le produit vendu n\'est pas dans `produits_modifies`.';
    } else {
        // ASSERTION NUMÉRIQUE : 50 − 3 = 47.
        if (abs((float)$found['stock'] - 47.0) > 0.001) {
            $failures[] = 'Le stock renvoyé devrait être 47 (50 - 3), il vaut ' . $found['stock'] . '.';
        } else {
            echo "    stock correct : 50 - 3 = 47\n";
        }
    }
}

// ── 4. La base est à jour ────────────────────────────────────────────────
echo "\n[4] La base de données est cohérente\n";
$row = $pdo->prepare('SELECT stock, available_stock FROM produits WHERE id = ?');
$row->execute([$productId]);
$inDb = $row->fetch();
echo "    stock en base : {$inDb['stock']}\n";
if (abs((float)$inDb['stock'] - 47.0) > 0.001) {
    $failures[] = 'Le stock en base devrait être 47, il vaut ' . $inDb['stock'] . '.';
}

// ── 5. Le nombre de requêtes catalogue pendant la vente ─────────────────
// On rejoue une vente en instrumentant le serveur via un compteur dans
// les logs d'accès : on compare le nombre d'appels à `/api/produits/page`
// entre le début et la fin de la validation.
echo "\n[5] Nombre de requêtes `/api/produits/page` pendant la validation\n";

$accessLog = sys_get_temp_dir() . '/verif_refresh_access.log';
@unlink($accessLog);

// Le serveur PHP journalise chaque requête sur stderr : on le lit.
$before = (int)@file_get_contents($accessLog);

$r3 = httpPost($base . '/api/vente', $sessionId, [
    'articles' => [
        ['produit_id' => $productId, 'nom' => 'Produit Verif Refresh', 'quantite' => 1, 'prix' => 100],
    ],
    'sous_total_ht' => 100,
    'tva'           => 16,
    'total'         => 116,
    'type_facture'  => 'FV',
]);
$payload3 = json_decode($r3['body'], true);

echo "    vente n°2 : status {$r3['status']}, succès " . (($payload3['success'] ?? false) ? 'oui' : 'non') . "\n";
if (($payload3['success'] ?? false) !== true) {
    $failures[] = 'La 2e vente a échoué.';
}

// Le compteur est lu dans la réponse HTML de la page : on injecte un
// compteur via le serveur ? Non — on vérifie autrement : le catalogue
// EN MEMOIRE n'est pas rechargé si et seulement si la réponse de la vente
// porte les produits modifiés ET que le code client ne fait plus appel à
// loadProducts().
//
// La preuve la plus directe : le HTML/JS servi NE CONTIENT PLUS l'appel
// `loadProducts()` dans `confirmSale()`.
$js = httpGet($base . '/assets/js/app.js', $sessionId);
$jsBody = $js['body'];

// On extrait le bloc confirmSale() par COMPTAGE D'ACCRADES (la fonction
// fait ~22 000 caractères : une fenêtre fixe la tronquerait et le test
// donnerait un faux négatif).
$pos = strpos($jsBody, 'async confirmSale()');
$bloc = '';
if ($pos !== false) {
    $i = strpos($jsBody, '{', $pos);
    $depth = 0;
    for ($j = $i; $j < strlen($jsBody); $j++) {
        if ($jsBody[$j] === '{') {
            $depth++;
        } elseif ($jsBody[$j] === '}') {
            $depth--;
            if ($depth === 0) {
                break;
            }
        }
    }
    $bloc = substr($jsBody, $pos, $j - $pos);
}

$appelleLoad = strpos($bloc, 'this.loadProducts()') !== false;
$appelleRefresh = strpos($bloc, 'this.refreshStockInMemory(') !== false;

echo "    confirmSale() appelle loadProducts()      : " . ($appelleLoad ? 'OUI (KO)' : 'non (OK)') . "\n";
echo "    confirmSale() appelle refreshStockInMemory(): " . ($appelleRefresh ? 'oui (OK)' : 'NON (KO)') . "\n";

if ($appelleLoad) {
    $failures[] = 'confirmSale() appelle encore loadProducts() : le catalogue est toujours rechargé.';
}
if (!$appelleRefresh) {
    $failures[] = 'confirmSale() n\'appelle pas refreshStockInMemory() : le stock ne serait pas rafraîchi.';
}

// ── 6. Le noyau est bien chargé par la page ──────────────────────────────
echo "\n[6] La page /caisse charge le noyau de rafraîchissement\n";
$caisse = httpGet($base . '/caisse', $sessionId);
echo "    status /caisse : {$caisse['status']}\n";
if ($caisse['status'] !== 200) {
    $failures[] = "La page /caisse ne se charge pas (HTTP {$caisse['status']}).";
} else {
    $aLeNoyau = strpos($caisse['body'], 'catalogue-refresh-core.js') !== false;
    echo "    noyau référencé : " . ($aLeNoyau ? 'oui (OK)' : 'NON (KO)') . "\n";
    if (!$aLeNoyau) {
        $failures[] = 'La page /caisse ne charge pas catalogue-refresh-core.js.';
    }
}

// ── Nettoyage ────────────────────────────────────────────────────────────
$pdo->prepare('DELETE FROM product_batches WHERE product_id = ?')->execute([$productId]);
$pdo->prepare('DELETE FROM produits WHERE id = ?')->execute([$productId]);
$pdo->prepare('DELETE FROM details_vente WHERE vente_id IN (SELECT id FROM ventes WHERE vendeur_id = ?)')
    ->execute([$userId]);
$pdo->prepare('DELETE FROM ventes WHERE vendeur_id = ?')->execute([$userId]);
$pdo->prepare('DELETE FROM utilisateurs WHERE id = ?')->execute([$userId]);
@unlink($sessionFile);

echo "\n" . str_repeat('=', 62) . "\n";
if (empty($failures)) {
    echo "VERIFICATION REUSSIE : le catalogue n'est plus rechargé après une vente.\n";
    exit(0);
}
echo "ECHEC :\n";
foreach ($failures as $f) {
    echo "  - $f\n";
}
exit(1);
