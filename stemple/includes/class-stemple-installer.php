<?php
if (!defined('ABSPATH')) { exit; }

class Stemple_Installer {
    public static function activate(){
        self::create_table();
        self::defaults();
        self::ensure_salt();
        update_option( 'stemple_version', Stemple_Plugin::VER );
    }

    private static function create_table(){
        global $wpdb; $table = $wpdb->prefix . Stemple_Plugin::TABLE;
        $charset_collate = $wpdb->get_charset_collate();
        // Privacy-compliant logging schema: events link to a WordPress user_id
        // (authenticated viewers) or a daily-rotating pseudonymous visitor_hash
        // (anonymous), plus a coarse network_hash for session-sharing detection
        // and browser/OS buckets. No raw IP or user-agent is ever stored.
        $sql = "CREATE TABLE IF NOT EXISTS `$table` (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            created_at DATETIME NOT NULL,
            player_id VARCHAR(191) NOT NULL,
            event VARCHAR(64) NOT NULL,
            meta JSON NULL,
            user_id BIGINT UNSIGNED NULL,
            visitor_hash CHAR(64) NULL,
            network_hash CHAR(64) NULL,
            browser_family VARCHAR(32) NULL,
            browser_major VARCHAR(16) NULL,
            os_family VARCHAR(32) NULL,
            PRIMARY KEY (id),
            KEY player_id (player_id),
            KEY created_at (created_at),
            KEY idx_player_created (player_id, created_at),
            KEY idx_user_player (user_id, player_id, created_at)
        ) $charset_collate";
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);
    }

    private static function defaults(){
        if (!get_option(Stemple_Plugin::OPT)) {
            $admin = (string) get_option('admin_email');
            add_option(Stemple_Plugin::OPT, [
                'logging_enabled'   => false, // opt-in by default (privacy-first)
                'retention_days'    => 90,
                'support_url'       => '',
                // Anomaly alerts: on by default, but fire only when logging is
                // also enabled AND at least one channel (email/webhook) is set.
                'alerts_enabled'    => true,
                'alert_recipients'  => $admin ? [ $admin ] : [],
                'alert_webhook_url' => '',
            ]);
        }
    }

    /**
     * Hashing salt for visitor_hash / network_hash. Generated once; the daily
     * `stemple_rotate_salt` cron rotates it thereafter, bounding pseudonymous
     * tracking to a 24-hour window. Idempotent — safe to call repeatedly.
     */
    private static function ensure_salt(){
        if ( ! get_option('stemple_log_salt') ) {
            update_option('stemple_log_salt', wp_generate_password(64, true, true));
            update_option('stemple_log_salt_rotated_at', current_time('mysql'));
        }
    }

    /**
     * Runs on every plugins_loaded; exits immediately once the stored version
     * matches VER (a single option read, effectively free). Ensures the table
     * and salt exist on update paths that don't re-fire the activation hook,
     * then stamps the version. New schema/option migrations go here as the
     * plugin evolves — gated by version_compare( $installed, 'X.Y.Z', '<' ).
     */
    public static function upgrade(): void {
        $installed = get_option( 'stemple_version', '0.0.0' );
        if ( version_compare( $installed, Stemple_Plugin::VER, '>=' ) ) return;

        self::create_table(); // dbDelta — idempotent, applies any schema delta
        self::ensure_salt();

        update_option( 'stemple_version', Stemple_Plugin::VER );
    }
}
