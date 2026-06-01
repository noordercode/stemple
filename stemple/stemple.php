<?php
/**
 * Plugin Name: Stemple
 * Plugin URI: https://github.com/noordercode/stemple
 * Description: Client-review player: single video with up to 6 audio stems (on/off toggles) in tight sync. Optional persistence and lightweight logging.
 * Version: 1.0.0
 * Requires at least: 6.4
 * Requires PHP: 8.1
 * Author: Stan van den Baar
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: stemple
 */

if (!defined('ABSPATH')) { exit; }

// Load classes
foreach ([
    'class-stemple-plugin.php',
    'class-stemple-installer.php',
    'class-stemple-cpt.php',
    'class-stemple-access.php',
    'class-stemple-admin.php',
    'class-stemple-shortcode.php',
    'class-stemple-logger.php',
    'class-stemple-alerts.php',
] as $file) {
    require_once __DIR__ . '/includes/' . $file;
}

// Activation (DB + options)
register_activation_hook(__FILE__, ['Stemple_Installer', 'activate']);

// Deactivation (clear all scheduled crons)
register_deactivation_hook(__FILE__, function(){
    wp_clear_scheduled_hook('stemple_prune_logs');
    wp_clear_scheduled_hook('stemple_rotate_salt');
    wp_clear_scheduled_hook(Stemple_Alerts::CRON_HOOK);
});

// Bootstrap plugin
add_action('plugins_loaded', function(){ new Stemple_Plugin(); });
