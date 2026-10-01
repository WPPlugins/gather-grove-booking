<?php
/**
 * Sessions → Closures & Bulk Cancels (1.202.0, rule 173; renamed 1.211.0):
 * close the whole studio, or cancel a batch of classes — some locations,
 * rooms, classes or instructors — in one go.
 *
 * The wizard, in the order staff decide things:
 *
 *   1–3  Describe / When / What  — one form (`view=edit`): title, the reason
 *        clients read, an internal note; all day or hours, first and last
 *        day; the whole studio or some locations / rooms / classes /
 *        instructors, and whether appointments close too.
 *   4–5  Preview + refunds       — `view=preview`: every session it would
 *        cancel, day by day, each tickable (edge-overlap sessions flagged);
 *        what is left out (already over / in progress); counts and money by
 *        where it goes; card → card or card → studio credit. Confirm.
 *   6    Progress                — `view=closure` while running: polls
 *        `wp_ajax_gather_grove_closure_progress`.
 *   7    Result                  — `view=closure`: the run's figures, every
 *        session it cancelled, failed rows with Retry, Change dates and End.
 *
 * Change dates (1.211.0): `view=change` (the new dates) → `view=change_preview`
 * (what comes back, what stays cancelled, what is newly cancelled) →
 * ClosureService::apply_change(). End (`handle_lift`) can bring the classes
 * back too. Money never moves back: a reopened class is empty, and its old
 * bookings are told to book again (course dates are restored).
 *
 * "Snow day" (today / tomorrow) skips 1–3: an all-day, whole-studio draft for
 * that date, straight to the preview.
 *
 * Creating, running, retrying and lifting need `gg_manage_closures` (Studio
 * Director, gg_admin, administrator — never plain gg_manager). The list and
 * a closure's result are readable on `gg_manage_sessions`.
 *
 * @package GatherGrove\Booking\Admin\Pages
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin\Pages;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Ui;
use GatherGrove\Booking\Capabilities;
use GatherGrove\Booking\Models\Closure;
use GatherGrove\Booking\Notifications\ClosureSummaryEmail;
use GatherGrove\Booking\Services\ClosureService;
use GatherGrove\Booking\Services\ClosureWindow;
use GatherGrove\Booking\Services\SessionCancelNotifier;
use GatherGrove\Booking\Utilities\CurrencyHelper;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\LabelHelper;

final class ClosuresPage {

	public const SLUG = 'gg-booking-closures';

	/** Viewing the list and a closure's result. */
	public const CAP_VIEW = 'gg_manage_sessions';

	/** Creating, running, retrying, changing, ending. */
	public const CAP_ACT = Capabilities::MANAGE_CLOSURES;

	private const NONCE_SAVE    = 'gather_grove_closure_save';
	private const NONCE_CONFIRM = 'gather_grove_closure_confirm';
	private const NONCE_SNOW    = 'gather_grove_closure_snow_day';
	private const NONCE_ACT     = 'gather_grove_closure_act';
	private const NONCE_CHANGE  = 'gather_grove_closure_change';
	public const NONCE_PROGRESS = 'gather_grove_closure_progress';

	/** Registers the form handlers and the progress endpoint. */
	public function register_hooks(): void {
		add_action( 'admin_post_gather_grove_closure_save', [ $this, 'handle_save' ] );
		add_action( 'admin_post_gather_grove_closure_confirm', [ $this, 'handle_confirm' ] );
		add_action( 'admin_post_gather_grove_closure_snow_day', [ $this, 'handle_snow_day' ] );
		add_action( 'admin_post_gather_grove_closure_retry', [ $this, 'handle_retry' ] );
		add_action( 'admin_post_gather_grove_closure_lift', [ $this, 'handle_lift' ] );
		add_action( 'admin_post_gather_grove_closure_change', [ $this, 'handle_change' ] );
		add_action( 'admin_post_gather_grove_closure_change_apply', [ $this, 'handle_change_apply' ] );
		add_action( 'wp_ajax_gather_grove_closure_progress', [ $this, 'ajax_progress' ] );
	}

	/** @param array<string, int|string> $args */
	public static function url( array $args = [] ): string {
		return add_query_arg( array_merge( [ 'page' => self::SLUG ], $args ), admin_url( 'admin.php' ) );
	}

	/** The snow-day link for 'today' | 'tomorrow' (nonce'd GET). */
	public static function snow_day_url( string $day ): string {
		return wp_nonce_url(
			add_query_arg( [ 'action' => 'gather_grove_closure_snow_day', 'day' => $day ], admin_url( 'admin-post.php' ) ),
			self::NONCE_SNOW
		);
	}

	/**
	 * Header actions for the Sessions and Closures screens: "Bulk cancel
	 * classes" and the two snow-day shortcuts (those close the whole studio).
	 * '' for someone who cannot run one.
	 */
	public static function header_actions_html(): string {
		if ( ! current_user_can( self::CAP_ACT ) ) {
			return '';
		}
		return Ui::page_action( self::bulk_cancel_label(), self::url( [ 'view' => 'edit' ] ) )
			. ' ' . Ui::page_action( __( 'Snow day: close today', 'gather-grove-booking' ), self::snow_day_url( 'today' ) )
			. ' ' . Ui::page_action( __( 'Close tomorrow', 'gather-grove-booking' ), self::snow_day_url( 'tomorrow' ) );
	}

	/** "Bulk cancel classes", in the studio's word for classes. */
	private static function bulk_cancel_label(): string {
		/* translators: %s: the studio's word for classes, lower case */
		return sprintf( __( 'Bulk cancel %s', 'gather-grove-booking' ), mb_strtolower( LabelHelper::class_plural() ) );
	}

	/** The refusal for someone without gg_manage_closures. */
	private static function deny(): void {
		wp_die( esc_html__( 'Only a Studio Director or an admin can close the studio or bulk cancel.', 'gather-grove-booking' ) );
	}

	// ── Router ───────────────────────────────────────────────────────────────

	public function render(): void {
		if ( ! current_user_can( self::CAP_VIEW ) && ! current_user_can( self::CAP_ACT ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'gather-grove-booking' ) );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only routing.
		$view = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : '';
		$id   = isset( $_GET['id'] ) ? absint( wp_unslash( $_GET['id'] ) ) : 0;
		// phpcs:enable

		$closure = $id > 0 ? Closure::find( $id ) : null;

		switch ( $view ) {
			case 'edit':
				if ( ! current_user_can( self::CAP_ACT ) ) {
					self::deny();
				}
				$this->render_form( $closure );
				return;
			case 'preview':
				if ( null === $closure ) {
					break;
				}
				if ( ! current_user_can( self::CAP_ACT ) ) {
					self::deny();
				}
				$this->render_preview( $closure );
				return;
			case 'closure':
				if ( null === $closure ) {
					break;
				}
				$this->render_closure( $closure );
				return;
			case 'change':
			case 'change_preview':
				if ( null === $closure ) {
					break;
				}
				if ( ! current_user_can( self::CAP_ACT ) ) {
					self::deny();
				}
				if ( 'change' === $view ) {
					$this->render_change_form( $closure );
				} else {
					$this->render_change_preview( $closure );
				}
				return;
		}

		$this->render_list();
	}

	// ── List ─────────────────────────────────────────────────────────────────

	private function render_list(): void {
		$total    = Closure::count();
		$closures = Closure::list( 100 );

		Ui::page_open(
			__( 'Closures & Bulk Cancels', 'gather-grove-booking' ),
			self::header_actions_html(),
			$total,
			__( 'Close the whole studio for a snow day or a holiday, or cancel a batch of classes at once — some locations, rooms, classes or instructors. Everyone is refunded the way they paid, and each person gets one email. To cancel a single class, use its session on the Sessions screen.', 'gather-grove-booking' )
		);
		$this->render_notice();

		if ( [] === $closures ) {
			Ui::empty_state(
				__( 'No closures or bulk cancels yet.', 'gather-grove-booking' ),
				current_user_can( self::CAP_ACT )
					? __( 'When the studio has to close — snow, a holiday, a burst pipe — or a run of classes has to go, start here. You will see exactly what would be cancelled before anything happens.', 'gather-grove-booking' )
					: __( 'A Studio Director or an admin can close the studio or bulk cancel from here.', 'gather-grove-booking' ),
				self::header_actions_html(),
				'❄'
			);
			Ui::page_close();
			return;
		}

		Ui::card_open( '', '', '', 'gg-booking-card--table' );
		Ui::table_open( [
			__( 'Closure', 'gather-grove-booking' ),
			__( 'When', 'gather-grove-booking' ),
			__( 'What', 'gather-grove-booking' ),
			[ 'label' => __( 'Status', 'gather-grove-booking' ), 'class' => 'column-status' ],
			__( 'Sessions', 'gather-grove-booking' ),
			__( 'Bookings', 'gather-grove-booking' ),
		] );

		foreach ( $closures as $closure ) {
			$view_url = in_array( $closure->status, [ Closure::STATUS_DRAFT, Closure::STATUS_PREVIEWED ], true ) && current_user_can( self::CAP_ACT )
				? self::url( [ 'view' => 'preview', 'id' => $closure->id ] )
				: self::url( [ 'view' => 'closure', 'id' => $closure->id ] );

			echo '<tr><td class="gg-booking-table__primary">';
			printf( '<a href="%s"><strong>%s</strong></a>', esc_url( $view_url ), esc_html( '' !== $closure->title ? $closure->title : __( '(untitled)', 'gather-grove-booking' ) ) );
			echo '</td><td>' . esc_html( ClosureWindow::label( (string) $closure->start_local, (string) $closure->end_local, (bool) $closure->all_day ) ) . '</td>';
			echo '<td>' . esc_html( $this->scope_label( $closure ) ) . '</td><td>';
			Ui::badge( $this->status_label( (string) $closure->status ), $this->status_variant( (string) $closure->status ) );
			echo '</td><td>' . esc_html( (string) (int) ( $closure->counts['sessions'] ?? ( $closure->counts['preview']['counts']['sessions'] ?? 0 ) ) ) . '</td>';
			echo '<td>' . esc_html( (string) (int) ( $closure->counts['bookings'] ?? ( $closure->counts['preview']['counts']['bookings'] ?? 0 ) ) ) . '</td></tr>';
		}

		Ui::table_close();
		Ui::card_close();
		Ui::page_close();
	}

	// ── Steps 1–3: the form ──────────────────────────────────────────────────

	private function render_form( ?object $closure ): void {
		if ( null !== $closure && ! in_array( $closure->status, [ Closure::STATUS_DRAFT, Closure::STATUS_PREVIEWED ], true ) ) {
			$this->render_closure( $closure ); // Confirmed: not editable any more.
			return;
		}

		$saved = get_transient( 'gather_grove_closure_form_' . get_current_user_id() );
		delete_transient( 'gather_grove_closure_form_' . get_current_user_id() );
		$form = is_array( $saved ) ? $saved : $this->form_values( $closure );

		$timezone = DateTimeHelper::get_site_timezone();

		Ui::page_open(
			null === $closure ? self::bulk_cancel_label() : __( 'Edit details', 'gather-grove-booking' ),
			'',
			null,
			__( 'Nothing is cancelled until you confirm on the next screen, where you will see every class it would take out.', 'gather-grove-booking' ),
			'gg-booking-closures'
		);
		$this->render_steps( 1 );
		$this->render_notice();

		printf( '<form method="post" action="%s" class="gg-closure-form">', esc_url( admin_url( 'admin-post.php' ) ) );
		echo '<input type="hidden" name="action" value="gather_grove_closure_save">';
		wp_nonce_field( self::NONCE_SAVE );
		if ( null !== $closure ) {
			printf( '<input type="hidden" name="id" value="%d">', (int) $closure->id );
		}

		// 1. Describe.
		Ui::card_open( __( '1. Describe', 'gather-grove-booking' ), __( 'Clients read the title and the reason in their email and on their account page.', 'gather-grove-booking' ) );
		echo '<table class="form-table" role="presentation"><tbody>';
		printf(
			'<tr><th scope="row"><label for="gg-closure-title">%s</label></th><td><input type="text" class="regular-text" id="gg-closure-title" name="title" value="%s" required maxlength="200" placeholder="%s"></td></tr>',
			esc_html__( 'Title', 'gather-grove-booking' ),
			esc_attr( (string) $form['title'] ),
			esc_attr__( 'Snow day', 'gather-grove-booking' )
		);
		printf(
			'<tr><th scope="row"><label for="gg-closure-reason">%s</label></th><td><textarea class="large-text" rows="3" id="gg-closure-reason" name="reason" placeholder="%s">%s</textarea><p class="description">%s</p></td></tr>',
			esc_html__( 'Reason for clients', 'gather-grove-booking' ),
			esc_attr__( 'The roads are closed, so we are too. Stay safe and warm!', 'gather-grove-booking' ),
			esc_textarea( (string) $form['reason'] ),
			esc_html__( 'Shown in every email and on the portal banner.', 'gather-grove-booking' )
		);
		printf(
			'<tr><th scope="row"><label for="gg-closure-note">%s</label></th><td><textarea class="large-text" rows="2" id="gg-closure-note" name="internal_note">%s</textarea><p class="description">%s</p></td></tr>',
			esc_html__( 'Internal note', 'gather-grove-booking' ),
			esc_textarea( (string) $form['internal_note'] ),
			esc_html__( 'Staff only.', 'gather-grove-booking' )
		);
		echo '</tbody></table>';
		Ui::card_close();

		// 2. When.
		Ui::card_open(
			__( '2. When', 'gather-grove-booking' ),
			sprintf(
				/* translators: %s: the site timezone, e.g. America/New_York */
				__( 'Studio time (%s). A location in another timezone is closed on its own clock.', 'gather-grove-booking' ),
				$timezone
			)
		);
		echo '<table class="form-table" role="presentation"><tbody>';
		printf(
			'<tr><th scope="row">%s</th><td><label><input type="radio" name="all_day" value="1"%s> %s</label><br><label><input type="radio" name="all_day" value="0"%s> %s</label></td></tr>',
			esc_html__( 'How long', 'gather-grove-booking' ),
			checked( ! empty( $form['all_day'] ), true, false ),
			esc_html__( 'All day', 'gather-grove-booking' ),
			checked( empty( $form['all_day'] ), true, false ),
			esc_html__( 'Specific hours', 'gather-grove-booking' )
		);
		printf(
			'<tr><th scope="row"><label for="gg-closure-start-date">%s</label></th><td><input type="date" id="gg-closure-start-date" name="start_date" value="%s" required> <input type="time" name="start_time" value="%s" class="gg-closure-hours" aria-label="%s"></td></tr>',
			esc_html__( 'From', 'gather-grove-booking' ),
			esc_attr( (string) $form['start_date'] ),
			esc_attr( (string) $form['start_time'] ),
			esc_attr__( 'Start time', 'gather-grove-booking' )
		);
		printf(
			'<tr><th scope="row"><label for="gg-closure-end-date">%s</label></th><td><input type="date" id="gg-closure-end-date" name="end_date" value="%s"> <input type="time" name="end_time" value="%s" class="gg-closure-hours" aria-label="%s"><p class="description">%s</p></td></tr>',
			esc_html__( 'Until', 'gather-grove-booking' ),
			esc_attr( (string) $form['end_date'] ),
			esc_attr( (string) $form['end_time'] ),
			esc_attr__( 'End time', 'gather-grove-booking' ),
			esc_html__( 'All day: the last closed day (leave blank for one day). Specific hours: when the studio reopens.', 'gather-grove-booking' )
		);
		echo '</tbody></table>';
		Ui::card_close();

		// 3. What.
		Ui::card_open( __( '3. What closes', 'gather-grove-booking' ), __( 'Memberships are not paused or changed.', 'gather-grove-booking' ) );
		$scope = ClosureWindow::sanitize_scope( $form['scope'] ?? [] );
		$types = [
			'all'         => __( 'The whole studio', 'gather-grove-booking' ),
			'locations'   => __( 'Some locations', 'gather-grove-booking' ),
			'rooms'       => __( 'Some rooms', 'gather-grove-booking' ),
			'classes'     => __( 'Some classes', 'gather-grove-booking' ),
			'instructors' => __( 'Some instructors\' classes', 'gather-grove-booking' ),
		];
		$lists = [
			'locations'   => 'ggrove_location',
			'rooms'       => 'ggrove_room',
			'classes'     => 'ggrove_class',
			'instructors' => 'ggrove_instructor',
		];
		echo '<fieldset class="gg-closure-scope">';
		foreach ( $types as $type => $label ) {
			printf(
				'<p><label><input type="radio" name="scope_type" value="%s"%s> %s</label></p>',
				esc_attr( $type ),
				checked( $scope['type'], $type, false ),
				esc_html( $label )
			);
			if ( isset( $lists[ $type ] ) ) {
				$posts = get_posts( [
					'post_type'   => $lists[ $type ],
					'post_status' => 'publish',
					'numberposts' => -1,
					'orderby'     => 'title',
					'order'       => 'ASC',
				] );
				if ( [] === $posts ) {
					continue;
				}
				printf( '<div class="gg-closure-scope__list" data-scope="%s">', esc_attr( $type ) );
				foreach ( $posts as $post ) {
					printf(
						'<label><input type="checkbox" name="scope_ids[%s][]" value="%d"%s> %s</label>',
						esc_attr( $type ),
						(int) $post->ID,
						checked( $scope['type'] === $type && in_array( (int) $post->ID, $scope['ids'], true ), true, false ),
						esc_html( get_the_title( $post ) )
					);
				}
				echo '</div>';
			}
		}
		echo '</fieldset>';
		printf(
			'<p><label><input type="checkbox" name="block_appointments" value="1"%s> %s</label></p>',
			checked( ! empty( $form['block_appointments'] ), true, false ),
			esc_html__( 'Close appointments too (booked appointments in the window are cancelled and refunded, and the window can\'t be booked).', 'gather-grove-booking' )
		);
		Ui::card_close();

		printf(
			'<p class="submit"><button type="submit" class="button button-primary">%s</button> <a class="button" href="%s">%s</a></p>',
			esc_html__( 'Save and preview', 'gather-grove-booking' ),
			esc_url( self::url() ),
			esc_html__( 'Cancel', 'gather-grove-booking' )
		);
		echo '</form>';
		Ui::page_close();
	}

	/** @return array<string, mixed> */
	private function form_values( ?object $closure ): array {
		if ( null === $closure ) {
			$today = DateTimeHelper::site_local_date();
			return [
				'title'              => '',
				'reason'             => '',
				'internal_note'      => '',
				'all_day'            => 1,
				'start_date'         => $today,
				'end_date'           => '',
				'start_time'         => '',
				'end_time'           => '',
				'scope'              => [ 'type' => 'all', 'ids' => [] ],
				'block_appointments' => 1,
			];
		}

		$last_day = $closure->all_day
			? ClosureWindow::add_days( substr( (string) $closure->end_local, 0, 10 ), -1 )
			: substr( (string) $closure->end_local, 0, 10 );

		return [
			'title'              => $closure->title,
			'reason'             => $closure->reason,
			'internal_note'      => $closure->internal_note,
			'all_day'            => $closure->all_day ? 1 : 0,
			'start_date'         => substr( (string) $closure->start_local, 0, 10 ),
			'end_date'           => $last_day,
			'start_time'         => $closure->all_day ? '' : substr( (string) $closure->start_local, 11, 5 ),
			'end_time'           => $closure->all_day ? '' : substr( (string) $closure->end_local, 11, 5 ),
			'scope'              => $closure->scope,
			'block_appointments' => $closure->block_appointments ? 1 : 0,
		];
	}

	public function handle_save(): void {
		check_admin_referer( self::NONCE_SAVE );
		if ( ! current_user_can( self::CAP_ACT ) ) {
			self::deny();
		}

		$id         = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0;
		$all_day    = '1' === sanitize_text_field( wp_unslash( $_POST['all_day'] ?? '1' ) );
		$scope_type = sanitize_key( wp_unslash( $_POST['scope_type'] ?? 'all' ) );
		$raw_ids    = isset( $_POST['scope_ids'] ) && is_array( $_POST['scope_ids'] ) ? map_deep( wp_unslash( $_POST['scope_ids'] ), 'absint' ) : [];
		$scope      = ClosureWindow::sanitize_scope( [ 'type' => $scope_type, 'ids' => (array) ( $raw_ids[ $scope_type ] ?? [] ) ] );

		$form = [
			'title'              => sanitize_text_field( wp_unslash( $_POST['title'] ?? '' ) ),
			'reason'             => sanitize_textarea_field( wp_unslash( $_POST['reason'] ?? '' ) ),
			'internal_note'      => sanitize_textarea_field( wp_unslash( $_POST['internal_note'] ?? '' ) ),
			'all_day'            => $all_day ? 1 : 0,
			'start_date'         => sanitize_text_field( wp_unslash( $_POST['start_date'] ?? '' ) ),
			'end_date'           => sanitize_text_field( wp_unslash( $_POST['end_date'] ?? '' ) ),
			'start_time'         => sanitize_text_field( wp_unslash( $_POST['start_time'] ?? '' ) ),
			'end_time'           => sanitize_text_field( wp_unslash( $_POST['end_time'] ?? '' ) ),
			'scope'              => $scope,
			'block_appointments' => ! empty( $_POST['block_appointments'] ) ? 1 : 0,
		];

		$window = ClosureWindow::normalise( $form['start_date'], $form['end_date'], $all_day, $form['start_time'], $form['end_time'] );
		$error  = '';
		if ( '' === $form['title'] ) {
			$error = 'title';
		} elseif ( null === $window ) {
			$error = 'window';
		} elseif ( 'all' !== $scope['type'] && [] === $scope['ids'] ) {
			$error = 'scope';
		}

		if ( '' !== $error ) {
			set_transient( 'gather_grove_closure_form_' . get_current_user_id(), $form, 5 * MINUTE_IN_SECONDS );
			wp_safe_redirect( self::url( array_filter( [ 'view' => 'edit', 'id' => $id, 'gg_notice' => 'error_' . $error ] ) ) );
			exit;
		}

		$data = [
			'title'              => $form['title'],
			'reason'             => $form['reason'],
			'internal_note'      => $form['internal_note'],
			'start_local'        => $window['start_local'],
			'end_local'          => $window['end_local'],
			'timezone'           => DateTimeHelper::get_site_timezone(),
			'all_day'            => $all_day,
			'scope'              => $scope,
			'block_appointments' => (bool) $form['block_appointments'],
			'created_by'         => get_current_user_id(),
		];

		$existing = $id > 0 ? Closure::find( $id ) : null;
		if ( null !== $existing && in_array( $existing->status, [ Closure::STATUS_DRAFT, Closure::STATUS_PREVIEWED ], true ) ) {
			$data['refund_override'] = $existing->refund_override;
			Closure::update_details( $id, $data );
			Closure::set( $id, [ 'status' => Closure::STATUS_DRAFT ] );
		} else {
			$id = Closure::create( $data );
		}

		wp_safe_redirect( self::url( [ 'view' => 'preview', 'id' => $id ] ) );
		exit;
	}

	public function handle_snow_day(): void {
		check_admin_referer( self::NONCE_SNOW );
		if ( ! current_user_can( self::CAP_ACT ) ) {
			self::deny();
		}

		$day   = 'tomorrow' === sanitize_key( wp_unslash( $_GET['day'] ?? 'today' ) ) ? 'tomorrow' : 'today';
		$today = DateTimeHelper::site_local_date();
		$date  = 'tomorrow' === $day ? ClosureWindow::add_days( $today, 1 ) : $today;
		$win   = ClosureWindow::normalise( $date, $date, true );

		$id = Closure::create( [
			'title'              => __( 'Snow day', 'gather-grove-booking' ),
			'reason'             => __( 'The studio is closed because of the weather. Stay safe and warm — we will see you soon.', 'gather-grove-booking' ),
			'start_local'        => (string) ( $win['start_local'] ?? '' ),
			'end_local'          => (string) ( $win['end_local'] ?? '' ),
			'timezone'           => DateTimeHelper::get_site_timezone(),
			'all_day'            => true,
			'scope'              => [ 'type' => 'all' ],
			'block_appointments' => true,
			'created_by'         => get_current_user_id(),
		] );

		wp_safe_redirect( self::url( [ 'view' => 'preview', 'id' => $id ] ) );
		exit;
	}

	// ── Steps 4–5: preview + refunds + confirm ──────────────────────────────

	private function render_preview( object $closure ): void {
		if ( ! in_array( $closure->status, [ Closure::STATUS_DRAFT, Closure::STATUS_PREVIEWED ], true ) ) {
			$this->render_closure( $closure );
			return;
		}
		Closure::transition( (int) $closure->id, [ Closure::STATUS_DRAFT ], Closure::STATUS_PREVIEWED );

		$preview = ClosureService::preview( $closure );
		$counts  = $preview['counts'];
		$money   = $preview['money'];
		$dates   = ClosureWindow::label( (string) $closure->start_local, (string) $closure->end_local, (bool) $closure->all_day );

		Ui::page_open(
			sprintf(
				/* translators: %s: closure title */
				__( 'Preview: %s', 'gather-grove-booking' ),
				$closure->title
			),
			Ui::page_action( __( 'Edit details', 'gather-grove-booking' ), self::url( [ 'view' => 'edit', 'id' => $closure->id ] ) ),
			null,
			sprintf(
				/* translators: 1: closed dates, 2: what closes */
				__( '%1$s · %2$s. Nothing has been cancelled yet.', 'gather-grove-booking' ),
				$dates,
				$this->scope_label( $closure )
			),
			'gg-booking-closures'
		);
		$this->render_steps( 4 );
		$this->render_notice();
		$this->render_when_banner( $closure );

		echo '<div class="gg-booking-stats">';
		Ui::stat( __( 'Sessions to cancel', 'gather-grove-booking' ), number_format_i18n( $counts['sessions'] ), $counts['unticked'] > 0 ? sprintf( /* translators: %d: sessions unticked */ _n( '%d unticked', '%d unticked', $counts['unticked'], 'gather-grove-booking' ), $counts['unticked'] ) : '' );
		Ui::stat( __( 'Bookings', 'gather-grove-booking' ), number_format_i18n( $counts['bookings'] ), sprintf( /* translators: %d: people */ _n( '%d person', '%d people', $counts['people'], 'gather-grove-booking' ), $counts['people'] ) );
		Ui::stat( __( 'Instructors told', 'gather-grove-booking' ), number_format_i18n( $counts['instructors'] ), $counts['sub_requests'] > 0 ? sprintf( /* translators: %d: open sub requests */ _n( '%d open sub request closed', '%d open sub requests closed', $counts['sub_requests'], 'gather-grove-booking' ), $counts['sub_requests'] ) : '' );
		Ui::stat( __( 'Waitlisted', 'gather-grove-booking' ), number_format_i18n( $counts['waitlisted'] ), $counts['course_dates'] > 0 ? sprintf( /* translators: %d: course dates */ _n( '%d course date dropped', '%d course dates dropped', $counts['course_dates'], 'gather-grove-booking' ), $counts['course_dates'] ) : '' );
		echo '</div>';

		printf( '<form method="post" action="%s" class="gg-closure-confirm">', esc_url( admin_url( 'admin-post.php' ) ) );
		echo '<input type="hidden" name="action" value="gather_grove_closure_confirm">';
		wp_nonce_field( self::NONCE_CONFIRM );
		printf( '<input type="hidden" name="id" value="%d">', (int) $closure->id );

		// Money + refund choice.
		Ui::card_open( __( '5. Where the money goes', 'gather-grove-booking' ), $preview['refund_rule'] );
		Ui::table_open( [] );
		$money_rows = [
			'card'            => [ __( 'Refunded to cards', 'gather-grove-booking' ), CurrencyHelper::format( (float) $money['card'] ) ],
			'card_to_credit'  => [ __( 'Card payments turned into studio credit', 'gather-grove-booking' ), CurrencyHelper::format( (float) $money['card_to_credit'] ) ],
			'credit'          => [ __( 'Studio credit returned', 'gather-grove-booking' ), CurrencyHelper::format( (float) $money['credit'] ) ],
			'pack_sessions'   => [ __( 'Class-pack sessions returned', 'gather-grove-booking' ), number_format_i18n( (int) $money['pack_sessions'] ) ],
			'session_credits' => [ __( 'Session credits returned', 'gather-grove-booking' ), number_format_i18n( (int) $money['session_credits'] ) ],
			'invoices_voided' => [ __( 'Unpaid invoices cancelled', 'gather-grove-booking' ), number_format_i18n( (int) $money['invoices_voided'] ) ],
		];
		foreach ( $money_rows as $row ) {
			printf( '<tr><th scope="row">%s</th><td>%s</td></tr>', esc_html( $row[0] ), esc_html( $row[1] ) );
		}
		Ui::table_close();
		printf(
			'<fieldset class="gg-closure-refund"><legend>%s</legend><label><input type="radio" name="refund_override" value="card"%s> %s</label><br><label><input type="radio" name="refund_override" value="credit"%s> %s</label></fieldset>',
			esc_html__( 'Card payments', 'gather-grove-booking' ),
			checked( $preview['refund_override'], 'card', false ),
			esc_html__( 'Refund to the card (recommended — the studio cancelled)', 'gather-grove-booking' ),
			checked( $preview['refund_override'], 'credit', false ),
			esc_html__( 'Give studio credit instead', 'gather-grove-booking' )
		);
		Ui::card_close();

		if ( [] !== $preview['excluded'] ) {
			Ui::banner(
				sprintf(
					/* translators: %d: sessions already started or over */
					_n( '%d session in this window has already started or finished, so it is left alone:', '%d sessions in this window have already started or finished, so they are left alone:', count( $preview['excluded'] ), 'gather-grove-booking' ),
					count( $preview['excluded'] )
				) . ' ' . implode( '; ', array_map( static fn( array $r ): string => $r['class_name'] . ' ' . $r['time'], $preview['excluded'] ) ),
				'warning',
				__( 'Not cancelled', 'gather-grove-booking' )
			);
		}
		if ( $preview['already_cancelled'] > 0 ) {
			Ui::banner(
				sprintf(
					/* translators: %d: sessions already cancelled */
					_n( '%d session in this window was already cancelled.', '%d sessions in this window were already cancelled.', $preview['already_cancelled'], 'gather-grove-booking' ),
					$preview['already_cancelled']
				),
				'info'
			);
		}

		// Sessions by day.
		Ui::card_open(
			__( '4. What would be cancelled', 'gather-grove-booking' ),
			$counts['edge'] > 0
				? __( 'Untick anything that should still run. "Partly inside" sessions overlap the start or end of the window — check them.', 'gather-grove-booking' )
				: __( 'Untick anything that should still run.', 'gather-grove-booking' ),
			'',
			'gg-booking-card--table'
		);
		if ( [] === $preview['days'] ) {
			Ui::empty_state( __( 'No sessions in this window.', 'gather-grove-booking' ), __( 'You can still confirm: the closure is recorded, and clients see the banner.', 'gather-grove-booking' ), '', '', true );
		}
		foreach ( $preview['days'] as $day ) {
			printf( '<h3 class="gg-closure-day">%s</h3>', esc_html( $day['label'] ) );
			Ui::table_open( [
				[ 'label' => __( 'Cancel', 'gather-grove-booking' ), 'class' => 'check-column' ],
				__( 'Class', 'gather-grove-booking' ),
				__( 'Time', 'gather-grove-booking' ),
				__( 'Instructor', 'gather-grove-booking' ),
				__( 'Location', 'gather-grove-booking' ),
				__( 'Booked', 'gather-grove-booking' ),
				__( 'Waitlist', 'gather-grove-booking' ),
			] );
			foreach ( $day['sessions'] as $row ) {
				printf( '<input type="hidden" name="candidates[]" value="%d">', (int) $row['session_id'] );
				echo '<tr><td class="check-column">';
				printf(
					'<input type="checkbox" name="include[]" value="%d"%s aria-label="%s">',
					(int) $row['session_id'],
					checked( $row['included'], true, false ),
					esc_attr( sprintf( /* translators: %s: class name */ __( 'Cancel %s', 'gather-grove-booking' ), $row['class_name'] ) )
				);
				echo '</td><td class="gg-booking-table__primary"><strong>' . esc_html( $row['class_name'] ) . '</strong> ';
				if ( $row['edge'] ) {
					Ui::badge( __( 'Partly inside', 'gather-grove-booking' ), 'warning', __( 'Overlaps the start or end of the closure window.', 'gather-grove-booking' ) );
				}
				if ( $row['is_appointment'] ) {
					Ui::badge( __( 'Appointment', 'gather-grove-booking' ), 'info' );
				}
				if ( $row['sub_request'] ) {
					Ui::badge( __( 'Sub request open', 'gather-grove-booking' ), 'muted' );
				}
				echo '</td><td>' . esc_html( $row['time'] ) . '</td><td>' . esc_html( $row['instructor_name'] ) . '</td><td>' . esc_html( $row['location_name'] ) . '</td>';
				echo '<td>' . esc_html( (string) (int) $row['booked'] ) . '</td><td>' . esc_html( (string) (int) $row['waitlisted'] ) . '</td></tr>';
			}
			Ui::table_close();
		}
		Ui::card_close();

		Ui::card_open( __( 'Confirm', 'gather-grove-booking' ) );
		printf(
			'<p><label><input type="checkbox" name="ack" value="1" required> %s</label></p>',
			esc_html( sprintf(
				/* translators: 1: sessions, 2: bookings, 3: the dates, 4: people */
				__( 'Cancel %1$d sessions and %2$d bookings on %3$s now, move the money as shown, and email %4$d people once everything is done.', 'gather-grove-booking' ),
				$counts['sessions'],
				$counts['bookings'],
				$dates,
				$counts['people']
			) )
		);
		printf(
			'<p class="submit"><button type="submit" name="do" value="confirm" class="button button-primary">%s</button> <button type="submit" name="do" value="update" class="button" formnovalidate>%s</button> <a class="button-link" href="%s">%s</a></p>',
			esc_html( ClosureWindow::is_whole_studio( (array) $closure->scope )
				? __( 'Close the studio', 'gather-grove-booking' )
				/* translators: %d: sessions to cancel */
				: sprintf( _n( 'Cancel %d session', 'Cancel %d sessions', $counts['sessions'], 'gather-grove-booking' ), $counts['sessions'] ) ),
			esc_html__( 'Update preview', 'gather-grove-booking' ),
			esc_url( self::url() ),
			esc_html__( 'Not now', 'gather-grove-booking' )
		);
		Ui::card_close();
		echo '</form>';

		Ui::page_close();
	}

	public function handle_confirm(): void {
		check_admin_referer( self::NONCE_CONFIRM );
		if ( ! current_user_can( self::CAP_ACT ) ) {
			self::deny();
		}

		$id         = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0;
		$candidates = isset( $_POST['candidates'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['candidates'] ) ) : [];
		$include    = isset( $_POST['include'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['include'] ) ) : [];
		$excluded   = array_values( array_diff( $candidates, $include ) );
		$refund     = 'credit' === sanitize_key( wp_unslash( $_POST['refund_override'] ?? 'card' ) ) ? 'credit' : 'card';
		$do         = sanitize_key( wp_unslash( $_POST['do'] ?? 'update' ) );

		$closure = Closure::find( $id );
		if ( null === $closure ) {
			wp_safe_redirect( self::url() );
			exit;
		}

		if ( 'confirm' !== $do || empty( $_POST['ack'] ) ) {
			if ( in_array( $closure->status, [ Closure::STATUS_DRAFT, Closure::STATUS_PREVIEWED ], true ) ) {
				Closure::set( $id, [ 'excluded_sessions' => $excluded, 'refund_override' => $refund ] );
			}
			wp_safe_redirect( self::url( [ 'view' => 'preview', 'id' => $id, 'gg_notice' => 'confirm' === $do ? 'error_ack' : 'updated' ] ) );
			exit;
		}

		$result = ClosureService::confirm( $id, $excluded, $refund, get_current_user_id() );

		wp_safe_redirect( self::url( [ 'view' => 'closure', 'id' => $id, 'gg_notice' => $result['ok'] ? 'started' : 'error_' . $result['error'] ] ) );
		exit;
	}

	// ── Steps 6–7: progress and result ───────────────────────────────────────

	private function render_closure( object $closure ): void {
		$running  = in_array( $closure->status, [ Closure::STATUS_RUNNING, Closure::STATUS_NOTIFYING ], true );
		$progress = Closure::progress( (int) $closure->id );
		$counts   = $running || [] === $closure->counts || ! isset( $closure->counts['sessions'] )
			? ClosureService::tally( (int) $closure->id ) + [ 'notified' => $closure->counts['notified'] ?? [] ]
			: $closure->counts;

		$actions = '';
		if ( current_user_can( self::CAP_ACT ) && in_array( $closure->status, [ Closure::STATUS_DONE, Closure::STATUS_FAILED ], true ) ) {
			$actions = Ui::page_action( __( 'Back to closures', 'gather-grove-booking' ), self::url() );
		}

		Ui::page_open(
			$closure->title,
			$actions,
			null,
			ClosureWindow::label( (string) $closure->start_local, (string) $closure->end_local, (bool) $closure->all_day ) . ' · ' . $this->scope_label( $closure ),
			'gg-booking-closures'
		);
		$this->render_steps( $running ? 6 : 7 );
		$this->render_notice();

		echo '<p>';
		Ui::badge( $this->status_label( (string) $closure->status ), $this->status_variant( (string) $closure->status ) );
		if ( '' !== $closure->reason ) {
			echo ' ';
			Ui::muted( sprintf( /* translators: %s: reason */ __( 'Clients read: "%s"', 'gather-grove-booking' ), $closure->reason ) );
		}
		echo '</p>';

		if ( $running ) {
			$pct = $progress['total'] > 0 ? (int) floor( 100 * ( $progress['done'] + $progress['failed'] ) / $progress['total'] ) : 100;
			Ui::card_open( __( '6. Cancelling', 'gather-grove-booking' ), __( 'Sessions are cancelled in batches of 20. You can leave this page — the emails go out once, when every batch is done.', 'gather-grove-booking' ) );
			printf(
				'<div class="gg-closure-progress" data-closure-id="%1$d" data-total="%2$d"><div class="gg-closure-progress__bar"><span style="width:%3$d%%"></span></div><p class="gg-closure-progress__text">%4$s</p></div>',
				(int) $closure->id,
				(int) $progress['total'],
				(int) $pct,
				esc_html( sprintf(
					/* translators: 1: sessions done, 2: total sessions */
					__( '%1$d of %2$d sessions cancelled', 'gather-grove-booking' ),
					$progress['done'] + $progress['failed'],
					$progress['total']
				) )
			);
			printf( '<p><a href="%s">%s</a></p>', esc_url( self::url( [ 'view' => 'closure', 'id' => $closure->id ] ) ), esc_html__( 'Refresh', 'gather-grove-booking' ) );
			Ui::card_close();
		}

		echo '<div class="gg-booking-stats">';
		foreach ( array_slice( ClosureSummaryEmail::stats( $counts ), 0, 4 ) as $stat ) {
			Ui::stat( $stat['label'], $stat['value'] );
		}
		echo '</div>';

		Ui::card_open( __( 'What the closure did', 'gather-grove-booking' ) );
		Ui::table_open( [] );
		foreach ( array_slice( ClosureSummaryEmail::stats( $counts ), 4 ) as $stat ) {
			printf( '<tr><th scope="row">%s</th><td>%s</td></tr>', esc_html( $stat['label'] ), esc_html( $stat['value'] ) );
		}
		$reminder = (string) ( $closure->counts['reminder']['status'] ?? '' );
		printf(
			'<tr><th scope="row">%s</th><td>%s</td></tr>',
			esc_html__( 'Day-before reminder', 'gather-grove-booking' ),
			esc_html( 'sent' === $reminder ? __( 'Sent', 'gather-grove-booking' ) : ( 'skipped' === $reminder ? __( 'Not needed (short notice)', 'gather-grove-booking' ) : __( 'Goes out the day before', 'gather-grove-booking' ) ) )
		);
		foreach ( (array) ( $closure->counts['changes'] ?? [] ) as $moved ) {
			printf(
				'<tr><th scope="row">%s</th><td>%s</td></tr>',
				esc_html__( 'Dates changed', 'gather-grove-booking' ),
				esc_html( sprintf(
					/* translators: 1: old dates, 2: new dates */
					__( 'from %1$s to %2$s', 'gather-grove-booking' ),
					ClosureWindow::label( (string) ( $moved['from']['start_local'] ?? '' ), (string) ( $moved['from']['end_local'] ?? '' ), ! empty( $moved['from']['all_day'] ) ),
					ClosureWindow::label( (string) ( $moved['to']['start_local'] ?? '' ), (string) ( $moved['to']['end_local'] ?? '' ), ! empty( $moved['to']['all_day'] ) )
				) )
			);
		}
		if ( ! empty( $closure->counts['reopened']['sessions'] ) ) {
			printf(
				'<tr><th scope="row">%s</th><td>%s</td></tr>',
				esc_html__( 'Back on the schedule', 'gather-grove-booking' ),
				esc_html( sprintf(
					/* translators: 1: sessions, 2: people emailed */
					__( '%1$d sessions · %2$d people emailed to book again', 'gather-grove-booking' ),
					(int) $closure->counts['reopened']['sessions'],
					(int) ( $closure->counts['reopened']['notified']['clients'] ?? 0 )
				) )
			);
		}
		if ( '' !== $closure->internal_note ) {
			printf( '<tr><th scope="row">%s</th><td>%s</td></tr>', esc_html__( 'Internal note', 'gather-grove-booking' ), esc_html( $closure->internal_note ) );
		}
		Ui::table_close();
		Ui::card_close();

		if ( ClosureService::is_stalled( $closure ) && current_user_can( self::CAP_ACT ) ) {
			Ui::card_open( __( 'The emails did not finish sending', 'gather-grove-booking' ), __( 'Every session is cancelled, but the step that emails everyone stopped part-way. Finishing sends only to people who have not been emailed yet.', 'gather-grove-booking' ) );
			printf(
				'<form method="post" action="%1$s" class="gg-closure-retry"><input type="hidden" name="action" value="gather_grove_closure_retry"><input type="hidden" name="id" value="%2$d"><input type="hidden" name="_wpnonce" value="%3$s"><button type="submit" class="button button-primary">%4$s</button></form>',
				esc_url( admin_url( 'admin-post.php' ) ),
				(int) $closure->id,
				esc_attr( wp_create_nonce( self::NONCE_ACT ) ),
				esc_html__( 'Finish sending', 'gather-grove-booking' )
			);
			Ui::card_close();
		}

		$failures = ClosureService::failures( (int) $closure->id );
		if ( [] !== $failures ) {
			Ui::card_open( __( 'Not cancelled', 'gather-grove-booking' ), __( 'These sessions could not be cancelled. Retry runs only these — nothing already done is touched, and nobody is emailed twice.', 'gather-grove-booking' ), '', 'gg-booking-card--table' );
			Ui::table_open( [ __( 'Session', 'gather-grove-booking' ), __( 'Error', 'gather-grove-booking' ) ] );
			foreach ( $failures as $failure ) {
				printf( '<tr><td class="gg-booking-table__primary">%s</td><td>%s</td></tr>', esc_html( $failure['label'] ), esc_html( $failure['error'] ) );
			}
			Ui::table_close();
			if ( current_user_can( self::CAP_ACT ) && ! $running ) {
				printf(
					'<form method="post" action="%1$s" class="gg-closure-retry"><input type="hidden" name="action" value="gather_grove_closure_retry"><input type="hidden" name="id" value="%2$d"><input type="hidden" name="_wpnonce" value="%3$s"><button type="submit" class="button button-primary">%4$s</button></form>',
					esc_url( admin_url( 'admin-post.php' ) ),
					(int) $closure->id,
					esc_attr( wp_create_nonce( self::NONCE_ACT ) ),
					esc_html__( 'Retry failed sessions', 'gather-grove-booking' )
				);
			}
			Ui::card_close();
		}

		$manual = ClosureService::manual_refunds( (int) $closure->id );
		if ( [] !== $manual ) {
			Ui::card_open( __( 'Needs a manual refund', 'gather-grove-booking' ), __( 'These bookings were cancelled, but their payment could not be returned automatically (a failed card refund, or paid by cash, check or another way). The clients were told the studio will refund them.', 'gather-grove-booking' ), '', 'gg-booking-card--table' );
			Ui::table_open( [ __( 'Booking', 'gather-grove-booking' ), __( 'Why', 'gather-grove-booking' ) ] );
			foreach ( $manual as $row ) {
				printf( '<tr><td class="gg-booking-table__primary">%s</td><td>%s</td></tr>', esc_html( $row['label'] ), esc_html( $row['error'] ) );
			}
			Ui::table_close();
			Ui::card_close();
		}

		$items = Closure::session_items( (int) $closure->id );
		if ( [] !== $items ) {
			Ui::card_open( __( 'Sessions', 'gather-grove-booking' ), '', '', 'gg-booking-card--table' );
			Ui::table_open( [ __( 'Session', 'gather-grove-booking' ), __( 'Bookings', 'gather-grove-booking' ), [ 'label' => __( 'Status', 'gather-grove-booking' ), 'class' => 'column-status' ] ] );
			foreach ( $items as $item ) {
				$row   = SessionCancelNotifier::describe_session( (int) $item->session_id );
				$label = null !== $row ? trim( $row['class_name'] . ' — ' . $row['date'] . ' ' . $row['time'] ) : '#' . (int) $item->session_id;
				echo '<tr><td class="gg-booking-table__primary">' . esc_html( $label ) . '</td>';
				echo '<td>' . esc_html( (string) count( (array) ( $item->outcome['bookings'] ?? [] ) ) ) . '</td><td>';
				if ( Closure::ITEM_REOPENED === $item->status ) {
					Ui::badge( __( 'Back on the schedule', 'gather-grove-booking' ), 'success' );
				} elseif ( 'already_started' === ( $item->outcome['skipped'] ?? '' ) ) {
					Ui::badge( __( 'Had already started — left alone', 'gather-grove-booking' ), 'warning' );
				} elseif ( isset( $item->outcome['skipped'] ) ) {
					Ui::badge( __( 'Already cancelled', 'gather-grove-booking' ), 'muted' );
				} else {
					Ui::status_badge( 'done' === $item->status ? 'cancelled' : (string) $item->status, 'done' === $item->status ? __( 'Cancelled', 'gather-grove-booking' ) : ucfirst( (string) $item->status ) );
				}
				echo '</td></tr>';
			}
			Ui::table_close();
			Ui::card_close();
		}

		if ( current_user_can( self::CAP_ACT ) && in_array( $closure->status, [ Closure::STATUS_DONE, Closure::STATUS_FAILED ], true ) ) {
			$coming_back = count( array_filter( ClosureService::cancelled_sessions( (int) $closure->id ), static fn( string $start ): bool => strcmp( $start, gmdate( 'Y-m-d H:i:s' ) ) > 0 ) );

			Ui::card_open(
				__( 'Wrong dates?', 'gather-grove-booking' ),
				__( 'Move this closure to the right dates. Classes that fall outside the new dates go back on the schedule and their people are told to book again; classes inside the new dates are cancelled the usual way. You will see exactly what changes before anything happens.', 'gather-grove-booking' )
			);
			printf(
				'<p><a class="button button-primary" href="%s">%s</a></p>',
				esc_url( self::url( [ 'view' => 'change', 'id' => $closure->id ] ) ),
				esc_html__( 'Change dates', 'gather-grove-booking' )
			);
			Ui::card_close();

			Ui::card_open( __( 'End this closure', 'gather-grove-booking' ), __( 'Ending takes the closure off the portal banner and stops the day-before reminder.', 'gather-grove-booking' ) );
			printf(
				'<form method="post" action="%1$s" class="gg-closure-lift" data-confirm="%4$s" data-confirm-reopen="%5$s"><input type="hidden" name="action" value="gather_grove_closure_lift"><input type="hidden" name="id" value="%2$d"><input type="hidden" name="_wpnonce" value="%3$s">',
				esc_url( admin_url( 'admin-post.php' ) ),
				(int) $closure->id,
				esc_attr( wp_create_nonce( self::NONCE_ACT ) ),
				esc_attr__( 'End this closure? Its cancelled classes stay cancelled.', 'gather-grove-booking' ),
				esc_attr__( 'End this closure and put its classes back on the schedule? Their people will be emailed to book again. Refunds are not taken back.', 'gather-grove-booking' )
			);
			if ( $coming_back > 0 ) {
				printf(
					'<p><label><input type="checkbox" name="reopen" value="1"> %s</label></p><p class="description">%s</p>',
					esc_html( sprintf(
						/* translators: %d: cancelled sessions that have not started yet */
						_n( 'Also bring back its %d cancelled session that has not started yet', 'Also bring back its %d cancelled sessions that have not started yet', $coming_back, 'gather-grove-booking' ),
						$coming_back
					) ),
					esc_html__( 'They come back with open spots. Everyone who was booked gets one email saying the class is back on, with a link to book again. Refunds and credits already given stay given — nobody is charged again. Course dates are restored automatically.', 'gather-grove-booking' )
				);
			}
			printf( '<p><button type="submit" class="button">%s</button></p></form>', esc_html__( 'End closure', 'gather-grove-booking' ) );
			Ui::card_close();
		}

		Ui::page_close();
	}

	public function handle_retry(): void {
		check_admin_referer( self::NONCE_ACT );
		if ( ! current_user_can( self::CAP_ACT ) ) {
			self::deny();
		}
		$id = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0;
		$ok = ClosureService::retry( $id );
		wp_safe_redirect( self::url( [ 'view' => 'closure', 'id' => $id, 'gg_notice' => $ok ? 'retrying' : 'error_retry' ] ) );
		exit;
	}

	public function handle_lift(): void {
		check_admin_referer( self::NONCE_ACT );
		if ( ! current_user_can( self::CAP_ACT ) ) {
			self::deny();
		}
		$id     = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0;
		$reopen = ! empty( $_POST['reopen'] );
		$result = ClosureService::lift( $id, get_current_user_id(), $reopen );
		if ( ! $result['ok'] ) {
			wp_safe_redirect( self::url( [ 'view' => 'closure', 'id' => $id, 'gg_notice' => 'error_lift' ] ) );
			exit;
		}
		wp_safe_redirect( self::url( [
			'view'      => 'closure',
			'id'        => $id,
			'gg_notice' => $reopen ? 'lifted_reopened' : 'lifted',
			'gg_count'  => $result['reopened'],
		] ) );
		exit;
	}

	// ── Change dates (1.211.0) ───────────────────────────────────────────────

	private function render_change_form( object $closure ): void {
		if ( ! in_array( $closure->status, [ Closure::STATUS_DONE, Closure::STATUS_FAILED ], true ) ) {
			$this->render_closure( $closure );
			return;
		}

		$window   = is_array( $closure->counts['change'] ?? null ) ? $closure->counts['change'] : [
			'start_local' => $closure->start_local,
			'end_local'   => $closure->end_local,
			'all_day'     => $closure->all_day,
		];
		$all_day  = ! empty( $window['all_day'] );
		$last_day = $all_day
			? ClosureWindow::add_days( substr( (string) $window['end_local'], 0, 10 ), -1 )
			: substr( (string) $window['end_local'], 0, 10 );

		Ui::page_open(
			sprintf(
				/* translators: %s: closure title */
				__( 'Change dates: %s', 'gather-grove-booking' ),
				$closure->title
			),
			'',
			null,
			sprintf(
				/* translators: %s: the current dates */
				__( 'Now: %s. Nothing changes until you confirm on the next screen.', 'gather-grove-booking' ),
				ClosureWindow::label( (string) $closure->start_local, (string) $closure->end_local, (bool) $closure->all_day )
			),
			'gg-booking-closures'
		);
		$this->render_notice();

		printf( '<form method="post" action="%s" class="gg-closure-form">', esc_url( admin_url( 'admin-post.php' ) ) );
		echo '<input type="hidden" name="action" value="gather_grove_closure_change">';
		wp_nonce_field( self::NONCE_CHANGE );
		printf( '<input type="hidden" name="id" value="%d">', (int) $closure->id );

		Ui::card_open(
			__( 'The right dates', 'gather-grove-booking' ),
			sprintf(
				/* translators: %s: the site timezone, e.g. America/New_York */
				__( 'Studio time (%s). What closes stays the same.', 'gather-grove-booking' ),
				(string) $closure->timezone
			)
		);
		echo '<table class="form-table" role="presentation"><tbody>';
		printf(
			'<tr><th scope="row">%s</th><td><label><input type="radio" name="all_day" value="1"%s> %s</label><br><label><input type="radio" name="all_day" value="0"%s> %s</label></td></tr>',
			esc_html__( 'How long', 'gather-grove-booking' ),
			checked( $all_day, true, false ),
			esc_html__( 'All day', 'gather-grove-booking' ),
			checked( $all_day, false, false ),
			esc_html__( 'Specific hours', 'gather-grove-booking' )
		);
		printf(
			'<tr><th scope="row"><label for="gg-closure-start-date">%s</label></th><td><input type="date" id="gg-closure-start-date" name="start_date" value="%s" required> <input type="time" name="start_time" value="%s" class="gg-closure-hours" aria-label="%s"></td></tr>',
			esc_html__( 'From', 'gather-grove-booking' ),
			esc_attr( substr( (string) $window['start_local'], 0, 10 ) ),
			esc_attr( $all_day ? '' : substr( (string) $window['start_local'], 11, 5 ) ),
			esc_attr__( 'Start time', 'gather-grove-booking' )
		);
		printf(
			'<tr><th scope="row"><label for="gg-closure-end-date">%s</label></th><td><input type="date" id="gg-closure-end-date" name="end_date" value="%s"> <input type="time" name="end_time" value="%s" class="gg-closure-hours" aria-label="%s"><p class="description">%s</p></td></tr>',
			esc_html__( 'Until', 'gather-grove-booking' ),
			esc_attr( $last_day ),
			esc_attr( $all_day ? '' : substr( (string) $window['end_local'], 11, 5 ) ),
			esc_attr__( 'End time', 'gather-grove-booking' ),
			esc_html__( 'All day: the last closed day (leave blank for one day). Specific hours: when the studio reopens.', 'gather-grove-booking' )
		);
		echo '</tbody></table>';
		Ui::card_close();

		printf(
			'<p class="submit"><button type="submit" class="button button-primary">%s</button> <a class="button" href="%s">%s</a></p>',
			esc_html__( 'See what changes', 'gather-grove-booking' ),
			esc_url( self::url( [ 'view' => 'closure', 'id' => $closure->id ] ) ),
			esc_html__( 'Cancel', 'gather-grove-booking' )
		);
		echo '</form>';
		Ui::page_close();
	}

	/** Saves the proposed dates and opens the change preview. */
	public function handle_change(): void {
		check_admin_referer( self::NONCE_CHANGE );
		if ( ! current_user_can( self::CAP_ACT ) ) {
			self::deny();
		}

		$id      = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0;
		$all_day = '1' === sanitize_text_field( wp_unslash( $_POST['all_day'] ?? '1' ) );
		$window  = ClosureWindow::normalise(
			sanitize_text_field( wp_unslash( $_POST['start_date'] ?? '' ) ),
			sanitize_text_field( wp_unslash( $_POST['end_date'] ?? '' ) ),
			$all_day,
			sanitize_text_field( wp_unslash( $_POST['start_time'] ?? '' ) ),
			sanitize_text_field( wp_unslash( $_POST['end_time'] ?? '' ) )
		);
		if ( null === $window ) {
			wp_safe_redirect( self::url( [ 'view' => 'change', 'id' => $id, 'gg_notice' => 'error_window' ] ) );
			exit;
		}

		$closure = Closure::find( $id );
		if ( null !== $closure && $window['start_local'] === (string) $closure->start_local && $window['end_local'] === (string) $closure->end_local ) {
			wp_safe_redirect( self::url( [ 'view' => 'change', 'id' => $id, 'gg_notice' => 'error_same' ] ) );
			exit;
		}

		$ok = ClosureService::propose_change( $id, $window + [ 'all_day' => $all_day ], get_current_user_id() );
		wp_safe_redirect( self::url( $ok ? [ 'view' => 'change_preview', 'id' => $id ] : [ 'view' => 'closure', 'id' => $id, 'gg_notice' => 'error_not_editable' ] ) );
		exit;
	}

	private function render_change_preview( object $closure ): void {
		$change = in_array( $closure->status, [ Closure::STATUS_DONE, Closure::STATUS_FAILED ], true ) ? ClosureService::change_preview( $closure ) : null;
		if ( null === $change ) {
			$this->render_closure( $closure );
			return;
		}

		$moved   = $change['closure'];
		$preview = $change['preview'];
		$plan    = $change['plan'];
		$counts  = $preview['counts'];
		$old     = ClosureWindow::label( (string) $closure->start_local, (string) $closure->end_local, (bool) $closure->all_day );
		$new     = ClosureWindow::label( (string) $moved->start_local, (string) $moved->end_local, (bool) $moved->all_day );

		Ui::page_open(
			sprintf(
				/* translators: %s: closure title */
				__( 'Change dates: %s', 'gather-grove-booking' ),
				$closure->title
			),
			Ui::page_action( __( 'Pick other dates', 'gather-grove-booking' ), self::url( [ 'view' => 'change', 'id' => $closure->id ] ) ),
			null,
			sprintf(
				/* translators: 1: current dates, 2: new dates */
				__( 'From %1$s to %2$s. Nothing has changed yet.', 'gather-grove-booking' ),
				$old,
				$new
			),
			'gg-booking-closures'
		);
		$this->render_notice();
		$this->render_when_banner( $moved );

		echo '<div class="gg-booking-stats">';
		Ui::stat( __( 'Back on the schedule', 'gather-grove-booking' ), number_format_i18n( count( $plan['reopen'] ) ) );
		Ui::stat( __( 'Stay cancelled', 'gather-grove-booking' ), number_format_i18n( count( $plan['stay'] ) ), __( 'Inside both dates — nobody is emailed again', 'gather-grove-booking' ) );
		Ui::stat( __( 'Newly cancelled', 'gather-grove-booking' ), number_format_i18n( $counts['sessions'] ), sprintf( /* translators: %d: people */ _n( '%d person', '%d people', $counts['people'], 'gather-grove-booking' ), $counts['people'] ) );
		echo '</div>';

		printf( '<form method="post" action="%s" class="gg-closure-confirm">', esc_url( admin_url( 'admin-post.php' ) ) );
		echo '<input type="hidden" name="action" value="gather_grove_closure_change_apply">';
		wp_nonce_field( self::NONCE_CHANGE );
		printf( '<input type="hidden" name="id" value="%d">', (int) $closure->id );

		// Coming back.
		Ui::card_open(
			__( 'Back on the schedule', 'gather-grove-booking' ),
			__( 'These were cancelled but fall outside the new dates. They come back with open spots, and everyone who was booked gets one email: it is back on — book again. Refunds and credits already given stay given; nobody is charged again. Course dates are restored automatically. Untick any that should stay cancelled.', 'gather-grove-booking' ),
			'',
			'gg-booking-card--table'
		);
		if ( [] === $change['reopen_rows'] ) {
			Ui::empty_state( __( 'Nothing comes back.', 'gather-grove-booking' ), __( 'Every class this closure cancelled is inside the new dates, or has already happened.', 'gather-grove-booking' ), '', '', true );
		} else {
			Ui::table_open( [
				[ 'label' => __( 'Bring back', 'gather-grove-booking' ), 'class' => 'check-column' ],
				__( 'Class', 'gather-grove-booking' ),
				__( 'When', 'gather-grove-booking' ),
				__( 'Location', 'gather-grove-booking' ),
				__( 'Were booked', 'gather-grove-booking' ),
			] );
			foreach ( $change['reopen_rows'] as $row ) {
				printf( '<input type="hidden" name="reopen_candidates[]" value="%d">', (int) $row['session_id'] );
				printf(
					'<tr><td class="check-column"><input type="checkbox" name="reopen[]" value="%1$d" checked aria-label="%2$s"></td><td class="gg-booking-table__primary"><strong>%3$s</strong></td><td>%4$s</td><td>%5$s</td><td>%6$s</td></tr>',
					(int) $row['session_id'],
					esc_attr( sprintf( /* translators: %s: class name */ __( 'Bring back %s', 'gather-grove-booking' ), $row['class_name'] ) ),
					esc_html( (string) $row['class_name'] ),
					esc_html( trim( $row['date'] . ' ' . $row['time'] ) ),
					esc_html( (string) $row['location_name'] ),
					esc_html( (string) (int) $row['bookings'] )
				);
			}
			Ui::table_close();
		}
		Ui::card_close();

		// Newly cancelled.
		Ui::card_open(
			__( 'Newly cancelled', 'gather-grove-booking' ),
			sprintf(
				/* translators: %s: the refund rule, e.g. "Card payments are refunded to the card …" */
				__( 'Inside the new dates and not cancelled yet. Untick anything that should still run. %s', 'gather-grove-booking' ),
				$preview['refund_rule']
			),
			'',
			'gg-booking-card--table'
		);
		if ( [] === $preview['days'] ) {
			Ui::empty_state( __( 'Nothing new to cancel.', 'gather-grove-booking' ), '', '', '', true );
		}
		foreach ( $preview['days'] as $day ) {
			printf( '<h3 class="gg-closure-day">%s</h3>', esc_html( $day['label'] ) );
			Ui::table_open( [
				[ 'label' => __( 'Cancel', 'gather-grove-booking' ), 'class' => 'check-column' ],
				__( 'Class', 'gather-grove-booking' ),
				__( 'Time', 'gather-grove-booking' ),
				__( 'Instructor', 'gather-grove-booking' ),
				__( 'Location', 'gather-grove-booking' ),
				__( 'Booked', 'gather-grove-booking' ),
			] );
			foreach ( $day['sessions'] as $row ) {
				printf( '<input type="hidden" name="candidates[]" value="%d">', (int) $row['session_id'] );
				printf(
					'<tr><td class="check-column"><input type="checkbox" name="include[]" value="%1$d"%2$s aria-label="%3$s"></td><td class="gg-booking-table__primary"><strong>%4$s</strong></td><td>%5$s</td><td>%6$s</td><td>%7$s</td><td>%8$s</td></tr>',
					(int) $row['session_id'],
					checked( $row['included'], true, false ),
					esc_attr( sprintf( /* translators: %s: class name */ __( 'Cancel %s', 'gather-grove-booking' ), $row['class_name'] ) ),
					esc_html( $row['class_name'] ),
					esc_html( $row['time'] ),
					esc_html( $row['instructor_name'] ),
					esc_html( $row['location_name'] ),
					esc_html( (string) (int) $row['booked'] )
				);
			}
			Ui::table_close();
		}
		Ui::card_close();

		Ui::card_open( __( 'Confirm', 'gather-grove-booking' ) );
		printf(
			'<p><label><input type="checkbox" name="ack" value="1" required> %s</label></p>',
			esc_html( sprintf(
				/* translators: 1: new dates, 2: sessions back on, 3: sessions newly cancelled */
				__( 'Move this closure to %1$s: put %2$d sessions back on the schedule and cancel %3$d more.', 'gather-grove-booking' ),
				$new,
				count( $plan['reopen'] ),
				$counts['sessions']
			) )
		);
		printf(
			'<p class="submit"><button type="submit" name="do" value="apply" class="button button-primary">%s</button> <button type="submit" name="do" value="discard" class="button-link" formnovalidate>%s</button></p>',
			esc_html__( 'Change dates', 'gather-grove-booking' ),
			esc_html__( 'Keep the old dates', 'gather-grove-booking' )
		);
		Ui::card_close();
		echo '</form>';

		Ui::page_close();
	}

	public function handle_change_apply(): void {
		check_admin_referer( self::NONCE_CHANGE );
		if ( ! current_user_can( self::CAP_ACT ) ) {
			self::deny();
		}

		$id = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0;
		if ( 'discard' === sanitize_key( wp_unslash( $_POST['do'] ?? '' ) ) ) {
			ClosureService::discard_change( $id );
			wp_safe_redirect( self::url( [ 'view' => 'closure', 'id' => $id ] ) );
			exit;
		}
		if ( empty( $_POST['ack'] ) ) {
			wp_safe_redirect( self::url( [ 'view' => 'change_preview', 'id' => $id, 'gg_notice' => 'error_ack' ] ) );
			exit;
		}

		$candidates = isset( $_POST['candidates'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['candidates'] ) ) : [];
		$include    = isset( $_POST['include'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['include'] ) ) : [];
		$reopen_all = isset( $_POST['reopen_candidates'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['reopen_candidates'] ) ) : [];
		$reopen     = isset( $_POST['reopen'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['reopen'] ) ) : [];

		$result = ClosureService::apply_change(
			$id,
			array_values( array_diff( $candidates, $include ) ),
			array_values( array_diff( $reopen_all, $reopen ) ),
			get_current_user_id()
		);

		wp_safe_redirect( self::url( [
			'view'      => 'closure',
			'id'        => $id,
			'gg_notice' => $result['ok'] ? 'changed' : 'error_' . $result['error'],
			'gg_count'  => $result['reopened'],
		] ) );
		exit;
	}

	/**
	 * The dates, big, with how far off they are — a wrong month or year shows
	 * up here ("starts in 372 days") before anything is cancelled.
	 */
	private function render_when_banner( object $closure ): void {
		$days  = ClosureWindow::days_away( (string) $closure->start_local, (string) $closure->timezone, gmdate( 'Y-m-d H:i:s' ) );
		$label = ClosureWindow::label( (string) $closure->start_local, (string) $closure->end_local, (bool) $closure->all_day )
			. ', ' . substr( (string) $closure->start_local, 0, 4 );
		$odd   = $days < 0 || $days > 60;

		Ui::banner(
			$label . ' — ' . ClosureWindow::days_away_label( $days ) . ( $odd ? ' ' . __( 'Double-check these are the dates you mean.', 'gather-grove-booking' ) : '' ),
			$odd ? 'warning' : 'info',
			__( 'Dates', 'gather-grove-booking' )
		);
	}

	/** Progress for the running screen; also re-queues a stalled batch. */
	public function ajax_progress(): void {
		check_ajax_referer( self::NONCE_PROGRESS, 'nonce' );
		if ( ! current_user_can( self::CAP_VIEW ) && ! current_user_can( self::CAP_ACT ) ) {
			wp_send_json_error( [ 'message' => 'forbidden' ], 403 );
		}

		$id      = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0;
		$closure = Closure::find( $id );
		if ( null === $closure ) {
			wp_send_json_error( [ 'message' => 'not_found' ], 404 );
		}

		// Only someone who may run closures nudges one along: a stalled
		// batch is re-queued (no-op while one is queued or running), a
		// notify step stuck past ClosureService::STALE_MINUTES is finished.
		if ( current_user_can( self::CAP_ACT ) ) {
			if ( Closure::STATUS_RUNNING === $closure->status ) {
				ClosureService::schedule_batch( $id );
			} elseif ( Closure::STATUS_NOTIFYING === $closure->status ) {
				ClosureService::revive_stalled( $id );
			}
		}

		wp_send_json_success( Closure::progress( $id ) + [ 'status' => (string) ( Closure::find( $id )->status ?? '' ) ] );
	}

	// ── Pieces ───────────────────────────────────────────────────────────────

	private function render_steps( int $current ): void {
		$steps = [
			1 => __( 'Describe', 'gather-grove-booking' ),
			2 => __( 'When', 'gather-grove-booking' ),
			3 => __( 'What', 'gather-grove-booking' ),
			4 => __( 'Preview', 'gather-grove-booking' ),
			5 => __( 'Refunds & confirm', 'gather-grove-booking' ),
			6 => __( 'Progress', 'gather-grove-booking' ),
			7 => __( 'Result', 'gather-grove-booking' ),
		];
		// The form holds 1–3 and the preview 4–5: light the whole group.
		$group = $current <= 3 ? [ 1, 2, 3 ] : ( $current <= 5 ? [ 4, 5 ] : [ $current ] );

		echo '<ol class="gg-closure-steps">';
		foreach ( $steps as $n => $label ) {
			$class = in_array( $n, $group, true ) ? ' is-current' : ( $n < min( $group ) ? ' is-done' : '' );
			printf( '<li class="gg-closure-steps__step%s"%s>%s</li>', esc_attr( $class ), in_array( $n, $group, true ) ? ' aria-current="step"' : '', esc_html( $label ) );
		}
		echo '</ol>';
	}

	private function render_notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag set by our own redirects.
		$notice = isset( $_GET['gg_notice'] ) ? sanitize_key( wp_unslash( $_GET['gg_notice'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only count set by our own redirects.
		$count = isset( $_GET['gg_count'] ) ? absint( wp_unslash( $_GET['gg_count'] ) ) : 0;
		$map   = [
			'updated'            => [ __( 'Preview updated.', 'gather-grove-booking' ), 'success' ],
			'started'            => [ __( 'Sessions are being cancelled now; everyone is emailed once it is done.', 'gather-grove-booking' ), 'success' ],
			'retrying'           => [ __( 'Retrying the failed sessions.', 'gather-grove-booking' ), 'success' ],
			'lifted'             => [ __( 'Closure ended. Its cancelled classes stay cancelled.', 'gather-grove-booking' ), 'success' ],
			'lifted_reopened'    => [ sprintf( /* translators: %d: sessions back on */ _n( 'Closure ended. %d session is back on the schedule, and everyone who was booked has been emailed to book again.', 'Closure ended. %d sessions are back on the schedule, and everyone who was booked has been emailed to book again.', $count, 'gather-grove-booking' ), $count ), 'success' ],
			'changed'            => [ sprintf( /* translators: %d: sessions back on */ _n( 'Dates changed. %d session is back on the schedule (its people have been emailed); anything newly inside the dates is being cancelled now, and those people are emailed once it is done.', 'Dates changed. %d sessions are back on the schedule (their people have been emailed); anything newly inside the dates is being cancelled now, and those people are emailed once it is done.', $count, 'gather-grove-booking' ), $count ), 'success' ],
			'error_same'         => [ __( 'Those are the dates it already has.', 'gather-grove-booking' ), 'error' ],
			'error_no_change'    => [ __( 'Pick the new dates first.', 'gather-grove-booking' ), 'error' ],
			'error_title'        => [ __( 'Give the closure a title.', 'gather-grove-booking' ), 'error' ],
			'error_window'       => [ __( 'Check the dates and times — the closure has to end after it starts.', 'gather-grove-booking' ), 'error' ],
			'error_scope'        => [ __( 'Tick at least one location, room, class or instructor — or choose the whole studio.', 'gather-grove-booking' ), 'error' ],
			'error_ack'          => [ __( 'Tick the box to confirm first.', 'gather-grove-booking' ), 'error' ],
			'error_not_editable' => [ __( 'This closure has already been confirmed.', 'gather-grove-booking' ), 'error' ],
			'error_not_found'    => [ __( 'That closure no longer exists.', 'gather-grove-booking' ), 'error' ],
			'error_retry'        => [ __( 'There was nothing to retry.', 'gather-grove-booking' ), 'error' ],
			'error_lift'         => [ __( 'This closure cannot be ended while it is running.', 'gather-grove-booking' ), 'error' ],
		];
		if ( isset( $map[ $notice ] ) ) {
			Ui::banner( $map[ $notice ][0], $map[ $notice ][1] );
		}
	}

	private function scope_label( object $closure ): string {
		$scope = (array) $closure->scope;
		if ( 'all' === ( $scope['type'] ?? 'all' ) ) {
			$label = __( 'Whole studio', 'gather-grove-booking' );
		} else {
			$names = array_filter( array_map( static fn( int $id ): string => (string) get_the_title( $id ), (array) $scope['ids'] ) );
			$label = implode( ', ', array_slice( $names, 0, 4 ) ) . ( count( $names ) > 4 ? ' …' : '' );
		}
		if ( $closure->block_appointments ) {
			$label .= ' ' . __( '+ appointments', 'gather-grove-booking' );
		}
		return $label;
	}

	private function status_label( string $status ): string {
		$labels = [
			Closure::STATUS_DRAFT     => __( 'Draft', 'gather-grove-booking' ),
			Closure::STATUS_PREVIEWED => __( 'Previewed', 'gather-grove-booking' ),
			Closure::STATUS_RUNNING   => __( 'Cancelling…', 'gather-grove-booking' ),
			Closure::STATUS_NOTIFYING => __( 'Emailing…', 'gather-grove-booking' ),
			Closure::STATUS_DONE      => __( 'Done', 'gather-grove-booking' ),
			Closure::STATUS_FAILED    => __( 'Needs attention', 'gather-grove-booking' ),
			Closure::STATUS_LIFTED    => __( 'Ended', 'gather-grove-booking' ),
		];
		return $labels[ $status ] ?? ucfirst( $status );
	}

	private function status_variant( string $status ): string {
		$variants = [
			Closure::STATUS_DRAFT     => 'muted',
			Closure::STATUS_PREVIEWED => 'neutral',
			Closure::STATUS_RUNNING   => 'info',
			Closure::STATUS_NOTIFYING => 'info',
			Closure::STATUS_DONE      => 'success',
			Closure::STATUS_FAILED    => 'error',
			Closure::STATUS_LIFTED    => 'muted',
		];
		return $variants[ $status ] ?? 'neutral';
	}
}
