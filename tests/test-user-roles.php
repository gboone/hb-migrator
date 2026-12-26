<?php
/**
 * Tests that per-site user roles survive a migration (GitHub issue #1).
 */

use HBMigrator\Destination\TermImporter;
use HBMigrator\Destination\UserImporter;
use HBMigrator\MigrationRegistry;
use HBMigrator\QueueTable;
use HBMigrator\Source\UserReader;

class Test_User_Roles extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		QueueTable::maybe_create_or_upgrade();
	}

	public function tear_down(): void {
		remove_all_filters( 'pre_http_request' );
		parent::tear_down();
	}

	/**
	 * Imports one source user and creates a destination subsite per source blog ID.
	 *
	 * @return array{0:WP_User, 1:array<int,int>} The user and source => destination blog IDs.
	 */
	private function migrate( array $site_roles, bool $roles_filtered = true ): array {
		$user = [
			'source_user_id'  => 700,
			'user_login'      => 'rolesuser',
			'user_email'      => 'rolesuser@example.test',
			'display_name'    => 'Roles User',
			'user_registered' => '2024-01-01 00:00:00',
			'user_url'        => '',
			'site_roles'      => array_map( fn( $r ) => [ 'blog_id' => $r[0], 'role' => $r[1] ], $site_roles ),
		];
		if ( $roles_filtered ) {
			$user['roles_filtered'] = true;
		}

		add_filter( 'pre_http_request', function ( $preempt, $args, $url ) use ( $user ) {
			return [
				'response' => [ 'code' => 200, 'message' => 'OK' ],
				'body'     => wp_json_encode( false !== strpos( $url, '/source/users' ) ? [ $user ] : [] ),
				'headers'  => new WpOrg\Requests\Utility\CaseInsensitiveDictionary(),
				'cookies'  => [],
				'filename' => null,
			];
		}, 10, 3 );

		$mid = MigrationRegistry::create_migration( 'https://93.184.216.34', 'key', null, [] );
		MigrationRegistry::update_migration_status( $mid, 'running' );

		$jobs = [];
		foreach ( array_unique( array_column( $site_roles, 0 ) ) as $blog_id ) {
			$jobs[ $blog_id ] = MigrationRegistry::create_site_job( $mid, $blog_id, "s{$blog_id}.test", "https://s{$blog_id}.test", '', "/roles-{$blog_id}/" );
		}

		UserImporter::process( $mid, 0, 0 );

		$blogs = [];
		foreach ( $jobs as $blog_id => $job_id ) {
			TermImporter::process( $job_id, 0, 0 );
			$blogs[ $blog_id ] = (int) MigrationRegistry::get_site_job( $job_id )->dest_blog_id;
		}

		return [ get_user_by( 'login', 'rolesuser' ), $blogs ];
	}

	private function roles_on( int $user_id, int $blog_id ): array {
		return array_values( ( new WP_User( $user_id, '', $blog_id ) )->roles );
	}

	public function test_each_site_keeps_its_own_role_and_main_site_is_not_joined(): void {
		$expected = [ 2 => 'editor', 3 => 'editor', 4 => 'administrator', 5 => 'contributor', 6 => 'administrator' ];

		[ $user, $blogs ] = $this->migrate( array_map( null, array_keys( $expected ), array_values( $expected ) ) );

		foreach ( $expected as $source_blog_id => $role ) {
			$this->assertSame( [ $role ], $this->roles_on( $user->ID, $blogs[ $source_blog_id ] ) );
		}
		$this->assertFalse( is_user_member_of_blog( $user->ID, get_main_site_id() ) );
	}

	public function test_multiple_roles_on_one_site_are_all_kept(): void {
		[ $user, $blogs ] = $this->migrate( [ [ 2, 'editor' ], [ 2, 'author' ] ] );

		$this->assertEqualsCanonicalizing( [ 'editor', 'author' ], $this->roles_on( $user->ID, $blogs[2] ) );
	}

	public function test_unfiltered_capabilities_from_an_older_source_are_ignored(): void {
		[ $user, $blogs ] = $this->migrate( [ [ 2, 'editor' ], [ 2, 'manage_options' ] ], false );

		$this->assertSame( [ 'editor' ], $this->roles_on( $user->ID, $blogs[2] ) );
		switch_to_blog( $blogs[2] ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.switch_to_blog_switch_to_blog -- Test assertion.
		$can_manage = user_can( $user->ID, 'manage_options' );
		restore_current_blog();
		$this->assertFalse( $can_manage );
	}

	public function test_reader_sends_only_enabled_registered_roles(): void {
		$blog_id = self::factory()->blog->create();
		$user_id = self::factory()->user->create( [ 'user_login' => 'readerroles' ] );
		add_user_to_blog( $blog_id, $user_id, 'editor' );

		switch_to_blog( $blog_id ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.switch_to_blog_switch_to_blog -- Test fixture.
		$user = new WP_User( $user_id );
		$user->add_cap( 'manage_thing' );
		$user->add_cap( 'administrator', false );
		restore_current_blog();

		$request = new WP_REST_Request();
		$request->set_param( 'per_page', 500 );
		$rows = array_column( UserReader::get_users( $request )->get_data(), null, 'user_login' );
		$row  = $rows['readerroles'];

		$roles = array_column( array_filter( $row['site_roles'], fn( $r ) => $r['blog_id'] === $blog_id ), 'role' );
		$this->assertSame( [ 'editor' ], $roles );
		$this->assertTrue( $row['roles_filtered'] );
	}
}
