<?php
/**
 * PK Core - TEMPORARY legacy-profile migration shim.
 *
 * Before the core existed, profile-ish facts accumulated in a handful of
 * shared and per-plugin options: the ownerless publisherkits_site_profile
 * (Insight Engine / SocialPromoter), publisherkits_site_context,
 * publisherkits_seo_keywords, and EmailBuilder's Writing language / House
 * style notes. This shim carries them into the core Site Profile ONCE, so
 * the operator does not re-type what the estate already knows:
 *
 *   - Form PREFILL: the setup wizard and the Site Profile page render
 *     still-empty fields with the legacy values, so the operator reviews
 *     and confirms before anything becomes canonical (nothing is written
 *     silently).
 *   - FINISH CARRY-OVER: fields the wizard has no inputs for (house style,
 *     keywords, context) are listed on the wizard's final step and written
 *     when the operator clicks "Finish setup".
 *
 * Fields that already hold a value are NEVER overwritten, so once the
 * profile is populated this whole class is inert.
 *
 * REMOVAL NOTE (deliberate): this is a single-estate, one-time migration -
 * there are no external legacy users. Once the estate's live sites carry a
 * populated core profile, delete this file and its three call sites:
 * the require in class-pkcore-core.php, the with_defaults()/pending()
 * calls in class-pkcore-wizard.php, and the with_defaults() call in
 * class-pkcore-admin.php.
 *
 * @package PublisherKits\Core
 * @since   0.5.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'PKCORE_Legacy_Profile' ) ) {

	/**
	 * Class PKCORE_Legacy_Profile
	 */
	class PKCORE_Legacy_Profile {

		/**
		 * Legacy goal vocabulary (Insight Engine / SocialPromoter) mapped onto
		 * the core's goal vocabulary.
		 *
		 * @return array<string,string>
		 */
		private static function goal_map() {
			return array(
				'advertising'        => 'monetise',
				'advertiser_results' => 'monetise',
				'leads_enquiries'    => 'monetise',
				'ecommerce'          => 'monetise',
				'donations'          => 'monetise',
				'organic_traffic'    => 'grow',
				'email_subscribers'  => 'grow',
				'brand_awareness'    => 'grow',
				'community'          => 'grow',
				'events'             => 'grow',
				'education'          => 'improve-content',
			);
		}

		/**
		 * The legacy values available on this site, in core-profile shape.
		 * Empty entries are omitted.
		 *
		 * @return array
		 */
		public static function sources() {
			$out = array();

			// Ownerless shared profile (Insight Engine / SocialPromoter).
			$legacy = get_option( 'publisherkits_site_profile', array() );
			$legacy = is_array( $legacy ) ? $legacy : array();

			$description = isset( $legacy['site_description'] ) ? trim( (string) $legacy['site_description'] ) : '';
			if ( '' !== $description ) {
				$out['description'] = $description;
			}

			// Context: the ownerless shared site-context option (written by the
			// Classifier's "Publication context" field and read by several
			// plugins' AI prompts - typically a paragraph of tone/coverage, so
			// it maps to the free-text context blob, NOT the short sector
			// line) composed with the legacy audience description.
			$bits         = array();
			$site_context = trim( (string) get_option( 'publisherkits_site_context', '' ) );
			if ( '' !== $site_context ) {
				$bits[] = $site_context;
			}
			$audience_desc = isset( $legacy['audience_description'] ) ? trim( (string) $legacy['audience_description'] ) : '';
			if ( '' !== $audience_desc ) {
				$bits[] = 'Audience: ' . $audience_desc;
			}
			if ( ! empty( $bits ) ) {
				$out['context'] = implode( "\n", $bits );
			}

			$goals = array();
			$map   = self::goal_map();
			$raw   = array_merge(
				array( isset( $legacy['primary_goal'] ) ? (string) $legacy['primary_goal'] : '' ),
				array_map( 'strval', isset( $legacy['secondary_goals'] ) && is_array( $legacy['secondary_goals'] ) ? $legacy['secondary_goals'] : array() )
			);
			foreach ( $raw as $goal ) {
				if ( isset( $map[ $goal ] ) ) {
					$goals[] = $map[ $goal ];
				}
			}
			$goals = array_values( array_unique( $goals ) );
			if ( ! empty( $goals ) ) {
				$out['goals'] = $goals;
			}

			// Ownerless shared SEO keywords (primary + secondary).
			$seo = get_option( 'publisherkits_seo_keywords', array() );
			$seo = is_array( $seo ) ? $seo : array();
			$keywords = array_filter( array_map(
				static function ( $keyword ) {
					return trim( (string) $keyword );
				},
				array_merge(
					isset( $seo['primary'] ) && is_array( $seo['primary'] ) ? $seo['primary'] : array(),
					isset( $seo['secondary'] ) && is_array( $seo['secondary'] ) ? $seo['secondary'] : array()
				)
			) );
			if ( ! empty( $keywords ) ) {
				$out['keywords'] = array_values( $keywords );
			}

			// EmailBuilder's Writing language / House style notes. Reading a
			// sibling plugin's options from here is deliberate shim behaviour
			// (single-estate migration), not a pattern to copy.
			$language   = trim( (string) get_option( 'pkemb_ai_language', '' ) );
			$tone_notes = trim( (string) get_option( 'pkemb_ai_house_style', '' ) );
			if ( '' !== $language || '' !== $tone_notes ) {
				$out['house_style'] = array(
					'language'   => $language,
					'tone_notes' => $tone_notes,
				);
			}

			return $out;
		}

		/**
		 * Legacy values for profile fields that are still empty: what a
		 * migration would actually change. Empty when the profile is already
		 * populated field-by-field (the shim goes inert naturally).
		 *
		 * @return array Map profile-key => value to carry over.
		 */
		public static function pending() {
			$profile = PKCORE_Profile::all();
			$pending = array();

			foreach ( self::sources() as $key => $value ) {
				$current = isset( $profile[ $key ] ) ? $profile[ $key ] : '';

				if ( 'house_style' === $key ) {
					$style   = is_array( $current ) ? $current : array();
					$merged  = array(
						'language'   => isset( $style['language'] ) ? trim( (string) $style['language'] ) : '',
						'tone_notes' => isset( $style['tone_notes'] ) ? trim( (string) $style['tone_notes'] ) : '',
					);
					$changed = false;
					foreach ( array( 'language', 'tone_notes' ) as $sub ) {
						if ( '' === $merged[ $sub ] && '' !== $value[ $sub ] ) {
							$merged[ $sub ] = $value[ $sub ];
							$changed        = true;
						}
					}
					if ( $changed ) {
						$pending['house_style'] = $merged;
					}
					continue;
				}

				$empty = is_array( $current ) ? empty( $current ) : ( '' === trim( (string) $current ) );
				if ( $empty ) {
					$pending[ $key ] = $value;
				}
			}

			return $pending;
		}

		/**
		 * A profile array with still-empty fields filled from the legacy
		 * sources - for FORM PREFILL only (the operator reviews and saves;
		 * nothing is written here).
		 *
		 * @param array $profile PKCORE_Profile::all().
		 * @return array
		 */
		public static function with_defaults( $profile ) {
			foreach ( self::pending() as $key => $value ) {
				$profile[ $key ] = $value;
			}
			return $profile;
		}

		/**
		 * Write every still-pending legacy value to the profile. Called when
		 * the operator clicks "Finish setup" on the wizard, after its final
		 * step has disclosed exactly what will be carried over.
		 *
		 * @return array The values that were written (empty when none).
		 */
		public static function apply_pending() {
			$pending = self::pending();
			if ( ! empty( $pending ) ) {
				PKCORE_Profile::set_many( $pending );
			}
			return $pending;
		}
	}
}
