---
name: versionamento
description: Use when releasing a new version of the plugin - guides the full versioning process including changelog, documentation updates, and PHP version constants
---

# Regras e Processo de Versionamento

> **SEMPRE** informe ao usuario quando for realizar o versionamento.

## Versionamento Semantico

A partir da versao 0.1.0:

- **Patch (bugfixes):** 0.2.0 -> 0.2.1 -> ... -> 0.2.9
- **Minor (features):** 0.2.9 -> 0.3.0 -> ... -> 0.9.9 -> 1.0.0
- **Major (breaking):** 0.9.9 -> 1.0.0

**IMPORTANTE:** Nao existe X.10.0 - apos X.9.9, pula para (X+1).0.0

## Arquivos Obrigatorios

Todos os arquivos abaixo **DEVEM** ser atualizados em toda release. Nenhum pode ser pulado.

| Arquivo | O que atualizar |
|---------|-----------------|
| `_docs/CHANGELOG.md` | Nova entrada no topo (acima de `[Unreleased]`) |
| `_docs/CONTEXTO.md` | Versao, data e status geral |
| `_docs/MEMORIA.md` | Nova sessao recente |
| `_docs/SCRIPTS-LOGIC.md` | Hooks/funcoes alterados (se aplicavel) |
| `files/wp-admin-toolkit.php` | Header `Version:` e `define('WPAT_VERSION', ...)` |

> Se a versao for apenas bugfix (patch), SCRIPTS-LOGIC.md pode ser pulado se nao houve mudanca em hooks ou fluxos. Todos os demais sao obrigatorios sempre.

## Processo de Versionamento

### 1. Determinar a nova versao

Ler `files/wp-admin-toolkit.php` para saber a versao atual (`WPAT_VERSION`). Aplicar regra de semver para determinar a nova.

### 2. Atualizar `_docs/CHANGELOG.md`

- Renomear o bloco `[Unreleased]` para `[X.X.X] - DD/MM/AAAA`
- Criar novo bloco `[Unreleased]` vazio no topo
- Manter apenas versoes da linha major atual; historico de versoes anteriores permanece no arquivo

### 3. Atualizar `_docs/CONTEXTO.md`

- **Modificar:** versao, data de revisao e status geral (secao "Status Atual")
- **Adicionar:** apenas o que ajuda a responder rapidamente o que e o projeto e em que pe ele esta
- **Excluir:** mover historico detalhado para `_docs/MEMORIA.md` ou `versions/_archive`

> **IMPORTANTE:**
> 1. Antes de excluir conteudo, confirmar com o usuario
> 2. Informar ao usuario o que foi modificado em bullet points
> 3. O CONTEXTO deve continuar curto e operacional. Nao virar changelog nem diario tecnico
> 4. Detalhes de hooks e funcoes devem ir para `_docs/SCRIPTS-LOGIC.md`

### 4. Atualizar versao em `files/wp-admin-toolkit.php`

Dois pontos obrigatorios no mesmo arquivo:

```php
 * Version: X.X.X
```

```php
define('WPAT_VERSION', 'X.X.X');
```

### 5. Atualizar documentacao tecnica (`_docs/`)

- **`_docs/SCRIPTS-LOGIC.md`** - Hooks, acoes AJAX, estrutura de modulos, contratos de opcoes no banco
- **`_docs/MEMORIA.md`** - Sessao recente com descobertas, decisoes e aprendizados

> Se a versao for apenas bugfix (patch), basta adicionar sessao no MEMORIA.md.
> Para minor/major, revisar todos os documentos relevantes.

### 6. Verificacao obrigatoria (ANTES de commitar)

**NAO PULE ESTA ETAPA.** Executar o comando abaixo para garantir que nenhum arquivo ficou com a versao antiga:

```bash
grep -rn "VERSAO_ANTIGA" files/wp-admin-toolkit.php _docs/CONTEXTO.md _docs/CHANGELOG.md
```

Substituir `VERSAO_ANTIGA` pela versao anterior (ex: `0.2.0`). Se qualquer resultado aparecer, corrigir antes de commitar.

Alem disso, verificar manualmente:
- [ ] `_docs/CHANGELOG.md` tem entrada para a versao nova (bloco `[Unreleased]` renomeado)?
- [ ] `files/wp-admin-toolkit.php` tem a versao nova em AMBOS os lugares (header e `define`)?
- [ ] `_docs/CONTEXTO.md` tem a data e versao atualizadas?
- [ ] `_docs/MEMORIA.md` tem sessao recente para esta release?

### 7. Criar snapshot via `versionar.sh` (opcional, para releases empacotadas)

Para releases que serao distribuidas como `.zip` para clientes:

```bash
"./_docs/versionar.sh" X.X.X
```

Isso cria `versions/X.X.X/` com uma copia do codigo em `files/`.

> Use o snapshot apenas ao empacotar o plugin para distribuicao. Para desenvolvimento interno, git e suficiente.

### 8. Criar release via Git (commit + tag)

a. Adicionar todas as alteracoes ao staging:
   ```bash
   git add _docs/CHANGELOG.md _docs/CONTEXTO.md _docs/MEMORIA.md files/wp-admin-toolkit.php
   ```
   Adicionar `_docs/SCRIPTS-LOGIC.md` se foi alterado.

b. Criar commit de release:
   ```bash
   git commit -m "release: vX.X.X — <titulo curto da versao>"
   ```

c. Criar tag da versao:
   ```bash
   git tag vX.X.X
   ```

### 9. Major Version (X.0.0) - Gatilho Especial

Ao bumpar para major version (ex: 0.9.9 -> 1.0.0):

> Detectei que estamos migrando para uma major version (X.0.0).
> Recomendo executarmos uma revisao completa do projeto antes de finalizar.
> Deseja que eu revise CONTEXTO.md, SCRIPTS-LOGIC.md e REGRAS_CONDUTA.md completamente?

Se o usuario concordar, executar revisao ANTES de finalizar.
