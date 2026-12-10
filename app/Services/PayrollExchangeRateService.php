<?php

namespace App\Services;

/**
 * Taux de change USD → devise locale, pour le barème IRT.
 *
 * Le barème de l'IRT du classeur `Recap paie.xlsx` est libellé en USD
 * (seuils 162 000 / 1 800 000 / 3 600 000 / 6 543 000 USD), alors que la
 * paie du POS est en francs congolais. Il faut donc convertir l'assiette
 * imposable en USD avant d'appliquer le barème, puis convertir l'impôt
 * obtenu en Fc.
 *
 * ⚠️ Le classeur fige un taux à 2 658,7148 (à sa date d'édition). Le taux
 * réel est publié par l'API OSAT (`/dgi/currency/`), déjà proxifiée par
 * `GET /api/currency` pour la facture DGI. On le récupère ici, avec un cache
 * de session court (le taux bouge peu, mais pas tous les jours).
 *
 * Repli : le taux enregistré dans `payroll_settings.exchange_rate` si l'API
 * est injoignable — le calcul ne doit jamais planter faute de réseau.
 *
 * ⚠️ Taux OBLIGATOIREMENT OFFICIEL : le barème IRT est un barème fiscal.
 *    Le super_admin peut configurer un taux « maison » pour la caisse
 *    (cf. `TauxChangeService`), mais ce taux NE DOIT PAS toucher la paie :
 *    on delegate donc a `OfficialCurrencyService`, qui lit toujours l'API
 *    OSAT. Le cache de session est partage avec ce service.
 */
class PayrollExchangeRateService
{
    /**
     * Constantes conservees pour compatibilite (le cache de session vit
     * desormais dans `OfficialCurrencyService`).
     */
    private const API_URL = 'https://osat-energie.com/dgi/currency/index.php';
    private const SESSION_KEY = 'payroll_exchange_rate_cache';
    private const CACHE_TTL = 21600; // 6 heures

    /**
     * Retourne le taux USD → devise locale.
     *
     * @param float $fallback Taux de repli (celui des paramètres)
     */
    public function getRate(float $fallback = 1.0): float
    {
        // Le taux officiel est lu par le service dedie : une seule
        // implementation, un seul cache de session (cf. OfficialCurrencyService).
        $official = (new OfficialCurrencyService())->getRate();
        if ($official !== null) {
            return (float) $official['rate'];
        }

        // Réseau indisponible : on garde le taux paramétré (jamais 0).
        return $fallback > 0 ? $fallback : 1.0;
    }
}
