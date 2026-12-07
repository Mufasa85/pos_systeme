<?php

namespace App\Controllers;

use App\Models\Fidelite;
use App\Services\FideliteService;

/**
 * FideliteController
 *
 * API du systeme de fidelite.
 *
 * Deux responsibilities :
 *   1. INFORMER la caisse : quel est le solde du client, combien de points
 *      peut-il utiliser sur CE panier (le plafond depend du montant du
 *      panier, que seul le front connait au moment de la saisie) ;
 *   2. SUIVRE : la liste des comptes, l'historique des mouvements, les
 *      indicateurs du programme (dont le passif).
 *
 * ⚠️ Cette API ne Decide JAMAIS d'un solde : elle l'EXPOSE. La deduction
 *    reelle se fait dans `SaleController::create()`, au moment de la vente,
 *    dans la meme transaction (cf. le bloc « Fidélité »).
 */
class FideliteController extends Controller
{
    private $fidelite;

    public function __construct()
    {
        $this->fidelite = new Fidelite();
    }

    /**
     * GET /api/fidelite/solde?client_id=X&ht=76000
     *
     * Solde du client + nombre maximal de points utilisables sur un panier
     * de HT `$ht` (le plafond est proportionnel au montant du panier).
     *
     * @return void
     */
    public function solde(): void
    {
        header('Content-Type: application/json');

        if (!$this->requireAuth()) {
            return;
        }

        $clientId = (int) ($_GET['client_id'] ?? 0);
        if ($clientId <= 0) {
            $this->status(400)->json([
                'success' => false,
                'message' => 'client_id manquant',
            ]);
            return;
        }

        $params = $this->fidelite->getParametres();
        $service = new FideliteService();

        // Le HT du panier : c'est lui qui determine le plafond. Il est
        // fourni par le front (c'est le seul qui connait le panier en cours).
        $ht = (float) ($_GET['ht'] ?? 0);
        $solde = $this->fidelite->getSolde($clientId);

        $pointsMax = $service->pointsMaxUtilisables(
            $solde,
            $ht,
            $params['valeur_point'],
            $params['plafond_pct']
        );

        // Date d'expiration du solde (NULL = pas d'expiration).
        $compte = $this->fidelite->getCompte($clientId);
        $expireLe = $compte['expire_le'] ?? null;

        $this->json([
            'success'      => true,
            'actif'        => $params['actif'],
            'client_id'    => $clientId,
            'solde_points' => $solde,
            'valeur_point_fc' => $params['valeur_point'],
            'seuil_fc'     => $params['seuil'],
            'plafond_pct'  => $params['plafond_pct'],
            'expire_mois'  => $params['expire_mois'],
            'expire_le'    => $expireLe,
            'ht'           => $ht,
            'points_max'   => $pointsMax,
            'valeur_max_fc' => $service->valeurPoints($pointsMax, $params['valeur_point']),
        ]);
    }

    /**
     * GET /api/fidelite/client/code?code=FID-XXXXXXXX
     *
     * Recherche un client par son code de carte de fidelite (scanner au
     * comptoir, ou saisie manuelle).
     *
     * @return void
     */
    public function clientParCode(): void
    {
        header('Content-Type: application/json');

        if (!$this->requireAuth()) {
            return;
        }

        $code = (string) ($_GET['code'] ?? '');
        $client = $this->fidelite->findClientParCode($code);

        if (!$client) {
            $this->status(404)->json([
                'success' => false,
                'message' => 'Aucune carte de fidelite pour ce code',
            ]);
            return;
        }

        $this->json([
            'success' => true,
            'client'  => $client,
            'solde_points' => $this->fidelite->getSolde((int) $client['id']),
        ]);
    }

    /**
     * GET /api/fidelite/comptes?limit=50&offset=0
     *
     * Liste des comptes de fidelite (suivi), du plus gros solde au plus
     * petit. Le solde est GLOBAL : le filtre `shop_id` ne porte que sur la
     * boutique du DERNIER mouvement.
     *
     * @return void
     */
    public function comptes(): void
    {
        header('Content-Type: application/json');

        if (!$this->requireAuth()) {
            return;
        }

        $limit  = min(200, max(1, (int) ($_GET['limit'] ?? 50)));
        $offset = max(0, (int) ($_GET['offset'] ?? 0));

        // Un caissier voit les comptes de SA boutique ; le super_admin peut
        // filtrer sur une boutique precis (comme /pages-bloquees).
        $shopId = null;
        if ($this->isSuperAdmin()) {
            $shopId = isset($_GET['shop_id']) && $_GET['shop_id'] !== ''
                ? (int) $_GET['shop_id']
                : null;
        } else {
            $shopId = $this->getShopId();
        }

        $comptes = $this->fidelite->getComptes($shopId, $limit, $offset);
        $total = $this->fidelite->countComptes($shopId);
        $stats = $this->fidelite->getStats();

        $this->json([
            'success' => true,
            'comptes' => $comptes,
            'total'   => $total,
            'limit'   => $limit,
            'offset'  => $offset,
            'stats'   => $stats,
            'parametres' => $this->fidelite->getParametres(),
        ]);
    }

    /**
     * GET /api/fidelite/client/[i:id]/mouvements
     *
     * Historique des mouvements de points d'un client.
     *
     * @param array $params
     *
     * @return void
     */
    public function mouvements($params = []): void
    {
        header('Content-Type: application/json');

        if (!$this->requireAuth()) {
            return;
        }

        $clientId = (int) ($params['id'] ?? 0);
        if ($clientId <= 0) {
            $this->status(400)->json([
                'success' => false,
                'message' => 'ID client manquant',
            ]);
            return;
        }

        $limit  = min(200, max(1, (int) ($_GET['limit'] ?? 50)));
        $offset = max(0, (int) ($_GET['offset'] ?? 0));

        $mouvements = $this->fidelite->getMouvements($clientId, $limit, $offset);
        $total = $this->fidelite->countMouvements($clientId);

        $this->json([
            'success'      => true,
            'client_id'    => $clientId,
            'mouvements'   => $mouvements,
            'total'        => $total,
            'limit'        => $limit,
            'offset'       => $offset,
            'solde_points' => $this->fidelite->getSolde($clientId),
            'parametres'   => $this->fidelite->getParametres(),
        ]);
    }

    /**
     * POST /api/fidelite/parametres
     *
     * Enregistre les parametres du programme.
     *
     * ⚠️ Les parametres sont GLOBAUX (societe) : ils sont ecrits avec
     *    `shop_id IS NULL`. Les points sont utilizables dans tous les
     *    magasins, donc la valeur du point doit etre identique partout.
     *    Ecrire une ligne par boutique desactiverait le fallback de
     *    `Settings::get()` et chaque magasin aurait sa propre valeur.
     *
     * ⚠️ RESERVE AU SUPER_ADMIN, comme les autres decisions d'enseigne.
     *    Un `admin` (auto-manager d'UNE boutique) pourrait sinon changer
     *    le taux de retour de TOUTE l'enseigne, et donc la valeur du passif
     *    fidelite de tous les magasins.
     *
     * Body : { seuil_fc, valeur_point_fc, plafond_pct, expire_mois, actif }
     *
     * @return void
     */
    public function updateParametres(): void
    {
        header('Content-Type: application/json');

        if (!$this->requireSuperAdmin()) {
            return;
        }

        $raw = (isset($GLOBALS['__BODY__']))
            ? (string) $GLOBALS['__BODY__']
            : (string) file_get_contents('php://input');
        $json = $raw !== '' ? json_decode($raw, true) : null;
        $input = (!empty($_POST)) ? $_POST : (is_array($json) ? $json : []);

        if (empty($input)) {
            $this->status(400)->json([
                'success' => false,
                'message' => 'Aucune donnee fournie',
            ]);
            return;
        }

        $settings = new \App\Models\Settings();

        try {
            if (array_key_exists('seuil_fc', $input)) {
                $seuil = (int) $input['seuil_fc'];
                if ($seuil < 1) {
                    $this->status(422)->json([
                        'success' => false,
                        'message' => 'Le seuil doit etre superieur ou egal a 1 Fc.',
                    ]);
                    return;
                }
                $settings->set('fidelite_seuil_fc', (string) $seuil, null);
            }

            if (array_key_exists('valeur_point_fc', $input)) {
                $valeur = (float) $input['valeur_point_fc'];
                if ($valeur <= 0) {
                    $this->status(422)->json([
                        'success' => false,
                        'message' => 'La valeur du point doit etre superieure a 0.',
                    ]);
                    return;
                }
                $settings->set('fidelite_valeur_point_fc', (string) $valeur, null);
            }

            if (array_key_exists('plafond_pct', $input)) {
                $plafond = (float) $input['plafond_pct'];
                if ($plafond < 0 || $plafond > 100) {
                    $this->status(422)->json([
                        'success' => false,
                        'message' => 'Le plafond doit etre compris entre 0 et 100 %.',
                    ]);
                    return;
                }
                $settings->set('fidelite_plafond_pct', (string) $plafond, null);
            }

            if (array_key_exists('expire_mois', $input)) {
                $expireMois = (int) $input['expire_mois'];
                if ($expireMois < 0 || $expireMois > 60) {
                    $this->status(422)->json([
                        'success' => false,
                        'message' => 'La validite des points doit etre comprise entre 0 (pas d expiration) et 60 mois.',
                    ]);
                    return;
                }
                $settings->set('fidelite_expire_mois', (string) $expireMois, null);
            }

            if (array_key_exists('actif', $input)) {
                $actif = (string) ($input['actif'] ? '1' : '0');
                $settings->set('fidelite_active', $actif, null);
            }
        } catch (\Exception $e) {
            $this->status(500)->json([
                'success' => false,
                'message' => 'Erreur : ' . $e->getMessage(),
            ]);
            return;
        }

        $this->logAudit('update', 'fidelite_parametres', null, [
            'seuil_fc'        => $input['seuil_fc'] ?? null,
            'valeur_point_fc' => $input['valeur_point_fc'] ?? null,
            'plafond_pct'     => $input['plafond_pct'] ?? null,
            'expire_mois'     => $input['expire_mois'] ?? null,
            'actif'           => $input['actif'] ?? null,
        ]);

        $this->json([
            'success'     => true,
            'message'     => 'Parametres de fidelite enregistres',
            'parametres'  => $this->fidelite->getParametres(),
        ]);
    }

    /**
     * POST /api/fidelite/carte/[i:id]
     *
     * Attribue (ou regenere) un code de carte de fidelite a un client.
     *
     * @param array $params
     *
     * @return void
     */
    public function attribuerCarte($params = []): void
    {
        header('Content-Type: application/json');

        if (!$this->requireAuth()) {
            return;
        }

        $clientId = (int) ($params['id'] ?? 0);
        if ($clientId <= 0) {
            $this->status(400)->json([
                'success' => false,
                'message' => 'ID client manquant',
            ]);
            return;
        }

        $code = $this->fidelite->attribuerCode($clientId);

        if ($code === null) {
            $this->status(422)->json([
                'success' => false,
                'message' => 'Impossible d attribuer un code de carte a ce client.',
            ]);
            return;
        }

        $this->logAudit('update', 'fidelite_carte', $clientId, [
            'code' => $code,
        ]);

        $this->json([
            'success' => true,
            'message' => 'Carte de fidelite attribuee',
            'code'    => $code,
        ]);
    }
}
