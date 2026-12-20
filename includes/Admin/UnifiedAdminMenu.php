<?php

declare(strict_types=1);
/**
 * Unified admin menu for all AI Agent pages.
 *
 * Creates a top-level menu with submenu items, all using a single React app
 * with client-side routing.
 *
 * @package SdAiAgent
 * @license GPL-2.0-or-later
 */

namespace SdAiAgent\Admin;

use SdAiAgent\Core\Features;
use SdAiAgent\Core\InstructionsAddendum;
use SdAiAgent\Core\SpeechLocaleResolver;
use SdAiAgent\Core\WordPressPaths;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class UnifiedAdminMenu {

	const SLUG       = 'sd-ai-agent';
	const CAPABILITY = 'manage_options';
	const ADMIN_ICON = 'sd-ai-agent/agent';

	/** SVG used by the registered WordPress icon and legacy menu fallback. */
	private const ADMIN_ICON_SVG = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor"><path d="M3 4.5A2.5 2.5 0 0 1 5.5 2h7A2.5 2.5 0 0 1 15 4.5v6a2.5 2.5 0 0 1-2.5 2.5H9l-3.8 3.2A.75.75 0 0 1 4 15.62V13A2.5 2.5 0 0 1 2 10.55V4.5h1Zm4.25 2.25a1 1 0 1 0 0 2 1 1 0 0 0 0-2Zm4.5 0a1 1 0 1 0 0 2 1 1 0 0 0 0-2ZM16 1l.55 1.45L18 3l-1.45.55L16 5l-.55-1.45L14 3l1.45-.55L16 1Z"/></svg>';

	/**
	 * Whether this request already registered the icon collection.
	 *
	 * @var bool
	 */
	private static bool $icons_registered = false;

	/**
	 * Whether the native WP 7.0 Connectors page is available.
	 *
	 * On WP 7.0+, the native Connectors page handles provider credential
	 * management. On WP 6.9 with Gutenberg 22.8.0+, the same page is
	 * available via the Gutenberg plugin.
	 *
	 * @return bool True when the Connectors page is available (WP 7.0+ or Gutenberg 22.8.0+).
	 */
	public static function hasNativeConnectorsPage(): bool {
		global $wp_version;

		// Use 7.0-alpha1 as the floor so that pre-release versions
		// (7.0-alpha, 7.0-beta, 7.0-RC2, etc.) are correctly detected.
		// PHP's version_compare() treats RC/beta/alpha as less than the
		// release, so comparing against '7.0' would miss '7.0-RC2'.
		if ( version_compare( $wp_version, '7.0-alpha1', '>=' ) ) {
			return true;
		}
		return false;
	}

	/**
	 * Whether the Gutenberg plugin provides the Connectors page.
	 *
	 * Gutenberg 22.8.0+ backports the WP 7.0 Connectors page to WP 6.9.
	 *
	 * @return bool True when Gutenberg 22.8.0+ is active.
	 */
	public static function hasGutenbergConnectorsPage(): bool {
		if ( ! defined( 'GUTENBERG_VERSION' ) ) {
			return false;
		}
		return version_compare( GUTENBERG_VERSION, '22.8.0', '>=' );
	}

	/**
	 * Get the URL for the Connectors page.
	 *
	 * Always returns the official Connectors page URL. On WP 7.0+ and
	 * Gutenberg 22.8.0+, this page exists natively. On WP 6.9 without
	 * Gutenberg, the page won't exist — the JS layer handles prompting
	 * the user to install Gutenberg.
	 *
	 * @return string Admin URL for the Connectors page.
	 */
	public static function getConnectorsUrl(): string {
		return self::hasNativeConnectorsPage() ? admin_url( 'options-connectors.php' ) : admin_url( 'options-general.php?page=options-connectors-wp-admin' );
	}

	/**
	 * Menu configuration for React Router routes.
	 *
	 * On WP 6.9 (no native Connectors page), a Connectors item is added to
	 * the menu so users can configure provider API keys. On WP 7.0+, the item
	 * is omitted because the native page handles it.
	 *
	 * @return array
	 */
	public static function getMenuItems(): array {
		$registered_icons = self::supportsRegisteredIcons();
		$items            = array(
			array(
				'slug'       => 'chat',
				'label'      => __( 'Chat', 'superdav-ai-agent' ),
				'icon'       => $registered_icons ? 'sd-ai-agent/chat' : 'dashicons-format-chat',
				'position'   => 0,
				'capability' => self::CAPABILITY,
			),
			array(
				'slug'       => 'abilities',
				'label'      => __( 'Abilities', 'superdav-ai-agent' ),
				'icon'       => $registered_icons ? 'sd-ai-agent/tools' : 'dashicons-admin-tools',
				'position'   => 10,
				'capability' => self::CAPABILITY,
			),
			array(
				'slug'       => 'changes',
				'label'      => __( 'Changes', 'superdav-ai-agent' ),
				'icon'       => $registered_icons ? 'sd-ai-agent/changes' : 'dashicons-backup',
				'position'   => 20,
				'capability' => self::CAPABILITY,
			),
			array(
				'slug'       => 'customer-conversations',
				'label'      => __( 'Customer Conversations', 'superdav-ai-agent' ),
				'icon'       => $registered_icons ? 'sd-ai-agent/conversations' : 'dashicons-admin-comments',
				'position'   => 25,
				'capability' => self::CAPABILITY,
			),
		);

		// The Connectors page is handled by WP 7.0+ core or Gutenberg 22.8.0+.
		// No need for a polyfill menu item — users are directed to the
		// official page or prompted to install Gutenberg.

		$items[] = array(
			'slug'       => 'settings',
			'label'      => __( 'Settings', 'superdav-ai-agent' ),
			'icon'       => $registered_icons ? 'sd-ai-agent/settings' : 'dashicons-admin-settings',
			'position'   => 30,
			'capability' => self::CAPABILITY,
		);

		return $items;
	}

	/**
	 * Register the unified admin menu.
	 */
	public static function register(): void {
		self::registerAdminIcons();
		$icon = self::supportsRegisteredIcons()
			? self::ADMIN_ICON
			: 'data:image/svg+xml;base64,' . base64_encode( self::ADMIN_ICON_SVG ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode

		add_menu_page(
			__( 'SD AI Agent', 'superdav-ai-agent' ),
			__( 'AI Agent', 'superdav-ai-agent' ),
			self::CAPABILITY,
			self::SLUG,
			array( __CLASS__, 'render' ),
			$icon,
			30 // Position after Dashboard
		);

		// Submenu items — all point to the same render callback.
		// The first submenu uses the parent slug to replace the auto-generated
		// duplicate WordPress creates when add_menu_page has a render callback.
		$menu_items = self::getMenuItems();
		foreach ( $menu_items as $index => $item ) {
			add_submenu_page(
				self::SLUG,
				$item['label'],
				$item['label'],
				$item['capability'],
				0 === $index ? self::SLUG : self::SLUG . '#/' . $item['slug'],
				array( __CLASS__, 'render' )
			);
		}

		// Hook for enqueuing assets.
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueueAssets' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueueCommands' ) );
	}

	/** Whether WordPress can render namespaced icons in the admin menu. */
	public static function supportsRegisteredIcons(): bool {
		global $wp_version;

		return version_compare( $wp_version, '7.2-alpha1', '>=' )
			&& function_exists( 'wp_register_icon_collection' )
			&& function_exists( 'wp_register_icon' );
	}

	/** Register the private SVG collection used by the plugin admin UI. */
	private static function registerAdminIcons(): void {
		if ( self::$icons_registered || ! self::supportsRegisteredIcons() ) {
			return;
		}

		wp_register_icon_collection(
			'sd-ai-agent',
			array(
				'label'  => __( 'SD AI Agent', 'superdav-ai-agent' ),
				'public' => false,
			)
		);

		$icons = array(
			'agent'         => self::ADMIN_ICON_SVG,
			'chat'          => self::ADMIN_ICON_SVG,
			'tools'         => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor"><path d="M12.7 2.2a5 5 0 0 0-5.9 6.6l-4.4 4.4a2.7 2.7 0 1 0 3.8 3.8l4.4-4.4a5 5 0 0 0 6.6-5.9l-2.8 2.8-2.1-.5-.5-2.1 2.8-2.8a5 5 0 0 0-1.9-1.9Z"/></svg>',
			'changes'       => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor"><path d="M10 2a8 8 0 1 1-7.4 5H5a5.75 5.75 0 1 0 1.2-1.7L8 7H2V1l2.5 2.5A8 8 0 0 1 10 2Zm-1 4h2v4.4l3 1.8-1 1.7-4-2.4V6Z"/></svg>',
			'conversations' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor"><path d="M3 3h10a2 2 0 0 1 2 2v6a2 2 0 0 1-2 2H8l-4 3v-3H3a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2Zm13 4h1a2 2 0 0 1 2 2v7h-2v2l-3-2H9v-1h4a4 4 0 0 0 4-4V7Z"/></svg>',
			'settings'      => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor"><path d="m12.2 2 .5 2a7 7 0 0 1 1.2.7l2-.6 1.1 1.8-1.5 1.5c.1.4.2.9.2 1.4l1.5 1.5-1.1 1.8-2-.6a7 7 0 0 1-1.2.7l-.5 2H10l-.5-2a7 7 0 0 1-1.2-.7l-2 .6-1.1-1.8 1.5-1.5a6 6 0 0 1 0-1.4L5.2 5.9l1.1-1.8 2 .6A7 7 0 0 1 9.5 4l.5-2h2.2ZM11.1 6.5a2.6 2.6 0 1 0 0 5.2 2.6 2.6 0 0 0 0-5.2Z"/></svg>',
		);

		foreach ( $icons as $name => $content ) {
			wp_register_icon(
				'sd-ai-agent/' . $name,
				array(
					'label'   => __( 'SD AI Agent', 'superdav-ai-agent' ),
					'content' => $content,
				)
			);
		}

		self::$icons_registered = true;
	}

	/**
	 * Get the initial route hint for the localized script data.
	 *
	 * PHP never receives URL fragments (browsers strip them before sending HTTP
	 * requests), so deep-link detection must happen client-side. The JS entry
	 * point (index.js) reads window.location.hash directly and uses it as the
	 * authoritative initial route, falling back to this PHP-provided value only
	 * when no hash is present (e.g. a plain admin.php?page=sd-ai-agent load).
	 *
	 * @return string Always 'chat' — the default route when no hash is present.
	 */
	public static function getCurrentRoute(): string {
		return 'chat';
	}

	/**
	 * Enqueue the unified React app.
	 *
	 * Also enqueues the admin-page bundle which exposes window.sdAiAgentChat.
	 * ChatRoute (src/unified-admin/routes/chat.js) calls
	 * window.sdAiAgentChat.mount(container) to embed the full chat UI
	 * (AdminPageApp) inside the #sd-ai-chat-container div. Without this
	 * bundle the mount API is undefined and the chat panel never renders.
	 *
	 * @param string $hook_suffix The current admin page hook suffix.
	 */
	public static function enqueueAssets( string $hook_suffix ): void {
		// Only enqueue on our pages.
		if ( strpos( $hook_suffix, 'toplevel_page_' . self::SLUG ) !== 0 &&
			strpos( $hook_suffix, '_page_' . self::SLUG ) === false ) {
			return;
		}

		$build_dir  = (string) apply_filters( 'sd_ai_agent_build_dir', SD_AI_AGENT_DIR . '/build' );
		$asset_file = $build_dir . '/unified-admin.asset.php';

		if ( ! file_exists( $asset_file ) ) {
			// Show admin notice if build is missing.
			add_action(
				'admin_notices',
				function () {
					echo '<div class="notice notice-error"><p>';
					echo esc_html__( 'SD AI Agent build files are missing. Please run pnpm run build.', 'superdav-ai-agent' );
					echo '</p></div>';
				}
			);
			return;
		}

		/** @var array{dependencies: string[], version: string} $asset */
		$asset = require $asset_file;

		wp_enqueue_style(
			'sd-ai-agent-unified-admin',
			SD_AI_AGENT_URL . 'build/style-unified-admin.css',
			array( 'wp-components' ),
			$asset['version']
		);

		wp_style_add_data( 'sd-ai-agent-unified-admin', 'rtl', 'replace' );

		wp_enqueue_script(
			'sd-ai-agent-unified-admin',
			SD_AI_AGENT_URL . 'build/unified-admin.js',
			$asset['dependencies'],
			$asset['version'],
			true
		);

		wp_set_script_translations( 'sd-ai-agent-unified-admin', 'superdav-ai-agent' );

		// Enqueue the admin-page bundle which sets window.sdAiAgentChat.
		// ChatRoute calls window.sdAiAgentChat.mount(container) to render
		// AdminPageApp inside #sd-ai-chat-container. This bundle must load
		// after unified-admin.js so the container element exists in the DOM.
		$admin_page_asset_file = $build_dir . '/admin-page.asset.php';
		if ( file_exists( $admin_page_asset_file ) ) {
			/** @var array{dependencies: string[], version: string} $admin_page_asset */
			$admin_page_asset = require $admin_page_asset_file;

			wp_enqueue_style(
				'sd-ai-agent-admin-page',
				SD_AI_AGENT_URL . 'build/style-admin-page.css',
				array( 'wp-components' ),
				$admin_page_asset['version']
			);

			wp_style_add_data( 'sd-ai-agent-admin-page', 'rtl', 'replace' );

			// Enqueue the JS-extracted CSS (shared.css and other CSS imported
			// from JS files). wp-scripts splits CSS into style-{entry}.css
			// (from style.css imports) and {entry}.css (from JS imports).
			// Without this, the tool confirmation dialog overlay and other
			// shared component styles are missing.
			wp_enqueue_style(
				'sd-ai-agent-admin-page-components',
				SD_AI_AGENT_URL . 'build/admin-page.css',
				array( 'sd-ai-agent-admin-page' ),
				$admin_page_asset['version']
			);

			wp_style_add_data( 'sd-ai-agent-admin-page-components', 'rtl', 'replace' );

			wp_enqueue_script(
				'sd-ai-agent-admin-page',
				SD_AI_AGENT_URL . 'build/admin-page.js',
				array_merge( $admin_page_asset['dependencies'], array( 'sd-ai-agent-unified-admin' ) ),
				$admin_page_asset['version'],
				true
			);

			wp_set_script_translations( 'sd-ai-agent-admin-page', 'superdav-ai-agent' );
		}

		$current_user   = wp_get_current_user();
		$speech_locales = ( new SpeechLocaleResolver() )->resolve();

		wp_localize_script(
			'sd-ai-agent-unified-admin',
			'sdAiAgentData',
			array(
				'currentUserId'        => get_current_user_id(),
				'currentUserName'      => $current_user->display_name,
				'restNamespace'        => 'sd-ai-agent/v1',
				'ajaxUrl'              => admin_url( 'admin-ajax.php' ),
				'nonce'                => wp_create_nonce( 'wp_rest' ),
				'speechLocales'        => $speech_locales,
				'initialRoute'         => self::getCurrentRoute(),
				'menuItems'            => self::getMenuItems(),
				'connectorsUrl'        => self::getConnectorsUrl(),
				'settingsPageUrl'      => admin_url( 'admin.php?page=sd-ai-agent#/settings' ),
				'accountPageUrl'       => admin_url( 'admin.php?page=sd-ai-agent&tab=superdav-account#/settings' ),
				'canManageBilling'     => current_user_can( 'manage_options' ),
				'advancedInstallUrl'   => current_user_can( 'install_plugins' ) ? admin_url( 'admin.php?page=sd-ai-agent&tab=superdav-account#/settings' ) : '',
				'connectorsAvailable'  => self::hasNativeConnectorsPage() || self::hasGutenbergConnectorsPage() ? '1' : '',
				'screenshotOrigins'    => self::getScreenshotAllowedOrigins(),
				'onboarding_complete'  => \SdAiAgent\Core\OnboardingManager::is_complete(),
				// Provider trace is a debug-only feature. The JS settings page reads
				// this flag to show or hide the Provider Trace tab.
				'wpDebug'              => defined( 'WP_DEBUG' ) && WP_DEBUG ? '1' : '',
				// Feature flags — mirrors Features::all() so JS can gate UI sections
				// without waiting for the /settings REST response.
				'features'             => Features::all(),
				// Instructions addendum data for the Settings UI.
				'instructionsAddendum' => array(
					'value'      => InstructionsAddendum::get_addendum(),
					'updated_at' => InstructionsAddendum::get_updated_at(),
					'max_length' => InstructionsAddendum::MAX_LENGTH,
					'endpoint'   => rest_url( 'sd-ai-agent/v1/instructions' ),
				),
				// File path editor data for FilePathLink component.
				'wpContentDir'         => WordPressPaths::content_dir(),
				'wpPluginDir'          => WordPressPaths::plugins_dir(),
				'wpThemeRoot'          => get_theme_root(),
				'pluginEditorUrl'      => admin_url( 'plugin-editor.php' ),
				'themeEditorUrl'       => admin_url( 'theme-editor.php' ),
				'fileModAllowed'       => array(
					'plugin' => wp_is_file_mod_allowed( 'plugin_files' ),
					'theme'  => wp_is_file_mod_allowed( 'theme_files' ),
				),
			)
		);
	}

	/**
	 * Return origins that screenshot-url may treat as WordPress-owned targets.
	 *
	 * Browser DOM access is still restricted to the current origin, but exposing
	 * the authorized WordPress origins lets the client distinguish a multisite
	 * subdomain from an unrelated external host and return the right guidance.
	 *
	 * @return list<string>
	 */
	public static function getScreenshotAllowedOrigins(): array {
		$urls = array(
			home_url( '/' ),
			site_url( '/' ),
		);

		if ( is_multisite() ) {
			$urls[] = network_home_url( '/' );
			$urls[] = network_site_url( '/' );

			$site_ids = get_sites(
				array(
					'fields'   => 'ids',
					'number'   => (int) apply_filters( 'sd_ai_agent_screenshot_origin_site_limit', 500 ),
					'public'   => 1,
					'archived' => 0,
					'deleted'  => 0,
					'spam'     => 0,
				)
			);

			foreach ( $site_ids as $site_id ) {
				$blog_id = (int) $site_id;
				$urls[]  = get_home_url( $blog_id, '/' );
				$urls[]  = get_site_url( $blog_id, '/' );
			}
		}

		$origins = array();
		foreach ( $urls as $url ) {
			$origin = self::originFromUrl( (string) $url );
			if ( '' !== $origin ) {
				$origins[] = $origin;
			}
		}

		return array_values( array_unique( $origins ) );
	}

	/**
	 * Extract a normalized origin from a URL.
	 *
	 * @param string $url URL to parse.
	 * @return string Origin, or empty string when parsing fails.
	 */
	private static function originFromUrl( string $url ): string {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return '';
		}

		$origin = strtolower( (string) $parts['scheme'] ) . '://' . strtolower( (string) $parts['host'] );
		if ( isset( $parts['port'] ) ) {
			$origin .= ':' . (int) $parts['port'];
		}

		return $origin;
	}

	/**
	 * Register the "Interact with AI" command in the WordPress command palette.
	 *
	 * Registers a command palette entry (Cmd/Ctrl+K) that navigates to the chat page.
	 * Only available to users with manage_options capability and only on screens
	 * where wp-commands is registered.
	 *
	 * @param string $hook_suffix The current admin page hook suffix.
	 */
	public static function enqueueCommands( string $hook_suffix ): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		// Guard: wp-commands script must be registered on this screen.
		if ( ! wp_script_is( 'wp-commands', 'registered' ) ) {
			return;
		}

		wp_enqueue_script( 'wp-commands' );

		$page_url = wp_json_encode( admin_url( 'admin.php?page=' . self::SLUG ) );
		$label    = wp_json_encode( __( 'Interact with AI', 'superdav-ai-agent' ) );
		$inline   = "( function () {\n"
			. "\t'use strict';\n"
			. "\tif ( typeof wp === 'undefined' || ! wp.data ) {\n"
			. "\t\treturn;\n"
			. "\t}\n"
			. "\ttry {\n"
			. "\t\twp.data.dispatch( 'core/commands' ).registerCommand( {\n"
			. "\t\t\tname: 'sd-ai-agent/open',\n"
			. "\t\t\tlabel: " . $label . ",\n"
			. "\t\t\tcallback: function ( { close } ) {\n"
			. "\t\t\t\tclose();\n"
			. "\t\t\t\twindow.location.href = " . $page_url . ";\n"
			. "\t\t\t},\n"
			. "\t\t} );\n"
			. "\t} catch ( _e ) {\n"
			. "\t\t// wp-commands store not available on this page.\n"
			. "\t}\n"
			. '} )();';

		wp_add_inline_script( 'wp-commands', $inline );
	}

	/**
	 * Render the admin page — mount point for React Router app.
	 */
	public static function render(): void {
		?>
		<div class="wrap sdaa-wrap">
			<div id="sdaa-root" class="sdaa-app"></div>
		</div>
		<?php
	}

	/**
	 * Redirect old menu URLs to new unified structure.
	 * Call this on admin_init to handle legacy bookmarks.
	 */
	public static function handleLegacyRedirects(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Safe redirect, no state change.
		$page = isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : '';

		$redirect_map = array(
			'sd-ai-agent-changes'   => admin_url( 'admin.php?page=sd-ai-agent#/changes' ),
			'sd-ai-agent-abilities' => admin_url( 'admin.php?page=sd-ai-agent#/abilities' ),
			'sd-ai-agent-settings'  => admin_url( 'admin.php?page=sd-ai-agent#/settings' ),
		);

		if ( isset( $redirect_map[ $page ] ) ) {
			wp_safe_redirect( $redirect_map[ $page ] );
			exit;
		}
	}
}
