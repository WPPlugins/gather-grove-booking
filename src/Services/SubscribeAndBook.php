<?php
/**
 * Subscribe-and-book — which memberships may be started from inside the
 * booking form, and why the rest may not.
 *
 * A membership is a recurring Stripe subscription (rule 41), so it has never
 * been sold through purchase-and-book's one-time PaymentIntent. The booking
 * form instead pointed at the Memberships page with a signpost. This resolver
 * decides, per viewer and per membership, whether the SAME subscription rail
 * `/memberships/subscribe` runs (PackageService::purchase_membership) can be
 * completed in one step from the form — and both the REST endpoint and the
 * widget ask it, so what the form OFFERS and what the server ACCEPTS never
 * drift.
 *
 * Deliberately narrow (v1). Offered only when every one of these holds:
 *   - the viewer is logged in (a subscription binds to an account);
 *   - the package is a membership with a price above zero;
 *   - its default collection method charges a card now — an invoiced
 *     membership settles days later and has no seat to give today;
 *   - it is not a sliding-scale band (the buyer picks an amount on the
 *     Memberships page; the form has no band control);
 *   - an application gate, if set, is already approved for this viewer;
 *   - an approval gate, if set, is already approved for THIS viewer (the
 *     household "who is this for?" selector is a Memberships-page concern —
 *     a dependent's approval keeps routing through the signpost);
 *   - and, checked last, a payment gateway is configured at all — with none
 *     there is no card to charge, so neither the form nor the endpoint can
 *     finish.
 * Everything else keeps the signpost.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

use GatherGrove\Booking\Payments\PaymentManager;

defined( 'ABSPATH' ) || exit;

final class SubscribeAndBook {

	public const REASON_LOGIN_REQUIRED       = 'login_required';
	public const REASON_NOT_MEMBERSHIP       = 'not_membership';
	public const REASON_FREE                 = 'free';
	public const REASON_INVOICE_ONLY         = 'invoice_only';
	public const REASON_NO_GATEWAY           = 'no_gateway';
	public const REASON_SLIDING_SCALE        = 'sliding_scale';
	public const REASON_APPLICATION_REQUIRED = 'application_required';
	public const REASON_APPROVAL_REQUIRED    = 'approval_required';

	/**
	 * Whether a membership can be started from the booking form by this viewer.
	 *
	 * Ownership and class targeting are NOT decided here — the caller already
	 * holds the `get_available_packages_for_class()` row that answers both.
	 *
	 * @param int $package_id ggrove_package post id.
	 * @param int $client_id  Viewer's gg_clients.id (0 for guests).
	 * @param int $user_id    Viewer's WP user id (0 for guests).
	 *
	 * @return array{
	 *   offered: bool,
	 *   reason: string,
	 *   cadence: string,
	 *   collection_method: string,
	 *   request_id: int,
	 *   agreed_amount: ?float,
	 *   agreed_days: int[]
	 * } `reason` is '' when offered, else one of the REASON_* constants.
	 */
	public static function verdict( int $package_id, int $client_id, int $user_id ): array {
		$billing = BillingOptions::resolve( $package_id );
		$out     = [
			'offered'           => false,
			'reason'            => '',
			'cadence'           => $billing['cadence'],
			'collection_method' => $billing['collection_method'],
			'request_id'        => 0,
			'agreed_amount'     => null,
			'agreed_days'       => [],
		];

		if ( $package_id <= 0 || 'membership' !== (string) get_post_meta( $package_id, 'gg_package_type', true ) ) {
			$out['reason'] = self::REASON_NOT_MEMBERSHIP;
			return $out;
		}

		if ( $client_id <= 0 || $user_id <= 0 ) {
			$out['reason'] = self::REASON_LOGIN_REQUIRED;
			return $out;
		}

		// A card charged now is the only rail the form can finish in one step.
		if ( ! BillingOptions::requires_payment_method( $billing['collection_method'] ) ) {
			$out['reason'] = self::REASON_INVOICE_ONLY;
			return $out;
		}

		// The form renders no band control; selling a band at its suggested
		// amount without the buyer choosing would be the modal's 1.145.0 bug
		// in a new coat.
		if ( SlidingScale::is_enabled( $package_id ) ) {
			$out['reason'] = self::REASON_SLIDING_SCALE;
			return $out;
		}

		if ( (float) get_post_meta( $package_id, 'gg_package_price', true ) <= 0.0 ) {
			$out['reason'] = self::REASON_FREE;
			return $out;
		}

		// Two-tier rule (rule 152): an application form supersedes the
		// note+phone request gate. Approved → the Forms verdict is null.
		if ( ApplicationGateService::is_gated( ApplicationGateService::TYPE_PACKAGE, $package_id ) ) {
			$verdict = ApplicationGateService::eligibility_verdict(
				ApplicationGateService::TYPE_PACKAGE,
				$package_id,
				ApplicationGateService::identity_for_client( $client_id )
			);
			if ( null !== $verdict ) {
				$out['reason'] = self::REASON_APPLICATION_REQUIRED;
				return $out;
			}
		} elseif ( MembershipRequestService::requires_approval( $package_id ) ) {
			// Self only: the viewer must hold the approval for THEMSELVES.
			// resolve_subject() is the authorisation seam — it refuses any
			// client outside the household's own approved set, so naming the
			// viewer's own id is exactly "am I approved?".
			$subjects = MembershipRequestService::purchasable_subjects( $user_id, $package_id );
			$subject  = MembershipRequestService::resolve_subject( $subjects, $client_id );
			if ( null === $subject || (int) $subject['client_id'] !== $client_id ) {
				$out['reason'] = self::REASON_APPROVAL_REQUIRED;
				return $out;
			}
			$out['request_id']    = (int) $subject['request_id'];
			$out['agreed_amount'] = $subject['agreed_amount'];
			$out['agreed_days']   = $subject['agreed_days'];
		}

		// Checked last, and deliberately so: every reason above describes the
		// PACKAGE ("it's a sliding-scale band", "it's invoiced", "it needs
		// approval") and stays true whatever the site's payment setup. This one
		// describes the SITE. A studio that has published memberships but not
		// yet connected Stripe would otherwise be offered a "Subscribe" option
		// that cannot complete — the widget never mounts a card Element, so the
		// request reaches the endpoint with no payment method and dies on a
		// validation error the buyer can do nothing about. Checked in the
		// resolver rather than the widget so what the form offers and what the
		// endpoint accepts keep agreeing, which is this class's whole job.
		if ( null === PaymentManager::get_active() ) {
			$out['reason'] = self::REASON_NO_GATEWAY;
			return $out;
		}

		$out['offered'] = true;
		return $out;
	}

	/**
	 * Convenience boolean over {@see verdict()}.
	 */
	public static function is_offered( int $package_id, int $client_id, int $user_id ): bool {
		return self::verdict( $package_id, $client_id, $user_id )['offered'];
	}

	/**
	 * The "/month" style suffix for the membership's default cadence — the one
	 * the form charges, since it offers no cadence choice.
	 */
	public static function billing_suffix( int $package_id ): string {
		return BillingOptions::cadence_suffix( BillingOptions::resolve( $package_id )['cadence'] );
	}
}
