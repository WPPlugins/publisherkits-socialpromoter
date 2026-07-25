<?php
/**
 * PK Core - the single, core-owned first-run wizard.
 *
 * One wizard for the whole suite (never one popup per plugin), WooCommerce
 * style: shown once, dismissable, optional, never blocks anything. It does
 * triple duty: onboard, POPULATE THE PROFILE, and surface relevant tools.
 *
 * WP.org guardrails baked in (PK-CORE-SPEC-00 / brief section 7b):
 *  - one-time, dismissable notice; never recurring, never blocking;
 *  - every question is a GENUINE setup question stored as profile data;
 *  - recommendations are mapped to answers, surfaced once at the final step;
 *  - the only Pro mention is the value-anchored line at the topic step.
 *
 * Recommendation registry: plugins register via the 'pkcore_recommendations'
 * filter - array entries { id, label, description, url, match } where match
 * is profile-key => required value(s). New plugins plug in without editing
 * the core.
 *
 * @package PublisherKits\Core
 * @since   0.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'PKCORE_Wizard' ) ) {

	/**
	 * Class PKCORE_Wizard
	 */
	class PKCORE_Wizard {

		/**
		 * Options marking wizard state.
		 */
		const OPTION_DONE      = 'pkcore_wizard_done';
		const OPTION_DISMISSED = 'pkcore_wizard_dismissed';

		/**
		 * Page slug.
		 */
		const SLUG = 'publisherkits-setup';

		/**
		 * Hook everything. Called once by PKCORE_Core when is_admin().
		 *
		 * @return void
		 */
		public static function init() {
			add_action( 'admin_menu', array( __CLASS__, 'register_page' ), 10 );
			add_action( 'admin_notices', array( __CLASS__, 'maybe_notice' ) );
			add_action( 'admin_post_pkcore_wizard_step', array( __CLASS__, 'handle_step' ) );
			add_action( 'admin_post_pkcore_wizard_dismiss', array( __CLASS__, 'handle_dismiss' ) );
		}

		/**
		 * Register the Setup page under the shared PublisherKits menu.
		 *
		 * @return void
		 */
		public static function register_page() {
			add_submenu_page(
				PKCORE_Admin::MENU_SLUG,
				__( 'Setup', 'publisherkits-socialpromoter' ),
				__( 'Setup', 'publisherkits-socialpromoter' ),
				'manage_options',
				self::SLUG,
				array( __CLASS__, 'render' )
			);
		}

		/**
		 * The one-time, dismissable invitation notice.
		 *
		 * @return void
		 */
		public static function maybe_notice() {
			if ( ! current_user_can( 'manage_options' ) ) {
				return;
			}
			if ( get_option( self::OPTION_DONE ) || get_option( self::OPTION_DISMISSED ) ) {
				return;
			}
			// Not on the wizard itself.
			if ( isset( $_GET['page'] ) && self::SLUG === $_GET['page'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display gate only.
				return;
			}
			$wizard_url  = admin_url( 'admin.php?page=' . self::SLUG );
			$dismiss_url = wp_nonce_url( admin_url( 'admin-post.php?action=pkcore_wizard_dismiss' ), 'pkcore_wizard_dismiss' );
			?>
			<div class="notice notice-info">
				<p>
					<strong><?php esc_html_e( 'PublisherKits:', 'publisherkits-socialpromoter' ); ?></strong>
					<?php esc_html_e( 'set up your site profile and topics once - every PublisherKits plugin uses them. Takes about two minutes.', 'publisherkits-socialpromoter' ); ?>
					&nbsp;<a href="<?php echo esc_url( $wizard_url ); ?>" class="button button-primary button-small"><?php esc_html_e( 'Start setup', 'publisherkits-socialpromoter' ); ?></a>
					&nbsp;<a href="<?php echo esc_url( $dismiss_url ); ?>"><?php esc_html_e( 'Dismiss', 'publisherkits-socialpromoter' ); ?></a>
				</p>
			</div>
			<?php
		}

		/**
		 * Permanently dismiss the invitation.
		 *
		 * @return void
		 */
		public static function handle_dismiss() {
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_die( esc_html__( 'You do not have permission to do that.', 'publisherkits-socialpromoter' ) );
			}
			check_admin_referer( 'pkcore_wizard_dismiss' );
			update_option( self::OPTION_DISMISSED, current_time( 'mysql', true ), false );
			wp_safe_redirect( admin_url() );
			exit;
		}

		/**
		 * Render the wizard (three steps, one page).
		 *
		 * @return void
		 */
		public static function render() {
			if ( ! current_user_can( 'manage_options' ) ) {
				return;
			}
			$step = isset( $_GET['step'] ) ? max( 1, min( 3, (int) $_GET['step'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display routing only.
			?>
			<div class="wrap pkcore-wrap">
				<?php
				PKCORE_Admin::render_band(
					__( 'Setup', 'publisherkits-socialpromoter' ),
					__( 'A one-off, optional setup. Everything here is ordinary configuration you can change later under Site Profile and Topics.', 'publisherkits-socialpromoter' )
				);
				?>
				<p class="pkcore-steps">
					<?php
					printf(
						/* translators: 1: current step, 2: total steps. */
						esc_html__( 'Step %1$d of %2$d', 'publisherkits-socialpromoter' ),
						(int) $step,
						3
					);
					?>
				</p>
				<?php
				if ( 1 === $step ) {
					self::render_step_1();
				} elseif ( 2 === $step ) {
					self::render_step_2();
				} else {
					self::render_step_3();
				}
				?>
			</div>
			<?php
		}

		/**
		 * Step 1: about the site.
		 *
		 * @return void
		 */
		private static function render_step_1() {
			// Still-empty fields prefill from pre-core PublisherKits settings
			// (temporary migration shim); the operator reviews before saving.
			$profile = PKCORE_Legacy_Profile::with_defaults( PKCORE_Profile::all() );
			?>
			<?php if ( ! PKCORE_Profile::is_populated() && array() !== PKCORE_Legacy_Profile::pending() ) : ?>
				<div class="notice notice-info">
					<p><?php esc_html_e( 'Some fields below are prefilled from settings your PublisherKits plugins already hold (site context, shared profile, keywords, house style). Review and adjust - nothing is saved until you continue.', 'publisherkits-socialpromoter' ); ?></p>
				</div>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="pkcore-main">
				<?php wp_nonce_field( 'pkcore_wizard_step' ); ?>
				<input type="hidden" name="action" value="pkcore_wizard_step" />
				<input type="hidden" name="step" value="1" />
				<div class="pkcore-card">
					<h2 class="pkcore-card-title"><?php esc_html_e( 'About your site', 'publisherkits-socialpromoter' ); ?></h2>
					<div class="pkcore-field">
						<label for="pkw-sector"><?php esc_html_e( 'What sector do you publish in?', 'publisherkits-socialpromoter' ); ?></label>
						<input type="text" class="pkcore-input" id="pkw-sector" name="sector" value="<?php echo esc_attr( $profile['sector'] ); ?>" placeholder="<?php esc_attr_e( 'e.g. HR and L&D trade publishing', 'publisherkits-socialpromoter' ); ?>" />
						<p class="pkcore-field-description"><?php esc_html_e( 'Steers classification and any AI-written copy across the suite.', 'publisherkits-socialpromoter' ); ?></p>
					</div>
					<div class="pkcore-field">
						<label for="pkw-audience"><?php esc_html_e( 'Who is your audience?', 'publisherkits-socialpromoter' ); ?></label>
						<select class="pkcore-select" id="pkw-audience" name="audience">
							<option value=""><?php esc_html_e( 'Choose...', 'publisherkits-socialpromoter' ); ?></option>
							<option value="b2b" <?php selected( $profile['audience'], 'b2b' ); ?>><?php esc_html_e( 'Professionals / trade (B2B)', 'publisherkits-socialpromoter' ); ?></option>
							<option value="b2c" <?php selected( $profile['audience'], 'b2c' ); ?>><?php esc_html_e( 'Consumers (B2C)', 'publisherkits-socialpromoter' ); ?></option>
							<option value="mixed" <?php selected( $profile['audience'], 'mixed' ); ?>><?php esc_html_e( 'Both', 'publisherkits-socialpromoter' ); ?></option>
						</select>
					</div>
					<div class="pkcore-field">
						<label for="pkw-description"><?php esc_html_e( 'Describe the site in a sentence or two', 'publisherkits-socialpromoter' ); ?></label>
						<textarea class="pkcore-input" id="pkw-description" name="description" rows="3"><?php echo esc_textarea( $profile['description'] ); ?></textarea>
					</div>
				</div>
				<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Continue', 'publisherkits-socialpromoter' ); ?></button></p>
			</form>
			<?php
		}

		/**
		 * Step 2: channels and goals.
		 *
		 * @return void
		 */
		private static function render_step_2() {
			// Prefill from pre-core settings (temporary migration shim).
			$profile = PKCORE_Legacy_Profile::with_defaults( PKCORE_Profile::all() );
			?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="pkcore-main">
				<?php wp_nonce_field( 'pkcore_wizard_step' ); ?>
				<input type="hidden" name="action" value="pkcore_wizard_step" />
				<input type="hidden" name="step" value="2" />
				<div class="pkcore-card">
					<h2 class="pkcore-card-title"><?php esc_html_e( 'Channels & goals', 'publisherkits-socialpromoter' ); ?></h2>
					<div class="pkcore-field">
						<span class="pkcore-field-label"><?php esc_html_e( 'Which channels do you publish to?', 'publisherkits-socialpromoter' ); ?></span>
						<?php
						$channel_options = array(
							'newsletter'    => __( 'Email newsletter', 'publisherkits-socialpromoter' ),
							'product-email' => __( 'Product / promo email', 'publisherkits-socialpromoter' ),
							'social'        => __( 'Social media', 'publisherkits-socialpromoter' ),
							'onsite'        => __( 'On-site only', 'publisherkits-socialpromoter' ),
						);
						foreach ( $channel_options as $value => $label ) :
							?>
							<label class="pkcore-check">
								<input type="checkbox" name="channels[]" value="<?php echo esc_attr( $value ); ?>" <?php checked( in_array( $value, $profile['channels'], true ) ); ?> /> <?php echo esc_html( $label ); ?>
							</label>
						<?php endforeach; ?>
						<p class="pkcore-field-description"><?php esc_html_e( 'Tells analytics which channels matter for this site.', 'publisherkits-socialpromoter' ); ?></p>
					</div>
					<div class="pkcore-field">
						<span class="pkcore-field-label"><?php esc_html_e( 'What do you most want from this?', 'publisherkits-socialpromoter' ); ?></span>
						<?php
						$goal_options = array(
							'understand-competitors' => __( 'Understand competitors', 'publisherkits-socialpromoter' ),
							'grow'                   => __( 'Grow audience', 'publisherkits-socialpromoter' ),
							'monetise'               => __( 'Monetise', 'publisherkits-socialpromoter' ),
							'improve-content'        => __( 'Improve content', 'publisherkits-socialpromoter' ),
						);
						foreach ( $goal_options as $value => $label ) :
							?>
							<label class="pkcore-check">
								<input type="checkbox" name="goals[]" value="<?php echo esc_attr( $value ); ?>" <?php checked( in_array( $value, $profile['goals'], true ) ); ?> /> <?php echo esc_html( $label ); ?>
							</label>
						<?php endforeach; ?>
					</div>
				</div>
				<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Continue', 'publisherkits-socialpromoter' ); ?></button></p>
			</form>
			<?php
		}

		/**
		 * Step 3: deterministic topic confirm + recommendations + finish.
		 *
		 * @return void
		 */
		private static function render_step_3() {
			// The deterministic draft: seed as suggestions now (idempotent)
			// so the user confirms a concrete list - works with no AI. ONLY
			// on a site with no core topics yet: re-running the wizard on a
			// curated framework must not flood it with re-drafted
			// suggestions (found live - a curated 13-topic site got ~30
			// junk suggestions re-proposed at step 3 with accept pre-ticked).
			if ( PKCORE_Core::module_active( 'classify' ) && 0 === PKCORE_Pack::core_ring_count() ) {
				PKCORE_Pack::seed_from_taxonomy( false );
			}
			$suggested = PKCORE_Pack::topics( 'suggested' );
			$active    = PKCORE_Pack::topics( 'active' );
			$provider  = PKCORE_Classify::provider_info();
			$recs      = self::matched_recommendations();
			?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="pkcore-main">
				<?php wp_nonce_field( 'pkcore_wizard_step' ); ?>
				<input type="hidden" name="action" value="pkcore_wizard_step" />
				<input type="hidden" name="step" value="3" />

				<?php if ( PKCORE_Core::module_active( 'classify' ) ) : ?>
				<div class="pkcore-card">
					<h2 class="pkcore-card-title"><?php esc_html_e( 'Your topics', 'publisherkits-socialpromoter' ); ?></h2>
					<p class="pkcore-card-description"><?php esc_html_e( 'This draft comes deterministically from your own categories and tags, so setup works even before AI is configured - your content is then classified by the best engine available (AI when the Classifier is active; see the Topics page). Rename, merge and refine any time under PublisherKits → Topics.', 'publisherkits-socialpromoter' ); ?></p>
					<?php if ( empty( $suggested ) && empty( $active ) ) : ?>
						<p><?php esc_html_e( 'No categories or tags to draw on yet. Your topic list will build as you add content, or you can add topics by hand under PublisherKits → Topics.', 'publisherkits-socialpromoter' ); ?></p>
					<?php else : ?>
						<ul class="pkcore-topic-preview">
							<?php foreach ( array_merge( $active, $suggested ) as $topic ) : ?>
								<?php if ( 'peripheral' !== $topic['ring'] ) : ?>
									<li><?php echo esc_html( $topic['label'] ); ?></li>
								<?php endif; ?>
							<?php endforeach; ?>
						</ul>
						<?php if ( ! empty( $suggested ) ) : ?>
						<label class="pkcore-check">
							<input type="checkbox" name="accept_topics" value="1" checked="checked" />
							<?php esc_html_e( 'Use these topics (you can refine them later)', 'publisherkits-socialpromoter' ); ?>
						</label>
						<?php endif; ?>
					<?php endif; ?>
					<?php if ( empty( $provider['semantic'] ) ) : ?>
						<p class="pkcore-upsell"><?php esc_html_e( 'Would you like AI to enhance this? The full PublisherKits Classifier reads your actual content to refine these topics and classify by meaning rather than keywords.', 'publisherkits-socialpromoter' ); ?></p>
					<?php endif; ?>
				</div>

				<?php $starters = PKCORE_Pack::starters(); ?>
				<?php if ( ! empty( $starters ) ) : ?>
				<div class="pkcore-card">
					<h2 class="pkcore-card-title"><?php esc_html_e( 'Or add a curated sector pack', 'publisherkits-socialpromoter' ); ?></h2>
					<p class="pkcore-card-description"><?php esc_html_e( 'Installed PublisherKits plugins provide ready-made topic sets for known sectors. Importing one adds its topics (active immediately) alongside anything drafted above - topics you already have are never changed, and you can rename, merge or archive any of them later under PublisherKits → Topics.', 'publisherkits-socialpromoter' ); ?></p>
					<label class="pkcore-check">
						<input type="radio" name="starter" value="" checked="checked" />
						<?php esc_html_e( 'No thanks - my own topics are enough', 'publisherkits-socialpromoter' ); ?>
					</label>
					<?php foreach ( $starters as $starter ) : ?>
						<label class="pkcore-check">
							<input type="radio" name="starter" value="<?php echo esc_attr( $starter['slug'] ); ?>" />
							<strong><?php echo esc_html( $starter['label'] ); ?></strong>
							<?php if ( '' !== $starter['description'] ) : ?>
								<span class="pkcore-muted"><?php echo esc_html( $starter['description'] ); ?></span>
							<?php endif; ?>
							<span class="pkcore-muted">
								<?php
								printf(
									/* translators: %d: number of topics in the starter. */
									esc_html( _n( '(%d topic)', '(%d topics)', count( $starter['topics'] ), 'publisherkits-socialpromoter' ) ),
									count( $starter['topics'] )
								);
								?>
							</span>
						</label>
					<?php endforeach; ?>
				</div>
				<?php endif; ?>
				<?php endif; ?>

				<?php
				// Legacy carry-over disclosure (temporary migration shim):
				// fields the wizard has no inputs for, written on Finish. By
				// this step the wizard's own saves have run, so what remains
				// pending is exactly what Finish will write.
				$carry = PKCORE_Legacy_Profile::pending();
				?>
				<?php if ( ! empty( $carry ) ) : ?>
				<div class="pkcore-card">
					<h2 class="pkcore-card-title"><?php esc_html_e( 'Carried over from your existing plugins', 'publisherkits-socialpromoter' ); ?></h2>
					<p class="pkcore-card-description"><?php esc_html_e( 'These values already exist in your PublisherKits plugins and will be saved into the shared Site Profile when you finish (only fields that are still empty - nothing you have entered is overwritten). You can edit them any time under PublisherKits → Site Profile.', 'publisherkits-socialpromoter' ); ?></p>
					<ul class="pkcore-topic-preview">
						<?php foreach ( $carry as $key => $value ) : ?>
							<li>
								<strong><?php echo esc_html( $key ); ?>:</strong>
								<?php
								if ( 'house_style' === $key ) {
									echo esc_html( trim( $value['language'] . ' - ' . $value['tone_notes'], ' -' ) );
								} elseif ( is_array( $value ) ) {
									echo esc_html( implode( ', ', array_map( 'strval', $value ) ) );
								} else {
									echo esc_html( (string) $value );
								}
								?>
							</li>
						<?php endforeach; ?>
					</ul>
				</div>
				<?php endif; ?>

				<?php if ( ! empty( $recs ) ) : ?>
				<div class="pkcore-card">
					<h2 class="pkcore-card-title"><?php esc_html_e( 'Based on your setup, these might help', 'publisherkits-socialpromoter' ); ?></h2>
					<?php foreach ( $recs as $rec ) : ?>
						<p>
							<strong><?php echo esc_html( $rec['label'] ); ?></strong> —
							<?php echo esc_html( $rec['description'] ); ?>
							<?php if ( ! empty( $rec['url'] ) ) : ?>
								<a href="<?php echo esc_url( $rec['url'] ); ?>"><?php esc_html_e( 'Learn more', 'publisherkits-socialpromoter' ); ?></a>
							<?php endif; ?>
						</p>
					<?php endforeach; ?>
				</div>
				<?php endif; ?>

				<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Finish setup', 'publisherkits-socialpromoter' ); ?></button></p>
			</form>
			<?php
		}

		/**
		 * Persist a wizard step and advance.
		 *
		 * @return void
		 */
		public static function handle_step() {
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_die( esc_html__( 'You do not have permission to do that.', 'publisherkits-socialpromoter' ) );
			}
			check_admin_referer( 'pkcore_wizard_step' );
			$step = isset( $_POST['step'] ) ? (int) $_POST['step'] : 1;

			// phpcs:disable WordPress.Security.ValidatedSanitizedInput -- Sanitised per key in PKCORE_Profile::set_many().
			if ( 1 === $step ) {
				PKCORE_Profile::set_many(
					array(
						'sector'      => isset( $_POST['sector'] ) ? wp_unslash( $_POST['sector'] ) : '',
						'audience'    => isset( $_POST['audience'] ) ? wp_unslash( $_POST['audience'] ) : '',
						'description' => isset( $_POST['description'] ) ? wp_unslash( $_POST['description'] ) : '',
					)
				);
				self::goto_step( 2 );
			}
			if ( 2 === $step ) {
				PKCORE_Profile::set_many(
					array(
						'channels' => isset( $_POST['channels'] ) ? wp_unslash( (array) $_POST['channels'] ) : array(),
						'goals'    => isset( $_POST['goals'] ) ? wp_unslash( (array) $_POST['goals'] ) : array(),
					)
				);
				self::goto_step( 3 );
			}
			// phpcs:enable

			// Step 3: optionally accept the drafted topics, then finish.
			if ( ! empty( $_POST['accept_topics'] ) && PKCORE_Core::module_active( 'classify' ) ) {
				foreach ( PKCORE_Pack::topics( 'suggested' ) as $topic ) {
					PKCORE_Pack::accept_topic( $topic['slug'] );
				}
			}
			// Optionally import a curated starter pack (spec 8.8) - fills gaps
			// only, so it composes safely with the accepted draft above.
			if ( ! empty( $_POST['starter'] ) && PKCORE_Core::module_active( 'classify' ) ) {
				PKCORE_Pack::import_starter( sanitize_key( wp_unslash( $_POST['starter'] ) ) );
			}
			// Carry over the remaining legacy values disclosed on step 3
			// (temporary migration shim; still-empty fields only).
			PKCORE_Legacy_Profile::apply_pending();
			update_option( self::OPTION_DONE, current_time( 'mysql', true ), false );
			wp_safe_redirect( add_query_arg( array( 'page' => PKCORE_Core::module_active( 'profile' ) ? PKCORE_Admin::PROFILE_SLUG : PKCORE_Admin::TOPICS_SLUG, 'pkcore_result' => 'saved'), admin_url( 'admin.php' ) ) );
			exit;
		}

		/**
		 * Redirect to a wizard step after a save. (Was called since Phase 1
		 * but never defined - every wizard Continue fatalled; found live on
		 * the first real click. The headless harness now asserts this method
		 * exists so a missing helper cannot ship again.)
		 *
		 * @since 0.8.1
		 * @param int $step Step number (1-3).
		 * @return void
		 */
		private static function goto_step( $step ) {
			wp_safe_redirect(
				add_query_arg(
					array(
						'page' => self::SLUG,
						'step' => max( 1, min( 3, (int) $step ) ),
					),
					admin_url( 'admin.php' )
				)
			);
			exit;
		}

		/**
		 * Recommendations whose match criteria the profile satisfies.
		 *
		 * A match entry is profile-key => required value (or array of
		 * acceptable values). For array-valued profile keys (channels,
		 * goals) any overlap matches; for scalars, equality.
		 *
		 * @return array[]
		 */
		public static function matched_recommendations() {
			/**
			 * Register cross-plugin recommendations for the setup wizard.
			 *
			 * @since 0.1.0
			 * @param array[] $recommendations { id, label, description, url,
			 *                                   match: array }.
			 */
			$registered = apply_filters( 'pkcore_recommendations', array() );
			if ( ! is_array( $registered ) ) {
				return array();
			}
			$profile = PKCORE_Profile::all();
			$out     = array();
			foreach ( $registered as $rec ) {
				if ( ! is_array( $rec ) || empty( $rec['id'] ) || empty( $rec['label'] ) || empty( $rec['match'] ) || ! is_array( $rec['match'] ) ) {
					continue;
				}
				$matched = true;
				foreach ( $rec['match'] as $key => $wanted ) {
					$have   = isset( $profile[ $key ] ) ? $profile[ $key ] : null;
					$wanted = (array) $wanted;
					if ( is_array( $have ) ) {
						if ( ! array_intersect( $wanted, $have ) ) {
							$matched = false;
							break;
						}
					} elseif ( ! in_array( $have, $wanted, true ) ) {
						$matched = false;
						break;
					}
				}
				if ( $matched ) {
					$out[] = array(
						'id'          => (string) $rec['id'],
						'label'       => (string) $rec['label'],
						'description' => isset( $rec['description'] ) ? (string) $rec['description'] : '',
						'url'         => isset( $rec['url'] ) ? (string) $rec['url'] : '',
					);
				}
			}
			return $out;
		}
	}
}
