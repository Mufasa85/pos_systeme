<?php

namespace Tests\Integration;

use App\Core\Database;
use App\Models\Shop;
use App\Services\DgiTokenResolver;
use PHPUnit\Framework\TestCase;

/**
 * Résolution de l'émetteur DGI (cf. docs/PLAN_RESOLUTION_EMETTEUR_DGI.md).
 *
 * Le test fabrique ses propres boutiques et sa propre société (créées puis
 * supprimées en `tearDown`) : il ne dépend d'aucune donnée existante et
 * n'altère pas la base réelle.
 *
 * La matrice couverte :
 *   - R1 : le super_admin émet au nom de la société ;
 *   - R2 : sans token société, repli sur le premier shop ;
 *   - R3 : un caissier utilise SA boutique (jamais celle d'un autre) ;
 *   - R4 : la relecture d'une facture utilise l'émetteur de la vente ;
 *   - la collision `company_info.isf` == `shops.isf` (boutique 1).
 */
class DgiTokenResolverTest extends TestCase
{
    private static $pdo;

    /** @var array<int, int> */
    private array $shopIds = [];

    private bool $companyExisted = false;
    private array $companyBackup = [];

    private array $sessionBackup = [];

    public static function setUpBeforeClass(): void
    {
        self::$pdo = Database::getInstance()->getConnection();
    }

    protected function setUp(): void
    {
        $this->sessionBackup = $_SESSION ?? [];

        // Société de test AUTONOME : la table `company_info` peut contenir
        // les données réelles (id = 1). On la sauvegarde et on la restaure.
        //
        // ⚠️ `company_info` est une ligne PARTAGÉE (id = 1) : d'autres tests
        // (DgiReportControllerTest, ReportNifTest) la modifient aussi. On
        // travaille donc sur une copie et on restaure à l'identique, sans
        // dépendre de l'état laissé par les autres.
        $row = self::$pdo->query('SELECT * FROM company_info WHERE id = 1')->fetch(\PDO::FETCH_ASSOC);
        $this->companyExisted = is_array($row);
        $this->companyBackup = is_array($row) ? $row : [];

        self::$pdo->prepare('DELETE FROM company_info WHERE id = 1')->execute();

        self::$pdo->exec(
            "INSERT INTO company_info (id, name, address, phone, email, ice, rccm, isf, nid, pdv, token, port)
             VALUES (1, 'Societe Test', 'Adresse Test', '0810000000', 'test@test.cd', 'ICE_COMPANY', 'RCCM_COMPANY', 'ISF_COMPANY', 'NID_COMPANY', 'PDV_COMPANY', 'TOKEN_COMPANY', '')"
        );
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->sessionBackup;

        foreach ($this->shopIds as $shopId) {
            self::$pdo->prepare('DELETE FROM shops WHERE id = ?')->execute([$shopId]);
        }
        $this->shopIds = [];

        self::$pdo->prepare('DELETE FROM company_info WHERE id = 1')->execute();

        if ($this->companyExisted) {
            $columns = array_keys($this->companyBackup);
            $placeholders = array_map(static fn (string $c): string => ':' . $c, $columns);
            $sql = 'INSERT INTO company_info (' . implode(', ', $columns) . ') VALUES (' . implode(', ', $placeholders) . ')';
            self::$pdo->prepare($sql)->execute($this->companyBackup);
        }
    }

    // ── Fabriques ──────────────────────────────────────────────────────

    private function creerBoutique(string $suffixe, string $isf, string $token, bool $actif = true): int
    {
        $code = 'DGI_' . strtoupper(bin2hex(random_bytes(3))) . $suffixe;

        $shopId = (int)(new Shop())->create([
            'nom'             => 'Boutique DGI ' . $suffixe,
            'code'            => substr($code, 0, 20),
            'isf'             => $isf,
            'token'           => $token,
            'actif'           => $actif ? 1 : 0,
            'homologation'    => 1,
            'ice'             => 'ICE_' . $suffixe,
            'rccm'            => 'RCCM_' . $suffixe,
            'pdv'             => 'PDV_' . $suffixe,
            'nid'             => 'NID_' . $suffixe,
        ]);

        $this->shopIds[] = $shopId;

        return $shopId;
    }

    private function resolver(): DgiTokenResolver
    {
        return new DgiTokenResolver();
    }

    // ── R1 : le super_admin émet au nom de la société ─────────────────

    public function testLeSuperAdminSansBoutiqueEmetAvecLeTokenDeLaSociete(): void
    {
        $emitter = $this->resolver()->resolveEmitter(null, null, true);

        $this->assertSame(DgiTokenResolver::SOURCE_COMPANY, $emitter['source']);
        $this->assertSame('TOKEN_COMPANY', $emitter['token']);
        $this->assertSame('ISF_COMPANY', $emitter['isf']);
    }

    public function testLeSuperAdminRattacheAUneBoutiqueEmetMalgreToutAvecLaSociete(): void
    {
        $shopId = $this->creerBoutique('A', 'ISF_SHOP_A', 'TOKEN_SHOP_A');

        // ⚠️ C'est le cas réel en base : le super_admin a `shop_id = 1`.
        // Avant le correctif, il émettait avec le token de SA boutique.
        $emitter = $this->resolver()->resolveEmitter($shopId, null, true);

        $this->assertSame(
            DgiTokenResolver::SOURCE_COMPANY,
            $emitter['source'],
            'Le super_admin doit émettre au nom de la société.'
        );
        $this->assertSame('TOKEN_COMPANY', $emitter['token']);
    }

    // ── R2 : repli sur le premier shop ────────────────────────────────

    public function testSansTokenSocieteLeSuperAdminRetombeSurLePremierShop(): void
    {
        self::$pdo->prepare('UPDATE company_info SET token = ? WHERE id = 1')->execute(['']);

        $firstId = $this->creerBoutique('FIRST', 'ISF_FIRST', 'TOKEN_FIRST');
        $this->creerBoutique('SECOND', 'ISF_SECOND', 'TOKEN_SECOND');

        $emitter = $this->resolver()->resolveEmitter(null, null, true);

        $this->assertSame(DgiTokenResolver::SOURCE_SHOP, $emitter['source']);
        $this->assertSame($firstId, (int)$emitter['shop']['id']);
        $this->assertSame('TOKEN_FIRST', $emitter['token']);
    }

    public function testUnShopDesactiveNEstPasEluCommeRepli(): void
    {
        self::$pdo->prepare('UPDATE company_info SET token = ? WHERE id = 1')->execute(['']);

        // La boutique inactive porte le plus petit id : elle ne doit pas
        // être retenue comme émetteur.
        $this->creerBoutique('INACTIVE', 'ISF_INACTIVE', 'TOKEN_INACTIVE', false);
        $activeId = $this->creerBoutique('ACTIVE', 'ISF_ACTIVE', 'TOKEN_ACTIVE');

        $emitter = $this->resolver()->resolveEmitter(null, null, true);

        $this->assertSame($activeId, (int)$emitter['shop']['id']);
        $this->assertSame('TOKEN_ACTIVE', $emitter['token']);
    }

    // ── R3 : le caissier utilise SA boutique ──────────────────────────

    public function testUnCaissierUtiliseLeTokenDeSaBoutique(): void
    {
        $shopId = $this->creerBoutique('A', 'ISF_SHOP_A', 'TOKEN_SHOP_A');
        $this->creerBoutique('B', 'ISF_SHOP_B', 'TOKEN_SHOP_B');

        $emitter = $this->resolver()->resolveEmitter($shopId, null, false);

        $this->assertSame(DgiTokenResolver::SOURCE_SHOP, $emitter['source']);
        $this->assertSame('TOKEN_SHOP_A', $emitter['token']);
        $this->assertSame('ISF_SHOP_A', $emitter['isf']);
    }

    public function testUnCaissierSansTokenDansSaBoutiqueNAHeritagePasDeCeluiDelaSociete(): void
    {
        $shopId = $this->creerBoutique('A', 'ISF_SHOP_A', '');

        $emitter = $this->resolver()->resolveEmitter($shopId, null, false);

        $this->assertSame(DgiTokenResolver::SOURCE_SHOP, $emitter['source']);
        $this->assertSame(
            '',
            $emitter['token'],
            'Un caissier sans token doit obtenir un token VIDE (garde 500 inchangé), pas celui de la société.'
        );
    }

    public function testUnCaissierNePeutPasFaireEmettreAuNomDUneAutreBoutique(): void
    {
        $shopId = $this->creerBoutique('A', 'ISF_SHOP_A', 'TOKEN_SHOP_A');
        $this->creerBoutique('B', 'ISF_SHOP_B', 'TOKEN_SHOP_B');

        // Le client envoie l'ISF de la boutique B : un caissier de A ne doit
        // PAS faire émettre B.
        $emitter = $this->resolver()->resolveEmitter($shopId, 'ISF_SHOP_B', false);

        $this->assertSame('TOKEN_SHOP_A', $emitter['token']);
        $this->assertSame('ISF_SHOP_A', $emitter['isf']);
    }

    // ── Collision `company_info.isf` == `shops.isf` (boutique 1) ─────

    public function testLaCollisionDeIsfNeRemplacePasLeTokenDuCaissier(): void
    {
        // Cas réel en base : la société et la boutique 1 portent le MÊME ISF.
        self::$pdo->prepare('UPDATE company_info SET isf = ? WHERE id = 1')->execute(['ISF_SHARED']);

        $shopId = $this->creerBoutique('SHARED', 'ISF_SHARED', 'TOKEN_SHOP_SHARED');

        // Le caissier de la boutique partagée garde SON token.
        $emitter = $this->resolver()->resolveEmitter($shopId, null, false);
        $this->assertSame('TOKEN_SHOP_SHARED', $emitter['token']);

        // Le super_admin, lui, émet au nom de la société.
        $emitter = $this->resolver()->resolveEmitter($shopId, null, true);
        $this->assertSame('TOKEN_COMPANY', $emitter['token']);
    }

    public function testLeSuperAdminDemandantLEIsfDeLaSocieteEmetAvecLaSociete(): void
    {
        self::$pdo->prepare('UPDATE company_info SET isf = ? WHERE id = 1')->execute(['ISF_SHARED']);
        $this->creerBoutique('SHARED', 'ISF_SHARED', 'TOKEN_SHOP_SHARED');

        $emitter = $this->resolver()->resolveEmitter(null, 'ISF_SHARED', true);

        $this->assertSame(DgiTokenResolver::SOURCE_COMPANY, $emitter['source']);
        $this->assertSame('TOKEN_COMPANY', $emitter['token']);
    }

    // ── ISF demandé : super_admin vs caissier ─────────────────────────

    public function testLeSuperAdminPeutDemanderLaBoutiqueDUneAutreFacture(): void
    {
        $this->creerBoutique('B', 'ISF_SHOP_B', 'TOKEN_SHOP_B');

        $emitter = $this->resolver()->resolveEmitter(null, 'ISF_SHOP_B', true);

        $this->assertSame(DgiTokenResolver::SOURCE_SHOP, $emitter['source']);
        $this->assertSame('TOKEN_SHOP_B', $emitter['token']);
    }

    public function testUnIsfInconnuRetombeSurLaSocietePourLeSuperAdmin(): void
    {
        $emitter = $this->resolver()->resolveEmitter(null, 'ISF_INCONNU', true);

        $this->assertSame(DgiTokenResolver::SOURCE_COMPANY, $emitter['source']);
        $this->assertSame('TOKEN_COMPANY', $emitter['token']);
    }

    // ── R4 : la relecture utilise l'émetteur de la facture ────────────

    public function testLaRelectureUtiliseLEmetteurDeLaFacture(): void
    {
        $shopB = $this->creerBoutique('B', 'ISF_SHOP_B', 'TOKEN_SHOP_B');

        // Un super_admin relit la facture de B : c'est le token de B qui
        // est utilisé (R4), pas celui de la société.
        $emitter = $this->resolver()->resolveEmitterByIsf('ISF_SHOP_B');

        $this->assertSame(DgiTokenResolver::SOURCE_SHOP, $emitter['source']);
        $this->assertSame('TOKEN_SHOP_B', $emitter['token']);

        // Sans l'ISF de la boutique, on retombe sur la boutique émettrice
        // de la vente.
        $emitter = $this->resolver()->resolveEmitterByIsf('ISF_INCONNU', $shopB);
        $this->assertSame('TOKEN_SHOP_B', $emitter['token']);
    }

    public function testLaRelectureRetombeSurLeTokenDeLaSocieteEnDernierRecours(): void
    {
        // Comportement historique conservé : la cascade de relecture se
        // terminait sur `company_info.token` (le provider n'est pas
        // discriminé par le token, cf. §1.6 du plan).
        $emitter = $this->resolver()->resolveEmitterByIsf('ISF_INCONNU');

        $this->assertSame(DgiTokenResolver::SOURCE_COMPANY, $emitter['source']);
        $this->assertSame('TOKEN_COMPANY', $emitter['token']);
    }

    public function testLaRelectureEchoueSansAucunTokenDisponible(): void
    {
        self::$pdo->prepare('UPDATE company_info SET token = ? WHERE id = 1')->execute(['']);

        $emitter = $this->resolver()->resolveEmitterByIsf('ISF_INCONNU');

        $this->assertNull($emitter['source']);
        $this->assertSame('', $emitter['token']);
    }

    // ── Affichage (identité) ──────────────────────────────────────────

    public function testLeSuperAdminAfficheLaSociete(): void
    {
        $shopId = $this->creerBoutique('A', 'ISF_SHOP_A', 'TOKEN_SHOP_A');

        $emitter = $this->resolver()->resolveIdentityEmitter($shopId, true);

        $this->assertSame(DgiTokenResolver::SOURCE_COMPANY, $emitter['source']);
        $this->assertSame('ISF_COMPANY', $emitter['isf']);
    }

    public function testUnCaissierAfficheSaBoutique(): void
    {
        $shopId = $this->creerBoutique('A', 'ISF_SHOP_A', 'TOKEN_SHOP_A');

        $emitter = $this->resolver()->resolveIdentityEmitter($shopId, false);

        $this->assertSame(DgiTokenResolver::SOURCE_SHOP, $emitter['source']);
        $this->assertSame('ISF_SHOP_A', $emitter['isf']);
    }

    public function testLePayloadEmetteurNeContientJamaisLeToken(): void
    {
        $shopId = $this->creerBoutique('A', 'ISF_SHOP_A', 'TOKEN_SHOP_A');

        $emitter = $this->resolver()->resolveIdentityEmitter($shopId, true);
        $payload = $this->resolver()->buildEmitterPayload($emitter);

        $this->assertIsArray($payload);
        $this->assertSame(DgiTokenResolver::SOURCE_COMPANY, $payload['source']);
        $this->assertArrayNotHasKey('token', $payload, 'Le token DGI ne doit jamais être exposé au client.');
        $this->assertStringNotContainsString(
            'TOKEN_COMPANY',
            json_encode($payload),
            'Le token DGI ne doit jamais apparaître dans le payload.'
        );
    }

    /**
     * L'homologation DGI décide de l'assujétissement à la TVA : côté POS web,
     * `isShopAssujeti()` verrouille le type de facture sur « FV » quand elle
     * est fausse, et le modal « Informations Facture » affiche alors
     * « Ce magasin n'est pas assujéti à la TVA ».
     *
     * Un super_admin (source 'company') doit donc conserver l'homologation
     * de sa boutique — sinon ce message apparaît à tort.
     */
    public function testLEmetteurSocieteConserveLEHomologationDeLaBoutiqueDeSession(): void
    {
        $shopId = $this->creerBoutique('A', 'ISF_SHOP_A', 'TOKEN_SHOP_A');

        $emitter = $this->resolver()->resolveIdentityEmitter($shopId, true);

        $this->assertSame(DgiTokenResolver::SOURCE_COMPANY, $emitter['source']);
        $this->assertTrue(
            $emitter['homologation'],
            'Un super_admin doit conserver l\'homologation de sa boutique (assujétissement TVA).'
        );
    }

    public function testLEmetteurBoutiqueConserveSonHomologation(): void
    {
        $shopId = $this->creerBoutique('A', 'ISF_SHOP_A', 'TOKEN_SHOP_A');

        $emitter = $this->resolver()->resolveIdentityEmitter($shopId, false);

        $this->assertSame(DgiTokenResolver::SOURCE_SHOP, $emitter['source']);
        $this->assertTrue($emitter['homologation']);
    }

    // ── Cas limites ────────────────────────────────────────────────────

    public function testUneBoutiqueInexistanteNeDonneAucunToken(): void
    {
        $emitter = $this->resolver()->resolveEmitter(99999999, null, false);

        $this->assertNull($emitter['source']);
        $this->assertSame('', $emitter['token']);
    }

    public function testUneBoutiqueDesactiveeNeTransmetPasSonToken(): void
    {
        $shopId = $this->creerBoutique('OFF', 'ISF_OFF', 'TOKEN_OFF', false);

        $emitter = $this->resolver()->resolveEmitter($shopId, null, false);

        $this->assertSame(
            '',
            $emitter['token'],
            'Une boutique désactivée ne doit pas pouvoir émettre.'
        );
    }
}
