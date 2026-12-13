<?php
/**
 * SocialPromoter - notice when a live social post points at an article the public cannot read.
 *
 * WHY THIS EXISTS
 * publication_hold() (1.58.0) closed the forward case: a send will not go out
 * while its article is not public. It says nothing about posts ALREADY sent,
 * which is where the damage sits - a post is live on LinkedIn, X or Facebook
 * and its link answers "not found", and nothing in the plugin noticed or said
 * so.
 *
 * THE RULE, AND WHY IT IS A SCAN AND NOT AN EVENT
 * The first version of this class hooked transition_post_status for a
 * transition AWAY from 'publish'. That was wrong, and the two real cases on
 * hrreview.co.uk prove it: rows 477/478 (article #390105, sent 2 Sep) and rows
 * 849-851 (article #390116, sent 13 Oct) were both sent while their article was
 * status 'future'. Neither article was EVER published, so there was no
 * transition away from 'publish' to hook, and an event-driven watch would have
 * caught neither. An event-driven watch also cannot see rows that were already
 * in the table before it was installed, which is every row that matters on a
 * site being upgraded.
 *
 * So the rule depends on the article's CURRENT status, never on how it got
 * there:
 *
 *   a sent row whose article is not publicly 'publish' right now is a problem,
 *   and it stops being a problem the moment the article is public.
 *
 * That is a query, and it is re-run each time findings() is asked. There is
 * nothing stored, so nothing to migrate, nothing to dismiss and nothing that
 * can go stale: rows sent long before this code existed surface on the first
 * screen load after the upgrade, and an article published on a schedule clears
 * its own warning when its date arrives, with no write of any kind.
 *
 * TWO SHAPES, BOTH COVERED
 *  1. Sent while the article was never public. get_permalink() on a non-public
 *     post degrades to /?p=<id>, so that is the URL that went out, and it
 *     answers a hard 404. Measured on hrreview: #390105, #390116.
 *  2. Sent while the article WAS public, then unpublished, trashed or deleted
 *     afterwards. The pretty permalink went out - on a site using
 *     /%category%/%postname%/ that is /<category>/<slug>/ - and once the
 *     article is no longer public it answers a hard 404 too. Measured on
 *     workplacewellbeing.pro: #151154 and #151156 were published on 11 Oct
 *     2026, posted about 12-22 Oct, drafted on 23 Oct, and
 *     /webinars/how-to-build-defensible-pay-.../ then 404ed at the origin for
 *     18 live posts until the articles were republished on 27 Oct.
 *
 * Both shapes are the same fact - the public cannot read the article - which is
 * why one status check covers both. The check deliberately does NOT fetch the
 * URL: an HTTP code cannot distinguish "this article is not public" from an
 * unrelated redirect, and a site's bare /<slug>/ may legitimately belong to the
 * attachment of the same name (it does on workplacewellbeing.pro, for healthy
 * published articles as much as unhealthy ones), so a URL probe invites exactly
 * the wrong conclusion. The article's status is the fact; the HTTP code is a
 * symptom with other causes.
 *
 * WHAT IT DOES NOT DO
 * It never removes or edits a live social post. Taking down something already
 * published is the editor's decision, not a side effect of a scan. It reports,
 * names the networks, and leaves the remedy to a person.
 *
 * Free in both builds, for the same reason as the reliability layer: a
 * scheduler that can leave live posts on a dead link, silently, is defective as
 * a scheduler, and the scheduler is the free product.
 *
 * @package PublisherKits_SocialPromoter
 * @since   1.60.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reports live social posts whose article the public cannot read.
 */
class PKITS_SP_Publication_Watch {

	/**
	 * Option recording WHEN a problem was first seen, per post.
	 *
	 * Enrichment only, so the message can say how long a link has been dead.
	 * findings() does NOT depend on it and is correct when it is empty.
	 */
	const OPTION = 'pkits_sp_unpublished_seen';

	/** Most articles named in one finding before it summarises. */
	const NAMED = 3;

	/** Articles examined per scan. */
	const LIMIT = 200;

	/**
	 * Fallback grace period before a passed publication time counts as missed.
	 *
	 * Used only when PKITS_SP_Reliability is not loaded; normally its
	 * OVERDUE_AFTER is used instead, so "late" means one thing in this plugin.
	 */
	const GRACE_FALLBACK = 30 * MINUTE_IN_SECONDS;

	/**
	 * Per-request memo of the scan, so one page load runs one query.
	 *
	 * @var array[]|null
	 */
	private static $memo = null;

	/**
	 * Wire up hooks. Called from the main plugin file in both builds.
	 *
	 * The hooks only timestamp a change for nicer wording; detection is the
	 * scan, which needs no hooks at all.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'transition_post_status', array( __CLASS__, 'on_transition' ), 20, 3 );
	}

	/**
	 * Note when an article left, or returned to, public view.
	 *
	 * @param string  $new  New post status.
	 * @param string  $old  Old post status.
	 * @param WP_Post $post Post.
	 * @return void
	 */
	public static function on_transition( $new, $old, $post ) {
		if ( ! ( $post instanceof WP_Post ) || wp_is_post_revision( $post->ID ) || wp_is_post_autosave( $post->ID ) ) {
			return;
		}
		self::$memo = null;

		$seen = self::seen();
		if ( 'publish' === $new ) {
			if ( isset( $seen[ (int) $post->ID ] ) ) {
				unset( $seen[ (int) $post->ID ] );
				update_option( self::OPTION, $seen, false );
			}
			return;
		}

		// Only worth timestamping when it actually leaves public view.
		if ( 'publish' !== $old || isset( $seen[ (int) $post->ID ] ) ) {
			return;
		}
		$seen[ (int) $post->ID ] = time();
		if ( count( $seen ) > self::LIMIT ) {
			$seen = array_slice( $seen, -self::LIMIT, null, true );
		}
		update_option( self::OPTION, $seen, false );
	}

	/**
	 * How long after its time an article may stay 'future' before it counts
	 * as having missed its publication.
	 *
	 * WHY A GRACE PERIOD
	 * WordPress does not publish a scheduled post AT its time; it publishes on
	 * the next WP-Cron run after that time. There is always a gap, and on a
	 * site running cron from page visits the gap can be minutes. Treating the
	 * instant post_date_gmt passes as "missed" would make the hourly alert run
	 * send a false ERROR whenever it landed in that gap. Raised by the
	 * Engagement Signals session.
	 *
	 * Borrowed from the cron watchdog rather than invented, so "late" means one
	 * thing across the plugin: if SocialPromoter's own events are not called
	 * overdue until OVERDUE_AFTER, a WordPress publish should not be either.
	 *
	 * @return int Seconds.
	 */
	private static function grace() {
		if ( class_exists( 'PKITS_SP_Reliability' ) && defined( 'PKITS_SP_Reliability::OVERDUE_AFTER' ) ) {
			return (int) PKITS_SP_Reliability::OVERDUE_AFTER;
		}
		return (int) self::GRACE_FALLBACK;
	}

	/**
	 * First-seen timestamps, keyed by post ID.
	 *
	 * @return array
	 */
	private static function seen() {
		$stored = get_option( self::OPTION, array() );
		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * Every article with a live social post the public cannot read.
	 *
	 * Rows with post_id 0 are skipped DELIBERATELY, not treated as a missing
	 * post: a house campaign or a standalone compose has no article to check,
	 * and hrreview alone has ~35 such sent rows from Jul-Sep 2026 that are
	 * perfectly fine. Reading them as "post missing" would invent 35 problems.
	 *
	 * @param bool $fresh Re-run even if already memoised this request.
	 * @return array[] Keyed by post ID: status, publish_at, title, sent, platforms.
	 */
	public static function scan( $fresh = false ) {
		if ( ! $fresh && null !== self::$memo ) {
			return self::$memo;
		}

		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT q.post_id, q.platform, q.sent_at, p.ID AS found, p.post_status, p.post_title, p.post_date_gmt
				   FROM {$wpdb->prefix}pkits_sp_queue q
				   LEFT JOIN {$wpdb->posts} p ON p.ID = q.post_id
				  WHERE q.status = 'sent'
				    AND q.post_id > 0
				    AND ( p.ID IS NULL OR p.post_status <> %s )
				  ORDER BY q.sent_at DESC
				  LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names from $wpdb.
				'publish',
				(int) self::LIMIT
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$out = array();
		foreach ( (array) $rows as $row ) {
			$pid = (int) $row->post_id;
			if ( ! isset( $out[ $pid ] ) ) {
				$publish_at = 0;
				if ( 'future' === (string) $row->post_status && ! empty( $row->post_date_gmt ) && '0000-00-00 00:00:00' !== $row->post_date_gmt ) {
					$publish_at = (int) strtotime( $row->post_date_gmt . ' UTC' );
				}
				$out[ $pid ] = array(
					'post_id'    => $pid,
					'status'     => null === $row->found ? 'missing' : (string) $row->post_status,
					'publish_at' => $publish_at,
					'title'      => null === $row->found ? '' : (string) $row->post_title,
					'sent'       => 0,
					'platforms'  => array(),
					'last_sent'  => (string) $row->sent_at,
				);
			}
			++$out[ $pid ]['sent'];
			$platform = (string) $row->platform;
			if ( '' !== $platform && ! in_array( $platform, $out[ $pid ]['platforms'], true ) ) {
				$out[ $pid ]['platforms'][] = $platform;
			}
		}

		self::$memo = $out;
		return $out;
	}

	/**
	 * Warning for one queue row, for the Queue and History screens.
	 *
	 * Computed from the article's CURRENT status, never by fetching the URL:
	 * shape 2 answers 200 from a redirect to an image, so the HTTP code says
	 * nothing useful. Only rows already SENT carry it - a pending row has gone
	 * nowhere, and its own error_message already explains the hold.
	 *
	 * @param object $item Queue row with at least post_id, status, platform.
	 * @return string Human sentence, or '' when there is nothing wrong.
	 */
	public static function row_warning( $item ) {
		if ( ! is_object( $item ) || (int) ( $item->post_id ?? 0 ) <= 0 ) {
			return '';
		}
		if ( 'sent' !== (string) ( $item->status ?? '' ) ) {
			return '';
		}
		if ( ! class_exists( 'PKITS_SP_Queue' ) ) {
			return '';
		}

		$hold = PKITS_SP_Queue::publication_hold( (int) $item->post_id );
		if ( null === $hold ) {
			return '';
		}

		$platform = (string) ( $item->platform ?? '' );
		$network  = '' !== $platform ? ucfirst( $platform ) : __( 'the network', 'publisherkits-socialpromoter' );

		if ( 'missing' === $hold['status'] ) {
			return sprintf(
				/* translators: %s: network name, e.g. Linkedin. */
				__( 'This is live on %s but the article has been deleted, so its link answers "not found". Delete the post on the network, or point it somewhere else.', 'publisherkits-socialpromoter' ),
				$network
			);
		}

		if ( 'future' === $hold['status'] && $hold['publish_at'] > 0 ) {
			// Only promise it will start working while the date is still ahead,
			// or inside the grace window - WordPress publishes on its next cron
			// run after the time, not at it. Well past that, publish_future_post
			// never ran and nothing will fix it on its own.
			if ( $hold['publish_at'] + self::grace() > time() ) {
				return sprintf(
					/* translators: 1: network name, 2: local date and time the article publishes. */
					__( 'This is live on %1$s but the article is not public, so its link answers "not found" until the article publishes on %2$s. It will start working then.', 'publisherkits-socialpromoter' ),
					$network,
					wp_date( 'j M Y, H:i', $hold['publish_at'] )
				);
			}

			return sprintf(
				/* translators: 1: network name, 2: local date and time it was due. */
				__( 'This is live on %1$s but the article was due to publish on %2$s and still has not, so its link answers "not found". WordPress did not run its scheduled publish - check the schedule and publish the article.', 'publisherkits-socialpromoter' ),
				$network,
				wp_date( 'j M Y, H:i', $hold['publish_at'] )
			);
		}

		return sprintf(
			/* translators: 1: network name, 2: post status, e.g. draft. */
			__( 'This is live on %1$s but the article is not public (status: %2$s), so its link answers "not found". Publish the article again, or delete the post on the network.', 'publisherkits-socialpromoter' ),
			$network,
			$hold['status']
		);
	}

	/**
	 * Forget the first-seen timestamps. Used on uninstall and by tests.
	 *
	 * @return void
	 */
	public static function forget_all() {
		delete_option( self::OPTION );
		self::$memo = null;
	}

	/**
	 * Findings for the reliability notice, digest email and dashboard widget.
	 *
	 * Split in three, because the remedies differ and lumping them together
	 * would tell someone to go and fix a link that is going to fix itself, or
	 * to wait for one that never will:
	 *  - articles scheduled to publish, date still AHEAD: the links come alive
	 *    on their own, so this is a warning that names the date and says
	 *    nothing needs doing;
	 *  - articles still 'future' with the date BEHIND: WordPress never ran
	 *    publish_future_post, so nothing comes alive on its own. An error that
	 *    says to check the schedule. Reported separately because "nothing needs
	 *    doing" would otherwise sit there for ever;
	 *  - articles drafted, made private, trashed or deleted: nothing will fix
	 *    these without a decision, so this is an error too, but the remedy is
	 *    republish-or-take-down rather than fix-the-schedule.
	 *
	 * @param int|null $now Current UTC timestamp; null for time().
	 * @return array[]
	 */
	public static function findings( $now = null ) {
		$now     = null === $now ? time() : (int) $now;
		$all     = self::scan();
		$waiting = array();
		$overdue = array();
		$broken  = array();

		$grace = self::grace();
		foreach ( $all as $pid => $a ) {
			if ( 'future' !== $a['status'] || $a['publish_at'] <= 0 ) {
				$broken[ $pid ] = $a;
			} elseif ( $a['publish_at'] + $grace > $now ) {
				// Still ahead, or inside the grace window: WordPress publishes
				// on its next cron run after the time, not at it, so this is
				// still "nothing needs doing".
				$waiting[ $pid ] = $a;
			} else {
				// Still 'future' well past its date: publish_future_post never
				// fired, so this will not come alive on its own and must not be
				// reported as "nothing needs doing".
				$overdue[ $pid ] = $a;
			}
		}

		$out = array();

		if ( ! empty( $broken ) ) {
			$out[] = array(
				'key'       => 'unpublished_after_posting',
				'severity'  => 'error',
				'title'     => __( 'Live social posts point at an article the public cannot read', 'publisherkits-socialpromoter' ),
				'detail'    => sprintf(
					/* translators: 1: number of articles, 2: number of posts, 3: list of articles with networks. */
					_n(
						'%1$d article is not public, but %2$d social post(s) about it are live on the networks and their links answer "not found": %3$s. SocialPromoter will not remove them for you - either publish the article again, or take the social posts down.',
						'%1$d articles are not public, but %2$d social post(s) about them are live on the networks and their links answer "not found": %3$s. SocialPromoter will not remove them for you - either publish the articles again, or take the social posts down.',
						count( $broken ),
						'publisherkits-socialpromoter'
					),
					count( $broken ),
					array_sum( wp_list_pluck( $broken, 'sent' ) ),
					self::describe( $broken )
				),
				'signature' => 'unpublished_' . md5( implode( ',', array_keys( $broken ) ) ),
				'source'    => 'publication_watch',
			);
		}

		if ( ! empty( $overdue ) ) {
			$out[] = array(
				'key'          => 'publication_overdue',
				'severity'     => 'error',
				'title'        => __( 'An article has missed its own publication time', 'publisherkits-socialpromoter' ),
				'detail'       => sprintf(
					/* translators: 1: number of articles, 2: number of posts, 3: list of articles with networks and dates. */
					_n(
						'%1$d article is still scheduled although its time has passed, so WordPress has not published it and the %2$d social post(s) already live for it stay on a dead link: %3$s. This will NOT fix itself - WordPress did not run its scheduled publish. Check the schedule and publish the article.',
						'%1$d articles are still scheduled although their time has passed, so WordPress has not published them and the %2$d social post(s) already live for them stay on dead links: %3$s. This will NOT fix itself - WordPress did not run its scheduled publish. Check the schedule and publish the articles.',
						count( $overdue ),
						'publisherkits-socialpromoter'
					),
					count( $overdue ),
					array_sum( wp_list_pluck( $overdue, 'sent' ) ),
					self::describe( $overdue, true )
				),
				'signature'    => 'publication_overdue_' . md5( implode( ',', array_keys( $overdue ) ) ),
				'source'       => 'publication_watch',
				// A missed publish is usually a cron problem, so offer the same
				// instructions the cron watchdog gives.
				'instructions' => true,
			);
		}

		if ( ! empty( $waiting ) ) {
			$out[] = array(
				'key'       => 'posted_before_publication',
				'severity'  => 'warning',
				'title'     => __( 'Social posts went out before their article was public', 'publisherkits-socialpromoter' ),
				'detail'    => sprintf(
					/* translators: 1: number of articles, 2: number of posts, 3: list of articles with networks and dates. */
					_n(
						'%2$d social post(s) are live on the networks for %1$d article that is still scheduled, so their links answer "not found" until it publishes: %3$s. Nothing needs doing - the links start working when the article goes live - unless you want the posts taken down in the meantime.',
						'%2$d social post(s) are live on the networks for %1$d articles that are still scheduled, so their links answer "not found" until they publish: %3$s. Nothing needs doing - the links start working when the articles go live - unless you want the posts taken down in the meantime.',
						count( $waiting ),
						'publisherkits-socialpromoter'
					),
					count( $waiting ),
					array_sum( wp_list_pluck( $waiting, 'sent' ) ),
					self::describe( $waiting, true )
				),
				'signature' => 'posted_early_' . md5( implode( ',', array_keys( $waiting ) ) ),
				'source'    => 'publication_watch',
			);
		}

		return $out;
	}

	/**
	 * Name articles, the networks they went to, and optionally their date.
	 *
	 * The networks are named so someone can go and delete or repost without
	 * first opening each article to find out where it went.
	 *
	 * @param array[] $set       Articles from scan().
	 * @param bool    $with_date Append the publication date.
	 * @return string
	 */
	private static function describe( array $set, $with_date = false ) {
		$parts = array();
		foreach ( $set as $a ) {
			$name = '' !== $a['title'] ? sprintf( '"%s"', $a['title'] ) : sprintf( '#%d', $a['post_id'] );
			if ( ! empty( $a['platforms'] ) ) {
				$name .= sprintf( ' (%s)', implode( ', ', array_map( 'ucfirst', $a['platforms'] ) ) );
			}
			if ( $with_date && $a['publish_at'] > 0 ) {
				/* translators: %s: local date and time. */
				$name .= sprintf( __( ', publishes %s', 'publisherkits-socialpromoter' ), wp_date( 'j M H:i', $a['publish_at'] ) );
			}
			$parts[] = $name;
		}

		$shown = array_slice( $parts, 0, self::NAMED );
		$list  = implode( '; ', $shown );
		if ( count( $parts ) > count( $shown ) ) {
			$list .= sprintf(
				/* translators: %d: number of further articles not named. */
				_n( ' and %d other', ' and %d others', count( $parts ) - count( $shown ), 'publisherkits-socialpromoter' ),
				count( $parts ) - count( $shown )
			);
		}

		return $list;
	}
}
