<?php
/**
 * A small raw-MIME reader (PK Core 0.9.29, moved from NewsDesk).
 *
 * The IMAP channel never needs this for ordinary mail (the server hands over
 * the structure and the parts). It exists for a message ATTACHED to another
 * message - a forward sent "as attachment" (.eml, message/rfc822) - whose
 * insides arrive as one block of bytes. It also lets the same message
 * builder run over a saved .eml file, which is how the forwarding rules are
 * tested against real mail.
 *
 * Read-only and bounded: depth and part count are capped, nothing is
 * written anywhere.
 *
 * @package PublisherKits\Core
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'PKCORE_Mime' ) ) {

	/**
	 * Class PKCORE_Mime
	 */
	class PKCORE_Mime {

		/**
		 * Deepest multipart nesting followed.
		 */
		const MAX_DEPTH = 8;

		/**
		 * Most leaf parts returned.
		 */
		const MAX_PARTS = 60;

		/**
		 * Split a raw message into its header block and leaf parts.
		 *
		 * Parts use the same keys as PKCORE_Mail::flatten() (section,
		 * type, subtype, params, id, encoding, size, disposition, filename) plus
		 * 'body' (the still transfer-encoded bytes). An attached message
		 * (message/rfc822) is one leaf; its body is the whole attached message.
		 *
		 * @param string $raw Raw RFC 5322 message.
		 * @return array{header:string, parts:array[]}
		 */
		public static function parse( $raw ) {
			list( $header, $body ) = self::split( (string) $raw );
			$parts                 = array();
			self::walk( $header, $body, '', 0, $parts );
			return array(
				'header' => $header,
				'parts'  => $parts,
			);
		}

		/**
		 * Header block and body of an entity.
		 *
		 * @param string $raw Entity bytes.
		 * @return string[] { header, body }
		 */
		public static function split( $raw ) {
			$raw = (string) $raw;
			if ( preg_match( '/\r?\n\r?\n/', $raw, $m, PREG_OFFSET_CAPTURE ) ) {
				$at = (int) $m[0][1];
				return array( substr( $raw, 0, $at ), substr( $raw, $at + strlen( $m[0][0] ) ) );
			}
			return array( $raw, '' );
		}

		/**
		 * Walk one entity.
		 *
		 * @param string  $header  Entity header block.
		 * @param string  $body    Entity body.
		 * @param string  $section IMAP-style section number ('' = top).
		 * @param int     $depth   Nesting depth.
		 * @param array[] $parts   Out: leaf parts.
		 */
		private static function walk( $header, $body, $section, $depth, &$parts ) {
			if ( count( $parts ) >= self::MAX_PARTS ) {
				return;
			}
			$headers = PKCORE_Mail::parse_headers( $header );
			$ctype   = self::header_params( PKCORE_Mail::header( $headers, 'content-type' ) );
			$type    = '' !== $ctype['value'] ? $ctype['value'] : 'text/plain';
			$slash   = strpos( $type, '/' );
			$main    = false === $slash ? $type : substr( $type, 0, $slash );
			$sub     = false === $slash ? '' : substr( $type, $slash + 1 );

			if ( 'multipart' === $main && ! empty( $ctype['params']['boundary'] ) && $depth < self::MAX_DEPTH ) {
				$index = 0;
				foreach ( self::children( $body, (string) $ctype['params']['boundary'] ) as $child ) {
					++$index;
					list( $child_header, $child_body ) = self::split( $child );
					self::walk( $child_header, $child_body, '' === $section ? (string) $index : $section . '.' . $index, $depth + 1, $parts );
				}
				return;
			}

			$disp     = self::header_params( PKCORE_Mail::header( $headers, 'content-disposition' ) );
			$filename = '';
			foreach ( array( $disp['params'], $ctype['params'] ) as $source ) {
				foreach ( array( 'filename', 'name' ) as $key ) {
					if ( '' === $filename && ! empty( $source[ $key ] ) ) {
						$filename = (string) $source[ $key ];
					}
				}
			}

			$parts[] = array(
				'section'     => '' === $section ? '1' : $section,
				'type'        => $main,
				'subtype'     => $sub,
				'params'      => $ctype['params'],
				'id'          => trim( PKCORE_Mail::header( $headers, 'content-id' ) ),
				'encoding'    => strtolower( trim( PKCORE_Mail::header( $headers, 'content-transfer-encoding' ) ) ),
				'size'        => strlen( $body ),
				'disposition' => $disp['value'],
				'filename'    => sanitize_text_field( str_replace( array( '/', '\\' ), '_', PKCORE_Mail::decode_words( $filename ) ) ),
				'body'        => $body,
			);
		}

		/**
		 * Bodies of a multipart entity's children.
		 *
		 * @param string $body     Multipart body.
		 * @param string $boundary Boundary.
		 * @return string[]
		 */
		private static function children( $body, $boundary ) {
			$delimiter = '--' . $boundary;
			$lines     = preg_split( "/\r?\n/", (string) $body );
			$children  = array();
			$current   = null;
			foreach ( $lines as $line ) {
				$trimmed = rtrim( $line );
				if ( $trimmed === $delimiter . '--' ) {
					if ( null !== $current ) {
						$children[] = implode( "\n", $current );
					}
					$current = null;
					break;
				}
				if ( $trimmed === $delimiter ) {
					if ( null !== $current ) {
						$children[] = implode( "\n", $current );
					}
					$current = array();
					continue;
				}
				if ( null !== $current ) {
					$current[] = $line;
				}
			}
			if ( null !== $current && $current ) {
				$children[] = implode( "\n", $current ); // Unterminated: keep what arrived.
			}
			return $children;
		}

		/**
		 * Split a structured header value: 'text/html; charset="utf-8"'.
		 *
		 * @param string $value Header value.
		 * @return array{value:string, params:array<string,string>}
		 */
		public static function header_params( $value ) {
			$value  = (string) $value;
			$params = array();
			$first  = strtolower( trim( (string) strtok( $value, ';' ) ) );
			if ( preg_match_all( '/;\s*([A-Za-z0-9_\-\*]+)\s*=\s*("((?:[^"\\\\]|\\\\.)*)"|[^;\s]*)/', $value, $matches, PREG_SET_ORDER ) ) {
				foreach ( $matches as $m ) {
					$key = strtolower( $m[1] );
					$val = isset( $m[3] ) && '' !== $m[3] ? stripslashes( $m[3] ) : trim( $m[2], '"' );
					// RFC 2231 extended value: charset'lang'percent-encoded.
					if ( '*' === substr( $key, -1 ) ) {
						$key    = substr( $key, 0, -1 );
						$pieces = explode( "'", $val, 3 );
						$val    = 3 === count( $pieces ) ? rawurldecode( $pieces[2] ) : rawurldecode( $val );
					}
					$params[ $key ] = $val;
				}
			}
			return array(
				'value'  => $first,
				'params' => $params,
			);
		}
	}
}
