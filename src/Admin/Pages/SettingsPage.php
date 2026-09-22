<?php
/**
 * Registers and renders the Settings admin page.
 *
 * Tabs map 1:1 to Settings-API option groups and page slugs:
 *   General       → gather_grove_general       / gg-booking-settings-general
 *   Booking       → gather_grove_booking       / gg-booking-settings-booking
 *   Notifications → gather_grove_notifications / gg-booking-settings-notifications
 *   Payments      → gather_grove_payments      / gg-booking-settings-payments
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin\Pages;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Notices\OnboardingNotice;
use GatherGrove\Booking\Admin\Settings\AutomationSettings;
use GatherGrove\Booking\Automations\AutomationConfig;
use GatherGrove\Booking\Automations\AutomationType;

final class SettingsPage {

	/**
	 * Tab definitions: slug → label.
	 *
	 * The 'status' tab is special-cased — it has no Settings-API option group
	 * and instead delegates to SystemStatusPage::render_panel().
	 *
	 * @var array<string, string>
	 */
	private const TABS = [
		'general'       => 'General',
		'booking'       => 'Booking',
		'notifications' => 'Notifications',
		'brand'         => 'Brand',
		'email'         => 'Email',
		'payments'      => 'Payments',
		'integrations'  => 'Integrations',
		'status'        => 'System Status',
	];

	/**
	 * Maps each tab slug to the WP Settings API identifiers registered
	 * by its corresponding settings class.
	 *
	 * option_group → passed to settings_fields()
	 * page_slug    → passed to do_settings_sections()
	 *
	 * @var array<string, array{option_group: string, page_slug: string}>
	 */
	private const TAB_SETTINGS = [
		'general'       => [
			'option_group' => 'gather_grove_general',
			'page_slug'    => 'gg-booking-settings-general',
		],
		'booking'       => [
			'option_group' => 'gather_grove_booking',
			'page_slug'    => 'gg-booking-settings-booking',
		],
		'notifications' => [
			'option_group' => 'gather_grove_notifications',
			'page_slug'    => 'gg-booking-settings-notifications',
		],
		'email'         => [
			'option_group' => 'gather_grove_email',
			'page_slug'    => 'gg-booking-settings-email',
		],
		'brand'         => [
			// Both gather_grove_style + gather_grove_branding register under the
			// shared 'gather_grove_brand' group (see BrandSettings), so one form
			// + one Save persists both option stores. Decision 4.K.
			'option_group' => 'gather_grove_brand',
			'page_slug'    => 'gg-booking-settings-brand',
		],
		'payments'      => [
			'option_group' => 'gather_grove_payments',
			'page_slug'    => 'gg-booking-settings-payments',
		],
		'integrations'  => [
			'option_group' => 'gather_grove_integrations',
			'page_slug'    => 'gg-booking-settings-integrations',
		],
	];

	/**
	 * Renders the Settings admin page.
	 */
	public function render(): void {
		if ( ! current_user_can( 'gg_manage_settings' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'gather-grove-booking' ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only tab selection.
		$active_tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'general';

		// Legacy slugs: the "Style" + "Branding" tabs merged into "Brand" in v1.0
		// (Phase 1B, Decision 4.K). Keep old bookmarks/links working.
		if ( 'style' === $active_tab || 'branding' === $active_tab ) {
			$active_tab = 'brand';
		}

		if ( ! array_key_exists( $active_tab, self::TABS ) ) {
			$active_tab = 'general';
		}

		$current = self::TAB_SETTINGS[ $active_tab ] ?? null;

		?>
		<div class="wrap">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Gather Grove Settings', 'gather-grove-booking' ); ?></h1>
			<hr class="wp-header-end">

			<nav class="nav-tab-wrapper" aria-label="<?php esc_attr_e( 'Settings tabs', 'gather-grove-booking' ); ?>">
				<?php foreach ( self::TABS as $tab_id => $tab_label ) : ?>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=gg-booking-settings&tab=' . $tab_id ) ); ?>"
					   class="nav-tab <?php echo $active_tab === $tab_id ? 'nav-tab-active' : ''; ?>">
						<?php echo esc_html( $tab_label ); ?>
					</a>
				<?php endforeach; ?>
			</nav>

			<?php if ( 'email' === $active_tab ) : ?>

			<div id="gg-booking-email-settings-wrap">

				<!-- Sub-tab nav -->
				<div class="gg-booking-email-subtabs">
					<button type="button" class="gg-booking-email-subtab gg-booking-email-subtab--active" data-panel="style">
						<?php esc_html_e( 'Style', 'gather-grove-booking' ); ?>
					</button>
					<button type="button" class="gg-booking-email-subtab" data-panel="templates">
						<?php esc_html_e( 'Templates', 'gather-grove-booking' ); ?>
					</button>
					<button type="button" class="gg-booking-email-subtab" data-panel="automated">
						<?php esc_html_e( 'Automated', 'gather-grove-booking' ); ?>
					</button>
				</div>

				<form method="post" action="options.php" id="gg-booking-email-settings-form">
					<?php settings_fields( 'gather_grove_email' ); ?>

					<!-- ── Style panel ── -->
					<div id="gg-booking-email-panel-style" class="gg-booking-email-panel">
						<div class="gg-booking-email-two-col">

							<div class="gg-booking-email-fields-col">
								<?php
								// Renders the Style and Sender sections. The Templates
								// section has no fields registered — rule 56 — so it
								// prints only the intro text, which is harmless here.
								do_settings_sections( 'gg-booking-settings-email' );
								?>
								<?php submit_button( esc_html__( 'Save Settings', 'gather-grove-booking' ) ); ?>
							</div>

							<div class="gg-booking-email-preview-col">
								<div class="gg-booking-email-preview-sticky">
									<div style="display:flex;align-items:center;gap:12px;margin-bottom:10px;">
										<strong><?php esc_html_e( 'Live Preview', 'gather-grove-booking' ); ?></strong>
										<button type="button" id="gg-booking-email-preview-refresh" class="button button-small">
											<?php esc_html_e( 'Refresh', 'gather-grove-booking' ); ?>
										</button>
										<span id="gg-booking-email-preview-status"></span>
									</div>
									<div class="gg-booking-email-preview-frame-wrap">
										<iframe id="gg-booking-email-preview-frame"
												title="<?php esc_attr_e( 'Email Preview', 'gather-grove-booking' ); ?>"></iframe>
									</div>
								</div>
							</div>

						</div>
					</div><!-- /style panel -->

					<!-- ── Templates panel ── -->
					<div id="gg-booking-email-panel-templates" class="gg-booking-email-panel" style="display:none;">
						<div class="gg-booking-email-two-col">

							<div class="gg-booking-email-fields-col">
								<p class="description" style="margin-bottom:12px;">
									<?php esc_html_e( 'Customize the subject line and intro paragraph for each notification. Leave fields blank to use the default text. Placeholders are replaced with live data when the email sends.', 'gather-grove-booking' ); ?>
								</p>
								<p style="margin:0 0 20px;">
									<button type="button" class="button" id="gg-booking-template-reset-all">
										<?php esc_html_e( 'Reset All Templates to Defaults', 'gather-grove-booking' ); ?>
									</button>
									<span class="description" style="margin-left:8px;">
										<?php esc_html_e( 'Clears every subject and body field. Click Save Settings to apply.', 'gather-grove-booking' ); ?>
									</span>
								</p>

								<?php
								$saved_options = get_option( 'gather_grove_email', [] );
								$saved_options = is_array( $saved_options ) ? $saved_options : [];
								$template_keys = \GatherGrove\Booking\Admin\Settings\EmailSettings::get_template_keys();

								foreach ( $template_keys as $key => $info ) :
									$stored     = $saved_options['templates'][ $key ] ?? [];
									$subject    = (string) ( $stored['subject']    ?? '' );
									$heading    = (string) ( $stored['heading']    ?? '' );
									$body       = (string) ( $stored['body']       ?? '' );
									$extra_info = (string) ( $stored['extra_info'] ?? '' );
									$signoff    = (string) ( $stored['signoff']    ?? '' );
									$cta_label  = (string) ( $stored['cta_label']  ?? '' );
									$cta_url    = (string) ( $stored['cta_url']    ?? '' );
									$has_cta    = (bool) ( $info['has_cta'] ?? false );
									$has_custom = (
										'' !== $subject || '' !== $heading || '' !== $body
										|| '' !== $extra_info || '' !== $signoff
										|| '' !== $cta_label || '' !== $cta_url
									);
									$base_name  = 'gather_grove_email[templates][' . $key . ']';
								?>
								<details class="gg-booking-template-accordion">
									<summary>
										<span class="gg-booking-template-accordion__label">
											<?php echo esc_html( $info['label'] ); ?>
											<?php if ( $has_custom ) : ?>
												<span class="gg-booking-template-customized-badge"><?php esc_html_e( 'Customized', 'gather-grove-booking' ); ?></span>
											<?php endif; ?>
										</span>
										<span class="gg-booking-template-accordion__actions">
											<button type="button"
													class="button button-small gg-booking-template-preview-btn"
													data-template="<?php echo esc_attr( $key ); ?>">
												<?php esc_html_e( 'Preview', 'gather-grove-booking' ); ?>
											</button>
										</span>
									</summary>
									<div class="gg-booking-template-accordion__body">

										<label class="gg-booking-template-label">
											<?php esc_html_e( 'Subject Line', 'gather-grove-booking' ); ?>
										</label>
										<input type="text"
											   name="<?php echo esc_attr( $base_name . '[subject]' ); ?>"
											   value="<?php echo esc_attr( $subject ); ?>"
											   placeholder="<?php echo esc_attr( (string) ( $info['subject'] ?? '' ) ); ?>"
											   class="regular-text gg-booking-template-input">

										<label class="gg-booking-template-label" style="margin-top:14px;">
											<?php esc_html_e( 'Heading', 'gather-grove-booking' ); ?>
										</label>
										<input type="text"
											   name="<?php echo esc_attr( $base_name . '[heading]' ); ?>"
											   value="<?php echo esc_attr( $heading ); ?>"
											   placeholder="<?php echo esc_attr( (string) ( $info['heading'] ?? '' ) ); ?>"
											   class="regular-text gg-booking-template-input">

										<label class="gg-booking-template-label" style="margin-top:14px;">
											<?php esc_html_e( 'Intro Paragraph', 'gather-grove-booking' ); ?>
										</label>
										<textarea name="<?php echo esc_attr( $base_name . '[body]' ); ?>"
												  rows="3"
												  placeholder="<?php echo esc_attr( (string) ( $info['body'] ?? '' ) ); ?>"
												  class="gg-booking-template-textarea"><?php echo esc_textarea( $body ); ?></textarea>

										<label class="gg-booking-template-label" style="margin-top:14px;">
											<?php esc_html_e( 'Extra Info / Notice', 'gather-grove-booking' ); ?>
										</label>
										<textarea name="<?php echo esc_attr( $base_name . '[extra_info]' ); ?>"
												  rows="3"
												  placeholder="<?php echo esc_attr( (string) ( $info['extra_info'] ?? '' ) ); ?>"
												  class="gg-booking-template-textarea"><?php echo esc_textarea( $extra_info ); ?></textarea>
										<p class="description" style="margin-top:4px;font-size:11px;">
											<?php esc_html_e( 'Optional callout box rendered between the details and the closing — handy for prep instructions, what-happens-next notes, internal reminders, etc. Leave blank to hide the callout (or to use the placeholder default if one is shown).', 'gather-grove-booking' ); ?>
										</p>

										<label class="gg-booking-template-label" style="margin-top:14px;">
											<?php esc_html_e( 'Closing / Sign-Off', 'gather-grove-booking' ); ?>
										</label>
										<textarea name="<?php echo esc_attr( $base_name . '[signoff]' ); ?>"
												  rows="2"
												  placeholder="<?php echo esc_attr( (string) ( $info['signoff'] ?? '' ) ); ?>"
												  class="gg-booking-template-textarea"><?php echo esc_textarea( $signoff ); ?></textarea>

										<?php if ( $has_cta ) : ?>
										<div class="gg-booking-template-cta-grid">
											<div>
												<label class="gg-booking-template-label">
													<?php esc_html_e( 'Button Label', 'gather-grove-booking' ); ?>
												</label>
												<input type="text"
													   name="<?php echo esc_attr( $base_name . '[cta_label]' ); ?>"
													   value="<?php echo esc_attr( $cta_label ); ?>"
													   placeholder="<?php echo esc_attr( (string) ( $info['cta_label'] ?? '' ) ); ?>"
													   class="gg-booking-template-input">
											</div>
											<div>
												<label class="gg-booking-template-label">
													<?php esc_html_e( 'Button URL (optional override)', 'gather-grove-booking' ); ?>
												</label>
												<input type="url"
													   name="<?php echo esc_attr( $base_name . '[cta_url]' ); ?>"
													   value="<?php echo esc_attr( $cta_url ); ?>"
													   placeholder="<?php esc_attr_e( 'leave blank to use default', 'gather-grove-booking' ); ?>"
													   class="gg-booking-template-input">
											</div>
										</div>
										<p class="description gg-booking-template-cta-hint">
											<?php esc_html_e( 'Leave the button label blank to hide the button. Leave the URL blank and the sender will use a sensible default (schedule page, packages page, etc.) based on the automation type.', 'gather-grove-booking' ); ?>
										</p>
										<?php endif; ?>

										<p class="description gg-booking-template-placeholders">
											<?php esc_html_e( 'Placeholders:', 'gather-grove-booking' ); ?>
											<code><?php echo esc_html( (string) ( $info['placeholders'] ?? '' ) ); ?></code>
										</p>

										<?php if ( $has_custom ) : ?>
										<p style="margin-top:8px;">
											<a href="#" class="gg-booking-template-reset-content" data-key="<?php echo esc_attr( $key ); ?>">
												<?php esc_html_e( 'Reset to defaults', 'gather-grove-booking' ); ?>
											</a>
										</p>
										<?php endif; ?>

									</div>
								</details>
								<?php endforeach; ?>

								<?php submit_button( esc_html__( 'Save Settings', 'gather-grove-booking' ) ); ?>
							</div>

							<div class="gg-booking-email-preview-col">
								<div class="gg-booking-email-preview-sticky">
									<div style="display:flex;align-items:center;gap:12px;margin-bottom:10px;">
										<strong><?php esc_html_e( 'Template Preview', 'gather-grove-booking' ); ?></strong>
										<span id="gg-booking-email-preview-status-tpl" style="color:#666;font-size:12px;"></span>
									</div>
									<p class="description" style="margin-bottom:10px;font-size:11px;">
										<?php esc_html_e( 'Click "Preview" on any template to load it here.', 'gather-grove-booking' ); ?>
									</p>
									<div class="gg-booking-email-preview-frame-wrap">
										<iframe id="gg-booking-email-preview-frame-tpl"
												title="<?php esc_attr_e( 'Template Preview', 'gather-grove-booking' ); ?>"></iframe>
									</div>
								</div>
							</div>

						</div>
					</div><!-- /templates panel -->

				</form>

				<!-- ── Automated panel (separate form — distinct option group) ── -->
				<div id="gg-booking-email-panel-automated" class="gg-booking-email-panel" style="display:none;">
					<?php $this->render_automated_panel(); ?>
				</div>

			</div><!-- /gg-booking-email-settings-wrap -->

			<?php elseif ( 'status' === $active_tab ) : ?>

			<?php ( new SystemStatusPage() )->render_panel(); ?>

			<?php else : ?>

			<?php if ( 'general' === $active_tab ) : ?>
				<?php OnboardingNotice::render_reset_link(); ?>
				<?php \GatherGrove\Booking\Admin\Notices\OnboardingTour::render_restart_link(); ?>
			<?php endif; ?>

			<?php if ( 'brand' === $active_tab ) : ?>
				<?php \GatherGrove\Booking\Admin\Settings\BrandSettings::render_brand_tab_top(); ?>
			<?php endif; ?>

			<form method="post" action="options.php" class="gg-settings-form" data-gg-settings-tab="<?php echo esc_attr( (string) $active_tab ); ?>">
				<?php
				settings_fields( $current['option_group'] );
				do_settings_sections( $current['page_slug'] );
				submit_button( esc_html__( 'Save Settings', 'gather-grove-booking' ) );
				?>
			</form>

			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Renders the "Automated" sub-tab inside the Email settings page.
	 *
	 * Two grouped accordions: Core (always-on toggles studios expect) and
	 * Add-Ons (collapsed by default — the studio opts in). Each row maps to
	 * one automation_type from AutomationType::all() and stores its values
	 * under gather_grove_automations[{type}][enabled|delay|...].
	 *
	 * Subject and body editing live in the Templates sub-tab (rule 56) —
	 * this panel only owns trigger-side knobs. A footnote links across.
	 */
	private function render_automated_panel(): void {
		$stored = get_option( AutomationSettings::OPTION_NAME, [] );
		$stored = is_array( $stored ) ? $stored : [];

		$core_keys  = AutomationType::keys_in_group( 'core' );
		$addon_keys = AutomationType::keys_in_group( 'addon' );
		?>
		<div class="gg-booking-automations-panel">

			<form method="post" action="options.php" id="gg-booking-automations-form">
				<?php settings_fields( AutomationSettings::OPTION_NAME ); ?>

				<p class="description" style="max-width:680px;margin-bottom:14px;">
					<?php
					printf(
						/* translators: %s: link to Templates sub-tab */
						esc_html__( 'Configure when each automated email fires. Edit the subject line and body copy in the %s sub-tab.', 'gather-grove-booking' ),
						'<a href="#" class="gg-booking-jump-templates">' . esc_html__( 'Templates', 'gather-grove-booking' ) . '</a>'
					);
					?>
				</p>

				<h2 style="margin-top:18px;"><?php esc_html_e( 'Core Automations', 'gather-grove-booking' ); ?></h2>
				<p class="description" style="max-width:680px;">
					<?php esc_html_e( 'Always available — toggle on or off as needed.', 'gather-grove-booking' ); ?>
				</p>

				<?php foreach ( $core_keys as $type ) : ?>
					<?php $this->render_automation_row( $type, $stored ); ?>
				<?php endforeach; ?>

				<h2 style="margin-top:28px;"><?php esc_html_e( 'Add-On Automations', 'gather-grove-booking' ); ?></h2>
				<p class="description" style="max-width:680px;">
					<?php esc_html_e( 'Disabled by default. Expand and enable any you want to use.', 'gather-grove-booking' ); ?>
				</p>

				<?php foreach ( $addon_keys as $type ) : ?>
					<?php $this->render_automation_row( $type, $stored ); ?>
				<?php endforeach; ?>

				<?php submit_button( esc_html__( 'Save Automations', 'gather-grove-booking' ) ); ?>

			</form>

		</div>
		<?php
	}

	/**
	 * Renders one accordion row for a given automation type.
	 *
	 * @param array<string, mixed> $stored All stored values for the option group.
	 */
	private function render_automation_row( string $type, array $stored ): void {
		$meta     = AutomationType::get( $type );
		if ( null === $meta ) {
			return;
		}
		$resolved = AutomationConfig::resolve( $type );
		$row      = is_array( $stored[ $type ] ?? null ) ? $stored[ $type ] : [];

		$enabled = isset( $row['enabled'] )
			? (int) $row['enabled'] === 1
			: (bool) $resolved['enabled'];

		$delay = isset( $row['delay'] ) && '' !== $row['delay']
			? (int) $row['delay']
			: ( is_int( $resolved['delay'] ) ? $resolved['delay'] : null );

		$has_delay   = null !== $resolved['delay'];
		$delay_unit  = (string) ( $resolved['unit'] ?? '' );
		$audience    = (string) $resolved['audience'];
		$is_force    = (bool) $resolved['force_send'];
		$is_market   = 'marketing' === $resolved['class'];

		$name_prefix = AutomationSettings::OPTION_NAME . '[' . $type . ']';
		$id_prefix   = 'gg_auto_' . $type;
		?>
		<details class="gg-booking-template-accordion gg-booking-automation-row"<?php echo $enabled ? ' open' : ''; ?>>
			<summary>
				<span class="gg-booking-template-accordion__label">
					<?php echo esc_html( (string) $meta['label'] ); ?>
					<?php if ( $enabled ) : ?>
						<span class="gg-booking-template-customized-badge"><?php esc_html_e( 'Enabled', 'gather-grove-booking' ); ?></span>
					<?php endif; ?>
				</span>
				<span class="gg-booking-template-accordion__actions">
					<small style="color:#666;">
						<?php echo esc_html( ucfirst( $audience ) ); ?>
						<?php if ( $is_force ) : ?>
							· <?php esc_html_e( 'always sends', 'gather-grove-booking' ); ?>
						<?php elseif ( $is_market ) : ?>
							· <?php esc_html_e( 'marketing', 'gather-grove-booking' ); ?>
						<?php else : ?>
							· <?php esc_html_e( 'operational', 'gather-grove-booking' ); ?>
						<?php endif; ?>
					</small>
				</span>
			</summary>
			<div class="gg-booking-template-accordion__body">

				<p class="description" style="margin:0 0 12px;">
					<?php echo esc_html( (string) $meta['description'] ); ?>
				</p>

				<label style="display:flex;align-items:center;gap:8px;margin-bottom:10px;">
					<input type="hidden" name="<?php echo esc_attr( $name_prefix . '[enabled]' ); ?>" value="0">
					<input type="checkbox"
						   id="<?php echo esc_attr( $id_prefix . '_enabled' ); ?>"
						   name="<?php echo esc_attr( $name_prefix . '[enabled]' ); ?>"
						   value="1"
						   <?php checked( $enabled ); ?>>
					<span><?php esc_html_e( 'Enabled', 'gather-grove-booking' ); ?></span>
				</label>

				<?php if ( $has_delay ) : ?>
				<p style="margin:8px 0;">
					<label for="<?php echo esc_attr( $id_prefix . '_delay' ); ?>">
						<?php
						switch ( $delay_unit ) {
							case 'days':
								esc_html_e( 'Trigger after (days):', 'gather-grove-booking' );
								break;
							case 'hours':
								esc_html_e( 'Trigger after (hours):', 'gather-grove-booking' );
								break;
							case 'minutes':
								esc_html_e( 'Trigger after (minutes):', 'gather-grove-booking' );
								break;
							case 'percent':
								esc_html_e( 'Trigger at capacity (%):', 'gather-grove-booking' );
								break;
							default:
								esc_html_e( 'Trigger value:', 'gather-grove-booking' );
								break;
						}
						?>
					</label>
					<input type="number"
						   id="<?php echo esc_attr( $id_prefix . '_delay' ); ?>"
						   name="<?php echo esc_attr( $name_prefix . '[delay]' ); ?>"
						   value="<?php echo null !== $delay ? esc_attr( (string) $delay ) : ''; ?>"
						   min="0" step="1" class="small-text">
				</p>
				<?php endif; ?>

				<?php if ( ! empty( $meta['per_class'] ) ) : ?>
				<p class="description" style="margin-top:8px;font-size:11px;color:#666;">
					<?php esc_html_e( 'This automation can be overridden per class on the Class edit screen.', 'gather-grove-booking' ); ?>
				</p>
				<?php endif; ?>

			</div>
		</details>
		<?php
	}
}
