<?php

namespace App\Services;

/**
 * OfficialCurrencyService
 *
 * Taux de change OFFICIEL : 1 USD = X Fc, publie par la DGI via l'API OSAT
 * (`https://osat-energie.com/dgi/currency/index.php`).
 *
 * ROLE DANS LE PROJET
 * -------------------
 * Ce service est la SEULE source du taux officiel. Il est consomme par :
 *   - `TauxChangeService` : le taux qui doit etre affiche/emis (officiel
 *     OU taux house du super_admin) ;
 *   - `PayrollExchangeRateService` : le bareme IRT, qui doit TOUJOURS rester
 *     sur le taux officiel (un taux maison ne doit pas changer l'IRT).
 *
 * ⚠️ Le proxy `GET /api/currency` (routes/api.php) n'est PAS modifie : il
 *    reste le point d'entree historique du front. Il continue de lire l'API
 *    OSAT en direct.
 *
 * CACHE
 * -----
 * Le taux bouge peu : on le memorise en SESSION 6 heures. Sans ce cache,
 * chaque emission de facture (et chaque lecture du bareme IRT) declencherait
 * un appel reseau vers OSAT.
 *
 * DEGRADATION
 * -----------
 * Si l'API est injoignable, on renvoie `null` (le caller applique son repli)
 * plutot que de lever : le POS ne doit jamais planter faute de reseau.
 */
class OfficialCurrencyService
{
    private const API_URL = 'https://osat-energie.com/dgi/currency/index.php';
    private const SESSION_KEY = 'official_currency_rate_cache';
    private const CACHE_TTL = 21600; // 6 heures
    private const HTTP_TIMEOUT = 5;   // secondes

    /**
     * Taux officiel, avec lecture reseau si le cache est vide ou perime.
     *
     * @return array{rate:float, date:string|null}|null null = indisponible
     */
    public function getRate(): ?array
    {
        $cached = $this->cachedRate();
        if ($cached !== null) {
            return $cached;
        }

        $fresh = $this->fetchRate();
        if ($fresh !== null) {
            $this->storeRate($fresh['rate'], $fresh['date']);
            return $fresh;
        }

        return null;
    }

    /**
     * Taux officiel SANS appel reseau (cache session uniquement).
     *
     * Utilise par le proxy DGI (`POST /api/dgi`) : le serveur doit pouvoir
     * remplacer le taux envoye par le navigateur sans adds de latence a chaque
     * emission de facture.
     */
    public function getCachedRate(): ?array
    {
        return $this->cachedRate();
    }

    /**
     * Taux officiel en flottant, ou `null` si indisponible.
     */
    public function getRateValue(): ?float
    {
        $rate = $this->getRate();
        return $rate !== null ? (float) $rate['rate'] : null;
    }

    /**
     * Taux officiel mis en cache en session (s'il est encore valide).
     *
     * @return array{rate:float, date:string|null}|null
     */
    private function cachedRate(): ?array
    {
        if (empty($_SESSION[self::SESSION_KEY]) || !is_array($_SESSION[self::SESSION_KEY])) {
            return null;
        }

        $cache = $_SESSION[self::SESSION_KEY];

        if ((int) ($cache['expires_at'] ?? 0) < time()) {
            return null;
        }

        $rate = (float) ($cache['rate'] ?? 0);
        if ($rate <= 0) {
            return null;
        }

        return [
            'rate' => $rate,
            'date' => $cache['date'] ?? null,
        ];
    }

    /**
     * Memorise le taux officiel en session.
     */
    private function storeRate(float $rate, ?string $date): void
    {
        $_SESSION[self::SESSION_KEY] = [
            'rate'       => $rate,
            'date'       => $date,
            'expires_at' => time() + self::CACHE_TTL,
        ];
    }

    /**
     * Interroge l'API OSAT.
     *
     * La reponse est un tableau : [{"type":"USD","date":…,"rate":…}, …].
     *
     * @return array{rate:float, date:string|null}|null
     */
    private function fetchRate(): ?array
    {
        $context = stream_context_create([
            'http' => [
                'timeout' => self::HTTP_TIMEOUT,
                'header'  => 'Accept: application/json',
            ],
        ]);

        $body = @file_get_contents(self::API_URL, false, $context);
        if ($body === false || $body === '') {
            return null;
        }

        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            return null;
        }

        $list = array_is_list($decoded) ? $decoded : [$decoded];

        foreach ($list as $entry) {
            if (!is_array($entry)) {
                continue;
            }

            $type = strtoupper((string) ($entry['type'] ?? ''));
            if ($type !== '' && $type !== 'USD') {
                continue;
            }

            $rate = (float) ($entry['rate'] ?? 0);
            if ($rate > 0) {
                $date = trim((string) ($entry['date'] ?? ''));

                return [
                    'rate' => $rate,
                    'date' => $date !== '' ? $date : null,
                ];
            }
        }

        return null;
    }
}
