<?php
/**
 * Email content template — booking cancelled.
 *
 * Available variables (injected by BookingCancelledEmail::get_content()):
 *   string $client_name   Recipient display name.
 *   string $class_name    Class post title.
 *   string $session_date  Formatted local date.
 *   string $session_time  Formatted local time.
 *   string $refund_amount Pre-formatted currency string of what was PAID, or
 *                          '' when nothing was. Not a promise of repayment —
 *                          a plain cancel issues no refund.
 *   string $reason        Cancellation reason, or '' if none provided.
 *   string $booking_url   Link back to the studio's website / booking page.
 *   string $intro         Editable intro paragraph from SettingsManager, or ''.
 *   array  $styles        Resolved email.* style values.
 */

defined( 'ABSPATH' ) || exit;

// Custom Labels (rule 124) + the studio's word for itself (core vocabulary
// term `studio`). get_template() injects $class_label / $instructor_label;
// the settings preview renders templates directly, hence the fallbacks.
$gg_class_label      = (string) ( $class_label ?? \GatherGrove\Booking\Utilities\LabelHelper::class_singular() );
$gg_class_lower      = mb_strtolower( $gg_class_label );
$gg_instructor_label = (string) ( $instructor_label ?? \GatherGrove\Booking\Utilities\LabelHelper::instructor_singular() );
// The studio with its determiner — "the studio", or "Alana" when the
// studio term is a name (keep-case). Never write "the %s" around it.
$gg_the_studio = \GatherGrove\Booking\Utilities\LabelHelper::studio_ref( 'the' );

$gg_body_text  = (string) ( $styles['body_text_color']      ?? '#2c2c2c' );
$gg_muted      = (string) ( $styles['footer_text_color']    ?? '#777' );
$gg_card_bg    = (string) ( $styles['card_bg_color']        ?? '#f5f0e8' );
$gg_btn_bg     = (string) ( $styles['button_bg_color']      ?? '#4a7c59' );
$gg_btn_text   = (string) ( $styles['button_text_color']    ?? '#ffffff' );
$gg_btn_radius = absint( $styles['button_border_radius']   ?? 6 );
$gg_font_size  = absint( $styles['base_font_size']         ?? 15 );
?>

<!-- Heading -->
<p style="margin:0 0 6px;font-size:22px;font-weight:700;color:<?php echo esc_attr( $gg_body_text ); ?>;">
	<?php echo esc_html( ! empty( $heading ) ? (string) $heading : __( 'Booking cancelled', 'gather-grove-booking' ) ); ?>
</p>

<?php if ( ! empty( $intro ) ) : ?>
<p style="margin:0 0 24px;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;">
	<?php echo esc_html( $intro ); ?>
</p>
<?php else : ?>
<p style="margin:0 0 24px;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;">
	<?php
	printf(
		/* translators: %s: client display name */
		esc_html__( 'Hi %s, your booking has been successfully cancelled.', 'gather-grove-booking' ),
		esc_html( $client_name ?? '' )
	);
	?>
</p>
<?php endif; ?>

<!-- Session details card -->
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"
	style="background-color:<?php echo esc_attr( $gg_card_bg ); ?>;border-radius:6px;margin:0 0 28px;">
	<tr>
		<td style="padding:20px 24px;">
			<table role="presentation" width="100%" cellpadding="5" cellspacing="0" border="0">

				<?php if ( ! empty( $class_name ) ) : ?>
				<tr>
					<td style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;width:36%;vertical-align:top;text-transform:uppercase;letter-spacing:0.5px;">
						<?php echo esc_html( $gg_class_label ); ?>
					</td>
					<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;font-weight:600;vertical-align:top;">
						<?php echo esc_html( $class_name ); ?>
					</td>
				</tr>
				<?php endif; ?>

				<?php if ( ! empty( $session_date ) ) : ?>
				<tr>
					<td style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;vertical-align:top;text-transform:uppercase;letter-spacing:0.5px;">
						<?php esc_html_e( 'Date', 'gather-grove-booking' ); ?>
					</td>
					<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;vertical-align:top;">
						<?php echo esc_html( $session_date ); ?>
					</td>
				</tr>
				<?php endif; ?>

				<?php if ( ! empty( $session_time ) ) : ?>
				<tr>
					<td style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;vertical-align:top;text-transform:uppercase;letter-spacing:0.5px;">
						<?php esc_html_e( 'Time', 'gather-grove-booking' ); ?>
					</td>
					<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;vertical-align:top;">
						<?php echo esc_html( $session_time ); ?>
					</td>
				</tr>
				<?php endif; ?>

			</table>

<?php if ( ! empty( $extra_info ) ) : ?>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"
	style="background-color:#faf8f4;border-radius:6px;margin:0 0 24px;">
	<tr>
		<td style="padding:16px 20px;">
			<p style="margin:0;font-size:14px;color:<?php echo esc_attr( $gg_body_text ); ?>;line-height:1.6;">
				<?php echo nl2br( esc_html( $extra_info ) ); ?>
			</p>
		</td>
	</tr>
</table>
<?php endif; ?>

		</td>
	</tr>
</table>

<?php if ( ! empty( $refund_amount ) ) : ?>
<!-- Refund notice -->
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"
	style="background-color:#e8f4ee;border-left:4px solid <?php echo esc_attr( $gg_btn_bg ); ?>;border-radius:0 6px 6px 0;margin:0 0 28px;">
	<tr>
		<td style="padding:16px 20px;">
			<p style="margin:0;font-size:<?php echo (int) $gg_font_size; ?>px;color:<?php echo esc_attr( $gg_body_text ); ?>;">
				<strong><?php esc_html_e( 'Amount paid:', 'gather-grove-booking' ); ?></strong>
				<?php
				/*
				 * ⚠️ This block used to read "A refund of %s will be returned to
				 * your original payment method within 5–10 business days." It
				 * fires on `gather_grove_booking_cancelled`, which is every
				 * plain cancel including a member cancelling their own paid
				 * booking — and a plain cancel has never moved money
				 * (BookingService::restore_entitlements(): "a plain cancel has
				 * never moved money (the admin refund path does)"). So the
				 * email named an exact figure and a settlement window for a
				 * refund nobody had issued. State what was paid; leave the
				 * refund decision to the studio, which is where it lives.
				 */
				// 1.184.0: an on-time cancel really does return the payment
				// now, and $refund_outcome says how — read from the ledger.
				$gg_outcome = is_array( $refund_outcome ?? null ) ? $refund_outcome : [ 'kind' => '', 'amount' => 0.0 ];
				if ( 'card' === $gg_outcome['kind'] ) {
					printf(
						/* translators: %s: amount refunded */
						esc_html__( '%s has been refunded to your card. It can take 5–10 business days to appear.', 'gather-grove-booking' ),
						esc_html( \GatherGrove\Booking\Utilities\CurrencyHelper::format( (float) $gg_outcome['amount'] ) )
					);
				} elseif ( 'credit' === $gg_outcome['kind'] ) {
					printf(
						/* translators: %s: amount returned as studio credit */
						esc_html__( '%s has been returned to your studio credit — it applies automatically when you book your next class.', 'gather-grove-booking' ),
						esc_html( \GatherGrove\Booking\Utilities\CurrencyHelper::format( (float) $gg_outcome['amount'] ) )
					);
				} else {
					printf(
						/* translators: 1: amount the member paid for the cancelled booking, 2: the studio with its determiner (e.g. "the studio"), or its name alone when the studio is a name (e.g. "Alana"), 3: possessive pronoun for the studio ("its", or "their" for a name) */
						esc_html__( 'You paid %1$s for this booking. Any refund is arranged by %2$s under %3$s cancellation policy.', 'gather-grove-booking' ),
						esc_html( $refund_amount ),
						esc_html( $gg_the_studio ),
						esc_html( \GatherGrove\Booking\Utilities\LabelHelper::studio_pronoun_possessive() )
					);
				}
				?>
			</p>
		</td>
	</tr>
</table>
<?php endif; ?>

<?php if ( ! empty( $reason ) ) : ?>
<!-- Cancellation reason -->
<p style="margin:0 0 24px;font-size:<?php echo (int) $gg_font_size; ?>px;color:<?php echo esc_attr( $gg_body_text ); ?>;">
	<strong><?php esc_html_e( 'Reason:', 'gather-grove-booking' ); ?></strong>
	<?php echo esc_html( $reason ); ?>
</p>
<?php endif; ?>

<!-- CTA: book another class -->
<p style="margin:0 0 8px;text-align:center;">
	<a href="<?php echo esc_url( ! empty( $cta_url ) ? (string) $cta_url : $booking_url ?? home_url() ); ?>"
		class="gg-email-btn" style="display:inline-block;background-color:<?php echo esc_attr( $gg_btn_bg ); ?>;color:<?php echo esc_attr( $gg_btn_text ); ?>;
		padding:13px 26px;border-radius:<?php echo (int) $gg_btn_radius; ?>px;text-decoration:none;font-weight:600;
		font-size:<?php echo (int) $gg_font_size; ?>px;">
		<?php echo esc_html( ! empty( $cta_label ) ? (string) $cta_label : sprintf( /* translators: %s: the studio's word for a class, lowercase */ __( 'Book another %s', 'gather-grove-booking' ), $gg_class_lower ) ); ?>
	</a>
</p>

<?php if ( ! empty( $signoff ) ) : ?>
<p style="margin:18px 0 0;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;line-height:1.55;">
	<?php echo esc_html( $signoff ); ?>
</p>
<?php endif; ?>
