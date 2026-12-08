#!/bin/bash
# ==============================================================================
# empacotar.sh — gera o zip instalável do plugin a partir da TAG da versão.
#
#   bash _docs/empacotar.sh 0.9.0     → files/unclutter-admin-0.9.0.zip
#   bash _docs/empacotar.sh           → usa a versão do define('WPAT_VERSION') em files/
#
# - Fica sempre UM zip só, em files/ (à mão para pegar): o zip anterior
#   (files/unclutter-admin-<versão>.zip) é apagado antes (o da edição WordPress.org,
#   unclutter-admin-wporg-*.zip, fica). Não é histórico — versões
#   antigas se refazem a partir da tag. O zip é ignorado pelo git (.gitignore).
# - O conteúdo vem de `git archive vX.Y.Z:files` → o zip é exatamente o que foi
#   commitado na release (nada de .DS_Store, __MACOSX, arquivo fora do git nem o
#   próprio zip anterior).
# - Dentro do zip tudo fica sob a pasta `unclutter-admin/`. Isso é obrigatório:
#   sem a pasta, o WordPress usa o nome do zip como pasta do plugin
#   (unclutter-admin-0.9.0/) e cada versão viraria um plugin duplicado.
# - Recusa empacotar se a tag não existir ou se a versão dentro dela não bater.
# ==============================================================================
set -euo pipefail
cd "$(dirname "$0")/.."

SLUG="unclutter-admin"
MAIN="files/$SLUG.php"

versao_de() { # lê header Version e define WPAT_VERSION de um conteúdo de unclutter-admin.php
    local conteudo="$1"
    HDR=$(printf '%s\n' "$conteudo" | sed -n 's/^[[:space:]]*\*[[:space:]]*Version:[[:space:]]*\([^[:space:]]*\).*/\1/p' | head -1)
    DEF=$(printf '%s\n' "$conteudo" | sed -n "s/.*define([[:space:]]*'WPAT_VERSION',[[:space:]]*'\([^']*\)'.*/\1/p" | head -1)
}

V="${1:-}"
if [ -z "$V" ]; then
    versao_de "$(cat "$MAIN")"
    V="$DEF"
    echo "Versão não informada — usando a de $MAIN: $V"
fi
V="${V#v}"
TAG="v$V"

if ! git rev-parse -q --verify "refs/tags/$TAG" >/dev/null; then
    echo "Erro: a tag $TAG não existe. Faça antes o commit de release e 'git tag -a $TAG'."
    exit 1
fi

versao_de "$(git show "$TAG:$MAIN")"
if [ "$HDR" != "$V" ] || [ "$DEF" != "$V" ]; then
    echo "Erro: dentro da tag $TAG o plugin diz Version='$HDR' e WPAT_VERSION='$DEF' (esperado $V)."
    exit 1
fi

if ! git diff --quiet "$TAG" -- files; then
    echo "Aviso: files/ tem mudanças depois da $TAG — elas NÃO entram no zip (ele sai da tag)."
fi

OUT="files/$SLUG-$V.zip"
rm -f files/"$SLUG"-[0-9]*.zip
git archive --format=zip -9 --prefix="$SLUG/" -o "$OUT" "$TAG:files"

TOTAL=$(unzip -l "$OUT" | tail -1 | awk '{print $2}')
TAM=$(du -h "$OUT" | cut -f1 | tr -d ' ')
echo "--------------------------------------------------------"
echo "Pacote: $OUT ($TAM, $TOTAL arquivos, pasta $SLUG/)"
echo "--------------------------------------------------------"
