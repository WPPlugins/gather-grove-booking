<?php
declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\ClientDocument;

final class DocumentService {

	/**
	 * The document types a client folder accepts.
	 */
	public const ALLOWED_MIME_TYPES = [
		'application/pdf',
		'image/jpeg',
		'image/png',
		'image/gif',
		'image/webp',
		'application/msword',
		'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
		'text/plain',
	];

	/**
	 * Hard ceiling on a stored document, in bytes (10 MB).
	 */
	public const MAX_BYTES = 10 * 1024 * 1024;

	/**
	 * The single accept/reject decision for a client document.
	 *
	 * Deliberately pure — it takes an already-detected MIME type and byte size
	 * rather than a path, so both the browser-upload path and the server-side
	 * sideload path judge a document by exactly the same rules and cannot
	 * drift apart. Callers do their own I/O and pass the results in.
	 *
	 * @return array{ ok: bool, message: string }
	 */
	public static function judge_document( string $mime, int $size ): array {
		if ( '' === $mime || ! in_array( $mime, self::ALLOWED_MIME_TYPES, true ) ) {
			return [
				'ok'      => false,
				'message' => __( 'File type not allowed. Accepted: PDF, images, Word documents, plain text.', 'gather-grove-booking' ),
			];
		}

		if ( $size <= 0 ) {
			return [
				'ok'      => false,
				'message' => __( 'The file is empty.', 'gather-grove-booking' ),
			];
		}

		if ( $size > self::MAX_BYTES ) {
			return [
				'ok'      => false,
				'message' => __( 'File exceeds the 10 MB size limit.', 'gather-grove-booking' ),
			];
		}

		return [
			'ok'      => true,
			'message' => '',
		];
	}

	/**
	 * Returns the absolute path to the private storage root.
	 * Creates it with an .htaccess deny-all if it doesn't exist.
	 */
	public static function get_storage_root(): string {
		$root = self::get_configured_root();

		if ( ! is_dir( $root ) ) {
			wp_mkdir_p( $root );
		}

		self::harden( $root );

		return $root;
	}

	/**
	 * Writes the directory-deny files.
	 *
	 * Apache/LiteSpeed honour `.htaccess`; IIS honours `web.config`; **nginx
	 * honours neither**, which is why encryption at rest (DocumentCipher) is
	 * the layer that actually travels. These stay because on the servers that
	 * do read them the request is refused before PHP is involved — defence in
	 * depth, not the defence.
	 *
	 * Idempotent, and only touches disk when content differs, so this is cheap
	 * to call on every resolve.
	 */
	private static function harden( string $root ): void {
		$files = [
			'.htaccess'  => "# Gather Grove — client documents are served only through a\n"
				. "# permission-checked PHP endpoint. Direct HTTP access is denied.\n"
				. "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n"
				. "<IfModule !mod_authz_core.c>\n\tOrder allow,deny\n\tDeny from all\n</IfModule>\n",
			'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration>\n\t<system.webServer>\n"
				. "\t\t<authorization>\n\t\t\t<deny users=\"*\" />\n\t\t</authorization>\n"
				. "\t</system.webServer>\n</configuration>\n",
			'index.html' => '',
		];

		foreach ( $files as $name => $contents ) {
			$path = $root . '/' . $name;
			// phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged -- local path we own; an unreadable file simply falls through to the rewrite.
			if ( file_exists( $path ) && (string) @file_get_contents( $path ) === $contents ) {
				continue;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged -- as above.
			@file_put_contents( $path, $contents );
		}
	}

	/**
	 * Encrypts a stored file in place.
	 *
	 * A host without OpenSSL is NOT a failure: the document still stores, and
	 * `DocumentStorageHealth` reports the weaker posture rather than the
	 * upload silently failing for a studio who cannot do anything about it.
	 */
	private static function seal( string $absolute ): void {
		if ( ! DocumentCipher::is_available() ) {
			return;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_get_contents
		$plaintext = @file_get_contents( $absolute );
		if ( false === $plaintext || DocumentCipher::is_encrypted( $plaintext ) ) {
			return;
		}

		$envelope = DocumentCipher::encrypt( $plaintext );
		if ( is_wp_error( $envelope ) ) {
			return;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		@file_put_contents( $absolute, $envelope );
	}

	/**
	 * Returns a stored document's PLAINTEXT bytes.
	 *
	 * Files written before 1.90.0 are plaintext on disk and carry no envelope;
	 * `DocumentCipher::decrypt()` returns those unchanged, which is what lets
	 * encryption roll out without a migration having to run first.
	 *
	 * @return string|\WP_Error
	 */
	public static function read_plaintext( int $document_id ): string|\WP_Error {
		$doc = ClientDocument::find( $document_id );
		if ( null === $doc ) {
			return new \WP_Error( 'gg_document_not_found', __( 'Document not found.', 'gather-grove-booking' ) );
		}

		$path = self::get_client_dir( (int) $doc->client_id ) . '/' . $doc->filename;
		if ( ! is_file( $path ) ) {
			return new \WP_Error( 'gg_document_missing', __( 'File not found on disk.', 'gather-grove-booking' ) );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_get_contents
		$blob = @file_get_contents( $path );
		if ( false === $blob ) {
			return new \WP_Error( 'gg_document_unreadable', __( 'File could not be read.', 'gather-grove-booking' ) );
		}

		return DocumentCipher::decrypt( $blob );
	}

	/**
	 * Resolves where private documents are stored, without creating anything.
	 *
	 * ⚠️ The default lives under `wp-content/uploads/`, which every web server
	 * serves. The only thing that has ever kept those files private is an
	 * `.htaccess` deny — and **nginx ignores `.htaccess` entirely**, so on an
	 * nginx host (Cloudways and most managed WordPress hosting) a stored
	 * document is fetchable by anyone who has its URL. Filenames are UUIDv4 so
	 * they are not guessable, but an unguessable URL is obscurity, not
	 * authorisation: URLs leak through backups, logs, history and referrers.
	 *
	 * The default is deliberately UNCHANGED so no upgrade silently moves a
	 * studio's files out from under them. Instead a studio (or host) points
	 * storage somewhere outside the web root:
	 *
	 *   define( 'GATHER_GROVE_PRIVATE_DIR', '/home/site/private/gg-docs' );
	 *
	 * or via the `gather_grove/booking/private_storage_root` filter. Existing
	 * files are moved with `relocate_storage()`; because the DB stores only the
	 * relative UUID filename, relocation is a pure file move with no row
	 * rewrite. `DocumentStorageHealth` probes the resolved root over HTTP and
	 * tells the studio which of the two situations they are actually in.
	 */
	public static function get_configured_root(): string {
		// v1.0 rename: storage moved under `gather-grove-booking/` to match the
		// plugin's canonical namespace. Existing files are relocated once by
		// Upgrader::migrate_client_docs_path_v1(); DB filenames are relative
		// (UUID only) so no row rewrite is needed.
		$default = trailingslashit( wp_upload_dir()['basedir'] ) . 'gather-grove-booking/client-docs';

		$root = $default;
		if ( defined( 'GATHER_GROVE_PRIVATE_DIR' ) && is_string( GATHER_GROVE_PRIVATE_DIR ) && '' !== trim( GATHER_GROVE_PRIVATE_DIR ) ) {
			$root = untrailingslashit( trim( GATHER_GROVE_PRIVATE_DIR ) );
		}

		/**
		 * Filters the private client-document storage root.
		 *
		 * @param string $root    Resolved absolute path.
		 * @param string $default The uploads-relative default.
		 */
		$root = (string) apply_filters( 'gather_grove/booking/private_storage_root', $root, $default );

		return '' !== trim( $root ) ? untrailingslashit( trim( $root ) ) : $default;
	}

	/**
	 * True when the given path sits inside the web root, i.e. a web server may
	 * serve its contents directly regardless of what the plugin intends.
	 */
	public static function is_within_web_root( string $path ): bool {
		$real_path = realpath( $path );
		$real_root = realpath( ABSPATH );

		if ( false === $real_path || false === $real_root ) {
			// Unresolvable means we cannot prove it is outside — assume the
			// unsafe answer rather than reassuring a studio wrongly.
			return true;
		}

		// Plain string handling, deliberately: a check this consequential
		// should not depend on WordPress being loaded to give a right answer.
		// The trailing separator is what stops "/var/www/sitewide" reading as
		// a child of "/var/www/site".
		$real_path = rtrim( $real_path, '/\\' ) . '/';
		$real_root = rtrim( $real_root, '/\\' ) . '/';

		return 0 === strpos( $real_path, $real_root );
	}

	/**
	 * Moves every stored document from one root to another.
	 *
	 * The DB holds only the relative UUID filename, so this is a pure file
	 * move — no rows change, and a half-finished run leaves each individual
	 * document either fully at the old path or fully at the new one, never
	 * recorded in a place it is not.
	 *
	 * Each move is verified by md5 before the source is removed; a file that
	 * does not match is left in place and reported rather than deleted.
	 *
	 * @return array{ moved: int, skipped: int, failed: int, problems: string[] }
	 */
	public static function relocate_storage( string $from_root, string $to_root ): array {
		$report = [
			'moved'    => 0,
			'skipped'  => 0,
			'failed'   => 0,
			'problems' => [],
		];

		$from_root = untrailingslashit( $from_root );
		$to_root   = untrailingslashit( $to_root );

		if ( $from_root === $to_root ) {
			return $report;
		}

		global $wpdb;
		$table = \GatherGrove\Booking\Models\DbTables::client_documents();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, client_id, filename FROM %i", $table ));

		foreach ( (array) $rows as $row ) {
			$source = $from_root . '/' . (int) $row->client_id . '/' . $row->filename;
			$dest   = $to_root . '/' . (int) $row->client_id . '/' . $row->filename;

			if ( is_file( $dest ) && ! is_file( $source ) ) {
				++$report['skipped'];
				continue;
			}

			if ( ! is_file( $source ) ) {
				++$report['failed'];
				$report['problems'][] = sprintf( 'document %d: source missing (%s)', (int) $row->id, $source );
				continue;
			}

			$dest_dir = dirname( $dest );
			if ( ! is_dir( $dest_dir ) ) {
				wp_mkdir_p( $dest_dir );
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy -- local move between two server-side private dirs.
			if ( ! copy( $source, $dest ) ) {
				++$report['failed'];
				$report['problems'][] = sprintf( 'document %d: copy failed', (int) $row->id );
				continue;
			}

			if ( md5_file( $source ) !== md5_file( $dest ) ) {
				++$report['failed'];
				$report['problems'][] = sprintf( 'document %d: checksum mismatch after copy — source left in place', (int) $row->id );
				wp_delete_file( $dest );
				continue;
			}

			wp_delete_file( $source );
			++$report['moved'];
		}

		return $report;
	}

	/**
	 * Returns the absolute path to a specific client's folder.
	 * Creates it if it doesn't exist.
	 */
	public static function get_client_dir( int $client_id ): string {
		$dir = self::get_storage_root() . '/' . $client_id;
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		return $dir;
	}

	/**
	 * Handles a file upload from $_FILES and inserts a DB record.
	 *
	 * @param int    $client_id   gg_clients.id
	 * @param array  $file        Single entry from $_FILES
	 * @param string $label       Admin-supplied label
	 * @param int    $uploaded_by WP user ID of the uploader
	 *
	 * @return array{ success: bool, message: string, document_id: int }
	 */
	public static function upload( int $client_id, array $file, string $label, int $uploaded_by ): array {
		// Use wp_check_filetype_and_ext for server-side MIME validation.
		$ftype   = wp_check_filetype_and_ext( $file['tmp_name'], $file['name'] );
		$verdict = self::judge_document( (string) ( $ftype['type'] ?? '' ), (int) $file['size'] );
		if ( ! $verdict['ok'] ) {
			return [
				'success'     => false,
				'message'     => $verdict['message'],
				'document_id' => 0,
			];
		}

		$client_dir  = self::get_client_dir( $client_id );
		$ext         = pathinfo( $file['name'], PATHINFO_EXTENSION );
		$safe_ext    = strtolower( preg_replace( '/[^a-zA-Z0-9]/', '', $ext ) );
		$unique_name = wp_generate_uuid4() . ( $safe_ext ? '.' . $safe_ext : '' );

		// Move the upload through WordPress's own handler (which performs the
		// is_uploaded_file() check + the safe move internally) rather than
		// calling move_uploaded_file() directly. The upload_dir filter
		// redirects the destination into our private client-docs directory
		// (deliberately outside the Media Library — rule 75), and the
		// unique_filename_callback forces our UUID filename.
		require_once ABSPATH . 'wp-admin/includes/file.php';

		$redirect_upload_dir = static function ( array $dirs ) use ( $client_dir ): array {
			$dirs['path']   = $client_dir;
			$dirs['url']    = ''; // Never served via a URL — DocumentService::stream() only.
			$dirs['subdir'] = '';
			return $dirs;
		};
		add_filter( 'upload_dir', $redirect_upload_dir );

		$moved = wp_handle_upload(
			$file,
			[
				'test_form'                => false,
				'unique_filename_callback' => static function () use ( $unique_name ): string {
					return $unique_name;
				},
			]
		);

		remove_filter( 'upload_dir', $redirect_upload_dir );

		if ( ! is_array( $moved ) || isset( $moved['error'] ) || empty( $moved['file'] ) ) {
			return [
				'success'     => false,
				'message'     => __( 'Could not save the file. Please try again.', 'gather-grove-booking' ),
				'document_id' => 0,
			];
		}

		// wp_handle_upload() may append a numeric suffix on a name clash;
		// use the basename it actually wrote.
		$unique_name = basename( $moved['file'] );

		// Encrypt at rest before the row exists, so a document is never
		// recorded as stored while still readable off the disk.
		self::seal( $moved['file'] );

		$doc_id = ClientDocument::create(
			$client_id,
			$unique_name,
			sanitize_file_name( $file['name'] ),
			$label,
			$ftype['type'],
			(int) $file['size'],
			$uploaded_by
		);

		return [
			'success'     => true,
			'message'     => __( 'File uploaded successfully.', 'gather-grove-booking' ),
			'document_id' => $doc_id,
		];
	}

	/**
	 * Stores a document that already exists on the server, rather than one
	 * arriving from a browser upload.
	 *
	 * `upload()` routes through `wp_handle_upload()`, which enforces
	 * `is_uploaded_file()` — correct for an HTTP upload, but it means a file
	 * the server itself produced or already holds can never go through it.
	 * Anything generated in-process (a rendered agreement PDF) or seeded from
	 * disk (a handbook issued to every member) needs this path instead.
	 *
	 * The source is COPIED, never moved: callers routinely sideload one
	 * canonical file to many clients, so the caller keeps ownership of the
	 * source and is responsible for cleaning up a temporary one.
	 *
	 * @param int    $client_id     gg_clients.id
	 * @param string $path          Absolute path to a readable source file.
	 * @param string $original_name Display filename shown to staff; falls back
	 *                              to the source basename when blank.
	 * @param string $label         Admin-supplied label.
	 * @param int    $uploaded_by   WP user ID to attribute the document to.
	 *
	 * @return array{ success: bool, message: string, document_id: int }
	 */
	public static function sideload( int $client_id, string $path, string $original_name, string $label, int $uploaded_by ): array {
		$fail = static function ( string $message ): array {
			return [
				'success'     => false,
				'message'     => $message,
				'document_id' => 0,
			];
		};

		if ( $client_id <= 0 ) {
			return $fail( __( 'A client is required.', 'gather-grove-booking' ) );
		}

		if ( '' === $path || ! is_file( $path ) || ! is_readable( $path ) ) {
			return $fail( __( 'The source file could not be read.', 'gather-grove-booking' ) );
		}

		$original_name = sanitize_file_name( '' !== $original_name ? $original_name : basename( $path ) );
		if ( '' === $original_name ) {
			return $fail( __( 'The source file has no usable name.', 'gather-grove-booking' ) );
		}

		// MIME is detected from the FILE's contents; the display name only
		// supplies the extension that has to agree with it.
		$ftype   = wp_check_filetype_and_ext( $path, $original_name );
		$size    = (int) filesize( $path );
		$verdict = self::judge_document( (string) ( $ftype['type'] ?? '' ), $size );
		if ( ! $verdict['ok'] ) {
			return $fail( $verdict['message'] );
		}

		$client_dir  = self::get_client_dir( $client_id );
		$safe_ext    = strtolower( (string) preg_replace( '/[^a-zA-Z0-9]/', '', pathinfo( $original_name, PATHINFO_EXTENSION ) ) );
		$unique_name = wp_generate_uuid4() . ( '' !== $safe_ext ? '.' . $safe_ext : '' );
		$destination = $client_dir . '/' . $unique_name;

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy -- copying into our own private client-docs dir; WP_Filesystem offers no advantage for a local server-side copy and wp_handle_upload() rejects non-uploaded files by design.
		if ( ! copy( $path, $destination ) ) {
			return $fail( __( 'Could not save the file. Please try again.', 'gather-grove-booking' ) );
		}

		// Encrypt at rest. Note $size stays the PLAINTEXT length — it is what
		// the studio is shown and what the download reports, and the envelope
		// adds a fixed 32 bytes that mean nothing to a reader.
		self::seal( $destination );

		$doc_id = ClientDocument::create(
			$client_id,
			$unique_name,
			$original_name,
			$label,
			(string) $ftype['type'],
			$size,
			$uploaded_by
		);

		if ( $doc_id <= 0 ) {
			// Never leave a file on disk with no row pointing at it — it would
			// be invisible to the UI and impossible to delete through it.
			wp_delete_file( $destination );
			return $fail( __( 'Could not record the document. Please try again.', 'gather-grove-booking' ) );
		}

		return [
			'success'     => true,
			'message'     => __( 'File stored successfully.', 'gather-grove-booking' ),
			'document_id' => $doc_id,
		];
	}

	/**
	 * Encrypts documents that were stored before 1.90.0.
	 *
	 * Not run automatically on upgrade. It rewrites every stored file, and a
	 * studio deserves to choose when that happens — the same reasoning that
	 * kept 1.89.0 from auto-relocating. Nothing depends on it: a plaintext
	 * file is still read correctly, because `DocumentCipher::decrypt()`
	 * returns a non-envelope unchanged.
	 *
	 * Each file is verified by decrypting the envelope back and comparing it
	 * to what was on disk BEFORE the original is overwritten — a file is never
	 * replaced by something that does not read back identically.
	 *
	 * @return array{ encrypted: int, already: int, failed: int, problems: string[] }
	 */
	public static function encrypt_existing(): array {
		$report = [
			'encrypted' => 0,
			'already'   => 0,
			'failed'    => 0,
			'problems'  => [],
		];

		if ( ! DocumentCipher::is_available() ) {
			$report['problems'][] = 'OpenSSL is not available on this server; nothing was changed.';
			return $report;
		}

		global $wpdb;
		$table = \GatherGrove\Booking\Models\DbTables::client_documents();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, client_id, filename FROM %i", $table ));

		foreach ( (array) $rows as $row ) {
			$path = self::get_client_dir( (int) $row->client_id ) . '/' . $row->filename;

			if ( ! is_file( $path ) ) {
				++$report['failed'];
				$report['problems'][] = sprintf( 'document %d: file missing', (int) $row->id );
				continue;
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_get_contents
			$plaintext = @file_get_contents( $path );
			if ( false === $plaintext ) {
				++$report['failed'];
				$report['problems'][] = sprintf( 'document %d: unreadable', (int) $row->id );
				continue;
			}

			if ( DocumentCipher::is_encrypted( $plaintext ) ) {
				++$report['already'];
				continue;
			}

			$envelope = DocumentCipher::encrypt( $plaintext );
			if ( is_wp_error( $envelope ) ) {
				++$report['failed'];
				$report['problems'][] = sprintf( 'document %d: %s', (int) $row->id, $envelope->get_error_message() );
				continue;
			}

			// Prove the round trip BEFORE destroying the only readable copy.
			$check = DocumentCipher::decrypt( $envelope );
			if ( is_wp_error( $check ) || $check !== $plaintext ) {
				++$report['failed'];
				$report['problems'][] = sprintf( 'document %d: round-trip check failed — left as-is', (int) $row->id );
				continue;
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			if ( false === @file_put_contents( $path, $envelope ) ) {
				++$report['failed'];
				$report['problems'][] = sprintf( 'document %d: write failed', (int) $row->id );
				continue;
			}

			++$report['encrypted'];
		}

		return $report;
	}

	/**
	 * Streams a document to the browser after capability check.
	 * Dies on failure. Never call this without first verifying
	 * current_user_can( 'gg_manage_bookings' ).
	 */
	public static function stream( int $document_id ): void {
		$doc = ClientDocument::find( $document_id );
		if ( null === $doc ) {
			wp_die( esc_html__( 'Document not found.', 'gather-grove-booking' ) );
		}

		// Read + decrypt rather than readfile(): since 1.90.0 the bytes on
		// disk are AES-256-GCM ciphertext, so the file's own size is the
		// ENVELOPE's size and streaming it raw would send the caller noise.
		$plaintext = self::read_plaintext( $document_id );
		if ( is_wp_error( $plaintext ) ) {
			wp_die( esc_html( $plaintext->get_error_message() ) );
		}

		$mime = $doc->file_type ?: 'application/octet-stream';

		// Clean any output buffers before streaming.
		while ( ob_get_level() ) {
			ob_end_clean();
		}

		header( 'Content-Type: ' . $mime );
		header( 'Content-Disposition: inline; filename="' . rawurlencode( $doc->original_name ) . '"' );
		header( 'Content-Length: ' . strlen( $plaintext ) );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Cache-Control: private, no-store' );
		echo $plaintext; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- raw file bytes streamed to php://output with an explicit Content-Type; escaping would corrupt the document.
		exit;
	}

	/**
	 * Deletes a document record and its file from disk.
	 * Returns true on success.
	 */
	public static function delete( int $document_id ): bool {
		$doc = ClientDocument::find( $document_id );
		if ( null === $doc ) {
			return false;
		}

		$path = self::get_client_dir( (int) $doc->client_id ) . '/' . $doc->filename;
		if ( file_exists( $path ) ) {
			wp_delete_file( $path );
		}

		return ClientDocument::delete( $document_id );
	}
}
