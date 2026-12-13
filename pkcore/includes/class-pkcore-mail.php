<?php
/**
 * PK Core mail parser (0.9.29): reads a message the IMAP client fetched, or a
 * raw RFC 822 message, into plain parts - headers, addresses, subject,
 * Message-ID, threading headers, the HTML and plain-text bodies and the list
 * of attachments. Moved from NewsDesk's PKND_Mail_Message so every desk
 * (NewsDesk, FeaturesDesk) parses mail the same way. It decides nothing
 * about the mail: routing, classification and forwarding rules stay in each
 * plugin. Read-only: nothing here writes to a mailbox.
 *
 * @package PublisherKits\Core
 * @since   0.9.29
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'PKCORE_Mail' ) ) {

	/**
	 * Class PKCORE_Mail
	 */
	class PKCORE_Mail {

		/**
		 * Bytes fetched per text part. Press releases are far smaller; this
		 * bounds memory for oversized newsletters on shared hosting.
		 */
		const TEXT_PART_CAP = 524288;

		/**
		 * Most attachments listed per message.
		 */
		const MAX_ATTACHMENTS = 20;

		/**
		 * Bytes fetched of an attached message (a forward sent as an
		 * attachment), team mail only.
		 */
		const EMBEDDED_CAP = 4194304;

		/**
		 * Which body sections to fetch: the first readable text/plain and
		 * text/html parts, each capped.
		 *
		 * @param array $structure Parsed BODYSTRUCTURE.
		 * @return array<string, int> Section => max bytes.
		 */
		public static function text_sections( $structure ) {
			$plan  = array();
			$parts = self::flatten( $structure );
			$text  = self::pick_text_parts( $parts );
			foreach ( array( 'html', 'plain' ) as $kind ) {
				if ( null !== $text[ $kind ] ) {
					$plan[ $text[ $kind ]['section'] ] = self::TEXT_PART_CAP;
				}
			}
			return $plan;
		}





		/**
		 * The first readable date among candidates, as UTC 'Y-m-d H:i:s'.
		 *
		 * @param string[] $candidates Dates as written (RFC 5322, IMAP INTERNALDATE, or 'Y-m-d H:i:s UTC').
		 * @return string '' when none reads.
		 */
		public static function utc_from( $candidates ) {
			foreach ( (array) $candidates as $date ) {
				$stamp = '' !== (string) $date ? strtotime( (string) preg_replace( '/\([^)]*\)/', '', (string) $date ) ) : false;
				if ( $stamp ) {
					return gmdate( 'Y-m-d H:i:s', $stamp );
				}
			}
			return '';
		}

		/**
		 * ----- Headers -----
		 */

		/**
		 * Parse a raw header block into lower-case name => list of raw values.
		 *
		 * @param string $raw Header block.
		 * @return array<string, string[]>
		 */
		public static function parse_headers( $raw ) {
			$raw     = preg_replace( "/\r?\n[ \t]+/", ' ', (string) $raw ); // Unfold.
			$headers = array();
			foreach ( preg_split( "/\r?\n/", (string) $raw ) as $line ) {
				$colon = strpos( $line, ':' );
				if ( false === $colon || 0 === $colon ) {
					continue;
				}
				$name               = strtolower( trim( substr( $line, 0, $colon ) ) );
				$headers[ $name ][] = trim( substr( $line, $colon + 1 ) );
			}
			return $headers;
		}

		/**
		 * First value of a header, or ''.
		 *
		 * @param array  $headers Parsed headers.
		 * @param string $name    Lower-case name.
		 * @return string
		 */
		public static function header( $headers, $name ) {
			return isset( $headers[ $name ][0] ) ? (string) $headers[ $name ][0] : '';
		}

		/**
		 * Decode RFC 2047 encoded words (=?charset?B|Q?...?=) to UTF-8. Raw 8-bit
		 * header text that is not valid UTF-8 is read as Windows-1252, the
		 * commonest legacy case.
		 *
		 * @param string $value Header value.
		 * @return string
		 */
		public static function decode_words( $value ) {
			$value = (string) $value;
			if ( false === strpos( $value, '=?' ) ) {
				return self::to_utf8( $value, self::is_utf8( $value ) ? 'utf-8' : 'windows-1252' );
			}
			// Whitespace between two adjacent encoded words is not displayed.
			$value = preg_replace( '/(\?=)\s+(=\?)/', '$1$2', $value );
			return (string) preg_replace_callback(
				'/=\?([^?\s]+)\?([BbQq])\?([^?]*)\?=/',
				static function ( $m ) {
					$charset = preg_replace( '/\*.*$/', '', $m[1] ); // Drop an RFC 2231 language tag.
					if ( 'b' === strtolower( $m[2] ) ) {
						$bytes = base64_decode( $m[3] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- decoding a MIME encoded-word (RFC 2047).
					} else {
						$bytes = quoted_printable_decode( str_replace( '_', ' ', $m[3] ) );
					}
					return self::to_utf8( (string) $bytes, $charset );
				},
				$value
			);
		}

		/**
		 * Email address and display name from an address header.
		 *
		 * @param string $value Header value (first address used).
		 * @return array{email:string, name:string}
		 */
		public static function parse_address( $value ) {
			$value = self::decode_words( (string) $value );
			$email = '';
			$name  = '';
			if ( preg_match( '/<\s*([^<>\s]+@[^<>\s]+)\s*>/', $value, $m ) ) {
				$email = $m[1];
				$name  = trim( substr( $value, 0, (int) strpos( $value, '<' ) ) );
			} elseif ( preg_match( '/([^\s<>"(),;:]+@[^\s<>"(),;:]+)/', $value, $m ) ) {
				$email = $m[1];
				if ( preg_match( '/\(([^)]*)\)/', $value, $c ) ) {
					$name = $c[1];
				}
			}
			$email = strtolower( sanitize_email( $email ) );
			$name  = trim( $name, " \t\"'" );
			return array(
				'email' => $email,
				'name'  => sanitize_text_field( $name ),
			);
		}

		/**
		 * DMARC verdict from the receiving server's Authentication-Results
		 * header (the first one: headers are prepended in transit, so the top
		 * one is written by our own mail server, not the sender).
		 *
		 * @param array $headers Parsed headers.
		 * @return string 'pass' | 'fail' | '' (not reported).
		 */
		public static function dmarc_result( $headers ) {
			$results = self::header( $headers, 'authentication-results' );
			if ( preg_match( '/\bdmarc\s*=\s*([a-z]+)/i', $results, $m ) ) {
				$verdict = strtolower( $m[1] );
				return 'pass' === $verdict ? 'pass' : ( 'fail' === $verdict ? 'fail' : '' );
			}
			return '';
		}

		/**
		 * ----- MIME structure -----
		 */

		/**
		 * Flatten a BODYSTRUCTURE into its leaf parts with IMAP section numbers.
		 * Attached messages (message/rfc822) are not descended into.
		 *
		 * @param array  $node   BODYSTRUCTURE (sub)list.
		 * @param string $prefix Section prefix.
		 * @return array[] Each { section, type, subtype, params, id, encoding, size, disposition, filename }.
		 */
		public static function flatten( $node, $prefix = '' ) {
			if ( ! is_array( $node ) || ! $node ) {
				return array();
			}

			if ( is_array( $node[0] ) ) {
				$parts = array();
				$index = 0;
				foreach ( $node as $child ) {
					if ( ! is_array( $child ) ) {
						break; // The multipart subtype follows the children.
					}
					++$index;
					$section = '' === $prefix ? (string) $index : $prefix . '.' . $index;
					$parts   = array_merge( $parts, self::flatten( $child, $section ) );
				}
				return $parts;
			}

			$type    = strtolower( (string) $node[0] );
			$subtype = strtolower( isset( $node[1] ) ? (string) $node[1] : '' );
			$params  = self::param_list( isset( $node[2] ) ? $node[2] : null );

			// Extension data starts after the basic fields; text parts add a line
			// count, attached messages add envelope, body and line count.
			$ext = 7;
			if ( 'text' === $type ) {
				$ext = 8;
			} elseif ( 'message' === $type && 'rfc822' === $subtype ) {
				$ext = 10;
			}
			$disposition = '';
			$disp_params = array();
			if ( isset( $node[ $ext + 1 ] ) && is_array( $node[ $ext + 1 ] ) && isset( $node[ $ext + 1 ][0] ) ) {
				$disposition = strtolower( (string) $node[ $ext + 1 ][0] );
				$disp_params = self::param_list( isset( $node[ $ext + 1 ][1] ) ? $node[ $ext + 1 ][1] : null );
			}

			$filename = '';
			foreach ( array( $disp_params, $params ) as $source ) {
				foreach ( array( 'filename', 'name' ) as $key ) {
					if ( '' === $filename && ! empty( $source[ $key ] ) ) {
						$filename = (string) $source[ $key ];
					}
					if ( '' === $filename && ! empty( $source[ $key . '*' ] ) ) {
						$encoded  = (string) $source[ $key . '*' ];
						$pieces   = explode( "'", $encoded, 3 );
						$filename = 3 === count( $pieces ) ? self::to_utf8( rawurldecode( $pieces[2] ), $pieces[0] ) : rawurldecode( $encoded );
					}
				}
			}

			return array(
				array(
					'section'     => '' === $prefix ? '1' : $prefix,
					'type'        => $type,
					'subtype'     => $subtype,
					'params'      => $params,
					'id'          => isset( $node[3] ) ? (string) $node[3] : '',
					'encoding'    => strtolower( isset( $node[5] ) ? (string) $node[5] : '7bit' ),
					'size'        => isset( $node[6] ) ? (int) $node[6] : 0,
					'disposition' => $disposition,
					'filename'    => sanitize_text_field( str_replace( array( '/', '\\' ), '_', self::decode_words( $filename ) ) ),
				),
			);
		}

		/**
		 * Top-level content type, e.g. 'multipart/report'.
		 *
		 * @param array $structure BODYSTRUCTURE.
		 * @return string
		 */
		public static function top_type( $structure ) {
			if ( ! $structure ) {
				return '';
			}
			if ( is_array( $structure[0] ) ) {
				foreach ( $structure as $element ) {
					if ( is_string( $element ) ) {
						return 'multipart/' . strtolower( $element );
					}
				}
				return 'multipart/mixed';
			}
			return strtolower( (string) $structure[0] . '/' . (string) ( $structure[1] ?? '' ) );
		}

		/**
		 * First non-attachment text/html and text/plain parts.
		 *
		 * @param array[] $parts Flattened parts.
		 * @return array{html: array|null, plain: array|null}
		 */
		public static function pick_text_parts( $parts ) {
			$picked = array(
				'html'  => null,
				'plain' => null,
			);
			foreach ( $parts as $part ) {
				if ( 'text' !== $part['type'] || 'attachment' === $part['disposition'] ) {
					continue;
				}
				if ( 'html' === $part['subtype'] && null === $picked['html'] ) {
					$picked['html'] = $part;
				} elseif ( 'plain' === $part['subtype'] && null === $picked['plain'] ) {
					$picked['plain'] = $part;
				}
			}
			return $picked;
		}

		/**
		 * Attachments and inline images, by name only (the files stay in the
		 * mailbox; nothing is downloaded).
		 *
		 * @param array[] $parts Flattened parts.
		 * @return array[] Each { filename, type, size, inline, section, encoding }.
		 */
		public static function attachments_from( $parts ) {
			return self::attachments( (array) $parts );
		}

		/**
		 * The attachment list of flattened parts.
		 *
		 * @param array[] $parts Flattened parts.
		 * @return array[] Each { filename, type, size, inline, section, encoding }.
		 */
		public static function attachments( $parts ) {
			$list = array();
			foreach ( $parts as $part ) {
				$is_body_text = 'text' === $part['type'] && in_array( $part['subtype'], array( 'plain', 'html' ), true ) && 'attachment' !== $part['disposition'];
				if ( $is_body_text || 'multipart' === $part['type'] ) {
					continue;
				}
				if ( 'message' === $part['type'] && 'rfc822' !== $part['subtype'] ) {
					continue; // Delivery reports and similar - not files.
				}
				$list[] = array(
					'filename' => '' !== $part['filename'] ? $part['filename'] : $part['type'] . '/' . $part['subtype'],
					'type'     => sanitize_mime_type( $part['type'] . '/' . $part['subtype'] ),
					'size'     => (int) $part['size'],
					'inline'   => 'inline' === $part['disposition'] || ( '' !== $part['id'] && 'attachment' !== $part['disposition'] ),
					// Where the file sits in the message, so an editor can fetch an
					// image later (the host plugin); the mail itself is never changed.
					'section'  => (string) $part['section'],
					'encoding' => strtolower( (string) $part['encoding'] ),
				);
				if ( count( $list ) >= self::MAX_ATTACHMENTS ) {
					break;
				}
			}
			return $list;
		}

		/**
		 * Parameter list ("CHARSET" "utf-8" ...) to lower-case keys.
		 *
		 * @param array|null $pairs Parameter list.
		 * @return array<string, string>
		 */
		public static function param_list( $pairs ) {
			$params = array();
			if ( ! is_array( $pairs ) ) {
				return $params;
			}
			$count = count( $pairs );
			for ( $i = 0; $i + 1 < $count; $i += 2 ) {
				if ( is_string( $pairs[ $i ] ) ) {
					$params[ strtolower( $pairs[ $i ] ) ] = (string) $pairs[ $i + 1 ];
				}
			}
			return $params;
		}

		/**
		 * ----- Bodies -----
		 */

		/**
		 * Undo the transfer encoding and convert to UTF-8. Tolerates a part cut
		 * short by the fetch cap.
		 *
		 * @param string $raw      Raw part bytes.
		 * @param string $encoding Content-Transfer-Encoding.
		 * @param string $charset  Declared charset.
		 * @return string
		 */
		public static function decode_body( $raw, $encoding, $charset ) {
			$raw = (string) $raw;
			if ( 'base64' === $encoding ) {
				$clean = preg_replace( '/[^A-Za-z0-9+\/=]/', '', $raw );
				$clean = substr( $clean, 0, strlen( $clean ) - ( strlen( $clean ) % 4 ) );
				$raw   = (string) base64_decode( $clean ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- decoding a MIME body part.
			} elseif ( 'quoted-printable' === $encoding ) {
				$raw = quoted_printable_decode( $raw );
			}
			if ( '' === $charset ) {
				$charset = self::is_utf8( $raw ) ? 'utf-8' : 'windows-1252';
			}
			return self::to_utf8( $raw, $charset );
		}

		/**
		 * Strip what must never reach WordPress from an HTML body: the document
		 * head, style and script blocks, comments, and every <img> (remote images
		 * in email are tracking devices as often as pictures; they are kept as
		 * references instead). wp_kses_post() runs afterwards at ingest.
		 *
		 * @param string $html HTML body.
		 * @return string
		 */
		public static function clean_html( $html ) {
			$html = (string) $html;
			if ( '' === trim( $html ) ) {
				return '';
			}
			$html = preg_replace( '/<!--.*?-->/s', '', $html );
			$html = preg_replace( '#<(head|style|script|title|noscript)\b[^>]*>.*?</\1\s*>#is', '', (string) $html );
			$html = preg_replace( '/<img\b[^>]*>/i', '', (string) $html );
			if ( preg_match( '#<body\b[^>]*>(.*)</body\s*>#is', (string) $html, $m ) ) {
				$html = $m[1];
			}
			return trim( (string) $html );
		}

		/**
		 * ----- Links and classification -----
		 */

		/**
		 * Links from the HTML (with their visible text) and the plain text.
		 *
		 * @param string $html  HTML body.
		 * @param string $plain Plain body.
		 * @return array[] Each { url, text }.
		 */
		public static function extract_links( $html, $plain ) {
			$links = array();
			$seen  = array();
			if ( '' !== $html && preg_match_all( '/<a\b[^>]*?\bhref\s*=\s*(["\'])(.*?)\1[^>]*>(.*?)<\/a\s*>/is', $html, $matches, PREG_SET_ORDER ) ) {
				foreach ( $matches as $m ) {
					$url = esc_url_raw( html_entity_decode( trim( $m[2] ), ENT_QUOTES, 'UTF-8' ), array( 'http', 'https' ) );
					if ( '' === $url ) {
						continue;
					}
					$links[]      = array(
						'url'  => $url,
						'text' => trim( preg_replace( '/\s+/', ' ', html_entity_decode( wp_strip_all_tags( $m[3] ), ENT_QUOTES, 'UTF-8' ) ) ),
					);
					$seen[ $url ] = true;
				}
			}
			if ( '' !== $plain && preg_match_all( '#https?://[^\s<>"\')\]]+#i', $plain, $matches ) ) {
				foreach ( $matches[0] as $candidate ) {
					$url = esc_url_raw( rtrim( $candidate, '.,;:!' ), array( 'http', 'https' ) );
					if ( '' === $url || isset( $seen[ $url ] ) ) {
						continue;
					}
					$seen[ $url ] = true;
					$links[]      = array(
						'url'  => $url,
						'text' => '',
					);
				}
			}
			return $links;
		}




		/**
		 * ----- Charsets -----
		 */

		/**
		 * Whether bytes are valid UTF-8.
		 *
		 * @param string $bytes Bytes.
		 * @return bool
		 */
		public static function is_utf8( $bytes ) {
			return 1 === preg_match( '//u', (string) $bytes );
		}

		/**
		 * Convert to UTF-8 from a declared charset, never failing: unknown
		 * charsets fall back to dropping invalid bytes.
		 *
		 * @param string $bytes   Bytes.
		 * @param string $charset Charset name.
		 * @return string
		 */
		public static function to_utf8( $bytes, $charset ) {
			$bytes   = (string) $bytes;
			$charset = strtolower( trim( (string) $charset, " \t\"'" ) );
			if ( in_array( $charset, array( '', 'utf-8', 'utf8', 'us-ascii', 'ascii' ), true ) ) {
				return wp_check_invalid_utf8( $bytes, true );
			}
			if ( 'iso-8859-1' === $charset || 'latin1' === $charset ) {
				$charset = 'windows-1252'; // A superset in practice; mail clients label it loosely.
			}

			$converted = false;
			if ( function_exists( 'mb_convert_encoding' ) ) {
				try {
					$converted = mb_convert_encoding( $bytes, 'UTF-8', $charset );
				} catch ( \Throwable $e ) {
					$converted = false;
				}
			}
			if ( ( false === $converted || '' === $converted ) && function_exists( 'iconv' ) ) {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- iconv warns on an unknown charset; that case falls through to the invalid-byte strip below.
				$converted = @iconv( $charset, 'UTF-8//IGNORE', $bytes );
			}
			if ( false === $converted || ( '' === $converted && '' !== $bytes ) ) {
				$converted = $bytes;
			}
			return wp_check_invalid_utf8( (string) $converted, true );
		}

		/**
		 * The parts of a fetched message, before any plugin's own rules: the
		 * shape a desk's own item builder starts from.
		 *
		 * @param array $overview    From PKCORE_IMAP_Client::fetch_overview().
		 * @param array $sections    Section => raw body, from fetch_sections().
		 * @param int   $uidvalidity The folder's UIDVALIDITY.
		 * @return array header, parts, top_type, html, plain, cut, embedded, internaldate, uid, uidvalidity, size.
		 */
		public static function parts( $overview, $sections, $uidvalidity ) {
			$parts = self::flatten( isset( $overview['structure'] ) ? (array) $overview['structure'] : array() );
			$text  = self::pick_text_parts( $parts );
			$html  = '';
			$plain = '';
			$cut   = false;
			foreach ( array( 'html', 'plain' ) as $kind ) {
				$part = $text[ $kind ];
				if ( null === $part || ! isset( $sections[ $part['section'] ] ) ) {
					continue;
				}
				$raw = (string) $sections[ $part['section'] ];
				if ( strlen( $raw ) >= self::TEXT_PART_CAP ) {
					$cut = true;
				}
				$decoded = self::decode_body( $raw, $part['encoding'], isset( $part['params']['charset'] ) ? $part['params']['charset'] : '' );
				if ( 'html' === $kind ) {
					$html = $decoded;
				} else {
					$plain = $decoded;
				}
			}
			$embedded = array();
			foreach ( $parts as $part ) {
				if ( 'message' === $part['type'] && 'rfc822' === $part['subtype'] && isset( $sections[ $part['section'] ] ) && '' !== (string) $sections[ $part['section'] ] ) {
					$embedded[ $part['section'] ] = self::decode_body( (string) $sections[ $part['section'] ], $part['encoding'], 'utf-8' );
				}
			}
			return array(
				'header'       => isset( $overview['header'] ) ? (string) $overview['header'] : '',
				'parts'        => $parts,
				'top_type'     => self::top_type( isset( $overview['structure'] ) ? (array) $overview['structure'] : array() ),
				'html'         => $html,
				'plain'        => $plain,
				'cut'          => $cut,
				'embedded'     => $embedded,
				'internaldate' => isset( $overview['internaldate'] ) ? (string) $overview['internaldate'] : '',
				'uid'          => isset( $overview['uid'] ) ? (int) $overview['uid'] : 0,
				'uidvalidity'  => (int) $uidvalidity,
				'size'         => isset( $overview['size'] ) ? (int) $overview['size'] : 0,
			);
		}

		/**
		 * The parts of a raw RFC 822 message (an .eml, or a test fixture), in the
		 * same shape as parts().
		 *
		 * @param string $raw         Whole message.
		 * @param int    $uid         Optional UID.
		 * @param int    $uidvalidity Optional UIDVALIDITY.
		 * @return array
		 */
		public static function raw_parts( $raw, $uid = 0, $uidvalidity = 0 ) {
			$mime     = PKCORE_Mime::parse( (string) $raw );
			$embedded = array();
			$parts    = array();
			$bodies   = array(
				'html'  => '',
				'plain' => '',
			);
			$text     = self::pick_text_parts( $mime['parts'] );
			foreach ( array( 'html', 'plain' ) as $kind ) {
				if ( null !== $text[ $kind ] ) {
					$bodies[ $kind ] = self::decode_body( (string) $text[ $kind ]['body'], (string) $text[ $kind ]['encoding'], isset( $text[ $kind ]['params']['charset'] ) ? $text[ $kind ]['params']['charset'] : '' );
				}
			}
			foreach ( $mime['parts'] as $part ) {
				if ( 'message' === $part['type'] && 'rfc822' === $part['subtype'] ) {
					$embedded[ $part['section'] ] = self::decode_body( (string) $part['body'], (string) $part['encoding'], 'utf-8' );
				}
				unset( $part['body'] );
				$parts[] = $part;
			}
			$ctype = PKCORE_Mime::header_params( self::header( self::parse_headers( $mime['header'] ), 'content-type' ) );
			return array(
				'header'       => $mime['header'],
				'parts'        => $parts,
				'top_type'     => '' !== $ctype['value'] ? $ctype['value'] : 'text/plain',
				'html'         => $bodies['html'],
				'plain'        => $bodies['plain'],
				'cut'          => false,
				'embedded'     => $embedded,
				'internaldate' => '',
				'uid'          => (int) $uid,
				'uidvalidity'  => (int) $uidvalidity,
				'size'         => strlen( (string) $raw ),
			);
		}

		/**
		 * A message as plain facts for any desk: who, to whom, subject, the
		 * threading headers, dates, bodies and attachments.
		 *
		 * @param array $mail From parts() or raw_parts().
		 * @return array
		 */
		public static function describe( $mail ) {
			$headers = self::parse_headers( (string) $mail['header'] );
			$refs    = array();
			foreach ( preg_split( '/\s+/', self::header( $headers, 'references' ) . ' ' . self::header( $headers, 'in-reply-to' ) ) as $ref ) {
				$ref = trim( $ref, " \t<>" );
				if ( '' !== $ref ) {
					$refs[] = $ref;
				}
			}
			return array(
				'from'        => self::parse_address( self::header( $headers, 'from' ) ),
				'reply_to'    => self::parse_address( self::header( $headers, 'reply-to' ) ),
				'to'          => self::address_list( self::header( $headers, 'to' ) ),
				'cc'          => self::address_list( self::header( $headers, 'cc' ) ),
				'subject'     => trim( self::decode_words( self::header( $headers, 'subject' ) ) ),
				'message_id'  => trim( self::header( $headers, 'message-id' ), " \t<>" ),
				'in_reply_to' => trim( self::header( $headers, 'in-reply-to' ), " \t<>" ),
				'references'  => array_values( array_unique( $refs ) ),
				'date'        => self::utc_from( array( self::header( $headers, 'date' ), isset( $mail['internaldate'] ) ? (string) $mail['internaldate'] : '' ) ),
				'auth'        => self::dmarc_result( $headers ),
				'html'        => (string) $mail['html'],
				'plain'       => (string) $mail['plain'],
				'truncated'   => ! empty( $mail['cut'] ),
				'attachments' => self::attachments( (array) $mail['parts'] ),
				'uid'         => (int) $mail['uid'],
				'uidvalidity' => (int) $mail['uidvalidity'],
				'size'        => (int) $mail['size'],
			);
		}

		/**
		 * Every address in a To or Cc header.
		 *
		 * @param string $value Header value.
		 * @return array<int, array{email:string,name:string}>
		 */
		public static function address_list( $value ) {
			$out = array();
			foreach ( preg_split( '/,(?=(?:[^"]*"[^"]*")*[^"]*$)/', (string) $value ) as $one ) {
				$a = self::parse_address( $one );
				if ( '' !== $a['email'] ) {
					$out[] = $a;
				}
			}
			return $out;
		}
	}
}
