<?php
/**
 * Email content template — "You're in: {course}" (Notifications\CourseWelcomeEmail).
 *
 * Available variables:
 *   string   $client_name  Buyer's name; '' = nameless greeting.
 *   string[] $courses      Course titles granted.
 *   string   $what         The courses in one phrase.
 *   string   $course_url   "Go to your course".
 *   string   $payment_line How it was paid ('' hides the line).
 *   string   $login_url    Log-in link that returns to the course.
 *   string   $heading      Heading override.
 *   string   $signoff      Optional signoff.
 *   array    $styles       Resolved email.* style values.
 *
 * @package GatherGrove\Booking
 */

defined( 'ABSPATH' ) || exit;

$gg_the_studio = \GatherGrove\Booking\Utilities\LabelHelper::studio_ref( 'the' );
$gg_body_text  = (string) ( $styles['body_text_color'] ?? '#2c2c2c' );
$gg_muted      = (string) ( $styles['footer_text_color'] ?? '#777' );
$gg_btn_bg     = (string) ( $styles['button_bg_color'] ?? '#4a7c59' );
$gg_btn_text   = (string) ( $styles['button_text_color'] ?? '#ffffff' );
$gg_btn_radius = absint( $styles['button_border_radius'] ?? 6 );
$gg_font_size  = absint( $styles['base_font_size'] ?? 15 );
$gg_courses    = array_values( array_filter( array_map( 'strval', (array) ( $courses ?? array() ) ) ) );
$gg_name       = trim( (string) ( $client_name ?? '' ) );
$gg_pay        = (string) ( $payment_line ?? '' );
$gg_signoff    = (string) ( $signoff ?? '' );
?>

<p style="margin:0 0 6px;font-size:22px;font-weight:700;color:<?php echo esc_attr( $gg_body_text ); ?>;">
	<?php echo esc_html( (string) ( $heading ?? '' ) ); ?>
</p>

<p style="margin:0 0 18px;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;line-height:1.55;">
	<?php
	if ( '' !== $gg_name ) {
		printf(
			/* translators: 1: buyer name, 2: course title(s) */
			esc_html__( 'Hi %1$s — you\'re enrolled in %2$s. Everything is ready for you: start whenever you like and go at your own pace.', 'gather-grove-booking' ),
			esc_html( $gg_name ),
			'<strong>' . esc_html( (string) ( $what ?? '' ) ) . '</strong>'
		);
	} else {
		printf(
			/* translators: %s: course title(s) */
			esc_html__( 'Hi! You\'re enrolled in %s. Everything is ready for you: start whenever you like and go at your own pace.', 'gather-grove-booking' ),
			'<strong>' . esc_html( (string) ( $what ?? '' ) ) . '</strong>'
		);
	}
	?>
</p>

<?php if ( count( $gg_courses ) > 1 ) : ?>
	<ul style="margin:0 0 18px;padding-left:20px;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;line-height:1.55;">
		<?php foreach ( $gg_courses as $gg_course ) : ?>
			<li><?php echo esc_html( $gg_course ); ?></li>
		<?php endforeach; ?>
	</ul>
<?php endif; ?>

<p style="margin:0 0 24px;text-align:center;">
	<a href="<?php echo esc_url( (string) ( $course_url ?? home_url() ) ); ?>"
		class="gg-email-btn" style="display:inline-block;background-color:<?php echo esc_attr( $gg_btn_bg ); ?>;color:<?php echo esc_attr( $gg_btn_text ); ?>;padding:15px 36px;border-radius:<?php echo (int) $gg_btn_radius; ?>px;text-decoration:none;font-weight:700;font-size:16px;letter-spacing:0.2px;">
		<?php esc_html_e( 'Go to your course', 'gather-grove-booking' ); ?>
	</a>
</p>

<?php if ( '' !== $gg_pay ) : ?>
	<p style="margin:0 0 18px;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:14px;line-height:1.55;">
		<?php echo esc_html( $gg_pay ); ?>
	</p>
<?php endif; ?>

<p style="margin:0 0 18px;color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;line-height:1.55;">
	<?php
	printf(
		/* translators: 1: log-in link start, 2: link end, 3: the studio with its determiner */
		esc_html__( 'To come back later, %1$slog in%2$s with this email address. Questions? Just reply and %3$s will help.', 'gather-grove-booking' ),
		'<a href="' . esc_url( (string) ( $login_url ?? wp_login_url() ) ) . '" style="color:' . esc_attr( $gg_muted ) . ';">',
		'</a>',
		esc_html( $gg_the_studio )
	);
	?>
</p>

<?php if ( '' !== $gg_signoff ) : ?>
	<p style="margin:0;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;line-height:1.55;">
		<?php echo esc_html( $gg_signoff ); ?>
	</p>
<?php endif; ?>
