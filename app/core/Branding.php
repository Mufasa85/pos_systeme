<?php

namespace App\Core;

/**
 * Branding OSAT — éléments de marque communs aux documents imprimés.
 *
 * La mention « Powered By Osat » figure au pied de TOUS les documents
 * imprimés par le POS (ticket de caisse, facture, proforma DGI, facture A4,
 * reçu de séjour, recharges). Elle est suivie du numéro de support OSAT.
 *
 * ⚠️ Le numéro vit dans `config/config.php` (`OSAT_SUPPORT_PHONE`) : c'est
 *    la SOURCE UNIQUE de vérité. Ne pas le recopier en dur dans une vue ou
 *    un script — le changer ici le change partout.
 *
 * Ce helper expose deux formes :
 *   - `supportPhone()`  : le numéro brut (« +243 85 845 9630 »), à injecter
 *     tel quel dans le JS (`window.OSAT_SUPPORT_PHONE`) ;
 *   - `supportPhoneHtml()` : le même numéro échappé pour un contexte HTML.
 */
class Branding
{
    /**
     * Numéro de support OSAT, tel qu'il doit être imprimé.
     */
    public static function supportPhone(): string
    {
        // `config.php` est chargée par `App\Core\Database` et par
        // `public/index.php`. On la charge ici aussi : ce helper peut être
        // appelé depuis une vue qui ne passe pas par la BDD.
        if (!defined('OSAT_SUPPORT_PHONE')) {
            require_once dirname(__DIR__, 2) . '/config/config.php';
        }

        return defined('OSAT_SUPPORT_PHONE') ? (string) OSAT_SUPPORT_PHONE : '';
    }

    /**
     * Numéro de support OSAT, échappé pour un contexte HTML.
     */
    public static function supportPhoneHtml(): string
    {
        return htmlspecialchars(self::supportPhone(), ENT_QUOTES, 'UTF-8');
    }
}
