<?php
/**
 * Minimal pure-PHP IMAP client (PK Core 0.9.29, moved from NewsDesk so every desk shares one copy).
 *
 * Why not PHP's imap extension: it was removed from PHP's core bundle in
 * PHP 8.4, is missing on many hosts already, and cannot be installed by the
 * site owner. This client needs only stream sockets and OpenSSL, which every
 * host that can talk HTTPS already has.
 *
 * Deliberately small and READ-ONLY. It speaks the handful of IMAP4rev1
 * commands intake needs - CAPABILITY, STARTTLS, LOGIN, EXAMINE, UID SEARCH,
 * UID FETCH (always BODY.PEEK, so the \Seen flag is never set), LOGOUT - and
 * nothing that could change a mailbox: no SELECT, STORE, EXPUNGE, COPY,
 * MOVE or DELETE exists in this class, so no plugin using it can delete or alter
 * mail even by mistake.
 *
 * Transport is always encrypted (implicit TLS on 993, or STARTTLS on 143)
 * with certificate verification against WordPress's CA bundle. The password
 * is only ever written to the socket; it never appears in an error, a log
 * line or a return value.
 *
 * @package PublisherKits\Core
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'PKCORE_IMAP_Client' ) ) {

	/**
	 * Class PKCORE_IMAP_Client
	 */
	class PKCORE_IMAP_Client {

		/**
		 * Prefix of every WP_Error code this client returns. A plugin that
		 * extends the client (NewsDesk's PKND_IMAP_Client) sets its own, so its
		 * existing error checks keep working.
		 *
		 * @var string
		 */
		protected static $code_prefix = 'pkcore_imap';

		/**
		 * Largest single server response accepted, in bytes. Bounds memory on
		 * shared hosting; body parts are fetched with partial ranges well below it.
		 */
		const MAX_RESPONSE = 20971520;

		/**
		 * Socket stream.
		 *
		 * @var resource|null
		 */
		private $stream = null;

		/**
		 * Command tag counter.
		 *
		 * @var int
		 */
		private $tag = 0;

		/**
		 * Server capabilities (upper case).
		 *
		 * @var string[]
		 */
		private $capabilities = array();

		/**
		 * Host connected to (for messages).
		 *
		 * @var string
		 */
		private $host = '';

		/**
		 * Whether this PHP can use the client at all.
		 *
		 * @return true|WP_Error
		 */
		public static function supported() {
			if ( ! function_exists( 'stream_socket_client' ) ) {
				return new WP_Error( static::$code_prefix . '_no_sockets', __( 'This server\'s PHP cannot open network connections (stream_socket_client is disabled), so this plugin cannot read a mailbox here. Ask your host to allow it.', 'publisherkits-socialpromoter' ) );
			}
			if ( ! extension_loaded( 'openssl' ) ) {
				return new WP_Error( static::$code_prefix . '_no_openssl', __( 'This server\'s PHP has no OpenSSL extension, so this plugin cannot open a secure connection to a mailbox. Ask your host to enable OpenSSL.', 'publisherkits-socialpromoter' ) );
			}
			return true;
		}

		/**
		 * Open an encrypted connection and read the greeting.
		 *
		 * @param string $host     Mail server host name.
		 * @param int    $port     Port.
		 * @param string $security 'ssl' (implicit TLS) or 'starttls'.
		 * @param int    $timeout  Seconds.
		 * @return true|WP_Error
		 */
		public function connect( $host, $port, $security, $timeout = 20 ) {
			$supported = self::supported();
			if ( is_wp_error( $supported ) ) {
				return $supported;
			}

			$this->host = (string) $host;
			$ssl        = array(
				'verify_peer'       => true,
				'verify_peer_name'  => true,
				'allow_self_signed' => false,
				'peer_name'         => $this->host,
				'SNI_enabled'       => true,
			);
			$bundle     = ABSPATH . WPINC . '/certificates/ca-bundle.crt';
			if ( file_exists( $bundle ) ) {
				$ssl['cafile'] = $bundle;
			}

			/**
			 * Filter the SSL stream-context options for the mailbox connection.
			 * Certificate verification is on by default and should stay on.
			 *
			 * @param array  $ssl  Options for the 'ssl' stream context.
			 * @param string $host Mail server host.
			 */
			$ssl     = (array) apply_filters( static::$code_prefix . '_ssl_context', $ssl, $this->host );
			$context = stream_context_create( array( 'ssl' => $ssl ) );
			$remote  = ( 'ssl' === $security ? 'ssl://' : 'tcp://' ) . $this->host . ':' . (int) $port;

			$warnings = array();
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- capturing the socket's TLS/DNS warnings to explain failures; restored immediately.
			set_error_handler(
				static function ( $errno, $errstr ) use ( &$warnings ) {
					$warnings[] = (string) $errstr;
					return true;
				}
			);
			$errno  = 0;
			$errstr = '';
			$stream = stream_socket_client( $remote, $errno, $errstr, (int) $timeout, STREAM_CLIENT_CONNECT, $context );
			restore_error_handler();

			if ( ! $stream ) {
				return self::explain_connect_failure( $this->host, (int) $port, $errstr, $warnings );
			}

			$this->stream = $stream;
			stream_set_timeout( $this->stream, (int) $timeout );

			$greeting = $this->read_raw();
			if ( is_wp_error( $greeting ) ) {
				$this->close();
				return $greeting;
			}
			if ( 0 !== strpos( $greeting, '* OK' ) && 0 !== strpos( $greeting, '* PREAUTH' ) ) {
				$this->close();
				return new WP_Error( static::$code_prefix . '_greeting', __( 'The server answered, but not as an IMAP mail server. Check the server name and port (IMAP is normally 993 with SSL/TLS, or 143 with STARTTLS).', 'publisherkits-socialpromoter' ) );
			}

			$caps = $this->capability();
			if ( is_wp_error( $caps ) ) {
				$this->close();
				return $caps;
			}

			if ( 'starttls' === $security ) {
				if ( ! in_array( 'STARTTLS', $this->capabilities, true ) ) {
					$this->close();
					return new WP_Error( static::$code_prefix . '_no_starttls', __( 'This mail server does not offer STARTTLS on this port. Use SSL/TLS on port 993 instead - this plugin never sends a password over an unencrypted connection.', 'publisherkits-socialpromoter' ) );
				}
				$result = $this->command( 'STARTTLS' );
				if ( is_wp_error( $result ) || 'OK' !== $result['status'] ) {
					$this->close();
					return new WP_Error( static::$code_prefix . '_starttls_failed', __( 'The mail server refused to start an encrypted session (STARTTLS). Try SSL/TLS on port 993.', 'publisherkits-socialpromoter' ) );
				}
				$method = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
				if ( defined( 'STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT' ) ) {
					$method |= STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
				}
				$warnings = array();
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- capturing TLS handshake warnings to explain failures; restored immediately.
				set_error_handler(
					static function ( $errno, $errstr ) use ( &$warnings ) {
						$warnings[] = (string) $errstr;
						return true;
					}
				);
				$crypto = stream_socket_enable_crypto( $this->stream, true, $method );
				restore_error_handler();
				if ( true !== $crypto ) {
					$this->close();
					return self::explain_connect_failure( $this->host, (int) $port, '', $warnings );
				}
				// Capabilities must be re-read after TLS starts (RFC 3501 6.2.1).
				$caps = $this->capability();
				if ( is_wp_error( $caps ) ) {
					$this->close();
					return $caps;
				}
			}

			return true;
		}

		/**
		 * Log in with username and password.
		 *
		 * @param string $username Username (usually the full address).
		 * @param string $password Password (never echoed anywhere).
		 * @return true|WP_Error
		 */
		public function login( $username, $password ) {
			if ( in_array( 'LOGINDISABLED', $this->capabilities, true ) ) {
				return new WP_Error( static::$code_prefix . '_login_disabled', __( 'The mail server does not allow password login on this connection. Check the security setting (SSL/TLS or STARTTLS).', 'publisherkits-socialpromoter' ) );
			}

			$result = $this->command( array( 'LOGIN ', self::astring( $username ), ' ', self::astring( $password ) ) );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			if ( 'OK' !== $result['status'] ) {
				return new WP_Error( static::$code_prefix . '_auth', __( 'The mail server refused the username or password. Check both (the username is usually the full email address). Google Workspace mailboxes need an app password. Microsoft 365 mailboxes cannot log in with a password at all - forward the mail to a mailbox on your web host instead.', 'publisherkits-socialpromoter' ) );
			}
			// Servers may send new capabilities after login.
			$this->capability();
			return true;
		}

		/**
		 * Open a folder READ-ONLY (EXAMINE, never SELECT).
		 *
		 * @param string $folder Folder name, e.g. INBOX.
		 * @return array{exists:int, uidvalidity:int, uidnext:int}|WP_Error
		 */
		public function examine( $folder ) {
			$result = $this->command( array( 'EXAMINE ', self::astring( self::encode_folder( $folder ) ) ) );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			if ( 'OK' !== $result['status'] ) {
				return new WP_Error(
					static::$code_prefix . '_folder',
					sprintf(
						/* translators: %s: folder name. */
						__( 'The folder "%s" does not exist in this mailbox. INBOX is the usual choice.', 'publisherkits-socialpromoter' ),
						$folder
					)
				);
			}

			$info = array(
				'exists'      => 0,
				'uidvalidity' => 0,
				'uidnext'     => 0,
			);
			foreach ( $result['untagged'] as $tokens ) {
				if ( ! isset( $tokens[0], $tokens[1] ) || ! is_string( $tokens[0] ) || ! is_string( $tokens[1] ) ) {
					continue;
				}
				if ( 'EXISTS' === strtoupper( $tokens[1] ) ) {
					$info['exists'] = (int) $tokens[0];
				}
				// Response codes arrive as one bracketed atom: [UIDVALIDITY 3857529045].
				if ( 'OK' === strtoupper( $tokens[0] ) && preg_match( '/^\[(UIDVALIDITY|UIDNEXT)\s+(\d+)\]$/i', $tokens[1], $code ) ) {
					$info[ strtolower( $code[1] ) ] = (int) $code[2];
				}
			}
			return $info;
		}

		/**
		 * UIDs strictly above a cursor, ascending, optionally only mail the
		 * server received on or after a date. The date test is the server's
		 * (IMAP SEARCH SINCE: arrival date, whole days), so older mail is never
		 * opened at all.
		 *
		 * @param int    $after_uid Last UID already taken (0 for none).
		 * @param string $since     Y-m-d start date, or '' for none.
		 * @return int[]|WP_Error
		 */
		public function uids_after( $after_uid, $since = '' ) {
			$after_uid = max( 0, (int) $after_uid );
			$criteria  = 'UID ' . ( $after_uid + 1 ) . ':*';
			$date      = self::search_date( $since );
			if ( '' !== $date ) {
				$criteria .= ' SINCE ' . $date;
			}
			$result = $this->command( 'UID SEARCH ' . $criteria );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			if ( 'OK' !== $result['status'] ) {
				return new WP_Error( static::$code_prefix . '_search', __( 'The mail server could not list new messages.', 'publisherkits-socialpromoter' ) );
			}

			$uids = array();
			foreach ( $result['untagged'] as $tokens ) {
				if ( isset( $tokens[0] ) && 'SEARCH' === strtoupper( (string) $tokens[0] ) ) {
					foreach ( array_slice( $tokens, 1 ) as $uid ) {
						// "n:*" always matches the highest UID, even when it is
						// below n (RFC 3501 6.4.8) - drop anything not above the cursor.
						if ( is_string( $uid ) && ctype_digit( $uid ) && (int) $uid > $after_uid ) {
							$uids[] = (int) $uid;
						}
					}
				}
			}
			sort( $uids );
			return array_values( array_unique( $uids ) );
		}

		/**
		 * A Y-m-d date in IMAP search form (1-Sep-2026); '' when not a date.
		 * Month names are always English, as IMAP requires.
		 *
		 * @param string $ymd Y-m-d.
		 * @return string
		 */
		public static function search_date( $ymd ) {
			if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', (string) $ymd, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
				return '';
			}
			$months = array( 'Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec' );
			return (int) $m[3] . '-' . $months[ (int) $m[2] - 1 ] . '-' . $m[1];
		}

		/**
		 * Headers, structure, size and arrival date of one message. Never sets
		 * the \Seen flag (BODY.PEEK).
		 *
		 * @param int $uid Message UID.
		 * @return array{uid:int, size:int, internaldate:string, header:string, structure:array}|WP_Error
		 */
		public function fetch_overview( $uid ) {
			$result = $this->command( 'UID FETCH ' . (int) $uid . ' (UID RFC822.SIZE INTERNALDATE BODYSTRUCTURE BODY.PEEK[HEADER])' );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			$data = self::fetch_items( $result['untagged'], (int) $uid );
			if ( 'OK' !== $result['status'] || ! $data ) {
				return new WP_Error( static::$code_prefix . '_fetch', __( 'The mail server could not return a message.', 'publisherkits-socialpromoter' ) );
			}
			return array(
				'uid'          => (int) $uid,
				'size'         => isset( $data['RFC822.SIZE'] ) ? (int) $data['RFC822.SIZE'] : 0,
				'internaldate' => isset( $data['INTERNALDATE'] ) ? (string) $data['INTERNALDATE'] : '',
				'header'       => isset( $data['BODY[HEADER]'] ) ? (string) $data['BODY[HEADER]'] : '',
				'structure'    => isset( $data['BODYSTRUCTURE'] ) && is_array( $data['BODYSTRUCTURE'] ) ? $data['BODYSTRUCTURE'] : array(),
			);
		}

		/**
		 * Raw (still transfer-encoded) bytes of body sections, each capped.
		 * Never sets the \Seen flag (BODY.PEEK).
		 *
		 * @param int                $uid      Message UID.
		 * @param array<string, int> $sections Section => max bytes, e.g. [ '1.2' => 524288 ].
		 * @return array<string, string>|WP_Error Section => bytes.
		 */
		public function fetch_sections( $uid, $sections ) {
			if ( ! $sections ) {
				return array();
			}
			$parts = array();
			foreach ( $sections as $section => $max ) {
				if ( ! preg_match( '/^\d+(\.\d+)*$/', (string) $section ) ) {
					continue;
				}
				$parts[] = 'BODY.PEEK[' . $section . ']<0.' . max( 1, (int) $max ) . '>';
			}
			if ( ! $parts ) {
				return array();
			}

			$result = $this->command( 'UID FETCH ' . (int) $uid . ' (' . implode( ' ', $parts ) . ')' );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			$data = self::fetch_items( $result['untagged'], (int) $uid );

			$out = array();
			foreach ( array_keys( $sections ) as $section ) {
				$key             = 'BODY[' . $section . ']';
				$out[ $section ] = isset( $data[ $key ] ) && is_string( $data[ $key ] ) ? $data[ $key ] : '';
			}
			return $out;
		}

		/**
		 * Log out and close. Safe to call more than once.
		 */
		public function logout() {
			if ( $this->stream ) {
				$this->command( 'LOGOUT' );
			}
			$this->close();
		}

		/**
		 * ----- Protocol plumbing -----
		 */

		/**
		 * Refresh the capability list.
		 *
		 * @return true|WP_Error
		 */
		private function capability() {
			$result = $this->command( 'CAPABILITY' );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			foreach ( $result['untagged'] as $tokens ) {
				if ( isset( $tokens[0] ) && 'CAPABILITY' === strtoupper( (string) $tokens[0] ) ) {
					$this->capabilities = array_map( 'strtoupper', array_map( 'strval', array_slice( $tokens, 1 ) ) );
				}
			}
			return true;
		}

		/**
		 * Send a command and collect its response.
		 *
		 * @param string|array $parts Command text, or pieces where an array piece
		 *                            [ 'literal' => bytes ] is sent as an IMAP literal.
		 * @return array{status:string, text:string, untagged:array}|WP_Error
		 */
		private function command( $parts ) {
			if ( ! $this->stream ) {
				return new WP_Error( static::$code_prefix . '_closed', __( 'The mailbox connection is closed.', 'publisherkits-socialpromoter' ) );
			}

			++$this->tag;
			$tag   = 'P' . $this->tag;
			$parts = is_array( $parts ) ? $parts : array( $parts );

			$buffer = $tag . ' ';
			foreach ( $parts as $part ) {
				if ( is_array( $part ) && isset( $part['literal'] ) ) {
					$bytes = (string) $part['literal'];
					$sent  = $this->write( $buffer . '{' . strlen( $bytes ) . "}\r\n" );
					if ( is_wp_error( $sent ) ) {
						return $sent;
					}
					$buffer = '';
					$cont   = $this->read_raw();
					if ( is_wp_error( $cont ) ) {
						return $cont;
					}
					if ( 0 !== strpos( $cont, '+' ) ) {
						return self::tagged_result( $cont, $tag, array() );
					}
					$buffer = $bytes;
					continue;
				}
				$buffer .= (string) $part;
			}
			$sent = $this->write( $buffer . "\r\n" );
			if ( is_wp_error( $sent ) ) {
				return $sent;
			}

			$untagged = array();
			while ( true ) {
				$raw = $this->read_raw();
				if ( is_wp_error( $raw ) ) {
					return $raw;
				}
				if ( 0 === strpos( $raw, $tag . ' ' ) ) {
					return self::tagged_result( $raw, $tag, $untagged );
				}
				if ( 0 === strpos( $raw, '* ' ) ) {
					$pos    = 2;
					$tokens = self::parse_tokens( $raw, $pos );
					if ( isset( $tokens[0] ) && 'BYE' === strtoupper( (string) $tokens[0] ) && 'LOGOUT' !== $parts[0] ) {
						$this->close();
						return new WP_Error( static::$code_prefix . '_bye', __( 'The mail server closed the connection.', 'publisherkits-socialpromoter' ) );
					}
					$untagged[] = $tokens;
				}
				// Continuation requests outside a literal are ignored.
			}
		}

		/**
		 * Build the command result from the tagged completion line.
		 *
		 * @param string $raw      Completion line.
		 * @param string $tag      Command tag.
		 * @param array  $untagged Untagged responses collected.
		 * @return array
		 */
		private static function tagged_result( $raw, $tag, $untagged ) {
			$rest   = trim( substr( $raw, strlen( $tag ) + 1 ) );
			$space  = strpos( $rest, ' ' );
			$status = strtoupper( false === $space ? $rest : substr( $rest, 0, $space ) );
			return array(
				'status'   => $status,
				'text'     => false === $space ? '' : substr( $rest, $space + 1 ),
				'untagged' => $untagged,
			);
		}

		/**
		 * Write to the socket.
		 *
		 * @param string $data Bytes.
		 * @return true|WP_Error
		 */
		private function write( $data ) {
			$length = strlen( $data );
			$done   = 0;
			while ( $done < $length ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- writing to a network socket, not the filesystem.
				$written = fwrite( $this->stream, substr( $data, $done ) );
				if ( false === $written || 0 === $written ) {
					$this->close();
					return new WP_Error( static::$code_prefix . '_write', __( 'Lost the connection to the mail server.', 'publisherkits-socialpromoter' ) );
				}
				$done += $written;
			}
			return true;
		}

		/**
		 * Read one complete response: a line plus any literals it announces
		 * ({n} at line end is followed by exactly n bytes, then the line goes on).
		 *
		 * @return string|WP_Error
		 */
		private function read_raw() {
			$raw = '';
			while ( true ) {
				$line = $this->read_line();
				if ( is_wp_error( $line ) ) {
					return $line;
				}
				$raw .= $line;
				if ( strlen( $raw ) > self::MAX_RESPONSE ) {
					$this->close();
					return new WP_Error( static::$code_prefix . '_too_large', __( 'The mail server sent a response too large to process safely.', 'publisherkits-socialpromoter' ) );
				}
				if ( ! preg_match( '/\{(\d+)\}\r\n$/', $line, $match ) ) {
					return $raw;
				}
				$want = (int) $match[1];
				if ( $want + strlen( $raw ) > self::MAX_RESPONSE ) {
					$this->close();
					return new WP_Error( static::$code_prefix . '_too_large', __( 'The mail server sent a response too large to process safely.', 'publisherkits-socialpromoter' ) );
				}
				while ( $want > 0 ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- reading from a network socket, not the filesystem.
					$chunk = fread( $this->stream, min( 65536, $want ) );
					if ( false === $chunk || '' === $chunk ) {
						return $this->read_failure();
					}
					$raw  .= $chunk;
					$want -= strlen( $chunk );
				}
			}
		}

		/**
		 * Read one CRLF-terminated line.
		 *
		 * @return string|WP_Error
		 */
		private function read_line() {
			$line = '';
			while ( true ) {
				$piece = fgets( $this->stream, 8192 );
				if ( false === $piece ) {
					return $this->read_failure();
				}
				$line .= $piece;
				if ( "\n" === substr( $line, -1 ) ) {
					return $line;
				}
				if ( strlen( $line ) > self::MAX_RESPONSE ) {
					$this->close();
					return new WP_Error( static::$code_prefix . '_too_large', __( 'The mail server sent a response too large to process safely.', 'publisherkits-socialpromoter' ) );
				}
			}
		}

		/**
		 * Error for a failed read (timeout or dropped connection).
		 *
		 * @return WP_Error
		 */
		private function read_failure() {
			$meta = $this->stream ? stream_get_meta_data( $this->stream ) : array();
			$this->close();
			if ( ! empty( $meta['timed_out'] ) ) {
				return new WP_Error( static::$code_prefix . '_timeout', __( 'The mail server stopped responding (timed out). It will be tried again on the next scheduled fetch.', 'publisherkits-socialpromoter' ) );
			}
			return new WP_Error( static::$code_prefix . '_dropped', __( 'The mail server closed the connection unexpectedly. It will be tried again on the next scheduled fetch.', 'publisherkits-socialpromoter' ) );
		}

		/**
		 * Close the socket.
		 */
		private function close() {
			if ( $this->stream ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closing a network socket.
				fclose( $this->stream );
			}
			$this->stream = null;
		}

		/**
		 * ----- Response parsing (public static for testing) -----
		 */

		/**
		 * Parse IMAP tokens from $raw starting at $pos until the end of the
		 * response line (or a closing parenthesis when inside a list). Atoms
		 * come back as strings, NIL as null, quoted strings and literals as
		 * strings, parenthesised lists as arrays. Section specifiers such as
		 * BODY[HEADER.FIELDS (FROM)]<0> stay one atom.
		 *
		 * @param string $raw   Raw response (lines plus literal bytes).
		 * @param int    $pos   In/out: current offset.
		 * @param bool   $inner True while inside a list.
		 * @return array
		 */
		public static function parse_tokens( $raw, &$pos, $inner = false ) {
			$tokens = array();
			$length = strlen( $raw );

			while ( $pos < $length ) {
				$char = $raw[ $pos ];

				if ( ' ' === $char ) {
					++$pos;
					continue;
				}
				if ( "\r" === $char || "\n" === $char ) {
					if ( $inner ) {
						++$pos; // Tolerate a stray line break inside a list.
						continue;
					}
					break;
				}
				if ( '(' === $char ) {
					++$pos;
					$tokens[] = self::parse_tokens( $raw, $pos, true );
					continue;
				}
				if ( ')' === $char ) {
					++$pos;
					if ( $inner ) {
						return $tokens;
					}
					continue;
				}
				if ( '"' === $char ) {
					++$pos;
					$value = '';
					while ( $pos < $length && '"' !== $raw[ $pos ] ) {
						if ( '\\' === $raw[ $pos ] && $pos + 1 < $length ) {
							++$pos;
						}
						$value .= $raw[ $pos ];
						++$pos;
					}
					++$pos; // Closing quote.
					$tokens[] = $value;
					continue;
				}
				if ( '{' === $char && preg_match( '/\G\{(\d+)\+?\}\r\n/', $raw, $match, 0, $pos ) ) {
					$pos     += strlen( $match[0] );
					$tokens[] = (string) substr( $raw, $pos, (int) $match[1] );
					$pos     += (int) $match[1];
					continue;
				}

				// Atom, keeping any [section] (which may hold spaces and parens)
				// and <partial> suffix together.
				$atom = '';
				while ( $pos < $length ) {
					$char = $raw[ $pos ];
					if ( '[' === $char ) {
						$close = strpos( $raw, ']', $pos );
						if ( false === $close ) {
							$close = $length - 1;
						}
						$atom .= substr( $raw, $pos, $close - $pos + 1 );
						$pos   = $close + 1;
						continue;
					}
					if ( ' ' === $char || '(' === $char || ')' === $char || "\r" === $char || "\n" === $char || '"' === $char ) {
						break;
					}
					$atom .= $char;
					++$pos;
				}
				$tokens[] = ( 'NIL' === strtoupper( $atom ) ) ? null : $atom;
			}

			return $tokens;
		}

		/**
		 * The data items of the FETCH response for one UID, keyed by item name
		 * (upper case, <partial> suffix removed): e.g. 'BODY[1.2]' => bytes.
		 *
		 * @param array $untagged Parsed untagged responses.
		 * @param int   $uid      Wanted UID.
		 * @return array
		 */
		public static function fetch_items( $untagged, $uid ) {
			foreach ( $untagged as $tokens ) {
				if ( ! isset( $tokens[1], $tokens[2] ) || 'FETCH' !== strtoupper( (string) $tokens[1] ) || ! is_array( $tokens[2] ) ) {
					continue;
				}
				$items = array();
				$list  = $tokens[2];
				$count = count( $list );
				for ( $i = 0; $i + 1 < $count; $i += 2 ) {
					if ( ! is_string( $list[ $i ] ) ) {
						continue;
					}
					$key           = strtoupper( preg_replace( '/<\d+>$/', '', $list[ $i ] ) );
					$items[ $key ] = $list[ $i + 1 ];
				}
				if ( isset( $items['UID'] ) && (int) $items['UID'] === (int) $uid ) {
					return $items;
				}
			}
			return array();
		}

		/**
		 * An IMAP astring: quoted when safe, otherwise a literal (anything with
		 * quotes, backslashes, line breaks or non-ASCII bytes).
		 *
		 * @param string $value Value.
		 * @return string|array Quoted string, or [ 'literal' => bytes ].
		 */
		private static function astring( $value ) {
			$value = (string) $value;
			if ( preg_match( '/^[\x20-\x7e]*$/', $value ) && false === strpbrk( $value, '"\\' ) ) {
				return '"' . $value . '"';
			}
			return array( 'literal' => $value );
		}

		/**
		 * Encode a folder name in IMAP's modified UTF-7 when it is not ASCII.
		 *
		 * @param string $folder Folder name (UTF-8).
		 * @return string
		 */
		private static function encode_folder( $folder ) {
			$folder = (string) $folder;
			if ( preg_match( '/^[\x20-\x7e]*$/', $folder ) || ! function_exists( 'mb_convert_encoding' ) ) {
				return $folder;
			}
			return (string) mb_convert_encoding( $folder, 'UTF7-IMAP', 'UTF-8' );
		}

		/**
		 * Turn a failed connection into an instruction the site owner can act on.
		 *
		 * @param string   $host     Host.
		 * @param int      $port     Port.
		 * @param string   $errstr   Socket error string.
		 * @param string[] $warnings PHP warnings raised while connecting.
		 * @return WP_Error
		 */
		private static function explain_connect_failure( $host, $port, $errstr, $warnings ) {
			$all = strtolower( $errstr . ' ' . implode( ' ', $warnings ) );

			if ( preg_match( '/did not match expected cn|peer certificate cn|certificate verify failed|certificate/', $all ) ) {
				return new WP_Error(
					static::$code_prefix . '_certificate',
					sprintf(
						/* translators: %s: mail server host name. */
						__( 'The mail server\'s security certificate is not valid for "%s", so the password will not be sent. On shared hosting (cPanel and similar), use the server\'s own host name shown under Email Accounts > Connect Devices instead of mail.yourdomain.', 'publisherkits-socialpromoter' ),
						$host
					)
				);
			}
			if ( preg_match( '/getaddrinfo|name or service not known|no such host|php_network_getaddresses/', $all ) ) {
				return new WP_Error(
					static::$code_prefix . '_dns',
					sprintf(
						/* translators: %s: mail server host name. */
						__( 'The mail server "%s" could not be found. Check the server name for typos.', 'publisherkits-socialpromoter' ),
						$host
					)
				);
			}
			if ( preg_match( '/timed out|timeout/', $all ) ) {
				return new WP_Error(
					static::$code_prefix . '_connect_timeout',
					sprintf(
						/* translators: 1: host, 2: port. */
						__( 'No answer from %1$s on port %2$d. Check the port, and ask your web host whether outgoing connections to mail servers are allowed from your site.', 'publisherkits-socialpromoter' ),
						$host,
						$port
					)
				);
			}
			if ( preg_match( '/refused/', $all ) ) {
				return new WP_Error(
					static::$code_prefix . '_refused',
					sprintf(
						/* translators: 1: host, 2: port. */
						__( '%1$s refused the connection on port %2$d. IMAP is normally 993 with SSL/TLS, or 143 with STARTTLS.', 'publisherkits-socialpromoter' ),
						$host,
						$port
					)
				);
			}
			if ( preg_match( '/ssl|tls|handshake|crypto/', $all ) ) {
				return new WP_Error(
					static::$code_prefix . '_tls',
					__( 'A secure connection could not be set up with the mail server. Check the security setting matches the port (SSL/TLS for 993, STARTTLS for 143).', 'publisherkits-socialpromoter' )
				);
			}
			return new WP_Error(
				static::$code_prefix . '_connect',
				sprintf(
					/* translators: 1: host, 2: port. */
					__( 'Could not connect to %1$s on port %2$d.', 'publisherkits-socialpromoter' ),
					$host,
					$port
				)
			);
		}
	}
}
