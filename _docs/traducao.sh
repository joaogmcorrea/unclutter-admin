#!/bin/bash
# ==============================================================================
# traducao.sh — atualiza a tradução pt_BR embutida (files/languages/).
#
#   bash _docs/traducao.sh           → refaz o .pot, junta strings novas no .po e compila o .mo
#   bash _docs/traducao.sh --check   → só confere (falha se faltar tradução); não grava nada
#
# O texto do código é em INGLÊS; o português mora no unclutter-admin-pt_BR.po. String nova:
# escreva em inglês com __(), rode este script, traduza o que ele listar no .po e rode de novo.
# Requer gettext (brew install gettext).
# ==============================================================================
set -euo pipefail
cd "$(dirname "$0")/../files"
export LC_ALL=en_US.UTF-8

DOMAIN="unclutter-admin"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

find . -name '*.php' | sed 's|^\./||' | LC_ALL=C sort > "$TMP/arquivos"
xgettext --from-code=UTF-8 -L PHP --no-wrap --add-comments=translators: --add-location=file \
    -k -k__:1 -k_e:1 -kesc_html__:1 -kesc_html_e:1 -kesc_attr__:1 -kesc_attr_e:1 -k_n:1,2 -k_x:1,2c \
    --package-name="Unclutter Admin" --msgid-bugs-address=https://github.com/joaogmcorrea/unclutter-admin/issues \
    -o "$TMP/novo.pot" -f "$TMP/arquivos"
# Data fixa no .pot (senão muda a cada execução) e a descrição do plugin, que vem do header.
DESC=$(sed -n 's/^ \* Description: //p' "$DOMAIN.php" | head -1)
sed -i.bak -e 's/charset=CHARSET/charset=UTF-8/' -e '/^"POT-Creation-Date/d' -e 's/SOME DESCRIPTIVE TITLE\./Unclutter Admin/' "$TMP/novo.pot"
printf '\n#. Description of the plugin\n#: %s\nmsgid "%s"\nmsgstr ""\n' "$DOMAIN.php" "$DESC" >> "$TMP/novo.pot"

# Sem fuzzy: tradução adivinhada por semelhança passaria despercebida.
msgmerge -q --no-fuzzy-matching --no-wrap -o "$TMP/novo.po" "languages/$DOMAIN-pt_BR.po" "$TMP/novo.pot"
msgattrib --no-obsolete --no-wrap -o "$TMP/novo.po" "$TMP/novo.po"
msgfmt --check-format -o "$TMP/novo.mo" "$TMP/novo.po"
FALTA=$(msgattrib --untranslated --no-wrap "$TMP/novo.po" | grep '^msgid "..*"' || true)

if [ "${1:-}" != "--check" ]; then
    cp "$TMP/novo.pot" "languages/$DOMAIN.pot"
    cp "$TMP/novo.po" "languages/$DOMAIN-pt_BR.po"
    cp "$TMP/novo.mo" "languages/$DOMAIN-pt_BR.mo"
fi
if [ -n "$FALTA" ]; then
    echo "Sem tradução em português:"; echo "$FALTA"; exit 1
fi
echo "Tradução pt_BR completa: $(grep -c '^msgid ' "$TMP/novo.po") entradas."
