<?php
/**
 * SocialPromoter - send reliability: stuck-send reaper, WP-Cron watchdog and alerts.
 *
 * WHY THIS EXISTS (measured 11 Oct 2026)
 * On hrzone.com 1,289 queue rows sat in status 'sending' from July to
 * September and none of them was ever posted. A send is claimed (pending ->
 * sending) and then makes several network calls; it runs from WP-Cron, which
 * on that site runs inside ordinary page requests in a saturated shared
 * PHP-FPM pool. When the pool kills the worker mid-send the row stays
 * 'sending' for ever: nothing in the plugin moved a row OUT of 'sending', no
 * screen listed 'sending' rows, and the house campaign - which counted only
 * 'sent' and 'pending' as recent activity - kept queueing replacements that
 * met the same end. The 1.56.0 health check looked only at 'sent' and
 * 'failed', so it saw none of it, and its single email went to an unwatched
 * mailbox once.
 *
 * WHAT THIS CLASS DOES
 *  1. Reaper, every 15 minutes: a row 'sending' for more than 15 minutes goes
 *     back to 'pending' with a fresh fire event, up to 3 attempts, then
 *     'failed'. A row whose scheduled time is more than 24 hours old is never
 *     re-sent - stale social posts are worse than none - and fails as
 *     expired. A row whose worker died while the PLATFORM call was in flight
 *     is not retried, because the post may already be live and a retry would
 *     duplicate it. Overdue 'pending' rows with no fire event are re-armed.
 *  2. Cron watchdog: notices when SocialPromoter's own scheduled events are
 *     overdue, when the reaper's own runs are far apart, and when sends are
 *     being interrupted on a site still running WP-Cron from page requests.
 *     The plugin cannot install a server cron; it says so and says exactly
 *     what to add.
 *  3. Alerts, hourly: one digest email to a configurable list of recipients,
 *     re-sent daily while anything is broken, plus a notice on every
 *     SocialPromoter screen and a dashboard widget with the counts.
 *
 * Free in both builds. A scheduler that can lose posts silently is a defect in
 * the scheduler, which is the free product.
 *
 * @package PublisherKits_SocialPromoter
 * @since   1.57.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Recovers interrupted sends and reports scheduling problems.
 */
class PKITS_SP_Reliability {

	/** Reaper cron hook (every 15 minutes). */
	const REAPER_HOOK = 'pkits_sp_reap_stuck_sends';

	/** Alert cron hook (hourly). */
	const ALERT_HOOK = 'pkits_sp_alert_check';

	/** Custom cron interval name. */
	const INTERVAL = 'pkits_sp_every_15_minutes';

	/** A row 'sending' longer than this is presumed abandoned. */
	const STUCK_AFTER = 15 * MINUTE_IN_SECONDS;

	/** Claims allowed before a row is failed. */
	const MAX_ATTEMPTS = 3;

	/** A post this far past its scheduled time is stale and never sent. */
	const STALE_AFTER = DAY_IN_SECONDS;

	/** An event or pending row this late counts as overdue. */
	const OVERDUE_AFTER = 30 * MINUTE_IN_SECONDS;

	/** Rows handled per reaper run, per pass. */
	const BATCH = 500;

	/** Option: reaper heartbeat (last run and recent run times). */
	const OPTION_HEARTBEAT = 'pkits_sp_cron_heartbeat';

	/** Option: rolling log of reaper runs that changed something. */
	const OPTION_REAPER_LOG = 'pkits_sp_reaper_log';

	/** Option: alert de-duplication state. */
	const OPTION_ALERT_STATE = 'pkits_sp_alert_state';

	/**
	 * Wire up hooks. Called from the main plugin file in both builds.
	 *
	 * @return void
	 */
	public static function register() {
		add_filter( 'cron_schedules', array( __CLASS__, 'add_interval' ) ); // phpcs:ignore WordPress.WP.CronInterval.ChangeDetected -- 15 minutes is the recovery window by design.
		add_action( self::REAPER_HOOK, array( __CLASS__, 'cron_reap' ) );
		add_action( self::ALERT_HOOK, array( __CLASS__, 'alert_check' ) );
		// init, not admin_init: these must be scheduled on a site whose admin
		// nobody opens, which is exactly the site that needs them most.
		add_action( 'init', array( __CLASS__, 'maybe_schedule' ) );
		add_action( 'admin_notices', array( __CLASS__, 'render_notice' ) );
		add_action( 'wp_dashboard_setup', array( __CLASS__, 'register_dashboard_widget' ) );
		add_action( 'wp_ajax_pkits_sp_dismiss_reliability_notice', array( __CLASS__, 'ajax_dismiss' ) );
	}

	/**
	 * Register the 15-minute interval.
	 *
	 * @param array $schedules Schedules.
	 * @return array
	 */
	public static function add_interval( $schedules ) {
		$schedules[ self::INTERVAL ] = array(
			'interval' => 15 * MINUTE_IN_SECONDS,
			'display'  => __( 'Every 15 minutes (SocialPromoter)', 'publisherkits-socialpromoter' ),
		);
		return $schedules;
	}

	/**
	 * Ensure both events are scheduled.
	 *
	 * @return void
	 */
	public static function maybe_schedule() {
		if ( ! wp_next_scheduled( self::REAPER_HOOK ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, self::INTERVAL, self::REAPER_HOOK );
		}
		if ( ! wp_next_scheduled( self::ALERT_HOOK ) ) {
			wp_schedule_event( time() + 5 * MINUTE_IN_SECONDS, 'hourly', self::ALERT_HOOK );
		}
	}

	/**
	 * Clear both schedules on deactivation.
	 *
	 * @return void
	 */
	public static function unschedule() {
		wp_unschedule_hook( self::REAPER_HOOK );
		wp_unschedule_hook( self::ALERT_HOOK );
	}

	// ------------------------------------------------------------------
	// Reaper
	// ------------------------------------------------------------------

	/**
	 * Cron callback: run the reaper and record the heartbeat.
	 *
	 * @return void
	 */
	public static function cron_reap() {
		self::record_heartbeat();
		self::reap();
	}

	/**
	 * Whether the queue table carries the 1.57.0 recovery columns.
	 *
	 * Checked against the TABLE, not against the stored schema version: the
	 * installer writes the version after dbDelta whether or not dbDelta
	 * managed the ALTER, so the option can claim columns that do not exist.
	 *
	 * @return bool
	 */
	public static function schema_ready() {
		global $wpdb;
		$table = $wpdb->prefix . 'pkits_sp_queue';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- trusted table name.
		$cols = $wpdb->get_col( "SHOW COLUMNS FROM `{$table}`" );
		return in_array( 'attempts', (array) $cols, true )
			&& in_array( 'claimed_at', (array) $cols, true )
			&& in_array( 'send_stage', (array) $cols, true );
	}

	/**
	 * Recover stuck sends and re-arm overdue pending rows.
	 *
	 * Every outcome is a compare-and-swap on the row's current status, so a
	 * worker that finishes the send while the reaper is looking at the row
	 * wins and the reaper's write affects nothing.
	 *
	 * @param int|null $now Clock (UTC timestamp), for tests.
	 * @return array Counts by outcome, plus 'skipped' when it could not run.
	 */
	public static function reap( $now = null ) {
		global $wpdb;

		$now   = null === $now ? time() : (int) $now;
		$table = $wpdb->prefix . 'pkits_sp_queue';
		$out   = array(
			'requeued'        => 0,
			'failed_attempts' => 0,
			'failed_inflight' => 0,
			'expired_sending' => 0,
			'rearmed_pending' => 0,
			'expired_pending' => 0,
			'rearm_failed'    => 0,
			'skipped'         => '',
		);

		if ( ! self::schema_ready() ) {
			// Say so: a reaper that silently declines looks exactly like a
			// reaper with nothing to do.
			$out['skipped'] = 'schema';
			error_log( 'SocialPromoter reaper: queue table lacks the attempts/claimed_at/send_stage columns; reaper skipped. Deactivate and reactivate the plugin to run the schema upgrade.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- operator-facing failure that must not be silent.
			self::log_run( $out, $now );
			return $out;
		}

		$stuck_before = gmdate( 'Y-m-d H:i:s', $now - self::STUCK_AFTER );
		$stale_before = $now - self::STALE_AFTER;
		$inflight     = (array) apply_filters( 'pkits_sp_reaper_inflight_stages', PKITS_SP_Poster::PUBLISH_INFLIGHT_STAGES );
		$retry_inflt  = (bool) apply_filters( 'pkits_sp_reaper_retry_inflight', false );

		// ---- Pass 1: rows stuck in 'sending'. ------------------------------
		// Age is taken from claimed_at; rows claimed before 1.57.0 have none,
		// so their scheduled time (or creation time) stands in for it.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- trusted table name.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, scheduled_at, created_at, claimed_at, attempts, send_stage
				   FROM `{$table}`
				  WHERE status = 'sending'
				    AND platform <> 'assisted'
				    AND COALESCE( claimed_at, scheduled_at, created_at ) < %s
				  ORDER BY id ASC
				  LIMIT %d",
				$stuck_before,
				self::BATCH
			)
		);
		// phpcs:enable

		foreach ( (array) $rows as $row ) {
			$ref    = $row->scheduled_at ? $row->scheduled_at : $row->created_at;
			$ref_ts = $ref ? (int) strtotime( $ref . ' UTC' ) : 0;
			$stage  = (string) $row->send_stage;
			$where  = '' !== $stage ? ' (stopped at: ' . $stage . ')' : ' (stopped at: unknown - claimed before 1.57.0)';
			$at     = gmdate( 'Y-m-d H:i:s', $now );

			if ( $ref_ts > 0 && $ref_ts < $stale_before ) {
				if ( self::cas_fail( $row->id, 'sending', PKITS_SP_Queue::ERROR_EXPIRED_SENDING . $where, $at ) ) {
					++$out['expired_sending'];
				}
				continue;
			}

			if ( ! $retry_inflt && in_array( $stage, $inflight, true ) ) {
				$msg = PKITS_SP_Queue::ERROR_INTERRUPTED . $where . ' - the worker stopped while the platform was being asked to publish, so it may or may not have gone out. Check the account before sending it again.';
				if ( self::cas_fail( $row->id, 'sending', $msg, $at ) ) {
					++$out['failed_inflight'];
				}
				continue;
			}

			if ( (int) $row->attempts >= self::MAX_ATTEMPTS ) {
				$msg = PKITS_SP_Queue::ERROR_INTERRUPTED . $where . ' after ' . (int) $row->attempts . ' attempts.';
				if ( self::cas_fail( $row->id, 'sending', $msg, $at ) ) {
					++$out['failed_attempts'];
				}
				continue;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$moved = $wpdb->update(
				$table,
				array(
					'status'        => 'pending',
					'send_stage'    => 'requeued',
					'error_message' => sprintf( 'Recovered after a worker stopped mid-send%s; attempt %d of %d.', $where, (int) $row->attempts, self::MAX_ATTEMPTS ),
				),
				array(
					'id'     => (int) $row->id,
					'status' => 'sending',
				),
				array( '%s', '%s', '%s' ),
				array( '%d', '%s' )
			);
			if ( 1 === (int) $moved ) {
				if ( self::arm( (int) $row->id, $now ) ) {
					++$out['requeued'];
				} else {
					++$out['rearm_failed'];
				}
			}
		}

		// ---- Pass 2: 'pending' rows whose time passed without a fire. --------
		$overdue_before = gmdate( 'Y-m-d H:i:s', $now - self::OVERDUE_AFTER );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- trusted table name.
		$pending = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, scheduled_at
				   FROM `{$table}`
				  WHERE status = 'pending'
				    AND platform <> 'assisted'
				    AND scheduled_at IS NOT NULL
				    AND scheduled_at < %s
				  ORDER BY id ASC
				  LIMIT %d",
				$overdue_before,
				self::BATCH
			)
		);
		// phpcs:enable

		foreach ( (array) $pending as $row ) {
			$ts = (int) strtotime( $row->scheduled_at . ' UTC' );
			if ( $ts > 0 && $ts < $stale_before ) {
				if ( self::cas_fail( $row->id, 'pending', PKITS_SP_Queue::ERROR_EXPIRED_PENDING . '.', gmdate( 'Y-m-d H:i:s', $now ) ) ) {
					wp_clear_scheduled_hook( PKITS_SP_Queue::CRON_HOOK, array( (int) $row->id ) );
					++$out['expired_pending'];
				}
				continue;
			}
			// Re-arm whether the event is MISSING or merely sitting there
			// overdue. Leaving an existing-but-overdue event to the watchdog
			// cost real stories: on a busy site WP-Cron can starve an event
			// (the 5-minute runner is killed by its timeout before it reaches
			// the tail of the due list), so the event survives, never fires,
			// and the row is expired 24 hours later with attempts = 0 and
			// nothing in any log. Seven HRreview sends died this way between
			// 12 Nov and 3 Dec 2026. Re-arming an overdue event is harmless:
			// claim_for_sending() is the single guard against a double send.
			$cargs    = array( (int) $row->id );
			$existing = wp_next_scheduled( PKITS_SP_Queue::CRON_HOOK, $cargs );
			if ( $existing && $existing < ( $now - self::OVERDUE_AFTER ) ) {
				wp_unschedule_event( $existing, PKITS_SP_Queue::CRON_HOOK, $cargs );
				$existing = false;
			}
			if ( ! $existing ) {
				if ( self::arm( (int) $row->id, $now ) ) {
					++$out['rearmed_pending'];
				} else {
					++$out['rearm_failed'];
				}
			}
		}

		self::log_run( $out, $now );
		return $out;
	}

	/**
	 * Fail a row only if it is still in the expected status.
	 *
	 * @param int    $id       Row ID.
	 * @param string $expected Status the row must still hold.
	 * @param string $message  Error message.
	 * @param string $at       UTC datetime.
	 * @return bool True if this call moved the row.
	 */
	private static function cas_fail( $id, $expected, $message, $at ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$moved = $wpdb->update(
			$wpdb->prefix . 'pkits_sp_queue',
			array(
				'status'        => 'failed',
				'error_message' => $message,
				'sent_at'       => $at,
			),
			array(
				'id'     => (int) $id,
				'status' => $expected,
			),
			array( '%s', '%s', '%s' ),
			array( '%d', '%s' )
		);
		return 1 === (int) $moved;
	}

	/**
	 * Schedule a fire event for a row and confirm it exists.
	 *
	 * @param int $id  Row ID.
	 * @param int $now Clock.
	 * @return bool True when an event for this row is now scheduled.
	 */
	private static function arm( $id, $now ) {
		if ( ! wp_next_scheduled( PKITS_SP_Queue::CRON_HOOK, array( (int) $id ) ) ) {
			wp_schedule_single_event( max( time(), $now ) + MINUTE_IN_SECONDS, PKITS_SP_Queue::CRON_HOOK, array( (int) $id ) );
		}
		// Read back: wp_schedule_single_event can decline (e.g. a filter or a
		// duplicate guard), and an unscheduled pending row is a silent loss.
		return (bool) wp_next_scheduled( PKITS_SP_Queue::CRON_HOOK, array( (int) $id ) );
	}

	/**
	 * Record a reaper run in the rolling log when it changed anything.
	 *
	 * @param array $out Run summary.
	 * @param int   $now Clock.
	 * @return void
	 */
	private static function log_run( array $out, $now ) {
		$changed = array_sum( array_filter( $out, 'is_int' ) );
		if ( 0 === $changed && '' === $out['skipped'] ) {
			return;
		}
		$log   = get_option( self::OPTION_REAPER_LOG, array() );
		$log   = is_array( $log ) ? $log : array();
		$log[] = array_merge( $out, array( 'at' => (int) $now ) );
		$keep  = array();
		foreach ( $log as $entry ) {
			if ( isset( $entry['at'] ) && (int) $entry['at'] >= $now - 7 * DAY_IN_SECONDS ) {
				$keep[] = $entry;
			}
		}
		update_option( self::OPTION_REAPER_LOG, array_slice( $keep, -200 ), false );
	}

	/**
	 * Totals from reaper runs within a window.
	 *
	 * @param int      $window Seconds.
	 * @param int|null $now    Clock.
	 * @return array Summed counts.
	 */
	public static function reaper_totals( $window, $now = null ) {
		$now    = null === $now ? time() : (int) $now;
		$totals = array(
			'requeued'        => 0,
			'failed_attempts' => 0,
			'failed_inflight' => 0,
			'expired_sending' => 0,
			'rearmed_pending' => 0,
			'expired_pending' => 0,
			'rearm_failed'    => 0,
			'skipped_runs'    => 0,
		);
		$log    = get_option( self::OPTION_REAPER_LOG, array() );
		foreach ( (array) $log as $entry ) {
			if ( ! isset( $entry['at'] ) || (int) $entry['at'] < $now - $window ) {
				continue;
			}
			foreach ( $totals as $k => $v ) {
				if ( isset( $entry[ $k ] ) && is_int( $entry[ $k ] ) ) {
					$totals[ $k ] += $entry[ $k ];
				}
			}
			if ( ! empty( $entry['skipped'] ) ) {
				++$totals['skipped_runs'];
			}
		}
		return $totals;
	}

	// ------------------------------------------------------------------
	// Cron watchdog
	// ------------------------------------------------------------------

	/**
	 * Record that a reaper run happened, keeping the last dozen run times.
	 *
	 * @param int|null $now Clock.
	 * @return void
	 */
	public static function record_heartbeat( $now = null ) {
		$now    = null === $now ? time() : (int) $now;
		$hb     = get_option( self::OPTION_HEARTBEAT, array() );
		$runs   = isset( $hb['runs'] ) && is_array( $hb['runs'] ) ? $hb['runs'] : array();
		$runs[] = $now;
		update_option(
			self::OPTION_HEARTBEAT,
			array(
				'last' => $now,
				'runs' => array_slice( $runs, -12 ),
			),
			false
		);
	}

	/**
	 * Is WP-Cron running SocialPromoter's work on time?
	 *
	 * Three independent signals, so a single one going quiet cannot read as
	 * health: (1) any pkits_sp_* event more than 30 minutes past due; (2) the
	 * reaper's own runs, which should be 15 minutes apart, having a median gap
	 * over 30 minutes; (3) the reaper having had to rescue interrupted sends
	 * recently on a site that still runs WP-Cron inside page requests.
	 *
	 * @param int|null $now Clock.
	 * @return array verdict ('ok'|'late'|'overdue'), disabled_wp_cron, overdue
	 *               (count), oldest_lag (seconds), median_gap (seconds or 0),
	 *               web_cron_interrupting (bool), recovered_7d (int).
	 */
	public static function cron_status( $now = null ) {
		$now      = null === $now ? time() : (int) $now;
		$disabled = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;

		$overdue    = 0;
		$oldest_lag = 0;
		$crons      = function_exists( '_get_cron_array' ) ? _get_cron_array() : array();
		foreach ( (array) $crons as $ts => $hooks ) {
			if ( (int) $ts >= $now - self::OVERDUE_AFTER ) {
				continue;
			}
			foreach ( (array) $hooks as $hook => $events ) {
				if ( 0 !== strpos( (string) $hook, 'pkits_sp_' ) ) {
					continue;
				}
				$overdue   += count( (array) $events );
				$oldest_lag = max( $oldest_lag, $now - (int) $ts );
			}
		}

		$hb         = get_option( self::OPTION_HEARTBEAT, array() );
		$runs       = isset( $hb['runs'] ) && is_array( $hb['runs'] ) ? array_values( $hb['runs'] ) : array();
		$median_gap = 0;
		if ( count( $runs ) >= 4 ) {
			$gaps = array();
			for ( $i = 1, $n = count( $runs ); $i < $n; $i++ ) {
				$gaps[] = (int) $runs[ $i ] - (int) $runs[ $i - 1 ];
			}
			sort( $gaps );
			$median_gap = $gaps[ (int) floor( count( $gaps ) / 2 ) ];
		}

		$totals    = self::reaper_totals( 7 * DAY_IN_SECONDS, $now );
		$recovered = $totals['requeued'] + $totals['failed_attempts'] + $totals['failed_inflight'] + $totals['expired_sending'];

		if ( $overdue > 0 ) {
			$verdict = 'overdue';
		} elseif ( $median_gap > 2 * 15 * MINUTE_IN_SECONDS ) {
			$verdict = 'late';
		} else {
			$verdict = 'ok';
		}

		return array(
			'verdict'               => $verdict,
			'disabled_wp_cron'      => $disabled,
			'overdue'               => $overdue,
			'oldest_lag'            => $oldest_lag,
			'median_gap'            => $median_gap,
			'web_cron_interrupting' => ! $disabled && $recovered > 0,
			'recovered_7d'          => $recovered,
		);
	}

	/**
	 * Exact instructions for adding a server cron, for notice and email.
	 *
	 * @return string[] Lines of plain text.
	 */
	public static function cron_instructions() {
		$cron_url = site_url( 'wp-cron.php' );
		return array(
			__( 'SocialPromoter cannot install a server cron job itself: it lives outside WordPress, in your hosting control panel or on the server. To fix it:', 'publisherkits-socialpromoter' ),
			__( '1. Stop WordPress running scheduled tasks inside page visits. In wp-config.php, above the line "That\'s all, stop editing!", add:', 'publisherkits-socialpromoter' ),
			"   define( 'DISABLE_WP_CRON', true );",
			__( '   (Bedrock sites: set DISABLE_WP_CRON=true in the site\'s .env file instead.)', 'publisherkits-socialpromoter' ),
			__( '2. Add a server cron job that runs every 5 minutes. With WP-CLI:', 'publisherkits-socialpromoter' ),
			'   */5 * * * * wp --path=' . untrailingslashit( ABSPATH ) . ' cron event run --due-now --quiet',
			__( '   Or, without WP-CLI:', 'publisherkits-socialpromoter' ),
			'   */5 * * * * curl -s "' . $cron_url . '?doing_wp_cron" > /dev/null 2>&1',
			__( '   Add the line with "crontab -e" or your host\'s Cron Jobs screen. Do not pipe "crontab -l" back into "crontab -": on some hosts that replaces every existing job.', 'publisherkits-socialpromoter' ),
			__( '3. Do step 2 before or together with step 1. Step 1 on its own stops scheduled tasks entirely.', 'publisherkits-socialpromoter' ),
		);
	}

	// ------------------------------------------------------------------
	// Counts and findings
	// ------------------------------------------------------------------

	/**
	 * Queue counts for the widget, notice and email.
	 *
	 * @param int|null $now Clock.
	 * @return array stuck, overdue_pending, failed_7d, interrupted_7d.
	 */
	public static function queue_counts( $now = null ) {
		global $wpdb;
		$now   = null === $now ? time() : (int) $now;
		$table = $wpdb->prefix . 'pkits_sp_queue';

		$has_claim = self::schema_ready();
		$age_col   = $has_claim ? 'COALESCE( claimed_at, scheduled_at, created_at )' : 'COALESCE( scheduled_at, created_at )';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- trusted table name and a fixed column expression.
		$stuck       = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM `{$table}` WHERE status = 'sending' AND platform <> 'assisted' AND {$age_col} < %s",
				gmdate( 'Y-m-d H:i:s', $now - self::STUCK_AFTER )
			)
		);
		$overdue     = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM `{$table}` WHERE status = 'pending' AND platform <> 'assisted' AND scheduled_at IS NOT NULL AND scheduled_at < %s",
				gmdate( 'Y-m-d H:i:s', $now - self::OVERDUE_AFTER )
			)
		);
		$week        = gmdate( 'Y-m-d H:i:s', $now - 7 * DAY_IN_SECONDS );
		$failed      = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM `{$table}` WHERE status = 'failed' AND platform <> 'assisted' AND sent_at >= %s",
				$week
			)
		);
		$not_reaper  = PKITS_SP_Queue::not_reaper_failure_sql();
		$interrupted = $failed - (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM `{$table}` WHERE status = 'failed' AND platform <> 'assisted' AND sent_at >= %s AND {$not_reaper}",
				$week
			)
		);
		// phpcs:enable

		return array(
			'stuck'           => $stuck,
			'overdue_pending' => $overdue,
			'failed_7d'       => $failed,
			'interrupted_7d'  => $interrupted,
		);
	}

	/**
	 * Everything worth telling a person about right now.
	 *
	 * Each finding: key, severity ('error' re-alerts daily while present;
	 * 'warning' alerts once per signature), title, detail, signature, and
	 * optionally 'source' and 'instructions' (bool: append cron steps).
	 * Other components add theirs through the pkits_sp_alert_findings filter
	 * (Pro connection health adds broken accounts).
	 *
	 * @param int|null $now Clock.
	 * @return array[]
	 */
	public static function findings( $now = null ) {
		$now    = null === $now ? time() : (int) $now;
		$out    = array();
		$cron   = self::cron_status( $now );
		$counts = self::queue_counts( $now );

		if ( 'overdue' === $cron['verdict'] ) {
			$out[] = array(
				'key'          => 'cron_overdue',
				'severity'     => 'error',
				'title'        => __( 'Scheduled tasks are not running on time', 'publisherkits-socialpromoter' ),
				'detail'       => sprintf(
					/* translators: 1: number of events, 2: human time difference. */
					__( '%1$d SocialPromoter scheduled task(s) are overdue, the oldest by %2$s. Scheduled posts will not go out until WordPress runs its scheduled tasks.', 'publisherkits-socialpromoter' ),
					$cron['overdue'],
					human_time_diff( $now - $cron['oldest_lag'], $now )
				),
				'signature'    => 'cron_overdue',
				'instructions' => true,
			);
		} elseif ( 'late' === $cron['verdict'] ) {
			$out[] = array(
				'key'          => 'cron_late',
				'severity'     => 'warning',
				'title'        => __( 'Scheduled tasks are running late', 'publisherkits-socialpromoter' ),
				'detail'       => sprintf(
					/* translators: %s: human time difference. */
					__( 'A task that should run every 15 minutes is running roughly every %s. Scheduled posts go out late.', 'publisherkits-socialpromoter' ),
					human_time_diff( $now - $cron['median_gap'], $now )
				),
				'signature'    => 'cron_late',
				'instructions' => ! $cron['disabled_wp_cron'],
			);
		}

		if ( $cron['web_cron_interrupting'] ) {
			$out[] = array(
				'key'          => 'cron_web_interrupting',
				'severity'     => 'warning',
				'title'        => __( 'Sends are being interrupted part-way', 'publisherkits-socialpromoter' ),
				'detail'       => sprintf(
					/* translators: %d: number of sends. */
					__( 'In the last 7 days %d send(s) were found abandoned mid-send and had to be recovered or failed. This site runs scheduled tasks inside page visits (DISABLE_WP_CRON is not set), where a busy server can stop them part-way. A server cron job runs them in their own process.', 'publisherkits-socialpromoter' ),
					$cron['recovered_7d']
				),
				'signature'    => 'cron_web_interrupting',
				'instructions' => true,
			);
		}

		if ( $counts['stuck'] > 0 ) {
			$out[] = array(
				'key'          => 'stuck',
				'severity'     => 'error',
				'title'        => __( 'Posts are stuck in "sending"', 'publisherkits-socialpromoter' ),
				'detail'       => sprintf(
					/* translators: %d: number of posts. */
					__( '%d post(s) have been "sending" for more than 15 minutes. The recovery task should have picked them up, so scheduled tasks are probably not running.', 'publisherkits-socialpromoter' ),
					$counts['stuck']
				),
				'signature'    => 'stuck',
				'instructions' => true,
			);
		}

		if ( $counts['overdue_pending'] > 0 ) {
			$out[] = array(
				'key'          => 'overdue_pending',
				'severity'     => 'error',
				'title'        => __( 'Scheduled posts are overdue', 'publisherkits-socialpromoter' ),
				'detail'       => sprintf(
					/* translators: %d: number of posts. */
					__( '%d scheduled post(s) are more than 30 minutes past their time and have not been sent.', 'publisherkits-socialpromoter' ),
					$counts['overdue_pending']
				),
				'signature'    => 'overdue_pending',
				'instructions' => true,
			);
		}

		$totals = self::reaper_totals( DAY_IN_SECONDS, $now );
		$lost   = $totals['failed_attempts'] + $totals['failed_inflight'] + $totals['expired_sending'] + $totals['expired_pending'];
		if ( $lost > 0 ) {
			$out[] = array(
				'key'       => 'reaper_failed',
				'severity'  => 'warning',
				'title'     => __( 'Posts were abandoned by an interrupted send', 'publisherkits-socialpromoter' ),
				'detail'    => sprintf(
					/* translators: 1: total, 2: retries exhausted, 3: possibly published, 4: expired stuck, 5: expired pending. */
					__( 'In the last 24 hours %1$d post(s) were marked failed by the recovery task: %2$d ran out of retries, %3$d stopped while the platform was publishing (check whether they went out), %4$d and %5$d were too old to send. See Activity for the list.', 'publisherkits-socialpromoter' ),
					$lost,
					$totals['failed_attempts'],
					$totals['failed_inflight'],
					$totals['expired_sending'],
					$totals['expired_pending']
				),
				'signature' => 'reaper_failed_' . gmdate( 'Y-m-d', $now ),
			);
		}

		if ( $totals['rearm_failed'] > 0 ) {
			$out[] = array(
				'key'          => 'rearm_failed',
				'severity'     => 'error',
				'title'        => __( 'Posts could not be rescheduled', 'publisherkits-socialpromoter' ),
				'detail'       => sprintf(
					/* translators: %d: number of posts. */
					__( 'In the last 24 hours the recovery task tried to schedule %d post(s) again and WordPress refused the scheduled task. They are pending with nothing due to send them.', 'publisherkits-socialpromoter' ),
					$totals['rearm_failed']
				),
				'signature'    => 'rearm_failed',
				'instructions' => true,
			);
		}

		if ( $totals['skipped_runs'] > 0 ) {
			$out[] = array(
				'key'       => 'reaper_schema',
				'severity'  => 'error',
				'title'     => __( 'The send-recovery task cannot run', 'publisherkits-socialpromoter' ),
				'detail'    => __( 'The queue table is missing columns added in 1.57.0, so stuck posts are not being recovered. Deactivate and reactivate SocialPromoter to run the database upgrade.', 'publisherkits-socialpromoter' ),
				'signature' => 'reaper_schema',
			);
		}

		if ( class_exists( 'PKITS_SP_LinkedIn_Tokens' ) ) {
			foreach ( PKITS_SP_LinkedIn_Tokens::findings( $now ) as $f ) {
				$f['source'] = 'linkedin_tokens';
				$out[]       = $f;
			}
		}

		if ( class_exists( 'PKITS_SP_Publication_Watch' ) ) {
			foreach ( PKITS_SP_Publication_Watch::findings( $now ) as $f ) {
				$out[] = $f;
			}
		}

		return (array) apply_filters( 'pkits_sp_alert_findings', $out, $now );
	}

	// ------------------------------------------------------------------
	// Alerts
	// ------------------------------------------------------------------

	/**
	 * Alert recipients: the setting, else the site admin email.
	 *
	 * @return string[]
	 */
	public static function recipients() {
		$settings = get_option( 'pkits_sp_settings', array() );
		$raw      = is_array( $settings ) && isset( $settings['alert_recipients'] ) ? (string) $settings['alert_recipients'] : '';
		$list     = self::parse_recipients( $raw );
		if ( empty( $list ) ) {
			$admin = (string) get_option( 'admin_email' );
			$list  = is_email( $admin ) ? array( $admin ) : array();
		}
		// Back-compat with the 1.55.0 filter name, which took one address.
		$legacy = apply_filters( 'pkits_sp_connection_alert_email', null );
		if ( is_string( $legacy ) && is_email( $legacy ) ) {
			$list[] = $legacy;
		} elseif ( is_array( $legacy ) ) {
			$list = array_merge( $list, array_filter( $legacy, 'is_email' ) );
		}
		$list = (array) apply_filters( 'pkits_sp_alert_recipients', array_values( array_unique( $list ) ) );
		return array_values( array_unique( array_filter( $list, 'is_email' ) ) );
	}

	/**
	 * Parse a comma/space/newline separated list into valid addresses.
	 *
	 * @param string $raw Raw input.
	 * @return string[]
	 */
	public static function parse_recipients( $raw ) {
		$out = array();
		foreach ( preg_split( '/[\s,;]+/', (string) $raw, -1, PREG_SPLIT_NO_EMPTY ) as $part ) {
			$email = sanitize_email( $part );
			if ( '' !== $email && is_email( $email ) ) {
				$out[] = strtolower( $email );
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Hourly check: email a digest when something is newly wrong, and again
	 * every day while an error persists.
	 *
	 * Errors re-alert daily. The 1.55.0 rule - "alert once per incident" - is
	 * why nobody heard about the LinkedIn expiry: one email to an unwatched
	 * mailbox, then silence for two months while every post failed.
	 * Warnings alert once per signature, so a 30-day countdown does not mail
	 * thirty times.
	 *
	 * @param int|null $now Clock.
	 * @return array sent (bool), reason, errors, warnings, recipients.
	 */
	public static function alert_check( $now = null ) {
		$now      = null === $now ? time() : (int) $now;
		$findings = self::findings( $now );
		$state    = get_option( self::OPTION_ALERT_STATE, array() );
		$state    = is_array( $state ) ? $state : array();

		$errors   = array_values(
			array_filter(
				$findings,
				static function ( $f ) {
					return 'error' === ( $f['severity'] ?? '' );
				}
			)
		);
		$warnings = array_values(
			array_filter(
				$findings,
				static function ( $f ) {
					return 'error' !== ( $f['severity'] ?? '' );
				}
			)
		);

		$error_sigs = array_map(
			static function ( $f ) {
				return (string) $f['signature'];
			},
			$errors
		);
		sort( $error_sigs );
		$error_sig = empty( $error_sigs ) ? '' : md5( implode( '|', $error_sigs ) );

		$seen_warn = isset( $state['warning_sigs'] ) && is_array( $state['warning_sigs'] ) ? $state['warning_sigs'] : array();
		$new_warn  = array();
		$now_warn  = array();
		foreach ( $warnings as $w ) {
			$sig              = (string) $w['signature'];
			$now_warn[ $sig ] = isset( $seen_warn[ $sig ] ) ? $seen_warn[ $sig ] : 0;
			if ( empty( $seen_warn[ $sig ] ) ) {
				$new_warn[] = $sig;
			}
		}

		$last_error_sent = isset( $state['last_error_sent'] ) ? (int) $state['last_error_sent'] : 0;
		$reason          = '';
		if ( '' !== $error_sig && ( $state['error_sig'] ?? '' ) !== $error_sig ) {
			$reason = 'new_error';
		} elseif ( '' !== $error_sig && $now - $last_error_sent >= DAY_IN_SECONDS - 30 * MINUTE_IN_SECONDS ) {
			// Half an hour of slack: an hourly check that drifts by minutes
			// must not skip a whole day.
			$reason = 'daily_repeat';
		} elseif ( ! empty( $new_warn ) ) {
			$reason = 'new_warning';
		}

		$result = array(
			'sent'       => false,
			'reason'     => $reason,
			'errors'     => count( $errors ),
			'warnings'   => count( $warnings ),
			'recipients' => array(),
		);

		if ( '' === $reason ) {
			// Nothing new. Keep warning memory to what is still present, so a
			// warning that clears and comes back is reported again.
			$state['warning_sigs'] = $now_warn;
			if ( '' === $error_sig ) {
				$state['error_sig'] = '';
			}
			update_option( self::OPTION_ALERT_STATE, $state, false );
			return $result;
		}

		$enabled              = apply_filters( 'pkits_sp_alert_email_enabled', apply_filters( 'pkits_sp_connection_alert_email_enabled', true ) );
		$to                   = self::recipients();
		$result['recipients'] = $to;
		if ( ! $enabled || empty( $to ) ) {
			$result['reason'] = $enabled ? 'no_recipients' : 'disabled';
			return $result;
		}

		$sent           = self::send_digest( $to, $errors, $warnings, $new_warn );
		$result['sent'] = $sent;
		if ( $sent ) {
			foreach ( $new_warn as $sig ) {
				$now_warn[ $sig ] = $now;
			}
			$state['warning_sigs'] = $now_warn;
			if ( '' !== $error_sig ) {
				$state['error_sig']       = $error_sig;
				$state['last_error_sent'] = $now;
			} else {
				$state['error_sig'] = '';
			}
			$state['last_sent'] = $now;
			update_option( self::OPTION_ALERT_STATE, $state, false );
		}
		return $result;
	}

	/**
	 * Build and send the digest.
	 *
	 * @param string[] $to       Recipients.
	 * @param array[]  $errors   Error findings.
	 * @param array[]  $warnings Warning findings.
	 * @param string[] $new_warn Signatures of warnings not reported before.
	 * @return bool wp_mail's verdict.
	 */
	private static function send_digest( array $to, array $errors, array $warnings, array $new_warn ) {
		$site    = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$subject = ! empty( $errors )
			/* translators: %s: site name. */
			? sprintf( __( '[%s] SocialPromoter: scheduled posts are not going out', 'publisherkits-socialpromoter' ), $site )
			/* translators: %s: site name. */
			: sprintf( __( '[%s] SocialPromoter: action needed soon', 'publisherkits-socialpromoter' ), $site );

		$lines = array();
		$instr = false;
		if ( ! empty( $errors ) ) {
			$lines[] = __( 'PROBLEMS (this email repeats daily until they are fixed):', 'publisherkits-socialpromoter' );
			foreach ( $errors as $f ) {
				$lines[] = '- ' . $f['title'];
				$lines[] = '  ' . wp_strip_all_tags( $f['detail'] );
				$instr   = $instr || ! empty( $f['instructions'] );
			}
			$lines[] = '';
		}
		if ( ! empty( $warnings ) ) {
			$lines[] = __( 'WARNINGS:', 'publisherkits-socialpromoter' );
			foreach ( $warnings as $f ) {
				$lines[] = '- ' . $f['title'] . ( in_array( (string) $f['signature'], $new_warn, true ) ? ' ' . __( '(new)', 'publisherkits-socialpromoter' ) : '' );
				$lines[] = '  ' . wp_strip_all_tags( $f['detail'] );
				$instr   = $instr || ! empty( $f['instructions'] );
			}
			$lines[] = '';
		}
		if ( $instr ) {
			$lines   = array_merge( $lines, self::cron_instructions() );
			$lines[] = '';
		}
		$lines[] = __( 'Activity:', 'publisherkits-socialpromoter' ) . ' ' . admin_url( 'admin.php?page=publisherkits-socialpromoter-queue' );
		$lines[] = __( 'Platforms:', 'publisherkits-socialpromoter' ) . ' ' . admin_url( 'admin.php?page=publisherkits-socialpromoter-accounts' );
		$lines[] = '';
		$lines[] = __( 'Recipients are set under SocialPromoter > Settings > Advanced > Alert recipients.', 'publisherkits-socialpromoter' );

		return (bool) wp_mail( $to, $subject, implode( "\n", $lines ) );
	}

	// ------------------------------------------------------------------
	// Admin surfaces
	// ------------------------------------------------------------------

	/**
	 * Whether the current admin screen is one of SocialPromoter's.
	 *
	 * @return bool
	 */
	private static function on_sp_screen() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reading the page slug for display only.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		return 0 === strpos( $page, 'publisherkits-socialpromoter' );
	}

	/**
	 * Notice on every SocialPromoter screen while something needs attention.
	 *
	 * Connection-health findings are left to that component's own notice so
	 * the same problem is not shown twice; they still go in the email.
	 *
	 * @return void
	 */
	public static function render_notice() {
		if ( ! self::on_sp_screen() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$findings = array_values(
			array_filter(
				self::findings(),
				static function ( $f ) {
					return 'connection_health' !== ( $f['source'] ?? '' );
				}
			)
		);
		if ( empty( $findings ) ) {
			return;
		}

		$sigs = array_map(
			static function ( $f ) {
				return (string) $f['signature'];
			},
			$findings
		);
		sort( $sigs );
		$signature = md5( implode( '|', $sigs ) );
		$dismissed = get_user_meta( get_current_user_id(), 'pkits_sp_reliability_dismissed', true );
		if ( is_array( $dismissed ) && ( $dismissed['sig'] ?? '' ) === $signature && (int) ( $dismissed['at'] ?? 0 ) > time() - DAY_IN_SECONDS ) {
			return;
		}

		$has_error = false;
		$instr     = false;
		foreach ( $findings as $f ) {
			$has_error = $has_error || 'error' === $f['severity'];
			$instr     = $instr || ! empty( $f['instructions'] );
		}
		?>
		<div class="notice <?php echo esc_attr( $has_error ? 'notice-error' : 'notice-warning' ); ?> pkits-sp-reliability-notice" data-signature="<?php echo esc_attr( $signature ); ?>">
			<p><strong><?php esc_html_e( 'SocialPromoter: scheduled posting needs attention', 'publisherkits-socialpromoter' ); ?></strong></p>
			<ul style="margin:6px 0 6px 18px;list-style:disc;">
				<?php foreach ( $findings as $f ) : ?>
					<li><strong><?php echo esc_html( $f['title'] ); ?></strong> &mdash; <?php echo esc_html( $f['detail'] ); ?></li>
				<?php endforeach; ?>
			</ul>
			<?php if ( $instr ) : ?>
				<details style="margin:0 0 8px;">
					<summary style="cursor:pointer;"><?php esc_html_e( 'How to fix scheduled tasks on this server', 'publisherkits-socialpromoter' ); ?></summary>
					<pre style="white-space:pre-wrap;background:#f6f7f7;padding:8px;"><?php echo esc_html( implode( "\n", self::cron_instructions() ) ); ?></pre>
				</details>
			<?php endif; ?>
			<p>
				<button type="button" class="button-link pkits-sp-reliability-dismiss"><?php esc_html_e( 'Hide for 24 hours', 'publisherkits-socialpromoter' ); ?></button>
			</p>
		</div>
		<script>
		( function () {
			var notice = document.querySelector( '.pkits-sp-reliability-notice' );
			if ( ! notice ) { return; }
			var btn = notice.querySelector( '.pkits-sp-reliability-dismiss' );
			if ( ! btn ) { return; }
			btn.addEventListener( 'click', function () {
				var body = new FormData();
				body.append( 'action', 'pkits_sp_dismiss_reliability_notice' );
				body.append( 'nonce', <?php echo wp_json_encode( wp_create_nonce( 'pkits_sp_reliability_dismiss' ) ); ?> );
				body.append( 'signature', notice.getAttribute( 'data-signature' ) );
				fetch( <?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>, { method: 'POST', body: body, credentials: 'same-origin' } );
				notice.style.display = 'none';
			} );
		}() );
		</script>
		<?php
	}

	/**
	 * Hide the notice for 24 hours for the current signature.
	 *
	 * @return void
	 */
	public static function ajax_dismiss() {
		check_ajax_referer( 'pkits_sp_reliability_dismiss', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error();
		}
		$signature = isset( $_POST['signature'] ) ? sanitize_text_field( wp_unslash( $_POST['signature'] ) ) : '';
		update_user_meta(
			get_current_user_id(),
			'pkits_sp_reliability_dismissed',
			array(
				'sig' => $signature,
				'at'  => time(),
			)
		);
		wp_send_json_success();
	}

	/**
	 * Register the dashboard widget.
	 *
	 * @return void
	 */
	public static function register_dashboard_widget() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		wp_add_dashboard_widget(
			'pkits_sp_reliability',
			__( 'SocialPromoter - scheduled posting', 'publisherkits-socialpromoter' ),
			array( __CLASS__, 'render_dashboard_widget' )
		);
	}

	/**
	 * Dashboard widget body: the counts, and whether cron is on time.
	 *
	 * @return void
	 */
	public static function render_dashboard_widget() {
		$counts   = self::queue_counts();
		$cron     = self::cron_status();
		$findings = self::findings();
		$verdicts = array(
			'ok'      => __( 'on time', 'publisherkits-socialpromoter' ),
			'late'    => __( 'running late', 'publisherkits-socialpromoter' ),
			'overdue' => __( 'overdue - not running', 'publisherkits-socialpromoter' ),
		);
		$rows     = array(
			__( 'Stuck in "sending" (over 15 min)', 'publisherkits-socialpromoter' ) => $counts['stuck'],
			__( 'Overdue scheduled posts (over 30 min)', 'publisherkits-socialpromoter' ) => $counts['overdue_pending'],
			__( 'Failed, last 7 days', 'publisherkits-socialpromoter' ) => $counts['failed_7d'],
			__( '... of which interrupted or expired sends', 'publisherkits-socialpromoter' ) => $counts['interrupted_7d'],
		);
		?>
		<table class="widefat striped" style="border:0;">
			<tbody>
				<?php foreach ( $rows as $label => $n ) : ?>
					<tr>
						<td><?php echo esc_html( $label ); ?></td>
						<td style="text-align:right;<?php echo $n > 0 ? 'color:#b32d2e;font-weight:600;' : ''; ?>"><?php echo esc_html( number_format_i18n( $n ) ); ?></td>
					</tr>
				<?php endforeach; ?>
				<tr>
					<td><?php esc_html_e( 'Scheduled tasks (WP-Cron)', 'publisherkits-socialpromoter' ); ?></td>
					<td style="text-align:right;<?php echo 'ok' !== $cron['verdict'] ? 'color:#b32d2e;font-weight:600;' : ''; ?>">
						<?php echo esc_html( $verdicts[ $cron['verdict'] ] ); ?>
						<?php echo $cron['disabled_wp_cron'] ? esc_html__( '(server cron)', 'publisherkits-socialpromoter' ) : esc_html__( '(page visits)', 'publisherkits-socialpromoter' ); ?>
					</td>
				</tr>
			</tbody>
		</table>
		<?php if ( ! empty( $findings ) ) : ?>
			<p style="margin-top:8px;">
				<?php
				printf(
					/* translators: %d: number of problems. */
					esc_html( _n( '%d item needs attention.', '%d items need attention.', count( $findings ), 'publisherkits-socialpromoter' ) ),
					(int) count( $findings )
				);
				?>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=publisherkits-socialpromoter-queue' ) ); ?>"><?php esc_html_e( 'Open Activity', 'publisherkits-socialpromoter' ); ?></a>
			</p>
		<?php endif; ?>
		<?php
	}
}
