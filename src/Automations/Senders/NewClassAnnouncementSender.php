<?php
/**
 * Sender for new_class_announcement automations.
 *
 * Scheduled by ClassListener when a `ggrove_class` post transitions to
 * publish, one row per active client (client with a confirmed/attended
 * booking in the last 60 days). The intent is "people who are engaged
 * right now want to know about new offerings" — sending to every
 * historical client would feel spammy.
 *
 * Skipped at dispatch when the class has been unpublished between
 * schedule and dispatch (1h batched delay gives studios that grace
 * window).
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Automations\Senders;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;

final class NewClassAnnouncementSender extends AutomationSender {

	private string $recipient_email = '';
	private string $client_name     = '';
	private ?int   $user_id         = null;
	private string $studio_name     = '';
	private string $class_name      = '';
	private string $class_url       = '';
	private string $class_summary   = '';
	private int    $class_id        = 0;

	protected function load_context(): bool {
		$client_id = (int) ( $this->row->client_id ?? 0 );
		$class_id  = (int) ( $this->row->related_id ?? 0 );
		if ( $client_id <= 0 || $class_id <= 0 ) {
			return false;
		}
		$this->class_id = $class_id;
		$this->label_class_id = $class_id;

		// Class must still be published.
		$class_post = get_post( $class_id );
		if ( ! $class_post || 'publish' !== $class_post->post_status ) {
			return false;
		}
		$this->class_name = (string) $class_post->post_title;
		$this->class_url  = (string) get_permalink( $class_post );

		// Short summary — class description meta if available, else nothing.
		$summary = (string) get_post_meta( $class_id, 'gg_class_description', true );
		if ( '' === $summary && ! empty( $class_post->post_excerpt ) ) {
			$summary = (string) $class_post->post_excerpt;
		}
		$this->class_summary = wp_trim_words( wp_strip_all_tags( $summary ), 30, '…' );

		$client = $this->resolve_client( $client_id );
		if ( null === $client ) {
			return false;
		}

		$this->recipient_email = $client['email'];
		$this->client_name     = $client['name'];
		$this->user_id         = $client['user_id'];
		$this->studio_name     = (string) SettingsManager::get( 'branding.studio_name', (string) get_bloginfo( 'name' ) );

		return true;
	}

	public function get_recipient(): string {
		return $this->recipient_email;
	}

	protected function get_recipient_user_id(): ?int {
		return $this->user_id;
	}

	protected function get_related_id(): int {
		return $this->class_id;
	}

	protected function get_related_type(): string {
		return 'class';
	}

	protected function get_subject(): string {
		return $this->template_subject(
			'new_class_announcement',
			sprintf(
				/* translators: %s: class name */
				__( "We just added a new {class_label_singular_lower}: %s", 'gather-grove-booking' ),
				$this->class_name
			),
			$this->tokens()
		);
	}

	protected function get_content(): string {
		$tokens   = $this->tokens();
		$intro    = $this->template_intro( 'new_class_announcement', $tokens );
		$fallback = sprintf(
			/* translators: 1: client name 2: class name */
			__( "Hi %1\$s — we just added %2\$s to the schedule. Spots are filling up, so grab one if it sounds like your kind of {class_label_singular_lower}.", 'gather-grove-booking' ),
			$this->client_name,
			$this->class_name
		);

		$details = [];
		if ( '' !== $this->class_summary ) {
			$details[] = [ 'label' => __( 'About', 'gather-grove-booking' ), 'value' => $this->class_summary ];
		}

		return $this->get_template( 'automation-generic.php', [
			'heading'   => $this->template_heading( 'new_class_announcement', __( 'Something new on the schedule', 'gather-grove-booking' ), $tokens ),
			'intro'     => '' !== $intro ? $intro : $this->replace_tokens( $fallback, $tokens ),
			'details'   => $details,
			'cta_label' => $this->template_cta_label( 'new_class_announcement', __( 'See the {class_label_singular_lower}', 'gather-grove-booking' ), $tokens ),
			'cta_url'   => $this->template_cta_url( 'new_class_announcement', $this->class_url ),
			'extra_info' => $this->template_extra_info( 'new_class_announcement', '', $tokens ),
			'signoff'   => $this->template_signoff( 'new_class_announcement', '', $tokens ),
		] );
	}

	/**
	 * @return array<string, string>
	 */
	private function tokens(): array {
		return [
			'{client_name}'   => $this->client_name,
			'{class_name}'    => $this->class_name,
			'{class_url}'     => $this->class_url,
			'{class_summary}' => $this->class_summary,
			'{studio_name}'   => $this->studio_name,
		];
	}
}
