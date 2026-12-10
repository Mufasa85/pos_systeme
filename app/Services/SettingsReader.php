<?php

namespace App\Services;

/**
 * INTERFACE — Lecture d'un réglage.
 *
 * Permet à `PrintSettingsService` de dépendre d'un ABSTRACTION et non du
 * modèle `Settings` : les tests peuvent alors fournir un double en mémoire
 * (sans base de données).
 *
 * `App\Models\Settings` l'implémente déjà de fait (methode `get()`) : il
 * suffit de le typer.
 */
interface SettingsReader
{
    /**
     * Lit un réglage.
     *
     * @param string $key    Clé du réglage (ex. 'paper_type')
     * @param int|null $shopId Boutique concernée (null = global)
     * @return mixed|null Valeur brute, ou null si absente
     */
    public function get($key, $shopId = null);
}
