<?php
/**
 * Plain descriptions of the `{tokens}` a studio can put in Booking's email
 * wording — the click-to-insert chips on Pulse → Messages (rule 180).
 *
 * Every token any template lists in its `placeholders` hint, plus the
 * Custom Label tokens every template accepts (rule 124), is described here.
 * `TokenCatalogTest` fails when a template names a token this class does not.
 *
 * @package GatherGrove\Booking\Notifications
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Notifications;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\EmailSettings;

final class TokenCatalog {

	private function __construct() {
	}

	/**
	 * Every known token → its plain description.
	 *
	 * @return array<string, string>
	 */
	public static function all(): array {
		return [
			// People.
			'{client_name}'              => __( "The member's name", 'gather-grove-booking' ),
			'{member_name}'              => __( 'The member the email is about', 'gather-grove-booking' ),
			'{instructor_name}'          => __( "The instructor's name", 'gather-grove-booking' ),
			'{original_instructor_name}' => __( 'The instructor who was originally teaching', 'gather-grove-booking' ),
			'{payer_name}'               => __( 'The person who invited them', 'gather-grove-booking' ),
			'{invited_name}'             => __( 'The person being invited', 'gather-grove-booking' ),
			'{studio_name}'              => __( "Your studio's name", 'gather-grove-booking' ),
			// Classes and sessions.
			'{class_name}'               => __( 'The class name', 'gather-grove-booking' ),
			'{service_name}'             => __( 'The appointment type', 'gather-grove-booking' ),
			'{type_name}'                => __( 'The class type', 'gather-grove-booking' ),
			'{class_summary}'            => __( 'A short description of the class', 'gather-grove-booking' ),
			'{class_url}'                => __( 'A link to the class page', 'gather-grove-booking' ),
			'{session_date}'             => __( 'The date of the class', 'gather-grove-booking' ),
			'{session_time}'             => __( 'The start time', 'gather-grove-booking' ),
			'{session_when}'             => __( 'The date and time together', 'gather-grove-booking' ),
			'{session_count}'            => __( 'How many dates', 'gather-grove-booking' ),
			'{first_session}'            => __( 'The first date of the course', 'gather-grove-booking' ),
			'{location_name}'            => __( 'Where it happens', 'gather-grove-booking' ),
			'{location_address}'         => __( "The location's address", 'gather-grove-booking' ),
			'{virtual_url}'              => __( 'The online meeting link', 'gather-grove-booking' ),
			'{booking_url}'              => __( 'A link to book the class', 'gather-grove-booking' ),
			'{enrolled}'                 => __( 'How many are booked', 'gather-grove-booking' ),
			'{booked}'                   => __( 'How many have signed up', 'gather-grove-booking' ),
			'{seats_taken}'              => __( 'Seats taken', 'gather-grove-booking' ),
			'{capacity}'                 => __( 'How many the class holds', 'gather-grove-booking' ),
			'{percent_full}'             => __( 'How full the class is, in percent', 'gather-grove-booking' ),
			'{threshold}'                => __( 'The alert threshold', 'gather-grove-booking' ),
			'{reason}'                   => __( 'The reason given', 'gather-grove-booking' ),
			// Changes.
			'{old_when}'                 => __( 'The old date and time', 'gather-grove-booking' ),
			'{new_when}'                 => __( 'The new date and time', 'gather-grove-booking' ),
			'{old_location}'             => __( 'The old location', 'gather-grove-booking' ),
			'{new_location}'             => __( 'The new location', 'gather-grove-booking' ),
			'{old_instructor}'           => __( 'The old instructor', 'gather-grove-booking' ),
			'{new_instructor}'           => __( 'The new instructor', 'gather-grove-booking' ),
			// Waitlist.
			'{position}'                 => __( 'Their place on the waitlist', 'gather-grove-booking' ),
			'{accept_window_hours}'      => __( 'Hours they have to claim a spot', 'gather-grove-booking' ),
			// Closures.
			'{closure_title}'            => __( 'The name of the closure', 'gather-grove-booking' ),
			'{closure_dates}'            => __( 'The dates the closure covers', 'gather-grove-booking' ),
			'{closure_headline}'         => __( '"Studio closed" when the whole studio closes, "Cancelled" when only some classes are', 'gather-grove-booking' ),
			// Money.
			'{amount}'                   => __( 'The amount', 'gather-grove-booking' ),
			'{total_amount}'             => __( 'The total price', 'gather-grove-booking' ),
			'{deposit_paid}'             => __( 'The deposit paid', 'gather-grove-booking' ),
			'{balance_due}'              => __( 'What is still owed', 'gather-grove-booking' ),
			'{refund_amount}'            => __( 'The amount refunded', 'gather-grove-booking' ),
			'{invoice_number}'           => __( 'The invoice number', 'gather-grove-booking' ),
			'{description}'              => __( 'What the invoice is for', 'gather-grove-booking' ),
			'{payment_url}'              => __( 'The payment link', 'gather-grove-booking' ),
			// Packages and memberships.
			'{package_name}'             => __( 'The pass or membership name', 'gather-grove-booking' ),
			'{sessions_remaining}'       => __( 'Classes left on the pass', 'gather-grove-booking' ),
			'{sessions_remaining_total}' => __( 'Classes left across all their passes', 'gather-grove-booking' ),
			'{sessions_used}'            => __( 'Classes used', 'gather-grove-booking' ),
			'{expires_date}'             => __( 'When it expires', 'gather-grove-booking' ),
			'{renews_date}'              => __( 'When it renews', 'gather-grove-booking' ),
			'{month}'                    => __( 'The month being paid for', 'gather-grove-booking' ),
			'{whose}'                    => __( '"Arthur\'s" — or "your" when the member is the one paying', 'gather-grove-booking' ),
			'{amount_due}'               => __( 'The amount to pay', 'gather-grove-booking' ),
			'{due_date}'                 => __( 'When payment is due', 'gather-grove-booking' ),
			'{pay_url}'                  => __( 'Link to pay from their account', 'gather-grove-booking' ),
			'{portal_url}'               => __( 'Link to their account page', 'gather-grove-booking' ),
			'{late_fee_amount}'          => __( 'The late fee', 'gather-grove-booking' ),
			'{next_fee_date}'            => __( 'When the next late fee would be added', 'gather-grove-booking' ),
			'{fees_total}'               => __( 'Late fees so far', 'gather-grove-booking' ),
			'{grace_date}'               => __( 'When the grace period ends', 'gather-grove-booking' ),
			'{current_rate}'             => __( 'Their current rate', 'gather-grove-booking' ),
			'{band}'                     => __( 'The sliding-scale range', 'gather-grove-booking' ),
			'{note}'                     => __( "The studio's note about the rate", 'gather-grove-booking' ),
			// Milestones and follow-ups.
			'{days_inactive}'            => __( 'Days since their last booking', 'gather-grove-booking' ),
			'{days_away}'                => __( 'Days they were away', 'gather-grove-booking' ),
			'{milestone}'                => __( 'The class count they reached', 'gather-grove-booking' ),
			'{count}'                    => __( 'How many classes they have attended', 'gather-grove-booking' ),
			'{years}'                    => __( 'Years since their first booking', 'gather-grove-booking' ),
			'{birthday_month}'           => __( 'Their birthday month', 'gather-grove-booking' ),
			'{review_url}'               => __( 'Where to leave a review', 'gather-grove-booking' ),
			// Account links.
			'{verify_url}'               => __( 'The email confirmation link', 'gather-grove-booking' ),
			'{setup_url}'                => __( 'The set-your-password link', 'gather-grove-booking' ),
			'{accept_url}'               => __( 'The accept-invitation link', 'gather-grove-booking' ),
			// Custom Labels (rule 124).
			'{class_label_singular}'            => __( 'Your word for a class', 'gather-grove-booking' ),
			'{class_label_plural}'              => __( 'Your word for classes', 'gather-grove-booking' ),
			'{class_label_singular_lower}'      => __( 'Your word for a class, lowercase', 'gather-grove-booking' ),
			'{class_label_plural_lower}'        => __( 'Your word for classes, lowercase', 'gather-grove-booking' ),
			'{class_label_with_article}'        => __( 'Your word for a class, with "a" or "an"', 'gather-grove-booking' ),
			'{instructor_label_singular}'       => __( 'Your word for an instructor', 'gather-grove-booking' ),
			'{instructor_label_plural}'         => __( 'Your word for instructors', 'gather-grove-booking' ),
			'{instructor_label_singular_lower}' => __( 'Your word for an instructor, lowercase', 'gather-grove-booking' ),
			'{instructor_label_plural_lower}'   => __( 'Your word for instructors, lowercase', 'gather-grove-booking' ),
			'{service_label_singular}'          => __( 'Your word for an appointment', 'gather-grove-booking' ),
			'{service_label_plural}'            => __( 'Your word for appointments', 'gather-grove-booking' ),
			'{service_label_singular_lower}'    => __( 'Your word for an appointment, lowercase', 'gather-grove-booking' ),
			'{service_label_plural_lower}'      => __( 'Your word for appointments, lowercase', 'gather-grove-booking' ),
			'{studio_label_singular}'           => __( 'Your word for the studio', 'gather-grove-booking' ),
			'{studio_label_plural}'             => __( 'Your word for studios', 'gather-grove-booking' ),
			'{studio_label_singular_lower}'     => __( 'Your word for the studio, lowercase', 'gather-grove-booking' ),
			'{studio_label_plural_lower}'       => __( 'Your word for studios, lowercase', 'gather-grove-booking' ),
			'{the_studio}'                      => __( '"the studio", in your words', 'gather-grove-booking' ),
			'{your_studio}'                     => __( '"your studio", in your words', 'gather-grove-booking' ),
			'{this_studio}'                     => __( '"this studio", in your words', 'gather-grove-booking' ),
			'{the_studio_possessive}'           => __( '"the studio\'s", in your words', 'gather-grove-booking' ),
		];
	}

	/**
	 * The tokens a template lists, each with its description, in the order
	 * the template lists them. Unknown tokens are kept with an empty
	 * description so nothing a studio relies on disappears from the chips.
	 *
	 * @return array<string, string>
	 */
	public static function for_template( string $tpl ): array {
		$templates = EmailSettings::get_template_keys();
		$list      = (string) ( $templates[ $tpl ]['placeholders'] ?? '' );
		$all       = self::all();
		$out       = [];
		foreach ( self::parse( $list ) as $token ) {
			$out[ $token ] = $all[ $token ] ?? '';
		}
		return $out;
	}

	/**
	 * The `{tokens}` in a comma-separated placeholder hint, de-duplicated.
	 *
	 * @return list<string>
	 */
	public static function parse( string $placeholders ): array {
		if ( ! preg_match_all( '/\{[a-z0-9_]+\}/', $placeholders, $m ) ) {
			return [];
		}
		return array_values( array_unique( $m[0] ) );
	}
}
