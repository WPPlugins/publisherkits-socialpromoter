<?php
/**
 * SocialPromoter wiring for the vendored BWD Review Prompt.
 *
 * ALL SocialPromoter-specific configuration for the WordPress.org review ask
 * lives here: the module in includes/review-prompt/ is host-agnostic and
 * vendored VERBATIM from its canonical home (01-Plugin-Repos/70-Shared-Modules/
 * bwd-review-prompt) - never edit the vendored copy in place.
 *
 * It behaves identically for every user and every edition: it offers nothing
 * in return for a review and sends nothing anywhere.
 * Everyone who is asked gets the same ask and the same link to help.
 *
 * SUCCESS MOMENT: at least three posts actually published to a social network.
 * A queue row reaches status 'sent' only when the network accepted the post,
 * and the health check and the channel report read 'sent' as delivered for the
 * same reason. Pending, failed and suggested rows do not count, so a site whose
 * connections never worked is never asked.
 *
 * The ask also waits for 7 days after first use, for the user's own screens of
 * this plugin, and for any Freemius opt-in to be finished; the PublisherKits
 * plugins share one cooldown ('family' => 'publisherkits'), so someone running
 * several of them is asked by one at a time.
 *
 * @package PublisherKits_SocialPromoter
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class PKITS_SP_Review_Prompt_Boot
 */
class PKITS_SP_Review_Prompt_Boot {

	/**
	 * WordPress.org slug: keys the stored answers and builds the review link.
	 *
	 * @var string
	 */
	const SLUG = 'publisherkits-socialpromoter';

	/**
	 * Posts that must have reached a network before the ask.
	 *
	 * @var int
	 */
	const SUCCESS_SENT = 3;

	/**
	 * Register this plugin's vendored module copy with the newest-wins loader
	 * and schedule the config queue. Registration only: the config carries
	 * translated strings, so it is queued on `init`.
	 *
	 * @return void
	 */
	public static function register() {
		static $done = false;
		if ( $done ) {
			return;
		}
		$done = true;

		require_once PKITS_SP_DIR . 'includes/review-prompt/review-prompt.php';
		add_action( 'init', array( __CLASS__, 'init' ), 5 );
	}

	/**
	 * Queue SocialPromoter's config.
	 *
	 * @return void
	 */
	public static function init() {
		static $queued = false;
		if ( $queued || ! class_exists( '\BlackWhiteDigital\ReviewPrompt\Loader' ) ) {
			return;
		}
		$queued = true;

		\BlackWhiteDigital\ReviewPrompt\Loader::queue(
			array(
				'slug'             => self::SLUG,
				'name'             => __( 'PublisherKits SocialPromoter', 'publisherkits-socialpromoter' ),
				'family'           => 'publisherkits',
				'screen_check'     => array( 'PKITS_SP_Support_Copilot_Boot', 'is_sp_screen' ),
				'capability'       => self::capability(),
				'capability_check' => array( __CLASS__, 'user_can' ),
				'success'          => array( __CLASS__, 'has_succeeded' ),
				'suppress'         => array( __CLASS__, 'opt_in_pending' ),
				'enabled'          => array( __CLASS__, 'enabled' ),
				'help_url'         => admin_url( 'admin.php?page=publisherkits-socialpromoter-support' ),
				'strings'          => self::strings(),
			)
		);
	}

	/**
	 * The capability that may be asked: the one this plugin's own screens use.
	 *
	 * @return string
	 */
	public static function capability() {
		return PKITS_SP_Support_Copilot_Boot::CAP;
	}

	/**
	 * Capability check for the module, resolved at check time.
	 *
	 * @param string $capability Ignored: the plugin's own capability applies.
	 * @return bool
	 */
	public static function user_can( $capability = '' ) {
		unset( $capability );
		return current_user_can( self::capability() );
	}

	/**
	 * Pre-translated strings for the notice.
	 *
	 * @return array<string,string>
	 */
	public static function strings() {
		return array(
			'message'   => sprintf(
				/* translators: %s: plugin name. */
				__( 'Has %s been useful? A short review on WordPress.org helps other publishers find it.', 'publisherkits-socialpromoter' ),
				__( 'PublisherKits SocialPromoter', 'publisherkits-socialpromoter' )
			),
			'review'    => __( 'Leave a review', 'publisherkits-socialpromoter' ),
			'later'     => __( 'Maybe later', 'publisherkits-socialpromoter' ),
			'never'     => __( 'Don\'t ask again', 'publisherkits-socialpromoter' ),
			'dismiss'   => __( 'Dismiss this notice.', 'publisherkits-socialpromoter' ),
			'new_tab'   => __( '(opens in a new tab)', 'publisherkits-socialpromoter' ),
			'help_lead' => __( 'Something not working?', 'publisherkits-socialpromoter' ),
			'help'      => __( 'Get help', 'publisherkits-socialpromoter' ),
		);
	}

	/**
	 * The success moment (see the file docblock). One count on an indexed
	 * column; the module caches the answer for a day and only asks on this
	 * plugin's own screens.
	 *
	 * @return bool
	 */
	public static function has_succeeded() {
		global $wpdb;
		$queue = $wpdb->prefix . 'pkits_sp_queue';
		if ( ! self::table_exists( $queue ) ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one query, cached for a day by the module; identifier via %i.
		$sent = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE status = %s', $queue, 'sent' ) );
		return $sent >= self::SUCCESS_SENT;
	}

	/**
	 * Whether to ask at all. Return false from the filter below to switch the
	 * review prompt off for this plugin; define BWDRP_DISABLE as true in
	 * wp-config.php to switch it off for every plugin that carries the module.
	 *
	 * @return bool
	 */
	public static function enabled() {
		/**
		 * Filters whether this plugin may ask for a WordPress.org review.
		 *
		 * @param bool $enabled Default true.
		 */
		return (bool) apply_filters( 'pkits_sp_review_prompt_enabled', true );
	}

	/**
	 * Skip the ask on the Freemius opt-in (connect) screen. It takes over this
	 * plugin's own top-level page, so no screen id can exclude it. Only that
	 * screen: a site that never finished the opt-in is still asked on every
	 * other screen of the plugin, or it would never be asked at all.
	 *
	 * Both tests, not is_activation_page() alone: the SDK answers true for it
	 * on this plugin's main page on every admin load, opted in or not, so on
	 * its own it would hide the ask from that page for good. Activation mode is
	 * the state in which the connect screen is actually shown.
	 *
	 * @return bool
	 */
	public static function opt_in_pending() {
		if ( ! function_exists( 'pkits_sp_fs' ) ) {
			return false;
		}
		$fs = pkits_sp_fs();
		return is_object( $fs )
			&& method_exists( $fs, 'is_activation_mode' )
			&& method_exists( $fs, 'is_activation_page' )
			&& $fs->is_activation_mode()
			&& $fs->is_activation_page();
	}

	/**
	 * Does a table exist? The success query must not run against a table a
	 * blocked or failed setup never created.
	 *
	 * @param string $table Fully qualified table name.
	 * @return bool
	 */
	private static function table_exists( $table ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- schema probe; the result is cached for a day by the module.
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}

	/**
	 * Uninstall: remove this plugin's first-seen record and only its own key
	 * from each user's stored answers - the rest belongs to the other plugins
	 * that ask.
	 *
	 * @return void
	 */
	public static function uninstall() {
		require_once PKITS_SP_DIR . 'includes/review-prompt/review-prompt.php';
		\BlackWhiteDigital\ReviewPrompt\Loader::boot();
		if ( class_exists( '\BlackWhiteDigital\ReviewPrompt\Prompt' ) ) {
			\BlackWhiteDigital\ReviewPrompt\Prompt::forget( self::SLUG );
		}
	}
}
