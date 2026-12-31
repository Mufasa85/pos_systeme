<?php

namespace Tests\Integration;

use App\Controllers\SaleController;
use App\Core\Database;
use PHPUnit\Framework\TestCase;

/**
 * Numérotation des factures : `AAAA/xxxxxxxx` — 8 chiffres TOUJOURS.
 *
 * LE CONTRAT VERROUILLÉ ICI
 * -------------------------
 * 1. Format : `AAAA/` + séquence sur 8 chiffres, TOUJOURS
 *    (`2026/00000195`). Aucune exception : la séquence est complétée à
 *    gauche de zéros, elle ne s'élargit ni ne rétrécit jamais.
 * 2. L'ANNÉE est celle de l'heure courante : le compteur repart de 1 au
 *    1er janvier, sans rien changer dans le code. La première facture de
 *    2027 est donc `2027/00000001`.
 * 3. Le compteur est GLOBAL (toutes boutiques) et porte sur l'ANNÉE DU
 *    NUMÉRO, pas sur la date de la vente.
 * 4. `ventes_archive` est lue en plus de `ventes` : après archivage, le
 *    compteur ne doit PAS repartir de 1 (sinon on réémet un numéro déjà
 *    déclaré à la DGI).
 * 5. Les factures DÉJÀ émises (6 chiffres, avant ce changement) gardent
 *    leur numéro : le compteur reste NUMÉRIQUE, donc `2026/000049` et
 *    `2026/00000050` se suivent sans trou ni collision.
 *
 * Ces tests sont sur la base de TEST (`pos_systeme_test`) : ils y insèrent
 * des ventes de fixture et les suppriment en fin de test.
 */
class InvoiceNumberingTest extends TestCase
{
    private static $pdo;

    /** Numéros de fixture insérés (nettoyés en fin de test). */
    private array $fixtureNumeros = [];

    /**
     * Années utilisées par les tests (hors année courante).
     *
     * ⚠️ Ces années sont des années de TEST : leur ligne de compteur est
     *    supprimée avant et après chaque test, sinon le compteur
     *    (aujourd'hui STATEFUL — c'est tout l'objet de la réservation
     *    atomique) garderait la trace des exécutions précédentes et le
     *    test « le compteur repart à 1 » échouerait au 2e passage.
     */
    private const ANNEES_TEST = [2090, 2091, 2092, 2093, 2094, 2095, 2096, 2097, 2098, 2099];

    public static function setUpBeforeClass(): void
    {
        self::$pdo = Database::getInstance()->getConnection();
    }

    protected function setUp(): void
    {
        $this->fixtureNumeros = [];
        $this->reinitialiserCompteurs();
    }

    protected function tearDown(): void
    {
        foreach ($this->fixtureNumeros as $numero) {
            self::$pdo->prepare('DELETE FROM ventes WHERE numero_facture = ?')->execute([$numero]);
        }
        $this->fixtureNumeros = [];
        $this->reinitialiserCompteurs();
    }

    /**
     * Remet à zéro le compteur des années de test.
     *
     * ⚠️ C'est nécessaire parce que le compteur est désormais une table
     *    PERSISTANTE : c'est ce qui rend l'attribution atomique (le verrou
     *    de ligne est pris sur la ligne de la table). Un test qui lit
     *    « le compteur repart à 1 » doit donc remettre la ligne dans un
     *    état connu — sinon le résultat dépend des exécutions précédentes.
     */
    private function reinitialiserCompteurs(): void
    {
        $in = implode(',', array_fill(0, count(self::ANNEES_TEST), '?'));
        self::$pdo->prepare('DELETE FROM facture_sequences WHERE annee IN (' . $in . ')')
            ->execute(self::ANNEES_TEST);
    }

    /**
     * Insère une vente de fixture (numéro arbitraire) et programme son
     * nettoyage.
     */
    private function insererVente(string $numero, ?string $anneeDate = null): void
    {
        self::$pdo->prepare(
            'INSERT INTO ventes (numero_facture, sous_total_ht, tva, total, date)
             VALUES (?, 100.00, 16.00, 116.00, ?)'
        )->execute([$numero, $anneeDate ?? date('Y-m-d H:i:s')]);

        $this->fixtureNumeros[] = $numero;
    }

    private function controleur(): SaleController
    {
        return new SaleController();
    }

    // ── Tests ────────────────────────────────────────────────────────────

    public function testLeFormatEstAnneeSlashHuitChiffres(): void
    {
        $numero = $this->controleur()->genererNumeroFacture();

        $this->assertMatchesRegularExpression(
            '/^[0-9]{4}\/[0-9]{8}$/',
            $numero,
            'Le numéro doit être AAAA/xxxxxxxx (8 chiffres). Reçu : ' . $numero
        );
    }

    public function testLAnneeEstCelleDeLHoreCourante(): void
    {
        $numero = $this->controleur()->genererNumeroFacture();

        $this->assertStringStartsWith(date('Y') . '/', $numero);
    }

    public function testLeCompteurRepartAUnPourUneNouvelleAnnee(): void
    {
        // Une année 2099 sans aucune facture : le compteur doit repartir à 1,
        // et le numéro est déjà sur 8 chiffres : `2099/00000001`.
        $numero = $this->controleur()->genererNumeroFacture('2099');

        $this->assertSame('2099/00000001', $numero);
    }

    public function testLeCompteurReprendApresLeMaximumDeLAnnee(): void
    {
        $this->insererVente('2098/00000007');

        $numero = $this->controleur()->genererNumeroFacture('2098');

        $this->assertSame('2098/00000008', $numero);
    }

    public function testUnNumeroDejaPrisEstEcarte(): void
    {
        // 00000002 est déjà pris : le générateur doit sauter à 00000003.
        $this->insererVente('2097/00000002');

        $numero = $this->controleur()->genererNumeroFacture('2097');

        $this->assertSame('2097/00000003', $numero);
    }

    public function testLaSequenceResteSurHuitChiffresAuDessusDeMilleMilleVingt(): void
    {
        // 999 999 → la suivante est 1 000 000, mais elle reste sur 8 chiffres :
        // `2096/01000000`.
        $this->insererVente('2096/0999999');

        $numero = $this->controleur()->genererNumeroFacture('2096');

        $this->assertSame('2096/01000000', $numero);
        $this->assertSame(8, strlen(substr($numero, 5)));
    }

    public function testLaSequenceResteSurHuitChiffresAuDessusDeDixMilleMillions(): void
    {
        // 9 999 999 → la suivante est 10 000 000, toujours sur 8 chiffres.
        $this->insererVente('2095/09999999');

        $numero = $this->controleur()->genererNumeroFacture('2095');

        $this->assertSame('2095/10000000', $numero);
        $this->assertSame(8, strlen(substr($numero, 5)));
    }

    public function testLaSequenceNeDepassePasHuitChiffres(): void
    {
        // 99 999 999 → la suivante ferait 9 chiffres : on refuse d'émettre
        // plutôt que de tronquer le numéro.
        $this->insererVente('2094/99999999');

        $this->expectException(\RuntimeException::class);
        $this->controleur()->genererNumeroFacture('2094');
    }

    public function testLesFacturesArchiveesComptentDansLeCompteur(): void
    {
        // Une facture archivée porte le numéro le plus élevé de l'année :
        // le compteur doit repartir APRÈS elle, pas à 1.
        $this->insererVente('2093/00000042');

        // On déplace la fixture vers l'archive (comme le fait
        // scripts/archive_data.php).
        $archive = self::$pdo->prepare(
            'INSERT INTO ventes_archive
                (id, numero_facture, sous_total_ht, tva, total, date)
             SELECT id, numero_facture, sous_total_ht, tva, total, date
               FROM ventes WHERE numero_facture = ?'
        );
        $archive->execute(['2093/00000042']);
        self::$pdo->prepare('DELETE FROM ventes WHERE numero_facture = ?')->execute(['2093/00000042']);

        try {
            $numero = $this->controleur()->genererNumeroFacture('2093');

            $this->assertSame(
                '2093/00000043',
                $numero,
                'Le compteur doit tenir compte des factures ARCHIVEES.'
            );
        } finally {
            self::$pdo->prepare('DELETE FROM ventes_archive WHERE numero_facture = ?')
                ->execute(['2093/00000042']);
        }
    }

    public function testLesFacturesDuneAutreAnneeNeComptentPas(): void
    {
        // Le compteur est annuel : la séquence d'une autre année est
        // ignorée.
        $this->insererVente('2092/00000500');

        $numero = $this->controleur()->genererNumeroFacture('2091');

        $this->assertSame('2091/00000001', $numero);
    }

    public function testLesFacturesAnciennesSurSixChiffresRestentComptees(): void
    {
        // Les factures émises AVANT ce changement sont sur 6 chiffres et
        // gardent leur numéro (déclaré à la DGI). Le compteur reste
        // numérique : `2090/000049` (6 chiffres) est suivi de
        // `2090/00000050` (8 chiffres), sans trou ni collision.
        $this->insererVente('2090/000049');

        $numero = $this->controleur()->genererNumeroFacture('2090');

        $this->assertSame('2090/00000050', $numero);
    }

    public function testUneAnneeInvalideEstRefusee(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->controleur()->genererNumeroFacture('20x6');
    }

    public function testLeNumeroGenereEstUtilisablePourUneVente(): void
    {
        // Parcours réel : le numéro attribué doit pouvoir être enregistré
        // sans violer l'UNIQUE sur `ventes.numero_facture`.
        $numero = $this->controleur()->genererNumeroFacture('2090');

        $this->insererVente($numero);

        $existe = self::$pdo->prepare('SELECT id FROM ventes WHERE numero_facture = ?');
        $existe->execute([$numero]);

        $this->assertNotFalse($existe->fetchColumn());
    }
}
