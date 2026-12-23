<?php
/**
 * Plugin Name: WPAT Test Helper (somente local)
 * Description: Andaime de teste do Unclutter Admin no WordPress Playground local. NÃO faz parte do plugin.
 *
 * Responde apenas no host do Playground (127.0.0.1:9400 / localhost:9400).
 * - /?wpat_test_as=<login>&to=<url>  troca de usuário sem senha
 * - /?wpat_test_dump=<ação>&...       inspeção e preparo de estado (ver switch abaixo)
 */

$wpat_test_host = $_SERVER['HTTP_HOST'] ?? '';
if ( ! in_array( $wpat_test_host, [ '127.0.0.1:9400', 'localhost:9400' ], true ) ) {
	return;
}

// Log de erros lido cedo: funciona mesmo quando um plugin derruba o site depois daqui.
if ( ( $_GET['wpat_test_dump'] ?? '' ) === 'debuglog_early' ) {
	$f = WP_CONTENT_DIR . '/debug.log';
	header( 'Content-Type: text/plain; charset=utf-8' );
	echo file_exists( $f ) ? file_get_contents( $f ) : '(vazio)'; // phpcs:ignore
	exit;
}

// Senha dos usuários de teste (tfa_admin, tfa_editor). Só existe neste site de teste efêmero.
if ( ! defined( 'WPAT_TEST_PASS' ) ) {
	define( 'WPAT_TEST_PASS', 'Tst-MbhdlydovcUiKDCG9kCl#9' );
}

// Idioma do site de teste (?wpat_test_dump=locale&val=pt_BR; vazio = inglês). Só troca o locale:
// o núcleo fica em inglês (sem pacote instalado), o plugin usa o languages/ dele.
add_filter( 'locale', function ( $locale ) {
	return get_option( 'wpat_test_locale' ) ?: $locale;
} );

add_action( 'init', function () {
	if ( empty( $_GET['wpat_test_as'] ) ) {
		return;
	}
	$user = get_user_by( 'login', sanitize_user( wp_unslash( $_GET['wpat_test_as'] ) ) );
	if ( ! $user ) {
		wp_die( 'wpat-test: usuário não encontrado' );
	}
	wp_clear_auth_cookie();
	wp_set_current_user( $user->ID );
	wp_set_auth_cookie( $user->ID, true );
	$to = isset( $_GET['to'] ) ? wp_unslash( $_GET['to'] ) : admin_url();
	wp_redirect( $to );
	exit;
}, 0 );

add_action( 'wp_loaded', function () {
	if ( empty( $_GET['wpat_test_dump'] ) ) {
		return;
	}
	global $wpdb;
	$what = sanitize_key( $_GET['wpat_test_dump'] );
	$out  = null;
	switch ( $what ) {
		case 'user':
			$u   = wp_get_current_user();
			$out = [ 'ID' => $u->ID, 'login' => $u->user_login, 'roles' => $u->roles ];
			break;
		case 'option':
			$out = get_option( sanitize_key( $_GET['name'] ) );
			break;
		case 'post':
			$p   = get_post( (int) $_GET['id'] );
			$out = $p ? [ 'ID' => $p->ID, 'post_type' => $p->post_type, 'post_status' => $p->post_status, 'post_title' => $p->post_title, 'post_content' => $p->post_content, 'meta' => get_post_meta( $p->ID ) ] : null;
			break;
		case 'snippets':
			$out = $wpdb->get_results( "SELECT ID, post_title, post_status FROM {$wpdb->posts} WHERE post_type = 'wpat_snippet' ORDER BY ID" );
			break;
		case 'can':
			$cap = sanitize_key( $_GET['cap'] );
			$out = [ 'cap' => $cap, 'user' => wp_get_current_user()->user_login, 'current_can' => current_user_can( $cap ) ];
			break;
		case 'debuglog':
			$f   = WP_CONTENT_DIR . '/debug.log';
			$out = file_exists( $f ) ? file_get_contents( $f ) : '';
			break;
		case 'set_restrict':
			$u = get_option( 'wpat_utilities', [] );
			$u['restrict_access_enabled'] = true;
			$u['restrict_access_roles'] = [ 'administrator' ];
			update_option( 'wpat_utilities', $u );
			$out = 'restricted';
			break;
		case 'reset_restrict':
			$u = get_option( 'wpat_utilities', [] );
			$u['restrict_access_enabled'] = false;
			$u['restrict_access_roles'] = [];
			$u['restrict_access_only_current_user'] = false;
			update_option( 'wpat_utilities', $u );
			$out = $u;
			break;
		case 'logs':
			$type = sanitize_key( $_GET['type'] ?? 'activity' );
			$out  = $wpdb->get_results( $wpdb->prepare( "SELECT id, type, level, action, user_login, ip, object_type, object_id, message, count FROM {$wpdb->prefix}wpat_logs WHERE type = %s ORDER BY id DESC LIMIT 40", $type ) );
			break;
		case 'att':
			$id    = (int) $_GET['id'];
			$file  = get_attached_file( $id );
			$meta  = wp_get_attachment_metadata( $id );
			$base  = preg_replace( '/-(scaled|rotated)$/', '', pathinfo( $meta['original_image'] ?? basename( $file ), PATHINFO_FILENAME ) );
			$files = [];
			foreach ( (array) glob( dirname( $file ) . '/' . $base . '*' ) as $f ) {
				$row = [ 'size' => filesize( $f ) ];
				if ( preg_match( '/\.jpe?g$/i', $f ) ) {
					$e = @exif_read_data( $f, null, true );
					$row['exif'] = $e ? [ 'gps' => isset( $e['GPS'] ), 'orient' => $e['IFD0']['Orientation'] ?? null ] : null;
				}
				$files[ basename( $f ) ] = $row;
			}
			$out = [ 'mime' => get_post_mime_type( $id ), 'file' => basename( $file ), 'opt' => get_post_meta( $id, '_wpat_img_optimized', true ), 'files' => $files ];
			break;
		case 'ls':
			$pat = basename( sanitize_text_field( wp_unslash( $_GET['p'] ?? '' ) ) );
			$dir = wp_get_upload_dir()['path'];
			$out = array_map( 'basename', (array) glob( $dir . '/' . $pat ) );
			break;
		case 'mail':
			$out = [ 'texto' => wp_mail( 'cliente@example.test', 'Teste texto', "Corpo\nlinha 2" ) ];
			break;
		case 'warn':
			for ( $i = 0; $i < 3; $i++ ) { trigger_error( 'aviso de teste do helper', E_USER_WARNING ); }
			$out = 'warned';
			break;
		case 'mkusers':
			// Usuários de teste com senha conhecida (constante acima) para testar o login real + 2FA.
			$out = [];
			foreach ( [ [ 'tfa_admin', 'administrator' ], [ 'tfa_editor', 'editor' ] ] as $u ) {
				$id = username_exists( $u[0] );
				if ( ! $id ) {
					$id = wp_insert_user( [ 'user_login' => $u[0], 'user_pass' => WPAT_TEST_PASS, 'user_email' => $u[0] . '@example.test', 'role' => $u[1] ] );
				} else {
					wp_set_password( WPAT_TEST_PASS, $id );
				}
				$out[ $u[0] ] = $id;
			}
			break;
		case 'testpass':
			// Entrega a senha de teste ao script do navegador (só neste host local de teste).
			$out = WPAT_TEST_PASS;
			break;
		case 'plant':
			// Planta um .php desconhecido em wp-includes (teste da verificação de integridade).
			$f   = ABSPATH . 'wp-includes/wpat-plantado.php';
			$out = file_put_contents( $f, "<?php // teste de integridade\n" ) !== false;
			break;
		case 'unplant':
			$out = @unlink( ABSPATH . 'wp-includes/wpat-plantado.php' );
			break;
		case 'setopt':
			// Ajusta uma chave de uma option do plugin: ?wpat_test_dump=setopt&name=wpat_security&key=bf_max_failures&val=3
			$name = sanitize_key( $_GET['name'] );
			if ( strpos( $name, 'wpat_' ) !== 0 ) { $out = 'negado'; break; }
			$o = get_option( $name, [] );
			$v = wp_unslash( $_GET['val'] ?? '' );
			$o[ sanitize_key( $_GET['key'] ) ] = ( $v === 'true' ) ? true : ( ( $v === 'false' ) ? false : ( is_numeric( $v ) ? $v + 0 : $v ) );
			update_option( $name, $o );
			$out = $o;
			break;
		case 'locale':
			$l = preg_replace( '/[^A-Za-z_]/', '', (string) wp_unslash( $_GET['val'] ?? '' ) );
			update_option( 'wpat_test_locale', $l );
			$out = $l ?: 'en_US';
			break;
		case 'usermeta':
			$u   = get_user_by( 'login', sanitize_user( wp_unslash( $_GET['u'] ?? '' ) ) );
			$out = $u ? array_filter( get_user_meta( $u->ID ), function ( $k ) { return strpos( $k, '_wpat_' ) === 0; }, ARRAY_FILTER_USE_KEY ) : null;
			break;
		case 'htaccess':
			$f   = wp_get_upload_dir()['basedir'] . '/.htaccess';
			$out = file_exists( $f ) ? file_get_contents( $f ) : null;
			break;
		case 'newsize':
			// Simula plugin que cria um tamanho novo depois (miniatura sob demanda do WooCommerce).
			$id   = absint( $_GET['id'] ?? 0 );
			$meta = wp_get_attachment_metadata( $id );
			$new  = image_make_intermediate_size( get_attached_file( $id ), 222, 222, true );
			if ( $new && is_array( $meta ) ) {
				$meta['sizes']['wpat_test_222'] = $new;
				wp_update_attachment_metadata( $id, $meta );
			}
			$out = $new;
			break;
		case 'cron':
			$out = array_values( array_filter( array_map( function ( $ts ) { return $ts; }, array_keys( (array) _get_cron_array() ) ) ) );
			$hooks = [];
			foreach ( (array) _get_cron_array() as $ts => $evs ) { foreach ( $evs as $h => $x ) { $hooks[ $h ] = gmdate( 'c', $ts ); } }
			$out = $hooks;
			break;
	}
	wp_send_json( $out );
} );
