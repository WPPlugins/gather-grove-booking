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

	/**
	 * Fetches a meeting. Used for the host's start link: Zoom's `start_url`
	 * embeds a short-lived host token (ZAK), so it is read fresh at click
	 * time rather than stored.
	 *
	 * GET /v2/meetings/{id}
	 *
	 * @param string $meeting_id Zoom meeting id.
	 *
	 * @return array<string, mixed>|\WP_Error Decoded Zoom meeting object
	 *                                        (id, start_url, join_url, …) or WP_Error.
	 */
	public function get_meeting( string $meeting_id ): array|\WP_Error;

	/**
	 * Fetches a meeting's cloud recordings (its most recent run).
	 *
	 * GET /v2/meetings/{id}/recordings
	 *
	 * A meeting with no recording (none made, still processing, or deleted)
	 * answers WP_Error `gg_zoom_recording_not_found` with status 404.
	 *
	 * @param string $meeting_id Zoom meeting id.
	 *
	 * @return array<string, mixed>|\WP_Error Decoded recording object
	 *                                        (share_url, recording_play_passcode,
	 *                                        recording_files, …) or WP_Error.
	 */
	public function get_recordings( string $meeting_id ): array|\WP_Error;
}
