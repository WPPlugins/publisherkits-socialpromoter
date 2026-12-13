<?php
/**
 * PK Core - who reads the Site Profile, and what they do with it.
 *
 * The consumer matrix as DATA, so the Site Profile screen can tell the operator
 * which installed plugins each answer actually feeds, and what an answer would
 * unlock in a plugin they have not installed.
 *
 * WHY THIS IS DATA AND NOT PROSE ON THE PAGE. The panel is generated from this
 * map, so it is self-policing: a question that feeds nothing displays nothing,
 * which surfaces a dead question the moment it appears instead of letting it sit
 * there for a year. That is the failure this whole module exists to undo -
 * eleven capture surfaces accumulated because nothing ever showed that a field
 * had stopped earning its place.
 *
 * MEASURED VERSUS INTENDED. `consumes` is what a plugin reads TODAY - directly,
 * or through PKCORE_Mirror into a legacy option it already reads. `planned` is
 * what it is meant to read once built. ONLY `consumes` drives the panel.
 *
 * The split exists because the first draft of this file did not have it: every
 * v2 key was listed as consumed on the day it was created, when nothing read any
 * of them. The panel would have told the operator that `exclusions` feeds TagWise
 * and the Classifier, which was simply false - and false in the most damaging
 * direction, because it would have reported an answer as doing work while the
 * gap it was supposed to close stayed open. The rule below was already written
 * in this file at the time. Writing a rule is not keeping it.
 *
 * KEEPING IT HONEST. Entries here are derived from measured reads
 * (PK-CORE-SPEC-02 section 1), not from what a plugin might plausibly want.
 * Adding a key to a consumer's list without a real read is how the panel starts
 * lying, and a panel that overstates is worse than no panel - it tells the
 * operator their answer is doing work when it is not.
 *
 * @package PublisherKits\Core
 * @since   0.10.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'PKCORE_Consumers' ) ) {

	/**
	 * Class PKCORE_Consumers
	 *
	 * @since 0.10.0
	 */
	class PKCORE_Consumers {

		/**
		 * Detected active handles, per request.
		 *
		 * @var array<string,bool>|null
		 */
		private static $active = null;

		/**
		 * The matrix.
		 *
		 * `file`     the FREE basename. The premium variant is derived, never
		 *            hand-listed - see is_active().
		 * `consumes` profile keys this plugin actually reads.
		 * `blurb`    what it does with them, for a plugin that is not installed.
		 *
		 * @return array
		 */
		public static function all() {
			return self::filtered( self::built_in() );
		}

		/**
		 * The registry, after plugins have been allowed to add themselves.
		 *
		 * WHY THIS IS A FILTER AND NOT A LONGER LIST. The built-in list names ten
		 * plugins and omitted five that are live in the estate - GuideDesk,
		 * Publisher Tools, PluginTidy, NewsletterBuilder and PageSkin. A plugin
		 * that reads a profile field and is not named here cannot say so, and the
		 * page cannot tell an owner which answers that plugin depends on.
		 *
		 * Lengthening the list would fix those five and leave the sixth broken,
		 * which is the shape of defect this estate keeps finding. Core should not
		 * need to know every plugin's name to report it honestly.
		 *
		 * An entry must carry label/file/url/blurb/consumes; `planned` is
		 * optional. A filtered entry CANNOT overwrite a built-in handle - core's
		 * own description of its own plugins stays authoritative, so a third
		 * party cannot rewrite what Insight Engine claims to read.
		 *
		 * @since 0.9.25
		 * @param array $built_in The core-owned registry.
		 * @return array<string,array>
		 */
		private static function filtered( array $built_in ) {
			/**
			 * Filter: register a plugin as a Site Profile consumer.
			 *
			 * @since 0.9.25
			 * @param array $consumers handle => array{label,file,url,blurb,consumes,planned}.
			 */
			$extra = apply_filters( 'pkcore_profile_consumers', array() );
			if ( ! is_array( $extra ) ) {
				return $built_in;
			}

			foreach ( $extra as $handle => $spec ) {
				$handle = sanitize_key( (string) $handle );

				if ( '' === $handle || isset( $built_in[ $handle ] ) || ! is_array( $spec ) ) {
					continue; // No handle, or shadowing a core-owned entry.
				}
				foreach ( array( 'label', 'file', 'url', 'blurb' ) as $required ) {
					if ( empty( $spec[ $required ] ) || ! is_string( $spec[ $required ] ) ) {
						continue 2;
					}
				}
				if ( empty( $spec['consumes'] ) || ! is_array( $spec['consumes'] ) ) {
					continue; // A consumer that consumes nothing is not a consumer.
				}

				$built_in[ $handle ] = array(
					'label'    => sanitize_text_field( $spec['label'] ),
					'file'     => (string) $spec['file'],
					'url'      => esc_url_raw( $spec['url'] ),
					'blurb'    => sanitize_text_field( $spec['blurb'] ),
					'consumes' => array_values( array_filter( array_map( 'strval', $spec['consumes'] ) ) ),
					'planned'  => isset( $spec['planned'] ) && is_array( $spec['planned'] )
						? array_values( array_filter( array_map( 'strval', $spec['planned'] ) ) )
						: array(),
				);
			}

			return $built_in;
		}

		/**
		 * The core-owned registry.
		 *
		 * @return array<string,array>
		 */
		private static function built_in() {
			return array(
				'insight-engine'          => array(
					'label'    => __( 'Insight Engine', 'publisherkits-socialpromoter' ),
					'file'     => 'publisherkits-insight-engine/publisherkits-insight-engine.php',
					'url'      => 'https://publisherkits.com/insight-engine',
					'blurb'    => __( 'Audits the publication against what you say it is, and reports where the two differ.', 'publisherkits-socialpromoter' ),
					'consumes' => array( 'description', 'site_type', 'audience_readers', 'primary_goal', 'secondary_goals', 'keywords', 'capacity' ),
					'planned'  => array( 'topics_declared', 'exclusions', 'peers', 'formats', 'commercial_model', 'audience_buyers', 'targets', 'commercial_targets', 'ideal', 'vision_notes', 'editorial_rules', 'channels', 'highest_value_audience' ),				),
				'socialpromoter'          => array(
					'label'    => __( 'SocialPromoter', 'publisherkits-socialpromoter' ),
					'file'     => 'publisherkits-socialpromoter/publisherkits-socialpromoter.php',
					'url'      => 'https://publisherkits.com/socialpromoter',
					'blurb'    => __( 'Writes social copy framed for your readers, in your house style.', 'publisherkits-socialpromoter' ),
					'consumes' => array( 'description', 'sector', 'audience_readers', 'primary_goal', 'secondary_goals', 'keywords', 'house_style', 'context', 'highest_value_audience' ),
					'planned'  => array( 'editorial_rules', 'topics_declared', 'exclusions', 'channels', 'audience_buyers', 'ideal' ),				),
				'excerptbuilder'          => array(
					'label'    => __( 'ExcerptBuilder', 'publisherkits-socialpromoter' ),
					'file'     => 'publisherkits-excerptbuilder/publisherkits-excerptbuilder.php',
					'url'      => 'https://publisherkits.com/excerptbuilder',
					'blurb'    => __( 'Writes excerpts aimed at the readers you describe, for the goal you set.', 'publisherkits-socialpromoter' ),
					'consumes' => array( 'description', 'site_type', 'audience_readers', 'primary_goal', 'highest_value_audience', 'keywords' ),
					'planned'  => array( 'editorial_rules', 'exclusions', 'topics_declared', 'sector' ),				),
				'emailbuilder'            => array(
					'label'    => __( 'EmailBuilder', 'publisherkits-socialpromoter' ),
					'file'     => 'publisherkits-email-builder/publisherkits-email-builder.php',
					'url'      => 'https://publisherkits.com/emailbuilder',
					'blurb'    => __( 'Writes newsletter copy in your language and house style.', 'publisherkits-socialpromoter' ),
					'consumes' => array( 'audience_readers', 'house_style' ),
					'planned'  => array( 'editorial_rules', 'description', 'sector', 'topics_declared', 'channels', 'primary_goal', 'highest_value_audience' ),				),
				'tagwise'                 => array(
					'label'    => __( 'TagWise', 'publisherkits-socialpromoter' ),
					'file'     => 'publisherkits-tagwise/tagwise.php',
					'url'      => 'https://publisherkits.com/tagwise',
					'blurb'    => __( 'Grounds tag suggestions in your sector and target vocabulary, and avoids what you do not cover.', 'publisherkits-socialpromoter' ),
					'consumes' => array( 'sector', 'keywords', 'house_style' ),
					'planned'  => array( 'topics_declared', 'exclusions', 'editorial_rules', 'description' ),				),
				'classifier'              => array(
					'label'    => __( 'Content Classifier', 'publisherkits-socialpromoter' ),
					'file'     => 'publisherkits-content-classifier/publisherkits-content-classifier.php',
					'url'      => 'https://publisherkits.com/classifier',
					'blurb'    => __( 'Anchors classification in your sector and publication context, and measures coverage against your declared topics.', 'publisherkits-socialpromoter' ),
					'consumes' => array( 'sector', 'context' ),
					'planned'  => array( 'topics_declared', 'exclusions', 'formats', 'description', 'audience_readers' ),				),
				'es-intelligence'         => array(
					'label'    => __( 'ES Intelligence', 'publisherkits-socialpromoter' ),
					'file'     => 'publisherkits-es-intelligence/publisherkits-es-intelligence.php',
					'url'      => 'https://publisherkits.com/es-intelligence',
					'blurb'    => __( 'Frames engagement reporting for your publication and what your advertisers buy.', 'publisherkits-socialpromoter' ),
					'consumes' => array( 'context' ),
					'planned'  => array( 'audience_buyers', 'commercial_model', 'commercial_targets', 'description', 'sector', 'audience_readers', 'primary_goal', 'editorial_rules', 'highest_value_audience' ),				),
				'competitor-intelligence' => array(
					'label'    => __( 'Competitor Intelligence', 'publisherkits-socialpromoter' ),
					'file'     => 'publisherkits-competitor-intelligence/publisherkits-competitor-intelligence.php',
					'url'      => 'https://publisherkits.com/competitor-intelligence',
					'blurb'    => __( 'Compares the peers you name against the ones it measures.', 'publisherkits-socialpromoter' ),
					'consumes' => array( 'sector', 'peers' ),
					'planned'  => array( 'audience_buyers', 'topics_declared', 'description', 'commercial_model' ),				),
				'newsdesk'                => array(
					'label'    => __( 'Newsdesk', 'publisherkits-socialpromoter' ),
					'file'     => 'publisherkits-newsdesk/publisherkits-newsdesk.php',
					'url'      => 'https://publisherkits.com/newsdesk',
					'blurb'    => __( 'Judges incoming stories against the topics and readers you describe.', 'publisherkits-socialpromoter' ),
					// 0.9.27: what NewsDesk 1.3.0-dev.2 actually reads (PKND_Profile:
					// core_audience(), get_core(), declared_topics()). topics_declared
					// drives its scoring topics; see 06-Docs-and-Specs/
					// pkcore-proposal-newsdesk-consumers-registry-2026-11-14.md.
					// 0.9.28: + keywords - NewsDesk 1.3.0-dev.4 offers the site's target
					// search phrases to the AI when it writes a draft's focus keyphrase
					// and meta description (PKND_SEO::site_keywords(), Yoast / Rank Math).
					'consumes' => array( 'description', 'sector', 'audience_readers', 'highest_value_audience', 'exclusions', 'topics_declared', 'keywords' ),
					'planned'  => array( 'editorial_rules', 'audience_other', 'primary_goal' ),
				),
				'biobuilder'              => array(
					'label'    => __( 'BioBuilder', 'publisherkits-socialpromoter' ),
					'file'     => 'publisherkits-biobuilder/publisherkits-biobuilder.php',
					'url'      => 'https://publisherkits.com/biobuilder',
					'blurb'    => __( 'Writes author biographies that place each writer in your publication.', 'publisherkits-socialpromoter' ),
					'consumes' => array( 'description' ),
					'planned'  => array( 'sector', 'audience_readers', 'editorial_rules', 'site_type' ),				),
			);
		}

		/**
		 * Every basename a handle may legitimately be installed under.
		 *
		 * Freemius installs a premium build into a DIFFERENT DIRECTORY - the
		 * folder gains a `-premium` suffix, the filename does not change. Derived
		 * rather than hand-listed, because hand-listing is exactly what failed in
		 * Insight Engine's own registry: it keyed on the free basename only, and
		 * on four of five estate sites reported the Classifier "not installed"
		 * while its premium build was active and answering. Every check gated on
		 * that handle silently could not run.
		 *
		 * @param string $file Registered basename.
		 * @return string[]
		 */
		private static function candidate_files( $file ) {
			$out   = array( $file );
			$slash = strpos( $file, '/' );
			if ( false === $slash ) {
				return $out;
			}
			$dir  = substr( $file, 0, $slash );
			$rest = substr( $file, $slash );
			if ( '-premium' !== substr( $dir, -8 ) ) {
				$out[] = $dir . '-premium' . $rest;
			}
			return $out;
		}

		/**
		 * Whether a consumer is active on this site.
		 *
		 * @param string $handle Consumer handle.
		 * @return bool
		 */
		public static function is_active( $handle ) {
			if ( null === self::$active ) {
				if ( ! function_exists( 'is_plugin_active' ) ) {
					require_once ABSPATH . 'wp-admin/includes/plugin.php';
				}
				self::$active = array();
				foreach ( self::all() as $key => $spec ) {
					$found = false;
					foreach ( self::candidate_files( $spec['file'] ) as $candidate ) {
						if ( is_plugin_active( $candidate ) ) {
							$found = true;
							break;
						}
					}
					self::$active[ $key ] = $found;
				}
			}
			$handle = (string) $handle;

			// A HANDLE THE CACHE HAS NEVER SEEN IS NOT AN INACTIVE HANDLE.
			//
			// The cache is built once, from whatever all() returned at that
			// moment. Since 0.9.25 the registry is filterable, so a plugin that
			// registers itself AFTER the first is_active() call - a later hook, a
			// lazily-loaded admin screen - was absent from the cache and read as
			// inactive for the remainder of the request. It would have shown as
			// "would also be used by" on a site where it was installed and
			// running, which is a worse lie than the bug this release fixes.
			//
			// Found by a test that activated a filtered consumer after a first
			// lookup. Resolve the miss instead of defaulting it to false.
			if ( ! array_key_exists( $handle, self::$active ) ) {
				$all = self::all();
				if ( ! isset( $all[ $handle ] ) ) {
					return false; // Genuinely not a registered consumer.
				}
				$found = false;
				foreach ( self::candidate_files( $all[ $handle ]['file'] ) as $candidate ) {
					if ( is_plugin_active( $candidate ) ) {
						$found = true;
						break;
					}
				}
				self::$active[ $handle ] = $found;
			}

			return ! empty( self::$active[ $handle ] );
		}

		/**
		 * Forget the active-plugin cache. Tests only; nothing in production
		 * changes the plugin set mid-request.
		 *
		 * @since 0.9.25
		 * @return void
		 */
		public static function flush_active_cache() {
			self::$active = null;
		}

		/**
		 * Installed consumers that read a given profile key.
		 *
		 * Drives the "this feeds" line under each question.
		 *
		 * @param string $key Profile key.
		 * @return array<string,string> handle => label.
		 */
		public static function feeds( $key ) {
			$out = array();
			foreach ( self::all() as $handle => $spec ) {
				if ( in_array( (string) $key, $spec['consumes'], true ) && self::is_active( $handle ) ) {
					$out[ $handle ] = $spec['label'];
				}
			}

			// A CONTRIBUTED QUESTION'S CONTRIBUTOR IS A CONSUMER, BY DEFINITION.
			//
			// Both this method and could_feed() iterate the registry above, so a
			// question added through `pkcore_profile_questions` matched NEITHER and
			// the page rendered "Not currently used by any PublisherKits plugin"
			// on a question whose only reason for existing is that the plugin that
			// added it reads it. Measured 11 Oct 2026 on a live site, where a
			// contributed readers-country question said exactly that.
			//
			// Fixing it by adding GuideDesk to the registry would have repaired
			// that one field and left the next contributed question broken. A
			// plugin does not add a question it does not read, so the attribution
			// is derivable and should never need registering.
			$contributed = self::contributor_of( $key );
			if ( '' !== $contributed && ! isset( $out[ $contributed ] ) ) {
				$out[ $contributed ] = self::contributor_label( $contributed );
			}

			return $out;
		}

		/**
		 * The plugin handle that contributed a question, or '' for a core key.
		 *
		 * @since 0.9.25
		 * @param string $key Profile key.
		 * @return string
		 */
		private static function contributor_of( $key ) {
			if ( ! class_exists( 'PKCORE_Questions' ) ) {
				return '';
			}
			$contributed = PKCORE_Questions::contributed();
			if ( empty( $contributed[ $key ]['plugin'] ) ) {
				return '';
			}
			return sanitize_key( (string) $contributed[ $key ]['plugin'] );
		}

		/**
		 * Display name for a contributor: its registry label if it has one, its
		 * own handle otherwise. A contributor need not be in the registry - that
		 * is the whole point of deriving this.
		 *
		 * @since 0.9.25
		 * @param string $handle Plugin handle.
		 * @return string
		 */
		private static function contributor_label( $handle ) {
			$all = self::all();
			if ( ! empty( $all[ $handle ]['label'] ) ) {
				return $all[ $handle ]['label'];
			}
			return ucwords( str_replace( array( '-', '_' ), ' ', $handle ) );
		}

		/**
		 * Consumers that WOULD read a given key but are not installed.
		 *
		 * Drives honest promotional copy: it is the same matrix, so it can only
		 * describe a capability the plugin genuinely has.
		 *
		 * @param string $key Profile key.
		 * @return array handle => array{label,blurb,url}.
		 */
		public static function could_feed( $key ) {
			$out = array();
			foreach ( self::all() as $handle => $spec ) {
				// `planned` counts here as well as `consumes`. It did not, and the
				// gap showed up the moment a v2 key was added: six plugins intend
				// to read highest_value_audience, none reads it yet, so on a site
				// where those plugins are not installed the question rendered
				// "Not currently used by any PublisherKits plugin" - the exact
				// discouraging state the third state was introduced to remove.
				// A plugin that plans to read a key genuinely WOULD use it, which
				// is what this line is for.
				$wanted = array_merge( $spec['consumes'], isset( $spec['planned'] ) ? $spec['planned'] : array() );
				if ( in_array( (string) $key, $wanted, true ) && ! self::is_active( $handle ) ) {
					$out[ $handle ] = array(
						'label' => $spec['label'],
						'blurb' => $spec['blurb'],
						'url'   => $spec['url'],
					);
				}
			}
			return $out;
		}

		/**
		 * Installed consumers that INTEND to read a key but do not yet.
		 *
		 * A third state, and it earns its place. Rendering the page against a
		 * real site showed TWELVE of twenty-two questions displaying "not used by
		 * any plugin" - including `exclusions` and `topics_declared`, the two the
		 * whole gap-reporting case rests on. Every one of them is a v2 key with
		 * no reader YET.
		 *
		 * "Not used" is true but corrosive: it tells the operator that more than
		 * half the form is pointless, and they would be right to stop filling it
		 * in. "Will be used by X" is a different claim and an honest one, PROVIDED
		 * the plan is real - which is why this reads from `planned`, a list that
		 * only gets an entry when a specific plugin is actually going to read it.
		 *
		 * It must never be conflated with feeds(). A key that is merely planned
		 * has no path to any consumer today, and the gap it is meant to close
		 * stays open until one is built.
		 *
		 * @param string $key Profile key.
		 * @return array<string,string> handle => label.
		 */
		public static function planned_for( $key ) {
			$out = array();
			foreach ( self::all() as $handle => $spec ) {
				$planned = isset( $spec['planned'] ) ? (array) $spec['planned'] : array();
				if ( in_array( (string) $key, $planned, true ) && self::is_active( $handle ) ) {
					$out[ $handle ] = $spec['label'];
				}
			}
			return $out;
		}

		/**
		 * Keys a consumer reads that are still EMPTY in the profile.
		 *
		 * This is what a new install should ask about: never re-collect an
		 * answered question, only surface the gaps that plugin actually cares
		 * about.
		 *
		 * @param string $handle Consumer handle.
		 * @return string[] Profile keys.
		 */
		public static function unanswered_for( $handle ) {
			$all = self::all();
			if ( ! isset( $all[ (string) $handle ] ) ) {
				return array();
			}
			$profile = PKCORE_Profile::all();
			$gaps    = array();
			foreach ( $all[ (string) $handle ]['consumes'] as $key ) {
				if ( self::is_empty_value( isset( $profile[ $key ] ) ? $profile[ $key ] : '' ) ) {
					$gaps[] = $key;
				}
			}
			return $gaps;
		}

		/**
		 * Whether a profile value counts as unanswered.
		 *
		 * Nested shapes are empty only when EVERY leaf is empty - a reader
		 * description with no seniority ticked is answered, not blank.
		 *
		 * @param mixed $value Value.
		 * @return bool
		 */
		private static function is_empty_value( $value ) {
			if ( is_array( $value ) ) {
				foreach ( $value as $leaf ) {
					if ( ! self::is_empty_value( $leaf ) ) {
						return false;
					}
				}
				return true;
			}
			return ( '' === trim( (string) $value ) || '0' === (string) $value );
		}
	}
}
