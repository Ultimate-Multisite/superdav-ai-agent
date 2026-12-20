<?php
/**
 * Test case for the rewritten ToolDiscovery auto-discovery layer.
 *
 * @package SdAiAgent
 * @subpackage Tests
 * @license GPL-2.0-or-later
 */

namespace SdAiAgent\Tests\Tools;

use SdAiAgent\Abilities\ToolCapabilities;
use SdAiAgent\Core\IdenticalFailureTracker;
use SdAiAgent\Core\RolePermissions;
use SdAiAgent\Core\ToolPermissionResolver;
use SdAiAgent\Tools\AbilityUsageTracker;
use SdAiAgent\Tools\ToolDiscovery;
use WP_UnitTestCase;

class ToolDiscoveryTest extends WP_UnitTestCase {

	private int $admin_id = 0;

	/**
	 * Ability ids registered via {@see self::register_test_ability()} during a
	 * test, so tear_down can unregister them and prevent bleed-over.
	 *
	 * @var string[]
	 */
	private array $registered_test_abilities = [];

	/**
	 * Ability category slugs registered via {@see self::ensure_test_category()}
	 * during a test, so tear_down can unregister them and prevent bleed-over.
	 *
	 * @var string[]
	 */
	private array $registered_test_categories = [];

	public function set_up(): void {
		parent::set_up();
		AbilityUsageTracker::reset();
		ToolDiscovery::reset_schema_cache();
		ToolDiscovery::reset_keyword_search_state();
		IdenticalFailureTracker::reset();

		// Most abilities require admin caps in their permission callbacks.
		$this->admin_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $this->admin_id );
		grant_super_admin( $this->admin_id );
	}

	public function tear_down(): void {
		ToolDiscovery::clear_anonymous_allowed_abilities();

		// Clean up any abilities registered during the test BEFORE the parent
		// teardown removes the user / filter context they depend on.
		if ( function_exists( 'wp_unregister_ability' ) ) {
			foreach ( $this->registered_test_abilities as $ability_id ) {
				wp_unregister_ability( $ability_id );
			}
		}
		$this->registered_test_abilities = [];

		// Unregister any test categories we created, after the abilities that
		// referenced them are gone.
		if ( function_exists( 'wp_unregister_ability_category' ) ) {
			foreach ( $this->registered_test_categories as $category_slug ) {
				wp_unregister_ability_category( $category_slug );
			}
		}
		$this->registered_test_categories = [];

		parent::tear_down();
		remove_all_filters( 'sd_ai_agent_ability_usage_instructions' );
		remove_all_filters( 'sd_ai_agent_ability_usage_instructions_for' );
		AbilityUsageTracker::reset();
		ToolDiscovery::reset_schema_cache();
		ToolDiscovery::reset_keyword_search_state();
		IdenticalFailureTracker::reset();
		delete_option( RolePermissions::OPTION_NAME );
	}

	/**
	 * Register a test ability under the `wp_abilities_api_init` hook context.
	 *
	 * WordPress 6.9+ requires {@see wp_register_ability()} to be called from
	 * within `wp_abilities_api_init`. The registry init action fires lazily
	 * and only once per request, so by the time set_up() runs it has already
	 * fired and an add_action() callback would never be invoked. WP core's own
	 * test suite (`tests/phpunit/tests/abilities-api/wpRegisterAbility.php`)
	 * works around this by pushing the hook name onto $wp_current_filter to
	 * satisfy the hook-context check, then popping it afterwards. We do the
	 * same and remember the id so tear_down() can clean up.
	 *
	 * WP 6.9 also rejects an ability whose `category` slug is not registered
	 * via {@see wp_register_ability_category()}, returning null silently from
	 * the registry. The helper therefore lazy-registers the referenced
	 * category before registering the ability.
	 *
	 * @param string              $name Ability id (namespaced or bare).
	 * @param array<string,mixed> $args Ability registration args.
	 */
	private function register_test_ability( string $name, array $args ): void {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			$this->fail( 'wp_register_ability() is not available — Abilities API is not loaded.' );
		}

		if ( isset( $args['category'] ) && is_string( $args['category'] ) ) {
			$this->ensure_test_category( $args['category'] );
		}

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Standard WordPress hook stack global.
		global $wp_current_filter;
		$wp_current_filter[] = 'wp_abilities_api_init';

		try {
			wp_register_ability( $name, $args );
		} finally {
			array_pop( $wp_current_filter );
		}

		$this->registered_test_abilities[] = $name;
	}

	/**
	 * Lazily register an ability category for the current test.
	 *
	 * WP 6.9 enforces that categories are registered on the
	 * `wp_abilities_api_categories_init` hook, mirroring the constraint on
	 * `wp_register_ability()`. We satisfy the hook-context check the same way
	 * as {@see self::register_test_ability()} and track the slug so tear_down
	 * can unregister it.
	 *
	 * @param string $slug Category slug used by a test ability.
	 */
	private function ensure_test_category( string $slug ): void {
		if ( ! function_exists( 'wp_register_ability_category' ) || ! function_exists( 'wp_has_ability_category' ) ) {
			return;
		}

		if ( wp_has_ability_category( $slug ) ) {
			return;
		}

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Standard WordPress hook stack global.
		global $wp_current_filter;
		$wp_current_filter[] = 'wp_abilities_api_categories_init';

		try {
			wp_register_ability_category(
				$slug,
				[
					'label'       => 'Test Category ' . $slug,
					'description' => 'Auto-registered by ToolDiscoveryTest for ' . $slug,
				]
			);
		} finally {
			array_pop( $wp_current_filter );
		}

		$this->registered_test_categories[] = $slug;
	}

	// ── tier_1_for_run ────────────────────────────────────────────────

	/** The compatibility bridge runs prepared category checks on the current site's database. */
	public function test_category_database_check_executes_discovered_read_only_ability(): void {
		$search = ToolDiscovery::handle_ability_search( [ 'query' => 'database' ] );
		$this->assertContains( 'sd-ai-agent/db-query', array_column( $search['results'], 'id' ) );

		$taxonomy = 'sd_agent_test_product_cat';
		register_taxonomy( $taxonomy, 'post', [ 'hierarchical' => true ] );
		try {
			$term = wp_insert_term( 'Category check fixture', $taxonomy );
			$this->assertIsArray( $term );
			$input = [
				'ability'   => 'sd-ai-agent/db-query',
				'arguments' => [
					'sql'    => 'SELECT COUNT(*) AS orphan_categories FROM {prefix}term_taxonomy AS child LEFT JOIN {prefix}term_taxonomy AS parent ON parent.term_id = child.parent AND parent.taxonomy = child.taxonomy WHERE child.taxonomy = %s AND child.parent <> 0 AND parent.term_id IS NULL',
					'params' => [ $taxonomy ],
				],
			];
			$result = ToolDiscovery::handle_ability_call( $input );
			$this->assertIsArray( $result );
			$this->assertTrue( $result['success'], (string) wp_json_encode( $result ) );
			$this->assertSame( '0', (string) $result['result']['rows'][0]['orphan_categories'] );

			// Corrupt only the isolated fixture, never a live category.
			global $wpdb;
			$wpdb->update( $wpdb->term_taxonomy, [ 'parent' => 999999 ], [ 'term_taxonomy_id' => $term['term_taxonomy_id'] ] );
			$result = ToolDiscovery::handle_ability_call( $input );
			$this->assertIsArray( $result );
			$this->assertTrue( $result['success'], (string) wp_json_encode( $result ) );
			$this->assertSame( '1', (string) $result['result']['rows'][0]['orphan_categories'] );
			$this->assertStringContainsString( $wpdb->term_taxonomy, $result['result']['query'] );
			$this->assertSame( $this->admin_id, get_current_user_id() );
		} finally {
			unregister_taxonomy( $taxonomy );
		}
	}

	/**
	 * Chat roles can use the meta-tools, but search only offers abilities they can run.
	 *
	 * Without ability-search/ability-call a non-admin agent cannot reach
	 * editing abilities outside its preloaded tool list.
	 */
	public function test_chat_role_meta_tools_list_only_runnable_abilities(): void {
		// As on a live site, the per-tool capabilities exist on the administrator role.
		ToolCapabilities::register_capabilities( [ 'sd-ai-agent/update-post', 'sd-ai-agent/list-options' ] );

		// The category manifest the agent sees follows the same gate.
		$gated = 'test-plugin/manifest-capability-gate';
		$this->register_test_ability(
			$gated,
			[
				'label'               => 'Manifest Capability Gate',
				'description'         => 'Test ability for manifest capability filtering.',
				'category'            => 'manifest-capability-gate',
				'execute_callback'    => static fn(): array => [],
				'permission_callback' => static fn(): bool => true,
			]
		);
		ToolCapabilities::register_capabilities( [ $gated ] );
		$this->assertStringContainsString( 'manifest-capability-gate', ToolDiscovery::build_manifest_section(), 'administrators see the category' );

		$editor = self::factory()->user->create( [ 'role' => 'editor' ] );
		wp_set_current_user( $editor );
		$this->assertStringNotContainsString( 'manifest-capability-gate', ToolDiscovery::build_manifest_section() );
		$this->assertTrue( RolePermissions::current_user_has_chat_access() );
		$this->assertTrue( ToolDiscovery::can_use_meta_tools() );

		// The per-tool layer is granted to administrators only, so editors see no sd-ai-agent tools.
		$ids = array_column( ToolDiscovery::handle_ability_search( [ 'query' => 'select:sd-ai-agent/update-post,sd-ai-agent/list-options' ] )['results'] ?? [], 'id' );
		$this->assertNotContains( 'sd-ai-agent/list-options', $ids );
		$this->assertNotContains( 'sd-ai-agent/update-post', $ids );

		// A host granting the per-tool layer exposes what the editor's own capabilities allow.
		$grant = static function ( array $allcaps, array $caps ): array {
			foreach ( $caps as $cap ) {
				if ( str_starts_with( (string) $cap, 'sd_ai_agent_tool_' ) ) {
					$allcaps[ $cap ] = true;
				}
			}
			return $allcaps;
		};
		add_filter( 'user_has_cap', $grant, 10, 2 );
		try {
			$ids = array_column( ToolDiscovery::handle_ability_search( [ 'query' => 'select:sd-ai-agent/update-post,sd-ai-agent/list-options' ] )['results'] ?? [], 'id' );
			$this->assertContains( 'sd-ai-agent/update-post', $ids );
			$this->assertNotContains( 'sd-ai-agent/list-options', $ids, 'manage_options abilities stay hidden' );
		} finally {
			remove_filter( 'user_has_cap', $grant, 10 );
		}

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );
		$this->assertFalse( ToolDiscovery::can_use_meta_tools() );
	}

	/** Core-only catalogs must not manufacture a database executor. */
	public function test_category_database_check_without_companion_is_unavailable(): void {
		wp_unregister_ability( 'sd-ai-agent/db-query' );
		try {
			$search = ToolDiscovery::handle_ability_search( [ 'query' => 'sd-ai-agent/db-query' ] );
			$this->assertNotContains( 'sd-ai-agent/db-query', array_column( $search['results'], 'id' ) );
			$this->assertNotContains( 'sd-ai-agent/db-query', ToolDiscovery::tier_1_for_run() );
			$result = ToolDiscovery::handle_ability_call( [ 'ability' => 'sd-ai-agent/db-query', 'arguments' => [ 'sql' => 'SELECT 1' ] ] );
			$this->assertIsArray( $result );
			$this->assertFalse( $result['success'] );
		} finally {
			// Restore only test registration, not plugin activation or user privileges.
			global $wp_current_filter;
			$wp_current_filter[] = 'wp_abilities_api_init';
			try {
				\SdAiAgent\Abilities\DatabaseAbilities::register_abilities();
			} finally {
				array_pop( $wp_current_filter );
			}
		}
	}

	/** A registered database tool still cannot execute as a denied current user. */
	public function test_category_database_check_denied_profile_cannot_execute(): void {
		$user_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		wp_set_current_user( $user_id );
		$result = ToolDiscovery::handle_ability_call( [ 'ability' => 'sd-ai-agent/db-query', 'arguments' => [ 'sql' => 'SELECT 1' ] ] );
		$this->assertWPError( $result );
		$this->assertSame( $user_id, get_current_user_id() );
	}

	public function test_tier_1_always_includes_meta_tools(): void {
		$tier_1 = ToolDiscovery::tier_1_for_run();

		$this->assertContains( 'sd-ai-agent/ability-search', $tier_1 );
		$this->assertContains( 'sd-ai-agent/ability-call', $tier_1 );
	}

	public function test_tier_1_includes_compact_cold_start_tools(): void {
		$tier_1 = ToolDiscovery::tier_1_for_run();

		$this->assertContains( 'sd-ai-agent/ability-search', $tier_1 );
		$this->assertContains( 'sd-ai-agent/ability-call', $tier_1 );
		$this->assertContains( 'sd-ai-agent/memory-save', $tier_1 );
		$this->assertContains( 'sd-ai-agent/memory-list', $tier_1 );
		$this->assertContains( 'sd-ai-agent/skill-load', $tier_1 );
		$this->assertContains( 'sd-ai-agent/knowledge-search', $tier_1 );
		$this->assertContains( 'sd-ai-agent/site-health-summary', $tier_1 );
		$this->assertContains( 'sd-ai-agent/detect-fresh-install', $tier_1 );
		$this->assertContains( 'sd-ai-agent/list-posts', $tier_1 );
		$this->assertContains( 'sd-ai-agent/get-post', $tier_1 );
		$this->assertContains( 'sd-ai-agent/create-post', $tier_1 );
	}

	/** WordPress 7.2 core content querying is promoted when registered. */
	public function test_tier_1_includes_registered_core_content_query(): void {
		if ( ! function_exists( 'wp_has_ability' ) ) {
			$this->markTestSkipped( 'wp_has_ability() is unavailable.' );
		}

		if ( ! wp_has_ability( 'core/content-query' ) ) {
			$this->register_test_ability(
				'core/content-query',
				array(
					'label'               => 'Query Content',
					'description'         => 'Query content with exact filters.',
					'category'            => 'core',
					'meta'                => array( 'mcp' => array( 'public' => false ) ),
					'execute_callback'    => '__return_true',
					'permission_callback' => '__return_true',
				)
			);
		}

		$this->assertContains( 'core/content-query', ToolDiscovery::tier_1_for_run() );
	}

	/** Core settings discovery honours the core ability's own capability gate. */
	public function test_core_settings_get_is_hidden_when_permission_callback_denies_user(): void {
		if ( ! function_exists( 'wp_has_ability' ) ) {
			$this->markTestSkipped( 'wp_has_ability() is unavailable.' );
		}

		if ( wp_has_ability( 'core/settings-get' ) ) {
			$this->markTestSkipped( 'Use WordPress core integration coverage for its registered settings ability.' );
		}

		$this->register_test_ability(
			'core/settings-get',
			array(
				'label'               => 'Get Settings',
				'description'         => 'Read registered settings.',
				'category'            => 'core',
				'meta'                => array( 'mcp' => array( 'public' => false ) ),
				'execute_callback'    => '__return_true',
				'permission_callback' => static fn(): bool => current_user_can( 'manage_options' ),
			)
		);

		$subscriber_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $subscriber_id );

		$result = ToolDiscovery::handle_ability_search( array( 'query' => 'select:core/settings-get' ) );
		$this->assertNotContains( 'core/settings-get', array_column( $result['results'], 'id' ) );
	}

	public function test_fresh_tier_1_schema_payload_stays_within_budget(): void {
		$tier_1 = ToolDiscovery::tier_1_for_run();
		$payload = array();

		foreach ( wp_get_abilities() as $ability ) {
			if ( ! $ability instanceof \WP_Ability || ! in_array( $ability->get_name(), $tier_1, true ) ) {
				continue;
			}

			// @phpstan-ignore-next-line — get_output_schema() exists at runtime in WP 7.0.
			$payload[] = array(
				'name'          => $ability->get_name(),
				'label'         => $ability->get_label(),
				'description'   => $ability->get_description(),
				'input_schema'  => $ability->get_input_schema(),
				'output_schema' => $ability->get_output_schema(),
			);
		}

		$encoded = wp_json_encode( $payload );
		$this->assertIsString( $encoded );
		$this->assertLessThanOrEqual( 25000, strlen( $encoded ) );
	}

	public function test_tier_1_defers_large_editing_schemas_to_ability_search(): void {
		$tier_1 = ToolDiscovery::tier_1_for_run();

		$this->assertNotContains( 'sd-ai-agent/update-template-part', $tier_1 );
		$this->assertNotContains( 'sd-ai-agent/update-blocks', $tier_1 );
	}

	public function test_tier_1_omits_wp_cli_when_ability_is_not_registered(): void {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Test isolates the Abilities API registry mutation.
		global $_wp_ability_registry;
		$ability_registry_backup = isset( $_wp_ability_registry ) ? $_wp_ability_registry : null;

		try {
			if ( function_exists( 'wp_unregister_ability' ) && function_exists( 'wp_get_abilities' ) ) {
				foreach ( wp_get_abilities() as $ability ) {
					if ( $ability instanceof \WP_Ability && 'wp-cli/execute' === $ability->get_name() ) {
						wp_unregister_ability( 'wp-cli/execute' );
						break;
					}
				}
			}

			$tier_1 = ToolDiscovery::tier_1_for_run();

			$this->assertNotContains( 'wp-cli/execute', $tier_1 );
		} finally {
			if ( null === $ability_registry_backup ) {
				unset( $_wp_ability_registry );
			} else {
				$_wp_ability_registry = $ability_registry_backup;
			}
		}
	}

	public function test_tier_1_promotes_recently_used_abilities(): void {
		// Pick an ability that exists in this install.
		AbilityUsageTracker::record( 'sd-ai-agent/get-plugins' );
		AbilityUsageTracker::record( 'sd-ai-agent/get-plugins' );
		AbilityUsageTracker::record( 'sd-ai-agent/get-plugins' );

		$tier_1 = ToolDiscovery::tier_1_for_run();

		$this->assertContains( 'sd-ai-agent/get-plugins', $tier_1 );
	}

	public function test_tier_1_size_is_capped(): void {
		$tier_1 = ToolDiscovery::tier_1_for_run();

		$this->assertLessThanOrEqual( ToolDiscovery::MAX_TIER_1, count( $tier_1 ) );
	}

	/** Empty customer/public allowlists must deny all tools instead of restoring defaults. */
	public function test_empty_anonymous_allowlist_remains_an_active_deny_all_policy(): void {
		ToolDiscovery::set_anonymous_allowed_abilities( [] );

		$this->assertTrue( ToolDiscovery::is_anonymous_ability_mode() );
		$this->assertSame( [], ToolDiscovery::tier_1_for_run() );
		$this->assertFalse( ToolDiscovery::anonymous_mode_allows( 'sd-ai-agent/knowledge-search' ) );

		ToolDiscovery::clear_anonymous_allowed_abilities();
		$this->assertFalse( ToolDiscovery::is_anonymous_ability_mode() );
		$this->assertTrue( ToolDiscovery::anonymous_mode_allows( 'sd-ai-agent/knowledge-search' ) );
	}

	// ── ability-search ────────────────────────────────────────────────

	public function test_ability_search_returns_inline_schemas(): void {
		$result = ToolDiscovery::handle_ability_search( [ 'query' => 'plugins' ] );

		$this->assertIsArray( $result );
		$this->assertArrayHasKey( 'results', $result );
		$this->assertNotEmpty( $result['results'] );

		$first = $result['results'][0];
		$this->assertArrayHasKey( 'id', $first );
		$this->assertArrayHasKey( 'input_schema', $first );
		$this->assertArrayHasKey( 'output_schema', $first );
	}

	public function test_ability_search_select_form_returns_exact_matches(): void {
		$result = ToolDiscovery::handle_ability_search(
			[ 'query' => 'select:sd-ai-agent/get-plugins,sd-ai-agent/get-themes' ]
		);

		$ids = array_map(
			static function ( $r ) {
				return $r['id'];
			},
			$result['results']
		);

		$this->assertContains( 'sd-ai-agent/get-plugins', $ids );
		$this->assertContains( 'sd-ai-agent/get-themes', $ids );
	}

	public function test_ability_search_respects_max_results(): void {
		$result = ToolDiscovery::handle_ability_search(
			[
				'query'       => 'a',
				'max_results' => 3,
			]
		);

		$this->assertLessThanOrEqual( 3, count( $result['results'] ) );
	}

	public function test_ability_search_maps_manage_global_styles_to_style_abilities(): void {
		$result = ToolDiscovery::handle_ability_search(
			[
				'query'       => 'manage global styles',
				'max_results' => 5,
			]
		);

		$ids = array_map(
			static function ( $r ) {
				return $r['id'];
			},
			$result['results']
		);

		$this->assertContains( 'sd-ai-agent/update-global-styles', $ids );
		$this->assertContains( 'sd-ai-agent/get-global-styles', $ids );
	}

	public function test_ability_search_maps_design_token_compilation_to_the_compiler(): void {
		$result = ToolDiscovery::handle_ability_search(
			[
				'query'       => 'compile design tokens',
				'max_results' => 5,
			]
		);

		$ids = array_map(
			static function ( $result ) {
				return $result['id'];
			},
			$result['results']
		);

		$this->assertContains( 'sd-ai-agent/compile-design-tokens', $ids );
	}

	public function test_ability_search_maps_generated_theme_validation_to_the_project_validator(): void {
		$result = ToolDiscovery::handle_ability_search(
			[
				'query'       => 'validate generated block theme project',
				'max_results' => 5,
			]
		);

		$ids = array_map(
			static function ( $result ) {
				return $result['id'];
			},
			$result['results']
		);

		$this->assertContains( 'sd-ai-agent/validate-block-theme-project', $ids );
	}

	public function test_ability_search_maps_edit_page_to_update_post(): void {
		$result = ToolDiscovery::handle_ability_search(
			[
				'query'       => 'edit page',
				'max_results' => 3,
			]
		);

		$this->assertNotEmpty( $result['results'] );
		$this->assertSame( 'sd-ai-agent/update-post', $result['results'][0]['id'] );
	}

	public function test_ability_search_discovers_elementor_widget_editing_and_reports_compatibility(): void {
		$this->register_test_ability(
			'elementor/manage-elements',
			array(
				'label'               => 'Manage Elementor Elements',
				'description'         => 'Edit Elementor sections, containers, and widgets.',
				'category'            => 'elementor',
				'execute_callback'    => '__return_true',
				'permission_callback' => '__return_true',
				'meta'                => array( 'mcp' => array( 'public' => true ) ),
			)
		);

		$result = ToolDiscovery::handle_ability_search(
			array(
				'query'       => 'edit Elementor section',
				'max_results' => 5,
			)
		);

		$ids = array_map(
			static function ( array $item ): string {
				return $item['id'];
			},
			$result['results']
		);

		$this->assertContains( 'elementor/manage-elements', $ids );
		$this->assertArrayHasKey( 'elementor_compatibility', $result );
		$this->assertTrue( $result['elementor_compatibility']['element_mutation']['available'] );
		$this->assertSame( 'elementor/manage-elements', $result['elementor_compatibility']['element_mutation']['ability_id'] );
	}

	public function test_ability_search_caches_schemas_for_recently_fetched_section(): void {
		ToolDiscovery::handle_ability_search(
			[ 'query' => 'select:sd-ai-agent/get-plugins' ]
		);

		$section = ToolDiscovery::recently_fetched_section();
		$this->assertStringContainsString( 'get-plugins', $section );
	}

	/**
	 * When a session's *first* ability-search this request is a `select:`
	 * lookup, the response should carry a discovery_hint nudging the model
	 * to also run a keyword search. Regression: session #25 (NerdLove
	 * dating site) — agent ran `select:list-allowed-roots,generate-plugin`
	 * as its first ability-search after the user asked for a dating site,
	 * never followed up with keyword discovery, and so never considered
	 * install-plugin or search-plugin-directory.
	 */
	public function test_ability_search_emits_discovery_hint_for_first_select_lookup(): void {
		$result = ToolDiscovery::handle_ability_search(
			[ 'query' => 'select:sd-ai-agent/get-plugins' ]
		);

		$this->assertArrayHasKey(
			'discovery_hint',
			$result,
			'First-select lookups should attach a discovery_hint.'
		);
		$this->assertStringContainsString(
			'keyword',
			$result['discovery_hint'],
			'Hint should suggest a keyword search.'
		);
		$this->assertStringContainsString(
			'sd-ai-agent/search-plugin-directory',
			$result['discovery_hint'],
			'Hint should name the alternative plugin-discovery ability.'
		);
	}

	/**
	 * When a keyword search has already happened this request, subsequent
	 * `select:` lookups should NOT carry the hint — the model has already
	 * done the broader discovery pass.
	 */
	public function test_ability_search_omits_discovery_hint_after_keyword_search(): void {
		ToolDiscovery::handle_ability_search( [ 'query' => 'plugins' ] );

		$result = ToolDiscovery::handle_ability_search(
			[ 'query' => 'select:sd-ai-agent/get-plugins' ]
		);

		$this->assertArrayNotHasKey(
			'discovery_hint',
			$result,
			'After a keyword search this request, select: lookups should not re-trigger the hint.'
		);
	}

	/**
	 * Plain keyword searches must never carry the discovery_hint — only
	 * `select:` lookups arriving before any keyword discovery do.
	 */
	public function test_ability_search_does_not_emit_discovery_hint_for_keyword_query(): void {
		$result = ToolDiscovery::handle_ability_search( [ 'query' => 'plugins' ] );

		$this->assertArrayNotHasKey( 'discovery_hint', $result );
	}

	public function test_ability_search_warns_js_abilities_must_be_called_directly(): void {
		$result = ToolDiscovery::handle_ability_search(
			[
				'query'       => 'refresh-page',
				'max_results' => 3,
			]
		);

		$this->assertIsArray( $result );
		$this->assertNotEmpty( $result['results'] );
		$this->assertSame( 'sd-ai-agent-js/refresh-page', $result['results'][0]['id'] );
		$this->assertStringContainsString( 'call the listed ability directly', $result['hint'] );
		$this->assertStringContainsString( 'Do not wrap browser abilities in sd-ai-agent/ability-call', $result['hint'] );
	}

	// ── ability-call ──────────────────────────────────────────────────

	public function test_ability_call_executes_a_known_ability(): void {
		$result = ToolDiscovery::handle_ability_call(
			[
				'ability'   => 'sd-ai-agent/get-plugins',
				'arguments' => [],
			]
		);

		$this->assertIsArray( $result );
		$this->assertArrayHasKey( 'success', $result );
		$this->assertTrue( $result['success'] );
		$this->assertArrayHasKey( 'result', $result );
	}

	public function test_ability_call_normalizes_parameters_alias_for_direct_callers(): void {
		$result = ToolDiscovery::handle_ability_call(
			[
				'ability'    => 'sd-ai-agent/get-plugins',
				'parameters' => [],
			]
		);

		$this->assertIsArray( $result );
		$this->assertTrue( $result['success'] );
		$this->assertSame( 'sd-ai-agent/get-plugins', $result['ability'] );
	}

	public function test_ability_call_records_usage(): void {
		ToolDiscovery::handle_ability_call(
			[
				'ability'   => 'sd-ai-agent/get-plugins',
				'arguments' => [],
			]
		);

		$top = AbilityUsageTracker::top( 5 );
		$this->assertContains( 'sd-ai-agent/get-plugins', $top );
	}

	public function test_ability_call_returns_self_heal_payload_for_unknown_ability(): void {
		$result = ToolDiscovery::handle_ability_call(
			[ 'ability' => 'no-such/ability' ]
		);

		$this->assertIsArray( $result );
		$this->assertFalse( $result['success'] );
		$this->assertSame( 'ability_not_found', $result['code'] );
		$this->assertArrayHasKey( 'suggestions', $result );
		$this->assertArrayHasKey( 'hint', $result );
	}

	public function test_ability_call_rejects_js_browser_abilities_with_direct_call_hint(): void {
		$result = ToolDiscovery::handle_ability_call(
			[
				'ability'   => 'sd-ai-agent-js/refresh-page',
				'arguments' => [],
			]
		);

		$this->assertIsArray( $result );
		$this->assertFalse( $result['success'] );
		$this->assertSame( 'sd-ai-agent-js/refresh-page', $result['ability'] );
		$this->assertStringContainsString( 'cannot run through sd-ai-agent/ability-call', $result['error'] );
		$this->assertStringContainsString( 'Call the browser ability directly', $result['hint'] );
	}

	public function test_ability_call_aliases_legacy_ai_agent_prefix(): void {
		$result = ToolDiscovery::handle_ability_call(
			[
				'ability'   => 'ai-agent/get-plugins',
				'arguments' => [],
			]
		);

		$this->assertIsArray( $result );
		$this->assertTrue( $result['success'] );
		$this->assertSame( 'sd-ai-agent/get-plugins', $result['ability'] );
	}

	public function test_ability_search_select_aliases_legacy_prefix(): void {
		$result = ToolDiscovery::handle_ability_search(
			[ 'query' => 'select:ai-agent/get-plugins' ]
		);

		$ids = array_map(
			static function ( $r ) {
				return $r['id'];
			},
			$result['results']
		);

		$this->assertContains( 'sd-ai-agent/get-plugins', $ids );
	}

	public function test_ability_call_returns_error_for_malformed_json_arguments(): void {
		$result = ToolDiscovery::handle_ability_call(
			[
				'ability'   => 'sd-ai-agent/get-plugins',
				'arguments' => '{"title":', // Truncated / malformed JSON.
			]
		);

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'invalid_ability_arguments', $result->get_error_code() );
	}

	public function test_ability_call_returns_error_for_non_object_json_arguments(): void {
		$result = ToolDiscovery::handle_ability_call(
			[
				'ability'   => 'sd-ai-agent/get-plugins',
				'arguments' => '"just a string"', // Valid JSON but not an object/array.
			]
		);

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'invalid_ability_arguments', $result->get_error_code() );
	}

	public function test_ability_call_rejects_role_restricted_target(): void {
		$executed = false;
		$target   = 'sd-ai-agent/role-restricted-tool';

		$this->register_test_ability(
			$target,
			[
				'label'               => 'Role Restricted Tool',
				'description'         => 'Role restricted execution target.',
				'category'            => 'sd-ai-agent',
				'input_schema'        => [ 'type' => 'object' ],
				'output_schema'       => [ 'type' => 'object' ],
				'execute_callback'    => static function () use ( &$executed ): array {
					$executed = true;
					return [ 'ok' => true ];
				},
				'permission_callback' => '__return_true',
				'meta'                => [
					'annotations' => [
						'readonly'    => false,
						'destructive' => false,
					],
				],
			]
		);

		update_option(
			RolePermissions::OPTION_NAME,
			[
				'author' => [
					'chat_access'       => true,
					'allowed_abilities' => [ 'sd-ai-agent/get-plugins' ],
				],
			]
		);
		$author_id = self::factory()->user->create( [ 'role' => 'author' ] );
		wp_set_current_user( $author_id );

		$result = ToolDiscovery::handle_ability_call(
			[
				'ability'   => $target,
				'arguments' => [],
			]
		);

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'ability_forbidden', $result->get_error_code() );
		$this->assertFalse( $executed );
	}

	public function test_ability_call_reports_missing_file_edit_core_cap_after_confirmation(): void {
		$target = 'sd-ai-agent/file-edit';
		$this->assertNotNull( \wp_get_ability( $target ), 'file-edit must be registered by the advanced file mutation abilities.' );

		$role = get_role( 'subscriber' );
		$this->assertNotNull( $role );
		$role->add_cap( 'manage_options', true );
		$role->add_cap( 'sd_ai_agent_tool_file_edit', true );

		$subscriber_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		wp_set_current_user( $subscriber_id );
		ToolPermissionResolver::set_one_turn_approved_abilities( [ $target ] );

		$result = ToolDiscovery::handle_ability_call(
			[
				'ability'   => $target,
				'arguments' => [],
			]
		);

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'ability_invalid_permissions', $result->get_error_code() );
		$this->assertSame( 'edit_files', $result->get_error_data()['missing_capability'] );
		$this->assertStringContainsString( 'approved for this turn', $result->get_error_message() );

		ToolPermissionResolver::clear_one_turn_approved_abilities();
		$role->remove_cap( 'manage_options' );
		$role->remove_cap( 'sd_ai_agent_tool_file_edit' );
	}

	public function test_ability_call_executes_one_turn_approved_target_when_core_cap_allows(): void {
		$executed = false;
		$target   = 'sd-ai-agent/approved-core-edit-tool';

		$core_filter = static function ( array $caps, string $id ) use ( $target ): array {
			if ( $id === $target ) {
				return [ 'edit_posts' ];
			}

			return $caps;
		};
		add_filter( 'sd_ai_agent_tool_required_core_cap', $core_filter, 10, 2 );

		$this->register_test_ability(
			$target,
			[
				'label'               => 'Approved Core Edit Tool',
				'description'         => 'Requires confirmation plus an edit_posts core capability.',
				'category'            => 'sd-ai-agent',
				'input_schema'        => [ 'type' => 'object' ],
				'output_schema'       => [ 'type' => 'object' ],
				'execute_callback'    => static function () use ( &$executed ): array {
					$executed = true;
					return [ 'ok' => true ];
				},
				'permission_callback' => static function () use ( $target ): bool {
					return ToolCapabilities::current_user_can( $target );
				},
				'meta'                => [
					'annotations' => [
						'readonly'    => false,
						'destructive' => true,
					],
				],
			]
		);

		$editor_id = self::factory()->user->create( [ 'role' => 'editor' ] );
		wp_set_current_user( $editor_id );
		ToolPermissionResolver::set_one_turn_approved_abilities( [ $target ] );

		try {
			$result = ToolDiscovery::handle_ability_call(
				[
					'ability'   => $target,
					'arguments' => [],
				]
			);

			$this->assertIsArray( $result );
			$this->assertTrue( $result['success'] );
			$this->assertTrue( $executed );
		} finally {
			ToolPermissionResolver::clear_one_turn_approved_abilities();
			remove_filter( 'sd_ai_agent_tool_required_core_cap', $core_filter, 10 );
		}
	}

	public function test_ability_search_hides_role_restricted_targets(): void {
		$target = 'sd-ai-agent/hidden-role-search-tool';

		$this->register_test_ability(
			$target,
			[
				'label'               => 'Hidden Role Search Tool',
				'description'         => 'needle-role-hidden-search unique marker.',
				'category'            => 'sd-ai-agent',
				'input_schema'        => [ 'type' => 'object' ],
				'output_schema'       => [ 'type' => 'object' ],
				'execute_callback'    => '__return_true',
				'permission_callback' => '__return_true',
				'meta'                => [
					'annotations' => [
						'readonly'    => false,
						'destructive' => false,
					],
				],
			]
		);

		update_option(
			RolePermissions::OPTION_NAME,
			[
				'author' => [
					'chat_access'       => true,
					'allowed_abilities' => [ 'sd-ai-agent/get-plugins' ],
				],
			]
		);
		$author_id = self::factory()->user->create( [ 'role' => 'author' ] );
		wp_set_current_user( $author_id );

		$result = ToolDiscovery::handle_ability_search(
			[
				'query'       => 'needle-role-hidden-search',
				'max_results' => 10,
			]
		);

		$ids = array_map(
			static function ( array $row ): string {
				return (string) $row['id'];
			},
			$result['results'] ?? []
		);

		$this->assertNotContains( $target, $ids );
	}

	// ── manifest ──────────────────────────────────────────────────────

	public function test_manifest_lists_tier_2_abilities(): void {
		$manifest = ToolDiscovery::build_manifest_section();

		$this->assertNotEmpty( $manifest );
		$this->assertStringContainsString( '## Available Abilities', $manifest );
	}

	public function test_manifest_excludes_current_direct_abilities(): void {
		$manifest = ToolDiscovery::build_manifest_section(
			array(
				'sd-ai-agent/ability-search',
				'sd-ai-agent/ability-call',
				'sd-ai-agent/list-posts',
			)
		);

		$this->assertStringNotContainsString(
			'`sd-ai-agent/list-posts`',
			$manifest,
			'The manifest must not describe a currently direct ability as Tier 2.'
		);
	}

	public function test_manifest_omits_category_usage_instructions(): void {
		add_filter(
			'sd_ai_agent_ability_usage_instructions',
			static function ( $blocks ) {
				$blocks['sd-ai-agent'] = 'CUSTOM-INSTRUCTION-MARKER';
				return $blocks;
			}
		);

		$manifest = ToolDiscovery::build_manifest_section();

		$this->assertStringNotContainsString( 'CUSTOM-INSTRUCTION-MARKER', $manifest );
	}

	public function test_manifest_indexes_categories_without_per_ability_details(): void {
		// Register a test ability with usage_instructions in meta.ai.
		// WP 6.9 requires a namespaced id (`vendor/name`).
		$this->register_test_ability(
			'test-plugin/ability-with-instructions',
			[
				'label'       => 'Test Ability',
				'description' => 'A test ability.',
				'category'    => 'test-category',
				'meta'        => [
					'ai' => [
						'usage_instructions' => 'Use when testing usage instructions.',
					],
				],
				'execute_callback'    => static function () {
					return [];
				},
				'permission_callback' => static function () {
					return true;
				},
			]
		);

		$manifest = ToolDiscovery::build_manifest_section();

		$this->assertStringContainsString( 'Test Category test-category (`test-category`): 1 ability', $manifest );
		$this->assertStringContainsString( '`test-plugin/ability-with-instructions`', $manifest );
		$this->assertStringNotContainsString( 'Use when testing usage instructions.', $manifest );
	}

	public function test_manifest_stays_compact_for_large_third_party_catalog(): void {
		for ( $index = 1; $index <= 50; $index++ ) {
			$this->register_test_ability(
				'multisite-ultimate/crud-' . $index,
				[
					'label'               => 'Third-party CRUD ability',
					'description'         => str_repeat( 'A long description that must not be repeated in the category index. ', 5 ),
					'category'            => 'multisite-ultimate',
					'execute_callback'    => static function (): array {
						return [];
					},
					'permission_callback' => static function (): bool {
						return true;
					},
				]
			);
		}

		$manifest = ToolDiscovery::build_manifest_section();

		$this->assertStringContainsString( '50 abilities', $manifest );
		$this->assertLessThanOrEqual( 6000, strlen( $manifest ) );
	}

	public function test_ability_search_includes_usage_instructions_in_results(): void {
		// Register a test ability with usage_instructions.
		// WP 6.9 requires a namespaced id (`vendor/name`).
		$this->register_test_ability(
			'test-plugin/search-ability-with-instructions',
			[
				'label'       => 'Test Search Ability',
				'description' => 'A test ability for search.',
				'category'    => 'test-search',
				'meta'        => [
					'ai' => [
						'usage_instructions' => 'Use for testing search results.',
					],
				],
				'execute_callback'    => static function () {
					return [];
				},
				'permission_callback' => static function () {
					return true;
				},
			]
		);

		$result = ToolDiscovery::handle_ability_search(
			[ 'query' => 'select:test-plugin/search-ability-with-instructions' ]
		);

		$this->assertIsArray( $result );
		$this->assertNotEmpty( $result['results'] );

		$first = $result['results'][0];
		$this->assertArrayHasKey( 'usage_instructions', $first );
		$this->assertSame( 'Use for testing search results.', $first['usage_instructions'] );
	}

	public function test_ability_search_omits_empty_usage_instructions(): void {
		// Register a test ability without usage_instructions.
		// WP 6.9 requires a namespaced id (`vendor/name`).
		$this->register_test_ability(
			'test-plugin/ability-no-instructions',
			[
				'label'       => 'Test No Instructions',
				'description' => 'A test ability without instructions.',
				'category'    => 'test-no-instructions',
				'execute_callback'    => static function () {
					return [];
				},
				'permission_callback' => static function () {
					return true;
				},
			]
		);

		$result = ToolDiscovery::handle_ability_search(
			[ 'query' => 'select:test-plugin/ability-no-instructions' ]
		);

		$this->assertIsArray( $result );
		$this->assertNotEmpty( $result['results'] );

		$first = $result['results'][0];
		// usage_instructions should not be present if empty.
		$this->assertArrayNotHasKey( 'usage_instructions', $first );
	}

	public function test_usage_instructions_filter_for_third_party_abilities(): void {
		// Register a test ability without usage_instructions.
		// WP 6.9 requires a namespaced id (`vendor/name`).
		$this->register_test_ability(
			'test-plugin/third-party-ability',
			[
				'label'       => 'Third Party Ability',
				'description' => 'A third-party ability.',
				'category'    => 'third-party',
				'execute_callback'    => static function () {
					return [];
				},
				'permission_callback' => static function () {
					return true;
				},
			]
		);

		// Use the filter to supply instructions for the third-party ability.
		add_filter(
			'sd_ai_agent_ability_usage_instructions_for',
			static function ( $instructions, $ability_name ) {
				if ( 'test-plugin/third-party-ability' === $ability_name ) {
					return 'Use this third-party ability when needed.';
				}
				return $instructions;
			},
			10,
			2
		);

		$result = ToolDiscovery::handle_ability_search(
			[ 'query' => 'select:test-plugin/third-party-ability' ]
		);

		$this->assertIsArray( $result );
		$this->assertNotEmpty( $result['results'] );

		$first = $result['results'][0];
		$this->assertArrayHasKey( 'usage_instructions', $first );
		$this->assertSame( 'Use this third-party ability when needed.', $first['usage_instructions'] );
	}

	// ── validation error self-correction ──────────────────────────────

	public function test_ability_call_inlines_schema_on_validation_error(): void {
		// memory-save requires `category` and `content`. Calling with empty
		// args should produce ability_invalid_input + the input_schema +
		// example_arguments + missing_required_fields.
		$result = ToolDiscovery::handle_ability_call(
			array(
				'ability'   => 'sd-ai-agent/memory-save',
				'arguments' => array(),
			)
		);

		$this->assertIsArray( $result );
		$this->assertFalse( $result['success'] );
		$this->assertSame( 'ability_invalid_input', $result['code'] );
		$this->assertArrayHasKey( 'input_schema', $result );
		$this->assertArrayHasKey( 'hint', $result );
		$this->assertArrayHasKey( 'missing_required_fields', $result );
		$this->assertArrayHasKey( 'example_arguments', $result );

		// example_arguments should contain at least one of the required
		// fields (whichever the validator complains about first).
		$this->assertNotEmpty( $result['example_arguments'] );
	}

	/** Explicit target guidance survives the ability-call dispatcher. */
	public function test_ability_call_preserves_target_error_next_steps(): void {
		$this->register_test_ability(
			'test-plugin/error-guidance',
			[
				'label'               => 'Error Guidance',
				'description'         => 'Returns an error with explicit recovery guidance.',
				'category'            => 'third-party',
				'input_schema'        => [ 'type' => 'object' ],
				'execute_callback'    => static function (): \WP_Error {
					return new \WP_Error(
						'test_prerequisite_missing',
						'Test prerequisite is missing.',
						[ 'next_steps' => [ 'Configure the test prerequisite before retrying.' ] ]
					);
				},
				'permission_callback' => static fn (): bool => true,
				'meta'                => [
					'annotations' => [
						'readonly'    => true,
						'destructive' => false,
					],
				],
			]
		);

		$result = ToolDiscovery::handle_ability_call(
			[
				'ability'   => 'test-plugin/error-guidance',
				'arguments' => [],
			]
		);

		$this->assertIsArray( $result );
		$this->assertFalse( $result['success'] );
		$this->assertSame( [ 'Configure the test prerequisite before retrying.' ], $result['next_steps'] );
	}

	public function test_ability_call_injects_nudge_after_two_identical_failures(): void {
		$args = array();

		// First call: gets the schema/hint but no nudge yet.
		$first = ToolDiscovery::handle_ability_call(
			array(
				'ability'   => 'sd-ai-agent/memory-save',
				'arguments' => $args,
			)
		);
		$this->assertArrayNotHasKey( 'nudge', $first );

		// Second identical call: nudge appears.
		$second = ToolDiscovery::handle_ability_call(
			array(
				'ability'   => 'sd-ai-agent/memory-save',
				'arguments' => $args,
			)
		);
		$this->assertArrayHasKey( 'nudge', $second );
		$this->assertStringContainsString( 'STOP', $second['nudge'] );
		$this->assertStringContainsString( 'sd-ai-agent/memory-save', $second['nudge'] );
	}
}
