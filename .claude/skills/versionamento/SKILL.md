---
name: versionamento
description: Use when releasing a new version of the plugin - bumps the version, closes the CHANGELOG entry, commits and tags the release in git, always generates the installable zip files/unclutter-admin-X.Y.Z.zip (one zip only, overwritten each release) and publishes it to GitHub (push + GitHub Release with the zip) at github.com/joaogmcorrea/unclutter-admin
---

# Versionamento — release do plugin

> **SEMPRE** avise o owner antes de versionar (REGRAS_CONDUTA §3: só com a tarefa completa; trabalho só de docs não versiona).

## SemVer

- **Patch** (bugfix): 1.0.0 → 1.0.1 … 1.0.9
- **Minor** (feature): 1.0.x → 1.1.0 (depois da 1.9.x, a próxima minor é 2.0.0)
- **Major** (quebra de compatibilidade): 1.9.9 → 2.0.0
- ⚠️ Não existe `X.10.0`: depois de `X.9.9` vem `(X+1).0.0`.

Versão atual: `define('WPAT_VERSION', …)` em `files/unclutter-admin.php` (ou `git describe --tags --abbrev=0`).

Repositório: **https://github.com/joaogmcorrea/unclutter-admin.git** (remoto `origin`, branch `main`, **público**). Se `git remote -v` não mostrar o `origin`: `git remote add origin https://github.com/joaogmcorrea/unclutter-admin.git`.

## Processo

1. **Docs da sessão em dia.** Se o trabalho da versão ainda não foi registrado, sugira antes o `/fechar-sessao` (nunca sem a confirmação do owner) — a release leva os docs já arrumados.

2. **Arquivos da release** (todos obrigatórios):

   | Arquivo | O que muda |
   |---|---|
   | `files/unclutter-admin.php` | header ` * Version: X.Y.Z` **e** `define('WPAT_VERSION', 'X.Y.Z');` |
   | `_docs/CHANGELOG.md` | `[Unreleased]` vira `## [X.Y.Z] - DD/MM/AAAA`; novo `[Unreleased]` vazio no topo. Entrada de ~1 KB, para quem usa o plugin — porquês e armadilhas ficam na sessão |
   | `_docs/STATUS.md` | tabela "Versões" (última release = X.Y.Z, zip); sai o que a release resolveu |
   | `_docs/SCRIPTS-LOGIC.md` | contratos novos/alterados (options, hooks, AJAX, arquivos) — se houver |
   | `_docs/CONTEXTO.md` | só se mudou o que o produto é ou uma regra vigente (sem data, sem versão como história) |
   | `README.md` | só se mudou o que o plugin faz, requisitos ou instalação — **em inglês** |

3. **Verificação** (antes do commit — não pule):
   ```bash
   grep -n "VERSAO_ANTIGA" files/unclutter-admin.php
   python3 _docs/docs-check.py
   bash _docs/traducao.sh --check   # tradução pt_BR completa
   ```
   O grep não pode achar nada; no STATUS, a linha "Última release" diz a versão nova (outras menções à antiga, como história de uma decisão, podem ficar). No fiscal, a seção 8 deve mostrar header = define = topo do CHANGELOG; "tag ausente" é esperado neste ponto. Qualquer ❌ → corrigir ou o owner aceitar explicitamente.

4. **Commit e tag:**
   ```bash
   git status --short            # confira que só entra o que é da release
   git add -A
   git commit -m "release: vX.Y.Z — <título curto>"
   git tag -a vX.Y.Z -m "vX.Y.Z — <título curto>"
   ```
   Mensagem de commit termina com a linha de co-autoria do agente, se houver.

5. **Zip — sempre:**
   ```bash
   bash _docs/empacotar.sh X.Y.Z
   ```
   Gera `files/unclutter-admin-X.Y.Z.zip` a partir da tag (só o que está commitado em `files/`, dentro da pasta `unclutter-admin/`) e apaga o zip da versão anterior: fica sempre **um** zip em `files/`, à mão para o owner pegar — não é histórico. ⚠️ O nome do zip leva a versão, mas a pasta interna não: sem a pasta `unclutter-admin/` o WordPress instalaria cada versão como um plugin novo. O script recusa se a tag não existir ou se a versão dentro dela não bater. Depois, `python3 _docs/docs-check.py` de novo: a seção 8 fica toda ✅.

6. **Publicar no GitHub** — o ok do owner para versionar inclui este passo; se ele disser "sem push", pare no 5:
   ```bash
   git push origin main
   git push origin vX.Y.Z
   gh release create vX.Y.Z files/unclutter-admin-X.Y.Z.zip --title "vX.Y.Z — <short title in English>" --notes-file <notes.md>
   ```
   ⚠️ **No GitHub, tudo em inglês:** título e notas da Release são a entrada do CHANGELOG **traduzida** (mesmas seções: Added / Changed / Fixed), escrita num arquivo temporário do scratchpad e passada com `--notes-file`. O commit e a tag continuam com o título em português.
   ⚠️ O repositório é **público**: tudo o que está commitado vai junto (`_docs/`, `_dev/`), não só o plugin. Antes do push, confira que nada da release tem dado de cliente, senha real ou endereço de site de produção que não deva aparecer. Push recusado (o remoto andou) → `git pull --rebase origin main` e de novo; nunca `--force` na `main` nem em tag.

7. **Edição WordPress.org** (quando o plugin estiver no diretório ou for submetido): `bash _docs/empacotar-wporg.sh X.Y.Z` gera `files/unclutter-admin-wporg-X.Y.Z.zip` — sem Snippets e sem o legacy guard, com `readme.txt` (`_docs/wporg/readme.txt`: atualize `Tested up to` e o changelog). Antes, Plugin Check sem erro: `start.sh --wporg` (launch `wpat-playground-wporg`). Depois de aprovado, o diretório se atualiza por SVN, não por upload.

8. **Relatório:** versão, commit, tag, caminho e tamanho do zip, link da Release no GitHub (e o zip da edição WordPress.org, se gerado).

## Regras

- ⚠️ Nunca mover nem recriar uma tag de release: correção depois do commit vira nova versão (patch). Depois do push isso vale em dobro: quem baixou a Release teria outro código com o mesmo número.
- O zip (`files/*.zip`) está no `.gitignore` e fica fora do Playground; zip de versão antiga se refaz com `bash _docs/empacotar.sh <versão>` (substitui o atual).
- `versions/` é legado (snapshots de antes do git) — não criar mais.

## Major version (X.0.0)

Ao ir para uma major (ex.: 1.9.9 → 2.0.0), proponha antes:

> Estamos indo para uma major version (X.0.0). Recomendo uma revisão completa antes de fechar: CONTEXTO, STATUS, SCRIPTS-LOGIC e REGRAS_CONDUTA, e rodar o fiscal. Quer que eu faça?

Se o owner concordar, faça a revisão ANTES de commitar a release.
