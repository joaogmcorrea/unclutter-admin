# Regras de Conduta

Estas regras devem ser seguidas estritamente durante o desenvolvimento.

## 1. Confirmação de Solicitações
- **Solicitações vagas:** se o pedido não for exato (ex.: "remova a linha do quadrado branco"), **sempre** confirme o que entendeu antes de executar.
- **Solicitações objetivas:** se for objetivo (ex.: "desative o border-bottom da classe .X"), pode prosseguir sem confirmar.

## 2. Relatório Final
- Ao final de cada trabalho, informe o que foi feito.
- Se algum item pedido não foi concluído, liste-o numa seção "O que não foi feito". Sem pendências, **não** exiba essa seção.

## 3. Versionamento
- **Tarefa completa:** se todos os pontos pedidos foram feitos, pergunte se pode versionar com a skill `versionamento` (commit de release + tag `vX.Y.Z` + zips `files/unclutter-admin-X.Y.Z.zip` e `files/unclutter-admin-wporg-X.Y.Z.zip` + push e Release no GitHub).
- **Tarefa incompleta:** não versione.
- **Só documentação** (docs, skills, workflows): não versione — faça um commit comum (`docs: …`).

## 4. Git
- Commits locais fazem parte do trabalho; **push** só quando o owner pedir. O ok para versionar (§3) inclui o push da release e a Release no GitHub (`origin` = https://github.com/joaogmcorrea/unclutter-admin.git, **público**).
- Mensagens: `release: vX.Y.Z — título` nas releases; `docs:`, `fix:`, `feat:`, `chore:` nas demais.
- **Textos no GitHub sempre em inglês:** descrição do repositório, `README.md`, título e notas das Releases. Os docs em `_docs/` continuam em português.
- Nunca mover nem reescrever uma tag de release publicada; correção vira nova versão.
- Ficam fora do git o zip (`files/*.zip`, um só, sobrescrito a cada release) e `versions/` (legado); o zip se reproduz a partir da tag (`bash _docs/empacotar.sh X.Y.Z`).

## 5. Guias Normativos e Ambiente de Teste
- Antes de codar num tema que tenha guia em `_docs/guias/`, leia o guia. Os guias separam **invariantes ⚠️** (não negociáveis, com o porquê) de **prática recomendada** (adapte com julgamento). Conflito entre pedido e invariante → perguntar ao owner. Aprendizado geral novo entra no guia do tema, além da sessão.
- Testar num WordPress real: `_dev/playground/` (README da pasta). Nunca digitar a senha de teste em comandos — o helper a entrega pela ação `testpass`.
- **Ao escrever ou editar skills/guias/docs:** seja direto no O QUE e no PORQUÊ, sem fechar o COMO além do necessário — diretrizes excessivamente detalhadas degradam o resultado de modelos mais capazes. Invariante ganha destaque e justificativa; o resto fica como orientação.

## 6. Sessões — um arquivo por sessão
- **Onde:** `_docs/sessoes/S<nnn>-<aaaa-mm-dd>-<slug>.md`. Número = o maior em `ls _docs/sessoes/` + 1, conferido **na hora de criar**. H1 `# Sessão N — dd/mm/aaaa — título`; logo abaixo, `> **Resumo:**` com 3–8 linhas (decisões do owner e armadilhas que ainda valem). O `_docs/MEMORIA.md` é o **índice**, gerado por `python3 _docs/docs-check.py --regenerar` — não se edita à mão.
- **Durante a sessão:** descoberta, decisão, padrão ou aprendizado relevante vai **imediatamente** para o arquivo da sessão. Critério: vale salvar o que evitaria um erro futuro, documenta uma decisão não óbvia ou captura um comportamento inesperado do sistema.
- **Marcação:** enquanto a sessão não fecha, o resumo pode ser a linha `> ⚠️ RASCUNHO — revisar ao final da sessão ou no início da próxima`. No início de cada sessão (ou no `/contexto`), procure essa tag: conhecimento válido → tire a tag; experimento descartado → tire o bloco. Ao fechar a sessão, nenhuma tag fica.
- **Não é changelog:** a sessão guarda o porquê (decisões com razão, root causes, armadilhas); listas de "Adicionado/Alterado/Corrigido" e de arquivos tocados vão para o CHANGELOG e para o git.
- **Fechamento:** ao concluir um trabalho significativo (feature, release, reorganização — não um ajuste pontual), **sugira** fechar a sessão com a skill `/fechar-sessao`. **Nunca execute a skill sem a confirmação do owner.**

## 7. Onde Cada Fato Mora — um fato, uma casa

| Fato | Casa única | Fora dela |
|---|---|---|
| O que o produto é; regra de negócio **vigente** | `_docs/CONTEXTO.md` (editado no lugar, sem narrativa de data) | — |
| Estado: última release, pendente, dívida, decisão do owner em aberto | `_docs/STATUS.md` (reescrito; item resolvido sai) | — |
| O que um arquivo faz **hoje**, contratos (options, hooks, AJAX) e o ⚠️ que mais morde | `_docs/SCRIPTS-LOGIC.md` — 1 linha por arquivo, ≤ 400 caracteres, sem data nem "era/até" | comentário no próprio arquivo |
| O que aconteceu, o que foi medido, o que o owner decidiu, o que deu errado | `_docs/sessoes/` | ponteiro `Sessão N` |
| Regra geral que todo trabalho novo respeita | `_docs/guias/` | ponteiro `§N` |
| O que mudou na versão, para quem usa | `_docs/CHANGELOG.md` (~1 KB por versão) | ponteiro `vX.Y.Z` |
| Código de cada versão | tag git `vX.Y.Z` (zip da última em `files/`) | — |
| Como rodar o ambiente de teste | `_dev/playground/README.md` | 1 linha no mapa |
| Plano de execução de uma frente | `_docs/plans/` → `_docs/arquivo/<era>/plans/` ao concluir | — |

- **Teste rápido:** data num doc que não é sessão nem CHANGELOG é história na casa errada.
- **Nada se apaga:** o que sai de um doc vivo vai para `_docs/arquivo/` — e o owner vê antes o que sairia.
- **O fiscal** (`python3 _docs/docs-check.py`) confere orçamentos em bytes, história no mapa, ponteiros mortos e rascunhos; roda no `/fechar-sessao` e no `versionamento`, e propõe — quem decide é o owner.
