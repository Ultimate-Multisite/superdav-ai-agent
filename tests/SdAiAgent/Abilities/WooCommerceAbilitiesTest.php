<?php

declare(strict_types=1);
/**
 * Tests for reviewed, site-scoped WooCommerce configuration plans.
 *
 * @package SdAiAgent
 * @license GPL-2.0-or-later
 */

namespace SdAiAgent\Tests\Abilities;

use SdAiAgent\Abilities\WooCommerceAbilities;
use SdAiAgent\Automations\HumanApprovalGate;
use SdAiAgent\Core\ChangeLogger;
use SdAiAgent\Core\Database;
use SdAiAgent\Models\ChangesLog;
use WP_Error;
use WP_UnitTestCase;

class WooCommerceAbilitiesTestDouble {
}

class WooCommerceAbilitiesTest extends WP_UnitTestCase {

	private const WOOCOMMERCE_PLUGIN = 'woocommerce/woocommerce.php';

	private int $admin_id;
	private int $target_blog_id;
	private int $other_blog_id;
	private bool $registered_product_taxonomy = false;
	private bool $registered_product_post_type = false;
	/** @var array<string, mixed> */
	private array $original_network_active_plugins = [];
	private bool $network_active_plugins_changed = false;

	public function set_up(): void {
		parent::set_up();

		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Site-scoped commerce plans require the multisite PHPUnit fixture.' );
		}

		$this->admin_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		grant_super_admin( $this->admin_id );
		wp_set_current_user( $this->admin_id );
		$this->original_network_active_plugins = (array) get_site_option( 'active_sitewide_plugins', [] );

		if ( ! taxonomy_exists( 'product_cat' ) ) {
			register_taxonomy( 'product_cat', [ 'product' ] );
			$this->registered_product_taxonomy = true;
		}
		if ( ! post_type_exists( 'product' ) ) {
			register_post_type( 'product' );
			$this->registered_product_post_type = true;
		}

		if ( ! class_exists( 'WooCommerce' ) ) {
			class_alias( WooCommerceAbilitiesTestDouble::class, 'WooCommerce' );
		}

		$this->target_blog_id = self::factory()->blog->create();
		$this->other_blog_id  = self::factory()->blog->create();
		add_user_to_blog( $this->target_blog_id, $this->admin_id, 'administrator' );
		add_user_to_blog( $this->other_blog_id, $this->admin_id, 'administrator' );
		$this->set_plugin_active_for_blog( $this->target_blog_id, self::WOOCOMMERCE_PLUGIN, true );
		$this->install_changes_log_table_for_blog( $this->target_blog_id );

		Database::install();
		HumanApprovalGate::clear_handlers();
		HumanApprovalGate::register_handler( 'commerce-site-plan', [ WooCommerceAbilities::class, 'execute_approved_plan' ] );
	}

	public function tear_down(): void {
		ChangeLogger::end();
		HumanApprovalGate::clear_handlers();
		if ( $this->network_active_plugins_changed ) {
			update_site_option( 'active_sitewide_plugins', $this->original_network_active_plugins );
		}

		if ( $this->registered_product_taxonomy ) {
			unregister_taxonomy( 'product_cat' );
		}
		if ( $this->registered_product_post_type ) {
			unregister_post_type( 'product' );
		}

		parent::tear_down();
	}

	public function test_registers_read_only_inspection_and_reviewed_execution_abilities(): void {
		$this->assertNotNull( wp_get_ability( 'sd-ai-agent/commerce-inspect' ) );
		$this->assertNotNull( wp_get_ability( 'sd-ai-agent/commerce-plan' ) );
		$this->assertNotNull( wp_get_ability( 'sd-ai-agent/commerce-execute-approved-plan' ) );

		$inspection = WooCommerceAbilities::handle_inspect_current_site();
		$this->assertSame( get_current_blog_id(), $inspection['blog_id'] );
		$this->assertTrue( $inspection['woocommerce']['runtime_available'] );
		$this->assertContains( 'woocommerce_enable_coupons', array_column( $inspection['supported_setting_keys'], 'key' ) );
	}

	public function test_plan_rejects_network_wide_scope_without_switching_sites(): void {
		$initial_blog_id = get_current_blog_id();
		$result          = WooCommerceAbilities::handle_create_plan(
			[
				'target_blog_id' => $this->target_blog_id,
				'network_wide'   => true,
				'operations'     => [
					[
						'operation' => 'create_category',
						'name'      => 'Blocked Network Category',
					],
				],
			]
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'sd_ai_agent_commerce_network_scope_forbidden', $result->get_error_code() );
		$this->assertSame( $initial_blog_id, get_current_blog_id() );
	}

	public function test_vendor_setting_returns_prerequisite_without_creating_approval(): void {
		$result = WooCommerceAbilities::handle_create_plan(
			[
				'target_blog_id' => $this->target_blog_id,
				'operations'     => [
					[
						'operation'   => 'update_setting',
						'setting_key' => 'dokan_vendor_commission_rate',
						'value'       => 'yes',
					],
				],
			]
		);

		$this->assertIsArray( $result );
		$this->assertSame( 'requires_prerequisite', $result['status'] );
		$this->assertSame( 'vendor_plugin_setting_unsupported', $result['prerequisites'][0]['code'] );
		$this->assertStringContainsString( 'commerce-inspect', $result['prerequisites'][0]['next_steps'][0] );
		$this->assertStringContainsString( 'requested plan target site context', $result['prerequisites'][0]['next_steps'][0] );
		$this->assertArrayHasKey( 'next_steps', $result );
		$this->assertTrue( rest_validate_value_from_schema( $result, wp_get_ability( 'sd-ai-agent/commerce-plan' )->get_output_schema(), 'output' ) );
		$this->assertArrayNotHasKey( 'approval_request_id', $result );
	}

	public function test_execution_requires_human_approval_and_an_intact_plan(): void {
		$this->set_option_for_blog( $this->target_blog_id, 'woocommerce_enable_coupons', 'yes' );

		$plan = WooCommerceAbilities::handle_create_plan(
			[
				'target_blog_id' => $this->target_blog_id,
				'operations'     => [
					[
						'operation'   => 'update_setting',
						'setting_key' => 'woocommerce_enable_coupons',
						'value'       => 'no',
					],
				],
			]
		);

		$this->assertIsArray( $plan );
		$unapproved = WooCommerceAbilities::handle_execute_approved_plan( [ 'approval_request_id' => $plan['approval_request_id'] ] );
		$this->assertInstanceOf( WP_Error::class, $unapproved );
		$this->assertSame( 'sd_ai_agent_commerce_human_approval_required', $unapproved->get_error_code() );
		$this->assertSame( 'yes', $this->get_option_for_blog( $this->target_blog_id, 'woocommerce_enable_coupons' ) );

		$approval = HumanApprovalGate::get( (int) $plan['approval_request_id'] );
		$this->assertIsArray( $approval );
		$payload = $approval['payload'];
		$payload['plan']['operations'][0]['value'] = 'yes';
		$tampered = WooCommerceAbilities::execute_approved_plan( $payload );

		$this->assertInstanceOf( WP_Error::class, $tampered );
		$this->assertSame( 'sd_ai_agent_commerce_plan_tampered', $tampered->get_error_code() );
		$this->assertSame( 'yes', $this->get_option_for_blog( $this->target_blog_id, 'woocommerce_enable_coupons' ) );
	}

	public function test_network_active_woocommerce_allows_target_site_plan_execution(): void {
		$this->set_option_for_blog( $this->target_blog_id, 'woocommerce_enable_coupons', 'yes' );
		$this->set_plugin_active_for_blog( $this->target_blog_id, self::WOOCOMMERCE_PLUGIN, false );
		$this->set_network_plugin_active( self::WOOCOMMERCE_PLUGIN, true );

		$plan = WooCommerceAbilities::handle_create_plan(
			[
				'target_blog_id' => $this->target_blog_id,
				'operations'     => [
					[
						'operation'   => 'update_setting',
						'setting_key' => 'woocommerce_enable_coupons',
						'value'       => 'no',
					],
				],
			]
		);

		$this->assertIsArray( $plan );
		$this->assertSame( 'pending_approval', $plan['status'] );

		$approved = HumanApprovalGate::approve( (int) $plan['approval_request_id'], $this->admin_id );

		$this->assertIsArray( $approved );
		$this->assertSame( HumanApprovalGate::STATUS_EXECUTED, $approved['status'] );
		$this->assertSame( 'no', $this->get_option_for_blog( $this->target_blog_id, 'woocommerce_enable_coupons' ) );
	}

	public function test_approved_plan_fails_when_woocommerce_is_inactive_on_target_site(): void {
		$initial_blog_id = get_current_blog_id();
		$this->set_option_for_blog( $this->target_blog_id, 'woocommerce_enable_coupons', 'yes' );

		$plan = WooCommerceAbilities::handle_create_plan(
			[
				'target_blog_id' => $this->target_blog_id,
				'operations'     => [
					[
						'operation' => 'create_category',
						'name'      => 'Inactive Target Category',
						'slug'      => 'inactive-target-category',
					],
					[
						'operation'   => 'update_setting',
						'setting_key' => 'woocommerce_enable_coupons',
						'value'       => 'no',
					],
				],
			]
		);

		$this->assertIsArray( $plan );
		$this->assertSame( 'pending_approval', $plan['status'] );
		$this->assertTrue( class_exists( 'WooCommerce' ), 'WooCommerce remains globally loaded for this request.' );
		$this->assertTrue( taxonomy_exists( 'product_cat' ), 'The WooCommerce taxonomy remains globally registered for this request.' );

		$this->set_plugin_active_for_blog( $this->target_blog_id, self::WOOCOMMERCE_PLUGIN, false );
		$this->set_network_plugin_active( self::WOOCOMMERCE_PLUGIN, false );
		$approved = HumanApprovalGate::approve( (int) $plan['approval_request_id'], $this->admin_id );

		$this->assertInstanceOf( WP_Error::class, $approved );
		$this->assertSame( 'sd_ai_agent_commerce_prerequisite_changed', $approved->get_error_code() );
		$this->assertSame(
			'Have WooCommerce activated on approved target site ' . $this->target_blog_id . ', run sd-ai-agent/commerce-inspect in that site context to refresh its prerequisites, then create and approve a new plan with sd-ai-agent/commerce-plan; do not retry the stale approved plan.',
			$approved->get_error_data()['next_steps'][0]
		);
		$stored = HumanApprovalGate::get( (int) $plan['approval_request_id'] );
		$this->assertIsArray( $stored );
		$this->assertSame( $approved->get_error_data()['next_steps'], $stored['result']['next_steps'] );
		$this->assertSame( $initial_blog_id, get_current_blog_id(), 'Failed execution must restore the caller blog.' );
		$this->assertFalse( $this->term_exists_for_blog( $this->target_blog_id, 'Inactive Target Category' ) );
		$this->assertSame( 'yes', $this->get_option_for_blog( $this->target_blog_id, 'woocommerce_enable_coupons' ) );
		$this->assertSame( 0, $this->change_log_count_for_blog( $this->target_blog_id ) );
	}

	public function test_approved_plan_changes_only_target_site_and_restores_blog_context(): void {
		$initial_blog_id = get_current_blog_id();
		$this->set_option_for_blog( $this->target_blog_id, 'woocommerce_enable_coupons', 'yes' );
		$this->set_option_for_blog( $this->other_blog_id, 'woocommerce_enable_coupons', 'yes' );

		$plan = WooCommerceAbilities::handle_create_plan(
			[
				'target_blog_id' => $this->target_blog_id,
				'operations'     => [
					[
						'operation' => 'create_category',
						'name'      => 'Target Only Category',
						'slug'      => 'target-only-category',
					],
					[
						'operation'   => 'update_setting',
						'setting_key' => 'woocommerce_enable_coupons',
						'value'       => 'no',
					],
				],
			]
		);

		$this->assertIsArray( $plan );
		$this->assertSame( 'pending_approval', $plan['status'] );
		$this->assertSame( $initial_blog_id, get_current_blog_id(), 'Planning must restore the caller blog.' );
		$this->assertSame( 'yes', $this->get_option_for_blog( $this->target_blog_id, 'woocommerce_enable_coupons' ) );

		$approved = HumanApprovalGate::approve( (int) $plan['approval_request_id'], $this->admin_id );

		$this->assertIsArray( $approved );
		$this->assertSame( HumanApprovalGate::STATUS_EXECUTED, $approved['status'] );
		$this->assertSame( $initial_blog_id, get_current_blog_id(), 'Approved execution must restore the caller blog.' );
		$this->assertSame( 'no', $this->get_option_for_blog( $this->target_blog_id, 'woocommerce_enable_coupons' ) );
		$this->assertSame( 'yes', $this->get_option_for_blog( $this->other_blog_id, 'woocommerce_enable_coupons' ) );
		$this->assertTrue( $this->term_exists_for_blog( $this->target_blog_id, 'Target Only Category' ) );
		$this->assertFalse( $this->term_exists_for_blog( $this->other_blog_id, 'Target Only Category' ) );
		$this->assertGreaterThan( 0, $this->change_log_count_for_blog( $this->target_blog_id ) );
	}

	public function test_approved_plan_assigns_product_categories_only_on_target_site_and_logs_the_change(): void {
		$initial_blog_id = get_current_blog_id();
		$target_product  = $this->create_product_for_blog( $this->target_blog_id, 'Target product' );
		$other_product   = $this->create_product_for_blog( $this->other_blog_id, 'Other product' );
		$old_category    = $this->create_category_for_blog( $this->target_blog_id, 'Old category' );
		$new_category    = $this->create_category_for_blog( $this->target_blog_id, 'New category' );
		$other_category  = $this->create_category_for_blog( $this->other_blog_id, 'Other category' );
		$this->assign_categories_for_blog( $this->target_blog_id, $target_product, [ $old_category ] );
		$this->assign_categories_for_blog( $this->other_blog_id, $other_product, [ $other_category ] );

		$plan = WooCommerceAbilities::handle_create_plan(
			[
				'target_blog_id' => $this->target_blog_id,
				'operations'     => [
					[
						'operation'    => 'assign_product_categories',
						'product_id'   => $target_product,
						'category_ids' => [ $new_category ],
					],
				],
			]
		);

		$this->assertIsArray( $plan );
		$this->assertSame( 'pending_approval', $plan['status'] );
		$this->assertSame( [ $old_category ], $plan['plan']['operations'][0]['before_category_ids'] );
		$this->assertSame( $initial_blog_id, get_current_blog_id(), 'Planning must restore the caller blog.' );

		$approved = HumanApprovalGate::approve( (int) $plan['approval_request_id'], $this->admin_id );

		$this->assertIsArray( $approved );
		$this->assertSame( HumanApprovalGate::STATUS_EXECUTED, $approved['status'] );
		$this->assertSame( [ $new_category ], $this->get_categories_for_product_on_blog( $this->target_blog_id, $target_product ) );
		$this->assertSame( [ $other_category ], $this->get_categories_for_product_on_blog( $this->other_blog_id, $other_product ) );
		$this->assertSame( $initial_blog_id, get_current_blog_id(), 'Approved execution must restore the caller blog.' );
		$this->assertGreaterThan( 0, $this->change_log_count_for_blog( $this->target_blog_id ) );

		switch_to_blog( $this->target_blog_id );
		$changes = ChangesLog::list(
			[
				'object_id'  => $target_product,
				'revertable' => false,
			]
		);
		restore_current_blog();

		$this->assertSame( 1, $changes['total'] );
	}

	public function test_plan_rejects_duplicate_product_category_assignments(): void {
		$target_product = $this->create_product_for_blog( $this->target_blog_id, 'Target product' );
		$category_one   = $this->create_category_for_blog( $this->target_blog_id, 'Category one' );
		$category_two   = $this->create_category_for_blog( $this->target_blog_id, 'Category two' );

		$result = WooCommerceAbilities::handle_create_plan(
			[
				'target_blog_id' => $this->target_blog_id,
				'operations'     => [
					[
						'operation'    => 'assign_product_categories',
						'product_id'   => $target_product,
						'category_ids' => [ $category_one ],
					],
					[
						'operation'    => 'assign_product_categories',
						'product_id'   => $target_product,
						'category_ids' => [ $category_two ],
					],
				],
			]
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'sd_ai_agent_commerce_product_assignment_duplicate', $result->get_error_code() );
	}

	private function install_changes_log_table_for_blog( int $blog_id ): void {
		switch_to_blog( $blog_id );

		global $wpdb;
		/** @var \wpdb $wpdb */
		$table_name = Database::changes_log_table_name();
		$charset    = $wpdb->get_charset_collate();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test-only custom table with an internally generated table name.
		$wpdb->query(
			"CREATE TABLE {$table_name} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				session_id bigint(20) unsigned NOT NULL DEFAULT 0,
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				object_type varchar(50) NOT NULL DEFAULT '',
				object_id bigint(20) unsigned NOT NULL DEFAULT 0,
				object_title varchar(255) NOT NULL DEFAULT '',
				ability_name varchar(100) NOT NULL DEFAULT '',
				field_name varchar(1000) NOT NULL DEFAULT '',
				before_value longtext NOT NULL,
				after_value longtext NOT NULL,
				reverted tinyint(1) NOT NULL DEFAULT 0,
				reverted_at datetime DEFAULT NULL,
				revertable tinyint(1) NOT NULL DEFAULT 1,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY created_at (created_at)
			) {$charset}"
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		restore_current_blog();
	}

	private function set_option_for_blog( int $blog_id, string $option, string $value ): void {
		switch_to_blog( $blog_id );
		update_option( $option, $value );
		restore_current_blog();
	}

	private function create_product_for_blog( int $blog_id, string $title ): int {
		switch_to_blog( $blog_id );
		$product_id = self::factory()->post->create(
			[
				'post_title' => $title,
				'post_type'  => 'product',
			]
		);
		restore_current_blog();

		return $product_id;
	}

	private function create_category_for_blog( int $blog_id, string $name ): int {
		switch_to_blog( $blog_id );
		$category = wp_insert_term( $name, 'product_cat' );
		restore_current_blog();

		return (int) $category['term_id'];
	}

	/** @param list<int> $category_ids */
	private function assign_categories_for_blog( int $blog_id, int $product_id, array $category_ids ): void {
		switch_to_blog( $blog_id );
		wp_set_object_terms( $product_id, $category_ids, 'product_cat' );
		restore_current_blog();
	}

	/** @return list<int> */
	private function get_categories_for_product_on_blog( int $blog_id, int $product_id ): array {
		switch_to_blog( $blog_id );
		$category_ids = array_map( 'intval', wp_get_object_terms( $product_id, 'product_cat', [ 'fields' => 'ids' ] ) );
		restore_current_blog();
		sort( $category_ids, SORT_NUMERIC );

		return $category_ids;
	}

	private function set_plugin_active_for_blog( int $blog_id, string $plugin_file, bool $active ): void {
		switch_to_blog( $blog_id );
		$active_plugins = array_values(
			array_filter(
				(array) get_option( 'active_plugins', [] ),
				static fn( mixed $active_plugin ): bool => $plugin_file !== $active_plugin
			)
		);
		if ( $active ) {
			$active_plugins[] = $plugin_file;
		}
		update_option( 'active_plugins', $active_plugins );
		restore_current_blog();
	}

	private function set_network_plugin_active( string $plugin_file, bool $active ): void {
		$active_plugins = (array) get_site_option( 'active_sitewide_plugins', [] );
		if ( $active ) {
			$active_plugins[ $plugin_file ] = time();
		} else {
			unset( $active_plugins[ $plugin_file ] );
		}
		update_site_option( 'active_sitewide_plugins', $active_plugins );
		$this->network_active_plugins_changed = true;
	}

	private function get_option_for_blog( int $blog_id, string $option ): string {
		switch_to_blog( $blog_id );
		$value = (string) get_option( $option, '' );
		restore_current_blog();

		return $value;
	}

	private function term_exists_for_blog( int $blog_id, string $name ): bool {
		switch_to_blog( $blog_id );
		$exists = (bool) term_exists( $name, 'product_cat' );
		restore_current_blog();

		return $exists;
	}

	private function change_log_count_for_blog( int $blog_id ): int {
		switch_to_blog( $blog_id );
		$count = ChangesLog::list( [ 'per_page' => 100 ] )['total'];
		restore_current_blog();

		return (int) $count;
	}
}
