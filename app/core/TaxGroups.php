<?php

namespace App\Core;

/**
 * Nomenclature FACNO des groupes de taxation (v2.0, octobre 2026).
 *
 * SOURCE UNIQUE DE VÉRITÉ des libellés et des taux imprimés sur les factures
 * et les rapports DGI. Avant cette classe, la même liste vivait en dur dans
 * 7 fichiers (app.js ×2, hotel-facturation.js, recharges.js, facture.php,
 * facture-ticket.php, DgiReportService), ce qui rendait toute évolution
 * fiscale — comme la v2.0 — coûteuse et source d'écarts silencieux.
 *
 * Référence : `docs/FACNO_Groupes_de_Taxation_v2.0.pdf`.
 *
 * ⚠️ Ce que cette classe ne remplace PAS : la table `taxes` reste la source
 *    du taux appliqué à un produit (`produits.taxe_id` → `taxes.taux`) et
 *    la page /taxes reste éditable. Ici on ne fixe que la NOMENCLATURE
 *    OFFICIELLE : la lettre, son libellé et le taux que la DGI attend.
 *    Les taxes personnalisées (étiquette hors A..S) ne sont pas décrites ici.
 *
 * Groupes T à Z : RÉSERVÉS par la DGI pour des évolutions futures. Ils ne
 * doivent pas être créés ni proposés.
 */
class TaxGroups
{
    /**
     * Les 19 groupes officiels, dans l'ordre de la nomenclature.
     *
     * `key`  : préfixe des clés renvoyées par la DGI (`ha` + lettre en
     *          minuscule pour le HT, `va`… pour la TVA, `ts`… pour la TS).
     * `rate` : taux de TVA attendu par la DGI pour ce groupe.
     *
     * @var array<string, array{key: string, rate: float, label: string}>
     */
    public const GROUPS = [
        'A' => ['key' => 'haa', 'rate' => 0.0,  'label' => 'Exonéré'],
        'B' => ['key' => 'hab', 'rate' => 16.0, 'label' => 'Taxable 16%'],
        'C' => ['key' => 'hac', 'rate' => 5.0,  'label' => 'Taxable 5%'],
        'D' => ['key' => 'had', 'rate' => 0.0,  'label' => 'Régimes dérogatoires TVA'],
        'E' => ['key' => 'hae', 'rate' => 0.0,  'label' => 'Exportation et opérations assimilées'],
        'F' => ['key' => 'haf', 'rate' => 16.0, 'label' => 'TVA marché public à financement extérieur (16%)'],
        'G' => ['key' => 'hag', 'rate' => 5.0,  'label' => 'TVA marché public à financement extérieur (5%)'],
        'H' => ['key' => 'hah', 'rate' => 0.0,  'label' => "Consignation / déconsignation d'emballage"],
        'I' => ['key' => 'hai', 'rate' => 0.0,  'label' => 'Garantie et caution'],
        'J' => ['key' => 'haj', 'rate' => 0.0,  'label' => 'Débours'],
        'K' => ['key' => 'hak', 'rate' => 0.0,  'label' => 'Opérations réalisées par les non-assujettis'],
        'L' => ['key' => 'hal', 'rate' => 0.0,  'label' => 'Prélèvements sur ventes'],
        'M' => ['key' => 'ham', 'rate' => 0.0,  'label' => 'Ventes réglementées avec TVA spécifique'],
        'N' => ['key' => 'han', 'rate' => 0.0,  'label' => 'TVA spécifique'],
        'O' => ['key' => 'hao', 'rate' => 1.0,  'label' => 'Taxable 1%'],
        'P' => ['key' => 'hap', 'rate' => 1.0,  'label' => 'TVA marché public à financement extérieur (1%)'],
        'Q' => ['key' => 'haq', 'rate' => 8.0,  'label' => 'Taxable 8%'],
        'R' => ['key' => 'har', 'rate' => 8.0,  'label' => 'TVA marché public à financement extérieur (8%)'],
        'S' => ['key' => 'has', 'rate' => 0.0,  'label' => 'Hors champ'],
    ];

    /**
     * Les groupes T à Z : RÉSERVÉS par la DGI.
     *
     * Le PDF FACNO v2.0 les réserve « afin de permettre la prise en compte
     * d'éventuelles évolutions de la réglementation fiscale ». Ils ne doivent
     * être ni créés ni proposés : les créer maintenant leur donnerait un taux
     * arbitraire qu'une évolution future devrait corriger.
     *
     * @var string[]
     */
    public const RESERVED = ['T', 'U', 'V', 'W', 'X', 'Y', 'Z'];

    /**
     * Les étiquettes officielles, en majuscules.
     *
     * Sert de garde-fou (protection des taxes officielles par ÉTIQUETTE, et
     * non plus par `id <= 16`) : les id ne sont pas stables d'une base à
     * l'autre, la lettre l'est.
     *
     * @return string[]
     */
    public static function officialLabels(): array
    {
        return array_keys(self::GROUPS);
    }

    /**
     * Une étiquette fait-elle partie de la nomenclature officielle ?
     *
     * Comparaison insensible à la casse et aux espaces de bordure : la
     * colonne `taxes.etiquette` contient historiquement des valeurs comme
     * « B » mais aussi « GROUPE Q » côté `groupe_taxe`.
     */
    public static function isOfficial(?string $etiquette): bool
    {
        if ($etiquette === null) {
            return false;
        }

        $etiquette = strtoupper(trim($etiquette));

        return $etiquette !== '' && isset(self::GROUPS[$etiquette]);
    }

    /**
     * Une étiquette fait-elle partie des groupes réservés (T à Z) ?
     */
    public static function isReserved(?string $etiquette): bool
    {
        if ($etiquette === null) {
            return false;
        }

        return in_array(strtoupper(trim($etiquette)), self::RESERVED, true);
    }

    /**
     * Taux officiel d'un groupe (0.0 si l'étiquette est inconnue).
     *
     * ⚠️ Un taux à 0 est ambigu (groupe exonéré OU étiquette inconnue) :
     *    utiliser `isOfficial()` pour distinguer les deux cas.
     */
    public static function rate(?string $etiquette): float
    {
        if ($etiquette === null) {
            return 0.0;
        }

        $etiquette = strtoupper(trim($etiquette));

        return isset(self::GROUPS[$etiquette]) ? self::GROUPS[$etiquette]['rate'] : 0.0;
    }

    /**
     * Libellé officiel d'un groupe (chaîne vide si inconnu).
     */
    public static function label(?string $etiquette): string
    {
        if ($etiquette === null) {
            return '';
        }

        $etiquette = strtoupper(trim($etiquette));

        return self::GROUPS[$etiquette]['label'] ?? '';
    }

    /**
     * La nomenclature au format attendu par le JS des tickets et factures.
     *
     * Les noms de champs sont ceux que les ventilations utilisaient AVANT la
     * v2.0 (`key`, `label` = la lettre, `tax` = le taux, `description` = le
     * libellé, `ts`) : les boucles de rendu n'ont donc pas à changer de
     * convention, elles lisent seulement une liste qui vient du serveur.
     * `vaKey` est ajouté pour ne plus reconstruire la clé TVA par `slice(-1)`.
     *
     * @return array<int, array{code: string, key: string, label: string, tax: float,
     *                          description: string, ts: string, vaKey: string}>
     */
    public static function forFront(): array
    {
        $groups = [];
        foreach (self::GROUPS as $code => $definition) {
            $lower = strtolower($code);
            $groups[] = [
                'code'        => $code,
                'key'         => $definition['key'],
                'label'       => $code,
                'tax'         => $definition['rate'],
                'description' => $definition['label'],
                'ts'          => 'ts' . $lower,
                'vaKey'       => 'va' . $lower,
            ];
        }

        return $groups;
    }
}
