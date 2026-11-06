# Sessão 25 — 06/11/2026 — Bug: grupo BLOG oculto ainda aparecia no sidebar com itens de outro grupo

> **Resumo:** Com o Smart Renaming ligado e o grupo BLOG oculto, o sidebar mostrava o header BLOG com Páginas e Aparência (que o editor punha em SITE). Corrigido na v0.9.2.
> Causa: o `admin-menu-groups.js` recebia todos os grupos, inclusive os ocultos, e achava os itens pelo href; `edit.php` (Posts, fora do sidebar) casava com Páginas pelo arquivo base e o header ia parar no meio do SITE.
> Decisão: o PHP marca cada item agrupado com a classe `wpat-group-<id>` em `$menu[4]` e o JS só usa essa classe — nada de casar pelo href. De quebra, quem está fora do "Aplicar Para" não vê mais headers sobre o menu nativo.
> Fora do escopo, no STATUS: o WooCommerce reordena Produtos para logo depois de WooCommerce (filtro `menu_order`), o que pode pôr Produtos no grupo errado.

## Objetivo
Com o Smart Renaming ligado e o grupo BLOG oculto, o sidebar mostrava o header BLOG com Páginas e Aparência embaixo, enquanto o editor os mostrava em SITE.

## Descobertas
- **Causa:** o PHP (`apply_group_structure`) já tirava o grupo oculto do `$menu`, mas o Core mandava TODOS os grupos para o `admin-menu-groups.js`, que achava os itens de cada grupo pelo href. Posts (`edit.php`) não estava no sidebar, e a regra "mesmo arquivo base" casou `edit.php` com Páginas (`edit.php?post_type=page`). Como o BLOG vem antes do SITE, ele "reivindicou" Páginas e pôs o header antes dela, e a Aparência (que vem depois no DOM, mas é do SITE) ficou visualmente sob o BLOG. Recolher o BLOG escondia só Páginas.
- O mesmo roubo acontecia com um item oculto individualmente (Posts oculto → Páginas ia para o BLOG) e, para quem estava fora do "Aplicar Para", o JS punha headers sobre o menu nativo não agrupado (dívida antiga do STATUS).
- Reproduzido no Playground antes da correção: `## SITE Dashboard, Media / ## BLOG Pages[blog], Appearance[site]`.

## Decisões
- **O PHP marca, o JS não adivinha:** cada item colocado num grupo ganha a classe `wpat-group-<id>` em `$menu[4]` (o WordPress a escreve no `class` do `<li>`); o JS pega os itens do grupo por essa classe. Assim o sidebar segue exatamente o que o PHP montou: grupo oculto, usuário fora do "Aplicar Para" ou modo flat → nenhum item marcado → nenhum header. A busca por href (`findMenuItemBySlug`, com 4 regras de casamento) saiu inteira.
- Nome da classe com `sanitize_html_class` no PHP e o mesmo filtro no JS (`groupClass()`); os ids já vêm de `sanitize_key`.

## Verificado (Playground)
1. BLOG oculto → sem header BLOG; SITE com Dashboard, Media, Pages, Appearance; recolher o SITE esconde os quatro.
2. BLOG visível com Posts oculto individualmente + SITE em A-Z + custom link (para `edit.php`) em PLUGINS → BLOG só com Comments, Pages no SITE, header do SITE antes de Appearance (primeiro em A-Z), custom link no PLUGINS.
3. `apply_to_roles = [editor]` com o admin logado → menu nativo, sem headers.

## Observado, fora do escopo
- No print do owner, o LOJA do sidebar mostra WooCommerce antes de Produtos, ao contrário do editor: o WooCommerce reordena o menu pelo filtro `menu_order` (põe Produtos logo depois de WooCommerce), que roda depois do nosso `admin_menu`. Se os dois estiverem em grupos diferentes, Produtos fica no meio do grupo errado.

## Dicas para próximas sessões
- Montar um cenário do Menu Editor sem clicar: na aba Menu Editor, `fetch` no `wpatAdmin.ajaxUrl` com `wpatAdmin.nonce` — `wpat_toggle_smart_rename` (`enabled=true`) e `wpat_save_menu` (`menu_data` = JSON com `groups`, `hidden_items`, `custom_items`, `apply_to_roles`). Conferir o sidebar listando `#adminmenu > li` com `data-group` e `.menu-group-header`.
