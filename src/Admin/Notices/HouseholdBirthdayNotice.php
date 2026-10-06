<?php
/**
 * Admin notice: household members with no birthday on file (1.240.0).
 *
 * WHY THIS EXISTS. Household payer billing (docs/household-payer-billing-spec.md
 * step 2) decides who can book and pay for a household member with their own
 * login by the birthday on file. Without one, the household payer cannot book
 * for them or start their membership, and nothing told anyone why. Rob's rule:
 * never hide or block something silently; say why, and what to do next.
 *
 * The count is `ClientService::household_members_needing_birthday()` — the
 * same rule the portal, the pickers and the Household tab badge use. The link
 * goes to Clients filtered to exactly those people.
 *
 * Dismissal is per user and remembers the count it was dismissed at: the
 * notice returns when the count goes up, never for the same people again.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin\Notices;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Services\ClientService;

final class HouseholdBirthdayNotice {

	public const DISMISS_META = 'gather_grove_birthday_notice_dismissed_count';
	private const QUERY_ARG   = 'gather_grove_dismiss_birthday_notice';
	private const NONCE       = 'gather_grove_dismiss_birthday_notice';
	public const CAPABILITY   = 'gg_manage_clients';

	public function init(): void {
		add_action( 'admin_notices', [ $this, 'maybe_render' ] );
		add_action( 'admin_init', [ $this, 'handle_dismiss' ] );
	}

	/** How many household members are affected right now. */
	public static function count(): int {
		return ClientService::count_household_members_needing_birthday();
	}

	/**
	 * Whether this user should see the notice for this many members: they
	 * manage clients, households are on, someone is affected, and the count
	 * is above what they dismissed. Lowers the remembered count when it has
	 * fallen, so a later rise shows the notice again.
	 */
	public static function should_show( int $user_id, int $count ): bool {
		if ( $user_id <= 0 || $count <= 0 || ! user_can( $user_id, self::CAPABILITY ) || ! ClientService::household_enabled() ) {
			return false;
		}

		$dismissed = (int) get_user_meta( $user_id, self::DISMISS_META, true );
		if ( $dismissed > $count ) {
			update_user_meta( $user_id, self::DISMISS_META, $count );
			$dismissed = $count;
		}

		return $count > $dismissed;
	}

	/** Records a dismissal at the current count. */
	public static function dismiss( int $user_id, int $count ): void {
		if ( $user_id > 0 ) {
			update_user_meta( $user_id, self::DISMISS_META, max( 0, $count ) );
		}
	}

	/** The Clients list, filtered to the members this notice is about. */
	public static function list_url(): string {
		return add_query_arg(
			[
				'page'          => 'gg-booking-clients',
				'client_filter' => 'missing_birthday',
			],
			admin_url( 'admin.php' )
		);
	}

	public function maybe_render(): void {
		$count = self::count();
		if ( ! self::should_show( get_current_user_id(), $count ) ) {
			return;
		}

		self::render( $count );
	}

	/** The markup, split out so a test can read it. */
	public static function render( int $count ): void {
		$dismiss_url = wp_nonce_url( add_query_arg( self::QUERY_ARG, '1' ), self::NONCE );
		?>
		<div class="notice notice-warning gg-booking-notice gg-booking-birthday-notice">
			<p>
				<?php
				echo esc_html(
					sprintf(
						/* translators: %d: number of household members. */
						_n(
							'%d household member has no birthday on file. Billing and booking for them may not work as expected.',
							'%d household members have no birthday on file. Billing and booking for them may not work as expected.',
							$count,
							'gather-grove-booking'
						),
						$count
					)
				);
				?>
			</p>
			<p>
				<?php esc_html_e( 'Their household payer can\'t book for them or start a membership for them until a birthday is added. Add one on each person\'s client page, or tick Billed separately on the Household tab if they pay for themselves.', 'gather-grove-booking' ); ?>
			</p>
			<p>
				<a class="button" href="<?php echo esc_url( self::list_url() ); ?>"><?php esc_html_e( 'See who', 'gather-grove-booking' ); ?></a>
				<a href="<?php echo esc_url( $dismiss_url ); ?>" style="margin-left:12px;font-size:12px;color:#6b7280;text-decoration:none;">
					<?php esc_html_e( 'Dismiss (it comes back if more people are affected)', 'gather-grove-booking' ); ?>
				</a>
			</p>
		</div>
		<?php
	}

	public function handle_dismiss(): void {
		if ( empty( $_GET[ self::QUERY_ARG ] ) ) {
			return;
		}

		check_admin_referer( self::NONCE );

		self::dismiss( get_current_user_id(), self::count() );

		wp_safe_redirect( remove_query_arg( [ self::QUERY_ARG, '_wpnonce' ] ) );
		exit;
	}
}
