<?php

namespace App\Controllers;

use App\Models\Product;
use App\Models\ProductBatch;
use App\controllers\Controller;
use App\Services\ImageProcessor;

class ProductController extends Controller
{
    public function index()
    {
        $productModel = new Product();
        $shopId = $this->isSuperAdmin() ? null : $this->getShopId();
        // Super admin peut inclure les produits des boutiques désactivées via ?include_inactive=1
        $includeInactive = $this->isSuperAdmin() && !empty($_GET['include_inactive']);
        $this->json($productModel->getAll($shopId, $includeInactive));
    }

    /**
     * Page de produits (pagination serveur).
     *
     * ⚠️ `GET /api/produits` (au-dessus) renvoie le catalogue ENTIER :
     * à 50 000 produits, c'est 3,2 Mo de JSON, et la caisse qui le charge
     * en mémoire gèle. Cette route renvoie une PAGE.
     *
     * On ne modifie PAS `/api/produits` : le client mobile Android
     * (docs/API_MOBILE.md) attend un tableau JSON, et la caisse a besoin
     * du catalogue complet pour la recherche et le scanner.
     *
     * Paramètres : limit, offset, search, category, shop_id,
     * include_inactive.
     */
    public function page()
    {
        $productModel = new Product();
        $shopId = $this->isSuperAdmin() ? null : $this->getShopId();
        // Super admin peut inclure les produits des boutiques désactivées via ?include_inactive=1
        $includeInactive = $this->isSuperAdmin() && !empty($_GET['include_inactive']);

        $filters = [
            'search'   => $this->sanitaze($_GET['search'] ?? ''),
            'category' => $_GET['category'] ?? '',
            'shop_id'  => !empty($_GET['shop_id']) ? (int)$_GET['shop_id'] : null,
        ];

        // ⚠️ Les bornes (limit 1..MAX_PAGE_SIZE, offset >= 0) sont
        // appliquées dans `Product::getPage()` : un `limit` fou ne doit
        // jamais pouvoir ramener le catalogue entier.
        //
        // ⚠️ Le plafond est 2 000 (et non 200) parce que c'est la CAISSE
        //    qui consomme cette route : elle charge le catalogue ENTIER
        //    par blocs, en arrière-plan. Avec un plafond de 200, il
        //    lui fallait 250 requêtes HTTP pour 50 000 produits — soit
        //    ~98 s d'attente (mesuré, base jetable, un seul magasin) :
        //    le coût dominant est la latence réseau, pas le SQL.
        //
        //    À 2 000 : 25 requêtes, ~10 s. Le poids d'une réponse
        //    (0,73 Mo de JSON, ~1,6 Mo de RAM PHP) reste sans danger
        //    avec le `memory_limit` de 512 Mo.
        $result = $productModel->getPage(
            $filters,
            (int)($_GET['limit'] ?? 50),
            (int)($_GET['offset'] ?? 0),
            $shopId,
            $includeInactive
        );

        $this->json([
            'rows'   => $result['rows'],
            'total'  => $result['total'],
            'limit'  => $result['limit'],
            'offset' => $result['offset'],
        ]);
    }

    /**
     * Récupère un produit par son id.
     *
     * ⚠️ Utilisé par la caisse quand le catalogue est chargé par blocs :
     * un produit peut être sur une page pas encore téléchargée, et le
     * caisseur peut vouloir l'ajouter au panier quand même.
     *
     * Le produit est renvoyé avec les mêmes champs que `findByBarcode()`
     * (stock, lots, taxes), pour que le panier ait toutes les
     * informations dont il a besoin.
     *
     * ⚠️ SCOPÉ À LA BOUTIQUE (migration 2026_12_05) : un produit d'une
     *    AUTRE boutique renvoie 404. Sans ce filtre, la caisse pouvait
     *    récupérer le prix et le stock d'un produit d'une autre boutique.
     */
    public function show($id)
    {
        $id = is_array($id) ? (int)($id['id'] ?? 0) : (int)$id;
        if ($id <= 0) {
            $this->status(400)->json(['error' => 'ID manquant']);
            return;
        }

        $product = (new Product())->findById($id);
        if (!$product) {
            $this->status(404)->json(['error' => 'Produit introuvable']);
            return;
        }

        // La boutique du produit doit être celle de la session.
        $shopId = $this->getShopId();
        if ($shopId && (int)($product['shop_id'] ?? 0) !== (int)$shopId) {
            $this->status(404)->json(['error' => 'Produit introuvable']);
            return;
        }

        $this->json($product);
    }

    /**
     * Récupère un produit par son code-barres — LE CHEMIN DU SCANNER.
     *
     * ⚠️ SCOPÉ À LA BOUTIQUE DE SESSION (correction R9, migration
     *    2026_12_05) : le code-barres n'est plus unique globalement, donc
     *    un caissier qui scanne le code d'un produit d'une AUTRE boutique
     *    obtenait ce produit — avec son prix et ses lots — donc une VENTE
     *    ERRONÉE SILENCIEUSE. Le code d'une autre boutique renvoie
     *    désormais 404.
     *
     * ⚠️ Cas du super_admin (pas de boutique de session) : le même
     *    code-barres peut porter un produit dans PLUSIEURS boutiques. La
     *    réponse est alors un 409 + la liste des boutiques candidates, pour
     *    que l'utilisateur CHOISISSE au lieu de vendre le produit
     *    d'une boutique au hasard.
     */
    public function find()
    {
        $barcode = $this->sanitaze(trim($_GET['code_barres'] ?? ''));
        if (!$barcode) {
            $this->json(['error' => 'Code-barre manquant']);
            return;
        }

        $productModel = new Product();

        // Le super_admin n'a pas de boutique de session : il voit le
        // catalogue entier, donc l'ambiguïté est réelle et visible.
        if ($this->isSuperAdmin()) {
            $matches = $productModel->findProductsByBarcode($barcode);
            if (count($matches) > 1) {
                $this->status(409)->json([
                    'error'   => 'code_barres_ambigu',
                    'message' => 'Ce code-barres existe dans plusieurs boutiques. Choisissez la boutique.',
                    'matches' => array_map(static function (array $m): array {
                        return [
                            'id'          => (int)$m['id'],
                            'nom'         => (string)$m['nom'],
                            'code_barres' => (string)$m['code_barres'],
                            'shop_id'     => $m['shop_id'] !== null ? (int)$m['shop_id'] : null,
                            'shop_name'   => (string)($m['shop_name'] ?? ''),
                            'prix'        => (float)$m['prix'],
                        ];
                    }, $matches),
                ]);
                return;
            }

            if (count($matches) === 1) {
                echo json_encode($productModel->enrichProduct($matches[0]));
                return;
            }

            self::status(404)->json(['error' => 'Produit introuvable']);
            return;
        }

        $shopId = $this->getShopId();
        $product = $productModel->findByBarcode($barcode, $shopId !== null ? (int)$shopId : null);
        if ($product) {
            echo json_encode($product);
        } else {
            self::status(404)->json(['error' => 'Produit introuvable']);
        }
    }

    public function create()
    {
        if (!$this->requireAdmin()) {
            return;
        }

        $data = [
            'code_barres' => $this->sanitaze($_POST['code_barres'] ?? ''),
            'nom' => $this->sanitaze($_POST['nom'] ?? ''),
            'category_id' => (int)$this->sanitaze($_POST['category_id'] ?? 0),
            'prix' => (float)$this->sanitaze($_POST['prix'] ?? 0),
            'stock' => (int)$this->sanitaze($_POST['stock'] ?? 0),
            'stock_minimum' => (int)$this->sanitaze($_POST['stock_minimum'] ?? 0),
            'taxe_id' => (int)$this->sanitaze($_POST['taxe_id'] ?? 0) ?: 1,
            'product_type' => $this->sanitaze($_POST['product_type'] ?? '') ?: 'unite',
            'prod_service' => $this->sanitaze($_POST['prod_service'] ?? '') ?: null,
            'remise_type' => in_array($this->sanitaze($_POST['remise_type'] ?? ''), ['%', 'CDF']) ? $this->sanitaze($_POST['remise_type']) : '%',
            'remise_value' => (float)$this->sanitaze($_POST['remise_value'] ?? 0) ?: 0,
            'taxe_specifique_type' => in_array($this->sanitaze($_POST['taxe_specifique_type'] ?? '%'), ['%', 'CDF']) ? $this->sanitaze($_POST['taxe_specifique_type'] ?? '%') : '%',
            'taxe_specifique_value' => (float)$this->sanitaze($_POST['taxe_specifique_value'] ?? 0) ?: 0,
            'date_expiration' => !empty($_POST['date_expiration']) ? $this->sanitaze($_POST['date_expiration']) : null,
        ];

        // Champs obligatoires : sans eux, l'INSERT viole les contraintes
        // NOT NULL de `produits` (et l'API renvoie une page blanche).
        if (!$data['code_barres'] || !$data['nom'] || !$data['category_id']) {
            $this->status(400)->json([
                'success' => false,
                'error'   => 'Code-barres, nom et catégorie sont obligatoires',
            ]);
            return;
        }

        // ⚠️ La boutique est RÉSOLUE AVANT le contrôle d'unicité : c'est
        //    elle qui porte l'unicité du code-barres (migration
        //    2026_12_05). Un super_admin DOIT donc choisir une boutique.
        $shopId = $this->resolveTargetShopId();
        if ($shopId === null) {
            $this->status(400)->json([
                'success' => false,
                'error'   => 'Boutique de destination obligatoire',
            ]);
            return;
        }
        $data['shop_id'] = $shopId;

        // Vérifier si le code-barres existe déjà DANS CETTE BOUTIQUE
        $productModel = new Product();
        $existingProduct = $productModel->findByBarcode($data['code_barres'], $shopId);
        if ($existingProduct) {
            $this->status(409)->json(['error' => 'Ce code-barres existe déjà pour le produit: ' . $existingProduct['nom']]);
            return;
        }

        // Image upload
        $processedImage = $this->processProductImage($data['nom']);
        if ($processedImage) {
            $data['image'] = $processedImage;
        }

        $id = $productModel->create($data);

        // Creer un lot initial si un stock est fourni
        if ($id && (float)$data['stock'] > 0) {
            $batchModel = new ProductBatch();
            $batchModel->create([
                'product_id' => $id,
                'batch_number' => null,
                'stock' => (float)$data['stock'],
                'date_expiration' => $data['date_expiration'] ?? null,
                'date_reception' => date('Y-m-d'),
            ]);
        }

        $this->logAudit('create', 'produit', $id, ['nom' => $data['nom']]);
        $this->json(['success' => true, 'id' => $id]);
    }

    public function update()
    {
        if (!$this->requireAdmin()) {
            return;
        }

        $id = $this->sanitaze($_POST['id'] ?? null);
        if (!$id) {
            $this->status(400)->json(['error' => 'ID manquant']);
            return;
        }

        // Récupérer l'ancien produit pour conserver l'image existante
        $productModel = new Product();
        $oldProduct = $productModel->findById($id);
        $oldImage = $oldProduct ? $oldProduct['image'] : '';

        if (!$oldProduct) {
            $this->status(404)->json(['error' => 'Produit introuvable']);
            return;
        }

        // ⚠️ La boutique porte l'unicité du code-barres (migration
        //    2026_12_05) : c'est elle qui décide si le code-barres est
        //    déjà pris. On prend celle du produit MODIFIÉ (un produit
        //    appartient à une boutique, et l'admin ne la change pas ici).
        $shopId = (int)($oldProduct['shop_id'] ?? 0);
        if ($shopId <= 0) {
            $this->status(400)->json(['error' => 'Produit sans boutique : rien à modifier']);
            return;
        }

        // Vérifier si le code-barres existe déjà pour un autre produit
        // DE CETTE BOUTIQUE.
        $newBarcode = $this->sanitaze($_POST['code_barres'] ?? '');
        $existingProduct = $productModel->findByBarcode($newBarcode, $shopId);
        if ($existingProduct && (int)$existingProduct['id'] !== (int)$id) {
            $this->status(409)->json(['error' => 'Ce code-barres existe déjà pour le produit: ' . $existingProduct['nom']]);
            return;
        }

        $data = [
            'code_barres' => $this->sanitaze($_POST['code_barres'] ?? ''),
            'nom' => $this->sanitaze($_POST['nom'] ?? ''),
            'category_id' => (int)$this->sanitaze($_POST['category_id'] ?? 0),
            'prix' => (float)$this->sanitaze($_POST['prix'] ?? 0),
            'stock' => (int)$this->sanitaze($_POST['stock'] ?? 0),
            'stock_minimum' => (int)$this->sanitaze($_POST['stock_minimum'] ?? 0),
            'taxe_id' => (int)$this->sanitaze($_POST['taxe_id'] ?? 0) ?: 1,
            'product_type' => $this->sanitaze($_POST['product_type'] ?? '') ?: 'unite',
            'prod_service' => $this->sanitaze($_POST['prod_service'] ?? '') ?: null,
            'remise_type' => in_array($this->sanitaze($_POST['remise_type'] ?? ''), ['%', 'CDF']) ? $this->sanitaze($_POST['remise_type']) : '%',
            'remise_value' => (float)$this->sanitaze($_POST['remise_value'] ?? 0) ?: 0,
            'taxe_specifique_type' => in_array($this->sanitaze($_POST['taxe_specifique_type'] ?? '%'), ['%', 'CDF']) ? $this->sanitaze($_POST['taxe_specifique_type'] ?? '%') : '%',
            'taxe_specifique_value' => (float)$this->sanitaze($_POST['taxe_specifique_value'] ?? 0) ?: 0,
            'image' => $oldImage,
            'date_expiration' => !empty($_POST['date_expiration']) ? $this->sanitaze($_POST['date_expiration']) : null,
        ];

        // Image upload - seulement si une nouvelle image est uploadée
        $processedImage = $this->processProductImage($data['nom']);
        if ($processedImage) {
            $data['image'] = $processedImage;
            // Supprimer l'ancienne image (nouveau format uniquement, hors public/)
            if ($oldImage && strpos($oldImage, 'media/product/') === 0) {
                $oldPath = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'products' . DIRECTORY_SEPARATOR . basename($oldImage);
                if (is_file($oldPath)) {
                    @unlink($oldPath);
                }
            }
        }

        // La boutique du produit est IMMUABLE ici : elle porte l'unicité
        // du code-barres et le rattachement des lots.
        $data['shop_id'] = $shopId;

        // Notification si le prix a changé
        if ($oldProduct && (float)$oldProduct['prix'] !== (float)$data['prix']) {
            $this->notifySuperAdmins(
                'suspicious_action',
                'Modification de prix',
                "Le prix du produit \"{$data['nom']}\" a été modifié de {$oldProduct['prix']} à {$data['prix']} par " . ($_SESSION['nom_complet'] ?? 'inconnu'),
                '/produits'
            );
        }

        $success = $productModel->update($id, $data);

        $this->logAudit('update', 'produit', $id, ['nom' => $data['nom']]);
        $this->json(['success' => $success]);
    }

    public function delete()
    {
        if (!$this->requireAdmin()) {
            return;
        }

        $id = $this->sanitaze((int)$_POST['id']);

        if ($id > 0) {
            $productModel = new Product();
            $success = $productModel->delete($id);
            $this->json(['success' => $success]);
        } else {
            $this->status(400)->json(['error' => 'ID manquant ' . $id]);
        }
    }

    /**
     * La boutique de destination d'un produit créé ou modifié.
     *
     * ⚠️ Depuis la migration 2026_12_05, `produits.shop_id` est NOT NULL :
     *    un produit sans boutique n'existe plus (c'est ce qui ferme le
     *    trou « deux lignes NULL avec le même code-barres » de l'UNIQUE
     *    composite). Un super_admin doit donc CHOISIR une boutique.
     *
     *    Pour un admin simple, c'est SA boutique de session. Pour un
     *    super_admin, c'est le `shop_id` transmis (POST) s'il est valide
     *    et actif, sinon null → l'appelant refuse.
     *
     * @return int|null L'id de la boutique, ou null si elle n'a pas pu
     *                 être déterminée.
     */
    private function resolveTargetShopId(): ?int
    {
        $sessionShopId = $this->getShopId();
        if ($sessionShopId) {
            return (int)$sessionShopId;
        }

        if (!$this->isSuperAdmin()) {
            return null;
        }

        $requested = (int)($_POST['shop_id'] ?? 0);
        if ($requested <= 0) {
            return null;
        }

        $shop = (new \App\Models\Shop())->findById($requested);
        if (!$shop || empty($shop['actif'])) {
            return null;
        }

        return $requested;
    }

    /**
     * Valide, redimensionne/compresse et stocke l'image produit hors de public/.
     * Retourne la référence relative à stocker en base ('media/product/xxx.jpg') ou null.
     */
    private function processProductImage(string $productName): ?string
    {
        if (!isset($_FILES['image']) || $_FILES['image']['error'] !== UPLOAD_ERR_OK) {
            return null;
        }

        $file = $_FILES['image'];
        $maxSize = 5 * 1024 * 1024; // 5MB avant compression
        if ($file['size'] > $maxSize) {
            return null;
        }

        if (!ImageProcessor::validate($file['tmp_name'])) {
            return null;
        }

        $uploadDir = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'products';
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0755, true);
        }

        $slug = preg_replace('/[^a-z0-9_-]/', '_', strtolower($productName));
        $slug = trim(preg_replace('/_+/', '_', $slug), '_') ?: 'produit';
        $fileName = $slug . '_' . uniqid() . '.jpg';
        $filePath = $uploadDir . DIRECTORY_SEPARATOR . $fileName;

        if (!ImageProcessor::resizeAndSave($file['tmp_name'], $filePath, 1000, 82)) {
            return null;
        }

        return 'media/product/' . $fileName;
    }
}
