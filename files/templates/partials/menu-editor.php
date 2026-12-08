<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- template incluído dentro de um método (WPAT_Core::render_admin_page): as variáveis são locais, não globais.
/**
 * Template: Menu Editor Avançado com Grupos Colapsáveis
 */

if (!defined('ABSPATH')) {
    exit;
}

// Verificar estado do Smart Rename
$is_smart_enabled = get_option('wpat_smart_rename_enabled', false);

if ($is_smart_enabled) {
    $menu_options = get_option('wpat_menu_editor_smart', []);
} else {
    $menu_options = get_option('wpat_menu_editor', []);
}

$apply_to_roles = $menu_options['apply_to_roles'] ?? [];
// Lista vazia = todos os tipos de usuário, inclusive os criados depois ("Todos").
// Uma lista antiga com todas as roles de hoje também aparece como "Todos".
$apply_to_all = empty($apply_to_roles) || !array_diff(array_keys($roles), (array) $apply_to_roles);
?>

<!-- Toggle Smart Renaming (não controla mais a visibilidade do editor) -->
<div class="wpat-section">
    <div class="wpat-row">
        <div class="wpat-col-left">
            <h4><?php esc_html_e('Smart Renaming', 'unclutter-admin'); ?></h4>
            <p><?php esc_html_e('Ative para reorganizar automaticamente o menu em grupos lógicos: SITE, LOJA, BLOG, PLUGINS e CONFIGURAÇÕES. Quando desligado, o editor mostra a lista plana atual do menu e você pode reordenar/renomear/ocultar livremente.', 'unclutter-admin'); ?></p>
            <p class="menu-editor-mode-note"><?php esc_html_e('Cada modo guarda as suas próprias personalizações (ordem, nomes, ícones, itens ocultos e links): o que você muda num modo não aparece no outro. Na primeira vez que o Smart Renaming é ligado, ele herda os nomes, ícones, ocultos e links do modo plano.', 'unclutter-admin'); ?></p>
        </div>
        <div class="wpat-col-right">
            <label class="wpat-toggle">
                <input type="checkbox"
                       id="smart_rename_enabled"
                       name="smart_rename_enabled"
                       value="1"
                       <?php checked($is_smart_enabled); ?>>
                <span class="wpat-toggle-slider"></span>
                <span class="wpat-toggle-label"><?php esc_html_e('Ativar Smart Renaming', 'unclutter-admin'); ?></span>
            </label>
        </div>
    </div>
</div>

<!-- Editor (sempre visível, modo controlado por Smart Renaming) -->
<div id="menu-editor-content" data-mode="<?php echo $is_smart_enabled ? 'grouped' : 'flat'; ?>">

    <!-- Editor -->
    <div class="wpat-section">
        <div class="wpat-row">
            <div class="wpat-col-left">
                <h4><?php esc_html_e('Itens do Menu', 'unclutter-admin'); ?></h4>
                <p><?php esc_html_e('Arraste para reordenar. Clique duplo para editar títulos. As alterações são salvas automaticamente; o menu lateral mostra o resultado quando a página é recarregada.', 'unclutter-admin'); ?></p>
            </div>
            <div class="wpat-col-right">

                <!-- Toolbar -->
                <div class="menu-editor-toolbar">
                    <div class="toolbar-left">
                        <button type="button" class="button menu-editor-grouped-only" id="add-new-group">
                            <span class="dashicons dashicons-plus-alt"></span>
                            <?php esc_html_e('Novo Grupo', 'unclutter-admin'); ?>
                        </button>
                        <button type="button" class="button" id="add-new-item">
                            <span class="dashicons dashicons-plus"></span>
                            <?php esc_html_e('Novo Link', 'unclutter-admin'); ?>
                        </button>
                        <button type="button" class="button menu-editor-grouped-only menu-editor-expand-all" title="<?php esc_attr_e('Expandir todos', 'unclutter-admin'); ?>">
                            <span class="dashicons dashicons-arrow-down-alt2"></span>
                        </button>
                        <button type="button" class="button menu-editor-grouped-only menu-editor-collapse-all" title="<?php esc_attr_e('Colapsar todos', 'unclutter-admin'); ?>">
                            <span class="dashicons dashicons-arrow-up-alt2"></span>
                        </button>
                    </div>
                    <div class="toolbar-right">
                        <span class="menu-editor-status" id="menu-editor-status" aria-live="polite"></span>
                        <button type="button" class="button" id="menu-editor-refresh-sidebar" style="display:none;" title="<?php esc_attr_e('Recarrega a página para o menu lateral mostrar as alterações salvas', 'unclutter-admin'); ?>">
                            <span class="dashicons dashicons-update"></span>
                            <?php esc_html_e('Atualizar menu lateral', 'unclutter-admin'); ?>
                        </button>
                        <button type="button" class="button menu-editor-reset">
                            <?php esc_html_e('Restaurar', 'unclutter-admin'); ?>
                        </button>
                    </div>
                </div>

                <!-- Container de Grupos -->
                <div id="menu-editor-container">
                    <div class="menu-editor-loading">
                        <span class="spinner is-active"></span>
                        <?php esc_html_e('Carregando menu...', 'unclutter-admin'); ?>
                    </div>
                </div>

                <!-- Lista de Grupos (modo Smart Renaming) -->
                <div id="menu-groups-list" class="menu-groups-list" style="display:none;"></div>

                <!-- Lista plana (modo flat) e ungrouped (modo grouped) -->
                <div id="ungrouped-items" class="ungrouped-items-container" style="display:none;">
                    <h5 class="menu-editor-grouped-only"><?php esc_html_e('Itens Não Agrupados', 'unclutter-admin'); ?></h5>
                    <p class="description menu-editor-grouped-only"><?php esc_html_e('No menu lateral, ficam no fim, sob o grupo OUTROS. Arraste para um grupo para organizá-los.', 'unclutter-admin'); ?></p>
                    <ul id="ungrouped-items-list" class="menu-items-sortable"></ul>
                </div>

            </div>
        </div>
    </div>
    
    <!-- Aplicar para Roles -->
    <div class="wpat-section">
        <div class="wpat-row">
            <div class="wpat-col-left">
                <h4><?php esc_html_e('Aplicar Para', 'unclutter-admin'); ?></h4>
                <p><?php esc_html_e('Selecione os tipos de usuário que verão o menu customizado. "Todos" inclui os tipos de usuário criados depois.', 'unclutter-admin'); ?></p>
            </div>
            <div class="wpat-col-right">
                <div class="wpat-checkbox-grid" id="menu-editor-roles">
                    <label class="wpat-checkbox wpat-checkbox-all">
                        <input type="checkbox" id="menu_apply_roles_all" <?php checked($apply_to_all); ?>>
                        <span class="wpat-checkbox-mark"></span>
                        <span class="wpat-checkbox-label"><strong><?php esc_html_e('Todos', 'unclutter-admin'); ?></strong></span>
                    </label>
                    <?php foreach ($roles as $role_key => $role_name): ?>
                    <label class="wpat-checkbox">
                        <input type="checkbox" 
                               name="menu_apply_roles[]" 
                               value="<?php echo esc_attr($role_key); ?>"
                               <?php checked($apply_to_all || in_array($role_key, $apply_to_roles)); ?>>
                        <span class="wpat-checkbox-mark"></span>
                        <span class="wpat-checkbox-label"><?php echo esc_html(translate_user_role($role_name)); ?></span>
                    </label>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    </div>
    
</div>

<!-- Modal: Novo Grupo -->
<div id="modal-new-group" class="menu-editor-modal" style="display:none;">
    <div class="modal-content">
        <div class="modal-header">
            <h3><?php esc_html_e('Novo Grupo', 'unclutter-admin'); ?></h3>
            <button type="button" class="modal-close">&times;</button>
        </div>
        <div class="modal-body">
            <div class="modal-field">
                <label><?php esc_html_e('Nome do Grupo', 'unclutter-admin'); ?></label>
                <input type="text" id="new-group-name" placeholder="Ex: MARKETING">
            </div>
            <div class="modal-field">
                <label><?php esc_html_e('Ícone', 'unclutter-admin'); ?></label>
                <div class="icon-picker-trigger" data-target="new-group-icon">
                    <span class="dashicons dashicons-admin-generic"></span>
                    <span class="icon-name">dashicons-admin-generic</span>
                </div>
                <input type="hidden" id="new-group-icon" value="dashicons-admin-generic">
            </div>
        </div>
        <div class="modal-footer">
            <button type="button" class="button modal-cancel"><?php esc_html_e('Cancelar', 'unclutter-admin'); ?></button>
            <button type="button" class="button button-primary" id="confirm-new-group"><?php esc_html_e('Criar Grupo', 'unclutter-admin'); ?></button>
        </div>
    </div>
</div>

<!-- Modal: Novo Item -->
<div id="modal-new-item" class="menu-editor-modal" style="display:none;">
    <div class="modal-content">
        <div class="modal-header">
            <h3><?php esc_html_e('Novo Link', 'unclutter-admin'); ?></h3>
            <button type="button" class="modal-close">&times;</button>
        </div>
        <div class="modal-body">
            <div class="modal-field">
                <label><?php esc_html_e('Título', 'unclutter-admin'); ?></label>
                <input type="text" id="new-item-title" placeholder="Ex: Google Analytics">
            </div>
            <div class="modal-field">
                <label><?php esc_html_e('Destino', 'unclutter-admin'); ?></label>
                <select id="new-item-target">
                    <option value=""><?php esc_html_e('-- Selecione uma página --', 'unclutter-admin'); ?></option>
                    <optgroup label="<?php esc_attr_e('Páginas do Admin', 'unclutter-admin'); ?>" id="admin-pages-optgroup">
                        <!-- Preenchido via JS -->
                    </optgroup>
                    <option value="custom"><?php esc_html_e('URL Personalizada', 'unclutter-admin'); ?></option>
                </select>
            </div>
            <div class="modal-field" id="field-custom-url" style="display:none;">
                <label><?php esc_html_e('URL Personalizada', 'unclutter-admin'); ?></label>
                <input type="text" id="new-item-url" placeholder="https://...">
            </div>
            <div class="modal-field">
                <label><?php esc_html_e('Ícone', 'unclutter-admin'); ?></label>
                <div class="icon-picker-trigger" data-target="new-item-icon">
                    <span class="dashicons dashicons-admin-links"></span>
                    <span class="icon-name">dashicons-admin-links</span>
                </div>
                <input type="hidden" id="new-item-icon" value="dashicons-admin-links">
            </div>
        </div>
        <div class="modal-footer">
            <button type="button" class="button modal-cancel"><?php esc_html_e('Cancelar', 'unclutter-admin'); ?></button>
            <button type="button" class="button button-primary" id="confirm-new-item"><?php esc_html_e('Adicionar', 'unclutter-admin'); ?></button>
        </div>
    </div>
</div>

<!-- Modal: Editar Item -->
<div id="modal-edit-item" class="menu-editor-modal" style="display:none;">
    <div class="modal-content">
        <div class="modal-header">
            <h3><?php esc_html_e('Editar Item', 'unclutter-admin'); ?></h3>
            <button type="button" class="modal-close">&times;</button>
        </div>
        <div class="modal-body">
            <div class="modal-field">
                <label><?php esc_html_e('Título', 'unclutter-admin'); ?></label>
                <input type="text" id="edit-item-title">
            </div>
            <div class="modal-field">
                <label><?php esc_html_e('Ícone', 'unclutter-admin'); ?></label>
                <div class="icon-picker-trigger" data-target="edit-item-icon">
                    <span class="dashicons dashicons-admin-generic"></span>
                    <span class="icon-name">dashicons-admin-generic</span>
                </div>
                <input type="hidden" id="edit-item-icon" value="">
            </div>
            <input type="hidden" id="edit-item-slug">
        </div>
        <div class="modal-footer">
            <button type="button" class="button modal-cancel"><?php esc_html_e('Cancelar', 'unclutter-admin'); ?></button>
            <button type="button" class="button button-primary" id="confirm-edit-item"><?php esc_html_e('Salvar', 'unclutter-admin'); ?></button>
        </div>
    </div>
</div>

<!-- Modal: Icon Picker -->
<div id="modal-icon-picker" class="menu-editor-modal" style="display:none;">
    <div class="modal-content modal-large">
        <div class="modal-header">
            <h3><?php esc_html_e('Selecionar Ícone', 'unclutter-admin'); ?></h3>
            <button type="button" class="modal-close">&times;</button>
        </div>
        <div class="modal-body">
            <div class="icon-search">
                <input type="text" id="icon-search-input" placeholder="<?php esc_attr_e('Buscar ícone...', 'unclutter-admin'); ?>">
            </div>
            <div class="icon-grid" id="icon-grid">
                <?php foreach (WPAT_Menu_Editor::get_dashicons() as $icon): ?>
                <div class="icon-option" data-icon="<?php echo esc_attr($icon); ?>">
                    <span class="dashicons <?php echo esc_attr($icon); ?>"></span>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
</div>

<!-- Modal: Ocultar por Role -->
<div id="modal-hide-roles" class="menu-editor-modal" style="display:none;">
    <div class="modal-content">
        <div class="modal-header">
            <h3><?php esc_html_e('Ocultar para Roles', 'unclutter-admin'); ?></h3>
            <button type="button" class="modal-close">&times;</button>
        </div>
        <div class="modal-body">
            <p id="hide-roles-description"><?php esc_html_e('Selecione os tipos de usuário que NÃO verão este item:', 'unclutter-admin'); ?></p>
            <div class="wpat-checkbox-grid">
                <label class="wpat-checkbox wpat-checkbox-all">
                    <input type="checkbox" id="hide_roles_all">
                    <span class="wpat-checkbox-mark"></span>
                    <span class="wpat-checkbox-label"><strong><?php esc_html_e('Todos', 'unclutter-admin'); ?></strong></span>
                </label>
            </div>
            <div class="wpat-checkbox-grid" id="hide-roles-list">
                <?php foreach ($roles as $role_key => $role_name): ?>
                <label class="wpat-checkbox">
                    <input type="checkbox" name="hide_roles[]" value="<?php echo esc_attr($role_key); ?>">
                    <span class="wpat-checkbox-mark"></span>
                    <span class="wpat-checkbox-label"><?php echo esc_html(translate_user_role($role_name)); ?></span>
                </label>
                <?php endforeach; ?>
            </div>
            <!-- Regra (espelha o contrato do PHP, ver fillHideRolesModal/readHideRolesModal no admin.js):
                 "Todos" (ou todas marcadas) = oculto pra todos, inclusive tipos de usuário criados depois. -->
            <p class="description"><?php esc_html_e('"Todos" = oculto para todo mundo, inclusive tipos de usuário criados depois. Nenhum marcado = visível para todos.', 'unclutter-admin'); ?></p>
            <!-- Apenas um dos dois fica preenchido por vez: slug = item; group-id = grupo inteiro. -->
            <input type="hidden" id="hide-roles-item-slug">
            <input type="hidden" id="hide-roles-group-id">
        </div>
        <div class="modal-footer">
            <button type="button" class="button modal-cancel"><?php esc_html_e('Cancelar', 'unclutter-admin'); ?></button>
            <button type="button" class="button button-primary" id="confirm-hide-roles"><?php esc_html_e('Aplicar', 'unclutter-admin'); ?></button>
        </div>
    </div>
</div>
