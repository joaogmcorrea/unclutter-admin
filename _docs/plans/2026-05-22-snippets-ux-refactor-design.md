# Design — Refactor UX do módulo Snippets (v0.7.0)

> **Data:** 22/05/2026
> **Status:** Aprovado pelo owner.
> **Motivação:** owner relatou que (a) introduzir uma subpágina custom + padrão de salvamento próprio gerou confusão; (b) os dois botões "Salvar" e "Salvar e Ativar" não deixam claro o que faz cada um.

## Objetivo

Migrar a edição/criação de snippets do nosso template custom (`snippet-edit.php` + AJAX `wpat_save_snippet`) para o **editor nativo do WP** (`post.php`/`post-new.php` com `show_ui = true` no CPT). Isso elimina o "novo local" e o "padrão de salvamento próprio", trazendo:

1. **Save familiar do WP**: botão único dinâmico — "Salvar Rascunho" + "Publicar" quando draft, "Atualizar" quando publish.
2. **URLs nativas**: `post-new.php?post_type=wpat_snippet` (novo) e `post.php?post=X&action=edit` (editar).
3. **Revisions, autosave, trash nativos** — features de graça.
4. **Lixeira nativa** em vez de delete imediato (reversível).

Mantemos a **lista custom** no tab Snippets — ela tem features (toggle inline, busca live, filtros, bulk com export/import) que a list table nativa do WP não tem.

## Mudanças no CPT

```php
register_post_type( 'wpat_snippet', [
    'public'              => false,
    'show_ui'             => true,            // ← mudou
    'show_in_menu'        => false,           // continua escondido do menu lateral
    'show_in_admin_bar'   => false,           // novo: não polui +Novo
    'show_in_nav_menus'   => false,
    'show_in_rest'        => false,
    'exclude_from_search' => true,
    'has_archive'         => false,
    'rewrite'             => false,
    'capability_type'     => 'post',
    'map_meta_cap'        => true,
    'supports'            => [ 'title', 'excerpt', 'revisions', 'custom-fields' ], // sem 'editor'
    ...
] );
```

`editor` é removido do supports porque PHP em Gutenberg/Classic não faz sentido. Em vez disso, usamos uma metabox custom com CodeMirror.

## Metaboxes

Registradas via hook `add_meta_boxes_wpat_snippet`.

### 1. Código PHP (main)
```php
add_meta_box(
    'wpat_snippet_code',
    __( 'Código PHP', 'wp-admin-toolkit' ),
    [ $this, 'render_code_metabox' ],
    'wpat_snippet',
    'normal',
    'high'
);
```
- Textarea `name="wpat_snippet_code"` com valor do `post_content`.
- `wp_enqueue_code_editor()` inicializa CodeMirror em modo PHP.
- Helper "Não inclua a tag `<?php`" abaixo.

### 2. Configuração do Snippet (sidebar)
```php
add_meta_box(
    'wpat_snippet_config',
    __( 'Configuração', 'wp-admin-toolkit' ),
    [ $this, 'render_config_metabox' ],
    'wpat_snippet',
    'side',
    'default'
);
```
- Radio escopo: `everywhere` / `frontend` / `admin` / `single-use`.
- Input number prioridade (default 10).
- Salva nas metas `_wpat_scope` e `_wpat_priority`.

### 3. Erro de Execução (sidebar, condicional)
```php
add_meta_box(
    'wpat_snippet_error',
    __( '⚠️ Erro de Execução', 'wp-admin-toolkit' ),
    [ $this, 'render_error_metabox' ],
    'wpat_snippet',
    'side',
    'high'
);
```
- Só renderizada se `post_status === 'wpat-error'`.
- Mostra `_wpat_last_error` em `<code>`.
- Helper: "Corrija o código e clique em Atualizar — religar o snippet limpa o erro automaticamente."

### 4. Descrição (excerpt nativo)
Habilitado via `supports = ['..', 'excerpt']`. WP renderiza a metabox de Excerpt sozinho. Editamos o label via filter `gettext` se necessário (pra trocar "Trecho" por "Descrição").

### 5. Tags (taxonomy nativa)
Já registrada (`wpat_snippet_tag`). Quando `show_ui = true` no CPT, WP renderiza a metabox de tags sozinho. Vamos atualizar a config da taxonomy:
```php
register_taxonomy( 'wpat_snippet_tag', 'wpat_snippet', [
    'public'       => false,
    'show_ui'      => true,        // ← mudou (era false)
    'show_admin_column' => false,
    'show_in_menu' => false,
    'hierarchical' => false,
    ...
] );
```

## Save (a parte que resolve a dor)

### Botões nativos do WP
- **Snippet `draft`** → caixa "Publicar" com dois botões: **Salvar Rascunho** (mantém draft) e **Publicar** (muda pra publish).
- **Snippet `publish`** → botão **Atualizar** + link "Mudar para rascunho".
- **Snippet `wpat-error`** → botão **Atualizar**. Status é tratado como "publish" pelo WP pra UI mas filtrado pela nossa engine (que só executa `publish`).

Como `wpat-error` não está na lista de statuses "públicos" reconhecidos pelo WP no edit screen, vamos:
1. **Adicionar filter `post_states`** pra mostrar "Erro" como label de status na lista nativa.
2. **No save**: se o user salvar um snippet que estava em `wpat-error`, o save normal (via metabox) substituirá esse status pelo novo (`draft` ou `publish` que o user escolheu). Resultado: religou.

### Hook de save
```php
add_action( 'save_post_wpat_snippet', [ $this, 'save_metaboxes' ], 10, 2 );

public function save_metaboxes( $post_id, $post ) {
    // Skip autosave, revision, etc.
    if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) return;
    if ( wp_is_post_revision( $post_id ) ) return;
    if ( wp_is_post_autosave( $post_id ) ) return;
    if ( ! current_user_can( 'edit_post', $post_id ) ) return;
    if ( ! isset( $_POST['wpat_snippet_metaboxes_nonce'] ) ) return;
    if ( ! wp_verify_nonce( $_POST['wpat_snippet_metaboxes_nonce'], 'wpat_snippet_metaboxes' ) ) return;

    // 1. Pega o código da nossa metabox
    $code = isset( $_POST['wpat_snippet_code'] ) ? wp_unslash( $_POST['wpat_snippet_code'] ) : '';

    // 2. Valida sintaxe
    $syntax_check = $this->validate_php_syntax( $code );
    if ( $syntax_check !== true ) {
        // Guarda erro em transient pro notice mostrar; força draft
        set_transient( 'wpat_syntax_error_' . $post_id, $syntax_check, 60 );

        remove_action( 'save_post_wpat_snippet', [ $this, 'save_metaboxes' ], 10 );
        wp_update_post( [
            'ID'           => $post_id,
            'post_status'  => 'draft',
            'post_content' => $code, // salva o código quebrado pra user corrigir
        ] );
        add_action( 'save_post_wpat_snippet', [ $this, 'save_metaboxes' ], 10, 2 );
    } else {
        // Sintaxe OK — persiste o code
        remove_action( 'save_post_wpat_snippet', [ $this, 'save_metaboxes' ], 10 );
        wp_update_post( [
            'ID'           => $post_id,
            'post_content' => $code,
        ] );
        add_action( 'save_post_wpat_snippet', [ $this, 'save_metaboxes' ], 10, 2 );
    }

    // 3. Salva metas (escopo, prioridade)
    $valid_scopes = [ 'everywhere', 'frontend', 'admin', 'single-use' ];
    $scope = isset( $_POST['wpat_snippet_scope'] ) && in_array( $_POST['wpat_snippet_scope'], $valid_scopes, true )
        ? $_POST['wpat_snippet_scope']
        : 'everywhere';
    update_post_meta( $post_id, '_wpat_scope', $scope );

    $priority = isset( $_POST['wpat_snippet_priority'] ) ? (int) $_POST['wpat_snippet_priority'] : 10;
    update_post_meta( $post_id, '_wpat_priority', $priority );

    // 4. Limpa erro se status virou publish (snippet religado)
    if ( $post->post_status === 'publish' && $syntax_check === true ) {
        delete_post_meta( $post_id, '_wpat_last_error' );
    }

    // 5. Reset single-use executed flag
    if ( $scope === 'single-use' ) {
        delete_post_meta( $post_id, '_wpat_executed' );
    }
}
```

### Redirect com erro
Quando há erro de sintaxe, adicionamos query var no redirect:
```php
add_filter( 'redirect_post_location', function( $location, $post_id ) {
    if ( get_transient( 'wpat_syntax_error_' . $post_id ) ) {
        $location = add_query_arg( 'wpat_syntax_error', '1', $location );
    }
    return $location;
}, 10, 2 );
```

E o notice:
```php
add_action( 'admin_notices', function() {
    if ( empty( $_GET['wpat_syntax_error'] ) ) return;
    $post_id = get_the_ID();
    $error = get_transient( 'wpat_syntax_error_' . $post_id );
    if ( ! $error ) return;
    echo '<div class="notice notice-error is-dismissible"><p><strong>'
       . esc_html__( 'Erro de sintaxe PHP — snippet salvo como rascunho:', 'wp-admin-toolkit' )
       . '</strong> <code>' . esc_html( $error ) . '</code></p></div>';
    delete_transient( 'wpat_syntax_error_' . $post_id );
} );
```

## Lista — pequenos ajustes

Em `templates/partials/snippets.php`:
- Botão "Adicionar Novo" → `admin_url( 'post-new.php?post_type=wpat_snippet' )`
- Link "Editar" do nome → `get_edit_post_link( $s->ID )`

Resto da lista (toggle inline, busca, filtros, bulk, import/export) **permanece exatamente como está** — features valiosas que o WP nativo não oferece.

## Endpoints AJAX

### Removidos
- `wpat_save_snippet` — save agora é via WP nativo.

### Mantidos
- `wpat_toggle_snippet` (toggle inline na lista)
- `wpat_delete_snippet` (lixeira individual na lista — mantém UX rápida; lixeira nativa segue funcionando via WP)
- `wpat_bulk_snippets`
- `wpat_export_snippets`
- `wpat_import_snippets`

## Arquivos afetados

### Modify
- `files/includes/modules/class-snippets.php` — CPT config + remove `ajax_save_snippet` + adiciona metaboxes + save_post hook + redirect/notice
- `files/includes/class-core.php` — remove `add_submenu_page(null, ...)`, remove `render_snippet_edit_page`, ajusta `enqueue_admin_assets` (CodeMirror agora carrega nas telas nativas do CPT)
- `files/templates/partials/snippets.php` — links "Adicionar Novo" e "Editar" usam URLs nativas
- `files/assets/css/snippets.css` — remove estilos `.wpat-snippet-edit*`, adiciona estilos compactos pras metaboxes

### Delete
- `files/templates/partials/snippet-edit.php` (não usado mais)
- `files/assets/js/snippets-edit.js` (não usado mais)

### Docs
- `_docs/CHANGELOG.md` — entrada `[0.7.0]`
- `_docs/CONTEXTO.md` — status v0.7.0
- `_docs/SCRIPTS-LOGIC.md` — seção Snippets atualizada (hooks novos, ajax removido)
- `_docs/MEMORIA.md` — sessão 17 com lições

## Versionamento

`v0.7.0` — minor (mudança UX significativa, mas não-breaking pra usuário final; snippets existentes funcionam normalmente).

## Riscos / Trade-offs

- **Snippets em `wpat-error` no edit screen do WP**: WP não conhece esse status. Esperado: a caixa "Publicar" provavelmente mostra "Rascunho" como status atual (porque `wpat-error` cai em "outros" e o WP escolhe um fallback). Aceitável — o user vê a metabox de "Erro de Execução" + sabe que salvar religa. Pode precisar de ajuste fino se a UX ficar estranha.
- **Validação de sintaxe via redirect**: feedback é um page reload depois (não instantâneo como era no AJAX). Mas é o padrão WP — aceitável.
- **Lixeira em vez de delete permanente** (via WP nativo): mais seguro, mas snippets "deletados" continuam ocupando espaço em `wp_posts` até a lixeira ser esvaziada. Trade-off aceito.
- **Excerpt como Descrição**: WP renderiza com label "Trecho". Vou trocar pra "Descrição" via filter `gettext_with_context` se for trivial.
