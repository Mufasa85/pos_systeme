<?php

namespace App\Controllers;

use App\Services\ClientFideliteImportService;

/**
 * ClientFideliteImportController
 *
 * Import de clients + points de fidelite depuis un fichier Excel.
 *
 * Le flux est en DEUX TEMPS :
 *   1. `analyse()` : dry-run. AUCUNE ecriture. Renvoie un rapport ligne
 *      par ligne (crees / mis a jour / rejetés) que l'admin lit avant de
 *      valider.
 *   2. `executer()` : ecriture effective.
 *
 * ⚠️ Pourquoi le dry-run est obligatoire : un import de 3 000 clients avec
 *    une erreur de format (telephone en `+243 81 234 5678`, solde en
 *    « 1 500 F ») ne doit JAMAIS s'ecrire sans que l'admin l'ait vu.
 *
 * Accès : ADMINISTRATEUR. Le solde de fidélité est un passif commercial et
 * la base clients contient des données personnelles : un caissier n'a pas à
 * y toucher.
 */
class ClientFideliteImportController extends Controller
{
    /** Taille maximale du fichier (5 Mo). */
    private const MAX_FILE_SIZE = 5 * 1024 * 1024;

    /** Extensions acceptees. */
    private const ALLOWED_EXTENSIONS = ['xlsx'];

    /**
     * Envoie le gabarit Excel (.xlsx) a remplir.
     */
    public function template(): void
    {
        if (!$this->requireAdmin()) {
            return;
        }

        try {
            $service = new ClientFideliteImportService();
            $service->sendTemplate();
        } catch (\Throwable $e) {
            error_log('ClientFideliteImportController::template error: ' . $e->getMessage());
            $this->status(500)->json([
                'success' => false,
                'message' => 'Génération du modèle impossible',
            ]);
        }
    }

    /**
     * Analyse le fichier SANS écrire (dry-run).
     */
    public function analyse(): void
    {
        if (!$this->requireAdmin()) {
            return;
        }

        $fichier = $this->recevoirFichier();

        if ($fichier === null) {
            return;
        }

        try {
            $service = new ClientFideliteImportService();
            $resultat = $service->analyser($fichier);

            $this->status(200)->json([
                'success' => empty($resultat['erreurs']),
                'mode'     => 'analyse',
                'summary'  => $resultat['summary'],
                'lignes'   => $resultat['lignes'],
                'erreurs'  => $resultat['erreurs'],
            ]);
        } catch (\Throwable $e) {
            error_log('ClientFideliteImportController::analyse error: ' . $e->getMessage());
            $this->status(500)->json([
                'success' => false,
                'message' => 'Analyse impossible : ' . $e->getMessage(),
            ]);
        } finally {
            $this->supprimerFichierTemporaire($fichier);
        }
    }

    /**
     * Importe le fichier (écriture).
     */
    public function executer(): void
    {
        if (!$this->requireAdmin()) {
            return;
        }

        $fichier = $this->recevoirFichier();

        if ($fichier === null) {
            return;
        }

        try {
            $shopId = $this->resoudreShopId();

            $nomSource = trim((string) ($_POST['nom_source'] ?? ''));

            if ($nomSource === '') {
                $nomSource = 'magasin externe';
            }

            $service = new ClientFideliteImportService();
            $resultat = $service->importer(
                $fichier,
                (int) ($_SESSION['user_id'] ?? 0),
                $shopId,
                $nomSource
            );

            $summary = $resultat['summary'];

            $this->logAudit('import', 'fidelite_import', null, [
                'crees'      => $summary['crees'],
                'mis_a_jour' => $summary['mis_a_jour'],
                'rejetes'    => $summary['rejetes'],
                'total'      => $summary['total'],
                'source'     => $nomSource,
            ]);

            $this->status(200)->json([
                'success' => ($summary['crees'] + $summary['mis_a_jour']) > 0,
                'mode'     => 'import',
                'summary'  => $summary,
                'lignes'   => $resultat['lignes'],
                'erreurs'  => $resultat['erreurs'],
            ]);
        } catch (\Throwable $e) {
            error_log('ClientFideliteImportController::executer error: ' . $e->getMessage());
            $this->status(500)->json([
                'success' => false,
                'message' => 'Import impossible : ' . $e->getMessage(),
            ]);
        } finally {
            $this->supprimerFichierTemporaire($fichier);
        }
    }

    // ── Aides ─────────────────────────────────────────────────────────

    /**
     * Valide le fichier uploadé et renvoie son chemin temporaire.
     *
     * ⚠️ Le fichier temporaire est SUPPRIME par l'appelant (finally) : il
     *    ne doit pas rester sur le disque.
     *
     * @return string|null null si le fichier est invalide (une réponse
     *                    JSON a déjà été envoyée)
     */
    private function recevoirFichier(): ?string
    {
        if (empty($_FILES['file']) || !isset($_FILES['file']['error'])) {
            $this->status(400)->json([
                'success' => false,
                'message' => 'Aucun fichier reçu',
            ]);
            return null;
        }

        $upload = $_FILES['file'];

        if ($upload['error'] !== UPLOAD_ERR_OK) {
            $this->status(400)->json([
                'success' => false,
                'message' => $this->messageErreurUpload((int) $upload['error']),
            ]);
            return null;
        }

        if (!is_uploaded_file($upload['tmp_name'])) {
            $this->status(400)->json([
                'success' => false,
                'message' => 'Fichier temporaire invalide',
            ]);
            return null;
        }

        if ((int) $upload['size'] > self::MAX_FILE_SIZE) {
            $this->status(400)->json([
                'success' => false,
                'message' => 'Fichier trop volumineux (5 Mo maximum)',
            ]);
            return null;
        }

        $extension = strtolower(pathinfo((string) $upload['name'], PATHINFO_EXTENSION));

        if (!in_array($extension, self::ALLOWED_EXTENSIONS, true)) {
            $this->status(400)->json([
                'success' => false,
                'message' => 'Format non supporté. Utilisez le modèle .xlsx '
                    . '(téléchargeable depuis cette page).',
            ]);
            return null;
        }

        return (string) $upload['tmp_name'];
    }

    /**
     * Boutique de rattachement des clients importés.
     *
     * ⚠️ Le super_admin doit choisir SA boutique : sans elle, les clients
     *    seraient créés sans boutique (donc invisibles au comptoir).
     */
    private function resoudreShopId(): ?int
    {
        if ($this->isSuperAdmin()) {
            $demandee = (int) ($_POST['shop_id'] ?? 0);

            if ($demandee > 0) {
                return $demandee;
            }

            return null;
        }

        $shopId = $this->getShopId();

        return $shopId > 0 ? $shopId : null;
    }

    /**
     * Message lisible pour un code d'erreur d'upload.
     */
    private function messageErreurUpload(int $code): string
    {
        switch ($code) {
            case UPLOAD_ERR_INI_SIZE:
            case UPLOAD_ERR_FORM_SIZE:
                return 'Fichier trop volumineux (5 Mo maximum)';
            case UPLOAD_ERR_PARTIAL:
                return 'Upload incomplet, réessayez';
            case UPLOAD_ERR_NO_FILE:
                return 'Aucun fichier reçu';
            case UPLOAD_ERR_NO_TMP_DIR:
            case UPLOAD_ERR_CANT_WRITE:
                return 'Erreur serveur : impossible d\'écrire le fichier temporaire';
            default:
                return 'Échec de l\'upload';
        }
    }

    /**
     * Supprime le fichier temporaire.
     */
    private function supprimerFichierTemporaire(?string $chemin): void
    {
        if ($chemin !== null && is_file($chemin)) {
            @unlink($chemin);
        }
    }
}
