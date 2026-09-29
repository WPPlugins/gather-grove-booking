<?php
declare( strict_types=1 );

namespace GatherGrove\Booking\PostTypes;

defined( 'ABSPATH' ) || exit;

final class WaiverPostType {

	public const POST_TYPE = 'ggrove_waiver';

	/** Who a waiver concerns. Stored in `gg_waiver_applies_to`. */
	public const APPLIES_EVERYONE     = 'everyone';
	public const APPLIES_PARTICIPANTS = 'participants';

	/**
	 * Who this waiver concerns — the single reader, so the editor, the portal
	 * and the compliance screen cannot disagree.
	 *
	 * Unset (every waiver that existed before this option) reads as
	 * `everyone`, which is exactly what those waivers did, so no migration and
	 * no behaviour change on upgrade. Anything unrecognised reads as `everyone`
	 * too: the wider scope is the safe direction to fail in, since it can only
	 * ever show someone a waiver they did not need, never hide one they did.
	 */
	public static function applies_to( int $waiver_id ): string {
		$stored = (string) get_post_meta( $waiver_id, 'gg_waiver_applies_to', true );

		return self::APPLIES_PARTICIPANTS === $stored
			? self::APPLIES_PARTICIPANTS
			: self::APPLIES_EVERYONE;
	}

	public function init(): void {
		add_action( 'init', [ $this, 'register' ], 10 );
		add_action( 'add_meta_boxes', [ $this, 'add_meta_boxes' ] );
		add_action( 'save_post_' . self::POST_TYPE, [ $this, 'save_meta' ] );
		add_filter( 'use_block_editor_for_post_type', [ $this, 'disable_block_editor' ], 10, 2 );
		add_filter( 'wp_insert_post_empty_content', [ $this, 'allow_empty_content' ], 10, 2 );
		// Runs before save_post_{type}, while the pre-save content is still in
		// hand — save_meta() needs to know whether the TEXT changed.
		add_action( 'post_updated', [ $this, 'note_content_change' ], 10, 3 );
		add_action( 'admin_notices', [ $this, 'render_text_changed_notice' ] );
	}

	/**
	 * Waiver ids whose body text changed in THIS request (post_updated →
	 * save_meta hand-off).
	 *
	 * @var array<int, true>
	 */
	private static array $content_changed = [];

	/**
	 * The version a save should store.
	 *
	 * 🚨 An empty Version box used to become today's date, which is a NEW
	 * version — so clearing the box by accident silently invalidated every
	 * signature on file and sent the whole roster back through the gate. Only
	 * a deliberately typed new version should force re-signing (1.188.0):
	 * blank keeps the version the waiver already has, and only a waiver with
	 * no version at all (a brand-new one) is stamped with today's date.
	 */
	public static function resolve_version( string $submitted, string $previous ): string {
		$submitted = trim( $submitted );
		if ( '' !== $submitted ) {
			return $submitted;
		}

		$previous = trim( $previous );

		return '' !== $previous ? $previous : gmdate( 'Y-m-d' );
	}

	/**
	 * @param int      $post_id
	 * @param \WP_Post $post_after
	 * @param \WP_Post $post_before
	 */
	public function note_content_change( $post_id, $post_after, $post_before ): void {
		if ( ! $post_after instanceof \WP_Post || ! $post_before instanceof \WP_Post || self::POST_TYPE !== $post_after->post_type ) {
			return;
		}

		if ( trim( (string) $post_after->post_content ) !== trim( (string) $post_before->post_content ) ) {
			self::$content_changed[ (int) $post_id ] = true;
		}
	}

	/** Transient key for the per-user "text changed, version kept" notice. */
	private static function notice_key(): string {
		return 'gather_grove_waiver_text_notice_' . get_current_user_id();
	}

	/**
	 * "You changed the waiver text but kept version X." Shown once, on the
	 * screen the save lands on. Deliberately a notice and not a forced bump:
	 * fixing a typo is exactly when a studio should NOT make everyone re-sign,
	 * so the choice stays theirs — it just stops being an invisible one.
	 */
	public function render_text_changed_notice(): void {
		$notice = get_transient( self::notice_key() );
		if ( ! is_array( $notice ) ) {
			return;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( null === $screen || self::POST_TYPE !== ( $screen->post_type ?? '' ) ) {
			return;
		}

		delete_transient( self::notice_key() );

		printf(
			'<div class="notice notice-warning is-dismissible"><p>%s</p></div>',
			esc_html(
				sprintf(
					/* translators: %s: the waiver's version string */
					__( 'You changed the waiver text but kept version %s. Existing signatures stay valid. Bump the version to make everyone re-sign.', 'gather-grove-booking' ),
					(string) ( $notice['version'] ?? '' )
				)
			)
		);
	}

	public function register(): void {
		register_post_type( self::POST_TYPE, [
			'labels'              => [
				'name'               => __( 'Waivers', 'gather-grove-booking' ),
				'singular_name'      => __( 'Waiver', 'gather-grove-booking' ),
				'add_new_item'       => __( 'Add New Waiver', 'gather-grove-booking' ),
				'edit_item'          => __( 'Edit Waiver', 'gather-grove-booking' ),
			],
			'public'              => false,
			'show_ui'             => true,
			'show_in_menu'        => false,
			'show_in_nav_menus'   => true,
			'show_in_rest'        => false,
			'supports'            => [ 'title', 'editor' ],
			'capability_type'     => 'post',
			'map_meta_cap'        => true,
			// Rule 169: one GG cap owns editing, not core edit_posts.
			'capabilities'        => \GatherGrove\Booking\Capabilities::post_type_capabilities( self::POST_TYPE ),
		] );
	}

	public function disable_block_editor( bool $use, string $post_type ): bool {
		if ( self::POST_TYPE === $post_type ) {
			return false;
		}
		return $use;
	}

	public function allow_empty_content( bool $empty, array $postarr ): bool {
		if ( isset( $postarr['post_type'] ) && self::POST_TYPE === $postarr['post_type'] ) {
			return false;
		}
		return $empty;
	}

	public function add_meta_boxes(): void {
		add_meta_box(
			'gg_waiver_settings',
			__( 'Waiver Settings', 'gather-grove-booking' ),
			[ $this, 'render_meta_box' ],
			self::POST_TYPE,
			'side',
			'high'
		);
	}

	public function render_meta_box( \WP_Post $post ): void {
		$version        = get_post_meta( $post->ID, 'gg_waiver_version', true ) ?: '';
		$valid_for_days = get_post_meta( $post->ID, 'gg_waiver_valid_for_days', true );
		$active         = get_post_meta( $post->ID, 'gg_waiver_active', true );
		$active         = ( '' === $active ) ? '1' : $active;
		$form_uuid      = get_post_meta( $post->ID, 'gg_waiver_form_uuid', true ) ?: '';
		$form_page_url  = get_post_meta( $post->ID, 'gg_waiver_form_page_url', true ) ?: '';
		$is_form_backed = '' !== $form_uuid;
		$applies_to     = self::applies_to( $post->ID );

		wp_nonce_field( 'gather_grove_waiver_meta_' . $post->ID, 'gg_waiver_meta_nonce' );
		?>
		<p>
			<label for="gg_waiver_version"><strong><?php esc_html_e( 'Version', 'gather-grove-booking' ); ?></strong></label><br>
			<input type="text" id="gg_waiver_version" name="gg_waiver_version"
				   value="<?php echo esc_attr( $version ); ?>"
				   placeholder="<?php echo esc_attr( gmdate( 'Y-m-d' ) ); ?>"
				   style="width:100%;">
			<span class="description">
				<?php
				// Say what a version bump actually costs. On a plain waiver it is
				// one click for the signer; on a form-backed one it is the whole
				// form again, which is right for a real revision and punitive for
				// fixing a typo. A studio that learns this by watching families
				// re-answer twenty questions has learned it too late.
				echo $is_form_backed
					? esc_html__( 'Change this to require everyone to re-sign. Because this waiver is signed by completing a form, re-signing means filling the whole form in again — leave the version alone when correcting a typo.', 'gather-grove-booking' )
					: esc_html__( 'Change this to require all clients to re-sign. Leave it as it is (or blank) to keep existing signatures valid.', 'gather-grove-booking' );
				?>
			</span>
		</p>
		<p>
			<label for="gg_waiver_valid_for_days"><strong><?php esc_html_e( 'Valid For (days)', 'gather-grove-booking' ); ?></strong></label><br>
			<input type="number" id="gg_waiver_valid_for_days" name="gg_waiver_valid_for_days"
				   value="<?php echo esc_attr( $valid_for_days ?? '' ); ?>"
				   min="1" style="width:100%;">
			<span class="description"><?php esc_html_e( 'Leave blank = sign once, valid forever.', 'gather-grove-booking' ); ?></span>
		</p>
		<p>
			<label for="gg_waiver_applies_to"><strong><?php esc_html_e( 'Applies to', 'gather-grove-booking' ); ?></strong></label><br>
			<select id="gg_waiver_applies_to" name="gg_waiver_applies_to" style="width:100%;">
				<option value="everyone" <?php selected( self::APPLIES_EVERYONE, $applies_to ); ?>>
					<?php esc_html_e( 'Everyone with an account', 'gather-grove-booking' ); ?>
				</option>
				<option value="participants" <?php selected( self::APPLIES_PARTICIPANTS, $applies_to ); ?>>
					<?php esc_html_e( 'Participants only', 'gather-grove-booking' ); ?>
				</option>
			</select>
			<span class="description">
				<?php esc_html_e( 'On a family account, "Participants only" stops asking a parent for a copy of their own when they book for their children and never attend themselves. They still keep signing on each child\'s behalf. If that parent ever books a place for themselves, this waiver is asked for at checkout as usual.', 'gather-grove-booking' ); ?>
			</span>
		</p>
		<p>
			<label>
				<input type="checkbox" name="gg_waiver_active" value="1"
					<?php checked( '1', $active ); ?>>
				<?php esc_html_e( 'Active', 'gather-grove-booking' ); ?>
			</label>
		</p>

		<hr>

		<p>
			<strong><?php esc_html_e( 'Sign by completing a form', 'gather-grove-booking' ); ?></strong><br>
			<span class="description">
				<?php esc_html_e( 'Optional. A waiver on its own shows your text and takes one signature. If what people agree to needs answers — initials beside each clause, consent choices, a child\'s details — build it in Gather Grove Forms and name it here. People then fill the form in right inside checkout, and the booking carries on when they submit it.', 'gather-grove-booking' ); ?>
			</span>
		</p>
		<p>
			<label for="gg_waiver_form_uuid"><strong><?php esc_html_e( 'Form ID', 'gather-grove-booking' ); ?></strong></label><br>
			<input type="text" id="gg_waiver_form_uuid" name="gg_waiver_form_uuid"
				   value="<?php echo esc_attr( $form_uuid ); ?>"
				   placeholder="<?php esc_attr_e( 'Leave blank for a normal waiver', 'gather-grove-booking' ); ?>"
				   style="width:100%;">
		</p>
		<p>
			<label for="gg_waiver_form_page_url"><strong><?php esc_html_e( 'Form page', 'gather-grove-booking' ); ?></strong></label><br>
			<input type="url" id="gg_waiver_form_page_url" name="gg_waiver_form_page_url"
				   value="<?php echo esc_attr( $form_page_url ); ?>"
				   placeholder="https://" style="width:100%;">
			<span class="description"><?php esc_html_e( 'Optional — used only for emailed reminder links and the member portal. Checkout shows the form itself.', 'gather-grove-booking' ); ?></span>
		</p>
		<?php
		// Fail loudly in the editor rather than quietly at checkout (#308): a
		// form waiver that cannot be shown BLOCKS every booking that needs it.
		if ( $is_form_backed ) {
			foreach ( self::form_warnings( $form_uuid ) as $warning ) {
				echo '<p class="notice notice-warning" style="padding:6px 10px;margin:0 0 6px;">' . esc_html( $warning ) . '</p>';
			}
		}
	}

	/**
	 * What is wrong with a waiver's form for inline checkout, as staff-facing
	 * sentences ([] = nothing). Payment → checkout refuses the form; redirect →
	 * checkout ignores it (the booking carries on instead); Forms off / form
	 * missing → checkout blocks.
	 *
	 * @return string[]
	 */
	public static function form_warnings( string $form_uuid ): array {
		if ( '' === $form_uuid ) {
			return [];
		}

		if ( ! \GatherGrove\Booking\Services\FormsBridge::inline_supported() ) {
			return [ \GatherGrove\Booking\Services\FormsBridge::status_label( \GatherGrove\Booking\Services\FormsBridge::STATUS_FORMS_UNAVAILABLE ) ];
		}

		$traits = \GatherGrove\Booking\Services\FormsBridge::form_traits( $form_uuid );
		if ( null === $traits ) {
			return [ \GatherGrove\Booking\Services\FormsBridge::status_label( \GatherGrove\Booking\Services\FormsBridge::STATUS_FORMS_UNAVAILABLE ) ];
		}

		$warnings = [];
		if ( ! $traits['exists'] ) {
			$warnings[] = \GatherGrove\Booking\Services\FormsBridge::status_label( \GatherGrove\Booking\Services\FormsBridge::STATUS_FORM_MISSING );
		}
		if ( $traits['payment'] ) {
			$warnings[] = \GatherGrove\Booking\Services\FormsBridge::status_label( \GatherGrove\Booking\Services\FormsBridge::STATUS_FORM_TAKES_PAYMENT );
		}
		if ( $traits['redirect'] ) {
			$warnings[] = __( 'The form sends people to another page when they finish. Inside checkout that redirect is skipped and the booking carries on — make sure nothing important lives on that page.', 'gather-grove-booking' );
		}

		return $warnings;
	}

	public function save_meta( int $post_id ): void {
		if ( ! isset( $_POST['gg_waiver_meta_nonce'] ) ) {
			return;
		}
		if ( ! wp_verify_nonce(
			sanitize_text_field( wp_unslash( $_POST['gg_waiver_meta_nonce'] ) ),
			'gather_grove_waiver_meta_' . $post_id
		) ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}

		$previous_version = (string) get_post_meta( $post_id, 'gg_waiver_version', true );
		$version          = self::resolve_version(
			sanitize_text_field( wp_unslash( $_POST['gg_waiver_version'] ?? '' ) ),
			$previous_version
		);
		update_post_meta( $post_id, 'gg_waiver_version', $version );

		if ( isset( self::$content_changed[ $post_id ] ) && '' !== $previous_version && $version === $previous_version ) {
			set_transient( self::notice_key(), [ 'post_id' => $post_id, 'version' => $version ], 5 * MINUTE_IN_SECONDS );
		}
		unset( self::$content_changed[ $post_id ] );

		$valid_for_days = isset( $_POST['gg_waiver_valid_for_days'] ) && '' !== $_POST['gg_waiver_valid_for_days']
			? absint( $_POST['gg_waiver_valid_for_days'] )
			: null;
		if ( null === $valid_for_days ) {
			delete_post_meta( $post_id, 'gg_waiver_valid_for_days' );
		} else {
			update_post_meta( $post_id, 'gg_waiver_valid_for_days', $valid_for_days );
		}

		// Only the narrowing value is ever stored; `everyone` deletes the key so
		// the absent-meta default and an explicit choice of the default are the
		// same state on disk, and there is one answer to "what does this waiver
		// say" rather than two that happen to agree.
		$applies_to = sanitize_key( wp_unslash( $_POST['gg_waiver_applies_to'] ?? '' ) );
		if ( self::APPLIES_PARTICIPANTS === $applies_to ) {
			update_post_meta( $post_id, 'gg_waiver_applies_to', self::APPLIES_PARTICIPANTS );
		} else {
			delete_post_meta( $post_id, 'gg_waiver_applies_to' );
		}

		$active = isset( $_POST['gg_waiver_active'] ) ? '1' : '0';
		update_post_meta( $post_id, 'gg_waiver_active', $active );

		// Form-as-Waiver. Both keys are DELETED rather than stored empty when
		// cleared, so `get_post_meta()` answers '' either way and there is one
		// representation of "this is an ordinary waiver".
		$form_uuid = sanitize_text_field( wp_unslash( $_POST['gg_waiver_form_uuid'] ?? '' ) );
		if ( '' === $form_uuid ) {
			delete_post_meta( $post_id, 'gg_waiver_form_uuid' );
		} else {
			update_post_meta( $post_id, 'gg_waiver_form_uuid', $form_uuid );
		}

		$form_page_url = esc_url_raw( wp_unslash( $_POST['gg_waiver_form_page_url'] ?? '' ) );
		if ( '' === $form_page_url ) {
			delete_post_meta( $post_id, 'gg_waiver_form_page_url' );
		} else {
			update_post_meta( $post_id, 'gg_waiver_form_page_url', $form_page_url );
		}
	}
}
