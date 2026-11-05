---
name: contexto
description: Use when starting a new conversation or session to restore full project context by reading key documentation files
---

# Restaurar Contexto do Projeto

Restaura o contexto do WP Admin Toolkit lendo os docs em camadas: a camada 1 sempre, o resto só quando o trabalho pedir. Onde cada fato mora: `_docs/REGRAS_CONDUTA.md` §7.

## Camada 1 — sempre

1. `_docs/STATUS.md` — última release, pendências, decisões do owner em aberto, dívida técnica.
2. `_docs/CONTEXTO.md` — o que o produto é, módulos, regras vigentes, estrutura de pastas.
3. `_docs/REGRAS_CONDUTA.md` — como trabalhar aqui (confirmação, relatório, versionamento, git, sessões).
4. `_docs/MEMORIA.md` — índice das sessões; leia o `> **Resumo:**` das 3 sessões mais recentes em `_docs/sessoes/`.
5. `git status --short` e `git log --oneline -5` — o que está em andamento e não commitado.

Depois: procure `⚠️ RASCUNHO` em `_docs/sessoes/` e `_docs/guias/` (REGRAS §6 — revisar com o owner) e diga em poucas linhas onde o projeto está e o que está pendente.

## Camada 2 — sob demanda

- **Antes de mexer em código:** a seção do `_docs/SCRIPTS-LOGIC.md` dos arquivos/módulos envolvidos (o mapa tem uma linha por arquivo + contratos e invariantes ⚠️) e o guia do tema em `_docs/guias/`, se houver.
- **Quando o tema já apareceu antes:** a sessão inteira em `_docs/sessoes/` (o índice e os resumos dizem qual).
- **Histórico de versões:** o topo do `_docs/CHANGELOG.md` (`[Unreleased]` + última versão) ou `git log --oneline --decorate`.
- **Testar num WordPress real:** `_dev/playground/README.md`.
