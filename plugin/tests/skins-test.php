<?php
/** Theme list tests. Run from the plugin folder:  php tests/skins-test.php */
if ( PHP_SAPI !== 'cli' ) exit;
define( 'ABSPATH', __DIR__ . '/' );
$p = 0; $f = 0;
function t( $ok, $label, $detail = '' ) { global $p, $f; if ( $ok ) { $p++; return; } $f++; echo "FAIL: $label" . ( $detail !== '' ? "\n      $detail" : '' ) . "\n"; }
$skins = include __DIR__ . '/../includes/skins.php';
$css   = preg_replace( '~/\*.*?\*/~s', '', file_get_contents( __DIR__ . '/../assets/css/telemetry-skins.css' ) );   // without comments
t( is_array( $skins ) && count( $skins ) === 19, 'nineteen themes', (string) count( (array) $skins ) );
$lum = function ( $hex ) { $c = []; foreach ( [ 1, 3, 5 ] as $i ) { $v = hexdec( substr( $hex, $i, 2 ) ) / 255; $c[] = $v <= 0.03928 ? $v / 12.92 : pow( ( $v + 0.055 ) / 1.055, 2.4 ); } return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2]; };
$ratio = function ( $a, $b ) use ( $lum ) { $x = $lum( $a ); $y = $lum( $b ); return ( max( $x, $y ) + 0.05 ) / ( min( $x, $y ) + 0.05 ); };
foreach ( $skins as $name => $s ) {
    t( preg_match( '/^[a-z]+$/', $name ) === 1 && $s['label'] !== '' && in_array( $s['scheme'], [ 'light', 'dark' ], true ) && count( $s['swatch'] ) === 3, "$name: well formed" );
    t( strpos( $css, "html:has(> body.tm-skin-$name) { color-scheme: {$s['scheme']}; }" ) !== false, "$name: sets its light or dark scheme" );
    if ( ! preg_match( '/^body\.tm-skin-' . $name . ' \{ ([^}]*--tm-surface[^}]*)\}/m', $css, $m ) ) { t( false, "$name: has a token block" ); continue; }
    $tok = [];
    foreach ( explode( ';', $m[1] ) as $d ) { if ( strpos( $d, ':' ) === false ) continue; list( $k, $v ) = array_map( 'trim', explode( ':', $d, 2 ) ); $tok[ $k ] = $v; }
    $need = [ '--tm-canvas', '--tm-surface', '--tm-sunken', '--tm-line', '--tm-ink', '--tm-muted', '--tm-faint', '--tm-accent', '--tm-on-accent', '--tm-ok-ink', '--tm-warn-ink', '--tm-bad-ink', '--tm-console', '--tm-console-ink', '--tm-radius' ];
    t( ! array_diff( $need, array_keys( $tok ) ), "$name: defines every token the screens rely on", implode( ' ', array_diff( $need, array_keys( $tok ) ) ) );
    // Readable text: body text 7:1 on panels, secondary text and anything used as text 4.5:1 on panels and rows.
    $pairs = [ [ '--tm-ink', '--tm-surface', 7 ], [ '--tm-muted', '--tm-sunken', 4.5 ], [ '--tm-faint', '--tm-sunken', 4.5 ], [ '--tm-accent', '--tm-sunken', 4.5 ], [ '--tm-on-accent', '--tm-accent', 4.5 ],
        [ '--tm-ok-ink', '--tm-surface', 4.5 ], [ '--tm-warn-ink', '--tm-warn-tint', 4.5 ], [ '--tm-bad-ink', '--tm-sunken', 4.5 ], [ '--tm-accent-ink', '--tm-accent-tint-2', 4.5 ], [ '--tm-console-ink', '--tm-console', 7 ], [ '--tm-console-muted', '--tm-console', 4.5 ] ];
    foreach ( $pairs as $pr ) { $r = $ratio( $tok[ $pr[0] ], $tok[ $pr[1] ] ); t( $r >= $pr[2], "$name: {$pr[0]} on {$pr[1]} is readable", round( $r, 2 ) . ' < ' . $pr[2] ); }
    t( ( $s['scheme'] === 'dark' ) === ( $lum( $tok['--tm-surface'] ) < 0.2 ), "$name: its scheme matches its panels" );
}
t( strpos( $css, '<' ) === false && stripos( $css, 'javascript:' ) === false && stripos( $css, '@import' ) === false && stripos( $css, 'expression(' ) === false && ! preg_match( '/url\(\s*(?!["\']?data:image\/svg\+xml)/i', $css ), 'the stylesheet pulls in nothing from outside (only inline SVG patterns)' );
// The Streaming Idiot theme: both halves, bundled fonts, nothing from outside.
$si = preg_replace( '~/\*.*?\*/~s', '', file_get_contents( __DIR__ . '/../assets/css/telemetry-skin-si.css' ) );
t( strpos( $si, 'body.tm-skin-streamingidiot.tm-theme-dark {' ) !== false && strpos( $si, 'body.tm-skin-streamingidiot.tm-theme-light {' ) !== false && substr_count( $si, 'body.tm-skin-streamingidiot.tm-theme-system {' ) >= 2, 'the Streaming Idiot theme has a dark and a light half, and follows the system setting' );
t( strpos( $si, '--tm-canvas: #0e1030' ) !== false && strpos( $si, '--tm-surface: #191d4a' ) !== false && strpos( $si, '#fd8338' ) !== false && strpos( $si, '#db3aa1' ) !== false && strpos( $si, '#8c2ce9' ) !== false, 'it uses the style guide\'s navy stage and brand gradient' );
preg_match_all( '~url\("([^"]+)"\)~', $si, $m );
$missing = array_filter( $m[1], function ( $u ) { return strpos( $u, '../vendor/' ) !== 0 || ! file_exists( __DIR__ . '/../assets/css/' . $u ); } );
t( count( $m[1] ) === 7 && ! $missing, 'its seven font files ship with the plugin', implode( ' ', $missing ) );
t( stripos( $si, 'http' ) === false && stripos( $si, '@import' ) === false, 'it loads nothing from outside' );

echo "$p passed, $f failed\n";
exit( $f ? 1 : 0 );
