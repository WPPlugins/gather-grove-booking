<?php
/**
 * Gather Grove System Status admin page.
 *
 * Read-only diagnostics surface for verifying a plugin deploy and for
 * capturing a snapshot that studio owners can paste into support tickets:
 *   - Plugin + DB + rewrite version, PHP/WP/OPcache environment
 *   - Migration flag state (human-labelled)
 *   - Custom table column lists
 *
 * Safe to load anytime — no mutations, no external calls.
 *
 * Slug: admin.php?page=gg-booking-system-status
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin\Pages;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Services\EmailHealthService;
use GatherGrove\Booking\Services\DocumentStorageHealth;

final class SystemStatusPage {

	/**
	 * Migration flags the Upgrader checks, mapped to human-readable labels.
	 * Keep in sync with Upgrader::maybe_upgrade() — any new flag should be
	 * added here so studio owners can read it without knowing PHP internals.
	 */
	private const MIGRATION_FLAGS = [
		'gather_grove_migration_clients_base_cols_v2'           => 'Client identity columns',
		'gather_grove_migration_client_profile_v2'              => 'Client profile fields',
		'gather_grove_migration_membership_cols_v3'             => 'Membership billing columns',
		'gather_grove_migration_tnc_col_v2'                     => 'Terms & conditions tracking',
		'gather_grove_migration_add_session_end_datetime_v2'    => 'Session end-time column',
		'gather_grove_migration_session_is_overridden_v2'       => 'Session override flag',
		'gather_grove_migration_promo_restrictions_v2'          => 'Promo code restrictions',
		'gather_grove_migration_transactions_table_v1'          => 'Transactions table',
		'gather_grove_migration_promo_codes_table_v1'           => 'Promo codes table',
		'gather_grove_migration_waiver_signatures_table_v1'     => 'Waiver signatures table',
		'gather_grove_migration_ensure_session_schema_v1'       => 'Session schema safety net',
		'gather_grove_migration_fix_package_booking_payment_v1' => 'Package booking payment fix',
		'gather_grove_migration_backfill_clients_v1'            => 'Client records backfill (initial)',
		'gather_grove_migration_backfill_clients_v2'            => 'Client records backfill (re-run)',
		'gather_grove_migration_backfill_guest_bookings_v1'     => 'Guest booking client records',
		'gather_grove_migration_byhour_fixed'                   => 'Recurrence rule format fix',
		'gather_grove_migration_transactions_backfill_v1'       => 'Transactions history backfill',
	];

	/**
	 * Custom tables to inspect — DbTables keys (NOT raw suffixes). The actual
	 * table name is resolved through DbTables::all() at render time so it
	 * honors the v0.7.75 `wp_gg_booking_*` rename; hardcoding `gg_*` here used
	 * to report every table "missing" on renamed installs.
	 */
	private const TABLES = [
		'sessions',
		'bookings',
		'waitlist',
		'attendance',
		'client_packages',
		'clients',
		'notifications_log',
		'transactions',
		'promo_codes',
		'client_documents',
		'waiver_signatures',
	];

	/**
	 * Renders the System Status panel inline — no outer `.wrap` or `<h1>`.
	 *
	 * Designed to be embedded inside another admin page's wrap (the Settings
	 * page uses this from its "System Status" tab). Caller is responsible for
	 * the capability check on the surrounding page.
	 */
	public function render_panel(): void {
		global $wpdb;

		$plugin_version  = defined( 'GATHER_GROVE_VERSION' ) ? GATHER_GROVE_VERSION : 'unknown';
		$stored_version  = get_option( 'gather_grove_version', 'not set' );
		$db_version      = get_option( 'gather_grove_db_version', 'not set' );
		$rewrite_version = get_option( 'gather_grove_rewrite_version', 'not set' );
		$rewrite_current = defined( 'GATHER_GROVE_REWRITE_VERSION' ) ? GATHER_GROVE_REWRITE_VERSION : 'not defined';

		?>
		<div class="gg-booking-system-status">
			<p class="gg-booking-feedback-cta">
				<a href="https://gathergrove.io/bug-report" target="_blank" rel="noopener noreferrer" class="button button-hero gg-booking-feedback-button">
					<?php esc_html_e( '🐛 Report a bug or request a feature', 'gather-grove-booking' ); ?>
				</a>
			</p>
			<div class="gg-booking-system-status__toolbar">
				<p class="description gg-booking-system-status__intro">
					<?php esc_html_e( 'A read-only snapshot of your plugin installation. Click "Copy for Support" to copy everything below as plain text — useful for pasting into a support ticket.', 'gather-grove-booking' ); ?>
				</p>
				<button type="button" class="button" id="gg-booking-copy-status">
					<?php esc_html_e( 'Copy for Support', 'gather-grove-booking' ); ?>
				</button>
				<span id="gg-booking-copy-status-feedback" class="gg-booking-system-status__feedback" hidden>
					<?php esc_html_e( 'Copied to clipboard', 'gather-grove-booking' ); ?>
				</span>
			</div>

			<div id="gg-booking-status-snapshot">

				<h2><?php esc_html_e( 'Deployment Health', 'gather-grove-booking' ); ?></h2>
				<table class="widefat striped gg-booking-status-table">
					<tbody>
						<tr>
							<th scope="row"><?php esc_html_e( 'Plugin version', 'gather-grove-booking' ); ?></th>
							<td>
								<code><?php echo esc_html( $plugin_version ); ?></code>
								<?php if ( (string) $stored_version !== (string) $plugin_version && 'not set' !== $stored_version ) : ?>
									<span class="gg-booking-status-text--warn">
										⚠ <?php esc_html_e( 'database option reports', 'gather-grove-booking' ); ?>
										<code><?php echo esc_html( (string) $stored_version ); ?></code>
									</span>
								<?php endif; ?>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Database schema version', 'gather-grove-booking' ); ?></th>
							<td><code><?php echo esc_html( (string) $db_version ); ?></code></td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Rewrite rules version', 'gather-grove-booking' ); ?></th>
							<td>
								<code><?php echo esc_html( (string) $rewrite_version ); ?></code>
								<?php if ( (string) $rewrite_version !== (string) $rewrite_current ) : ?>
									<span class="gg-booking-status-text--warn">
										⚠ <?php esc_html_e( 'will be flushed on next admin page load', 'gather-grove-booking' ); ?>
									</span>
								<?php endif; ?>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'WordPress', 'gather-grove-booking' ); ?></th>
							<td><code><?php echo esc_html( get_bloginfo( 'version' ) ); ?></code></td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'PHP', 'gather-grove-booking' ); ?></th>
							<td><code><?php echo esc_html( PHP_VERSION ); ?></code></td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'PHP OPcache', 'gather-grove-booking' ); ?></th>
							<td>
								<?php
								if ( function_exists( 'opcache_get_status' ) ) {
									$status = @opcache_get_status( false );
									if ( is_array( $status ) && ! empty( $status['opcache_enabled'] ) ) {
										echo '<span>' . esc_html__( 'Enabled', 'gather-grove-booking' ) . '</span> ';
										echo '<span class="gg-booking-status-hint">— ';
										esc_html_e( 'compiled code is cached for performance; WordPress handles invalidation during plugin updates', 'gather-grove-booking' );
										echo '</span>';
									} else {
										echo '<span>' . esc_html__( 'Disabled', 'gather-grove-booking' ) . '</span>';
									}
								} else {
									echo '<span>' . esc_html__( 'Not available', 'gather-grove-booking' ) . '</span>';
								}
								?>
							</td>
						</tr>
					</tbody>
				</table>

					<?php $this->render_email_health(); ?>

					<?php $this->render_document_storage_health(); ?>

					<h2 class="gg-booking-status-section-h2"><?php esc_html_e( 'Migrations', 'gather-grove-booking' ); ?></h2>
				<p class="description">
					<?php esc_html_e( 'Each migration is a one-time database update applied when the plugin is installed or upgraded. "Completed" means the update has been applied. "Pending" is normal if the related feature was added in a release you have not yet received.', 'gather-grove-booking' ); ?>
				</p>
				<table class="widefat striped gg-booking-status-table gg-booking-status-table--migrations">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Migration', 'gather-grove-booking' ); ?></th>
							<th><?php esc_html_e( 'Status', 'gather-grove-booking' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( self::MIGRATION_FLAGS as $flag => $label ) : ?>
							<?php $set = (bool) get_option( $flag ); ?>
							<tr>
								<td>
									<?php echo esc_html( $label ); ?>
									<div class="gg-booking-status-flag">
										(<code><?php echo esc_html( $flag ); ?></code>)
									</div>
								</td>
								<td>
									<?php if ( $set ) : ?>
										<span class="gg-booking-status-text--success">✓
											<?php esc_html_e( 'Completed', 'gather-grove-booking' ); ?>
										</span>
									<?php else : ?>
										<span class="gg-booking-status-text--warn">●
											<?php esc_html_e( 'Pending', 'gather-grove-booking' ); ?>
										</span>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>

				<h2 class="gg-booking-status-section-h2"><?php esc_html_e( 'Database Schema', 'gather-grove-booking' ); ?></h2>
				<p class="description">
					<?php esc_html_e( 'Every custom table the plugin uses and the columns present on each. If a table is missing or a column is missing, the matching migration above should be marked Pending — if it is instead marked Completed but the column is missing, the plugin will retry automatically on the next page load.', 'gather-grove-booking' ); ?>
				</p>

				<?php $table_map = DbTables::all(); ?>
				<?php foreach ( self::TABLES as $key ) : ?>
					<?php
					// Resolve the canonical (rename-aware) table name.
					$table   = $table_map[ $key ] ?? ( $wpdb->prefix . 'gg_' . $key );
					$exists  = (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table;
					$columns = $exists ? $wpdb->get_results( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ) ) : [];
					?>
					<h3 class="gg-booking-status-section-h3">
						<code><?php echo esc_html( $table ); ?></code>
						<?php if ( ! $exists ) : ?>
							<span class="gg-booking-status-text--error gg-booking-status-h3-note">
								— <?php esc_html_e( 'table missing', 'gather-grove-booking' ); ?>
							</span>
						<?php else : ?>
							<span class="gg-booking-status-hint gg-booking-status-h3-note">
								(<?php echo count( (array) $columns ); ?>
								<?php esc_html_e( 'columns', 'gather-grove-booking' ); ?>)
							</span>
						<?php endif; ?>
					</h3>
					<?php if ( $exists && ! empty( $columns ) ) : ?>
						<table class="widefat striped gg-booking-status-table">
							<thead>
								<tr>
									<th><?php esc_html_e( 'Column', 'gather-grove-booking' ); ?></th>
									<th><?php esc_html_e( 'Type', 'gather-grove-booking' ); ?></th>
									<th><?php esc_html_e( 'Null', 'gather-grove-booking' ); ?></th>
									<th><?php esc_html_e( 'Default', 'gather-grove-booking' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $columns as $column ) : ?>
									<tr>
										<td><code><?php echo esc_html( $column->Field ); ?></code></td>
										<td><?php echo esc_html( $column->Type ); ?></td>
										<td><?php echo esc_html( $column->Null ); ?></td>
										<td><?php echo esc_html( (string) $column->Default ); ?></td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					<?php endif; ?>
				<?php endforeach; ?>

			</div><!-- /#gg-booking-status-snapshot -->
		</div>

		<?php
		$copy_prompt_js = esc_html__( 'Copy the text below:', 'gather-grove-booking' );

		ob_start();
		?>
( function () {
	'use strict';

	var btn      = document.getElementById( 'gg-booking-copy-status' );
	var feedback = document.getElementById( 'gg-booking-copy-status-feedback' );
	var root     = document.getElementById( 'gg-booking-status-snapshot' );

	if ( ! btn || ! feedback || ! root ) { return; }

	function buildPlainText() {
		var lines = [];
		lines.push( 'Gather Grove — System Status' );
		lines.push( 'Captured: ' + new Date().toISOString() );
		lines.push( 'Site: ' + window.location.origin );
		lines.push( '' );

		root.querySelectorAll( 'h2, h3, table.gg-booking-status-table' ).forEach( function ( el ) {
			if ( 'H2' === el.tagName ) {
				lines.push( '' );
				lines.push( '== ' + el.textContent.trim() + ' ==' );
				lines.push( '' );
				return;
			}
			if ( 'H3' === el.tagName ) {
				lines.push( '' );
				lines.push( '-- ' + el.textContent.replace( /\s+/g, ' ' ).trim() + ' --' );
				return;
			}
			// Table: emit each row as "col1 | col2 | ..."
			el.querySelectorAll( 'tr' ).forEach( function ( tr ) {
				var cells = Array.prototype.slice.call( tr.querySelectorAll( 'th, td' ) )
					.map( function ( c ) { return c.textContent.replace( /\s+/g, ' ' ).trim(); } );
				if ( cells.length ) {
					lines.push( cells.join( ' | ' ) );
				}
			} );
		} );

		return lines.join( '\n' );
	}

	btn.addEventListener( 'click', function () {
		var text = buildPlainText();

		var done = function () {
			feedback.hidden = false;
			window.setTimeout( function () { feedback.hidden = true; }, 2500 );
		};

		if ( navigator.clipboard && navigator.clipboard.writeText ) {
			navigator.clipboard.writeText( text ).then( done, function () {
				window.prompt( <?php echo wp_json_encode( $copy_prompt_js ); ?>, text );
			} );
		} else {
			window.prompt( <?php echo wp_json_encode( $copy_prompt_js ); ?>, text );
		}
	} );
}() );
		<?php
		$inline_js = (string) ob_get_clean();
		wp_add_inline_script( 'gather-grove-admin', $inline_js );
	}

	/**
	 * Renders the Email Deliverability section: a status table (sender,
	 * delivery method, domain alignment), any "how to fix" guidance, and a
	 * one-click "Send Test Email" tool that reports the real sender + transport
	 * the email actually went out on.
	 *
	 * Reads from EmailHealthService (pure / read-only). The interactive tool
	 * markup is a <button> + a result <div> — neither is an h2/h3/table, so the
	 * "Copy for Support" routine (which only walks those) ignores it cleanly.
	 */
	/**
	 * Renders the Document Storage section — where private client documents
	 * live, and whether the web server will hand one to a stranger.
	 *
	 * Reads from DocumentStorageHealth, which probes the real storage root
	 * over HTTP with a throwaway canary rather than trusting that the
	 * `.htaccess` deny in the folder does anything (nginx ignores it).
	 */
	private function render_document_storage_health(): void {
		$health = DocumentStorageHealth::check();

		$exposed = DocumentStorageHealth::VERDICT_EXPOSED === $health['verdict'];
		$unknown = DocumentStorageHealth::VERDICT_UNKNOWN === $health['verdict'];

		if ( $exposed ) {
			$mark = '<span class="gg-booking-status-text--warn">⚠ ' . esc_html__( 'Publicly readable', 'gather-grove-booking' ) . '</span>';
		} elseif ( $unknown ) {
			$mark = '<span class="gg-booking-status-text--warn">? ' . esc_html__( 'Could not be checked', 'gather-grove-booking' ) . '</span>';
		} else {
			$mark = '<span class="gg-booking-status-text--success">✓ ' . esc_html__( 'Not reachable from the web', 'gather-grove-booking' ) . '</span>';
		}

		?>
		<h2 class="gg-booking-status-section-h2"><?php esc_html_e( 'Document Storage', 'gather-grove-booking' ); ?></h2>
		<p class="description">
			<?php esc_html_e( 'Files you upload to a client — handbooks, agreements, health information — are stored outside the Media Library and are meant to be readable only through Gather Grove. This checks whether your web server agrees, by trying to fetch a test file the same way a stranger would.', 'gather-grove-booking' ); ?>
		</p>
		<table class="widefat striped gg-booking-status-table">
			<tbody>
				<tr>
					<th scope="row"><?php esc_html_e( 'Storage location', 'gather-grove-booking' ); ?></th>
					<td><code><?php echo esc_html( $health['root'] ); ?></code></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Inside the website folder', 'gather-grove-booking' ); ?></th>
					<td><?php echo $health['inside_web_root'] ? esc_html__( 'Yes', 'gather-grove-booking' ) : esc_html__( 'No', 'gather-grove-booking' ); ?></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Files encrypted on disk', 'gather-grove-booking' ); ?></th>
					<td>
						<?php
						$gg_encrypts = \GatherGrove\Booking\Services\DocumentCipher::is_available();
						$gg_enc_mark = $gg_encrypts
							? '<span class="gg-booking-status-text--success">✓ ' . esc_html__( 'Yes (AES-256-GCM)', 'gather-grove-booking' ) . '</span>'
							: '<span class="gg-booking-status-text--warn">⚠ ' . esc_html__( 'No — OpenSSL unavailable on this server', 'gather-grove-booking' ) . '</span>';
						// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static markup built above.
						echo wp_kses( $gg_enc_mark, \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
						?>
					</td>
				</tr>
				<?php if ( $gg_encrypts ) : ?>
				<tr>
					<th scope="row"><?php esc_html_e( 'Encryption key', 'gather-grove-booking' ); ?></th>
					<td>
						<?php echo esc_html( \GatherGrove\Booking\Services\DocumentCipher::key_location() ); ?>
						<span class="gg-booking-status-hint">
							<?php esc_html_e( '— back this up with your database. Without it, stored documents cannot be opened.', 'gather-grove-booking' ); ?>
						</span>
					</td>
				</tr>
				<?php endif; ?>
				<tr>
					<th scope="row"><?php esc_html_e( 'Reachable from the web', 'gather-grove-booking' ); ?></th>
					<td>
						<?php
						// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static markup built above.
						echo wp_kses( $mark, \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
						?>
						<?php if ( $health['http_code'] > 0 ) : ?>
							<span class="gg-booking-status-hint">
								<?php
								/* translators: %d: HTTP status code returned by the test fetch */
								printf( esc_html__( '(test fetch returned HTTP %d)', 'gather-grove-booking' ), (int) $health['http_code'] );
								?>
							</span>
						<?php endif; ?>
					</td>
				</tr>
			</tbody>
		</table>

		<?php if ( $exposed ) : ?>
			<div class="gg-booking-email-health__issues">
				<div class="gg-booking-email-health__issue">
					<p class="gg-booking-email-health__issue-label">
						<span class="gg-booking-status-text--warn">⚠</span>
						<?php esc_html_e( 'Your client documents can be downloaded by anyone who has the link.', 'gather-grove-booking' ); ?>
					</p>
					<p class="description">
						<?php esc_html_e( 'The folder contains an .htaccess rule that blocks direct access, but nginx — which most managed WordPress hosting uses — ignores that file. Filenames are long random strings, so nobody can guess or browse to one, but a link that leaks (in a backup, a server log, or browser history) would work for anyone who opened it.', 'gather-grove-booking' ); ?>
					</p>
					<p class="description">
						<strong><?php esc_html_e( 'How to fix it:', 'gather-grove-booking' ); ?></strong>
						<?php esc_html_e( 'Ask your host for a folder outside the website directory, then add this to wp-config.php:', 'gather-grove-booking' ); ?>
					</p>
					<p><code>define( 'GATHER_GROVE_PRIVATE_DIR', '/path/outside/your/site/gg-documents' );</code></p>
					<p class="description">
						<?php esc_html_e( 'Existing files are not moved automatically. After setting the path, ask your developer to run the relocation, or contact support and we will walk you through it.', 'gather-grove-booking' ); ?>
					</p>
				</div>
			</div>
		<?php endif; ?>
		<?php
	}

	private function render_email_health(): void {
		$health = EmailHealthService::check();

		$ok_mark   = '<span class="gg-booking-status-text--success">✓ ' . esc_html__( 'OK', 'gather-grove-booking' ) . '</span>';
		$warn_mark = '<span class="gg-booking-status-text--warn">⚠ ' . esc_html__( 'Needs attention', 'gather-grove-booking' ) . '</span>';

		?>
		<h2 class="gg-booking-status-section-h2"><?php esc_html_e( 'Email Deliverability', 'gather-grove-booking' ); ?></h2>
		<p class="description">
			<?php esc_html_e( 'Whether your studio\'s emails (booking confirmations, password resets, welcome emails) are set up to reach inboxes rather than spam folders. The sender name is already branded to your studio; this section checks the delivery side.', 'gather-grove-booking' ); ?>
		</p>
		<table class="widefat striped gg-booking-status-table">
			<tbody>
				<tr>
					<th scope="row"><?php esc_html_e( 'Sender name', 'gather-grove-booking' ); ?></th>
					<td>
						<code><?php echo esc_html( $health['sender_name'] ); ?></code>
						<?php
						// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static markup built above.
						echo wp_kses( ' ' . ( $health['sender_branded'] ? $ok_mark : $warn_mark ), \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
						?>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Sender address', 'gather-grove-booking' ); ?></th>
					<td><code><?php echo esc_html( $health['sender_email'] ); ?></code></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Delivery method', 'gather-grove-booking' ); ?></th>
					<td>
						<?php echo esc_html( $health['transport'] ); ?>
						<?php
						// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static markup built above.
						echo wp_kses( ' ' . ( $health['transport_ok'] ? $ok_mark : $warn_mark ), \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
						?>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Sender domain matches site', 'gather-grove-booking' ); ?></th>
					<td>
						<code><?php echo esc_html( $health['sender_domain'] !== '' ? $health['sender_domain'] : '—' ); ?></code>
						<span class="gg-booking-status-hint">
							<?php
							/* translators: %s: site domain */
							printf( esc_html__( '(site: %s)', 'gather-grove-booking' ), esc_html( $health['site_domain'] !== '' ? $health['site_domain'] : '—' ) );
							?>
						</span>
						<?php
						// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static markup built above.
						echo wp_kses( ' ' . ( $health['domain_aligned'] ? $ok_mark : $warn_mark ), \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
						?>
					</td>
				</tr>
			</tbody>
		</table>

		<?php if ( ! empty( $health['issues'] ) ) : ?>
			<div class="gg-booking-email-health__issues">
				<?php foreach ( $health['issues'] as $issue ) : ?>
					<div class="gg-booking-email-health__issue">
						<p class="gg-booking-email-health__issue-label">
							<span class="gg-booking-status-text--warn">⚠</span>
							<strong><?php echo esc_html( $issue['label'] ); ?></strong>
						</p>
						<p class="description"><?php echo esc_html( $issue['detail'] ); ?></p>
					</div>
				<?php endforeach; ?>
			</div>
		<?php else : ?>
			<p class="description gg-booking-email-health__all-clear">
				<span class="gg-booking-status-text--success">✓</span>
				<?php esc_html_e( 'Your email setup looks good. Send a test below to confirm.', 'gather-grove-booking' ); ?>
			</p>
		<?php endif; ?>

		<div class="gg-booking-email-health__test">
			<button type="button" class="button" id="gg-booking-send-test-email"
				data-nonce="<?php echo esc_attr( wp_create_nonce( 'gather_grove_send_test_email' ) ); ?>">
				<?php esc_html_e( 'Send Test Email', 'gather-grove-booking' ); ?>
			</button>
			<span class="gg-booking-email-health__test-hint description">
				<?php
				$current = wp_get_current_user();
				$to      = $current instanceof \WP_User ? $current->user_email : '';
				/* translators: %s: the logged-in admin's email address */
				printf( esc_html__( 'Sends a test message to your account (%s) and reports exactly how it was delivered.', 'gather-grove-booking' ), esc_html( $to ) );
				?>
			</span>
			<div id="gg-booking-test-email-result" class="gg-booking-email-health__test-result" hidden></div>
		</div>
		<?php

		$i18n = [
			'sending' => __( 'Sending…', 'gather-grove-booking' ),
			'button'  => __( 'Send Test Email', 'gather-grove-booking' ),
			'generic' => __( 'Could not send the test email. Please try again.', 'gather-grove-booking' ),
		];

		ob_start();
		?>
( function () {
	'use strict';

	var btn    = document.getElementById( 'gg-booking-send-test-email' );
	var result = document.getElementById( 'gg-booking-test-email-result' );
	if ( ! btn || ! result || typeof ajaxurl === 'undefined' ) { return; }

	var i18n = <?php echo wp_json_encode( $i18n ); ?>;

	btn.addEventListener( 'click', function () {
		btn.disabled    = true;
		btn.textContent = i18n.sending;
		result.hidden   = true;
		result.className = 'gg-booking-email-health__test-result';

		var body = new URLSearchParams();
		body.append( 'action', 'gather_grove_send_test_email' );
		body.append( 'nonce', btn.getAttribute( 'data-nonce' ) || '' );

		fetch( ajaxurl, {
			method:      'POST',
			credentials: 'same-origin',
			headers:     { 'Content-Type': 'application/x-www-form-urlencoded' },
			body:        body.toString()
		} )
			.then( function ( r ) { return r.json(); } )
			.then( function ( res ) {
				var ok  = res && res.success;
				var msg = ( res && res.data && res.data.message ) ? res.data.message : i18n.generic;
				result.hidden = false;
				result.classList.add( ok ? 'is-success' : 'is-error' );
				result.textContent = msg;
			} )
			.catch( function () {
				result.hidden = false;
				result.classList.add( 'is-error' );
				result.textContent = i18n.generic;
			} )
			.finally( function () {
				btn.disabled    = false;
				btn.textContent = i18n.button;
			} );
	} );
}() );
		<?php
		$inline_js = (string) ob_get_clean();
		wp_add_inline_script( 'gather-grove-admin', $inline_js );
	}
}
