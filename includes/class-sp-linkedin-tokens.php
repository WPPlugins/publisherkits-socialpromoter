<?php

/**
 * SocialPromoter - LinkedIn access-token renewal.
 *
 * WHY THIS EXISTS
 * LinkedIn access tokens last about 60 days. Every LinkedIn account this
 * plugin has ever connected carries a refresh token, valid for about a year
 * from the original authorisation, which can mint a new access token without
 * the account owner doing anything. Until 1.57.0 the plugin never used it:
 * the connector's comment said it could not, because the app's client secret
 * lives on the PublisherKits relay and not on the site. That was a wiring gap
 * described as a constraint - the relay could always have done the exchange.
 * HRZone's and WorkplaceWellbeing's connections expired on 24 Aug 2026 and
 * months of posts failed while a valid refresh token sat in the database.
 *
 * WHAT IT DOES
 *  - Daily (and on demand from the Platforms screen, and lazily at send time
 *    when a token has already expired) it asks the relay to exchange the
 *    refresh token for a new access token, for every connected LinkedIn
 *    account whose access token expires within 14 days or has expired.
 *  - Accounts are renewed per REFRESH TOKEN, not per account. One LinkedIn
 *    authorisation yields a personal profile plus every company page the
 *    person administers, all sharing one token pair; renewing each row
 *    separately would call LinkedIn N times for one grant and, if LinkedIn
 *    rotates the refresh token, leave the siblings holding a dead one.
 *  - It records when the REFRESH token itself expires (from LinkedIn's
 *    refresh_token_expires_in, or estimated as connected_at + 365 days until
 *    the first renewal reports the real value) and raises a warning 30, 14
 *    and 3 days ahead, because after that only a person can re-authorise.
 *
 * WHICH ACCOUNTS (decision, 1.57.0)
 *  - Renewed: every LinkedIn account that is not disconnected, whether or not
 *    "Use for posting" is ticked. Unticking is a posting choice, not a request
 *    to let the connection rot; renewing costs one relay call per grant and
 *    keeps the account usable the moment it is ticked again. And an inactive
 *    page usually shares its grant with an active one, so it is renewed by the
 *    same call anyway.
 *  - Not renewed: disconnected accounts. Disconnect is an explicit "stop".
 *  - Warned about: only grants that include at least one ACTIVE account. A
 *    warning nobody can act on for a page nobody posts to is noise, and noise
 *    is how alerts stop being read.
 *
 * FAILURE KINDS - and why they are kept apart
 *  - 'reconsent': LinkedIn rejected the refresh token (invalid_grant: expired,
 *    revoked, or the member removed the app). Only a person reconnecting can
 *    fix it, so this is reported as such.
 *  - 'transient': network failure, relay 5xx, or a relay that does not yet
 *    support renewal. "We could not ask" is NOT "LinkedIn said no": recording
 *    it as reconsent would tell an editor to redo a connection that is fine.
 *
 * Free in both builds: the LinkedIn connector is a free connector and the relay
 * is shared infrastructure, so renewal belongs with it.
 *
 * @package PublisherKits_SocialPromoter
 * @since   1.57.0
 */
defined( 'ABSPATH' ) || exit;
/**
 * Renews LinkedIn access tokens through the PublisherKits relay.
 */
class PKITS_SP_LinkedIn_Tokens {
    /**
     * Daily renewal cron hook.
     */
    const CRON_HOOK = 'pkits_sp_linkedin_renew';

    /**
     * Renew when the access token expires within this many seconds.
     */
    const RENEW_WITHIN = 14 * DAY_IN_SECONDS;

    /**
     * At send time, treat a token this close to expiry as expired.
     */
    const SEND_TIME_MARGIN = 5 * MINUTE_IN_SECONDS;

    /**
     * LinkedIn refresh tokens live about a year from the original grant. Used
     * only as an ESTIMATE until a renewal reports the real figure.
     */
    const REFRESH_TTL_ESTIMATE = 365 * DAY_IN_SECONDS;

    /**
     * Days before refresh-token expiry at which to warn, largest first.
     *
     * @var int[]
     */
    const WARN_DAYS = array(30, 14, 3);

    /**
     * Default relay URL. Filterable with pkits_sp_linkedin_relay_url, the same
     * filter the connect flow uses, so one override moves both.
     */
    const DEFAULT_RELAY = 'https://pkits.org/linkedin-connect.php';

    /**
     * Wire up hooks. Called from the main plugin file in both builds.
     *
     * @return void
     */
    public static function register() {
        add_action( self::CRON_HOOK, array(__CLASS__, 'cron_renew') );
        add_action( 'init', array(__CLASS__, 'maybe_schedule') );
        add_action( 'admin_post_pkits_sp_linkedin_renew_now', array(__CLASS__, 'handle_renew_now') );
    }

    /**
     * Ensure the daily renewal is scheduled. Hooked to init, not admin_init:
     * a site whose admin nobody opens still has to renew.
     *
     * @return void
     */
    public static function maybe_schedule() {
        if ( !wp_next_scheduled( self::CRON_HOOK ) ) {
            wp_schedule_event( time() + 10 * MINUTE_IN_SECONDS, 'daily', self::CRON_HOOK );
        }
    }

    /**
     * Clear the schedule on deactivation.
     *
     * @return void
     */
    public static function unschedule() {
        wp_unschedule_hook( self::CRON_HOOK );
    }

    /**
     * Option holding the last automatic run: when, and each grant's outcome.
     * Read by findings() (a renewal that did not persist) and by the
     * Platforms status block (when renewal last ran).
     */
    const OPTION_LAST_RUN = 'pkits_sp_linkedin_renew_last';

    /**
     * Cron callback.
     *
     * @return void
     */
    public static function cron_renew() {
        $summary = self::renew_all( false );
        update_option( self::OPTION_LAST_RUN, array(
            'at'      => time(),
            'summary' => $summary,
        ), false );
    }

    /**
     * Group the connected LinkedIn accounts by the refresh token they share.
     *
     * @param bool $include_disconnected Include disconnected accounts.
     * @return array[] Keyed by group key: refresh_token, accounts (storage_id
     *                 => account), active (bool: any account in it is active).
     */
    public static function groups( $include_disconnected = false ) {
        $groups = array();
        foreach ( PKITS_SP_Accounts::get_all() as $storage_id => $account ) {
            if ( !is_array( $account ) || 'linkedin' !== ($account['platform'] ?? '') ) {
                continue;
            }
            if ( !$include_disconnected && PKITS_SP_Accounts::is_disconnected( $account ) ) {
                continue;
            }
            $refresh = (string) ($account['refresh_token'] ?? '');
            $key = ( '' === $refresh ? 'none-' . $storage_id : substr( hash( 'sha256', $refresh ), 0, 16 ) );
            if ( !isset( $groups[$key] ) ) {
                $groups[$key] = array(
                    'key'           => $key,
                    'refresh_token' => $refresh,
                    'accounts'      => array(),
                    'active'        => false,
                    'auth_source'   => (string) ($account['auth_source'] ?? 'relay'),
                );
            }
            $groups[$key]['accounts'][$storage_id] = $account;
            if ( PKITS_SP_Accounts::is_active( $account ) ) {
                $groups[$key]['active'] = true;
            }
        }
        return $groups;
    }

    /**
     * Access-token expiry as a timestamp, 0 when none is recorded.
     *
     * @param array $account Account.
     * @return int
     */
    public static function access_expires( array $account ) {
        if ( empty( $account['expires_at'] ) ) {
            return 0;
        }
        $ts = strtotime( $account['expires_at'] . ' UTC' );
        return ( $ts ? (int) $ts : 0 );
    }

    /**
     * Refresh-token expiry and where the figure came from.
     *
     * @param array $account Account.
     * @return array{0:int,1:string} [ timestamp or 0, 'linkedin'|'estimated'|'unknown' ].
     */
    public static function refresh_expires( array $account ) {
        if ( !empty( $account['refresh_expires_at'] ) ) {
            $ts = strtotime( $account['refresh_expires_at'] . ' UTC' );
            if ( $ts ) {
                return array((int) $ts, (string) ($account['refresh_expires_source'] ?? 'linkedin'));
            }
        }
        if ( !empty( $account['connected_at'] ) ) {
            $ts = strtotime( $account['connected_at'] . ' UTC' );
            if ( $ts ) {
                return array((int) $ts + self::REFRESH_TTL_ESTIMATE, 'estimated');
            }
        }
        return array(0, 'unknown');
    }

    /**
     * Earliest access-token expiry across a group (0 = unknown).
     *
     * @param array $group Group.
     * @return int
     */
    private static function group_access_expires( array $group ) {
        $min = 0;
        foreach ( $group['accounts'] as $account ) {
            $ts = self::access_expires( $account );
            if ( 0 === $ts ) {
                return 0;
            }
            $min = ( 0 === $min ? $ts : min( $min, $ts ) );
        }
        return $min;
    }

    /**
     * Whether a group is due for renewal.
     *
     * An unknown expiry counts as due: one renewal call establishes it, and
     * the alternative is waiting for a send to fail to find out.
     *
     * @param array    $group Group.
     * @param int|null $now   Clock.
     * @return bool
     */
    public static function needs_renewal( array $group, $now = null ) {
        $now = ( null === $now ? time() : (int) $now );
        $exp = self::group_access_expires( $group );
        return 0 === $exp || $exp <= $now + self::RENEW_WITHIN;
    }

    /**
     * Renew every group that needs it (or all, when forced).
     *
     * @param bool $force Renew even groups that are not yet due.
     * @return array[] One row per group: key, labels, outcome, message.
     */
    public static function renew_all( $force = false ) {
        $out = array();
        foreach ( self::groups() as $group ) {
            $labels = self::labels( $group );
            if ( '' === $group['refresh_token'] ) {
                $out[] = array(
                    'key'     => $group['key'],
                    'labels'  => $labels,
                    'outcome' => 'no_refresh_token',
                    'message' => 'No refresh token stored; this connection can only be renewed by reconnecting.',
                );
                continue;
            }
            if ( !$force && !self::needs_renewal( $group ) ) {
                $out[] = array(
                    'key'     => $group['key'],
                    'labels'  => $labels,
                    'outcome' => 'not_due',
                    'message' => '',
                );
                continue;
            }
            $result = self::renew_group( $group );
            $result['key'] = $group['key'];
            $result['labels'] = $labels;
            $out[] = $result;
        }
        return $out;
    }

    /**
     * Renew one group: one relay call, then write the result to every account
     * that shares the grant, then READ IT BACK.
     *
     * @param array $group Group.
     * @return array{outcome:string,message:string}
     */
    public static function renew_group( array $group ) {
        $lock = 'pkits_sp_li_renew_lock_' . $group['key'];
        // add_option is atomic at the database: only one worker can create
        // the row. A lock older than two minutes belongs to a dead worker.
        if ( !add_option(
            $lock,
            time(),
            '',
            'no'
        ) ) {
            $held = (int) get_option( $lock, 0 );
            if ( $held > time() - 2 * MINUTE_IN_SECONDS ) {
                return array(
                    'outcome' => 'locked',
                    'message' => 'Another request is renewing this connection right now.',
                );
            }
            update_option( $lock, time(), false );
        }
        $response = self::request_refresh( $group['refresh_token'], (string) ($group['auth_source'] ?? 'relay') );
        $now = time();
        if ( is_wp_error( $response ) ) {
            $kind = (string) $response->get_error_data();
            $kind = ( 'reconsent' === $kind ? 'reconsent' : 'transient' );
            foreach ( array_keys( $group['accounts'] ) as $storage_id ) {
                PKITS_SP_Accounts::update_fields( $storage_id, array(
                    'renew_error'      => $response->get_error_message(),
                    'renew_error_kind' => $kind,
                    'renew_failed_at'  => gmdate( 'Y-m-d H:i:s', $now ),
                ) );
            }
            delete_option( $lock );
            return array(
                'outcome' => 'failed_' . $kind,
                'message' => $response->get_error_message(),
            );
        }
        $fields = array(
            'access_token'     => $response['access_token'],
            'expires_at'       => gmdate( 'Y-m-d H:i:s', $now + (int) $response['expires_in'] ),
            'last_renewed_at'  => gmdate( 'Y-m-d H:i:s', $now ),
            'renew_error'      => null,
            'renew_error_kind' => null,
            'renew_failed_at'  => null,
        );
        if ( !empty( $response['refresh_token'] ) ) {
            $fields['refresh_token'] = $response['refresh_token'];
        }
        if ( !empty( $response['refresh_token_expires_in'] ) ) {
            $fields['refresh_expires_at'] = gmdate( 'Y-m-d H:i:s', $now + (int) $response['refresh_token_expires_in'] );
            $fields['refresh_expires_source'] = 'linkedin';
        }
        foreach ( array_keys( $group['accounts'] ) as $storage_id ) {
            PKITS_SP_Accounts::update_fields( $storage_id, $fields );
        }
        delete_option( $lock );
        // Verify the effect, not the attempt: read every account back and
        // confirm it now holds the new token and a future expiry.
        $missing = array();
        foreach ( array_keys( $group['accounts'] ) as $storage_id ) {
            $check = PKITS_SP_Accounts::get( $storage_id );
            if ( !$check || ($check['access_token'] ?? '') !== $response['access_token'] || self::access_expires( $check ) <= $now ) {
                $missing[] = $storage_id;
            }
        }
        if ( !empty( $missing ) ) {
            return array(
                'outcome' => 'failed_writeback',
                'message' => 'LinkedIn issued a new token but it did not persist for: ' . implode( ', ', $missing ),
            );
        }
        return array(
            'outcome' => 'renewed',
            'message' => 'Renewed until ' . $fields['expires_at'] . ' UTC.',
        );
    }

    /**
     * Send-time renewal for one account whose token has expired.
     *
     * Called by the LinkedIn connector just before it would otherwise fail a
     * send with "connection has expired". Returns the account re-read from
     * storage with its new token, or a WP_Error saying why renewal failed.
     *
     * @param array $account Account (decrypted) as handed to the connector.
     * @return array|WP_Error
     */
    public static function renew_for_account( array $account ) {
        $storage_id = sanitize_key( 'linkedin_' . ($account['account_id'] ?? '') );
        foreach ( self::groups() as $group ) {
            if ( !isset( $group['accounts'][$storage_id] ) ) {
                continue;
            }
            if ( '' === $group['refresh_token'] ) {
                return new WP_Error('li_no_refresh_token', 'No refresh token is stored for this LinkedIn connection.');
            }
            $result = self::renew_group( $group );
            if ( 'renewed' !== $result['outcome'] ) {
                return new WP_Error('li_renew_failed', $result['message']);
            }
            $fresh = PKITS_SP_Accounts::get( $storage_id );
            return ( is_array( $fresh ) ? $fresh : new WP_Error('li_renew_failed', 'Renewed account could not be re-read.') );
        }
        return new WP_Error('li_renew_failed', 'This LinkedIn account is not connected on this site.');
    }

    public static function request_refresh( $refresh_token, $auth_source = 'relay' ) {
        /**
         * A site using its OWN LinkedIn app must not ask the relay to refresh:
         * the relay does not hold that app's client secret and the exchange
         * would fail. Premium short-circuits this and talks to LinkedIn direct.
         * Returning null falls through to the relay, which is what every
         * pre-existing account does.
         */
        $handled = apply_filters(
            'pkits_sp_linkedin_refresh_exchange',
            null,
            (string) $refresh_token,
            (string) $auth_source
        );
        if ( null !== $handled ) {
            return $handled;
        }
        $relay = apply_filters( 'pkits_sp_linkedin_relay_url', self::DEFAULT_RELAY );
        $response = wp_remote_post( $relay, array(
            'timeout' => 20,
            'body'    => array(
                'action'        => 'refresh',
                'refresh_token' => (string) $refresh_token,
                'site'          => (string) wp_parse_url( home_url(), PHP_URL_HOST ),
            ),
        ) );
        if ( is_wp_error( $response ) ) {
            return new WP_Error('li_relay_unreachable', 'Could not reach the LinkedIn relay: ' . $response->get_error_message(), 'transient');
        }
        $code = (int) wp_remote_retrieve_response_code( $response );
        $data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
        if ( !is_array( $data ) ) {
            // A relay that predates the refresh action answers a POST it does
            // not recognise with a plain-text 400. That is "could not ask",
            // never "LinkedIn refused" - report it as such.
            return new WP_Error('li_relay_unsupported', sprintf( 'The LinkedIn relay did not return a renewal response (HTTP %d). It may not support token renewal yet.', $code ), 'transient');
        }
        if ( $code >= 200 && $code < 300 && !empty( $data['access_token'] ) && !empty( $data['expires_in'] ) ) {
            return array(
                'access_token'             => (string) $data['access_token'],
                'expires_in'               => (int) $data['expires_in'],
                'refresh_token'            => ( isset( $data['refresh_token'] ) ? (string) $data['refresh_token'] : '' ),
                'refresh_token_expires_in' => ( isset( $data['refresh_token_expires_in'] ) ? (int) $data['refresh_token_expires_in'] : 0 ),
            );
        }
        $error_code = ( isset( $data['error_code'] ) ? (string) $data['error_code'] : '' );
        $message = ( isset( $data['error'] ) ? (string) $data['error'] : sprintf( 'LinkedIn relay renewal failed (HTTP %d).', $code ) );
        $kind = ( in_array( $error_code, array('invalid_grant', 'refresh_token_expired', 'refresh_token_revoked'), true ) ? 'reconsent' : 'transient' );
        return new WP_Error('li_refresh_failed', $message, $kind);
    }

    /**
     * Account labels in a group, for messages.
     *
     * @param array $group Group.
     * @return string
     */
    public static function labels( array $group ) {
        $labels = array();
        foreach ( $group['accounts'] as $account ) {
            $labels[] = (string) ($account['label'] ?? $account['account_id'] ?? '?');
        }
        return implode( ', ', $labels );
    }

    /**
     * Problems worth telling a person about, one finding per grant.
     *
     * Severity 'error' = posting is failing or about to, and it re-alerts
     * daily while it lasts. 'warning' = action needed ahead of time; it alerts
     * once per threshold (30/14/3 days), because a warning repeated daily for
     * a month is how warnings stop being read.
     *
     * @param int|null $now Clock.
     * @return array[] Findings: key, severity, title, detail, signature.
     */
    public static function findings( $now = null ) {
        $now = ( null === $now ? time() : (int) $now );
        $out = array();
        // A renewal LinkedIn granted but that did not persist leaves the site
        // on the old token with nothing on the account record to show for it.
        $last = get_option( self::OPTION_LAST_RUN, array() );
        foreach ( (array) ($last['summary'] ?? array()) as $run ) {
            if ( 'failed_writeback' === ($run['outcome'] ?? '') ) {
                $out[] = array(
                    'key'       => 'li_writeback_' . ($run['key'] ?? ''),
                    'severity'  => 'error',
                    'title'     => 'A renewed LinkedIn token could not be saved',
                    'detail'    => sprintf( '%s: %s', (string) ($run['labels'] ?? ''), (string) ($run['message'] ?? '') ),
                    'signature' => 'li_writeback_' . ($run['key'] ?? ''),
                );
            }
        }
        foreach ( self::groups() as $group ) {
            if ( empty( $group['active'] ) ) {
                continue;
            }
            $labels = self::labels( $group );
            $first = reset( $group['accounts'] );
            $access = self::group_access_expires( $group );
            $kind = (string) ($first['renew_error_kind'] ?? '');
            $err = (string) ($first['renew_error'] ?? '');
            $expired = $access > 0 && $access <= $now;
            if ( '' === $group['refresh_token'] ) {
                if ( $access > 0 && $access <= $now + self::RENEW_WITHIN ) {
                    $out[] = array(
                        'key'       => 'li_norefresh_' . $group['key'],
                        'severity'  => ( $expired ? 'error' : 'warning' ),
                        'title'     => ( $expired ? 'LinkedIn connection has expired and cannot renew itself' : 'LinkedIn connection expires soon and cannot renew itself' ),
                        'detail'    => sprintf(
                            '%s: no refresh token is stored, so it must be reconnected on the Platforms screen. Access %s %s UTC.',
                            $labels,
                            ( $expired ? 'expired' : 'expires' ),
                            gmdate( 'Y-m-d H:i', $access )
                        ),
                        'signature' => 'li_norefresh_' . $group['key'] . (( $expired ? '_expired' : '' )),
                    );
                }
                continue;
            }
            if ( 'reconsent' === $kind ) {
                $out[] = array(
                    'key'       => 'li_reconsent_' . $group['key'],
                    'severity'  => 'error',
                    'title'     => 'LinkedIn needs re-authorising',
                    'detail'    => sprintf( '%s: LinkedIn refused to renew the connection (%s). Someone with admin rights on the LinkedIn page must reconnect it on the Platforms screen.', $labels, $err ),
                    'signature' => 'li_reconsent_' . $group['key'],
                );
                continue;
            }
            if ( $expired ) {
                $out[] = array(
                    'key'       => 'li_expired_' . $group['key'],
                    'severity'  => 'error',
                    'title'     => 'LinkedIn access has expired and renewal has not succeeded',
                    'detail'    => sprintf(
                        '%s: access expired %s UTC. %s',
                        $labels,
                        gmdate( 'Y-m-d H:i', $access ),
                        ( '' !== $err ? 'Last renewal attempt: ' . $err : 'Renewal has not run yet; it runs daily, or use Renew access now on the Platforms screen.' )
                    ),
                    'signature' => 'li_expired_' . $group['key'],
                );
                continue;
            }
            list( $refresh_ts, $source ) = self::refresh_expires( $first );
            if ( $refresh_ts > 0 ) {
                $days = (int) floor( ($refresh_ts - $now) / DAY_IN_SECONDS );
                if ( $refresh_ts <= $now ) {
                    $out[] = array(
                        'key'       => 'li_refresh_expired_' . $group['key'],
                        'severity'  => 'error',
                        'title'     => 'LinkedIn authorisation has run out',
                        'detail'    => sprintf(
                            '%s: the yearly LinkedIn authorisation ended %s UTC%s. Reconnect it on the Platforms screen.',
                            $labels,
                            gmdate( 'Y-m-d', $refresh_ts ),
                            ( 'estimated' === $source ? ' (estimated from the connection date)' : '' )
                        ),
                        'signature' => 'li_refresh_expired_' . $group['key'],
                    );
                    continue;
                }
                foreach ( array_reverse( self::WARN_DAYS ) as $threshold ) {
                    if ( $days < $threshold ) {
                        $out[] = array(
                            'key'       => 'li_refresh_soon_' . $group['key'],
                            'severity'  => 'warning',
                            'title'     => sprintf( 'LinkedIn authorisation ends within %d days', $threshold ),
                            'detail'    => sprintf(
                                '%s: the yearly LinkedIn authorisation ends %s UTC%s. Access renews automatically until then, but after it only a person can re-authorise: reconnect on the Platforms screen before that date.',
                                $labels,
                                gmdate( 'Y-m-d', $refresh_ts ),
                                ( 'estimated' === $source ? ' (estimated from the connection date; the first automatic renewal will confirm it)' : '' )
                            ),
                            'signature' => 'li_refresh_soon_' . $group['key'] . '_' . $threshold,
                        );
                        break;
                    }
                }
            }
        }
        return $out;
    }

    /**
     * Status block under the LinkedIn card on the Platforms screen.
     *
     * @return void
     */
    public static function render_status_block() {
        $groups = self::groups();
        if ( empty( $groups ) ) {
            return;
        }
        ?>
		<div class="pkits-sp-plat-notice" style="margin-top:12px;">
			<p style="margin:0 0 6px;"><strong><?php 
        esc_html_e( 'Automatic renewal', 'publisherkits-socialpromoter' );
        ?></strong></p>
			<ul style="margin:0 0 8px 18px;list-style:disc;">
				<?php 
        foreach ( $groups as $group ) {
            $first = reset( $group['accounts'] );
            $exp = self::group_access_expires( $group );
            list( $rts, $src ) = self::refresh_expires( $first );
            ?>
					<li>
						<?php 
            echo esc_html( self::labels( $group ) );
            ?>:
						<?php 
            if ( '' === $group['refresh_token'] ) {
                esc_html_e( 'cannot renew automatically (no refresh token) - reconnect before access expires.', 'publisherkits-socialpromoter' );
            } else {
                printf(
                    /* translators: 1: access expiry, 2: authorisation end date, 3: "(estimated)" or empty. */
                    esc_html__( 'access valid until %1$s UTC; renews automatically until %2$s %3$s.', 'publisherkits-socialpromoter' ),
                    esc_html( ( $exp ? gmdate( 'Y-m-d H:i', $exp ) : __( 'unknown', 'publisherkits-socialpromoter' ) ) ),
                    esc_html( ( $rts ? gmdate( 'Y-m-d', $rts ) : __( 'unknown', 'publisherkits-socialpromoter' ) ) ),
                    esc_html( ( 'estimated' === $src ? __( '(estimated)', 'publisherkits-socialpromoter' ) : '' ) )
                );
            }
            if ( !empty( $first['renew_error'] ) ) {
                echo ' <span style="color:#b32d2e;">' . esc_html( sprintf( 
                    /* translators: %s: error message. */
                    __( 'Last renewal failed: %s', 'publisherkits-socialpromoter' ),
                    $first['renew_error']
                 ) ) . '</span>';
            }
            ?>
					</li>
				<?php 
        }
        ?>
			</ul>
			<?php 
        $last = get_option( self::OPTION_LAST_RUN, array() );
        if ( !empty( $last['at'] ) ) {
            echo '<p style="margin:0 0 6px;font-size:12px;">' . esc_html( sprintf( 
                /* translators: %s: human-readable time difference. */
                __( 'Automatic renewal last checked %s ago.', 'publisherkits-socialpromoter' ),
                human_time_diff( (int) $last['at'], time() )
             ) ) . '</p>';
        } else {
            echo '<p style="margin:0 0 6px;font-size:12px;">' . esc_html__( 'Automatic renewal has not run yet on this site - it runs daily via scheduled tasks.', 'publisherkits-socialpromoter' ) . '</p>';
        }
        ?>
			<form method="post" action="<?php 
        echo esc_url( admin_url( 'admin-post.php' ) );
        ?>" style="display:inline;">
				<?php 
        wp_nonce_field( 'pkits_sp_linkedin_renew_now' );
        ?>
				<input type="hidden" name="action" value="pkits_sp_linkedin_renew_now" />
				<button type="submit" class="button button-small"><?php 
        esc_html_e( 'Renew access now', 'publisherkits-socialpromoter' );
        ?></button>
			</form>
		</div>
		<?php 
    }

    /**
     * Handle the "Renew access now" button.
     *
     * @return void
     */
    public static function handle_renew_now() {
        if ( !current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'Permission denied.', 'publisherkits-socialpromoter' ) );
        }
        check_admin_referer( 'pkits_sp_linkedin_renew_now' );
        $summary = self::renew_all( true );
        $ok = 0;
        $failed = array();
        foreach ( $summary as $row ) {
            if ( 'renewed' === $row['outcome'] ) {
                ++$ok;
            } elseif ( 'not_due' !== $row['outcome'] ) {
                $failed[] = $row['labels'] . ': ' . $row['message'];
            }
        }
        set_transient( 'pkits_sp_admin_notice', array(
            'type'    => ( empty( $failed ) ? 'success' : 'error' ),
            'message' => ( empty( $failed ) ? sprintf( 'LinkedIn access renewed for %d connection(s).', $ok ) : sprintf(
                'LinkedIn renewal: %d renewed, %d failed. %s',
                $ok,
                count( $failed ),
                implode( ' | ', $failed )
            ) ),
        ), 60 );
        wp_safe_redirect( admin_url( 'admin.php?page=publisherkits-socialpromoter-accounts#pkits-sp-plat-linkedin' ) );
        exit;
    }

}
