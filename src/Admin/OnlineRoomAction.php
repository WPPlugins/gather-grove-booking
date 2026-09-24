<?php
/**
 * "Use this room for upcoming sessions" — the explicit admin step that moves
 * EXISTING upcoming sessions onto a facilitator's regular meeting room (or a
 * class's online-link setting).
 *
 * New sessions pick the link up on their own. Existing ones are only changed
 * from here, because people who already booked may hold the old link: the
 * editor shows how many upcoming sessions would change (and how many carry a
 * Zoom meeting that will be deleted), and nothing moves until the admin
 * clicks. The work is {@see OnlineRoomService::apply()}.
 *
 * @package GatherGrove\Booking\Admin
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Plugin;
use GatherGrove\Booking\Services\OnlineRoom\OnlineLinkResolver;
use GatherGrove\Booking\Services\OnlineRoom\OnlineRoomService;
use GatherGrove\Booking\Utilities\LabelHelper;
use WP_Post;

final class OnlineRoomAction {

	public const ACTION = 'gather_grove_apply_online_room';

	private const NONCE_ACTION = 'gather_grove_apply_online_room_';

	/** Post type each scope acts on. */
	private const POST_TYPES = [
		OnlineRoomService::SCOPE_INSTRUCTOR => 'ggrove_instructor',
		OnlineRoomService::SCOPE_CLASS      => 'ggrove_class',
	];

	/**
	 * Registers the admin-post handler and the result notice.
	 */
	public function init(): void {
		add_action( 'admin_post_' . self::ACTION, [ $this, 'handle' ] );
		add_action( 'admin_notices', [ $this, 'render_result_notice' ] );
	}

	/**
	 * The prompt under the link field: how many upcoming sessions would
	 * change, plus the button. Prints nothing when none would.
	 *
	 * @param string  $scope OnlineRoomService::SCOPE_*.
	 * @param WP_Post $post  The facilitator or class being edited.
	 */
	public static function render_prompt( string $scope, WP_Post $post ): void {
		if ( 'auto-draft' === $post->post_status || ! current_user_can( 'gg_manage_sessions' ) ) {
			return;
		}

		$summary = self::service()->summary( $scope, (int) $post->ID );
		$count   = $summary['count'];

		if ( $count <= 0 ) {
			return;
		}

		$url = wp_nonce_url(
			add_query_arg(
				[
					'action' => self::ACTION,
					'scope'  => $scope,
					'id'     => (int) $post->ID,
				],
				admin_url( 'admin-post.php' )
			),
			self::NONCE_ACTION . $scope . '_' . (int) $post->ID
		);

		if ( OnlineRoomService::SCOPE_INSTRUCTOR === $scope ) {
			$has_room = '' !== OnlineLinkResolver::instructor_room( (int) $post->ID );
			$message  = $has_room
				? sprintf(
					/* translators: 1: number of sessions, 2: the studio's word for an instructor, lowercase. */
					_n(
						'%1$d upcoming online session taught by this %2$s isn’t using this room yet.',
						'%1$d upcoming online sessions taught by this %2$s aren’t using this room yet.',
						$count,
						'gather-grove-booking'
					),
					$count,
					mb_strtolower( LabelHelper::instructor_singular_for( (int) $post->ID ) )
				)
				: sprintf(
					/* translators: %d: number of sessions. */
					_n(
						'%d upcoming online session still uses the room link that was removed.',
						'%d upcoming online sessions still use the room link that was removed.',
						$count,
						'gather-grove-booking'
					),
					$count
				);
			$button = $has_room
				/* translators: %d: number of sessions. */
				? sprintf( __( 'Use this room for upcoming sessions (%d)', 'gather-grove-booking' ), $count )
				/* translators: %d: number of sessions. */
				: sprintf( __( 'Update upcoming sessions (%d)', 'gather-grove-booking' ), $count );
		} else {
			$message = sprintf(
				/* translators: 1: number of sessions, 2: the studio's word for a class, lowercase. */
				_n(
					'%1$d upcoming session of this %2$s doesn’t use the online link chosen above yet.',
					'%1$d upcoming sessions of this %2$s don’t use the online link chosen above yet.',
					$count,
					'gather-grove-booking'
				),
				$count,
				mb_strtolower( LabelHelper::class_singular_for( (int) $post->ID ) )
			);
			/* translators: %d: number of sessions. */
			$button = sprintf( __( 'Update upcoming sessions (%d)', 'gather-grove-booking' ), $count );
		}

		$meetings_note = $summary['meetings'] > 0
			? sprintf(
				/* translators: %d: number of Zoom meetings. */
				_n(
					'%d of them has its own Zoom meeting, which will be deleted from Zoom so nobody waits in the old one.',
					'%d of them have their own Zoom meeting, which will be deleted from Zoom so nobody waits in the old one.',
					$summary['meetings'],
					'gather-grove-booking'
				),
				$summary['meetings']
			)
			: '';

		$confirm = __( 'Change the online link on these upcoming sessions? People already booked get the new link in their reminder email and on their account page; a link in an earlier confirmation email will no longer be the right one.', 'gather-grove-booking' );
		?>
		<div class="notice notice-info inline gg-booking-notice gg-booking-online-room-prompt">
			<p>
				<?php echo esc_html( $message ); ?>
				<?php if ( '' !== $meetings_note ) : ?>
					<?php echo esc_html( $meetings_note ); ?>
				<?php endif; ?>
			</p>
			<p>
				<a class="button button-secondary" href="<?php echo esc_url( $url ); ?>"
					onclick="return window.confirm( <?php echo esc_attr( (string) wp_json_encode( $confirm ) ); ?> );">
					<?php echo esc_html( $button ); ?>
				</a>
			</p>
			<p class="description">
				<?php esc_html_e( 'Only sessions that haven’t started are changed. Save your edits first — the button uses what is saved.', 'gather-grove-booking' ); ?>
			</p>
		</div>
		<?php
	}

	/**
	 * admin-post handler: verify → authorize → apply → back to the editor.
	 */
	public function handle(): void {
		$scope = isset( $_GET['scope'] ) ? sanitize_key( wp_unslash( $_GET['scope'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified just below.
		$id    = isset( $_GET['id'] ) ? absint( wp_unslash( $_GET['id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified just below.

		if ( ! isset( self::POST_TYPES[ $scope ] ) || $id <= 0 ) {
			wp_die( esc_html__( 'Invalid request.', 'gather-grove-booking' ), '', [ 'response' => 400 ] );
		}

		check_admin_referer( self::NONCE_ACTION . $scope . '_' . $id );

		$post = get_post( $id );

		if ( ! $post instanceof WP_Post || self::POST_TYPES[ $scope ] !== $post->post_type ) {
			wp_die( esc_html__( 'Invalid request.', 'gather-grove-booking' ), '', [ 'response' => 404 ] );
		}

		if ( ! current_user_can( 'gg_manage_sessions' ) || ! current_user_can( 'edit_post', $id ) ) {
			wp_die( esc_html__( 'Permission denied.', 'gather-grove-booking' ), '', [ 'response' => 403 ] );
		}

		$result = self::service()->apply( $scope, $id );

		$back = add_query_arg(
			[
				'gg_online_room'   => 1,
				'gg_room_updated'  => $result['updated'],
				'gg_room_deleted'  => $result['meetings_deleted'],
				'gg_room_failed'   => $result['failed'],
			],
			(string) get_edit_post_link( $id, 'raw' )
		);

		wp_safe_redirect( $back );
		exit;
	}

	/**
	 * Result notice on the editor after a run.
	 */
	public function render_result_notice(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only display of our own redirect's counts.
		if ( empty( $_GET['gg_online_room'] ) ) {
			return;
		}

		$updated = absint( $_GET['gg_room_updated'] ?? 0 );
		$deleted = absint( $_GET['gg_room_deleted'] ?? 0 );
		$failed  = absint( $_GET['gg_room_failed'] ?? 0 );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$parts   = [];
		$parts[] = sprintf(
			/* translators: %d: number of sessions. */
			_n( '%d upcoming session now uses the new online link.', '%d upcoming sessions now use the new online link.', $updated, 'gather-grove-booking' ),
			$updated
		);
		if ( $deleted > 0 ) {
			$parts[] = sprintf(
				/* translators: %d: number of Zoom meetings. */
				_n( '%d old Zoom meeting was deleted.', '%d old Zoom meetings were deleted.', $deleted, 'gather-grove-booking' ),
				$deleted
			);
		}
		if ( $failed > 0 ) {
			$parts[] = sprintf(
				/* translators: %d: number of sessions. */
				_n(
					'%d session was left as it was because Zoom didn’t confirm deleting its old meeting — try again in a minute.',
					'%d sessions were left as they were because Zoom didn’t confirm deleting their old meetings — try again in a minute.',
					$failed,
					'gather-grove-booking'
				),
				$failed
			);
		}

		printf(
			'<div class="notice %1$s is-dismissible"><p>%2$s</p></div>',
			esc_attr( $failed > 0 ? 'notice-warning' : 'notice-success' ),
			esc_html( implode( ' ', $parts ) )
		);
	}

	private static function service(): OnlineRoomService {
		return Plugin::instance()->get( OnlineRoomService::class );
	}
}
