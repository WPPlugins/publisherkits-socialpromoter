<?php

/**
 * SocialPromoter Queue
 *
 * Manages the scheduled post queue: inserting, retrieving, updating,
 * and cancelling queue items. Also owns the WP Cron callback.
 *
 * @package PublisherKits_SocialPromoter
 */
if ( !defined( 'ABSPATH' ) ) {
    exit;
}
/**
 * Class PKITS_SP_Queue
 */
class PKITS_SP_Queue {
    /**
     * WP Cron hook name for firing individual scheduled posts.
     *
     * @var string
     */
    const CRON_HOOK = 'pkits_sp_fire_post';

    /**
     * Error text the stuck-send reaper writes when a row ran out of attempts.
     *
     * These three strings are CONTRACTS, not copy. The connection-health
     * evaluation and the Platforms badge exclude rows carrying them, because
     * a PHP worker killed mid-send says nothing about whether the account's
     * credentials work - counting them would report a healthy LinkedIn page
     * as broken. Change a string here and that exclusion changes with it,
     * because both read these constants.
     *
     * @var string
     */
    const ERROR_INTERRUPTED = 'Send interrupted (worker stopped mid-send)';

    /**
     * Error text for a row that was stuck in 'sending' past its useful life.
     *
     * @var string
     */
    const ERROR_EXPIRED_SENDING = 'Expired: was stuck in sending';

    /**
     * Error text for a 'pending' row whose fire event never ran in time.
     *
     * @var string
     */
    const ERROR_EXPIRED_PENDING = 'Expired: never sent within 24 hours of its scheduled time';

    /**
     * SQL predicate that excludes reaper-written failures, for queries that
     * judge whether an ACCOUNT works.
     *
     * Built from the constants above so the two cannot drift. Returned as a
     * literal fragment (no user input reaches it) for use inside a WHERE.
     *
     * @param string $alias Optional table alias, e.g. 'q'.
     * @return string
     */
    public static function not_reaper_failure_sql( $alias = '' ) {
        $col = (( '' !== $alias ? $alias . '.' : '' )) . 'error_message';
        $out = array();
        foreach ( array(self::ERROR_INTERRUPTED, self::ERROR_EXPIRED_SENDING, self::ERROR_EXPIRED_PENDING) as $prefix ) {
            $out[] = "COALESCE( {$col}, '' ) NOT LIKE '" . esc_sql( $prefix ) . "%'";
        }
        return '( ' . implode( ' AND ', $out ) . ' )';
    }

    /**
     * Unix timestamp for a datetime this plugin stored in UTC.
     *
     * Every datetime the plugin writes (scheduled_at, sent_at, created_at,
     * claimed_at, fetched_at, campaign dates) is UTC, and every query compares
     * it with UTC_TIMESTAMP(). A bare strtotime() reads it in PHP's DEFAULT
     * timezone instead, which WordPress sets to UTC but any other plugin can
     * change. Measured 11 Oct 2026 on trainingzone.co.uk, where the default was
     * Europe/London: every new send's cron event was scheduled an hour early
     * through BST. Parse stored datetimes through here, never strtotime().
     *
     * A string carrying its own offset ('...+01:00', '...Z') keeps it; only a
     * zone-less value is read as UTC.
     *
     * @since 1.58.2
     *
     * @param string|null $datetime 'Y-m-d H:i:s' or 'Y-m-d', in UTC.
     * @return int|false Unix timestamp, or false when empty or unparseable.
     */
    public static function utc_timestamp( $datetime ) {
        $datetime = trim( (string) $datetime );
        if ( '' === $datetime || 0 === strpos( $datetime, '0000-00-00' ) ) {
            return false;
        }
        try {
            $dt = new DateTimeImmutable($datetime, new DateTimeZone('UTC'));
        } catch ( Exception $e ) {
            return false;
        }
        return $dt->getTimestamp();
    }

    /**
     * The timestamp a pending row's fire event should carry: its scheduled_at,
     * or a minute from now when that has passed or cannot be read. A past slot
     * must still be scheduled (fired shortly) rather than skipped, or the row
     * would sit 'pending' forever.
     *
     * @since 1.58.2
     *
     * @param string|null $scheduled_at UTC datetime.
     * @return int
     */
    public static function fire_timestamp( $scheduled_at ) {
        $timestamp = self::utc_timestamp( $scheduled_at );
        if ( !$timestamp || $timestamp <= time() ) {
            $timestamp = time() + 60;
        }
        return $timestamp;
    }

    /**
     * Move pending rows' fire events back onto their scheduled_at.
     *
     * Repairs events armed before 1.58.2 by a bare strtotime() under a non-UTC
     * PHP default timezone (see utc_timestamp()). Such an event is off by the
     * zone's offset - a whole number of quarter-hours, at most 14 hours - so
     * that is the only drift corrected. Every other difference is deliberate
     * and left alone: the +60s fallback for a past slot, or an event re-armed
     * for some later reason. A row with NO event is the reaper's job, not this.
     *
     * Idempotent: a second run finds every event on its slot and does nothing.
     *
     * @since 1.58.2
     *
     * @param int|null $now Unix time, for tests.
     * @return array{checked:int,realigned:int,no_event:int,unreadable:int,failed:int}
     */
    public static function realign_fire_events( $now = null ) {
        global $wpdb;
        $now = ( null === $now ? time() : (int) $now );
        $out = array(
            'checked'    => 0,
            'realigned'  => 0,
            'no_event'   => 0,
            'unreadable' => 0,
            'failed'     => 0,
        );
        $table = $wpdb->prefix . 'pkits_sp_queue';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- trusted table name; no input.
        $rows = $wpdb->get_results( "SELECT id, scheduled_at FROM {$table} WHERE status = 'pending' AND platform <> 'assisted' AND scheduled_at IS NOT NULL" );
        foreach ( (array) $rows as $row ) {
            ++$out['checked'];
            $args = array((int) $row->id);
            $current = wp_next_scheduled( self::CRON_HOOK, $args );
            if ( !$current ) {
                ++$out['no_event'];
                continue;
            }
            $due = self::utc_timestamp( $row->scheduled_at );
            if ( !$due ) {
                ++$out['unreadable'];
                continue;
            }
            $drift = $current - $due;
            if ( 0 === $drift || 0 !== $drift % (15 * MINUTE_IN_SECONDS) || abs( $drift ) > 14 * HOUR_IN_SECONDS ) {
                continue;
            }
            // A slot already past fires within the minute; one already firing
            // within five minutes is left to fire.
            if ( $due <= $now && $current <= $now + 5 * MINUTE_IN_SECONDS ) {
                continue;
            }
            $target = max( $due, $now + 60 );
            wp_unschedule_event( $current, self::CRON_HOOK, $args );
            wp_schedule_single_event( $target, self::CRON_HOOK, $args );
            // Read back: scheduling can be declined by a filter. A row left with
            // no event is re-armed by the reaper within 15 minutes.
            if ( wp_next_scheduled( self::CRON_HOOK, $args ) === $target ) {
                ++$out['realigned'];
            } else {
                ++$out['failed'];
            }
        }
        return $out;
    }

    /**
     * Insert a new item into the queue.
     *
     * @param array $data {
     *     @type int    $post_id       WordPress post ID.
     *     @type string $platform      Platform slug (x, facebook, linkedin).
     *     @type string $account_id    Storage key of the connected account.
     *     @type string $copy_text     Social copy to send.
     *     @type string $image_url     Optional image URL.
     *     @type string $scheduled_at  MySQL datetime string (UTC).
     * }
     * @return int|WP_Error Inserted queue item ID, or WP_Error.
     */
    public function insert( array $data ) {
        global $wpdb;
        $insert = array(
            'post_id'      => absint( $data['post_id'] ),
            'campaign_id'  => ( isset( $data['campaign_id'] ) ? absint( $data['campaign_id'] ) : null ),
            'platform'     => sanitize_key( $data['platform'] ),
            'account_id'   => sanitize_text_field( $data['account_id'] ),
            'copy_text'    => wp_kses_post( $data['copy_text'] ),
            'image_url'    => ( isset( $data['image_url'] ) ? esc_url_raw( $data['image_url'] ) : null ),
            'scheduled_at' => sanitize_text_field( $data['scheduled_at'] ),
            'status'       => 'pending',
            'created_at'   => current_time( 'mysql', 1 ),
        );
        $formats = array(
            '%d',
            '%d',
            '%s',
            '%s',
            '%s',
            '%s',
            '%s',
            '%s',
            '%s'
        );
        // Say up front that this will wait for its article, rather than leaving
        // the row silent until its slot passes and the send is held. Only set
        // when there is something to say, so an ordinary row keeps a NULL
        // error_message rather than an empty string. See hold_notice().
        $notice = self::hold_notice( $insert['post_id'], $insert['scheduled_at'] );
        if ( '' !== $notice ) {
            $insert['error_message'] = $notice;
            $formats[] = '%s';
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
        $result = $wpdb->insert( $wpdb->prefix . 'pkits_sp_queue', $insert, $formats );
        if ( false === $result ) {
            return new WP_Error('queue_insert_failed', 'Failed to insert queue item: ' . $wpdb->last_error);
        }
        $queue_id = (int) $wpdb->insert_id;
        // Schedule the WP Cron event to fire this post. Immediate-send callers
        // run execute() synchronously; this fallback cron then becomes a
        // harmless no-op via the atomic claim.
        wp_schedule_single_event( self::fire_timestamp( $data['scheduled_at'] ), self::CRON_HOOK, array($queue_id) );
        return $queue_id;
    }

    /**
     * Update a queue item.
     *
     * @param int   $id   Queue item ID.
     * @param array $data Fields to update.
     * @return bool
     */
    public function update( $id, array $data ) {
        global $wpdb;
        $allowed = array(
            'status',
            'platform_post_id',
            'error_message',
            'sent_at',
            'send_stage'
        );
        $update = array();
        $formats = array();
        foreach ( $allowed as $field ) {
            if ( array_key_exists( $field, $data ) ) {
                $update[$field] = sanitize_text_field( $data[$field] );
                $formats[] = '%s';
            }
        }
        if ( empty( $update ) ) {
            return false;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $result = $wpdb->update(
            $wpdb->prefix . 'pkits_sp_queue',
            $update,
            array(
                'id' => absint( $id ),
            ),
            $formats,
            array('%d')
        );
        return false !== $result;
    }

    /**
     * Cancel a pending queue item.
     *
     * Clears the scheduled WP Cron event and marks the record as cancelled.
     *
     * @param int $id Queue item ID.
     * @return bool
     */
    public function cancel( $id ) {
        $item = $this->get( $id );
        if ( !$item || 'pending' !== $item->status ) {
            return false;
        }
        // Clear the WP Cron event. Unconditionally: the event is keyed on the
        // row id, not on scheduled_at, and an unreadable scheduled_at must not
        // leave an event behind to fire a cancelled row.
        wp_clear_scheduled_hook( self::CRON_HOOK, array((int) $id) );
        return $this->update( $id, array(
            'status' => 'cancelled',
        ) );
    }

    /**
     * Cancel every pending send for a post. Used when a manual Post Now or
     * Schedule takes over a story, so an auto-scheduled send cannot fire as a
     * duplicate alongside the manual one.
     *
     * @param int $post_id Post ID.
     * @return int Number of sends cancelled.
     */
    public function cancel_pending_for_post( $post_id ) {
        $rows = $this->get_by_post( $post_id );
        $n = 0;
        foreach ( (array) $rows as $r ) {
            if ( 'pending' === $r->status && $this->cancel( (int) $r->id ) ) {
                $n++;
            }
        }
        return $n;
    }

    /**
     * Get a single queue item by ID.
     *
     * @param int $id Queue item ID.
     * @return object|null
     */
    public function get( $id ) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}pkits_sp_queue WHERE id = %d", absint( $id ) ) );
    }

    /**
     * Get all queue items for a specific post.
     *
     * @param int $post_id WordPress post ID.
     * @return array
     */
    public function get_by_post( $post_id ) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}pkits_sp_queue WHERE post_id = %d ORDER BY scheduled_at DESC", absint( $post_id ) ) );
    }

    /**
     * Record the step a send has reached, BEFORE the step runs.
     *
     * Written ahead of each network call, so a worker killed mid-call leaves
     * the row naming the call that never returned. Cheap (one indexed
     * UPDATE) and never fatal: a failed write here must not stop the send.
     *
     * @param int    $id    Queue item ID.
     * @param string $stage Short stage slug, e.g. 'platform_call'.
     * @return void
     */
    public function set_stage( $id, $stage ) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->update(
            $wpdb->prefix . 'pkits_sp_queue',
            array(
                'send_stage' => substr( sanitize_key( $stage ), 0, 40 ),
            ),
            array(
                'id' => absint( $id ),
            ),
            array('%s'),
            array('%d')
        );
    }

    /**
     * Get upcoming pending queue items for the queue admin page.
     *
     * Includes rows currently 'sending'. Before 1.57.0 this listed only
     * 'pending', and 'sending' appeared on no screen at all - which is how
     * 1,289 rows on one site sat in 'sending' for months unseen: the Activity
     * screen showed neither "scheduled" nor "sent" for them.
     *
     * @param int $limit  Max items to return.
     * @param int $offset Pagination offset.
     * @return array
     */
    public function get_upcoming( $limit = 50, $offset = 0 ) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return $wpdb->get_results( $wpdb->prepare( "SELECT q.*, p.post_title FROM {$wpdb->prefix}pkits_sp_queue q\n\t\t\t\tLEFT JOIN {$wpdb->posts} p ON q.post_id = p.ID\n\t\t\t\tWHERE q.status IN ('pending', 'sending')\n\t\t\t\tAND q.platform <> 'assisted'\n\t\t\t\tORDER BY q.scheduled_at ASC\n\t\t\t\tLIMIT %d OFFSET %d", absint( $limit ), absint( $offset ) ) );
    }

    /**
     * Get recent sent/failed items for the history page.
     *
     * @param int $limit  Max items to return.
     * @param int $offset Pagination offset.
     * @return array
     */
    /**
     * Count all sent/failed history rows (for pagination).
     *
     * @return int
     */
    public function count_history() {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}pkits_sp_queue WHERE status IN ('sent', 'failed')" );
    }

    public function get_history( $limit = 50, $offset = 0 ) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return $wpdb->get_results( $wpdb->prepare( "SELECT q.*, p.post_title FROM {$wpdb->prefix}pkits_sp_queue q\n\t\t\t\tLEFT JOIN {$wpdb->posts} p ON q.post_id = p.ID\n\t\t\t\tWHERE q.status IN ('sent', 'failed')\n\t\t\t\tORDER BY q.sent_at DESC, q.scheduled_at DESC\n\t\t\t\tLIMIT %d OFFSET %d", absint( $limit ), absint( $offset ) ) );
    }

    /**
     * WP Cron callback: fire a single queued post.
     *
     * @param int $queue_id Queue item ID.
     * @return void
     */
    public function fire_post( $queue_id ) {
        $queue_id = absint( $queue_id );
        // Never send for a post that is not published. Every producer checks
        // the post's status when it QUEUES the send, but the post can change
        // between then and the slot. Measured on a live site, 11 Sep 2026:
        // seven articles since August were published (which queued their
        // automated sends), then moved back to a scheduled date by an editor,
        // and the sends went out on their original slots linking to a page
        // that answered 404. Two of those links still did weeks later. So
        // the status is checked again HERE, at the moment of sending - the
        // only point at which it is known to be current.
        $item = $this->get( $queue_id );
        if ( !$item || 'pending' !== $item->status ) {
            return;
        }
        $hold = self::publication_hold( $item->post_id );
        if ( null !== $hold ) {
            $this->hold_for_publication( $item, $hold );
            return;
        }
        // Atomically claim the item so two concurrent cron runners (loopback
        // spawn plus a traffic-triggered wp-cron.php hit, or a system cron
        // alongside WP-Cron) cannot both send it. Only the worker that flips
        // pending -> sending proceeds; the loser bails.
        if ( !$this->claim_for_sending( $queue_id ) ) {
            return;
        }
        $item = $this->get( $queue_id );
        if ( !$item ) {
            return;
        }
        $poster = new PKITS_SP_Poster();
        $poster->execute( $item );
    }

    /**
     * Whether a send must wait for its post to be published.
     *
     * A social post links to the article, so it must not go out while the
     * article is anything but 'publish' - scheduled, draft, pending review,
     * private and trashed all answer 404 (or a login prompt) to the public.
     * Rows with no post (house campaigns, standalone composes) have nothing
     * to wait for.
     *
     * @param int $post_id Post ID from the queue row; 0 for no post.
     * @return array|null Null when the send may go. Otherwise 'status' (the
     *                    post's status, or 'missing' when the post no longer
     *                    exists) and 'publish_at' (UTC timestamp at which a
     *                    scheduled post is due to publish, else 0).
     */
    public static function publication_hold( $post_id ) {
        $post_id = (int) $post_id;
        if ( $post_id <= 0 ) {
            return null;
        }
        $post = get_post( $post_id );
        if ( !$post ) {
            return array(
                'status'     => 'missing',
                'publish_at' => 0,
            );
        }
        if ( 'publish' === $post->post_status ) {
            return null;
        }
        $publish_at = 0;
        if ( 'future' === $post->post_status && !empty( $post->post_date_gmt ) && '0000-00-00 00:00:00' !== $post->post_date_gmt ) {
            $publish_at = (int) strtotime( $post->post_date_gmt . ' UTC' );
        }
        return array(
            'status'     => (string) $post->post_status,
            'publish_at' => $publish_at,
        );
    }

    /**
     * Say, at scheduling time, that a send will wait for its article.
     *
     * WHY THIS EXISTS
     * publication_hold() stops a send going out while its article is not
     * public, and hold_for_publication() writes the reason onto the row - but
     * only when the slot arrives and the send is attempted. Until then the row
     * looks like any other pending row, so an editor who schedules a post for
     * 09:00 against an article embargoed to 14:00 is told nothing, and at 09:01
     * reads the queue as broken rather than as working exactly as asked.
     *
     * This returns the same fact in the future tense, for use the moment the
     * row is created: on the row itself, and in the confirmation the editor
     * sees. Empty string when there is nothing to say - no article, or an
     * article already public - so callers can append it unconditionally.
     *
     * @param int    $post_id      Post the send links to; 0 for none.
     * @param string $scheduled_at Slot, MySQL datetime UTC. Optional; when
     *                             given, a slot already after publication is
     *                             not remarked on, since nothing will wait.
     * @param string $context      'schedule' (default): the send will wait, so
     *                             the sentence is future tense. 'now': the
     *                             caller asked to post immediately and nothing
     *                             will wait, so it says why it cannot go.
     * @return string Human sentence, or '' when the send will not be held.
     */
    public static function hold_notice( $post_id, $scheduled_at = '', $context = 'schedule' ) {
        $hold = self::publication_hold( $post_id );
        if ( null === $hold ) {
            return '';
        }
        $now = 'now' === $context;
        if ( 'missing' === $hold['status'] ) {
            return ( $now ? __( 'The article this would link to no longer exists, so there is nothing to post.', 'publisherkits-socialpromoter' ) : __( 'The article this links to no longer exists, so this will be cancelled rather than sent.', 'publisherkits-socialpromoter' ) );
        }
        if ( 'future' === $hold['status'] && $hold['publish_at'] > 0 ) {
            $slot = ( '' !== $scheduled_at ? (int) strtotime( $scheduled_at . ' UTC' ) : 0 );
            if ( !$now && $slot > 0 && $slot >= $hold['publish_at'] ) {
                return '';
                // The slot is already after publication; nothing waits.
            }
            return sprintf( ( $now ? __( 'Not posted: the article is not public yet - it publishes on %s. Posting now would share a link to a page nobody can read. Schedule it instead and it will go out once the article is live.', 'publisherkits-socialpromoter' ) : __( 'The article is not public yet - it publishes on %s. This will be held and sent just after it goes live, not at the time above.', 'publisherkits-socialpromoter' ) ), wp_date( 'j M Y, H:i', $hold['publish_at'] ) );
        }
        return sprintf( ( $now ? __( 'Not posted: the article is not public yet (status: %s). Posting now would share a link to a page nobody can read. Publish the article first, or schedule the post and it will go out once the article is live.', 'publisherkits-socialpromoter' ) : __( 'The article is not public yet (status: %s). This will be held until the article is published, then sent.', 'publisherkits-socialpromoter' ) ), $hold['status'] );
    }

    /**
     * Hold a pending send whose post is not published.
     *
     * The row stays 'pending', with the reason in error_message so the Queue
     * screen can say why it has not gone. Three cases:
     *
     *  - the post is scheduled: WordPress will publish it at publish_at from
     *    its own cron, so the fire is re-scheduled for a minute after that. If
     *    that moment has already passed and the post is STILL not published
     *    (cron lag, or a lost publish event) the retry backs off to a few
     *    minutes rather than spinning every minute;
     *  - the post is draft, pending, private, trashed, or any other status
     *    with no known publication time: no cron event is scheduled at all.
     *    release_held_on_publish() fires the row when the post is published;
     *  - the post no longer exists: the row is cancelled, with the reason kept
     *    on it, since nothing it could link to will ever appear. Cancelled
     *    rather than failed because a failed row reads as the PLATFORM
     *    refusing: the Platforms badge and the connection monitor count
     *    failed rows against the account, and a deleted article is not
     *    evidence about the connection.
     *
     * In the first two cases release_held_on_publish() also runs, so a
     * scheduled post that is published early by hand is sent then, not at the
     * date it used to carry.
     *
     * @param object $item Queue row.
     * @param array  $hold Result of publication_hold().
     * @return void
     */
    private function hold_for_publication( $item, array $hold ) {
        $id = (int) $item->id;
        if ( 'missing' === $hold['status'] ) {
            $this->update( $id, array(
                'status'        => 'cancelled',
                'error_message' => sprintf( 'Post %d no longer exists; nothing was sent.', (int) $item->post_id ),
            ) );
            return;
        }
        if ( 'future' === $hold['status'] && $hold['publish_at'] > 0 ) {
            $at = max( $hold['publish_at'], time() + 5 * MINUTE_IN_SECONDS ) + MINUTE_IN_SECONDS;
            wp_schedule_single_event( $at, self::CRON_HOOK, array($id) );
            $note = sprintf( 'Held: the post is scheduled to publish at %s UTC. It will be sent once it is live.', gmdate( 'Y-m-d H:i', $hold['publish_at'] ) );
        } else {
            $note = sprintf( 'Held: the post is not published (status: %s). It will be sent once it is published.', $hold['status'] );
        }
        $this->update( $id, array(
            'error_message' => $note,
        ) );
    }

    /**
     * When a post is published, fire any of its sends that were held.
     *
     * A held row is a pending row whose slot has passed; a row whose slot is
     * still ahead keeps its own cron event and is not pulled forward, so a
     * send deliberately scheduled for after publication stays where it was
     * put. The fire goes through the normal cron path a minute later rather
     * than posting synchronously inside the request that published the post.
     *
     * @param string  $new_status New post status.
     * @param string  $old_status Old post status.
     * @param WP_Post $post       Post.
     * @return void
     */
    public function release_held_on_publish( $new_status, $old_status, $post ) {
        if ( 'publish' !== $new_status || 'publish' === $old_status ) {
            return;
        }
        if ( !$post instanceof WP_Post ) {
            return;
        }
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}pkits_sp_queue WHERE post_id = %d AND status = 'pending' AND scheduled_at <= UTC_TIMESTAMP()", (int) $post->ID ) );
        foreach ( (array) $rows as $row ) {
            $id = (int) $row->id;
            // Clear the deferred event first: WordPress refuses to schedule a
            // duplicate within ten minutes of an existing one, and the point
            // here is to fire NOW, not at whatever date the hold was waiting on.
            wp_clear_scheduled_hook( self::CRON_HOOK, array($id) );
            wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::CRON_HOOK, array($id) );
        }
    }

    /**
     * Atomically transition a pending item to 'sending'.
     *
     * Compare-and-swap: the UPDATE only matches while the row is still
     * 'pending', so exactly one caller can win the claim. Returns true only for
     * that caller; a row already sending/sent/cancelled affects 0 rows.
     *
     * The claim also counts the attempt and timestamps it. Those two columns
     * are what let PKITS_SP_Reliability::reap() recover a row whose worker was
     * killed after this point: without claimed_at a stuck row is
     * indistinguishable from one being sent right now, and without attempts a
     * row that kills its worker every time would be retried for ever.
     *
     * @param int $id Queue item ID.
     * @return bool True if this call claimed the item.
     */
    public function claim_for_sending( $id ) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $affected = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}pkits_sp_queue SET status = 'sending', attempts = attempts + 1, claimed_at = UTC_TIMESTAMP(), send_stage = 'claimed' WHERE id = %d AND status = 'pending'", absint( $id ) ) );
        return 1 === (int) $affected;
    }

    /**
     * Register the WP Cron hook.
     *
     * @return void
     */
    public function register_hooks() {
        add_action( self::CRON_HOOK, array($this, 'fire_post') );
        add_action(
            'transition_post_status',
            array($this, 'release_held_on_publish'),
            10,
            3
        );
    }

    /**
     * Delete a single queue item permanently.
     *
     * @param int $id Queue item ID.
     * @return bool
     */
    public function delete( $id ) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $result = $wpdb->delete( $wpdb->prefix . 'pkits_sp_queue', array(
            'id' => absint( $id ),
        ), array('%d') );
        return false !== $result;
    }

    /**
     * Delete all failed queue items for a specific post.
     *
     * @param int $post_id WordPress post ID.
     * @return int Number of rows deleted.
     */
    public function delete_failed_for_post( $post_id ) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $result = $wpdb->delete( $wpdb->prefix . 'pkits_sp_queue', array(
            'post_id' => absint( $post_id ),
            'status'  => 'failed',
        ), array('%d', '%s') );
        return (int) $result;
    }

    /**
     * Delete all failed queue items across all posts.
     *
     * @return int Number of rows deleted.
     */
    public function delete_all_failed() {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}pkits_sp_queue WHERE status = %s", 'failed' ) );
        return (int) $deleted;
    }

    /**
     * Delete all sent and failed history items (keep pending/scheduled).
     *
     * @return int Number of rows deleted.
     */
    public function delete_all_history() {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $deleted = $wpdb->query( $wpdb->prepare(
            "DELETE FROM {$wpdb->prefix}pkits_sp_queue WHERE status IN (%s, %s, %s)",
            'sent',
            'failed',
            'cancelled'
        ) );
        return (int) $deleted;
    }

    /**
     * Count pending queue items for a specific post.
     *
     * @param int $post_id WordPress post ID.
     * @return int
     */
    public function count_pending_for_post( $post_id ) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}pkits_sp_queue WHERE post_id = %d AND status = 'pending'", absint( $post_id ) ) );
    }

    /**
     * The outcome of the most recent send attempt for each account.
     *
     * Used by the Platforms screen so the status badge can tell the truth. That
     * badge used to read "Connected" whenever an account row existed, which is
     * a statement about the options table and not about whether posting works -
     * so a revoked token or a deleted developer app still showed Connected
     * while every scheduled post failed. On one live site X was rejected for
     * seven weeks and 146 consecutive sends while the screen said Connected.
     *
     * Deliberately cheap: one grouped query for the whole page, no per-account
     * round trip, and no network call. It reports what the platform said last
     * time we tried, which is the only evidence available without posting.
     *
     * @return array[] Keyed "<platform>|<account_id>": status, error_message, at.
     */
    public static function last_attempt_by_account() {
        global $wpdb;
        $table = $wpdb->prefix . 'pkits_sp_queue';
        // Reaper-written failures say a PHP worker died, not that the account
        // is broken, so they are not evidence about the connection either way.
        $not_reaper = self::not_reaper_failure_sql();
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- trusted table name and a constant-built predicate.
        $rows = $wpdb->get_results( "SELECT q.platform, q.account_id, q.status, q.error_message, q.sent_at, q.scheduled_at\n\t\t\t   FROM {$table} q\n\t\t\t   JOIN (\n\t\t\t         SELECT platform, account_id, MAX(id) AS max_id\n\t\t\t           FROM {$table}\n\t\t\t          WHERE status IN ( 'sent', 'failed' )\n\t\t\t            AND {$not_reaper}\n\t\t\t          GROUP BY platform, account_id\n\t\t\t        ) latest\n\t\t\t     ON latest.max_id = q.id", ARRAY_A );
        // phpcs:enable
        $out = array();
        foreach ( (array) $rows as $row ) {
            $out[$row['platform'] . '|' . $row['account_id']] = array(
                'status'        => (string) $row['status'],
                'error_message' => (string) $row['error_message'],
                'at'            => ( $row['sent_at'] ? $row['sent_at'] : $row['scheduled_at'] ),
            );
        }
        return $out;
    }

    /**
     * Whether every account on a platform failed its most recent send.
     *
     * Returns false when the platform has no send history at all - never used
     * is not the same as broken, and must not be reported as such.
     *
     * @param string $platform Platform slug.
     * @param array  $accounts Accounts for that platform.
     * @return bool
     */
    public static function platform_send_failing( $platform, array $accounts ) {
        if ( empty( $accounts ) ) {
            return false;
        }
        $latest = self::last_attempt_by_account();
        $tried = 0;
        $failing = 0;
        foreach ( $accounts as $account ) {
            $id = ( isset( $account['account_id'] ) ? $account['account_id'] : '' );
            if ( '' === $id ) {
                continue;
            }
            $key = $platform . '|' . $id;
            if ( !isset( $latest[$key] ) ) {
                continue;
            }
            $tried++;
            if ( 'failed' === $latest[$key]['status'] ) {
                $failing++;
            }
        }
        return $tried > 0 && $failing === $tried;
    }

}
