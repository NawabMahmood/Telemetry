<?php
/**
 * A small stand-in for WordPress, so the Telemetry plugin runs unchanged as a desktop app.
 *
 * It provides only what the plugin uses: hooks, options and transients, a $wpdb that
 * talks to a local SQLite file, one local administrator, nonces tied to this launch of
 * the app, script and style queues, HTTP requests, and the admin page frame.
 *
 * Environment (set by the app when it starts PHP):
 *   TELEMETRY_DATA_DIR  where telemetry.sqlite lives
 *   TELEMETRY_APP_KEY   a secret for this launch; the app's window carries it as a cookie
 *   TELEMETRY_TZ        the computer's time zone (IANA name)
 *   TELEMETRY_BASE_URL  e.g. http://127.0.0.1:47600
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'TELEMETRY_DESKTOP', true );

/* ------------------------------------------------------------------ hooks */

$GLOBALS['tm_hooks'] = [];
function add_filter( $tag, $cb, $prio = 10, $args = 1 ) { $GLOBALS['tm_hooks'][ $tag ][ $prio ][] = [ $cb, $args ]; return true; }
function add_action( $tag, $cb, $prio = 10, $args = 1 ) { return add_filter( $tag, $cb, $prio, $args ); }
function has_action( $tag ) { return ! empty( $GLOBALS['tm_hooks'][ $tag ] ); }
function apply_filters( $tag, $value, ...$rest ) {
    if ( empty( $GLOBALS['tm_hooks'][ $tag ] ) ) return $value;
    ksort( $GLOBALS['tm_hooks'][ $tag ] );
    foreach ( $GLOBALS['tm_hooks'][ $tag ] as $list ) {
        foreach ( $list as $h ) $value = call_user_func_array( $h[0], array_slice( array_merge( [ $value ], $rest ), 0, max( 1, $h[1] ) ) );
    }
    return $value;
}
function do_action( $tag, ...$args ) {
    if ( empty( $GLOBALS['tm_hooks'][ $tag ] ) ) return;
    ksort( $GLOBALS['tm_hooks'][ $tag ] );
    foreach ( $GLOBALS['tm_hooks'][ $tag ] as $list ) {
        foreach ( $list as $h ) call_user_func_array( $h[0], array_slice( $args, 0, $h[1] ) );
    }
}
function register_activation_hook( $file, $cb ) { $GLOBALS['tm_activation'] = $cb; }
function register_deactivation_hook( $file, $cb ) {}
function add_shortcode( $tag, $cb ) { $GLOBALS['tm_shortcodes'][ $tag ] = $cb; }
function shortcode_atts( $defaults, $atts, $tag = '' ) { return array_merge( $defaults, array_intersect_key( (array) $atts, $defaults ) ); }
function load_plugin_textdomain() { return false; }
function __( $text, $domain = '' ) { return $text; }

/* --------------------------------------------------------------- database */

class Telemetry_Desktop_DB {
    public $prefix = 'wp_';
    public $options = 'wp_options';
    public $last_error = '';
    public $insert_id = 0;
    /** @var PDO */
    private $pdo;
    private $quiet = false;

    public function __construct( $file ) {
        $this->pdo = new PDO( 'sqlite:' . $file );
        $this->pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
        $this->pdo->exec( 'PRAGMA journal_mode = WAL' );
        $this->pdo->exec( 'PRAGMA busy_timeout = 8000' );
        $this->pdo->exec( 'CREATE TABLE IF NOT EXISTS wp_options (option_name TEXT PRIMARY KEY, option_value TEXT NOT NULL)' );
        $this->pdo->exec( 'CREATE TABLE IF NOT EXISTS wp_usermeta (user_id INTEGER NOT NULL, meta_key TEXT NOT NULL, meta_value TEXT NOT NULL, PRIMARY KEY (user_id, meta_key))' );
    }
    public function pdo() { return $this->pdo; }
    public function get_charset_collate() { return ''; }
    public function suppress_errors( $on = true ) { $was = $this->quiet; $this->quiet = (bool) $on; return $was; }

    /** WordPress-style placeholders: %s, %d, %f. */
    public function prepare( $query, ...$args ) {
        if ( count( $args ) === 1 && is_array( $args[0] ) ) $args = $args[0];
        $i = 0;
        return preg_replace_callback( '/%([sdf])/', function ( $m ) use ( &$args, &$i ) {
            $v = $args[ $i++ ] ?? '';
            if ( $m[1] === 'd' ) return (string) intval( $v );
            if ( $m[1] === 'f' ) return (string) floatval( $v );
            return $this->pdo->quote( (string) $v );
        }, $query );
    }

    /** MySQL statements the plugin uses that SQLite spells differently. */
    private function translate( $sql ) {
        $sql = trim( $sql );
        if ( preg_match( '/^START TRANSACTION/i', $sql ) ) return 'BEGIN';
        return $sql;
    }
    private function fail( Throwable $e ) { $this->last_error = $e->getMessage(); return false; }

    public function query( $sql ) {
        $this->last_error = '';
        $sql = $this->translate( $sql );
        try {
            if ( preg_match( '/^(BEGIN|COMMIT|ROLLBACK)/i', $sql ) ) {
                // A COMMIT or ROLLBACK with no transaction open is not an error worth reporting.
                $in = $this->pdo->inTransaction();
                if ( stripos( $sql, 'BEGIN' ) === 0 ) { if ( ! $in ) $this->pdo->beginTransaction(); }
                elseif ( $in ) { stripos( $sql, 'COMMIT' ) === 0 ? $this->pdo->commit() : $this->pdo->rollBack(); }
                return true;
            }
            // ALTER TABLE … DROP COLUMN x on a column that isn't there, etc.: report as a failure.
            return $this->pdo->exec( $sql );
        } catch ( Throwable $e ) { return $this->fail( $e ); }
    }
    public function get_results( $sql, $output = null ) {
        $this->last_error = '';
        try {
            $rows = $this->pdo->query( $this->translate( $sql ) )->fetchAll( PDO::FETCH_ASSOC );
            return $output === ARRAY_A ? $rows : array_map( function ( $r ) { return (object) $r; }, $rows );
        } catch ( Throwable $e ) { $this->fail( $e ); return []; }
    }
    public function get_row( $sql, $output = null ) { $r = $this->get_results( $sql, $output ); return $r ? $r[0] : null; }
    public function get_col( $sql ) { return array_map( function ( $r ) { return reset( $r ); }, $this->get_results( $sql, ARRAY_A ) ); }
    public function get_var( $sql ) {
        // SHOW COLUMNS FROM t LIKE 'c' → the column's name, or null.
        if ( preg_match( "/^SHOW COLUMNS FROM\s+(\w+)\s+LIKE\s+'([^']+)'/i", trim( $sql ), $m ) ) {
            foreach ( $this->get_results( "PRAGMA table_info({$m[1]})", ARRAY_A ) as $c ) if ( $c['name'] === $m[2] ) return $c['name'];
            return null;
        }
        $r = $this->get_results( $sql, ARRAY_A );
        return $r ? reset( $r[0] ) : null;
    }
    private function run( $sql, array $values ) {
        $this->last_error = '';
        try { $st = $this->pdo->prepare( $sql ); $st->execute( array_values( $values ) ); return $st->rowCount(); }
        catch ( Throwable $e ) { return $this->fail( $e ); }
    }
    private static function norm( $v ) { return is_bool( $v ) ? (int) $v : $v; }
    public function insert( $table, array $data ) {
        $data = array_map( [ __CLASS__, 'norm' ], $data );
        $n = $this->run( "INSERT INTO $table (" . implode( ', ', array_keys( $data ) ) . ') VALUES (' . implode( ', ', array_fill( 0, count( $data ), '?' ) ) . ')', $data );
        if ( $n !== false ) $this->insert_id = (int) $this->pdo->lastInsertId();
        return $n;
    }
    private static function where( array $where ) { return implode( ' AND ', array_map( function ( $k ) { return "$k = ?"; }, array_keys( $where ) ) ); }
    public function update( $table, array $data, array $where ) {
        $data = array_map( [ __CLASS__, 'norm' ], $data );
        return $this->run( "UPDATE $table SET " . implode( ', ', array_map( function ( $k ) { return "$k = ?"; }, array_keys( $data ) ) ) . ' WHERE ' . self::where( $where ), array_merge( array_values( $data ), array_values( $where ) ) );
    }
    public function delete( $table, array $where ) { return $this->run( "DELETE FROM $table WHERE " . self::where( $where ), $where ); }
}

/**
 * dbDelta: creates the tables in a MySQL CREATE TABLE script, or adds the columns an
 * existing table is missing. Understands the subset the plugin's schema uses.
 */
function dbDelta( $sql ) {
    global $wpdb;
    preg_match_all( '/CREATE TABLE\s+(\w+)\s*\((.*?)\)\s*;/is', $sql . ';', $tables, PREG_SET_ORDER );
    foreach ( $tables as $t ) {
        $name = $t[1]; $cols = []; $indexes = []; $pk_done = false;
        foreach ( preg_split( '/,\s*\n/', trim( $t[2] ) ) as $line ) {
            $line = trim( $line );
            if ( $line === '' ) continue;
            if ( preg_match( '/^PRIMARY KEY/i', $line ) ) continue;   // the AUTO_INCREMENT column carries it
            if ( preg_match( '/^(UNIQUE\s+)?KEY\s+(\w+)\s*\(([^)]+)\)/i', $line, $k ) ) { $indexes[] = [ $k[2], trim( $k[3] ), $k[1] !== '' ]; continue; }
            if ( ! preg_match( '/^(\w+)\s+(\w+)(\([^)]*\))?\s*(.*)$/s', $line, $c ) ) continue;
            $type = strtolower( $c[2] );
            $aff  = preg_match( '/int/', $type ) ? 'INTEGER' : ( preg_match( '/float|double|decimal/', $type ) ? 'REAL' : 'TEXT' );
            $rest = $c[4];
            if ( stripos( $rest, 'AUTO_INCREMENT' ) !== false ) { $def = "{$c[1]} INTEGER PRIMARY KEY AUTOINCREMENT"; $pk_done = true; }
            else $def = "{$c[1]} $aff " . trim( preg_replace( '/\s+/', ' ', $rest ) );
            $cols[ $c[1] ] = trim( $def );
        }
        $exists = (bool) $wpdb->get_var( $wpdb->prepare( "SELECT name FROM sqlite_master WHERE type = 'table' AND name = %s", $name ) );
        if ( ! $exists ) {
            $wpdb->query( "CREATE TABLE $name (" . implode( ', ', $cols ) . ')' );
        } else {
            $have = array_column( $wpdb->get_results( "PRAGMA table_info($name)", ARRAY_A ), 'name' );
            foreach ( $cols as $col => $def ) {
                if ( in_array( $col, $have, true ) ) continue;
                // A column added later can't be NOT NULL without a default in SQLite.
                if ( stripos( $def, 'NOT NULL' ) !== false && stripos( $def, 'DEFAULT' ) === false ) $def .= " DEFAULT ''";
                $wpdb->query( "ALTER TABLE $name ADD COLUMN $def" );
            }
        }
        foreach ( $indexes as $ix ) $wpdb->query( 'CREATE ' . ( $ix[2] ? 'UNIQUE ' : '' ) . "INDEX IF NOT EXISTS {$name}_{$ix[0]} ON $name ({$ix[1]})" );
    }
}

/* ---------------------------------------------- options, transients, meta */

$GLOBALS['tm_option_cache'] = [];
function get_option( $name, $default = false ) {
    global $wpdb;
    if ( array_key_exists( $name, $GLOBALS['tm_option_cache'] ) ) { $v = $GLOBALS['tm_option_cache'][ $name ]; return $v === null ? $default : $v; }
    $raw = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM wp_options WHERE option_name = %s', $name ) );
    $v   = $raw === null ? null : json_decode( $raw, true );
    $GLOBALS['tm_option_cache'][ $name ] = $v;
    return $v === null ? $default : $v;
}
function update_option( $name, $value, $autoload = null ) {
    global $wpdb;
    $GLOBALS['tm_option_cache'][ $name ] = $value;
    $json = json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR );
    return $wpdb->query( $wpdb->prepare( 'INSERT INTO wp_options (option_name, option_value) VALUES (%s, %s) ON CONFLICT(option_name) DO UPDATE SET option_value = excluded.option_value', $name, $json ) ) !== false;
}
function delete_option( $name ) { global $wpdb; unset( $GLOBALS['tm_option_cache'][ $name ] ); return $wpdb->delete( 'wp_options', [ 'option_name' => $name ] ) !== false; }
function get_transient( $name ) {
    $box = get_option( '_transient_' . $name, null );
    if ( ! is_array( $box ) || ( $box['until'] && $box['until'] < time() ) ) return false;
    return $box['value'];
}
function set_transient( $name, $value, $ttl = 0 ) { return update_option( '_transient_' . $name, [ 'until' => $ttl ? time() + intval( $ttl ) : 0, 'value' => $value ] ); }
function delete_transient( $name ) { return delete_option( '_transient_' . $name ); }
function get_user_meta( $user_id, $key, $single = false ) {
    global $wpdb;
    $raw = $wpdb->get_var( $wpdb->prepare( 'SELECT meta_value FROM wp_usermeta WHERE user_id = %d AND meta_key = %s', $user_id, $key ) );
    $v   = $raw === null ? '' : json_decode( $raw, true );
    return $single ? $v : ( $raw === null ? [] : [ $v ] );
}
function update_user_meta( $user_id, $key, $value ) {
    global $wpdb;
    return $wpdb->query( $wpdb->prepare( 'INSERT INTO wp_usermeta (user_id, meta_key, meta_value) VALUES (%d, %s, %s) ON CONFLICT(user_id, meta_key) DO UPDATE SET meta_value = excluded.meta_value', $user_id, $key, json_encode( $value ) ) ) !== false;
}
function delete_user_meta( $user_id, $key ) { global $wpdb; return $wpdb->delete( 'wp_usermeta', [ 'user_id' => intval( $user_id ), 'meta_key' => $key ] ) !== false; }
function delete_metadata( $type, $id, $key, $value = '', $all = false ) { global $wpdb; return $wpdb->delete( 'wp_usermeta', [ 'meta_key' => $key ] ) !== false; }

/* ------------------------------------------------------- user and nonces */

/** True when the request comes from the app's own window (it carries this launch's key). */
function tm_is_app_window() {
    $key = (string) getenv( 'TELEMETRY_APP_KEY' );
    return $key !== '' && hash_equals( $key, (string) ( $_COOKIE['tm_key'] ?? '' ) );
}
function current_user_can( $cap ) { return tm_is_app_window(); }
function get_current_user_id() { return tm_is_app_window() ? 1 : 0; }
function wp_get_current_user() {
    $name = getenv( 'USERNAME' ) ?: ( getenv( 'USER' ) ?: 'you' );
    return (object) [ 'ID' => get_current_user_id(), 'user_login' => tm_is_app_window() ? (string) $name : '' ];
}
function wp_create_nonce( $action = -1 ) { return substr( hash_hmac( 'sha256', (string) $action, (string) getenv( 'TELEMETRY_APP_KEY' ) ), 0, 20 ); }
function wp_verify_nonce( $nonce, $action = -1 ) { return tm_is_app_window() && hash_equals( wp_create_nonce( $action ), (string) $nonce ) ? 1 : false; }
function wp_nonce_field( $action = -1, $name = '_wpnonce', $referer = true, $echo = true ) {
    $h = '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( wp_create_nonce( $action ) ) . '">';
    if ( $echo ) echo $h;
    return $h;
}
function wp_nonce_url( $url, $action = -1, $name = '_wpnonce' ) { return add_query_arg( $name, wp_create_nonce( $action ), $url ); }
function check_admin_referer( $action = -1, $name = '_wpnonce' ) {
    if ( ! wp_verify_nonce( $_REQUEST[ $name ] ?? '', $action ) ) wp_die( 'This link has expired. Go back, reload the page and try again.', '', [ 'response' => 403 ] );
    return 1;
}
function check_ajax_referer( $action = -1, $name = false, $die = true ) {
    $nonce = $name ? ( $_REQUEST[ $name ] ?? '' ) : ( $_REQUEST['_ajax_nonce'] ?? ( $_REQUEST['_wpnonce'] ?? '' ) );
    $ok    = wp_verify_nonce( $nonce, $action );
    if ( ! $ok && $die ) { http_response_code( 403 ); exit( '-1' ); }
    return $ok;
}

/* -------------------------------------------------------------- escaping */

function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ); }
function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ); }
function esc_textarea( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ); }
function esc_js( $s ) { return str_replace( [ '\\', "'", '"', "\n", "\r", '<', '>', '&' ], [ '\\\\', "\\'", '&quot;', '\\n', '', '\\x3c', '\\x3e', '&amp;' ], (string) $s ); }
function esc_url_raw( $url, $protocols = null ) {
    $url = trim( (string) $url );
    if ( $url === '' ) return '';
    $url = preg_replace( '/[^\x21-\x7E]/', '', str_replace( ' ', '%20', $url ) );
    if ( preg_match( '#^([a-z][a-z0-9+.\-]*):#i', $url, $m ) ) {
        if ( ! in_array( strtolower( $m[1] ), $protocols ?: [ 'http', 'https', 'mailto', 'data' ], true ) ) return '';
    } elseif ( $protocols && ! preg_match( '#^(/|\?|\#)#', $url ) ) {
        return '';
    }
    return $url;
}
function esc_url( $url ) { return htmlspecialchars( esc_url_raw( $url, [ 'http', 'https', 'mailto' ] ), ENT_QUOTES, 'UTF-8' ); }
function wp_strip_all_tags( $s, $breaks = false ) { $s = preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', (string) $s ); return trim( strip_tags( $s ) ); }
function sanitize_text_field( $s ) { return trim( preg_replace( '/[\r\n\t ]+/', ' ', wp_strip_all_tags( is_scalar( $s ) ? (string) $s : '' ) ) ); }
function sanitize_textarea_field( $s ) { return trim( implode( "\n", array_map( function ( $l ) { return trim( preg_replace( '/[\t ]+/', ' ', $l ) ); }, preg_split( '/\r\n|\r|\n/', wp_strip_all_tags( is_scalar( $s ) ? (string) $s : '' ) ) ) ) ); }
function sanitize_key( $k ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( is_scalar( $k ) ? (string) $k : '' ) ); }
function sanitize_title( $s ) {
    $s = wp_strip_all_tags( is_scalar( $s ) ? (string) $s : '' );
    if ( function_exists( 'iconv' ) ) { $t = @iconv( 'UTF-8', 'ASCII//TRANSLIT//IGNORE', $s ); if ( $t !== false && $t !== '' ) $s = $t; }
    $s = strtolower( $s );
    $s = preg_replace( '/[^a-z0-9\s_\-]/', '', $s );
    return trim( preg_replace( '/[\s_\-]+/', '-', $s ), '-' );
}
function wp_unslash( $v ) { return $v; }   // PHP no longer adds slashes, and nothing here does either
function wp_json_encode( $data, $flags = 0, $depth = 512 ) { return json_encode( $data, $flags | JSON_PARTIAL_OUTPUT_ON_ERROR, $depth ); }
function trailingslashit( $s ) { return rtrim( (string) $s, '/\\' ) . '/'; }
function wp_generate_uuid4() { $b = random_bytes( 16 ); $b[6] = chr( ord( $b[6] ) & 0x0f | 0x40 ); $b[8] = chr( ord( $b[8] ) & 0x3f | 0x80 ); return vsprintf( '%s%s-%s-%s-%s-%s%s%s', str_split( bin2hex( $b ), 4 ) ); }
function wp_rand( $min = 0, $max = 4294967295 ) { return random_int( (int) $min, (int) $max ); }
function selected( $a, $b = true, $echo = true ) { $r = (string) $a === (string) $b ? " selected='selected'" : ''; if ( $echo ) echo $r; return $r; }
function checked( $a, $b = true, $echo = true ) { $r = (string) $a === (string) $b ? " checked='checked'" : ''; if ( $echo ) echo $r; return $r; }
function disabled( $a, $b = true, $echo = true ) { $r = (string) $a === (string) $b ? " disabled='disabled'" : ''; if ( $echo ) echo $r; return $r; }

/* ------------------------------------------------------------ time zone */

function wp_timezone() {
    // The Settings screen can set a time zone; with none set, the computer's own is used.
    static $tz = null, $for = null;
    $name = (string) get_option( 'timezone_string', '' ) ?: (string) getenv( 'TELEMETRY_TZ' );
    if ( $tz && $for === $name ) return $tz;
    try { $tz = new DateTimeZone( $name ?: 'UTC' ); } catch ( Throwable $e ) { $tz = new DateTimeZone( 'UTC' ); }
    $for = $name;
    return $tz;
}
function wp_date( $format, $ts = null, $tz = null ) {
    $d = new DateTime( '@' . intval( $ts ?? time() ) );
    $d->setTimezone( $tz ?: wp_timezone() );
    return $d->format( $format );
}

/* ----------------------------------------------------------------- URLs */

function tm_base_url() { return rtrim( (string) getenv( 'TELEMETRY_BASE_URL' ) ?: ( 'http://' . ( $_SERVER['HTTP_HOST'] ?? '127.0.0.1' ) ), '/' ); }
function home_url( $path = '' ) { return tm_base_url() . '/' . ltrim( (string) $path, '/' ); }
function admin_url( $path = '' ) { return tm_base_url() . '/wp-admin/' . ltrim( (string) $path, '/' ); }
function plugin_dir_path( $file ) { return trailingslashit( dirname( $file ) ); }
function plugin_dir_url( $file ) { return tm_base_url() . '/wp-content/plugins/Telemetry/'; }
function plugin_basename( $file ) { return 'Telemetry/' . basename( $file ); }
function wp_upload_dir( $time = null, $create = true ) { $d = rtrim( (string) getenv( 'TELEMETRY_DATA_DIR' ), '/\\' ) . '/uploads'; return [ 'basedir' => $d, 'baseurl' => tm_base_url() . '/uploads', 'path' => $d, 'url' => tm_base_url() . '/uploads', 'error' => false ]; }

function add_query_arg( ...$a ) {
    if ( is_array( $a[0] ) ) { $args = $a[0]; $url = $a[1] ?? ( $_SERVER['REQUEST_URI'] ?? '' ); }
    else { $args = [ $a[0] => $a[1] ?? '' ]; $url = $a[2] ?? ( $_SERVER['REQUEST_URI'] ?? '' ); }
    $url  = (string) $url;
    $frag = '';
    if ( ( $p = strpos( $url, '#' ) ) !== false ) { $frag = substr( $url, $p ); $url = substr( $url, 0, $p ); }
    $base = $url; $query = '';
    if ( ( $p = strpos( $url, '?' ) ) !== false ) { $base = substr( $url, 0, $p ); $query = substr( $url, $p + 1 ); }
    $q = [];
    foreach ( explode( '&', str_replace( '&amp;', '&', $query ) ) as $pair ) {
        if ( $pair === '' ) continue;
        $kv = explode( '=', $pair, 2 );
        $q[ urldecode( $kv[0] ) ] = $kv[1] ?? '';
    }
    foreach ( $args as $k => $v ) { if ( $v === false ) unset( $q[ $k ] ); else $q[ $k ] = (string) $v; }   // values are used as given, as in WordPress
    $parts = [];
    foreach ( $q as $k => $v ) $parts[] = $k . '=' . $v;
    return $base . ( $parts ? '?' . implode( '&', $parts ) : '' ) . $frag;
}
function remove_query_arg( $keys, $url = false ) {
    $url = $url === false ? ( $_SERVER['REQUEST_URI'] ?? '' ) : $url;
    foreach ( (array) $keys as $k ) $url = add_query_arg( $k, false, $url );
    return $url;
}
function paginate_links( $args = [] ) {
    $total = intval( $args['total'] ?? 1 ); $cur = intval( $args['current'] ?? 1 );
    if ( $total < 2 ) return '';
    $link = function ( $n, $label, $class = 'page-numbers' ) use ( $args ) { return '<a class="' . $class . '" href="' . esc_url( str_replace( '%#%', $n, $args['base'] ) ) . '">' . $label . '</a>'; };
    $out  = [];
    if ( $cur > 1 ) $out[] = $link( $cur - 1, $args['prev_text'] ?? '&laquo;', 'prev page-numbers' );
    for ( $n = 1; $n <= $total; $n++ ) {
        if ( $n === $cur ) $out[] = '<span aria-current="page" class="page-numbers current">' . $n . '</span>';
        elseif ( $n <= 2 || $n > $total - 2 || abs( $n - $cur ) <= 2 ) $out[] = $link( $n, $n );
        elseif ( end( $out ) !== '<span class="page-numbers dots">&hellip;</span>' ) $out[] = '<span class="page-numbers dots">&hellip;</span>';
    }
    if ( $cur < $total ) $out[] = $link( $cur + 1, $args['next_text'] ?? '&raquo;', 'next page-numbers' );
    return implode( "\n", $out );
}

/* -------------------------------------------------- responses and errors */

class WP_Error {
    private $code; private $message;
    public function __construct( $code = '', $message = '' ) { $this->code = $code; $this->message = $message; }
    public function get_error_message() { return $this->message; }
    public function get_error_code() { return $this->code; }
}
function is_wp_error( $x ) { return $x instanceof WP_Error; }
function wp_send_json( $data, $status = null ) {
    if ( $status ) http_response_code( $status );
    header( 'Content-Type: application/json; charset=utf-8' );
    echo wp_json_encode( $data );
    exit;
}
function wp_send_json_success( $data = null, $status = null ) { wp_send_json( [ 'success' => true, 'data' => $data ], $status ); }
function wp_send_json_error( $data = null, $status = null ) { wp_send_json( [ 'success' => false, 'data' => $data ], $status ); }
function wp_die( $message = '', $title = '', $args = [] ) {
    $code = is_int( $args ) ? $args : intval( is_array( $args ) ? ( $args['response'] ?? 500 ) : 500 );
    if ( ! headers_sent() ) { http_response_code( $code ?: 500 ); header( 'Content-Type: text/html; charset=utf-8' ); }
    echo '<!doctype html><meta charset="utf-8"><title>Telemetry</title><body style="font:15px/1.5 system-ui,sans-serif;max-width:640px;margin:60px auto;padding:0 20px;color:#161b33">' . ( is_string( $message ) ? $message : 'Something went wrong.' ) . '<p><a href="javascript:history.back()">Go back</a></p></body>';
    exit;
}

/* ------------------------------------------------------- HTTP requests */

/** A request with cURL, in the shape WordPress returns. Honors method, headers, body, timeout, redirection and limit_response_size. */
function wp_remote_request( $url, $args = [] ) {
    if ( ! function_exists( 'curl_init' ) ) return new WP_Error( 'http_request_failed', 'This copy of Telemetry was built without cURL, so links can\'t be checked.' );
    $limit = intval( $args['limit_response_size'] ?? 0 );
    $body  = ''; $resp_headers = [];
    $ch = curl_init( $url );
    $headers = [];
    foreach ( (array) ( $args['headers'] ?? [] ) as $k => $v ) $headers[] = "$k: $v";
    curl_setopt_array( $ch, [
        CURLOPT_CUSTOMREQUEST  => strtoupper( $args['method'] ?? 'GET' ),
        CURLOPT_NOBODY         => strtoupper( $args['method'] ?? 'GET' ) === 'HEAD',
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_USERAGENT      => $args['user-agent'] ?? 'Telemetry',
        CURLOPT_TIMEOUT        => intval( $args['timeout'] ?? 5 ),
        CURLOPT_CONNECTTIMEOUT => intval( $args['timeout'] ?? 5 ),
        CURLOPT_FOLLOWLOCATION => intval( $args['redirection'] ?? 5 ) > 0,
        CURLOPT_MAXREDIRS      => intval( $args['redirection'] ?? 5 ),
        CURLOPT_PROTOCOLS_STR  => 'http,https',
        CURLOPT_HEADERFUNCTION => function ( $ch, $line ) use ( &$resp_headers ) {
            if ( preg_match( '#^HTTP/#', $line ) ) $resp_headers = [];   // a new response after a redirect
            elseif ( strpos( $line, ':' ) !== false ) { list( $k, $v ) = explode( ':', $line, 2 ); $resp_headers[ strtolower( trim( $k ) ) ] = trim( $v ); }
            return strlen( $line );
        },
        CURLOPT_WRITEFUNCTION  => function ( $ch, $chunk ) use ( &$body, $limit ) {
            $body .= $chunk;
            if ( $limit && strlen( $body ) >= $limit ) { $body = substr( $body, 0, $limit ); return 0; }   // enough: stop the download
            return strlen( $chunk );
        },
    ] );
    // A request body (Publish to an endpoint posts the plan as JSON). "Expect:" stops cURL waiting for a go-ahead before a large body.
    if ( isset( $args['body'] ) && ! in_array( strtoupper( $args['method'] ?? 'GET' ), [ 'GET', 'HEAD' ], true ) ) {
        curl_setopt( $ch, CURLOPT_POSTFIELDS, is_array( $args['body'] ) ? http_build_query( $args['body'] ) : (string) $args['body'] );
        curl_setopt( $ch, CURLOPT_HTTPHEADER, array_merge( $headers, [ 'Expect:' ] ) );
    }
    // The app's bundled PHP has no system certificate store path on some computers; use the bundle shipped with it.
    $ca = getenv( 'TELEMETRY_CA_BUNDLE' );
    if ( $ca && is_file( $ca ) ) curl_setopt( $ch, CURLOPT_CAINFO, $ca );
    curl_exec( $ch );
    $errno = curl_errno( $ch ); $err = curl_error( $ch );
    $code  = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );
    curl_close( $ch );
    // Error 23 is our own "that's enough" from the write callback.
    if ( $errno && ! ( $errno === 23 && $limit && strlen( $body ) >= $limit ) ) return new WP_Error( 'http_request_failed', "cURL error $errno: $err" );
    return [ 'response' => [ 'code' => $code ], 'body' => $body, 'headers' => $resp_headers ];
}
function wp_safe_remote_request( $url, $args = [] ) { return wp_remote_request( $url, $args ); }   // it's your own computer: local addresses are fine
function wp_remote_retrieve_response_code( $r ) { return is_array( $r ) ? intval( $r['response']['code'] ?? 0 ) : 0; }
function wp_remote_retrieve_body( $r ) { return is_array( $r ) ? (string) ( $r['body'] ?? '' ) : ''; }
function wp_remote_retrieve_header( $r, $name ) { return is_array( $r ) ? (string) ( $r['headers'][ strtolower( $name ) ] ?? '' ) : ''; }

/* ------------------------------------------------------ scheduled events */

function wp_next_scheduled( $hook ) { $c = get_option( 'tm_cron', [] ); return isset( $c[ $hook ] ) ? intval( $c[ $hook ]['next'] ) : false; }
function wp_schedule_event( $ts, $recurrence, $hook ) {
    $c = get_option( 'tm_cron', [] );
    $c[ $hook ] = [ 'next' => intval( $ts ), 'every' => [ 'hourly' => 3600, 'twicedaily' => 43200, 'daily' => 86400 ][ $recurrence ] ?? 86400 ];
    return update_option( 'tm_cron', $c );
}
function wp_clear_scheduled_hook( $hook ) { $c = get_option( 'tm_cron', [] ); unset( $c[ $hook ] ); return update_option( 'tm_cron', $c ); }
/** Runs whatever is due. The app calls this from a separate PHP process (cron.php), so the window never waits for it. */
function tm_run_due_events() {
    $ran = [];
    foreach ( (array) get_option( 'tm_cron', [] ) as $hook => $ev ) {
        if ( intval( $ev['next'] ) > time() ) continue;
        $c = get_option( 'tm_cron', [] );
        $c[ $hook ]['next'] = time() + intval( $ev['every'] );   // re-arm first, so a crash can't make it run in a loop
        update_option( 'tm_cron', $c );
        do_action( $hook );
        $ran[] = $hook;
    }
    return $ran;
}

/* --------------------------------------------- admin screen, scripts, styles */

$GLOBALS['tm_menu']    = [];
$GLOBALS['tm_scripts'] = [];   // handle => {src, deps, ver, data: [name => value], queued}
$GLOBALS['tm_styles']  = [];
function add_menu_page( $title, $menu, $cap, $slug, $cb = '', $icon = '', $pos = null ) { $GLOBALS['tm_menu'][ $slug ] = [ 'title' => $title, 'cb' => $cb ]; return 'toplevel_page_' . $slug; }
function get_current_screen() { return isset( $GLOBALS['tm_screen'] ) ? (object) [ 'id' => $GLOBALS['tm_screen'] ] : null; }
function wp_register_script( $h, $src, $deps = [], $ver = false, $footer = false ) { $GLOBALS['tm_scripts'][ $h ] = array_merge( $GLOBALS['tm_scripts'][ $h ] ?? [ 'data' => [], 'queued' => false ], [ 'src' => $src, 'deps' => (array) $deps, 'ver' => $ver ] ); return true; }
function wp_enqueue_script( $h, $src = '', $deps = [], $ver = false, $footer = false ) {
    if ( $src !== '' || ! isset( $GLOBALS['tm_scripts'][ $h ] ) ) wp_register_script( $h, $src, $deps, $ver, $footer );
    $GLOBALS['tm_scripts'][ $h ]['queued'] = true;
}
function wp_dequeue_script( $h ) { if ( isset( $GLOBALS['tm_scripts'][ $h ] ) ) $GLOBALS['tm_scripts'][ $h ]['queued'] = false; }
function wp_localize_script( $h, $name, $data ) { if ( ! isset( $GLOBALS['tm_scripts'][ $h ] ) ) return false; $GLOBALS['tm_scripts'][ $h ]['data'][ $name ] = $data; return true; }
function wp_enqueue_style( $h, $src = '', $deps = [], $ver = false ) { $GLOBALS['tm_styles'][ $h ] = [ 'src' => $src, 'ver' => $ver ]; }
function wp_dequeue_style( $h ) { unset( $GLOBALS['tm_styles'][ $h ] ); }

/** The queued scripts as HTML, dependencies first. */
function tm_print_scripts() {
    $done = []; $out = '';
    $emit = function ( $h ) use ( &$emit, &$done, &$out ) {
        if ( isset( $done[ $h ] ) || ! isset( $GLOBALS['tm_scripts'][ $h ] ) ) return;
        $done[ $h ] = true;
        $s = $GLOBALS['tm_scripts'][ $h ];
        foreach ( $s['deps'] as $d ) $emit( $d );
        foreach ( $s['data'] as $name => $data ) $out .= '<script>var ' . preg_replace( '/[^A-Za-z0-9_$]/', '', $name ) . ' = ' . wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES ) . ";</script>\n";
        if ( $s['src'] !== '' ) $out .= '<script src="' . esc_url( $s['ver'] ? add_query_arg( 'ver', rawurlencode( (string) $s['ver'] ), $s['src'] ) : $s['src'] ) . "\"></script>\n";
    };
    foreach ( $GLOBALS['tm_scripts'] as $h => $s ) if ( ! empty( $s['queued'] ) ) $emit( $h );
    return $out;
}
function tm_print_styles() {
    $out = '';
    foreach ( $GLOBALS['tm_styles'] as $s ) if ( $s['src'] !== '' ) $out .= '<link rel="stylesheet" href="' . esc_url( $s['ver'] ? add_query_arg( 'ver', rawurlencode( (string) $s['ver'] ), $s['src'] ) : $s['src'] ) . "\">\n";
    return $out;
}

/* ----------------------------------------------------------------- start */

/** Opens the database and loads the plugin. Returns false (after printing why) if the data folder can't be used. */
function tm_boot() {
    if ( ! class_exists( 'PDO' ) || ! in_array( 'sqlite', PDO::getAvailableDrivers(), true ) ) {
        http_response_code( 500 );
        exit( 'Telemetry cannot open its database: the bundled PHP runtime has no SQLite support.' );
    }
    global $wpdb;
    $dir = rtrim( (string) getenv( 'TELEMETRY_DATA_DIR' ), '/\\' );
    if ( $dir === '' ) $dir = dirname( __DIR__ ) . '/data';
    if ( ! is_dir( $dir ) ) @mkdir( $dir, 0700, true );
    if ( ! is_dir( $dir ) || ! is_writable( $dir ) ) { http_response_code( 500 ); echo 'Telemetry can\'t write to its data folder: ' . htmlspecialchars( $dir ); return false; }
    $wpdb = new Telemetry_Desktop_DB( $dir . '/telemetry.sqlite' );
    // The scripts WordPress would supply itself.
    wp_register_script( 'jquery-core', tm_base_url() . '/app-static/jquery.min.js', [], '3.7.1' );
    wp_register_script( 'jquery', '', [ 'jquery-core' ] );
    require_once dirname( __DIR__ ) . '/plugin/telemetry.php';
    do_action( 'init' );
    return true;
}
