<?php
/**
 * Public-facing invoice view template.
 *
 * Rendered by Frontend::maybe_render_public_invoice() when a visitor
 * accesses /gather-grove/invoice/{number}?token={token}.
 *
 * Available variables:
 *   object $invoice       Hydrated invoice stdClass.
 *   string $studio_name   Studio name from settings.
 *   string $logo_url      Studio logo URL, or '' if not set.
 *   string $payment_url   Stripe Payment Link URL.
 *   bool   $is_paid       Whether the invoice is already paid.
 *   bool   $is_expired    Whether the invoice has expired.
 *   bool   $is_void       Whether the invoice has been voided.
 *   string $currency      Currency code from settings.
 *   string $refund_terms  Plain-language refund terms (rule 184), or ''.
 *   float  $refunded_amount What a cancel has returned so far (rule 184).
 *   string $refunded_to   'card' | 'credit' | ''.
 */

defined( 'ABSPATH' ) || exit;

$amount_display = \GatherGrove\Booking\Utilities\CurrencyHelper::format( (float) $invoice->gg_invoice_amount, '' !== (string) ( $currency ?? '' ) ? (string) $currency : \GatherGrove\Booking\Utilities\CurrencyHelper::site_currency() );

wp_enqueue_style( 'gather-grove-invoice', GATHER_GROVE_PLUGIN_URL . 'assets/css/gather-grove-invoice.css', [], GATHER_GROVE_VERSION );
?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<title><?php
		printf(
			/* translators: 1: invoice number  2: studio name */
			esc_html__( 'Invoice %1$s — %2$s', 'gather-grove-booking' ),
			esc_html( $invoice->gg_invoice_number ),
			esc_html( $studio_name )
		);
	?></title>
	<?php wp_print_styles( 'gather-grove-invoice' ); ?>
</head>
<body>
	<div class="gg-booking-inv-wrap">
		<div class="gg-booking-inv-card">
			<div class="gg-booking-inv-header">
				<?php if ( '' !== $logo_url ) : ?>
					<img src="<?php echo esc_url( $logo_url ); ?>" alt="<?php echo esc_attr( $studio_name ); ?>">
				<?php endif; ?>
				<h1><?php echo esc_html( $studio_name ); ?></h1>
			</div>

			<div class="gg-booking-inv-body">
				<?php if ( $is_paid ) : ?>
					<div class="gg-booking-inv-status gg-booking-inv-status--paid">
						&#10003; <?php esc_html_e( 'This invoice has been paid.', 'gather-grove-booking' ); ?>
					</div>
				<?php elseif ( $is_expired ) : ?>
					<div class="gg-booking-inv-status gg-booking-inv-status--expired">
						<?php esc_html_e( 'This invoice has expired.', 'gather-grove-booking' ); ?>
					</div>
				<?php elseif ( $is_void ) : ?>
					<div class="gg-booking-inv-status gg-booking-inv-status--void">
						<?php esc_html_e( 'This invoice has been voided.', 'gather-grove-booking' ); ?>
					</div>
				<?php endif; ?>

				<div class="gg-booking-inv-amount"><?php echo esc_html( $amount_display ); ?></div>

				<div class="gg-booking-inv-details">
					<div class="gg-booking-inv-row">
						<span class="gg-booking-inv-label"><?php esc_html_e( 'Invoice', 'gather-grove-booking' ); ?></span>
						<span class="gg-booking-inv-value"><?php echo esc_html( $invoice->gg_invoice_number ); ?></span>
					</div>

					<?php if ( '' !== $invoice->post_content ) : ?>
					<div class="gg-booking-inv-row">
						<span class="gg-booking-inv-label"><?php esc_html_e( 'Description', 'gather-grove-booking' ); ?></span>
						<span class="gg-booking-inv-value"><?php echo esc_html( $invoice->post_content ); ?></span>
					</div>
					<?php endif; ?>

					<?php if ( '' !== (string) $invoice->gg_invoice_expires_at && ! $is_paid && ! $is_expired && ! $is_void ) : ?>
					<div class="gg-booking-inv-row">
						<span class="gg-booking-inv-label"><?php esc_html_e( 'Due By', 'gather-grove-booking' ); ?></span>
						<span class="gg-booking-inv-value">
							<?php
							$tz  = \GatherGrove\Booking\Utilities\DateTimeHelper::get_site_timezone();
							$fmt = \GatherGrove\Booking\Admin\Settings\SettingsManager::get( 'general.date_format', 'F j, Y' );
							echo esc_html(
								\GatherGrove\Booking\Utilities\DateTimeHelper::wp_format( \GatherGrove\Booking\Utilities\DateTimeHelper::to_local(
									\GatherGrove\Booking\Utilities\DateTimeHelper::from_db( (string) $invoice->gg_invoice_expires_at ),
									$tz
								), (string) $fmt )
							);
							?>
						</span>
					</div>
					<?php endif; ?>
				</div>

				<?php if ( ! empty( $refunded_amount ) && $refunded_amount > 0 ) : ?>
					<div class="gg-booking-inv-row">
						<span class="gg-booking-inv-label"><?php esc_html_e( 'Refunded', 'gather-grove-booking' ); ?></span>
						<span class="gg-booking-inv-value">
							<?php
							echo esc_html(
								'credit' === ( $refunded_to ?? '' )
									/* translators: %s: amount */
									? sprintf( __( '%s returned as studio credit', 'gather-grove-booking' ), \GatherGrove\Booking\Utilities\CurrencyHelper::format( (float) $refunded_amount ) )
									/* translators: %s: amount */
									: sprintf( __( '%s refunded to the card', 'gather-grove-booking' ), \GatherGrove\Booking\Utilities\CurrencyHelper::format( (float) $refunded_amount ) )
							);
							?>
						</span>
					</div>
				<?php endif; ?>

				<?php if ( ! empty( $refund_terms ) ) : ?>
					<p class="gg-booking-inv-terms"><strong><?php esc_html_e( 'Refund terms:', 'gather-grove-booking' ); ?></strong> <?php echo esc_html( (string) $refund_terms ); ?></p>
				<?php endif; ?>

				<?php if ( ! $is_paid && ! $is_expired && ! $is_void && '' !== $payment_url ) : ?>
					<a href="<?php echo esc_url( $payment_url ); ?>" class="gg-booking-inv-btn">
						<?php esc_html_e( 'Pay Now', 'gather-grove-booking' ); ?>
					</a>
				<?php endif; ?>
			</div>

			<div class="gg-booking-inv-footer">
				<?php echo esc_html( $studio_name ); ?>
			</div>
		</div>
	</div>
</body>
</html>
