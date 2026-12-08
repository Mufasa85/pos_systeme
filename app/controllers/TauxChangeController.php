<?php

namespace App\Controllers;

use App\Services\OfficialCurrencyService;
use App\Services\TauxChangeService;

/**
 * TauxChangeController
 *
 * API de la source du taux de change.
 *
 *   GET  /api/taux-change  -> le taux EFFECTIF (toutes les sources)
 *   POST /api/taux-change  -> la configuration (RESERVE AU SUPER_ADMIN)
 *
 * QUI PEUT CHANGER LE TAUX ?
 * ---------------------------
 * Uniquement le `super_admin`, comme les autres decisions d'enseigne (cf.
 * `FideliteController::updateParametres`, meme regle et meme raison : un
 * `admin` (auto-manager d'UNE boutique) ne decide pas du taux de toute
 * l'enseigne).
 *
 * Le taux est GLOBAL (toutes les boutiques) : il est ecrit avec
 * `shop_id IS NULL` (cf. `Settings::set($key, $value, null)`).
 *
 * CE QUE LE POST N'ACCEPTE PAS
 * ---------------------------
 * - une source inconnue -> refuse (400) ;
 * - un taux hors bornes (< 1 000 ou > 10 000) -> refuse (422) ;
 * - un taux <= 0 -> refuse (422) ;
 * - un super_admin qui passe la source a `super_admin` SANS saisir de taux
 *   -> refuse (422) : on ne veut pas un mode actif sans taux.
 */
class TauxChangeController extends Controller
{
    private $tauxService;

    public function __construct()
    {
        $this->tauxService = new TauxChangeService();
    }

    /**
     * GET /api/taux-change
     *
     * Le taux EFFECTIF, tel que les ecrans doivent l'afficher.
     *
     * Lecture : toute session authentifiee (le caissier doit connaitre le
     * taux qu'il manipule). Ecriture : super_admin uniquement.
     *
     * @return void
     */
    public function index(): void
    {
        header('Content-Type: application/json');

        if (!$this->requireAuth()) {
            return;
        }

        $resolved = $this->tauxService->resolveCurrent();

        // La date du taux officiel n'est utile qu'en mode DGI (en mode
        // super_admin, le taux n'a pas de date officielle).
        if ($resolved['source'] === TauxChangeService::SOURCE_DGI) {
            $official = (new OfficialCurrencyService())->getRate();
            $resolved['date'] = $official['date'] ?? null;
        }

        $this->json([
            'success'         => true,
            'rate'            => $resolved['rate'],
            'source'          => $resolved['source'],
            'show_on_invoice' => $resolved['show_on_invoice'],
            'rate_changed'    => $resolved['rate_changed'],
            'date'            => $resolved['date'],
            'label'           => $resolved['label'],
        ]);
    }

    /**
     * Lit le corps de la requete : formulaire (POST) OU corps JSON.
     *
     * ⚠️ En CLI, `php://input` est VIDE (le corps n'existe pas sur une
     *    execution en ligne de commande). C'est pourquoi on lit aussi
     *    `$GLOBALS['__BODY__']` : c'est la convention du projet pour
     *    rendre un controleur pilotable depuis PHPUnit
     *    (cf. `FideliteController::updateParametres`).
     *
     * @return array<string, mixed>
     */
    private function readBody(): array
    {
        if (!empty($_POST)) {
            return $_POST;
        }

        $raw = (isset($GLOBALS['__BODY__']))
            ? (string) $GLOBALS['__BODY__']
            : (string) file_get_contents('php://input');

        if ($raw === '') {
            return [];
        }

        $json = json_decode($raw, true);

        return is_array($json) ? $json : [];
    }

    /**
     * POST /api/taux-change
     *
     * Body : { source: 'dgi'|'super_admin', rate: number }
     *
     * @return void
     */
    public function update(): void
    {
        header('Content-Type: application/json');

        if (!$this->requireSuperAdmin()) {
            return;
        }

        $input = $this->readBody();

        if (empty($input)) {
            $this->status(400)->json([
                'success' => false,
                'message' => 'Aucune donnee fournie',
            ]);
            return;
        }

        $source = strtolower(trim((string) ($input['source'] ?? '')));
        $hasRate = array_key_exists('rate', $input);

        if (!in_array($source, [TauxChangeService::SOURCE_DGI, TauxChangeService::SOURCE_SUPER_ADMIN], true)) {
            $this->status(400)->json([
                'success' => false,
                'message' => 'Source inconnue. Attendu : dgi ou super_admin.',
            ]);
            return;
        }

        $rate = null;
        if ($hasRate && $input['rate'] !== null && $input['rate'] !== '') {
            if (!is_numeric($input['rate'])) {
                $this->status(422)->json([
                    'success' => false,
                    'message' => 'Le taux doit etre un nombre.',
                ]);
                return;
            }

            $rate = (float) $input['rate'];

            if ($rate <= 0) {
                $this->status(422)->json([
                    'success' => false,
                    'message' => 'Le taux doit etre superieur a 0.',
                ]);
                return;
            }

            if (!$this->tauxService->isRateUsable($rate)) {
                $this->status(422)->json([
                    'success' => false,
                    'message' => sprintf(
                        'Le taux doit etre compris entre %s et %s Fc.',
                        number_format(TauxChangeService::MIN_RATE, 0, ',', ' '),
                        number_format(TauxChangeService::MAX_RATE, 0, ',', ' ')
                    ),
                ]);
                return;
            }
        }

        // Un mode « super_admin » sans taux ne peut pas etre active.
        if ($source === TauxChangeService::SOURCE_SUPER_ADMIN && $rate === null) {
            $this->status(422)->json([
                'success' => false,
                'message' => 'Un taux est obligatoire pour la source « super_admin ».',
            ]);
            return;
        }

        $settings = new \App\Models\Settings();

        try {
            // GLOBAL : `shop_id IS NULL`. Le taux vaut pour toute l'enseigne.
            $settings->set(TauxChangeService::KEY_SOURCE, $source, null);

            if ($rate !== null) {
                $settings->set(TauxChangeService::KEY_RATE, (string) $rate, null);
            }
        } catch (\Exception $e) {
            $this->status(500)->json([
                'success' => false,
                'message' => 'Erreur : ' . $e->getMessage(),
            ]);
            return;
        }

        $this->logAudit('update', 'taux_change', null, [
            'source' => $source,
            'rate'   => $rate,
        ]);

        $this->json([
            'success' => true,
            'message' => 'Source du taux de change enregistree.',
            'source'  => $source,
            'rate'    => $rate,
        ]);
    }
}
