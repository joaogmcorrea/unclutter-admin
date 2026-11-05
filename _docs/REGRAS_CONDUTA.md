# Regras de Conduta

Estas regras devem ser seguidas estritamente durante o desenvolvimento.

## 1. Confirmação de Solicitações
- **Solicitações Vagas:** Se uma solicitação não for especificada exatamente (ex: "remova a linha do quadrado branco"), **SEMPRE** confirme o que entendeu antes de executar.
- **Solicitações Objetivas:** Caso a solicitação seja especificada objetivamente (ex: "desative o border-bottom da classe .X"), pode prosseguir sem confirmação.

## 2. Relatório Final
- Ao final de cada trabalho, informe o que foi feito.
- Caso haja itens solicitados que não foram concluídos, liste-os em uma seção "O que não foi feito".
  - **Atenção:** Se não houver pendências de itens solicitados, **não** exiba a seção "O que não foi feito".

## 3. Versionamento Automático
- **Tarefa Completa:** Caso ao final da tarefa você tenha executado todos os pontos pedidos sem exceção, pergunte se pode executar o workflow `_workflows/versione.md`.
- **Tarefa Incompleta:** Caso tenha ficado algum ponto sem fazer, **não** execute o versionamento.
- **Exceção para Documentação:** Em caso de tarefas de edição/adição de workflows ou documentos .MD, **não** execute o versionamento.

## 4. Auto-Save de Conhecimento em MEMORIA.md
- **Durante a sessão:** Sempre que identificar uma descoberta, decisão, padrão ou aprendizado relevante para o projeto, registre **imediatamente** em `_docs/MEMORIA.md` — sem esperar o fim da sessão.
- **Critério de relevância:** Algo vale ser salvo se evitaria um erro futuro, documenta uma decisão não óbvia, ou captura um comportamento inesperado do sistema.
- **Marcação obrigatória:** Todo conhecimento salvo durante a sessão (antes do encerramento) deve ser marcado com a tag `⚠️ RASCUNHO — revisar ao final da sessão ou no início da próxima` logo abaixo do título da seção.
- **Revisão obrigatória:** No início de cada nova sessão (ou ao usar o workflow `/contexto`), revise os itens marcados como `RASCUNHO`:
  - Se o conhecimento ainda é válido: remova a tag e mantenha o conteúdo.
  - Se foi um teste ou experimento descartado: remova o bloco inteiro.
- **Não acumular rascunhos:** Ao encerrar formalmente uma sessão, tente limpar todas as tags `⚠️ RASCUNHO` antes de sair.

## 5. Separação MEMORIA × CHANGELOG (não duplicar conteúdo)
- **`_docs/MEMORIA.md` = Cérebro Secundário** — registra DESCOBERTAS, DECISÕES (com a razão por trás), PADRÕES e DICAS. Foco em conhecimento generalizável e contexto pra futuras sessões.
- **`_docs/CHANGELOG.md` = Histórico de Releases** — registra arquivos modificados, listas de `Adicionado/Alterado/Removido/Corrigido`, versões e datas.
- **PROIBIDO em `_docs/MEMORIA.md`:**
  - ❌ Seção "Arquivos Modificados/Criados/Deletados/Restaurados" listando o que foi tocado na release
  - ❌ Bullets em formato de release notes (`### Adicionado`, `### Alterado`, `### Removido`, `### Corrigido`)
  - ❌ Resumo do "que foi feito nessa release" duplicando conteúdo do CHANGELOG
  - ❌ Sumário por feature do que entrou na versão
- **PERMITIDO (e encorajado) em `_docs/MEMORIA.md`:**
  - ✅ "Decidimos X em vez de Y porque Z" (rationale com razão explícita)
  - ✅ "Root cause do bug era A; sintoma B mascarava porque C" (knowledge)
  - ✅ "Padrão: sempre que precisar Y, use X" (pattern generalizável)
  - ✅ "Cuidado com Z em futuras sessões; armadilha específica" (tip)
- **Teste antes de salvar na MEMORIA:** pergunte "isto é conhecimento generalizável pra próxima sessão, ou registro do que mudou nessa release?". Se for o segundo, vai pro CHANGELOG.
