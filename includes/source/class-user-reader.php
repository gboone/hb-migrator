<?php

namespace HBMigrator\Source;

class UserReader {

	public static function get_users( \WP_REST_Request $request ): \WP_REST_Response {
		$per_page = min( (int) ( $request->get_param( 'per_page' ) ?: 100 ), 500 );
		$offset   = max( 0, (int) $request->get_param( 'offset' ) );

		$users = get_users( [
			'number'  => $per_page,
			'offset'  => $offset,
			'blog_id' => 0,
			'orderby' => 'ID',
			'order'   => 'ASC',
		] );

		$data = [];
		foreach ( $users as $user ) {
			// Collect per-site roles.
			$site_roles = [];
			$blogs      = get_blogs_of_user( $user->ID );
			foreach ( $blogs as $blog ) {
				foreach ( self::get_site_roles( $user->ID, (int) $blog->userblog_id ) as $role ) {
					$site_roles[] = [
						'blog_id' => (int) $blog->userblog_id,
						'role'    => $role,
					];
				}
			}

			$data[] = [
				'user_login'      => $user->user_login,
				'user_email'      => $user->user_email,
				'display_name'    => $user->display_name,
				'user_registered' => $user->user_registered,
				'user_url'        => $user->user_url,
				'description'     => get_user_meta( $user->ID, 'description', true ),
				'first_name'      => get_user_meta( $user->ID, 'first_name', true ),
				'last_name'       => get_user_meta( $user->ID, 'last_name', true ),
				'source_user_id'  => (int) $user->ID,
				'site_roles'      => $site_roles,
				// Tells the destination that site_roles holds only real role names.
				'roles_filtered'  => true,
			];
		}

		return new \WP_REST_Response( $data );
	}

	/**
	 * The capabilities meta mixes role names with individually granted (or explicitly denied)
	 * capabilities. Only enabled entries that are registered roles on that site are roles.
	 *
	 * @return string[]
	 */
	private static function get_site_roles( int $user_id, int $blog_id ): array {
		global $wpdb;

		// switch_to_blog() only exists on multisite; a single-site source has nothing to switch.
		if ( is_multisite() ) {
			switch_to_blog( $blog_id ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.switch_to_blog_switch_to_blog -- Only needs the site's saved roles, which WordPress reloads on switch.
		}

		$caps  = get_user_meta( $user_id, $wpdb->get_blog_prefix( $blog_id ) . 'capabilities', true );
		$roles = is_array( $caps )
			? array_values( array_filter( array_keys( array_filter( $caps ) ), [ wp_roles(), 'is_role' ] ) )
			: [];

		if ( is_multisite() ) {
			restore_current_blog();
		}

		return $roles;
	}
}
