<?php
/**
 * Plugin Name: Telemetry (v9 OO Engine)
 * Description: Enterprise EPG scheduling tool. Manage channels, export M3U8s/XML/CSV via direct admin-ajax handlers, and utilize the TV Guide EPG Matrix Grid, Interstitial Rotation Pool, and Pre-Flight console.
 * Version: 10.9.0
 * Author: StreamingIdiot
 * Requires at least: 5.8
 * Requires PHP: 7.4
 * Text Domain: telemetry
 * Domain Path: /languages
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

if ( ! defined( 'ABSPATH' ) ) exit;

define( 'TELEMETRY_VERSION', '10.9.0' );
define( 'TELEMETRY_DB_VERSION', 5 );   // raise when the tables or stored data change; see telemetry_maybe_upgrade()
define( 'TELEMETRY_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'TELEMETRY_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

register_activation_hook( __FILE__, 'telemetry_activate' );
register_deactivation_hook( __FILE__, 'telemetry_deactivate' );

/** Deactivating stops the nightly link check; data stays until the plugin is deleted (uninstall.php). */
function telemetry_deactivate() {
    if ( function_exists( 'wp_clear_scheduled_hook' ) ) wp_clear_scheduled_hook( 'telemetry_nightly' );
}

function telemetry_install_custom_tables() {
    global $wpdb;
    $charset_collate = $wpdb->get_charset_collate();

    $sql = "
    CREATE TABLE {$wpdb->prefix}telemetry_channels (
        id mediumint(9) NOT NULL AUTO_INCREMENT,
        channel_key varchar(100) NOT NULL,
        channel_id varchar(100) NOT NULL,
        channel_name varchar(255) NOT NULL,
        start_date date NOT NULL,
        start_time time NOT NULL,
        days smallint(5) NOT NULL DEFAULT 7,
        block_duration_hours float NOT NULL DEFAULT 4,
        broll_enable varchar(10) NOT NULL DEFAULT 'no',
        interstitials_enable varchar(10) NOT NULL DEFAULT 'no',
        promo_interval smallint(5) NOT NULL DEFAULT 30,
        commercial_interval smallint(5) NOT NULL DEFAULT 15,
        PRIMARY KEY  (id),
        UNIQUE KEY channel_key (channel_key)
    ) $charset_collate;

    CREATE TABLE {$wpdb->prefix}telemetry_programs (
        id bigint(20) NOT NULL AUTO_INCREMENT,
        channel_key varchar(100) NOT NULL,
        list_type varchar(20) NOT NULL,
        sort_order mediumint(9) NOT NULL DEFAULT 0,
        duration int(11) NOT NULL DEFAULT 0,
        title varchar(255) NOT NULL,
        description text,
        url text,
        url_status varchar(50) DEFAULT '',
        vod_source varchar(255) DEFAULT '',
        category varchar(50) DEFAULT 'feature',
        sub_title varchar(255) DEFAULT '',
        episode_num varchar(50) DEFAULT '',
        icon_url text,
        rating varchar(20) DEFAULT '',
        release_year varchar(10) DEFAULT '',
        is_new tinyint(1) DEFAULT 0,
        is_live tinyint(1) DEFAULT 0,
        target_time time DEFAULT '00:00:00',
        is_locked tinyint(1) DEFAULT 0,
        series varchar(255) DEFAULT '',
        PRIMARY KEY  (id),
        KEY ch_list_sort (channel_key, list_type, sort_order)
    ) $charset_collate;

    CREATE TABLE {$wpdb->prefix}telemetry_days (
        id bigint(20) NOT NULL AUTO_INCREMENT,
        channel_key varchar(100) NOT NULL,
        air_date date NOT NULL,
        items longtext NOT NULL,
        updated_at datetime NOT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY ch_day (channel_key,air_date)
    ) $charset_collate;
    ";
    // The as-run record (what aired, day by day): see Telemetry_AsRun.
    if ( class_exists( 'Telemetry_AsRun' ) ) $sql .= "\n    " . Telemetry_AsRun::schema( $charset_collate ) . "\n";

    require_once( ABSPATH . 'wp-admin/includes/upgrade.php' );
    dbDelta( $sql );
}

function telemetry_activate() {
    telemetry_maybe_upgrade();
}

/**
 * Brings the database up to TELEMETRY_DB_VERSION. Runs on activation and on every
 * admin load, because WordPress doesn't fire activation hooks when a plugin updates.
 * Each step runs once and is safe to repeat.
 */
function telemetry_maybe_upgrade() {
    $from = intval( get_option( 'telemetry_db_version', 0 ) );
    if ( $from >= TELEMETRY_DB_VERSION ) return;
    global $wpdb;

    telemetry_install_custom_tables();

    if ( $from < 2 ) {
        // 1. Channels from very old versions were kept in an option. Move them into the tables.
        $legacy = get_option( 'telemetry_channels', [] );
        $have   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}telemetry_channels" );
        if ( $have === 0 && is_array( $legacy ) && $legacy ) {
            foreach ( $legacy as $key => $ch ) {
                $key = sanitize_title( $key );
                if ( $key === '' || ! is_array( $ch ) ) continue;
                $wpdb->insert( "{$wpdb->prefix}telemetry_channels", [
                    'channel_key'          => $key,
                    'channel_id'           => (string) ( $ch['id'] ?? $key . '.tv' ),
                    'channel_name'         => (string) ( $ch['name'] ?? $key ),
                    'start_date'           => (string) ( $ch['start_date'] ?? wp_date( 'Y-m-d' ) ),
                    'start_time'           => (string) ( $ch['start_time'] ?? '00:00:00' ),
                    'days'                 => max( 1, min( 366, intval( $ch['days'] ?? 7 ) ) ),
                    'block_duration_hours' => floatval( $ch['block_duration_hours'] ?? 4 ),
                    'broll_enable'         => ( $ch['broll_enable'] ?? 'no' ) === 'yes' ? 'yes' : 'no',
                    'interstitials_enable' => ( $ch['interstitials_enable'] ?? 'no' ) === 'yes' ? 'yes' : 'no',
                    'promo_interval'       => intval( $ch['promo_interval'] ?? 30 ),
                    'commercial_interval'  => intval( $ch['commercial_interval'] ?? 15 ),
                ] );
                foreach ( [ 'main' => 'programs', 'broll' => 'broll', 'interstitial' => 'interstitials', 'fixed' => 'fixed' ] as $type => $list ) {
                    Telemetry_Admin::insert_list_to_db( $key, $type, Telemetry_Scheduler::normalize_input( $ch[ $list ] ?? [], in_array( $type, [ 'main', 'fixed' ], true ) ) );
                }
            }
        }

        // 2. loop_playlist was always 'yes' and never read.
        if ( $wpdb->get_var( "SHOW COLUMNS FROM {$wpdb->prefix}telemetry_channels LIKE 'loop_playlist'" ) ) {
            $wpdb->query( "ALTER TABLE {$wpdb->prefix}telemetry_channels DROP COLUMN loop_playlist" );
        }

        // 3. Old versions could store an invalid start date (0000-00-00). Use today instead.
        $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}telemetry_channels SET start_date = %s WHERE start_date < %s", wp_date( 'Y-m-d' ), '2000-01-01' ) );

        // 4. Compiled playlists in uploads/telemetry/ were public at guessable URLs and went
        //    stale between saves. The M3U8 feed replaces them.
        $u   = wp_upload_dir( null, false );
        $dir = trailingslashit( $u['basedir'] ) . 'telemetry';
        if ( is_dir( $dir ) ) {
            foreach ( (array) glob( $dir . '/*.m3u8' ) as $f ) @unlink( $f );
            @rmdir( $dir );
        }
    }

    // Version 3 adds {prefix}telemetry_days (custom day layouts); dbDelta above creates it.
    // Version 4 adds the `series` column to {prefix}telemetry_programs (series slots); dbDelta adds it.

    update_option( 'telemetry_db_version', TELEMETRY_DB_VERSION, false );
}

require_once TELEMETRY_PLUGIN_DIR . 'includes/class-telemetry-core.php';

add_action( 'admin_init', 'telemetry_maybe_upgrade' );

/** Translations: the text visitors see (the shortcodes) is translatable; drop .mo files in /languages. */
function telemetry_load_textdomain() {
    load_plugin_textdomain( 'telemetry', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
}
add_action( 'init', 'telemetry_load_textdomain' );

function run_telemetry() {
    $telemetry = new Telemetry_Core();
    $telemetry->init();
}
run_telemetry();
