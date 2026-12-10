<?php

namespace App\Exceptions;

/**
 * Conflit de numéro de facture.
 *
 * ⚠️ Levée quand la clé DGI reçue (celle que l'AUTORITÉ FISCALE a mémorisée)
 *    est DÉJÀ portée par une autre vente.
 *
 *    Ce cas ne peut pas être résolu automatiquement :
 *      - on ne peut pas CHANGER la clé (la DGI a mémorisé l'ancienne : la
 *        facture deviendrait introuvable côté autorité) ;
 *      - on ne peut pas la RÉUTILISER (l'UNIQUE sur `dgi_invoice_number` la
 *        refuse, et le ticket imprimé porterait un numéro déjà déclaré).
 *
 *    Un opérateur doit donc trancher. C'est le seul cas où une vente est
 *    refusée pour cause de numéro — il signale un incident, pas un bug de
 *    synchronisation.
 *
 * @see \App\Controllers\SaleController::resoudreNumeroFacture()
 */
class FactureNumberConflictException extends \RuntimeException
{
    private string $numero;

    public function __construct(string $numero, string $message = '')
    {
        $this->numero = $numero;

        if ($message === '') {
            $message = 'Le numero de facture ' . $numero
                . ' est deja porte par une autre vente (conflit DGI).';
        }

        parent::__construct($message);
    }

    /**
     * Le numéro en conflit.
     */
    public function getNumero(): string
    {
        return $this->numero;
    }
}
