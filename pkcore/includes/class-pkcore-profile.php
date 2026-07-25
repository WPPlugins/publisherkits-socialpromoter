<?php
/**
 * PK Core - SITE PROFILE contract facade (PKCORE_Profile).
 *
 * One site-level profile, core-owned, stored in the pkcore_profile option and
 * readable by every plugin. This class is a PUBLIC CONTRACT surface
 * (PK-CORE-SPEC-00 section 5): method names, argument shapes and returned key
 * names are stable from v1 and only ever grow additively. Every method is
 * safe to call the moment the class exists - empty/default structures before
 * population, never errors.
 *
 * Field vocabulary v1 (locked keys): sector, audience, description, keywords,
 * house_style { language, tone_notes }, channels, goals, context. Unknown
 * keys are permitted and preserved (forward compatibility).
 *
 * @package PublisherKits\Core
 * @since   0.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'PKCORE_Profile' ) ) {

	/**
	 * Class PKCORE_Profile
	 */
	class PKCORE_Profile {

		/**
		 * Option holding the profile.
		 */
		const OPTION = 'pkcore_profile';

		/**
		 * Contract version. Increments only when methods or locked keys are
		 * ADDED (PK-CORE-SPEC-00 section 11.3).
		 *
		 * @return int
		 */
		public static function contract_version() {
			return 1;
		}

		/**
		 * Default (empty) profile - the locked v1 vocabulary.
		 *
		 * @return array
		 */
		public static function defaults() {
			return array(
				'sector'      => '',
				'audience'    => '',
				'description' => '',
				'keywords'    => array(),
				'house_style' => array(
					'language'   => '',
					'tone_notes' => '',
				),
				'channels'    => array(),
				'goals'       => array(),
				'context'     => '',
			);
		}

		/**
		 * The whole profile, defaults merged, unknown keys preserved.
		 *
		 * @return array
		 */
		public static function all() {
			$stored = get_option( self::OPTION, array() );
			if ( ! is_array( $stored ) ) {
				$stored = array();
			}
			$profile = array_merge( self::defaults(), $stored );
			// house_style is a nested shape; merge its defaults too.
			if ( ! is_array( $profile['house_style'] ) ) {
				$profile['house_style'] = array();
			}
			$profile['house_style'] = array_merge(
				self::defaults()['house_style'],
				$profile['house_style']
			);
			return $profile;
		}

		/**
		 * One profile value.
		 *
		 * @param string $key     Profile key.
		 * @param mixed  $default Returned when the key is absent.
		 * @return mixed
		 */
		public static function get( $key, $default = '' ) {
			$profile = self::all();
			return array_key_exists( $key, $profile ) ? $profile[ $key ] : $default;
		}

		/**
		 * The site's sector.
		 *
		 * @return string
		 */
		public static function get_sector() {
			return (string) self::get( 'sector', '' );
		}

		/**
		 * The SEO/target keyword vocabulary (lower-cased, deduped).
		 *
		 * @return string[]
		 */
		public static function get_keywords() {
			$keywords = self::get( 'keywords', array() );
			return is_array( $keywords ) ? array_values( $keywords ) : array();
		}

		/**
		 * The house style: { language, tone_notes }.
		 *
		 * @return array
		 */
		public static function get_house_style() {
			$style = self::get( 'house_style', array() );
			return is_array( $style ) ? $style : self::defaults()['house_style'];
		}

		/**
		 * The free-text context blob (for AI prompts and summaries).
		 *
		 * @return string
		 */
		public static function get_context() {
			return (string) self::get( 'context', '' );
		}

		/**
		 * Whether any non-default value has been set.
		 *
		 * @return bool
		 */
		public static function is_populated() {
			$stored = get_option( self::OPTION, array() );
			if ( ! is_array( $stored ) || empty( $stored ) ) {
				return false;
			}
			$defaults = self::defaults();
			foreach ( $stored as $key => $value ) {
				if ( ! array_key_exists( $key, $defaults ) ) {
					return true; // Unknown key someone chose to set.
				}
				if ( $value !== $defaults[ $key ] && ! ( '' === $value || array() === $value ) ) {
					return true;
				}
			}
			return false;
		}

		/**
		 * Set one profile value. Last write wins; unknown keys permitted.
		 *
		 * @param string $key   Profile key.
		 * @param mixed  $value Value (sanitised per known key).
		 * @return bool True when stored.
		 */
		public static function set( $key, $value ) {
			return self::set_many( array( (string) $key => $value ) );
		}

		/**
		 * Set several profile values in one write.
		 *
		 * @param array $pairs key => value.
		 * @return bool True when stored.
		 */
		public static function set_many( $pairs ) {
			if ( ! is_array( $pairs ) || empty( $pairs ) ) {
				return false;
			}
			$stored = get_option( self::OPTION, array() );
			if ( ! is_array( $stored ) ) {
				$stored = array();
			}
			$changed = array();
			foreach ( $pairs as $key => $value ) {
				$key = (string) $key;
				if ( '' === $key ) {
					continue;
				}
				$value = self::sanitise( $key, $value );
				if ( ! array_key_exists( $key, $stored ) || $stored[ $key ] !== $value ) {
					$stored[ $key ] = $value;
					$changed[]      = $key;
				}
			}
			if ( empty( $changed ) ) {
				return true; // Nothing to write; not an error.
			}
			update_option( self::OPTION, $stored, false );

			/**
			 * Fires when profile values change.
			 *
			 * @since 0.1.0
			 * @param string[] $changed The keys that changed.
			 * @param array    $profile The full profile after the write.
			 */
			do_action( 'pkcore_profile_updated', $changed, self::all() );
			return true;
		}

		/**
		 * Per-key sanitisation for the locked vocabulary; conservative
		 * pass-through shapes for unknown keys.
		 *
		 * @param string $key   Profile key.
		 * @param mixed  $value Raw value.
		 * @return mixed
		 */
		private static function sanitise( $key, $value ) {
			switch ( $key ) {
				case 'sector':
				case 'description':
				case 'context':
					return sanitize_textarea_field( (string) $value );
				case 'audience':
					$value = sanitize_key( (string) $value );
					return in_array( $value, array( 'b2b', 'b2c', 'mixed' ), true ) ? $value : '';
				case 'keywords':
					return self::sanitise_list( $value, true );
				case 'channels':
				case 'goals':
					return self::sanitise_list( $value, false );
				case 'house_style':
					$value = is_array( $value ) ? $value : array();
					return array(
						'language'   => sanitize_text_field( isset( $value['language'] ) ? (string) $value['language'] : '' ),
						'tone_notes' => sanitize_textarea_field( isset( $value['tone_notes'] ) ? (string) $value['tone_notes'] : '' ),
					);
				default:
					if ( is_array( $value ) ) {
						return map_deep( $value, 'sanitize_text_field' );
					}
					return is_scalar( $value ) ? sanitize_text_field( (string) $value ) : '';
			}
		}

		/**
		 * Sanitise a string list: trim, drop blanks, dedupe.
		 *
		 * @param mixed $value      Raw value (array or newline/comma string).
		 * @param bool  $lower_case Lower-case entries (keywords are stored
		 *                          lower-cased per the contract).
		 * @return string[]
		 */
		private static function sanitise_list( $value, $lower_case ) {
			if ( is_string( $value ) ) {
				$value = preg_split( '/[\r\n,]+/', $value );
			}
			if ( ! is_array( $value ) ) {
				return array();
			}
			$out = array();
			foreach ( $value as $entry ) {
				$entry = sanitize_text_field( trim( (string) $entry ) );
				if ( '' === $entry ) {
					continue;
				}
				if ( $lower_case ) {
					$entry = strtolower( $entry );
				}
				$out[] = $entry;
			}
			return array_values( array_unique( $out ) );
		}
	}
}
