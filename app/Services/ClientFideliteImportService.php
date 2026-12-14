<?php

namespace App\Services;

use App\Core\Database;
use App\Models\Client;
use App\Models\Fidelite;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * IMPORT DE CLIENTS + POINTS DE FIDELITE (Excel)
 * =================================================
 *
 * Ce service permet de migrer la base clients d'un autre magasin : on
 * impose un gabarit Excel, on l'analyse (dry-run), puis on ecrit.
 *
 * ── Décisions métier (validées) ────────────────────────────────────
 *
 *   1. La clé d'identité est le TELEPHONE (obligatoire).
 *   2. Le code de carte de fidélité est GENERE par le système
 *      (`Fidelite::attribuerCode()` → `FID-XXXXXXXX`) : le fichier ne
 *      contient pas de colonne carte.
 *   3. Si le client existe DÉJÀ dans le POS, son solde est REMPLACÉ par
 *      celui du fichier.
 *
 * ── Règle d'or : le solde passe par le LEDGER ─────────────────────
 *
 * ⚠️ On n'écrit JAMAIS `solde_points` en UPDATE direct. Le solde est
 *    modifié par un DELTA passé à `Fidelite::updateSolde()` (seule
 *    méthode autorisée à toucher `solde_points`), et chaque delta est
 *    écrit dans `fidelite_mouvements` (type `ajustement`).
 *
 *    Pourquoi : le solde d'un client est un PASSIF commercial. Il doit
 *    pouvoir être reconstruit ligne à ligne, et la traçabilité (« quel
 *    vendeur a encaisse quels points ») doit rester vraie. Un import
 *    qui écrase `solde_points` en silence casserait les deux.
 *
 *    Pour le remplacement (décision 3) :
 *
 *        delta = solde_importe - solde_actuel
 *
 *    - delta > 0 → mouvement `ajustement` (+delta)
 *    - delta < 0 → mouvement `ajustement` (-delta)
 *    - delta = 0 → aucun mouvement, aucun compteur touché
 *
 *    Le solde final est exactement celui du fichier (le fichier fait
 *    foi) et l'historique conserve la trace du remplacement.
 *
 * ⚠️ L'ajustement NE TOUCHE PAS les compteurs `total_gagne` /
 *    `total_utilise`. Un import n'est ni un gain ni une utilisation
 *    réelle : c'est un report de solde. Compter l'import comme un gain
 *    ferait dire à l'écran « +1 406 points gagnes » à un client qui n'en
 *    a gagné que 136 (son import de 1 270 points + son achat). Le solde,
 *    lui, bouge toujours — c'est le delta qui est appliqué.
 *
 * @see \App\Models\Fidelite::updateSolde()
 * @see \App\Models\Fidelite::ajouterMouvement()
 */
class ClientFideliteImportService
{
    /**
     * En-têtes canoniques → alias acceptés.
     *
     * ⚠️ Le nom canonique DOIT figurer dans sa propre liste : sinon la
     *    colonne est silencieusement ignorée (et la valeur par défaut
     *    appliquée). Même règle que l'import produits.
     */
    private const HEADER_ALIASES = [
        'telephone' => ['telephone', 'tel', 'mobile', 'numerotelephone', 'phone', 'contact', 'numero'],
        'nom' => ['nom', 'nomclient', 'client', 'nomcomplet', 'fullname', 'designation'],
        'points' => ['points', 'point', 'solde', 'soldepoints', 'credit', 'nbpoints', 'nbpointsfidilite'],
        'date_expiration' => ['dateexpiration', 'expiration', 'datevalidite', 'validite', 'date'],
        'type_client' => ['typeclient', 'type', 'categorieclient'],
        'adresse' => ['adresse', 'address', 'localisation'],
        'nif' => ['nif', 'rccm', 'numeroimpot'],
        'email' => ['email', 'mail', 'courriel'],
    ];

    /** Colonnes OBLIGATOIRES du gabarit. */
    private const REQUIRED_HEADERS = ['telephone', 'nom', 'points'];

    /** Nom de la feuille attendue dans le fichier. */
    private const SHEET_NAME = 'Clients';

    /**
     * Codes de type de client acceptés (table `type_client`).
     *
     * ⚠️ Les codes réels de la base sont PP / PM / PC / PL / AO
     *    (personne physique, morale, commerçante, profession libérale,
     *    ambassades) — PAS « detail / gros ».
     */
    private const TYPE_CLIENTS = ['PP', 'PM', 'PC', 'PL', 'AO'];

    /** Plafond du rapport détaillé renvoyé au navigateur. */
    private const MAX_REPORTED_ROWS = 2000;

    /** Taille d'un lot d'écriture. */
    private const CHUNK_SIZE = 500;

    /** Longueur minimale du téléphone après normalisation. */
    private const MIN_TELEPHONE_LENGTH = 9;

    /** Longueur maximale du téléphone après normalisation. */
    private const MAX_TELEPHONE_LENGTH = 15;

    private Database $db;
    private Fidelite $fidelite;

    public function __construct()
    {
        $this->db = Database::getInstance();
        $this->fidelite = new Fidelite();
    }

    // ── Gabarit ───────────────────────────────────────────────────────

    /**
     * Génère le fichier modèle (.xlsx) : en-têtes, exemples et feuille
     * « Aide ». Envoyé directement en sortie HTTP.
     */
    public function sendTemplate(): void
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle(self::SHEET_NAME);

        $headers = array_keys(self::HEADER_ALIASES);
        $sheet->fromArray($headers, null, 'A1');

        // 3 lignes d'exemple.
        $sheet->fromArray([
            ['0812345678', 'Jean Kaboré', '1500', '', 'PP', 'Av. de la Justice, Goma', '0012345678', 'jean@example.cd'],
            ['0998765432', 'Marie Ilunga', '250', '2027-06-30', 'PM', 'Rue des Écoles, Bukavu', '', 'marie@example.cd'],
            ['0811122233', 'Pierre Mwamba', '0', '', 'PP', '', '', ''],
        ], null, 'A2');

        /*
         * ⚠️ Le téléphone doit être en format TEXTE (« @ ») : Excel
         *    transforme sinon un numéro à 10+ chiffres en notation
         *    scientifique, et le round-trip gabarit → remplissage →
         *    import perd le numéro. Même piège déjà payé sur
         *    `code_barres` dans l'import produits.
         */
        $sheet->getStyle('A:A')->getNumberFormat()->setFormatCode('@');
        $sheet->setCellValueExplicit('A2', '0812345678', \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
        $sheet->setCellValueExplicit('A3', '0998765432', \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
        $sheet->setCellValueExplicit('A4', '0811122233', \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);

        // La colonne `points` reste numérique (elle est additionnée).
        $sheet->getStyle('C:C')->getNumberFormat()->setFormatCode('0');

        // Mise en forme de l'en-tête (bleu du gabarit produits).
        $sheet->getStyle('A1:H1')->getFont()->setBold(true);
        $sheet->getStyle('A1:H1')->getFill()
            ->setFillType(Fill::FILL_SOLID)
            ->getStartColor()->setARGB('FF0B5E88');
        $sheet->getStyle('A1:H1')->getFont()->getColor()->setARGB('FFFFFFFF');

        $widths = [18, 30, 12, 18, 16, 34, 18, 26];
        foreach ($widths as $i => $width) {
            $sheet->getColumnDimensionByColumn($i + 1)->setWidth($width);
        }

        // Feuille « Aide ».
        $sheet2 = $spreadsheet->createSheet();
        $sheet2->setTitle('Aide');
        $sheet2->fromArray([
            ['Colonne', 'Obligatoire', 'Description'],
            ['telephone', 'Oui', 'Numéro du client. Formats acceptés : 0812345678, +243 812 345 678, '
                . '0812 345 678. La cellule doit être en format TEXTE.'],
            ['nom', 'Oui', 'Nom complet du client.'],
            ['points', 'Oui', 'Solde de points de fidélité à attribuer. Nombre entier positif ou zéro.'],
            ['date_expiration', 'Non', 'Date d\'expiration de la carte. Format AAAA-MM-JJ. Vide = jamais.'],
            ['type_client', 'Non', 'PP (personne physique), PM (personne morale), PC (commerçant), '
                . 'PL (profession libérale) ou AO (ambassade). Défaut : PP.'],
            ['adresse', 'Non', 'Adresse du client.'],
            ['nif', 'Non', 'Numéro d\'identification fiscale.'],
            ['email', 'Non', 'Adresse e-mail du client.'],
            ['', '', ''],
            ['⚠️ Règle importante', '', 'Le code de carte de fidélité est GÉNÉRÉ par le système : '
                . 'ne mettez pas de colonne carte dans le fichier.'],
            ['⚠️ Client déjà connu', '', 'Si le téléphone existe déjà, son solde est REMPLACÉ par celui '
                . 'du fichier (le fichier fait foi).'],
        ], null, 'A1');
        $sheet2->getStyle('A1:C1')->getFont()->setBold(true);
        $sheet2->getColumnDimensionByColumn(1)->setWidth(22);
        $sheet2->getColumnDimensionByColumn(2)->setWidth(14);
        $sheet2->getColumnDimensionByColumn(3)->setWidth(76);

        $spreadsheet->setActiveSheetIndex(0);

        $filename = 'modele_import_clients_fidelite.xlsx';

        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Cache-Control: max-age=0');
        header('Pragma: public');

        $writer = IOFactory::createWriter($spreadsheet, 'Xlsx');
        $writer->save('php://output');
        exit;
    }

    // ── Analyse (dry-run) ────────────────────────────────────────────

    /**
     * Analyse le fichier SANS ÉCRIRE en base.
     *
     * @param string $cheminFichier Chemin du .xlsx déjà uploadé
     *
     * @return array{summary:array<string,int>,lignes:array<int,array<string,mixed>>,erreurs:array<int,string>}
     */
    public function analyser(string $cheminFichier): array
    {
        $rows = $this->lireLignes($cheminFichier);

        if (isset($rows['erreur'])) {
            return [
                'summary' => $this->emptySummary(),
                'lignes' => [],
                'erreurs' => $rows['erreur'],
            ];
        }

        $lignes = [];
        $summary = $this->emptySummary();
        $vusTelephones = [];

        foreach ($rows['lignes'] as $entree) {
            $numeroLigne = $entree['ligne'];
            $analyse = $this->analyserLigne($entree, $numeroLigne, $vusTelephones);

            if ($analyse['statut'] === 'rejete') {
                $summary['rejetes']++;
                if (!empty($analyse['erreur_fatal'])) {
                    $summary['erreurs']++;
                }
            } else {
                $summary[$analyse['statut'] === 'cree' ? 'crees' : 'mis_a_jour']++;
            }

            $summary['total']++;

            if (count($lignes) < self::MAX_REPORTED_ROWS) {
                $lignes[] = $analyse;
            }
        }

        return [
            'summary' => $summary,
            'lignes' => $lignes,
            'erreurs' => [],
        ];
    }

    // ── Import (écriture) ────────────────────────────────────────────

    /**
     * Importe le fichier : crée les clients absents, remplace le solde
     * des clients déjà connus.
     *
     * @param string $cheminFichier
     * @param int    $userId         Admin qui importe (figé comme vendeur)
     * @param int|null $shopId       Boutique de rattachement
     * @param string $nomSource      Nom du magasin source (dans le motif)
     *
     * @return array{summary:array<string,int>,lignes:array<int,array<string,mixed>>,erreurs:array<int,string>}
     */
    public function importer(
        string $cheminFichier,
        int $userId,
        ?int $shopId = null,
        string $nomSource = 'magasin externe'
    ): array {
        $rows = $this->lireLignes($cheminFichier);

        if (isset($rows['erreur'])) {
            return [
                'summary' => $this->emptySummary(),
                'lignes' => [],
                'erreurs' => $rows['erreur'],
            ];
        }

        $lignes = [];
        $summary = $this->emptySummary();
        $vendus = [];
        $vuesTelephones = [];

        $this->db->beginTransaction();

        try {
            foreach ($rows['lignes'] as $entree) {
                $numeroLigne = $entree['ligne'];
                $analyse = $this->analyserLigne($entree, $numeroLigne, $vuesTelephones);

                if ($analyse['statut'] === 'rejete') {
                    $summary['rejetes']++;
                    if (!empty($analyse['erreur_fatal'])) {
                        $summary['erreurs']++;
                    }
                } else {
                    try {
                        $resultat = $this->ecrireClient(
                            $analyse,
                            $userId,
                            $shopId,
                            $nomSource
                        );

                        $analyse['solde_apres'] = $resultat['solde'];
                        $analyse['client_id'] = $resultat['client_id'];
                        $analyse['code_fidelite'] = $resultat['code_fidelite'];
                        $analyse['statut'] = $resultat['statut'];
                        $analyse['message'] = $resultat['message'];

                        $summary[$resultat['statut'] === 'cree' ? 'crees' : 'mis_a_jour']++;
                    } catch (\Throwable $e) {
                        // ⚠️ Une ligne en erreur n'annule PAS tout l'import :
                        //    on la signale et on continue. C'est le comportement
                        //    attendu d'un import de masse (l'admin voit le
                        //    rapport et rejoue les lignes rejetées).
                        $analyse['statut'] = 'rejete';
                        $analyse['message'] = 'Erreur : ' . $e->getMessage();
                        $analyse['erreur_fatal'] = true;

                        $summary['rejetes']++;
                        $summary['erreurs']++;
                    }
                }

                $summary['total']++;

                if (count($lignes) < self::MAX_REPORTED_ROWS) {
                    $lignes[] = $analyse;
                }
            }

            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        return [
            'summary' => $summary,
            'lignes' => $lignes,
            'erreurs' => [],
        ];
    }

    // ── Analyse d'une ligne ──────────────────────────────────────────

    /**
     * Analyse une ligne du fichier sans rien écrire.
     *
     * @param array $entree         Ligne normalisée
     * @param int   $numeroLigne    Numéro de ligne dans le fichier (1 = en-tête)
     * @param array $vuesTelephones Téléphones déjà vus dans le fichier
     *
     * @return array<string,mixed>
     */
    private function analyserLigne(array $entree, int $numeroLigne, array &$vuesTelephones): array
    {
        $resultat = [
            'ligne'        => $numeroLigne,
            'statut'       => 'rejete',
            'telephone'    => $entree['telephone_brut'],
            'nom'          => $entree['nom'],
            'solde_avant'  => null,
            'solde_apres'  => null,
            'message'      => '',
            'erreur_fatal' => false,
            'client_id'    => null,
            'code_fidelite' => null,
            // ⚠️ Les colonnes OPTIONNELLES doivent etre recopiees : sans
            //    cela, l'ecriture ne recoit ni la date d'expiration, ni
            //    le type de client, ni l'adresse.
            'date_expiration' => $entree['date_expiration'] ?? '',
            'type_client'     => $entree['type_client'] ?? '',
            'adresse'         => $entree['adresse'] ?? '',
            'nif'             => $entree['nif'] ?? '',
            'email'           => $entree['email'] ?? '',
        ];

        // ── Téléphone (obligatoire) ─────────────────────────────────
        $telephoneBrut = trim((string) $entree['telephone_brut']);

        if ($telephoneBrut === '') {
            $resultat['message'] = 'Téléphone obligatoire';
            return $resultat;
        }

        $telephone = Client::normaliserNumero($telephoneBrut);
        $longueur = strlen($telephone);

        if ($longueur < self::MIN_TELEPHONE_LENGTH || $longueur > self::MAX_TELEPHONE_LENGTH) {
            $resultat['message'] = 'Téléphone invalide (' . $telephoneBrut . ')';
            return $resultat;
        }

        // ── Nom (obligatoire) ──────────────────────────────────────
        $nom = trim((string) $entree['nom']);

        if ($nom === '') {
            $resultat['message'] = 'Nom obligatoire';
            return $resultat;
        }

        if (mb_strlen($nom) > 120) {
            $nom = mb_substr($nom, 0, 120);
            $resultat['message'] = 'Nom tronqué à 120 caractères';
        }

        // ── Points (obligatoires) ──────────────────────────────────
        $pointsBrut = $entree['points_brut'];

        if (trim((string) $pointsBrut) === '') {
            $resultat['message'] = 'Solde de points obligatoire';
            return $resultat;
        }

        $points = $this->parsePoints($pointsBrut);

        if ($points === null) {
            $resultat['message'] = 'Solde de points illisible (' . $pointsBrut . ')';
            return $resultat;
        }

        if ($points < 0) {
            $resultat['message'] = 'Solde de points négatif impossible';
            return $resultat;
        }

        // ── Doublon DANS le fichier ────────────────────────────────
        if (isset($vuesTelephones[$telephone])) {
            $resultat['message'] = 'Doublon dans le fichier (ligne ' . $vuesTelephones[$telephone] . ')';
            return $resultat;
        }

        $vuesTelephones[$telephone] = $numeroLigne;

        // ── Client déjà connu ? ────────────────────────────────────
        $existant = $this->trouverClientParTelephone($telephone);

        if ($existant !== null) {
            $resultat['statut'] = 'mis_a_jour';
            $resultat['client_id'] = (int) $existant['id'];
            $resultat['solde_avant'] = $this->fidelite->getSolde((int) $existant['id']);
            $resultat['solde_apres'] = $points;
            $resultat['message'] = 'Client déjà connu : solde remplacé';
        } else {
            $resultat['statut'] = 'cree';
            $resultat['solde_apres'] = $points;
        }

        $resultat['telephone'] = $telephoneBrut;
        $resultat['nom'] = $nom;

        return $resultat;
    }

    // ── Écriture ──────────────────────────────────────────────────────

    /**
     * Écrit une ligne analysée : crée le client ou remplace son solde.
     *
     * @param array    $analyse    Résultat de `analyserLigne()`
     * @param int      $userId     Admin qui importe
     * @param int|null $shopId     Boutique de rattachement
     * @param string   $nomSource  Nom du magasin source
     *
     * @return array{client_id:int,code_fidelite:string|null,solde:int,statut:string,message:string}
     */
    private function ecrireClient(
        array $analyse,
        int $userId,
        ?int $shopId,
        string $nomSource
    ): array {
        $points = (int) $analyse['solde_apres'];
        $clientId = $analyse['client_id'];

        // ── Client nouveau ─────────────────────────────────────────
        if ($clientId === null || $clientId <= 0) {
            $client = new Client();
            $clientId = (int) $client->create([
                'nom_client'    => $analyse['nom'],
                // ⚠️ On stocke le numéro TEL QU'il est écrit dans le
                //    fichier (`0812345678`), pas sa version normalisée :
                //    c'est le format utilisé partout dans le projet
                //    (cf. les 8 000+ clients existants). La colonne
                //    GENERATED `numero_normalise` sert ensuite a
                //    retrouver le client quel que soit le format.
                'numero'        => trim((string) $analyse['telephone']),
                'type_client_id' => $this->resoudreTypeClient($analyse['type_client'] ?? ''),
                'nif'           => $analyse['nif'] ?? '',
                'adresse'       => $analyse['adresse'] ?? '',
                'shop_id'       => $shopId,
            ]);

            // Le code de carte est GÉNÉRÉ par le système (décision 2).
            $codeFidelite = $this->fidelite->attribuerCode($clientId);

            $statut = 'cree';
            $message = 'Client créé';
        } else {
            // ── Client déjà connu ───────────────────────────────────
            $this->db->execute(
                'UPDATE clients SET nom_client = ? WHERE id = ?',
                [$analyse['nom'], $clientId]
            );

            $codeFidelite = $this->lireCodeFidelite($clientId);

            // Si le client n'a pas encore de carte, on lui en attribue une.
            if ($codeFidelite === null) {
                $codeFidelite = $this->fidelite->attribuerCode($clientId);
            }

            $statut = 'mis_a_jour';
            $message = 'Client mis à jour : solde remplacé';
        }

        // ── Solde : passage par le LEDGER ──────────────────────────
        $compte = $this->fidelite->getOrCreateCompte($clientId);
        $compteId = (int) $compte['id'];

        if ($compteId > 0) {
            $soldeAvant = (int) $compte['solde_points'];
            $delta = $points - $soldeAvant;

            if ($delta !== 0) {
                /*
                 * ⚠️ On ne touche AUCUN compteur (`gagne`/`utilise`).
                 *
                 * Un ajustement d'import n'est NI un gain NI une utilisation
                 * reelle : le client n'a pas achete, la caisse n'a pas encaisse
                 * de points. Or `total_gagne`/`total_utilise` sont les
                 * compteurs affiches dans « points gagnes / utilises » et
                 * dans le classement des meilleurs clients.
                 *
                 * Consequence si on les touchait (cas observe en prod) :
                 * un client importe avec 1 270 points, qui achete ensuite
                 * pour 136 points, affichait « +1 406 points gagnes » alors
                 * qu'il n'en avait gagne que 136 — l'ecran mentait sur
                 * l'engagement reel du client.
                 *
                 * Le solde, lui, bouge toujours : c'est le delta qu'on
                 * applique, et le ledger conserve la trace complete.
                 */
                $applique = $this->fidelite->updateSolde(
                    $compteId,
                    $delta,
                    null,   // pas de compteur : un ajustement n'est ni gain ni utilisation
                    true    // plancherZero : le solde ne descend jamais sous 0
                );

                /*
                 * ⚠️ `updateSolde()` renvoie FALSE si l'UPDATE n'a pas ete
                 *    applique (plancher, check-and-set, concurrence). Ne pas
                 *    ecrire de mouvement dans ce cas : le ledger dirait un
                 *    solde que le compte n'a jamais eu, et la reconciliation
                 *    « somme des mouvements = solde » serait cassee.
                 */
                if (!$applique) {
                    throw new \RuntimeException(
                        "Solde de points non applique pour le client #{$clientId} "
                        . "(solde actuel : {$soldeAvant}, valeur du fichier : {$points})."
                    );
                }

                $this->fidelite->ajouterMouvement([
                    'compte_id'         => $compteId,
                    'client_id'         => $clientId,
                    'type'              => 'ajustement',
                    'points'            => $delta,
                    'solde_apres'       => $points,
                    'valeur_unitaire_fc' => $this->valeurUnitairePoint(),
                    'valeur_fc'         => abs($delta) * $this->valeurUnitairePoint(),
                    'motif'             => 'Import ' . $nomSource . ' (solde remplacé)',
                    'user_id'           => $userId > 0 ? $userId : null,
                    'shop_id'           => $shopId,
                ]);
            }
        }

        // ── Expiration ─────────────────────────────────────────────
        $this->appliquerExpiration($compteId, $analyse['date_expiration'] ?? null);

        return [
            'client_id'     => $clientId,
            'code_fidelite' => $codeFidelite,
            'solde'         => $points,
            'statut'        => $statut,
            'message'       => $message,
        ];
    }

    // ── Lecture du fichier ────────────────────────────────────────────

    /**
     * Lit le fichier Excel et renvoie les lignes normalisées.
     *
     * @param string $cheminFichier
     *
     * @return array{lignes?:array<int,array<string,mixed>>,erreur?:array<int,string>}
     */
    private function lireLignes(string $cheminFichier): array
    {
        if (!is_file($cheminFichier)) {
            return ['erreur' => ['Fichier introuvable.']];
        }

        try {
            $spreadsheet = IOFactory::load($cheminFichier);
        } catch (\Throwable $e) {
            return ['erreur' => ['Fichier illisible : ' . $e->getMessage()]];
        }

        $sheet = $this->trouverFeuilleClients($spreadsheet);

        if ($sheet === null) {
            return ['erreur' => [
                'Feuille « ' . self::SHEET_NAME . ' » introuvable. '
                . 'Le fichier doit contenir une feuille nommée « ' . self::SHEET_NAME . ' ».',
            ]];
        }

        $map = $this->mapHeaders($sheet);

        $manquantes = [];
        foreach (self::REQUIRED_HEADERS as $requis) {
            if (!isset($map[$requis])) {
                $manquantes[] = $requis;
            }
        }

        if ($manquantes) {
            return ['erreur' => [
                'Colonne(s) manquante(s) : ' . implode(', ', $manquantes) . '. '
                . 'Colonnes attendues : ' . implode(', ', array_keys(self::HEADER_ALIASES)) . '.',
            ]];
        }

        $lignes = [];
        $numeroLigne = 1; // ligne 1 = en-tête

        foreach ($sheet->getRowIterator() as $row) {
            $numeroLigne++;
            $rowIndex = $row->getRowIndex();

            if ($rowIndex === 1) {
                continue; // en-tête
            }

            $valeurs = $this->extraireValeurs($sheet, $rowIndex, $map);

            // Ligne entièrement vide : on l'ignore silencieusement.
            if ($this->ligneVide($valeurs)) {
                continue;
            }

            $lignes[] = [
                'ligne'           => $rowIndex,
                'telephone_brut'  => $valeurs['telephone'] ?? '',
                'nom'             => $valeurs['nom'] ?? '',
                'points_brut'     => $valeurs['points'] ?? '',
                'date_expiration' => $valeurs['date_expiration'] ?? '',
                'type_client'     => $valeurs['type_client'] ?? '',
                'adresse'         => $valeurs['adresse'] ?? '',
                'nif'             => $valeurs['nif'] ?? '',
                'email'           => $valeurs['email'] ?? '',
            ];
        }

        $spreadsheet->disconnectWorksheets();

        return ['lignes' => $lignes];
    }

    /**
     * Trouve la feuille « Clients ».
     *
     * ⚠️ Le nom de la feuille est STRICT : comme le gabarit est imposé,
     *    un fichier dont la feuille s'appelle autrement est refusé. Le
     *    repli « 1re feuille » accepterait silencieusement un fichier
     *    mal construit (et le message d'erreur « feuille introuvable »
     *    ne correspondrait jamais a ce qui se passe reellement).
     */
    private function trouverFeuilleClients(Spreadsheet $spreadsheet): ?Worksheet
    {
        foreach ($spreadsheet->getWorksheetIterator() as $sheet) {
            if (strcasecmp($sheet->getTitle(), self::SHEET_NAME) === 0) {
                return $sheet;
            }
        }

        return null;
    }

    /**
     * Associe chaque en-tête lu à sa colonne canonique.
     *
     * @return array<string,int> canonique → index de colonne (1-based)
     */
    private function mapHeaders(Worksheet $sheet): array
    {
        $map = [];
        $index = 0;

        // ⚠️ On parcourt les COLONNES de la ligne 1 via `getCell()` : le
        //    `getRowIterator()->current()` ne renvoie pas les cellules
        //    mais un objet Row (sans valeurs exploitables).
        $colonne = 1;

        while (true) {
            $cell = $sheet->getCell([$colonne, 1]);

            if (!($cell instanceof Cell)) {
                break;
            }

            $index++;

            $normalized = $this->normalizeHeader((string) $cell->getValue());

            if ($normalized !== '') {
                foreach (self::HEADER_ALIASES as $canonical => $aliases) {
                    if (in_array($normalized, $aliases, true) && !isset($map[$canonical])) {
                        $map[$canonical] = $index;
                        break;
                    }
                }
            }

            $colonne++;

            if ($colonne > 200) {
                break; // garde-fou
            }
        }

        return $map;
    }

    /**
     * Normalise un en-tête : minuscules, sans accent, sans séparateur.
     */
    private function normalizeHeader(string $value): string
    {
        $value = mb_strtolower(trim($value));
        $value = str_replace(
            ['é', 'è', 'ê', 'ë', 'à', 'â', 'ä', 'ç', 'î', 'ï', 'ô', 'ö', 'ù', 'û', 'ü', 'ÿ'],
            ['e', 'e', 'e', 'e', 'a', 'a', 'a', 'c', 'i', 'i', 'o', 'o', 'u', 'u', 'u', 'y'],
            $value
        );
        $value = preg_replace('/[^a-z0-9]/', '', $value);

        return (string) $value;
    }

    /**
     * Extrait les valeurs logiques d'une ligne.
     *
     * @return array<string,string>
     */
    private function extraireValeurs(Worksheet $sheet, int $rowIndex, array $map): array
    {
        $valeurs = [];

        foreach ($map as $canonical => $colonne) {
            $cell = $sheet->getCell([$colonne, $rowIndex]);
            $valeurs[$canonical] = $this->valeurCellule($cell);
        }

        return $valeurs;
    }

    /**
     * Valeur d'une cellule, convertie en texte brut.
     *
     * ⚠️ On lit la VALEUR (pas l'affichage) : un nombre formaté « 15 000 F »
     *    devient « 15000 ». Une formule donne sa valeur calculée (les
     *    fichiers avec formules sans cache lèvent une exception, captée
     *    plus bas).
     */
    private function valeurCellule(Cell $cell): string
    {
        $value = $cell->getValue();

        if ($value instanceof \PhpOffice\PhpSpreadsheet\RichText\RichText) {
            $value = $value->getPlainText();
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        if ($value === null) {
            return '';
        }

        if (is_float($value)) {
            // 1500.0 → « 1500 » (pas « 1500,00 »).
            $value = (floor($value) == $value)
                ? (string) (int) $value
                : rtrim(rtrim(sprintf('%.6F', $value), '0'), '.');
        }

        return trim((string) $value);
    }

    /**
     * Une ligne est vide si toutes les colonnes attendues sont vides.
     */
    private function ligneVide(array $valeurs): bool
    {
        foreach ($valeurs as $valeur) {
            if (trim((string) $valeur) !== '') {
                return false;
            }
        }

        return true;
    }

    // ── Aides ─────────────────────────────────────────────────────────

    /**
     * Parse un solde de points.
     *
     * Tolère « 1 500 », « 1,500 », « 1 500 F », « +500 ».
     *
     * @return int|null null si illisible
     */
    private function parsePoints($valeur): ?int
    {
        $texte = trim((string) $valeur);

        if ($texte === '') {
            return null;
        }

        // Retire les séparateurs de milliers et la devise.
        $texte = str_replace([' ', ' ', ',', 'F', 'fc', 'FC', 'pts', 'PTS'], '', $texte);
        $texte = trim($texte);

        if ($texte === '' || !preg_match('/^-?\d+$/', $texte)) {
            return null;
        }

        return (int) $texte;
    }

    /**
     * Trouve un client par téléphone normalisé.
     *
     * ⚠️ On réutilise `Client::findByNumero()` : il sait déjà gerer le
     *    cas d'une base non migree (repli sur un REPLACE() SQL) et il
     *    normalise le numero de la meme facon que le reste du projet.
     *    `clients.numero_normalise` n'est PAS unique (deux clients
     *    peuvent partager un numero) : on prend le plus ancien.
     */
    private function trouverClientParTelephone(string $telephone): ?array
    {
        $row = (new Client())->findByNumero($telephone);

        return $row ?: null;
    }

    /**
     * Code de fidélité d'un client (null s'il n'en a pas).
     */
    private function lireCodeFidelite(int $clientId): ?string
    {
        $row = $this->db->fetch(
            'SELECT code_fidelite FROM clients WHERE id = ? LIMIT 1',
            [$clientId]
        );

        $code = trim((string) ($row['code_fidelite'] ?? ''));

        return $code === '' ? null : $code;
    }

    /**
     * Résout l'ID du type de client à partir de son code.
     */
    private function resoudreTypeClient(string $code): int
    {
        $code = strtoupper(trim($code));

        if ($code === '' || !in_array($code, self::TYPE_CLIENTS, true)) {
            return $this->typeClientParDefaut();
        }

        $row = $this->db->fetch(
            'SELECT id FROM type_client WHERE code = ? LIMIT 1',
            [$code]
        );

        return $row ? (int) $row['id'] : $this->typeClientParDefaut();
    }

    /**
     * ID du type de client par défaut (« personne physique »).
     */
    private function typeClientParDefaut(): int
    {
        $row = $this->db->fetch(
            "SELECT id FROM type_client WHERE code = 'PP' LIMIT 1"
        );

        return $row ? (int) $row['id'] : 1;
    }

    /**
     * Valeur d'un point en francs (paramètre de fidélité).
     */
    private function valeurUnitairePoint(): float
    {
        $params = $this->fidelite->getParametres();

        return (float) ($params['valeur_point'] ?? 1);
    }

    /**
     * Applique la date d'expiration du fichier.
     *
     * ⚠️ Si le fichier ne donne pas de date, on NE TOUCHE PAS à
     *    `expire_le` : le solde importé ne doit pas expirer le lendemain
     *    à cause d'un import. La règle d'expiration habituelle
     *    (`poserExpiration`) reste applicable par l'admin ensuite.
     */
    private function appliquerExpiration(int $compteId, ?string $dateExpiration): void
    {
        if ($compteId <= 0) {
            return;
        }

        $date = $this->parseDate($dateExpiration);

        if ($date === null) {
            return;
        }

        $this->db->execute(
            'UPDATE fidelite_comptes SET expire_le = ? WHERE id = ?',
            [$date, $compteId]
        );
    }

    /**
     * Parse une date (`AAAA-MM-JJ` ou `JJ/MM/AAAA`).
     */
    private function parseDate(?string $valeur): ?string
    {
        $texte = trim((string) $valeur);

        if ($texte === '') {
            return null;
        }

        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $texte, $m)) {
            if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                return null;
            }

            return $texte;
        }

        if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', $texte, $m)) {
            $jour = (int) $m[1];
            $mois = (int) $m[2];
            $annee = (int) $m[3];

            if (!checkdate($mois, $jour, $annee)) {
                return null;
            }

            return sprintf('%04d-%02d-%02d', $annee, $mois, $jour);
        }

        return null;
    }

    /**
     * Résumé vide.
     */
    private function emptySummary(): array
    {
        return [
            'total'      => 0,
            'crees'      => 0,
            'mis_a_jour' => 0,
            'rejetes'    => 0,
            'erreurs'    => 0,
        ];
    }
}
