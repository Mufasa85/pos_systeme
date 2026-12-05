<?php

namespace App\Services;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\Tax;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as SharedDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Import de produits depuis un fichier Excel (.xlsx/.xls) ou CSV.
 *
 * ── Colonnes reconnues (en-têtes) ─────────────────────────────────────
 * Les en-têtes sont normalisés (minuscules, sans accents, sans ponctuation)
 * puis confrontés à une liste d'alias. Exemples :
 *
 *   code_barres           → code_barres, code barre, barcode, ean, reference
 *   nom                   → nom, produit, designation, libelle
 *   categorie             → categorie, famille, rayon
 *   prix                  → prix, prix de vente, prix unitaire, pv
 *   stock                 → stock, stock initial, quantite
 *   stock_minimum         → stock minimum, seuil, seuil d alerte
 *   taxe                  → taxe, groupe de taxe, etiquette
 *   product_type          → type de vente, unite, coupe
 *   prod_service          → type de service, bie, ser, tax
 *   remise_type           → type de remise
 *   remise_value          → remise, valeur de remise
 *   taxe_specifique_type  → type taxe specifique
 *   taxe_specifique_value → taxe specifique
 *   date_expiration       → date expiration, peremption
 *
 * Seules `nom`, `categorie` et `prix` sont obligatoires : le reste a un
 * défaut raisonnable (code-barres auto, stock 0, taxe A, catégorie par défaut).
 *
 * ── Comportement ───────────────────────────────────────────────────────
 * Chaque ligne est traitée indépendamment : une ligne invalide n'annule pas
 * les autres. Les doublons de code-barres sont ignorés (mode `create`) ou
 * mis à jour (mode `update`).
 */
class ProductImportService
{
    /** Alias d'en-têtes acceptés, par colonne logique. */
    private const HEADER_ALIASES = [
        'code_barres' => ['codebarres', 'codebarre', 'code', 'barcode', 'ean', 'ean13', 'reference', 'ref'],
        'nom' => ['nom', 'nomduproduit', 'produit', 'designation', 'libelle', 'name'],
        'categorie' => ['categorie', 'category', 'famille', 'rayon'],
        'prix' => ['prix', 'prixdevente', 'prixvente', 'prixunitaire', 'pv', 'price'],
        'stock' => ['stock', 'stockinitial', 'quantite', 'qte', 'quantiteinitiale'],
        'stock_minimum' => ['stockminimum', 'stockmin', 'seuil', 'seuildalerte'],
        'taxe' => ['taxe', 'groupedetaxe', 'grouptaxe', 'etiquette', 'taxgroup'],
        // ⚠️ Le nom canonique de la colonne DOIT figurer dans la liste,
        // sinon la valeur est silencieusement ignorée (défaut appliqué).
        'product_type' => ['producttype', 'typedevente', 'typevente', 'type', 'unitetype'],
        'prod_service' => ['prodservice', 'typesdeservice', 'typedeservice', 'service'],
        'remise_type' => ['remisetype', 'typederemise'],
        'remise_value' => ['remisevalue', 'remise', 'valeurremise', 'pourcentageremise'],
        'taxe_specifique_type' => ['taxespecifiquetype', 'typespecificite'],
        'taxe_specifique_value' => ['taxespecifiquevalue', 'taxespecifique', 'valeurtaxespecifique'],
        'date_expiration' => ['dateexpiration', 'expiration', 'peremption', 'dateperemption'],
    ];

    /** Types de vente acceptés (colonne `produits.product_type`). */
    private const PRODUCT_TYPES = ['unite', 'coupe', 'poids'];

    /** Types de service acceptés (colonne ENUM `produits.prod_service`). */
    private const PROD_SERVICES = ['BIE', 'SER', 'TAX'];

    /**
     * Modes d'import acceptés.
     *
     * - `create` : on crée le produit, on ignore ceux qui existent déjà ;
     * - `update` : on écrase les données du produit existant ;
     * - `stock`  : on ne touche qu'au STOCK (entrée de marchandise) —
     *              ni le nom, ni le prix, ni la catégorie, ni la taxe.
     *
     * ⚠️ Le mode `stock` est le mode du réapprovisionnement : le fichier
     *    ne porte que `code_barres` + `stock`. Les autres colonnes du
     *    produit ne sont JAMAIS lues dans ce mode.
     */
    public const IMPORT_MODES = ['create', 'update', 'stock'];

    /**
     * Préfixe du `batch_number` des lots créés par un import de stock.
     *
     * ⚠️ Le tag rend le lot identifiable dans la page des lots ET
     *    traçable : « ce lot vient d'un import du 28/11/2026 ».
     */
    public const IMPORT_BATCH_PREFIX = 'IMPORT-';

    /**
     * Le `batch_number` du jour (ex. « IMPORT-2026-11-28 »).
     *
     * ⚠️ Une seule valeur par import : tous les lots d'un même import
     *    portent le MÊME tag, c'est ce qui permet de retrouver d'un coup
     *    d'œil tous les lots d'une opération.
     */
    private function importBatchNumber(): string
    {
        return self::IMPORT_BATCH_PREFIX . date('Y-m-d');
    }

    /** Nombre max de lignes retournées à l'interface (le reste est compté). */
    private const MAX_REPORTED_ROWS = 200;

    /**
     * Taille par défaut d'un BLOC d'import (lignes de données).
     *
     * ⚠️ Pourquoi un bloc : `max_execution_time` vaut 120 s dans le
     *    php.ini par défaut, et l'import de 50 000 produits prenait
     *    237 s MESURÉS (211 produits/s) → la requête HTTP était TUÉE
     *    par le proxy de temporisation, vers le 26 000e produit.
     *
     *    Un bloc de 5 000 lignes prend ~2 s de traitement : chaque
     *    requête HTTP reste très largement sous la limite, et le
     *    navigateur peut afficher l'avancement entre deux blocs.
     */
    public const DEFAULT_CHUNK_SIZE = 5000;

    private $productModel;
    private $batchModel;
    private $categoryModel;
    private $taxModel;

    public function __construct()
    {
        $this->productModel = new Product();
        $this->batchModel = new ProductBatch();
        $this->categoryModel = new Category();
        $this->taxModel = new Tax();
    }

    // MARK: Import

    /**
     * Importe un fichier produit et renvoie un rapport détaillé.
     *
     * ⚠️ Cette méthode est le chemin « tout d'un coup » : elle traite
     *    le fichier entier en UNE requête HTTP. Sur un gros fichier
     *    (50 000 produits), elle se fait TUER par `max_execution_time`
     *    (120 s par défaut) — c'est exactement ce qui est arrivé.
     *
     *    Elle reste le point d'entrée pour les imports COURTS (le cas
     *    nominal : quelques centaines de produits) et pour les scripts de
     *    mesure. Les imports massifs passent par `importChunk()`.
     *
     * @param int|string|null $shopId  Boutique cible (null = boutique de la session)
     * @param string $filePath         Chemin du fichier uploadé (temporaire)
     * @param array $options          mode, create_categories, category_id, tax_id
     *
     * @return array{success:bool, summary:array, rows:array, error?:string}
     */
    public function importFile($shopId, string $filePath, array $options = [])
    {
        if (!is_file($filePath) || !is_readable($filePath)) {
            return [
                'success' => false,
                'error' => 'Fichier illisible',
                'summary' => $this->emptySummary(),
                'rows' => [],
            ];
        }

        $options['offset'] = (int)($options['offset'] ?? 0);
        $options['limit']  = (int)($options['limit'] ?? 0);   // 0 = tout le fichier

        return $this->importChunk($shopId, $filePath, $options);
    }

    /**
     * Importe UN BLOC de lignes du fichier.
     *
     * ⚠️ C'est le cœur du mode « par blocs » : chaque appel HTTP traite
     *    au plus `$options['limit']` lignes de données (5 000 par
     *    défaut), jamais plus.
     *
     *    Pourquoi : `max_execution_time` vaut 120 s dans le php.ini par
     *    défaut. L'import de 50 000 produits prenait 237 s MESURÉS
     *    (211 produits/s) → la requête HTTP était tuée vers le
     *    26 000e produit. En découpant, chaque requête dure ~2 s : elle
     *    passe TOUJOURS, et l'utilisateur voit l'avancement.
     *
     *    ⚠️ Le DÉCOMPTE DES DOUBLONS est LOCAL au bloc : deux blocs
     *    distincts ne se voient pas. C'est le prix du découpage, et il
     *    est explicite dans la réponse (`duplicate_scope: 'chunk'`).
     *    Le mode `create` reste sûr (l'UNIQUE global sur `code_barres`
     *    rejette le doublon par la base, pas par PHP) ; seul le compteur
     *    « ignorés » est moins exhaustif qu'en un seul passage.
     *
     * @param int|string|null $shopId  Boutique cible
     * @param string $filePath         Chemin du fichier
     * @param array $options
     *        - mode, create_categories, category_id, tax_id
     *        - offset  : lignes de données déjà traitées (0 = début)
     *        - limit   : taille du bloc (0 = tout le fichier)
     *        - last_names : noms des derniers produits traités (pour l'UI)
     *
     * @return array{success:bool, summary:array, rows:array, error?:string,
     *               processed?:int, offset?:int, next_offset?:int,
     *               done?:bool, total_rows?:int, last_names?:array}
     */
    public function importChunk($shopId, string $filePath, array $options = [])
    {
        if (!is_file($filePath) || !is_readable($filePath)) {
            return [
                'success' => false,
                'error' => 'Fichier illisible',
                'summary' => $this->emptySummary(),
                'rows' => [],
            ];
        }

        $mode = (string)($options['mode'] ?? 'create');
        if (!in_array($mode, self::IMPORT_MODES, true)) {
            $mode = 'create';
        }
        $createCategories = !empty($options['create_categories']);
        $defaultCategoryId = isset($options['category_id']) ? (int)$options['category_id'] : 0;
        $defaultTaxId = isset($options['tax_id']) ? (int)$options['tax_id'] : 0;

        $offset = max(0, (int)($options['offset'] ?? 0));
        $limit  = (int)($options['limit'] ?? 0);
        if ($limit <= 0) {
            $limit = PHP_INT_MAX;   // 0 = pas de limite : tout le fichier
        }

        /*
         * ⚠️ LE MODE « stock » A SON PROPRE CHEMIN.
         *
         * Le mode `stock` ne crée aucun produit et n'écrase AUCUNE donnée
         * du catalogue : il se contente d'AJOUTER une quantité au stock
         * courant d'un produit existant (entrée de marchandise).
         *
         * Pourquoi un chemin séparé et non un paramètre dans le chemin
         * existant :
         *   - le mode `create`/`update` LIT `nom`, `categorie`, `prix`…
         *     et les EXIGE : un fichier `{code_barres, stock}` échouerait
         *     ligne par ligne (« Nom du produit manquant », « Prix
         *     manquant », « Catégorie introuvable ») ;
         *   - le mode `update` ÉCRASE le prix, le nom et la catégorie du
         *     produit : inacceptable pour un réapprovisionnement ;
         *   - le mode `stock` est SCOPÉ à la boutique cible (le lookup y
         *     est filtré), alors que le lookup des autres modes est
         *     global (la clé `code_barres` est globale).
         *
         * On délègue donc à une méthode dédiée : le chemin existant reste
         * intact (aucune régression sur `create`/`update`).
         */
        if ($mode === 'stock') {
            return $this->importStockChunk($shopId, $filePath, $options);
        }

        /*
         * ⚠️ LE FLUX EST UN GÉNÉRATEUR, pas un tableau.
         *
         * Mesuré à 50 000 produits : accumuler les lignes extraites
         * consommait ~500 Mo (le pic restait à ~500 Mo même avec un
         * lecteur en flux). En consommant les lignes UNE PAR UNE, la
         * mémoire est constante.
         *
         * Conséquence : on ne peut plus savoir `empty($rows)` avant la
         * boucle, ni collecter les code-barres d'avance. Le contrôle
         * « fichier vide » se fait donc pendant la boucle.
         */
        /*
         * ⚠️ Un générateur ne lance rien à la CRÉATION : les exceptions
         *    surviennent à l'ITÉRATION, donc HORS de ce `try`.
         *
         *    C'est pourquoi l'erreur « Catégorie introuvable » (levée par
         *    `buildProduct()` pendant la boucle) doit être rattrapée par
         *    la boucle elle-même — et c'est le cas.
         *
         *    Ce `try` ne couvre donc que la CRÉATION du lecteur (une
         *    archive illisible, par exemple).
         */
        try {
            $rows = $this->readRowsRange($filePath, $offset, $limit);
        } catch (\Throwable $e) {
            error_log('ProductImportService::readRows error: ' . $e->getMessage());
            return [
                'success' => false,
                'error' => 'Impossible de lire le fichier : ' . $e->getMessage(),
                'summary' => $this->emptySummary(),
                'rows' => [],
            ];
        }

        // Contexte de résolution (catégories / taxes) chargé une seule fois.
        $categories = $this->loadCategories($shopId);
        $taxes = $this->loadTaxes();

        /*
         * ⚠️ RECHERCHE BATCHÉE des produits existants (correctif de charge).
         *
         * Avant : `findByBarcode()` était appelé POUR CHAQUE LIGNE du
         * fichier. Chaque appel déclenchait 5 requêtes (1 SELECT + les 4
         * d'`enrichWithBatchInfo`, inutiles ici) → 25 000 requêtes pour un
         * import de 5 000 produits, soit 7,5 s.
         *
         * Maintenant : 1 requête par lot de 500 code-barres (~50 ms pour
         * 5 000 produits). La sémantique est INCHANGÉE : c'est toujours MySQL
         * qui compare les code-barres (collation insensible à la casse et
         * aux accents), et un produit de boutique inactive reste introuvable.
         *
         * ⚠️ Le lookup est fait PAR BLOCS de 500 lignes : le flux ne
         *    permet pas de collecter tous les code-barres d'avance (c'est
         *    précisément ce qu'on veut éviter — 50 000 chaînes en RAM).
         *    On consulte MySQL toutes les 500 lignes.
         */
        $summary = $this->emptySummary();
        $report = [];
        $seenBarcodes = [];
        $existingIds = [];
        $pending = [];
        $pendingBarcodes = [];
        $rowCount = 0;
        $lastNames = [];
        $createdIds = [];

        /*
         * ⚠️ UNE TRANSACTION POUR TOUT LE BLOC.
         *
         * MESURÉ (scripts/measure_import_csv.php, base jetable) :
         *
         *   5 requêtes/produit, auto-commit (état actuel) → 181 s / 50 000
         *   5 requêtes/produit, 1 transaction              →  58 s / 50 000
         *   2 requêtes/produit, 1 transaction              →  17 s / 50 000
         *   + recalc groupé                                →  20 s / 50 000
         *
         * Chaque INSERT en auto-commit provoque un fsync : c'est le
         * coût dominant de l'import, pas le SQL lui-même. Une transaction
         * par bloc le supprime (−68 %).
         *
         * ⚠️ La transaction est ROLLBACKÉE si une exception survient :
         *    un bloc à moitié écrit laisserait des produits sans lot.
         */
        $db = \App\Core\Database::getInstance();
        $inTransaction = false;

        try {
            $db->beginTransaction();
            $inTransaction = true;

            foreach ($rows as $row) {
                $line = $row['line'];
                $cells = $row['cells'];

                // ⚠️ La ligne est comptée DÈS QU'ELLE EST LUE, avant le
                //    traitement : sinon une ligne invalide ferait croire à
                //    un fichier vide (cf. le commentaire plus bas).
                $rowCount++;

                try {
                    $product = $this->buildProduct($cells, $shopId, $categories, $taxes, [
                        'default_category_id' => $defaultCategoryId,
                        'default_tax_id' => $defaultTaxId,
                        'create_categories' => $createCategories,
                    ]);
                } catch (\Throwable $e) {
                    $summary['errors']++;
                    $this->addReport($report, [
                        'line' => $line,
                        'status' => 'error',
                        'nom' => $this->readString($cells, 'nom'),
                        'message' => $e->getMessage(),
                    ]);
                    continue;
                }

                // ⚠️ On compte les LIGNES LUES, pas les produits valides : une
                //    ligne invalide (catégorie introuvable, prix manquant)
                //    doit quand même figurer dans le résumé. Compter les
                //    produits valides faisait croire à un fichier vide, et le
                //    résumé des erreurs était REMPLACÉ par un résumé vide —
                //    l'utilisateur ne voyait plus pourquoi sa ligne avait été
                //    rejetée.
                // Contrôle des doublons à l'intérieur du fichier lui-même.
                $barcodeKey = $product['code_barres'];
                if (isset($seenBarcodes[$barcodeKey])) {
                    $summary['skipped']++;
                    $this->addReport($report, [
                        'line' => $line,
                        'status' => 'skipped',
                        'nom' => $product['nom'],
                        'message' => 'Code-barres en double dans le fichier (ligne ' . $seenBarcodes[$barcodeKey] . ')',
                    ]);
                    continue;
                }
                $seenBarcodes[$barcodeKey] = $line;

                /*
                 * ⚠️ L'ÉCRITURE EST DIFFÉRÉE d'un bloc de 500 lignes.
                 *
                 * Le lookup des produits existants se fait par blocs (1
                 * requête pour 500 code-barres, au lieu d'un `findByBarcode()`
                 * par ligne qui déclenchait 5 requêtes chacune).
                 *
                 * Mais le flux ne permet pas de collecter tous les
                 * code-barres d'avance : 50 000 chaînes en RAM, exactement ce
                 * qu'on cherche à éviter.
                 *
                 * On met donc la ligne en ATTENTE, et on l'écrit quand le
                 * bloc a été consulté par MySQL. La ligne attend au maximum
                 * 499 positions — et son lot de stock est créé au moment de
                 * l'écriture, donc pas de divergence.
                 */
                $pending[] = ['line' => $line, 'product' => $product];
                $pendingBarcodes[$barcodeKey] = true;

                if (count($pendingBarcodes) >= 500) {
                    /*
                     * ⚠️ `array_replace()` et NON `array_merge()`.
                     *
                     * PHP convertit une clé de tableau « chaîne numérique »
                     * en entier : le code-barres « 3017620000010 » devient la
                     * clé INT 3017620000010. Or `array_merge()` RÉINDEXE les
                     * clés numériques : le map code-barres → id perdait
                     * TOUTES ses clés et devenait [0 => 356, 1 => 357, …].
                     *
                     * Conséquence (bug observé) : le lookup renvoyait `null`
                     * pour des produits pourtant PRÉSENTS en base, et
                     * l'import tentait un INSERT → « Duplicate entry
                     * '3017620000036' for key 'produits.code_barres' ».
                     * TOUTES les lignes du fichier échouaient.
                     *
                     * Les tests existants ne l'ATTRAPPAIENT pas : leurs
                     * code-barres sont alphanumériques (« BLKIMP123… »),
                     * qui restent des clés de type chaîne et survivent à
                     * `array_merge()`. Les vrais code-barres EAN-13 sont
                     * numériques : c'est le cas réel qui a échoué.
                     *
                     * `array_replace()` préserve les clés.
                     *
                     * ⚠️ Le lookup est SCOPÉ À LA BOUTIQUE CIBLE (migration
                     *    2026_12_05) : le code-barres est unique PAR
                     *    boutique, donc le même code peut porter un produit
                     *    dans chaque boutique. Sans ce filtre, l'import
                     *    retrouverait le produit d'une autre boutique et lui
                     *    écraserait son prix (vente erronée).
                     */
                    $existingIds = array_replace(
                        $existingIds,
                        $this->productModel->findIdsByBarcodes(
                            array_keys($pendingBarcodes),
                            $shopId !== null ? (int)$shopId : null
                        )
                    );
                    $createdIds = array_merge(
                        $createdIds,
                        $this->writePending($pending, $existingIds, $mode, $summary, $report, $lastNames, $shopId)
                    );
                    $pending = [];
                    $pendingBarcodes = [];
                }
            }

            // ⚠️ Le DERNIER BLOC (moins de 500 lignes) doit être écrit aussi.
            if (!empty($pending)) {
                // ⚠️ `array_replace()` et NON `array_merge()` : voir le
                //    commentaire détaillé au premier point de fusion.
                //    `array_merge()` réindexe les clés numériques et
                //    détruirait les code-barres du map (bug « Duplicate
                //    entry » sur les code-barres EAN-13).
                $existingIds = array_replace(
                    $existingIds,
                    $this->productModel->findIdsByBarcodes(
                        array_keys($pendingBarcodes),
                        $shopId !== null ? (int)$shopId : null
                    )
                );
                $createdIds = array_merge(
                    $createdIds,
                    $this->writePending($pending, $existingIds, $mode, $summary, $report, $lastNames, $shopId)
                );
                $pending = [];
                $pendingBarcodes = [];
            }

            /*
             * ⚠️ RECALC GROUPÉ des colonnes dénormalisées.
             *
             * `ProductBatch::recalculateProductStock()` fait 2 requêtes
             * PAR PRODUIT (un SELECT d'agrégat + un UPDATE). Sur 5 000
             * produits, c'est 13 s — plus que la création elle-même.
             *
             * Un SEUL `UPDATE ... JOIN` sur les produits du bloc fait le
             * même travail en 0,26 s (mesuré) — et donne EXACTEMENT le
             * même résultat : le test d'équivalence compare les 3 colonnes
             * ligne à ligne avec la source de vérité (`product_batches`).
             *
             * ⚠️ C'est le MÊME calcul que celui de
             *    `ProductBatch::recalculateProductStock()` : pas une
             *    deuxième dérivation. La formule est ici en un seul
             *    endroit pour que la lecture et l'écriture ne divergent pas.
             */
            $this->recalculateStockForProducts($createdIds);

            $db->commit();
            $inTransaction = false;
        } catch (\Throwable $e) {
            if ($inTransaction) {
                try {
                    $db->rollBack();
                } catch (\Throwable $rollbackError) {
                    error_log('ProductImportService::rollBack error: ' . $rollbackError->getMessage());
                }
            }
            error_log('ProductImportService::importChunk error: ' . $e->getMessage());
            return [
                'success' => false,
                'error' => 'Erreur pendant l\'import : ' . $e->getMessage(),
                'summary' => $summary,
                'rows' => $report,
                'processed' => $rowCount,
                'offset' => $offset,
                'next_offset' => $offset + $rowCount,
                'done' => false,
            ];
        }

        if ($rowCount === 0) {
            /*
             * ⚠️ `done` = le FICHIER est épuisé, pas « le bloc a échoué ».
             *
             *    Il faut le dire explicitement : une confusion ici fait
             *    ARRÊTER le client après le premier bloc (il croit que
             *    l'import est terminé) alors que le fichier n'a été lu
             *    qu'à moitié. C'est exactement le bug rencontré.
             *
             *    On le déduit du fait que le bloc n'a produit AUCUNE
             *    ligne : il n'y avait plus rien à lire.
             *
             *    ⚠️ Le cas « offset au-delà de la fin » est NORMAL : le
             *    client demande un bloc de plus pour savoir que c'est
             *    fini. Ce n'est PAS une erreur : on ne renvoie pas
             *    d'erreur dans ce cas, sinon l'import se termine sur un
             *    message d'échec alors que tout a été importé.
             */
            $totalRows = $this->countDataRows($filePath);
            $termine = ($offset > 0 && $totalRows <= $offset);

            return [
                /*
                 * ⚠️ `success` est vrai UNIQUEMENT quand le bloc était vide
                 *    parce qu'on a atteint la FIN du fichier (cas normal du
                 *    client « par blocs », qui demande un bloc de trop pour
                 *    savoir que c'est fini).
                 *
                 *    Un fichier réellement VIDE (offset 0, aucune ligne de
                 *    données) est une ERREUR : `success` doit être faux.
                 *    L'inversion (`!$termine`) faisait passer un fichier
                 *    vide pour un import réussi.
                 */
                'success' => $termine,
                'error' => $termine ? null : 'Le fichier est vide ou ne contient aucune ligne de données',
                'summary' => $this->emptySummary(),
                'rows' => [],
                'processed' => 0,
                'offset' => $offset,
                'next_offset' => $offset,
                'done' => true,
                'total_rows' => $totalRows,
                'last_names' => [],
            ];
        }

        /*
         * ⚠️ Toutes les lignes du BLOC ont été lues mais AUCUNE n'a pu
         *    être traitée (toutes invalides) : on le dit explicitement,
         *    sinon l'utilisateur ne comprend pas pourquoi rien n'a été
         *    importé.
         *
         *    ⚠️ `done` reste FALSE si le bloc n'était pas le dernier :
         *    le client doit CONTINUER le fichier. `done` ne dépend que
         *    de la fin du FICHIER, jamais de la réussite du bloc.
         */
        $done = $rowCount < $limit;

        if ($summary['created'] === 0 && $summary['updated'] === 0 && $summary['errors'] > 0) {
            return [
                'success' => false,
                'error' => "Aucune ligne n'a pu être importée : "
                    . $summary['errors'] . " erreur(s). Voir le detail.",
                'summary' => $summary,
                'rows' => $report,
                'processed' => $rowCount,
                'offset' => $offset,
                'next_offset' => $offset + $rowCount,
                'done' => $done,
                'total_rows' => $this->countDataRows($filePath),
                'last_names' => $lastNames,
            ];
        }

        /*
         * ⚠️ `done` = ce bloc a atteint la fin du fichier.
         *
         * On le déduit du nombre de lignes PRODUITES par le bloc : si le
         * bloc a produit moins de lignes que la limite demandée, c'est
         * qu'il n'y avait plus rien à lire.
         */
        $done = $rowCount < $limit;

        return [
            'success' => ($summary['created'] + $summary['updated']) > 0,
            'summary' => $summary,
            'rows' => $report,
            'processed' => $rowCount,
            'offset' => $offset,
            'next_offset' => $offset + $rowCount,
            'done' => $done,
            'total_rows' => $this->countDataRows($filePath),
            'last_names' => $lastNames,
        ];
    }

    /**
     * Importe un bloc de lignes d'un fichier de STOCK.
     *
     * ⚠️ Ce chemin est SÉPARÉ du chemin `create`/`update` (voir le
     *    commentaire de dérivation dans `importChunk()`). Il applique les
     *    règles du mode `stock` :
     *      - aucun produit n'est créé ;
     *      - aucune donnée du catalogue n'est lue ni écrite (ni nom, ni
     *        prix, ni catégorie, ni taxe) ;
     *      - la quantité du fichier est AJOUTÉE au stock courant ;
     *      - un nouveau lot est créé, taggé `IMPORT-<date>` ;
     *      - le lookup est SCOPÉ à la boutique cible.
     *
     * ⚠️ Les invariants du protocole par blocs sont les MÊMES que dans
     *    `importChunk()` :
     *      - `done` signifie « le FICHIER est épuisé », jamais « ce bloc a
     *        échoué » ;
     *      - un bloc final vide n'est pas une erreur ;
     *      - le recalc du stock dénormalisé est GROUPÉ (1 requête pour tout
     *        le bloc), pas 2 requêtes par produit ;
     *      - une transaction couvre tout le bloc (rollback si exception).
     *
     * @param int|string|null $shopId  Boutique cible
     * @param string $filePath         Chemin du fichier
     * @param array $options           offset, limit
     *
     * @return array{success:bool, summary:array, rows:array, error?:string,
     *               processed?:int, offset?:int, next_offset?:int,
     *               done?:bool, total_rows?:int, last_names?:array}
     */
    private function importStockChunk($shopId, string $filePath, array $options = []): array
    {
        $offset = max(0, (int)($options['offset'] ?? 0));
        $limit  = (int)($options['limit'] ?? 0);
        if ($limit <= 0) {
            $limit = PHP_INT_MAX;
        }

        try {
            $rows = $this->readRowsRange($filePath, $offset, $limit);
        } catch (\Throwable $e) {
            error_log('ProductImportService::readRows (stock) error: ' . $e->getMessage());
            return [
                'success' => false,
                'error' => 'Impossible de lire le fichier : ' . $e->getMessage(),
                'summary' => $this->emptySummary(),
                'rows' => [],
            ];
        }

        $summary = $this->emptySummary();
        $report = [];
        $lastNames = [];

        // Les lignes en attente, accumulées par blocs de 500 (comme le
        // chemin produits) : le flux ne permet pas de tout collecter
        // d'avance (50 000 chaînes en RAM), on consulte MySQL régulièrement.
        $pending = [];
        $pendingBarcodes = [];
        $pendingNames = [];
        $seenKeys = [];       // dédup des lignes DANS ce bloc
        $rowCount = 0;
        $touchedIds = [];

        $db = \App\Core\Database::getInstance();
        $inTransaction = false;

        try {
            $db->beginTransaction();
            $inTransaction = true;

            foreach ($rows as $row) {
                $line = $row['line'];
                $cells = $row['cells'];
                $rowCount++;

                try {
                    $entry = $this->buildStockLine($cells);
                } catch (\Throwable $e) {
                    $summary['errors']++;
                    $this->addReport($report, [
                        'line' => $line,
                        'status' => 'error',
                        'nom' => $this->readString($cells, 'nom'),
                        'message' => $e->getMessage(),
                    ]);
                    continue;
                }

                // Un doublon DANS le fichier : la même ligne serait
                // appliquée deux fois (le stock serait doublé).
                $dedupKey = $entry['code_barres'] !== ''
                    ? 'bc:' . $entry['code_barres']
                    : 'nom:' . mb_strtolower($entry['nom']);

                if (isset($seenKeys[$dedupKey])) {
                    $summary['skipped']++;
                    $this->addReport($report, [
                        'line' => $line,
                        'status' => 'skipped',
                        'nom' => $entry['nom'],
                        'message' => 'Doublon dans le fichier (déjà traité ligne ' . $seenKeys[$dedupKey] . ')',
                    ]);
                    continue;
                }
                $seenKeys[$dedupKey] = $line;

                $pending[] = ['line' => $line, 'entry' => $entry];
                if ($entry['code_barres'] !== '') {
                    $pendingBarcodes[$entry['code_barres']] = true;
                } else {
                    $pendingNames[$entry['nom']] = true;
                }

                if (count($pending) >= 500) {
                    $touchedIds = array_merge(
                        $touchedIds,
                        $this->writeStockPending(
                            $shopId,
                            array_splice($pending, 0),
                            $pendingBarcodes,
                            $pendingNames,
                            $summary,
                            $report,
                            $lastNames
                        )
                    );
                    $pendingBarcodes = [];
                    $pendingNames = [];
                }
            }

            // Le DERNIER bloc (moins de 500 lignes) doit être écrit aussi.
            if (!empty($pending)) {
                $touchedIds = array_merge(
                    $touchedIds,
                    $this->writeStockPending(
                        $shopId,
                        array_splice($pending, 0),
                        $pendingBarcodes,
                        $pendingNames,
                        $summary,
                        $report,
                        $lastNames
                    )
                );
            }

            /*
             * ⚠️ RECALC GROUPÉ des colonnes dénormalisées de stock.
             *
             * Même méthode que le chemin produits (`recalculateStockForProducts()`),
             * même formule : `produits.stock` est la somme des lots.
             */
            $this->recalculateStockForProducts($touchedIds);

            $db->commit();
            $inTransaction = false;
        } catch (\Throwable $e) {
            if ($inTransaction) {
                try {
                    $db->rollBack();
                } catch (\Throwable $rollbackError) {
                    error_log('ProductImportService::rollBack (stock) error: ' . $rollbackError->getMessage());
                }
            }
            error_log('ProductImportService::importStockChunk error: ' . $e->getMessage());
            return [
                'success' => false,
                'error' => 'Erreur pendant l\'import : ' . $e->getMessage(),
                'summary' => $summary,
                'rows' => $report,
                'processed' => $rowCount,
                'offset' => $offset,
                'next_offset' => $offset + $rowCount,
                'done' => false,
            ];
        }

        if ($rowCount === 0) {
            // Même contrat que le chemin produits : un bloc vide signifie
            // « fichier épuisé » si on a déjà lu des lignes, sinon c'est
            // une erreur (fichier vide).
            $totalRows = $this->countDataRows($filePath);
            $termine = ($offset > 0 && $totalRows <= $offset);

            return [
                'success' => $termine,
                'error' => $termine ? null : 'Le fichier est vide ou ne contient aucune ligne de données',
                'summary' => $this->emptySummary(),
                'rows' => [],
                'processed' => 0,
                'offset' => $offset,
                'next_offset' => $offset,
                'done' => true,
                'total_rows' => $totalRows,
                'last_names' => [],
            ];
        }

        $done = $rowCount < $limit;

        if ($summary['stock_added'] === 0 && $summary['errors'] > 0 && $summary['skipped'] === 0) {
            return [
                'success' => false,
                'error' => "Aucune ligne n'a pu être importée : "
                    . $summary['errors'] . " erreur(s). Voir le detail.",
                'summary' => $summary,
                'rows' => $report,
                'processed' => $rowCount,
                'offset' => $offset,
                'next_offset' => $offset + $rowCount,
                'done' => $done,
                'total_rows' => $this->countDataRows($filePath),
                'last_names' => $lastNames,
            ];
        }

        return [
            'success' => ($summary['stock_added'] + $summary['skipped']) > 0,
            'summary' => $summary,
            'rows' => $report,
            'processed' => $rowCount,
            'offset' => $offset,
            'next_offset' => $offset + $rowCount,
            'done' => $done,
            'total_rows' => $this->countDataRows($filePath),
            'last_names' => $lastNames,
        ];
    }

    /**
     * Transforme une ligne de fichier en entrée de stock.
     *
     * ⚠️ Ce mode ne lit QUE `code_barres`, `nom`, `stock` et
     *    `date_expiration`. Les autres colonnes du produit ne sont pas
     *    lues : un fichier `{code_barres, stock}` est un fichier VALIDE.
     *
     * ⚠️ Les règles de rejet :
     *    - `stock` absent ou non numérique → erreur ;
     *    - `stock` négatif → erreur (un import « entrée » ne retire pas
     *      de marchandise) ;
     *    - `stock` = 0 → ce n'est pas une erreur, mais la ligne est
     *      SANS EFFET (« ajouter 0 ») : elle est traitée comme ignorée
     *      plus bas, au moment de l'écriture ;
     *    - ni `code_barres` ni `nom` → erreur (aucune clé de résolution).
     *
     * @throws \RuntimeException si la ligne est inexploitable.
     */
    private function buildStockLine(array $cells): array
    {
        $codeBarres = $this->readBarcode($cells, 'code_barres');
        $nom = trim($this->readString($cells, 'nom'));

        if ($codeBarres === '' && $nom === '') {
            throw new \RuntimeException('Code-barres ou nom manquant : impossible de retrouver le produit');
        }

        $stock = $this->readNumber($cells, 'stock');
        if ($stock === null) {
            throw new \RuntimeException('Quantité de stock manquante ou invalide');
        }
        if ($stock < 0) {
            throw new \RuntimeException('Quantité de stock négative refusée');
        }

        return [
            'code_barres' => $codeBarres,
            'nom' => $nom !== '' ? mb_substr($nom, 0, 100) : '',
            'stock' => $stock,
            'date_expiration' => $this->readDate($cells, 'date_expiration'),
        ];
    }

    /**
     * Écrit un bloc de lignes de stock.
     *
     * ⚠️ Le lookup est fait en DEUX requêtes batchées (1 par lot de 500) :
     *    une sur les code-barres, une sur les noms. Les deux sont SCOPÉS à
     *    la boutique cible : un produit d'une autre boutique est traité
     *    comme ABSENT (le stock d'une autre boutique n'est jamais touché).
     *
     * @param array $pending      Lignes en attente (line + entry)
     * @param array $pendingBarcodes  Code-barres à résoudre
     * @param array $pendingNames      Noms à résoudre (repli)
     * @param array $summary      Compteurs (par référence)
     * @param array $report       Rapport ligne à ligne (par référence)
     * @param array $lastNames    Noms des derniers produits traités (par référence)
     *
     * @return array<int,int> Les ids des produits dont le stock a changé
     */
    private function writeStockPending(
        $shopId,
        array $pending,
        array $pendingBarcodes,
        array $pendingNames,
        array &$summary,
        array &$report,
        array &$lastNames = []
    ): array {
        $touchedIds = [];
        $batchNumber = $this->importBatchNumber();

        $shopIdInt = ($shopId === null || $shopId === '') ? null : (int)$shopId;

        // ── Lookup batché, scopé à la boutique ──
        $idsByBarcode = [];
        if (!empty($pendingBarcodes)) {
            $idsByBarcode = $this->productModel->findIdsByBarcodesInShop(
                array_keys($pendingBarcodes),
                $shopIdInt
            );
        }

        $idsByName = [];
        if (!empty($pendingNames)) {
            $idsByName = $this->productModel->findIdsByNamesInShop(
                array_keys($pendingNames),
                $shopIdInt
            );
        }

        /*
         * ⚠️ Les stocks AVANT sont lus EN UNE REQUÊTE pour tout le bloc.
         *
         * Les lire produit par produit (`getStockTotals([$id])` dans la
         * boucle) ferait 1 requête de plus par produit : le mode stock
         * passerait de 2 à 3 requêtes par produit, soit une régression
         * de performance mesurée (cf. docs/IMPORT_PAR_BLOCS.md §3).
         *
         * On résout d'abord les ids, puis on lit les stocks d'un coup.
         */
        $resolvedIds = [];
        foreach ($pending as $item) {
            $entry = $item['entry'];
            $cle = $entry['code_barres'];

            if ($cle !== '') {
                $pid = $idsByBarcode[$cle] ?? null;
            } else {
                $pid = $idsByName[$entry['nom']] ?? null;
            }

            if ($pid === null) {
                continue;
            }
            $resolvedIds[(int)$pid] = true;
        }

        $stockBefore = $this->batchModel->getStockTotals(array_keys($resolvedIds));

        foreach ($pending as $item) {
            $line = $item['line'];
            $entry = $item['entry'];

            $productId = null;
            $cle = $entry['code_barres'];

            if ($cle !== '') {
                $productId = $idsByBarcode[$cle] ?? null;
                if ($productId === null) {
                    $summary['skipped']++;
                    $this->addReport($report, [
                        'line' => $line,
                        'status' => 'skipped',
                        'nom' => $entry['nom'],
                        'message' => 'Produit introuvable dans la boutique (code-barres ' . $cle . ')',
                    ]);
                    continue;
                }
            } else {
                $productId = $idsByName[$entry['nom']] ?? null;
                if ($productId === null) {
                    $summary['skipped']++;
                    $this->addReport($report, [
                        'line' => $line,
                        'status' => 'skipped',
                        'nom' => $entry['nom'],
                        'message' => 'Produit introuvable ou ambigu dans la boutique (nom « ' . $entry['nom'] . '»)',
                    ]);
                    continue;
                }
            }

            // ⚠️ « Ajouter 0 » ne veut rien dire : la ligne est ignorée,
            //    pas comptée comme une erreur.
            if ((float)$entry['stock'] <= 0) {
                $summary['skipped']++;
                $this->addReport($report, [
                    'line' => $line,
                    'status' => 'skipped',
                    'nom' => $entry['nom'],
                    'message' => 'Quantité nulle : aucun lot créé',
                ]);
                continue;
            }

            try {
                // Le stock AVANT, pour le rapport « avant → après ».
                $before = (float)($stockBefore[(int)$productId] ?? 0);

                $this->createBatchForProduct(
                    (int)$productId,
                    (float)$entry['stock'],
                    $entry['date_expiration'],
                    $batchNumber
                );

                $after = $before + (float)$entry['stock'];

                $summary['stock_added']++;
                $summary['stock_quantity'] += (float)$entry['stock'];
                $touchedIds[] = (int)$productId;

                $lastNames[] = $entry['nom'] !== '' ? $entry['nom'] : ('#' . $productId);
                if (count($lastNames) > 5) {
                    array_shift($lastNames);
                }

                $this->addReport($report, [
                    'line' => $line,
                    'status' => 'updated',
                    'nom' => $entry['nom'],
                    'message' => 'Stock ' . $this->formatQuantity($before)
                        . ' → ' . $this->formatQuantity($after)
                        . ' (+' . $this->formatQuantity((float)$entry['stock']) . ')',
                ]);
            } catch (\Throwable $e) {
                error_log('ProductImportService::writeStock error (ligne ' . $line . '): ' . $e->getMessage());
                $summary['errors']++;
                $this->addReport($report, [
                    'line' => $line,
                    'status' => 'error',
                    'nom' => $entry['nom'],
                    'message' => 'Enregistrement impossible : ' . $e->getMessage(),
                ]);
            }
        }

        return $touchedIds;
    }

    /**
     * Formate une quantité pour le rapport (sans décimale inutile).
     */
    private function formatQuantity(float $value): string
    {
        if (floor($value) === $value) {
            return (string)(int)$value;
        }
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }

    /**
     * Recalcule les colonnes dénormalisées de stock pour un ensemble de
     * produits, en UN SEUL `UPDATE ... JOIN`.
     *
     * ⚠️ C'est la version GROUPÉE de `ProductBatch::recalculateProductStock()`.
     *
     *    La méthode d'origine fait 2 requêtes par produit (un SELECT
     *    d'agrégat sur ses lots + un UPDATE). Sur 5 000 produits : 13 s,
     *    soit PLUS que la création des produits elle-même (13,8 s).
     *
     *    Un seul `UPDATE ... JOIN` fait le même travail en 0,26 s
     *    (mesuré sur une base jetable, 5 000 produits / 8 600 lots).
     *
     * ⚠️ La FORMULE est IDENTIQUE à celle de la méthode d'origine :
     *      - `stock`            = somme de TOUS les lots ;
     *      - `available_stock`  = somme des lots NON périmés ;
     *      - `nearest_expiration_date` = la date la plus proche parmi les
     *        lots non périmés qui ont du stock.
     *    C'est le MÊME calcul : pas une deuxième dérivation. Si les deux
     *    divergeaient, le stock affiché serait faux après un import.
     *
     * ⚠️ Les produits sont regroupés par ID (les doublons sont écartés)
     *    et le JOIN porte sur la source de vérité (`product_batches`) :
     *    un produit sans lot reste à 0, pas NULL.
     *
     * @param array<int,int> $productIds
     */
    private function recalculateStockForProducts(array $productIds): void
    {
        if (empty($productIds)) {
            return;
        }

        $ids = array_values(array_unique(array_map('intval', $productIds)));
        if (empty($ids)) {
            return;
        }

        // Le nombre de placeholders est borné : MySQL en accepte 65 535,
        // mais on découpe à 1 000 pour rester comfortably en dessous.
        foreach (array_chunk($ids, 1000) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));

            /*
             * ⚠️ La liste d'ids apparaît DEUX FOIS dans le SQL (dans la
             *    sous-requête d'agrégat, et dans le WHERE final). Les
             *    placeholders sont donc aussi en double — et les
             *    paramètres doivent être passés DEUX FOIS, sinon MySQL
             *    répond « SQLSTATE[HY093]: Invalid parameter number ».
             */
            $params = array_merge($chunk, $chunk);

            $sql = "UPDATE produits p
                    LEFT JOIN (
                        SELECT b.product_id,
                               SUM(b.stock) AS total,
                               SUM(CASE WHEN b.date_expiration IS NULL OR b.date_expiration >= CURDATE()
                                        THEN b.stock ELSE 0 END) AS available,
                               MIN(CASE WHEN b.date_expiration IS NOT NULL AND b.stock > 0
                                         AND b.date_expiration >= CURDATE()
                                        THEN b.date_expiration END) AS nearest
                        FROM product_batches b
                        WHERE b.product_id IN ($in)
                        GROUP BY b.product_id
                    ) agg ON agg.product_id = p.id
                    SET p.stock = COALESCE(agg.total, 0),
                        p.available_stock = COALESCE(agg.available, 0),
                        p.nearest_expiration_date = agg.nearest
                    WHERE p.id IN ($in)";

            \App\Core\Database::getInstance()->query($sql, $params);
        }
    }

    /**
     * Compte les lignes de DONNÉES d'un fichier (en-tête exclu).
     *
     * ⚠️ C'est ce qui permet d'afficher « 12 340 / 50 000 » et un
     *    pourcentage DÈS LE DÉPART, avant le moindre produit traité.
     *
     *    Mesuré : CSV 0,03 s (comptage des sauts de ligne) ; .xlsx
     *    0,73 s à 1,15 s (un scan XML de la première feuille).
     *
     * ⚠️ Le comptage est une ESTIMATION pour le .xlsx : il compte les
     *    éléments `<row>` de la première feuille. Le nombre final
     *    communiqué par l'import fait foi.
     *
     * @return int Nombre de lignes de données (-1 si le compte est impossible)
     */
    public function countDataRows(string $filePath): int
    {
        $extension = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));

        if ($extension === 'csv' || $extension === 'txt') {
            $handle = @fopen($filePath, 'r');
            if (!$handle) {
                return -1;
            }
            $count = 0;
            $headerSeen = false;
            while (($row = fgetcsv($handle, 0, ';')) !== false) {
                if ($row === [null] || $row === false) {
                    continue;
                }
                if (!$this->rowHasData($row)) {
                    continue;
                }
                if (!$headerSeen) {
                    $headerSeen = true;
                    continue;
                }
                $count++;
            }
            fclose($handle);

            return $count;
        }

        // .xlsx : on compte les `<row>` de la première feuille.
        try {
            $zip = new \ZipArchive();
            if ($zip->open($filePath) !== true) {
                return -1;
            }

            $sheetPath = null;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);
                if (preg_match('#^xl/worksheets/sheet\d+\.xml$#', (string)$name)) {
                    $sheetPath = (string)$name;
                    break;
                }
            }
            if ($sheetPath === null) {
                $zip->close();
                return -1;
            }

            $xml = new \XMLReader();
            $xml->open('zip://' . $filePath . '#' . $sheetPath);
            $rows = 0;
            while (@$xml->read()) {
                if ($xml->nodeType === \XMLReader::ELEMENT && $xml->name === 'row') {
                    $rows++;
                }
            }
            $xml->close();
            $zip->close();

            // On retire l'en-tête.
            return max(0, $rows - 1);
        } catch (\Throwable $e) {
            error_log('ProductImportService::countDataRows error: ' . $e->getMessage());
            return -1;
        }
    }

    /**
     * Écrit les lignes en attente, une fois le lookup fait.
     *
     * ⚠️ Cette méthode est le cœur de l'import en flux : les lignes sont
     *    accumulées par blocs de 500, MySQL est consulté pour le bloc
     *    entier (1 requête), puis les lignes sont écrites une par une.
     *
     * La sémantique est IDENTIQUE à celle de la version d'origine
     * (ligne par ligne) :
     *   - code-barres en double dans le fichier  → ignoré ;
     *   - produit déjà existant + mode `create`  → ignoré ;
     *   - produit déjà existant + mode `update`  → mis à jour ;
     *   - sinon                                  → créé (+ son lot).
     *
     * @param array $pending      Lignes en attente (line + product).
     * @param array $existingIds  Code-barres → id de produit existant.
     * @param array $summary      Compteurs (par référence).
     * @param array $report       Rapport ligne à ligne (par référence).
     * @param array $lastNames    Noms des derniers produits traités (par
     *                            référence) : c'est ce que l'interface
     *                            affiche pendant l'import.
     * @param int|string|null $shopId Boutique cible (migration 2026_12_05) :
     *                            sert au filet « Duplicate entry », qui doit
     *                            retrouver le produit DANS CETTE BOUTIQUE.
     *
     * @return array<int,int> Les ids des produits CRÉÉS dans ce lot
     *                        (pour le recalc groupé du stock).
     */
    private function writePending(
        array $pending,
        array $existingIds,
        string $mode,
        array &$summary,
        array &$report,
        array &$lastNames = [],
        $shopId = null
    ): array {
        // ⚠️ Normalisation du type : `resolveDuplicateBarcode()` attend
        //    un `?int`, et `$shopId` peut venir d'une chaîne (l'API lit
        //    le POST en texte). Sans cette conversion, une chaîne vide
        //    lèverait un TypeError au lieu d'être traitée comme « pas de
        //    boutique ».
        $shopId = $this->normalizeShopId($shopId);

        $createdIds = [];

        /*
         * ⚠️ LE MODE « update » A SON PROPRE CHEMIN (`writeUpdates()`).
         *
         * Pourquoi : le stock doit REMPLACER la valeur du fichier (et non
         * s'y ajouter), et cette opération se fait en TROIS temps :
         *   1. mettre à jour les DONNÉES du produit (nom, prix…) ;
         *   2. vider les lots existants (une requête par lot de 500) ;
         *   3. créer le lot portant la valeur du fichier.
         *
         * L'ordre 1 → 2 → 3 est délibéré : si la mise à jour des données
         * échoue, le stock du produit n'a PAS été vidé. L'inverse
         * (vider d'abord) perdrait le stock d'un produit dont l'écriture
         * a échoué.
         *
         * Le cas « le fichier n'a pas de colonne stock » est traité dans
         * `updateProduct()` : le stock n'est alors pas touché du tout.
         */
        if ($mode === 'update') {
            return $this->writeUpdates($pending, $existingIds, $summary, $report, $lastNames, $shopId);
        }

        foreach ($pending as $item) {
            $line = $item['line'];
            $product = $item['product'];
            $barcodeKey = $product['code_barres'];

            $existingId = $existingIds[$barcodeKey] ?? null;

            if ($existingId !== null) {
                $summary['skipped']++;
                $this->addReport($report, [
                    'line' => $line,
                    'status' => 'skipped',
                    'nom' => $product['nom'],
                    'message' => 'Produit déjà existant (code-barres ' . $barcodeKey . ')',
                ]);
                continue;
            }

            try {
                $newId = $this->createProduct($product);
                $summary['created']++;
                $status = 'created';
                $message = 'Produit créé';
                if ($newId > 0) {
                    $createdIds[] = $newId;
                }
            } catch (\Throwable $e) {
                /*
                 * ⚠️ FILET DE SÉCURITÉ : « Duplicate entry … ».
                 *
                 * L'UNIQUE sur `code_barres` est COMPOSITE
                 * `(shop_id, code_barres)` (migration 2026_12_05) : il ne
                 * dépend pas du code-barres seul, mais du couple. Or le
                 * lookup de l'import applique la règle « boutique inactive
                 * = produit introuvable ». Un produit d'une boutique
                 * DÉSACTIVÉE est donc invisible au lookup, mais l'INSERT
                 * échoue quand même sur l'UNIQUE.
                 *
                 * Au lieu de compter une erreur (l'utilisateur voit
                 * « Enregistrement impossible » sur TOUTES les lignes), on
                 * retrouve le produit existant — hors filtre d'activité —
                 * et on l'ignore : le mode `create` ne modifie jamais un
                 * produit existant.
                 *
                 * ⚠️ LE FILET EST SCOPÉ À LA BOUTIQUE CIBLE. Si le
                 *    code-barres n'existe QUE dans une AUTRE boutique, ce
                 *    n'est PAS un doublon : le produit doit être CRÉÉ dans
                 *    la boutique cible (c'est le gain de P1). Le filet ne
                 *    doit donc pas confondre « doublon » et « code-barres
                 *    déjà pris ailleurs ».
                 */
                $existingOnDuplicate = $this->resolveDuplicateBarcode($barcodeKey, $shopId);

                if ($existingOnDuplicate === null) {
                    /*
                     * ⚠️ Le code-barres peut être DÉJÀ PRIS DANS UNE AUTRE
                     *    BOUTIQUE (possible et NORMAL depuis P1 : un EAN est
                     *    global par nature).
                     *
                     *    Si l'UNIQUE est encore GLOBAL (migration
                     *    2026_12_05 pas appliquée sur ce serveur), la base
                     *    refuse l'INSERT alors que le produit n'existe pas
                     *    dans la boutique cible. Le dire clairement évite
                     *    de croire à un produit corrompu : c'est un
                     *    prérequis de DÉPLOIEMENT, pas une erreur de
                     *    fichier.
                     */
                    $otherShopId = $this->shopIdPortantCeCodeBarres($barcodeKey, $shopId);

                    if ($otherShopId !== null) {
                        $summary['errors']++;
                        $this->addReport($report, [
                            'line' => $line,
                            'status' => 'error',
                            'nom' => $product['nom'],
                            'message' => 'Code-barres déjà utilisé dans une autre boutique '
                                . '(migration 2026_12_05 à appliquer sur ce serveur).',
                        ]);
                        continue;
                    }

                    error_log('ProductImportService::write error (ligne ' . $line . '): ' . $e->getMessage());
                    $summary['errors']++;
                    $this->addReport($report, [
                        'line' => $line,
                        'status' => 'error',
                        'nom' => $product['nom'],
                        'message' => 'Enregistrement impossible : ' . $e->getMessage(),
                    ]);
                    continue;
                }

                $summary['skipped']++;
                $this->addReport($report, [
                    'line' => $line,
                    'status' => 'skipped',
                    'nom' => $product['nom'],
                    'message' => 'Produit déjà existant (code-barres ' . $barcodeKey . ')',
                ]);
                continue;
            }

            $summary['total']++;

            // Les 5 derniers noms traités : l'interface les affiche pour
            // montrer que l'import avance (et non qu'il est planté).
            $lastNames[] = (string)$product['nom'];
            if (count($lastNames) > 5) {
                array_shift($lastNames);
            }

            $this->addReport($report, [
                'line' => $line,
                'status' => $status,
                'nom' => $product['nom'],
                'message' => $message,
            ]);
        }

        return $createdIds;
    }

    /**
     * Écrit les mises à jour de produits existants (mode `update`).
     *
     * ⚠️ LE STOCK REMPLACE LA VALEUR DU FICHIER (il ne s'y ajoute plus).
     *
     *    L'ordre des opérations est délibéré :
     *      1. mise à jour des DONNÉES du produit (nom, prix, catégorie…) ;
     *      2. mise à zéro des lots existants ;
     *      3. création du lot portant la valeur du fichier.
     *
     *    Si l'étape 1 échoue, le stock n'est PAS vidé : un produit dont
     *    l'écriture a échoué garde son stock. (Vider d'abord perdrait le
     *    stock d'un produit qui n'a pas pu être mis à jour.)
     *
     * ⚠️ La mise à zéro de l'étape 2 est BATCHÉE : une requête pour 500
     *    produits. Faite produit par produit, elle ferait passer le mode
     *    « update » de 2 à 3 requêtes par produit — soit une régression de
     *    la performance mesurée (cf. docs/IMPORT_PAR_BLOCS.md §3).
     *
     * ⚠️ Seuls les produits dont le FICHIER porte une colonne de stock
     *    ont leurs lots vidés (`has_stock_column`) : un fichier de produits
     *    classique (sans colonne stock) ne doit PAS vider le stock.
     *
     * @param array $pending      Lignes en attente (line + product)
     * @param array $existingIds  Code-barres → id de produit existant
     * @param array $summary      Compteurs (par référence)
     * @param array $report       Rapport ligne à ligne (par référence)
     * @param array $lastNames    Noms des derniers produits traités (par référence)
     * @param int|string|null $shopId Boutique cible (migration 2026_12_05) :
     *                            sert au filet « Duplicate entry », qui doit
     *                            retrouver le produit DANS CETTE BOUTIQUE.
     *
     * @return array<int,int> Les ids des produits mis à jour (pour le
     *                        recalc groupé du stock)
     */
    private function writeUpdates(
        array $pending,
        array $existingIds,
        array &$summary,
        array &$report,
        array &$lastNames = [],
        $shopId = null
    ): array {
        // ⚠️ Même normalisation que dans `writePending()` : `$shopId`
        //    peut venir d'une chaîne (le POST de l'API est en texte).
        $shopId = $this->normalizeShopId($shopId);

        $updatedIds = [];

        /*
         * ⚠️ PASSE 1 : on met à jour les DONNÉES des produits.
         *
         * Les ids des lots à vider ne sont collectés qu'APRÈS cette
         * passe : un produit dont la mise à jour a échoué garde son
         * stock.
         */
        $toUpdate = [];

        foreach ($pending as $item) {
            $line = $item['line'];
            $product = $item['product'];
            $barcodeKey = $product['code_barres'];

            $existingId = $existingIds[$barcodeKey] ?? null;

            if ($existingId === null) {
                /*
                 * ⚠️ Le produit n'a pas été trouvé par le lookup : il peut
                 *    exister quand même (boutique INACTIVE : le lookup
                 *    l'ignore, mais l'UNIQUE global sur `code_barres`
                 *    existe). On applique la même politique que le mode
                 *    `create` : on tente la création, et le filet de
                 *    sécurité « Duplicate entry » rattrape le cas.
                 */
                try {
                    $newId = $this->createProduct($product);
                    $summary['created']++;
                    $summary['total']++;
                    if ($newId > 0) {
                        $updatedIds[] = (int)$newId;
                    }
                    $lastNames[] = (string)$product['nom'];
                    if (count($lastNames) > 5) {
                        array_shift($lastNames);
                    }
                    $this->addReport($report, [
                        'line' => $line,
                        'status' => 'created',
                        'nom' => $product['nom'],
                        'message' => 'Produit créé',
                    ]);
                } catch (\Throwable $e) {
                    /*
                     * ⚠️ FILET DE SÉCURITÉ (mode `update`) : l'INSERT a été
                     *    refusé par l'UNIQUE. Le produit à mettre à jour
                     *    existe peut-être dans une boutique INACTIVE (le
                     *    lookup l'ignore) — on le retrouve hors filtre
                     *    d'activité.
                     *
                     *    Le filet est SCOPÉ à la boutique cible : un
                     *    code-barres déjà pris dans une AUTRE boutique
                     *    n'est pas le produit à mettre à jour.
                     */
                    $existingOnDuplicate = $this->resolveDuplicateBarcode($barcodeKey, $shopId);

                    if ($existingOnDuplicate === null) {
                        // Le code-barres est peut-être déjà pris dans une
                        // autre boutique : message clair (prérequis de
                        // déploiement), sinon l'erreur SQL brute.
                        $otherShopId = $this->shopIdPortantCeCodeBarres($barcodeKey, $shopId);

                        if ($otherShopId !== null) {
                            $summary['errors']++;
                            $this->addReport($report, [
                                'line' => $line,
                                'status' => 'error',
                                'nom' => $product['nom'],
                                'message' => 'Code-barres déjà utilisé dans une autre boutique '
                                    . '(migration 2026_12_05 à appliquer sur ce serveur).',
                            ]);
                            continue;
                        }

                        error_log('ProductImportService::write error (ligne ' . $line . '): ' . $e->getMessage());
                        $summary['errors']++;
                        $this->addReport($report, [
                            'line' => $line,
                            'status' => 'error',
                            'nom' => $product['nom'],
                            'message' => 'Enregistrement impossible : ' . $e->getMessage(),
                        ]);
                        continue;
                    }

                    $toUpdate[] = ['line' => $line, 'product' => $product, 'id' => $existingOnDuplicate];
                }
                continue;
            }

            $toUpdate[] = ['line' => $line, 'product' => $product, 'id' => (int)$existingId];
        }

        /*
         * ⚠️ PASSE 2 : mise à jour des données des produits trouvés.
         *
         * On écrit les DONNÉES d'abord, sans toucher au stock : le stock
         * est traité à la passe 3, une fois l'écriture réussie.
         */
        $stockTargets = [];

        foreach ($toUpdate as $target) {
            $line = $target['line'];
            $product = $target['product'];
            $id = (int)$target['id'];

            try {
                // ⚠️ `updateProduct()` n'écrit QUE les données du produit :
                //    le stock est traité à la passe 3, une fois l'écriture
                //    réussie (cf. le commentaire de la méthode).
                $this->updateProduct($id, $product);

                $summary['updated']++;
                $summary['total']++;
                $updatedIds[] = $id;

                if (!empty($product['has_stock_column'])) {
                    $stockTargets[$id] = true;
                }

                $lastNames[] = (string)$product['nom'];
                if (count($lastNames) > 5) {
                    array_shift($lastNames);
                }

                $this->addReport($report, [
                    'line' => $line,
                    'status' => 'updated',
                    'nom' => $product['nom'],
                    'message' => 'Produit mis à jour',
                ]);
            } catch (\Throwable $e) {
                error_log('ProductImportService::write error (ligne ' . $line . '): ' . $e->getMessage());
                $summary['errors']++;
                $this->addReport($report, [
                    'line' => $line,
                    'status' => 'error',
                    'nom' => $product['nom'],
                    'message' => 'Enregistrement impossible : ' . $e->getMessage(),
                ]);
            }
        }

        /*
         * ⚠️ PASSE 3 : le STOCK.
         *
         *   a) les lots existants des produits mis à jour sont VIDÉS
         *      (une requête par lot de 500) ;
         *   b) un lot portant la valeur du fichier est créé (1 INSERT).
         *
         * Les deux étapes ne concernent QUE les produits dont la mise à
         * jour a RÉUSSI (passe 2) et dont le fichier porte une colonne
         * de stock.
         */
        if (!empty($stockTargets)) {
            $this->batchModel->zeroStockForProducts(array_keys($stockTargets));

            $batchNumber = $this->importBatchNumber();

            foreach ($toUpdate as $target) {
                $id = (int)$target['id'];
                if (!isset($stockTargets[$id])) {
                    continue;
                }
                $product = $target['product'];

                try {
                    $this->createBatchForProduct(
                        $id,
                        (float)$product['stock'],
                        $product['date_expiration'],
                        $batchNumber
                    );
                } catch (\Throwable $e) {
                    error_log('ProductImportService::writeStock (update) error (ligne ' . $target['line'] . '): ' . $e->getMessage());
                    $summary['errors']++;
                    $this->addReport($report, [
                        'line' => $target['line'],
                        'status' => 'error',
                        'nom' => $product['nom'],
                        'message' => 'Stock non mis à jour : ' . $e->getMessage(),
                    ]);
                }
            }
        }

        return $updatedIds;
    }

    /**
     * Retrouve un produit par code-barres, y compris si sa boutique est
     * désactivée (le lookup normal l'ignore).
     *
     * ⚠️ Appelé UNIQUEMENT quand la base a refusé l'écriture sur l'UNIQUE
     *    `produits.uk_produit_shop_code` : la présence du produit est donc
     *    GARANTIE dans la boutique cible. La requête sert à récupérer son
     *    id pour appliquer la politique « mise à jour » ou « ignorer ».
     *
     * ⚠️ Le filtre de BOUTIQUE est obligatoire (migration 2026_12_05) :
     *    l'UNIQUE est composite, donc le même code-barres peut coexister
     *    dans deux boutiques. Sans ce filtre, on retrouverait le produit
     *    d'une AUTRE boutique et l'import l'écraserait.
     *
     * @param string   $barcode
     * @param int|null $shopId Boutique cible (null = pas de filtre)
     * @return int|null L'id du produit, ou null s'il est introuvable.
     */
    private function resolveDuplicateBarcode(string $barcode, ?int $shopId = null): ?int
    {
        try {
            return $this->productModel->findIdByBarcodeAnyShop(
                $barcode,
                $shopId !== null ? (int)$shopId : null
            );
        } catch (\Throwable $e) {
            error_log('ProductImportService::resolveDuplicateBarcode error: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * La boutique qui porte DÉJÀ ce code-barres, hors boutique cible.
     *
     * ⚠️ Sert à distinguer deux échecs qui se ressemblent :
     *   - « doublon dans MA boutique » → la ligne doit être IGNORÉE ;
     *   - « code-barres déjà pris dans UNE AUTRE boutique » → la ligne doit
     *     être CRÉÉE chez moi (c'est le gain de P1), mais la base la refuse
     *     tant que l'UNIQUE global n'est pas devenu composite.
     *
     * @param string   $barcode
     * @param int|null $shopId  Boutique cible (null = pas de filtre)
     * @return int|null L'id de la boutique qui porte ce code-barres, ou null
     */
    private function shopIdPortantCeCodeBarres(string $barcode, ?int $shopId = null): ?int
    {
        try {
            $sql = 'SELECT shop_id FROM produits WHERE code_barres = :code_barres';
            $params = [':code_barres' => $barcode];

            if ($shopId !== null) {
                $sql .= ' AND shop_id <> :shop_id';
                $params[':shop_id'] = $shopId;
            }

            $sql .= ' ORDER BY id ASC LIMIT 1';

            $row = $this->db->fetch($sql, $params);
            if (!$row || $row['shop_id'] === null) {
                return null;
            }
            return (int)$row['shop_id'];
        } catch (\Throwable $e) {
            error_log('ProductImportService::shopIdPortantCeCodeBarres error: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Normalise un identifiant de boutique venant du POST (texte) ou du
     * code (entier).
     *
     * ⚠️ L'API lit le corps en texte : `shop_id` arrive donc en chaîne.
     *    `(int)''` vaut 0, qui serait une boutique INEXISTANTE : le
     *    « pas de boutique » doit rester `null`.
     *
     * @param int|string|null $shopId
     * @return int|null
     */
    private function normalizeShopId($shopId): ?int
    {
        if ($shopId === null || $shopId === '') {
            return null;
        }
        $int = (int)$shopId;
        return $int > 0 ? $int : null;
    }

    // MARK: Modèle

    /**
     * Génère le fichier modèle (.xlsx) contenant les en-têtes attendus,
     * une ligne d'exemple et un onglet « Aide ». Le contenu est envoyé
     * directement en sortie HTTP.
     */
    public function sendTemplate(): void
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Produits');

        $headers = array_keys(self::HEADER_ALIASES);
        $sheet->fromArray($headers, null, 'A1');

        $example = [
            '5400141352573',
            'Lait Frais 1L',
            'Comestible',
            '800',
            '24',
            '5',
            'A',
            'unite',
            'BIE',
            '%',
            '0',
            '%',
            '0',
            '',
        ];
        $sheet->fromArray($example, null, 'A2');

        // ⚠️ La colonne « code_barres » doit être en format TEXTE (« @ ») :
        // Excel convertit automatiquement un code-barres à 13 chiffres en
        // date (affichage « 5/17/23070765319 »), ce qui corrompt la saisie
        // et le round-trip export → import.
        $sheet->setCellValueExplicit('A2', '5400141352573', DataType::TYPE_STRING);
        $sheet->getStyle('A:A')->getNumberFormat()->setFormatCode('@');

        // Mise en forme de l'en-tête + largeurs de colonnes lisibles.
        $sheet->getStyle('A1:N1')->getFont()->setBold(true);
        $sheet->getStyle('A1:N1')->getFill()
            ->setFillType(Fill::FILL_SOLID)
            ->getStartColor()->setARGB('FF0B5E88');
        $sheet->getStyle('A1:N1')->getFont()->getColor()->setARGB('FFFFFFFF');

        $widths = [18, 30, 20, 14, 12, 14, 16, 14, 16, 14, 16, 18, 18, 18];
        foreach ($widths as $i => $width) {
            $sheet->getColumnDimensionByColumn($i + 1)->setWidth($width);
        }

        // Deuxième feuille : rappel des règles.
        $sheet2 = $spreadsheet->createSheet();
        $sheet2->setTitle('Aide');
        $sheet2->fromArray([
            ['Colonne', 'Obligatoire', 'Description'],
            ['code_barres', 'Non', 'Généré automatiquement si vide. Doit être unique. ' .
                'La cellule doit être en format TEXTE : Excel transforme sinon un ' .
                'code-barres à 13 chiffres en date.'],
            ['nom', 'Oui', 'Nom du produit.'],
            ['categorie', 'Oui', 'Catégorie existante (insensible à la casse).'],
            ['prix', 'Oui', 'Prix de vente en Fc.'],
            ['stock', 'Non', 'Stock initial. 0 par défaut.'],
            ['stock_minimum', 'Non', "Seuil d'alerte de stock. 0 par défaut."],
            ['taxe', 'Non', 'Étiquette (A, B, C…) ou groupe de taxe. Groupe A par défaut.'],
            ['product_type', 'Non', 'unite ou coupe.'],
            ['prod_service', 'Non', 'BIE, SER ou TAX.'],
            ['remise_type', 'Non', '% ou CDF.'],
            ['remise_value', 'Non', 'Valeur de la remise.'],
            ['taxe_specifique_type', 'Non', '% ou CDF.'],
            ['taxe_specifique_value', 'Non', 'Valeur de la taxe spécifique.'],
            ['date_expiration', 'Non', 'Format YYYY-MM-DD ou JJ/MM/AAAA.'],
        ], null, 'A1');
        $sheet2->getStyle('A1:C1')->getFont()->setBold(true);
        $sheet2->getColumnDimensionByColumn(1)->setWidth(26);
        $sheet2->getColumnDimensionByColumn(2)->setWidth(14);
        $sheet2->getColumnDimensionByColumn(3)->setWidth(60);

        // `createSheet()` bascule la feuille active : on revient sur « Produits »
        // pour que le modèle s'ouvre sur les en-têtes.
        $spreadsheet->setActiveSheetIndex(0);

        $filename = 'modele_import_produits.xlsx';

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
     * Génère le fichier modèle (.xlsx) de l'IMPORT DE STOCKS.
     *
     * ⚠️ Ce modèle est DIFFÉRENT du modèle produits : il ne porte que
     *    les colonnes utiles à un réapprovisionnement. Un fichier qui
     *    contient les colonnes `nom` / `categorie` / `prix` serait lu
     *    dans le mode `stock` sans que ces valeurs soient utilisées —
     *    mieux vaut un modèle qui ne les propose pas.
     *
     * ⚠️ La colonne « code_barres » est en format TEXTE (`@`) : Excel
     *    convertit automatiquement un EAN-13 en date, et le produit
     *    deviendrait introuvable (cf. `readBarcode()`).
     */
    public function sendStockTemplate(): void
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Stocks');

        $sheet->fromArray(['code_barres', 'nom', 'stock', 'date_expiration'], null, 'A1');

        $example = [
            '5400141352573',
            'Lait Frais 1L',
            '24',
            '2026-12-31',
        ];
        $sheet->fromArray($example, null, 'A2');

        // ⚠️ Format TEXTE pour le code-barres (et pour le nom, qui peut
        //    commencer par un zéro).
        $sheet->setCellValueExplicit('A2', '5400141352573', DataType::TYPE_STRING);
        $sheet->getStyle('A:A')->getNumberFormat()->setFormatCode('@');
        $sheet->getStyle('B:B')->getNumberFormat()->setFormatCode('@');

        $sheet->getStyle('A1:D1')->getFont()->setBold(true);
        $sheet->getStyle('A1:D1')->getFill()
            ->setFillType(Fill::FILL_SOLID)
            ->getStartColor()->setARGB('FF0B5E88');
        $sheet->getStyle('A1:D1')->getFont()->getColor()->setARGB('FFFFFFFF');

        foreach ([18, 30, 12, 18] as $i => $width) {
            $sheet->getColumnDimensionByColumn($i + 1)->setWidth($width);
        }

        // Deuxième feuille : les règles du mode stocks.
        $sheet2 = $spreadsheet->createSheet();
        $sheet2->setTitle('Aide');
        $sheet2->fromArray([
            ['Colonne', 'Obligatoire', 'Description'],
            ['code_barres', 'Oui', 'Code-barres du produit existant. La cellule doit être '
                . 'en format TEXTE : Excel transforme sinon un code-barres à 13 chiffres en date.'],
            ['nom', 'Non', 'Nom du produit. Sert au rapport d\'import, et de REPLI si le '
                . 'code-barres est vide (le nom doit alors être exact et unique dans la boutique).'],
            ['stock', 'Oui', 'Quantité à AJOUTER au stock courant (entrée de marchandise). '
                . 'Ne mettez pas le stock total : le système l\'additionne au stock déjà en place.'],
            ['date_expiration', 'Non', 'Péremption du lot créé. Format YYYY-MM-DD ou JJ/MM/AAAA.'],
            ['', '', ''],
            ['', '', 'Un produit dont le code-barres n\'existe pas dans la boutique est IGNORÉ '
                . '(et listé dans le rapport) : il n\'est jamais créé.'],
            ['', '', 'Le stock d\'une autre boutique n\'est jamais touché.'],
            ['', '', 'Une quantité négative ou nulle est refusée : rien n\'est écrit.'],
        ], null, 'A1');
        $sheet2->getStyle('A1:C1')->getFont()->setBold(true);
        $sheet2->getColumnDimensionByColumn(1)->setWidth(20);
        $sheet2->getColumnDimensionByColumn(2)->setWidth(14);
        $sheet2->getColumnDimensionByColumn(3)->setWidth(80);

        $spreadsheet->setActiveSheetIndex(0);

        $filename = 'modele_import_stocks.xlsx';

        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Cache-Control: max-age=0');
        header('Pragma: public');

        $writer = IOFactory::createWriter($spreadsheet, 'Xlsx');
        $writer->save('php://output');

        $spreadsheet->disconnectWorksheets();
        unset($spreadsheet);
    }

    // MARK: Lecture du fichier

    /**
     * Lit le fichier et renvoie la liste des lignes de données.
     *
     * @return array<int, array{line:int, cells:array}>
     */
    /**
     * Lit les lignes de données du fichier.
     *
     * ⚠️ Le retour est un TABLEAU : ce contrat est utilisé par
     *    `tests/Unit/ProductImportServiceTest.php` (count, index).
     *
     *    ⚠️ Il NE DOIT PAS être utilisé pour un import massif : le
     *    tableau de 50 000 lignes consomme ~500 Mo. C'est
     *    `readRowsStreaming()` qu'utilise l'import — le même contenu,
     *    mais produit ligne par ligne.
     *
     * @return array<int, array{line:int, cells:array}>
     */
    private function readRows(string $filePath): array
    {
        return iterator_to_array($this->readRowsStreaming($filePath), false);
    }

    /**
     * Lit les lignes de données du fichier, UNE PAR UNE.
     *
     * ⚠️ C'est le chemin utilisé par l'import : c'est ce qui rend
     *    l'import de 50 000 produits possible en mémoire constante.
     *
     *    - .xlsx → lecteur natif (ZipArchive + XMLReader), en flux ;
     *    - .csv  → `readCsvRows()`, ligne par ligne.
     *
     * ⚠️ Un générateur ne peut être parcouru QU'UNE FOIS.
     *
     * @return \Generator<int, array{line:int, cells:array}>
     */
    private function readRowsStreaming(string $filePath): \Generator
    {
        $extension = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
        if ($extension === 'csv' || $extension === 'txt') {
            // Le CSV est déjà lu ligne par ligne : on le délaisse tel quel.
            foreach ($this->readCsvRows($filePath) as $row) {
                yield $row;
            }
            return;
        }

        /*
         * ⚠️ LECTEUR NATIF EN STREAMING — la correction de l'épuisement
         *    mémoire.
         *
         * Le symptôme : « Allowed memory size 536870912 bytes exhausted »
         *    sur un .xlsx de 50 000 produits.
         *
         * La cause : `IOFactory::load()` décompresse le classeur ENTIER
         *    en RAM (cellules + styles + sharedStrings), puis `readSheetRows()`
         *    accumule en plus TOUTES les lignes extraites. La mémoire est
         *    consommée deux fois.
         *
         * MESURÉ à 50 000 produits (scripts/measure_xlsx_readers.php) :
         *
         *   variante                          temps     pic mémoire
         *   IOFactory::load()                 17,5 s      410 Mo
         *   + readFilter + readDataOnly       21,8 s      428 Mo
         *   LECTEUR NATIF (ZipArchive+XMLReader) 1,5 s        6 Mo
         *
         * Le readFilter seul ne suffit PAS : PhpSpreadsheet garde la
         *    structure du classeur en mémoire quoi qu'il arrive. Le lecteur
         *    natif, lui, ne conserve que les sharedStrings (l'index des
         *    chaînes) et lit la feuille en FLUX : la mémoire est
         *    proportionnelle à la TAILLE DE LA LIGNE, pas à celle du
         *    fichier.
         *
         * → 68× moins de mémoire, 11× plus rapide.
         *
         * ⚠️ Le fallback sur `IOFactory::load()` reste : un .xlsx mal
         *    formé (ou une variante que le lecteur natif ne saisit pas)
         *    doit rester importable.
         */
        try {
            yield from $this->readXlsxRowsNative($filePath);
            return;
        } catch (\Throwable $e) {
            error_log('ProductImportService::native xlsx reader failed, fallback: ' . $e->getMessage());
        }

        // ⚠️ Le fallback charge TOUT en mémoire : c'est le chemin de
        //    secours (un .xlsx mal formé), pas le chemin normal.
        $spreadsheet = IOFactory::load($filePath);
        $sheet = $spreadsheet->getActiveSheet();
        foreach ($this->readSheetRows($sheet) as $row) {
            yield $row;
        }
        $spreadsheet->disconnectWorksheets();
        unset($spreadsheet);
    }

    /**
     * Lit les lignes de données du fichier DANS UNE PLAGE.
     *
     * ⚠️ C'est ce qui rend possible l'import par BLOCS d'un `.xlsx`.
     *
     *    Le lecteur natif est un flux SÉQUENTIEL : il n'y a pas de seek.
     *    Pour traiter les lignes [5001..10000], il faut donc RELIRE le
     *    début du fichier — mesuré : 3,8 s pour atteindre la ligne 25 000,
     *    8,7 s pour la ligne 50 000 (scan seul, extraction comprise en
     *    sus). C'est le coût ACCEPTÉ du .xlsx : le CSV, lui, se lit par
     *    blocs sans aucune relecture (0,03 s de scan complet).
     *
     *    L'API reste celle du générateur : `importChunk()` consomme le
     *    flux et s'arrête à la fin de la plage.
     *
     * @param int $offset  Nombre de lignes de DONNÉES à sauter avant de
     *                    commencer (0 = début). L'en-tête n'est pas
     *                    compté : le skip porte sur les lignes de données.
     * @param int $limit   Nombre maximal de lignes de données à produire.
     *
     * @return \Generator<int, array{line:int, cells:array}>
     */
    private function readRowsRange(string $filePath, int $offset, int $limit): \Generator
    {
        $extension = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));

        if ($extension === 'csv' || $extension === 'txt') {
            // ⚠️ Le CSV est un flux SIMPLE : on saute les lignes par
            //    lecture, sans rechargement du fichier. C'est ce qui rend
            //    l'import par blocs du CSV gratuit (0,03 s de scan complet).
            $produced = 0;
            $dataIndex = 0;
            foreach ($this->readCsvRowsStreaming($filePath) as $row) {
                if ($dataIndex++ < $offset) {
                    continue;
                }
                yield $row;
                if (++$produced >= $limit) {
                    return;
                }
            }
            return;
        }

        // ⚠️ .xlsx : le flux natif ne sait PAS sauter. Il faut le
        //    parcourir depuis le début et ignorer les lignes de données
        //    situées avant la plage demandée.
        $produced = 0;
        $dataIndex = 0;
        foreach ($this->readRowsStreaming($filePath) as $row) {
            if ($dataIndex++ < $offset) {
                continue;
            }
            yield $row;
            if (++$produced >= $limit) {
                return;
            }
        }
    }

    /**
     * Lit les lignes d'un CSV, ligne par ligne (sans accumuler).
     *
     * ⚠️ `readCsvRows()` (le tableau) est gardé pour les tests et pour
     *    le fallback ; le chemin de l'import par blocs utilise celui-ci,
     *    en flux, pour ne pas tenir 50 000 lignes en RAM.
     *
     * @return \Generator<int, array{line:int, cells:array}>
     */
    private function readCsvRowsStreaming(string $filePath): \Generator
    {
        $handle = fopen($filePath, 'r');
        if (!$handle) {
            throw new \RuntimeException("Impossible d'ouvrir le fichier");
        }

        $headerMap = null;
        $lineNumber = 0;

        try {
            while (($row = fgetcsv($handle, 0, ';')) !== false) {
                $lineNumber++;

                if ($row === [null] || $row === false) {
                    continue;
                }

                if ($headerMap === null) {
                    if (!$this->rowHasData($row)) {
                        continue;
                    }
                    $headerMap = $this->mapHeaders($row);
                    continue;
                }

                if (!$this->rowHasData($row)) {
                    continue;
                }

                yield [
                    'line' => $lineNumber,
                    'cells' => $this->extractCells($row, $headerMap),
                ];
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * Le lecteur natif produit les lignes UN PAR UNE.
     *
     * ⚠️ C'est INDISPENSABLE : même avec un lecteur en flux, si on
     *    accumule les 50 000 lignes extraites dans un tableau, la mémoire
     *    remonte. Mesuré : le pic reste à ~500 Mo tant que `$rows` grandit,
     *    alors que le lecteur seul est à 6 Mo.
     *
     * ⚠️ Le générateur est consommé UNE SEULE FOIS : on ne peut pas le
     *    parcourir deux fois. `importFile()` le fait une fois, c'est tout.
     *
     * @return \Generator<int, array{line:int, cells:array}>
     */
    private function readXlsxRowsNative(string $filePath): \Generator
    {
        if (!class_exists(\ZipArchive::class) || !class_exists(\XMLReader::class)) {
            throw new \RuntimeException('ZipArchive ou XMLReader indisponible');
        }

        $zip = new \ZipArchive();
        if ($zip->open($filePath) !== true) {
            throw new \RuntimeException('Archive ZIP illisible');
        }

        try {
            // ── 1. Les sharedStrings : l'index des chaînes ──────────
            $shared = $this->readSharedStringsNative($zip, $filePath);

            // ── 1b. Les styles « date » ──────────────────────────────
            $dateStyles = $this->readDateStylesNative($zip, $filePath);

            // ── 2. La 1re feuille ─────────────────────────────────────
            $sheetPath = null;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);
                if (preg_match('#^xl/worksheets/sheet\d+\.xml$#', (string)$name)) {
                    $sheetPath = (string)$name;
                    break;
                }
            }
            if ($sheetPath === null) {
                throw new \RuntimeException('Aucune feuille dans le classeur');
            }

            $headerMap = null;
            $rowIndex = 0;
            $cells = [];
            $dateCells = [];
            $colLetter = '';
            $cellType = '';
            $cellIsDate = false;
            $rowHasValue = false;
            $inValue = false;
            $valueText = '';
            $inInlineString = false;

            $xml = new \XMLReader();
            $xml->open('zip://' . $filePath . '#' . $sheetPath);

            while (@$xml->read()) {
                $node = $xml->nodeType;

                if ($node === \XMLReader::ELEMENT) {
                    switch ($xml->name) {
                        case 'row':
                            $rowIndex = (int)$xml->getAttribute('r');
                            $cells = [];
                            $dateCells = [];
                            $rowHasValue = false;
                            break;

                        case 'c':
                            $ref = (string)$xml->getAttribute('r');
                            $cellType = (string)$xml->getAttribute('t');
                            $colLetter = preg_replace('/\d+/', '', $ref);
                            $cellStyle = $xml->getAttribute('s');
                            $cellIsDate = ($cellStyle !== null
                                && $cellStyle !== ''
                                && isset($dateStyles[(int)$cellStyle]));
                            break;

                        case 'v':
                            $inValue = true;
                            $valueText = '';
                            break;

                        case 't':
                            $inInlineString = true;
                            $valueText = '';
                            break;
                    }
                } elseif ($node === \XMLReader::TEXT || $node === \XMLReader::CDATA) {
                    if ($inValue || $inInlineString) {
                        $valueText .= $xml->readString();
                    }
                } elseif ($node === \XMLReader::END_ELEMENT) {
                    switch ($xml->name) {
                        case 'v':
                            if ($inValue) {
                                $value = $valueText;
                                if ($cellType === 's') {
                                    $value = $shared[(int)$value] ?? '';
                                } else {
                                    /*
                                     * ⚠️ Le XML brut porte la valeur
                                     *    NUMÉRIQUE telle qu'Excel l'a
                                     *    écrite : « 15939.0 » pour un
                                     *    entier. PhpSpreadsheet, lui,
                                     *    renvoie « 15939 ».
                                     *
                                     *    Sans cette normalisation, le
                                     *    prix importé serait « 15939.0 »
                                     *    au lieu de « 15939 » — un écart
                                     *    visible dans le rapport ET dans
                                     *    les données.
                                     *
                                     *    On ne touche que la FINALE « .0 »
                                     *    d'un entier : « 15939.50 » et
                                     *    « 0.5 » sont intacts.
                                     */
                                    $value = preg_replace('/\.0+$/', '', $value);
                                }
                                $cells[$colLetter] = $value;
                                if ($cellIsDate) {
                                    $dateCells[$colLetter] = $value;
                                }
                                $rowHasValue = true;
                            }
                            $inValue = false;
                            break;

                        case 't':
                            if ($inInlineString) {
                                $cells[$colLetter] = $valueText;
                                $rowHasValue = true;
                            }
                            $inInlineString = false;
                            break;

                        case 'row':
                            if ($headerMap === null) {
                                if ($rowHasValue) {
                                    $headerMap = $this->mapHeadersNative($cells);
                                }
                                break;
                            }
                            if (!$rowHasValue) {
                                break;   // ligne vide intercalée
                            }
                            // ⚠️ On RENVOIE la ligne et on libère aussitôt
                            //    les structures de la ligne courante.
                            yield [
                                'line'  => $rowIndex,
                                'cells' => $this->extractCellsNative($cells, $headerMap, $dateCells),
                            ];
                            $cells = [];
                            $dateCells = [];
                            break;
                    }
                }
            }
            $xml->close();
        } finally {
            $zip->close();
        }
    }

    /**
     * Les styles du classeur :哪些 index de style sont des DATES ?
     *
     * ⚠️ Dans un .xlsx, une cellule date porte l'attribut `s="N"` (index de
     *    style) et le style pointe vers un `numFmt` de type date
     *    (`numFmtId` 14 à 22, 45 à 47, ou un format personnalisé contenant
     *    d/j/y).
     *
     *    Sans cette distinction, une date Excel (sérial `45000`) serait
     *    lue comme le nombre 45000 — et `readDate()` la convertirait en
     *    date, mais une date au format ISO (notre cas) serait une
     *    CHAÎNE, pas un nombre.
     *
     *    On ne garde que l'index des styles « date » : un tableau de
     *    quelques dizaines d'entiers.
     *
     * @return array<int, bool>  Index de style → est-ce une date ?
     */
    private function readDateStylesNative(\ZipArchive $zip, string $filePath): array
    {
        $dateStyles = [];

        $index = $zip->locateName('xl/styles.xml');
        if ($index === false) {
            return $dateStyles;
        }

        $xml = new \XMLReader();
        $xml->open('zip://' . $filePath . '#xl/styles.xml');

        // 1) Les formats de cellule personnalisés : numFmtId → format.
        $customFormats = [];
        // 2) Les formats de date « standard » (numFmtId 14 à 22, 45 à 47).
        $builtinDateFormats = array_fill(0, 0, 48);
        foreach ([14, 15, 16, 17, 18, 19, 20, 21, 22, 45, 46, 47] as $id) {
            $builtinDateFormats[$id] = 1;
        }

        $inCellXfs = false;
        $xfNumFmtId = 0;
        $xfIndex = -1;

        while (@$xml->read()) {
            if ($xml->nodeType === \XMLReader::ELEMENT) {
                if ($xml->name === 'numFmt') {
                    $id = (int)$xml->getAttribute('numFmtId');
                    $code = (string)$xml->getAttribute('formatCode');
                    $customFormats[$id] = $code;
                } elseif ($xml->name === 'cellXfs') {
                    /*
                     * ⚠️ `cellXfs` est le SEUL conteneur d'`xf` qui compte.
                     *
                     *    `cellStyleXfs` contient lui aussi des `<xf>` : les
                     *    compter décalerait TOUS les index de style d'une
                     *    position — une cellule `<c s="1">` pointerait alors
                     *    sur le mauvais format, et la détection de date
                     *    échouerait SILENCIEUSEMENT (une date Excel en
                     *    sérial serait importée comme un nombre).
                     *
                     *    Le compteur est donc remis à zéro À L'ENTRÉE de
                     *    `cellXfs`, et l'index est celui de la position
                     *    DANS `cellXfs` — exactement ce que l'attribut `s=`
                     *    d'une cellule désigne.
                     */
                    $inCellXfs = true;
                    $xfIndex = -1;
                } elseif ($xml->name === 'xf' && $inCellXfs) {
                    /*
                     * ⚠️ Le style est évalué ICI, à l'ELEMENT — pas à
                     *    l'END_ELEMENT.
                     *
                     *    En effet, dans un .xlsx les `<xf>` sont AUTO-
                     *    FERMANTS (`<xf numFmtId="14" …/>`) : il n'existe
                     *    aucun événement END_ELEMENT pour eux. Attendre la
                     *    fin de l'élément faisait échouer la détection
                     *    SILENCIEUSEMENT — une date Excel (sérial) était
                     *    alors importée comme un nombre.
                     */
                    $xfIndex++;
                    $xfNumFmtId = (int)$xml->getAttribute('numFmtId');

                    // Un style est « date » si son numFmt l'est.
                    $isDate = 0;
                    if (isset($builtinDateFormats[$xfNumFmtId]) && $builtinDateFormats[$xfNumFmtId]) {
                        $isDate = 1;
                    } elseif (isset($customFormats[$xfNumFmtId])) {
                        $code = strtolower($customFormats[$xfNumFmtId]);
                        // Un format de date contient d, m ou y (et pas
                        // seulement des « 0 » comme un format numérique).
                        if (preg_match('/[dmy]/', $code) && !preg_match('/^[^dmy]*$/', $code)) {
                            $isDate = 1;
                        }
                    }
                    if ($isDate) {
                        $dateStyles[$xfIndex] = true;
                    }
                }
            } elseif ($xml->nodeType === \XMLReader::END_ELEMENT) {
                if ($xml->name === 'cellXfs') {
                    $inCellXfs = false;
                }
            }
        }
        $xml->close();

        return $dateStyles;
    }

    /**
     * Les sharedStrings du classeur (les chaînes uniques).
     *
     * C'est le SEUL index gardé en mémoire : quelques mégaoctets pour
     * 50 000 produits, contre des centaines pour le classeur entier.
     *
     * @return array<int, string>
     */
    private function readSharedStringsNative(\ZipArchive $zip, string $filePath): array
    {
        $shared = [];
        $index = $zip->locateName('xl/sharedStrings.xml');
        if ($index === false) {
            return $shared;
        }

        $xml = new \XMLReader();
        $xml->open('zip://' . $filePath . '#xl/sharedStrings.xml');

        $current = '';
        $inSi = false;
        $inText = false;

        while (@$xml->read()) {
            if ($xml->nodeType === \XMLReader::ELEMENT) {
                if ($xml->name === 'si') {
                    $current = '';
                    $inSi = true;
                } elseif ($xml->name === 't' && $inSi) {
                    $inText = true;
                }
            } elseif ($xml->nodeType === \XMLReader::TEXT || $xml->nodeType === \XMLReader::CDATA) {
                if ($inText) {
                    $current .= $xml->readString();
                }
            } elseif ($xml->nodeType === \XMLReader::END_ELEMENT) {
                if ($xml->name === 't') {
                    $inText = false;
                } elseif ($xml->name === 'si') {
                    $shared[] = $current;
                    $inSi = false;
                }
            }
        }
        $xml->close();

        return $shared;
    }

    /**
     * Associe les en-têtes aux colonnes logiques (équivalent natif de
     * `mapHeaders()`, qui travaille sur des objets Cell).
     *
     * @param array<string, string> $cells  Lettre de colonne → valeur.
     * @return array<string, int>  Colonne logique → position 1-based.
     */
    private function mapHeadersNative(array $cells): array
    {
        $headerMap = [];
        $position = 0;

        /*
         * ⚠️ On itère les colonnes DANS L'ORDRE (A, B, C…), pas dans
         *    l'ordre du tableau PHP : les colonnes lues ne sont pas
         *    forcément contiguës, et `mapHeaders()` (le lecteur PhpSpreadsheet)
         *    compte la position sur les cellules RÉELLEMENT présentes.
         *    Sans ce tri, une colonne vide au milieu décalerait tous les
         *    index d'une position.
         */
        ksort($cells, SORT_NATURAL);

        foreach ($cells as $value) {
            $position++;
            $normalized = $this->normalizeHeader((string)$value);
            if ($normalized === '') {
                continue;
            }
            foreach (self::HEADER_ALIASES as $canonical => $aliases) {
                if (in_array($normalized, $aliases, true) && !isset($headerMap[$canonical])) {
                    $headerMap[$canonical] = $position;
                    break;
                }
            }
        }

        return $headerMap;
    }

    /**
     * Extrait les valeurs logiques d'une ligne (équivalent natif de
     * `extractCells()`).
     *
     * ⚠️ Le lecteur natif ne distingue pas une date d'un nombre : la
     *    colonne `date_expiration` est donc convertie par `buildProduct()`
     *    (qui sait lire « YYYY-MM-DD » ET « JJ/MM/AAAA »), et non par
     *    `SharedDate::isDateTime()`.
     *
     * @param array<string, string> $cells
     * @param array<string, int>    $map
     */
    private function extractCellsNative(array $cells, array $map, array $dateCells = []): array
    {
        $extracted = [];

        /*
         * ⚠️ `$map` associe une colonne logique à une POSITION 1-based
         *    (comme `mapHeaders()`), pas à une lettre. On reconstruit donc
         *    la lettre depuis la position — c'est le même contrat que
         *    `extractCells()`, qui fait l'inverse sur des objets Cell.
         */
        foreach ($map as $column => $position) {
            $letter = Coordinate::stringFromColumnIndex((int)$position);
            $raw = $cells[$letter] ?? null;

            $extracted[$column] = [
                'value'     => $raw,
                'formatted' => $raw === null ? '' : trim((string)$raw),
                // Une cellule dont le STYLE est une date : la valeur est un
                // sérial Excel, que `readDate()` sait convertir.
                'is_date'   => isset($dateCells[$letter]),
            ];
        }

        return $extracted;
    }

    /**
     * Extrait les lignes d'une feuille Excel : la 1re ligne non vide joue le
     * rôle d'en-tête, les suivantes sont les données.
     *
     * ⚠️ `setIterateOnlyExistingCells(true)` est INDISPENSABLE : par défaut,
     * l'itérateur CRÉE les cellules manquantes, ce qui corrompt la
     * collection de cellules de la feuille et fait échouer la lecture des
     * lignes suivantes (« Worksheet no longer exists »).
     */
    private function readSheetRows(Worksheet $sheet): array
    {
        $rows = [];
        $headerMap = null;

        foreach ($sheet->getRowIterator() as $row) {
            $rowIndex = $row->getRowIndex();
            $cells = [];

            $cellIterator = $row->getCellIterator();
            $cellIterator->setIterateOnlyExistingCells(true);
            foreach ($cellIterator as $cell) {
                $cells[$cell->getColumn()] = $cell;
            }

            if ($headerMap === null) {
                if (!$this->rowHasData($cells)) {
                    continue; // ligne vide avant l'en-tête
                }
                $headerMap = $this->mapHeaders($cells);
                continue;
            }

            if (!$this->rowHasData($cells)) {
                continue; // ligne vide intercalée
            }

            $rows[] = [
                'line' => $rowIndex,
                'cells' => $this->extractCells($cells, $headerMap),
            ];
        }

        return $rows;
    }

    /**
     * Variante CSV (séparateur `;`, comme le module paie).
     */
    private function readCsvRows(string $filePath): array
    {
        $handle = fopen($filePath, 'r');
        if (!$handle) {
            throw new \RuntimeException("Impossible d'ouvrir le fichier");
        }

        $rows = [];
        $headerMap = null;
        $lineNumber = 0;

        while (($row = fgetcsv($handle, 0, ';')) !== false) {
            $lineNumber++;

            if ($row === [null] || $row === false) {
                continue;
            }

            if ($headerMap === null) {
                if (!$this->rowHasData($row)) {
                    continue;
                }
                $headerMap = $this->mapHeaders($row);
                continue;
            }

            if (!$this->rowHasData($row)) {
                continue;
            }

            $rows[] = [
                'line' => $lineNumber,
                'cells' => $this->extractCells($row, $headerMap),
            ];
        }

        fclose($handle);

        return $rows;
    }

    /** Une ligne est vide si toutes ses cellules sont vides. */
    private function rowHasData($row): bool
    {
        foreach ($row as $value) {
            if ($value instanceof Cell) {
                if (trim((string)$value->getFormattedValue()) !== '') {
                    return true;
                }
                continue;
            }
            if (trim((string)$value) !== '') {
                return true;
            }
        }
        return false;
    }

    /**
     * Associe chaque colonne logique à sa position, via la liste d'alias.
     */
    private function mapHeaders($cells): array
    {
        $map = [];
        $index = 0;

        foreach ($cells as $value) {
            $index++;
            if ($value instanceof Cell) {
                $value = $value->getFormattedValue();
            }
            $key = $this->normalizeHeader((string)$value);
            if ($key === '') {
                continue;
            }
            foreach (self::HEADER_ALIASES as $column => $aliases) {
                if (in_array($key, $aliases, true) && !isset($map[$column])) {
                    $map[$column] = $index;
                    break;
                }
            }
        }

        return $map;
    }

    /** Normalise un en-tête : minuscules, sans accents, sans ponctuation. */
    private function normalizeHeader(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }
        // Supprime les accents.
        $value = strtr($value, [
            'à' => 'a', 'á' => 'a', 'â' => 'a', 'ä' => 'a', 'è' => 'e', 'é' => 'e',
            'ê' => 'e', 'ë' => 'e', 'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i',
            'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'ö' => 'o', 'ù' => 'u', 'ú' => 'u',
            'û' => 'u', 'ü' => 'u', 'ý' => 'y', 'ÿ' => 'y', 'ñ' => 'n', 'ç' => 'c',
        ]);
        $value = preg_replace('/[^a-zA-Z0-9]+/', '', $value);

        return strtolower($value);
    }

    /**
     * Extrait, pour chaque colonne logique, la valeur de la cellule.
     *
     * Les cellules sont converties en tableaux simples
     * (`value` / `formatted` / `is_date`) : les objets `Cell` de
     * PhpSpreadsheet ne sont plus valides une fois la feuille déconnectée
     * (`disconnectWorksheets()`), or ils sont lus bien après le chargement.
     *
     * @return array<string, array{value:mixed, formatted:string, is_date:bool}>
     */
    private function extractCells($cells, array $map): array
    {
        $extracted = [];
        $isCellObjects = false;
        foreach ($cells as $value) {
            if ($value instanceof Cell) {
                $isCellObjects = true;
                break;
            }
        }

        foreach ($map as $column => $position) {
            if ($isCellObjects) {
                // Position 1-based des colonnes Excel.
                $columnLetter = Coordinate::stringFromColumnIndex($position);
                $cell = $cells[$columnLetter] ?? null;
                $extracted[$column] = $cell instanceof Cell
                    ? [
                        'value' => $cell->getValue(),
                        'formatted' => (string)$cell->getFormattedValue(),
                        'is_date' => SharedDate::isDateTime($cell),
                    ]
                    : ['value' => null, 'formatted' => '', 'is_date' => false];
            } else {
                $raw = $cells[$position - 1] ?? null;
                $extracted[$column] = [
                    'value' => $raw,
                    'formatted' => $raw === null ? '' : trim((string)$raw),
                    'is_date' => false,
                ];
            }
        }

        return $extracted;
    }

    // MARK: Construction du produit

    /**
     * Transforme une ligne de fichier en tableau de données produit.
     * Lève une \RuntimeException si la ligne est invalide.
     */
    private function buildProduct(array $cells, $shopId, array &$categories, array $taxes, array $options): array
    {
        $nom = trim($this->readString($cells, 'nom'));
        if ($nom === '') {
            throw new \RuntimeException('Nom du produit manquant');
        }
        if (mb_strlen($nom) > 100) {
            $nom = mb_substr($nom, 0, 100);
        }

        // ── Catégorie ──
        $categoryId = 0;
        $categoryLabel = trim($this->readString($cells, 'categorie'));
        if ($categoryLabel !== '') {
            $categoryId = $this->resolveCategoryId($categoryLabel, $categories);
            if ($categoryId === 0 && !empty($options['create_categories'])) {
                $categoryId = $this->createCategory($categoryLabel, $shopId, $categories);
            }
        }
        if ($categoryId === 0 && !empty($options['default_category_id'])) {
            $categoryId = (int)$options['default_category_id'];
        }
        if ($categoryId === 0) {
            throw new \RuntimeException('Catégorie "' . $categoryLabel . '" introuvable');
        }

        // ── Prix ──
        $prix = $this->readNumber($cells, 'prix');
        if ($prix === null) {
            throw new \RuntimeException('Prix manquant ou invalide');
        }
        if ($prix < 0) {
            throw new \RuntimeException('Prix négatif');
        }

        // ── Stock ──
        //
        // ⚠️ `has_stock_column` : le fichier porte-t-il une colonne de
        //    stock ? C'est ce drapeau qui décide si le mode `update`
        //    REMPLACE le stock (valeur autoritaire) ou ne le touche pas.
        //
        //    `extractCells()` ne renseigne que les colonnes PRÉSENTES dans
        //    le fichier : `isset($cells['stock'])` est donc vrai si — et
        //    seulement si — le fichier a une colonne de stock.
        $hasStockColumn = isset($cells['stock']);

        $stock = $this->readNumber($cells, 'stock');
        $stock = $stock === null ? 0 : $stock;
        if ($stock < 0) {
            $stock = 0;
        }
        $stockMinimum = $this->readNumber($cells, 'stock_minimum');
        $stockMinimum = $stockMinimum === null ? 0 : $stockMinimum;
        if ($stockMinimum < 0) {
            $stockMinimum = 0;
        }

        // ── Code-barres ──
        //
        // ⚠️ On lit la VALEUR BRUTE de la cellule, jamais sa valeur affichée :
        // Excel applique automatiquement un format « date » (m/d/yyyy) aux
        // codes-barres à 13 chiffres. La valeur affichée est alors
        // « 5/17/23070765319 » au lieu de « 8426423308202 ».
        $codeBarres = $this->readBarcode($cells, 'code_barres');
        if ($codeBarres === '') {
            // ⚠️ Le code généré doit être unique dans la BOUTIQUE CIBLE
            //    (le code-barres est unique par boutique depuis la
            //    migration 2026_12_05).
            $codeBarres = $this->generateBarcode($shopId !== null ? (int)$shopId : null);
        }
        if (mb_strlen($codeBarres) > 50) {
            throw new \RuntimeException('Code-barres trop long (50 caractères maximum)');
        }

        // ── Taxe ──
        $taxeId = $this->resolveTaxId($this->readString($cells, 'taxe'), $taxes);
        if ($taxeId === 0 && !empty($options['default_tax_id'])) {
            $taxeId = (int)$options['default_tax_id'];
        }
        if ($taxeId === 0) {
            $taxeId = $this->fallbackTaxId($taxes);
        }

        // ── Type de vente ──
        $productType = strtolower(trim($this->readString($cells, 'product_type')));
        if (!in_array($productType, self::PRODUCT_TYPES, true)) {
            $productType = 'unite';
        }

        // ── Type de service ──
        $prodService = strtoupper(trim($this->readString($cells, 'prod_service')));
        if (!in_array($prodService, self::PROD_SERVICES, true)) {
            $prodService = null;
        }

        // ── Remise ──
        $remiseType = strtoupper(trim($this->readString($cells, 'remise_type')));
        if (!in_array($remiseType, ['%', 'CDF'], true)) {
            $remiseType = '%';
        }
        $remiseValue = $this->readNumber($cells, 'remise_value');
        $remiseValue = $remiseValue === null ? 0 : $remiseValue;
        if ($remiseType === '%') {
            $remiseValue = max(0, min(100, $remiseValue));
        } else {
            $remiseValue = max(0, min($remiseValue, $prix));
        }

        // ── Taxe spécifique ──
        $taxeSpecType = strtoupper(trim($this->readString($cells, 'taxe_specifique_type')));
        if (!in_array($taxeSpecType, ['%', 'CDF'], true)) {
            $taxeSpecType = '%';
        }
        $taxeSpecValue = $this->readNumber($cells, 'taxe_specifique_value');
        $taxeSpecValue = $taxeSpecValue === null ? 0 : $taxeSpecValue;
        if ($taxeSpecType === '%') {
            $taxeSpecValue = max(0, min(100, $taxeSpecValue));
        } else {
            $taxeSpecValue = max(0, min($taxeSpecValue, $prix));
        }

        // ── Date d'expiration ──
        $dateExpiration = $this->readDate($cells, 'date_expiration');

        return [
            'code_barres' => $codeBarres,
            'nom' => $nom,
            'category_id' => $categoryId,
            'shop_id' => $shopId,
            'prix' => round($prix, 2),
            'stock' => $stock,
            'stock_minimum' => $stockMinimum,
            'image' => '',
            'taxe_id' => $taxeId,
            'product_type' => $productType,
            'prod_service' => $prodService,
            'remise_type' => $remiseType,
            'remise_value' => round($remiseValue, 2),
            'taxe_specifique_type' => $taxeSpecType,
            'taxe_specifique_value' => round($taxeSpecValue, 2),
            'date_expiration' => $dateExpiration,
            // ⚠️ Le fichier porte-t-il une colonne de stock ? C'est ce
            //    drapeau qui décide si le mode `update` REMPLACE le stock
            //    (valeur autoritaire) ou ne le touche pas du tout.
            'has_stock_column' => $hasStockColumn,
        ];
    }

    // MARK: Écriture

    /**
     * Écrit un nouveau produit + son lot de stock initial.
     *
     * ⚠️ Le lot est inséré par un `INSERT ... SELECT` qui prend le
     *    `shop_id` DU PRODUIT : pas de SELECT intermédiaire.
     *
     *    Avant : `ProductBatch::create()` faisait 3 requêtes (un SELECT
     *    du shop_id, un INSERT, puis 2 requêtes de recalc de stock).
     *    Sur 50 000 produits, c'était le poste de coût principal.
     *
     *    Le `INSERT ... SELECT` préserve EXACTEMENT la garantie : le lot
     *    porte la boutique de son produit, même si l'appelant ne la
     *    connaît pas. Vérifié : `lastInsertId()` renvoie bien l'id du
     *    lot inséré, et le `shop_id` du lot est identique à celui du
     *    produit.
     *
     * ⚠️ Le recalc du stock dénormalisé n'est PAS fait ici : il est fait
     *    en une fois pour tout le bloc (`recalculateStockForProducts()`).
     *
     * @return int L'id du produit créé (0 en cas d'échec).
     */
    private function createProduct(array $data): int
    {
        $id = (int)$this->productModel->create($data);
        if (!$id) {
            throw new \RuntimeException('Échec de la création du produit');
        }

        if ((float)$data['stock'] > 0) {
            $this->createBatchForProduct($id, (float)$data['stock'], $data['date_expiration']);
        }

        return $id;
    }

    /**
     * Insère le lot de stock initial d'un produit.
     *
     * ⚠️ `INSERT ... SELECT` : le `shop_id` du lot est celui du PRODUIT,
     *    lu par MySQL lui-même. C'est la garantie de
     *    `ProductBatch::create()` (le lot porte toujours la boutique de
     *    son produit), sans la requête SELECT par produit.
     *
     *    Le `SELECT ... WHERE id = :id` ne trouve qu'une ligne (clé
     *    primaire) : l'INSERT insère donc EXACTEMENT un lot.
     *
     * ⚠️ `$batchNumber` : le tag du lot (`IMPORT-2026-11-28` pour un
     *    import de stock). Il est NULL par défaut → les appelants
     *    historiques (création de produit, mise à jour de produit)
     *    gardent exactement le même comportement.
     *
     * @param int   $productId
     * @param float $stock
     * @param string|null $dateExpiration
     * @param string|null $batchNumber
     */
    private function createBatchForProduct(int $productId, float $stock, ?string $dateExpiration, ?string $batchNumber = null): void
    {
        $sql = 'INSERT INTO product_batches
                    (product_id, shop_id, batch_number, stock, date_expiration, date_reception)
                SELECT :product_id, shop_id, :batch_number, :stock, :date_expiration, :date_reception
                FROM produits
                WHERE id = :product_id2';

        \App\Core\Database::getInstance()->query($sql, [
            ':product_id'   => $productId,
            ':batch_number' => $batchNumber,
            ':stock'        => $stock,
            ':date_expiration' => !empty($dateExpiration) ? $dateExpiration : null,
            ':date_reception' => date('Y-m-d'),
            // Deuxième placeholder pour le même id : `EMULATE_PREPARES = false`
            // interdit la réutilisation d'un placeholder nommé.
            ':product_id2' => $productId,
        ]);
    }

    /**
     * Met à jour un produit existant (ses DONNÉES, pas son stock).
     *
     * ⚠️ Cette méthode n'écrit QUE les données du produit (nom, prix,
     *    catégorie, taxe…). Le STOCK est traité séparément, par
     *    `writeUpdates()` : il faut d'abord que l'écriture des données
     *    RÉUSSE pour vider les lots (sinon un produit dont la mise à jour
     *    a échoué perdrait son stock).
     *
     * ⚠️ `Product::update()` n'écrit PAS la colonne `stock` de `produits` :
     *    cette colonne est la somme dénormalisée des lots, recalculée en
     *    fin de bloc (`recalculateStockForProducts()`).
     */
    private function updateProduct(int $id, array $data): void
    {
        $this->productModel->update($id, $data);
    }

    /**
     * Collecte les code-barres présents dans le fichier, SANS toucher à la
     * base de données.
     *
     * ⚠️ Sert à la recherche batchée des produits existants (cf.
     * `importFile()`) : on prépare la liste des code-barres à interroger en
     * une seule passe sur les lignes, au lieu d'interroger la base ligne par
     * ligne pendant l'écriture.
     *
     * La lecture est IDENTIQUE à celle de `buildProduct()` (`readBarcode()`,
     * valeur brute et non valeur affichée). Les lignes dont le code-barres
     * est VIDE sont ignorées : `buildProduct()` leur en génère un, et ce
     * code-barres généré est par construction absent du catalogue.
     *
     * @param array $rows Lignes lues par `readRows()`
     * @return array<int,string> Liste des code-barres (doublons possibles)
     */
    private function collectBarcodes(array $rows): array
    {
        $barcodes = [];
        foreach ($rows as $row) {
            $cells = $row['cells'] ?? [];
            if (!is_array($cells)) {
                continue;
            }
            $barcode = $this->readBarcode($cells, 'code_barres');
            if ($barcode !== '') {
                $barcodes[] = $barcode;
            }
        }
        return $barcodes;
    }

    // MARK: Résolution des référentiels

    /** Charge les catégories visibles de la boutique (indexées par nom normalisé). */
    private function loadCategories($shopId): array
    {
        $categories = [];
        if (!$shopId) {
            // Sans boutique de destination, on ne charge AUCUNE catégorie :
            // sinon l'import pourrait rattacher un produit à la catégorie
            // d'une AUTRE boutique (ou à une catégorie orpheline).
            return $categories;
        }

        try {
            $rows = $this->categoryModel->all($shopId);
        } catch (\Throwable $e) {
            error_log('ProductImportService::loadCategories error: ' . $e->getMessage());
            return $categories;
        }

        foreach ($rows as $row) {
            $name = (string)($row['category'] ?? '');
            $key = $this->normalizeHeader($name);
            if ($key === '' || isset($categories[$key])) {
                continue;
            }
            $categories[$key] = [
                'id' => (int)$row['id'],
                'name' => $name,
            ];
        }

        return $categories;
    }

    /** Charge les taxes (indexées par étiquette et par groupe). */
    private function loadTaxes(): array
    {
        $taxes = ['by_etiquette' => [], 'by_groupe' => [], 'all' => []];

        try {
            $rows = $this->taxModel->getAll();
        } catch (\Throwable $e) {
            error_log('ProductImportService::loadTaxes error: ' . $e->getMessage());
            return $taxes;
        }

        foreach ($rows as $row) {
            $id = (int)($row['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            $etiquette = strtoupper(trim((string)($row['etiquette'] ?? '')));
            $groupe = trim((string)($row['groupe_taxe'] ?? ''));
            $taxes['all'][$id] = $row;
            if ($etiquette !== '' && !isset($taxes['by_etiquette'][$etiquette])) {
                $taxes['by_etiquette'][$etiquette] = $id;
            }
            $key = $this->normalizeHeader($groupe);
            if ($key !== '' && !isset($taxes['by_groupe'][$key])) {
                $taxes['by_groupe'][$key] = $id;
            }
        }

        return $taxes;
    }

    /** Retrouve l'ID d'une catégorie à partir de son libellé. */
    private function resolveCategoryId(string $label, array $categories): int
    {
        $key = $this->normalizeHeader($label);
        if ($key === '') {
            return 0;
        }
        if (isset($categories[$key])) {
            return $categories[$key]['id'];
        }

        // Recherche "commence par" (tolérance aux libellés tronqués).
        foreach ($categories as $entry) {
            $nameKey = $this->normalizeHeader($entry['name']);
            if ($nameKey !== '' && (str_starts_with($nameKey, $key) || str_starts_with($key, $nameKey))) {
                return $entry['id'];
            }
        }

        return 0;
    }

    /** Crée une catégorie manquante et l'ajoute au cache local. */
    private function createCategory(string $label, $shopId, array &$categories): int
    {
        $key = $this->normalizeHeader($label);
        if ($key === '' || isset($categories[$key])) {
            return $categories[$key]['id'] ?? 0;
        }

        try {
            $this->categoryModel->add($label, $shopId ?: null);
            $id = (int)\App\Core\Database::getInstance()->lastInsertId();
        } catch (\Throwable $e) {
            error_log('ProductImportService::createCategory error: ' . $e->getMessage());
            return 0;
        }

        if ($id <= 0) {
            return 0;
        }

        $categories[$key] = ['id' => $id, 'name' => $label];

        return $id;
    }

    // MARK: Lecture des valeurs

    /** Retrouve l'ID d'une taxe à partir de son étiquette ou de son groupe. */
    private function resolveTaxId(string $label, array $taxes): int
    {
        $label = trim($label);
        if ($label === '') {
            return 0;
        }

        // ID numérique direct.
        if (ctype_digit($label) && isset($taxes['all'][(int)$label])) {
            return (int)$label;
        }

        $upper = strtoupper($label);
        if (isset($taxes['by_etiquette'][$upper])) {
            return $taxes['by_etiquette'][$upper];
        }

        $key = $this->normalizeHeader($label);
        if (isset($taxes['by_groupe'][$key])) {
            return $taxes['by_groupe'][$key];
        }

        // "Groupe B" / "B" : on retire le préfixe "groupe" pour l'étiquette.
        if (str_starts_with($key, 'groupe')) {
            $short = strtoupper(substr($key, 6));
            if (isset($taxes['by_etiquette'][$short])) {
                return $taxes['by_etiquette'][$short];
            }
        }

        return 0;
    }

    /** Taxe par défaut : le groupe A (exonéré) si disponible. */
    private function fallbackTaxId(array $taxes): int
    {
        if (isset($taxes['by_etiquette']['A'])) {
            return $taxes['by_etiquette']['A'];
        }
        $ids = array_keys($taxes['all']);
        sort($ids);

        return $ids ? (int)$ids[0] : 1;
    }

    /**
     * Lit une valeur texte.
     *
     * ⚠️ La valeur BRUTE prime sur la valeur AFFICHÉE. Excel applique le
     * format de la cellule aux valeurs textuelles numériques : une
     * catégorie « 04 » dans une cellule au format « m/d/yyyy » s'affiche
     * « 1/4/1900 ». On conserve donc le contenu réel de la cellule.
     */
    private function readString(array $cells, string $column): string
    {
        if (!isset($cells[$column])) {
            return '';
        }
        $cell = $cells[$column];
        if (!is_array($cell)) {
            return '';
        }

        $raw = $cell['value'] ?? null;

        if (is_string($raw)) {
            $raw = trim($raw);

            if ($raw === '') {
                return '';
            }

            // Formule Excel : la valeur brute est l'expression, pas le
            // résultat → on utilise la valeur affichée.
            if (str_starts_with($raw, '=')) {
                return trim((string)($cell['formatted'] ?? ''));
            }

            return $raw;
        }

        if (is_int($raw)) {
            return (string) $raw;
        }

        if (is_float($raw) && floor($raw) === $raw) {
            return (string) (int) $raw;
        }

        return trim((string)($cell['formatted'] ?? ''));
    }

    /**
     * Lit un code-barres depuis la VALEUR BRUTE de la cellule.
     *
     * ⚠️ Le code-barres ne doit JAMAIS passer par `getFormattedValue()` :
     * Excel formate automatiquement en date (m/d/yyyy) les codes-barres
     * numériques à 13 chiffres. Le code-barres « 8426423308202 » s'affiche
     * alors « 5/17/23070765319 » : l'import enregistrait cette chaîne
     * comme code-barres, rendant le produit invisible au scanner.
     *
     * On conserve donc le contenu réel de la cellule :
     *   - texte  → tel quel (les zéros initiaux sont préservés) ;
     *   - entier → sa valeur exacte ;
     *   - float  → sa valeur exacte, sans notation scientifique.
     *
     * @param string $column  Colonne logique (défaut : `code_barres`)
     */
    private function readBarcode(array $cells, string $column = 'code_barres'): string
    {
        if (!isset($cells[$column]) || !is_array($cells[$column])) {
            return '';
        }
        $cell = $cells[$column];

        $raw = $cell['value'] ?? null;

        if (is_string($raw)) {
            $raw = trim($raw);

            // Cellule vide : on ne retombe PAS sur la valeur affichée, qui
            // pourrait être une date (« 5/17/23070765319 »).
            if ($raw === '') {
                return '';
            }

            // Formule Excel : la valeur brute est l'expression, pas le
            // résultat → on utilise la valeur affichée.
            if (str_starts_with($raw, '=')) {
                return trim((string)($cell['formatted'] ?? ''));
            }

            return $raw;
        }

        if (is_int($raw)) {
            return (string) $raw;
        }

        if (is_float($raw)) {
            // `%.0f` évite la notation scientifique (« 8.426423308202E+12 »).
            return sprintf('%.0f', $raw);
        }

        // Aucune valeur brute exploitable (cellule vide).
        return '';
    }

    /** Lit une valeur numérique (accepte « 1 500,00 », « 1,500.00 », etc.). */
    private function readNumber(array $cells, string $column): ?float
    {
        if (!isset($cells[$column])) {
            return null;
        }
        $cell = $cells[$column];
        if (!is_array($cell)) {
            return null;
        }

        // Valeur brute numérique (cellule Excel typée nombre).
        $raw = $cell['value'] ?? null;
        if (is_int($raw) || is_float($raw)) {
            return (float)$raw;
        }
        if (is_string($raw) && is_numeric($raw)) {
            return (float)$raw;
        }

        $raw = trim((string)($cell['formatted'] ?? ''));
        if ($raw === '') {
            return null;
        }

        // Supprime les symboles monétaires, espaces (y compris insécables) et %.
        $raw = str_replace(["\u{00A0}", ' ', '%'], '', $raw);
        $raw = preg_replace('/[^0-9,.\-]/', '', $raw);
        if ($raw === '' || $raw === '-') {
            return null;
        }

        // Si virgule ET point : le dernier séparateur est le séparateur décimal.
        $lastComma = strrpos($raw, ',');
        $lastDot = strrpos($raw, '.');
        if ($lastComma !== false && $lastDot !== false) {
            if ($lastComma > $lastDot) {
                $raw = str_replace('.', '', $raw);
                $raw = str_replace(',', '.', $raw);
            } else {
                $raw = str_replace(',', '', $raw);
            }
        } elseif ($lastComma !== false) {
            // « 1500,50 » → décimal ; « 1,500 » → millier (3 décimales après).
            $decimals = strlen($raw) - $lastComma - 1;
            if ($decimals === 3 && substr_count($raw, ',') === 1) {
                $raw = str_replace(',', '', $raw);
            } else {
                $raw = str_replace(',', '.', $raw);
            }
        }

        return is_numeric($raw) ? (float)$raw : null;
    }

    /** Lit une date (cellule Excel sérielle ou chaîne). */
    private function readDate(array $cells, string $column): ?string
    {
        if (!isset($cells[$column])) {
            return null;
        }
        $cell = $cells[$column];
        if (!is_array($cell)) {
            return null;
        }

        // Cellule Excel typée date : sérial numérique.
        if (!empty($cell['is_date'])) {
            $raw = $cell['value'] ?? null;
            if (is_numeric($raw)) {
                return SharedDate::excelToDateTimeObject((float)$raw)->format('Y-m-d');
            }
            return $this->normalizeDateString((string)$raw);
        }

        $raw = $cell['value'] ?? null;
        if (is_int($raw) || is_float($raw)) {
            // Sérial Excel brut.
            return SharedDate::excelToDateTimeObject((float)$raw)->format('Y-m-d');
        }

        return $this->normalizeDateString((string)($cell['formatted'] ?? ''));
    }

    /** Convertit une date en 'Y-m-d' (accepte plusieurs formats). */
    private function normalizeDateString(string $value): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }

        $formats = ['Y-m-d', 'd/m/Y', 'd-m-Y', 'd.m.Y', 'Y/m/d', 'd/m/y', 'Y-m-d H:i:s'];
        foreach ($formats as $format) {
            $date = \DateTime::createFromFormat($format, $value);
            if ($date instanceof \DateTime) {
                return $date->format('Y-m-d');
            }
        }

        try {
            return (new \DateTime($value))->format('Y-m-d');
        } catch (\Throwable $e) {
            return null;
        }
    }

    // MARK: Divers

    /**
     * Génère un code-barres unique (format numérique, 12 chiffres).
     *
     * ⚠️ L'unicité est celle de la BOUTIQUE CIBLE (migration
     *    2026_12_05) : le code-barres est unique par boutique, donc un
     *    code déjà pris dans une AUTRE boutique ne bloque pas la création
     *    dans celle-ci. Le lookup est donc scopé.
     *
     * @param int|null $shopId Boutique cible (null = pas de filtre)
     */
    private function generateBarcode(?int $shopId = null): string
    {
        do {
            $barcode = (string)random_int(100000000000, 999999999999);
            // ⚠️ `findIdByBarcode()` et non `findByBarcode()` : ce dernier
            // ajoute 4 requêtes d'enrichissement (stock, lots…) qui ne
            // servent qu'à savoir SI le code-barres existe déjà.
            $existing = $this->productModel->findIdByBarcode(
                $barcode,
                $shopId !== null ? (int)$shopId : null
            );
        } while ($existing !== null);

        return $barcode;
    }

    /** Compteurs neutres. */
    private function emptySummary(): array
    {
        return [
            'total' => 0,
            'created' => 0,
            'updated' => 0,
            'skipped' => 0,
            'errors' => 0,
            'categories_created' => 0,
            // ⚠️ Compteurs du mode `stock` (import de stocks) :
            //    - `stock_added`    = nombre de produits dont le stock a été
            //                        augmenté ;
            //    - `stock_quantity` = quantité TOTALE ajoutée.
            //    Ils restent à 0 dans les modes `create` et `update`.
            'stock_added' => 0,
            'stock_quantity' => 0,
        ];
    }

    /** Ajoute une ligne au rapport (plafonné à MAX_REPORTED_ROWS). */
    private function addReport(array &$report, array $row): void
    {
        if (count($report) < self::MAX_REPORTED_ROWS) {
            $report[] = $row;
        }
    }
}
