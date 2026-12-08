# Menu Editor — relatório de bugs (teste de uso real, 08/12/2026)

Versão testada: **0.9.2** (commit `2e207ea`).

> **Resolvido na Sessão 26:** B1–B9 corrigidos e verificados no Playground com WooCommerce. B2 seguiu a opção B (auto-save sem reload), escolhida pelo owner. Pendências que sobraram estão no `STATUS.md`.

Ambiente:
- Cópia local do site Contei (WordPress, WooCommerce com HPOS, plugin próprio "Pedidos" com badge, Contact Form 7, MC4WP, WP Mail Logging, Loco Translate).
- O Menu Editor foi usado pela interface, como o dono usaria.
- Produção (`contei.raissamarques.com`) foi só **observada**, sem salvar nada.

Relatos do dono durante o teste:
- "um bug que eu sei que ele sempre dá é ao criar um item novo, às vezes ele fecha o modal" (B1, confirmado e com causa achada).
- "o salvamento automático não ficou tão bom quanto imaginei usando o menu editor" (B2).

Severidade:
- **Alta**: perde trabalho do usuário ou deixa o menu errado.
- **Média**: o comportamento engana.
- **Baixa**: acabamento.

---

## B1 — Modal "Novo Link", "Novo Grupo" ou "Editar Item" fecha sozinho (Alta)

Há duas causas, e as duas foram reproduzidas.

**Causa 1: o seletor de ícone fecha todos os modais.**
- `selectIcon()` (`files/assets/js/admin.js:1484-1494`) termina com `this.closeAllModals()`.
- `closeAllModals()` (`admin.js:1123`) faz `$('.menu-editor-modal').fadeOut()`, ou seja, fecha todos os modais.
- O "×" e o "Cancelar" do seletor também chamam `closeAllModals` (`admin.js:668`), e o clique no overlay também (`admin.js:672`).
- Resultado: escolher, cancelar ou fechar o ícone fecha também o modal de baixo.

Reprodução:
1. Clicar em Novo Link e digitar um título.
2. Clicar no ícone e escolher qualquer ícone.
3. O modal "Novo Link" some. O texto digitado fica no DOM, mas o usuário precisa reabrir o modal.
4. O mesmo acontece em "Novo Grupo" e "Editar Item".

**Causa 2: o auto-save recarrega a página com o modal aberto.**
- Qualquer alteração (arrastar, ocultar, A-Z…) agenda um save em 2 s (`autoSaveDelay`, `admin.js:503`, `scheduleAutoSave` em `:711`).
- Depois do save vem um `location.reload(true)` 600 ms mais tarde (`saveMenu`, `admin.js:1629-1665`).
- O reload só é adiado se houver outro save na fila. Modal aberto não conta.

Reprodução:
1. Ligar o "A-Z" de um grupo.
2. Abrir "Novo Link" logo em seguida e começar a digitar.
3. Cerca de 2,6 s depois a página recarrega e o texto se perde.

Correção sugerida:
- Os modais precisam ter pilha: o seletor de ícone fecha só a si mesmo (`closeModal(id)`).
- `closeAllModals` fica só para Esc ou "fechar tudo".
- O auto-save nunca recarrega com um modal aberto ou um campo em edição (ver B2).

## B2 — Auto-save com reload da página inteira a cada mudança (Alta, UX)

- Cada alteração vira um save e depois um `location.reload(true)`.
- Efeitos observados:
  - A rolagem volta ao topo depois de cada arraste. A lista tem mais de 20 itens, então o usuário perde o lugar.
  - O status "Salvo" fica na tela no máximo 600 ms. Na prática o usuário vê "Aguardando…", depois "Salvando…", e a página pisca.
  - Modais e edições em andamento se perdem (B1).
  - Não existe "desfazer". Um arraste errado já está salvo e aplicado 2,6 s depois.
- O comentário em `admin.js:1623-1628` justifica o reload: o sidebar é server-side.

Direção sugerida (decidir com o dono antes de implementar):
- **Opção A, botão "Salvar alterações" explícito:**
  - indicador de "alterações não salvas";
  - aviso `beforeunload`;
  - "Descartar";
  - um reload só, depois de salvar.
- **Opção B, auto-save sem reload:**
  - salva em silêncio, sem `location.reload`;
  - o sidebar é atualizado no próprio DOM (já existe `admin-menu-groups.js` para os headers), ou aparece um aviso discreto "Recarregue para ver no menu lateral";
  - em ambos os casos, nunca recarregar sozinho.

## B3 — Renomear um item apaga o badge de contagem (Alta)

- No modo flat, "Pedidos" (badge 27) foi renomeado para "Pedidos Loja". O sidebar ficou "Pedidos Loja" **sem o 27**.
- O mesmo vale para Plugins (badge de updates), Comentários e WooCommerce.
- Causa:
  - `rename_menu_items()` (`includes/modules/class-menu-editor.php:596-621`) troca `$menu[$key][0]` inteiro, e o badge é HTML dentro do título.
  - `clean_title()` (`:217-225`) também perde a contagem quando o badge tem span aninhado: `<span class="awaiting-mod count-27"><span class="processing-count">27</span></span>`. O regex `awaiting-mod[^"]*"[^>]*>([0-9]+)<\/span>` não casa com o aninhado, e é o formato do WooCommerce e do core em Comentários e Plugins (`update-plugins`, que nem é `awaiting-mod`).
- Correção: ao renomear, preservar os `<span>` de badge do título original (anexar o HTML do badge ao novo título). Corrigir a extração em `clean_title` para spans aninhados e também `update-plugins`.

## B4 — Custom link para uma página que já está no menu move o item original para o fim (Alta)

Reprodução, no modo flat com WooCommerce ativo:
1. Novo Link "Link Teste", com destino Mídia (`upload.php`).
2. No sidebar, **o item nativo "Mídia" vai para o fim do menu**, logo antes do link.
3. O link ganha o submenu da Mídia ("Library", "Adicionar arquivo de mídia") no flyout.

Causa provável:
- O custom item entra em `$menu` com `$menu[2] = 'upload.php'` (`add_custom_items`, `:458-487`), o mesmo slug do nativo.
- `apply_flat_order` distingue os dois pelo `$menu[5]` (`get_menu_item_ref`, `:294`), mas o WooCommerce liga `custom_menu_order`.
- Aí o core reordena por slug (`wp-admin/includes/menu.php`: `array_flip($menu_order)` + `sort_menu`). Os dois `upload.php` ficam com a mesma chave, a do último, e o nativo cai para o fim.
- O submenu herdado vem de `$submenu['upload.php']`.

Correção: dar ao custom item um slug único em `$menu[2]`, por exemplo uma página oculta com redirect, igual ao `wpat-ext-…` dos links externos, ou a URL com um parâmetro marcador. Nunca o mesmo slug de um item existente.

## B5 — Renomear, ocultar ou trocar o ícone de um custom item não aparece no sidebar (Alta, já no STATUS)

- Confirmado: o editor mostra "Link Renomeado" com ⭐, mas o sidebar continua "Link Teste" com o ícone de link.
- O que foi salvo: `renamed_items["custom_…"]` e `icon_changes["custom_…"]`.
- Causa:
  - `apply_customizations` (`:248-266`) roda hide, depois rename, depois ícone, e só então `add_custom_items`.
  - `hide_menu_items`, `rename_menu_items` e `change_icons` (`:564-634`) casam por `$menu[2]` (slug), e as chaves são o id `custom_…`.
- Correção (uma das duas):
  - aplicar rename, ícone e hide do custom item direto em `custom_items[]` ao salvar (o editor já tem o objeto);
  - ou rodar `add_custom_items` antes e casar pelo ref (`get_menu_item_ref`).

## B6 — Com WooCommerce, a ordem do editor não é a do sidebar, também no modo flat (Média, parte já no STATUS)

- Antes de qualquer customização o editor lista Comentários, **Produtos**, Contato, Pedidos, WooCommerce…, mas o sidebar mostra WooCommerce e **Produtos** logo depois.
- Arrastar Produtos no editor não muda nada no sidebar.
- Causa: o filtro `menu_order` do WooCommerce roda depois de `apply_flat_order` e de `apply_group_structure`.
- O STATUS só cita o modo Smart. Acontece nos dois.
- Correção:
  - reaplicar a ordem num `menu_order` com prioridade maior que a do WooCommerce (e `custom_menu_order` = true);
  - ou remover o callback do WooCommerce quando houver ordem salva.

## B7 — Smart: itens sem grupo ficam sob o header do último grupo (Média, já no STATUS)

- Em produção: o "Pedidos" (badge 22), menu próprio do plugin Contei Pedidos, aparece no fim, debaixo de "CONFIGURAÇÕES", e não recolhe com o grupo.
- No local: Pagamentos e Marketing do WooCommerce ficam no mesmo lugar.
- Classificação automática:
  - `build_smart_rename_options` (`:1260`) não manda para LOJA os menus próprios do WooCommerce (Pagamentos, Marketing) nem plugins de loja (Pedidos). Contato (CF7) vai para PLUGINS.
  - Item novo que surge depois que os grupos foram gerados nunca entra em grupo nenhum.
- Correção:
  - itens não agrupados ganham um header próprio, por exemplo "OUTROS", ou ficam antes do primeiro grupo;
  - a heurística de LOJA passa a incluir os slugs `wc-*`, `woocommerce-*`, `admin.php?page=wc-*` e itens com `edit_shop_orders`.

## B8 — O modo Flat e o modo Smart têm configurações separadas sem avisar (Média, UX)

- Renomes, ocultos e custom links feitos no flat (`wpat_menu_editor`) somem ao ligar o Smart (`wpat_menu_editor_smart`) e voltam ao desligar.
- No teste: "Pedidos Loja", "Lista de avisos" oculta e "Link Teste" desapareceram ao ligar o Smart.
- Pode ser intencional, mas a UI não diz isso. O texto do toggle fala só em "reorganizar em grupos".
- Sugestão: deixar claro na descrição do toggle ("cada modo tem suas próprias personalizações"), ou herdar renomes, ocultos e custom items ao ligar o Smart pela primeira vez.

## B9 — Acabamentos (Baixa)

- O handle de arraste fica numa "caixa" separada, desalinhada da barra do item (screenshot local, modo flat).
- Editar o título sem mexer no ícone grava também `icon_changes[slug]` com o ícone atual. É inofensivo, mas polui a option.
- O editor não mostra os separadores nem o badge atual de cada item ("(2)" é a contagem de submenus, o que confunde com badge).

---

## Produção (somente leitura)

- WP Admin Toolkit 0.9.2, **Smart Renaming ligado**.
- Grupos:
  - SITE: Painel, Lista de avisos, Arquivos, Páginas, Aparência;
  - LOJA: Marketing, Análises, WooCommerce, Produtos;
  - BLOG, oculto;
  - PLUGINS;
  - CONFIGURAÇÕES.
- Ocultos: Pagamentos e Comentários.
- "Pedidos" (plugin novo de 08/12) ficou sem grupo, no fim (B7).
- **Não alterar a configuração de produção** sem OK do dono. Mover "Pedidos" para LOJA é decisão dele.

## Ordem sugerida

1. B1 e B2 (o que o dono sente no dia a dia). Decidir A ou B do B2 com o dono antes de codar.
2. B3, B4 e B5 (menu errado).
3. B6 e B7.
4. B8 e B9.

Cada correção precisa de verificação no Playground (`_dev/playground/README.md`) com WooCommerce ativo e um plugin com badge aninhado.
