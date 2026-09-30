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

use GatherGrove\Booking\Admin\Ui;
use GatherGrove\Booking\Admin\Notices\OnboardingNotice;
use GatherGrove\Booking\Admin\Settings\AutomationSettings;
use GatherGrove\Booking\Admin\Settings\SettingsCapabilities;
use GatherGrove\Booking\Automations\AutomationConfig;
use GatherGrove\Booking\Automations\AutomationType;
use GatherGrove\Booking\Automations\MessageHandshake;
use GatherGrove\Booking\Admin\MessageHandoverAction;
use GatherGrove\Booking\Services\BirthdayMonth;
use GatherGrove\Booking\Services\LowSignups;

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
			// Core registers the shared 'gather_grove_brand' group and owns the
			// brand screen (ADR 0016); this tab keeps only the Reports chart
			// color (BrandTab), posted through the same group.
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
	 * The tabs this user may actually use.
	 *
	 * 🚨 Visibility is derived from *saveability*, deliberately and in one
	 * place. The bug this whole class of guard exists to prevent is a tab that
	 * renders, accepts edits, and then refuses to save — which is exactly what
	 * every tab did before `SettingsCapabilities` registered its filters, and
	 * exactly what Payments would still do for a Gather Grove Admin if it were
	 * merely left out of the save map without also being hidden here.
	 *
	 * So: never hide a tab without removing its group from
	 * `SettingsCapabilities::SAVEABLE_GROUPS`, and never remove a group from
	 * that list without hiding its tab. `can_save()` is the single source of
	 * truth for both.
	 *
	 * @return array<string, string> tab id => label, in TABS order.
	 */
	private static function visible_tabs(): array {
		$visible = [];

		foreach ( self::TABS as $tab_id => $tab_label ) {
			// 'status' is a read-only System Status panel — it posts nothing,
			// so it has no settings group and is gated by the page capability
			// alone.
			$group = self::TAB_SETTINGS[ $tab_id ]['option_group'] ?? '';

			if ( '' === $group || SettingsCapabilities::can_save( $group ) ) {
				$visible[ $tab_id ] = $tab_label;
			}
		}

		return $visible;
	}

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

		if ( ! array_key_exists( $active_tab, self::visible_tabs() ) ) {
			$active_tab = 'general';
		}

		$current = self::TAB_SETTINGS[ $active_tab ] ?? null;

		?>
		<?php Ui::page_open( __( 'Gather Grove Settings', 'gather-grove-booking' ), '', null, '', 'gg-booking-settings' ); ?>

			<nav class="nav-tab-wrapper" aria-label="<?php esc_attr_e( 'Settings tabs', 'gather-grove-booking' ); ?>">
				<?php foreach ( self::visible_tabs() as $tab_id => $tab_label ) : ?>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=gg-booking-settings&tab=' . $tab_id ) ); ?>"
					   class="nav-tab <?php echo $active_tab === $tab_id ? 'nav-tab-active' : ''; ?>">
						<?php echo esc_html( $tab_label ); ?>
					</a>
				<?php endforeach; ?>
			</nav>

			<?php if ( 'email' === $active_tab ) : ?>
			<?php
			// ?subtab= opens a sub-tab directly (1.206.0 — Pulse's "Manage"
			// links and the hand-over redirect land on Automated).
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only sub-tab selection.
			$email_subtab = isset( $_GET['subtab'] ) ? sanitize_key( wp_unslash( $_GET['subtab'] ) ) : 'style';
			if ( ! in_array( $email_subtab, [ 'style', 'templates', 'automated' ], true ) ) {
				$email_subtab = 'style';
			}
			$subtab_labels = [
				'style'     => __( 'Style', 'gather-grove-booking' ),
				'templates' => __( 'Templates', 'gather-grove-booking' ),
				'automated' => __( 'Automated', 'gather-grove-booking' ),
			];
			?>

			<div id="gg-booking-email-settings-wrap">

				<!-- Sub-tab nav -->
				<div class="gg-booking-email-subtabs">
					<?php foreach ( $subtab_labels as $subtab_id => $subtab_label ) : ?>
					<button type="button" class="gg-booking-email-subtab<?php echo $email_subtab === $subtab_id ? ' gg-booking-email-subtab--active' : ''; ?>" data-panel="<?php echo esc_attr( $subtab_id ); ?>">
						<?php echo esc_html( $subtab_label ); ?>
					</button>
					<?php endforeach; ?>
				</div>

				<form method="post" action="options.php" id="gg-booking-email-settings-form">
					<?php settings_fields( 'gather_grove_email' ); ?>

					<!-- ── Style panel ── -->
					<div id="gg-booking-email-panel-style" class="gg-booking-email-panel"<?php echo 'style' !== $email_subtab ? ' style="display:none;"' : ''; ?>>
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
									<div class="gg-booking-email-preview-head">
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
					<div id="gg-booking-email-panel-templates" class="gg-booking-email-panel"<?php echo 'templates' !== $email_subtab ? ' style="display:none;"' : ''; ?>>
						<div class="gg-booking-email-two-col">

							<div class="gg-booking-email-fields-col">
								<p class="description gg-booking-mb-3">
									<?php esc_html_e( 'Customize the subject line and intro paragraph for each notification. Leave fields blank to use the default text. Placeholders are replaced with live data when the email sends.', 'gather-grove-booking' ); ?>
								</p>
								<p class="gg-booking-mb-5">
									<button type="button" class="button" id="gg-booking-template-reset-all">
										<?php esc_html_e( 'Reset All Templates to Defaults', 'gather-grove-booking' ); ?>
									</button>
									<span class="description gg-booking-ml-2">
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
									// A `notice_default` callout shows its default text until
									// the studio saves the field, so the textarea starts
									// pre-filled with it (saving untouched keeps the text;
									// clearing it hides the block). Only while never saved.
									$is_notice  = ! empty( $info['notice_default'] );
									if ( $is_notice && ! array_key_exists( 'extra_info', (array) $stored ) ) {
										$extra_info = \GatherGrove\Booking\Admin\Settings\EmailSettings::default_notice( (string) $key );
									}
									$signoff    = (string) ( $stored['signoff']    ?? '' );
									$cta_label  = (string) ( $stored['cta_label']  ?? '' );
									$cta_url    = (string) ( $stored['cta_url']    ?? '' );
									$has_cta    = (bool) ( $info['has_cta'] ?? false );
									$has_custom = (
										'' !== $subject || '' !== $heading || '' !== $body
										|| ( '' !== $extra_info && ! $is_notice ) || '' !== $signoff
										|| '' !== $cta_label || '' !== $cta_url
									);
									$base_name  = 'gather_grove_email[templates][' . $key . ']';
									// Rule 180: while Pulse → Messages manages this email's
									// wording, the fields are shown read-only and NOT posted
									// (disabled) — the sanitizer carries the stored row.
									$gg_msg_id      = \GatherGrove\Booking\Automations\MessageCatalog::id_for_template( (string) $key );
									$gg_managed_url = null !== $gg_msg_id ? \GatherGrove\Booking\Automations\MessageHandshake::managed_url( $gg_msg_id ) : null;
								?>
								<details id="<?php echo esc_attr( 'gg-tpl-row-' . $key ); ?>" class="gg-booking-template-accordion<?php echo null !== $gg_managed_url ? ' gg-booking-template-accordion--managed' : ''; ?>">
									<summary>
										<span class="gg-booking-template-accordion__label">
											<?php echo esc_html( $info['label'] ); ?>
											<?php if ( $has_custom ) : ?>
												<span class="gg-booking-template-customized-badge"><?php esc_html_e( 'Customized', 'gather-grove-booking' ); ?></span>
											<?php endif; ?>
											<?php if ( null !== $gg_managed_url ) : ?>
												<span class="gg-booking-template-customized-badge"><?php esc_html_e( 'Managed in Pulse', 'gather-grove-booking' ); ?></span>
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
										<?php if ( null !== $gg_managed_url ) : ?>
										<p class="gg-booking-mb-3">
											<?php esc_html_e( 'The wording of this email is managed in Pulse → Messages. It is shown here read-only.', 'gather-grove-booking' ); ?>
											<a href="<?php echo esc_url( $gg_managed_url ); ?>"><?php esc_html_e( 'Edit in Pulse →', 'gather-grove-booking' ); ?></a>
										</p>
										<?php endif; ?>

										<label class="gg-booking-template-label">
											<?php esc_html_e( 'Subject Line', 'gather-grove-booking' ); ?>
										</label>
										<input type="text"
											   name="<?php echo esc_attr( $base_name . '[subject]' ); ?>"
											   value="<?php echo esc_attr( $subject ); ?>"
											   placeholder="<?php echo esc_attr( (string) ( $info['subject'] ?? '' ) ); ?>"
											   class="regular-text gg-booking-template-input"<?php disabled( null !== $gg_managed_url ); ?>>

										<label class="gg-booking-template-label gg-booking-template-label--spaced">
											<?php esc_html_e( 'Heading', 'gather-grove-booking' ); ?>
										</label>
										<input type="text"
											   name="<?php echo esc_attr( $base_name . '[heading]' ); ?>"
											   value="<?php echo esc_attr( $heading ); ?>"
											   placeholder="<?php echo esc_attr( (string) ( $info['heading'] ?? '' ) ); ?>"
											   class="regular-text gg-booking-template-input"<?php disabled( null !== $gg_managed_url ); ?>>

										<label class="gg-booking-template-label gg-booking-template-label--spaced">
											<?php esc_html_e( 'Intro Paragraph', 'gather-grove-booking' ); ?>
										</label>
										<textarea name="<?php echo esc_attr( $base_name . '[body]' ); ?>"
												  rows="3"
												  placeholder="<?php echo esc_attr( (string) ( $info['body'] ?? '' ) ); ?>"
												  class="gg-booking-template-textarea"<?php disabled( null !== $gg_managed_url ); ?>><?php echo esc_textarea( $body ); ?></textarea>

										<label class="gg-booking-template-label gg-booking-template-label--spaced">
											<?php esc_html_e( 'Extra Info / Notice', 'gather-grove-booking' ); ?>
										</label>
										<textarea name="<?php echo esc_attr( $base_name . '[extra_info]' ); ?>"
												  rows="3"
												  placeholder="<?php echo esc_attr( $is_notice ? '' : (string) ( $info['extra_info'] ?? '' ) ); ?>"
												  <?php echo $is_notice ? 'data-gg-notice-default="' . esc_attr( \GatherGrove\Booking\Admin\Settings\EmailSettings::default_notice( (string) $key ) ) . '"' : ''; ?>
												  class="gg-booking-template-textarea"<?php disabled( null !== $gg_managed_url ); ?>><?php echo esc_textarea( $extra_info ); ?></textarea>
										<p class="description gg-booking-template-hint">
											<?php if ( $is_notice ) : ?>
												<?php esc_html_e( 'This box is on by default with the text above. Edit it to say it your way, or clear it and save to hide the box.', 'gather-grove-booking' ); ?>
											<?php else : ?>
												<?php esc_html_e( 'Optional callout box rendered between the details and the closing — handy for prep instructions, what-happens-next notes, internal reminders, etc. Leave blank to hide the callout (or to use the placeholder default if one is shown).', 'gather-grove-booking' ); ?>
											<?php endif; ?>
										</p>

										<label class="gg-booking-template-label gg-booking-template-label--spaced">
											<?php esc_html_e( 'Closing / Sign-Off', 'gather-grove-booking' ); ?>
										</label>
										<textarea name="<?php echo esc_attr( $base_name . '[signoff]' ); ?>"
												  rows="2"
												  placeholder="<?php echo esc_attr( (string) ( $info['signoff'] ?? '' ) ); ?>"
												  class="gg-booking-template-textarea"<?php disabled( null !== $gg_managed_url ); ?>><?php echo esc_textarea( $signoff ); ?></textarea>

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
													   class="gg-booking-template-input"<?php disabled( null !== $gg_managed_url ); ?>>
											</div>
											<div>
												<label class="gg-booking-template-label">
													<?php esc_html_e( 'Button URL (optional override)', 'gather-grove-booking' ); ?>
												</label>
												<input type="url"
													   name="<?php echo esc_attr( $base_name . '[cta_url]' ); ?>"
													   value="<?php echo esc_attr( $cta_url ); ?>"
													   placeholder="<?php esc_attr_e( 'leave blank to use default', 'gather-grove-booking' ); ?>"
													   class="gg-booking-template-input"<?php disabled( null !== $gg_managed_url ); ?>>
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

										<?php if ( $has_custom && null === $gg_managed_url ) : ?>
										<p class="gg-booking-mt-2">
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
									<div class="gg-booking-email-preview-head">
										<strong><?php esc_html_e( 'Template Preview', 'gather-grove-booking' ); ?></strong>
										<span id="gg-booking-email-preview-status-tpl" class="gg-booking-muted"></span>
									</div>
									<p class="description gg-booking-email-preview-hint">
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
				<div id="gg-booking-email-panel-automated" class="gg-booking-email-panel"<?php echo 'automated' !== $email_subtab ? ' style="display:none;"' : ''; ?>>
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
				<?php \GatherGrove\Booking\Admin\Settings\BrandTab::render_top(); ?>
			<?php endif; ?>

			<?php Ui::card_open( '', '', '', 'gg-booking-settings-card' ); ?>
			<form method="post" action="options.php" class="gg-settings-form" data-gg-settings-tab="<?php echo esc_attr( (string) $active_tab ); ?>">
				<?php
				settings_fields( $current['option_group'] );
				do_settings_sections( $current['page_slug'] );
				submit_button( esc_html__( 'Save Settings', 'gather-grove-booking' ) );
				?>
			</form>
			<?php Ui::card_close(); ?>

			<?php endif; ?>
		<?php Ui::page_close(); ?>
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

			<?php $this->render_handover_notice(); ?>

			<form method="post" action="options.php" id="gg-booking-automations-form">
				<?php settings_fields( AutomationSettings::OPTION_NAME ); ?>

				<p class="description gg-booking-settings-lede">
					<?php
					printf(
						/* translators: %s: link to Templates sub-tab */
						esc_html__( 'Configure when each automated email fires. Edit the subject line and body copy in the %s sub-tab.', 'gather-grove-booking' ),
						'<a href="#" class="gg-booking-jump-templates">' . esc_html__( 'Templates', 'gather-grove-booking' ) . '</a>'
					);
					?>
				</p>

				<?php Ui::card_open( __( 'Core Automations', 'gather-grove-booking' ), __( 'Always available — toggle on or off as needed.', 'gather-grove-booking' ) ); ?>

				<?php foreach ( $core_keys as $type ) : ?>
					<?php $this->render_automation_row( $type, $stored ); ?>
				<?php endforeach; ?>

				<?php Ui::card_close(); ?>

				<?php Ui::card_open( __( 'Add-On Automations', 'gather-grove-booking' ), __( 'Disabled by default. Expand and enable any you want to use.', 'gather-grove-booking' ) ); ?>

				<?php foreach ( $addon_keys as $type ) : ?>
					<?php $this->render_automation_row( $type, $stored ); ?>
				<?php endforeach; ?>

				<?php Ui::card_close(); ?>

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

		// The studio's own switch — never the effective (covered) answer, or
		// saving this form while Pulse sends the email would write "off".
		$enabled = isset( $row['enabled'] )
			? (int) $row['enabled'] === 1
			: (bool) $resolved['configured_enabled'];

		// Message registry (rule 176): does another plugin have a version?
		$handover    = self::handover_state( $type );
		$is_covered  = 'covered' === $handover['state'];

		// Rule 180: Pulse → Messages manages this email's on/off. The switch
		// is read-only here and the hidden field re-posts the STORED value,
		// so saving this form (delay, extras) never flips it.
		$managed_url = MessageHandshake::managed_url( $type );
		$stored_on   = isset( $row['enabled'] ) ? 1 === (int) $row['enabled'] : (bool) $resolved['configured_enabled'];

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
		<details id="<?php echo esc_attr( 'gg-auto-row-' . $type ); ?>" class="gg-booking-template-accordion gg-booking-automation-row"<?php echo ( $enabled || 'none' !== $handover['state'] ) ? ' open' : ''; ?>>
			<summary>
				<span class="gg-booking-template-accordion__label">
					<?php echo esc_html( (string) $meta['label'] ); ?>
					<?php if ( $is_covered ) : ?>
						<span class="gg-booking-template-customized-badge">
							<?php
							/* translators: %s: the plugin that sends this email instead, e.g. "Pulse". */
							echo esc_html( sprintf( __( 'Sent by %s', 'gather-grove-booking' ), $handover['plugin_name'] ) );
							?>
						</span>
					<?php elseif ( $enabled ) : ?>
						<span class="gg-booking-template-customized-badge"><?php esc_html_e( 'Enabled', 'gather-grove-booking' ); ?></span>
					<?php endif; ?>
				</span>
				<span class="gg-booking-template-accordion__actions">
					<small class="gg-booking-muted">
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

				<p class="description gg-booking-mb-3">
					<?php echo esc_html( (string) $meta['description'] ); ?>
				</p>

				<?php $this->render_handover_box( $type, $handover, $id_prefix ); ?>

				<?php if ( $is_covered ) : ?>
				<?php // Inert while covered: the hidden field re-saves the studio's own choice unchanged. ?>
				<label class="gg-booking-inline-label gg-booking-muted">
					<input type="hidden" name="<?php echo esc_attr( $name_prefix . '[enabled]' ); ?>" value="<?php echo $enabled ? '1' : '0'; ?>">
					<input type="checkbox"
						   id="<?php echo esc_attr( $id_prefix . '_enabled' ); ?>"
						   value="1"
						   disabled
						   aria-describedby="<?php echo esc_attr( $id_prefix . '_handover' ); ?>"
						   <?php checked( $enabled ); ?>>
					<span><?php esc_html_e( 'Enabled in Booking', 'gather-grove-booking' ); ?></span>
				</label>
				<?php elseif ( null !== $managed_url ) : ?>
				<label class="gg-booking-inline-label gg-booking-muted">
					<input type="hidden" name="<?php echo esc_attr( $name_prefix . '[enabled]' ); ?>" value="<?php echo $stored_on ? '1' : '0'; ?>">
					<input type="checkbox"
						   id="<?php echo esc_attr( $id_prefix . '_enabled' ); ?>"
						   value="1"
						   disabled
						   <?php checked( $stored_on ); ?>>
					<span><?php esc_html_e( 'Enabled', 'gather-grove-booking' ); ?></span>
				</label>
				<p class="description gg-booking-template-hint">
					<?php esc_html_e( 'Switched on and off in Pulse → Messages, where its wording is edited too. Timing and the other settings below stay here.', 'gather-grove-booking' ); ?>
					<a href="<?php echo esc_url( $managed_url ); ?>"><?php esc_html_e( 'Open in Pulse →', 'gather-grove-booking' ); ?></a>
				</p>
				<?php else : ?>
				<label class="gg-booking-inline-label">
					<input type="hidden" name="<?php echo esc_attr( $name_prefix . '[enabled]' ); ?>" value="0">
					<input type="checkbox"
						   id="<?php echo esc_attr( $id_prefix . '_enabled' ); ?>"
						   name="<?php echo esc_attr( $name_prefix . '[enabled]' ); ?>"
						   value="1"
						   <?php checked( $enabled ); ?>>
					<span><?php esc_html_e( 'Enabled', 'gather-grove-booking' ); ?></span>
				</label>
				<?php endif; ?>

				<?php if ( $has_delay ) : ?>
				<p class="gg-booking-my-2">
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

				<?php if ( AutomationType::BIRTHDAY_GREETING === $type ) : ?>
					<?php $this->render_birthday_timing( $name_prefix, $id_prefix, $row ); ?>
				<?php endif; ?>

				<?php if ( AutomationType::CLASS_UNDER_ENROLLED_ALERT === $type ) : ?>
					<?php $this->render_low_signups_settings( $name_prefix, $id_prefix ); ?>
				<?php endif; ?>

				<?php if ( ! empty( $meta['per_class'] ) ) : ?>
				<p class="description gg-booking-template-hint gg-booking-muted">
					<?php esc_html_e( 'This automation can be overridden per class on the Class edit screen.', 'gather-grove-booking' ); ?>
				</p>
				<?php endif; ?>

			</div>
		</details>
		<?php
	}

	/**
	 * Where an automation stands in the message registry (rule 176).
	 *
	 * state: 'none' (no registry / no cover), 'inactive' (a cover exists but
	 * is switched off — Booking sends), 'covered' (the cover sends), or
	 * 'handed_back' (a cover is active but the studio kept Booking's).
	 *
	 * @return array{state:string, plugin_name:string, label:string, manage_url:string}
	 */
	public static function handover_state( string $type ): array {
		$out   = [
			'state'       => 'none',
			'plugin_name' => '',
			'label'       => '',
			'manage_url'  => '',
		];
		$entry = MessageHandshake::entry( $type );
		$cover = is_array( $entry['cover'] ?? null ) ? $entry['cover'] : null;
		if ( null === $cover ) {
			return $out;
		}

		$out['plugin_name'] = ucwords( str_replace( [ '-', '_' ], ' ', (string) $cover['plugin'] ) );
		$out['label']       = (string) ( $cover['label'] ?? '' );
		$out['manage_url']  = (string) ( $cover['manage_url'] ?? '' );

		if ( empty( $cover['active'] ) ) {
			$out['state'] = 'inactive';
		} elseif ( MessageHandshake::is_handed_back( $type ) ) {
			$out['state'] = 'handed_back';
		} else {
			$out['state'] = 'covered';
		}
		return $out;
	}

	/**
	 * The "who sends this" box on one automation row.
	 *
	 * @param array{state:string, plugin_name:string, label:string, manage_url:string} $handover
	 */
	private function render_handover_box( string $type, array $handover, string $id_prefix ): void {
		if ( 'none' === $handover['state'] ) {
			return;
		}

		$plugin     = $handover['plugin_name'];
		$manage_url = $handover['manage_url'];
		$can_use    = MessageHandoverAction::can_use();
		$box_id     = $id_prefix . '_handover';

		if ( 'inactive' === $handover['state'] ) {
			?>
			<p id="<?php echo esc_attr( $box_id ); ?>" class="description gg-booking-muted gg-booking-mb-3">
				<?php
				/* translators: %s: the other plugin's name, e.g. "Pulse". */
				echo esc_html( sprintf( __( '%1$s has a version of this email. Switch it on in %1$s to hand it over; until then Booking sends it.', 'gather-grove-booking' ), $plugin ) );
				?>
				<?php if ( '' !== $manage_url ) : ?>
					<a href="<?php echo esc_url( $manage_url ); ?>">
						<?php
						/* translators: %s: the other plugin's name, e.g. "Pulse". */
						echo esc_html( sprintf( __( 'Open in %s', 'gather-grove-booking' ), $plugin ) );
						?>
					</a>
				<?php endif; ?>
			</p>
			<?php
			return;
		}

		$covered = 'covered' === $handover['state'];
		?>
		<div id="<?php echo esc_attr( $box_id ); ?>" class="notice notice-info inline gg-booking-notice gg-booking-mb-3" role="note">
			<p>
				<?php if ( $covered ) : ?>
					<strong>
						<?php
						if ( '' !== $handover['label'] ) {
							/* translators: 1: the other plugin's name, e.g. "Pulse"; 2: that plugin's name for its version, e.g. "No-show follow-up automation". */
							echo esc_html( sprintf( __( '%1$s sends this — %2$s', 'gather-grove-booking' ), $plugin, $handover['label'] ) );
						} else {
							/* translators: %s: the other plugin's name, e.g. "Pulse". */
							echo esc_html( sprintf( __( '%s sends this', 'gather-grove-booking' ), $plugin ) );
						}
						?>
					</strong>
					<br>
					<?php
					/* translators: %s: the other plugin's name, e.g. "Pulse". */
					echo esc_html( sprintf( __( 'Booking will not send its own copy while %s’s version is on, so nobody gets two. Your Booking switch below is kept as you left it and takes over again if that version is switched off.', 'gather-grove-booking' ), $plugin ) );
					?>
				<?php else : ?>
					<strong><?php esc_html_e( 'Booking sends this.', 'gather-grove-booking' ); ?></strong>
					<?php
					/* translators: %s: the other plugin's name, e.g. "Pulse". */
					echo esc_html( sprintf( __( '%s’s version is set to skip this email.', 'gather-grove-booking' ), $plugin ) );
					?>
				<?php endif; ?>
			</p>
			<p>
				<?php if ( $covered && '' !== $manage_url ) : ?>
					<a class="button" href="<?php echo esc_url( $manage_url ); ?>">
						<?php
						/* translators: %s: the other plugin's name, e.g. "Pulse". */
						echo esc_html( sprintf( __( 'Manage in %s', 'gather-grove-booking' ), $plugin ) );
						?>
					</a>
				<?php endif; ?>
				<?php if ( $can_use ) : ?>
					<?php if ( $covered ) : ?>
						<a class="button" href="<?php echo esc_url( MessageHandoverAction::url( MessageHandoverAction::OP_HAND_BACK, $type ) ); ?>">
							<?php esc_html_e( 'Send from Booking instead', 'gather-grove-booking' ); ?>
						</a>
					<?php else : ?>
						<a class="button" href="<?php echo esc_url( MessageHandoverAction::url( MessageHandoverAction::OP_RELEASE, $type ) ); ?>">
							<?php
							/* translators: %s: the other plugin's name, e.g. "Pulse". */
							echo esc_html( sprintf( __( 'Let %s send it', 'gather-grove-booking' ), $plugin ) );
							?>
						</a>
					<?php endif; ?>
				<?php endif; ?>
			</p>
		</div>
		<?php
	}

	/**
	 * Result notice after a hand-over button (MessageHandoverAction).
	 */
	private function render_handover_notice(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only result flag set by our own redirect.
		$result = isset( $_GET[ MessageHandoverAction::RESULT_ARG ] ) ? sanitize_key( wp_unslash( $_GET[ MessageHandoverAction::RESULT_ARG ] ) ) : '';
		$type   = isset( $_GET['gg_type'] ) ? sanitize_key( wp_unslash( $_GET['gg_type'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$meta = AutomationType::get( $type );
		if ( null === $meta || ! in_array( $result, [ 'handed_back', 'released' ], true ) ) {
			return;
		}
		$plugin = self::handover_state( $type )['plugin_name'];
		$plugin = '' !== $plugin ? $plugin : 'Pulse';
		$label  = (string) $meta['label'];
		$text   = 'handed_back' === $result
			/* translators: %s: automation name, e.g. "No-Show Follow-Up". */
			? sprintf( __( 'Booking sends “%s” again.', 'gather-grove-booking' ), $label )
			/* translators: 1: automation name; 2: the other plugin's name, e.g. "Pulse". */
			: sprintf( __( '“%1$s” is handed to %2$s while its version is on.', 'gather-grove-booking' ), $label, $plugin );
		?>
		<div class="notice notice-success inline gg-booking-notice" role="status">
			<p><?php echo esc_html( $text ); ?></p>
		</div>
		<?php
	}

	/**
	 * Low sign-ups alert settings (1.209.0, rule 179): how many days ahead,
	 * who is told, and which classes are watched. Values shown are what the
	 * sweep will actually use (Services\LowSignups), so a legacy hours
	 * setting shows as its converted days until the form is saved.
	 */
	private function render_low_signups_settings( string $name_prefix, string $id_prefix ): void {
		$lead_days     = LowSignups::lead_days();
		$notify        = LowSignups::notify_instructors();
		$only_with_min = LowSignups::only_with_minimum();
		$fallback      = LowSignups::fallback_minimum();
		?>
		<p class="description gg-booking-my-2">
			<?php esc_html_e( 'How it works: each class has a Minimum Enrollment (in the class editor). When a class date is coming up and fewer people have signed up than that minimum, the instructor and the admin get one email about it, so there is time to promote it or decide whether to run it. Guests booked alongside someone count as people. It is never sent to students.', 'gather-grove-booking' ); ?>
		</p>
		<p class="gg-booking-my-2">
			<label for="<?php echo esc_attr( $id_prefix . '_lead_days' ); ?>">
				<?php esc_html_e( 'Send it this many days before the class:', 'gather-grove-booking' ); ?>
			</label>
			<input type="number"
				   id="<?php echo esc_attr( $id_prefix . '_lead_days' ); ?>"
				   name="<?php echo esc_attr( $name_prefix . '[lead_days]' ); ?>"
				   value="<?php echo esc_attr( (string) $lead_days ); ?>"
				   min="1" max="<?php echo esc_attr( (string) LowSignups::MAX_LEAD_DAYS ); ?>" step="1" class="small-text">
		</p>
		<p class="gg-booking-my-2">
			<label class="gg-booking-inline-label">
				<input type="hidden" name="<?php echo esc_attr( $name_prefix . '[notify_instructors]' ); ?>" value="0">
				<input type="checkbox"
					   id="<?php echo esc_attr( $id_prefix . '_notify_instructors' ); ?>"
					   name="<?php echo esc_attr( $name_prefix . '[notify_instructors]' ); ?>"
					   value="1" <?php checked( $notify ); ?>>
				<span><?php esc_html_e( 'Also email the instructor', 'gather-grove-booking' ); ?></span>
			</label>
			<br>
			<span class="description gg-booking-muted"><?php esc_html_e( 'Everyone teaching that date, including a substitute. Instructors with no email address on file are skipped. The admin always gets it.', 'gather-grove-booking' ); ?></span>
		</p>
		<p class="gg-booking-my-2">
			<label class="gg-booking-inline-label">
				<input type="hidden" name="<?php echo esc_attr( $name_prefix . '[only_with_minimum]' ); ?>" value="0">
				<input type="checkbox"
					   id="<?php echo esc_attr( $id_prefix . '_only_with_minimum' ); ?>"
					   name="<?php echo esc_attr( $name_prefix . '[only_with_minimum]' ); ?>"
					   value="1" <?php checked( $only_with_min ); ?>>
				<span><?php esc_html_e( 'Only classes with a minimum set', 'gather-grove-booking' ); ?></span>
			</label>
		</p>
		<p class="gg-booking-my-2">
			<label for="<?php echo esc_attr( $id_prefix . '_min_bookings' ); ?>">
				<?php esc_html_e( 'When that is off, classes without a minimum use:', 'gather-grove-booking' ); ?>
			</label>
			<input type="number"
				   id="<?php echo esc_attr( $id_prefix . '_min_bookings' ); ?>"
				   name="<?php echo esc_attr( $name_prefix . '[min_bookings]' ); ?>"
				   value="<?php echo esc_attr( (string) $fallback ); ?>"
				   min="1" step="1" class="small-text">
			<?php esc_html_e( 'people', 'gather-grove-booking' ); ?>
		</p>
		<?php
	}

	/**
	 * Birthday Greeting timing radios (1.178.0, docs/birthday-month-spec.md).
	 *
	 * @param array<string, mixed> $row Stored values for birthday_greeting.
	 */
	private function render_birthday_timing( string $name_prefix, string $id_prefix, array $row ): void {
		// The saved form row first; otherwise what the sweep will actually use
		// (BirthdayMonth::mode() reads through SettingsManager, which also sees
		// a value written with SettingsManager::set() as a flat key — the same
		// fallback the Enabled checkbox takes via AutomationConfig::resolve()).
		$timing = isset( $row['timing'] )
			? ( 'month' === $row['timing'] ? 'month' : 'day' )
			: BirthdayMonth::mode();
		$name   = $name_prefix . '[timing]';
		?>
		<fieldset class="gg-booking-my-2">
			<legend><?php esc_html_e( 'Send it:', 'gather-grove-booking' ); ?></legend>
			<label class="gg-booking-inline-label">
				<input type="radio" id="<?php echo esc_attr( $id_prefix . '_timing_day' ); ?>"
					   name="<?php echo esc_attr( $name ); ?>" value="day" <?php checked( 'day', $timing ); ?>>
				<span><?php esc_html_e( 'On their birthday (needs a full birth date)', 'gather-grove-booking' ); ?></span>
			</label>
			<br>
			<label class="gg-booking-inline-label">
				<input type="radio" id="<?php echo esc_attr( $id_prefix . '_timing_month' ); ?>"
					   name="<?php echo esc_attr( $name ); ?>" value="month" <?php checked( 'month', $timing ); ?>>
				<span><?php esc_html_e( 'At the start of their birthday month (a month is enough)', 'gather-grove-booking' ); ?></span>
			</label>
			<p class="description gg-booking-muted">
				<?php esc_html_e( 'Monthly: everyone with a birthday this month is greeted on the 1st, and anyone who adds their month later is greeted the next morning. Choosing it mid-month greets this month’s birthdays at the next daily run. Either way, each client gets one birthday email per year. It also switches the profile’s Birthday field to a month picker.', 'gather-grove-booking' ); ?>
			</p>
		</fieldset>
		<?php
	}
}
