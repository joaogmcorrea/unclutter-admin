#!/bin/bash
# ==============================================================================
# empacotar-wporg.sh — gera a edição do diretório do WordPress.org do Unclutter Admin.
#
#   bash _docs/empacotar-wporg.sh 1.2.0  → files/unclutter-admin-wporg-1.2.0.zip (a partir da tag)
#   bash _docs/empacotar-wporg.sh --dev [saida.zip] → mesmo pacote a partir de files/ como está (Plugin Check);
#                                          sem saída, files/unclutter-admin-wporg-dev.zip
#
# Por que existe: o diretório não aceita plugins que executam código arbitrário,
# então a edição sai SEM o módulo Snippets (o core só carrega Snippets se o arquivo
# existir: WPAT_Core::has_snippets). Também sai sem class-legacy-copy-guard.php (apaga
# o uninstall.php de cópias antigas do WP Admin Toolkit — só faz sentido para quem
# vem do GitHub; o duplicate guard só o carrega se o arquivo existir) e sem
# retire-other-copies.php (desativa a outra cópia sozinho — o diretório exige que seja o
# usuário a desativar; sem o arquivo, o plugin mostra um aviso com o botão).
# E sai sem o header "Update URI": na edição do GitHub ele impede o WordPress de oferecer
# a versão do diretório (mesmo slug), que removeria o módulo Snippets do site; aqui ele
# cortaria as atualizações do próprio diretório.
# O que muda em relação ao zip normal (empacotar.sh):
#   - sem class-snippets.php, partials/snippets.php, snippets.css, snippets-list.js
#     class-legacy-copy-guard.php e retire-other-copies.php;
#   - sem a linha "Update URI" no header;
#   - readme.txt de _docs/wporg/ com a versão preenchida.
# Nome, slug, text domain e pasta (unclutter-admin/) são os mesmos das duas edições;
# só o nome do zip muda (-wporg), para os dois conviverem em files/.
# ==============================================================================
set -euo pipefail
cd "$(dirname "$0")/.."

SLUG="unclutter-admin"
NAME="Unclutter Admin"
MAIN="files/$SLUG.php"
ARG="${1:-}"

TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
DEST="$TMP/$SLUG"
mkdir -p "$DEST"

if [ "$ARG" = "--dev" ]; then
    V=$(sed -n "s/.*define([[:space:]]*'WPAT_VERSION',[[:space:]]*'\([^']*\)'.*/\1/p" "$MAIN" | head -1)
    rsync -a --exclude '.DS_Store' --exclude '*.zip' files/ "$DEST/"
    OUT="${2:-$PWD/files/$SLUG-wporg-dev.zip}"
else
    V="${ARG#v}"
    [ -n "$V" ] || { echo "Uso: bash _docs/empacotar-wporg.sh X.Y.Z | --dev"; exit 1; }
    git rev-parse -q --verify "refs/tags/v$V" >/dev/null || { echo "Erro: a tag v$V não existe."; exit 1; }
    git archive "v$V:files" | tar -x -C "$DEST"
    OUT="$PWD/files/$SLUG-wporg-$V.zip"
    rm -f "$PWD"/files/"$SLUG"-wporg-*.zip
fi

rm -f "$DEST/includes/modules/class-snippets.php" "$DEST/templates/partials/snippets.php" \
      "$DEST/assets/css/snippets.css" "$DEST/assets/js/snippets-list.js" \
      "$DEST/includes/class-legacy-copy-guard.php" "$DEST/includes/retire-other-copies.php"
find "$DEST" -name '.DS_Store' -delete

sed "s/{{VERSION}}/$V/g" _docs/wporg/readme.txt > "$DEST/readme.txt"

# sed com arquivo temporário: "sed -i" difere entre macOS e GNU.
sed '/^ \* Update URI:/d' "$DEST/$SLUG.php" > "$TMP/main.php" && cat "$TMP/main.php" > "$DEST/$SLUG.php"
if grep -rniE '^[[:space:]*#/]*Update URI:' "$DEST" --include='*.php'; then
    echo "Erro: a edição do WordPress.org não pode ter o header 'Update URI'."; exit 1
fi

grep -q "Plugin Name: $NAME" "$DEST/$SLUG.php" || { echo "Erro: header sem 'Plugin Name: $NAME'."; exit 1; }

if grep -rnE '(de)?activate_plugins?\(' "$DEST" --include='*.php'; then
    echo "Erro: a edição do WordPress.org não pode ativar nem desativar plugins."; exit 1
fi

rm -f "$OUT"
(cd "$TMP" && zip -qr -9 "$OUT" "$SLUG")
echo "--------------------------------------------------------"
echo "Edição WordPress.org: $OUT ($(du -h "$OUT" | cut -f1 | tr -d ' '), versão $V, pasta $SLUG/)"
echo "--------------------------------------------------------"
