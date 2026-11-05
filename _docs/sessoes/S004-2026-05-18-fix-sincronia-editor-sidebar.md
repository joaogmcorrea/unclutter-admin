# Sessão 4 — 18/05/2026 — Fix: editor vs sidebar fora de sincronia — separators phantom, capability ignorada, match fuzzy, CSS-hidden items

> **Resumo:** Fix de itens do editor fora de sincronia com a sidebar real (validado em produção, integrado na v0.4.0). Causas: separators nativos do WP (slug preenchido) capturados como itens fantasma, `capture_menu` ignorando `current_user_can`, match fuzzy por `strpos` gerando falsos positivos, e plugins (Elementor) escondendo itens via CSS inline.
> Decisões: PHP resolve tudo exceto CSS-hidden; JS filtra via `getDomHiddenSlugs()` (getComputedStyle); auto-cura no save. Botão "Separador" segue decorativo.

✅ Validada em produção — integrada em v0.4.0.

## Objetivo
Investigar por que itens apareciam no editor de Menu mas não no sidebar real ("Links", "Modelos"), e por que separators não desapareciam quando deletados.

## Descobertas
- **Bug fundamental do `capture_menu`**: a checagem de separator usava `empty($item[0]) && empty($item[2])`, mas os separators nativos do WP (`separator1`, `separator2`, `separator-last`) têm `$item[0]=''` mas `$item[2]='separator1'` (slug preenchido). Resultado: WP separators eram capturados como `type:'menu'` com title vazio, entravam em `groups[].items[]` via `include_all_plugins`, renderizavam como itens fantasma. Detecção correta é pela classe CSS `wp-menu-separator` em `$item[4]`.
- **Plugins escondem seus próprios itens via CSS inline (caso Elementor)**: Elementor registra `edit.php?post_type=elementor_library` ("Modelos") e `admin.php?page=elementor` (2º "Elementor") em `$menu` normalmente, mas injeta `<style>` no `admin_print_styles` com `#menu-posts-elementor_library{display:none!important}` e `#toplevel_page_elementor{display:none!important}`. `capture_menu` não vê isso (CSS é renderizado depois) e o filtro `current_user_can` também passa. Resultado: itens vivem no `$menu` (e no editor) mas o usuário nunca os vê no sidebar real. Não dá pra detectar server-side de forma confiável — a solução é JS-side, lendo `getComputedStyle()` dos `<li>` em `#adminmenu`.
- **`capture_menu` ignorava o filtro de capability do WP**: o capture roda no hook `admin_menu` (priority 9999), mas o filtro `current_user_can($item[1])` que WP aplica em `wp-admin/includes/menu.php` roda DEPOIS de todos os hooks `admin_menu`. Resultado: o transient capturava itens que o usuário não consegue acessar (no caso, `edit-tags.php?taxonomy=link_category` com cap `manage_links` que o admin não tinha — confirmado por HTTP 403 ao acessar a URL). Editor mostra, sidebar real filtra.
- **Match fuzzy do intelligent_renaming gerava falsos positivos**: o duplo `strpos` (`$avail ⊃ $slug` OU `$slug ⊃ $avail`) casava `edit.php` com `edit.php?post_type=wp_template`, renomeando Posts como "Templates" e duplicando `edit.php` em BLOG e SITE.
- **Bug sintoma "divider não apaga"**: ao deletar um phantom separator do grupo, o save removia o slug de `groups[].items[]`, mas no reload o `renderEditor` ([admin.js:701](files/assets/js/admin.js#L701)) achava o item em `menuData` com `type='menu'` (porque o capture errou), não tinha mais o slug em `usedSlugs`, e plopava o phantom no "Itens Não Agrupados". Divider parecia voltar.

## Decisões Tomadas
- **PHP cobre tudo exceto CSS-hidden** — `class-menu-editor.php` resolve phantom seps, cap filter, match fuzzy, dedup. AJAX `get_menu_structure` higieniza groups antes de enviar, então o editor vê dado limpo mesmo com options sujas no banco.
- **JS filtra CSS-hidden** — adicionado `getDomHiddenSlugs()` em admin.js que lê `#adminmenu > li.menu-top`, detecta `display:none`/`visibility:hidden` via `$.css()`, e extrai o slug por 4 caminhos (page param, file+query, `toplevel_page_X` id, `menu-posts-X` id). `renderEditor` pula esses slugs em grupos e em ungrouped. Funciona pra qualquer plugin que use esse padrão de "registrar e esconder via CSS".
- **Auto-cura via save** — `sanitize_groups` filtra slugs phantom e dedup entre grupos. Próximo save da UI persiste o dado limpo sem migration explícita. Itens CSS-hidden também somem do option no próximo save porque `collectData` itera o DOM já filtrado.
- **Manter o botão "Separador" decorativo** — fora do escopo desta sessão consertar a persistência do botão. Auto-separators entre grupos (gerados por `apply_group_structure`) já cobrem o caso real.
- **Match fuzzy: cortar o `strpos` inteiro** — manter só match exato + match por `?page=` (com `path=` opcional para wc-admin). Mais conservador, sem falso positivo. Trade-off: slugs que mudaram (ex: `edit.php?post_type=wp_template` que vira `edit.php?post_type=foo` por algum motivo) não pegam mais — mas isso era buggy mesmo.

## Padrões Identificados
- **Capture-time != render-time**: WP aplica `current_user_can()` em momentos diferentes do pipeline. Qualquer captura do `$menu` precisa replicar esse filtro ou ficará dessincronizada com o que o usuário realmente vê.
- **Separator nativo do WP tem slug não-vazio**: a forma canônica de detectá-lo é via classe `wp-menu-separator` em `$item[4]`, não pela ausência de title/slug.
- **Auto-cura > migration**: filtrar no read-side + filtrar no write-side é mais robusto que escrever migration version-gated. Dado bom mesmo com option sujo, e próximo save persiste limpo.
- **CSS-hidden é JS territory**: plugins terceiros podem registrar em `$menu` e injetar inline CSS pra esconder. Server-side não tem como saber. Detecção honesta é via `getComputedStyle()`/`$.css()` no DOM já renderizado. O editor do WPAT está numa página admin → o sidebar já está renderizado → JS lê e filtra.
- **4 caminhos pra extrair slug do DOM**: `?page=X` no href, file+query no href (builtins), `id="toplevel_page_X"`, `id="menu-posts-X"` → `edit.php?post_type=X`. Cobrir os 4 e usar `indexOf` no consumidor (dedup natural).

## Problemas Conhecidos / Riscos
- **Botão "Separador" continua decorativo**: ele cria DOM mas `collectData` descarta no save (slug `separator_xxx` cai na branch custom, mas `self.customItems` não tem o item). UX confusa que ficou fora do escopo.
- **`addSeparator()` na JS pushaa nada em `self.customItems`** ([admin.js:1007](files/assets/js/admin.js#L1007)) — quando alguém pedir pra consertar isso, lembrar de adicionar suporte a `type='separator'` em `add_custom_items()` PHP também (hoje pula).

## Dicas para Próximas Sessões
- Para validar o fix: visitar `/wp-admin/admin.php?page=wp-admin-toolkit&tab=menu-editor`, abrir console, rodar `fetch(wpatAdmin.ajaxUrl, {method:'POST',body:'action=wpat_get_menu_structure&nonce='+wpatAdmin.nonce})` e conferir que `groups[].items[]` não contém slugs no padrão `separatorN/separator-last`, e que itens com cap o usuário não tem somem do `menu[]`.
- Se aparecer outro item fantasma no futuro, primeiro suspeitar de: (a) item registrado em `$menu` mas com cap que o usuário não tem; (b) plugin que registra slug fora-do-padrão. O `current_user_can()` no capture já resolve (a); para (b) pode precisar de allowlist.
