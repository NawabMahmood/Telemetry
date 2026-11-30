<?php
/**
 * Entry point for every request to the app's local server (PHP's built-in server runs
 * this file for each one). It plays the part of WordPress's admin.php, admin-ajax.php
 * and admin-post.php, and serves the plugin's and the app's own static files.
 */

$path = rawurldecode( (string) parse_url( $_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH ) );

// Only answer when addressed as this computer. A web page elsewhere that points its own domain name
// at 127.0.0.1 would otherwise be able to read a feed it had the link for.
$host = strtolower( preg_replace( '/:\d+$/', '', (string) ( $_SERVER['HTTP_HOST'] ?? '' ) ) );
if ( ! in_array( $host, [ '127.0.0.1', 'localhost', '[::1]' ], true ) ) { http_response_code( 403 ); exit( 'Forbidden' ); }

/* ---- static files: the plugin's assets and the app's own ---- */
$static = null;
if ( strpos( $path, '/wp-content/plugins/Telemetry/assets/' ) === 0 ) $static = [ __DIR__ . '/plugin/assets', substr( $path, strlen( '/wp-content/plugins/Telemetry/assets' ) ) ];
elseif ( strpos( $path, '/app-static/' ) === 0 ) $static = [ __DIR__ . '/static', substr( $path, strlen( '/app-static' ) ) ];
if ( $static ) {
    $file = realpath( $static[0] . $static[1] );
    $root = realpath( $static[0] );
    if ( ! $file || ! $root || strpos( $file, $root . DIRECTORY_SEPARATOR ) !== 0 || ! is_file( $file ) ) { http_response_code( 404 ); exit( 'Not found' ); }
    $types = [ 'css' => 'text/css; charset=utf-8', 'js' => 'text/javascript; charset=utf-8', 'woff2' => 'font/woff2', 'woff' => 'font/woff', 'ttf' => 'font/ttf', 'svg' => 'image/svg+xml', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'webm' => 'video/webm', 'mp4' => 'video/mp4', 'json' => 'application/json', 'md' => 'text/plain; charset=utf-8', 'txt' => 'text/plain; charset=utf-8' ];
    header( 'Content-Type: ' . ( $types[ strtolower( pathinfo( $file, PATHINFO_EXTENSION ) ) ] ?? 'application/octet-stream' ) );
    header( 'Cache-Control: max-age=3600' );
    header( 'Content-Length: ' . filesize( $file ) );
    readfile( $file );
    exit;
}

require __DIR__ . '/wp/shim.php';
if ( ! tm_boot() ) exit;

if ( $path === '/' || $path === '/wp-admin/' || $path === '/wp-admin' ) {
    header( 'Location: ' . admin_url( 'admin.php?page=xmltv-generator&view=home' ) );   // the app opens on Home
    exit;
}

/* ---- admin-ajax.php: feeds (with a channel token) and the screens' own requests ---- */
if ( $path === '/wp-admin/admin-ajax.php' ) {
    $action = sanitize_key( $_REQUEST['action'] ?? '' );
    if ( tm_is_app_window() ) do_action( 'admin_init' );
    $hook = ( tm_is_app_window() ? 'wp_ajax_' : 'wp_ajax_nopriv_' ) . $action;
    if ( $action === '' || ! has_action( $hook ) ) { http_response_code( 400 ); exit( '0' ); }
    do_action( $hook );
    exit;
}

/* Everything else is for the app's own window only. */
if ( ! tm_is_app_window() ) {
    http_response_code( 403 );
    header( 'Content-Type: text/html; charset=utf-8' );
    exit( '<!doctype html><meta charset="utf-8"><title>Telemetry</title><body style="font:15px/1.5 system-ui,sans-serif;max-width:560px;margin:80px auto;padding:0 20px"><h1 style="font-size:20px">Telemetry</h1><p>This address belongs to the Telemetry app on this computer. Use the app\'s own window; feed links (XMLTV, CSV, the MediaTailor script) work in other programs.</p></body>' );
}

if ( $path === '/wp-admin/admin-post.php' ) {
    do_action( 'admin_init' );
    $action = sanitize_key( $_REQUEST['action'] ?? '' );
    if ( $action === '' || ! has_action( 'admin_post_' . $action ) ) wp_die( 'Unknown action.', '', [ 'response' => 400 ] );
    do_action( 'admin_post_' . $action );
    exit;
}

if ( $path === '/wp-admin/admin.php' ) {
    do_action( 'admin_init' );
    do_action( 'admin_menu' );
    $slug = sanitize_key( $_GET['page'] ?? '' );
    if ( ! isset( $GLOBALS['tm_menu'][ $slug ] ) ) wp_die( 'That screen doesn\'t exist.', '', [ 'response' => 404 ] );
    $hook = 'toplevel_page_' . $slug;
    $GLOBALS['tm_screen'] = $hook;
    do_action( 'admin_enqueue_scripts', $hook );
    wp_enqueue_style( 'tm-desktop', tm_base_url() . '/app-static/desktop.css', [], filemtime( __DIR__ . '/static/desktop.css' ) );   // last, so it can adjust the plugin's styles

    ob_start();
    call_user_func( $GLOBALS['tm_menu'][ $slug ]['cb'] );
    $content = ob_get_clean();

    header( 'Content-Type: text/html; charset=utf-8' );
    header( 'Cache-Control: no-store' );
    $classes = trim( 'wp-admin wp-core-ui tm-desktop ' . $hook . ' ' . apply_filters( 'admin_body_class', '' ) );
    echo "<!doctype html>\n<html lang=\"en\">\n<head>\n<meta charset=\"utf-8\">\n<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">\n<title>" . esc_html( $GLOBALS['tm_menu'][ $slug ]['title'] ) . "</title>\n";
    echo '<link rel="stylesheet" href="' . esc_url( tm_base_url() . '/app-static/dashicons.css' ) . "\">\n";
    echo '<link rel="stylesheet" href="' . esc_url( tm_base_url() . '/app-static/base.css' ) . "\">\n";
    echo tm_print_styles();
    echo '<script>var ajaxurl = ' . wp_json_encode( admin_url( 'admin-ajax.php' ) ) . ";</script>\n</head>\n";
    echo '<body class="' . esc_attr( $classes ) . "\">\n<div id=\"wpwrap\"><div id=\"wpcontent\"><div id=\"wpbody\"><div id=\"wpbody-content\">\n";
    echo $content;
    echo "\n</div></div></div></div>\n";
    echo tm_print_scripts();
    echo "</body>\n</html>\n";
    exit;
}

http_response_code( 404 );
exit( 'Not found' );
