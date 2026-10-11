<?php

/**
 * SocialPromoter — Connected Platforms page.
 *
 * @package PublisherKits_SocialPromoter
 */
if ( !defined( 'ABSPATH' ) ) {
    exit;
}
$connectors = PKITS_SP_Platform_Registry::get_all();
$callback_url = PKITS_SP_Admin::callback_url();
$platform_icons = array(
    'x'        => 'X',
    'facebook' => 'f',
    'linkedin' => 'in',
    'bluesky'  => 'BS',
);
// Count connections for sidebar.
$total_platforms = count( $connectors );
$credential_based = array();
$relay_based = array();
$connected_count = 0;
foreach ( $connectors as $slug => $connector ) {
    if ( 'relay' === $connector->get_auth_type() ) {
        $relay_based[] = $connector->get_label();
    } else {
        $credential_based[] = $connector->get_label();
    }
    $accounts = PKITS_SP_Accounts::get_by_platform( $slug );
    if ( !empty( $accounts ) ) {
        $connected_count++;
    }
}
?>
<div class="wrap pkits-sp-wrap">

	<h1 class="pkits-sp-page-title">
		<span class="pkits-sp-logo-mark">SP</span>
		<?php 
esc_html_e( 'SocialPromoter &mdash; Connected Platforms', 'publisherkits-socialpromoter' );
?>
	</h1>
	<p class="pkits-sp-intro"><?php 
esc_html_e( 'Connect and manage your social accounts.', 'publisherkits-socialpromoter' );
?></p>

	<div class="pkits-sp-page-layout">

		<!-- ── MAIN COLUMN ──────────────────────────────────────── -->
		<div class="pkits-sp-page-main">

			<!-- Callback URL -->
			<div class="pkits-sp-callback-box">
				<div class="pkits-sp-card-title">
					<span style="font-size:16px;">&#128279;</span>
					<?php 
esc_html_e( 'Callback URL &mdash; one for every platform', 'publisherkits-socialpromoter' );
?>
				</div>
				<p style="font-size:12px;color:#1a2d4a;line-height:1.6;margin:0 0 8px;">
					<?php 
esc_html_e( 'This URL belongs to your site, not to any one platform. Every platform below uses this same URL, which is why it is shown here once rather than repeated on each card.', 'publisherkits-socialpromoter' );
?>
				</p>
				<div class="pkits-sp-callback-url-row">
					<span style="flex:1;"><?php 
echo esc_html( $callback_url );
?></span>
					<button type="button" class="pkits-sp-copy-url-btn" data-url="<?php 
echo esc_attr( $callback_url );
?>">
						&#9107; <?php 
esc_html_e( 'Copy', 'publisherkits-socialpromoter' );
?>
					</button>
				</div>
				<p style="font-size:12px;color:#1a2d4a;line-height:1.6;margin:6px 0 0;">
					<strong><?php 
esc_html_e( 'X and Facebook:', 'publisherkits-socialpromoter' );
?></strong>
					<?php 
esc_html_e( 'copy this into your own developer app before you connect, or the authorisation will be refused.', 'publisherkits-socialpromoter' );
?>
				</p>
				<p style="font-size:12px;color:#8a9ab0;line-height:1.6;margin:4px 0 0;">
					<strong><?php 
esc_html_e( 'LinkedIn and Bluesky:', 'publisherkits-socialpromoter' );
?></strong>
					<?php 
esc_html_e( 'nothing to do &mdash; they do not use it. LinkedIn connects through the shared PublisherKits app, and Bluesky uses an app password.', 'publisherkits-socialpromoter' );
?>
				</p>
			</div>

			<h2 style="font-family:'Roboto Slab',Georgia,serif;font-size:16px;font-weight:600;color:#1a2d4a;margin:0 0 12px;">
				<?php 
esc_html_e( 'Platform connections', 'publisherkits-socialpromoter' );
?>
			</h2>

			<?php 
foreach ( $connectors as $slug => $connector ) {
    $creds = PKITS_SP_Accounts::get_app_credentials( $slug );
    // $accounts drives the TABLE and includes disconnected rows so they
    // can be shown greyed with a Reconnect button. $connected drives
    // the status badge and the description, which must not count a
    // disconnected page as a working connection.
    $accounts = PKITS_SP_Accounts::get_by_platform( $slug );
    $connected = PKITS_SP_Accounts::get_connected_by_platform( $slug );
    $fields = $connector->get_credential_fields();
    // Once something IS connected, the first-run instruction stops being
    // true and reads as an unfinished task. Connectors may supply a second
    // description for that state; method_exists keeps it optional so the
    // interface is unchanged and a connector without one still works.
    $desc = ( !empty( $connected ) && method_exists( $connector, 'get_connected_description' ) ? $connector->get_connected_description() : $connector->get_accounts_description() );
    $is_relay = 'relay' === $connector->get_auth_type();
    $is_apppw = 'apppassword' === $connector->get_auth_type();
    $icon_label = ( isset( $platform_icons[$slug] ) ? $platform_icons[$slug] : strtoupper( substr( $slug, 0, 2 ) ) );
    /*
     * Determine status. Escaped at output, not here.
     *
     * "Connected" used to mean only that an account row existed,
     * which is a fact about the options table and not about whether
     * posting works. A revoked token or a deleted developer app
     * still read Connected while every scheduled post failed - on
     * one live site for seven weeks and 146 consecutive sends. The
     * badge now defers to the last send attempt, which is the only
     * evidence available without posting something.
     */
    if ( !empty( $connected ) && PKITS_SP_Queue::platform_send_failing( $slug, $connected ) ) {
        $status_class = 'pkits-sp-plat-status-needs';
        $status_text = __( 'Not working', 'publisherkits-socialpromoter' );
    } elseif ( !empty( $connected ) ) {
        $status_class = 'pkits-sp-plat-status-connected';
        $status_text = __( 'Connected', 'publisherkits-socialpromoter' );
    } elseif ( $is_relay || $is_apppw || !empty( $creds ) ) {
        $status_class = 'pkits-sp-plat-status-ready';
        $status_text = __( 'Ready to connect', 'publisherkits-socialpromoter' );
    } else {
        $status_class = 'pkits-sp-plat-status-needs';
        $status_text = __( 'Needs credentials', 'publisherkits-socialpromoter' );
    }
    ?>
				<div class="pkits-sp-plat-card" id="pkits-sp-plat-<?php 
    echo esc_attr( $slug );
    ?>">
					<div class="pkits-sp-plat-card-header">
						<div class="pkits-sp-plat-icon pkits-sp-plat-icon-<?php 
    echo esc_attr( $slug );
    ?>">
							<?php 
    echo esc_html( $icon_label );
    ?>
						</div>
						<span class="pkits-sp-plat-name"><?php 
    echo esc_html( $connector->get_label() );
    ?></span>
						<span class="pkits-sp-plat-status <?php 
    echo esc_attr( $status_class );
    ?>">
							<?php 
    echo esc_html( $status_text );
    ?>
						</span>
					</div>
					<div class="pkits-sp-plat-card-body">

						<?php 
    if ( $desc ) {
        ?>
							<div class="pkits-sp-plat-notice">
								<?php 
        echo wp_kses( $desc, array(
            'a' => array(
                'href'   => array(),
                'target' => array(),
                'rel'    => array(),
            ),
        ) );
        ?>
							</div>
						<?php 
    }
    ?>

						<?php 
    if ( $is_apppw ) {
        ?>
							<form method="post" action="<?php 
        echo esc_url( admin_url( 'admin-post.php' ) );
        ?>">
								<?php 
        wp_nonce_field( 'pkits_sp_bluesky_connect' );
        ?>
								<input type="hidden" name="action" value="pkits_sp_bluesky_connect" />
								<div class="pkits-sp-form-grid single" style="margin-bottom:14px;">
									<div class="pkits-sp-form-group">
										<label for="bluesky_handle"><?php 
        esc_html_e( 'Handle', 'publisherkits-socialpromoter' );
        ?></label>
										<input type="text" id="bluesky_handle" name="bluesky_handle" value="" placeholder="yourname.bsky.social" autocomplete="off" />
									</div>
									<div class="pkits-sp-form-group">
										<label for="bluesky_app_password"><?php 
        esc_html_e( 'App password', 'publisherkits-socialpromoter' );
        ?></label>
										<input type="password" id="bluesky_app_password" name="bluesky_app_password" value="" placeholder="xxxx-xxxx-xxxx-xxxx" autocomplete="off" />
									</div>
								</div>
								<button type="submit" class="pkits-sp-btn-primary" style="font-size:13px;">
									<?php 
        printf( 
            /* translators: %s: platform label */
            esc_html__( 'Connect %s account', 'publisherkits-socialpromoter' ),
            esc_html( $connector->get_label() )
         );
        ?>
								</button>
							</form>
						<?php 
    } else {
        ?>
						<form method="post" action="<?php 
        echo esc_url( admin_url( 'admin-post.php' ) );
        ?>">
							<?php 
        wp_nonce_field( 'pkits_sp_save_credentials' );
        ?>
							<input type="hidden" name="action" value="pkits_sp_save_credentials" />
							<input type="hidden" name="pkits_sp_platform" value="<?php 
        echo esc_attr( $slug );
        ?>" />

							<?php 
        if ( !empty( $fields ) ) {
            ?>
								<div class="pkits-sp-form-grid single" style="margin-bottom:14px;">
									<?php 
            foreach ( $fields as $field ) {
                $field_id = sanitize_key( $field['id'] );
                $field_type = ( isset( $field['type'] ) ? $field['type'] : 'text' );
                $field_value = ( isset( $creds[$field_id] ) ? $creds[$field_id] : '' );
                ?>
										<?php 
                if ( 'checkbox' === $field_type ) {
                    ?>
										<div class="pkits-sp-form-group">
											<label class="pkits-sp-toggle-label" for="<?php 
                    echo esc_attr( $slug . '_' . $field_id );
                    ?>">
												<input type="checkbox" id="<?php 
                    echo esc_attr( $slug . '_' . $field_id );
                    ?>" name="<?php 
                    echo esc_attr( $field_id );
                    ?>" value="1" <?php 
                    checked( !empty( $field_value ) );
                    ?> />
												<?php 
                    echo esc_html( $field['label'] );
                    ?>
											</label>
											<?php 
                    if ( !empty( $field['help'] ) ) {
                        ?>
												<p class="pkits-sp-card-desc" style="margin:4px 0 0;font-size:11px;line-height:1.5;"><?php 
                        echo esc_html( $field['help'] );
                        ?></p>
											<?php 
                    }
                    ?>
										</div>
										<?php 
                } else {
                    ?>
										<div class="pkits-sp-form-group">
											<label for="<?php 
                    echo esc_attr( $slug . '_' . $field_id );
                    ?>">
												<?php 
                    echo esc_html( $field['label'] );
                    ?>
											</label>
											<input
												type="<?php 
                    echo esc_attr( $field_type );
                    ?>"
												id="<?php 
                    echo esc_attr( $slug . '_' . $field_id );
                    ?>"
												name="<?php 
                    echo esc_attr( $field_id );
                    ?>"
												value="<?php 
                    echo esc_attr( $field_value );
                    ?>"
												autocomplete="off"
											/>
										</div>
										<?php 
                }
                ?>
									<?php 
            }
            ?>
								</div>
							<?php 
        }
        ?>

							<button type="submit" class="pkits-sp-btn-primary" style="font-size:13px;">
								<?php 
        if ( $is_relay ) {
            printf( 
                /* translators: %s: platform label */
                esc_html__( 'Connect %s account', 'publisherkits-socialpromoter' ),
                esc_html( $connector->get_label() )
             );
        } else {
            printf( 
                /* translators: %s: platform label */
                esc_html__( 'Save &amp; connect %s', 'publisherkits-socialpromoter' ),
                esc_html( $connector->get_label() )
             );
        }
        ?>
							</button>
						</form>
						<?php 
    }
    ?>

						<?php 
    if ( 'linkedin' === $slug && !empty( $connected ) ) {
        PKITS_SP_LinkedIn_Tokens::render_status_block();
    }
    ?>

						<?php 
    if ( !empty( $accounts ) ) {
        ?>
							<?php 
        $multi_account = count( $accounts ) > 1;
        $active_form = 'pkits-sp-active-' . esc_attr( $slug );
        ?>
							<?php 
        if ( $multi_account ) {
            ?>
								<form id="<?php 
            echo esc_attr( $active_form );
            ?>" method="post" action="<?php 
            echo esc_url( admin_url( 'admin-post.php' ) );
            ?>">
									<?php 
            wp_nonce_field( 'pkits_sp_save_active_accounts' );
            ?>
									<input type="hidden" name="action" value="pkits_sp_save_active_accounts" />
									<input type="hidden" name="pkits_sp_platform" value="<?php 
            echo esc_attr( $slug );
            ?>" />
								</form>
							<?php 
        }
        ?>
							<table class="pkits-sp-accounts-table widefat striped" style="margin-top:16px;">
								<thead>
									<tr>
										<?php 
        if ( $multi_account ) {
            ?>
											<th style="width:120px;"><?php 
            esc_html_e( 'Use for posting', 'publisherkits-socialpromoter' );
            ?></th>
										<?php 
        }
        ?>
										<th><?php 
        esc_html_e( 'Account', 'publisherkits-socialpromoter' );
        ?></th>
										<?php 
        if ( 'linkedin' === $slug ) {
            ?>
											<th><?php 
            esc_html_e( 'Type', 'publisherkits-socialpromoter' );
            ?></th>
										<?php 
        }
        ?>
										<th><?php 
        esc_html_e( 'Connected', 'publisherkits-socialpromoter' );
        ?></th>
										<th></th>
									</tr>
								</thead>
								<tbody>
									<?php 
        foreach ( $accounts as $storage_id => $account ) {
            $is_off = PKITS_SP_Accounts::is_disconnected( $account );
            ?>
										<tr<?php 
            echo ( $is_off ? ' style="opacity:0.55;"' : '' );
            ?>>
											<?php 
            if ( $multi_account ) {
                ?>
												<td style="text-align:center;">
													<input type="checkbox"
														form="<?php 
                echo esc_attr( $active_form );
                ?>"
														name="pkits_sp_active_accounts[]"
														value="<?php 
                echo esc_attr( $storage_id );
                ?>"
														<?php 
                checked( PKITS_SP_Accounts::is_active( $account ) );
                ?>
														<?php 
                disabled( $is_off );
                ?> />
												</td>
											<?php 
            }
            ?>
											<td>
												<strong><?php 
            echo esc_html( $account['label'] );
            ?></strong>
												<?php 
            if ( $is_off ) {
                ?>
													<span style="margin-left:6px;font-size:11px;font-weight:600;color:#8a5a2e;text-transform:uppercase;letter-spacing:0.3px;"><?php 
                esc_html_e( 'Disconnected', 'publisherkits-socialpromoter' );
                ?></span>
												<?php 
            }
            ?>
											</td>
											<?php 
            if ( 'linkedin' === $slug ) {
                ?>
												<td><?php 
                echo esc_html( ucfirst( $account['account_type'] ?? '-' ) );
                ?></td>
											<?php 
            }
            ?>
											<td><?php 
            echo esc_html( $account['connected_at'] ?? '-' );
            ?></td>
											<td>
												<?php 
            if ( $is_off ) {
                ?>
													<form method="post" action="<?php 
                echo esc_url( admin_url( 'admin-post.php' ) );
                ?>" style="display:inline;">
														<?php 
                wp_nonce_field( 'pkits_sp_reconnect_account' );
                ?>
														<input type="hidden" name="action" value="pkits_sp_reconnect_account" />
														<input type="hidden" name="pkits_sp_storage_id" value="<?php 
                echo esc_attr( $storage_id );
                ?>" />
														<button type="submit" class="button button-small button-primary"><?php 
                esc_html_e( 'Reconnect', 'publisherkits-socialpromoter' );
                ?></button>
													</form>
												<?php 
            } else {
                ?>
													<form method="post" action="<?php 
                echo esc_url( admin_url( 'admin-post.php' ) );
                ?>" style="display:inline;"
														onsubmit="return confirm( <?php 
                echo esc_attr( wp_json_encode( sprintf( 
                    /* translators: %s: account name. */
                    __( 'Disconnect %s? It stays listed so you can reconnect it. If you only want to stop posting to it, untick Use for posting instead.', 'publisherkits-socialpromoter' ),
                    $account['label']
                 ) ) );
                ?> );">
														<?php 
                wp_nonce_field( 'pkits_sp_delete_account' );
                ?>
														<input type="hidden" name="action" value="pkits_sp_delete_account" />
														<input type="hidden" name="pkits_sp_storage_id" value="<?php 
                echo esc_attr( $storage_id );
                ?>" />
														<button type="submit" class="button button-small"><?php 
                esc_html_e( 'Disconnect', 'publisherkits-socialpromoter' );
                ?></button>
													</form>
												<?php 
            }
            ?>
											</td>
										</tr>
									<?php 
        }
        ?>
								</tbody>
							</table>
							<?php 
        if ( $multi_account ) {
            ?>
								<div style="margin-top:12px;display:flex;align-items:center;gap:12px;flex-wrap:wrap;">
									<button type="submit" form="<?php 
            echo esc_attr( $active_form );
            ?>" class="pkits-sp-btn-primary" style="font-size:13px;">
										<?php 
            esc_html_e( 'Save posting selection', 'publisherkits-socialpromoter' );
            ?>
									</button>
									<span style="font-size:12px;color:#8a9ab0;">
										<?php 
            esc_html_e( 'Unticked accounts stay connected but are hidden from Compose and the post nudge.', 'publisherkits-socialpromoter' );
            ?>
									</span>
								</div>
							<?php 
        }
        ?>
						<?php 
    }
    ?>

					</div>
				</div>
			<?php 
}
?>

		</div>

		<!-- ── SIDEBAR ───────────────────────────────────────────── -->
		<div class="pkits-sp-page-aside">

			<!-- Connections overview -->
			<div class="pkits-sp-widget">
				<div class="pkits-sp-widget-header">
					<div class="pkits-sp-widget-icon">&#9783;</div>
					<h3 class="pkits-sp-widget-title"><?php 
esc_html_e( 'Connections overview', 'publisherkits-socialpromoter' );
?></h3>
				</div>
				<div class="pkits-sp-widget-body">
					<div class="pkits-sp-summary-row">
						<div class="pkits-sp-summary-label"><?php 
esc_html_e( 'Platforms available', 'publisherkits-socialpromoter' );
?></div>
						<div class="pkits-sp-summary-value"><?php 
echo (int) $total_platforms;
?></div>
					</div>
					<?php 
if ( $credential_based ) {
    ?>
					<div class="pkits-sp-summary-row">
						<div class="pkits-sp-summary-label"><?php 
    esc_html_e( 'Credential-based', 'publisherkits-socialpromoter' );
    ?></div>
						<div class="pkits-sp-summary-value"><?php 
    echo esc_html( implode( ', ', $credential_based ) );
    ?></div>
					</div>
					<?php 
}
?>
					<?php 
if ( $relay_based ) {
    ?>
					<div class="pkits-sp-summary-row">
						<div class="pkits-sp-summary-label"><?php 
    esc_html_e( 'Shared app', 'publisherkits-socialpromoter' );
    ?></div>
						<div class="pkits-sp-summary-value"><?php 
    echo esc_html( implode( ', ', $relay_based ) );
    ?></div>
					</div>
					<?php 
}
?>
					<div class="pkits-sp-summary-row">
						<div class="pkits-sp-summary-label"><?php 
esc_html_e( 'Callback URL', 'publisherkits-socialpromoter' );
?></div>
						<div class="pkits-sp-summary-value"><?php 
esc_html_e( '1 shared URL', 'publisherkits-socialpromoter' );
?></div>
					</div>
				</div>
			</div>

			<!-- Ask for help -->
			<div class="pkits-sp-widget pkits-sp-guidance-widget">
				<div class="pkits-sp-widget-header">
					<div class="pkits-sp-widget-icon">&#10068;</div>
					<h3 class="pkits-sp-widget-title"><?php 
esc_html_e( 'Stuck? Ask here', 'publisherkits-socialpromoter' );
?></h3>
				</div>
				<div class="pkits-sp-widget-body">
					<p style="font-size:12px;color:#1a2d4a;line-height:1.6;margin:0 0 8px;">
						<?php 
esc_html_e( 'The round "? Help" button in the bottom-right corner of this screen opens a support assistant. Ask it anything about setting up a platform and it answers from the documentation for your installed version.', 'publisherkits-socialpromoter' );
?>
					</p>
					<p style="font-size:12px;color:#8a9ab0;line-height:1.6;margin:0;">
						<?php 
esc_html_e( 'It is read-only: it explains, it never changes a setting, and it is never sent your post copy or your account names.', 'publisherkits-socialpromoter' );
?>
					</p>
				</div>
			</div>

			<!-- Setup guides -->
			<div class="pkits-sp-widget pkits-sp-guidance-widget">
				<div class="pkits-sp-widget-header">
					<div class="pkits-sp-widget-icon">&#128218;</div>
					<h3 class="pkits-sp-widget-title"><?php 
esc_html_e( 'Setup guides', 'publisherkits-socialpromoter' );
?></h3>
				</div>
				<div class="pkits-sp-widget-body">
					<p style="font-size:12px;color:#8a9ab0;line-height:1.6;margin:0 0 8px;">
						<?php 
esc_html_e( 'Step-by-step guides on the PublisherKits site:', 'publisherkits-socialpromoter' );
?>
					</p>
					<ul class="pkits-sp-guidance-list">
						<li><a href="https://publisherkits.com/docs/sp-connecting-x/" target="_blank" rel="noopener"><?php 
esc_html_e( 'Connecting X (Twitter)', 'publisherkits-socialpromoter' );
?></a></li>
						<li><a href="https://publisherkits.com/docs/sp-connecting-facebook/" target="_blank" rel="noopener"><?php 
esc_html_e( 'Connecting Facebook Pages', 'publisherkits-socialpromoter' );
?></a></li>
						<li><a href="https://publisherkits.com/docs/sp-connecting-linkedin/" target="_blank" rel="noopener"><?php 
esc_html_e( 'Connecting LinkedIn', 'publisherkits-socialpromoter' );
?></a></li>
						<li><a href="https://publisherkits.com/docs/sp-connecting-bluesky/" target="_blank" rel="noopener"><?php 
esc_html_e( 'Connecting Bluesky', 'publisherkits-socialpromoter' );
?></a></li>
						<li><a href="https://publisherkits.com/docs/sp-troubleshooting/" target="_blank" rel="noopener"><?php 
esc_html_e( 'Troubleshooting a failed connection', 'publisherkits-socialpromoter' );
?></a></li>
						<li><a href="https://publisherkits.com/docs/sp-getting-started/" target="_blank" rel="noopener"><?php 
esc_html_e( 'Getting started', 'publisherkits-socialpromoter' );
?></a></li>
					</ul>
				</div>
			</div>

			<!-- Traps worth knowing -->
			<div class="pkits-sp-widget pkits-sp-guidance-widget">
				<div class="pkits-sp-widget-header">
					<div class="pkits-sp-widget-icon">&#128161;</div>
					<h3 class="pkits-sp-widget-title"><?php 
esc_html_e( 'Traps worth knowing', 'publisherkits-socialpromoter' );
?></h3>
				</div>
				<div class="pkits-sp-widget-body">
					<ul class="pkits-sp-guidance-list">
						<li><?php 
esc_html_e( 'The Callback URL at the top of this page is one URL for the whole site, shared by every platform. Paste it into your own X or Facebook developer app before you connect. LinkedIn and Bluesky do not use it.', 'publisherkits-socialpromoter' );
?></li>
						<li><?php 
esc_html_e( 'Facebook also needs your bare domain in App settings > Basic > App domains. That is a separate field from the redirect URI, and leaving it empty is what produces the "Can not load URL" error.', 'publisherkits-socialpromoter' );
?></li>
						<li><?php 
esc_html_e( 'X needs App permissions set to "Read and write" under User authentication settings. The default is read-only, which connects fine and then fails on the first send.', 'publisherkits-socialpromoter' );
?></li>
						<li><?php 
esc_html_e( 'Check the credential fields before saving. Browsers sometimes autofill a saved email address into the App ID box.', 'publisherkits-socialpromoter' );
?></li>
						<li><?php 
esc_html_e( 'Connecting proves the credentials, not that posting works. Send one real post per platform afterwards and check it on Activity.', 'publisherkits-socialpromoter' );
?></li>
						<li><?php 
esc_html_e( 'LinkedIn access expires about every 60 days, at LinkedIn, with no warning here. Check Activity every couple of months and reconnect if recent sends are failing.', 'publisherkits-socialpromoter' );
?></li>
					</ul>
				</div>
			</div>

			<!-- How it works -->
			<div class="pkits-sp-widget pkits-sp-guidance-widget">
				<div class="pkits-sp-widget-header">
					<div class="pkits-sp-widget-icon">&#128640;</div>
					<h3 class="pkits-sp-widget-title"><?php 
esc_html_e( 'How it works', 'publisherkits-socialpromoter' );
?></h3>
				</div>
				<div class="pkits-sp-widget-body">
					<p style="font-size:12px;color:#1a2d4a;line-height:1.6;margin:0 0 8px;">
						<?php 
esc_html_e( 'Connect your platforms first by adding credentials or authorising your account.', 'publisherkits-socialpromoter' );
?>
					</p>
					<p style="font-size:12px;color:#1a2d4a;line-height:1.6;margin:0 0 8px;">
						<?php 
esc_html_e( 'Then use Compose, or the SocialPromoter panel on any post, to send and schedule.', 'publisherkits-socialpromoter' );
?>
					</p>
					<?php 
?>
				</div>
			</div>

		</div>
	</div>

</div>

<?php 
ob_start();
?>
document.addEventListener( 'DOMContentLoaded', function() {
	document.querySelectorAll( '.pkits-sp-copy-url-btn' ).forEach( function( btn ) {
		btn.addEventListener( 'click', function() {
			var url = this.dataset.url;
			if ( navigator.clipboard ) {
				navigator.clipboard.writeText( url ).then( function() {
					btn.textContent = '✓ Copied';
					setTimeout( function() { btn.innerHTML = '&#9107; Copy'; }, 2000 );
				} );
			}
		} );
	} );
} );
<?php 
wp_add_inline_script( 'pkits-sp-admin', ob_get_clean() );