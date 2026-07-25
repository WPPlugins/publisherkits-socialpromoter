<?php
/**
 * PK Core - boot orchestration for the winning bundle.
 *
 * This file is the single payload entry the frozen loader requires. It loads
 * the rest of the payload, runs additive schema migrations, registers the
 * deterministic classification provider (the permanent tier-10 floor), mounts
 * the admin surface for activated modules, and announces boot.
 *
 * Everything in here is VERSIONED payload behaviour - free to evolve across
 * core versions, unlike the loader.
 *
 * @package PublisherKits\Core
 * @since   0.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'PKCORE_Core' ) ) {

	/**
	 * Class PKCORE_Core
	 */
	class PKCORE_Core {

		/**
		 * The booted core version.
		 *
		 * @var string
		 */
		private static $version = '';

		/**
		 * The booted bundle's root directory.
		 *
		 * @var string
		 */
		private static $dir = '';

		/**
		 * Modules activated this request (union across bundles).
		 *
		 * @var string[]
		 */
		private static $modules = array();

		/**
		 * Initialise the winning bundle. Called once by PKCORE_Loader::boot().
		 *
		 * @param string $version Winning core version.
		 * @param string $dir     Winning bundle's core root path.
		 * @param array  $modules Union of requested modules.
		 * @return void
		 */
		public static function init( $version, $dir, $modules ) {
			self::$version = (string) $version;
			self::$dir     = (string) $dir;
			self::$modules = array_values( array_intersect( (array) $modules, array( 'profile', 'classify' ) ) );

			$inc = trailingslashit( $dir ) . 'includes/';

			require_once $inc . 'class-pkcore-schema.php';
			require_once $inc . 'class-pkcore-profile.php';
			require_once $inc . 'class-pkcore-pack.php';
			require_once $inc . 'class-pkcore-engine.php';
			require_once $inc . 'class-pkcore-providers.php';
			require_once $inc . 'class-pkcore-classify.php';

			// The deterministic engine is the permanent classification floor.
			// It registers whether or not the classify module is activated,
			// so the facade is always answerable; a non-activated module just
			// has no UI and never writes.
			PKCORE_Providers::register_floor();

			if ( self::module_active( 'classify' ) ) {
				PKCORE_Schema::maybe_migrate();
			}

			if ( is_admin() && ! empty( self::$modules ) ) {
				// Temporary single-estate migration shim (see its removal note).
				require_once $inc . 'admin/class-pkcore-legacy-profile.php';
				require_once $inc . 'admin/class-pkcore-admin.php';
				require_once $inc . 'admin/class-pkcore-wizard.php';
				PKCORE_Admin::init();
				PKCORE_Wizard::init();
			}

			/**
			 * Fires once the PublisherKits Core has booted.
			 *
			 * Providers (e.g. the full Classifier) register on or after this.
			 *
			 * @since 0.1.0
			 * @param string   $version The booted core version.
			 * @param string[] $modules Activated modules.
			 */
			do_action( 'pkcore_booted', self::$version, self::$modules );
		}

		/**
		 * The booted core version.
		 *
		 * @return string
		 */
		public static function version() {
			return self::$version;
		}

		/**
		 * The booted bundle's root directory.
		 *
		 * @return string
		 */
		public static function dir() {
			return self::$dir;
		}

		/**
		 * Activated modules this request.
		 *
		 * @return string[]
		 */
		public static function active_modules() {
			return self::$modules;
		}

		/**
		 * Whether a module was requested by any active bundle.
		 *
		 * @param string $module 'profile' or 'classify'.
		 * @return bool
		 */
		public static function module_active( $module ) {
			return in_array( (string) $module, self::$modules, true );
		}
	}
}
