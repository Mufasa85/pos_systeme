<?php

namespace Tests\Unit;

use App\Services\TauxChangeService;
use PHPUnit\Framework\TestCase;

/**
 * Resolution du taux de change effectif.
 *
 * `TauxChangeService::resolve()` est PUR (aucune lecture BDD, aucun appel
 * reseau) : ces tests verifient la regle sans base de donnees.
 *
 * Les cas testes sont ceux dont l'ERREUR se verrait sur un ticket :
 *   - un taux house qui s'affiche sur une facture (interdit : le taux n'est
 *     pas officiel, il ne figure pas sur un document fiscal) ;
 *   - un taux house inexploitable qui doit retomber sur le taux officiel ;
 *   - une source inconnue qui doit retomber sur `dgi` (fail-safe) ;
 *   - le flag `rate_changed` qui previent l'API distante.
 */
class TauxChangeServiceTest extends TestCase
{
    private TauxChangeService $service;

    protected function setUp(): void
    {
        $this->service = new TauxChangeService();
    }

    // ── Source officielle (dgi) ───────────────────────────────────

    public function testSourceDgiUtiliseLeTauxOfficiel(): void
    {
        $r = $this->service->resolve(['dgi', null], 2251.25);

        $this->assertSame('dgi', $r['source']);
        $this->assertSame(2251.25, $r['rate']);
        $this->assertTrue($r['show_on_invoice'], 'le taux officiel figure sur la facture');
        $this->assertFalse($r['rate_changed'], 'le taux officiel ne signale aucun changement');
    }

    public function testSourceDgiIgnoreLeTauxHouseSaisi(): void
    {
        // Le taux house est conserve en base (pour repasser en mode super_admin
        // plus tard), mais il ne doit PAS s'appliquer en mode dgi.
        $r = $this->service->resolve(['dgi', '2300'], 2251.25);

        $this->assertSame(2251.25, $r['rate']);
        $this->assertTrue($r['show_on_invoice']);
    }

    public function testSourceInconnueRetombeSurDgi(): void
    {
        // Fail-safe : une configuration corrompue ne doit jamais sortir un
        // taux house non voulu sur les documents.
        $r = $this->service->resolve(['n_importe_quoi', '2300'], 2251.25);

        $this->assertSame('dgi', $r['source']);
        $this->assertSame(2251.25, $r['rate']);
        $this->assertTrue($r['show_on_invoice']);
    }

    public function testSourceVideRetombeSurDgi(): void
    {
        $r = $this->service->resolve(['', null], 2251.25);

        $this->assertSame('dgi', $r['source']);
        $this->assertTrue($r['show_on_invoice']);
    }

    public function testTauxOfficielIndisponibleRetombeSurZero(): void
    {
        // API OSAT hors service : le taux vaut 0, PAS de division par zero
        // cote affichage (le garde-fou `rate > 0` est cote front).
        $r = $this->service->resolve(['dgi', null], null);

        $this->assertSame(0.0, $r['rate']);
        $this->assertTrue($r['show_on_invoice']);
    }

    // ── Source super_admin ─────────────────────────────────────────

    public function testSourceSuperAdminUtiliseLeTauxHouse(): void
    {
        $r = $this->service->resolve(['super_admin', '2300'], 2251.25);

        $this->assertSame('super_admin', $r['source']);
        $this->assertSame(2300.0, $r['rate']);
        $this->assertTrue($r['rate_changed'], 'le flag previent l API distante');
    }

    public function testSourceSuperAdminMasqueLeTauxSurLaFacture(): void
    {
        $r = $this->service->resolve(['super_admin', '2300'], 2251.25);

        $this->assertFalse(
            $r['show_on_invoice'],
            'un taux non officiel ne doit pas figurer sur un document de facturation'
        );
    }

    public function testSourceSuperAdminIgnoreLeTauxOfficiel(): void
    {
        // Le taux officiel est disponible mais le super_admin a choisi son
        // taux : c'est SA valeur qui s'applique.
        $r = $this->service->resolve(['super_admin', '2300'], 2251.25);

        $this->assertNotSame(2251.25, $r['rate']);
    }

    public function testSourceSuperAdminSansTauxRetombeSurLeTauxOfficiel(): void
    {
        // Mode actif SANS taux : on ne veut pas un ticket sans taux ni un
        // taux arbitraire : on revient au taux officiel.
        $r = $this->service->resolve(['super_admin', null], 2251.25);

        $this->assertSame('dgi', $r['source']);
        $this->assertSame(2251.25, $r['rate']);
        $this->assertTrue($r['show_on_invoice']);
    }

    public function testSourceSuperAdminAvecTauxHorsBornesRetombeSurLeTauxOfficiel(): void
    {
        // Un taux de 0 provoquerait une division par zero ; un taux de 50
        // est absurde. Dans les deux cas : repli sur l'officiel.
        foreach (['0', '-100', '50', '999999'] as $rate) {
            $r = $this->service->resolve(['super_admin', $rate], 2251.25);

            $this->assertSame('dgi', $r['source'], "taux {$rate} : repli attendu");
            $this->assertSame(2251.25, $r['rate']);
            $this->assertTrue($r['show_on_invoice']);
        }
    }

    // ── Garde-fou de saisie ─────────────────────────────────────────

    public function testBornesDeSaisie(): void
    {
        $this->assertTrue($this->service->isRateUsable(1000.0), 'la borne basse est acceptee');
        $this->assertTrue($this->service->isRateUsable(10000.0), 'la borne haute est acceptee');
        $this->assertTrue($this->service->isRateUsable(2251.25));

        $this->assertFalse($this->service->isRateUsable(999.99), 'sous la borne basse');
        $this->assertFalse($this->service->isRateUsable(10000.01), 'au-dessus de la borne haute');
        $this->assertFalse($this->service->isRateUsable(0.0));
        $this->assertFalse($this->service->isRateUsable(-2251.25));
        $this->assertFalse($this->service->isRateUsable(null));
    }

    // ── Le taux ne touche aucun montant ────────────────────────────

    public function testLeTauxNeModifiePasLesMontants(): void
    {
        // Le service ne renvoie QUE des informations de taux : aucun montant
        // en francs. C'est la garantie que la TVA / le TTC restent ceux de
        // la DGI (cf. DgiAmountsService).
        $r = $this->service->resolve(['super_admin', '2300'], 2251.25);

        $this->assertSame(
            ['rate', 'source', 'show_on_invoice', 'rate_changed', 'date', 'label'],
            array_keys($r),
            'le service ne doit produire aucune cle de montant'
        );
    }
}
