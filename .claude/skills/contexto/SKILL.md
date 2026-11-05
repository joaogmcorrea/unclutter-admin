---
name: contexto
description: Use when starting a new conversation or session to restore full project context by reading key documentation files
---

# Restaurar Contexto do Projeto

## Overview

Restaura o contexto completo do projeto lendo os arquivos principais de documentacao. Essencial no inicio de cada sessao para entender o estado atual, regras e historico do plugin.

## When to Use

- Inicio de qualquer sessao de trabalho
- Quando solicitado pelo usuario ("contexto", "restaurar contexto")
- Antes de fazer mudancas significativas sem entender o estado atual

## Processo

1. Read `_docs/CONTEXTO.md` — visao macro, status de desenvolvimento, stack e estrutura de pastas
2. Read `_docs/MEMORIA.md` — diario de bordo: troubleshooting, erros passados a nao repetir, dev notes
3. Read `_docs/SCRIPTS-LOGIC.md` — mapeamento exato de hooks, acoes AJAX, modulos e opcoes no banco
4. Read `_docs/REGRAS_CONDUTA.md` — restricoes rigidas do projeto (nomenclatura AJAX, nao quebrar menu, etc.)
5. Read `_docs/CHANGELOG.md` — historico de versoes para entender o que foi feito e o que esta em Unreleased
