<?php
/**
 * PK Core - schema creation and additive migrations.
 *
 * One table: {$wpdb->prefix}pkcore_classifications - stored classifications
 * for SITE content only (external corpora are classified on request and
 * stored by the caller; PK-CORE-SPEC-00 section 6.0/10.2).
 *
 * SCHEMA RULES (spec section 10.3):
 *  - Additive and forward-only. Never rename, retype or drop.
 *  - dbDelta runs when DB_VERSION advances; pkcore_db_version is never
 *    lowered, and older cores skip migration when the stored version is
 *    already >= their own DB_VERSION.
 *  - Do NOT write CREATE TABLE IF NOT EXISTS here: dbDelta needs the plain
 *    CREATE TABLE form to diff and add columns (the known dbDelta trap).
 *  - The core is a library: it NEVER drops its tables or options on any
 *    plugin's uninstall. Core data is a site asset.
 *
 * @package PublisherKits\Core
 * @since   0.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'PKCORE_Schema' ) ) {

	/**
	 * Class PKCORE_Schema
	 */
	class PKCORE_Schema {

		/**
		 * Bump on any (additive-only) schema change.
		 */
		const DB_VERSION = 1;

		/**
		 * Option holding the installed schema version.
		 */
		const OPTION = 'pkcore_db_version';

		/**
		 * Fully-prefixed classifications table name.
		 *
		 * @return string
		 */
		public static function table_classifications() {
			global $wpdb;
			return $wpdb->prefix . 'pkcore_classifications';
		}

		/**
		 * Create/upgrade the schema when DB_VERSION has advanced. Idempotent.
		 *
		 * @return void
		 */
		public static function maybe_migrate() {
			$installed = (int) get_option( self::OPTION, 0 );
			if ( $installed >= self::DB_VERSION ) {
				return;
			}

			global $wpdb;
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';

			$table   = self::table_classifications();
			$charset = $wpdb->get_charset_collate();

			// dbDelta-compatible: two spaces after PRIMARY KEY, no IF NOT EXISTS.
			$sql = "CREATE TABLE {$table} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				object_type VARCHAR(32) NOT NULL DEFAULT 'post',
				object_id BIGINT UNSIGNED NOT NULL,
				topics LONGTEXT NULL,
				method VARCHAR(16) NOT NULL DEFAULT 'none',
				content_type VARCHAR(32) NULL,
				pack_revision INT UNSIGNED NOT NULL DEFAULT 0,
				published_at DATETIME NULL,
				classified_at DATETIME NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY object (object_type, object_id),
				KEY published (published_at)
			) {$charset};";

			dbDelta( $sql );

			// Never lowered (spec 10.3 downgrade tolerance).
			if ( self::DB_VERSION > $installed ) {
				update_option( self::OPTION, self::DB_VERSION, false );
			}
		}
	}
}
