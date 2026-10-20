<?php
/**
 * SocialPromoter Installer
 *
 * Creates / upgrades database tables on activation and version change.
 *
 * @package PublisherKits_SocialPromoter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class PKITS_SP_Installer
 */
class PKITS_SP_Installer {

	/**
	 * DB version option key.
	 *
	 * @var string
	 */
	const DB_VERSION_KEY = 'pkits_sp_db_version';

	/**
	 * Current DB schema version. Bump when tables change.
	 *
	 * @var string
	 */
	const DB_VERSION = '1.13.0';

	/**
	 * Run the installer on activation or upgrade.
	 *
	 * @return void
	 */
	public static function run() {
		self::create_tables();
		self::migrate_nullable_columns();
		// The Pro schema (campaigns, engagement stats, campaign links and their
		// migrations) ships only in the premium build, as its own class.
		if ( class_exists( 'PKITS_SP_Pro_Schema' ) ) {
			PKITS_SP_Pro_Schema::run();
		}
		update_option( self::DB_VERSION_KEY, self::DB_VERSION );
	}

	/**
	 * Relax the queue's post_id / scheduled_at columns to nullable on older
	 * installs. dbDelta never converts NOT NULL to nullable, so a site created
	 * from a pre-baseline schema where these were NOT NULL would reject the NULLs
	 * that house campaigns (no post) and drafts (no schedule) insert. Guarded by
	 * a one-time flag so the ALTER (which can rewrite the table) runs once, not on
	 * every activation; idempotent where the columns are already nullable.
	 *
	 * @return void
	 */
	private static function migrate_nullable_columns() {
		if ( get_option( 'pkits_sp_queue_nullable_fixed' ) ) {
			return;
		}
		global $wpdb;
		$queue = $wpdb->prefix . 'pkits_sp_queue';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is trusted prefix + literal; MODIFY cannot use a placeholder.
		$wpdb->query( "ALTER TABLE `{$queue}` MODIFY post_id bigint(20) unsigned DEFAULT NULL, MODIFY scheduled_at datetime DEFAULT NULL" );
		update_option( 'pkits_sp_queue_nullable_fixed', 1, false );
	}

		/**
	 * Create or upgrade all plugin tables using dbDelta.
	 *
	 * @return void
	 */
	private static function create_tables() {
		global $wpdb;
		$charset = $wpdb->get_charset_collate();
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		// ----------------------------------------------------------------
		// Queue table (updated: post_id nullable, campaign_id added)
		//
		// 1.13.0 (plugin 1.57.0) adds the send-recovery columns:
		//   attempts   - how many times a worker has CLAIMED the row. Bumped
		//                by PKITS_SP_Queue::claim_for_sending(), read by the
		//                stuck-send reaper to cap retries.
		//   claimed_at - UTC time of the latest claim, so the reaper can tell
		//                a row that has been 'sending' for 20 seconds from one
		//                that has been 'sending' since July.
		//   send_stage - the last step the send reached before each network
		//                call (PKITS_SP_Poster::stage()), so a row that dies
		//                mid-send shows WHERE it died.
		// dbDelta adds missing columns in place; existing rows get the
		// defaults (0 / NULL / ''), which the reaper reads as "claimed before
		// this release" and falls back to scheduled_at for their age.
		// ----------------------------------------------------------------
		$queue = $wpdb->prefix . 'pkits_sp_queue';
		dbDelta( "CREATE TABLE {$queue} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			post_id bigint(20) unsigned DEFAULT NULL,
			campaign_id bigint(20) unsigned DEFAULT NULL,
			platform varchar(20) NOT NULL,
			account_id varchar(200) NOT NULL,
			copy_text text NOT NULL,
			image_url varchar(500) DEFAULT NULL,
			image_layout varchar(20) NOT NULL DEFAULT '',
			scheduled_at datetime DEFAULT NULL,
			status varchar(20) NOT NULL DEFAULT 'pending',
			platform_post_id varchar(300) DEFAULT NULL,
			error_message text DEFAULT NULL,
			created_at datetime NOT NULL,
			sent_at datetime DEFAULT NULL,
			attempts smallint(5) unsigned NOT NULL DEFAULT 0,
			claimed_at datetime DEFAULT NULL,
			send_stage varchar(40) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			KEY post_id (post_id),
			KEY campaign_id (campaign_id),
			KEY status (status),
			KEY scheduled_at (scheduled_at)
		) {$charset};" );
		}

	/**
	 * Check whether a DB upgrade is needed and run it.
	 *
	 * @return void
	 */
	public static function maybe_upgrade() {
		$installed = get_option( self::DB_VERSION_KEY, '0' );
		if ( version_compare( $installed, self::DB_VERSION, '<' ) ) {
			self::run();
		}
		self::maybe_realign_fire_events();
	}

	/**
	 * Option recording the one-off fire-event realignment and what it did.
	 *
	 * @var string
	 */
	const REALIGN_KEY = 'pkits_sp_event_realign';

	/**
	 * Once per site: put fire events armed before 1.58.2 back on their UTC
	 * scheduled_at (PKITS_SP_Queue::realign_fire_events()). The result is kept
	 * in the option so a site can be checked with `wp option get`.
	 *
	 * @since 1.58.2
	 *
	 * @return void
	 */
	private static function maybe_realign_fire_events() {
		$done = get_option( self::REALIGN_KEY );
		if ( is_array( $done ) && ! empty( $done['version'] ) && version_compare( $done['version'], '1.58.2', '>=' ) ) {
			return;
		}
		$result = PKITS_SP_Queue::realign_fire_events();
		update_option(
			self::REALIGN_KEY,
			array(
				'version' => '1.58.2',
				'at'      => gmdate( 'Y-m-d H:i:s' ),
				'php_tz'  => date_default_timezone_get(),
			) + $result
		);
	}
}
