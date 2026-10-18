<?php
/**
 * Factory Reset confirmation page.
 *
 * Hidden submenu accessed only via the "Open Factory Reset…" button on
 * Settings → General → Danger Zone. Shows a live inventory of everything
 * the reset will destroy, links to the existing export tools so studios
 * can back up first, and requires the user to type a confirmation phrase
 * before submitting the destructive AJAX call.
 *
 * Capability gate is `manage_options` — stricter than the gg_manage_settings
 * cap used elsewhere — because resetting the plugin destroys financial
 * history and is a true site-owner action.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin\Pages;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Ui;
use GatherGrove\Booking\Services\FactoryResetService;

final class FactoryResetPage {

	public const PAGE_SLUG    = 'gg-booking-factory-reset';
	public const NONCE_ACTION = 'gather_grove_factory_reset';
	public const CONFIRM_PHRASE = 'RESET GATHER GROVE';

	/**
	 * Wire AJAX hook. Called by Admin::init().
	 */
	public function register_ajax_hooks(): void {
		add_action( 'wp_ajax_gather_grove_factory_reset', [ $this, 'ajax_factory_reset' ] );
	}

	/**
	 * Renders the confirmation UI.
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'gather-grove-booking' ) );
		}

		$inventory     = FactoryResetService::get_inventory();
		$reports_url   = admin_url( 'admin.php?page=gg-booking-reports' );
		$clients_url   = admin_url( 'admin.php?page=gg-booking-clients' );
		$bookings_url  = admin_url( 'admin.php?page=gg-booking-bookings' );
		$settings_url  = admin_url( 'admin.php?page=gg-booking-settings' );
		?>
		<div class="wrap gg-booking-screen gg-booking-factory-reset">
			<h1 class="wp-heading-inline gg-booking-page-h1--danger">
				<span class="dashicons dashicons-warning" aria-hidden="true"></span>
				<?php esc_html_e( 'Factory Reset', 'gather-grove-booking' ); ?>
			</h1>
			<hr class="wp-header-end">

			<?php
			Ui::banner(
				__( 'Use this to start over from a clean slate without uninstalling the plugin. After the reset completes, the plugin is reinitialized — empty tables, default roles, no data.', 'gather-grove-booking' ),
				'error',
				__( 'This permanently deletes every Gather Grove record. There is no undo.', 'gather-grove-booking' ),
				'',
				'⚠'
			);

			Ui::card_open( __( 'What will be deleted', 'gather-grove-booking' ), '', '', 'gg-booking-card--table' );
			Ui::table_open( [
				__( 'Records', 'gather-grove-booking' ),
				[ 'label' => __( 'Count', 'gather-grove-booking' ), 'class' => 'gg-booking-table__num' ],
			] );
					$rows = [
						[ esc_html__( 'Clients', 'gather-grove-booking' ),                (int) ( $inventory['gg_clients'] ?? 0 ) ],
						[ esc_html__( 'Bookings (lifetime)', 'gather-grove-booking' ),    (int) ( $inventory['gg_bookings'] ?? 0 ) ],
						[ esc_html__( 'Sessions', 'gather-grove-booking' ),               (int) ( $inventory['gg_sessions'] ?? 0 ) ],
						[ esc_html__( 'Attendance records', 'gather-grove-booking' ),     (int) ( $inventory['gg_attendance'] ?? 0 ) ],
						[ esc_html__( 'Waitlist entries', 'gather-grove-booking' ),       (int) ( $inventory['gg_waitlist'] ?? 0 ) ],
						[ esc_html__( 'Client packages / memberships', 'gather-grove-booking' ), (int) ( $inventory['gg_client_packages'] ?? 0 ) ],
						[ esc_html__( 'Transactions (financial history)', 'gather-grove-booking' ), (int) ( $inventory['gg_transactions'] ?? 0 ) ],
						[ esc_html__( 'Promo codes', 'gather-grove-booking' ),            (int) ( $inventory['gg_promo_codes'] ?? 0 ) ],
						[ esc_html__( 'Promo redemptions', 'gather-grove-booking' ),      (int) ( $inventory['gg_promo_redemptions'] ?? 0 ) ],
						[ esc_html__( 'Client documents', 'gather-grove-booking' ),       (int) ( $inventory['gg_client_documents'] ?? 0 ) ],
						[ esc_html__( 'Waiver signatures', 'gather-grove-booking' ),      (int) ( $inventory['gg_waiver_signatures'] ?? 0 ) ],
						[ esc_html__( 'Notification log entries', 'gather-grove-booking' ), (int) ( $inventory['gg_notifications_log'] ?? 0 ) ],
						[ esc_html__( 'Classes', 'gather-grove-booking' ),                (int) ( $inventory['ggrove_class'] ?? 0 ) ],
						[ esc_html__( 'Instructors', 'gather-grove-booking' ),            (int) ( $inventory['ggrove_instructor'] ?? 0 ) ],
						[ esc_html__( 'Locations', 'gather-grove-booking' ),              (int) ( $inventory['ggrove_location'] ?? 0 ) ],
						[ esc_html__( 'Packages', 'gather-grove-booking' ),               (int) ( $inventory['ggrove_package'] ?? 0 ) ],
						[ esc_html__( 'Invoices', 'gather-grove-booking' ),               (int) ( $inventory['ggrove_invoice'] ?? 0 ) ],
						[ esc_html__( 'Waivers', 'gather-grove-booking' ),                (int) ( $inventory['ggrove_waiver'] ?? 0 ) ],
					];
					foreach ( $rows as $row ) :
						?>
						<tr>
							<td><?php echo esc_html( $row[0] ); ?></td>
							<td class="gg-booking-table__num"><?php echo esc_html( number_format_i18n( $row[1] ) ); ?></td>
						</tr>
					<?php endforeach; ?>
					<tr class="gg-booking-table__total">
						<td><strong><?php esc_html_e( 'Total revenue logged in transactions', 'gather-grove-booking' ); ?></strong></td>
						<td class="gg-booking-table__num">
							<strong><?php echo esc_html( \GatherGrove\Booking\Utilities\CurrencyHelper::site( (float) str_replace( ',', '', (string) ( $inventory['transactions_total'] ?? '0.00' ) ) ) ); ?></strong>
						</td>
					</tr>
			<?php
			Ui::table_close();
			?>
			<p class="gg-card__help gg-booking-factory-reset-hint">
				<?php
				$siblings = FactoryResetService::other_gather_grove_plugins();
				if ( [] === $siblings ) {
					esc_html_e( 'Plugin settings, scheduled cron events, custom roles (gg_admin/manager/instructor/client), the private uploads directory, and all plugin-related transients are also removed.', 'gather-grove-booking' );
				} else {
					echo esc_html(
						sprintf(
							/* translators: %s: comma-separated names of the other Gather Grove plugins installed */
							__( 'Booking\'s settings, scheduled events, private uploads and transients are also removed. Kept, because other Gather Grove plugins use them (%s): their own settings and data, your brand, email styles and email delivery connection, and the Gather Grove roles.', 'gather-grove-booking' ),
							implode( ', ', $siblings )
						)
					);
				}
				?>
				<br>
				<?php esc_html_e( 'By default WordPress user accounts are kept intact — only the plugin\'s gg_clients records, role assignments, and gift-welcome metadata are removed. Use the checkbox in Step 2 if you also want to delete the WP accounts the plugin created.', 'gather-grove-booking' ); ?>
			</p>
			<?php
			Ui::card_close();

			Ui::card_open( __( 'Step 1 — Export anything you want to keep', 'gather-grove-booking' ) );
			?>

			<p class="gg-booking-factory-reset-section"><?php esc_html_e( 'Once you proceed, the data above is gone. Export it now if you want a record:', 'gather-grove-booking' ); ?></p>
			<ul class="gg-booking-factory-reset-section gg-booking-factory-reset-export-list">
				<li>
					<a href="<?php echo esc_url( $reports_url ); ?>" target="_blank" rel="noopener">
						<?php esc_html_e( 'Reports — transactions CSV', 'gather-grove-booking' ); ?>
					</a>
				</li>
				<li>
					<a href="<?php echo esc_url( $reports_url ); ?>" target="_blank" rel="noopener">
						<?php esc_html_e( 'Reports — email/client segment exports', 'gather-grove-booking' ); ?>
					</a>
				</li>
				<li>
					<a href="<?php echo esc_url( $clients_url ); ?>" target="_blank" rel="noopener">
						<?php esc_html_e( 'Clients list', 'gather-grove-booking' ); ?>
					</a>
				</li>
				<li>
					<a href="<?php echo esc_url( $bookings_url ); ?>" target="_blank" rel="noopener">
						<?php esc_html_e( 'Bookings list', 'gather-grove-booking' ); ?>
					</a>
				</li>
			</ul>
			<?php
			Ui::card_close();

			Ui::card_open( __( 'Step 2 — Confirm', 'gather-grove-booking' ), '', '', 'gg-booking-card--danger' );
			?>

			<p class="gg-booking-factory-reset-section">
				<?php
				echo wp_kses(
					sprintf(
						/* translators: %s: literal confirmation phrase wrapped in <code> */
						__( 'Type %s into the box below to enable the Reset button. The phrase is case-sensitive.', 'gather-grove-booking' ),
						'<code>' . esc_html( self::CONFIRM_PHRASE ) . '</code>'
					),
					[ 'code' => [] ]
				);
				?>
			</p>

			<form id="gg-booking-factory-reset-form" class="gg-booking-factory-reset-form">
				<?php wp_nonce_field( self::NONCE_ACTION, 'gg_factory_reset_nonce' ); ?>

				<p>
					<label for="gg-booking-factory-reset-confirm" class="gg-booking-factory-reset-label">
						<?php esc_html_e( 'Confirmation phrase', 'gather-grove-booking' ); ?>
					</label>
					<input type="text"
					       id="gg-booking-factory-reset-confirm"
					       class="gg-booking-factory-reset-confirm-input"
					       autocomplete="off"
					       autocapitalize="characters"
					       spellcheck="false"
					       placeholder="<?php echo esc_attr( self::CONFIRM_PHRASE ); ?>" />
				</p>

				<?php
				$deletable_users = (int) ( $inventory['deletable_users'] ?? 0 );
				?>
				<p class="gg-booking-factory-reset-checkbox-row">
					<label class="gg-booking-factory-reset-checkbox-label">
						<input type="checkbox"
						       id="gg-booking-factory-reset-delete-users"
						       <?php disabled( 0 === $deletable_users ); ?> />
						<span>
							<strong><?php esc_html_e( 'Also delete plugin-created WP user accounts', 'gather-grove-booking' ); ?></strong>
							<?php if ( $deletable_users > 0 ) : ?>
								<span class="gg-booking-muted">
									(<?php
									printf(
										/* translators: %s: number of users that will be deleted */
										esc_html( _n( '%s account will be removed', '%s accounts will be removed', $deletable_users, 'gather-grove-booking' ) ),
										esc_html( number_format_i18n( $deletable_users ) )
									);
									?>)
								</span>
							<?php else : ?>
								<span class="gg-booking-muted">(<?php esc_html_e( 'no eligible accounts found', 'gather-grove-booking' ); ?>)</span>
							<?php endif; ?>
							<br>
							<span class="gg-booking-muted">
								<?php esc_html_e( 'Only users whose only roles are Gather Grove roles (Client, Instructor, Admin, Manager) and who do not also hold a WordPress core role like Administrator. Your own account, all administrators, and any user with non-plugin roles are always kept.', 'gather-grove-booking' ); ?>
							</span>
						</span>
					</label>
				</p>

				<p class="gg-booking-factory-reset-submit-row">
					<button type="button"
					        id="gg-booking-factory-reset-submit"
					        class="button button-primary gg-booking-button--danger"
					        disabled>
						<?php esc_html_e( 'Reset Everything', 'gather-grove-booking' ); ?>
					</button>
					<a href="<?php echo esc_url( $settings_url ); ?>" class="button gg-booking-factory-reset-cancel">
						<?php esc_html_e( 'Cancel', 'gather-grove-booking' ); ?>
					</a>
				</p>

				<div id="gg-booking-factory-reset-feedback" class="gg-booking-factory-reset-feedback" hidden></div>
			</form>
			<?php Ui::card_close(); ?>
		</div>

		<?php
		$phrase_js          = self::CONFIRM_PHRASE;
		$confirm_msg_js     = esc_html__( 'Last chance — destroy all Gather Grove data?', 'gather-grove-booking' );
		$resetting_js       = esc_html__( 'Resetting…', 'gather-grove-booking' );
		$reset_complete_js  = esc_html__( 'Reset complete.', 'gather-grove-booking' );
		$reset_failed_js    = esc_html__( 'Reset failed. Please try again.', 'gather-grove-booking' );
		$reset_everything_js = esc_html__( 'Reset Everything', 'gather-grove-booking' );
		$network_error_js   = esc_html__( 'Network error. Please try again.', 'gather-grove-booking' );

		ob_start();
		?>
(function () {
	var input       = document.getElementById( 'gg-booking-factory-reset-confirm' );
	var submit      = document.getElementById( 'gg-booking-factory-reset-submit' );
	var feedback    = document.getElementById( 'gg-booking-factory-reset-feedback' );
	var deleteUsers = document.getElementById( 'gg-booking-factory-reset-delete-users' );
	var phrase      = <?php echo wp_json_encode( $phrase_js ); ?>;
	if ( ! input || ! submit ) { return; }
	var nonce       = document.querySelector( '#gg-booking-factory-reset-form [name="gg_factory_reset_nonce"]' ).value;

	// Block native form submission (previously an inline submit handler on the
	// form; moved here for WordPress.org compliance). The reset runs via the
	// AJAX click handler below, never a real form submit.
	var form = document.getElementById( 'gg-booking-factory-reset-form' );
	if ( form ) {
		form.addEventListener( 'submit', function ( e ) { e.preventDefault(); } );
	}

	input.addEventListener( 'input', function () {
		submit.disabled = ( input.value !== phrase );
	} );

	submit.addEventListener( 'click', function () {
		if ( input.value !== phrase ) {
			return;
		}
		if ( ! window.confirm( <?php echo wp_json_encode( $confirm_msg_js ); ?> ) ) {
			return;
		}

		submit.disabled  = true;
		submit.innerText = <?php echo wp_json_encode( $resetting_js ); ?>;

		var body = new URLSearchParams();
		body.append( 'action', 'gather_grove_factory_reset' );
		body.append( 'nonce', nonce );
		body.append( 'confirm', input.value );
		if ( deleteUsers && deleteUsers.checked ) {
			body.append( 'delete_users', '1' );
		}

		function showFeedback( variant, message ) {
			feedback.hidden    = false;
			feedback.className = 'gg-booking-factory-reset-feedback gg-factory-reset-feedback--' + variant;
			feedback.innerText = message;
		}

		fetch( ajaxurl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: body.toString()
		} )
			.then( function ( r ) { return r.json(); } )
			.then( function ( res ) {
				if ( res && res.success ) {
					showFeedback( 'success', res.data && res.data.message ? res.data.message : <?php echo wp_json_encode( $reset_complete_js ); ?> );
					submit.style.display = 'none';
				} else {
					showFeedback( 'error', res && res.data && res.data.message ? res.data.message : <?php echo wp_json_encode( $reset_failed_js ); ?> );
					submit.disabled  = false;
					submit.innerText = <?php echo wp_json_encode( $reset_everything_js ); ?>;
				}
			} )
			.catch( function () {
				showFeedback( 'error', <?php echo wp_json_encode( $network_error_js ); ?> );
				submit.disabled  = false;
				submit.innerText = <?php echo wp_json_encode( $reset_everything_js ); ?>;
			} );
	} );
})();
		<?php
		$inline_js = (string) ob_get_clean();
		wp_add_inline_script( 'gather-grove-admin', $inline_js );
	}

	/**
	 * AJAX handler that performs the wipe.
	 *
	 * Defence in depth: capability check, nonce check, AND confirmation
	 * phrase match. All three must pass before FactoryResetService runs.
	 */
	public function ajax_factory_reset(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error(
				[ 'message' => __( 'Permission denied.', 'gather-grove-booking' ) ],
				403
			);
		}

		check_ajax_referer( self::NONCE_ACTION, 'nonce' );

		$confirm = isset( $_POST['confirm'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['confirm'] ) ) : '';
		if ( $confirm !== self::CONFIRM_PHRASE ) {
			wp_send_json_error(
				[ 'message' => __( 'Confirmation phrase did not match. Reset aborted.', 'gather-grove-booking' ) ],
				400
			);
		}

		$delete_users = ! empty( $_POST['delete_users'] );

		$manifest = FactoryResetService::wipe_all( $delete_users );

		// Re-run the full activation routine so the plugin is immediately
		// usable after reset without requiring a deactivate/reactivate
		// cycle. activate() recreates tables, roles + caps, migration flags,
		// version markers, default taxonomy terms, cron events, and rewrite
		// rules.
		if ( class_exists( '\GatherGrove\Booking\Installer' ) ) {
			\GatherGrove\Booking\Installer::activate();
		}

		\GatherGrove\Booking\Utilities\Logger::info( 'Factory reset executed', [
			'user_id'      => get_current_user_id(),
			'delete_users' => $delete_users,
			'manifest'     => $manifest,
		] );

		$users_deleted = (int) ( $manifest['users_deleted'] ?? 0 );
		$message       = sprintf(
			/* translators: 1: posts deleted, 2: tables dropped, 3: options removed */
			__( 'Reset complete. Removed %1$d records, %2$d tables, and %3$d options.', 'gather-grove-booking' ),
			(int) $manifest['posts_deleted'],
			(int) $manifest['tables_dropped'],
			(int) $manifest['options_deleted']
		);
		if ( $delete_users ) {
			$message .= ' ' . sprintf(
				/* translators: %d: number of WP user accounts deleted */
				_n( 'Removed %d WP user account.', 'Removed %d WP user accounts.', $users_deleted, 'gather-grove-booking' ),
				$users_deleted
			);
		}
		$message .= ' ' . __( 'Plugin reinitialized — you can begin again from a clean slate.', 'gather-grove-booking' );

		wp_send_json_success( [
			'message'  => $message,
			'manifest' => $manifest,
			'redirect' => admin_url( 'admin.php?page=gg-booking-dashboard' ),
		] );
	}
}
