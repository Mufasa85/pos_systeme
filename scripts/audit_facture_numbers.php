<?php
/**
 * AUDIT DE LA NUMÉROTATION DES FACTURES
 * ============================================================================
 * Date       : 2026-12-08
 * Référence  : docs/PLAN_NUMEROTATION_FACTURES_ATOMIQUE.md (Lot 3)
 *
 * QUE FAIT CE SCRIPT
 * ------------------
 * Lecture seule. Il vérifie l'intégrité de la numérotation et signale :
 *
 *   1. les DOUBLONS de `numero_facture` (ventes + archive) ;
 *   2. les DOUBLONS de `dgi_invoice_number` (la clé que l'autorité retient) ;
 *   3. les DIVERGENCES `numero_facture <> dgi_invoice_number` ;
 *   4. les TROUS : numéros attribués (compteur) mais jamais émis ;
 *   5. les compteurs DÉSYNCHRONISÉS : `facture_sequences` vs maximum réel ;
 *   6. les factures ORPHELINES : clé DGI absente.
 *
 * IL NE MODIFIE RIEN. La réparation se fait à la main (ou par
 * `--reparer`, qui aligne le compteur sur le maximum réel).
 *
 * USAGE
 * -----
 *   php scripts/audit_facture_numbers.php              # audit (lecture seule)
 *   php scripts/audit_facture_numbers.php --reparer    # + réaligne le compteur
 *   php scripts/audit_facture_numbers.php --annee=2026 # sur une année
 *
 * La base est celle de `config/config.php` (ou $DB_NAME). Sur une base de
 * test : DB_NAME=pos_systeme_test php scripts/audit_facture_numbers.php
 * ============================================================================
 */

putenv('DB_NAME=' . (getenv('DB_NAME') ?: 'pos_system'));

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../config/config.php';

use App\Models\FactureSequence;

$reparer  = in_array('--reparer', $argv, true);
$anneeFiltre = null;
foreach ($argv as $arg) {
    if (strpos($arg, '--annee=') === 0) {
        $anneeFiltre = substr($arg, 8);
    }
}

$db = \App\Core\Database::getInstance()->getConnection();

$problemes = 0;
$notes     = [];

/**
 * Affiche un contrôle et compte les problèmes.
 */
function controle(string $titre, int $nombre, string $detail = '', array $exemples = []): void
{
    global $problemes;

    $marque = $nombre > 0 ? 'KO ' : 'OK ';
    echo "  [$marque] $titre : $nombre" . ($detail !== '' ? " — $detail" : '') . "\n";

    if ($nombre > 0) {
        $problemes++;
        foreach ($exemples as $ex) {
            echo "         - $ex\n";
        }
    }
}

echo "=== AUDIT DE LA NUMÉROTATION DES FACTURES ===\n";
echo "Base      : " . DB_NAME . "\n";
echo "Date      : " . date('Y-m-d H:i:s') . "\n";
if ($anneeFiltre !== null) {
    echo "Année     : $anneeFiltre\n";
}
echo "\n";

// ── Existence de la table de compteurs ───────────────────────────────────
$tableSeq = $db->query(
    "SELECT COUNT(*) FROM information_schema.tables
      WHERE table_schema = DATABASE() AND table_name = 'facture_sequences'"
)->fetchColumn();

if ((int)$tableSeq === 0) {
    echo "⚠️  La table `facture_sequences` N'EXISTE PAS.\n";
    echo "    Appliquez la migration :\n";
    echo "    mysql -u <user> -p<pass> " . DB_NAME . " < migrations/2026_12_08_facture_sequences.sql\n";
    exit(2);
}

$sequence   = new FactureSequence();
$etat       = $sequence->etat();
$etatParAnnee = [];
foreach ($etat as $e) {
    $etatParAnnee[(int)$e['annee']] = (int)$e['derniere_seq'];
}

if ($anneeFiltre !== null) {
    $etatParAnnee = [(int)$anneeFiltre => ($etatParAnnee[(int)$anneeFiltre] ?? 0)];
}

// ── 1. Doublons de numero_facture ────────────────────────────────────────
echo "1. DOUBLONS DE `numero_facture`\n";
foreach (['ventes', 'ventes_archive'] as $table) {
    try {
        $sql = "SELECT numero_facture, COUNT(*) c FROM `$table`";
        $params = [];
        if ($anneeFiltre !== null) {
            $sql .= " WHERE numero_facture LIKE ?";
            $params[] = $anneeFiltre . '/%';
        }
        $sql .= " GROUP BY numero_facture HAVING c > 1 ORDER BY c DESC LIMIT 20";

        $st = $db->prepare($sql);
        $st->execute($params);
        $dups = $st->fetchAll();

        $exemples = array_map(
            static fn(array $r): string => $r['numero_facture'] . ' ×' . $r['c'],
            $dups
        );
        controle($table, count($dups), $dups ? 'numéro émis plus d\'une fois' : '', $exemples);
    } catch (Throwable $e) {
        echo "  [KO ] $table : " . $e->getMessage() . "\n";
        $problemes++;
    }
}

// ── 2. Doublons de dgi_invoice_number ────────────────────────────────────
echo "\n2. DOUBLONS DE `dgi_invoice_number` (clé de l'autorité fiscale)\n";
foreach (['ventes', 'ventes_archive'] as $table) {
    try {
        $sql = "SELECT dgi_invoice_number, COUNT(*) c FROM `$table`
                 WHERE dgi_invoice_number IS NOT NULL AND dgi_invoice_number <> ''";
        $params = [];
        if ($anneeFiltre !== null) {
            $sql .= " AND dgi_invoice_number LIKE ?";
            $params[] = $anneeFiltre . '/%';
        }
        $sql .= " GROUP BY dgi_invoice_number HAVING c > 1 ORDER BY c DESC LIMIT 20";

        $st = $db->prepare($sql);
        $st->execute($params);
        $dups = $st->fetchAll();

        $exemples = array_map(
            static fn(array $r): string => $r['dgi_invoice_number'] . ' ×' . $r['c'],
            $dups
        );
        controle($table, count($dups), $dups ? 'clé DGI portée par plusieurs ventes' : '', $exemples);
    } catch (Throwable $e) {
        echo "  [KO ] $table : " . $e->getMessage() . "\n";
        $problemes++;
    }
}

// ── 3. Divergences base / DGI ────────────────────────────────────────────
echo "\n3. DIVERGENCES `numero_facture <> dgi_invoice_number`\n";
try {
    $sql = "SELECT id, numero_facture, dgi_invoice_number FROM ventes
             WHERE dgi_invoice_number IS NOT NULL AND dgi_invoice_number <> ''
               AND dgi_invoice_number <> numero_facture";
    $params = [];
    if ($anneeFiltre !== null) {
        $sql .= " AND numero_facture LIKE ?";
        $params[] = $anneeFiltre . '/%';
    }
    $sql .= " ORDER BY id DESC LIMIT 20";

    $st = $db->prepare($sql);
    $st->execute($params);
    $div = $st->fetchAll();

    $exemples = array_map(
        static fn(array $r): string => 'vente #' . $r['id'] . ' : base=' . $r['numero_facture']
            . ' / DGI=' . $r['dgi_invoice_number'],
        $div
    );
    controle('ventes', count($div), $div ? 'la facture est introuvable côté DGI' : '', $exemples);
} catch (Throwable $e) {
    echo "  [KO ] divergence : " . $e->getMessage() . "\n";
    $problemes++;
}

// ── 4 & 5. Compteur, trous, désynchronisation ─────────────────────────────
echo "\n4. COMPTEUR, TROUS ET DÉSYNCHRONISATION\n";

foreach ($etatParAnnee as $annee => $compteur) {
    $maxReel = $sequence->maxSequenceFacture((string)$annee);

    // Le compteur ne doit JAMAIS être en dessous du maximum réellement émis :
    // sinon le prochain numéro réattribuerait un numéro DÉJÀ déclaré.
    if ($compteur < $maxReel) {
        controle(
            "compteur {$annee} en dessous du maximum émis",
            1,
            "compteur=$compteur / max émis=$maxReel — DANGER : réémission possible",
            ["Réaligner : php scripts/audit_facture_numbers.php --reparer"]
        );
    } else {
        controle("compteur {$annee} >= maximum émis", 0, "compteur=$compteur / max émis=$maxReel");
    }

    // Les TROUS : numéros attribués mais jamais émis.
    // Ce n'est PAS une erreur (un numéro réservé puis abandonné est
    // normal), mais c'est une information à connaître.
    $emises = 0;
    try {
        $st = $db->prepare(
            "SELECT COUNT(*) FROM ventes WHERE numero_facture REGEXP ?"
        );
        $st->execute(['^' . $annee . '/[0-9]+$']);
        $emises = (int)$st->fetchColumn();

        $st = $db->prepare(
            "SELECT COUNT(*) FROM ventes_archive WHERE numero_facture REGEXP ?"
        );
        $st->execute(['^' . $annee . '/[0-9]+$']);
        $emises += (int)$st->fetchColumn();
    } catch (Throwable $e) {
        // La table archive peut ne pas exister.
    }

    $trous = $compteur - $emises;
    if ($trous > 0) {
        echo "  [INFO] année {$annee} : $trous numéro(s) réservé(s) mais non émis(s)"
            . " (trous).\n";
        echo "         C'est NORMAL : un numéro réservé puis abandonné laisse un trou.\n";
        echo "         Un trou n'est PAS un doublon — il n'a jamais été déclaré à l'autorité.\n";
    } else {
        echo "  [OK  ] année {$annee} : aucun trou ($emises émis / $compteur attribués)\n";
    }
}

// ── 6. Factures orphelines (clé DGI absente) ─────────────────────────────
echo "\n5. FACTURES ORPHELINES (clé DGI absente)\n";
try {
    $sql = "SELECT COUNT(*) FROM ventes
             WHERE dgi_invoice_number IS NULL OR dgi_invoice_number = ''";
    $params = [];
    if ($anneeFiltre !== null) {
        $sql .= " AND numero_facture LIKE ?";
        $params[] = $anneeFiltre . '/%';
    }
    $st = $db->prepare($sql);
    $st->execute($params);
    $orphelines = (int)$st->fetchColumn();

    controle(
        'ventes sans clé DGI',
        $orphelines,
        $orphelines
            ? 'factures non rattachables à la résolution DGI'
            : 'toutes les ventes ont une clé DGI'
    );
} catch (Throwable $e) {
    echo "  [KO ] orphelines : " . $e->getMessage() . "\n";
    $problemes++;
}

// ── 7. Format des numéros ────────────────────────────────────────────────
echo "\n6. FORMAT DES NUMÉROS (`AAAA/xxxxxxxx`)\n";
try {
    $st = $db->prepare(
        "SELECT numero_facture, COUNT(*) c FROM (
           SELECT numero_facture FROM ventes
           UNION ALL
           SELECT numero_facture FROM ventes_archive
         ) x
         WHERE numero_facture NOT REGEXP '^[0-9]{4}/[0-9]+$'
         GROUP BY numero_facture ORDER BY c DESC LIMIT 20"
    );
    $st->execute();
    $mauvais = $st->fetchAll();

    $exemples = array_map(
        static fn(array $r): string => $r['numero_facture'] . ' ×' . $r['c'],
        $mauvais
    );
    controle(
        'numéros hors format',
        count($mauvais),
        $mauvais ? 'factures antérieures au format 8 chiffres' : '',
        $exemples
    );
} catch (Throwable $e) {
    echo "  [KO ] format : " . $e->getMessage() . "\n";
    $problemes++;
}

// ── Réparation ───────────────────────────────────────────────────────────
if ($reparer) {
    echo "\n=== RÉPARATION DU COMPTEUR ===\n";

    foreach ($etat as $e) {
        $annee = (int)$e['annee'];
        $maxReel = $sequence->maxSequenceFacture((string)$annee);

        if ($maxReel > $e['derniere_seq']) {
            echo "  année {$annee} : compteur {$e['derniere_seq']} → {$maxReel} (aligné sur le max réel)\n";
            $sequence->synchroniser($annee . '/' . str_pad((string)$maxReel, 8, '0', STR_PAD_LEFT));
        } else {
            echo "  année {$annee} : compteur {$e['derniere_seq']} déjà ≥ max réel ({$maxReel})\n";
        }
    }
}

// ── Verdict ──────────────────────────────────────────────────────────────
echo "\n=== VERDICT ===\n";
if ($problemes === 0) {
    echo "  ✅ AUCUN PROBLÈME DÉTECTÉ.\n";
    echo "     La numérotation est saine : pas de doublon, pas de divergence.\n";
    exit(0);
}

echo "  ⚠️  $problemes problème(s) détecté(s).\n";
echo "     Un doublon ou une divergence doit être traité AVANT la mise en production.\n";
exit(1);
