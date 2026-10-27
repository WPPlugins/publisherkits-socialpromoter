<?php
/**
 * Review Prompt — the payload: decides whether to ask, renders the ask, and
 * persists every answer.
 *
 * One instance per host plugin, but the hooks are attached ONCE for all of
 * them, so a page load shows at most one notice, chosen in queue order, and a
 * per-family cooldown spans every host. The module is host-agnostic: the
 * plugin name, its WordPress.org slug, its screens, its success moment, its
 * help link and its pre-translated strings all arrive through the config the
 * host passes to Loader::queue().
 *
 * DISMISSAL NEVER STICKS. Core's `is-dismissible` X only removes a notice from
 * the page; with no server handler it is back on the next load. Here every
 * control — the corner X, Maybe later, Don't ask again, Leave a review — is a
 * real admin-post link that records the answer in user meta and redirects
 * back, so it works with no JavaScript at all. The script only makes it
 * instant: it hides the notice at once and records the answer over AJAX. The
 * server reads that state BEFORE rendering, so a dismissed notice is never
 * printed, rather than printed and then hidden.
 *
 * WordPress.org rules this is built to: no incentive of any kind for a review,
 * no review gating (everyone gets the same ask, and the help link is shown to
 * everyone), nothing sent off-site, identical in every build of every host.
 *
 * GLOBAL NAMES. Options, user meta, transients, AJAX and admin-post actions
 * and the nonce action are global strings the PHP namespace does not protect,
 * so they carry the namespace-derived prefix black_white_digital_review_prompt_
 * (WordPress.org accepted the equivalent long form for the Support Copilot
 * after flagging its short prefix). The module defines no hook of its own and
 * no global variable: host-specific behaviour arrives through the config.
 *
 * @package BlackWhiteDigital\ReviewPrompt
 * @version 1.0.0
 */

namespace BlackWhiteDigital\ReviewPrompt;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( __NAMESPACE__ . '\\Prompt' ) ) {

	/**
	 * One host's review prompt, plus the shared per-request coordinator.
	 *
	 * @since 1.0.0
	 */
	class Prompt {

		/**
		 * Module version. Keep equal to $bwdrp_this_version in review-prompt.php.
		 */
		const MODULE_VERSION = '1.0.0';

		/**
		 * Prefix for every global string the module creates.
		 */
		const PREFIX = 'black_white_digital_review_prompt_';

		/**
		 * User meta: array keyed by slug of {status, until, snoozes, at}.
		 */
		const META_STATE = 'black_white_digital_review_prompt_state';

		/**
		 * User meta: array keyed by family of {slug, ts} - the last ask shown
		 * or answered, which drives the cooldown.
		 */
		const META_LAST = 'black_white_digital_review_prompt_last';

		/**
		 * Installed this long before the first ask (7 days).
		 */
		const MIN_AGE = 604800;

		/**
		 * Maybe later / X snooze length (30 days).
		 */
		const SNOOZE = 2592000;

		/**
		 * Snoozes allowed before the next one becomes permanent. 1 means the
		 * SECOND snooze is recorded as never.
		 */
		const MAX_SNOOZES = 1;

		/**
		 * Family cooldown between different plugins' asks (14 days).
		 */
		const COOLDOWN = 1209600;

		/**
		 * How long a success-moment answer is cached (1 day).
		 */
		const SUCCESS_TTL = 86400;

		/**
		 * Minimum gap between "shown" writes for the same ask (1 hour), so an
		 * ask on screen does not write user meta on every page load.
		 */
		const SHOWN_REFRESH = 3600;

		/**
		 * The answers a control may record. close is the corner X.
		 *
		 * @var array<int,string>
		 */
		private static $acts = array( 'done', 'later', 'never', 'close' );

		/**
		 * Every booted host, keyed by slug, in queue order.
		 *
		 * @var array<string,Prompt>
		 */
		private static $hosts = array();

		/**
		 * Whether the shared hooks are attached.
		 *
		 * @var bool
		 */
		private static $hooked = false;

		/**
		 * This request's choice: false = not decided yet, null = nothing to show.
		 *
		 * @var Prompt|null|false
		 */
		private static $choice = false;

		/**
		 * Resolved host config.
		 *
		 * @var array
		 */
		private $config;

		/**
		 * Resolved UI strings (defaults merged with host overrides).
		 *
		 * @var array<string,string>
		 */
		private $strings;

		/**
		 * Build one host's prompt.
		 *
		 * @param array $config {
		 *     Host config.
		 *
		 *     @type string        $slug             WordPress.org slug. Keys the state and builds the review URL. Required.
		 *     @type string        $name             Plugin name, pre-translated. Required.
		 *     @type string        $family           Cooldown family; plugins in one family ask one at a time. Default 'default'.
		 *     @type string[]      $screens          Screen-id prefixes that count as the host's own screens.
		 *     @type callable      $screen_check     Alternative to $screens: receives the WP_Screen, returns bool.
		 *     @type string[]      $exclude_screens  Screen-id prefixes never to ask on (onboarding, wizards).
		 *     @type string        $capability       Capability required. Default 'manage_options'.
		 *     @type callable      $capability_check Receives the capability, returns bool (host RBAC).
		 *     @type callable      $success          Returns bool: has the user reached the success moment? Cached daily.
		 *     @type callable      $suppress         Returns bool: true to skip this load (e.g. a Freemius opt-in pending).
		 *     @type bool|callable $enabled          False, or a callable returning false, switches the ask off.
		 *     @type string        $help_url         The host's Support screen, linked for everyone.
		 *     @type array         $strings          Pre-translated overrides of the default strings.
		 * }
		 */
		public function __construct( array $config ) {
			$defaults     = array(
				'slug'             => '',
				'name'             => '',
				'family'           => 'default',
				'screens'          => array(),
				'screen_check'     => null,
				'exclude_screens'  => array(),
				'capability'       => 'manage_options',
				'capability_check' => null,
				'success'          => null,
				'suppress'         => null,
				'enabled'          => true,
				'help_url'         => '',
				'strings'          => array(),
			);
			$this->config = array_merge( $defaults, $config );

			$family                 = self::clean_slug( $this->config['family'] );
			$this->config['slug']   = self::clean_slug( $this->config['slug'] );
			$this->config['family'] = ( '' === $family ) ? 'default' : $family;

			$this->strings = array_merge( $this->default_strings(), (array) $this->config['strings'] );
		}

		/**
		 * Default (English) strings. The module carries no text domain; hosts
		 * pass translated overrides via config['strings'].
		 *
		 * @return array<string,string>
		 */
		private function default_strings() {
			return array(
				'message'   => sprintf( 'Has %s been useful? A short review on WordPress.org helps other people find it.', (string) $this->config['name'] ),
				'review'    => 'Leave a review',
				'later'     => 'Maybe later',
				'never'     => 'Don\'t ask again',
				'dismiss'   => 'Dismiss this notice.',
				'new_tab'   => '(opens in a new tab)',
				'help_lead' => 'Something not working?',
				'help'      => 'Get help',
			);
		}

		/**
		 * Join the coordinator, attaching the shared hooks on the first host.
		 *
		 * @return void
		 */
		public function init() {
			if ( '' === $this->config['slug'] ) {
				return;
			}
			self::$hosts[ $this->config['slug'] ] = $this;

			if ( self::$hooked || ! function_exists( 'add_action' ) ) {
				return;
			}
			self::$hooked = true;

			add_action( 'admin_init', array( __CLASS__, 'record_first_seen' ) );
			add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
			add_action( 'admin_notices', array( __CLASS__, 'render' ), 20 );
			add_action( 'wp_ajax_' . self::PREFIX . 'dismiss', array( __CLASS__, 'ajax_dismiss' ) );
			add_action( 'admin_post_' . self::PREFIX . 'dismiss', array( __CLASS__, 'post_dismiss' ) );
		}

		// ------------------------------------------------------------------
		// Pure rules (no WordPress calls: unit-tested directly)
		// ------------------------------------------------------------------

		/**
		 * Normalise a slug or family name to [a-z0-9_-].
		 *
		 * @param mixed $value Raw value.
		 * @return string
		 */
		public static function clean_slug( $value ) {
			return strtolower( (string) preg_replace( '/[^A-Za-z0-9_\-]/', '', (string) $value ) );
		}

		/**
		 * Does a stored state entry still allow the ask?
		 *
		 * @param mixed $entry Stored {status, until, snoozes} or nothing.
		 * @param int   $now   Current timestamp.
		 * @return bool
		 */
		public static function state_allows( $entry, $now ) {
			if ( ! is_array( $entry ) || empty( $entry['status'] ) ) {
				return true;
			}
			if ( 'done' === $entry['status'] || 'never' === $entry['status'] ) {
				return false;
			}
			if ( 'snoozed' === $entry['status'] ) {
				$until = isset( $entry['until'] ) ? (int) $entry['until'] : 0;
				return (int) $now >= $until;
			}
			return true;
		}

		/**
		 * The state entry an answer produces.
		 *
		 * Maybe later and the corner X snooze for SNOOZE seconds; once
		 * MAX_SNOOZES snoozes are spent, the next one is recorded as never.
		 *
		 * @param mixed  $entry Current entry.
		 * @param string $act   done|later|never|close.
		 * @param int    $now   Current timestamp.
		 * @return array|null The new entry, or null for an unknown answer.
		 */
		public static function apply_action( $entry, $act, $now ) {
			$snoozes = ( is_array( $entry ) && isset( $entry['snoozes'] ) ) ? (int) $entry['snoozes'] : 0;
			$now     = (int) $now;

			switch ( (string) $act ) {
				case 'done':
				case 'never':
					return array(
						'status'  => (string) $act,
						'until'   => 0,
						'snoozes' => $snoozes,
						'at'      => $now,
					);
				case 'later':
				case 'close':
					$final = ( $snoozes >= self::MAX_SNOOZES );
					return array(
						'status'  => $final ? 'never' : 'snoozed',
						'until'   => $final ? 0 : $now + self::SNOOZE,
						'snoozes' => $snoozes + 1,
						'at'      => $now,
					);
			}
			return null;
		}

		/**
		 * Does the family cooldown allow this slug to ask?
		 *
		 * The ask that is already current (the family's last ask was this slug)
		 * may continue; a DIFFERENT plugin of the family waits COOLDOWN seconds
		 * after the last ask was shown or answered.
		 *
		 * @param mixed  $last   Stored {family: {slug, ts}}.
		 * @param string $family Cooldown family.
		 * @param string $slug   Asking slug.
		 * @param int    $now    Current timestamp.
		 * @return bool
		 */
		public static function cooldown_allows( $last, $family, $slug, $now ) {
			if ( ! is_array( $last ) || empty( $last[ $family ] ) || ! is_array( $last[ $family ] ) ) {
				return true;
			}
			$entry = $last[ $family ];
			if ( isset( $entry['slug'] ) && (string) $entry['slug'] === (string) $slug ) {
				return true;
			}
			$ts = isset( $entry['ts'] ) ? (int) $entry['ts'] : 0;
			return ( (int) $now - $ts ) >= self::COOLDOWN;
		}

		/**
		 * Has the plugin been installed long enough to ask?
		 *
		 * @param mixed $first_seen Recorded first-seen timestamp.
		 * @param int   $now        Current timestamp.
		 * @return bool
		 */
		public static function old_enough( $first_seen, $now ) {
			$first_seen = (int) $first_seen;
			return $first_seen > 0 && ( (int) $now - $first_seen ) >= self::MIN_AGE;
		}

		/**
		 * Does a screen id start with any of the given prefixes? An exact id is
		 * its own prefix.
		 *
		 * @param string $screen_id Screen id.
		 * @param mixed  $patterns  Prefixes.
		 * @return bool
		 */
		public static function screen_matches( $screen_id, $patterns ) {
			$screen_id = (string) $screen_id;
			foreach ( (array) $patterns as $pattern ) {
				$pattern = (string) $pattern;
				if ( '' !== $pattern && 0 === strpos( $screen_id, $pattern ) ) {
					return true;
				}
			}
			return false;
		}

		/**
		 * Is this a core screen the ask must never appear on, whatever a host
		 * says? The Dashboard, Plugins, Updates and their network twins.
		 *
		 * @param string $screen_id Screen id.
		 * @return bool
		 */
		public static function is_forbidden_screen( $screen_id ) {
			return in_array(
				(string) $screen_id,
				array( 'dashboard', 'dashboard-network', 'plugins', 'plugins-network', 'plugin-install', 'plugin-install-network', 'update-core', 'update-core-network' ),
				true
			);
		}

		/**
		 * Is this page one of the account, pricing or contact pages the
		 * Freemius SDK adds under a host's menu? Never ask there.
		 *
		 * @param string $page The ?page= value.
		 * @return bool
		 */
		public static function is_freemius_page( $page ) {
			$page = (string) $page;
			foreach ( array( '-account', '-pricing', '-contact', '-addons', '-affiliation', '-wp-support-forum' ) as $suffix ) {
				$len = strlen( $suffix );
				if ( strlen( $page ) > $len && substr( $page, -$len ) === $suffix ) {
					return true;
				}
			}
			return false;
		}

		// ------------------------------------------------------------------
		// Per-host checks
		// ------------------------------------------------------------------

		/**
		 * The WordPress.org review form for this plugin. Nothing passes through
		 * any server but the site's own and WordPress.org.
		 *
		 * @return string
		 */
		public function review_url() {
			return 'https://wordpress.org/support/plugin/' . rawurlencode( $this->config['slug'] ) . '/reviews/#new-post';
		}

		/**
		 * First-seen option name for a slug (per site).
		 *
		 * @param string $slug Slug.
		 * @return string
		 */
		private static function first_seen_option( $slug ) {
			return self::PREFIX . 'first_seen_' . self::clean_slug( $slug );
		}

		/**
		 * Success-moment cache key for a slug.
		 *
		 * @param string $slug Slug.
		 * @return string
		 */
		private static function success_transient( $slug ) {
			return self::PREFIX . 'success_' . self::clean_slug( $slug );
		}

		/**
		 * Is the ask switched on for this host?
		 *
		 * @return bool
		 */
		private function is_enabled() {
			$enabled = $this->config['enabled'];
			if ( is_callable( $enabled ) ) {
				return (bool) call_user_func( $enabled );
			}
			return (bool) $enabled;
		}

		/**
		 * May the current user be asked (and answer) for this host?
		 *
		 * @return bool
		 */
		private function user_can() {
			$cb = $this->config['capability_check'];
			if ( is_callable( $cb ) ) {
				return (bool) call_user_func( $cb, (string) $this->config['capability'] );
			}
			return current_user_can( (string) $this->config['capability'] );
		}

		/**
		 * Is the screen one of this host's own, and not one to skip?
		 *
		 * @param \WP_Screen $screen Current screen.
		 * @param string     $page   The ?page= value.
		 * @return bool
		 */
		private function on_own_screen( $screen, $page ) {
			$id = isset( $screen->id ) ? (string) $screen->id : '';
			if ( '' === $id || self::is_forbidden_screen( $id ) || self::is_freemius_page( $page ) ) {
				return false;
			}
			if ( self::screen_matches( $id, $this->config['exclude_screens'] ) ) {
				return false;
			}
			$cb = $this->config['screen_check'];
			if ( is_callable( $cb ) ) {
				return (bool) call_user_func( $cb, $screen );
			}
			return self::screen_matches( $id, $this->config['screens'] );
		}

		/**
		 * Has the user reached the host's success moment? Cached for a day;
		 * a host with no success callback never asks.
		 *
		 * @return bool
		 */
		private function succeeded() {
			$key    = self::success_transient( $this->config['slug'] );
			$cached = get_transient( $key );
			if ( false !== $cached ) {
				return '1' === (string) $cached;
			}
			$cb = $this->config['success'];
			$ok = is_callable( $cb ) ? (bool) call_user_func( $cb ) : false;
			set_transient( $key, $ok ? '1' : '0', self::SUCCESS_TTL );
			return $ok;
		}

		/**
		 * Does the host want this load skipped?
		 *
		 * @return bool
		 */
		private function suppressed() {
			$cb = $this->config['suppress'];
			return is_callable( $cb ) && (bool) call_user_func( $cb );
		}

		/**
		 * Every check, cheapest first. The success callback runs last, so its
		 * query only runs on a screen where the ask could actually appear.
		 *
		 * @param \WP_Screen $screen Current screen.
		 * @param string     $page   The ?page= value.
		 * @param array      $state  The user's state.
		 * @param array      $last   The user's last-ask record.
		 * @param int        $now    Current timestamp.
		 * @return bool
		 */
		private function eligible( $screen, $page, array $state, array $last, $now ) {
			$slug = $this->config['slug'];
			return $this->is_enabled()
				&& $this->on_own_screen( $screen, $page )
				&& $this->user_can()
				&& self::state_allows( isset( $state[ $slug ] ) ? $state[ $slug ] : null, $now )
				&& self::cooldown_allows( $last, $this->config['family'], $slug, $now )
				&& self::old_enough( get_option( self::first_seen_option( $slug ) ), $now )
				&& ! $this->suppressed()
				&& $this->succeeded();
		}

		// ------------------------------------------------------------------
		// State
		// ------------------------------------------------------------------

		/**
		 * The user's per-slug answers.
		 *
		 * @param int $user_id User id.
		 * @return array
		 */
		private static function read_state( $user_id ) {
			$state = get_user_meta( (int) $user_id, self::META_STATE, true );
			return is_array( $state ) ? $state : array();
		}

		/**
		 * The user's last ask per family.
		 *
		 * @param int $user_id User id.
		 * @return array
		 */
		private static function read_last( $user_id ) {
			$last = get_user_meta( (int) $user_id, self::META_LAST, true );
			return is_array( $last ) ? $last : array();
		}

		/**
		 * Record this host as the family's latest ask.
		 *
		 * @param int $user_id User id.
		 * @param int $now     Timestamp.
		 * @return void
		 */
		private function touch_last( $user_id, $now ) {
			$last                            = self::read_last( $user_id );
			$last[ $this->config['family'] ] = array(
				'slug' => $this->config['slug'],
				'ts'   => (int) $now,
			);
			update_user_meta( (int) $user_id, self::META_LAST, $last );
		}

		/**
		 * Record that the ask was shown, at most once an hour.
		 *
		 * @param int $user_id User id.
		 * @return void
		 */
		private function mark_shown( $user_id ) {
			$now   = time();
			$last  = self::read_last( $user_id );
			$entry = isset( $last[ $this->config['family'] ] ) ? $last[ $this->config['family'] ] : null;
			if ( is_array( $entry ) && isset( $entry['slug'], $entry['ts'] ) && $entry['slug'] === $this->config['slug'] && ( $now - (int) $entry['ts'] ) < self::SHOWN_REFRESH ) {
				return;
			}
			$this->touch_last( $user_id, $now );
		}

		/**
		 * Persist an answer for this host.
		 *
		 * @param int    $user_id User id.
		 * @param string $act     done|later|never|close.
		 * @return array|null The stored entry, or null for an unknown answer.
		 */
		private function record( $user_id, $act ) {
			$now   = time();
			$state = self::read_state( $user_id );
			$slug  = $this->config['slug'];
			$entry = self::apply_action( isset( $state[ $slug ] ) ? $state[ $slug ] : null, $act, $now );
			if ( null === $entry ) {
				return null;
			}
			$state[ $slug ] = $entry;
			update_user_meta( (int) $user_id, self::META_STATE, $state );
			$this->touch_last( $user_id, $now );
			return $entry;
		}

		// ------------------------------------------------------------------
		// Coordinator (one decision and at most one notice per page load)
		// ------------------------------------------------------------------

		/**
		 * Record first-seen per site for every host that has none yet.
		 *
		 * @return void
		 */
		public static function record_first_seen() {
			if ( is_network_admin() ) {
				return;
			}
			foreach ( self::$hosts as $slug => $host ) {
				$option = self::first_seen_option( $slug );
				if ( false === get_option( $option ) ) {
					add_option( $option, time(), '', true );
				}
			}
		}

		/**
		 * Is any Freemius admin notice queued for this load? The SDK attaches
		 * its notice manager to admin_notices only once it has a notice to
		 * print, so its presence is the signal. The ask never shares a page
		 * load with one.
		 *
		 * @return bool
		 */
		private static function freemius_notice_queued() {
			global $wp_filter;
			if ( ! isset( $wp_filter['admin_notices'] ) || ! is_object( $wp_filter['admin_notices'] ) || empty( $wp_filter['admin_notices']->callbacks ) ) {
				return false;
			}
			foreach ( $wp_filter['admin_notices']->callbacks as $callbacks ) {
				foreach ( (array) $callbacks as $callback ) {
					$fn = isset( $callback['function'] ) ? $callback['function'] : null;
					if ( is_array( $fn ) && isset( $fn[0] ) && is_object( $fn[0] ) && 'FS_Admin_Notice_Manager' === get_class( $fn[0] ) ) {
						return true;
					}
				}
			}
			return false;
		}

		/**
		 * The ?page= value of this request, for the Freemius page check.
		 *
		 * @return string
		 */
		private static function current_page() {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing value, compared against fixed suffixes.
			return isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		}

		/**
		 * Decide, once per request, which host (if any) asks on this page.
		 *
		 * @return Prompt|null
		 */
		public static function choose() {
			if ( false !== self::$choice ) {
				return self::$choice;
			}
			self::$choice = null;

			if ( defined( 'BWDRP_DISABLE' ) && constant( 'BWDRP_DISABLE' ) ) {
				return null;
			}
			if ( empty( self::$hosts ) || is_network_admin() || wp_doing_ajax() || ! function_exists( 'get_current_screen' ) ) {
				return null;
			}
			$screen  = get_current_screen();
			$user_id = get_current_user_id();
			if ( ! $screen || ! $user_id || self::freemius_notice_queued() ) {
				return null;
			}

			$page  = self::current_page();
			$state = self::read_state( $user_id );
			$last  = self::read_last( $user_id );
			$now   = time();
			foreach ( self::$hosts as $host ) {
				if ( $host->eligible( $screen, $page, $state, $last, $now ) ) {
					self::$choice = $host;
					break;
				}
			}
			return self::$choice;
		}

		/**
		 * Enqueue the small script and stylesheet where the ask will render.
		 *
		 * @return void
		 */
		public static function enqueue_assets() {
			if ( ! self::choose() ) {
				return;
			}
			$handle = 'black-white-digital-review-prompt';
			$url    = plugin_dir_url( __FILE__ );
			wp_enqueue_style( $handle, $url . 'review-prompt.css', array(), self::MODULE_VERSION );
			wp_enqueue_script( $handle, $url . 'review-prompt.js', array(), self::MODULE_VERSION, true );
		}

		/**
		 * Print the chosen host's notice, if any.
		 *
		 * @return void
		 */
		public static function render() {
			$host = self::choose();
			// Re-checked: a Freemius notice may have been queued after the choice.
			if ( ! $host || self::freemius_notice_queued() ) {
				return;
			}
			$host->mark_shown( get_current_user_id() );
			$host->print_notice();
		}

		/**
		 * The no-JS URL for one control: records the answer, then redirects.
		 *
		 * @param string $act Answer.
		 * @return string Unescaped URL.
		 */
		private function control_url( $act ) {
			$back = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
			return add_query_arg(
				array(
					'action'           => self::PREFIX . 'dismiss',
					'slug'             => $this->config['slug'],
					'act'              => $act,
					'_wpnonce'         => wp_create_nonce( self::PREFIX . 'dismiss' ),
					'_wp_http_referer' => rawurlencode( $back ),
				),
				admin_url( 'admin-post.php' )
			);
		}

		/**
		 * The notice markup. Every control is a real link that works without
		 * JavaScript; the corner X is the module's own, never core's
		 * client-side-only dismiss button.
		 *
		 * @return void
		 */
		private function print_notice() {
			$s = $this->strings;
			?>
			<div class="notice notice-info bwdrp-notice"
				data-bwdrp-slug="<?php echo esc_attr( $this->config['slug'] ); ?>"
				data-bwdrp-action="<?php echo esc_attr( self::PREFIX . 'dismiss' ); ?>"
				data-bwdrp-nonce="<?php echo esc_attr( wp_create_nonce( self::PREFIX . 'dismiss' ) ); ?>"
				data-bwdrp-ajax="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>">
				<p class="bwdrp-message"><?php echo esc_html( $s['message'] ); ?></p>
				<p class="bwdrp-actions">
					<a class="button button-primary" data-bwdrp-act="done" href="<?php echo esc_url( $this->control_url( 'done' ) ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $s['review'] ); ?> <span class="screen-reader-text"><?php echo esc_html( $s['new_tab'] ); ?></span></a>
					<a class="button" data-bwdrp-act="later" href="<?php echo esc_url( $this->control_url( 'later' ) ); ?>"><?php echo esc_html( $s['later'] ); ?></a>
					<a class="bwdrp-never" data-bwdrp-act="never" href="<?php echo esc_url( $this->control_url( 'never' ) ); ?>"><?php echo esc_html( $s['never'] ); ?></a>
				</p>
				<?php if ( '' !== (string) $this->config['help_url'] ) : ?>
					<p class="bwdrp-help"><?php echo esc_html( $s['help_lead'] ); ?> <a href="<?php echo esc_url( (string) $this->config['help_url'] ); ?>"><?php echo esc_html( $s['help'] ); ?></a></p>
				<?php endif; ?>
				<a class="notice-dismiss bwdrp-close" data-bwdrp-act="close" href="<?php echo esc_url( $this->control_url( 'close' ) ); ?>"><span class="screen-reader-text"><?php echo esc_html( $s['dismiss'] ); ?></span></a>
			</div>
			<?php
		}

		// ------------------------------------------------------------------
		// Answer handlers
		// ------------------------------------------------------------------

		/**
		 * Resolve the host a request names, checking the answer and the
		 * capability. The slug must be one of the hosts queued on this site.
		 *
		 * @param string $slug Raw slug.
		 * @param string $act  Raw answer.
		 * @return Prompt|null The host, or null when the request may not proceed.
		 */
		private static function resolve( $slug, $act ) {
			$slug = self::clean_slug( $slug );
			if ( ! isset( self::$hosts[ $slug ] ) || ! in_array( (string) $act, self::$acts, true ) ) {
				return null;
			}
			$host = self::$hosts[ $slug ];
			return $host->user_can() ? $host : null;
		}

		/**
		 * AJAX: record an answer (the instant path).
		 *
		 * @return void
		 */
		public static function ajax_dismiss() {
			$nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
			if ( ! wp_verify_nonce( $nonce, self::PREFIX . 'dismiss' ) ) {
				wp_send_json_error( null, 403 );
			}
			$slug = isset( $_POST['slug'] ) ? sanitize_text_field( wp_unslash( $_POST['slug'] ) ) : '';
			$act  = isset( $_POST['act'] ) ? sanitize_key( wp_unslash( $_POST['act'] ) ) : '';
			$host = self::resolve( $slug, $act );
			if ( ! $host ) {
				wp_send_json_error( null, 403 );
			}
			wp_send_json_success( $host->record( get_current_user_id(), $act ) );
		}

		/**
		 * admin-post: record an answer and redirect (the no-JS path). Leave a
		 * review continues to the WordPress.org review form; every other
		 * answer returns to the screen it came from.
		 *
		 * @return void
		 */
		public static function post_dismiss() {
			check_admin_referer( self::PREFIX . 'dismiss' );
			$slug = isset( $_GET['slug'] ) ? sanitize_text_field( wp_unslash( $_GET['slug'] ) ) : '';
			$act  = isset( $_GET['act'] ) ? sanitize_key( wp_unslash( $_GET['act'] ) ) : '';
			$host = self::resolve( $slug, $act );
			if ( ! $host ) {
				wp_die( esc_html( 'Sorry, you are not allowed to do that.' ), '', array( 'response' => 403 ) );
			}
			$host->record( get_current_user_id(), $act );

			if ( 'done' === $act ) {
				add_filter( 'allowed_redirect_hosts', array( __CLASS__, 'allow_wordpress_org' ) );
				wp_safe_redirect( $host->review_url() );
				exit;
			}
			$back = wp_get_referer();
			wp_safe_redirect( $back ? $back : admin_url() );
			exit;
		}

		/**
		 * Let wp_safe_redirect() reach the WordPress.org review form.
		 *
		 * @param array $hosts Allowed hosts.
		 * @return array
		 */
		public static function allow_wordpress_org( $hosts ) {
			$hosts   = (array) $hosts;
			$hosts[] = 'wordpress.org';
			return $hosts;
		}

		// ------------------------------------------------------------------
		// Uninstall
		// ------------------------------------------------------------------

		/**
		 * Remove one host's traces: its first-seen option and success cache on
		 * this site, and ONLY its own key from each user's state. The user meta
		 * itself is shared with every other adopter and is deleted only when it
		 * becomes empty.
		 *
		 * @param string $slug WordPress.org slug.
		 * @return void
		 */
		public static function forget( $slug ) {
			$slug = self::clean_slug( $slug );
			if ( '' === $slug ) {
				return;
			}
			delete_option( self::first_seen_option( $slug ) );
			delete_transient( self::success_transient( $slug ) );

			$user_ids = get_users(
				array(
					'meta_key' => self::META_STATE, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- runs once, at uninstall.
					'fields'   => 'ID',
					'blog_id'  => 0,
				)
			);
			foreach ( $user_ids as $user_id ) {
				$state = self::read_state( $user_id );
				if ( ! isset( $state[ $slug ] ) ) {
					continue;
				}
				unset( $state[ $slug ] );
				if ( empty( $state ) ) {
					delete_user_meta( (int) $user_id, self::META_STATE );
				} else {
					update_user_meta( (int) $user_id, self::META_STATE, $state );
				}
			}
		}
	}
}
