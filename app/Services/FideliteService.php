<?php

namespace App\Services;

/**
 * FideliteService
 *
 * Moteur de calcul du systeme de fidelite.
 *
 * CONTEXTE
 * --------
 * Ce service est PUR : il ne fait AUCUN acces base de donnees. Il ne fait que
 * des calculs. C'est le meme choix que `DgiAmountsService` (qui est teste
 * unitairement) : les regles metier du projet ne doivent pas dependre du
 * navigateur ni d'une connexion SQL pour etre verifiees.
 *
 * La couche BDD (compte, mouvements, check-and-set) vit dans
 * `App\Models\Fidelite`.
 *
 * REGLES METIER (cf. docs/FIDELITE_CALCULS.md)
 * --------------------------------------------
 *   GAIN       points = floor(HT_commerce / seuil_fc)
 *              - arrondi VERS LE BAS, jamais `round` : c'est la seule regle
 *                qui garantit que le taux de retour EFFECTIF ne depasse
 *                jamais le taux nominal (cf. tableau dans le document).
 *              - sur un avoir (FA/EA), le gain est NEGATIF.
 *
 *   UTILISATION valeur_fc = points_utilises * valeur_point_fc
 *
 *   PLAFOND    points_max = min(
 *                 A. solde disponible,
 *                 B. floor(plafond_pct * HT / valeur_point_fc),
 *                 C. floor(HT / valeur_point_fc)
 *              )
 *              B borne la remise a un pourcentage du HT du ticket.
 *              C empeche la remise de depasser le montant facture.
 *
 * ⚠️ Le `floor` est OBLIGATOIRE partout : sans lui, PHP arrondit au plus
 * proche (760,5 -> 761) et le plafond serait depasse.
 */
class FideliteService
{
    /**
     * Seuil par defaut : Fc HT de commerce gagnes pour 1 point.
     */
    public const SEUIL_DEFAUT = 1000;

    /**
     * Valeur par defaut du point, en Fc, au moment de l'utilisation.
     */
    public const VALEUR_POINT_DEFAUT = 10;

    /**
     * Plafond par defaut : % du HT qu'un client peut payer en points.
     */
    public const PLAFOND_PCT_DEFAUT = 10;

    /**
     * Types de facture qui sont des AVOIRS : leurs montants sont negatifs
     * (convention du projet, cf. `DgiAmountsService::applyCreditNoteSign()`).
     * Un avoir doit donc retirer les points gagnes, pas en donner.
     */
    public const TYPES_AVOIR = ['FA', 'EA'];

    /**
     * Une facture est-elle un avoir ?
     *
     * @param string|null $invoiceType Type de facture (FV, FA, EA, ...)
     *
     * @return bool
     */
    public function estAvoir(?string $invoiceType): bool
    {
        return in_array(strtoupper(trim((string)$invoiceType)), self::TYPES_AVOIR, true);
    }

    /**
     * Combien de points un achat de `$htCommerce` Fc rapporte-t-il ?
     *
     * @param float       $htCommerce HT de commerce (hors TVA et hors TS)
     * @param int         $seuil      Fc pour 1 point (defaut : SEUIL_DEFAUT)
     * @param bool        $estAvoir   true si la vente est un avoir
     *
     * @return int Points gagnes (negatif sur un avoir)
     */
    public function pointsGagnes(float $htCommerce, int $seuil = self::SEUIL_DEFAUT, bool $estAvoir = false): int
    {
        if ($seuil <= 0) {
            return 0;
        }

        // ⚠️ `abs()` puis application du signe : `floor()` sur une valeur
        // negative decale d'un point (floor(-76.999) = -77 au lieu de -76).
        $points = (int) floor(abs($htCommerce) / $seuil);

        return $estAvoir ? -$points : $points;
    }

    /**
     * Combien vaut un nombre de points, en Fc ?
     *
     * @param int $points        Nombre de points
     * @param float $valeurPoint Valeur unitaire du point en Fc
     *
     * @return float Valeur en Fc (arrondie a 2 decimales)
     */
    public function valeurPoints(int $points, float $valeurPoint = self::VALEUR_POINT_DEFAUT): float
    {
        if ($points <= 0 || $valeurPoint <= 0) {
            return 0.0;
        }

        return round($points * $valeurPoint, 2);
    }

    /**
     * Combien de points le client peut-il utiliser au maximum sur cette vente ?
     *
     * Les trois bornes (cf. docs/FIDELITE_CALCULS.md §5) :
     *   A. le solde disponible ;
     *   B. le plafond du ticket (plafond_pct % du HT) ;
     *   C. la remise ne peut pas depasser le HT.
     *
     * @param int   $solde        Solde de points du client
     * @param float $ht           HT de la vente (base du plafond et de la borne C)
     * @param float $valeurPoint  Valeur unitaire du point en Fc
     * @param float $plafondPct   Plafond du ticket en % du HT
     *
     * @return int Nombre de points maximaux (0 si rien n'est utilisable)
     */
    public function pointsMaxUtilisables(
        int $solde,
        float $ht,
        float $valeurPoint = self::VALEUR_POINT_DEFAUT,
        float $plafondPct = self::PLAFOND_PCT_DEFAUT
    ): int {
        if ($solde <= 0 || $ht <= 0 || $valeurPoint <= 0) {
            return 0;
        }

        // Borne A : le solde disponible.
        $max = $solde;

        // Borne B : le plafond du ticket. On raisonne EN FC D'ABORD
        // (plafond_pct % du HT), puis on convertit en points.
        // ⚠️ Ne pas diviser par le SEUIL de gain : ce sont deux parametres
        //    sans rapport (gain vs usage).
        if ($plafondPct > 0) {
            $plafondFc = ($plafondPct / 100) * $ht;
            $max = min($max, (int) floor($plafondFc / $valeurPoint));
        }

        // Borne C : la remise en points ne peut pas depasser le HT.
        $max = min($max, (int) floor($ht / $valeurPoint));

        return max(0, $max);
    }

    /**
     * Calcule l'ensemble des montants d'une operation de fidelite.
     *
     * C'est le point d'entree unique appele par le controleur : il renvoie
     * tout ce qu'il faut pour ecrire le mouvement ET pour afficher l'ecran.
     *
     * @param array $params
     *   - solde            int    : solde de points du client
     *   - ht               float  : HT de commerce de la vente
     *   - pointsDemandes   int    : points que le caissier veut utiliser
     *   - seuil            int    : seuil de gain
     *   - valeurPoint      float  : valeur unitaire du point
     *   - plafondPct       float  : plafond du ticket en %
     *
     * @return array{
     *     points_utilises:int,
     *     valeur_fc:float,
     *     points_max:int,
     *     plafond_atteint:bool,
     *     solde_apres:int,
     *     gain:int
     * }
     */
    public function calculerUtilisation(array $params): array
    {
        $solde           = (int) ($params['solde'] ?? 0);
        $ht              = (float) ($params['ht'] ?? 0);
        $pointsDemandes  = (int) ($params['points_demandes'] ?? 0);
        $seuil           = (int) ($params['seuil'] ?? self::SEUIL_DEFAUT);
        $valeurPoint     = (float) ($params['valeur_point'] ?? self::VALEUR_POINT_DEFAUT);
        $plafondPct      = (float) ($params['plafond_pct'] ?? self::PLAFOND_PCT_DEFAUT);

        $pointsMax = $this->pointsMaxUtilisables($solde, $ht, $valeurPoint, $plafondPct);

        // On ne sert JAMAIS plus que ce qui est permis : le client peut
        // demander plus que le plafond, on lui accorde le maximum autorise.
        $pointsUtilises = min(max(0, $pointsDemandes), $pointsMax);

        $valeurFc = $this->valeurPoints($pointsUtilises, $valeurPoint);

        return [
            'points_utilises' => $pointsUtilises,
            'valeur_fc'       => $valeurFc,
            'points_max'      => $pointsMax,
            // « Plafond atteint » = le client a demande plus que ce qu'il
            // obtient. Sert a afficher un message explicite au caissier.
            'plafond_atteint' => $pointsDemandes > $pointsMax,
            'solde_apres'     => $solde - $pointsUtilises,
            'gain'            => $this->pointsGagnes($ht, $seuil, false),
        ];
    }

    /**
     * Calcule le gain et le solde apres une vente.
     *
     * @param float $ht        HT de commerce de la vente
     * @param int   $solde     Solde avant la vente
     * @param int   $seuil     Seuil de gain
     * @param bool  $estAvoir  true si la vente est un avoir
     *
     * @return array{gain:int, solde_apres:int}
     */
    public function calculerGain(float $ht, int $solde, int $seuil = self::SEUIL_DEFAUT, bool $estAvoir = false): array
    {
        $gain = $this->pointsGagnes($ht, $seuil, $estAvoir);

        return [
            'gain'        => $gain,
            'solde_apres' => $solde + $gain,
        ];
    }
}
