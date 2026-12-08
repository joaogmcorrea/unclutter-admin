# Sessão 30 — 08/12/2026 — "Todos" nas configurações por função e ícones alinhados

> **Resumo:** o owner pediu (a partir da sessão do Contei) polimento de UI — ícones de botão abaixo do texto no Menu Editor e em Imagens — e a opção "Todos" em toda configuração por tipo de usuário. Decisão: "Todos" = todo mundo, **inclusive funções criadas depois**; configurações já salvas continuam valendo como estão. Saiu a v1.3.0 (local; push e Release dependem do ok do owner). Armadilha que vale: o core dá `line-height: 1.9` ao `.dashicons` dentro de `.button`.

## Ícone abaixo do texto

- **Causa:** `buttons.css` do core tem `.wp-core-ui .button .dashicons { line-height: 1.9 }`, pensado para ícone de 20px com `vertical-align: top`. Com o ícone em 16px a caixa tem 16px, mas o glifo é desenhado no meio de uma linha de ~30px e "afunda" ~7px. O `inline-flex` + `align-items: center` que os botões já tinham centraliza a caixa, não o glifo — por isso parecia não funcionar.
- **Correção:** uma regra única no `admin.css` (topo, "BOTÕES COM ÍCONE"): `line-height: 1` no dashicon (e no `::before`) e `inline-flex` + `gap` em `.button:has(> .dashicons):not([hidden])` dentro de `.wpat-wrap` e dos modais do Menu Editor. O `:not([hidden])` impede o `display` de vencer o `[hidden]` usado pelo JS.
- **Medição:** script que compara o centro do glifo com o centro do texto (ou do botão, quando só ícone) em todas as 7 abas: com o `line-height` antigo forçado, 7,2px de desvio em Menu Editor, Imagens e Snippets ("Adicionar" também tinha o problema); com a regra, nenhum acima de 1,5px. Inputs ao lado de botões: nada desalinhado.

## "Todos" — onde e como cada contrato guarda

- **Menu Editor, ocultar item/grupo:** o contrato já existia (`[]` = oculto para todos, inclusive roles futuras); faltava o checkbox. `#hide_roles_all` fica fora do `#hide-roles-list` para não entrar na contagem do `readHideRolesModal`.
- **Menu Editor, "Aplicar Para":** `apply_to_roles = []` já era "todos". "Todos" grava `[]`; uma lista antiga com todas as roles de hoje aparece como "Todos" e vira `[]` no próximo save.
- **Admin bar:** aqui `[]` significa **ninguém** (o `remove_admin_bar_items` sai cedo) — não dava para reaproveitar. Flag nova `admin_bar_roles_all` (vem do `select_all_roles`, que antes nem era enviado). Inclui visitantes.
- **Admin Notices:** `[]` já era "todas"; "Todos" grava `[]` e o servidor continua recusando lista vazia **sem** "Todos" (mostraria o oposto do que grava).
- **2FA, funções obrigatórias:** `[]` = ninguém, então flag `required_all` + `required_all_since` (prazo de quem não tinha função obrigatória; o `requirement_since` usa o menor entre as datas). As estatísticas contam pendentes sem filtro de role. A tela avisa que inclui clientes e assinantes.
- **Fora:** "Restringir Acesso → Ocultar para User Roles". "Todos" ocultaria o plugin de quem salva — o servidor recusa (trava de auto-bloqueio); "Mostrar apenas para o usuário logado" já cobre "todo mundo menos eu".
- **Sincronia do checkbox:** desmarcar um tipo desmarca "Todos"; marcar o último marca "Todos" (`bindAllRolesSync` no `admin.js`; equivalente no `two-factor.js`). Roda antes do save porque o auto-save tem debounce.
