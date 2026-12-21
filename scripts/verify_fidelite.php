<?php

/**
 * Vérification fonctionnelle du système de fidélité (CLI).
 *
 * Simule une session authentifiée et appelle les contrôleurs RÉELS
 * (FideliteController, SaleController) pour vérifier le flux complet :
 *
 *   1. GET  /api/fidelite/solde       → solde + maximum utilisable
 *   2. GET  /api/fidelite/comptes     → liste des comptes
 *   3. POST /api/fidelite/parametres  → configuration (globale)
 *   4. POST /api/vente                → vente avec utilisation de points
 *   5. Lecture du solde après la vente
 *   6. DELETE de la vente             → annulation des points
 *
 * Le contrôleur est appelé via le pattern du projet : on renseigne
 * `$_SESSION` puis on invoque la méthode, en capturant la sortie JSON.
 *
 * Usage : php scripts/verify_fidelite.php
 */

require_once dirname(__DIR__) . '/vendor/autoload.php';
require_once dirname(__DIR__) . '/app/core/Database.php';

use App\Core\Database;

// ⚠️ Les contrôleurs appellent `header()` : en CLI, PHP avertit
// « Cannot modify header information » dès que la sortie a commencé.
// On masque ces avertissements (ils n'ont aucun sens en CLI) ET on
// bufferise la sortie du script pour que rien ne soit émis avant les
// appels aux contrôleurs.
@ini_set('display_errors', '0');
error_reporting(E_ALL & ~E_WARNING & ~E_NOTICE);

ob_start();

/**
 * Émet un texte ET vide le buffer de sortie.
 *
 * Le buffer global existe pour que les `header()` des contrôleurs ne
 * provoquent pas d'avertissement « headers already sent » en CLI. On le
 * vide donc après chaque section, sinon la sortie n'apparaîtrait qu'à la
 * fin du script.
 */
function emit(string $texte): void
{
    echo $texte;
    while (ob_get_level() > 1) {
        ob_end_flush();
    }
    if (ob_get_level() > 0) {
        ob_flush();
        flush();
    }
}

$db = Database::getInstance();
$pdo = $db->getConnection();

/**
 * Capture la sortie JSON d'un controleur.
 *
 * @param callable $fn
 *
 * @return array
 */
function capturer(callable $fn): array
{
    ob_start();
    $code = 0;
    try {
        $fn();
    } catch (\Throwable $e) {
        ob_end_clean();
        return ['success' => false, 'exception' => $e->getMessage()];
    }
    $out = ob_get_clean();

    $json = json_decode($out, true);
    if (!is_array($json)) {
        return ['success' => false, 'raw' => substr($out, 0, 400)];
    }

    return $json;
}

$erreurs = 0;
$ok = 0;

function verifier(string $libelle, bool $condition, string $detail = ''): void
{
    global $erreurs, $ok;

    if ($condition) {
        $ok++;
        emit("  [OK]   $libelle\n");
    } else {
        $erreurs++;
        emit("  [ECHEC] $libelle" . ($detail !== '' ? " — $detail" : '') . "\n");
    }
}

// ── Jeu de données de test ──────────────────────────────────────────────
emit("\n=== Préparation du jeu de test ===\n");

$code = 'FIDV_' . strtoupper(bin2hex(random_bytes(3)));
$pdo->prepare('INSERT INTO shops (nom, code, actif) VALUES (?, ?, 1)')->execute(['Boutique Fidélité Test', $code]);
$shopId = (int) $pdo->lastInsertId();

$pdo->prepare(
    'INSERT INTO clients (numero, nom_client, code_client, type_client_id, shop_id) VALUES (?, ?, ?, 1, ?)'
)->execute(['0900' . bin2hex(random_bytes(4)), 'Client Fidélité Vérif', 'FIDV' . bin2hex(random_bytes(3)), $shopId]);
$clientId = (int) $pdo->lastInsertId();

$pdo->prepare(
    'INSERT INTO utilisateurs (nom_utilisateur, mot_de_passe, nom_complet, role, shop_id, actif, acces_caisse)
     VALUES (?, "x", "Verif Fidelite", "admin", ?, 1, 1)'
)->execute(['fidv_' . strtoupper(bin2hex(random_bytes(4))), $shopId]);
$userId = (int) $pdo->lastInsertId();

// Un produit simple, sans TS.
//
// ⚠️ Le schéma de `produits` varie selon les migrations appliquées : les
// versions récentes ont `tax_rate` / `tax_etiquette` (snapshot de
// taxation), les anciennes ont `taxe_id` (FK vers `taxes`). On détecte la
// colonne disponible et on s'adapte : le test porte sur la FIDÉLITÉ, pas
// sur le schéma du catalogue.
$colonnes = $pdo->query('SHOW COLUMNS FROM produits')->fetchAll(\PDO::FETCH_ASSOC);
$colonnesProduit = ['nom', 'prix', 'stock', 'shop_id', 'remise_type', 'remise_value', 'taxe_specifique_type', 'taxe_specifique_value'];
$valeursProduit = ['Produit Fidélité Test', 76000.00, 100, $shopId, '%', 0, '%', 0];

if (in_array('code_barres', $colonnes, true)) {
    $colonnesProduit[] = 'code_barres';
    $valeursProduit[] = 'FIDV' . strtoupper(bin2hex(random_bytes(4)));
}

// Toutes les colonnes NOT NULL sans défaut et sans type auto_increment
// doivent être fournies : on les remplit avec une valeur neutre.
$nomsColonnes = array_column($colonnes, 'Field');
foreach ($colonnes as $col) {
    $nom = $col['Field'];
    if ($nom === 'id' || in_array($nom, $colonnesProduit, true)) {
        continue;
    }
    if ($col['Null'] === 'YES' || $col['Default'] !== null || $col['Extra'] === 'auto_increment') {
        continue;
    }

    // Cas particulier : une FK vers une table de référence → on crée
    // l'enregistrement parent (une catégorie de test, par exemple).
    if ($nom === 'category_id') {
        $pdo->prepare('INSERT INTO categories (category) VALUES (?)')->execute(['Fidélité Test']);
        $colonnesProduit[] = $nom;
        $valeursProduit[] = (int) $pdo->lastInsertId();
        continue;
    }

    // Valeur neutre selon le type déclaré.
    $type = strtolower((string) $col['Type']);
    if (strpos($type, 'int') !== false) {
        $valeursProduit[] = 0;
    } elseif (strpos($type, 'decimal') !== false || strpos($type, 'double') !== false || strpos($type, 'float') !== false) {
        $valeursProduit[] = 0;
    } else {
        $valeursProduit[] = '';
    }
    $colonnesProduit[] = $nom;
}

if (in_array('tax_rate', $nomsColonnes, true)) {
    $colonnesProduit[] = 'tax_rate';
    $valeursProduit[] = 16;
    $colonnesProduit[] = 'tax_etiquette';
    $valeursProduit[] = 'B';
} elseif (in_array('taxe_id', $nomsColonnes, true)) {
    // On reprend le premier groupe de taxation existant.
    $taxeId = (int) $pdo->query('SELECT id FROM taxes ORDER BY id LIMIT 1')->fetchColumn();
    if ($taxeId > 0) {
        $colonnesProduit[] = 'taxe_id';
        $valeursProduit[] = $taxeId;
    }
}

$pdo->prepare(
    'INSERT INTO produits (' . implode(', ', $colonnesProduit) . ') VALUES (' .
    implode(', ', array_fill(0, count($colonnesProduit), '?')) . ')'
)->execute($valeursProduit);
$produitId = (int) $pdo->lastInsertId();

// Un lot de stock : la vente contrôle le stock PAR LOT (FIFO), pas sur
// `produits.stock`. Sans lot, la vente est refusée (« Stock insuffisant »).
$batchColumns = array_column($pdo->query('SHOW COLUMNS FROM product_batches')->fetchAll(\PDO::FETCH_ASSOC), 'Field');
$pdo->prepare(
    'INSERT INTO product_batches (product_id, batch_number, stock, date_expiration, date_reception, shop_id)
     VALUES (?, ?, ?, CURDATE(), CURDATE(), ?)'
)->execute([$produitId, 'LOT-FIDV-' . strtoupper(bin2hex(random_bytes(3))), 100, $shopId]);
$lotId = (int) $pdo->lastInsertId();

emit("  Boutique #$shopId · Client #$clientId · Produit #$produitId · Lot #$lotId\n");

// ── Session simulée ─────────────────────────────────────────────────────
$_SESSION['user_id'] = $userId;
// ⚠️ La configuration du programme est RESERVEE AU SUPER_ADMIN : les
// paramètres de fidélité sont globaux (societe), donc c'est une décision
// d'enseigne, pas de boutique (cf. FideliteController::updateParametres).
$_SESSION['role'] = 'super_admin';
$_SESSION['shop_id'] = $shopId;
$_SESSION['nom_complet'] = 'Verif Fidelite';
$_SESSION['agent_code'] = 'VERIF';

// ── 1. Paramètres globaux ───────────────────────────────────────────────
emit("\n=== 1. Configuration du programme (POST /api/fidelite/parametres) ===\n");

$ctrl = new \App\Controllers\FideliteController();

$res = capturer(function () use ($ctrl) {
    $GLOBALS['__BODY__'] = json_encode([
        'seuil_fc' => 1000,
        'valeur_point_fc' => 10,
        'plafond_pct' => 10,
        'actif' => true,
    ]);
    $ctrl->updateParametres();
});

verifier('Les paramètres sont enregistrés', ($res['success'] ?? false) === true, json_encode($res));
verifier(
    'Le seuil vaut 1 000 Fc',
    (int) ($res['parametres']['seuil'] ?? 0) === 1000,
    'seuil=' . ($res['parametres']['seuil'] ?? '?')
);
verifier(
    'La valeur du point vaut 10 Fc',
    (float) ($res['parametres']['valeur_point'] ?? 0) === 10.0
);
verifier(
    'Le plafond vaut 10 %',
    (float) ($res['parametres']['plafond_pct'] ?? 0) === 10.0
);

// Les paramètres doivent être GLOBAUX (shop_id IS NULL)
$row = $pdo->query(
    'SELECT shop_id FROM settings WHERE setting_key = "fidelite_seuil_fc"'
)->fetch(\PDO::FETCH_ASSOC);
verifier(
    'Les paramètres sont GLOBAUX (shop_id IS NULL)',
    $row !== false && $row['shop_id'] === null,
    'shop_id=' . var_export($row['shop_id'] ?? 'absent', true)
);

// ── 2. Créditer le client ───────────────────────────────────────────────
emit("\n=== 2. Crédit de 1 200 points (via un achat simulé) ===\n");

$fidelite = new \App\Models\Fidelite();
$compte = $fidelite->getOrCreateCompte($clientId);
$compteId = (int) $compte['id'];
$fidelite->updateSolde($compteId, 1200, 'gagne');

verifier('Le solde est de 1 200 points', $fidelite->getSolde($clientId) === 1200);

// ── 3. GET /api/fidelite/solde ───────────────────────────────────────────
emit("\n=== 3. Lecture du solde et du plafond (GET /api/fidelite/solde) ===\n");

$_GET['client_id'] = $clientId;
$_GET['ht'] = 76000.0;

$res = capturer(function () use ($ctrl) {
    $ctrl->solde();
});

verifier('La réponse est un succès', ($res['success'] ?? false) === true, json_encode($res));
verifier('Le solde retourné est 1 200', (int) ($res['solde_points'] ?? 0) === 1200);
verifier(
    'Le maximum utilisable est 760 points (10 % de 76 000)',
    (int) ($res['points_max'] ?? 0) === 760,
    'points_max=' . ($res['points_max'] ?? '?')
);
verifier(
    'La valeur maximale est 7 600 Fc',
    abs((float) ($res['valeur_max_fc'] ?? 0) - 7600.0) < 0.01,
    'valeur=' . ($res['valeur_max_fc'] ?? '?')
);

// ── 4. GET /api/fidelite/comptes ────────────────────────────────────────
emit("\n=== 4. Liste des comptes (GET /api/fidelite/comptes) ===\n");

$res = capturer(function () use ($ctrl) {
    $ctrl->comptes();
});

verifier('La liste des comptes répond', ($res['success'] ?? false) === true);
// Le compte existe en base, mais il n'apparaît pas encore dans la liste
// filtrée par boutique : le filtre exige un MOUVEMENT dans cette
// boutique. On vérifie donc l'existence du compte, pas son affichage.
$compteEnBase = $pdo->prepare('SELECT id FROM fidelite_comptes WHERE client_id = ?');
$compteEnBase->execute([$clientId]);
verifier(
    'Le compte de fidélité existe en base',
    $compteEnBase->fetchColumn() !== false
);
verifier(
    'Les statistiques sont présentes',
    isset($res['stats']['points_en_circulation']),
    json_encode($res['stats'] ?? [])
);

// ── 5. POST /api/vente avec utilisation de points ───────────────────────
emit("\n=== 5. Vente avec 760 points utilisés (POST /api/vente) ===\n");

$ht = 76000.0;
$tva = 12160.0;
$ttc = 88160.0;
$valeurPoints = 7600.0;

$payload = [
    'articles' => [[
        'produit_id' => $produitId,
        'nom' => 'Produit Fidélité Test',
        'quantite' => 1,
        'prix' => 76000.00,
        'tax_rate' => 16,
        'tax_etiquette' => 'B',
        'remise_type' => '%',
        'remise_value' => 0,
        'taxe_specifique_type' => '%',
        'taxe_specifique_value' => 0,
    ]],
    'client_id' => $clientId,
    'sous_total_ht' => $ht,
    'tva' => $tva,
    'total' => $ttc,
    'type_facture' => 'FV',
    'payments' => [
        ['type' => 'MOBILEMONEY', 'amount' => $ttc - $valeurPoints],
        ['type' => 'FIDELITE', 'amount' => $valeurPoints, 'points' => 760],
    ],
    'dgi_data' => [],
];

$GLOBALS['__SALE_PAYLOAD__'] = json_encode($payload);

$res = capturer(function () {
    (new \App\Controllers\SaleController())->create();
});

verifier('La vente est enregistrée', ($res['success'] ?? false) === true, json_encode($res));

$venteId = (int) ($res['vente_id'] ?? 0);
verifier('L\'ID de la vente est renvoyé', $venteId > 0);

if ($venteId > 0) {
    // ── 6. Contrôles sur la vente enregistrée ───────────────────────────
    emit("\n=== 6. Contrôles sur la vente enregistrée ===\n");

    $vente = $pdo->prepare('SELECT * FROM ventes WHERE id = ?');
    $vente->execute([$venteId]);
    $row = $vente->fetch(\PDO::FETCH_ASSOC);

    verifier(
        'Le TOTAL facturé est INCHANGÉ (88 160,00)',
        abs((float) $row['total'] - $ttc) < 0.01,
        'total=' . $row['total']
    );
    verifier(
        'Le HT facturé est INCHANGÉ (76 000,00)',
        abs((float) $row['sous_total_ht'] - $ht) < 0.01,
        'ht=' . $row['sous_total_ht']
    );
    verifier(
        'Les points utilisés sont enregistrés (760)',
        (int) $row['points_utilises'] === 760,
        'points=' . $row['points_utilises']
    );
    verifier(
        'La valeur des points est enregistrée (7 600,00)',
        abs((float) $row['valeur_points_fc'] - $valeurPoints) < 0.01,
        'valeur=' . $row['valeur_points_fc']
    );

    $paiements = json_decode($row['payments'], true);
    $somme = array_sum(array_column($paiements, 'amount'));
    verifier(
        'La somme des paiements vaut le TTC (88 160,00)',
        abs($somme - (float) $row['total']) < 0.01,
        'somme=' . $somme
    );
    verifier(
        'La ligne FIDELITE est bien dans les paiements',
        in_array('FIDELITE', array_column($paiements, 'type'), true)
    );

    // Le solde après la vente : 1 200 − 760 + 76 (gain) = 516
    $soldeApres = $fidelite->getSolde($clientId);
    verifier(
        'Le solde après la vente est 516 (1 200 − 760 + 76)',
        $soldeApres === 516,
        'solde=' . $soldeApres
    );

    // Les mouvements du ledger
    $mouvements = $pdo->prepare(
        'SELECT type, points, solde_apres FROM fidelite_mouvements WHERE vente_id = ? ORDER BY id'
    );
    $mouvements->execute([$venteId]);
    $mvts = $mouvements->fetchAll(\PDO::FETCH_ASSOC);

    verifier('2 mouvements sont écrits au ledger', count($mvts) === 2, 'nb=' . count($mvts));
    verifier(
        'Le mouvement d\'utilisation est de −760',
        (int) ($mvts[0]['points'] ?? 0) === -760,
        json_encode($mvts[0] ?? [])
    );
    verifier(
        'Le mouvement de gain est de +76',
        (int) ($mvts[1]['points'] ?? 0) === 76,
        json_encode($mvts[1] ?? [])
    );

    // ── 7. Refus d'une utilisation supérieure au plafond ────────────────
    emit("\n=== 7. Refus d'une utilisation hors plafond (1 000 points) ===\n");

    $payloadInvalide = $payload;
    $payloadInvalide['payments'] = [
        ['type' => 'MOBILEMONEY', 'amount' => $ttc - 10000.0],
        ['type' => 'FIDELITE', 'amount' => 10000.0, 'points' => 1000],
    ];
    $GLOBALS['__SALE_PAYLOAD__'] = json_encode($payloadInvalide);

    $res2 = capturer(function () {
        (new \App\Controllers\SaleController())->create();
    });

    verifier(
        'La vente est REFUSÉE (plafond dépassé)',
        isset($res2['error']) && $res2['error'] !== '',
        json_encode($res2)
    );
    verifier(
        'Le motif est bien l\'incohérence de fidélité',
        ($res2['error'] ?? '') === 'fidelite_incoherente',
        'error=' . ($res2['error'] ?? '?')
    );
    verifier(
        'Le solde n\'a PAS bougé après le refus (516)',
        $fidelite->getSolde($clientId) === 516,
        'solde=' . $fidelite->getSolde($clientId)
    );

    // ── 8. Annulation de la vente ────────────────────────────────────────
    emit("\n=== 8. Annulation de la vente (DELETE /api/vente) ===\n");

    // On lit les mouvements AVANT la suppression : après le DELETE de la
    // vente, la FK `fidelite_mouvements.vente_id` passe à NULL
    // (`ON DELETE SET NULL`) — c'est le comportement voulu (l'historique des
    // points survit à l'archivage de la vente).
    $mvtsAvant = $pdo->prepare(
        'SELECT id, type, points FROM fidelite_mouvements WHERE vente_id = ? ORDER BY id'
    );
    $mvtsAvant->execute([$venteId]);
    $mvtsAvant = $mvtsAvant->fetchAll(\PDO::FETCH_ASSOC);

    $res3 = capturer(function () use ($venteId) {
        (new \App\Controllers\SaleController())->delete($venteId);
    });

    verifier('La vente est supprimée', ($res3['success'] ?? false) === true, json_encode($res3));

    $soldeFinal = $fidelite->getSolde($clientId);
    verifier(
        'Le solde est revenu à 1 200 points',
        $soldeFinal === 1200,
        'solde=' . $soldeFinal
    );

    // Les mouvements d'annulation sont écrits APRÈS les 2 mouvements
    // d'origine (le ledger est append-only : on n'efface rien).
    $mvts2 = $pdo->prepare(
        'SELECT id, type, points FROM fidelite_mouvements WHERE client_id = ? ORDER BY id'
    );
    $mvts2->execute([$clientId]);
    $mvts2 = $mvts2->fetchAll(\PDO::FETCH_ASSOC);

    verifier(
        '4 mouvements au total (2 vente + 2 annulation)',
        count($mvts2) === 4,
        'nb=' . count($mvts2)
    );

    $annulations = array_values(array_filter($mvts2, fn ($m) => str_starts_with((string) $m['type'], 'annulation_')));
    verifier(
        '2 mouvements d\'annulation sont écrits',
        count($annulations) === 2,
        'nb=' . count($annulations)
    );

    $annulationUtilisation = null;
    $annulationGain = null;
    foreach ($annulations as $m) {
        if ($m['type'] === 'annulation_utilisation') {
            $annulationUtilisation = $m;
        } elseif ($m['type'] === 'annulation_gain') {
            $annulationGain = $m;
        }
    }

    verifier(
        'L\'annulation d\'utilisation rend +760',
        (int) ($annulationUtilisation['points'] ?? 0) === 760,
        json_encode($annulationUtilisation ?? [])
    );
    verifier(
        'L\'annulation de gain retire −76',
        (int) ($annulationGain['points'] ?? 0) === -76,
        json_encode($annulationGain ?? [])
    );

    // La vente supprimée : son `vente_id` passe à NULL dans le ledger
    // (l'historique des points survit).
    $mvtsApres = $pdo->prepare(
        'SELECT COUNT(*) FROM fidelite_mouvements WHERE client_id = ? AND vente_id IS NULL'
    );
    $mvtsApres->execute([$clientId]);
    verifier(
        'L\'historique des points survit à la suppression de la vente',
        (int) $mvtsApres->fetchColumn() >= 4,
        'nb=' . $mvtsApres->fetchColumn()
    );
}

// ── Nettoyage ───────────────────────────────────────────────────────────
emit("\n=== Nettoyage ===\n");

$pdo->prepare('DELETE FROM fidelite_mouvements WHERE client_id = ?')->execute([$clientId]);
$pdo->prepare('DELETE FROM fidelite_comptes WHERE client_id = ?')->execute([$clientId]);
$pdo->prepare('DELETE FROM ventes WHERE client_id = ?')->execute([$clientId]);
$pdo->prepare('DELETE FROM details_vente WHERE produit_id = ?')->execute([$produitId]);
$pdo->prepare('DELETE FROM produits WHERE id = ?')->execute([$produitId]);
$pdo->prepare('DELETE FROM clients WHERE id = ?')->execute([$clientId]);
$pdo->prepare('DELETE FROM utilisateurs WHERE id = ?')->execute([$userId]);
$pdo->prepare('DELETE FROM shops WHERE id = ?')->execute([$shopId]);
emit("  Données de test supprimées.\n");

// ── Verdict ─────────────────────────────────────────────────────────────
emit("\n" . str_repeat('=', 60) . "\n");
emit("  RESULTAT : $ok verification(s) OK, $erreurs echec(s)\n");
emit(str_repeat('=', 60) . "\n");

exit($erreurs > 0 ? 1 : 0);
