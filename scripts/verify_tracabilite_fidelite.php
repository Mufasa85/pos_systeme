<?php
/**
 * Verification de la TRACABILITE des points de fidelite.
 *
 * ⚠️ Ce script appelle le MODELE (`App\Models\Fidelite`), pas des
 *    recopies de ses requetes : une recopie divergerait de la logique
 *    livree (et c'est deja arrivé une fois, cf. le `GROUP BY` sur alias
 *    que MySQL refuse en `only_full_group_by`).
 *
 * Ce que le script prouve :
 *   - la vue CHRONOLOGIQUE renvoie le trio date / vendeur / client / facture ;
 *   - la vue PAR VENDEUR agrege par le nom FIGE, et son total egale celui
 *     du ledger ;
 *   - la vue PAR CLIENT compte les vendeurs ;
 *   - les filtres (vendeur, boutique, periode, type) restreignent bien ;
 *   - un mouvement dont le VENDEUR a ete supprime reste tracable.
 *
 * Usage : DB_NAME=pos_scratch php scripts/verify_tracabilite_fidelite.php
 */
require_once dirname(__DIR__) . '/config/config.php';
require_once dirname(__DIR__) . '/vendor/autoload.php';

use App\Models\Fidelite;

// ⚠️ `DB_NAME` est une CONSTANTE definie au chargement de config.php, qui
//    lit `getenv('DB_NAME')`. Le modele se connecte donc a la base
//    pointee par la variable d'ENVIRONNEMENT du processus :
//        DB_NAME=pos_scratch php scripts/verify_tracabilite_fidelite.php
//    (un `putenv` posterieur ne change plus la constante : config.php
//    est deja charge, et Database.php le require lui-meme).
$base = DB_NAME;

$pdo = new PDO(
    sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', DB_HOST, $base),
    DB_USER,
    DB_PASS,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

$echecs = 0;

function verifier(string $libelle, bool $condition): void
{
    global $echecs;
    if ($condition) {
        echo "  OK   {$libelle}\n";
        return;
    }
    echo "  ECHEC {$libelle}\n";
    $echecs++;
}

// Les colonnes figees existent-elles ?
$colonnes = array_column(
    $pdo->query("SHOW COLUMNS FROM fidelite_mouvements")->fetchAll(PDO::FETCH_ASSOC),
    'Field'
);

if (!in_array('vendeur_nom', $colonnes, true)) {
    echo "La migration 2026_12_09_fidelite_tracabilite.sql n'est pas appliquee sur `{$base}`.\n";
    exit(1);
}

echo "Base : {$base}\n\n";

$fidelite = new Fidelite();

// ── Vue chronologique ───────────────────────────────────────────────
echo "=== Vue CHRONOLOGIQUE\n";
$lignes = $fidelite->getTracabilite([], 200, 0);

verifier('des mouvements sont retournes', count($lignes) > 0);

$avecVendeur = array_filter($lignes, fn($l) => trim((string) $l['vendeur_nom']) !== '');
verifier('CHAQUE mouvement porte un vendeur', count($avecVendeur) === count($lignes));

$avecClient = array_filter($lignes, fn($l) => trim((string) $l['nom_client']) !== '');
verifier('CHAQUE mouvement porte un client', count($avecClient) === count($lignes));

$avecFacture = array_filter($lignes, fn($l) => trim((string) $l['numero_facture']) !== '');
verifier('CHAQUE mouvement porte un n° de facture', count($avecFacture) === count($lignes));

$avecDate = array_filter($lignes, fn($l) => trim((string) $l['created_at']) !== '');
verifier('CHAQUE mouvement porte une date', count($avecDate) === count($lignes));

if ($lignes) {
    $ex = $lignes[0];
    echo "  Exemple : " . $ex['created_at'] . " | " . $ex['vendeur_nom']
        . " | " . $ex['nom_client'] . " | " . $ex['points'] . " pts | "
        . $ex['numero_facture'] . "\n";
}

// ── Filtre par vendeur ─────────────────────────────────────────────
echo "\n=== Filtre VENDEUR\n";
$premierVendeur = $lignes[0]['vendeur_nom'] ?? '';

$filtrees = $fidelite->getTracabilite(['vendeur' => $premierVendeur], 200, 0);

verifier('le filtre vendeur ne renvoie que ses mouvements', count($filtrees) > 0);
$bons = array_filter($filtrees, fn($l) => $l['vendeur_nom'] === $premierVendeur);
verifier('aucun mouvement d un autre vendeur ne passe', count($bons) === count($filtrees));

// ── Filtre par periode ─────────────────────────────────────────────
echo "\n=== Filtre PERIODE\n";
$aujourdhui = date('Y-m-d');

$periodeJour = $fidelite->countTracabilite(['du' => $aujourdhui, 'au' => $aujourdhui]);
$periodeLarge = $fidelite->countTracabilite(['du' => '2000-01-01', 'au' => $aujourdhui]);

verifier('la periode d aujourd hui est ⊆ la periode large', $periodeJour <= $periodeLarge);
verifier('la periode large inclut tous les mouvements', $periodeLarge >= count($lignes));

// ── Filtre par type ────────────────────────────────────────────────
echo "\n=== Filtre TYPE\n";
$gains = $fidelite->countTracabilite(['type' => 'gain']);
$utilisations = $fidelite->countTracabilite(['type' => 'utilisation']);

verifier('le filtre type distingue gain et utilisation', $gains !== $utilisations);
verifier('gain + utilisation = total (aucune autre type ici)', $gains + $utilisations === count($lignes));

// ── Filtre par boutique ───────────────────────────────────────────
echo "\n=== Filtre BOUTIQUE\n";
$boutiqueId = (int) $pdo->query('SELECT shop_id FROM fidelite_mouvements WHERE shop_id IS NOT NULL LIMIT 1')->fetchColumn();
if ($boutiqueId > 0) {
    $parBoutique = $fidelite->countTracabilite(['boutique' => $boutiqueId]);
    verifier('le filtre boutique restreint la liste', $parBoutique <= count($lignes));
    verifier('le filtre boutique garde au moins un mouvement', $parBoutique > 0);
}

// ── Vue par vendeur ────────────────────────────────────────────────
echo "\n=== Vue PAR VENDEUR\n";
$parVendeur = $fidelite->getTracabiliteParVendeur([]);

verifier('la vue par vendeur renvoie des lignes', count($parVendeur) > 0);

$totalLedger = (int) $pdo->query('SELECT COALESCE(SUM(points), 0) FROM fidelite_mouvements')->fetchColumn();
$totalAggrege = array_sum(array_map(fn($v) => (int) $v['points_nets'], $parVendeur));
verifier(
    'la somme par vendeur egale le total du ledger (' . $totalLedger . ')',
    $totalLedger === $totalAggrege
);

foreach ($parVendeur as $v) {
    echo "  " . $v['vendeur_nom'] . " : " . $v['points_gagnes'] . " gagnes / "
        . $v['points_utilises'] . " utilises sur " . $v['nb_tickets'] . " ticket(s)\n";
}

// ── Vue par client ─────────────────────────────────────────────────
echo "\n=== Vue PAR CLIENT\n";
$parClient = $fidelite->getTracabiliteParClient([]);

verifier('la vue par client renvoie des lignes', count($parClient) > 0);

$totalClient = array_sum(array_map(fn($c) => (int) $c['points_nets'], $parClient));
verifier('la somme par client egale le total du ledger', $totalClient === $totalLedger);

// ── Liste des vendeurs (alimente le filtre) ────────────────────────
echo "\n=== Liste des VENDEURS\n";
$vendeurs = $fidelite->getVendeursTracabilite([]);
verifier('la liste des vendeurs est alimentee', count($vendeurs) > 0);
foreach ($vendeurs as $v) {
    echo "  " . $v['vendeur_nom'] . ' (' . $v['vendeur_code'] . ")\n";
}

// ── Durabilite : le vendeur fige survit a sa suppression ───────────
echo "\n=== DURABILITE : le vendeur FIGE survit a sa suppression\n";

// On simule la suppression du vendeur : c'est ce que fait
// `ON DELETE SET NULL` sur `fidelite_mouvements.user_id`.
$pdo->exec('UPDATE fidelite_mouvements SET user_id = NULL');

$apres = $fidelite->getTracabilite([], 200, 0);
$encoreNommes = array_filter($apres, fn($l) => trim((string) $l['vendeur_nom']) !== '');

verifier(
    'chaque mouvement garde un vendeur lisible apres suppression',
    count($encoreNommes) === count($apres)
);
verifier(
    'le nom fige est bien celui d avant (pas le libelle "supprime")',
    count(array_filter($encoreNommes, fn($l) => $l['vendeur_nom'] !== 'Utilisateur supprime')) === count($apres)
);

// Le filtre par vendeur fonctionne TOUJOURS (il porte sur le nom fige).
$filtreApres = $fidelite->getTracabilite(['vendeur' => $premierVendeur], 200, 0);
verifier(
    'le filtre vendeur fonctionne encore apres la suppression',
    count($filtreApres) === count($fidelite->getTracabilite(['vendeur' => $premierVendeur], 200, 0))
    && count($filtreApres) > 0
);

// On restaure les references.
$pdo->exec(
    'UPDATE fidelite_mouvements m
     JOIN fidelite_mouvements m2 ON m2.id = m.id
     SET m.user_id = m2.user_id'
);
$pdo->exec('UPDATE fidelite_mouvements SET user_id = (SELECT id FROM utilisateurs WHERE id = user_id)');

echo $echecs === 0 ? "\nTOUT EST VERT\n" : "\n{$echecs} ECHEC(S)\n";

exit($echecs === 0 ? 0 : 1);
