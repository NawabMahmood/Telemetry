<?php
/** Ease-of-use tests. Run from the plugin folder:  php tests/easy-test.php */
if ( PHP_SAPI !== 'cli' ) exit;
define( 'ABSPATH', __DIR__ . '/' );
define( 'TELEMETRY_VERSION', 'test' );
define( 'ARRAY_A', 'ARRAY_A' );
function wp_strip_all_tags( $s ) { return strip_tags( $s ); }
function wp_timezone() { return new DateTimeZone( 'America/Chicago' ); }
$GLOBALS['opts'] = [];
function get_option( $k, $d = false ) { return $GLOBALS['opts'][ $k ] ?? $d; }
function update_option( $k, $v, $a = null ) { $GLOBALS['opts'][ $k ] = $v; return true; }
function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
function sanitize_title( $s ) { return trim( strtolower( preg_replace( '/[^A-Za-z0-9]+/', '-', (string) $s ) ), '-' ); }
function admin_url( $p = '' ) { return 'http://x/wp-admin/' . $p; }
function add_query_arg( $a, $b = null, $c = null ) { if ( is_array( $a ) ) { $url = $b; $args = $a; } else { $url = $c; $args = [ $a => $b ]; } foreach ( $args as $k => $v ) $url .= ( strpos( $url, '?' ) === false ? '?' : '&' ) . $k . '=' . $v; return $url; }
class Fake_DB { public $prefix = 'wp_'; public function get_results( $s, $o = null ) { return []; } public function get_row( $s, $o = null ) { return null; } public function get_col( $s ) { return []; } public function prepare( $s, ...$a ) { return $s; } public function suppress_errors( $on = true ) { return false; } }
$wpdb = new Fake_DB();
require __DIR__ . '/../includes/class-telemetry-settings.php';
require __DIR__ . '/../includes/class-telemetry-scheduler.php';
require __DIR__ . '/../includes/class-telemetry-rights.php';
require __DIR__ . '/../includes/class-telemetry-suggest.php';
require __DIR__ . '/../includes/class-telemetry-easy.php';
$p = 0; $f = 0;
function t( $ok, $label, $detail = '' ) { global $p, $f; if ( $ok ) { $p++; return; } $f++; echo "FAIL: $label" . ( $detail !== '' ? "\n      $detail" : '' ) . "\n"; }
function a( $title, $mins, $x = [] ) { return array_merge( [ 'title' => $title, 'duration' => (int) round( $mins * 60 ), 'category' => 'feature', 'url' => 'https://cdn.example.com/' . rawurlencode( $title ) . '.m3u8', 'series' => '', 'episode_num' => '', 'rating' => '', 'date' => '' ], $x ); }
$now = ( new DateTime( '2026-11-25 12:00', wp_timezone() ) )->getTimestamp();

/* titles and links */
t( Telemetry_Easy::title_from_url( 'https://cdn.example.com/shows/big_show-episode%202/index.m3u8' ) === 'Big Show Episode 2', 'a title comes from the folder when the file is just "index"', Telemetry_Easy::title_from_url( 'https://cdn.example.com/shows/big_show-episode%202/index.m3u8' ) );
t( Telemetry_Easy::title_from_url( 'https://x.example/v/morning.news.2026.mp4?token=1' ) === 'Morning News 2026' && Telemetry_Easy::title_from_url( 'https://x.example/' ) === 'X.example', 'file names and bare hosts become titles' );
$r = Telemetry_Easy::parse_links( "https://a.example/one.m3u8\n\n  My Title | https://a.example/two.m3u8 \nThird,https://a.example/3.m3u8\nhttps://a.example/one.m3u8\nnot a link\nftp://a.example/x.m3u8\nSee https://a.example/four.m3u8." );
t( array_column( $r['links'], 'title' ) === [ 'One', 'My Title', 'Third', 'See' ] && array_column( $r['links'], 'url' )[3] === 'https://a.example/four.m3u8' && count( $r['bad'] ) === 2, 'links are read one per line, with optional titles; repeats and non-links are set aside', json_encode( $r ) );

/* paste links */
$probe = function ( $url ) { return strpos( $url, 'slow' ) !== false ? null : 600; };
$GLOBALS['opts']['xmltv_program_library'] = [ 'x' => a( 'Have', 10, [ 'url' => 'https://a.example/have.m3u8' ] ) ];
$r = Telemetry_Easy::import_links( "https://a.example/new-one.m3u8\nhttps://a.example/slow.m3u8\nhttps://a.example/have.m3u8\nrubbish", 'promo', time() + 30, $probe );
t( $r['added'] === 2 && $r['measured'] === 1 && $r['guessed'] === 1 && $r['dupes'] === 1 && $r['bad'] === 1 && count( $GLOBALS['opts']['xmltv_program_library'] ) === 3, 'pasting adds new links, measures what it can, and skips what is already there', json_encode( $r ) );
$added = $GLOBALS['opts']['xmltv_program_library'][ $r['ids'][0] ];
t( $added['title'] === 'New One' && $added['duration'] === 600 && $added['category'] === 'promo' && $GLOBALS['opts']['xmltv_program_library'][ $r['ids'][1] ]['duration'] === 1800, 'a measured video gets its real length; an unmeasured one 30 minutes' );
t( strpos( Telemetry_Easy::links_message( $r ), 'Added 2 videos.' ) === 0 && strpos( Telemetry_Easy::links_message( $r ), 'set to 30 minutes' ) !== false, 'the message says what happened' );
$r = Telemetry_Easy::import_links( 'https://a.example/late.m3u8', 'feature', time() - 1, function () { return 999; } );
t( $r['added'] === 1 && $r['guessed'] === 1, 'out of time: the video is still added, unmeasured' );
$many = ''; for ( $i = 0; $i < Telemetry_Easy::PASTE_MAX + 5; $i++ ) $many .= "https://b.example/v$i.m3u8\n";
$r = Telemetry_Easy::import_links( $many, 'feature', time() + 30, $probe );
t( $r['added'] === Telemetry_Easy::PASTE_MAX && $r['skipped'] === 5, 'a paste is capped, and says how many were left' );
t( Telemetry_Easy::import_links( "nothing here", 'feature', time() + 5, $probe )['added'] === 0 && strpos( Telemetry_Easy::links_message( [ 'added' => 0, 'dupes' => 0, 'bad' => 1, 'measured' => 0, 'guessed' => 0, 'skipped' => 0 ] ), 'No videos were added' ) === 0, 'nothing usable adds nothing' );

/* fill it for me */
$lib = [ 'e1' => a( 'Ep 1', 20, [ 'series' => 'Show', 'episode_num' => 'S1E1' ] ), 'e2' => a( 'Ep 2', 20, [ 'series' => 'Show', 'episode_num' => 'S1E2' ] ), 'e3' => a( 'Ep 3', 20, [ 'series' => 'Show', 'episode_num' => 'S1E3' ] ),
    'm' => a( 'Movie', 90 ), 'd' => a( 'Doc', 30 ), 's' => a( 'Short', 10 ), 'p' => a( 'Promo', 0.5, [ 'category' => 'promo' ] ), 'b' => a( 'Loop', 5, [ 'category' => 'broll' ] ), 'x' => a( 'Expired', 30, [ 'rights_end' => '2026-01-01' ] ) ];
$sum = function ( $items ) { return array_sum( array_column( $items, 'duration' ) ); };
$items = Telemetry_Easy::fill( $lib, 4 * 3600, [], [], $now );
$titles = array_column( $items, 'title' );
t( $sum( $items ) <= 4 * 3600 && 4 * 3600 - $sum( $items ) < 600, 'a four-hour block is filled to within the shortest video', $sum( $items ) . 's: ' . implode( ', ', $titles ) );
t( ! array_intersect( [ 'Promo', 'Loop', 'Expired' ], $titles ), 'promos, filler and titles outside their rights are never used to fill' );
$first = []; foreach ( $titles as $i => $tt ) if ( ! isset( $first[ $tt ] ) ) $first[ $tt ] = $i;
t( $first['Ep 1'] < $first['Ep 2'] && $first['Ep 2'] < $first['Ep 3'], 'episodes go in order', implode( ', ', $titles ) );
t( count( array_unique( array_slice( $titles, 0, 6 ) ) ) === 6, 'every video is used once before anything repeats', implode( ', ', array_slice( $titles, 0, 8 ) ) );
$items = Telemetry_Easy::fill( $lib, 25 * 60, [ $lib['e1'] ], $lib['e1'], $now );
t( array_column( $items, 'title' ) === [ 'Ep 2' ], 'after episode 1 with 25 minutes left, episode 2 is the pick', json_encode( array_column( $items, 'title' ) ) );
t( Telemetry_Easy::fill( $lib, 5 * 60, [], [], $now ) === [] && Telemetry_Easy::fill( [], 3600, [], [], $now ) === [] && Telemetry_Easy::fill( $lib, 0, [], [], $now ) === [], 'too little room, an empty library or no room gives nothing' );
t( $sum( Telemetry_Easy::fill( [ 'only' => a( 'Only', 7 ) ], 3600, [], [], $now ) ) === 56 * 60, 'a one-video library repeats to fill the block' );

/* sample */
$s = Telemetry_Easy::sample_assets();
t( count( $s ) === 6 && ! array_filter( array_keys( $s ), function ( $id ) { return strpos( $id, Telemetry_Easy::SAMPLE_PREFIX ) !== 0; } ) && ! array_filter( $s, function ( $x ) { return $x['duration'] <= 0 || strpos( $x['url'], 'https://' ) !== 0; } ), 'sample videos are marked as samples and complete' );
t( count( array_unique( array_column( $s, 'url' ) ) ) === 6, 'each sample has its own link, so run counts and matching stay separate' );

/* search */
$GLOBALS['opts']['xmltv_program_library'] = [ 'a' => a( 'Harbor Lights: Episode 1', 22, [ 'series' => 'Harbor Lights' ] ), 'b' => a( 'Nature Hour', 50 ) ];
$labels = function ( $q ) { return array_map( function ( $r ) { return $r['type'] . ':' . $r['label']; }, Telemetry_Easy::search( $q ) ); };
t( $labels( 'time zone' )[0] === 'Setting:Time zone', 'a setting is found by name', json_encode( $labels( 'time zone' ) ) );
t( in_array( 'Video:Harbor Lights: Episode 1', $labels( 'harbor' ), true ) && in_array( 'Video:Nature Hour', $labels( 'NATURE' ), true ), 'videos are found by title, any case' );
t( in_array( 'Screen:Library', $labels( 'spreadsheet' ), true ) && in_array( 'Help:Rights', $labels( 'licence' ), true ) && in_array( 'Setting:Theme and colors', $labels( 'dark' ), true ), 'screens, help and settings are found by related words' );
t( $labels( 'zzzz' ) === [] && $labels( '' ) === [] && count( Telemetry_Easy::search( 'e' ) ) <= 12, 'no match gives nothing; results are capped' );
foreach ( Telemetry_Easy::index() as $row ) { if ( count( $row ) !== 4 || strpos( $row[2], 'http://x/wp-admin/admin.php?page=xmltv-generator' ) !== 0 ) { t( false, 'index row is well formed', json_encode( $row ) ); } }
t( true, 'every index row has a type, label, link and keywords' );

echo "$p passed, $f failed\n";
exit( $f ? 1 : 0 );
