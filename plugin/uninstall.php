<?php
/**
 * Runs when the plugin is deleted from the Plugins screen (not when it is only
 * deactivated). Removes everything Telemetry stored: its three tables, its options,
 * its schedule checkpoints, each user's theme choice and the nightly check.
 */
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) exit;

global $wpdb;

foreach ( [ 'telemetry_channels', 'telemetry_programs', 'telemetry_days', 'telemetry_asrun' ] as $telemetry_table ) {
    $wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}{$telemetry_table}" );
}

foreach ( [
    'telemetry_db_version', 'telemetry_channels',
    'xmltv_program_library', 'xmltv_saved_presets',
    'telemetry_mediatailor', 'telemetry_mediatailor_tokens', 'telemetry_publish', 'telemetry_library_verify_report',
    'telemetry_weekly', 'telemetry_day_templates',
    'telemetry_log', 'telemetry_history', 'telemetry_rules', 'telemetry_health', 'telemetry_mt_fetch',
] as $telemetry_option ) {
    delete_option( $telemetry_option );
}

// Schedule checkpoints (transients) and the public guide's short-lived cache.
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_telemetry\\_%' OR option_name LIKE '\\_transient\\_timeout\\_telemetry\\_%'" );

delete_metadata( 'user', 0, 'telemetry_theme', '', true );
wp_clear_scheduled_hook( 'telemetry_nightly' );
