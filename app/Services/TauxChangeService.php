<?php

namespace App\Services;

/**
 * TauxChangeService
 *
 * Resout le taux de change EFFECTIF du POS : le taux qui est affiche sur les
 * tickets, calcule par la calculatrice de caisse, et envoye a la DGI.
 *
 * DEUX SOURCES POSSIBLES
 * ----------------------
 *   - `dgi`        : le taux officiel du jour, publie par la DGI (par defaut).
 *                    C'est le comportement historique du POS.
 *   - `super_admin` : le taux fixe par le super_admin pour toute l'enseigne.
 *                    Dans ce mode, le taux n'est PAS officiel : il ne doit
 *                    donc PAS etre affiche sur les documents de facturation.
 *
 * DECISION DU SUPER_ADMIN
 * ----------------------
 * La configuration vit dans la table `settings` (`setting_key` + `shop_id`),
 * comme les parametres du programme de fidelite :
 *   - `taux_change_source`       : 'dgi' | 'super_admin'
 *   - `taux_change_super_admin`  : le taux saisi (1 USD = X Fc)
 *
 * ⚠️ Ces deux cles sont GLOBALES (`shop_id IS NULL`) : le super_admin decide
 *    pour toute l'enseigne. Une ligne par boutique masquerait la valeur
 *    globale (cf. `Settings::get($key, $shopId)` qui lit d'abord la ligne de
 *    boutique). La porte d'ecriture est `TauxChangeController::update()`,
 *    reserve au super_admin (cf. `SettingsController::PARAMETRES_GLOBAUX`).
 *
 * CE QUE LE TAUX NE TOUCHE PAS
 * ---------------------------
 * Le taux ne modifie AUCUN montant en francs : le TTC facturé reste celui que
 * la DGI renvoie (`DgiAmountsService::apply`). Il ne change que :
 *   - l'equivalent en USD affiche ;
 *   - le champ `rate` envoye a la DGI.
 *
 * METHODE PURE
 * ------------
 * `resolve()` ne fait AUCUNE lecture BDD et aucun appel reseau : elle prend
 * la configuration et le taux officiel en parametres. Elle est donc testable
 * unitairement (cf. `tests/Unit/TauxChangeServiceTest.php`).
 */
class TauxChangeService
{
    /** Source officielle : le taux du jour publie par la DGI. */
    public const SOURCE_DGI = 'dgi';

    /** Source house : le taux fixe par le super_admin pour l'enseigne. */
    public const SOURCE_SUPER_ADMIN = 'super_admin';

    /** Cles de configuration (table `settings`, `shop_id IS NULL`). */
    public const KEY_SOURCE = 'taux_change_source';
    public const KEY_RATE = 'taux_change_super_admin';

    /**
     * Bornes de saisie (garde-fou anti-typo).
     *
     * Un taux hors de ces bornes est refuse a l'ecriture ET a la lecture :
     * un `0` provoquerait une division par zero (`total / USD_RATE` ->
     * `Infinity`), un `1` des montants absurdes.
     */
    public const MIN_RATE = 1000.0;
    public const MAX_RATE = 10000.0;

    /**
     * Resout le taux effectif (METHODE PURE).
     *
     * @param array{0:string,1:string|null} $config [source, taux super_admin]
     * @param float|null $officialRate Taux officiel du jour (null = indisponible)
     *
     * @return array{
     *   rate:float, source:string, show_on_invoice:bool,
     *   rate_changed:bool, date:string|null, label:string
     * }
     */
    public function resolve(array $config, ?float $officialRate): array
    {
        $source = $this->normalizeSource($config[0] ?? null);
        $houseRate = isset($config[1]) && $config[1] !== null && $config[1] !== ''
            ? (float) $config[1]
            : null;

        // ── Source « super_admin » ──────────────────────────────────
        // Le taux du super_admin prime, mais seulement s'il est exploitable.
        // Sinon on retombe sur le taux officiel : mieux vaut un ticket au
        // taux du jour qu'un ticket sans taux.
        if ($source === self::SOURCE_SUPER_ADMIN && $this->isRateUsable($houseRate)) {
            return [
                'rate'           => round((float) $houseRate, 2),
                'source'         => self::SOURCE_SUPER_ADMIN,
                // Un taux non officiel ne figure pas sur un document fiscal.
                'show_on_invoice' => false,
                // Le flag `rate_changed` previent l'API distante que le taux
                // transmis n'est pas le taux officiel du jour.
                'rate_changed'   => true,
                'date'           => null,
                'label'          => 'taux super_admin',
            ];
        }

        // ── Source « dgi » (defaut, et repli du mode super_admin) ───
        $rate = $officialRate !== null && $officialRate > 0 ? (float) $officialRate : 0.0;

        return [
            'rate'            => round($rate, 2),
            'source'          => self::SOURCE_DGI,
            'show_on_invoice' => true,
            'rate_changed'    => false,
            'date'            => null,
            'label'           => 'taux DGI du jour',
        ];
    }

    /**
     * Charge la configuration depuis la base (cote serveur).
     *
     * @return array{0:string,1:string|null} [source, taux super_admin]
     */
    public function loadConfig(): array
    {
        $settings = new \App\Models\Settings();

        // Lecture GLOBALE : `shop_id IS NULL`. Le taux du super_admin vaut
        // pour toutes les boutiques (cf. `Settings::get($key, null)`).
        $source = (string) ($settings->get(self::KEY_SOURCE, null) ?? '');
        $rate   = $settings->get(self::KEY_RATE, null);

        return [
            $this->normalizeSource($source),
            $rate !== null && $rate !== '' ? (string) $rate : null,
        ];
    }

    /**
     * Resout le taux effectif en s'appuyant sur la configuration en base.
     *
     * @param float|null $officialRate Taux officiel (null = on tente le reseau)
     */
    public function resolveCurrent(?float $officialRate = null): array
    {
        if ($officialRate === null) {
            $official = (new OfficialCurrencyService())->getRate();
            $officialRate = $official !== null ? (float) $official['rate'] : null;
        }

        return $this->resolve($this->loadConfig(), $officialRate);
    }

    /**
     * Le taux saisi est-il exploitable ?
     */
    public function isRateUsable(?float $rate): bool
    {
        if ($rate === null) {
            return false;
        }

        return $rate >= self::MIN_RATE && $rate <= self::MAX_RATE;
    }

    /**
     * Normalise la source : toute valeur inconnue retombe sur `dgi`.
     *
     * Fail-safe : une configuration corrompue ne doit JAMAIS sortir un taux
     * maison non voulu sur les documents.
     */
    private function normalizeSource(?string $source): string
    {
        $source = strtolower(trim((string) $source));

        return $source === self::SOURCE_SUPER_ADMIN
            ? self::SOURCE_SUPER_ADMIN
            : self::SOURCE_DGI;
    }
}
