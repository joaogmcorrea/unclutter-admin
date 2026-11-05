# CONTEXTO — "Status Atual" por versão (integral, até a v0.9.0)

> Retirado do `_docs/CONTEXTO.md` na limpeza dos docs (adoção de sessões/STATUS/mapa). O estado vigente mora em `_docs/STATUS.md`; a história, em `_docs/sessoes/`; o que mudou por versão, no `_docs/CHANGELOG.md`.

## Status Atual — v0.9.0 (05/11/2026)

> **Agentes de IA:** Atualizem esta seção a cada nova fase completada, versão lançada ou marco importante atingido. Adicionem a nova fase no topo e movam as anteriores para baixo.

### v0.9.0 — Segurança e 2FA ✅ Lançada
- **Aba "Segurança"** (a partir da análise do Wordfence 9.0.2, só o essencial): bloqueio de força bruta por IP, erros de login mascarados, bloqueio da descoberta de usuários, XML-RPC e senhas de aplicativo desligáveis, PHP bloqueado em uploads, integridade do núcleo (checksums do WordPress.org), senha forte, senhas vazadas (Have I Been Pwned) e alertas por e-mail.
- **2FA** por app autenticador, com códigos de recuperação, "lembrar dispositivo" e obrigatoriedade por função com carência.
- **Correção:** a URL de login customizada carregava o `wp-login.php` antes do `init` (quebrava o 2FA e gerava avisos de tradução).
- **Pendência:** validar AVIF em imagens grandes e WebP animado num servidor real. Limitações conhecidas em [ROADMAP.md](ROADMAP.md).

### v0.8.0 — Imagens, Logs, Snippets CSS/JS e restrição de acesso ✅ Lançada
- **Validação num WordPress real** (Playground local, WP 7.1.4) das correções da v0.7.1 → 5 bugs novos corrigidos, 2 críticos (admins perdiam `manage_options` com o plugin ativo; XSS no SVG). Sanitizador SVG reescrito como allowlist.
- **Fase 1 — UX/arquitetura:** Snippets CSS/JS (além de PHP), trava atômica do single-use, restrição de acesso em todos os endpoints e telas, Menu Editor (posição de link no grupo, Smart Rename sem perder grupos, separadores nativos no modo flat, modal de ocultar coerente).
- **Fase 2 — Imagens:** versões WebP/AVIF paralelas (originais nunca alterados) entregues via `<picture>`, remoção de EXIF sem recompressão, exclusões, GIF animado, conversão em lote com desfazer, coluna na Biblioteca. Substitui o antigo "WebP no upload" (configurações migram).
- **Fase 2 — Logs do sistema:** atividades por usuário, e-mails (com corpo) e erros do PHP, numa tabela própria com filtros, CSV e retenção.
- **Pendência:** validar AVIF em imagens grandes e WebP animado num servidor real (o PHP em WebAssembly do Playground não codifica esses casos). Demais limitações conhecidas em [ROADMAP.md](ROADMAP.md).

### v0.7.1 — Revisão de código para lançamento ✅ Lançada
- **Revisão completa por módulo** (4 revisores paralelos: Snippets, Utilities/Admin Panel, Menu Editor, Core/JS). Achou **6 bloqueadores** (todos corrigidos e verificados): escalada de privilégio nos Snippets (CPT `capability_type='post'` deixava Author publicar PHP), corrupção de backslashes no save/import (faltava `wp_slash`), WSOD ao revalidar snippet com função (`eval` → `token_get_all`), clobber entre snippets (faltava guarda de `post_ID`), XSS armazenado no SVG (`xlink:href` não removido — `removeAttribute` → `removeAttributeNode`), e wipe de option por módulo desconhecido no `ajax_save_settings` (faltava whitelist).
- **Importantes corrigidos:** auto-hide de Comentários (nunca funcionou — forma errada do `hidden_items`), redirect de link externo (headers já enviados + `esc_url`), separadores empilhados no modo flat, posicionamento de custom items, botão "Todos" das roles, auto-save perdendo mudanças em voo, captura do menu entre usuários, safe mode por anônimo, restrição de acesso nos endpoints AJAX, XSS por aspas no inline-edit.
- **Menores + limpeza:** prioridade 0, clamp/cap no import, busca com acentos, write do transient da admin bar, código morto (`addSeparator`, `#wpat-status`, CSS órfão), schema de ativação alinhado, `uninstall.php` robusto, docs sincronizadas + `ROADMAP.md` criado.
- ~~Pendência: validação manual num site WordPress real~~ — feita em 04/11/2026 (ver v0.8.0).

### v0.7.0 — Snippets UX refactor (editor nativo WP) ✅ Implementada
- **Edição/criação de snippets agora usa o editor nativo do WP** (`post.php`/`post-new.php` com `show_ui = true` no CPT). Save familiar do WP — botão único dinâmico ("Salvar Rascunho" / "Publicar" / "Atualizar") elimina a confusão dos dois botões da v0.6.0.
- **3 metaboxes custom**: "Código PHP" (main, CodeMirror), "Configuração" (sidebar — escopo + prioridade), "⚠️ Erro de Execução" (sidebar, só aparece em status `wpat-error`).
- **Lista (tab Snippets) mantém estilo custom** — toggle inline, busca live, filtros, bulk, import/export — features que o WP nativo não tem. Apenas os links "Adicionar Novo" e "Editar" passam pelas URLs nativas.
- **Validação de sintaxe** preservada: hook `save_post_wpat_snippet` roda `validate_php_syntax`; erro força draft + redirect com query var + admin_notice.
- **Subpágina hidden + template `snippet-edit.php` + JS `snippets-edit.js` + AJAX `wpat_save_snippet` removidos.** Substituídos pelo padrão WP.

### v0.6.0 — Módulo Snippets (Fase 4) ✅ Implementada
- **Gerenciador de snippets PHP estilo Code Snippets plugin.** CPT privado `wpat_snippet` (não aparece no menu WP), 4 escopos por snippet (`everywhere`/`frontend`/`admin`/`single-use`), tags via taxonomy `wpat_snippet_tag`, descrição, prioridade.
- **Engine executa em `init` p1** com `eval()` envolto em try/catch + `register_shutdown_function` que detecta fatal errors via transient sentinel. Snippet quebrado vai pra status customizado `wpat-error`, religar limpa o erro.
- **Safe mode** via query string `?wpat_safe_mode=1` ou constante `WPAT_SAFE_MODE` desabilita execução pra recovery quando admin trava.
- **Validação de sintaxe no save**: parser PHP detecta `ParseError` via `eval('return; ' . $code)` em closure isolado antes de persistir. Código sintaticamente inválido é rejeitado.
- **UI**: lista no tab snippets (busca live, filtros por escopo/tag, toggle inline, bulk) + página de edição dedicada (subpágina hidden registrada com `add_submenu_page(null, ...)`) com CodeMirror via `wp_enqueue_code_editor`.
- **Import/Export JSON** pra mover snippets entre sites — alinhado com workflow de "kit de finalização" do owner.

### v0.5.3 — Fix: referência circular do accent (patch) ✅ Lançada
- **Botões ativos voltaram a renderizar quando Custom UI está ON.** A v0.5.2 introduziu por engano uma referência circular nas declarações de override (`--wpat-accent: var(--wpat-accent)`), causada por replace_all que pegou as próprias declarações. Corrigido com hex literais.

### v0.5.2 — Accent condicional ao Custom UI ✅ Lançada
- **Cores do plugin só sobrescrevem o WP quando Custom UI está ON**: accent passa de WP blue `#2271b1` (toggle OFF) para violeta brand `#4a0ff9` (toggle ON). Sistema implementado via CSS variables (`--wpat-accent`, `--wpat-accent-hover`, `--wpat-accent-tint`) no `.wpat-wrap`, com override em `body.wpat-custom-ui-active`. Body class injetada pelo filter `admin_body_class` em `WPAT_Admin_Panel::add_custom_ui_body_class()`. Substituídos 43 hex hardcodados em `admin.css` por `var()`.

### v0.5.1 — Fix: submenus do sidebar (patch) ✅ Lançada
- **Submenus do sidebar voltaram a aparecer no hover** quando Smart Rename está ON. As regras de overflow em `#adminmenuwrap` (do `admin-menu-groups.css`) criavam um clipping context que cortava o `.wp-submenu` à direita dos items. Removidas — sidebar volta a rolar junto com a página (comportamento nativo WP).

### v0.5.0 — Utilities expandida + accent violeta ✅ Lançada

#### Utilities (5 funcionalidades novas)
- **Desabilitar Comentários do WordPress**: toggle que força via filtros `pre_option_*` o trio do core (default fechado + close old posts + 1 dia). Bônus: ao ligar (transição OFF→ON), adiciona `edit-comments.php` ao `hidden_items` do Menu Editor — Comments some do sidebar automaticamente. Reversível tanto no toggle quanto manualmente via Menu Editor.
- **Visibilidade em Motores de Busca (ON/OFF)**: atalho da option `blog_public` (Configurações → Leitura). UI lê e escreve direto sem armazenar duplicado em `wpat_utilities`.
- **URL de Login Customizada**: slug substitui `/wp-login.php` (default `painel`). Acesso direto a wp-login.php retorna 404; URLs do core (`site_url`, `login_url`, `logout_url`, etc.) são reescritas via filtro único. Slug reservado rejeitado no sanitize.
- **Restringir Acesso ao Plugin**: toggle + checkboxes de roles a ocultar + sub-toggle "Mostrar apenas para o usuário logado neste momento" (captura `user_id` no save, libera só pra esse user). Hierarquia: only_current_user > role list > liberado. Fail-open quando user_id=0. Defense-in-depth: `add_admin_menu` não registra + `render_admin_page` faz wp_die(403) se URL direta.
- **Separadores entre grupos removidos**: `apply_group_structure` não injeta mais `wp-menu-separator` após cada grupo. Sidebar fica visualmente mais limpo no folded (sem linhas separadoras) e no expanded (a separação é dada pelo header LI).

#### Identidade visual
- **Accent color: verde `#1abc9c` → violeta `#4a0ff9`** (paleta do design system JC Apps). Aplicado em todo lugar onde havia o verde antes: indicador ativo do sidebar do settings, toggle ON, botão primário, A-Z pill ativo, status "Salvo".
- **Resto do visual mantido em Branda v0.4.0** — fundo branco, layout duas colunas, sombras sutis, border-radius leve, ícones dashicons.
- **Custom Interface toggle**: label "Custom UI On/Off". Comportamento idêntico ao v0.4.0 — injeta CSS via `admin_head` (sidebar 220px, cor `#2d343c`, ocultar welcome panel/site health, ajustes de espaçamento).

#### Histórico (decisão revertida)
Houve uma tentativa de adotar o design system Brutalist Dark integralmente (fundo preto, Tabler Icons, zero radius/shadow, restyle global do WP admin). O dono descartou — "ficou bem ruim". Tudo foi revertido pro Branda v0.4.0, mantendo só o accent violeta da paleta DS. Detalhes em `MEMORIA.md` sessão 11.

### Fase 2 — Menu Editor: features completas e estáveis ✅ Concluída em v0.4.0
- **Editor sempre ativo, modo controlado por toggle**: o Smart Renaming (renomeação dos antigos "Intelligent Renaming") agora apenas controla o MODO de exibição — `grouped` (5 grupos automáticos: LOJA/BLOG/SITE/PLUGINS/CONFIGURAÇÕES) ou `flat` (lista única arrastável). O editor sempre carrega e edita; o toggle não controla mais a visibilidade.
- **Auto-save com debounce de 2s + page reload**: botão "Salvar" eliminado; qualquer alteração agenda um save automático após 2s de inatividade, e a página é recarregada 600ms após o save retornar success (refletindo as mudanças no sidebar real do WP, que é renderizado server-side). Indicador de status com 4 estados (pending/saving/saved/error).
- **Hide group inteiro por roles**: além de poder ocultar items individualmente, agora é possível ocultar um grupo inteiro (header + items + separator) pra roles específicas via novo botão "olho" no header.
- **A-Z por grupo**: cada grupo tem um toggle "A-Z" pra ordenar items alfabeticamente; estado persistido em `groups[].sort_alpha`, aplicado no DOM do editor e no `apply_group_structure` PHP via `usort + clean_title`.
- **Sidebar colapsado polido**: quando o WP minimiza o menu lateral (`body.folded`), o header do grupo some por completo e o `wp-menu-separator` injetado pelo PHP vira uma linha verde de 1px com respiro vertical — sem ícones do grupo competindo com os ícones dos itens.
- **Convenção arquitetural reforçada (v0.3.1):** qualquer leitura/escrita das options do Menu Editor deve respeitar `wpat_smart_rename_enabled` para escolher entre `wpat_menu_editor_smart` (Smart ON) e `wpat_menu_editor` (modo padrão). Quebrar essa convenção em um único ponto basta para o feature falhar silenciosamente.
- **Aprendizado da fase**: complexidade excessiva minava a confiabilidade do core — consolidar funcionalidade vale mais que multiplicar opções de customização. Bug bonanza de v0.4.0 (separators phantom capturados como menu items, capability filter ignorada, match fuzzy false-positive, CSS-hidden de plugins terceiros, slug `?page=X` não reconhecido) só foi descoberta porque as features novas exercitaram mais do pipeline.

### Fase 1 — Estrutura Base + Admin Panel + Utilities ✅ Concluída
- **Estrutura**: arquivo principal com autoloader, classe Core singleton com sistema de módulos, hooks de ativação/desativação, página admin com tabs e salvamento automático em tempo real (sem botão "Salvar").
- **Interface (estilo Branda)**: sidebar branca, item ativo com indicador verde (`#1abc9c`), layout em duas colunas (descrição à esquerda, controles à direita), seções separadas por linhas sutis, toggles e checkboxes customizados, responsivo.
- **Admin Panel**: Custom Interface CSS; Admin Bar Logo (upload via Media Library, `background-image` no `.ab-item` + limpeza do `.ab-icon::before`, igual Branda); ocultação de itens da Admin Bar por user role.
- **Utilities**: SVG Upload (mime `image/svg+xml` — sanitização ainda pendente), conversão WebP (slider de qualidade 1–100%, manter original, `wp_get_image_editor()`), Hide Admin Nags (`remove_all_actions('admin_notices')` + CSS, por role).

### Pendências para Futuro (Roadmap Curto)
> Lista completa e ordenada agora vive em [ROADMAP.md](ROADMAP.md). Resumo:
- [x] ~~Limpeza do botão "Separador" (handler `addSeparator()` morto)~~ — removido na v0.7.1
- [x] ~~Validação manual num site WordPress real das correções da v0.7.1~~ — feita em 04/11/2026; achou 5 bugs novos (2 críticos)
- [x] ~~Aplicar as 5 correções da validação~~ — aplicadas em 04/11/2026 (v0.8.0)
- [x] ~~Fase 1 da v0.8.0 (UX/arquitetura + Snippets CSS/JS)~~ — concluída e testada no Playground em 04/11/2026
- [x] ~~Fase 2 da v0.8.0 — Imagens (versões paralelas + `<picture>`) e Logs do sistema~~ — concluída e testada no Playground em 05/11/2026
- [x] ~~Versionar como v0.8.0~~ — lançada em 05/11/2026
- [x] ~~Pacote de Segurança + 2FA (análise do Wordfence)~~ — lançado na v0.9.0 (05/11/2026)
- [ ] **Validar AVIF (imagens grandes) e WebP animado num servidor real** — não testáveis no Playground
- [x] ~~Snippets v2: suporte a CSS/JS~~ — v0.8.0
