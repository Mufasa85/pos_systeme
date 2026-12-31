<?php

namespace Tests\Unit;

use App\Services\FideliteService;
use PHPUnit\Framework\TestCase;

/**
 * Calculs du systeme de fidelite.
 *
 * Reference : docs/FIDELITE_CALCULS.md
 *
 * `FideliteService` est PUR (aucun acces BDD) : ces tests verifient les
 * regles metier sans base de donnees.
 *
 * Les cas testes sont ceux dont l'ERREUR coûterait de l'argent :
 *   - l'arrondi vers le bas du gain (un `round()` donnerait au client plus
 *     que la boutique n'a gagne) ;
 *   - le signe du gain sur un avoir ;
 *   - le `floor` du plafond (un `round()` depasserait le plafond) ;
 *   - la conversion en points du plafond (diviser par le SEUIL de gain au
 *     lieu de la VALEUR du point donnerait un resultat 10 fois trop petit) ;
 *   - la borne C (la remise ne peut pas depasser le HT).
 */
class FideliteServiceTest extends TestCase
{
    private FideliteService $service;

    protected function setUp(): void
    {
        $this->service = new FideliteService();
    }

    // ── Le gain ───────────────────────────────────────────────────────────

    /**
     * Le gain de base : 1 point pour 1 000 Fc HT.
     */
    public function testGainDixPourMille(): void
    {
        $this->assertSame(1, $this->service->pointsGagnes(1000.0));
        $this->assertSame(76, $this->service->pointsGagnes(76000.0));
        $this->assertSame(0, $this->service->pointsGagnes(999.0));
    }

    /**
     * Le gain est arrondi VERS LE BAS, jamais au plus proche.
     *
     * C'est LA regle critique : avec `round()`, un panier de 1 500 Fc
     * donnerait 2 points (20 Fc de remise = 1,33 %) au lieu de 1 point
     * (10 Fc = 0,67 %). Le taux de retour effectif depasserait alors le
     * taux nominal annonce.
     */
    public function testGainArrondiVersLeBas(): void
    {
        $this->assertSame(1, $this->service->pointsGagnes(1500.0));
        $this->assertSame(1, $this->service->pointsGagnes(1999.0));
        $this->assertSame(2, $this->service->pointsGagnes(2000.0));
        $this->assertSame(76, $this->service->pointsGagnes(76999.0));
        $this->assertSame(77, $this->service->pointsGagnes(77000.0));
    }

    /**
     * Un seuil invalide ne doit pas provoquer de division par zero.
     */
    public function testGainSeuilInvalide(): void
    {
        $this->assertSame(0, $this->service->pointsGagnes(76000.0, 0));
        $this->assertSame(0, $this->service->pointsGagnes(76000.0, -100));
    }

    /**
     * Sur un avoir, le gain est NEGATIF : le client ne garde pas les points
     * d'un achat qu'on lui a rembourse.
     */
    public function testGainNegatifSurAvoir(): void
    {
        $this->assertSame(-76, $this->service->pointsGagnes(76000.0, 1000, true));
        $this->assertSame(-1, $this->service->pointsGagnes(1500.0, 1000, true));
    }

    /**
     * Le `floor()` sur une valeur negative decale d'un point : on doit
     * calculer sur la valeur absolue puis appliquer le signe.
     *
     * Sans `abs()`, `floor(-76999/1000)` = -77 alors que le client n'a perdu
     * que 76 points de valeur.
     */
    public function testGainAvoirPasDeDecalage(): void
    {
        $this->assertSame(-76, $this->service->pointsGagnes(-76999.0, 1000, true));
        $this->assertSame(-76, $this->service->pointsGagnes(-76000.0, 1000, true));
        $this->assertSame(-1, $this->service->pointsGagnes(-1500.0, 1000, true));
    }

    /**
     * La detection du type d'avoir (FA/EA).
     */
    public function testDetectionAvoir(): void
    {
        $this->assertTrue($this->service->estAvoir('FA'));
        $this->assertTrue($this->service->estAvoir('EA'));
        $this->assertTrue($this->service->estAvoir('fa'));
        $this->assertFalse($this->service->estAvoir('FV'));
        $this->assertFalse($this->service->estAvoir(null));
        $this->assertFalse($this->service->estAvoir('HB'));
    }

    // ── La valeur du point ────────────────────────────────────────────────

    public function testValeurPoints(): void
    {
        $this->assertSame(10.0, $this->service->valeurPoints(1));
        $this->assertSame(1000.0, $this->service->valeurPoints(100));
        $this->assertSame(7600.0, $this->service->valeurPoints(760));
        $this->assertSame(0.0, $this->service->valeurPoints(0));
        $this->assertSame(0.0, $this->service->valeurPoints(-10));
    }

    // ── Le plafond ────────────────────────────────────────────────────────

    /**
     * Le plafond de 10 % du HT limite les points utilisables.
     */
    public function testPlafondDixPourCentDuHt(): void
    {
        // 10 % de 76 000 = 7 600 Fc = 760 points
        $this->assertSame(760, $this->service->pointsMaxUtilisables(1200, 76000.0));
        // 10 % de 30 000 = 3 000 Fc = 300 points
        $this->assertSame(300, $this->service->pointsMaxUtilisables(500000, 30000.0));
        // 10 % de 5 000 = 500 Fc = 50 points
        $this->assertSame(50, $this->service->pointsMaxUtilisables(500000, 5000.0));
    }

    /**
     * Le plafond se calcule en Fc PUIS converti en points.
     *
     * ⚠️ Diviser par le seuil de GAIN (1 000) au lieu de la valeur du point
     * (10) donnerait 76 points au lieu de 760 : dix fois trop petit.
     */
    public function testPlafondConvertiAvecLaValeurDuPoint(): void
    {
        $max = $this->service->pointsMaxUtilisables(500000, 76000.0);
        $this->assertSame(760, $max);

        // Le controle explicite : 760 points x 10 Fc = 7 600 Fc = 10 % du HT.
        $this->assertSame(7600.0, $this->service->valeurPoints($max));
        $this->assertEqualsWithDelta(0.10, $this->service->valeurPoints($max) / 76000.0, 0.0001);
    }

    /**
     * Le plafond est arrondi VERS LE BAS : il ne doit JAMAIS etre depasse.
     *
     * Sur un HT de 76 050, le plafond theorique est 7 605 Fc, soit 760,5
     * points. Un `round()` donnerait 761 points = 7 610 Fc, soit 5 Fc de
     * remise AU-DELA du plafond autorise.
     */
    public function testPlafondJamaisDepasse(): void
    {
        $max = $this->service->pointsMaxUtilisables(500000, 76050.0);
        $this->assertSame(760, $max);
        $this->assertLessThanOrEqual(7605.0, $this->service->valeurPoints($max));
    }

    /**
     * Le solde est une borne : il l'emporte quand il est plus petit que le
     * plafond du ticket.
     */
    public function testSoldeLimite(): void
    {
        // Solde 516 < plafond 760 : c'est le solde qui limite.
        $this->assertSame(516, $this->service->pointsMaxUtilisables(516, 76000.0));
    }

    /**
     * Borne C : la remise en points ne peut pas depasser le HT.
     *
     * Sans cette borne, un client pourrait « payer » 20 000 Fc de points un
     * panier de 15 000 Fc et recevoir 5 000 Fc en especes.
     */
    public function testRemiseNeDepassePasLeHt(): void
    {
        // Plafond a 100 % : la borne C doit limiter a 1 500 points (15 000 Fc).
        $this->assertSame(1500, $this->service->pointsMaxUtilisables(500000, 15000.0, 10.0, 100.0));
    }

    /**
     * Un panier sans HT ou une solde vide : rien n'est utilisable.
     */
    public function testCasDegeneres(): void
    {
        $this->assertSame(0, $this->service->pointsMaxUtilisables(0, 76000.0));
        $this->assertSame(0, $this->service->pointsMaxUtilisables(1200, 0.0));
        $this->assertSame(0, $this->service->pointsMaxUtilisables(1200, -100.0));
        $this->assertSame(0, $this->service->pointsMaxUtilisables(1200, 76000.0, 0.0));
    }

    // ── Le calcul d'ensemble ──────────────────────────────────────────────

    /**
     * Scenario complet : 1 200 points de solde, panier HT 76 000.
     */
    public function testScenarioComplet(): void
    {
        $resultat = $this->service->calculerUtilisation([
            'solde'           => 1200,
            'ht'              => 76000.0,
            'points_demandes' => 760,
            'seuil'           => 1000,
            'valeur_point'    => 10.0,
            'plafond_pct'     => 10.0,
        ]);

        $this->assertSame(760, $resultat['points_utilises']);
        $this->assertSame(7600.0, $resultat['valeur_fc']);
        $this->assertSame(760, $resultat['points_max']);
        $this->assertFalse($resultat['plafond_atteint']);
        $this->assertSame(440, $resultat['solde_apres']);
        $this->assertSame(76, $resultat['gain']);
    }

    /**
     * Quand le caissier demande plus que le plafond, on accorde le maximum
     * autorise et on signale que le plafond est atteint.
     */
    public function testDemandeSuperieureAuPlafond(): void
    {
        $resultat = $this->service->calculerUtilisation([
            'solde'           => 1200,
            'ht'              => 76000.0,
            'points_demandes' => 1000,
            'seuil'           => 1000,
            'valeur_point'    => 10.0,
            'plafond_pct'     => 10.0,
        ]);

        $this->assertSame(760, $resultat['points_utilises']);
        $this->assertTrue($resultat['plafond_atteint']);
        $this->assertSame(7600.0, $resultat['valeur_fc']);
    }

    /**
     * Le gain sur la vente courante s'ajoute au solde apres utilisation.
     */
    public function testCalculGainApresUtilisation(): void
    {
        $gain = $this->service->calculerGain(76000.0, 440);
        $this->assertSame(76, $gain['gain']);
        $this->assertSame(516, $gain['solde_apres']);
    }

    /**
     * L'annulation d'une vente restitue le solde de depart.
     *
     * 1 200 (depart) - 760 (utilises) + 76 (gagnes) = 516.
     * Annulation : +760 (utilisation annulee) - 76 (gain annule) = 1 200.
     */
    public function testAnnulationRestitueLeSoldeInitial(): void
    {
        $soldeDepart = 1200;
        $utilises    = 760;
        $gagnes      = 76;

        $apresVente = $soldeDepart - $utilises + $gagnes;
        $this->assertSame(516, $apresVente);

        $apresAnnulation = $apresVente + $utilises - $gagnes;
        $this->assertSame($soldeDepart, $apresAnnulation);
    }

    // ── Le plafond sur une vente avec Taxe Specifique (TS) ────────────────
    //
    // BUG FIX 2026-12-11 — regression du cas de PRODUCTION :
    // le front plafonnait sur le HT de la FACTURE (TS incluse) et
    // annoncait 186 points ; le serveur plafonnait sur le HT de COMMERCE
    // (TS retiree) et n'en acceptait que 160. Le caissier cliquait
    // « Utiliser le maximum » et la vente etait refusee en 422
    // (`fidelite_incoherente`) — alors qu'il n'avait rien saisi de faux.
    //
    // La regle (docs/FIDELITE_CALCULS.md §14 Q1/Q2) :
    //   Q1 — le GAIN porte sur le HT de commerce (pas de points sur une taxe) ;
    //   Q2 — le PLAFOND porte sur le HT de la FACTURE (10 % du montant
    //        facture).
    // D'ou les DEUX bases : `ht` et `ht_plafond`.

    /**
     * Cas de production : HT facture 18 600, TS 2 600, HT commerce 16 000.
     * Plafond 10 %, valeur du point 10 Fc, solde 1 351.
     *
     * Avant le correctif : points_max = 160 → le 186 demandé était refusé.
     * Apres : points_max = 186 → le « maximum » du front est accepte.
     */
    public function testPlafondSurHtFactureAvecTaxeSpecifique(): void
    {
        $resultat = $this->service->calculerUtilisation([
            'solde'           => 1351,
            // HT de COMMERCE (base du GAIN)
            'ht'              => 16000.0,
            // HT de la FACTURE (base du PLAFOND)
            'ht_plafond'      => 18600.0,
            // Ce que le caissier demande : « Utiliser le maximum » du front
            'points_demandes' => 186,
            'seuil'           => 1000,
            'valeur_point'    => 10.0,
            'plafond_pct'     => 10.0,
        ]);

        // 10 % de 18 600 = 1 860 Fc = 186 points (borne B limitante :
        // le solde 1 351 est plus grand, borne C = 1 860 points).
        $this->assertSame(186, $resultat['points_max']);
        // La demande du caissier est ACCEPTEE : plus de 422.
        $this->assertSame(186, $resultat['points_utilises']);
        $this->assertFalse($resultat['plafond_atteint']);
        $this->assertSame(1860.0, $resultat['valeur_fc']);
        $this->assertSame(1165, $resultat['solde_apres']);
        // Le GAIN reste sur le HT de commerce : floor(16 000 / 1 000) = 16.
        $this->assertSame(16, $resultat['gain']);
    }

    /**
     * Sans `ht_plafond`, on retombe sur `ht` : le comportement d'avant est
     * preserve pour un appelant qui ne distingue pas les deux bases.
     */
    public function testPlafondRepliSurHtQuandHtPlafondAbsent(): void
    {
        $resultat = $this->service->calculerUtilisation([
            'solde'           => 1351,
            'ht'              => 16000.0,
            'points_demandes' => 160,
            'seuil'           => 1000,
            'valeur_point'    => 10.0,
            'plafond_pct'     => 10.0,
        ]);

        // 10 % de 16 000 = 1 600 Fc = 160 points.
        $this->assertSame(160, $resultat['points_max']);
        $this->assertSame(160, $resultat['points_utilises']);
    }

    /**
     * Le plafond ne doit JAMAIS depasser le HT de la facture, meme si le
     * plafond_pct est a 100 % : borne C.
     */
    public function testPlafondBorneParLeHtFacture(): void
    {
        $resultat = $this->service->calculerUtilisation([
            'solde'           => 100000,
            'ht'              => 16000.0,
            'ht_plafond'      => 18600.0,
            'points_demandes' => 100000,
            'seuil'           => 1000,
            'valeur_point'    => 10.0,
            'plafond_pct'     => 100.0,
        ]);

        // Borne C : floor(18 600 / 10) = 1 860 points — on ne peut pas
        // "payer" plus que le montant facture.
        $this->assertSame(1860, $resultat['points_max']);
        $this->assertSame(1860, $resultat['points_utilises']);
    }
}
