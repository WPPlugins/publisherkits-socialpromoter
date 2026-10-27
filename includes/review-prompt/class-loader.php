<?php
/**
 * Review Prompt — version-negotiation loader.
 *
 * A deliberately tiny, FROZEN registry shared by every plugin that vendors the
 * Review Prompt module. Each vendored copy registers its version and directory
 * via its bundle entry (review-prompt.php); hosts queue their config; the
 * loader requires the HIGHEST registered version's class file once and boots
 * every queued host from it — no fatal, no double-load, no stale copy deciding
 * whether to ask. Because this class is guarded by class_exists, the
 * FIRST-loaded copy of THIS file is the one that runs even when a newer copy is
 * present — so this class must stay forward-compatible forever. Versioned
 * behaviour lives in the payload it loads, never here.
 *
 * THE FROZEN SURFACE (the complete list, ever):
 *   register(), queue(), boot(), instance(), is_booted(), active_version()
 *
 * boot() deliberately requires only ONE payload file from the winning copy
 * (class-review-prompt.php).
 *
 * @package BlackWhiteDigital\ReviewPrompt
 * @since   1.0.0
 */

namespace BlackWhiteDigital\ReviewPrompt;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( __NAMESPACE__ . '\Loader' ) ) {

	/**
	 * Registry + newest-wins boot for the vendored Review Prompt module.
	 *
	 * @since 1.0.0
	 */
	class Loader {

		/**
		 * Registered vendored copies: version string => absolute module dir.
		 *
		 * @var array<string,string>
		 */
		private static $bundles = array();

		/**
		 * Host configs queued before boot, in queue order.
		 *
		 * @var array<int,array>
		 */
		private static $queued = array();

		/**
		 * Booted host instances, keyed by WordPress.org slug.
		 *
		 * @var array<string,object>
		 */
		private static $instances = array();

		/**
		 * Whether the module has been booted this request.
		 *
		 * @var bool
		 */
		private static $booted = false;

		/**
		 * The version that won negotiation and was booted.
		 *
		 * @var string|null
		 */
		private static $active_version = null;

		/**
		 * Register a vendored module copy.
		 *
		 * @since 1.0.0
		 * @param string $version Module version of this copy.
		 * @param string $dir     Absolute path to this copy's module directory
		 *                        (the directory containing class-review-prompt.php).
		 * @return void
		 */
		public static function register( $version, $dir ) {
			$version = (string) $version;
			// If two copies ship the same version, first registration wins;
			// the payload is identical so the path choice is immaterial.
			if ( '' !== $version && ! isset( self::$bundles[ $version ] ) ) {
				self::$bundles[ $version ] = (string) $dir;
			}
		}

		/**
		 * Queue a host's config for boot. Called after boot (a very late
		 * adopter), the host boots immediately instead.
		 *
		 * @since 1.0.0
		 * @param array $config Prompt constructor config.
		 * @return void
		 */
		public static function queue( array $config ) {
			if ( self::$booted ) {
				self::boot_instance( $config );
				return;
			}
			self::$queued[] = $config;
		}

		/**
		 * Boot the highest registered module version and every queued host.
		 * Idempotent.
		 *
		 * @since 1.0.0
		 * @return void
		 */
		public static function boot() {
			if ( self::$booted || empty( self::$bundles ) ) {
				return;
			}

			// Highest version wins.
			$versions = array_keys( self::$bundles );
			usort( $versions, 'version_compare' );
			$winner = end( $versions );
			$dir    = self::$bundles[ $winner ];

			// The ONLY payload file the loader ever names.
			require_once $dir . '/class-review-prompt.php';

			// Mark booted before instance boot so a re-entrant boot() is a no-op.
			self::$booted         = true;
			self::$active_version = $winner;

			foreach ( self::$queued as $config ) {
				self::boot_instance( $config );
			}
			self::$queued = array();
		}

		/**
		 * Construct + init one host instance from a host config.
		 *
		 * @since 1.0.0
		 * @param array $config Prompt constructor config.
		 * @return void
		 */
		private static function boot_instance( array $config ) {
			if ( ! class_exists( __NAMESPACE__ . '\Prompt' ) ) {
				return;
			}
			$slug = isset( $config['slug'] ) ? (string) $config['slug'] : '';
			// One instance per slug: the slug keys the stored state, so a
			// duplicate would ask twice for the same plugin. First queue wins.
			if ( '' === $slug || isset( self::$instances[ $slug ] ) ) {
				return;
			}
			$instance = new Prompt( $config );
			$instance->init();
			self::$instances[ $slug ] = $instance;
		}

		/**
		 * The booted instance for a host slug, or null before boot.
		 *
		 * @since 1.0.0
		 * @param string $slug The WordPress.org slug the host queued with.
		 * @return object|null Prompt instance or null.
		 */
		public static function instance( $slug ) {
			return isset( self::$instances[ (string) $slug ] ) ? self::$instances[ (string) $slug ] : null;
		}

		/**
		 * Whether the module has booted this request.
		 *
		 * @since 1.0.0
		 * @return bool
		 */
		public static function is_booted() {
			return self::$booted;
		}

		/**
		 * The booted (winning) module version, or null before boot.
		 *
		 * @since 1.0.0
		 * @return string|null
		 */
		public static function active_version() {
			return self::$active_version;
		}
	}
}
