<?php

/**
 * SocialPromoter Core
 *
 * Bootstraps all plugin components on plugins_loaded. Owns the deactivation
 * hook and the DB upgrade check.
 *
 * @package PublisherKits_SocialPromoter
 */
if ( !defined( 'ABSPATH' ) ) {
    exit;
}
/**
 * Class PKITS_SP_Core
 */
class PKITS_SP_Core {
    /**
     * Plugin singleton instance.
     *
     * @var PKITS_SP_Core|null
     */
    private static $instance = null;

    /**
     * Admin handler instance.
     *
     * @var PKITS_SP_Admin
     */
    private $admin;

    /**
     * Metabox handler instance.
     *
     * @var PKITS_SP_Metabox
     */
    private $metabox;

    /**
     * Queue handler instance.
     *
     * @var PKITS_SP_Queue
     */
    private $queue;

    /**
     * Nudge handler instance.
     *
     * @var PKITS_SP_Nudge
     */
    private $nudge;

    /**
     * Private constructor — use ::init().
     */
    private function __construct() {
        PKITS_SP_Installer::maybe_upgrade();
        // Register platform connectors.
        PKITS_SP_Platform_Registry::register( new PKITS_SP_Connector_X() );
        PKITS_SP_Platform_Registry::register( new PKITS_SP_Connector_Facebook() );
        PKITS_SP_Platform_Registry::register( new PKITS_SP_Connector_LinkedIn() );
        PKITS_SP_Platform_Registry::register( new PKITS_SP_Connector_Bluesky() );
        // Pinterest is Pro, so its file is stripped from the free build. Registering
        // it unguarded fatals the whole plugin there on a class that was removed on
        // purpose - the free-build half of the 23 Nov 2026 breakage. The four above
        // are free-tier and always present, so only this one needs the guard.
        //
        // Both halves of that guard are load-bearing, and they answer different
        // questions. class_exists() asks whether this is the premium BUILD, which is
        // what stops the free build fatalling. PKITS_SP_PRO asks whether this site
        // may USE premium code right now - an active licence, a trial, or the estate
        // override. A premium build whose licence has lapsed passes the first and
        // fails the second, and until 12 Dec 2026 it kept Pinterest while every other
        // Pro feature switched itself off, because Pinterest was the one Pro feature
        // gated on build type alone (~30 other call sites test PKITS_SP_PRO).
        // Leaving it unregistered puts such a site in exactly the shape the free build
        // is already in, which is the only shape the rest of the plugin is written to
        // tolerate: every derived list - get_labels(), get_badges(), get_char_limits(),
        // filter_known() - reads the registry, so one guard removes it everywhere at
        // once rather than leaving a half-present platform behind.
        if ( class_exists( 'PKITS_SP_Connector_Pinterest' ) && defined( 'PKITS_SP_PRO' ) && PKITS_SP_PRO ) {
            PKITS_SP_Platform_Registry::register( new PKITS_SP_Connector_Pinterest() );
        }
        $this->admin = new PKITS_SP_Admin();
        $this->metabox = new PKITS_SP_Metabox();
        $this->queue = new PKITS_SP_Queue();
        $this->nudge = new PKITS_SP_Nudge();
        $this->register_hooks();
    }

    /**
     * Initialise the plugin. Called on plugins_loaded.
     *
     * @return PKITS_SP_Core
     */
    public static function init() {
        if ( null === self::$instance ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Plugin deactivation handler. Clears scheduled cron events.
     *
     * @return void
     */
    public static function deactivate() {
        // WP Cron events are cleared on deactivation. We do not remove the queue
        // table or options — data is preserved. Use wp_unschedule_hook: it removes
        // EVERY event for a hook regardless of args, so the per-item fire and boost
        // events (which carry a queue_id / post_id, and so are NOT matched by an
        // argless wp_clear_scheduled_hook) are actually cleared.
        wp_unschedule_hook( PKITS_SP_Queue::CRON_HOOK );
        // Stats are premium-only (class stripped from the free build); the hook
        // name is a literal so deactivation clears it on every build.
        wp_unschedule_hook( 'pkits_sp_refresh_stats' );
        // PKITS_SP_Automation is a premium-only class stripped from the free build,
        // so its hook names are referenced here as literals — deactivation runs on
        // the free build too and must not depend on the class being present.
        wp_unschedule_hook( 'pkits_sp_automation_tick' );
        // PKITS_SP_Automation::TICK_HOOK.
        wp_unschedule_hook( 'pkits_sp_run_boost' );
        // PKITS_SP_Automation::BOOST_HOOK.
    }

    /**
     * Register all WordPress hooks.
     *
     * @return void
     */
    private function register_hooks() {
        // Queue cron.
        $this->queue->register_hooks();
        // Nudge system.
        $this->nudge->register_hooks();
        // Pinterest's OAuth callback. Registered OUTSIDE the is_admin() block on
        // purpose: a REST request is not an admin request, so inside it the route
        // would never exist and every Pinterest connection would 404.
        add_action( 'rest_api_init', array($this->admin, 'register_rest_routes') );
        // Admin.
        if ( is_admin() ) {
            add_action( 'admin_menu', array($this->admin, 'register_menus') );
            add_action( 'admin_enqueue_scripts', array($this->admin, 'enqueue_assets') );
            add_action( 'admin_notices', array($this->admin, 'show_admin_notice') );
            add_action( 'admin_init', array($this->admin, 'handle_oauth_callback') );
            // Form POST handlers.
            add_action( 'admin_post_pkits_sp_save_credentials', array($this->admin, 'handle_save_credentials') );
            add_action( 'admin_post_pkits_sp_linkedin_callback', array($this->admin, 'process_linkedin_relay_callback') );
            add_action( 'admin_post_pkits_sp_delete_account', array($this->admin, 'handle_delete_account') );
            add_action( 'admin_post_pkits_sp_reconnect_account', array($this->admin, 'handle_reconnect_account') );
            add_action( 'admin_post_pkits_sp_bluesky_connect', array($this->admin, 'handle_bluesky_connect') );
            add_action( 'admin_post_pkits_sp_save_active_accounts', array($this->admin, 'handle_save_active_accounts') );
            add_action( 'admin_post_pkits_sp_save_pinterest_boards', array($this->admin, 'handle_save_pinterest_boards') );
            add_action( 'admin_post_pkits_sp_cancel_queue_item', array($this->admin, 'handle_cancel_queue_item') );
            add_action( 'admin_post_pkits_sp_save_settings', array($this->admin, 'handle_save_settings') );
            // Metabox - registration on add_meta_boxes, AJAX on admin_init.
            add_action( 'add_meta_boxes', array($this->metabox, 'register') );
            add_action( 'admin_init', array($this->metabox, 'register_ajax_handlers') );
            add_action( 'admin_init', array($this->admin, 'register_compose_ajax_handlers') );
            add_action( 'admin_init', array($this->admin, 'register_post_search_ajax_handlers') );
            add_action( 'admin_init', array($this->admin, 'register_preview_ajax_handlers') );
        }
        // Translations: WordPress.org auto-loads them for the plugin slug since WP
        // 4.6, and this plugin requires 6.0+, so no load_plugin_textdomain() call
        // is needed.
    }

}
