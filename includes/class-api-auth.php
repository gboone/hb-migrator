<?php

namespace HBMigrator;

class ApiAuth {

	public static function get_or_create_key(): string {
		$key = get_site_option( 'hbm_api_key' );
		if ( ! $key ) {
			$key = bin2hex( random_bytes( 32 ) );
			update_site_option( 'hbm_api_key', $key );
		}
		return (string) $key;
	}

	public static function verify_request( \WP_REST_Request $request ): bool {
		return self::is_valid_header( (string) $request->get_header( 'authorization' ) );
	}

	/**
	 * Lets requests carrying this install's migration key past a blanket "logged-in users only"
	 * REST block, such as the Force Login plugin's. Without this, the other end of a migration
	 * is refused before the route's own key check ever runs.
	 *
	 * Only this plugin's routes are affected, and each still runs its permission_callback.
	 *
	 * @param \WP_Error|null|bool $result Result of the earlier rest_authentication_errors filters.
	 * @return \WP_Error|null|bool
	 */
	public static function allow_keyed_requests( $result ) {
		if ( ! is_wp_error( $result ) ) {
			return $result;
		}

		$route = (string) ( $GLOBALS['wp']->query_vars['rest_route'] ?? '' );
		if ( 0 !== strpos( $route, '/' . HBM_API_NAMESPACE . '/' ) ) {
			return $result;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared with hash_equals() only.
		$header = (string) wp_unslash( $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '' );

		return self::is_valid_header( $header ) ? null : $result;
	}

	private static function is_valid_header( string $header ): bool {
		if ( 0 !== strpos( $header, 'Bearer ' ) ) {
			return false;
		}
		return hash_equals( self::get_or_create_key(), substr( $header, 7 ) );
	}
}
