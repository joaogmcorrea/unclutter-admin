#!/bin/bash
# Sobe um WordPress de teste local (WordPress Playground) com o plugin.
#
# - O plugin é montado a partir de uma CÓPIA de files/ (em ~/Library/Caches), nunca
#   da pasta real: "Excluir plugin" no WP de teste apagaria o código-fonte.
# - O site é efêmero (estado em memória): cada start é um WordPress zerado.
# - Uso: bash _dev/playground/start.sh   (ou pelo launch.json "wpat-playground")
# - --woo: instala o WooCommerce e monta menus de teste com badge aninhado
#   (mu/wpat-test-badges.php) — para o Menu Editor (launch.json "wpat-playground-woo").
set -euo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROJECT="$(cd "$HERE/../.." && pwd)"
CACHE="$HOME/Library/Caches/wpat-playground"
export PATH="$HOME/.local/node/bin:$PATH"

BLUEPRINT="$HERE/blueprint.json"
EXTRA_MOUNTS=()
if [ "${1:-}" = "--woo" ]; then
    BLUEPRINT="$HERE/blueprint-woo.json"
    EXTRA_MOUNTS=(--mount="$HERE/mu/wpat-test-badges.php:/wordpress/wp-content/mu-plugins/wpat-test-badges.php")
fi

mkdir -p "$CACHE/plugin" "$CACHE/testimg"
rsync -a --delete --exclude '.DS_Store' --exclude '*.zip' "$PROJECT/files/" "$CACHE/plugin/"

# Imagens de teste (foto com GPS, rotação EXIF 6, PNG, GIF animado...) — geradas uma vez.
if [ ! -f "$CACHE/testimg/photo-gps.jpg" ]; then
    php -d error_reporting=0 -d display_errors=0 "$HERE/testimg/gen.php" "$CACHE/testimg" >/dev/null 2>&1
    python3 "$HERE/testimg/mk.py" "$CACHE/testimg"
fi

# Versão fixa do Playground CLI (com 2+ semanas de publicação), baixada pelo npx
# para o cache do npm na primeira vez.
exec node "$HOME/.local/node/lib/node_modules/npm/bin/npx-cli.js" -y @wp-playground/cli@3.1.59 server \
    --port=9400 \
    --php=8.3 \
    --login \
    --blueprint="$BLUEPRINT" \
    --mount="$CACHE/plugin:/wordpress/wp-content/plugins/wp-admin-toolkit" \
    --mount="$HERE/mu/wpat-test-helper.php:/wordpress/wp-content/mu-plugins/wpat-test-helper.php" \
    --mount="$CACHE/testimg:/wordpress/wp-content/wpat-testimg" \
    ${EXTRA_MOUNTS[@]+"${EXTRA_MOUNTS[@]}"}
