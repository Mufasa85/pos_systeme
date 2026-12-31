<?php

namespace Tests\Unit;

use App\Services\ReportExcelExportService;
use PHPUnit\Framework\TestCase;

/**
 * Tests du service d'export Excel des rapports fiscaux.
 *
 * Le classeur est vérifié « à froid » (sans base, sans HTTP) : le fichier
 * produit doit être lisible par Excel, avec les mêmes chiffres que le
 * rapport affiché à l'écran.
 */
class ReportExcelExportServiceTest extends TestCase
{
    /**
     * Appelle une méthode privée du service.
     */
    private function callPrivate($service, string $method, array $args = [])
    {
        $reflection = new \ReflectionMethod($service, $method);
        $reflection->setAccessible(true);

        return $reflection->invokeArgs($service, $args);
    }

    /**
     * Payload DGI minimal mais réaliste (cf. DgiReportService::normalizePayload).
     */
    private function payloadDgi(array $surcharge = []): array
    {
        $payload = [
            'header' => [
                'type' => 'X_DGI',
                'denomination' => 'Boutique Test',
                // Valeur volontairement distincte de l'ISF : le NIF ne doit
                // JAMAIS apparaître dans le fichier exporté.
                'nif' => 'NIF-SECRET-999',
                'isf' => 'ISF-001',
                'adresse' => 'Rue de la Gare',
                'telephone' => '000 000 000',
                'generated_at' => '2026-11-27 10:00:00',
                'aggregate' => false,
                'period_start' => '2026-10-01 00:00:00',
                'period_end' => '2026-11-07 23:59:59',
                'official_closure' => false,
            ],
            'totals' => [
                'ht' => 1000.5,
                'tva' => 160.08,
                'ts_total' => 10.0,
                'ttc' => 1170.58,
                'invoice_count' => 12,
                'discount_total' => 5.0,
            ],
            'by_invoice_type' => [
                [
                    'type' => 'FV',
                    'label' => 'Facture de Vente',
                    'totals' => [
                        'ht' => 1000.5,
                        'tva' => 160.08,
                        'ts_total' => 10.0,
                        'ttc' => 1170.58,
                        'invoice_count' => 12,
                        'discount_total' => 5.0,
                    ],
                    'payments' => [],
                ],
            ],
            'tax_groups' => [
                [
                    'code' => 'A',
                    'label' => 'Groupe A',
                    'rate' => 0.0,
                    'amount' => 0.0,
                    'tva' => 0.0,
                    'ts' => 0.0,
                ],
            ],
            'payments' => [
                ['code' => 'ESPECES', 'label' => 'Espèces', 'total' => 0.0],
            ],
            'warnings' => [],
        ];

        foreach ($surcharge as $cle => $valeur) {
            $payload[$cle] = $valeur;
        }

        return $payload;
    }

    /**
     * Payload A minimal (cf. ReportService::generateAReport).
     */
    private function payloadA(): array
    {
        return [
            'header' => [
                'type' => 'A',
                'denomination' => 'Hôtel du Royaume',
                'nif' => 'NIF-SECRET-999',
                'isf' => 'ISF-001',
                'adresse' => 'Rue de la Gare',
                'telephone' => '000 000 000',
                'generated_at' => '2026-11-27 10:00:00',
                'period_start' => '2026-11-26 00:00:00',
                'period_end' => '2026-11-27 10:00:00',
            ],
            'articles' => [
                [
                    'category_name' => 'Boissons',
                    'article_code' => 'BC-001',
                    'article_name' => 'Eau minérale',
                    'unit_price' => 1000.0,
                    'tax_rate' => 16.0,
                    'quantite_vendue' => 3.0,
                    'quantite_retournee' => 0.0,
                    'stock_quantity' => 42.0,
                    'montant_collecte' => 3000.0,
                ],
            ],
            'totals' => [
                'total_quantity_sold' => 3.0,
                'total_quantity_returned' => 0.0,
                'total_amount_collected' => 3000.0,
                'articles_count' => 1,
            ],
        ];
    }

    /**
     * Le classeur DGI doit contenir les feuilles attendues.
     */
    public function testLeClasseurDgiContientLesFeuillesAttendues(): void
    {
        $service = new ReportExcelExportService();

        $spreadsheet = $service->buildDgiWorkbook($this->payloadDgi(), 'X');

        $titres = [];
        foreach ($spreadsheet->getWorksheetIterator() as $sheet) {
            $titres[] = $sheet->getTitle();
        }

        $this->assertSame(
            ['Rapport', 'Par type de facture', 'Catégories fiscales', 'Paiements'],
            $titres
        );

        $spreadsheet->disconnectWorksheets();
    }

    /**
     * La feuille « Avertissements » n'existe que s'il y a des avertissements.
     */
    public function testLaFeuilleAvertissementsNApparaitQueSiNecesaire(): void
    {
        $service = new ReportExcelExportService();

        $sans = $service->buildDgiWorkbook($this->payloadDgi(), 'X');
        $this->assertSame(4, $sans->getSheetCount());
        $sans->disconnectWorksheets();

        $avec = $service->buildDgiWorkbook(
            $this->payloadDgi(['warnings' => ['La somme des HT diffère du TTC.']]),
            'X'
        );
        $this->assertSame(5, $avec->getSheetCount());
        $this->assertSame('Avertissements', $avec->getSheet(4)->getTitle());
        $avec->disconnectWorksheets();
    }

    /**
     * La feuille « Rapport » porte les totaux, en VALEUR numérique.
     */
    public function testLaFeuilleRapportContientLesTotaux(): void
    {
        $service = new ReportExcelExportService();

        $spreadsheet = $service->buildDgiWorkbook($this->payloadDgi(), 'X');
        $sheet = $spreadsheet->getSheetByName('Rapport');

        $this->assertSame(1000.5, (float)$sheet->getCell('B13')->getValue());
        $this->assertSame(1170.58, (float)$sheet->getCell('B16')->getValue());
        $this->assertIsNumeric($sheet->getCell('B17')->getValue());
        $this->assertSame(12, (int)$sheet->getCell('B17')->getValue());

        // Les libellés de la colonne A guident la lecture du fichier.
        $this->assertSame('Total HT', $sheet->getCell('A13')->getValue());
        $this->assertSame('TOTAL TTC', $sheet->getCell('A16')->getValue());

        $spreadsheet->disconnectWorksheets();
    }

    /**
     * Le NIF ne doit JAMAIS apparaître dans le fichier exporté : seule l'ISF
     * est imprimée (même règle que le ticket d'impression).
     */
    public function testLaFeuilleRapportNImprimePasLeNif(): void
    {
        $service = new ReportExcelExportService();

        $spreadsheet = $service->buildDgiWorkbook($this->payloadDgi(), 'X');
        $sheet = $spreadsheet->getSheetByName('Rapport');

        for ($row = 1; $row <= 20; $row++) {
            $valeur = (string)$sheet->getCell('B' . $row)->getValue();
            $this->assertStringNotContainsString(
                'NIF-SECRET-999',
                $valeur,
                'Le NIF ne doit jamais être exporté (ligne ' . $row . ').'
            );
        }

        // L'ISF, lui, est bien présent.
        $this->assertSame('ISF-001', $sheet->getCell('B4')->getValue());

        $spreadsheet->disconnectWorksheets();
    }

    /**
     * Les en-têtes des feuilles de détail sont figés.
     */
    public function testLesEntetesDesFeuillesDeDetailSontCorrects(): void
    {
        $service = new ReportExcelExportService();

        $spreadsheet = $service->buildDgiWorkbook($this->payloadDgi(), 'X');

        $types = $spreadsheet->getSheetByName('Par type de facture');
        $this->assertSame(
            ['Type', 'Libellé', 'Factures', 'HT', 'TVA', 'TS', 'TTC', 'Remise'],
            $types->rangeToArray('A1:H1')[0]
        );

        $categories = $spreadsheet->getSheetByName('Catégories fiscales');
        $this->assertSame(
            ['Code', 'Libellé', 'Taux %', 'HT', 'TVA', 'TS'],
            $categories->rangeToArray('A1:F1')[0]
        );

        $paiements = $spreadsheet->getSheetByName('Paiements');
        $this->assertSame(
            ['Mode', 'Libellé', 'Montant'],
            $paiements->rangeToArray('A1:C1')[0]
        );

        $spreadsheet->disconnectWorksheets();
    }

    /**
     * RÉGRESSION : `fromArray()` PERD la valeur 0.0 (cellule vide).
     * Un montant à 0 doit pourtant être exporté avec « 0 ».
     */
    public function testLesValeursZeroSontConservees(): void
    {
        $service = new ReportExcelExportService();

        $spreadsheet = $service->buildDgiWorkbook($this->payloadDgi(), 'X');

        // Catégorie fiscale à 0 (colonne D = HT).
        $categories = $spreadsheet->getSheetByName('Catégories fiscales');
        $this->assertNotNull($categories->getCell('D2')->getValue());
        $this->assertSame(0.0, (float)$categories->getCell('D2')->getValue());

        // Paiement à 0 (colonne C = Montant).
        $paiements = $spreadsheet->getSheetByName('Paiements');
        $this->assertNotNull($paiements->getCell('C2')->getValue());
        $this->assertSame(0.0, (float)$paiements->getCell('C2')->getValue());

        $spreadsheet->disconnectWorksheets();
    }

    /**
     * Le classeur A doit contenir les deux feuilles attendues.
     */
    public function testLeClasseurAContientLesFeuillesAttendues(): void
    {
        $service = new ReportExcelExportService();

        $spreadsheet = $service->buildAWorkbook($this->payloadA());

        $titres = [];
        foreach ($spreadsheet->getWorksheetIterator() as $sheet) {
            $titres[] = $sheet->getTitle();
        }

        $this->assertSame(['A-rapport', 'Articles'], $titres);

        $spreadsheet->disconnectWorksheets();
    }

    /**
     * Les en-têtes de la feuille « Articles » sont figés.
     */
    public function testLaFeuilleArticlesALesEntetesAttendus(): void
    {
        $service = new ReportExcelExportService();

        $spreadsheet = $service->buildAWorkbook($this->payloadA());
        $sheet = $spreadsheet->getSheetByName('Articles');

        $this->assertSame(
            [
                'Catégorie',
                'Code',
                'Article',
                'Prix unitaire',
                'Taux %',
                'Qté vendue',
                'Qté retournée',
                'Stock',
                'Montant collecté',
            ],
            $sheet->rangeToArray('A1:I1')[0]
        );

        $spreadsheet->disconnectWorksheets();
    }

    /**
     * La feuille « Articles » se termine par une ligne TOTAL qui somme les
     * quantités vendues et le montant collecté.
     */
    public function testLaFeuilleArticlesContientUneLigneDeTotal(): void
    {
        $service = new ReportExcelExportService();

        $payload = $this->payloadA();
        $payload['articles'][] = [
            'category_name' => 'Boissons',
            'article_code' => 'BC-002',
            'article_name' => 'Jus d\'orange',
            'unit_price' => 500.0,
            'tax_rate' => 16.0,
            'quantite_vendue' => 2.0,
            'quantite_retournee' => 1.0,
            'stock_quantity' => 10.0,
            'montant_collecte' => 1000.0,
        ];

        $spreadsheet = $service->buildAWorkbook($payload);
        $sheet = $spreadsheet->getSheetByName('Articles');

        // 2 articles + 1 ligne TOTAL = ligne 4.
        $this->assertSame('TOTAL', $sheet->getCell('C4')->getValue());
        $this->assertSame(5.0, (float)$sheet->getCell('F4')->getValue());
        $this->assertSame(1.0, (float)$sheet->getCell('G4')->getValue());
        $this->assertSame(4000.0, (float)$sheet->getCell('I4')->getValue());

        // Le stock n'est PAS sommé (c'est un état, pas une quantité vendue).
        $stockTotal = $sheet->getCell('H4')->getValue();
        $this->assertTrue(
            $stockTotal === null || $stockTotal === '',
            'Le stock ne doit pas être sommé dans la ligne TOTAL.'
        );

        $spreadsheet->disconnectWorksheets();
    }

    /**
     * RÉGRESSION : le stock des nuitées d'hôtel est NULL (pas de produit).
     * La cellule doit rester VIDE, jamais 0 (qui serait un faux stock).
     */
    public function testLeStockNulResteVide(): void
    {
        $service = new ReportExcelExportService();

        $payload = $this->payloadA();
        $payload['articles'][0]['stock_quantity'] = null;

        $spreadsheet = $service->buildAWorkbook($payload);
        $sheet = $spreadsheet->getSheetByName('Articles');

        $valeur = $sheet->getCell('H2')->getValue();
        $this->assertTrue(
            $valeur === null || $valeur === '',
            'Un stock NULL doit laisser la cellule vide (pas 0).'
        );

        $spreadsheet->disconnectWorksheets();
    }

    /**
     * RÉGRESSION : `fromArray()` PERD la valeur 0.0 (cellule vide).
     * Une quantité à 0 doit pourtant être exportée avec « 0 ».
     */
    public function testLesQuantitesZeroSontConservees(): void
    {
        $service = new ReportExcelExportService();

        $payload = $this->payloadA();
        $payload['articles'][0]['quantite_vendue'] = 0.0;
        $payload['articles'][0]['quantite_retournee'] = 0.0;

        $spreadsheet = $service->buildAWorkbook($payload);
        $sheet = $spreadsheet->getSheetByName('Articles');

        $this->assertNotNull($sheet->getCell('F2')->getValue());
        $this->assertSame(0.0, (float)$sheet->getCell('F2')->getValue());
        $this->assertNotNull($sheet->getCell('G2')->getValue());
        $this->assertSame(0.0, (float)$sheet->getCell('G2')->getValue());

        $spreadsheet->disconnectWorksheets();
    }

    /**
     * Le nom de fichier est normalisé : minuscules, sans accent ni espace.
     */
    public function testLeNomDeFichierEstNormalise(): void
    {
        $service = new ReportExcelExportService();

        $x = $service->buildFilename('rapport_x', [
            'from' => '2026-10-01',
            'to' => '2026-11-07',
        ]);
        $this->assertSame('rapport_x_2026-10-01_2026-11-07.xlsx', $x);

        $a = $service->buildFilename('rapport_a', [
            'shop' => 'Hôtel du Royaume',
            'date' => '2026-11-27',
        ]);
        $this->assertStringStartsWith('rapport_a_', $a);
        $this->assertStringContainsString('hotel_du_royaume', $a);
        $this->assertStringEndsWith('.xlsx', $a);

        // Ni accent, ni espace, ni caractère interdit.
        $this->assertDoesNotMatchRegularExpression('/[^a-z0-9_.-]/', $a);
        $this->assertStringNotContainsString(' ', $a);
    }
}
