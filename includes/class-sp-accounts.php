<?php
/**
 * SocialPromoter Accounts
 *
 * Manages connected social media accounts. App credentials (App ID, App Secret)
 * and OAuth tokens are stored encrypted in wp_options.
 *
 * @package PublisherKits_SocialPromoter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class PKITS_SP_Accounts
 */
class PKITS_SP_Accounts {

	/**
	 * wp_options key for connected accounts.
	 *
	 * @var string
	 */
	const ACCOUNTS_KEY = 'pkits_sp_accounts';

	/**
	 * wp_options key for app credentials.
	 *
	 * @var string
	 */
	const CREDS_KEY = 'pkits_sp_app_credentials';

	/**
	 * Valid platforms.
	 *
	 * DO NOT read this to decide whether a platform is valid - call
	 * PKITS_SP_Platform_Registry::get_slugs() instead. A const cannot see the
	 * registry, so this list went stale the moment Pinterest was added: the
	 * credential-save handler validated against it and rejected the Pinterest
	 * form before its own case could run, with nothing in the log to say why.
	 * Kept only so an older caller does not fatal, and kept in step by hand.
	 *
	 * @deprecated Use PKITS_SP_Platform_Registry::get_slugs().
	 * @var string[]
	 */
	const PLATFORMS = array( 'x', 'facebook', 'linkedin', 'bluesky', 'pinterest' );

	/**
	 * Get all connected accounts.
	 *
	 * @return array
	 */
	public static function get_all() {
		$raw = get_option( self::ACCOUNTS_KEY, array() );
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$accounts = array();
		foreach ( $raw as $id => $account ) {
			$accounts[ $id ] = self::decrypt_account( $account );
		}
		return $accounts;
	}

	/**
	 * Get connected accounts for a specific platform.
	 *
	 * @param string $platform One of: x, facebook, linkedin.
	 * @return array
	 */
	public static function get_by_platform( $platform ) {
		$all = self::get_all();
		return array_filter(
			$all,
			function ( $account ) use ( $platform ) {
				return isset( $account['platform'] ) && $account['platform'] === $platform;
			}
		);
	}

	/**
	 * Whether an account is active for posting.
	 *
	 * Defaults to true when the flag is absent, so accounts connected before
	 * this feature existed remain available.
	 *
	 * @param array $account Account data.
	 * @return bool
	 */
	public static function is_active( array $account ) {
		// A disconnected account is never active, whatever its flag says.
		if ( ! empty( $account['disconnected'] ) ) {
			return false;
		}
		return ! isset( $account['active'] ) || ! empty( $account['active'] );
	}

	/**
	 * Whether an account has been disconnected but kept on the list.
	 *
	 * Disconnect used to unset() the record outright, so the row vanished and
	 * an individual page could not be restored - the only route back was
	 * reconnecting the whole platform. Reported 2026-10-07.
	 *
	 * @param array $account Account data.
	 * @return bool
	 */
	public static function is_disconnected( array $account ) {
		return ! empty( $account['disconnected'] );
	}

	/**
	 * Accounts for a platform that are still connected.
	 *
	 * Distinct from get_by_platform(), which also returns disconnected rows so
	 * the Platforms table can show them greyed out with a Reconnect button.
	 *
	 * @param string $platform Platform slug.
	 * @return array
	 */
	public static function get_connected_by_platform( $platform ) {
		return array_filter(
			self::get_by_platform( $platform ),
			function ( $account ) {
				return ! self::is_disconnected( $account );
			}
		);
	}

	/**
	 * The site name as plain text.
	 *
	 * WordPress keeps the stored blogname HTML-escaped, so get_bloginfo( 'name' )
	 * returns it escaped too: "Pay & Benefits Professional" comes back as
	 * "Pay &amp; Benefits Professional". Measured on payandbenefits.pro,
	 * 17 Nov 2026: that made matches_host_site() fail (the entity normalised
	 * to "payamp..."), so the brand's own Facebook Page was stored inactive
	 * and nothing auto-posted. The same raw value reached {site_name} in post
	 * text. Use this anywhere the name leaves WordPress or is compared.
	 *
	 * @return string
	 */
	public static function site_name() {
		return html_entity_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/**
	 * Whether a connected account belongs to the site it is connected on.
	 *
	 * Strict: the account label must normalise to exactly this site's name,
	 * its domain label, or its full host. Deliberately not fuzzy - a loose
	 * match here silently arms the wrong brand, and failing to match is the
	 * safe outcome because it leaves the account off.
	 *
	 * @param array $account Account data.
	 * @return bool
	 */
	public static function matches_host_site( array $account ) {
		$label = isset( $account['label'] ) ? html_entity_decode( (string) $account['label'], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : '';
		// Strip the trailing type marker the connectors append, e.g. "(Company)".
		$label = preg_replace( '/\s*\((?:company|page|profile|personal)\)\s*$/i', '', $label );

		$normalise = static function ( $value ) {
			return strtolower( preg_replace( '/[^A-Za-z0-9]/', '', (string) $value ) );
		};

		$target = $normalise( $label );
		if ( '' === $target ) {
			return false;
		}

		$candidates = array( $normalise( self::site_name() ) );

		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		if ( $host ) {
			$host         = preg_replace( '/^www\./i', '', $host );
			$labels       = explode( '.', $host );
			$candidates[] = $normalise( $labels[0] );
			$candidates[] = $normalise( $host );
		}

		return in_array( $target, array_filter( $candidates ), true );
	}

	/**
	 * Get all accounts that are active for posting.
	 *
	 * @return array
	 */
	public static function get_active() {
		return array_filter( self::get_all(), array( __CLASS__, 'is_active' ) );
	}

	/**
	 * Get active accounts for a specific platform.
	 *
	 * @param string $platform One of: x, facebook, linkedin.
	 * @return array
	 */
	public static function get_active_by_platform( $platform ) {
		return array_filter(
			self::get_by_platform( $platform ),
			array( __CLASS__, 'is_active' )
		);
	}

	/**
	 * Set the active-for-posting flag on a stored account.
	 *
	 * @param string $storage_id Storage key (platform_accountid).
	 * @param bool   $active     Whether the account should be active.
	 * @return bool True if the account exists and was updated.
	 */
	public static function set_active( $storage_id, $active ) {
		$raw = get_option( self::ACCOUNTS_KEY, array() );
		if ( ! is_array( $raw ) || ! isset( $raw[ $storage_id ] ) ) {
			return false;
		}
		// Stored record keeps token fields encrypted; only flip the plain flag.
		$raw[ $storage_id ]['active'] = $active ? 1 : 0;
		update_option( self::ACCOUNTS_KEY, $raw, false );
		return true;
	}

	/**
	 * Get a single account by ID.
	 *
	 * @param string $account_id Account identifier.
	 * @return array|null
	 */
	public static function get( $account_id ) {
		$all = self::get_all();
		return isset( $all[ $account_id ] ) ? $all[ $account_id ] : null;
	}

	/**
	 * Save a connected account.
	 *
	 * @param array $account Account data. Must include 'platform' and 'account_id'.
	 * @return bool
	 */
	public static function save( array $account ) {
		if ( empty( $account['platform'] ) || empty( $account['account_id'] ) ) {
			return false;
		}

		$raw = get_option( self::ACCOUNTS_KEY, array() );
		if ( ! is_array( $raw ) ) {
			$raw = array();
		}

		$id        = sanitize_key( $account['platform'] . '_' . $account['account_id'] );
		$existing  = isset( $raw[ $id ] ) && is_array( $raw[ $id ] ) ? $raw[ $id ] : null;
		$encrypted = self::encrypt_account( $account );

		if ( null !== $existing ) {
			// Reconnect. save() replaces the whole record, so without this a
			// reconnect silently re-armed every page the owner had unticked.
			if ( array_key_exists( 'active', $existing ) ) {
				$encrypted['active'] = $existing['active'];
			}
		} elseif ( isset( $account['active'] ) ) {
			// A connector that returns exactly ONE account - the one the operator
			// deliberately authorised - can say so outright. The host-site rule
			// below exists for platforms that hand back every page a user
			// administers, and applying it to a single-account platform produced
			// an account switched off that no control on the page could switch on.
			$encrypted['active'] = empty( $account['active'] ) ? 0 : 1;
		} else {
			// New account: OFF unless it is this site's own page. Connecting
			// LinkedIn returns every company page the user administers - 13 on
			// one estate site - and defaulting them all on arms unrelated
			// brands from a single click.
			//
			// NOTE the asymmetry with is_active(), which still treats an ABSENT
			// flag as on. Accounts connected before this existed have no flag,
			// and flipping that fallback would switch off posting on every
			// installed site at once. New accounts get an explicit 0 instead.
			$encrypted['active'] = self::matches_host_site( $account ) ? 1 : 0;
		}

		// Saving an account always means it is connected again.
		unset( $encrypted['disconnected'] );

		$raw[ $id ] = $encrypted;

		update_option( self::ACCOUNTS_KEY, $raw, false );
		return true;
	}

	/**
	 * Merge fields into one stored account without replacing the record.
	 *
	 * save() replaces the whole record, which is right for a reconnect and
	 * wrong for a token renewal: renewal must keep the posting flag, the
	 * disconnected marker and everything else the owner set. Sensitive
	 * fields in $fields are encrypted exactly as save() encrypts them; a
	 * field given as null is removed.
	 *
	 * @param string $storage_id Storage key (platform_accountid).
	 * @param array  $fields     Fields to set (null value = remove).
	 * @return bool True if the account exists and the option was written.
	 */
	public static function update_fields( $storage_id, array $fields ) {
		$raw = get_option( self::ACCOUNTS_KEY, array() );
		if ( ! is_array( $raw ) || ! isset( $raw[ $storage_id ] ) || ! is_array( $raw[ $storage_id ] ) ) {
			return false;
		}
		$set    = array_filter(
			$fields,
			static function ( $v ) {
				return null !== $v;
			}
		);
		$remove = array_keys( array_diff_key( $fields, $set ) );

		$record = array_merge( $raw[ $storage_id ], self::encrypt_account( $set ) );
		foreach ( $remove as $key ) {
			unset( $record[ $key ] );
		}
		$raw[ $storage_id ] = $record;
		update_option( self::ACCOUNTS_KEY, $raw, false );
		return true;
	}

	/**
	 * Delete a connected account.
	 *
	 * @param string $storage_id The storage key (platform_accountid).
	 * @return bool
	 */
	public static function delete( $storage_id ) {
		$raw = get_option( self::ACCOUNTS_KEY, array() );
		if ( ! is_array( $raw ) || ! isset( $raw[ $storage_id ] ) ) {
			return false;
		}
		// Soft disconnect: keep the row so the table can offer Reconnect. The
		// posting flag is left untouched on purpose, so reconnecting restores
		// the selection the owner had rather than re-defaulting it.
		$raw[ $storage_id ]['disconnected'] = time();
		update_option( self::ACCOUNTS_KEY, $raw, false );
		return true;
	}

	/**
	 * Clear the disconnected marker, restoring the previous posting selection.
	 *
	 * @param string $storage_id The storage key (platform_accountid).
	 * @return bool True if the account exists and was reconnected.
	 */
	public static function reconnect( $storage_id ) {
		$raw = get_option( self::ACCOUNTS_KEY, array() );
		if ( ! is_array( $raw ) || ! isset( $raw[ $storage_id ] ) ) {
			return false;
		}
		unset( $raw[ $storage_id ]['disconnected'] );
		update_option( self::ACCOUNTS_KEY, $raw, false );
		return true;
	}

	/**
	 * Remove an account record outright.
	 *
	 * The hard delete that delete() used to be. Nothing in the UI calls this
	 * yet; it exists so a genuine purge is still possible.
	 *
	 * @param string $storage_id The storage key (platform_accountid).
	 * @return bool
	 */
	public static function purge( $storage_id ) {
		$raw = get_option( self::ACCOUNTS_KEY, array() );
		if ( ! is_array( $raw ) || ! isset( $raw[ $storage_id ] ) ) {
			return false;
		}
		unset( $raw[ $storage_id ] );
		update_option( self::ACCOUNTS_KEY, $raw, false );
		return true;
	}

	/**
	 * Get app credentials for a platform.
	 *
	 * @param string $platform Platform slug.
	 * @return array Associative array of credentials (decrypted).
	 */
	public static function get_app_credentials( $platform ) {
		$all = get_option( self::CREDS_KEY, array() );
		if ( ! isset( $all[ $platform ] ) || ! is_array( $all[ $platform ] ) ) {
			return array();
		}
		$creds = $all[ $platform ];
		foreach ( $creds as $key => $value ) {
			$creds[ $key ] = PKITS_SP_Crypto::decrypt( $value );
		}
		return $creds;
	}

	/**
	 * Save app credentials for a platform.
	 *
	 * @param string $platform Platform slug.
	 * @param array  $creds    Credential key => value pairs.
	 * @return void
	 */
	public static function save_app_credentials( $platform, array $creds ) {
		$all = get_option( self::CREDS_KEY, array() );
		if ( ! is_array( $all ) ) {
			$all = array();
		}
		$encrypted = array();
		foreach ( $creds as $key => $value ) {
			$encrypted[ sanitize_key( $key ) ] = PKITS_SP_Crypto::encrypt( sanitize_text_field( $value ) );
		}
		$all[ sanitize_key( $platform ) ] = $encrypted;
		update_option( self::CREDS_KEY, $all, false );
	}

	/**
	 * Check whether app credentials are configured for a platform.
	 *
	 * @param string $platform Platform slug.
	 * @return bool
	 */
	public static function has_app_credentials( $platform ) {
		$creds = self::get_app_credentials( $platform );
		return ! empty( $creds );
	}

	/**
	 * Encrypt sensitive fields in an account array.
	 *
	 * @param array $account Raw account data.
	 * @return array Account with sensitive fields encrypted.
	 */
	private static function encrypt_account( array $account ) {
		$sensitive = array(
			'access_token',
			'access_token_secret',
			'refresh_token',
			'consumer_key',
			'consumer_secret',
			'app_secret',
			'app_password',
		);
		foreach ( $sensitive as $field ) {
			if ( isset( $account[ $field ] ) ) {
				$account[ $field ] = PKITS_SP_Crypto::encrypt( $account[ $field ] );
			}
		}
		return $account;
	}

	/**
	 * Decrypt sensitive fields in a stored account array.
	 *
	 * @param array $account Stored account data.
	 * @return array Account with sensitive fields decrypted.
	 */
	private static function decrypt_account( array $account ) {
		$sensitive = array(
			'access_token',
			'access_token_secret',
			'refresh_token',
			'consumer_key',
			'consumer_secret',
			'app_secret',
			'app_password',
		);
		foreach ( $sensitive as $field ) {
			if ( isset( $account[ $field ] ) ) {
				$account[ $field ] = PKITS_SP_Crypto::decrypt( $account[ $field ] );
			}
		}
		return $account;
	}
}
