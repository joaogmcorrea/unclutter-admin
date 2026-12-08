# Sessão 26 — 08/12/2026 — Menu Editor: bugs do uso real (B1–B9)

> **Resumo:** corrigidos os 9 bugs do relatório de uso real do site Contei (`_docs/arquivo/0.x/plans/2026-12-08-menu-editor-relatorio-bugs.md`). Todos foram reproduzidos antes e confirmados depois no Playground com WooCommerce (`start.sh --woo`).
> - **Decisão do owner (B2):** o auto-save continua, mas **nunca recarrega a página**. O botão "Atualizar menu lateral" aparece depois do primeiro save.
> - ⚠️ Com o WooCommerce, o core reordena `$menu` **depois** do `admin_menu` (`custom_menu_order` + `menu_order` + `sort_menu`, por slug). A ordem só fica travada devolvendo a ordem final nesses dois filtros, com prioridade máxima. Por isso nenhum item do `$menu` pode ter o slug de outro.
> - ⚠️ Badge do core e do WooCommerce é `<span>` aninhado, às vezes com texto de leitor de tela. O fim dele só se acha contando `<span>`/`</span>`.
> - ⚠️ No Playground, entrar por `127.0.0.1:9400` (não `localhost`), senão o AJAX do plugin dá 403.
> - Lançada como v0.9.3 a pedido do owner (repassado pela sessão do Contei, que faz o deploy e reteste). Nada foi subido nem alterado em produção por esta sessão.

## Objetivo

Corrigir os bugs do relatório, na ordem sugerida nele. O relatório veio de um teste de uso real numa cópia local do site Contei (WooCommerce com HPOS), com observação de produção sem salvar.

## Decisões do owner

- **B2 → opção B:** o auto-save continua (sem botão "Salvar"), mas a página não recarrega sozinha. A opção A (botão "Salvar alterações" com "Descartar") foi descartada.
- **"Pedidos" no grupo LOJA em produção** é decisão do owner. Esta sessão não mexeu no site.

## Ambiente de teste

- `bash _dev/playground/start.sh --woo` (launch.json `wpat-playground-woo`): instala o WooCommerce e monta `mu/wpat-test-badges.php`, com dois menus de badge aninhado (`awaiting-mod` + `processing-count`, e `update-plugins` + `plugin-count`).
- ⚠️ Entrar pelo helper em `127.0.0.1:9400`, não `localhost:9400`. O `siteurl` é `127.0.0.1`, então o cookie de `localhost` não vai no AJAX e o editor mostra "Erro ao carregar menu" (403).
- Animações do jQuery (`fadeOut`) não terminam com o painel do navegador em segundo plano (o rAF fica pausado). Um modal que "continua aberto" num teste por script pode ser só isso. Antes de concluir que há bug, conferir de novo com `css('display')`.

## Descobertas (causas confirmadas no Playground, antes das correções)

- **B1:** `selectIcon()` e o "×", o Cancelar e o overlay de qualquer modal chamavam `closeAllModals()`. Como o seletor de ícone abre por cima do "Novo Link", escolher o ícone fechava os dois. A causa 2 (reload do auto-save com o modal aberto) sumiu junto com o reload (B2).
- **B3:** o badge do core e do WooCommerce é aninhado e às vezes traz texto de leitor de tela dentro (`<span class="awaiting-mod count-0"><span class="pending-count">0</span><span class="screen-reader-text">…</span></span>`). O WooCommerce Payments usa `wcpay-menu-badge awaiting-mod`. Além disso, juntar a contagem ao título do editor ("Pedidos (27)") fazia o renomear gravar o número como parte do nome.
- **B4:** com o WooCommerce ligando `custom_menu_order`, o core ordena por slug (`array_flip` + `sort_menu`). Dois itens com `upload.php` ficam com a posição do último, e a Mídia nativa vai para perto do link. Um link para `tools.php` tem o mesmo efeito.
- **B6:** o filtro `menu_order` do WooCommerce roda depois do `admin_menu`, nos dois modos. O core só chama `menu_order` se `custom_menu_order` for true.
- Slug cru de página como destino de custom link (`woocommerce`, `wc-admin&path=…`) passava pelo `esc_url_raw` do save como `http://woocommerce` e virava um link externo quebrado. O editor agora oferece a URL que o WP montaria (`admin.php?page=…` ou `pai.php?page=…`). Dados antigos assim continuam quebrados (dívida no STATUS).
- **B9 (handle em caixa):** o CSS de Menus/Widgets do core (`.menu-item-bar .menu-item-handle`, com borda e padding) é carregado em todo o admin e vencia o nosso `.menu-item-handle` por especificidade.

## Como ficou (o porquê de cada escolha)

- **Modais com pilha simples:** cada modal fecha só a si (`closeModal(id)`), e o Esc fecha o último visível no DOM, que é o seletor de ícone quando ele está aberto. Não precisou de pilha explícita, porque só o seletor abre por cima de outro modal.
- **Auto-save:** um save por vez. Uma mudança durante o save marca `saveAgain`: dois POSTs simultâneos podiam chegar fora de ordem, e o mais velho venceria. O `flushSave()` roda antes de recarregar e antes de trocar o modo Smart, porque depois da troca o save gravaria na option do outro modo. No `pagehide`, um save agendado vai por `sendBeacon`. O `afterSave()` roda dentro do success/error, antes dos `.then()` de quem encadeou, para o flush enxergar o save seguinte.
- **Ordem com WooCommerce:** `sort_like_core()` replica o uksort + `menu_order` do core na captura e nos reordenamentos, para o editor e o "resto no fim" seguirem a ordem real. A ordem final é devolvida em `custom_menu_order`/`menu_order` com `PHP_INT_MAX`. Sem reordenamento salvo, os filtros passam direto.
- **Custom link interno:** o slug é a URL mais `wpat_link=<id>`. Assim nunca colide com um item nativo e não herda submenu. Rename, ícone e ocultar ficam chaveados pelo id e são aplicados em `add_custom_items`. O editor grava título e ícone no próprio custom item, não em `renamed_items`/`icon_changes`.
- **Itens sem grupo (Smart):** grupo virtual `wpat-outros` ("OUTROS"), criado em runtime, que não é salvo na option. O Core o acrescenta ao `wpatMenuGroups` via `get_sidebar_groups()`, só quando há item sem grupo no request.
- **Heurística da LOJA:** vale só para a estrutura gerada do zero. Grupos já salvos (como os de produção) não são reclassificados; o item novo cai em OUTROS.
- **Flat × Smart:** os modos continuam com options separadas. Na primeira ativação do Smart (a option Smart nunca existiu), ele herda do modo plano os renomes, ocultos, ícones, links e "Aplicar Para". A tela agora diz que cada modo guarda as suas personalizações.
- **`icon_changes` limpo:** editar o título sem trocar o ícone não grava mais o ícone atual. Voltar ao nome ou ao ícone original remove a chave.

## Reteste da v0.9.3 (sessão do Contei) → v0.9.4

A 0.9.3 subiu para produção no Contei e os B1–B9 passaram no reteste: os modais em produção, e o que salva numa cópia local. Vieram três acabamentos, todos verificados no Playground `--woo`:

- **N1, modal com rascunho:** "Novo Link" e "Novo Grupo" são limpos **ao abrir** (`resetNewItemForm`/`resetNewGroupForm`), e não ao fechar. Assim um só ponto cobre Cancelar, ×, overlay e Esc. "Editar Item" e "Ocultar" já se preenchem a partir do item.
- **N2, ícone SVG invisível:** `data:image/svg+xml` virou máscara CSS (`mask-image` + `background-color`) em vez de `<img>`. A forma do SVG aparece na cor dos dashicons, qualquer que seja o fill (o WP Mail Logging usa branco). A URL entra por `.css()`, não interpolada no HTML. O helper ganhou o menu "SVG Teste" com fill branco.
- **N3, grupo vazio:** `.menu-group-items:empty` ganhou min-height de 40 px e o texto "Arraste itens para cá" por `::before`. O destaque some sozinho quando o placeholder do sortable entra. Os botões do header do grupo saíram do fluxo (`position: absolute`, visíveis no hover): mesmo invisíveis, tiravam espaço da label, que quebrava em duas linhas em 1024 px.
