<?php

namespace App\Models;

/**
 * Compteur de facturation atomique.
 *
 * ⚠️ POURQUOI CETTE CLASSE EXISTE
 *
 * Le numéro de facture était calculé par `SELECT MAX(...) + 1` : c'est une
 * LECTURE, pas une réservation. Deux caisses qui demandaient un numéro au
 * même instant obtenaient le MÊME numéro — reproduction mesurée : 8
 * processus concurrents → 1 seul numéro distinct sur 8. Le second INSERT
 * était refusé par MySQL (1062 Duplicate entry) et la vente était perdue.
 *
 * Ici, l'attribution se fait par un `UPDATE ... SET derniere_seq =
 * LAST_INSERT_ID(derniere_seq + 1)`. Cet UPDATE prend un verrou de ligne
 * sur la clé primaire : MySQL SÉRIALISE les caisses concurrentes. La
 * valeur attribuée est récupérée via `LAST_INSERT_ID()` dans la MÊME
 * connexion — c'est l'idiome standard pour obtenir une valeur générée par
 * un UPDATE.
 *
 * Validé par la mesure (10 processus concurrents) : 10 numéros distincts.
 *
 * @see \App\Controllers\SaleController::genererNumeroFacture()
 * @see docs/PLAN_NUMEROTATION_FACTURES_ATOMIQUE.md
 */
class FactureSequence
{
    /** Largeur de la séquence : 8 chiffres, toujours. */
    public const SEQ_WIDTH = 8;

    /** Plafond de la séquence (8 chiffres) : au-delà, on refuse d'émettre. */
    public const SEQ_MAX = 99999999;

    private $db;

    public function __construct()
    {
        $this->db = \App\Core\Database::getInstance();
    }

    // ─────────────────────────────────────────────────────────────────────
    // Attribution
    // ─────────────────────────────────────────────────────────────────────

    /**
     * ATTRIBUE un numéro de facture — de façon atomique.
     *
     * ⚠️ Cette méthode RÉSERVE le numéro : il est consommé même si la vente
     *    qui suit échoue. Un numéro réservé puis abandonné laisse un TROU
     *    dans la séquence (pas un doublon). Le trou est tracé par
     *    `scripts/audit_facture_numbers.php`.
     *
     *    On ne rend JAMAIS un numéro à la casse : un numéro rendu pourrait
     *    être réattribué pendant qu'il est encore en cours d'usage, ce qui
     *    recréerait le bug d'origine.
     *
     * @param string|null $annee Année du compteur (null = année courante).
     *                          Paramétrable pour les tests et le rattrapage
     *                          d'une année antérieure.
     *
     * @return string Le numéro attribué, au format `AAAA/xxxxxxxx`.
     *
     * @throws \InvalidArgumentException Si l'année est invalide.
     * @throws \RuntimeException         Si la séquence de l'année est épuisée,
     *                                  ou si la table de compteurs est absente.
     */
    public function reserver(?string $annee = null): string
    {
        $annee = $this->normaliserAnnee($annee);

        // ── La ligne de l'année doit EXISTER ──────────────────────────────
        // On ne crée pas la ligne à la volée : le plancher (le plus haut
        // numéro déjà émis) doit être calculé depuis `ventes` ET
        // `ventes_archive`, sinon on réattribuerait un numéro DÉJÀ déclaré
        // à la DGI — ce qui est fiscalement interdit.
        //
        // `INSERT … ON DUPLICATE KEY UPDATE …` est idempotent : rejoué, il
        // ne fait que REMONTER le plancher (GREATEST), jamais le descendre.
        $this->initialiserAnnee($annee);

        // ── L'attribution atomique ───────────────────────────────────────
        // ⚠️ L'UPDATE prend un verrou de ligne sur la PK (annee) : deux
        //    caisses concurrentes sont sérialisées par MySQL. Il n'y a
        //    JAMAIS de fenêtre entre la lecture et l'écriture.
        //
        // ⚠️ `LAST_INSERT_ID(expr)` positionne le "last insert id" de la
        //    connexion courante : c'est ce qui permet de récupérer la valeur
        //    attribuée. On lit cette valeur DANS LA MÊME CONNEXION (le modèle
        //    Database est un singleton, et on utilise donc le même PDO).
        $sql = 'UPDATE facture_sequences
                   SET derniere_seq = LAST_INSERT_ID(derniere_seq + 1)
                 WHERE annee = :annee';

        $this->db->execute($sql, [':annee' => (int)$annee]);

        $seq = $this->lireLastInsertId();

        if ($seq <= 0) {
            throw new \RuntimeException(
                'Attribution du numero de facture impossible pour ' . $annee . '.'
            );
        }

        if ($seq > self::SEQ_MAX) {
            throw new \RuntimeException(
                'Sequence de facturation epuisee pour ' . $annee . ' (maximum '
                    . self::SEQ_MAX . ' chiffres atteint).'
            );
        }

        return $annee . '/' . str_pad((string)$seq, self::SEQ_WIDTH, '0', STR_PAD_LEFT);
    }

    /**
     * Crée la ligne de compteur d'une année si elle n'existe pas, en partant
     * du plus haut numéro DÉJÀ émis pour cette année.
     *
     * Le plancher est calculé depuis `ventes` ET `ventes_archive` : après
     * archivage (3 mois), les factures de l'année précédente quittent
     * `ventes`. Sans l'archive, le compteur repartirait de 1 et
     * réattribuerait un numéro déjà déclaré à la DGI.
     */
    private function initialiserAnnee(string $annee): void
    {
        $plancher = $this->maxSequenceFacture($annee);

        // ⚠️ Le REPLAY du backfill ne fait QUE monter la valeur (GREATEST) :
        //    le compteur ne peut jamais redescendre sous un numéro déjà
        //    attribué. C'est ce qui rend l'opération rejouable sans risque.
        $sql = 'INSERT INTO facture_sequences (annee, derniere_seq)
                VALUES (:annee, :plancher)
                ON DUPLICATE KEY UPDATE
                  derniere_seq = GREATEST(derniere_seq, VALUES(derniere_seq))';

        $this->db->execute($sql, [
            ':annee'    => (int)$annee,
            ':plancher' => $plancher,
        ]);
    }

    /**
     * Séquence maximale DÉJÀ utilisée pour une année donnée.
     *
     * La séquence est lue à partir du NUMÉRO (`SUBSTRING(..., 6)` : le
     * suffixe après `AAAA/`), quelle que soit sa largeur — les factures
     * déjà émises en 6 chiffres et les nouvelles en 8 chiffres sont donc
     * comptées ensemble.
     *
     * ⚠️ ON LIT AUSSI `dgi_invoice_number` (2026-12-12).
     *
     *    La clé DGI est la clé que l'AUTORITÉ FIS CALE a mémorisée. Une
     *    vente peut porter une clé DGI DIFFÉRENTE de son numéro de facture
     *    (divergence historique : le serveur réattribuait un numéro pendant
     *    que le front envoyait une autre clé à OSAT). Cette clé est
     *    pourtant un numéro DÉJÀ DÉCLARÉ : le compteur ne doit donc JAMAIS
     *    la réattribuer.
     *
     *    Sans cette lecture, le plancher du compteur était calculé sur
     *    `numero_facture` SEULE : une clé DGI déjà déclarée pouvait être
     *    réattribuée (interdit fiscalement), et c'est exactement ce qui a
     *    produit les doublons `uk_ventes_dgi_invoice_number` (erreur 1062).
     */
    public function maxSequenceFacture(string $annee): int
    {
        $prefixe = $annee . '/%';
        $motif   = '^' . $annee . '/[0-9]+$';

        $max = 0;

        // Tables lues : `ventes` (factures courantes) puis `ventes_archive`
        // (factures archivées). Liste en dur : aucun nom de table ne
        // provient d'une entrée utilisateur.
        foreach (['ventes', 'ventes_archive'] as $table) {
            try {
                // ⚠️ DEUX maximums sont lus, chacun SUR SON PROPRE SOUS-ENSEMBLE.
                //
                //    On ne peut PAS écrire un simple `WHERE (a LIKE ?) OR
                //    (b LIKE ?)`: une ligne qui correspond par `b` seule
                //    compterait alors son `a` dans le MAX — et le numéro
                //    d'une AUTRE année gonflerait le plancher de l'année
                //    demandée. L'agrégation conditionnelle (CASE) garde
                //    chaque MAX sur son seul sous-ensemble.
                $row = $this->db->fetch(
                    'SELECT COALESCE(MAX(CASE WHEN `numero_facture` LIKE ? AND `numero_facture` REGEXP ?
                                                THEN CAST(SUBSTRING(`numero_facture`, 6) AS UNSIGNED) END), 0) AS max_seq,
                            COALESCE(MAX(CASE WHEN `dgi_invoice_number` LIKE ? AND `dgi_invoice_number` REGEXP ?
                                                THEN CAST(SUBSTRING(`dgi_invoice_number`, 6) AS UNSIGNED) END), 0) AS max_dgi
                       FROM ' . $table,
                    [$prefixe, $motif, $prefixe, $motif]
                );
            } catch (\Throwable $e) {
                // `ventes_archive` peut ne pas exister sur une base qui
                // n'a jamais archivé : on continue avec les tables
                // restantes plutôt que de faire échouer la vente.
                error_log('[facturation] lecture ' . $table . ' impossible : ' . $e->getMessage());
                continue;
            }

            $max = max($max, (int)($row['max_seq'] ?? 0), (int)($row['max_dgi'] ?? 0));
        }

        return $max;
    }

    /**
     * Lit le « last insert id » de la connexion courante.
     *
     * ⚠️ On lit par la CONNEXION (et non par un `SELECT derniere_seq`) :
     *    un `SELECT` relirait la valeur d'un AUTRE attribut si une autre
     *    requête avait modifié la ligne entre-temps. `LAST_INSERT_ID()` est
     *    posé par l'UPSERT/Update qui vient de s'exécuter, dans cette
     *    connexion : c'est la valeur qui nous est attribuée, et rien d'autre.
     */
    private function lireLastInsertId(): int
    {
        return (int)$this->db->getConnection()->lastInsertId();
    }

    // ─────────────────────────────────────────────────────────────────────
    // Aperçu (numéro NON réservé)
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Numéro d'APERÇU — attribué SANS consommer la séquence.
     *
     * ⚠️ POURQUOI CELA EXISTE
     *
     *    La preview (l'écran qui montre le ticket AVANT validation) a besoin
     *    d'afficher un numéro. Mais elle ne doit PAS réserver un numéro
     *    définitif : si le caissier ferme la preview, change son panier ou
     *    abandonne, ce numéro serait perdu — un TROU dans la séquence.
     *
     *    Mesure du problème (base live, 2026-12-08) : 4 trous sur 65
     *    numéros (6,2 %) pour 61 factures émises — chaque ouverture de
     *    preview non suivie d'une vente consommait un numéro.
     *
     *    La DGI ne contrôle PAS la continuité de la séquence (confirmé) :
     *    un trou n'a donc aucune incidence fiscale. Mais une numérotation
     *    trouée est illisible pour un comptable, et l'utilisateur l'a
     *    justement signalé.
     *
     *    ⚠️ CETTE VALEUR N'EST PAS RÉSERVÉE ET NE DOIT JAMAIS ÊTRE
     *    TRANSMISE À L'AUTORITÉ NI ENREGISTRÉE EN BASE. Elle est purement
     *    indicative. Le numéro définitif est réservé au moment de la
     *    VALIDATION (juste avant l'appel à la DGI).
     *
     * @param string|null $annee Année du compteur (null = année courante).
     *
     * @return string Un numéro au format `AAAA/xxxxxxxx`, non réservé.
     */
    public function apercu(?string $annee = null): string
    {
        $annee = $this->normaliserAnnee($annee);

        // On se base sur le compteur connu, SANS l'incrémenter.
        $seq = 0;
        foreach ($this->etat() as $ligne) {
            if ((int)$ligne['annee'] === (int)$annee) {
                $seq = (int)$ligne['derniere_seq'];
                break;
            }
        }
        $seq = max($seq, $this->maxSequenceFacture($annee));

        // Le numéro affiché est le PROCHAIN (celui qui serait attribué).
        $seq++;

        if ($seq > self::SEQ_MAX) {
            throw new \RuntimeException(
                'Sequence de facturation epuisee pour ' . $annee . ' (maximum '
                    . self::SEQ_MAX . ' chiffres atteint).'
            );
        }

        return $annee . '/' . str_pad((string)$seq, self::SEQ_WIDTH, '0', STR_PAD_LEFT);
    }

    // ─────────────────────────────────────────────────────────────────────
    // Validation
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Un numéro de facture est-il VALIDE (format + année + inexistence) ?
     *
     * ⚠️ C'est la garde qui protège le serveur d'un client qui fabrique un
     *    numéro dans le payload. Un numéro refusé est le SYMPTÔME d'une
     *    tentative ; on journalise et on refuse.
     *
     * @param string|null $numero  Le numéro à contrôler.
     * @param string|null $anneeAttendue Année attendue (null = courante).
     *
     * @return bool true si le numéro est bien formé ET libre.
     */
    public function valider(?string $numero, ?string $anneeAttendue = null): bool
    {
        $numero = trim((string)$numero);

        // 1. Format strict : `AAAA/xxxxxxxx` (8 chiffres, TOUJOURS).
        if (!preg_match('/^[0-9]{4}\/[0-9]{8}$/', $numero)) {
            return false;
        }

        // 2. L'année doit être celle attendue (courante par défaut).
        $anneeAttendue = $this->normaliserAnnee($anneeAttendue);
        if (substr($numero, 0, 4) !== $anneeAttendue) {
            return false;
        }

        // 3. Le numéro doit être LIBRE — dans `ventes` ET dans
        //    `ventes_archive` (une facture archivée existe encore fiscalement).
        return !$this->numeroExiste($numero);
    }

    /**
     * Un numéro de facture est-il déjà attribué ? (collision)
     *
     * ⚠️ ATTENTION : cette méthode teste le NUMÉRO DE FACTURE
     *    (`numero_facture`), pas la clé DGI. Pour une collision de clé DGI,
     *    utiliser `cleDgiExiste()` (cf. `resoudreNumeroFacture()`).
     */
    public function numeroExiste(string $numero): bool
    {
        foreach (['ventes', 'ventes_archive'] as $table) {
            try {
                $row = $this->db->fetch(
                    'SELECT id FROM ' . $table . ' WHERE numero_facture = ? LIMIT 1',
                    [$numero]
                );
            } catch (\Throwable $e) {
                error_log('[facturation] lecture ' . $table . ' impossible : ' . $e->getMessage());
                continue;
            }

            if (!empty($row)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Une CLÉ DGI est-elle déjà portée par une autre vente ? (collision)
     *
     * ⚠️ C'est le contrôle qui manquait (corrigé le 2026-12-12).
     *
     *    La clé DGI (`dgi_invoice_number`) est la clé que l'AUTORITÉ FISCALE
     *    a mémorisée. Deux ventes qui la portent sont INTROUVABLES l'une de
     *    l'autre côté autorité (cf. `DgiSyncService::findSaleByDgiKey`),
     *    et l'index UNIQUE `uk_ventes_dgi_invoice_number` la refuse (1062).
     *
     *    Le contrôle ne peut donc PAS porter sur `numero_facture` seul : une
     *    vente peut porter une clé DGI différente de son numéro de facture
     *    (divergence historique). Tester le numéro seul laissait passer le
     *    doublon — c'est l'origine de l'erreur 1062 signalée.
     *
     *    ⚠️ On lit `ventes` ET `ventes_archive` : une facture archivée
     *    existe encore fiscalement (la clé y est déjà déclarée).
     *
     * @param string|null $cleDgi La clé à tester (null / vide ⇒ false).
     *
     * @return bool true si une autre vente porte déjà cette clé DGI.
     */
    public function cleDgiExiste(?string $cleDgi): bool
    {
        $cleDgi = trim((string)$cleDgi);
        if ($cleDgi === '') {
            return false;
        }

        foreach (['ventes', 'ventes_archive'] as $table) {
            try {
                $row = $this->db->fetch(
                    'SELECT id FROM ' . $table . ' WHERE dgi_invoice_number = ? LIMIT 1',
                    [$cleDgi]
                );
            } catch (\Throwable $e) {
                error_log('[facturation] lecture ' . $table . ' impossible : ' . $e->getMessage());
                continue;
            }

            if (!empty($row)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Numéro de facture libre le plus proche AU-DESSUS d'un numéro donné.
     *
     * ⚠️ Utilisé seulement en dernier recours (quand le client a imposé un
     *    numéro déjà pris) : on ne peut pas changer la clé DGI, donc on
     *    cherche le numéro libre suivant.
     */
    public function trouverLibre(string $numeroDepart): string
    {
        $seq = (int)substr($numeroDepart, 5);

        for ($tentative = 0; $tentative < 1000; $tentative++, $seq++) {
            if ($seq > self::SEQ_MAX) {
                break;
            }
            $candidat = substr($numeroDepart, 0, 4) . '/'
                . str_pad((string)$seq, self::SEQ_WIDTH, '0', STR_PAD_LEFT);
            if (!$this->numeroExiste($candidat)) {
                return $candidat;
            }
        }

        throw new \RuntimeException(
            'Aucun numero de facture libre apres ' . $numeroDepart . '.'
        );
    }

    // ─────────────────────────────────────────────────────────────────────
    // Synchronisation
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Aligne le compteur sur un numéro émis (réparation d'un compteur
     * désynchronisé).
     *
     * ⚠️ Ne JAMAIS faire descendre le compteur : `GREATEST` garantit qu'un
     *    numéro déjà attribué ne peut pas être réattribué.
     */
    public function synchroniser(string $numero): void
    {
        if (!preg_match('/^([0-9]{4})\/([0-9]+)$/', $numero, $m)) {
            throw new \InvalidArgumentException('Numéro de facture invalide : ' . $numero);
        }

        $annee = $m[1];
        $seq   = (int)$m[2];

        $sql = 'INSERT INTO facture_sequences (annee, derniere_seq)
                VALUES (:annee, :seq)
                ON DUPLICATE KEY UPDATE
                  derniere_seq = GREATEST(derniere_seq, VALUES(derniere_seq))';

        $this->db->execute($sql, [
            ':annee' => (int)$annee,
            ':seq'   => $seq,
        ]);
    }

    /**
     * État du compteur (pour le script d'audit et les tests).
     *
     * @return array<int, array{annee:int, derniere_seq:int}>
     */
    public function etat(): array
    {
        $rows = $this->db->fetchAll(
            'SELECT annee, derniere_seq FROM facture_sequences ORDER BY annee'
        );

        return array_map(static function (array $r): array {
            return [
                'annee'        => (int)$r['annee'],
                'derniere_seq' => (int)$r['derniere_seq'],
            ];
        }, $rows);
    }

    // ─────────────────────────────────────────────────────────────────────
    // Outils
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Normalise et valide une année de facturation.
     *
     * @throws \InvalidArgumentException Si l'année n'est pas sur 4 chiffres.
     */
    private function normaliserAnnee(?string $annee): string
    {
        $annee = trim((string)($annee ?? date('Y')));

        if (!preg_match('/^[0-9]{4}$/', $annee)) {
            throw new \InvalidArgumentException('Année de facturation invalide : ' . $annee);
        }

        return $annee;
    }
}
