# Sessão 16 — 22/05/2026 — v0.6.0 — Módulo Snippets, Fase 4 completa

> **Resumo:** v0.6.0: módulo Snippets completo (PHP livre, CPT privado, 4 escopos, safe mode, tags, import/export JSON), com CodeMirror nativo do WP e crash protection por shutdown handler.
> Decisões: save manual (PHP é arriscado demais para auto-save), import sempre como `draft`, status `wpat-error`, safe mode por `?wpat_safe_mode=1` ou constante, nonces por contexto. Validação de sintaxe por `eval('return; ')` (corrigida na sessão 18).

## Objetivo
Implementar o módulo Snippets, último placeholder do plugin. Owner pediu editor livre estilo Code Snippets plugin, PHP apenas, CPT privado, 4 escopos, safe mode, tags, import/export JSON. Fluxo completo `/contexto → brainstorming → design doc → plano → execução`.

## Descobertas
- **`wp_enqueue_code_editor( ['type' => 'application/x-httpd-php'] )` é a forma canônica de ter CodeMirror no admin WP** — built-in desde 4.9. Retorna settings que o JS usa via `wp.codeEditor.initialize(textarea, settings)`. Zero CDN externo, segue color scheme do usuário. Necessário enfileirar manualmente `jquery` antes do código JS que usa, porque `code-editor` não declara essa dep.
- **`register_post_status()` precisa rodar em `init`** — mesmo com `'internal' => true`. Se rodar mais cedo (ex.: `plugins_loaded`), `wp_insert_post` rejeita o status como inválido em algumas versões do WP.
- **`eval('return; ' . $code)` é técnica válida pra detectar `ParseError` sem executar** — o `return` faz early-exit antes de qualquer side-effect runtime, mas a fase de parsing do PHP roda antes do return, então erros de sintaxe são lançados como `\ParseError` capturável via try/catch.
- **`register_shutdown_function` + transient sentinel** é o padrão consagrado pra detectar fatal errors em código user-supplied. Transient `wpat_executing_snippet` setada antes de `eval()` e deletada depois. Se shutdown handler ver `error_get_last()` com E_ERROR/E_PARSE/E_CORE_ERROR/E_COMPILE_ERROR E o transient existir, sabe qual snippet causou — try/catch sozinho não pega E_ERROR.
- **`wp_doing_ajax()` e `wp_doing_cron()` são essenciais pra resolução do escopo "frontend"** — sem essas checagens, AJAX requests e cron jobs (que rodam com `!is_admin()`) executariam snippets marcados como "frontend" indevidamente.
- **`add_submenu_page(null, ...)` registra rota admin sem entrada em menu nenhum**. O hook resultante é `admin_page_<slug>` (não `toplevel_page_<slug>`), o que afeta o check do `enqueue_admin_assets`. Detectar é via `if ($hook === 'admin_page_wp-admin-toolkit-snippet-edit')`.
- **Subpágina hidden não recebe automaticamente os assets gerais da settings page principal** — `enqueue_admin_assets($hook)` precisa cobrir explicitamente os dois hooks (`toplevel_page_wp-admin-toolkit` E `admin_page_wp-admin-toolkit-snippet-edit`).

## Decisões Tomadas
- **CPT privado em vez de option array**: snippets podem crescer pra dezenas e cada um tem código grande. `wp_posts` escala melhor que option serializada. Bônus: revisions nativas, busca nativa, `WP_Query` funcional. Aceita-se a leve complexidade adicional (sanitize de meta, taxonomy) em troca de escala.
- **Status customizado `wpat-error`** em vez de meta `is_broken`: aproveita o sistema nativo de post_status do WP. Filtrar execução via `post_status = 'publish'` no `get_posts` da engine é automático (snippets com erro não rodam). Permite restaurar pra publish ao "limpar erro" via toggle.
- **Save manual em vez de auto-save com debounce** (diferente dos outros módulos): PHP é arriscado demais pra auto-save em cada keystroke. Botão "Salvar" + "Salvar e Ativar" explícito + `ParseError` check antes de persistir. Ctrl+S como atalho mantém produtividade. Padrão diferente do resto do plugin, mas justificado.
- **Import sempre como `draft`**: segurança. Usuário revisa antes de ativar snippets importados de outras fontes, mesmo se exportou do próprio site. Reduz risco de re-importar e ativar acidentalmente algo que estava inativo de propósito.
- **Fail-soft em crash protection**: se `wp_update_post` falhar dentro do shutdown handler (DB já corrompido), a transient `wpat_last_crash` ainda persiste a info pra mostrar notice. Defense-in-depth.
- **Safe mode com 2 camadas**: query string `?wpat_safe_mode=1` (recovery rápido, "estou em pânico, abre o admin"), constante `WPAT_SAFE_MODE = true` em `wp-config.php` (recovery permanente, "deixa desligado até eu consertar"). Query string é UX; constante é o "freio de mão".
- **Nonce dual** (`wpat_nonce` para lista, `wpat_snippet_edit_nonce` para editor): limita blast radius. Se um nonce vazar via CSRF improvável, o atacante só consegue o subset de ações daquele contexto. `ajax_delete_snippet` aceita ambos porque delete acontece de duas origens (linha da lista vs. botão do editor).
- **Subpágina hidden via `add_submenu_page(null, ...)`** em vez de tab adicional dentro do mesmo URL: edição de PHP merece tela cheia e URL própria. Padrão familiar de "Editar X" no WordPress.

## Padrões Identificados
- **Sentinel transient + shutdown handler** é o padrão certo pra capturar fatal errors em código não-confiável executado server-side. Try/catch sozinho não pega E_ERROR — só `Throwable` em PHP 7+, e mesmo assim só erros que o engine deixa ser interceptados.
- **CPTs privados (sem UI nativa) com `add_submenu_page(null, ...)`** são úteis quando o plugin quer rotas dedicadas no admin sem poluir o menu WP. Funcionam como subpáginas normais, só não aparecem em menu nenhum — acesso via URL direta ou link interno.
- **Nonce dedicado por contexto** (lista vs. editor) é mais defensivo que nonce único global. Combina bem com o padrão "endpoint específico, contexto específico, nonce específico".
- **Hook name diferente para subpáginas hidden**: `admin_page_<slug>` em vez de `toplevel_page_<slug>` ou `<parent>_page_<slug>`. Não confiar em string interpolation — checar via var_dump uma vez ou consultar o source do WP.
- **`eval('return; ' . $code)` em closure isolado** é a forma idiomática (entre as não-ideais) de detectar parse errors no PHP runtime sem executar. PHP não tem `php -l` nativo via API; `php_check_syntax()` foi removido em 5.0.5.

## Problemas Conhecidos / Riscos
- **eval() tem reputation problem**: justificado por capability check (`manage_options`) + safe mode + crash protection. Pra usuário admin que já tem acesso a `edit_themes` / `edit_plugins`, eval não é privilege escalation. Mas qualquer log de auditoria que escaneie por `eval(` vai reclamar — documentar.
- **Single-site only**: não testado em multisite; `register_post_type` por network não foi configurado. Documentar como tal.
- **`validate_php_syntax` em closure isolado** previne uso de `$this` ou variáveis locais, mas não previne side effects parse-time como `class Foo {}` ou `function bar() {}` — declarações são processadas durante o parse. Mitigação prática: closure scope previne acesso a variáveis externas; aceitar que se o código define funções globais, elas vão ficar definidas durante o save. Pra uso real isso é ok (admin já tinha capability de fazer isso).
- **Hook `register_post_status` no `init` cria janela** onde o status existe mas o user pode fazer get_posts pra outras prioridades de init que vieram antes. Aceitável — no ciclo normal nenhum código tenta read antes de priority 1.
- **Auto-hide do tab Snippets via Restrict Access**: o `current_user_can_access_plugin` do Core já cobre — quem é restringido não vê o tab. Mas a subpágina de edição também checa via `render_snippet_edit_page` — defense-in-depth duplicada (intencional).

## Dicas para Próximas Sessões
- **Pra debugar snippet quebrado**: adicionar `?wpat_safe_mode=1` na URL admin → snippets param de rodar nesse request. Snippet com fatal já vai estar em `wpat-error` automaticamente; vai pra lista, religa (clique no toggle), edita e corrige.
- **Pra testar single-use sem rebuild**: criar snippet single-use, ativar, recarregar admin → snippet rodou, meta `_wpat_executed=1`, status virou `draft`. Pra rodar de novo, editar e salvar (reset do meta no save).
- **Se for adicionar suporte a CSS/JS no futuro**: criar campo meta `_wpat_type` (php/css/js) e bifurcar o `execute_snippet` por tipo. Estrutura atual está preparada — CSS injetaria via `admin_head`/`wp_head`, JS via `admin_footer`/`wp_footer`, ambos respeitando o escopo já configurado.
- **CodeMirror pode falhar de inicializar** se outro plugin enfileira uma versão conflitante ou se `wp.codeEditor` não estiver definido. O fallback no `snippets-edit.js` adiciona classe `.fallback` no wrap e mantém o textarea funcional.
- **Brainstorming + plano + executing-plans em sequência foi efetivo aqui** — owner pré-autorizou execução, o que permitiu pular as checkpoints intermediárias do executing-plans (review entre batches). Em features mais arriscadas, manter os checkpoints.
