<?php

namespace App\Controllers;

use App\Core\TaxGroups;
use App\Models\Tax;

class TaxController extends Controller
{
    private $taxModel;

    public function __construct()
    {
        $this->taxModel = new Tax();
    }

    // GET /api/taxes - Récupérer toutes les taxes
    public function index()
    {
        if (!$this->requireAuth()) {
            return;
        }
        $this->json($this->taxModel->getAll());
    }

    /**
     * Une étiquette est-elle interdite à la CRÉATION ?
     *
     * Deux cas, tous deux dictés par `docs/FACNO_Groupes_de_Taxation_v2.0.pdf` :
     *   - A..S : la nomenclature officielle. Une taxe personnalisée qui
     *     réutiliserait une lettre officielle produirait DEUX lignes pour la
     *     même lettre, et `ProductImportService::resolveTaxId()` prend la
     *     première trouvée → un produit importé peut être rattaché à la
     *     mauvaise taxe, sans erreur visible.
     *   - T..Z : réservés par la DGI pour des évolutions futures.
     *
     * @return string|null Message d'erreur, ou null si l'étiquette est libre.
     */
    private function etiquetteInterdite(?string $etiquette): ?string
    {
        if (TaxGroups::isOfficial($etiquette)) {
            return 'Cette étiquette fait partie de la nomenclature officielle DGI (A à S) : '
                 . 'elle ne peut pas être réutilisée par une taxe personnalisée.';
        }

        if (TaxGroups::isReserved($etiquette)) {
            return 'Les groupes T à Z sont réservés par la DGI pour des évolutions futures : '
                 . 'ils ne peuvent pas être créés.';
        }

        return null;
    }

    // POST /api/taxes - Créer une taxe
    public function create()
    {
        if (!$this->requireAdmin()) {
            return;
        }

        // Supporte application/x-www-form-urlencoded ($_POST) ou JSON (php://input)
        $raw = file_get_contents('php://input');
        $json = $raw !== '' ? json_decode($raw, true) : null;
        $input = (!empty($_POST)) ? $_POST : (is_array($json) ? $json : []);

        $groupe = isset($input['groupe_taxe']) ? $this->sanitaze($input['groupe_taxe']) : '';
        $etiquette = isset($input['etiquette']) ? $this->sanitaze($input['etiquette']) : '';
        $taux = isset($input['taux']) ? $input['taux'] : null;
        $description = isset($input['description']) ? $this->sanitaze($input['description']) : '';

        if (empty($groupe) || empty($etiquette) || $taux === null || !is_numeric($taux)) {
            self::status(400)->json(['error' => 'Veuillez remplir tous les champs obligatoires avec des valeurs valides']);
            return;
        }

        $erreur = $this->etiquetteInterdite($etiquette);
        if ($erreur !== null) {
            self::status(403)->json(['error' => $erreur]);
            return;
        }

        $taux = (float)$taux;
        if ($taux < 0 || $taux > 100) {
            self::status(400)->json(['error' => 'Le taux de taxe doit être compris entre 0 et 100']);
            return;
        }

        try {
            $this->taxModel->create([
                'groupe_taxe' => $groupe,
                'etiquette' => $etiquette,
                'description' => $description,
                'taux' => $taux,
            ]);
            $this->json(['success' => true, 'message' => 'Taxe créée avec succès']);
        } catch (\Exception $e) {
            self::status(500)->json(['error' => 'Erreur lors de la création : ' . $e->getMessage()]);
        }
    }

    // POST /api/taxes/update - Modifier une taxe
    public function update()
    {
        if (!$this->requireAdmin()) {
            return;
        }

        $raw = file_get_contents('php://input');
        $json = $raw !== '' ? json_decode($raw, true) : null;
        $input = (!empty($_POST)) ? $_POST : (is_array($json) ? $json : []);

        $id = isset($input['id']) ? (int)$input['id'] : 0;

        if ($id <= 0) {
            self::status(400)->json(['error' => 'ID de taxe invalide']);
            return;
        }

        $taxe = $this->taxModel->findById($id);
        if (!is_array($taxe)) {
            self::status(404)->json(['error' => 'Taxe introuvable']);
            return;
        }

        // Protection des taxes OFFICIELLES, par ÉTIQUETTE et non par id.
        //
        // ⚠️ L'ancien garde `id <= 16` était faux depuis la FACNO v2.0 : il
        // protégeait A..P (16 lignes) mais laissait Q, R et S — des groupes
        // OFFICIELS — modifiables et supprimables, et il protégeait à tort
        // toute taxe personnalisée qui aurait reçu un petit id. Les id ne
        // sont pas stables d'une base à l'autre, la lettre l'est.
        if (TaxGroups::isOfficial($taxe['etiquette'] ?? null)) {
            self::status(403)->json(['error' => 'Impossible de modifier un groupe de taxation officiel de la DGI']);
            return;
        }

        $groupe = isset($input['groupe_taxe']) ? $this->sanitaze($input['groupe_taxe']) : '';
        $etiquette = isset($input['etiquette']) ? $this->sanitaze($input['etiquette']) : '';
        $taux = isset($input['taux']) ? $input['taux'] : null;
        $description = isset($input['description']) ? $this->sanitaze($input['description']) : '';

        if (empty($groupe) || empty($etiquette) || $taux === null || !is_numeric($taux)) {
            self::status(400)->json(['error' => 'Veuillez remplir tous les champs obligatoires avec des valeurs valides']);
            return;
        }

        // Une taxe personnalisée ne peut pas non plus DEVENIR officielle.
        $erreur = $this->etiquetteInterdite($etiquette);
        if ($erreur !== null) {
            self::status(403)->json(['error' => $erreur]);
            return;
        }

        $taux = (float)$taux;
        if ($taux < 0 || $taux > 100) {
            self::status(400)->json(['error' => 'Le taux doit être compris entre 0 et 100']);
            return;
        }

        try {
            $this->taxModel->update($id, [
                'groupe_taxe' => $groupe,
                'etiquette' => $etiquette,
                'description' => $description,
                'taux' => $taux,
            ]);
            $this->json(['success' => true, 'message' => 'Taxe modifiée avec succès']);
        } catch (\Exception $e) {
            self::status(500)->json(['error' => 'Erreur lors de la modification : ' . $e->getMessage()]);
        }
    }

    // POST /api/taxes/delete - Supprimer une taxe
    public function delete()
    {
        if (!$this->requireAdmin()) {
            return;
        }

        $raw = file_get_contents('php://input');
        $json = $raw !== '' ? json_decode($raw, true) : null;
        $input = (!empty($_POST)) ? $_POST : (is_array($json) ? $json : []);

        $id = isset($input['id']) ? (int)$input['id'] : 0;

        if ($id <= 0) {
            self::status(400)->json(['error' => 'ID de taxe invalide']);
            return;
        }

        $taxe = $this->taxModel->findById($id);
        if (!is_array($taxe)) {
            self::status(404)->json(['error' => 'Taxe introuvable']);
            return;
        }

        // Même règle que pour la modification : c'est l'ÉTIQUETTE qui décide.
        if (TaxGroups::isOfficial($taxe['etiquette'] ?? null)) {
            self::status(403)->json(['error' => 'Impossible de supprimer un groupe de taxation officiel de la DGI']);
            return;
        }

        try {
            // Vérifier s'il y a des produits associés
            $productCount = $this->taxModel->countProducts($id);
            if ($productCount > 0) {
                self::status(400)->json([
                    'error' => "Cette taxe ne peut pas être supprimée car elle est associée à {$productCount} produit(s).",
                ]);
                return;
            }

            $this->taxModel->delete($id);
            $this->json(['success' => true, 'message' => 'Taxe supprimée avec succès']);
        } catch (\Exception $e) {
            self::status(500)->json(['error' => 'Erreur lors de la suppression : ' . $e->getMessage()]);
        }
    }
}
