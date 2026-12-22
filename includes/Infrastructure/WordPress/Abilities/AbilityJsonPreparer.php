<?php
/**
 * Progressive-enhancement wrapper for WordPress 7.2 ability JSON preparation.
 *
 * @package SdAiAgent
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace SdAiAgent\Infrastructure\WordPress\Abilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Prepares successful ability results for JSON transports.
 *
 * WordPress 7.2 added `wp_prepare_json_value_for_client()` so empty values
 * declared as `type: object` serialize as `{}` instead of `[]`. Core's own
 * AI Client resolver and the Abilities REST controller apply it; custom
 * transports (our resolver subclass, the `ability-call` dispatcher, and the
 * MCP controller) must do the same to keep result shapes consistent.
 *
 * On WordPress 7.0/7.1 the helper does not exist and results pass through
 * unchanged, matching the previous behaviour.
 */
final class AbilityJsonPreparer {

	/**
	 * Whether the running WordPress supports schema-aware JSON preparation.
	 */
	public static function is_supported(): bool {
		return function_exists( 'wp_prepare_json_value_for_client' );
	}

	/**
	 * Prepare a successful ability result using the ability's output schema.
	 *
	 * Errors must stay on the caller's error path; `WP_Error` values are
	 * returned untouched. Results with no declared output schema also pass
	 * through unchanged.
	 *
	 * @param mixed       $result  Result returned by `WP_Ability::execute()`.
	 * @param \WP_Ability $ability Ability that produced the result.
	 * @return mixed Result prepared for JSON encoding.
	 */
	public static function prepare_result( $result, \WP_Ability $ability ) {
		if ( is_wp_error( $result ) || ! self::is_supported() ) {
			return $result;
		}

		$schema = $ability->get_output_schema();
		if ( empty( $schema ) ) {
			return $result;
		}

		return \wp_prepare_json_value_for_client( $result, $schema );
	}
}
