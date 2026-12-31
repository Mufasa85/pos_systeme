<?php

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../config/config.php';

// Autoloader des DOUBLES DE TEST (tests/Fixtures).
// Les classes `Tests\*` ne sont pas dans le PSR-4 de Composer : on déclare
// ici un autoloader simple pour que les fixtures soient trouvables.
spl_autoload_register(function (string $class): void {
    if (!str_starts_with($class, 'Tests\\')) {
        return;
    }

    $relative = str_replace('\\', '/', substr($class, strlen('Tests\\')));
    $file = __DIR__ . '/' . $relative . '.php';

    if (is_file($file)) {
        require_once $file;
    }
});

// Assure qu'une base de test est utilisée si aucune variable d'environnement n'est définie
if (false === getenv('DB_NAME')) {
    putenv('DB_NAME=pos_systeme_test');
}
