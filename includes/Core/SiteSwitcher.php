<?php
/**
 * Authorised multisite site switching for abilities that accept `site_url`.
 *
 * @package SdAiAgent\Core
 */

declare(strict_types=1);

namespace SdAiAgent\Core;

use SdAiAgent\Abilities\ToolCapabilities;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Switches to another network site only when the current user is authorised
 * to run the ability on that site.
 *
 * An ability's permission callback runs on the site the request arrived on, so
 * it cannot vouch for a different target site. Every handler that honours
 * `site_url` must call this helper instead of calling switch_to_blog() itself.
 */
final class SiteSwitcher {

	/**
	 * Resolve a site URL to a blog ID.
	 *
	 * Networks on a non-default port store the port in the site domain
	 * (for example `example.test:8080`), so it is kept. Core matches the
	 * path exactly with a trailing slash, so `/sub` resolves like `/sub/`.
	 *
	 * @param string $site_url Site URL supplied by the caller.
	 * @return int Blog ID, or 0 when no site matches.
	 */
	public static function resolve_blog_id( string $site_url ): int {
		$host = wp_parse_url( $site_url, PHP_URL_HOST );
		$port = wp_parse_url( $site_url, PHP_URL_PORT );
		$path = wp_parse_url( $site_url, PHP_URL_PATH );

		if ( ! is_string( $host ) || '' === $host ) {
			return 0;
		}

		$path = trailingslashit( is_string( $path ) && '' !== $path ? $path : '/' );

		if ( is_int( $port ) ) {
			$blog_id = (int) get_blog_id_from_url( $host . ':' . $port, $path );
			if ( $blog_id > 0 ) {
				return $blog_id;
			}
		}

		// Default ports (and URLs that add one) are stored without it.
		return (int) get_blog_id_from_url( $host, $path );
	}

	/**
	 * Switch to the site at `$site_url` when the current user may run `$ability_id` there.
	 *
	 * The capability check runs after switching, so the current user's roles
	 * and capabilities are evaluated for the target site. A user with no role on
	 * the target site is denied; network super admins pass as in core.
	 *
	 * Unknown and forbidden sites return the same error so the helper cannot be
	 * used to enumerate which sites exist.
	 *
	 * @param string $site_url   Site URL supplied by the caller; empty means the current site.
	 * @param string $ability_id Ability ID whose capability gate must pass on the target site.
	 * @return bool|WP_Error True when switched (caller must restore_current_blog()),
	 *                       false when no switch was needed, WP_Error when denied.
	 */
	public static function switch_for_ability( string $site_url, string $ability_id ): bool|WP_Error {
		if ( '' === $site_url || ! is_multisite() ) {
			return false;
		}

		$blog_id = self::resolve_blog_id( $site_url );

		if ( $blog_id <= 0 ) {
			return self::denied_error();
		}

		if ( get_current_blog_id() === $blog_id ) {
			return false;
		}

		// Never act on a site the user is not a member of (super admins excepted).
		if ( ! is_super_admin() && ! is_user_member_of_blog( get_current_user_id(), $blog_id ) ) {
			return self::denied_error();
		}

		switch_to_blog( $blog_id );

		if ( ! ToolCapabilities::current_user_can( $ability_id ) ) {
			restore_current_blog();
			return self::denied_error();
		}

		return true;
	}

	/**
	 * Uniform denial error for unknown or unauthorised target sites.
	 */
	private static function denied_error(): WP_Error {
		return new WP_Error(
			'sd_ai_agent_site_forbidden',
			__( 'The requested site was not found or you do not have permission to use it.', 'superdav-ai-agent' ),
			array( 'status' => 403 )
		);
	}
}
