<?php
/**
 * Gather Grove Dashboard admin page.
 *
 * Displays at-a-glance stats, today's schedule, and recent bookings.
 * Stat cards are cached in a 5-minute transient keyed 'gather_grove_dashboard_stats'.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin\Pages;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Admin\StarterPageImporter;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Services\DashboardStatsService;
use GatherGrove\Booking\Utilities\BookingAmountDisplay;
use GatherGrove\Booking\Utilities\CurrencyHelper;
use GatherGrove\Booking\Utilities\DateTimeHelper;

final class DashboardPage {

	/**
	 * Registers transient-invalidation hooks.
	 * Called once from Admin::init() so hooks fire before admin_menu.
	 */
	public function init(): void {
		add_action( 'gather_grove_booking_confirmed', [ $this, 'invalidate_stats_cache' ] );
		add_action( 'gather_grove_booking_cancelled', [ $this, 'invalidate_stats_cache' ] );
	}

	/**
	 * Deletes the cached stats transient.
	 * Hooked to gather_grove_booking_confirmed and gather_grove_booking_cancelled.
	 */
	public function invalidate_stats_cache(): void {
		DashboardStatsService::invalidate();
	}

	/**
	 * Renders the Dashboard admin page.
	 */
	public function render(): void {
		if ( ! current_user_can( 'gg_manage_classes' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'gather-grove-booking' ) );
		}

		$stats           = $this->get_stats();
		$todays_sessions = $this->get_todays_sessions();
		$recent_bookings = $this->get_recent_bookings();
		$timezone        = DateTimeHelper::get_site_timezone();
		$date_format     = SettingsManager::get( 'general.date_format', get_option( 'date_format', 'F j, Y' ) );
		$time_format     = SettingsManager::get( 'general.time_format', get_option( 'time_format', 'g:i a' ) );
		$currency        = SettingsManager::get( 'general.currency', 'USD' );

		?>
		<div class="wrap gg-booking-dashboard">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Gather Grove Dashboard', 'gather-grove-booking' ); ?></h1>
			<hr class="wp-header-end">

			<?php $this->render_starter_import_card(); ?>
			<?php $this->render_theme_builder_info(); ?>

			<!-- ── Stat Cards ─────────────────────────────────────────────── -->
			<div class="gg-booking-stat-cards">

				<div class="gg-booking-stat-card">
					<span class="gg-booking-stat-card__value"><?php echo esc_html( (string) $stats['todays_sessions'] ); ?></span>
					<span class="gg-booking-stat-card__label"><?php esc_html_e( "Today's Sessions", 'gather-grove-booking' ); ?></span>
				</div>

				<div class="gg-booking-stat-card">
					<span class="gg-booking-stat-card__value"><?php echo esc_html( (string) $stats['todays_bookings'] ); ?></span>
					<span class="gg-booking-stat-card__label"><?php esc_html_e( "Today's Bookings", 'gather-grove-booking' ); ?></span>
				</div>

				<div class="gg-booking-stat-card">
					<span class="gg-booking-stat-card__value">
						<?php echo esc_html( CurrencyHelper::format( $stats['weekly_revenue'], $currency ) ); ?>
					</span>
					<span class="gg-booking-stat-card__label"><?php esc_html_e( "This Week's Revenue", 'gather-grove-booking' ); ?></span>
				</div>

				<div class="gg-booking-stat-card">
					<span class="gg-booking-stat-card__value"><?php echo esc_html( (string) $stats['active_clients'] ); ?></span>
					<span class="gg-booking-stat-card__label"><?php esc_html_e( 'Active Clients (30d)', 'gather-grove-booking' ); ?></span>
				</div>

			</div><!-- .gg-booking-stat-cards -->

			<!-- ── Two-Column Layout ──────────────────────────────────────── -->
			<div class="gg-booking-dashboard-columns">

				<!-- Today's Schedule -->
				<div class="gg-booking-dashboard-column">
					<h2><?php esc_html_e( "Today's Schedule", 'gather-grove-booking' ); ?></h2>

					<?php if ( empty( $todays_sessions ) ) : ?>
						<p class="gg-booking-empty-row"><?php esc_html_e( 'No sessions scheduled today.', 'gather-grove-booking' ); ?></p>
					<?php else : ?>
						<table class="wp-list-table widefat fixed striped">
							<thead>
								<tr>
									<th><?php esc_html_e( 'Class', 'gather-grove-booking' ); ?></th>
									<th><?php esc_html_e( 'Time', 'gather-grove-booking' ); ?></th>
									<th><?php esc_html_e( 'Instructor', 'gather-grove-booking' ); ?></th>
									<th><?php esc_html_e( 'Seats', 'gather-grove-booking' ); ?></th>
									<th><?php esc_html_e( 'Status', 'gather-grove-booking' ); ?></th>
								</tr>
							</thead>
							<tbody>
							<?php foreach ( $todays_sessions as $session ) :
								try {
									$local_dt = DateTimeHelper::to_local(
										DateTimeHelper::from_db( $session->start_datetime ),
										$timezone
									);
								} catch ( \Exception $e ) {
									continue;
								}
								$sessions_url = add_query_arg(
									[
										'page'       => 'gg-booking-sessions',
										'session_id' => absint( $session->id ),
									],
									admin_url( 'admin.php' )
								);
							?>
								<tr>
									<td>
										<a href="<?php echo esc_url( $sessions_url ); ?>">
											<?php echo esc_html( $session->class_name ?? '—' ); ?>
										</a>
									</td>
									<td><?php echo esc_html( $local_dt->format( $time_format ) ); ?></td>
									<td><?php echo esc_html( $session->instructor_name ?? '—' ); ?></td>
									<td><?php echo esc_html( $session->seats_taken . ' / ' . $session->capacity ); ?></td>
									<td>
										<?php
										echo wp_kses(
											$this->render_badge( $session->status ),
											[ 'span' => [ 'class' => [] ] ]
										);
										?>
									</td>
								</tr>
							<?php endforeach; ?>
							</tbody>
						</table>
					<?php endif; ?>
				</div><!-- today's schedule -->

				<!-- Recent Bookings -->
				<div class="gg-booking-dashboard-column">
					<h2><?php esc_html_e( 'Recent Bookings', 'gather-grove-booking' ); ?></h2>

					<?php if ( empty( $recent_bookings ) ) : ?>
						<p class="gg-booking-empty-row"><?php esc_html_e( 'No recent bookings.', 'gather-grove-booking' ); ?></p>
					<?php else : ?>
						<table class="wp-list-table widefat fixed striped">
							<thead>
								<tr>
									<th><?php esc_html_e( 'Client', 'gather-grove-booking' ); ?></th>
									<th><?php esc_html_e( 'Class', 'gather-grove-booking' ); ?></th>
									<th><?php esc_html_e( 'Session', 'gather-grove-booking' ); ?></th>
									<th><?php esc_html_e( 'Amount', 'gather-grove-booking' ); ?></th>
									<th><?php esc_html_e( 'Status', 'gather-grove-booking' ); ?></th>
								</tr>
							</thead>
							<tbody>
							<?php foreach ( $recent_bookings as $booking ) :
								try {
									$local_dt = DateTimeHelper::to_local(
										DateTimeHelper::from_db( $booking->session_start ),
										$timezone
									);
								} catch ( \Exception $e ) {
									$local_dt = null;
								}

								$is_registered = ! empty( $booking->client_id );
								$client_name   = $is_registered
									? ( $booking->display_name
										?: ( ! empty( $booking->gg_client_name )
											? $booking->gg_client_name
											: sprintf(
												/* translators: %d: client ID */
												__( 'Client #%d', 'gather-grove-booking' ),
												absint( $booking->client_id )
											) ) )
									: ( $booking->guest_name ?: __( 'Guest', 'gather-grove-booking' ) );

								$client_url = ( $is_registered && ! empty( $booking->wp_user_id ) )
									? add_query_arg(
										[
											'page'    => 'gg-booking-clients',
											'view'    => 'detail',
											'user_id' => absint( $booking->wp_user_id ),
										],
										admin_url( 'admin.php' )
									)
									: '';
							?>
								<tr>
									<td>
										<?php if ( $client_url ) : ?>
											<a href="<?php echo esc_url( $client_url ); ?>"><?php echo esc_html( $client_name ); ?></a>
										<?php else : ?>
											<?php echo esc_html( $client_name ); ?>
										<?php endif; ?>
									</td>
									<td><?php echo esc_html( $booking->class_name ?? '—' ); ?></td>
									<td>
										<?php echo $local_dt
											? esc_html( $local_dt->format( $date_format . ' ' . $time_format ) )
											: '—'; ?>
									</td>
									<td><?php
										$amount_cell = BookingAmountDisplay::enrollment_cell( $booking, $currency )
											?? BookingAmountDisplay::coverage_cell( $booking );
										echo null !== $amount_cell
											? wp_kses( $amount_cell, BookingAmountDisplay::ALLOWED_HTML )
											: esc_html( CurrencyHelper::format( (float) $booking->amount_paid, $currency ) );
									?></td>
									<td>
										<?php
										echo wp_kses(
											$this->render_badge( BookingAmountDisplay::payment_badge_value( $booking ) ),
											[ 'span' => [ 'class' => [] ] ]
										);
										echo ' ';
										echo wp_kses(
											$this->render_badge( $booking->status ),
											[ 'span' => [ 'class' => [] ] ]
										);
										?>
									</td>
								</tr>
							<?php endforeach; ?>
							</tbody>
						</table>
					<?php endif; ?>
				</div><!-- recent bookings -->

			</div><!-- .gg-booking-dashboard-columns -->
		</div><!-- .wrap -->
		<?php
	}

	/**
	 * Renders the one-click starter page + Theme Builder template import card.
	 *
	 * Always rendered (it doubles as a "regenerate missing pages" manager), but
	 * the card is a native <details> element: expanded during setup (something
	 * missing) and collapsed-by-default once every page + template is present,
	 * so it stops eating dashboard real estate while staying one click away.
	 *
	 * Only renders for users with the settings capability (matching the
	 * AJAX handler's cap check), since the import writes to plugin settings.
	 */
	private function render_starter_import_card(): void {
		if ( ! current_user_can( 'gg_manage_settings' ) ) {
			return;
		}

		// Per-page status. "Exists" = the stored URL resolves to a currently-
		// published page (deleting a page in WP frees the slot to be re-created).
		// Re-running the importer creates only what's missing and leaves
		// existing pages untouched, so this card is ALWAYS shown — it doubles
		// as a "regenerate missing pages" manager (Phase 3d). Includes the
		// Services/appointments page added in PR-C.
		$page_defs = [
			'schedule'             => [ 'general.schedule_page_url',             __( 'Schedule', 'gather-grove-booking' ) ],
			'booking'              => [ 'general.booking_page_url',              __( 'Book a Class', 'gather-grove-booking' ) ],
			'my_account'           => [ 'general.my_account_page_url',           __( 'My Account', 'gather-grove-booking' ) ],
			'instructor_dashboard' => [ 'general.instructor_dashboard_page_url', __( 'Instructor Dashboard', 'gather-grove-booking' ) ],
			'memberships'          => [ 'general.memberships_page_url',          __( 'Packages & Memberships', 'gather-grove-booking' ) ],
			'services'             => [ 'general.services_page_url',             __( 'Services (appointments)', 'gather-grove-booking' ) ],
			'login'                => [ 'general.login_page_url',                __( 'Login', 'gather-grove-booking' ) ],
			'password_reset'       => [ 'general.password_reset_page_url',       __( 'Password Reset', 'gather-grove-booking' ) ],
		];

		$page_status   = [];
		$missing_pages = 0;
		foreach ( $page_defs as $key => $def ) {
			$exists                = StarterPageImporter::url_points_to_published_page( (string) SettingsManager::get( $def[0], '' ) );
			$page_status[ $key ]   = [ 'label' => $def[1], 'exists' => $exists ];
			$missing_pages        += $exists ? 0 : 1;
		}

		$class_template       = get_page_by_path( 'gg-booking-tmpl-class', OBJECT, 'elementor_library' );
		$instructor_template  = get_page_by_path( 'gg-booking-tmpl-instructor', OBJECT, 'elementor_library' );
		$service_template     = get_page_by_path( 'gg-booking-tmpl-service', OBJECT, 'elementor_library' );
		$location_template    = get_page_by_path( 'gg-booking-tmpl-location', OBJECT, 'elementor_library' );
		$class_archive        = get_page_by_path( 'gg-booking-tmpl-class-archive', OBJECT, 'elementor_library' );
		$instructor_archive   = get_page_by_path( 'gg-booking-tmpl-instructor-archive', OBJECT, 'elementor_library' );
		$room_template        = get_page_by_path( 'gg-booking-tmpl-room', OBJECT, 'elementor_library' );
		$location_archive     = get_page_by_path( 'gg-booking-tmpl-location-archive', OBJECT, 'elementor_library' );
		$room_archive         = get_page_by_path( 'gg-booking-tmpl-room-archive', OBJECT, 'elementor_library' );
		$elementor_pro_active = defined( 'ELEMENTOR_PRO_VERSION' );
		$templates            = [
			__( 'Class single-page template', 'gather-grove-booking' )    => ( $class_template instanceof \WP_Post ),
			__( 'Instructor Profile template', 'gather-grove-booking' )   => ( $instructor_template instanceof \WP_Post ),
			__( 'Service single-page template', 'gather-grove-booking' )  => ( $service_template instanceof \WP_Post ),
			__( 'Location single-page template', 'gather-grove-booking' ) => ( $location_template instanceof \WP_Post ),
			__( 'Room single-page template', 'gather-grove-booking' )     => ( $room_template instanceof \WP_Post ),
			__( 'Classes archive template', 'gather-grove-booking' )      => ( $class_archive instanceof \WP_Post ),
			__( 'Team archive template', 'gather-grove-booking' )         => ( $instructor_archive instanceof \WP_Post ),
			__( 'Locations archive template', 'gather-grove-booking' )    => ( $location_archive instanceof \WP_Post ),
			__( 'Rooms archive template', 'gather-grove-booking' )        => ( $room_archive instanceof \WP_Post ),
		];

		
		// (they can't be created without it).
		$missing_templates = 0;
		if ( $elementor_pro_active ) {
			foreach ( $templates as $ok ) {
				$missing_templates += $ok ? 0 : 1;
			}
		}

		$all_present  = ( 0 === $missing_pages + $missing_templates );
		$get_nonce    = wp_create_nonce( 'gather_grove_get_pages_for_import' );
		$import_nonce = wp_create_nonce( 'gather_grove_import_starter_pages' );

		?>
		<details class="gg-booking-starter-import-card postbox"<?php echo $all_present ? '' : ' open'; ?> style="max-width:720px;margin:16px 0 24px;padding:0;">
			<summary class="gg-booking-starter-import__summary">
				<span class="gg-booking-starter-import__summary-title"><?php echo esc_html( $all_present ? __( 'Studio pages', 'gather-grove-booking' ) : __( 'Set up your studio pages in one click', 'gather-grove-booking' ) ); ?></span>
				<?php if ( $all_present ) : ?>
					<span class="gg-booking-starter-import__summary-hint"><?php esc_html_e( 'All pages in place — click to manage', 'gather-grove-booking' ); ?></span>
				<?php endif; ?>
			</summary>
			<div class="inside">

				<p style="margin:0 0 12px;">
					<?php
					echo esc_html(
						$all_present
							? __( 'All your studio pages are in place. You can re-create any that go missing — e.g. a page you deleted, or a new one added by an update. Existing pages are left untouched.', 'gather-grove-booking' )
							: __( 'Gather Grove will create the missing pages below, pre-built with the right Elementor widgets, and configure their URLs in Settings. Existing pages are left untouched.', 'gather-grove-booking' )
					);
					?>
				</p>

				<?php
				// Studio-name safeguard: starter pages bake the studio name into
				// their headings/copy AT IMPORT TIME (read from branding.studio_name,
				// falling back to the site title). If it's unset, nudge the studio
				// to set it first so their pages advertise THEIR business, not the
				// site title. Warn-only — never blocks the import.
				$studio_name = trim( (string) SettingsManager::get( 'branding.studio_name', '' ) );
				if ( '' === $studio_name ) :
					$branding_url = admin_url( 'admin.php?page=gg-booking-settings&tab=branding' );
					?>
					<div class="notice notice-warning inline" style="margin:0 0 16px;padding:10px 12px;">
						<p style="margin:0;">
							<strong><?php esc_html_e( 'Set your studio name first.', 'gather-grove-booking' ); ?></strong>
							<?php
							printf(
								/* translators: %s: the WordPress site title used as a fallback. */
								esc_html__( 'These pages use your studio name in their headings and copy. You haven\'t set one yet, so they\'ll fall back to your site title (%s) — set it now so your pages advertise your business.', 'gather-grove-booking' ),
								esc_html( (string) get_bloginfo( 'name' ) )
							);
							?>
							<a href="<?php echo esc_url( $branding_url ); ?>"><?php esc_html_e( 'Set studio name →', 'gather-grove-booking' ); ?></a>
						</p>
					</div>
					<?php
				endif;
				?>

				<ul class="gg-booking-starter-status" style="margin:0 0 16px;line-height:1.9;list-style:none;padding:0;">
					<?php foreach ( $page_status as $row ) : ?>
						<li>
							<?php if ( $row['exists'] ) : ?>
								<span aria-hidden="true" style="color:#00a32a;font-weight:bold;">&#10003;</span>
								<?php echo esc_html( $row['label'] ); ?>
							<?php else : ?>
								<span aria-hidden="true" style="color:#c3c4c7;">&#9675;</span>
								<?php echo esc_html( $row['label'] ); ?>
								<em style="color:#8c6d1f;"><?php esc_html_e( '— will be created', 'gather-grove-booking' ); ?></em>
							<?php endif; ?>
						</li>
					<?php endforeach; ?>
					<?php foreach ( $templates as $tlabel => $texists ) : ?>
						<li>
							<?php if ( $texists ) : ?>
								<span aria-hidden="true" style="color:#00a32a;font-weight:bold;">&#10003;</span>
								<?php echo esc_html( $tlabel ); ?> <em style="color:#646970;"><?php esc_html_e( '(Theme Builder)', 'gather-grove-booking' ); ?></em>
							<?php elseif ( $elementor_pro_active ) : ?>
								<span aria-hidden="true" style="color:#c3c4c7;">&#9675;</span>
								<?php echo esc_html( $tlabel ); ?> <em style="color:#8c6d1f;"><?php esc_html_e( '— will be created (Theme Builder)', 'gather-grove-booking' ); ?></em>
							<?php else : ?>
								<span aria-hidden="true" style="color:#c3c4c7;">&#9675;</span>
								<?php echo esc_html( $tlabel ); ?> <em style="color:#8c6d1f;"><?php esc_html_e( '(skipped — requires Elementor Pro)', 'gather-grove-booking' ); ?></em>
							<?php endif; ?>
						</li>
					<?php endforeach; ?>
				</ul>

				<label for="gg-booking-import-parent" style="display:block;margin:0 0 4px;">
					<strong><?php esc_html_e( 'Base page (optional):', 'gather-grove-booking' ); ?></strong>
				</label>
				<select id="gg-booking-import-parent" style="min-width:260px;">
					<option value="0"><?php esc_html_e( '— No parent (root level) —', 'gather-grove-booking' ); ?></option>
				</select>
				<p class="description" style="margin:4px 0 16px;">
					<?php esc_html_e( 'Pages are created at the root level unless you pick a parent. Example: selecting an existing "Booking" page would create /booking/schedule, /booking/book, etc.', 'gather-grove-booking' ); ?>
				</p>

				<label for="gg-booking-import-create-home" style="display:flex;align-items:flex-start;gap:8px;margin:0 0 16px;max-width:560px;">
					<input type="checkbox" id="gg-booking-import-create-home" value="1" style="margin-top:3px;" />
					<span>
						<strong><?php esc_html_e( 'Also create a starter Home page', 'gather-grove-booking' ); ?></strong><br>
						<span class="description"><?php esc_html_e( 'Builds a branded landing page (hero, upcoming classes, memberships, appointments, meet-the-team) and sets it as your site’s front page — only if you don’t already have one. Off by default.', 'gather-grove-booking' ); ?></span>
					</span>
				</label>

				<div style="display:flex;align-items:center;gap:10px;">
					<button type="button" id="gg-booking-import-starter-pages" class="button button-primary button-large">
						<?php echo esc_html( $all_present ? __( 'Re-create missing pages', 'gather-grove-booking' ) : __( 'Create studio pages', 'gather-grove-booking' ) ); ?>
					</button>
					<span class="spinner gg-booking-import-spinner" style="float:none;margin:0;visibility:hidden;"></span>
				</div>

				<div id="gg-booking-import-result" style="margin-top:16px;"></div>
			</div>
		</details>

		<?php
		$config_js = [
			'ajaxUrl'     => admin_url( 'admin-ajax.php' ),
			'getNonce'    => $get_nonce,
			'importNonce' => $import_nonce,
			'i18n'        => [
				'loadError'    => __( 'Could not load page list. You can still import at root level.', 'gather-grove-booking' ),
				'importing'    => __( 'Importing…', 'gather-grove-booking' ),
				'genericError' => __( 'Something went wrong. Please try again.', 'gather-grove-booking' ),
				'created'      => __( 'Created', 'gather-grove-booking' ),
				'existing'     => __( 'Already existed', 'gather-grove-booking' ),
				'skipped'      => __( 'Skipped', 'gather-grove-booking' ),
				'reloadNote'   => __( 'Reloading…', 'gather-grove-booking' ),
				'edit'         => __( 'Edit', 'gather-grove-booking' ),
				'view'         => __( 'View', 'gather-grove-booking' ),
				'successHead'  => __( 'Import complete', 'gather-grove-booking' ),
			],
		];
		ob_start();
		?>
		(function () {
			const config = <?php echo wp_json_encode( $config_js ); ?>;

			const parentSelect = document.getElementById( 'gg-booking-import-parent' );
			const createHome   = document.getElementById( 'gg-booking-import-create-home' );
			const button       = document.getElementById( 'gg-booking-import-starter-pages' );
			const spinner      = document.querySelector( '.gg-booking-import-spinner' );
			const result       = document.getElementById( 'gg-booking-import-result' );

			function escapeHtml( str ) {
				const div = document.createElement( 'div' );
				div.textContent = String( str == null ? '' : str );
				return div.innerHTML;
			}

			function showSpinner( on ) {
				if ( spinner ) spinner.style.visibility = on ? 'visible' : 'hidden';
				if ( spinner ) spinner.classList.toggle( 'is-active', !! on );
			}

			// Populate the parent dropdown.
			const form = new FormData();
			form.append( 'action', 'gather_grove_get_pages_for_import' );
			form.append( 'nonce', config.getNonce );

			fetch( config.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: form } )
				.then( r => r.json() )
				.then( data => {
					if ( ! data || ! data.success || ! data.data || ! Array.isArray( data.data.pages ) ) {
						return;
					}
					data.data.pages.forEach( p => {
						const opt = document.createElement( 'option' );
						opt.value = p.id;
						opt.textContent = p.title || ( '#' + p.id );
						parentSelect.appendChild( opt );
					} );
				} )
				.catch( () => {
					const note = document.createElement( 'p' );
					note.className = 'description';
					note.style.color = '#8c6d1f';
					note.textContent = config.i18n.loadError;
					parentSelect.parentNode.insertBefore( note, parentSelect.nextSibling );
				} );

			// Run the import.
			button.addEventListener( 'click', function () {
				button.disabled = true;
				const originalLabel = button.textContent;
				button.textContent = config.i18n.importing;
				showSpinner( true );
				result.innerHTML = '';

				const payload = new FormData();
				payload.append( 'action', 'gather_grove_import_starter_pages' );
				payload.append( 'nonce', config.importNonce );
				payload.append( 'parent_id', String( parentSelect.value || '0' ) );
				payload.append( 'create_home', ( createHome && createHome.checked ) ? '1' : '0' );

				fetch( config.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: payload } )
					.then( r => r.json() )
					.then( data => {
						if ( ! data || ! data.success ) {
							const msg = ( data && data.data && data.data.message ) || config.i18n.genericError;
							result.innerHTML = '<div class="notice notice-error inline"><p>' + escapeHtml( msg ) + '</p></div>';
							button.disabled = false;
							button.textContent = originalLabel;
							showSpinner( false );
							return;
						}

						const payload = data.data || {};
						const items   = Array.isArray( payload.items ) ? payload.items : [];

						let html = '<div class="notice notice-success inline"><p><strong>'
							+ escapeHtml( config.i18n.successHead )
							+ '</strong> — '
							+ escapeHtml( payload.message || '' )
							+ '</p><ul class="gg-booking-starter-import__results">';

						items.forEach( item => {
							let label = '';
							if ( item.status === 'created' )       label = config.i18n.created;
							else if ( item.status === 'existing' ) label = config.i18n.existing;
							else                                   label = config.i18n.skipped;

							html += '<li>'
								+ '<strong>' + escapeHtml( item.title || '' ) + '</strong> — '
								+ escapeHtml( label );

							if ( item.reason ) {
								html += ' <em class="gg-booking-starter-import__reason">(' + escapeHtml( item.reason ) + ')</em>';
							}
							if ( item.edit_url ) {
								html += ' · <a href="' + encodeURI( item.edit_url ) + '">' + escapeHtml( config.i18n.edit ) + '</a>';
							}
							if ( item.url ) {
								html += ' · <a href="' + encodeURI( item.url ) + '" target="_blank" rel="noopener">' + escapeHtml( config.i18n.view ) + '</a>';
							}
							html += '</li>';
						} );

						html += '</ul><p class="gg-booking-starter-import__reload-note">' + escapeHtml( config.i18n.reloadNote ) + '</p></div>';
						result.innerHTML = html;

						// Reload so the onboarding notice, the card visibility
						// gate, and any widget that reads the URL settings
						// pick up the new state.
						setTimeout( () => window.location.reload(), 2500 );
					} )
					.catch( () => {
						result.innerHTML = '<div class="notice notice-error inline"><p>' + escapeHtml( config.i18n.genericError ) + '</p></div>';
						button.disabled = false;
						button.textContent = originalLabel;
						showSpinner( false );
					} );
			} );
		})();
		<?php
		$inline_js = (string) ob_get_clean();
		wp_add_inline_script( 'gather-grove-admin', $inline_js );
	}

	/**
	 * Renders a permanent, collapsible info block explaining the default
	 * Theme Builder template flow and how studios can override the layout
	 * for a specific class or instructor. Rendered on every Dashboard
	 * load so the explanation stays discoverable after the import card
	 * has hidden itself.
	 */
	private function render_theme_builder_info(): void {
		if ( ! current_user_can( 'gg_manage_classes' ) ) {
			return;
		}

		$theme_builder_url = admin_url( 'edit.php?post_type=elementor_library&tabs_group=theme' );

		?>
		<details class="gg-booking-theme-builder-info" style="max-width:720px;margin:0 0 20px;background:#f6f7f7;border:1px solid #dcdcde;border-radius:4px;padding:0;">
			<summary style="cursor:pointer;padding:10px 14px;font-weight:600;">
				<?php esc_html_e( 'How Class & Instructor Theme Builder templates work', 'gather-grove-booking' ); ?>
			</summary>
			<div style="padding:0 14px 14px;font-size:13px;line-height:1.6;color:#3c434a;">
				<p style="margin:0 0 8px;">
					<?php esc_html_e( 'Gather Grove installs a default Elementor Theme Builder template for every Class and every Instructor on your site. Edit the template once and the layout applies everywhere — all classes share the "Class — Default" template, all instructors share "Instructor Profile — Default".', 'gather-grove-booking' ); ?>
				</p>
				<p style="margin:0 0 8px;">
					<strong><?php esc_html_e( 'To customise a single class or instructor:', 'gather-grove-booking' ); ?></strong>
					<?php esc_html_e( 'open Elementor → Templates → Theme Builder, duplicate the default template, and set its conditions to target just the one class (e.g. Include → Singular → Classes → #42). Elementor picks the more specific template automatically.', 'gather-grove-booking' ); ?>
				</p>
				<p style="margin:0 0 8px;">
					<?php esc_html_e( 'Alternatively, keep your new template unrestricted and add an Exclude rule on the default template for the class you want to override — either approach works.', 'gather-grove-booking' ); ?>
				</p>
				<p style="margin:8px 0 0;">
					<a href="<?php echo esc_url( $theme_builder_url ); ?>">
						<?php esc_html_e( 'Open Theme Builder →', 'gather-grove-booking' ); ?>
					</a>
				</p>
			</div>
		</details>
		<?php
	}

	// -------------------------------------------------------------------------
	// Private helpers
	// -------------------------------------------------------------------------

	/**
	 * Returns stat card data, using a 5-minute transient cache.
	 *
	 * @return array{todays_sessions: int, todays_bookings: int, weekly_revenue: float, active_clients: int}
	 */
	private function get_stats(): array {
		return DashboardStatsService::get();
	}

	/**
	 * Returns today's sessions with class and instructor names.
	 *
	 * @return array<object>
	 */
	private function get_todays_sessions(): array {
		global $wpdb;

		$timezone        = DateTimeHelper::get_site_timezone();
		$tz              = new \DateTimeZone( $timezone );
		$today_start_utc = DateTimeHelper::format_for_db( DateTimeHelper::to_utc( new \DateTimeImmutable( 'today', $tz ) ) );
		$today_end_utc   = DateTimeHelper::format_for_db( DateTimeHelper::to_utc( new \DateTimeImmutable( 'tomorrow', $tz ) ) );

		$sessions_table = DbTables::sessions();

		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT s.id, s.start_datetime, s.seats_taken, s.capacity, s.status,
				        p_class.post_title      AS class_name,
				        p_instr.post_title      AS instructor_name
				 FROM %i s
				 LEFT JOIN {$wpdb->posts} p_class ON p_class.ID = s.class_id
				 LEFT JOIN {$wpdb->posts} p_instr  ON p_instr.ID  = s.instructor_id
				 WHERE s.start_datetime >= %s AND s.start_datetime < %s
				 ORDER BY s.start_datetime ASC",
				$sessions_table,
				$today_start_utc,
				$today_end_utc
			)
		);

		return is_array( $results ) ? $results : [];
	}

	/**
	 * Returns the 10 most recent bookings with session and client data.
	 *
	 * @return array<object>
	 */
	private function get_recent_bookings(): array {
		global $wpdb;

		$bookings_table = DbTables::bookings();
		$sessions_table = DbTables::sessions();

		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT b.id, b.client_id, b.guest_name, b.amount_paid,
				        b.booking_type, b.payment_status, b.payment_method,
				        b.client_package_id, b.status,
				        s.start_datetime        AS session_start,
				        p_class.post_title      AS class_name,
				        u.display_name,
				        gc.name                 AS gg_client_name,
				        gc.user_id              AS wp_user_id,
				        e.purchase_price        AS enrollment_price,
				        e.total_sessions        AS enrollment_sessions
				 FROM %i b
				 LEFT JOIN %i s   ON s.id = b.session_id
				 LEFT JOIN {$wpdb->posts} p_class ON p_class.ID = s.class_id
				 LEFT JOIN %i gc ON gc.id = b.client_id
				 LEFT JOIN {$wpdb->users} u        ON u.ID = gc.user_id
				 LEFT JOIN %i e ON e.id = b.enrollment_id
				 ORDER BY b.created_at DESC
				 LIMIT %d",
				$bookings_table,
				$sessions_table,
				DbTables::clients(),
				DbTables::enrollments(),
				10
			)
		);

		return is_array( $results ) ? $results : [];
	}

	/**
	 * Returns a pre-escaped HTML badge <span> for a given status string.
	 *
	 * Callers should output with wp_kses( $this->render_badge(...), [ 'span' => [ 'class' => [] ] ] ).
	 *
	 * @param string $status  Raw status string from the database.
	 * @return string         Safe HTML span.
	 */
	private function render_badge( string $status ): string {
		return sprintf(
			'<span class="%s">%s</span>',
			esc_attr( 'gg-badge gg-badge--' . $status ),
			esc_html( ucwords( str_replace( '_', ' ', $status ) ) )
		);
	}
}
