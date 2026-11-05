# WP Admin Toolkit — Toolkit WordPress de customização de UX administrativo

> **Para Agentes de IA:** Antes de modificar qualquer código, **LEIA `_docs/SCRIPTS-LOGIC.md`** para entender a estrutura dos scripts, e **`_docs/MEMORIA.md`** para rever os conhecimentos acumulados de sessões anteriores. Este documento (`CONTEXTO.md`) serve como a visão geral de arquitetura, fluxo e status atual do projeto. Mantenha-o atualizado ao final de implementações importantes.

## Contexto do Projeto

### O que é
Plugin WordPress que consolida, numa única ferramenta, todas as customizações de UX do painel administrativo aplicadas em toda entrega de projeto para clientes. Substitui a necessidade de múltiplos plugins avulsos ou de código solto no `functions.php`. O usuário final são os sites de clientes finalizados pelo João; o operador da ferramenta é o próprio desenvolvedor durante a entrega.

### Motivação
- Padronizar o "kit de finalização" de sites entregues, eliminando retrabalho a cada projeto.
- Unificar funcionalidades hoje dispersas (CSS no admin, troca de logo na admin bar, ocultação de menus por role, conversão de imagens, etc.) numa arquitetura modular única.
- Entregar uma interface limpa e profissional, no padrão de plugins consagrados como o Branda, com salvamento em tempo real.

### Fluxo Principal
1. **Desenvolvedor (João):** instala o plugin no site do cliente e configura cada módulo (Admin Panel, Menu Editor, Utilities, Segurança, Imagens, Snippets, Logs) pela página de administração com tabs.
2. **Plugin:** aplica as customizações via hooks do WordPress (`admin_menu`, `admin_bar_menu`, `admin_notices`, filtros de mime/imagem) e persiste as opções no banco via AJAX em tempo real.
3. **Ciclo de Vida:** as opções ficam salvas em `options` (`wpat_admin_panel`, `wpat_utilities`, `wpat_menu_editor`, `wpat_images`, `wpat_logs`); logs numa tabela própria (`{prefix}wpat_logs`); cache de estruturas dinâmicas via transients; limpeza completa no `uninstall.php` (incluindo as versões WebP/AVIF geradas e a tabela de logs).

---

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

---

## Decisões Técnicas

### Stack
- **Linguagem/Framework Core:** PHP 7.4+ (classes, arquitetura modular), WordPress 5.8+ (testado até 6.4+)
- **Banco de Dados:** API de `options` do WordPress + `transients` para cache de estruturas dinâmicas
- **Styling:** CSS puro (`assets/css/admin.css`), estilo Branda com accent violeta
- **Bibliotecas Externas:** jQuery (interações de frontend), jQuery UI Sortable (drag & drop), AJAX (persistência em tempo real), Dashicons (iconografia), localStorage (persistência de estado de UI)

### Hospedagem / Infraestrutura
- **Ambiente de Deploy:** sites WordPress de clientes (plugin instalável)
- **Processo de Deploy:** distribuição como plugin `.zip` / pasta `wp-admin-toolkit/`. Em desenvolvimento usa-se `WP_DEBUG` e cache-busting via `filemtime()`.

### Design System / UI
- **Cores Principais:**
  - `--accent` (violeta brand do DS, indicador ativo): `#4a0ff9`
  - `--accent-darker` (hover do botão primário): `#3d0dca`
  - `--surface`: branco (fundos de cards/sidebar)
  - `--bg`: branco
- **Tipografia:** padrão do admin do WordPress (`-apple-system, BlinkMacSystemFont, Segoe UI, Roboto, ...`).
- **Iconografia:** Dashicons em todo lugar (settings page, admin bar, menu items). Sem dependência de webfonts externos.
- **Estética e Práticas:** minimalista no padrão Branda — fundo branco, indicador violeta para item ativo, layout em duas colunas, seções separadas por linhas sutis (sem "caixas"), toggles e checkboxes estilizados, responsivo, salvamento em tempo real (auto-save com debounce 2s sem botão "Salvar" manual no Menu Editor).
- **Custom Interface CSS** (toggle Admin Panel): injeta layout customizado no admin do WP — sidebar 220px, cor `#2d343c`, oculta welcome panel + dashboard site health, ajusta padding da admin bar.

---

## Estrutura de Dados

### Tabelas/Coleções do Banco (se aplicável)
```text
option: wpat_admin_panel         — configurações do módulo Admin Panel (CSS, logo, ocultação admin bar)
option: wpat_utilities           — configurações do módulo Utilities (SVG, WebP, hide nags, etc.)
option: wpat_menu_editor         — configurações do Menu Editor (modo padrão)
option: wpat_menu_editor_smart   — configurações do Menu Editor (modo Smart Rename)
option: wpat_smart_rename_enabled — flag global do Smart Rename
CPT: wpat_snippet                — snippets PHP (Snippets module). post_title = nome, post_content = código, post_excerpt = descrição
taxonomy: wpat_snippet_tag       — tags do CPT acima (não-hierárquica, sem UI nativa)
post status: wpat-error          — status custom para snippets auto-desativados por fatal error
post meta: _wpat_scope           — escopo do snippet (everywhere/frontend/admin/single-use)
post meta: _wpat_priority        — ordem de execução (default 10)
post meta: _wpat_executed        — flag de single-use já rodou
post meta: _wpat_last_error      — mensagem do último fatal error
transient: wpat_admin_bar_nodes  — cache dos nós da admin bar (HOUR_IN_SECONDS)
transient: wpat_original_menu    — snapshot do menu original antes das customizações (DAY_IN_SECONDS)
transient: wpat_executing_snippet — sentinel: snippet em execução no momento (30s, set/delete por execute_snippet)
transient: wpat_last_crash       — info do último crash detectado por shutdown handler (HOUR_IN_SECONDS)
```

### Regras de Negócio Core
- **Não quebrar o site:** customizações aplicadas via hooks devem degradar graciosamente; itens novos (plugins instalados depois) precisam ser tratados sem quebrar o menu.
- **Consistência de nomenclatura:** nomes de ação AJAX devem bater exatamente entre o JavaScript do frontend e o PHP do backend (causa histórica de falhas críticas).
- **Permissões por role:** ocultações (admin bar, nags) e visibilidades respeitam os user roles selecionados.
- **Consolidar > complexificar:** preferir menos funcionalidades confiáveis a muitas opções frágeis.

---

## Estrutura de Pastas

> **Convenção para Agentes:** Código principal do plugin em `files/`; documentação iterativa para IAs em `_docs/`.

```text
WP Admin Toolkit/
├── _docs/                          # Documentação iterativa do projeto para IAs
├── _design-system/                 # Design system Brutalist Dark JC Apps (paleta usada parcial)
├── _dev/playground/                # WordPress de teste local (Playground) — ver README; fora do pacote
└── files/                          # ← CÓDIGO FONTE AQUI
    ├── wp-admin-toolkit.php        # Arquivo principal (autoloader)
    ├── uninstall.php               # Limpeza na desinstalação
    ├── includes/
    │   ├── class-core.php          # Classe principal singleton
    │   └── modules/
    │       ├── class-admin-panel.php   # Admin Panel ✅ (inject_custom_interface_css legacy)
    │       ├── class-menu-editor.php   # Menu Editor ✅
    │       ├── class-utilities.php     # Utilities ✅ (6 features)
    │       ├── class-snippets.php      # Snippets ✅ (PHP/CSS/JS, engine + CPT + AJAX)
    │       ├── class-image-optimizer.php    # Imagens ✅ (sidecars WebP/AVIF + <picture> + lote)
    │       ├── class-image-editor-imagick.php # Editor Imagick sem metadados (só p/ sidecars)
    │       ├── class-image-editor-gd.php    # Editor GD paleta→truecolor (só p/ sidecars)
    │       ├── class-system-logs.php   # Logs ✅ (atividades, e-mails, erros — tabela própria)
    │       ├── class-security.php      # Segurança ✅ (força bruta, exposição, integridade, senhas, alertas)
    │       └── class-two-factor.php    # 2FA ✅ (TOTP, recuperação, obrigatório por função)
    ├── assets/
    │   ├── css/admin.css               # CSS da settings page (Branda + accent violeta)
    │   ├── css/admin-menu-groups.css   # CSS grupos colapsáveis (global)
    │   ├── css/snippets.css            # CSS do módulo Snippets (lista + metaboxes do edit screen)
    │   ├── js/admin.js                 # JS principal (salvamento automático)
    │   ├── js/admin-menu-groups.js     # JS grupos colapsáveis (global)
    │   └── js/snippets-list.js         # JS da lista de snippets (toggle, bulk, busca, import)
    └── templates/
        ├── admin-page.php          # Template principal
        └── partials/
            ├── admin-panel.php     # ✅
            ├── menu-editor.php     # em simplificação
            ├── utilities.php       # ✅
            ├── snippets.php        # ✅ Lista de snippets (edição em si usa edit screen nativo do WP)
            ├── images.php          # ✅ Aba Imagens
            ├── logs.php            # ✅ Aba Logs
            ├── security.php        # ✅ Aba Segurança
            └── security-2fa.php    # ✅ Seção 2FA (incluída na aba Segurança)
```

---

## Documentação do Projeto

| Arquivo | Propósito para a IA |
|---------|-----------|
| `_docs/CONTEXTO.md` | Este arquivo. Visão macro, status de desenvolvimento e stack tech. |
| `_docs/MEMORIA.md` | Diário de bordo da IA: troubleshooting, erros passados a não repetir e dev notes. |
| `_docs/SCRIPTS-LOGIC.md` | Mapeamento exato de onde roda cada função, scripts base, hooks e ações AJAX. |
| `_docs/ROADMAP.md` | Lista completa e ordenada de milestones futuros (incl. expansão de otimização de imagens). |
| `_docs/REGRAS_CONDUTA.md` | Restrições rígidas do projeto (ex.: nomenclatura AJAX consistente, não quebrar o menu). |
| `planejamento-plugin.md` | Planejamento original por fases (Fase 1 ✅, Fase 2 Menu Editor, Fase 3 Snippets). |

---

## Sobre o Usuário (Owner)

- **Nome:** João Corrêa
- **Papel:** Desenvolvedor WordPress que entrega sites para clientes; usa a IA para revisão arquitetural, debugging metódico e implementação incremental dos módulos do plugin.
- **Ambiente:** Mac
- **Preferências Técnicas:**
  - Código limpo e vanilla (PHP/jQuery) antes de adotar dependências extras
  - Consolidar funcionalidade em poucas features confiáveis em vez de muitas opções frágeis
  - Análise detalhada e revisão de arquitetura **antes** de implementar código
  - Debugging metódico por comparação de versões e correções incrementais — evitar reescritas completas
  - Consistência de design rígida entre módulos (padrão Branda; fundo branco, verde ativo, duas colunas)
  - Salvamento em tempo real em vez de botões "Salvar"
  - Economia de tokens: confirmar antes de tarefas longas/custosas
