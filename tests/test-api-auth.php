<?php
/**
 * Tests that keyed migration requests get past a "logged-in users only" REST block.
 */

use HBMigrator\ApiAuth;

class Test_Api_Auth extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( 0 );
		// Same shape as the Force Login plugin's filter.
		add_filter(
			'rest_authentication_errors',
			fn( $result ) => null === $result && ! is_user_logged_in()
				? new WP_Error( 'rest_unauthorized', 'Blocked.', [ 'status' => 401 ] )
				: $result,
			99
		);
	}

	public function tear_down(): void {
		unset( $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $GLOBALS['wp']->query_vars['rest_route'] );
		parent::tear_down();
	}

	private function authenticate( string $route, ?string $token, string $server_key = 'HTTP_AUTHORIZATION' ) {
		$GLOBALS['wp']->query_vars['rest_route'] = $route;
		if ( null !== $token ) {
			$_SERVER[ $server_key ] = 'Bearer ' . $token;
		}
		return apply_filters( 'rest_authentication_errors', null );
	}

	public function test_valid_key_passes_on_migrator_routes(): void {
		$this->assertNull( $this->authenticate( '/hb-migrator/v1/source/sites', ApiAuth::get_or_create_key() ) );
	}

	public function test_valid_key_passes_when_the_server_redirects_the_header(): void {
		$result = $this->authenticate( '/hb-migrator/v1/source/users', ApiAuth::get_or_create_key(), 'REDIRECT_HTTP_AUTHORIZATION' );

		$this->assertNull( $result );
	}

	public function test_wrong_or_missing_key_stays_blocked(): void {
		$this->assertWPError( $this->authenticate( '/hb-migrator/v1/source/sites', 'not-the-key' ) );
		unset( $_SERVER['HTTP_AUTHORIZATION'] );
		$this->assertWPError( $this->authenticate( '/hb-migrator/v1/source/sites', null ) );
	}

	public function test_valid_key_does_not_open_other_routes(): void {
		$this->assertWPError( $this->authenticate( '/wp/v2/posts', ApiAuth::get_or_create_key() ) );
	}
}
