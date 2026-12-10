<?php

namespace App\Services;

use App\Models\Settings;
/**
 * SERVICE — Réglages d'impression du ticket.
 *
 * Centralise la résolution des 3 réglages utilisés à l'impression :
 *   - `paper_type`           : format de papier (80mm / 57mm / A4 / ...)
 *   - `receipt_padding_*`    : espacement des articles (en mm), par format
 *   - `receipt_font_weight_*` : épaisseur du texte (400/500/600/700), par format
 *
 * ⚠️ POURQUOI UN SERVICE ?
 *   L'impression est un chemin CRITIQUE : le caissier clique et attend.
 *   Ces réglages ne changent qu'à l'ouverture de la page, il est donc
 *   ABSURDE de les récupérer par une requête HTTP à chaque impression
 *   (~100 ms de latence par requête, en série).
 *
 *   On les résout donc CÔTÉ SERVEUR (1 lecture SQL par clé, en base) et on
 *   les injecte dans le HTML (cf. `PRINT_SETTINGS` dans `layout/header.php`).
 *   Le JS les lit alors sans aucune requête.
 *
 *   L'API `/api/settings/receipt-font-weight` reste disponible pour les
 *   pages SANS layout serveur (ex. `/facture-client`, publique) et l'app
 *   mobile.
 *
 * ⚠️ L'épaisseur du texte n'a de sens que pour les formats thermiques
 *    (57mm / 80mm) : sur A4, le texte est déjà net (imprimante laser).
 */
class PrintSettingsService
{
    /** Poids de police acceptés. */
    public const FONT_WEIGHTS = [400, 500, 600, 700];

    /** Poids par défaut : le gras, le plus lisible sur papier thermique. */
    public const DEFAULT_FONT_WEIGHT = 700;

    /** Padding par défaut (en mm) : ~1mm d'espace vertical. */
    public const DEFAULT_PADDING = ['h' => 0.0, 'v' => 1.0];

    /** @var SettingsReader */
    private $settingsModel;

    public function __construct(?SettingsReader $settingsModel = null)
    {
        $this->settingsModel = $settingsModel ?: new Settings();
    }

    /**
     * Format de papier configuré.
     */
    public function paperType(?int $shopId = null): string
    {
        try {
            $value = $this->settingsModel->get('paper_type', $shopId);
        } catch (\Exception $e) {
            return '80mm';
        }

        return ($value === null || $value === '') ? '80mm' : (string)$value;
    }

    /**
     * Épaisseur du texte pour un format donné.
     * Repli : DEFAULT_FONT_WEIGHT (700).
     */
    public function fontWeight(string $format, ?int $shopId = null): int
    {
        if (!in_array($format, ['57mm', '80mm'], true)) {
            return self::DEFAULT_FONT_WEIGHT;
        }

        try {
            $raw = $this->settingsModel->get('receipt_font_weight_' . $format, $shopId);
        } catch (\Exception $e) {
            return self::DEFAULT_FONT_WEIGHT;
        }

        if ($raw === null || $raw === '') {
            return self::DEFAULT_FONT_WEIGHT;
        }

        $weight = (int)$raw;

        return in_array($weight, self::FONT_WEIGHTS, true) ? $weight : self::DEFAULT_FONT_WEIGHT;
    }

    /**
     * Padding (h/v en mm) pour un format donné.
     */
    public function padding(string $format, ?int $shopId = null): array
    {
        $defaults = self::DEFAULT_PADDING;

        if (!in_array($format, ['57mm', '80mm'], true)) {
            return $defaults;
        }

        try {
            $raw = $this->settingsModel->get('receipt_padding_' . $format, $shopId);
        } catch (\Exception $e) {
            return $defaults;
        }

        $decoded = ($raw === null || $raw === '') ? null : json_decode((string)$raw, true);

        if (!is_array($decoded) || !isset($decoded['h'], $decoded['v'])) {
            return $defaults;
        }

        return [
            'h' => (float)$decoded['h'],
            'v' => (float)$decoded['v'],
        ];
    }

    /**
     * TOUS les réglages d'impression, prêts à être injectés en JSON.
     *
     * @return array{paperType: string, receiptFontWeight: array, receiptPadding: array}
     */
    public function all(?int $shopId = null): array
    {
        $paperType = $this->paperType($shopId);

        return [
            'paperType' => $paperType,
            'receiptFontWeight' => [
                '57mm' => $this->fontWeight('57mm', $shopId),
                '80mm' => $this->fontWeight('80mm', $shopId),
            ],
            'receiptPadding' => [
                '57mm' => $this->padding('57mm', $shopId),
                '80mm' => $this->padding('80mm', $shopId),
            ],
        ];
    }
}
