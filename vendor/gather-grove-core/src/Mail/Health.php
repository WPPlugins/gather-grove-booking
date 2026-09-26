<?php
/**
 * Whether the site's email needs the studio's attention.
 *
 * @package GatherGrove\Core\Mail
 */

declare( strict_types=1 );

namespace GatherGrove\Core\Mail;

use GatherGrove\Core\Mail\Webhooks\PostmarkWebhooks;

defined( 'ABSPATH' ) || exit;

/**
 * The one question the menu, the card and the dashboard all ask.
 *
 * 🔑 Answered from what the connection already stores (the last refusal, the
 * last webhook check), never by calling the provider: this runs on every admin
 * page load to decide whether to show a count on the menu.
 *
 * ⚠ **Only real problems count.** A studio that has not started setup has
 * nothing wrong; an unfinished setup is shown on the card, not as an alarm on
 * every screen. The alarm is for mail that was working and has stopped.
 *
 * @since 0.64.2
 */
final class Health {

	public function __construct( private readonly Connection $connection = new Connection() ) {}

	/**
	 * The problems, in plain language. Empty when all is well.
	 *
	 * @return array<int, string>
	 */
	public function problems(): array {
		$all      = $this->connection->all();
		$problems = array();

		if ( $this->connection->routes_all_mail() && '' !== (string) $all['last_error'] ) {
			$problems[] = sprintf(
				/* translators: %s: the provider's own reason. */
				__( 'An email from your site was refused: %s', 'gather-grove-core' ),
				(string) $all['last_error']
			);
		}

		if ( $this->connection->is_verified() ) {
			foreach ( (array) ( $all['webhooks'] ?? array() ) as $stream => $status ) {
				$state = (string) ( $status['state'] ?? '' );

				if ( in_array( $state, array( PostmarkWebhooks::STATE_FAILED, PostmarkWebhooks::STATE_MISSING, PostmarkWebhooks::STATE_STALE ), true ) ) {
					$problems[] = sprintf(
						/* translators: %s: a message stream name, e.g. "outbound". */
						__( 'Delivery reports are not coming in for the %s stream. Open Email delivery and choose Repair.', 'gather-grove-core' ),
						(string) $stream
					);
				}
			}
		}

		return $problems;
	}

	/**
	 * The count for a menu bubble.
	 */
	public function count(): int {
		return count( $this->problems() );
	}
}
