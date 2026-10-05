<?php
/**
 * Funding-source resolver (Family Accounts Phase 2 — rule 126 / spec §4.2).
 *
 * Builds the studio-credit "balance" payment options surfaced on a booking or
 * appointment form, taking the household "who pays?" picker into account.
 *
 * For a self booking the only balance source is the viewer's own credit
 * (unchanged from Stage 2.C/2.D). For a household-member booking there are up
 * to two balance sources:
 *   - the MEMBER's own studio credit  (owner = 'member')
 *   - the PAYER's studio credit, spent on the member (owner = 'payer')
 *
 * The builder returns a flat list of option specs; the booking / appointment
 * JS renders each as a `<option value="balance" data-balance-client-id="…">`.
 * The `balance_client_id` is the debit target — the server re-validates it
 * against the booked client / actor before honouring it (never trusted from
 * the client; see BookingsController + AppointmentsController), so emitting it
 * here is presentation only.
 *
 * This is a pure presentation/resolution helper — it performs read-only
 * balance lookups and currency formatting; it never mutates anything.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Utilities\CurrencyHelper;
use GatherGrove\Booking\Utilities\LabelHelper;

final class FundingSourceService {

	/**
	 * Builds the balance payment-option specs for a booking/appointment form.
	 *
	 * @param float  $price            The per-booking charge (already scaled for the
	 *                                 seat count by the caller). <= 0 yields no options.
	 * @param int    $payer_client_id  The viewer/actor's gg_clients.id (0 for guests —
	 *                                 guests have no credit account and get no options).
	 * @param int    $member_client_id The booked household member's gg_clients.id, or 0
	 *                                 for a self booking. When equal to $payer_client_id
	 *                                 it is treated as self.
	 * @param bool   $overdraft        Whether the class/service allows "book now, pay
	 *                                 later" (balance offered even below price).
	 * @param string $currency         ISO currency code for formatting.
	 * @param string $member_name      Display name of the member (for the labels).
	 *
	 * @return array<int, array{value: string, balance_client_id: int, owner: string, label: string, can_use: bool}>
	 */
	public static function balance_options(
		float $price,
		int $payer_client_id,
		int $member_client_id,
		bool $overdraft,
		string $currency,
		string $member_name = ''
	): array {
		// Free bookings never debit balance — nothing to pay.
		if ( $price <= 0.00 ) {
			return [];
		}

		$is_member = $member_client_id > 0 && $member_client_id !== $payer_client_id;

		$options = [];

		if ( ! $is_member ) {
			// Self booking: the viewer's own credit (owner = self).
			if ( $payer_client_id > 0 ) {
				$split = self::build_split_option( $payer_client_id, $price, $currency, 'self', '' );
				if ( null !== $split ) {
					$options[] = $split;
				}
				$opt = self::build_option( $payer_client_id, $price, $overdraft, $currency, 'self', '' );
				if ( null !== $opt ) {
					$options[] = $opt;
				}
			}
			return $options;
		}

		// Member booking: offer the member's own credit first (the natural
		// default — a pack/credit assigned to that member), then the payer's
		// credit spent on the member (the genuinely-new cross-account path).
		$member_opt = self::build_option( $member_client_id, $price, $overdraft, $currency, 'member', $member_name );
		if ( null !== $member_opt ) {
			$options[] = $member_opt;
		}

		if ( $payer_client_id > 0 ) {
			$payer_split = self::build_split_option( $payer_client_id, $price, $currency, 'payer', $member_name );
			if ( null !== $payer_split ) {
				$options[] = $payer_split;
			}
			$payer_opt = self::build_option( $payer_client_id, $price, $overdraft, $currency, 'payer', $member_name );
			if ( null !== $payer_opt ) {
				$options[] = $payer_opt;
			}
		}

		return $options;
	}

	/**
	 * Builds the "credit + card" option for one credit account (1.182.0), or
	 * null unless the account holds SOME credit but less than the price and a
	 * gateway can charge the rest. Before this existed the option was only
	 * server-rendered, and the booking form's first rebuild of its payment
	 * select (loadAvailablePackages) wiped it — a client with $30 of credit on
	 * a $55 class saw no credit option at all.
	 *
	 * @return array{value: string, balance_client_id: int, owner: string, label: string, can_use: bool, card_due: float}|null
	 */
	private static function build_split_option(
		int $debit_client_id,
		float $price,
		string $currency,
		string $owner,
		string $member_name
	): ?array {
		if ( $debit_client_id <= 0 || null === \GatherGrove\Booking\Payments\PaymentManager::get_active() ) {
			return null;
		}

		$balance  = BalanceService::get_balance( $debit_client_id );
		$portions = \GatherGrove\Booking\Payments\BalanceCheckout::portions( $price, $balance );
		if ( 'split' !== $portions['mode'] ) {
			return null;
		}

		$balance_fmt = CurrencyHelper::format( $portions['balance'], $currency );
		$card_fmt    = CurrencyHelper::format( $portions['card'], $currency );

		if ( 'member' === $owner ) {
			$label = sprintf(
				/* translators: 1: member name, 2: credit applied, 3: amount charged to the card now */
				__( "Use %1\$s's %2\$s credit + card (%3\$s due now)", 'gather-grove-booking' ),
				$member_name,
				$balance_fmt,
				$card_fmt
			);
		} elseif ( 'payer' === $owner ) {
			$label = sprintf(
				/* translators: 1: credit applied, 2: amount charged to the card now, 3: member name */
				__( 'Use your %1$s credit + card (%2$s due now) for %3$s', 'gather-grove-booking' ),
				$balance_fmt,
				$card_fmt,
				$member_name
			);
		} else {
			$label = sprintf(
				/* translators: 1: credit applied, 2: amount charged to the card now */
				__( 'Use %1$s balance + card (%2$s due now)', 'gather-grove-booking' ),
				$balance_fmt,
				$card_fmt
			);
		}

		return [
			'value'             => 'balance_and_card',
			'balance_client_id' => $debit_client_id,
			'owner'             => $owner,
			'label'             => $label,
			'can_use'           => true,
			'covers'            => true,
			'card_due'          => (float) $portions['card'],
			// The credit itself (1.223.0) — the booking JS re-splits after a code.
			'balance'           => round( (float) $balance, 2 ),
		];
	}

	/**
	 * Builds a single balance option spec for one credit account, or null when
	 * the account can't fund this booking (insufficient balance + no overdraft).
	 *
	 * @param int    $debit_client_id The gg_clients.id whose balance is debited.
	 * @param float  $price           The charge.
	 * @param bool   $overdraft       Whether overdraft (book-now-pay-later) is allowed.
	 * @param string $currency        ISO currency code.
	 * @param string $owner           'self' | 'member' | 'payer'.
	 * @param string $member_name     Member display name (used for member/payer labels).
	 *
	 * @return array{value: string, balance_client_id: int, owner: string, label: string, can_use: bool}|null
	 */
	private static function build_option(
		int $debit_client_id,
		float $price,
		bool $overdraft,
		string $currency,
		string $owner,
		string $member_name
	): ?array {
		if ( $debit_client_id <= 0 ) {
			return null;
		}

		$balance       = BalanceService::get_balance( $debit_client_id );
		$has_full      = $balance > 0.00 && $balance >= $price;
		$can_use       = $has_full || $overdraft;

		if ( ! $can_use ) {
			return null;
		}

		$balance_fmt   = CurrencyHelper::format( $balance, $currency );
		$shortfall     = max( 0.00, $price - $balance );
		$shortfall_fmt = CurrencyHelper::format( $shortfall, $currency );

		$label = self::build_label( $owner, $member_name, $has_full, $balance > 0.00, $balance_fmt, $shortfall_fmt );

		return [
			'value'             => 'balance',
			'balance_client_id' => $debit_client_id,
			'owner'             => $owner,
			'label'             => $label,
			'can_use'           => $can_use,
			// Covers the whole price from real credit — the only balance option
			// the form may pick by default (never "book now, pay later").
			'covers'            => $has_full,
			// The credit itself (1.223.0) — the booking JS shows how it pays a
			// discounted total, or what is still owed (book now, pay later).
			'balance'           => round( $balance, 2 ),
		];
	}

	/**
	 * Composes the human label for a balance option, varying by owner +
	 * coverage state (full / partial / book-now-pay-later) — mirrors the
	 * phrasing BookingFormWidget::render_payment_options uses for self.
	 */
	private static function build_label(
		string $owner,
		string $member_name,
		bool $has_full,
		bool $has_some,
		string $balance_fmt,
		string $shortfall_fmt
	): string {
		if ( 'member' === $owner ) {
			if ( $has_full ) {
				return sprintf(
					/* translators: 1: member name, 2: formatted balance */
					__( "%1\$s's balance (%2\$s available)", 'gather-grove-booking' ),
					$member_name,
					$balance_fmt
				);
			}
			if ( $has_some ) {
				return sprintf(
					/* translators: 1: member name, 2: balance available, 3: amount due after booking */
					__( "%1\$s's balance (%2\$s available — %3\$s due after booking)", 'gather-grove-booking' ),
					$member_name,
					$balance_fmt,
					$shortfall_fmt
				);
			}
			return sprintf(
				/* translators: 1: member name, 2: amount due after booking */
				__( "%1\$s — book now, pay later (%2\$s due)", 'gather-grove-booking' ),
				$member_name,
				$shortfall_fmt
			);
		}

		// A studio that is a name ("Alana") can't qualify "credit" the way a
		// noun does ("Your Alana credit"), so a name gets its own wording.
		$studio_is_name = LabelHelper::studio_is_name();

		if ( 'payer' === $owner ) {
			if ( $has_full ) {
				return sprintf(
					$studio_is_name
						? /* translators: 1: balance available, 2: member name, 3: the studio's name (e.g. "Alana") */ __( 'Your credit with %3$s (%1$s available — use on %2$s)', 'gather-grove-booking' )
						: /* translators: 1: balance available, 2: member name, 3: the studio's word for itself, mid-sentence (e.g. "studio") */ __( 'Your %3$s credit (%1$s available — use on %2$s)', 'gather-grove-booking' ),
					$balance_fmt,
					$member_name,
					LabelHelper::studio_in_sentence()
				);
			}
			if ( $has_some ) {
				return sprintf(
					$studio_is_name
						? /* translators: 1: balance available, 2: member name, 3: amount due after booking, 4: the studio's name (e.g. "Alana") */ __( 'Your credit with %4$s (%1$s available — use on %2$s, %3$s due after)', 'gather-grove-booking' )
						: /* translators: 1: balance available, 2: member name, 3: amount due after booking, 4: the studio's word for itself, mid-sentence (e.g. "studio") */ __( 'Your %4$s credit (%1$s available — use on %2$s, %3$s due after)', 'gather-grove-booking' ),
					$balance_fmt,
					$member_name,
					$shortfall_fmt,
					LabelHelper::studio_in_sentence()
				);
			}
			return sprintf(
				/* translators: 1: member name, 2: amount due after booking */
				__( 'Book now, pay later — use your credit on %1$s (%2$s due)', 'gather-grove-booking' ),
				$member_name,
				$shortfall_fmt
			);
		}

		// owner = 'self' — the viewer's own balance.
		if ( $has_full ) {
			return $studio_is_name
				? sprintf(
					/* translators: 1: formatted balance amount, 2: the studio's name (e.g. "Alana") */
					__( 'Credit balance with %2$s (%1$s available)', 'gather-grove-booking' ),
					$balance_fmt,
					LabelHelper::studio_singular()
				)
				: sprintf(
					/* translators: 1: formatted balance amount, 2: the studio's word for itself (e.g. "Studio") */
					__( '%2$s credit balance (%1$s available)', 'gather-grove-booking' ),
					$balance_fmt,
					LabelHelper::studio_singular()
				);
		}
		if ( $has_some ) {
			return $studio_is_name
				? sprintf(
					/* translators: 1: balance available, 2: amount due after booking, 3: the studio's name (e.g. "Alana") */
					__( 'Credit balance with %3$s (%1$s available — %2$s due after booking)', 'gather-grove-booking' ),
					$balance_fmt,
					$shortfall_fmt,
					LabelHelper::studio_singular()
				)
				: sprintf(
					/* translators: 1: balance available, 2: amount due after booking, 3: the studio's word for itself (e.g. "Studio") */
					__( '%3$s credit balance (%1$s available — %2$s due after booking)', 'gather-grove-booking' ),
					$balance_fmt,
					$shortfall_fmt,
					LabelHelper::studio_singular()
				);
		}
		return sprintf(
			/* translators: %s: amount that will be owed after booking */
			__( 'Book now, pay later (%s due)', 'gather-grove-booking' ),
			$shortfall_fmt
		);
	}
}
