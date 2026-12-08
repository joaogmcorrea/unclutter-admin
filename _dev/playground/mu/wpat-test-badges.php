<?php
/**
 * Plugin Name: WPAT Test Badges (somente local, modo --woo)
 * Description: Menus de teste com badge aninhado, no formato do WooCommerce/core e de plugins de pedidos. NÃO faz parte do plugin.
 */

$wpat_test_host = $_SERVER['HTTP_HOST'] ?? '';
if ( ! in_array( $wpat_test_host, [ '127.0.0.1:9400', 'localhost:9400' ], true ) ) {
	return;
}

add_action( 'admin_menu', function () {
	// Menu de topo com badge aninhado (formato do plugin "Pedidos" do Contei e do WooCommerce).
	add_menu_page(
		'Pedidos Teste',
		'Pedidos Teste <span class="awaiting-mod count-27"><span class="processing-count">27</span></span>',
		'manage_options',
		'wpat-test-pedidos',
		function () { echo '<div class="wrap"><h1>Pedidos Teste</h1></div>'; },
		'dashicons-clipboard',
		56
	);
	// Badge no formato do core para atualizações (update-plugins, sem awaiting-mod).
	add_menu_page(
		'Avisos Teste',
		'Avisos Teste <span class="update-plugins count-3"><span class="plugin-count">3</span></span>',
		'manage_options',
		'wpat-test-avisos',
		function () { echo '<div class="wrap"><h1>Avisos Teste</h1></div>'; },
		'dashicons-megaphone',
		81
	);
	// Ícone SVG em data URI com fill branco (formato do WP Mail Logging): no sidebar o
	// wp.svgPainter repinta; no editor precisa aparecer sobre fundo branco.
	add_menu_page(
		'SVG Teste',
		'SVG Teste',
		'manage_options',
		'wpat-test-svg',
		function () { echo '<div class="wrap"><h1>SVG Teste</h1></div>'; },
		'data:image/svg+xml;base64,' . base64_encode( '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20"><path fill="#fff" d="M2 4h16v12H2z M4 6l6 5 6-5" stroke="none"/></svg>' ),
		82
	);
} );

// Menus "instalados depois" (teste da classificação de itens novos do Smart Renaming).
// Liga com ?wpat_test_dump=setopt&name=wpat_test_extra&key=cpt&val=1 (ou key=plugin).
add_action( 'init', function () {
	$o = (array) get_option( 'wpat_test_extra', [] );
	if ( ! empty( $o['cpt'] ) ) {
		register_post_type( 'portfolio', [ 'label' => 'Portfólio', 'public' => true, 'show_ui' => true, 'menu_icon' => 'dashicons-portfolio' ] );
	}
} );
add_action( 'admin_menu', function () {
	$o = (array) get_option( 'wpat_test_extra', [] );
	if ( ! empty( $o['plugin'] ) ) {
		add_menu_page( 'Formulários', 'Formulários', 'manage_options', 'formularios-teste', '__return_null', 'dashicons-feedback' );
	}
	if ( ! empty( $o['editor_menu'] ) ) {
		add_menu_page( 'Só Editor', 'Só Editor', 'edit_others_posts', 'so-editor-teste', '__return_null', 'dashicons-edit' );
	}
} );
