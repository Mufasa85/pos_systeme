#!/bin/bash
# Balaye des echelles croissantes pour l'A-rapport et compare l'ancien
# chemin (tout le catalogue) au nouveau (articles avec mouvement).
#
# ⚠️ Ne touche QUE des bases jetables (pos_scratch_*), supprimees a la fin.
# ⚠️ PAS de `set -e` : un `grep` qui ne trouve rien (ou un echo) ferait
# avorter le balayage en cours de route, et on perdrait les échelles
# suivantes sans le voir.
cd "$(dirname "$0")/.." || exit 1

ECHELLES=(
  "1500 1500"
  "3000 3000"
  "6000 6000"
  "10000 10000"
)

echo "################################################################"
echo "# BALAYAGE D'ECHELLES — A-rapport"
echo "################################################################"

for e in "${ECHELLES[@]}"; do
  set -- $e
  produits=$1
  ventes=$2
  base="pos_scratch_a_report"
  TMPFILE="$(mktemp)"

  if ! php scripts/build_scratch_db_a_report.php "$base" "$produits" "$ventes" > /dev/null 2>&1; then
    echo "  (construction de la base echouee pour ${produits}p/${ventes}v)"
    continue
  fi
  echo ""
  # ⚠️ La sortie est capturee dans un FICHIER, pas dans un pipe : un pipe
  # interrompt le script PHP qui ecrit dessus (SIGPIPE) et l'echelle
  # suivante n'est jamais mesuree — c'est ce qui est arrive au premier
  # balayage (l'echelle 3000 s'est interrompue apres une seule ligne).
  DB_NAME="$base" php -d memory_limit=512M scripts/bench_a_report_scale.php "${produits}p/${ventes}v" > "$TMPFILE" 2>&1
  grep -v "Warning" "$TMPFILE" | grep -v "settings" | grep -v "^$" \
    | grep -E "BANC|produits |ventes |details_vente|AVANT|APRES|ecarts|pertes|totaux identiques|buildAWorkbook|writer->save|TOTAL|fichier|VERDICT" || true
done

# Nettoyage
rm -f "$TMPFILE"
php -r '
require_once "config/config.php";
$pdo = new PDO("mysql:host=" . DB_HOST . ";charset=utf8mb4", DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec("DROP DATABASE IF EXISTS pos_scratch_a_report");
echo "\nBase jetable supprimee.\n";
'
