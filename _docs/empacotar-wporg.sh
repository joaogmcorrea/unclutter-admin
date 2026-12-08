#!/bin/bash
# ==============================================================================
# empacotar-wporg.sh — gera a edição do diretório do WordPress.org ("Site Admin Toolkit").
#
#   bash _docs/empacotar-wporg.sh 0.9.5   → files/site-admin-toolkit-0.9.5.zip (a partir da tag)
#   bash _docs/empacotar-wporg.sh --dev [saida.zip] → mesmo pacote a partir de files/ como está (Plugin Check);
#                                            sem saída, files/site-admin-toolkit-dev.zip
#
# Por que existe: o diretório não aceita plugins que executam código arbitrário,
# então a edição sai SEM o módulo Snippets (o core só carrega Snippets se o arquivo
# existir: WPAT_Core::has_snippets). E o nome precisa ser distinto: "WP Admin Toolkit"
# vira "Site Admin Toolkit", slug e text domain `site-admin-toolkit`.
# O que muda em relação ao zip normal (empacotar.sh):
#   - sem class-snippets.php, partials/snippets.php, snippets.css, snippets-list.js;
#   - header Plugin Name / Text Domain e os textos "WP Admin Toolkit" trocados
#     (menos no class-duplicate-guard.php, que precisa reconhecer os dois nomes);
#   - text domain 'wp-admin-toolkit' → 'site-admin-toolkit' só nas chamadas de tradução
#     (o slug da página admin.php?page=wp-admin-toolkit continua igual);
#   - readme.txt de _docs/wporg/ com a versão preenchida;
#   - pasta interna site-admin-toolkit/. O arquivo principal continua wp-admin-toolkit.php.
# ==============================================================================
set -euo pipefail
cd "$(dirname "$0")/.."

SLUG="site-admin-toolkit"
NAME="Site Admin Toolkit"
MAIN="files/wp-admin-toolkit.php"
ARG="${1:-}"

TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
DEST="$TMP/$SLUG"
mkdir -p "$DEST"

if [ "$ARG" = "--dev" ]; then
    V=$(sed -n "s/.*define([[:space:]]*'WPAT_VERSION',[[:space:]]*'\([^']*\)'.*/\1/p" "$MAIN" | head -1)
    rsync -a --exclude '.DS_Store' --exclude '*.zip' files/ "$DEST/"
    OUT="${2:-$PWD/files/$SLUG-dev.zip}"
else
    V="${ARG#v}"
    [ -n "$V" ] || { echo "Uso: bash _docs/empacotar-wporg.sh X.Y.Z | --dev"; exit 1; }
    git rev-parse -q --verify "refs/tags/v$V" >/dev/null || { echo "Erro: a tag v$V não existe."; exit 1; }
    git archive "v$V:files" | tar -x -C "$DEST"
    OUT="$PWD/files/$SLUG-$V.zip"
    rm -f "$PWD"/files/"$SLUG"-*.zip
fi

rm -f "$DEST/includes/modules/class-snippets.php" "$DEST/templates/partials/snippets.php" \
      "$DEST/assets/css/snippets.css" "$DEST/assets/js/snippets-list.js"
find "$DEST" -name '.DS_Store' -delete

# Text domain nas chamadas de tradução: ", 'wp-admin-toolkit')" (também quando o domínio
# está sozinho numa linha antes do ")").
find "$DEST" -name '*.php' -print0 | xargs -0 perl -0pi -e "s/,(\s*)'wp-admin-toolkit'(\s*)\)/,\1'$SLUG'\2)/g"
find "$DEST" -name '*.php' -print0 | xargs -0 perl -pi -e "s/^ \* Text Domain: wp-admin-toolkit\$/ * Text Domain: $SLUG/"
# Nome visível (menos no guard, que reconhece os dois nomes).
find "$DEST" \( -name '*.php' -o -name '*.js' \) ! -name 'class-duplicate-guard.php' -print0 \
    | xargs -0 perl -pi -e "s/WP Admin Toolkit/$NAME/g"

sed "s/{{VERSION}}/$V/g" _docs/wporg/readme.txt > "$DEST/readme.txt"

grep -q "Plugin Name: $NAME" "$DEST/wp-admin-toolkit.php" || { echo "Erro: header não trocado."; exit 1; }
SOBRA=$(grep -rn "'wp-admin-toolkit'" "$DEST" --include='*.php' | grep -v -E "add_menu_page|toplevel_page|page=wp-admin-toolkit|'plugin'|^[^:]+:[0-9]+:\s*'wp-admin-toolkit',\s*$" || true)

rm -f "$OUT"
(cd "$TMP" && zip -qr -9 "$OUT" "$SLUG")
echo "--------------------------------------------------------"
echo "Edição WordPress.org: $OUT ($(du -h "$OUT" | cut -f1 | tr -d ' '), versão $V, pasta $SLUG/)"
[ -z "$SOBRA" ] || { echo "Atenção — 'wp-admin-toolkit' ainda aparece em:"; echo "$SOBRA"; }
echo "--------------------------------------------------------"
