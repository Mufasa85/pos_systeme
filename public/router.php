<?php

/**
 * Routeur du serveur de developpement (`php -S`).
 *
 * Apache (.htaccess) reecrit toutes les URL vers `index.php?url=...`.
 * Le serveur integre de PHP n'a pas cette reecriture : ce fichier
 * fait le meme travail pour que le code soit teste dans les memes
 * conditions qu'en production.
 *
 * Usage : php -S 127.0.0.1:8000 -t public public/router.php
 */

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$file = __DIR__ . DIRECTORY_SEPARATOR . ltrim($path, '/\\');

// ── Journal d'accès des URLs ─────────────────────────────────────────────
// Le serveur intégré de PHP ne journalise que les connexions (« Accepted »
// / « Closing »), pas les URL demandées : impossible de mesurer le nombre
// de requêtes catalogue émises pendant une vente.
//
// Ce journal n'existe QUE pour le serveur de développement : la variable
// d'environnement `PHP_DEV_ACCESS_LOG` doit pointer vers un fichier.
// En production (Apache), ce fichier n'est jamais utilisé.
$devLog = getenv('PHP_DEV_ACCESS_LOG');
if ($devLog) {
    @file_put_contents(
        $devLog,
        date('Y-m-d H:i:s') . ' ' . $_SERVER['REQUEST_METHOD'] . ' ' . $path . "\n",
        FILE_APPEND
    );
}

// Un fichier statique existant est servi tel quel.
if ($path !== '/' && is_file($file)) {
    return false;
}

// Sinon : tout passe par le point d'entree de l'application.
$_GET['url'] = ltrim($path, '/');
require __DIR__ . DIRECTORY_SEPARATOR . 'index.php';
