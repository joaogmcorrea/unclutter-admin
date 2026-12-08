<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- template incluído dentro de um método (WPAT_Core::render_admin_page): as variáveis são locais, não globais.
/**
 * Template principal da página de administração
 */

if (!defined('ABSPATH')) {
    exit;
}
?>

<div class="wpat-wrap">
    <!-- Sidebar -->
    <div class="wpat-sidebar">
        <div class="wpat-sidebar-header">
            <h1><?php esc_html_e('WP Admin Toolkit', 'wp-admin-toolkit'); ?></h1>
        </div>

        <nav class="wpat-nav">
            <?php foreach ($tabs as $tab_key => $tab) : ?>
                <a href="<?php echo esc_url(admin_url('admin.php?page=wp-admin-toolkit&tab=' . $tab_key)); ?>"
                   class="wpat-nav-item <?php echo $current_tab === $tab_key ? 'active' : ''; ?>">
                    <span class="dashicons <?php echo esc_attr($tab['icon']); ?>"></span>
                    <span><?php echo esc_html($tab['title']); ?></span>
                </a>
            <?php endforeach; ?>
        </nav>
    </div>

    <!-- Content -->
    <div class="wpat-content">
        <!-- Header -->
        <div class="wpat-header">
            <div class="wpat-header-title">
                <?php // O Core já valida ?tab= contra $tabs; o ?? é só defesa se o template for incluído por outro caminho. ?>
                <h2><?php echo esc_html($tabs[$current_tab]['title'] ?? ''); ?></h2>
            </div>
        </div>

        <!-- Main Content -->
        <div class="wpat-main">
            <?php
            switch ($current_tab) {
                case 'admin-panel':
                    include WPAT_PATH . 'templates/partials/admin-panel.php';
                    break;
                case 'menu-editor':
                    include WPAT_PATH . 'templates/partials/menu-editor.php';
                    break;
                case 'utilities':
                    include WPAT_PATH . 'templates/partials/utilities.php';
                    break;
                case 'security':
                    include WPAT_PATH . 'templates/partials/security.php';
                    break;
                case 'images':
                    include WPAT_PATH . 'templates/partials/images.php';
                    break;
                case 'logs':
                    include WPAT_PATH . 'templates/partials/logs.php';
                    break;
                case 'snippets':
                    if (WPAT_Core::has_snippets()) {
                        include WPAT_PATH . 'templates/partials/snippets.php';
                    }
                    break;
            }
            ?>
        </div>
    </div>
</div>
