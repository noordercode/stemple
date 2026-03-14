<?php
/**
 * Stemple uninstall script.
 * Runs when the plugin is deleted via the WordPress admin.
 */
if (!defined('WP_UNINSTALL_PLUGIN')) { exit; }

global $wpdb;

// Drop logs table
$table = $wpdb->prefix . 'stemple_logs';
$wpdb->query("DROP TABLE IF EXISTS `$table`");

// Remove options
delete_option('stemple_options');
delete_option('stemple_version');
delete_option('stemple_log_salt');
delete_option('stemple_log_salt_rotated_at');
delete_option('stemple_alert_dedup'); // v0.8.7 anomaly-alert dedup map

// Delete all saved player configs
$players = get_posts([
    'post_type'   => 'stemple_player',
    'numberposts' => -1,
    'post_status' => 'any',
]);
foreach ( $players as $p ) {
    wp_delete_post( $p->ID, true );
}

// Delete all access groups
$groups = get_posts([
    'post_type'   => 'stemple_group',
    'numberposts' => -1,
    'post_status' => 'any',
]);
foreach ( $groups as $g ) {
    wp_delete_post( $g->ID, true );
}

// Clear scheduled crons
wp_clear_scheduled_hook('stemple_prune_logs');
wp_clear_scheduled_hook('stemple_rotate_salt');
wp_clear_scheduled_hook('stemple_detect_anomalies'); // v0.8.7 anomaly cron
