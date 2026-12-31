<?php

namespace Tests\Integration;

use App\Models\FactureSequence;
use PHPUnit\Framework\TestCase;

/**
 * CONCURRENCE DE LA NUMÉROTATION DES FACTURES
 *
 * LE BUG QUE CE TEST GARDE
 * ------------------------
 * Le numéro de facture était calculé par `SELECT MAX(...) + 1` : c'est une
 * LECTURE, pas une réservation. Deux caisses qui demandaient un numéro au
 * même instant obtenaient le MÊME numéro. Le second `INSERT` était refusé
 * par MySQL (1062 Duplicate entry) et la VENTE ÉTAIT PERDUE — après
 * encaissement et après appel à la DGI.
 *
 * Reproduction du bug d'origine (8 processus concurrents) :
 *
 *     numéros obtenus : 2088/00000001 × 8
 *     distincts : 1 / 8
 *
 * CE QUE CE TEST PROUVE
 * --------------------
 * Avec l'attribution atomique (table `facture_sequences`), N processus
 * PHP concurrents obtiennent N numéros DISTINCTS. Le test lance de vrais
 * processus (pas des threads simulés) : c'est la seule façon de reproduire
 * une vraie course sur la base.
 *
 * Ces tests sont sur la base de TEST (`pos_systeme_test`, cf. phpunit.xml).
 */
class InvoiceNumberConcurrencyTest extends TestCase
{
    /** Nombre de processus concurrents lancés. */
    private const CONCURRENCY = 12;

    /** Année de test : hors de portée des données réelles. */
    private const TEST_YEAR = '2097';

    private static $pdo;

    /** Numéros de fixture insérés (nettoyés en fin de test). */
    private array $fixtureNumeros = [];

    public static function setUpBeforeClass(): void
    {
        self::$pdo = \App\Core\Database::getInstance()->getConnection();
    }

    protected function setUp(): void
    {
        $this->fixtureNumeros = [];
        $this->nettoyerAnneeTest();
    }

    protected function tearDown(): void
    {
        // ⚠️ Les fixtures doivent être supprimées AVANT la ligne de
        //    compteur : `maxSequenceFacture()` lit `ventes`, donc une
        //    fixture laissée en place ferait repartir le compteur au-dessus
        //    du maximum — et le test « 5 aperçus + 1 vente = 1 numéro »
        //    échouerait au 2e passage.
        foreach ($this->fixtureNumeros as $numero) {
            self::$pdo->prepare('DELETE FROM ventes WHERE numero_facture = ?')
                ->execute([$numero]);
        }
        $this->fixtureNumeros = [];

        $this->nettoyerAnneeTest();
    }

    /**
     * Nettoie l'année de test : la ligne de compteur ET les factures de
     * fixture.
     *
     * On ne touche JAMAIS aux données réelles : l'année de test (2097) est
     * hors de portée des factures émises.
     */
    private function nettoyerAnneeTest(): void
    {
        self::$pdo->prepare('DELETE FROM ventes WHERE numero_facture REGEXP ?')
            ->execute(['^' . self::TEST_YEAR . '/[0-9]+$']);

        self::$pdo->prepare('DELETE FROM facture_sequences WHERE annee = ?')
            ->execute([(int)self::TEST_YEAR]);
    }

    /**
     * Lance N processus PHP concurrents et récupère les numéros attribués.
     *
     * @return array{0: array<int,string>, 1: array<int,string>} [numéros, erreurs]
     */
    private function lancerProcessusConcurrents(int $nb): array
    {
        $worker = $this->ecrireWorker();

        $procs  = [];
        $pipes  = [];
        $outs   = [];
        $errs   = [];

        for ($i = 0; $i < $nb; $i++) {
            $cmd = escapeshellarg(PHP_BINARY)
                . ' ' . escapeshellarg($worker)
                . ' ' . escapeshellarg(self::TEST_YEAR);

            $procs[$i] = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i]);
            $outs[$i]  = $pipes[$i][1];
            $errs[$i]  = $pipes[$i][2];
        }

        $numeros = [];
        $erreurs = [];

        for ($i = 0; $i < $nb; $i++) {
            $out = trim((string)stream_get_contents($outs[$i]));
            $err = trim((string)stream_get_contents($errs[$i]));
            fclose($outs[$i]);
            fclose($errs[$i]);
            proc_close($procs[$i]);

            if ($out !== '') {
                $numeros[] = $out;
            }
            if ($err !== '') {
                $erreurs[] = $err;
            }
        }

        @unlink($worker);

        return [$numeros, $erreurs];
    }

    /**
     * Écrit le script worker (un processus = une « caisse »).
     *
     * ⚠️ Le worker est un PROCESSUS SÉPARÉ : il doit choisir sa base
     *    lui-même (avant d'instancier le modèle, qui lit les constantes
     *    DB_* au chargement de `config/config.php`).
     */
    private function ecrireWorker(): string
    {
        $chemin = sys_get_temp_dir() . '/invoice_worker_' . getmypid() . '.php';

        $dbName = (string)(getenv('DB_NAME') ?: 'pos_systeme_test');

        $contenu = <<<PHP
<?php
// ⚠️ putenv AVANT toute instanciation : les constantes DB_* de
//    config/config.php sont figées au chargement du fichier.
putenv('DB_NAME=%s');
require_once '%s';

\$annee = \$argv[1] ?? '2097';

try {
    \$s = new \\App\\Models\\FactureSequence();
    echo \$s->reserver(\$annee);
} catch (\\Throwable \$e) {
    fwrite(STDERR, 'ERR: ' . \$e->getMessage() . "\\n");
    exit(1);
}
PHP;

        $contenu = sprintf(
            $contenu,
            $dbName,
            dirname(__DIR__, 2) . '/vendor/autoload.php'
        );

        file_put_contents($chemin, $contenu);

        return $chemin;
    }

    // ── Tests ────────────────────────────────────────────────────────────

    /**
     * LE TEST PRINCIPAL : N caisses simultanées → N numéros DISTINCTS.
     *
     * C'est le test qui échouait avec l'ancien `MAX()+1` : il renvoyait le
     * MÊME numéro à toutes les caisses (1 distinct sur 8).
     */
    public function testDesCaissesSimultanesObtenentDesNumerosDistincts(): void
    {
        [$numeros, $erreurs] = $this->lancerProcessusConcurrents(self::CONCURRENCY);

        $this->assertSame(
            [],
            $erreurs,
            'Aucun processus ne doit échouer : ' . implode(' | ', $erreurs)
        );

        $this->assertCount(
            self::CONCURRENCY,
            $numeros,
            'Chaque processus doit obtenir un numéro.'
        );

        $distincts = array_unique($numeros);

        $this->assertCount(
            self::CONCURRENCY,
            $distincts,
            "Les " . self::CONCURRENCY . " caisses concurrentes ont obtenu "
                . count($distincts) . ' numéros distincts au lieu de '
                . self::CONCURRENCY . ". Avec l'ancien MAX()+1, elles "
                . 'obtenaient toutes le MÊME numéro.'
                . "\nObtenus : " . implode(', ', $numeros)
        );
    }

    /**
     * Les numéros attribués sont au format attendu et FORMENT UNE SUITE
     * SANS TROUS (les trous ne peuvent venir que d'une réservation
     * abandonnée, pas de la concurrence).
     */
    public function testLesNumerosAttribuesFormentUneSuiteContinue(): void
    {
        [$numeros] = $this->lancerProcessusConcurrents(self::CONCURRENCY);

        $sequences = array_map(
            static fn(string $n): int => (int)substr($n, 5),
            $numeros
        );
        sort($sequences);

        $this->assertSame(
            range($sequences[0], $sequences[0] + count($sequences) - 1),
            $sequences,
            'Les numéros attribués doivent être une suite continue sans trou : '
                . implode(', ', $sequences)
        );
    }

    /**
     * Deux réservations successives (sans concurrence) sont CONSÉCUTIVES.
     */
    public function testDeuxReservationsSuccessivesSontConsecutives(): void
    {
        $sequence = new FactureSequence();

        $a = $sequence->reserver(self::TEST_YEAR);
        $b = $sequence->reserver(self::TEST_YEAR);

        $this->assertSame(
            (int)substr($a, 5) + 1,
            (int)substr($b, 5),
            "Deux réservations successives doivent être consécutives ($a puis $b)."
        );
    }

    /**
     * Un numéro réservé puis ABANDONNÉ ne doit JAMAIS être réattribué.
     *
     * C'est la garantie centrale : on préfère un TROU (traçable) à un
     * DOUBLON (facture perdue).
     */
    public function testUnNumeroAbandonneNEstJamaisReattribue(): void
    {
        $sequence = new FactureSequence();

        $abandonne = $sequence->reserver(self::TEST_YEAR);
        $suivant   = $sequence->reserver(self::TEST_YEAR);
        $apres     = $sequence->reserver(self::TEST_YEAR);

        $this->assertNotSame($abandonne, $suivant, 'Le numéro abandonné ne doit pas être réattribué.');
        $this->assertNotSame($abandonne, $apres, 'Le numéro abandonné ne doit pas être réattribué.');
        $this->assertSame((int)substr($suivant, 5) + 1, (int)substr($apres, 5));
    }

    /**
     * Le numéro attribué n'existe pas encore dans `ventes` : il est
     * réservé, pas émis.
     */
    public function testLeNumeroAttribueNEstPasEncoreEmis(): void
    {
        $sequence = new FactureSequence();

        $numero = $sequence->reserver(self::TEST_YEAR);

        $row = self::$pdo->prepare('SELECT COUNT(*) FROM ventes WHERE numero_facture = ?');
        $row->execute([$numero]);

        $this->assertSame(
            0,
            (int)$row->fetchColumn(),
            'Un numéro réservé ne doit pas être déjà présent dans `ventes`.'
        );
    }

    /**
     * Le format est respecté : `AAAA/` + 8 chiffres.
     */
    public function testLeFormatDuNumeroAttribueEstRespecte(): void
    {
        $sequence = new FactureSequence();

        $numero = $sequence->reserver(self::TEST_YEAR);

        $this->assertMatchesRegularExpression(
            '/^[0-9]{4}\/[0-9]{8}$/',
            $numero,
            'Le numéro doit être AAAA/xxxxxxxx. Reçu : ' . $numero
        );
    }

    /**
     * UN APERÇU NE CONSOMME PAS DE NUMÉRO — c'est la garantie qu'il n'y a
     * pas de TROU dans la numérotation.
     *
     * ⚠️ LE CAS UTILISATEUR (2026-12-08) : le caissier ouvrait la preview,
     *    ce qui RÉSERVAIT un numéro définitif. S'il fermait la preview sans
     *    valider, ce numéro était perdu → trou dans la séquence.
     *    Mesuré sur la base live : 4 trous sur 65 numéros (6,2 %) pour
     *    61 factures émises.
     *
     *    La correction : la preview demande un APERÇU (non réservé), et le
     *    numéro définitif n'est réservé qu'au moment de la VALIDATION.
     *
     *    La DGI ne contrôle pas la continuité de la séquence : un trou n'a
     *    donc aucune incidence fiscale — mais il rend la numérotation
     *    illisible et fait jumping dans les contrôles.
     */
    public function testUnApercuNeConsommePasDeNumero(): void
    {
        $sequence = new FactureSequence();

        $avant = $this->lireCompteur(self::TEST_YEAR);

        // Trois aperçus successifs (le caissier ouvre/ferme la preview).
        for ($i = 0; $i < 3; $i++) {
            $apercu = $sequence->apercu(self::TEST_YEAR);

            $this->assertMatchesRegularExpression(
                '/^[0-9]{4}\/[0-9]{8}$/',
                $apercu,
                'L\'aperçu doit avoir le bon format. Reçu : ' . $apercu
            );
        }

        $this->assertSame(
            $avant,
            $this->lireCompteur(self::TEST_YEAR),
            'Un aperçu ne doit PAS consommer de numéro : la séquence resterait '
                . 'trouée à chaque preview abandonnée.'
        );
    }

    /**
     * Le scénario complet : N APERCUS + 1 VENTE = 1 numéro consommé,
     * 0 trou.
     */
    public function testDesApercusSuivisDUneVenteNeLaissentAucunTrou(): void
    {
        $sequence = new FactureSequence();

        $avant = $this->lireCompteur(self::TEST_YEAR);

        // Le caissier ouvre et ferme plusieurs previews sans valider.
        for ($i = 0; $i < 5; $i++) {
            $sequence->apercu(self::TEST_YEAR);
        }

        // Puis il valide : c'est là que le numéro définitif est réservé.
        $reserve = $sequence->reserver(self::TEST_YEAR);

        $this->assertSame(
            $avant + 1,
            $this->lireCompteur(self::TEST_YEAR),
            'Cinq aperçus plus une vente doivent consommer UN SEUL numéro.'
        );

        // Et la facture enregistrée comble exactement ce numéro.
        $this->insererVente($reserve);

        $st = self::$pdo->prepare(
            'SELECT COUNT(*) FROM ventes WHERE numero_facture REGEXP ?'
        );
        $st->execute(['^' . self::TEST_YEAR . '/[0-9]+$']);

        $this->assertSame(
            1,
            (int)$st->fetchColumn(),
            'Une facture doit avoir été enregistrée.'
        );
    }

    /**
     * Lit le compteur d'une année (0 si la ligne n'existe pas).
     */
    private function lireCompteur(string $annee): int
    {
        $st = self::$pdo->prepare('SELECT derniere_seq FROM facture_sequences WHERE annee = ?');
        $st->execute([(int)$annee]);
        $row = $st->fetch();

        return $row ? (int)$row['derniere_seq'] : 0;
    }

    /**
     * Insère une vente de fixture (numéro arbitraire) et programme son
     * nettoyage.
     */
    private function insererVente(string $numero): void
    {
        self::$pdo->prepare(
            'INSERT INTO ventes (numero_facture, sous_total_ht, tva, total, date)
             VALUES (?, 100.00, 16.00, 116.00, NOW())'
        )->execute([$numero]);

        $this->fixtureNumeros[] = $numero;
    }
}
