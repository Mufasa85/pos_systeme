<?php

namespace Tests\Unit;

use App\Services\PrintSettingsService;
use PHPUnit\Framework\TestCase;
use Tests\Fixtures\InMemorySettingsReader;

/**
 * Resolution des reglages d'impression du ticket.
 *
 * ⚠️ Ces reglages sont utilises sur un chemin CRITIQUE (l'impression) :
 *    ils sont resolus COTE SERVEUR (cf. `PageController::render()` et
 *    `layout/header.php` → constante `PRINT_SETTINGS`) pour qu'aucune
 *    requete HTTP ne s'intercale entre le clic du caissier et l'impression.
 *
 * Ces tests verrouillent :
 *   - le repli sur 700 (gras) quand le reglage est absent ou invalide ;
 *   - la validation des valeurs acceptees (400/500/600/700) ;
 *   - le repli sur 700 pour les formats non thermiques (A4...) ;
 *   - la lecture du padding (h/v en mm) et ses valeurs par defaut ;
 *   - la structure du tableau `all()` consommé par le layout.
 */
class PrintSettingsServiceTest extends TestCase
{
    private function service(array $values = []): PrintSettingsService
    {
        return new PrintSettingsService(new InMemorySettingsReader($values));
    }

    // ── Format de papier ─────────────────────────────────────────────

    public function testPaperTypeRetombeSur80mmParDefaut(): void
    {
        $this->assertSame('80mm', $this->service()->paperType());
    }

    public function testPaperTypeLitLeReglage(): void
    {
        $s = $this->service(['paper_type' => '57mm']);

        $this->assertSame('57mm', $s->paperType());
    }

    // ── Epaisseur du texte ───────────────────────────────────────────

    public function testFontWeightRetombeSurGrasParDefaut(): void
    {
        $s = $this->service();

        $this->assertSame(700, $s->fontWeight('80mm'));
        $this->assertSame(700, $s->fontWeight('57mm'));
    }

    public function testFontWeightLitLeReglageParFormat(): void
    {
        $s = $this->service([
            'receipt_font_weight_80mm' => '600',
            'receipt_font_weight_57mm' => '400',
        ]);

        $this->assertSame(600, $s->fontWeight('80mm'));
        $this->assertSame(400, $s->fontWeight('57mm'));
    }

    public function testFontWeightRejetteLesValeursHorsListe(): void
    {
        $s = $this->service(['receipt_font_weight_80mm' => '900']);

        $this->assertSame(700, $s->fontWeight('80mm'));
    }

    public function testFontWeightIgnoreLesFormatsNonThermiques(): void
    {
        // Sur A4 (imprimante laser), le texte est deja net : le reglage
        // d'epaisseur n'a pas lieu d'etre.
        $s = $this->service(['receipt_font_weight_A4' => '400']);

        $this->assertSame(700, $s->fontWeight('A4'));
    }

    // ── Padding ──────────────────────────────────────────────────────

    public function testPaddingRetombeSurLesValeursParDefaut(): void
    {
        $s = $this->service();

        $this->assertSame(['h' => 0.0, 'v' => 1.0], $s->padding('80mm'));
    }

    public function testPaddingLitLeReglageJson(): void
    {
        $s = $this->service([
            'receipt_padding_80mm' => json_encode(['h' => 2, 'v' => 3]),
        ]);

        $this->assertSame(['h' => 2.0, 'v' => 3.0], $s->padding('80mm'));
    }

    public function testPaddingIgnoreUnJsonInvalide(): void
    {
        $s = $this->service(['receipt_padding_80mm' => 'pas-du-json']);

        $this->assertSame(['h' => 0.0, 'v' => 1.0], $s->padding('80mm'));
    }

    // ── Structure globale (consommée par le layout) ──────────────────

    public function testAllExposeLesTroisReglages(): void
    {
        $s = $this->service([
            'paper_type' => '57mm',
            'receipt_font_weight_57mm' => '500',
            'receipt_padding_57mm' => json_encode(['h' => 1, 'v' => 2]),
        ]);

        $all = $s->all();

        $this->assertArrayHasKey('paperType', $all);
        $this->assertArrayHasKey('receiptFontWeight', $all);
        $this->assertArrayHasKey('receiptPadding', $all);

        $this->assertSame('57mm', $all['paperType']);
        $this->assertSame(500, $all['receiptFontWeight']['57mm']);
        $this->assertSame(700, $all['receiptFontWeight']['80mm']);
        $this->assertSame(['h' => 1.0, 'v' => 2.0], $all['receiptPadding']['57mm']);
    }

    public function testAllEstJsonSerialisable(): void
    {
        // Le layout injecte le tableau tel quel en JSON : il doit donc etre
        // serialisable sans erreur.
        $json = json_encode($this->service()->all());

        $this->assertIsString($json);
        $this->assertJson($json);
    }
}
