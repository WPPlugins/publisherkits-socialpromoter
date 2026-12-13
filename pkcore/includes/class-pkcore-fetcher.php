<?php
/**
 * PK Core safe fetcher: server-side HTTP GET with SSRF protection.
 *
 * Added in core 0.9.26 (core proposal 4 Nov 2026, owner option C): the shared,
 * single-sourced copy of what DiaryDesk built as PKDIARY_Fetcher, so security
 * code does not drift between plugins. Additive: no schema, no hook, no profile
 * change, no module flag. Inert unless a plugin calls it; the caller supplies
 * every URL, so the core itself talks to no service.
 *
 * @package PublisherKits\Core
 * @since   0.9.26
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'PKCORE_Fetcher' ) ) {

	/**
	 * Fetches public http(s) URLs only.
	 *
	 * - Scheme http or https, no credentials in the URL, ports 80/443/8080/8443.
	 * - The host is resolved (A and AAAA) and EVERY address must be public: the
	 *   private, loopback, link-local, shared, documentation, benchmarking,
	 *   multicast and reserved ranges of both families are refused, including
	 *   IPv4 hidden inside IPv6 (mapped, NAT64, 6to4).
	 * - The checked addresses are pinned for the request when the transport is
	 *   cURL, so a second DNS answer cannot swap in a private address between the
	 *   check and the connection (DNS rebinding). WordPress's own
	 *   reject_unsafe_urls stays on underneath.
	 * - Redirects are followed by hand, at most MAX_HOPS, and every hop is checked
	 *   again from the top: a public page that redirects to 127.0.0.1 or file://
	 *   is refused.
	 * - A body larger than the cap is REFUSED, not truncated, unless the caller
	 *   opts in: a cut-off JSON or CSV parses into wrong numbers silently.
	 *
	 * Results are arrays, never exceptions. `error_code` says which guard refused,
	 * so a caller can record "could not check" with its reason (a refusal is never
	 * an empty result).
	 */
	class PKCORE_Fetcher {

		const MAX_BYTES = 2000000;
		const MAX_HOPS  = 4;
		const PORTS     = array( 80, 443, 8080, 8443 );

		/**
		 * Refused IPv4 ranges (RFC 6890 special-purpose registry and friends).
		 */
		const V4_DENY = array(
			'0.0.0.0/8',
			'10.0.0.0/8',
			'100.64.0.0/10',
			'127.0.0.0/8',
			'169.254.0.0/16',
			'172.16.0.0/12',
			'192.0.0.0/24',
			'192.0.2.0/24',
			'192.88.99.0/24',
			'192.168.0.0/16',
			'198.18.0.0/15',
			'198.51.100.0/24',
			'203.0.113.0/24',
			'224.0.0.0/4',
			'240.0.0.0/4',
			'255.255.255.255/32',
		);

		/**
		 * Refused IPv6 ranges. Mapped, NAT64 and 6to4 are unwrapped first.
		 */
		const V6_DENY = array(
			'::/128',
			'::1/128',
			'100::/64',
			'2001::/23',
			'2001:db8::/32',
			'fc00::/7',
			'fe80::/10',
			'fec0::/10',
			'ff00::/8',
		);

		/**
		 * Is a URL safe to fetch? Kept with PKDIARY_Fetcher's signature.
		 *
		 * @param string $url URL.
		 * @return true|WP_Error
		 */
		public static function check_url( $url ) {
			$r = self::inspect( $url );
			return is_wp_error( $r ) ? $r : true;
		}

		/**
		 * Check a URL and return what was checked: host, port and the public
		 * addresses it resolved to (the ones the request is pinned to).
		 *
		 * @param string $url URL.
		 * @return array{host:string,port:int,ips:string[]}|WP_Error
		 */
		public static function inspect( $url ) {
			$p = wp_parse_url( (string) $url );
			if ( ! is_array( $p ) || empty( $p['scheme'] ) || ! in_array( strtolower( $p['scheme'] ), array( 'http', 'https' ), true ) || empty( $p['host'] ) ) {
				return new WP_Error( 'pkcore_fetch_url', __( 'Only public http(s) URLs can be fetched.', 'publisherkits-socialpromoter' ) );
			}
			if ( isset( $p['user'] ) || isset( $p['pass'] ) ) {
				return new WP_Error( 'pkcore_fetch_url', __( 'A URL with a user name or password in it is not fetched.', 'publisherkits-socialpromoter' ) );
			}
			$scheme = strtolower( $p['scheme'] );
			$port   = isset( $p['port'] ) ? (int) $p['port'] : ( 'https' === $scheme ? 443 : 80 );
			if ( ! in_array( $port, self::PORTS, true ) ) {
				return new WP_Error( 'pkcore_fetch_port', __( 'That port is not allowed.', 'publisherkits-socialpromoter' ) );
			}
			$host = rtrim( strtolower( trim( $p['host'], '[]' ) ), '.' );
			if ( '' === $host || 'localhost' === $host || preg_match( '/\.(local|localhost|internal|lan|home|corp|intranet|test|invalid)$/', $host ) ) {
				return new WP_Error( 'pkcore_fetch_private', __( 'Private hosts cannot be fetched.', 'publisherkits-socialpromoter' ) );
			}
			if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
				$ips = array( $host );
			} else {
				// A bare number ("2130706433") or a dotted short form ("127.1") is an
				// address in disguise. gethostbyname would quietly accept it.
				if ( preg_match( '/^[0-9.]+$/', $host ) || preg_match( '/^0x[0-9a-f]+$/i', $host ) ) {
					return new WP_Error( 'pkcore_fetch_private', __( 'A numeric host that is not a plain IP address is not fetched.', 'publisherkits-socialpromoter' ) );
				}
				$ips = static::resolve( $host );
			}
			if ( ! $ips ) {
				return new WP_Error( 'pkcore_fetch_dns', __( 'The host did not resolve.', 'publisherkits-socialpromoter' ) );
			}
			foreach ( $ips as $ip ) {
				if ( ! self::is_public_ip( $ip ) ) {
					return new WP_Error( 'pkcore_fetch_private', __( 'The host resolves to a private or reserved address.', 'publisherkits-socialpromoter' ), array( 'ip' => $ip ) );
				}
			}
			return array(
				'host' => $host,
				'port' => $port,
				'ips'  => array_values( array_unique( $ips ) ),
			);
		}

		/**
		 * Every address a host resolves to, IPv4 and IPv6. Empty when it does
		 * not resolve. Protected so a test can substitute a resolver; production
		 * code never overrides it.
		 *
		 * @param string $host Host name.
		 * @return string[]
		 */
		protected static function resolve( $host ) {
			$ips = array();
			$v4  = gethostbynamel( $host );
			if ( is_array( $v4 ) ) {
				$ips = $v4;
			}
			if ( function_exists( 'dns_get_record' ) ) {
				$v6 = @dns_get_record( $host, DNS_AAAA ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a failed lookup is an empty answer, reported as "did not resolve".
				foreach ( is_array( $v6 ) ? $v6 : array() as $rec ) {
					if ( ! empty( $rec['ipv6'] ) ) {
						$ips[] = $rec['ipv6'];
					}
				}
			}
			return $ips;
		}

		/**
		 * Is an address public?
		 *
		 * @param string $ip Address.
		 * @return bool
		 */
		public static function is_public_ip( $ip ) {
			$ip = (string) $ip;
			if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
				foreach ( self::V4_DENY as $cidr ) {
					if ( self::in_cidr( $ip, $cidr ) ) {
						return false;
					}
				}
				return true;
			}
			if ( ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
				return false;
			}
			$bin = inet_pton( $ip );
			if ( false === $bin ) {
				return false;
			}
			// IPv4 inside IPv6: mapped ::ffff:a.b.c.d, NAT64 64:ff9b::a.b.c.d, 6to4 2002:AABB:CCDD::.
			$hex = bin2hex( $bin );
			if ( '00000000000000000000ffff' === substr( $hex, 0, 24 ) || '0064ff9b0000000000000000' === substr( $hex, 0, 24 ) ) {
				return self::is_public_ip( inet_ntop( substr( $bin, 12, 4 ) ) );
			}
			if ( '2002' === substr( $hex, 0, 4 ) ) {
				return self::is_public_ip( inet_ntop( substr( $bin, 2, 4 ) ) );
			}
			foreach ( self::V6_DENY as $cidr ) {
				if ( self::in_cidr( $ip, $cidr ) ) {
					return false;
				}
			}
			return true;
		}

		/**
		 * Is an address inside a CIDR block of the same family?
		 *
		 * @param string $ip   Address.
		 * @param string $cidr Block.
		 * @return bool
		 */
		public static function in_cidr( $ip, $cidr ) {
			list( $net, $bits ) = explode( '/', $cidr );
			$a                  = inet_pton( $ip );
			$b                  = inet_pton( $net );
			if ( false === $a || false === $b || strlen( $a ) !== strlen( $b ) ) {
				return false;
			}
			$bits  = (int) $bits;
			$bytes = intdiv( $bits, 8 );
			if ( substr( $a, 0, $bytes ) !== substr( $b, 0, $bytes ) ) {
				return false;
			}
			$rem = $bits % 8;
			if ( 0 === $rem ) {
				return true;
			}
			$mask = ( 0xff << ( 8 - $rem ) ) & 0xff;
			return ( ord( $a[ $bytes ] ) & $mask ) === ( ord( $b[ $bytes ] ) & $mask );
		}

		/**
		 * Fetch a URL.
		 *
		 * @param string $url  URL.
		 * @param array  $args {
		 *     Optional.
		 *
		 *     @type string $user_agent      Identifying User-Agent. Default "PublisherKits/<core> (+<home>)".
		 *     @type string $accept          Accept header.
		 *     @type string $etag            Sent as If-None-Match.
		 *     @type string $last_modified   Sent as If-Modified-Since.
		 *     @type array  $headers         Extra request headers.
		 *     @type int    $timeout         Seconds, default 20.
		 *     @type int    $max_bytes       Size cap, default MAX_BYTES.
		 *     @type bool   $allow_truncated Return a body cut at the cap instead of refusing. Default false.
		 * }
		 * @return array{ok:bool, code:int, body:string, text:string, etag:string, last_modified:string, content_type:string, retry_after:int, error:string, error_code:string, url:string, hops:int, truncated:bool}
		 */
		public static function get( $url, array $args = array() ) {
			$max = isset( $args['max_bytes'] ) ? max( 1, (int) $args['max_bytes'] ) : self::MAX_BYTES;
			$out = array(
				'ok'            => false,
				'code'          => 0,
				'body'          => '',
				'text'          => '',
				'etag'          => '',
				'last_modified' => '',
				'content_type'  => '',
				'retry_after'   => 0,
				'error'         => '',
				'error_code'    => '',
				'url'           => (string) $url,
				'hops'          => 0,
				'truncated'     => false,
			);
			for ( $hop = 0; $hop <= self::MAX_HOPS; $hop++ ) {
				$out['hops'] = $hop;
				$checked     = self::inspect( $url );
				if ( is_wp_error( $checked ) ) {
					$out['error']      = $checked->get_error_message();
					$out['error_code'] = $checked->get_error_code();
					return $out;
				}
				$headers = array( 'Accept' => isset( $args['accept'] ) ? (string) $args['accept'] : 'text/html,application/json,text/csv,text/calendar,application/xml;q=0.9,*/*;q=0.5' );
				if ( ! empty( $args['etag'] ) ) {
					$headers['If-None-Match'] = (string) $args['etag'];
				}
				if ( ! empty( $args['last_modified'] ) ) {
					$headers['If-Modified-Since'] = (string) $args['last_modified'];
				}
				if ( ! empty( $args['headers'] ) && is_array( $args['headers'] ) ) {
					$headers = array_merge( $headers, $args['headers'] );
				}
				$res = static::transport(
					$url,
					array(
						'timeout'             => isset( $args['timeout'] ) ? (int) $args['timeout'] : 20,
						'redirection'         => 0,
						'limit_response_size' => $max + 1,
						'headers'             => $headers,
						'user-agent'          => ! empty( $args['user_agent'] ) ? (string) $args['user_agent'] : self::default_user_agent(),
					),
					$checked
				);
				if ( is_wp_error( $res ) ) {
					$out['error']      = $res->get_error_message();
					$out['error_code'] = 'pkcore_fetch_transport';
					return $out;
				}
				$code = (int) wp_remote_retrieve_response_code( $res );
				if ( $code >= 300 && $code < 400 && 304 !== $code ) {
					$loc = (string) wp_remote_retrieve_header( $res, 'location' );
					if ( '' === $loc ) {
						$out['code']       = $code;
						$out['error']      = 'HTTP ' . $code . ' without a Location';
						$out['error_code'] = 'pkcore_fetch_http';
						return $out;
					}
					$url        = WP_Http::make_absolute_url( $loc, $url );
					$out['url'] = $url;
					continue;
				}
				$out['code']          = $code;
				$out['etag']          = (string) wp_remote_retrieve_header( $res, 'etag' );
				$out['last_modified'] = (string) wp_remote_retrieve_header( $res, 'last-modified' );
				$out['content_type']  = (string) wp_remote_retrieve_header( $res, 'content-type' );
				$out['retry_after']   = self::retry_after( (string) wp_remote_retrieve_header( $res, 'retry-after' ) );
				if ( 304 === $code ) {
					$out['ok'] = true;
					return $out;
				}
				if ( $code < 200 || $code >= 300 ) {
					$out['error']      = 'HTTP ' . $code;
					$out['error_code'] = 'pkcore_fetch_http';
					return $out;
				}
				$body = (string) wp_remote_retrieve_body( $res );
				if ( strlen( $body ) > $max ) {
					if ( empty( $args['allow_truncated'] ) ) {
						$out['error']      = sprintf( 'The response is larger than the %d-byte cap.', $max );
						$out['error_code'] = 'pkcore_fetch_too_large';
						return $out;
					}
					$body             = substr( $body, 0, $max );
					$out['truncated'] = true;
				}
				$out['ok']   = true;
				$out['body'] = $body;
				$out['text'] = self::to_text( $body, $out['content_type'] );
				return $out;
			}
			$out['error']      = __( 'Too many redirects.', 'publisherkits-socialpromoter' );
			$out['error_code'] = 'pkcore_fetch_redirects';
			return $out;
		}

		/**
		 * One HTTP request, pinned to the addresses the check approved. Protected
		 * so a test can substitute recorded responses.
		 *
		 * @param string $url     URL.
		 * @param array  $args    wp_safe_remote_get() args.
		 * @param array  $checked inspect() result.
		 * @return array|WP_Error
		 */
		protected static function transport( $url, array $args, array $checked ) {
			$pin = static function ( $handle ) use ( $checked ) {
				if ( defined( 'CURLOPT_RESOLVE' ) && ! filter_var( $checked['host'], FILTER_VALIDATE_IP ) ) {
					curl_setopt( $handle, CURLOPT_RESOLVE, self::resolve_entries( $checked ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- pinning the checked address is the point; WP_Http exposes the handle for exactly this.
				}
			};
			add_action( 'http_api_curl', $pin, 10, 1 );
			$res = wp_safe_remote_get( $url, $args );
			remove_action( 'http_api_curl', $pin, 10 );
			return $res;
		}

		/**
		 * CURLOPT_RESOLVE entries for a checked host: "host:port:ip".
		 *
		 * @param array $checked inspect() result.
		 * @return string[]
		 */
		public static function resolve_entries( array $checked ) {
			$out = array();
			foreach ( $checked['ips'] as $ip ) {
				$out[] = $checked['host'] . ':' . $checked['port'] . ':' . ( false !== strpos( $ip, ':' ) ? '[' . $ip . ']' : $ip );
			}
			return $out;
		}

		/**
		 * Seconds to wait from a Retry-After header (delta-seconds or HTTP date).
		 *
		 * @param string $v    Header value.
		 * @param int    $now  Unix time (for tests).
		 * @return int 0 when absent or unreadable.
		 */
		public static function retry_after( $v, $now = 0 ) {
			$v = trim( (string) $v );
			if ( '' === $v ) {
				return 0;
			}
			if ( ctype_digit( $v ) ) {
				return (int) $v;
			}
			$t = strtotime( $v );
			if ( false === $t ) {
				return 0;
			}
			return max( 0, $t - ( $now ? (int) $now : time() ) );
		}

		/**
		 * Default User-Agent: product, core version and the site, so a producer
		 * that asks for an identifying agent (ONS does) can reach the publisher.
		 *
		 * @return string
		 */
		public static function default_user_agent() {
			$v = class_exists( 'PKCORE_Core' ) ? PKCORE_Core::version() : '';
			return 'PublisherKits/' . ( '' !== $v ? $v : 'core' ) . ' (+' . home_url( '/' ) . ')';
		}

		/**
		 * Readable text from HTML (scripts, styles and navigation removed).
		 *
		 * @param string $body Body.
		 * @param string $type Content type.
		 * @return string
		 */
		public static function to_text( $body, $type = '' ) {
			if ( false !== stripos( $type, 'json' ) || false !== stripos( $type, 'calendar' ) || false !== stripos( $type, 'csv' ) ) {
				return $body;
			}
			$b = preg_replace( '#<(script|style|noscript|svg|nav|footer|header)\b[^>]*>.*?</\1>#is', ' ', $body );
			$b = preg_replace( '#<(br|/p|/li|/h[1-6]|/tr|/td|/th|/div)\b[^>]*>#i', "\n", $b );
			$b = wp_strip_all_tags( $b );
			$b = html_entity_decode( $b, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			return trim( preg_replace( "/[ \t]+/", ' ', preg_replace( "/\n\s*\n+/", "\n", $b ) ) );
		}
	}
}
