<?php
/**
 * Handler: normalise `wp_register_ability_args` input schemas.
 *
 * @package SdAiAgent
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace SdAiAgent\Infrastructure\WordPress\Abilities;

use SdAiAgent\Abilities\AbstractAbility;
use SdAiAgent\Abilities\ToolCapabilities;
use SdAiAgent\Core\Settings;
use SdAiAgent\Infrastructure\Schema\EmptyJsonObject;
use SdAiAgent\Infrastructure\Schema\SchemaNormalizer;
use XWP\DI\Decorators\Filter;
use XWP\DI\Decorators\Handler;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Intercepts every `wp_register_ability()` call and forces a well-formed
 * JSON Schema draft-2020-12 object on `input_schema`, so third-party
 * abilities that register `input_schema => []` (or omit the key entirely)
 * don't blow up Anthropic / OpenAI / Ollama tool-use validators downstream.
 *
 * Runs at the default priority so it applies before the core Abilities API
 * instantiates the {@see \WP_Ability} object.
 */
#[Handler(
	container: 'sd-ai-agent',
	context: Handler::CTX_GLOBAL,
	strategy: Handler::INIT_IMMEDIATELY,
)]
final class AbilitySchemaFilter {

	/**
	 * Normalise the `input_schema` entry on the ability registration args.
	 *
	 * Missing `input_schema` is backfilled with a permissive empty-object
	 * schema so downstream LLM validators never see a bare array.
	 *
	 * On WordPress 7.2+, mapped first-party abilities also receive their static
	 * core-capability anchors. The permission callback remains in place for
	 * compatibility and input-specific checks.
	 *
	 * @param array<string,mixed> $args         Ability registration args.
	 * @param string              $ability_name Namespaced ability name.
	 * @return array<string,mixed> Args with a draft-2020-12-compatible input_schema.
	 */
	#[Filter( tag: 'wp_register_ability_args', priority: 10 )]
	public function normalize_ability_args( array $args, string $ability_name = '' ): array {
		if (
			! isset( $args['category'] )
			&& isset( $args['ability_class'] )
			&& is_string( $args['ability_class'] )
			&& is_a( $args['ability_class'], AbstractAbility::class, true )
		) {
			$args['category'] = 'sd-ai-agent';
		}

		if ( ! isset( $args['input_schema'] ) ) {
			$args['input_schema'] = array(
				'type'       => 'object',
				'properties' => new EmptyJsonObject(),
			);
		} else {
			$args['input_schema'] = SchemaNormalizer::normalize( $args['input_schema'] );
		}

		if (
			'' !== $ability_name
			&& str_starts_with( $ability_name, 'sd-ai-agent/' )
			&& method_exists( \WP_Ability::class, 'get_required_capabilities' )
			&& ! $this->is_public_chat_ability( $ability_name )
		) {
			$capabilities = ToolCapabilities::resolve_declared_core_caps( $ability_name );
			if ( ! empty( $capabilities ) ) {
				$args['required_capabilities'] = $capabilities;
			}
		}

		return $args;
	}

	/**
	 * Whether an ability can be exposed to anonymous public chat.
	 *
	 * Static core capability declarations would reject anonymous callers before
	 * the existing public-chat permission path runs. Registration happens on
	 * every request, so the saved allowlist is resolved alongside the ability.
	 *
	 * @param string $ability_name Namespaced ability name.
	 */
	private function is_public_chat_ability( string $ability_name ): bool {
		$settings = get_option( Settings::OPTION_NAME, array() );
		$allowed  = is_array( $settings ) && isset( $settings['public_chat_allowed_abilities'] ) && is_array( $settings['public_chat_allowed_abilities'] )
			? $settings['public_chat_allowed_abilities']
			: array();

		$allowed[] = 'sd-ai-agent/knowledge-search';
		$allowed   = array_map( 'sanitize_text_field', array_filter( $allowed, 'is_string' ) );

		return in_array( $ability_name, $allowed, true );
	}
}
