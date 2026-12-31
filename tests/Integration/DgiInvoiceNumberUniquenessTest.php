<?php

namespace Tests\Integration;

use App\Models\FactureSequence;
use PHPUnit\Framework\TestCase;

/**
 * UNICITE DE LA CLE DGI (`dgi_invoice_number`)
 *
 * LE BUG QUE CE TEST GARDE
 * -----------------------
 * La cle DGI est la cle que l'AUTORITE FISCALE a memorisee. Deux ventes
 * qui la portent sont introuvables l'une de l'autre cote autorite (cf.
 * `DgiSyncService::findSaleByDgiKey`), et l'index UNIQUE
 * `uk_ventes_dgi_invoice_number` la refuse (erreur 1062).
 *
 * Trois defauts combines permettaient d'ecrire une telle collision :
 *
 *   1. `numeroExiste()` ne testait QUE `numero_facture` ;
 *   2. `maxSequenceFacture()` calculait le plancher du compteur sur
 *      `numero_facture` SEULE : une cle DGI deja declaree pouvait etre
 *      REATTRIBUEE (interdit fiscalement) ;
 *   3. `resoudreNumeroFacture()` ecrivait la cle DGI dans le cas « mal
 *      formee » sans aucun controle d'unicite.
 *
 * Consequence mesuree : la migration `2026_12_08_facture_sequences.sql`
 * echouait sur une base reelle avec
 * `#1062 - Duplicata du champ '2026/000036'`.
 *
 * Ces tests sont sur la base de TEST (`pos_systeme_test`) : ils y inserent
 * des ventes de fixture et les suppriment en fin de test.
 */
class DgiInvoiceNumberUniquenessTest extends TestCase
{
    private static $pdo;

    /** Annee de test : hors de portee des factures reelles. */
    private const TEST_YEAR = '2096';

    /** Numeros de fixture inseres (nettoyes en fin de test). */
    private array $fixtureNumeros = [];

    public static function setUpBeforeClass(): void
    {
        self::$pdo = \App\Core\Database::getInstance()->getConnection();
    }

    protected function setUp(): void
    {
        $this->fixtureNumeros = [];
        $this->nettoyer();
    }

    protected function tearDown(): void
    {
        foreach ($this->fixtureNumeros as $numero) {
            self::$pdo->prepare('DELETE FROM ventes WHERE numero_facture = ?')
                ->execute([$numero]);
        }
        $this->fixtureNumeros = [];

        $this->nettoyer();
    }

    /**
     * Nettoie l'annee de test : la ligne de compteur ET les fixtures.
     *
     * On ne touche JAMAIS aux donnees reelles : l'annee 2096 est hors de
     * portee des factures emises.
     */
    private function nettoyer(): void
    {
        self::$pdo->prepare('DELETE FROM ventes WHERE numero_facture REGEXP ?')
            ->execute(['^' . self::TEST_YEAR . '/[0-9]+$']);

        self::$pdo->prepare('DELETE FROM ventes WHERE dgi_invoice_number REGEXP ?')
            ->execute(['^' . self::TEST_YEAR . '/[0-9]+$']);

        self::$pdo->prepare('DELETE FROM facture_sequences WHERE annee = ?')
            ->execute([(int)self::TEST_YEAR]);
    }

    /**
     * Insere une vente de fixture (numero arbitraire, cle DGI optionnelle)
     * et programme son nettoyage.
     */
    private function insererVente(string $numero, ?string $cleDgi = null): void
    {
        self::$pdo->prepare(
            'INSERT INTO ventes (numero_facture, dgi_invoice_number, sous_total_ht, tva, total, date)
             VALUES (?, ?, 100.00, 16.00, 116.00, NOW())'
        )->execute([$numero, $cleDgi]);

        $this->fixtureNumeros[] = $numero;
    }

    private function sequence(): FactureSequence
    {
        return new FactureSequence();
    }

    // ── Tests ────────────────────────────────────────────────────────────

    /**
     * La cle DGI deja portee par une vente est detectee, meme quand elle
     * est DIFFERENTE du numero de facture de cette vente (divergence).
     *
     * C'est LE test central : avant la correction, `numeroExiste()`
     * repondait `false` dans ce cas, et le doublon passait.
     */
    public function testLaCleDgiDejaPorteeEstDetecte(): void
    {
        // La vente porte la cle DGI '2096/000042' mais un AUTRE numero de
        // facture : c'est la divergence historique qui causait le doublon.
        $this->insererVente('2096/000099', '2096/000042');

        $this->assertTrue(
            $this->sequence()->cleDgiExiste('2096/000042'),
            'Une cle DGI portee par une vente doit etre detectee, meme si '
                . 'elle differe du numero de facture de cette vente.'
        );
    }

    /**
     * Une cle DGI libre n'est PAS detectee comme collision.
     */
    public function testUneCleDgiLibreNEstPasCollision(): void
    {
        $this->assertFalse(
            $this->sequence()->cleDgiExiste('2096/000042'),
            'Une cle DGI libre ne doit pas etre signalee comme collision.'
        );

        $this->assertFalse(
            $this->sequence()->cleDgiExiste(null),
            'Une cle DGI vide ne doit jamais etre une collision.'
        );
    }

    /**
     * Le plancher du compteur tient compte de la cle DGI.
     *
     * Une cle DGI deja declaree ne doit JAMAIS etre reattribuee : le
     * compteur doit repartir AU-DESSUS d'elle.
     */
    public function testLePlancherDuCompteurTientCompteDeLaCleDgi(): void
    {
        // La cle DGI '2096/000042' est declaree, mais le numero de facture
        // de la vente est '2096/000099' : le plancher doit Nonetheless
        // prendre le plus haut des deux.
        $this->insererVente('2096/000099', '2096/000042');

        $plancher = $this->sequence()->maxSequenceFacture(self::TEST_YEAR);

        $this->assertSame(
            99,
            $plancher,
            'Le plancher doit retenir le max du numero de facture ET de la cle DGI.'
        );
    }

    /**
     * La cle DGI declaree ne peut PAS etre reattribuee par le compteur.
     *
     * C'est la garantie fiscale : un numero deja declare a l'autorite ne
     * peut pas etre reemis.
     */
    public function testUneCleDgiDejaDeclareeNEstJamaisReattribuee(): void
    {
        $this->insererVente('2096/000099', '2096/000042');

        $numero = $this->sequence()->reserver(self::TEST_YEAR);

        $this->assertNotSame(
            '2096/000042',
            $numero,
            'Une cle DGI deja declaree ne doit JAMAIS etre reattribuee.'
        );
        $this->assertGreaterThan(
            99,
            (int) substr($numero, 5),
            'Le numero attribue doit etre au-dessus du plus haut numero connu.'
        );
    }

    /**
     * Le controleur REFUSE la vente quand la cle DGI est deja portee.
     *
     * Le refus est explicite (409) : un operateur doit trancher, car on ne
     * peut ni changer la cle (la DGI l'a memorisee) ni la reutiliser.
     */
    public function testLeControleurRefuseUneCleDgiDejaPortee(): void
    {
        $this->insererVente('2096/000099', '2096/000042');

        $controleur = new \App\Controllers\SaleController();

        $this->expectException(\App\Exceptions\FactureNumberConflictException::class);

        $reflexion = new \ReflectionMethod($controleur, 'resoudreNumeroFacture');
        $reflexion->setAccessible(true);

        $reflexion->invoke($controleur, [
            'dgi_data' => ['dgi_invoice_number' => '2096/000042'],
        ]);
    }

    /**
     * Une cle DGI MAL FORMEE mais libre est acceptee : le serveur reserve un
     * numero conforme et conserve la cle DGI telle quelle (elle reste
     * trouvable cote autorite).
     */
    public function testUneCleDgiMalFormeeMaisLibreEstAcceptee(): void
    {
        $controleur = new \App\Controllers\SaleController();

        $reflexion = new \ReflectionMethod($controleur, 'resoudreNumeroFacture');
        $reflexion->setAccessible(true);

        // 6 chiffres : le format attendu est 8 chiffres.
        $numero = $reflexion->invoke($controleur, [
            'dgi_data' => ['dgi_invoice_number' => '2096/000042'],
        ]);

        $this->assertMatchesRegularExpression(
            '/^[0-9]{4}\/[0-9]{8}$/',
            $numero,
            'Le numero de facture doit respecter le format AAAA/xxxxxxxx. '
                . 'Reçu : ' . $numero
        );
    }

    /**
     * L'index UNIQUE est bien en place sur les deux tables.
     *
     * C'est la garantie finale : meme si un bug réintroduisait un doublon,
     * la base le refuse (erreur 1062) au lieu de corrompre la numérotation.
     */
    public function testLIndexUniqueEstEnPlace(): void
    {
        foreach ([
            ['ventes', 'uk_ventes_dgi_invoice_number'],
            ['ventes_archive', 'uk_archive_dgi_invoice_number'],
        ] as [$table, $index]) {
            $nb = (int) self::$pdo->query(
                "SELECT COUNT(*) FROM information_schema.statistics
                  WHERE table_schema = DATABASE() AND table_name = '$table'
                    AND index_name = '$index' AND non_unique = 0"
            )->fetchColumn();

            $this->assertGreaterThan(
                0,
                $nb,
                "L'index UNIQUE $index doit exister sur $table."
            );
        }
    }
}
