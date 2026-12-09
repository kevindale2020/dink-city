<?php
/**
 * Keeps account login names private. By default WordPress shows them in
 * author pages (/author/NAME/, and ?author=1 redirects there), in the users
 * sitemap, and in the public users REST API. This site has no blog authors,
 * so all three are turned off. Logged-in editors (Elementor, the block
 * editor) still get the users API.
 */

defined( 'ABSPATH' ) || exit;

add_filter(
	'wp_sitemaps_add_provider',
	static fn( $provider, string $name ) => 'users' === $name ? false : $provider,
	10,
	2
);

add_action(
	'template_redirect',
	static function (): void {
		if ( is_author() || isset( $_GET['author'] ) ) {
			wp_safe_redirect( home_url( '/' ), 301 );
			exit;
		}
	},
	1
);

add_filter(
	'rest_endpoints',
	static function ( array $endpoints ): array {
		if ( is_user_logged_in() ) {
			return $endpoints;
		}
		foreach ( array_keys( $endpoints ) as $route ) {
			if ( str_starts_with( $route, '/wp/v2/users' ) ) {
				unset( $endpoints[ $route ] );
			}
		}
		return $endpoints;
	}
);
