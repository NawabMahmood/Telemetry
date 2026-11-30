<?php
/**
 * Run by the app in a separate PHP process (never through the local server), so a long
 * job such as the nightly link check can't freeze the window:   php cron.php
 * Prints the hooks it ran, one per line.
 */
if ( PHP_SAPI !== 'cli' ) exit;
set_time_limit( 600 );
if ( ! defined( 'DOING_CRON' ) ) define( 'DOING_CRON', true );
require __DIR__ . '/wp/shim.php';
if ( ! tm_boot() ) exit( 1 );
do_action( 'admin_init' );   // database upgrades, and makes sure the nightly check is scheduled
foreach ( tm_run_due_events() as $hook ) echo $hook, "\n";
