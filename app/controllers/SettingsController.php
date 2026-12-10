<?php

namespace App\Controllers;

use App\Models\Settings;
use App\Models\Shop;
use App\Services\ImageProcessor;

class SettingsController extends Controller
{
    /**
     * Paramètres GLOBAUX (societe) — exclus de l'écriture par boutique.
     *
     * ⚠️ Ces clés ne doivent JAMAIS être écrites avec un `shop_id` : elles
     *    portent une règle qui vaut pour toute l'enseigne (la valeur du
     *    point de fidélité, par exemple). Une ligne par boutique
     *    court-circuite le fallback de `Settings::get($key, $shopId)` et
     *    rend le calcul des points incohérent d'un magasin à l'autre.
     *
     *    Elles sont écrites par `FideliteController::updateParametres()`, qui
     *    force `shop_id = NULL`.
     */
    private const PARAMETRES_GLOBAUX = [
        'fidelite_seuil_fc',
        'fidelite_valeur_point_fc',
        'fidelite_plafond_pct',
        'fidelite_expire_mois',
        'fidelite_active',
        // ── Source du taux de change ────────────────────────────────
        // Le super_admin decide du taux pour TOUTE l'enseigne : ces deux
        // cles sont donc globales (shop_id IS NULL). Sans cette exclusion,
        // un `admin` pourrait ecrire une ligne PAR BOUTIQUE, qui masquerait
        // la valeur globale (cf. `Settings::get($key, $shopId)` qui lit
        // d'abord la ligne de boutique) : chaque magasin aurait alors son
        // propre taux.
        //
        // La seule porte d'ecriture est `TauxChangeController::update()`,
        // qui force `shop_id = NULL` et reserve l'ecriture au super_admin.
        'taux_change_source',
        'taux_change_super_admin',
    ];

    private $settingsModel;

    public function __construct()
    {
        $this->settingsModel = new Settings();
    }

    // GET /api/settings - Récupérer tous les paramètres
    public function index()
    {
        if (!$this->requireAuth()) {
            return;
        }

        $shopId = $this->getShopId();

        // Clés non liées au magasin (theme, paper_type, tax_rate, receipt_padding...)
        $settings = $this->settingsModel->getAll($shopId);

        // ── Source UNIQUE de l'identité émetteur ───────────────────────
        // Un super_admin affiche la SOCIÉTÉ (company_info), un utilisateur
        // de boutique affiche SA boutique. C'est la même règle que celle
        // appliquée à la facture imprimée et à l'app mobile
        // (cf. DgiTokenResolver::resolveIdentityEmitter).
        //
        // ⚠️ Avant, company_info n'était qu'un FALLBACK (« si vide ») : avec
        // un super_admin rattaché à une boutique, il voyait les infos de
        // SA boutique et jamais celles de la société.
        $emitter = (new \App\Services\DgiTokenResolver())->resolveIdentityEmitter(
            $shopId !== null ? (int)$shopId : null,
            $this->isSuperAdmin()
        );

        $shop    = $emitter['shop'] ?? null;
        $company = $emitter['company'] ?? null;

        // La boutique de SESSION (pas l'émetteur) : `shop_id` et
        // `service_type` décrivent le contexte de travail, pas l'identité
        // légale imprimée. Pour un super_admin, l'émetteur est la société
        // mais il reste rattaché à une boutique.
        $sessionShop = $shopId ? (new \App\Models\Shop())->findById((int)$shopId) : null;

        if ($shop) {
            $settings = array_merge($settings, [
                // Informations magasin
                'store_name'    => $shop['nom'] ?? '',
                'store_address' => $shop['adresse'] ?? '',
                'store_phone'   => $shop['telephone'] ?? '',
                'store_email'   => $shop['email'] ?? '',
                'store_ice'     => $shop['ice'] ?? '',
                'store_rccm'    => $shop['rccm'] ?? '',
                'store_isf'     => $shop['isf'] ?? '',
                'store_logo'    => !empty($shop['logo']) ? '/' . $shop['logo'] : '',

                // Informations POS
                'pdv'          => $shop['pdv'] ?? '',
                'nid'          => $shop['nid'] ?? '',
                'token'        => $shop['token'] ?? '',
                'port'         => $shop['port'] ?? '',
            ]);
        }

        // ⚠️ L'homologation DGI est toujours présente, quelle que soit la
        // source de l'identité (boutique OU société) : elle décide si le
        // magasin est assujéti à la TVA (cf. `isShopAssujeti()` côté JS,
        // qui verrouille le type de facture sur FV quand elle est fausse).
        //
        // Elle doit sortir de l'émetteur : pour un super_admin (source
        // 'company'), c'est l'homologation de la boutique qui porte la vente
        // qui reste opposable — cf. DgiTokenResolver::companyEmitter().
        $settings['store_homologation'] = (bool)($emitter['homologation'] ?? false);

        if ($sessionShop) {
            $settings['shop_id'] = $sessionShop['id'] ?? null;
            $settings['service_type'] = $sessionShop['service_type_id'] ?? 'Caisse';
        }

        // Le super_admin : les identifiants de la SOCIÉTÉ priment. On ne
        // remplace que les champs réellement renseignés (une société peut
        // n'avoir renseigné qu'une partie de ses coordonnées).
        if ($this->isSuperAdmin() && is_array($company)) {
            $companySettings = [
                'store_name'    => $company['name'] ?? '',
                'store_address' => $company['address'] ?? '',
                'store_phone'   => $company['phone'] ?? '',
                'store_email'   => $company['email'] ?? '',
                'store_ice'     => $company['ice'] ?? '',
                'store_rccm'    => $company['rccm'] ?? '',
                'store_isf'     => $company['isf'] ?? '',
                'pdv'           => $company['pdv'] ?? '',
                'nid'           => $company['nid'] ?? '',
                'token'         => $company['token'] ?? '',
                'port'          => $company['port'] ?? '',
            ];
            foreach ($companySettings as $key => $value) {
                if (!empty($value)) {
                    $settings[$key] = $value;
                }
            }
        }

        // Le logo reste celui de la BOUTIQUE : c'est une image, pas une
        // identité légale. Sans ce repli, le super_admin n'afficherait plus
        // de logo sur ses tickets.
        if (empty($settings['store_logo']) && $sessionShop && !empty($sessionShop['logo'])) {
            $settings['store_logo'] = '/' . $sessionShop['logo'];
        }

        // La source d'identité est explicitée : le client sait qui parle.
        $settings['emitter_source'] = $emitter['source'] ?? null;

        $this->json($settings);
    }

    // POST /api/settings - Mettre à jour les paramètres
    public function update()
    {
        if (!$this->requireAdmin()) {
            return;
        }

        // Gestion des données POST ou JSON
        $raw = file_get_contents('php://input');
        $json = $raw !== '' ? json_decode($raw, true) : null;
        $input = (!empty($_POST)) ? $_POST : (is_array($json) ? $json : []);

        if (empty($input)) {
            $this->status(400)->json(['error' => 'Aucune donnée fournie']);
            return;
        }

        $shopId = $this->getShopId();

        // Champs du magasin à enregistrer dans la table shops
        $shopFields = [
            'store_name'    => 'nom',
            'store_address' => 'adresse',
            'store_phone'   => 'telephone',
            'store_email'   => 'email',
            'store_ice'     => 'ice',
            'store_rccm'    => 'rccm',
            'store_isf'     => 'isf',
            'pdv'           => 'pdv',
            'nid'           => 'nid',
            'token'         => 'token',
            'port'          => 'port',
        ];

        $shopData = [];
        foreach ($shopFields as $inputKey => $dbCol) {
            if (array_key_exists($inputKey, $input)) {
                $shopData[$dbCol] = is_string($input[$inputKey]) ? $this->sanitaze($input[$inputKey]) : $input[$inputKey];
            }
        }

        // service_type envoyé sous forme d'ID
        if (array_key_exists('service_type', $input) && is_numeric($input['service_type'])) {
            $shopData['service_type_id'] = (int)$input['service_type'];
        }

        try {
            if (!empty($shopData) && $shopId) {
                $shopModel = new \App\Models\Shop();
                $shopModel->update($shopId, $shopData);
            }

            // Les autres clés restent dans settings (theme, paper_type, tax_rate, etc.)
            //
            // ⚠️ Les paramètres de FIDÉLITÉ sont EXCLUS de cette liste : ils
            //    sont GLOBAUX (societe), pas par boutique. Les points sont
            //    utilisables dans TOUS les magasins, donc la valeur du point
            //    doit etre identique partout — sinon un client voit son solde
            //    valoir 10 000 Fc dans un magasin et 5 000 Fc dans un autre.
            //
            //    Écrire une ligne par boutique ici casserait le fallback de
            //    `Settings::get($key, $shopId)` (qui lit d'abord la ligne
            //    boutique) : le magasin concerned aurait son propre taux et
            //    le solde global deviendrait incoherent.
            //
            //    La seule porte d'entrée est `FideliteController::updateParametres`,
            //    qui force `shop_id = NULL` (valeur société).
            $settingsKeys = array_diff(
                array_keys($input),
                array_merge(array_keys($shopFields), ['service_type']),
                self::PARAMETRES_GLOBAUX
            );
            foreach ($settingsKeys as $key) {
                $this->settingsModel->set($key, $input[$key], $shopId);
            }

            $this->logAudit('update', 'settings', null, ['keys' => array_keys($input)]);
            $this->json(['success' => true, 'message' => 'Paramètres mis à jour avec succès']);
        } catch (\Exception $e) {
            $this->status(500)->json(['error' => 'Erreur lors de la mise à jour: ' . $e->getMessage()]);
        }
    }

    // GET /api/settings/:key - Récupérer un paramètre spécifique
    public function get($key)
    {
        $shopId = $this->isSuperAdmin() ? null : $this->getShopId();
        $value = $this->settingsModel->get($key, $shopId);
        if ($value === null) {
            $this->status(404)->json(['error' => 'Paramètre non trouvé']);
            return;
        }
        $this->json(['key' => $key, 'value' => $value]);
    }

    // POST /api/settings/store - Mettre à jour les infos du magasin
    public function updateStore()
    {
        if (!$this->requireAdmin()) {
            return;
        }

        $data = [
            'store_name'    => $_POST['store_name'] ?? '',
            'store_address' => $_POST['store_address'] ?? '',
            'store_phone'   => $_POST['store_phone'] ?? '',
            'store_ice'     => $_POST['store_ice'] ?? '',
            'store_rccm'    => $_POST['store_rccm'] ?? '',
            'store_isf'     => $_POST['store_isf'] ?? '',
        ];

        $shopId = $this->getShopId();
        try {
            foreach ($data as $key => $value) {
                $this->settingsModel->set($key, $value, $shopId);
            }
            $this->logAudit('update', 'store_info', null);
            $this->json(['success' => true, 'message' => 'Informations du magasin mises à jour']);
        } catch (\Exception $e) {
            $this->status(500)->json(['error' => 'Erreur: ' . $e->getMessage()]);
        }
    }

    // POST /api/settings/logo - Uploader le logo du magasin (facture imprimée)
    public function uploadLogo()
    {
        if (!$this->requireAdmin()) {
            return;
        }

        $shopId = $this->getShopId();
        if (!$shopId) {
            $this->status(400)->json(['error' => 'Aucune boutique associée à ce compte']);
            return;
        }

        $processedLogo = $this->processLogoImage($shopId);
        if (!$processedLogo) {
            $this->status(400)->json(['error' => 'Image invalide ou manquante (JPG, PNG, GIF, WebP - 5MB max)']);
            return;
        }

        try {
            $shopModel = new Shop();
            $oldShop = $shopModel->findById($shopId);
            $shopModel->update($shopId, ['logo' => $processedLogo]);

            // Supprimer l'ancien logo s'il existait
            if (!empty($oldShop['logo']) && strpos($oldShop['logo'], 'media/logo/') === 0) {
                $oldPath = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'logos' . DIRECTORY_SEPARATOR . basename($oldShop['logo']);
                if (is_file($oldPath)) {
                    @unlink($oldPath);
                }
            }

            $this->logAudit('update', 'store_logo', $shopId);
            $this->json(['success' => true, 'logo' => '/' . $processedLogo]);
        } catch (\Exception $e) {
            $this->status(500)->json(['error' => 'Erreur: ' . $e->getMessage()]);
        }
    }

    // POST /api/settings/logo/delete - Retirer le logo du magasin
    public function deleteLogo()
    {
        if (!$this->requireAdmin()) {
            return;
        }

        $shopId = $this->getShopId();
        if (!$shopId) {
            $this->status(400)->json(['error' => 'Aucune boutique associée à ce compte']);
            return;
        }

        try {
            $shopModel = new Shop();
            $shop = $shopModel->findById($shopId);
            if (!empty($shop['logo']) && strpos($shop['logo'], 'media/logo/') === 0) {
                $oldPath = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'logos' . DIRECTORY_SEPARATOR . basename($shop['logo']);
                if (is_file($oldPath)) {
                    @unlink($oldPath);
                }
            }
            $shopModel->update($shopId, ['logo' => null]);
            $this->logAudit('update', 'store_logo', $shopId);
            $this->json(['success' => true]);
        } catch (\Exception $e) {
            $this->status(500)->json(['error' => 'Erreur: ' . $e->getMessage()]);
        }
    }

    /**
     * Valide, redimensionne/compresse et stocke le logo hors de public/.
     * Retourne la référence relative à stocker en base ('media/logo/xxx.jpg') ou null.
     */
    private function processLogoImage(int $shopId): ?string
    {
        if (!isset($_FILES['logo']) || $_FILES['logo']['error'] !== UPLOAD_ERR_OK) {
            return null;
        }

        $file = $_FILES['logo'];
        $maxSize = 5 * 1024 * 1024; // 5MB avant compression
        if ($file['size'] > $maxSize) {
            return null;
        }

        if (!ImageProcessor::validate($file['tmp_name'])) {
            return null;
        }

        $uploadDir = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'logos';
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0755, true);
        }

        $fileName = 'shop_' . $shopId . '_' . uniqid() . '.jpg';
        $filePath = $uploadDir . DIRECTORY_SEPARATOR . $fileName;

        // Logo plus petit qu'une photo produit : 400px de large suffit largement
        // pour un rendu net sur ticket thermique comme sur facture A4.
        if (!ImageProcessor::resizeAndSave($file['tmp_name'], $filePath, 400, 90)) {
            return null;
        }

        return 'media/logo/' . $fileName;
    }

    // POST /api/settings/tax - Mettre à jour les paramètres TVA
    public function updateTax()
    {
        if (!$this->requireAdmin()) {
            return;
        }

        $taxRate = $_POST['tax_rate'] ?? null;

        if ($taxRate === null || !is_numeric($taxRate)) {
            $this->status(400)->json(['error' => 'Taux de TVA invalide']);
            return;
        }

        $shopId = $this->getShopId();
        try {
            $this->settingsModel->set('tax_rate', (float)$taxRate, $shopId);
            $this->json(['success' => true, 'message' => 'Taux de TVA mis à jour']);
        } catch (\Exception $e) {
            $this->status(500)->json(['error' => 'Erreur: ' . $e->getMessage()]);
        }
    }

    // POST /api/settings/theme - Sauvegarder le thème (Admin/Super_admin)
    public function saveTheme()
    {
        if (!$this->requireAdmin()) {
            return;
        }

        $theme = $_POST['theme'] ?? null;

        if ($theme === null) {
            $this->status(400)->json(['error' => 'Thème non fourni']);
            return;
        }

        // Super_admin sauvegarde en global (shopId=null), admin pour sa boutique
        $shopId = $this->isSuperAdmin() ? null : $this->getShopId();
        try {
            $this->settingsModel->set('theme', $theme, $shopId);
            $this->json(['success' => true, 'message' => 'Thème sauvegardé']);
        } catch (\Exception $e) {
            $this->status(500)->json(['error' => 'Erreur: ' . $e->getMessage()]);
        }
    }

    // GET /api/settings/theme - Récupérer le thème actuel
    public function getTheme()
    {
        $shopId = $this->isSuperAdmin() ? null : $this->getShopId();
        $theme = $this->settingsModel->get('theme', $shopId) ?? 'blue';
        $this->json(['theme' => $theme]);
    }

    // POST /api/settings/paper-type - Mettre à jour le format d'impression (Admin only)
    // Formats acceptés : 80mm, 57mm, A4, A5, Letter, Legal
    public function updatePaperType()
    {
        if (!$this->requireAdmin()) {
            return;
        }

        $allowed = ['80mm', '57mm', 'A4', 'A5', 'Letter', 'Legal'];

        // Supporte à la fois application/x-www-form-urlencoded ($_POST)
        // et application/json (php://input)
        $raw = file_get_contents('php://input');
        $json = $raw !== '' ? json_decode($raw, true) : null;
        $input = (!empty($_POST)) ? $_POST : (is_array($json) ? $json : []);

        $paperType = $input['paper_type'] ?? null;

        if ($paperType === null) {
            $this->status(400)->json(['error' => 'Format de papier non fourni']);
            return;
        }

        if (!in_array($paperType, $allowed, true)) {
            $this->status(400)->json([
                'error' => 'Format de papier invalide. Formats acceptés : ' . implode(', ', $allowed),
            ]);
            return;
        }

        $shopId = $this->getShopId();
        try {
            $this->settingsModel->set('paper_type', $paperType, $shopId);
            $this->json(['success' => true, 'message' => 'Format d\'impression mis à jour', 'paper_type' => $paperType]);
        } catch (\Exception $e) {
            $this->status(500)->json(['error' => 'Erreur: ' . $e->getMessage()]);
        }
    }

    // GET /api/settings/paper-type - Récupérer le format d'impression actuel
    public function getPaperType()
    {
        $shopId = $this->isSuperAdmin() ? null : $this->getShopId();
        $paperType = $this->settingsModel->get('paper_type', $shopId) ?? '80mm';
        $this->json(['paper_type' => $paperType]);
    }

    // POST /api/settings/receipt-padding - Mettre à jour le padding des articles (57mm / 80mm)
    // Payload attendu : { paper_type: '57mm'|'80mm', padding_h: number, padding_v: number } (en mm)
    public function updateReceiptPadding()
    {
        if (!$this->requireAdmin()) {
            return;
        }

        $allowedFormats = ['57mm', '80mm'];

        $raw = file_get_contents('php://input');
        $json = $raw !== '' ? json_decode($raw, true) : null;
        $input = (!empty($_POST)) ? $_POST : (is_array($json) ? $json : []);

        $paperType = $input['paper_type'] ?? null;
        $paddingH = $input['padding_h'] ?? null;
        $paddingV = $input['padding_v'] ?? null;

        if (!in_array($paperType, $allowedFormats, true)) {
            $this->status(400)->json([
                'error' => 'Format de papier invalide. Formats acceptés : ' . implode(', ', $allowedFormats),
            ]);
            return;
        }

        if (!is_numeric($paddingH) || !is_numeric($paddingV)) {
            $this->status(400)->json(['error' => 'Les valeurs de padding doivent être numériques']);
            return;
        }

        $paddingH = max(0, min(10, (float)$paddingH));
        $paddingV = max(0, min(10, (float)$paddingV));

        $shopId = $this->getShopId();
        try {
            $key = 'receipt_padding_' . $paperType;
            $this->settingsModel->set($key, json_encode(['h' => $paddingH, 'v' => $paddingV]), $shopId);
            $this->json([
                'success' => true,
                'message' => 'Padding du ticket mis à jour',
                'paper_type' => $paperType,
                'padding_h' => $paddingH,
                'padding_v' => $paddingV,
            ]);
        } catch (\Exception $e) {
            $this->status(500)->json(['error' => 'Erreur: ' . $e->getMessage()]);
        }
    }

    // GET /api/settings/receipt-padding - Récupérer le padding configuré pour 57mm et 80mm
    public function getReceiptPadding()
    {
        $shopId = $this->isSuperAdmin() ? null : $this->getShopId();

        // ⚠️ Délégué à `PrintSettingsService` : SOURCE UNIQUE de vérité.
        $service = new \App\Services\PrintSettingsService($this->settingsModel);

        $this->json([
            '57mm' => $service->padding('57mm', $shopId),
            '80mm' => $service->padding('80mm', $shopId),
        ]);
    }

    // ──────────────────────────────────────────────────────────────────────────
    // ÉPAISSEUR DU TEXTE DU TICKET (57mm / 80mm)
    // ──────────────────────────────────────────────────────────────────────────
    // Sur imprimante thermique, un texte fin (gris, italique, corps < 10px)
    // est restitue en TRAME DE POINTS : il parait pale et illisible.
    // On permet donc de renforcer le corps du texte du ticket.
    //
    // Valeurs acceptees : 400 (normal), 500, 600 (semi-gras), 700 (gras).
    // Defaut : 700 (gras) — le mode le plus lisible sur papier thermique.
    // ──────────────────────────────────────────────────────────────────────────

    private const RECEIPT_FONT_WEIGHTS = [400, 500, 600, 700];

    /**
     * Poids du texte du ticket pour un format donne (repli : gras).
     *
     * ⚠️ Délégué à `PrintSettingsService` : c'est la SOURCE UNIQUE de vérité
     *    (le layout et cette API doivent renvoyer la MÊME valeur).
     */
    private function receiptFontWeight(string $format, $shopId): int
    {
        return (new \App\Services\PrintSettingsService($this->settingsModel))
            ->fontWeight($format, $shopId);
    }

    // GET /api/settings/receipt-font-weight - Poids du texte par format (57mm / 80mm)
    public function getReceiptFontWeight()
    {
        $shopId = $this->isSuperAdmin() ? null : $this->getShopId();

        $this->json([
            '57mm' => $this->receiptFontWeight('57mm', $shopId),
            '80mm' => $this->receiptFontWeight('80mm', $shopId),
        ]);
    }

    // POST /api/settings/receipt-font-weight - Mettre a jour le poids du texte du ticket
    // Payload attendu : { paper_type: '57mm'|'80mm', font_weight: 400|500|600|700 }
    public function updateReceiptFontWeight()
    {
        if (!$this->requireAdmin()) {
            return;
        }

        $allowedFormats = ['57mm', '80mm'];

        $raw = file_get_contents('php://input');
        $json = $raw !== '' ? json_decode($raw, true) : null;
        $input = (!empty($_POST)) ? $_POST : (is_array($json) ? $json : []);

        $paperType = $input['paper_type'] ?? null;
        $fontWeight = $input['font_weight'] ?? null;

        if (!in_array($paperType, $allowedFormats, true)) {
            $this->status(400)->json([
                'error' => 'Format de papier invalide. Formats acceptés : ' . implode(', ', $allowedFormats),
            ]);
            return;
        }

        if (!is_numeric($fontWeight)) {
            $this->status(400)->json(['error' => 'Le poids du texte doit être numérique']);
            return;
        }

        $fontWeight = (int)round((float)$fontWeight);

        if (!in_array($fontWeight, self::RECEIPT_FONT_WEIGHTS, true)) {
            $this->status(400)->json([
                'error' => 'Poids du texte invalide. Valeurs acceptées : ' . implode(', ', self::RECEIPT_FONT_WEIGHTS),
            ]);
            return;
        }

        $shopId = $this->getShopId();
        try {
            $this->settingsModel->set('receipt_font_weight_' . $paperType, (string)$fontWeight, $shopId);
            $this->json([
                'success' => true,
                'message' => 'Épaisseur du texte du ticket mise à jour',
                'paper_type' => $paperType,
                'font_weight' => $fontWeight,
            ]);
        } catch (\Exception $e) {
            $this->status(500)->json(['error' => 'Erreur: ' . $e->getMessage()]);
        }
    }
}
