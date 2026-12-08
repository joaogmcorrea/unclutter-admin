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
} );
