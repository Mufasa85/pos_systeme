<?php

namespace Tests\Fixtures;

use App\Services\SettingsReader;

/**
 * DOUBLE DE TEST — `SettingsReader` en mémoire (aucune base de données).
 *
 * Implémente l'INTERFACE `SettingsReader` : c'est pourquoi le service
 * `PrintSettingsService` est testable sans BDD.
 *
 * ⚠️ Ce fichier est dans `tests/Fixtures` (et NON dans `tests/Unit`) :
 *    PHPUnit y chercherait des classes de test, et déprécie les classes
 *    auxiliaires déclarées dans un fichier de test.
 */
final class InMemorySettingsReader implements SettingsReader
{
    /** @var array<string, mixed> */
    private array $values;

    /** @var string[] */
    public array $requestedKeys = [];

    public function __construct(array $values = [])
    {
        $this->values = $values;
    }

    public function get($key, $shopId = null)
    {
        $this->requestedKeys[] = $key;

        return $this->values[$key] ?? null;
    }
}
