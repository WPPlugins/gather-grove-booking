<?php
/**
 * Contract for the Zoom REST API client.
 *
 * Exists so ZoomMeetingService can be unit-tested against a fake — the
 * suite mocks interfaces only, never concrete classes (CLAUDE.md rule 145,
 * PHPUnit-vs-final constraint). Production code uses {@see ZoomClient}.
 *
 * @package GatherGrove\Booking\Services\Zoom
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services\Zoom;

defined( 'ABSPATH' ) || exit;

interface ZoomClientInterface {

	/**
	 * Whether Account ID + Client ID + Client Secret are all present.
	 */
	public function is_configured(): bool;

	/**
	 * Creates a meeting under the given host user.
	 *
	 * POST /v2/users/{email}/meetings
	 *
	 * @param string               $host_email Zoom user the meeting belongs to.
	 * @param array<string, mixed> $payload    Zoom meeting payload (topic, type,
	 *                                         start_time, duration, settings, …).
	 *
	 * @return array<string, mixed>|\WP_Error Decoded Zoom meeting object
	 *                                        (id, join_url, …) or WP_Error.
	 */
	public function create_meeting( string $host_email, array $payload ): array|\WP_Error;

	/**
	 * Updates an existing meeting.
	 *
	 * PATCH /v2/meetings/{id}
	 *
	 * @param string               $meeting_id Zoom meeting id.
	 * @param array<string, mixed> $payload    Fields to change.
	 *
	 * @return true|\WP_Error True on success (2xx), WP_Error otherwise.
	 */
	public function update_meeting( string $meeting_id, array $payload ): bool|\WP_Error;

	/**
	 * Deletes a meeting. A 404 (already gone) is treated as success.
	 *
	 * DELETE /v2/meetings/{id}
	 *
	 * @param string $meeting_id Zoom meeting id.
	 *
	 * @return true|\WP_Error True on success or 404, WP_Error otherwise.
	 */
	public function delete_meeting( string $meeting_id ): bool|\WP_Error;
}
