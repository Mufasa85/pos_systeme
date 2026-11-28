#!/bin/bash
# Lance le serveur de développement PHP.
#
# Le serveur intégré de PHP ne journalise que les connexions, pas les URL
# demandées : `public/router.php` ajoute donc un journal d'accès quand la
# variable `PHP_DEV_ACCESS_LOG` est définie (cf. scripts/verify_catalogue_request_count.php).
#
# ⚠️ Windows + MSYS : le passage d'une variable d'environnement au processus
# PHP natif est FIABLE quand elle est posée SUR LA LIGNE DE COMMANDE, et
# l'est de façon IMPÉRATIBLE depuis un script bash (ni `export`, ni le
# préfixe `VAR=… exec` ne sont transmis — vérifié, le journal restait
# vide). C'est pourquoi le journal n'est utile qu'en lançant directement :
#
#   cd public
#   PHP_DEV_ACCESS_LOG='C:\Users\...\Temp\access.log' \
#     php -S 127.0.0.1:8000 -t . router.php
#
# Le lancement via ce script fonctionne pour un serveur SANS journal (le
# mode normal) ; le journal n'est nécessaire qu'aux scripts de vérification
# qui comptent les requêtes.
#
# Usage : bash scripts/serve_dev_with_log.sh [port] [log]
PORT="${1:-8000}"
LOG="${2:-$TEMP/access.log}"
cd "$(dirname "$0")/../public" || exit 1

php -S "127.0.0.1:$PORT" -t . router.php >> "$LOG" 2>&1
