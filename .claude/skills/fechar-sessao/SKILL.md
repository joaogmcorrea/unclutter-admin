---
name: fechar-sessao
description: Use quando o owner confirmar o fechamento de uma sessão de trabalho ("fecha a sessão", "encerrar sessão"; sugerida pelas REGRAS_CONDUTA §6 ao fim de trabalho significativo). Registra a sessão em _docs/sessoes/, põe cada fato na sua casa, reescreve o STATUS e roda o fiscal. Nunca executar sem a confirmação dele.
---

# Fechar Sessão — higiene da documentação

## Objetivo

Deixar a documentação no estado em que a PRÓXIMA sessão começa barato: a sessão registrada no seu arquivo com resumo, cada conhecimento na casa da sua natureza, o STATUS dizendo o que falta, o fiscal verde e tudo commitado.

## O que fazer

1. **A sessão é um arquivo** — `_docs/sessoes/S<nnn>-<aaaa-mm-dd>-<slug>.md` (número = o maior em `ls _docs/sessoes/` + 1, conferido NA HORA; se o arquivo da sessão já existe, como rascunho, complete-o). H1 `# Sessão N — dd/mm/aaaa — título` e, logo abaixo, `> **Resumo:**` com 3–8 linhas: o que foi pedido/feito, decisões do owner e armadilhas que ainda valem. Corpo livre, no espírito das sessões anteriores: Objetivo · Descobertas (root causes, armadilhas) · Decisões (com o porquê) · Verificado (como foi testado) · Dicas para próximas sessões. Tire toda tag `⚠️ RASCUNHO` (válido → fica sem a tag; descartado → sai).
   - Não é changelog: nada de "Adicionado/Alterado/Corrigido" nem lista de arquivos tocados — isso está no CHANGELOG e no `git log`.

2. **Cada coisa no seu lugar** (REGRAS §7 — um fato, uma casa):
   - o que aconteceu, o que foi medido, por quê → só na sessão;
   - regra GERAL nova (vale para todo trabalho futuro) → o guia do tema em `_docs/guias/` (criar guia novo só com o aval do owner);
   - estado (release feita? pendência nova? decisão do owner em aberto? limitação conhecida?) → **`_docs/STATUS.md`**, reescrevendo: item resolvido SAI, item novo entra em uma linha; atualize a linha "Atualizado em";
   - regra de negócio ou decisão técnica que mudou → `_docs/CONTEXTO.md`, editado no lugar, sem narrativa de data;
   - arquivo criado ou com papel novo, option/hook/AJAX novo → a linha e o contrato dele no `_docs/SCRIPTS-LOGIC.md` (≤ 400 caracteres por linha; sem data, sem "era/até/removido"; história vira `Sessão N`);
   - mudança visível para quem usa o plugin, ainda sem versão → `[Unreleased]` do `_docs/CHANGELOG.md`;
   - plano concluído → `_docs/arquivo/0.x/plans/` + linha na tabela do `_docs/plans/README.md`.

3. **Fiscal:** `python3 _docs/docs-check.py --regenerar` — reescreve o índice do MEMORIA.md e confere orçamentos, mapa, ponteiros, rascunhos, sessões e versão × tag × zip. **Vermelho não fecha** sem o owner ver e aceitar o que estourou (o fiscal só propõe).

4. **Commit** dos docs: `git add _docs .claude` (e o que mais for da sessão e ainda não estiver commitado) + `git commit -m "docs: fecha a Sessão N — <título>"`. Sem push.

5. **Relatório** ao owner: o que foi registrado e onde e, se houver, "O que não foi feito".

## Limites

- Sugerida ao fim de trabalho significativo — **nunca executada sem confirmação do owner**.
- Higiene não é reescrita: mover não muda o conteúdo da lição; destilar guia só com aval.
- Não confundir com o versionamento (skill `versionamento`): fechar sessão arruma DOCUMENTAÇÃO; release (bump de versão, tag, zip) é outro fluxo. Quando os dois acontecem juntos, feche a sessão primeiro — o commit de release leva os docs já arrumados.
- ⚠️ Nunca apagar conhecimento sem mostrar ao owner exatamente o que sairia — o que sai de um doc vivo vai para `_docs/arquivo/`.
