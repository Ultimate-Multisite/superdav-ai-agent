<?php

declare(strict_types=1);
/**
 * Customer-safe summaries for low-level background-job failures.
 *
 * @package SdAiAgent\Core
 * @license GPL-2.0-or-later
 */

namespace SdAiAgent\Core;

use SdAiAgent\Abilities\OptionsAbilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Removes technical and secret-bearing fragments before job data is exposed.
 */
final class JobErrorSanitizer {

	/** Default maximum length for a customer-visible runtime value. */
	public const DEFAULT_MAX_LENGTH = 180;

	/**
	 * Return a compact, customer-safe summary, or an empty string when redaction
	 * removes all useful content.
	 */
	public static function sanitize( string $detail, int $max_length = self::DEFAULT_MAX_LENGTH ): string {
		$detail = trim( wp_strip_all_tags( $detail ) );
		if ( '' === $detail ) {
			return '';
		}

		foreach ( OptionsAbilities::get_secret_read_blocklist() as $secret_option ) {
			if ( preg_match( '/\b' . preg_quote( $secret_option, '/' ) . '\b/i', $detail ) ) {
				return '';
			}
		}

		$detail = preg_replace( '/#[0-9]+\s+[^;]+/', '[stack_trace]', $detail ) ?? $detail;
		$detail = preg_replace( '#\b(?:/[^\s;:]+){2,}(?::[0-9]+)?#', '[path]', $detail ) ?? $detail;
		$detail = preg_replace( '#\b[A-Za-z]:\\\\[^\s;]+#', '[path]', $detail ) ?? $detail;
		$detail = preg_replace( '/\b(?:api[_-]?key|token|secret|password|credential|authorization)\s*[:=]\s*[^\s;]+/i', '[redacted_credential]', $detail ) ?? $detail;
		$detail = preg_replace( '/\bsk-[A-Za-z0-9_-]{8,}\b/', '[redacted_token]', $detail ) ?? $detail;
		$detail = preg_replace( '/\b[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}\b/', '[redacted_email]', $detail ) ?? $detail;
		$detail = sanitize_text_field( $detail );
		$detail = preg_replace( '/\s+/', ' ', $detail ) ?? $detail;
		$detail = trim( $detail );

		if ( '' === $detail || preg_match( '/^\[(?:path|stack_trace|redacted_credential|redacted_token|redacted_email)\]$/', $detail ) ) {
			return '';
		}

		$max_length = max( 1, $max_length );
		if ( strlen( $detail ) > $max_length ) {
			$detail = substr( $detail, 0, max( 1, $max_length - 3 ) ) . '...';
		}

		return $detail;
	}

	/**
	 * Sanitize a customer-facing assistant reply while keeping its formatting.
	 *
	 * `sanitize()` targets one-line failure text, so it rewrites URL paths to
	 * `[path]` and flattens every newline. Both destroy a normal answer (links
	 * lose their path and closing bracket, lists collapse into one paragraph).
	 * This variant removes markup, secret-bearing options and credential-like
	 * strings, but leaves URLs, email addresses, line breaks and Markdown intact.
	 *
	 * @param string $reply      Assistant reply text.
	 * @param int    $max_length Maximum length in characters.
	 * @return string Safe reply, or an empty string when it must be withheld.
	 */
	public static function sanitize_reply( string $reply, int $max_length = 12000 ): string {
		$reply = trim( wp_strip_all_tags( $reply ) );
		if ( '' === $reply ) {
			return '';
		}

		foreach ( OptionsAbilities::get_secret_read_blocklist() as $secret_option ) {
			if ( preg_match( '/\b' . preg_quote( $secret_option, '/' ) . '\b/i', $reply ) ) {
				return '';
			}
		}

		$reply = preg_replace( '/\b(?:api[_-]?key|token|secret|password|credential|authorization)\s*[:=]\s*[^\s;]+/i', '[redacted_credential]', $reply ) ?? $reply;
		$reply = preg_replace( '/\bsk-[A-Za-z0-9_-]{8,}\b/', '[redacted_token]', $reply ) ?? $reply;

		// Normalise line endings and cap blank-line runs, but keep paragraphs and lists.
		$reply = str_replace( array( "\r\n", "\r" ), "\n", $reply );
		$reply = preg_replace( '/[ \t]+\n/', "\n", $reply ) ?? $reply;
		$reply = preg_replace( '/\n{3,}/', "\n\n", $reply ) ?? $reply;
		$reply = trim( $reply );

		$max_length = max( 1, $max_length );
		if ( mb_strlen( $reply ) > $max_length ) {
			$reply = mb_substr( $reply, 0, max( 1, $max_length - 3 ) ) . '...';
		}

		return $reply;
	}
}
