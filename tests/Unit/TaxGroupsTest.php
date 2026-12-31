<?php

namespace Tests\Unit;

use App\Core\TaxGroups;
use PHPUnit\Framework\TestCase;

/**
 * Nomenclature FACNO des groupes de taxation (v2.0, octobre 2026).
 *
 * Verrouille ce que le PDF `docs/FACNO_Groupes_de_Taxation_v2.0.pdf` impose :
 *   - A ne couvre plus que l'exonéré (le hors champ a son groupe S) ;
 *   - Q et R existent à 8 % ;
 *   - T à Z sont RÉSERVÉS et ne doivent jamais être créés ;
 *   - la protection des taxes officielles se décide par ÉTIQUETTE, plus par
 *     `id <= 16`.
 */
class TaxGroupsTest extends TestCase
{
    public function testLaNomenclatureContientLes19GroupesOfficiels(): void
    {
        $this->assertCount(19, TaxGroups::GROUPS);
        $this->assertSame(
            ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'I', 'J', 'K', 'L', 'M', 'N', 'O', 'P', 'Q', 'R', 'S'],
            TaxGroups::officialLabels()
        );
    }

    public function testLeGroupeANeCouvrePlusQueLExonere(): void
    {
        $this->assertSame('Exonéré', TaxGroups::label('A'));
        $this->assertSame(0.0, TaxGroups::rate('A'));
        $this->assertSame('Hors champ', TaxGroups::label('S'));
        $this->assertSame(0.0, TaxGroups::rate('S'));
    }

    public function testLesGroupesQetRSontA8Pourcent(): void
    {
        $this->assertSame(8.0, TaxGroups::rate('Q'));
        $this->assertSame(8.0, TaxGroups::rate('R'));
        $this->assertSame('Taxable 8%', TaxGroups::label('Q'));
        $this->assertSame('TVA marché public à financement extérieur (8%)', TaxGroups::label('R'));
    }

    public function testLesTauxOfficielsCorrespondentAuPdf(): void
    {
        // Taux facturés (source : colonne « Description » du PDF).
        $attendus = [
            'B' => 16.0,  // Taxable 16%
            'C' => 5.0,   // Taxable 5%
            'F' => 16.0,  // Marché public à financement extérieur (16%)
            'G' => 5.0,   // Marché public à financement extérieur (5%)
            'O' => 1.0,   // Taxable 1%
            'P' => 1.0,   // Marché public à financement extérieur (1%)
            'Q' => 8.0,   // Taxable 8%
            'R' => 8.0,   // Marché public à financement extérieur (8%)
        ];
        foreach ($attendus as $code => $taux) {
            $this->assertSame($taux, TaxGroups::rate($code), "Taux du groupe {$code}");
        }
        // Tous les autres groupes portent « la TVA n'est pas facturée ».
        foreach (TaxGroups::officialLabels() as $code) {
            if (isset($attendus[$code])) {
                continue;
            }
            $this->assertSame(0.0, TaxGroups::rate($code), "Le groupe {$code} ne facture pas de TVA");
        }
    }

    public function testLesClesDgiSuiventLaConventionDuProvider(): void
    {
        foreach (TaxGroups::forFront() as $groupe) {
            $lettre = strtolower($groupe['code']);
            $this->assertSame('ha' . $lettre, $groupe['key']);
            $this->assertSame('va' . $lettre, $groupe['vaKey']);
            $this->assertSame('ts' . $lettre, $groupe['ts']);
            $this->assertSame($groupe['code'], $groupe['label']);
        }
    }

    public function testLesGroupesTAZSontReservesEtJamaisOfficiels(): void
    {
        $this->assertSame(['T', 'U', 'V', 'W', 'X', 'Y', 'Z'], TaxGroups::RESERVED);

        foreach (TaxGroups::RESERVED as $code) {
            $this->assertTrue(TaxGroups::isReserved($code), "{$code} doit être réservé");
            $this->assertFalse(TaxGroups::isOfficial($code), "{$code} ne doit pas être officiel");
        }
    }

    /**
     * La protection par étiquette doit survivre aux variations d'écriture de
     * la colonne `taxes.etiquette`.
     */
    public function testIsOfficialIgnoreLaCasseEtLesEspaces(): void
    {
        $this->assertTrue(TaxGroups::isOfficial('q'));
        $this->assertTrue(TaxGroups::isOfficial(' Q '));
        $this->assertTrue(TaxGroups::isOfficial('S'));

        $this->assertFalse(TaxGroups::isOfficial('CUST1'));
        $this->assertFalse(TaxGroups::isOfficial(''));
        $this->assertFalse(TaxGroups::isOfficial(null));
    }

    public function testUneEtiquetteInconnueRenvoieUnTauxEtUnLibelleNeutres(): void
    {
        $this->assertSame(0.0, TaxGroups::rate('CUST1'));
        $this->assertSame('', TaxGroups::label('CUST1'));
        $this->assertSame(0.0, TaxGroups::rate(null));
        $this->assertSame('', TaxGroups::label(null));
    }
}
