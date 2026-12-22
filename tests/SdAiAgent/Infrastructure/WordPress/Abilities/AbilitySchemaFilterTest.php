<?php

declare(strict_types=1);
/**
 * Tests for the central ability registration filter.
 *
 * @package SdAiAgent\Tests\Infrastructure\WordPress\Abilities
 * @license GPL-2.0-or-later
 */

namespace SdAiAgent\Tests\Infrastructure\WordPress\Abilities;

use SdAiAgent\Abilities\GetThemesAbility;
use SdAiAgent\Core\Settings;
use SdAiAgent\Infrastructure\Schema\EmptyJsonObject;
use SdAiAgent\Infrastructure\WordPress\Abilities\AbilitySchemaFilter;
use WP_Ability;
use WP_UnitTestCase;

final class AbilitySchemaFilterTest extends WP_UnitTestCase {

	/** First-party class registrations receive the category core validates before instantiation. */
	public function test_first_party_ability_class_receives_plugin_category(): void {
		$result = ( new AbilitySchemaFilter() )->normalize_ability_args(
			array(
				'ability_class' => GetThemesAbility::class,
			)
		);

		$this->assertSame( 'sd-ai-agent', $result['category'] );
		$this->assertSame( 'object', $result['input_schema']['type'] );
		$this->assertInstanceOf( EmptyJsonObject::class, $result['input_schema']['properties'] );
	}

	/** Explicit categories and unrelated registrations remain under caller control. */
	public function test_filter_preserves_explicit_and_third_party_categories(): void {
		$filter = new AbilitySchemaFilter();

		$explicit = $filter->normalize_ability_args(
			array(
				'ability_class' => GetThemesAbility::class,
				'category'      => 'custom-category',
			)
		);
		$this->assertSame( 'custom-category', $explicit['category'] );

		$third_party = $filter->normalize_ability_args(
			array(
				'ability_class' => WP_Ability::class,
			)
		);
		$this->assertArrayNotHasKey( 'category', $third_party );
	}

	/** WordPress 7.2 receives mapped static caps while callbacks remain untouched. */
	public function test_filter_declares_mapped_required_capabilities_on_wordpress_72(): void {
		$result = ( new AbilitySchemaFilter() )->normalize_ability_args(
			array( 'permission_callback' => '__return_true' ),
			'sd-ai-agent/list-users'
		);

		if ( method_exists( WP_Ability::class, 'get_required_capabilities' ) ) {
			$this->assertSame( array( 'list_users' ), $result['required_capabilities'] );

			$ability = new GetThemesAbility(
				'sd-ai-agent/get-themes',
				( new AbilitySchemaFilter() )->normalize_ability_args( array(), 'sd-ai-agent/get-themes' )
			);
			$this->assertSame( array( 'edit_theme_options' ), $ability->get_required_capabilities() );
		} else {
			$this->assertArrayNotHasKey( 'required_capabilities', $result );
		}
		$this->assertSame( '__return_true', $result['permission_callback'] );
	}

	/** Public-chat, unmapped, and explicit opt-out abilities stay callback-only. */
	public function test_filter_does_not_declare_caps_for_callback_only_abilities(): void {
		$filter = new AbilitySchemaFilter();

		foreach ( array( 'sd-ai-agent/knowledge-search', 'sd-ai-agent/report-inability', 'sd-ai-agent/unmapped' ) as $ability_name ) {
			$result = $filter->normalize_ability_args( array(), $ability_name );
			$this->assertArrayNotHasKey( 'required_capabilities', $result, $ability_name );
		}
	}

	/** The saved anonymous allowlist takes precedence over a mapped declaration. */
	public function test_filter_excludes_saved_public_chat_abilities(): void {
		$previous = get_option( Settings::OPTION_NAME, null );
		update_option(
			Settings::OPTION_NAME,
			array( 'public_chat_allowed_abilities' => array( ' sd-ai-agent/list-users ' ) )
		);

		try {
			$result = ( new AbilitySchemaFilter() )->normalize_ability_args( array(), 'sd-ai-agent/list-users' );
			$this->assertArrayNotHasKey( 'required_capabilities', $result );
		} finally {
			if ( null === $previous ) {
				delete_option( Settings::OPTION_NAME );
			} else {
				update_option( Settings::OPTION_NAME, $previous );
			}
		}
	}
}
