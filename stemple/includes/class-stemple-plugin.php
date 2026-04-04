<?php
if (!defined('ABSPATH')) { exit; }

class Stemple_Plugin {
    const VER = '0.8.0';
    const OPT = 'stemple_options';
    const TABLE = 'stemple_logs';

    /** @var Stemple_Admin */
    public $admin;
    /** @var Stemple_Shortcode */
    public $shortcode;
    /** @var Stemple_Logger */
    public $logger;
    /** @var Stemple_Access */
    public $access;

    public function __construct(){
        // Run version-aware migrations before anything else
        Stemple_Installer::upgrade();

        // Instances
        $this->admin = new Stemple_Admin($this);
        $this->shortcode = new Stemple_Shortcode($this);
        $this->logger = new Stemple_Logger($this);
        $this->access = new Stemple_Access();
        $this->access->register();

        // Hooks owned by components
        add_action('init', ['Stemple_CPT', 'register']);
        add_action('init', [$this->shortcode, 'register']);
        add_action('admin_init', [$this->admin, 'admin_init']);
        add_action('admin_menu', [$this->admin, 'admin_menu']);
        add_action('admin_enqueue_scripts', [$this->admin, 'admin_enqueue_scripts']);
        // Authenticated only — anonymous logging dropped in v0.8.4 to eliminate
        // DoS surface on the logs table and keep PII collection consensual via
        // the WP login flow. Logged-out POSTs to admin-ajax.php?action=stemple_log
        // now return WP's default `0` (action not registered).
        add_action('wp_ajax_stemple_log', [$this->logger, 'ajax_log']);

        // Log retention cron
        add_action('stemple_prune_logs', [$this->logger, 'prune_old_logs']);
        if (!wp_next_scheduled('stemple_prune_logs')) {
            wp_schedule_event(time(), 'daily', 'stemple_prune_logs');
        }

        // Daily salt rotation for visitor_hash / network_hash (v0.8.4)
        add_action('stemple_rotate_salt', ['Stemple_Logger', 'rotate_salt']);
        if (!wp_next_scheduled('stemple_rotate_salt')) {
            wp_schedule_event(strtotime('tomorrow midnight'), 'daily', 'stemple_rotate_salt');
        }

        // Daily anomaly-detection cron. Registers its own hook + schedules at
        // 03:00 site-local — off-peak, clear of the midnight salt rotation.
        Stemple_Alerts::bootstrap();
    }
}