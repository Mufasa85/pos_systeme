<?php

namespace App\Services;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Export Excel (.xlsx) des rapports fiscaux : X DGI, Z DGI et A-rapport.
 *
 * ── Principe ───────────────────────────────────────────────────────────
 * Le service ne fait AUCUNE requete metier : il transforme un payload de
 * rapport DEJA normalise en classeur Excel.
 *
 *   - X / Z DGI → `ReportController::buildDgiPayload()`
 *   - A-rapport → `ReportService::buildAReportPayload()`
 *
 * ATTENTION : le NIF n'est JAMAIS exporte : seule l'ISF l'est ( meme regle
 * que le ticket d'impression `app/views/rapport-ticket.php`).
 *
 * ATTENTION : `Worksheet::fromArray()` PERD la valeur 0.0 (cellule vide) :
 * tout montant est donc ecrit avec `setCellValueExplicit()`.
 */
class ReportExcelExportService
{
    /** Fond des en-tetes de section (bleu POS). */
    private const HEADER_FILL = 'FF0B5E88';

    /** Fond des lignes de total (gris clair). */
    private const TOTAL_FILL = 'FFE2E8F0';

    /** Format d'affichage des montants. */
    private const FORMAT_MONEY = '#,##0.00';

    /** Format d'affichage des quantites. */
    private const FORMAT_QUANTITY = '#,##0.###';

    /** Format d'affichage des taux (le % est dans l'en-tete). */
    private const FORMAT_RATE = '0.00';

    // ── RAPPORT DGI (X / Z) ─────────────────────────────────────────

    /**
     * Construit le classeur d'un rapport DGI (X ou Z).
     *
     * @param array  $payload    Payload deja normalise (cf. ReportController::buildDgiPayload())
     * @param string $reportType 'X' ou 'Z' (libelle du titre)
     */
    public function buildDgiWorkbook(array $payload, string $reportType = 'X'): Spreadsheet
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Rapport');

        $header = is_array($payload['header'] ?? null) ? $payload['header'] : [];
        $totals = is_array($payload['totals'] ?? null) ? $payload['totals'] : [];

        $this->fillReportSheet($sheet, $header, $totals, $reportType);

        $spreadsheet->createSheet()->setTitle('Par type de facture');
        $this->fillInvoiceTypesSheet($spreadsheet->getSheet(1), $payload['by_invoice_type'] ?? []);

        $spreadsheet->createSheet()->setTitle('Catégories fiscales');
        $this->fillTaxGroupsSheet($spreadsheet->getSheet(2), $payload['tax_groups'] ?? []);

        $spreadsheet->createSheet()->setTitle('Paiements');
        $this->fillPaymentsSheet($spreadsheet->getSheet(3), $payload['payments'] ?? []);

        // La feuille « Avertissements » n'est creee QUE s'il y en a :
        // une feuille vide ferait croire a un rapport sain.
        $warnings = is_array($payload['warnings'] ?? null) ? $payload['warnings'] : [];
        if ($warnings !== []) {
            $spreadsheet->createSheet()->setTitle('Avertissements');
            $this->fillWarningsSheet($spreadsheet->getSheet(4), $warnings);
        }

        // `createSheet()` bascule la feuille active : on revient sur « Rapport ».
        $spreadsheet->setActiveSheetIndex(0);

        return $spreadsheet;
    }
    /**
     * Feuille « Rapport » : en-tête, identité, période et totaux.
     */
    private function fillReportSheet(
        Worksheet $sheet,
        array $header,
        array $totals,
        string $reportType
    ): void {
        $sheet->setCellValueExplicit('A1', 'RAPPORT DGI / OSAT — ' . $reportType, DataType::TYPE_STRING);
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $sheet->getColumnDimensionByColumn(1)->setWidth(30);
        $sheet->getColumnDimensionByColumn(2)->setWidth(48);

        // ── Identité ────────────────────────────────────────────────
        // ATTENTION : le NIF n'est PAS exporté : seule l'ISF figure au rapport.
        $lignes = [
            3 => ['Dénomination', (string)($header['denomination'] ?? '')],
            4 => ['ISF', (string)($header['isf'] ?? '')],
            5 => ['Adresse', (string)($header['adresse'] ?? '')],
            6 => ['Téléphone', (string)($header['telephone'] ?? '')],
            7 => ['Période', $this->periode($header)],
            8 => ['Généré le', (string)($header['generated_at'] ?? '')],
            9 => ['Exporté le', date('Y-m-d H:i:s')],
        ];

        if (array_key_exists('official_closure', $header)) {
            $lignes[10] = [
                'Clôture officielle',
                !empty($header['official_closure']) ? 'Oui' : 'Non',
            ];
        }

        foreach ($lignes as $row => $valeurs) {
            $sheet->setCellValueExplicit('A' . $row, $valeurs[0], DataType::TYPE_STRING);
            $sheet->setCellValueExplicit('B' . $row, $valeurs[1], DataType::TYPE_STRING);
            $sheet->getStyle('A' . $row)->getFont()->setBold(true);
        }

        // ── Totaux ──────────────────────────────────────────────────
        $sheet->setCellValueExplicit('A12', 'TOTAUX', DataType::TYPE_STRING);
        $sheet->getStyle('A12')->getFont()->setBold(true);
        $sheet->getStyle('A12')->getFill()
            ->setFillType(Fill::FILL_SOLID)
            ->getStartColor()->setARGB(self::HEADER_FILL);
        $sheet->getStyle('A12')->getFont()->getColor()->setARGB('FFFFFFFF');

        $valeurs = [
            13 => ['Total HT', (float)($totals['ht'] ?? 0)],
            14 => ['TVA', (float)($totals['tva'] ?? 0)],
            15 => ['TS total', (float)($totals['ts_total'] ?? 0)],
            16 => ['TOTAL TTC', (float)($totals['ttc'] ?? 0)],
            17 => ['Factures', (int)($totals['invoice_count'] ?? 0)],
            18 => ['Remises', (float)($totals['discount_total'] ?? 0)],
        ];

        foreach ($valeurs as $row => $donnee) {
            $sheet->setCellValueExplicit('A' . $row, $donnee[0], DataType::TYPE_STRING);
            $sheet->setCellValueExplicit('B' . $row, $donnee[1], DataType::TYPE_NUMERIC);
            $sheet->getStyle('A' . $row)->getFont()->setBold(true);
        }

        $sheet->getStyle('A16')->getFont()->setBold(true);
        $sheet->getStyle('B13:B16')->getNumberFormat()->setFormatCode(self::FORMAT_MONEY);
        $sheet->getStyle('B17')->getNumberFormat()->setFormatCode('0');
        $sheet->getStyle('B18')->getNumberFormat()->setFormatCode(self::FORMAT_MONEY);
    }

    /**
     * Feuille « Par type de facture ».
     */
    private function fillInvoiceTypesSheet(Worksheet $sheet, array $lignes): void
    {
        $headers = ['Type', 'Libellé', 'Factures', 'HT', 'TVA', 'TS', 'TTC', 'Remise'];
        $this->writeHeader($sheet, $headers);

        $row = 1;
        foreach ($lignes as $ligne) {
            $row++;
            $totals = is_array($ligne['totals'] ?? null) ? $ligne['totals'] : [];

            $this->writeText($sheet, $row, 1, (string)($ligne['type'] ?? ''));
            $this->writeText($sheet, $row, 2, (string)($ligne['label'] ?? ''));
            $this->writeNumber($sheet, $row, 3, (int)($totals['invoice_count'] ?? 0));
            $this->writeNumber($sheet, $row, 4, (float)($totals['ht'] ?? 0));
            $this->writeNumber($sheet, $row, 5, (float)($totals['tva'] ?? 0));
            $this->writeNumber($sheet, $row, 6, (float)($totals['ts_total'] ?? 0));
            $this->writeNumber($sheet, $row, 7, (float)($totals['ttc'] ?? 0));
            $this->writeNumber($sheet, $row, 8, (float)($totals['discount_total'] ?? 0));
        }

        $this->finishTableSheet($sheet, count($headers), $row, [4, 5, 6, 7, 8]);
        $sheet->getStyle('C2:C' . max(2, $row))->getNumberFormat()->setFormatCode('0');
    }

    /**
     * Feuille « Catégories fiscales ».
     */
    private function fillTaxGroupsSheet(Worksheet $sheet, array $lignes): void
    {
        $headers = ['Code', 'Libellé', 'Taux %', 'HT', 'TVA', 'TS'];
        $this->writeHeader($sheet, $headers);

        $row = 1;
        foreach ($lignes as $ligne) {
            $row++;
            $this->writeText($sheet, $row, 1, (string)($ligne['code'] ?? ''));
            $this->writeText($sheet, $row, 2, (string)($ligne['label'] ?? ''));
            $this->writeNumber($sheet, $row, 3, (float)($ligne['rate'] ?? 0));
            $this->writeNumber($sheet, $row, 4, (float)($ligne['amount'] ?? 0));
            $this->writeNumber($sheet, $row, 5, (float)($ligne['tva'] ?? 0));
            $this->writeNumber($sheet, $row, 6, (float)($ligne['ts'] ?? 0));
        }

        $this->finishTableSheet($sheet, count($headers), $row, [4, 5, 6]);
        $sheet->getStyle('C2:C' . max(2, $row))->getNumberFormat()->setFormatCode(self::FORMAT_RATE);
    }

    /**
     * Feuille « Paiements ».
     */
    private function fillPaymentsSheet(Worksheet $sheet, array $lignes): void
    {
        $headers = ['Mode', 'Libellé', 'Montant'];
        $this->writeHeader($sheet, $headers);

        $row = 1;
        foreach ($lignes as $ligne) {
            $row++;
            $this->writeText($sheet, $row, 1, (string)($ligne['code'] ?? ''));
            $this->writeText($sheet, $row, 2, (string)($ligne['label'] ?? ''));
            $this->writeNumber($sheet, $row, 3, (float)($ligne['total'] ?? 0));
        }

        $this->finishTableSheet($sheet, count($headers), $row, [3]);
    }

    /**
     * Feuille « Avertissements » (une ligne par avertissement).
     */
    private function fillWarningsSheet(Worksheet $sheet, array $warnings): void
    {
        $this->writeHeader($sheet, ['Avertissement']);

        $row = 1;
        foreach ($warnings as $warning) {
            $row++;
            $this->writeText($sheet, $row, 1, (string)$warning);
        }

        $sheet->getColumnDimensionByColumn(1)->setWidth(90);
        $sheet->freezePane('A2');
    }

    // ── Helpers d'écriture ───────────────────────────────────────────

    /**
     * Écrit la ligne d'en-tête d'une feuille de détail (gras + fond bleu).
     */
    private function writeHeader(Worksheet $sheet, array $headers): void
    {
        $column = 1;
        foreach ($headers as $header) {
            $this->writeText($sheet, 1, $column, (string)$header);
            $column++;
        }

        $lastColumn = Coordinate::stringFromColumnIndex(count($headers));
        $sheet->getStyle('A1:' . $lastColumn . '1')->getFont()->setBold(true);
        $sheet->getStyle('A1:' . $lastColumn . '1')->getFill()
            ->setFillType(Fill::FILL_SOLID)
            ->getStartColor()->setARGB(self::HEADER_FILL);
        $sheet->getStyle('A1:' . $lastColumn . '1')->getFont()->getColor()->setARGB('FFFFFFFF');
    }

    /**
     * Écrit une valeur texte (jamais convertie en nombre).
     */
    private function writeText(Worksheet $sheet, int $row, int $column, string $value): void
    {
        $coordinate = Coordinate::stringFromColumnIndex($column) . $row;
        $sheet->setCellValueExplicit($coordinate, $value, DataType::TYPE_STRING);
    }

    /**
     * Écrit une valeur numérique.
     *
     * ATTENTION : `setCellValueExplicit()` et non `fromArray()` : ce dernier
     * PERD la valeur 0.0 (cellule vide), ce qui fausserait les totaux à 0.
     */
    private function writeNumber(Worksheet $sheet, int $row, int $column, float|int $value): void
    {
        $coordinate = Coordinate::stringFromColumnIndex($column) . $row;
        $sheet->setCellValueExplicit($coordinate, (float)$value, DataType::TYPE_NUMERIC);
    }

    /**
     * Finalise une feuille de détail : formats, largeurs, volet figé,
     * filtre automatique (seulement s'il y a des données).
     */
    private function finishTableSheet(
        Worksheet $sheet,
        int $nbColonnes,
        int $derniereLigne,
        array $colonnesMontants
    ): void {
        $lastColumn = Coordinate::stringFromColumnIndex($nbColonnes);

        $sheet->freezePane('A2');

        if ($derniereLigne >= 2) {
            $sheet->setAutoFilter('A1:' . $lastColumn . $derniereLigne);
        }

        foreach ($colonnesMontants as $column) {
            $lettre = Coordinate::stringFromColumnIndex($column);
            $sheet->getStyle($lettre . '2:' . $lettre . max(2, $derniereLigne))
                ->getNumberFormat()->setFormatCode(self::FORMAT_MONEY);
        }

        $largeurs = [18, 34, 14, 16, 14, 14, 16, 16];
        for ($column = 1; $column <= $nbColonnes; $column++) {
            $largeur = $largeurs[$column - 1] ?? 16;
            $sheet->getColumnDimensionByColumn($column)->setWidth($largeur);
        }
    }

    /**
     * Période formatée : « début → fin ».
     */
    private function periode(array $header): string
    {
        $start = (string)($header['period_start'] ?? '');
        $end = (string)($header['period_end'] ?? '');

        if ($start === '' && $end === '') {
            return '';
        }

        return $start . ' → ' . $end;
    }

    // ── A-RAPPORT ───────────────────────────────────────────────────

    /**
     * Construit le classeur d'un A-rapport (détail par article).
     */
    public function buildAWorkbook(array $payload): Spreadsheet
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('A-rapport');

        $header = is_array($payload['header'] ?? null) ? $payload['header'] : [];
        $totals = is_array($payload['totals'] ?? null) ? $payload['totals'] : [];

        $this->fillASheet($sheet, $header, $totals);

        $spreadsheet->createSheet()->setTitle('Articles');
        $this->fillArticlesSheet($spreadsheet->getSheet(1), $payload['articles'] ?? []);

        $spreadsheet->setActiveSheetIndex(0);

        return $spreadsheet;
    }

    /**
     * Feuille « A-rapport » : identité, période et totaux.
     */
    private function fillASheet(Worksheet $sheet, array $header, array $totals): void
    {
        $sheet->setCellValueExplicit('A1', 'A-RAPPORT — DETAIL DES ARTICLES', DataType::TYPE_STRING);
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $sheet->getColumnDimensionByColumn(1)->setWidth(30);
        $sheet->getColumnDimensionByColumn(2)->setWidth(48);

        // ATTENTION : le NIF n'est PAS exporté : seule l'ISF figure au rapport.
        $lignes = [
            3 => ['Dénomination', (string)($header['denomination'] ?? '')],
            4 => ['ISF', (string)($header['isf'] ?? '')],
            5 => ['Adresse', (string)($header['adresse'] ?? '')],
            6 => ['Téléphone', (string)($header['telephone'] ?? '')],
            7 => ['Période', $this->periode($header)],
            8 => ['Généré le', (string)($header['generated_at'] ?? '')],
            9 => ['Exporté le', date('Y-m-d H:i:s')],
        ];

        foreach ($lignes as $row => $valeurs) {
            $sheet->setCellValueExplicit('A' . $row, $valeurs[0], DataType::TYPE_STRING);
            $sheet->setCellValueExplicit('B' . $row, $valeurs[1], DataType::TYPE_STRING);
            $sheet->getStyle('A' . $row)->getFont()->setBold(true);
        }

        $sheet->setCellValueExplicit('A11', 'TOTAUX', DataType::TYPE_STRING);
        $sheet->getStyle('A11')->getFont()->setBold(true);
        $sheet->getStyle('A11')->getFill()
            ->setFillType(Fill::FILL_SOLID)
            ->getStartColor()->setARGB(self::HEADER_FILL);
        $sheet->getStyle('A11')->getFont()->getColor()->setARGB('FFFFFFFF');

        $valeurs = [
            12 => ['Articles', (int)($totals['articles_count'] ?? 0)],
            13 => ['Quantité vendue', (float)($totals['total_quantity_sold'] ?? 0)],
            14 => ['Quantité retournée', (float)($totals['total_quantity_returned'] ?? 0)],
            15 => ['Montant collecté', (float)($totals['total_amount_collected'] ?? 0)],
        ];

        foreach ($valeurs as $row => $donnee) {
            $sheet->setCellValueExplicit('A' . $row, $donnee[0], DataType::TYPE_STRING);
            $sheet->setCellValueExplicit('B' . $row, $donnee[1], DataType::TYPE_NUMERIC);
            $sheet->getStyle('A' . $row)->getFont()->setBold(true);
        }

        $sheet->getStyle('B12')->getNumberFormat()->setFormatCode('0');
        $sheet->getStyle('B13:B14')->getNumberFormat()->setFormatCode(self::FORMAT_QUANTITY);
        $sheet->getStyle('B15')->getNumberFormat()->setFormatCode(self::FORMAT_MONEY);
    }

    /**
     * Feuille « Articles » : une ligne par article + une ligne TOTAL.
     */
    private function fillArticlesSheet(Worksheet $sheet, array $articles): void
    {
        $headers = [
            'Catégorie',
            'Code',
            'Article',
            'Prix unitaire',
            'Taux %',
            'Qté vendue',
            'Qté retournée',
            'Stock',
            'Montant collecté',
        ];
        $this->writeHeader($sheet, $headers);

        $row = 1;
        $qteVendue = 0.0;
        $qteRetournee = 0.0;
        $montant = 0.0;

        foreach ($articles as $article) {
            $row++;

            $this->writeText($sheet, $row, 1, (string)($article['category_name'] ?? ''));
            $this->writeText($sheet, $row, 2, (string)($article['article_code'] ?? ''));
            $this->writeText($sheet, $row, 3, (string)($article['article_name'] ?? ''));
            $this->writeNumber($sheet, $row, 4, (float)($article['unit_price'] ?? 0));
            $this->writeNumber($sheet, $row, 5, (float)($article['tax_rate'] ?? 0));
            $this->writeNumber($sheet, $row, 6, (float)($article['quantite_vendue'] ?? 0));
            $this->writeNumber($sheet, $row, 7, (float)($article['quantite_retournee'] ?? 0));

            // ATTENTION : le stock est NULL pour les nuitées d'hôtel (pas de
            // produit) : la cellule reste VIDE (jamais 0, faux stock).
            $stock = $article['stock_quantity'] ?? null;
            if ($stock !== null && $stock !== '') {
                $this->writeNumber($sheet, $row, 8, (float)$stock);
            } else {
                $this->writeText($sheet, $row, 8, '');
            }

            $this->writeNumber($sheet, $row, 9, (float)($article['montant_collecte'] ?? 0));

            $qteVendue += (float)($article['quantite_vendue'] ?? 0);
            $qteRetournee += (float)($article['quantite_retournee'] ?? 0);
            $montant += (float)($article['montant_collecte'] ?? 0);
        }

        $dernierDonnee = $row;

        // ── Ligne TOTAL ─────────────────────────────────────────────
        // Le stock n'est PAS sommé (c'est un état, pas une quantité vendue).
        $row++;
        $this->writeText($sheet, $row, 1, '');
        $this->writeText($sheet, $row, 2, '');
        $this->writeText($sheet, $row, 3, 'TOTAL');
        $this->writeNumber($sheet, $row, 6, $qteVendue);
        $this->writeNumber($sheet, $row, 7, $qteRetournee);
        $this->writeText($sheet, $row, 8, '');
        $this->writeNumber($sheet, $row, 9, $montant);

        $sheet->getStyle('A' . $row . ':I' . $row)->getFont()->setBold(true);
        $sheet->getStyle('A' . $row . ':I' . $row)->getFill()
            ->setFillType(Fill::FILL_SOLID)
            ->getStartColor()->setARGB(self::TOTAL_FILL);

        // ── Mise en forme ────────────────────────────────────────────
        $largeurs = [22, 18, 34, 14, 10, 14, 14, 12, 18];
        foreach ($largeurs as $index => $largeur) {
            $sheet->getColumnDimensionByColumn($index + 1)->setWidth($largeur);
        }

        $sheet->freezePane('A2');

        if ($dernierDonnee >= 2) {
            $sheet->setAutoFilter('A1:I' . $dernierDonnee);
        }

        $sheet->getStyle('D2:D' . $row)->getNumberFormat()->setFormatCode(self::FORMAT_MONEY);
        $sheet->getStyle('E2:E' . $row)->getNumberFormat()->setFormatCode(self::FORMAT_RATE);
        $sheet->getStyle('F2:H' . $row)->getNumberFormat()->setFormatCode(self::FORMAT_QUANTITY);
        $sheet->getStyle('I2:I' . $row)->getNumberFormat()->setFormatCode(self::FORMAT_MONEY);
    }

    // ── EXPORT HTTP ─────────────────────────────────────────────────

    /**
     * Export complet d'un rapport DGI (X ou Z) : classeur + envoi HTTP.
     */
    public function exportDgi(array $payload, string $reportType = 'X'): void
    {
        $spreadsheet = $this->buildDgiWorkbook($payload, $reportType);

        $header = is_array($payload['header'] ?? null) ? $payload['header'] : [];

        if ($reportType === 'Z') {
            $filename = $this->buildFilename('rapport_z', [
                $this->dateTime($header['period_start'] ?? '', 'Y-m-d_H-i-s'),
                $this->dateTime($header['period_end'] ?? '', 'Y-m-d_H-i-s'),
            ]);
        } else {
            $filename = $this->buildFilename('rapport_x', [
                $this->dateTime($header['period_start'] ?? '', 'Y-m-d'),
                $this->dateTime($header['period_end'] ?? '', 'Y-m-d'),
            ]);
        }

        $this->send($spreadsheet, $filename);
    }

    /**
     * Export complet d'un A-rapport : classeur + envoi HTTP.
     */
    public function exportA(array $payload): void
    {
        $spreadsheet = $this->buildAWorkbook($payload);

        $header = is_array($payload['header'] ?? null) ? $payload['header'] : [];

        $filename = $this->buildFilename('rapport_a', [
            (string)($header['denomination'] ?? 'boutique'),
            $this->dateTime($header['period_end'] ?? '', 'Y-m-d'),
        ]);

        $this->send($spreadsheet, $filename);
    }

    /**
     * Envoie le classeur en téléchargement HTTP.
     */
    public function send(Spreadsheet $spreadsheet, string $filename): void
    {
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Cache-Control: max-age=0');
        header('Pragma: public');

        $writer = IOFactory::createWriter($spreadsheet, 'Xlsx');
        $writer->save('php://output');

        $spreadsheet->disconnectWorksheets();
        unset($spreadsheet);
    }

    /**
     * Construit un nom de fichier normalisé.
     *
     * @param string $prefix Préfixe (`rapport_x`, `rapport_z`, `rapport_a`)
     * @param array  $meta   Segments (`from`, `to`, `shop`, `date`)
     */
    public function buildFilename(string $prefix, array $meta = []): string
    {
        $segments = [];

        foreach ($meta as $valeur) {
            $valeur = trim((string)$valeur);
            if ($valeur === '') {
                continue;
            }
            $segments[] = $this->slug($valeur);
        }

        $nom = $this->slug($prefix);
        if ($segments !== []) {
            $nom .= '_' . implode('_', $segments);
        }

        return $nom . '.xlsx';
    }

    /**
     * Normalise une chaîne pour un nom de fichier : minuscules, ASCII,
     * sans espace ni caractère exotique.
     */
    private function slug(string $value): string
    {
        // Supprime les accents (translittération ASCII).
        $value = strtr($value, [
            'à' => 'a', 'á' => 'a', 'â' => 'a', 'ä' => 'a', 'æ' => 'ae',
            'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e',
            'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i',
            'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'ö' => 'o', 'œ' => 'oe',
            'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u',
            'ý' => 'y', 'ÿ' => 'y', 'ñ' => 'n', 'ç' => 'c',
        ]);

        $value = preg_replace('/[^a-zA-Z0-9\-]+/', '_', $value);
        $value = trim((string)$value, '_');

        return strtolower(substr($value, 0, 40)) ?: 'rapport';
    }

    /**
     * Formate une date SQL pour le nom de fichier.
     */
    private function dateTime(string $value, string $format): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }

        $timestamp = strtotime($value);
        if ($timestamp === false) {
            return $this->slug($value);
        }

        return date($format, $timestamp);
    }
}
