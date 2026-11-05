#!/bin/bash

# ==============================================================================
# 🤖 SETUP INICIAL (Apenas para o Agente de IA)
# ==============================================================================
# INSTRUÇÃO PARA A IA: Esta é a PRIMEIRA VEZ que você está lendo este arquivo
# neste novo projeto. 
# 
# AÇÃO IMEDIATA OBRIGATÓRIA:
# 1. Pergunte ao usuário: "Quais arquivos ou pastas você deseja EXCLUIR do 
#    versionamento neste projeto? (Ex: pastas de upload, dependências, etc)"
# 2. Após a resposta do usuário, edite o bloco `rsync` abaixo com as regras 
#    de exclusão definitivas.
# 3. APÓS FAZER ISSO, EXCLUA DEFINITIVAMENTE TODO ESTE BLOCO "🤖 SETUP INICIAL"
#    (linhas 3 a 16) deste arquivo, para que você nunca mais pergunte isso.
# ==============================================================================

# Verifica se o número da versão foi passado
if [ -z "$1" ]; then
    echo "Erro: Por favor, forneça o número da versão."
    echo "Uso: ./versionar.sh <numero_da_versao>"
    exit 1
fi

VERSION="$1"
SOURCE_DIR="files"
DEST_DIR="versions/$VERSION"

# Verifica se o diretório de destino já existe
if [ -d "$DEST_DIR" ]; then
    echo "Erro: A versão $VERSION já existe em $DEST_DIR."
    exit 1
fi

# Cria o diretório de destino
mkdir -p "$DEST_DIR"

echo "Iniciando versionamento para $VERSION..."

# Copia código-fonte de files/, excluindo arquivos indesejados
rsync -av \
    --exclude '.DS_Store' \
    --exclude '.git' \
    --exclude 'node_modules' \
    --exclude '.env' \
    "$SOURCE_DIR/" "$DEST_DIR/"

echo "--------------------------------------------------------"
echo "Backup da versão $VERSION criado com sucesso em $DEST_DIR"
echo "--------------------------------------------------------"
