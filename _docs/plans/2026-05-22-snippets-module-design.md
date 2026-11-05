# Design — Módulo Snippets (Fase 4)

> **Data:** 22/05/2026
> **Status:** Aprovado pelo owner via brainstorming, pronto pra plano de implementação.
> **Versão alvo:** v0.6.0

## Objetivo

Implementar o módulo `Snippets` substituindo o placeholder atual. Gerenciador de snippets PHP estilo plugin Code Snippets — CRUD completo, executação com safe mode, persistência via CPT privado, organização por tags, import/export JSON. PHP **apenas** (CSS/JS/HTML descartados nesta fase).

## Decisões fixadas no brainstorm

| Tema | Decisão |
|---|---|
| Filosofia | Editor livre (cliente escreve seus próprios snippets), não biblioteca pré-feita |
| Tipos suportados | PHP apenas |
| Persistência | Custom Post Type privado `wpat_snippet` |
| Escopos por snippet | 4 modos: `everywhere`, `frontend`, `admin`, `single-use` |
| Crash protection | Safe mode automático + auto-desativação em fatal error |
| Extras | Tags (taxonomy), Import/Export JSON, Campo descrição, Toggle ON/OFF inline na lista |
| Layout UX | Lista no tab + página dedicada de edição (subpágina hidden) |

## 1. Modelo de Dados

### Custom Post Type `wpat_snippet`
- `public = false`, `show_ui = false`, `show_in_menu = false`, `exclude_from_search = true`
- `capability_type = 'post'` mas restrito via filtro `map_meta_cap` pra exigir `manage_options`
- Supports: `title`, `editor`, `excerpt`, `revisions`, `custom-fields`

### Status customizado `wpat-error`
Registrar via `register_post_status('wpat-error', ['public' => false, 'internal' => true])`. Snippet entra nesse status quando auto-desativado por fatal error.

### Campos
| Campo | Storage | Tipo | Notas |
|---|---|---|---|
| Título | `post_title` | string | Obrigatório (fallback "Snippet sem título") |
| Código PHP | `post_content` | text | Sem `<?php` (adicionado em runtime no eval) |
| Descrição | `post_excerpt` | text | Reaproveita campo nativo |
| Escopo | `meta: _wpat_scope` | enum | `everywhere`/`frontend`/`admin`/`single-use` |
| Erro última execução | `meta: _wpat_last_error` | string | Limpo quando snippet é re-ativado manualmente |
| Single-use executado | `meta: _wpat_executed` | bool | Marca quando single-use já rodou |
| Prioridade execução | `meta: _wpat_priority` | int | Default 10 |

### Taxonomy `wpat_snippet_tag`
- Não-hierárquica (igual `post_tag`)
- `public = false`, `show_ui = false` — gerenciada exclusivamente pelo nosso plugin

## 2. Engine de Execução

### Hooks de bootstrap
- `plugins_loaded` priority 10 → instanciar `WPAT_Snippets`
- `init` priority 1 → registrar CPT + taxonomy + status; carregar e executar snippets ativos

### Execução por snippet
```php
private function execute_snippet( WP_Post $snippet ) {
    if ( empty( $snippet->post_content ) ) return;

    set_transient( 'wpat_executing_snippet', $snippet->ID, 30 );

    try {
        eval( $snippet->post_content );
    } catch ( \Throwable $e ) {
        $this->record_error_and_deactivate( $snippet->ID, $e->getMessage() );
    }

    delete_transient( 'wpat_executing_snippet' );
}
```

### Crash protection (fatal error)
- `register_shutdown_function()` registrado no carregamento do módulo
- Se `error_get_last()` for `E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR` E transient `wpat_executing_snippet` existir → mover snippet pra `wpat-error`, gravar erro em `_wpat_last_error`, persistir transient `wpat_last_crash` por 1h pra exibir notice na próxima request admin.

### Safe mode (recuperação)
- Query string `?wpat_safe_mode=1` em URL admin → snippets não executam nesse request
- Banner amarelo no tab Snippets quando flag ativa
- Constante `WPAT_SAFE_MODE` definível em wp-config.php → snippets desabilitados site-wide até remoção

### Resolução de escopo
| Escopo | Roda quando |
|---|---|
| `everywhere` | sempre |
| `admin` | `is_admin() === true` |
| `frontend` | `!is_admin() && !wp_doing_ajax() && !wp_doing_cron()` |
| `single-use` | `is_admin() === true` E `_wpat_executed != true`; após executar, marca meta e muda status pra `draft` |

### Capability
Todos os endpoints e renders chamam `current_user_can('manage_options')` ou retornam `wp_die(403)`. Mesmo padrão de `WPAT_Core::current_user_can_access_plugin()` para respeitar Restrict Access do Utilities.

## 3. UI da Lista (tab Snippets)

### URL
`admin.php?page=wp-admin-toolkit&tab=snippets`

### Componentes
- Header: título "Snippets" + botão **+ Adicionar Novo** (link pra subpágina edit)
- Toolbar: busca live (filtro JS no client), filtro escopo (dropdown), filtro tag (dropdown)
- Tabela: checkbox bulk · Nome · Escopo (badge) · Tags · Toggle ON/OFF · Editar · Deletar
- Bulk actions: Ativar / Desativar / Exportar / Deletar
- Banner safe mode (condicional)
- Footer: campo "Importar JSON" + botão Importar

### Toggle inline
AJAX `wpat_toggle_snippet` muda `post_status` entre `publish` ↔ `draft` sem reload. Estados visuais:
- `publish` → toggle verde, snippet ativo
- `draft` → toggle off, snippet inativo
- `wpat-error` → toggle vermelho com badge "Erro", tooltip mostra `_wpat_last_error`. Religar volta pra `publish` e limpa o erro.

### Empty state
"Nenhum snippet criado ainda. Clique em 'Adicionar Novo' pra começar, ou importe um arquivo JSON."

### Estilo
Reaproveitar classes existentes (`.wpat-toggle`, `.wpat-button`, `.wpat-list`, etc.). Manter padrão Branda + accent violeta condicional ao Custom UI (sistema atual).

## 4. UI da Página de Edição

### URL
`admin.php?page=wp-admin-toolkit-snippet-edit&id=X` (editar) ou `?action=new` (novo)

### Registro
```php
add_submenu_page(
    null,                                    // parent slug NULL = hidden
    __( 'Editar Snippet', 'wp-admin-toolkit' ),
    '',
    'manage_options',
    'wp-admin-toolkit-snippet-edit',
    [ $this, 'render_edit_page' ]
);
```

### Componentes
- Link "← Voltar para Snippets"
- Título da página: "Editar Snippet" / "Novo Snippet"
- Campo Nome (text)
- CodeMirror modo PHP (via `wp_enqueue_code_editor( ['type' => 'application/x-httpd-php'] )`)
- Helper inline: "Não inclua a tag `<?php`"
- Campo Descrição (textarea)
- Radio Escopo (4 opções)
- Campo Tags (input separado por vírgula)
- Campo Prioridade (number, default 10)
- Botões: **Salvar** · **Salvar e Ativar** · **Deletar** · Cancelar
- Banner erro persistido (se snippet veio de `wpat-error`)

### Validação no save
1. Título não-vazio (fallback gerado)
2. Código não-vazio
3. **Parse check via `eval` em isolation**: try-catch ao redor de `eval('return; ' . $code)` — o `return` early aborta antes de executar, mas se houver `ParseError` na compilação, ele é lançado. Se erro → não salva, mostra mensagem.

### Flag dirty
JS marca form como dirty em qualquer mudança. Tentativa de sair sem salvar (botão Cancelar ou navegação) dispara `confirm("Descartar alterações?")`.

### Nonce dedicado
`wpat_snippet_edit_nonce` renderizado no form, verificado em `wpat_save_snippet` e `wpat_delete_snippet`.

## 5. Endpoints AJAX

| Action | Handler | Permissão | Descrição |
|---|---|---|---|
| `wpat_toggle_snippet` | `class-snippets.php` | `manage_options` | Alterna `post_status` publish/draft; limpa erro se reativando |
| `wpat_save_snippet` | `class-snippets.php` | `manage_options` | Cria ou atualiza snippet (com parse check). Retorna ID do post |
| `wpat_delete_snippet` | `class-snippets.php` | `manage_options` | Move pra trash (ou força delete via flag) |
| `wpat_bulk_snippets` | `class-snippets.php` | `manage_options` | Ativar/desativar/deletar lote por IDs |
| `wpat_export_snippets` | `class-snippets.php` | `manage_options` | Retorna JSON dos IDs selecionados (ou todos) |
| `wpat_import_snippets` | `class-snippets.php` | `manage_options` | Recebe upload JSON, valida estrutura, cria posts |

Todos: `check_ajax_referer('wpat_nonce', 'nonce')` + `current_user_can('manage_options')`.

## 6. Import / Export JSON

### Formato
```json
{
  "version": 1,
  "plugin": "wp-admin-toolkit",
  "exported_at": "2026-05-22T14:30:00Z",
  "snippets": [
    {
      "title": "Desabilitar Gutenberg",
      "code": "add_filter('use_block_editor_for_post', '__return_false');",
      "description": "Força editor clássico em todos os post types",
      "scope": "admin",
      "active": true,
      "tags": ["editor", "gutenberg"],
      "priority": 10
    }
  ]
}
```

### Export
- Botão "Exportar" na bulk action OU export individual via ação por linha
- Se nenhum selecionado → exporta tudo
- Server retorna `Content-Disposition: attachment; filename="wpat-snippets-YYYY-MM-DD.json"`

### Import
- Form `enctype="multipart/form-data"` no footer da lista
- Validações server: arquivo JSON válido, `version` reconhecido, `plugin === 'wp-admin-toolkit'`
- Cada snippet importado: criado com `post_status = 'draft'` por padrão (segurança — usuário ativa manualmente após revisar)
- Tags criadas se ainda não existirem
- Snippets com mesmo título: importados como cópia (`"Nome (importado)"`)
- Retorna resumo: "X snippets importados, Y ignorados (erros), Z duplicados"

## 7. Estrutura de Arquivos

```
files/
├── includes/
│   └── modules/
│       └── class-snippets.php          (substituir placeholder atual)
├── templates/
│   └── partials/
│       ├── snippets.php                (substituir placeholder — vira lista)
│       └── snippet-edit.php            (novo — página de edição)
├── assets/
│   ├── css/
│   │   └── snippets.css                (novo — estilos da lista + editor)
│   └── js/
│       ├── snippets-list.js            (novo — toggle inline, bulk, busca, import/export)
│       └── snippets-edit.js            (novo — CodeMirror + dirty flag + save)
```

### Integração com Core
- `WPAT_Core::add_admin_menu()` ganha `add_submenu_page(null, ...)` pra rota de edição
- `WPAT_Core::enqueue_admin_assets()` enqueueia `snippets.css` e o JS apropriado conforme `$_GET['page']` e `$_GET['tab']`
- `wp_enqueue_code_editor( ['type' => 'application/x-httpd-php'] )` chamado no enqueue da edit page

### Autoloader
A convenção `WPAT_Snippets → class-snippets.php` já está mapeada. Zero mudanças no autoloader.

### Uninstall
`uninstall.php` ganha:
- `delete_post` em loop pra todos os posts `wpat_snippet`
- `wp_delete_term` em loop pra todos os termos `wpat_snippet_tag`
- `delete_transient` pra `wpat_executing_snippet` e `wpat_last_crash`

## 8. Atualização da Documentação

Após implementação:
- `_docs/CONTEXTO.md` — atualizar status (Fase 4 → ✅), mover Snippets de "Placeholder" pra "✅", listar features
- `_docs/SCRIPTS-LOGIC.md` — adicionar seção completa do módulo Snippets (hooks, AJAX, options/CPT contract)
- `_docs/CHANGELOG.md` — entrada v0.6.0 "Adicionado: módulo Snippets"
- `_docs/MEMORIA.md` — sessão nova com decisões de design (eval safety, CPT vs option, etc.)

## 9. Estratégia de Testes Manuais

Sem suite automatizada (projeto é vanilla WP plugin, validação manual). Cenários críticos:
1. CRUD: criar, editar, salvar, deletar snippet trivial (ex: `add_action('wp_footer', function() { echo '<!-- test -->'; });`)
2. Toggle inline ON/OFF — verificar que `post_status` muda e snippet realmente para de executar
3. Cada escopo: criar 4 snippets (um por escopo), verificar onde rodam (echo em log, view-source no front, etc.)
4. Crash protection: criar snippet com `trigger_error('test', E_USER_ERROR)` E com fatal real (`undefined_function()`) — verificar auto-desativação + `_wpat_last_error` gravado
5. Safe mode: snippet quebrando o admin → URL com `?wpat_safe_mode=1` deve abrir admin OK
6. Parse error no save: digitar PHP sintaticamente inválido → save deve rejeitar
7. Single-use: criar, ativar, verificar que roda 1× e fica em draft
8. Tags: criar com 2-3 tags, verificar filtro funcionando
9. Import/export: exportar 3 snippets, deletar, importar de volta — todos voltam (como draft)
10. Capability: tentar URL `admin.php?page=wp-admin-toolkit-snippet-edit&id=X` como subscriber → wp_die 403

## 10. Riscos Identificados e Mitigações

| Risco | Mitigação |
|---|---|
| `eval()` reputation/segurança | Capability `manage_options` restringe a admins; safe mode + crash protection mitigam acidente |
| Snippet quebra durante save AJAX | Parse check antes de UPDATE evita persistir código quebrado |
| Snippet fatal no `init` mata `wp-admin` | Safe mode via query string + via constante `WPAT_SAFE_MODE` em wp-config |
| Conflito de hooks entre snippets | Prioridade configurável; documentar no UI helper |
| Import de JSON malicioso | Validar estrutura + sempre importar como `draft` (usuário revisa antes de ativar) |
| `wpat_executing_snippet` transient não-atômico | Aceitável — race conditions em snippet execution são raras; pior caso desativa snippet errado, user reativa manualmente |
| Multisite não testado | Documentar como "single-site only" no MEMORIA |

## 11. Fora de Escopo (não fazer agora)

- Snippets CSS/JS/HTML — descartado pelo owner
- Biblioteca de snippets pré-feitos (versão híbrida) — descartado
- Auto-save com debounce — PHP merece save manual
- Edição inline acordeão — descartado (Approach B)
- Suporte multisite — não testado
- Compartilhamento entre sites via cloud — fora de escopo
- Versionamento detalhado / revisions UI — CPT já suporta nativamente, mas UI dedicada fica pra futuro
