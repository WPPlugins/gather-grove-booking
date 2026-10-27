<?php
/**
 * The emailed "Manage booking" page (appointments-parity spec §4.3).
 *
 * Rendered by Frontend::maybe_render_manage_booking() for a valid
 * /gather-grove-booking/manage/{id}/{token}/ link. A standalone document,
 * like the public invoice: the studio's theme never gets a chance to break
 * a page a client reaches from their inbox.
 *
 * Available variables:
 *   array $view  ManageLink::view() plus 'token'.
 *
 * @package GatherGrove\Booking
 */

defined( 'ABSPATH' ) || exit;

wp_enqueue_style( 'gather-grove-manage', GATHER_GROVE_PLUGIN_URL . 'assets/css/gather-grove-manage.css', [], GATHER_GROVE_VERSION );
wp_enqueue_script( 'gather-grove-manage', GATHER_GROVE_PLUGIN_URL . 'assets/js/gather-grove-manage.js', [], GATHER_GROVE_VERSION, true );

$gg_can_move = ! $view['is_cancelled'] && ! $view['is_past'] && '' === $view['move_blocked'];
$gg_can_cancel = ! $view['is_cancelled'] && ! $view['is_past'];
?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="robots" content="noindex, nofollow">
	<title><?php
		printf(
			/* translators: 1: service name  2: studio name */
			esc_html__( 'Your %1$s — %2$s', 'gather-grove-booking' ),
			esc_html( $view['service_name'] ),
			esc_html( $view['studio_name'] )
		);
	?></title>
	<?php wp_print_styles( 'gather-grove-manage' ); ?>
</head>
<body>
	<main class="gg-booking-manage"
		style="<?php echo esc_attr( '--gg-manage-accent:' . $view['accent'] . ';--gg-manage-accent-text:' . $view['accent_text'] ); ?>"
		data-rest="<?php echo esc_url( $view['rest_root'] ); ?>"
		data-booking="<?php echo esc_attr( (string) $view['booking_id'] ); ?>"
		data-service="<?php echo esc_attr( (string) $view['service_id'] ); ?>"
		data-duration="<?php echo esc_attr( (string) $view['duration'] ); ?>"
		data-token="<?php echo esc_attr( $view['token'] ); ?>"
		data-nonce="<?php echo esc_attr( $view['nonce'] ); ?>"
		data-locale="<?php echo esc_attr( \GatherGrove\Booking\Utilities\CurrencyHelper::bcp47() ); ?>">
		<div class="gg-booking-manage__card">
			<header class="gg-booking-manage__header">
				<?php if ( '' !== $view['logo_url'] ) : ?>
					<img src="<?php echo esc_url( $view['logo_url'] ); ?>" alt="<?php echo esc_attr( $view['studio_name'] ); ?>">
				<?php else : ?>
					<p class="gg-booking-manage__studio"><?php echo esc_html( $view['studio_name'] ); ?></p>
				<?php endif; ?>
			</header>

			<section class="gg-booking-manage__body">
				<h1><?php echo esc_html( $view['service_name'] ); ?></h1>

				<?php if ( $view['staff'] && ! $view['is_cancelled'] && ! $view['is_past'] ) : ?>
					<p class="gg-booking-manage__status"><?php esc_html_e( 'You\'re signed in as staff: you can move this appointment even inside the cancellation window. The client is emailed the new time.', 'gather-grove-booking' ); ?></p>
				<?php endif; ?>

				<?php if ( $view['is_cancelled'] ) : ?>
					<p class="gg-booking-manage__status"><?php esc_html_e( 'This appointment has been cancelled.', 'gather-grove-booking' ); ?></p>
				<?php elseif ( $view['is_past'] ) : ?>
					<p class="gg-booking-manage__status"><?php esc_html_e( 'This appointment has already started.', 'gather-grove-booking' ); ?></p>
				<?php endif; ?>

				<dl class="gg-booking-manage__details">
					<div><dt><?php esc_html_e( 'When', 'gather-grove-booking' ); ?></dt><dd data-gg-manage-when><?php echo esc_html( $view['date_label'] . ' · ' . $view['time_label'] ); ?></dd></div>
					<?php if ( '' !== $view['provider_name'] ) : ?>
						<div><dt><?php esc_html_e( 'With', 'gather-grove-booking' ); ?></dt><dd><?php echo esc_html( $view['provider_name'] ); ?></dd></div>
					<?php endif; ?>
					<?php if ( '' !== $view['location_name'] ) : ?>
						<div><dt><?php esc_html_e( 'Where', 'gather-grove-booking' ); ?></dt><dd><?php echo esc_html( $view['location_name'] ); ?></dd></div>
					<?php endif; ?>
				</dl>

				<p class="gg-booking-manage__notice" role="status" aria-live="polite" data-gg-manage-notice hidden></p>

				<?php if ( $gg_can_move ) : ?>
					<div class="gg-booking-manage__section" data-gg-manage-move>
						<h2><?php esc_html_e( 'Choose a new time', 'gather-grove-booking' ); ?></h2>
						<label class="gg-booking-manage__date">
							<span><?php esc_html_e( 'Date', 'gather-grove-booking' ); ?></span>
							<input type="date" data-gg-manage-date
								value="<?php echo esc_attr( max( $view['current_date'], $view['date_min'] ) ); ?>"
								min="<?php echo esc_attr( $view['date_min'] ); ?>"
								<?php if ( '' !== $view['date_max'] ) : ?>max="<?php echo esc_attr( $view['date_max'] ); ?>"<?php endif; ?>>
						</label>
						<div class="gg-booking-manage__slots" data-gg-manage-slots
							data-empty="<?php esc_attr_e( 'No times left that day. Try another date.', 'gather-grove-booking' ); ?>"
							data-loading="<?php esc_attr_e( 'Finding times…', 'gather-grove-booking' ); ?>"></div>
						<button type="button" class="gg-booking-manage__primary" data-gg-manage-confirm-move disabled
							data-label="<?php
								/* translators: %s: the new time, e.g. "2:30 pm" (filled in by the page's script) */
								esc_attr_e( 'Move to %s', 'gather-grove-booking' );
							?>"><?php esc_html_e( 'Pick a time', 'gather-grove-booking' ); ?></button>
					</div>
				<?php elseif ( $gg_can_cancel && '' !== $view['move_blocked'] ) : ?>
					<p class="gg-booking-manage__muted"><?php echo esc_html( $view['move_blocked'] ); ?></p>
				<?php endif; ?>

				<?php if ( $gg_can_cancel ) : ?>
					<div class="gg-booking-manage__section gg-booking-manage__section--cancel" data-gg-manage-cancel>
						<?php if ( $view['late_cancel'] && ! empty( $view['late_refunds'] ) ) : ?>
							<p class="gg-booking-manage__muted">
							<?php
							printf(
								/* translators: %d: late-cancel fee percent */
								esc_html__( 'This is inside the cancellation window, so cancelling now counts as a late cancel: the studio keeps a %d%% late-cancel fee and the rest of your payment comes back.', 'gather-grove-booking' ),
								(int) $view['late_fee']
							);
							?>
							</p>
						<?php elseif ( $view['late_cancel'] ) : ?>
							<p class="gg-booking-manage__muted"><?php esc_html_e( 'This is inside the cancellation window, so cancelling now counts as a late cancel and isn\'t refunded.', 'gather-grove-booking' ); ?></p>
						<?php elseif ( '' !== (string) ( $view['refund_terms'] ?? '' ) ) : ?>
							<p class="gg-booking-manage__muted gg-booking-refund-terms"><?php echo esc_html( (string) $view['refund_terms'] ); ?></p>
						<?php endif; ?>
						<?php if ( '' !== $view['policy'] ) : ?>
							<p class="gg-booking-manage__muted"><?php echo esc_html( $view['policy'] ); ?></p>
						<?php endif; ?>
						<button type="button" class="gg-booking-manage__secondary" data-gg-manage-cancel-start><?php esc_html_e( 'Cancel this appointment', 'gather-grove-booking' ); ?></button>
						<div class="gg-booking-manage__confirm" data-gg-manage-cancel-confirm hidden>
							<p><?php esc_html_e( 'Cancel this appointment?', 'gather-grove-booking' ); ?></p>
							<?php if ( ! empty( $view['refund_choice'] ) ) : ?>
								<fieldset class="gg-booking-manage__refund-choice" data-gg-manage-refund-choice>
									<legend><?php esc_html_e( 'How would you like your money back?', 'gather-grove-booking' ); ?></legend>
									<label><input type="radio" name="gg_refund_to" value="credit" checked> <?php esc_html_e( 'Studio credit for my next visit', 'gather-grove-booking' ); ?></label>
									<label><input type="radio" name="gg_refund_to" value="card"> <?php esc_html_e( 'A refund to my card', 'gather-grove-booking' ); ?></label>
								</fieldset>
							<?php endif; ?>
							<button type="button" class="gg-booking-manage__danger" data-gg-manage-cancel-yes><?php esc_html_e( 'Yes, cancel it', 'gather-grove-booking' ); ?></button>
							<button type="button" class="gg-booking-manage__link" data-gg-manage-cancel-no><?php esc_html_e( 'Keep it', 'gather-grove-booking' ); ?></button>
						</div>
					</div>
				<?php endif; ?>
			</section>

			<footer class="gg-booking-manage__footer"><?php echo esc_html( $view['studio_name'] ); ?></footer>
		</div>
	</main>
	<?php wp_print_scripts( 'gather-grove-manage' ); ?>
</body>
</html>
