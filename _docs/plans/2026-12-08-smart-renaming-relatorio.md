# Smart Renaming — relatório de testes (08/12/2026, v1.0.0)

Testado no Playground com WooCommerce (`start.sh --woo`), usuários `admin` e `editor1`. Para simular plugins instalados depois de ligar o Smart, um snippet registrou o menu "Formulários" (`manage_options`), o menu "Pedidos Plugin" (`edit_shop_orders`) e o tipo de conteúdo "Portfólio". Foram testados nas larguras 1280 px, 900 px (auto-fold) e 375 px (celular).

## O que funciona

- **Liga/desliga:** ligar → desligar → ligar devolve o menu original no modo plano e reaproveita a estrutura salva ao religar.
- **Restaurar e religar** gera a estrutura do zero. O item com capability de loja (`edit_shop_orders`) entra na LOJA.
- **Ocultar grupo por função** (BLOG para Editor): some só para o editor; o admin continua vendo.
- **"Aplicar Para" = Administrador:** o editor vê o menu padrão do WordPress, sem grupos.
- **Recolher grupo:** fica salvo por navegador (`localStorage wpat_collapsed_groups`).
- **Celular:** o menu abre por cima da página e os cabeçalhos aparecem inteiros.
- **Editor:** mostra os mesmos grupos e itens do menu lateral.
- **Ordem A-Z por grupo** (botão): ordena e salva sozinho.
- **`debug.log`:** só um aviso do próprio WooCommerce (tradução carregada cedo). Não há indício de que venha do plugin.

## Bugs

| # | Gravidade | O que acontece | Onde |
|---|---|---|---|
| SR1 | alta | **Com o menu minimizado (`body.folded`), os grupos recolhidos ficam inacessíveis.** O CSS esconde os cabeçalhos no modo minimizado, mas os itens recolhidos continuam com `display:none !important`, e não sobra onde clicar para abri-los. | `admin-menu-groups.css` (`body.folded … .menu-group-header`, `.menu-group-item.collapsed`) |
| SR2 | média | **Entre 783 e 960 px (`auto-fold`), os cabeçalhos aparecem cortados** na barra de 36 px ("LOJ", seta por cima do conteúdo). O CSS só trata `body.folded`, não o auto-fold, que o WordPress aplica por media query. | `admin-menu-groups.css` |
| SR3 | média | **A página atual fica escondida quando o grupo dela está recolhido.** Exemplo: com a LOJA recolhida, abrir Produtos não mostra nada no menu que indique onde se está. | `admin-menu-groups.js` (não abre o grupo do item `current` / `wp-has-current-submenu`) |
| SR4 | média | **Os renomes de submenu do WooCommerce nunca se aplicam.** Clientes, Cupons, Relatórios, Configurações, Pedidos e Marketing (`woocommerce-marketing`) são submenus. Eles são gravados em `renamed_items` sem o prefixo `pai::`, e `rename_menu_items` só procura um slug desses no 1º nível. Os mesmos slugs entram em `groups[loja].items` e nunca resolvem (lixo na option até o primeiro save do editor). Além disso, "Pagamentos" não casa com o slug atual do Woo (`admin.php?page=wc-settings&tab=checkout&from=PAYMENTS_MENU_ITEM`) e fica "Payments". | `$smart_rename_structure['loja']`, `build_smart_rename_options()` |
| SR5 | baixa | **A ordem A-Z do editor e a do menu lateral divergem quando há acento.** O editor põe Páginas antes de Painel (`localeCompare`); o menu lateral põe Painel antes de Páginas (`strcasecmp` compara bytes, e "á" vem depois de "i"). | `apply_group_structure()` (usort) × `admin.js` |
| SR6 | baixa | **O CONTEXTO diz "A-Z por grupo", mas o Smart gera os grupos sem `sort_alpha`:** a ordem é a da lista fixa (SITE fica Painel, Aparência, Arquivos, Páginas). Falta decidir entre ligar por padrão e corrigir o doc. | `build_smart_rename_options()`, `CONTEXTO.md` |

## Melhorias

| # | O que | Por quê |
|---|---|---|
| M1 | **Tipos de conteúdo (CPT) de plugin ou tema no grupo SITE**, não em PLUGINS. | Hoje "Portfólio" vai para PLUGINS, mas é conteúdo do site, como Páginas. |
| M2 | **`profile.php` → "Perfil" em CONFIGURAÇÕES.** | Para quem não lista usuários (Editor, Autor), "Profile" é item de 1º nível e cai em OUTROS. O snapshot é do admin, que não tem esse item. |
| M3 | **Classificar na hora os itens novos** (plugin instalado ou WooCommerce ativado depois de ligar o Smart), com as mesmas regras: capability de loja → LOJA, CPT → SITE, resto → PLUGINS. | Hoje eles vão para OUTROS. A saída é arrastar um por um ou Restaurar, que apaga as personalizações. |
| M4 | **Painel (Dashboard) no topo.** | Hoje o Painel vira o 3º item do SITE, depois de LOJA e BLOG: a tela inicial do admin fica no meio do menu. Opções: grupo SITE primeiro, ou Painel fixo acima dos grupos. **Decisão do owner.** |
| M5 | **Cabeçalho de grupo acessível por teclado.** | É um `<li>` com clique, sem `tabindex`, `role="button"` nem `aria-expanded`: não dá para recolher pelo teclado e o leitor de tela não anuncia o estado. |
| M6 | **"Pedidos" de plugins com `manage_options` reconhecido como loja** (caso do Contei). | A heurística por capability não pega esses itens. Uma regra opcional por slug ou título (`order`, `pedido`) resolveria, com risco de falso positivo. **Decisão do owner.** |
| M7 | **Limpar a lista fixa da LOJA.** | Tirar o renome "WooCommerce"→"WooCommerce" e a segunda entrada "Marketing", e trocar `wc-admin&path=/payments/overview` pelo slug atual de Pagamentos. |
| M8 | **Cabeçalho com 44 px de altura no celular.** | Hoje tem 32 px, abaixo do mínimo recomendado para toque. |

## Ordem sugerida

1. **SR1, SR2 e SR3:** o menu lateral, que todo usuário vê. São três correções pequenas em CSS e JS.
2. **SR4, junto com M7:** os renomes da LOJA.
3. **SR5 e SR6:** a ordem A-Z, depois da decisão do owner sobre o padrão.
4. **M1, M2 e M3:** a classificação dos itens.
5. **M5 e M8:** acessibilidade.
6. **M4 e M6:** dependem de decisão do owner.
