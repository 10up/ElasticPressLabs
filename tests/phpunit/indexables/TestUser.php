<?php
/**
 * Test user indexable functionality
 *
 * @package ElasticPressLabs
 */

namespace ElasticPressLabsTest;

use ElasticPress;

/**
 * Test user indexable class
 */
class TestUser extends BaseTestCase {
	/**
	 * Checking if HTTP request returns 404 status code.
	 *
	 * @var boolean
	 */
	public $is_404 = false;

	/**
	 * Setup each test.
	 */
	public function set_up() {
		global $wpdb;
		parent::set_up();
		$wpdb->suppress_errors();

		\ElasticPress\register_indexable_posts();

		$instance = new \ElasticPressLabs\Feature\Users();
		ElasticPress\Features::factory()->register_feature( $instance );

		ElasticPress\Features::factory()->activate_feature( 'users' );
		ElasticPress\Features::factory()->setup_features();

		ElasticPress\Indexables::factory()->get( 'user' )->delete_index();
		ElasticPress\Indexables::factory()->get( 'user' )->put_mapping();

		ElasticPress\Indexables::factory()->get( 'user' )->sync_manager->sync_queue = [];

		$admin_id = $this->factory->user->create(
			[
				'role'          => 'administrator',
				'user_login'    => 'test_admin',
				'first_name'    => 'Mike',
				'last_name'     => 'Mickey',
				'display_name'  => 'mikey',
				'user_email'    => 'mikey@gmail.com',
				'user_nicename' => 'mike',
				'user_url'      => 'http://abc.com',
			]
		);

		grant_super_admin( $admin_id );

		wp_set_current_user( $admin_id );

		// Need to call this since it's hooked to init
		ElasticPress\Features::factory()->get_registered_feature( 'users' )->search_setup();
	}

	/**
	 * Get User feature
	 *
	 * @return ElasticPress\Feature\Users
	 */
	protected function get_feature() {
		return ElasticPress\Features::factory()->get_registered_feature( 'users' );
	}

	/**
	 * Create and index users for testing
	 */
	public function createAndIndexUsers() {
		ElasticPress\Indexables::factory()->get( 'user' )->sync_manager->add_to_queue( 1 );

		ElasticPress\Indexables::factory()->get( 'user' )->bulk_index(
			array_keys( ElasticPress\Indexables::factory()->get( 'user' )->sync_manager->sync_queue[1] )
		);

		$user_1 = $this->ep_factory->user->create(
			[
				'user_login'   => 'user1-author',
				'role'         => 'author',
				'first_name'   => 'Dave',
				'last_name'    => 'Smith',
				'display_name' => 'dave',
				'user_email'   => 'dave@gmail.com',
				'user_url'     => 'http://bac.com',
				'meta_input'   => [
					'user_1_key' => 'value1',
					'user_num'   => 5,
					'long_key'   => 'here is a text field',
				],
			]
		);

		$user_2 = $this->ep_factory->user->create(
			[
				'user_login'   => 'user2-contributor',
				'role'         => 'contributor',
				'first_name'   => 'Zoey',
				'last_name'    => 'Johnson',
				'display_name' => 'Zoey',
				'user_email'   => 'zoey@gmail.com',
				'user_url'     => 'http://google.com',
				'meta_input'   => [
					'user_2_key' => 'value2',
				],
			]
		);

		$user_3 = $this->ep_factory->user->create(
			[
				'user_login'   => 'user3-editor',
				'role'         => 'editor',
				'first_name'   => 'Joe',
				'last_name'    => 'Doe',
				'display_name' => 'joe',
				'user_email'   => 'joe@gmail.com',
				'user_url'     => 'http://cab.com',
				'meta_input'   => [
					'user_3_key' => 'value3',
					'user_num'   => 5,
				],
			]
		);

		ElasticPress\Elasticsearch::factory()->refresh_indices();

		return [ $user_1, $user_2, $user_3 ];
	}

	/**
	 * Clean up after each test. Reset our mocks
	 */
	public function tear_down() {
		parent::tear_down();

		$this->fired_actions = array();
	}

	/**
	 * Test a simple user sync
	 *
	 * @group user
	 */
	public function testUserSync() {
		add_action(
			'ep_sync_user_on_transition',
			function () {
				$this->fired_actions['ep_sync_user_on_transition'] = true;
			}
		);

		ElasticPress\Indexables::factory()->get( 'user' )->sync_manager->sync_queue = [];

		$user_id = $this->factory->user->create( array( 'role' => 'administrator' ) );

		$this->assertEquals( 1, count( ElasticPress\Indexables::factory()->get( 'user' )->sync_manager->sync_queue ) );

		ElasticPress\Indexables::factory()->get( 'user' )->index( $user_id );

		ElasticPress\Elasticsearch::factory()->refresh_indices();

		$this->assertTrue( ! empty( $this->fired_actions['ep_sync_user_on_transition'] ) );

		$user = ElasticPress\Indexables::factory()->get( 'user' )->get( $user_id );
		$this->assertTrue( ! empty( $user ) );
	}

	/**
	 * Test a simple user sync with meta
	 *
	 * @group user
	 */
	public function testUserSyncMeta() {
		$user_id = $this->factory->user->create( array( 'role' => 'administrator' ) );

		update_user_meta( $user_id, 'new_meta', 'test' );

		ElasticPress\Indexables::factory()->get( 'user' )->index( $user_id );

		ElasticPress\Elasticsearch::factory()->refresh_indices();

		$user = ElasticPress\Indexables::factory()->get( 'user' )->get( $user_id );

		$this->assertEquals( 'test', $user['meta']['new_meta'][0]['value'] );
	}

	/**
	 * Test a simple user sync on meta update
	 *
	 * @group user
	 */
	public function testUserSyncOnMetaUpdate() {
		$user_id = $this->factory->user->create( array( 'role' => 'administrator' ) );

		ElasticPress\Indexables::factory()->get( 'user' )->sync_manager->sync_queue = [];

		update_user_meta( $user_id, 'test_key', true );

		$this->assertEquals( 1, count( ElasticPress\Indexables::factory()->get( 'user' )->sync_manager->sync_queue ) );
		$this->assertTrue( ! empty( ElasticPress\Indexables::factory()->get( 'user' )->sync_manager->add_to_queue( $user_id ) ) );
	}

	/**
	 * Test user sync kill. Note we can't actually check Elasticsearch here due to how the
	 * code is structured.
	 *
	 * @group user
	 */
	public function testUserSyncKill() {
		$created_user_id = $this->factory->user->create( array( 'role' => 'administrator' ) );

		add_action(
			'ep_sync_user_on_transition',
			function () {
				$this->fired_actions['ep_sync_user_on_transition'] = true;
			}
		);

		add_filter(
			'ep_user_sync_kill',
			function ( $kill, $user_id ) use ( $created_user_id ) {
				if ( $created_user_id === $user_id ) {
					return true;
				}

				return $kill;
			},
			10,
			2
		);

		ElasticPress\Indexables::factory()->get( 'user' )->sync_manager->action_sync_on_update( $created_user_id );

		$this->assertTrue( empty( $this->fired_actions['ep_sync_user_on_transition'] ) );
	}

	/**
	 * Test a basic user query with and without ElasticPress
	 *
	 * @group user
	 */
	public function testBasicUserQuery() {
		$this->createAndIndexUsers();

		// First try without ES and make sure everything is right.
		$user_query = new \WP_User_Query(
			[
				'number' => 10,
			]
		);

		$this->assertArrayNotHasKey( 'elasticsearch_success', $user_query->query_vars );
		$this->assertEquals( 5, count( $user_query->results ) );
		$this->assertEquals( 5, $user_query->total_users );

		// Now try with Elasticsearch.
		$user_query = new \WP_User_Query(
			[
				'ep_integrate' => true,
				'number'       => 10,
			]
		);

		$this->assertTrue( $user_query->query_vars['elasticsearch_success'] );
		$this->assertEquals( 5, count( $user_query->results ) );
		$this->assertEquals( 5, $user_query->total_users );
	}

	/**
	 * Test user query number parameter
	 *
	 * @group user
	 */
	public function testUserQueryNumber() {
		$this->createAndIndexUsers();

		$user_query = new \WP_User_Query(
			[
				'ep_integrate' => true,
				'number'       => 1,
			]
		);

		$this->assertEquals( 1, count( $user_query->results ) );
		$this->assertEquals( 5, $user_query->total_users );

		$this->ep_factory->user->create_many( 15 );
		ElasticPress\Elasticsearch::factory()->refresh_indices();

		$user_query = new \WP_User_Query(
			[
				'ep_integrate' => true,
			]
		);

		$this->assertTrue( $user_query->query_vars['elasticsearch_success'] );
		$this->assertEquals( 20, count( $user_query->results ) );
		$this->assertEquals( 20, $user_query->total_users );
	}

	/**
	 * Test user query number parameter
	 *
	 * @group user
	 */
	public function testUserQueryOffset() {
		$this->createAndIndexUsers();

		$user_query = new \WP_User_Query(
			[
				'ep_integrate' => true,
				'number'       => 1,
			]
		);

		$first_user = $user_query->results[0];

		$user_query = new \WP_User_Query(
			[
				'ep_integrate' => true,
				'number'       => 1,
				'offset'       => 1,
			]
		);

		$this->assertTrue( $user_query->query_vars['elasticsearch_success'] );
		$this->assertNotEquals( $first_user->ID, $user_query->results[0]->ID );
	}

	/**
	 * Test user query paged parameter
	 *
	 * @group user
	 */
	public function testUserQueryPaged() {
		$this->createAndIndexUsers();

		$user_query = new \WP_User_Query(
			[
				'ep_integrate' => true,
				'number'       => 1,
			]
		);

		$first_user = $user_query->results[0];

		$user_query = new \WP_User_Query(
			[
				'ep_integrate' => true,
				'number'       => 1,
				'paged'        => 2,
			]
		);

		$this->assertTrue( $user_query->query_vars['elasticsearch_success'] );
		$this->assertNotEquals( $first_user->ID, $user_query->results[0]->ID );
	}

	/**
	 * Test user query role paramter
	 *
	 * @group user
	 */
	public function testUserQueryRole() {
		$this->createAndIndexUsers();

		$user_query = new \WP_User_Query(
			[
				'ep_integrate' => true,
				'role'         => 'editor',
			]
		);

		$this->assertTrue( $user_query->query_vars['elasticsearch_success'] );
		$this->assertEquals( 1, $user_query->total_users );
		$this->assertTrue( in_array( 'editor', $user_query->results[0]->roles, true ) );
	}

	/**
	 * Test user query include parameter
	 *
	 * @group user
	 */
	public function testUserInclude() {
		$this->createAndIndexUsers();

		$user_query = new \WP_User_Query(
			[
				'ep_integrate' => true,
				'include'      => [ 1 ],
			]
		);

		$this->assertTrue( $user_query->query_vars['elasticsearch_success'] );
		$this->assertEquals( 1, $user_query->total_users );
		$this->assertEquals( 1, $user_query->results[0]->ID );
	}

	/**
	 * Test user query exclude parameter
	 *
	 * @group user
	 */
	public function testUserExclude() {
		$this->createAndIndexUsers();

		$user_query = new \WP_User_Query(
			[
				'ep_integrate' => true,
				'exclude'      => [ 1 ],
			]
		);

		$this->assertTrue( $user_query->query_vars['elasticsearch_success'] );
		$this->assertEquals( 4, $user_query->total_users );
	}

	/**
	 * Test user query login parameter
	 *
	 * @group user
	 */
	public function testUserQueryLogin() {
		$this->createAndIndexUsers();

		$user_query = new \WP_User_Query(
			[
				'ep_integrate' => true,
				'login'        => 'test_admin',
			]
		);

		$this->assertTrue( $user_query->query_vars['elasticsearch_success'] );
		$this->assertEquals( 1, $user_query->total_users );
		$this->assertEquals( 'test_admin', $user_query->results[0]->user_login );
	}

	/**
	 * Test user query login__in paramter
	 *
	 * @group user
	 */
	public function testUserQueryLoginIn() {
		$this->createAndIndexUsers();

		$user_query = new \WP_User_Query(
			[
				'ep_integrate' => true,
				'login__in'    => [ 'test_admin' ],
			]
		);

		$this->assertTrue( $user_query->query_vars['elasticsearch_success'] );
		$this->assertEquals( 1, $user_query->total_users );
		$this->assertEquals( 'test_admin', $user_query->results[0]->user_login );
	}

	/**
	 * Test user query login__not_in paramter
	 *
	 * @group user
	 */
	public function testUserQueryLoginNotIn() {
		$this->createAndIndexUsers();

		$user_query = new \WP_User_Query(
			[
				'ep_integrate'  => true,
				'login__not_in' => [ 'test_admin' ],
			]
		);

		$this->assertTrue( $user_query->query_vars['elasticsearch_success'] );
		$this->assertEquals( 4, $user_query->total_users );
	}

	/**
	 * Test user query login, login__in, and login__not_in with an underscore login.
	 *
	 * @group user
	 */
	public function testUserQueryLoginWithUnderscore() {
		$this->createAndIndexUsers();

		$this->ep_factory->user->create(
			[
				'user_login' => 'jane_doe',
				'role'       => 'subscriber',
				'user_email' => 'jane_doe@example.com',
			]
		);

		ElasticPress\Elasticsearch::factory()->refresh_indices();

		$login_query = new \WP_User_Query(
			[
				'ep_integrate' => true,
				'login'        => 'jane_doe',
			]
		);

		$this->assertTrue( $login_query->query_vars['elasticsearch_success'] );
		$this->assertEquals( 1, $login_query->total_users );
		$this->assertEquals( 'jane_doe', $login_query->results[0]->user_login );

		$login_in_query = new \WP_User_Query(
			[
				'ep_integrate' => true,
				'login__in'    => [ 'jane_doe' ],
			]
		);

		$this->assertTrue( $login_in_query->query_vars['elasticsearch_success'] );
		$this->assertEquals( 1, $login_in_query->total_users );
		$this->assertEquals( 'jane_doe', $login_in_query->results[0]->user_login );

		$login_not_in_query = new \WP_User_Query(
			[
				'ep_integrate'  => true,
				'login__not_in' => [ 'jane_doe' ],
			]
		);

		$this->assertTrue( $login_not_in_query->query_vars['elasticsearch_success'] );
		$this->assertEquals( 5, $login_not_in_query->total_users );
		$this->assertNotContains( 'jane_doe', wp_list_pluck( $login_not_in_query->results, 'user_login' ) );
	}

	/**
	 * Test user query nicename parameter
	 *
	 * @group user
	 */
	public function testUserQueryNicename() {
		$this->createAndIndexUsers();

		$user_query = new \WP_User_Query(
			[
				'ep_integrate' => true,
				'nicename'     => 'mike',
			]
		);

		$this->assertTrue( $user_query->query_vars['elasticsearch_success'] );
		$this->assertEquals( 1, $user_query->total_users );
		$this->assertEquals( 'mike', $user_query->results[0]->user_nicename );
	}

	/**
	 * Test user query nicename__in parameter
	 *
	 * @group user
	 */
	public function testUserQueryNicenameIn() {
		$this->createAndIndexUsers();

		$user_query = new \WP_User_Query(
			[
				'ep_integrate' => true,
				'nicename__in' => [ 'mike' ],
			]
		);

		$this->assertTrue( $user_query->query_vars['elasticsearch_success'] );
		$this->assertEquals( 1, $user_query->total_users );
		$this->assertEquals( 'mike', $user_query->results[0]->user_nicename );
	}

	/**
	 * Test user query nicename__in parameter
	 *
	 * @group user
	 */
	public function testUserQueryNicenameNotIn() {
		$this->createAndIndexUsers();

		$user_query = new \WP_User_Query(
			[
				'ep_integrate'     => true,
				'nicename__not_in' => [ 'mike' ],
			]
		);

		$this->assertTrue( $user_query->query_vars['elasticsearch_success'] );
		$this->assertEquals( 4, $user_query->total_users );
	}

	/**
	 * Test user query role__not_in paramter
	 *
	 * @group user
	 */
	public function testUserQueryRoleNotIn() {
		$this->createAndIndexUsers();

		$user_query = new \WP_User_Query(
			[
				'ep_integrate' => true,
				'role__not_in' => [ 'editor' ],
			]
		);

		$this->assertTrue( $user_query->query_vars['elasticsearch_success'] );

		foreach ( $user_query->results as $user ) {
			$this->assertFalse( in_array( 'editor', $user_query->results[0]->roles, true ) );
		}
	}

	/**
	 * Test user query role__in paramter
	 *
	 * @group user
	 */
	public function testUserQueryRoleIn() {
		$this->createAndIndexUsers();

		$user_query = new \WP_User_Query(
			[
				'ep_integrate' => true,
				'role__in'     => [
					'editor',
					'author',
				],
			]
		);

		$this->assertTrue( $user_query->query_vars['elasticsearch_success'] );

		foreach ( $user_query->results as $user ) {
			$this->assertTrue( ( in_array( 'editor', $user_query->results[0]->roles, true ) || in_array( 'author', $user_query->results[0]->roles, true ) ) );
		}
	}

	/**
	 * Test user query orderby paramter where we are ordering by display name
	 *
	 * @group user
	 */
	public function testUserQueryOrderbyDisplayName() {
		$users_id = $this->createAndIndexUsers();

		$user_query = new \WP_User_Query(
			[
				'ep_integrate' => true,
				'orderby'      => 'display_name',
			]
		);

		$this->assertTrue( $user_query->query_vars['elasticsearch_success'] );

		$users_id_fetched = wp_list_pluck( $user_query->results, 'ID' );

		$this->assertCount( 5, $user_query->results );

		foreach ( $users_id as $user_id ) {
			$this->assertContains( $user_id, $users_id_fetched );
		}

		$users_display_name_fetched = wp_list_pluck( $user_query->results, 'display_name' );

		$this->assertEquals( 'admin', $users_display_name_fetched[0] );
		$this->assertEquals( 'Zoey', $users_display_name_fetched[4] );
	}

	/**
	 * Test order by display_name in format_args().
	 *
	 * We should not use a text/string field to sort
	 * in Elasticsearch.
	 *
	 * @group user
	 */
	public function testFormatArgsOrderByDisplayName() {
		$user = new \ElasticPressLabs\Indexable\User\User();

		$user_query = new \WP_User_Query();

		$args = $user->format_args(
			[
				'orderby' => 'display_name',
			],
			$user_query
		);

		$this->assertArrayHasKey( 'display_name.sortable', $args['sort'][0] );
		$this->assertArrayNotHasKey( 'display_name', $args['sort'][0] );

		$args = $user->format_args(
			[
				'orderby' => 'name',
			],
			$user_query
		);

		$this->assertArrayHasKey( 'display_name.sortable', $args['sort'][0] );
		$this->assertArrayNotHasKey( 'display_name', $args['sort'][0] );
	}

	/**
	 * Test user query orderby paramter where we are ordering by user_nicename
	 *
	 * @group user
	 */
	public function testUserQueryOrderbyUserNicename() {
		$users_id = $this->createAndIndexUsers();

		$user_query = new \WP_User_Query(
			[
				'ep_integrate' => true,
				'orderby'      => 'user_nicename',
			]
		);

		$this->assertTrue( $user_query->query_vars['elasticsearch_success'] );

		$users_id_fetched = wp_list_pluck( $user_query->results, 'ID' );

		$this->assertCount( 5, $user_query->results );

		foreach ( $users_id as $user_id ) {
			$this->assertContains( $user_id, $users_id_fetched );
		}

		$users_display_name_fetched = wp_list_pluck( $user_query->results, 'display_name' );

		// Check if 'admin' is the first user
		$this->assertEquals( 'admin', $users_display_name_fetched[0] );
	}

	/**
	 * Test order by user_nicename in format_args().
	 *
	 * We should not use a text/string field to sort
	 * in Elasticsearch.
	 *
	 * @return void  * @group user
	 */
	public function testFormatArgsOrderByUserNicename() {
		$user = new \ElasticPressLabs\Indexable\User\User();

		$user_query = new \WP_User_Query();

		$args = $user->format_args(
			[
				'orderby' => 'user_nicename',
			],
			$user_query
		);

		$this->assertArrayHasKey( 'user_nicename.raw', $args['sort'][0] );
		$this->assertArrayNotHasKey( 'user_nicename', $args['sort'][0] );

		$args = $user->format_args(
			[
				'orderby' => 'nicename',
			],
			$user_query
		);

		$this->assertArrayHasKey( 'user_nicename.raw', $args['sort'][0] );
		$this->assertArrayNotHasKey( 'user_nicename', $args['sort'][0] );
	}

	/**
	 * Test user query orderby parameter where we are ordering by user_email
	 *
	 * @group user
	 */
	public function testUserQueryOrderbyUserEmail() {
		$users_id = $this->createAndIndexUsers();

		$user_query = new \WP_User_Query(
			[
				'ep_integrate' => true,
				'orderby'      => 'user_email',
			]
		);

		$this->assertTrue( $user_query->query_vars['elasticsearch_success'] );

		$users_id_fetched = wp_list_pluck( $user_query->results, 'ID' );

		$this->assertCount( 5, $user_query->results );

		foreach ( $users_id as $user_id ) {
			$this->assertContains( $user_id, $users_id_fetched );
		}

		$users_display_name_fetched = wp_list_pluck( $user_query->results, 'display_name' );

		// Check if 'admin' is the first user
		$this->assertEquals( 'admin', $users_display_name_fetched[0] );
	}

	/**
	 * Test order by user_email in format_args().
	 *
	 * We should not use a text/string field to sort
	 * in Elasticsearch.
	 *
	 * @return void
	 * @group user
	 */
	public function testFormatArgsOrderByUserEmail() {
		$user = new \ElasticPressLabs\Indexable\User\User();

		$user_query = new \WP_User_Query();

		$args = $user->format_args(
			[
				'orderby' => 'user_email',
			],
			$user_query
		);

		$this->assertArrayHasKey( 'user_email.raw', $args['sort'][0] );
		$this->assertArrayNotHasKey( 'user_email', $args['sort'][0] );

		$args = $user->format_args(
			[
				'orderby' => 'user_email',
			],
			$user_query
		);

		$this->assertArrayHasKey( 'user_email.raw', $args['sort'][0] );
		$this->assertArrayNotHasKey( 'user_email', $args['sort'][0] );
	}

	/**
	 * Test user query orderby parameter where we are ordering by user_url
	 *
	 * @group user
	 */
	public function testUserQueryOrderbyUserUrl() {
		$users_id = $this->createAndIndexUsers();

		$user_query = new \WP_User_Query(
			[
				'ep_integrate' => true,
				'orderby'      => 'user_url',
			]
		);

		$this->assertTrue( $user_query->query_vars['elasticsearch_success'] );

		$users_id_fetched = wp_list_pluck( $user_query->results, 'ID' );

		$this->assertCount( 5, $user_query->results );

		foreach ( $users_id as $user_id ) {
			$this->assertContains( $user_id, $users_id_fetched );
		}

		$users_display_name_fetched = wp_list_pluck( $user_query->results, 'display_name' );

		$this->assertEquals( 'mikey', $users_display_name_fetched[0] );
	}

	/**
	 * Test order by user_url in format_args().
	 *
	 * We should not use a text/string field to sort
	 * in Elasticsearch.
	 *
	 * @return void
	 * @group user
	 */
	public function testFormatArgsOrderByUserUrl() {
		$user = new \ElasticPressLabs\Indexable\User\User();

		$user_query = new \WP_User_Query();

		$args = $user->format_args(
			[
				'orderby' => 'user_url',
			],
			$user_query
		);

		$this->assertArrayHasKey( 'user_url.raw', $args['sort'][0] );
		$this->assertArrayNotHasKey( 'user_url', $args['sort'][0] );

		$args = $user->format_args(
			[
				'orderby' => 'user_url',
			],
			$user_query
		);

		$this->assertArrayHasKey( 'user_url.raw', $args['sort'][0] );
		$this->assertArrayNotHasKey( 'user_url', $args['sort'][0] );
	}

	/**
	 * Test user query orderby paramter where we are ordering by ID
	 *
	 * @group user
	 */
	public function testUserQueryOrderbyID() {
		$this->createAndIndexUsers();

		$user_query = new \WP_User_Query(
			[
				'ep_integrate' => true,
				'orderby'      => 'ID',
			]
		);

		$this->assertTrue( $user_query->query_vars['elasticsearch_success'] );

		foreach ( $user_query->results as $key => $user ) {
			if ( ! empty( $user_query->results[ $key - 1 ] ) ) {
				$this->assertTrue( $user_query->results[ $key - 1 ]->ID < $user->ID );
			}
		}
	}

	/**
	 * Test user query orderby paramter where we are ordering by email
	 *
	 * @group user
	 */
	public function testUserQueryOrderbyEmail() {
		$this->createAndIndexUsers();

		$user_query = new \WP_User_Query(
			[
				'ep_integrate' => true,
				'orderby'      => 'email',
			]
		);

		$this->assertTrue( $user_query->query_vars['elasticsearch_success'] );

		foreach ( $user_query->results as $key => $user ) {
			if ( ! empty( $user_query->results[ $key - 1 ] ) ) {
				$this->assertTrue( strcasecmp( $user_query->results[ $key - 1 ]->user_email, $user->user_email ) < 0 );
			}
		}
	}

	/**
	 * Test user query order parameter where we are ordering by ID descending
	 *
	 * @group user
	 */
	public function testUserQueryOrderDesc() {
		$this->createAndIndexUsers();

		$user_query = new \WP_User_Query(
			[
				'ep_integrate' => true,
				'orderby'      => 'ID',
				'order'        => 'desc',
			]
		);

		$this->assertTrue( $user_query->query_vars['elasticsearch_success'] );

		foreach ( $user_query->results as $key => $user ) {
			if ( ! empty( $user_query->results[ $key - 1 ] ) ) {
				$this->assertTrue( $user_query->results[ $key - 1 ]->ID > $user->ID );
			}
		}
	}

	/**
	 * Test meta query with simple args
	 */
	public function testUserMetaQuerySimple() {
		$this->createAndIndexUsers();

		// Value does not exist so should return nothing
		$user_query = new \WP_User_Query(
			[
				'ep_integrate' => true,
				'meta_key'     => 'user_1_key',
				'meta_value'   => 'value5',
			]
		);

		$this->assertTrue( $user_query->query_vars['elasticsearch_success'] );
		$this->assertEquals( 0, $user_query->total_users );

		// This value exists
		$user_query = new \WP_User_Query(
			[
				'ep_integrate' => true,
				'meta_key'     => 'user_1_key',
				'meta_value'   => 'value1',
			]
		);

		$this->assertEquals( 1, $user_query->total_users );
		$this->assertEquals( 'value1', get_user_meta( $user_query->results[0]->ID, 'user_1_key', true ) );
	}

	/**
	 * Test meta query with simple args and meta_compare does not equal
	 */
	public function testUserMetaQuerySimpleCompare() {
		$this->createAndIndexUsers();

		$user_query = new \WP_User_Query(
			[
				'ep_integrate' => true,
				'meta_key'     => 'user_1_key',
				'meta_value'   => 'value1',
				'meta_compare' => '!=',
			]
		);

		$this->assertTrue( $user_query->query_vars['elasticsearch_success'] );
		$this->assertEquals( 4, $user_query->total_users );
	}

	/**
	 * Test meta query with no compare
	 */
	public function testUserMetaQueryNoCompare() {
		$this->createAndIndexUsers();

		$user_query = new \WP_User_Query(
			[
				'ep_integrate' => true,
				'meta_query'   => [
					[
						'key'   => 'user_1_key',
						'value' => 'value1',
					],
				],
			]
		);

		$this->assertTrue( $user_query->query_vars['elasticsearch_success'] );
		$this->assertEquals( 1, $user_query->total_users );
		$this->assertEquals( 'value1', get_user_meta( $user_query->results[0]->ID, 'user_1_key', true ) );
	}

	/**
	 * Test meta query compare equals
	 */
	public function testUserMetaQueryCompareEquals() {
		$this->createAndIndexUsers();

		$user_query = new \WP_User_Query(
			[
				'ep_integrate' => true,
				'meta_query'   => [
					[
						'key'     => 'user_2_key',
						'value'   => 'value2',
						'compare' => '=',
					],
				],
			]
		);

		$this->assertTrue( $user_query->query_vars['elasticsearch_success'] );
		$this->assertEquals( 1, $user_query->total_users );
		$this->assertEquals( 'value2', get_user_meta( $user_query->results[0]->ID, 'user_2_key', true ) );
	}

	/**
	 * Test meta query with multiple statements
	 */
	public function testUserMetaQueryMulti() {
		$this->createAndIndexUsers();

		$user_query = new \WP_User_Query(
			[
				'ep_integrate' => true,
				'meta_query'   => [
					[
						'key'   => 'user_num',
						'value' => 5,
					],
					[
						'key'   => 'user_1_key',
						'value' => 'value1',
					],
				],
			]
		);

		$this->assertTrue( $user_query->query_vars['elasticsearch_success'] );
		$this->assertEquals( 1, $user_query->total_users );
		$this->assertEquals( 'value1', get_user_meta( $user_query->results[0]->ID, 'user_1_key', true ) );
	}

	/**
	 * Test meta query with multiple statements and relation OR
	 */
	public function testUserMetaQueryMultiRelationOr() {
		$this->createAndIndexUsers();

		$user_query = new \WP_User_Query(
			[
				'ep_integrate' => true,
				'meta_query'   => [
					[
						'key'   => 'user_num',
						'value' => 5,
					],
					[
						'key'   => 'user_1_key',
						'value' => 'value1',
					],
					'relation' => 'or',
				],
			]
		);

		$this->assertTrue( $user_query->query_vars['elasticsearch_success'] );
		$this->assertEquals( 2, $user_query->total_users );
	}

	/**
	 * Test meta query with multiple statements and relation AND
	 */
	public function testUserMetaQueryMultiRelationAnd() {
		$this->createAndIndexUsers();

		$user_query = new \WP_User_Query(
			[
				'ep_integrate' => true,
				'meta_query'   => [
					[
						'key'   => 'user_num',
						'value' => 5,
					],
					[
						'key'   => 'user_1_key',
						'value' => 'value1',
					],
					'relation' => 'and',
				],
			]
		);

		$this->assertTrue( $user_query->query_vars['elasticsearch_success'] );
		$this->assertEquals( 1, $user_query->total_users );
	}

	/**
	 * Test basic user search
	 */
	public function testBasicUserSearch() {
		$this->createAndIndexUsers();

		$user_query = new \WP_User_Query(
			[
				'search' => 'joe',
			]
		);

		$this->assertTrue( $user_query->query_vars['elasticsearch_success'] );
		$this->assertEquals( 1, $user_query->total_users );
		$this->assertEquals( 'user3-editor', $user_query->results[0]->user_login );
	}

	/**
	 * Test basic user search via user login
	 */
	public function testBasicUserSearchUserLogin() {
		$this->createAndIndexUsers();

		$user_query = new \WP_User_Query(
			[
				'search' => 'joe',
			]
		);

		$this->assertTrue( $user_query->query_vars['elasticsearch_success'] );
		$this->assertEquals( 1, $user_query->total_users );
		$this->assertEquals( 'user3-editor', $user_query->results[0]->user_login );
	}

	/**
	 * Test basic user search via user url
	 */
	public function testBasicUserSearchUserUrl() {
		$this->createAndIndexUsers();

		$user_query = new \WP_User_Query(
			[
				'search'        => 'http://google.com',
				'search_fields' => [
					'user_url.raw',
				],
			]
		);

		$this->assertTrue( $user_query->query_vars['elasticsearch_success'] );
		$this->assertEquals( 1, $user_query->total_users );
		$this->assertEquals( 'user2-contributor', $user_query->results[0]->user_login );
	}

	/**
	 * Test basic user search via meta
	 */
	public function testBasicUserSearchMeta() {
		$this->createAndIndexUsers();

		$user_query = new \WP_User_Query(
			[
				'search'        => 'test field',
				'search_fields' => [
					'meta.long_key.value',
				],
			]
		);

		$this->assertTrue( $user_query->query_vars['elasticsearch_success'] );
		$this->assertEquals( 1, $user_query->total_users );
		$this->assertEquals( 'user1-author', $user_query->results[0]->user_login );
	}

	/**
	 * Tests a single field in the fields parameters for user queries.
	 */
	public function testSingleUserFieldQuery() {
		$this->createAndIndexUsers();

		// First, get the IDs of the users.
		$user_query = new \WP_User_Query(
			[
				'number' => 5,
				'fields' => 'ID',
			]
		);

		$this->assertEquals( 5, count( $user_query->results ) );

		// This returns an array of strings, while EP returns ints.
		$user_ids = array_map( 'absint', $user_query->results );

		// Run the same query against EP to verify we're only getting
		// user IDs.
		$user_query = new \WP_User_Query(
			[
				'ep_integrate' => true,
				'number'       => 5,
				'fields'       => 'ID',
			]
		);

		$ep_user_ids = array_map( 'absint', $user_query->results );

		$this->assertSame( $user_ids, $ep_user_ids );
	}

	/**
	 * Tests multiple fields in the fields parameters for user queries.
	 */
	public function testMultipleUserFieldsQuery() {
		$this->createAndIndexUsers();

		$count = 5;

		// First, get the IDs of the users.
		$user_query = new \WP_User_Query(
			[
				'number' => $count,
				'fields' => [ 'ID', 'display_name' ],
			]
		);

		$users = $user_query->results;

		$this->assertEquals( $count, count( $users ) );

		// Run the same query against EP to verify we're getting classes
		// with properties.
		$user_query = new \WP_User_Query(
			[
				'ep_integrate' => true,
				'number'       => $count,
				'fields'       => [ 'ID', 'display_name' ],
			]
		);

		$this->assertTrue( $user_query->query_vars['elasticsearch_success'] );

		$ep_users = $user_query->results;

		$this->assertEquals( 5, count( $users ) );

		for ( $i = 0; $i < 5; $i++ ) {
			$this->assertSame( absint( $users[ $i ]->ID ), absint( $ep_users[ $i ]->ID ) );
			$this->assertSame( $users[ $i ]->display_name, $ep_users[ $i ]->display_name );
		}
	}

	/**
	 * Test integration with User Queries.
	 */
	public function testIntegrateSearchQueries() {
		$this->assertTrue( $this->get_feature()->integrate_search_queries( true, null ) );
		$this->assertFalse( $this->get_feature()->integrate_search_queries( false, null ) );

		$query = new \WP_User_Query(
			[
				'ep_integrate' => false,
			]
		);

		$this->assertFalse( $this->get_feature()->integrate_search_queries( true, $query ) );

		$query = new \WP_User_Query(
			[
				'ep_integrate' => 0,
			]
		);

		$this->assertFalse( $this->get_feature()->integrate_search_queries( true, $query ) );

		$query = new \WP_User_Query(
			[
				'ep_integrate' => 'false',
			]
		);

		$this->assertFalse( $this->get_feature()->integrate_search_queries( true, $query ) );

		$query = new \WP_User_Query(
			[
				'search' => 'user',
			]
		);

		$this->assertTrue( $this->get_feature()->integrate_search_queries( false, $query ) );
	}

	/**
	 * Test users that does not belong to any blog.
	 */
	public function testUserSearchLimitedToOneBlog() {
		// This user does not belong to any blog.
		$this->ep_factory->user->create(
			[
				'user_login' => 'users-and-blogs-1',
				'role'       => '',
				'first_name' => 'No Blog',
				'last_name'  => 'User',
				'user_email' => 'no-blog@test.com',
				'user_url'   => 'http://domain.test',
			]
		);
		$this->ep_factory->user->create(
			[
				'user_login' => 'users-and-blogs-2',
				'role'       => 'contributor',
				'first_name' => 'Blog',
				'last_name'  => 'User',
				'user_email' => 'blog@test.com',
				'user_url'   => 'http://domain.test',
			]
		);

		ElasticPress\Elasticsearch::factory()->refresh_indices();

		// Here `blog_id` defaults to `get_current_blog_id()`.
		$query = new \WP_User_Query(
			[
				'search' => 'users-and-blogs',
			]
		);

		$this->assertTrue( $this->get_feature()->integrate_search_queries( false, $query ) );
		$this->assertEquals( 1, $query->total_users );
		$this->assertTrue( $query->query_vars['elasticsearch_success'] );

		// Search accross all blogs.
		$query = new \WP_User_Query(
			[
				'search'  => 'users-and-blogs',
				'blog_id' => 0,
			]
		);

		$this->assertTrue( $this->get_feature()->integrate_search_queries( false, $query ) );
		$this->assertEquals( 2, $query->total_users );
		$this->assertTrue( $query->query_vars['elasticsearch_success'] );
	}

	/**
	 * Test user query search by user login.
	 */
	public function testUserQueryUserLogin() {
		$this->createAndIndexUsers();

		$user_query = new \WP_User_Query(
			[
				'search'         => 'contributor',
				'search_columns' => [ 'user_login' ],
			]
		);

		ElasticPress\Elasticsearch::factory()->refresh_indices();

		$this->assertEquals( 1, $user_query->total_users );
		$this->assertEquals( 'user2-contributor', $user_query->results[0]->user_login );
		$this->assertTrue( $user_query->query_vars['elasticsearch_success'] );
	}

	/**
	 * Test URL searches require all terms in the matching field.
	 *
	 * @since 2.6.0
	 * @dataProvider userUrlSearchFields
	 * @param array $search_args Query arguments selecting search fields.
	 * @param array $expected    Matching fixture names.
	 * @group user
	 */
	public function test_user_query_user_url( $search_args, $expected ) {
		$user_ids = [
			'website' => $this->ep_factory->user->create( [ 'user_url' => 'https://elasticpress.io' ] ),
			'display' => $this->ep_factory->user->create(
				[
					'user_url'     => '',
					'display_name' => 'https://elasticpress.io',
				]
			),
		];

		$this->ep_factory->user->create( [ 'user_url' => 'https://example.com' ] );
		$this->ep_factory->user->create(
			[
				'user_url'     => '',
				'display_name' => 'https',
			]
		);

		ElasticPress\Elasticsearch::factory()->refresh_indices();

		$user_query = new \WP_User_Query(
			array_merge(
				[
					'ep_integrate' => true,
					'search'       => 'https://elasticpress.io',
				],
				$search_args
			)
		);

		$expected_ids = array_values( array_intersect_key( $user_ids, array_flip( $expected ) ) );

		$this->assertTrue( $user_query->query_vars['elasticsearch_success'] );
		$this->assertEqualSets( $expected_ids, wp_list_pluck( $user_query->results, 'ID' ) );
	}

	/**
	 * Search fields for test_user_query_user_url.
	 *
	 * @since 2.6.0
	 * @return array
	 */
	public static function userUrlSearchFields() {
		return [
			'website'        => [ [ 'search_columns' => [ 'user_url' ] ], [ 'website' ] ],
			'default fields' => [ [], [ 'website', 'display' ] ],
			'mixed fields'   => [ [ 'search_columns' => [ 'user_url', 'display_name' ] ], [ 'website', 'display' ] ],
			'search fields'  => [ [ 'search_fields' => [ 'user_url^2' ] ], [ 'website' ] ],
		];
	}

	/**
	 * Test URL, domain, and plain-text searches on the user URL.
	 *
	 * Bare domains already matched correctly before the URL handling: the analyzer splits them into
	 * a single phrase. They stay here to guard that behavior.
	 *
	 * @since 2.6.0
	 * @dataProvider userUrlSearches
	 * @param string $search   Search text.
	 * @param array  $expected Matching fixture names.
	 * @group user
	 */
	public function test_user_query_user_url_searches( $search, $expected ) {
		$user_ids = [
			'elasticpress.io'  => $this->ep_factory->user->create( [ 'user_url' => 'https://elasticpress.io' ] ),
			'elasticpress.com' => $this->ep_factory->user->create( [ 'user_url' => 'https://elasticpress.com/docs' ] ),
			'example.com'      => $this->ep_factory->user->create( [ 'user_url' => 'https://www.example.com' ] ),
			'example.org'      => $this->ep_factory->user->create( [ 'user_url' => 'https://example.org/docs' ] ),
		];

		$this->ep_factory->user->create( [ 'user_url' => '' ] );

		ElasticPress\Elasticsearch::factory()->refresh_indices();

		$user_query = new \WP_User_Query(
			[
				'ep_integrate'   => true,
				'search'         => $search,
				'search_columns' => [ 'user_url' ],
			]
		);

		$expected_ids = array_values( array_intersect_key( $user_ids, array_flip( $expected ) ) );

		$this->assertTrue( $user_query->query_vars['elasticsearch_success'] );
		$this->assertEqualSets( $expected_ids, wp_list_pluck( $user_query->results, 'ID' ) );
	}

	/**
	 * Searches for test_user_query_user_url_searches.
	 *
	 * @since 2.6.0
	 * @return array
	 */
	public static function userUrlSearches() {
		return [
			'full URL'          => [ 'https://elasticpress.io', [ 'elasticpress.io' ] ],
			'uppercase URL'     => [ 'HTTPS://ELASTICPRESS.IO', [ 'elasticpress.io' ] ],
			'URL stars, spaces' => [ ' *https://elasticpress.io* ', [ 'elasticpress.io' ] ],
			'domain and path'   => [ 'example.org/docs', [ 'example.org' ] ],
			'bare domain'       => [ 'example.com', [ 'example.com' ] ],
			'www domain'        => [ 'www.example.com', [ 'example.com' ] ],
			'other TLD'         => [ 'elasticpress.com', [ 'elasticpress.com' ] ],
			'single word'       => [ 'elasticpress', [ 'elasticpress.io', 'elasticpress.com' ] ],
			'starred word'      => [ '*elasticpress*', [ 'elasticpress.io', 'elasticpress.com' ] ],
			'plain words (or)'  => [ 'elasticpress unmatched', [ 'elasticpress.io', 'elasticpress.com' ] ],
		];
	}

	/**
	 * Test which searches are treated as URLs.
	 *
	 * @since 2.6.0
	 * @dataProvider urlSearchDetection
	 * @param string $search   Search text.
	 * @param bool   $is_url   Whether all terms should be required.
	 * @group user
	 */
	public function test_require_all_url_search_terms( $search, $is_url ) {
		$query = [
			'bool' => [
				'should' => [
					[
						'multi_match' => [
							'query' => $search,
							'type'  => 'phrase',
						],
					],
					[
						'multi_match' => [
							'query'    => $search,
							'operator' => 'or',
						],
					],
					[ 'multi_match' => [ 'query' => $search ] ],
					[ 'match_all' => new \stdClass() ],
				],
			],
		];

		$expected = $query;
		if ( $is_url ) {
			$expected['bool']['should'][2]['multi_match']['operator'] = 'and';
		}

		$user = ElasticPress\Indexables::factory()->get( 'user' );

		$this->assertEquals( $expected, $user->require_all_url_search_terms( $query, [], $search ) );
	}

	/**
	 * Searches for test_require_all_url_search_terms.
	 *
	 * @since 2.6.0
	 * @return array
	 */
	public static function urlSearchDetection() {
		return [
			'https URL'      => [ 'https://elasticpress.io/path?x=1', true ],
			'http host only' => [ 'http://localhost', true ],
			'bare domain'    => [ 'example.com', true ],
			'domain + path'  => [ 'www.example.co.uk/about', true ],
			'domain + port'  => [ 'example.com:8080', true ],
			'starred domain' => [ '*example.com*', true ],
			'single word'    => [ 'elasticpress', false ],
			'two words'      => [ 'example com', false ],
			'version number' => [ 'v1.2', false ],
			'email'          => [ 'user@example.com', false ],
			'other scheme'   => [ 'ftp://example', false ],
		];
	}

	/**
	 * Test a callback at the default priority can undo the URL handling.
	 *
	 * @since 2.6.0
	 * @group user
	 */
	public function test_user_query_user_url_filter_override() {
		$user_ids = [
			$this->ep_factory->user->create( [ 'user_url' => 'https://elasticpress.io' ] ),
			$this->ep_factory->user->create( [ 'user_url' => 'https://example.com' ] ),
		];

		ElasticPress\Elasticsearch::factory()->refresh_indices();

		$filter = static function ( $query ) {
			$query['bool']['should'][2]['multi_match']['operator'] = 'or';
			return $query;
		};

		add_filter( 'ep_user_formatted_args_query', $filter );

		$user_query = new \WP_User_Query(
			[
				'ep_integrate'   => true,
				'search'         => 'https://elasticpress.io',
				'search_columns' => [ 'user_url' ],
			]
		);

		remove_filter( 'ep_user_formatted_args_query', $filter );

		$this->assertTrue( $user_query->query_vars['elasticsearch_success'] );
		$this->assertEqualSets( $user_ids, wp_list_pluck( $user_query->results, 'ID' ) );
	}

	/**
	 * Test user query search by user nicename.
	 */
	public function testUserQueryUserNiceName() {
		$this->createAndIndexUsers();

		$user_query = new \WP_User_Query(
			[
				'search'         => 'mike',
				'search_columns' => [ 'user_nicename' ],
			]
		);

		ElasticPress\Elasticsearch::factory()->refresh_indices();

		$this->assertEquals( 1, $user_query->total_users );
		$this->assertEquals( 'test_admin', $user_query->results[0]->user_login );
		$this->assertTrue( $user_query->query_vars['elasticsearch_success'] );
	}

	/**
	 * Test user query default orderby set to asc.
	 */
	public function testUserQueryDefaultOrderBy() {
		$this->createAndIndexUsers();

		$expected_user_order = [
			'admin',
			'test_admin',
			'user1-author',
			'user2-contributor',
			'user3-editor',
		];

		ElasticPress\Elasticsearch::factory()->refresh_indices();

		$user_query = new \WP_User_Query(
			[
				'ep_integrate' => true,
				'orderby'      => '',
			]
		);

		$user_order = array();
		foreach ( $user_query->results as $user ) {
			$user_order[] = $user->user_login;
		}

		$this->assertTrue( $user_query->query_vars['elasticsearch_success'] );
		$this->assertEquals( $expected_user_order, $user_order );
	}

	/**
	 * Test default order set to the score when orderby is set to empty
	 */
	public function testUserQueryDefaultOrder() {
		$this->createAndIndexUsers();

		ElasticPress\Elasticsearch::factory()->refresh_indices();

		add_action(
			'pre_http_request',
			function ( $preempt, $parsed_args ) {
				$body = json_decode( $parsed_args['body'], true );

				$this->assertNotEmpty( $body['sort'][0]['_score'] );

				return $preempt;
			},
			10,
			2
		);

		$user_query = new \WP_User_Query(
			[
				'orderby' => '',
				'search'  => 'user',
			]
		);

		$this->assertTrue( $user_query->query_vars['elasticsearch_success'] );
	}

	/**
	 * Test protected meta does not index.
	 */
	public function testProtectedMetaNotIndex() {

		$user_id = $this->factory->user->create(
			[
				'meta_input' => array(
					'_phone_number' => '1234567890',
				),
			]
		);

		$user = new \ElasticPressLabs\Indexable\User\User();

		$user_args = $user->prepare_document( $user_id );

		$this->assertTrue( empty( $user_args['meta']['_phone_number'] ) );
	}

	/**
	 * Test whitelisted meta does index.
	 */
	public function testProtectedWhiteListMetaIndex() {

		add_filter(
			'ep_prepare_user_meta_allowed_protected_keys',
			function ( $meta_keys ) {
				$meta_keys[] = '_phone_number';

				return $meta_keys;
			}
		);

		$user_id = $this->factory->user->create(
			[
				'meta_input' => array(
					'_phone_number' => '1234567890',
				),
			]
		);

		$user      = new \ElasticPressLabs\Indexable\User\User();
		$user_args = $user->prepare_document( $user_id );

		$this->assertEquals( $user_args['meta']['_phone_number'][0]['value'], '1234567890' );
	}

	/**
	 * Test query_db() function.
	 */
	public function testQueryDb() {

		$this->createAndIndexUsers();
		$user_1 = $this->factory->user->create();
		$user_2 = $this->factory->user->create();

		ElasticPress\Elasticsearch::factory()->refresh_indices();

		$user = new \ElasticPressLabs\Indexable\User\User();

		// Test the first loop of the indexing.
		$results = $user->query_db(
			[
				'per_page' => 1,
			]
		);

		$this->assertCount( 1, $results['objects'] );
		$this->assertEquals( 7, $results['total_objects'] );
		$this->assertEquals( $user_2, $results['objects'][0]->ID );

		// Test the second loop of the indexing.
		$results = $user->query_db(
			[
				'per_page' => 1,
				'offset'   => 1,
			]
		);

		$this->assertCount( 1, $results['objects'] );
		$this->assertEquals( 7, $results['total_objects'] );
		$this->assertEquals( $user_1, $results['objects'][0]->ID );
	}

	/**
	 * Test if the mapping applies the ep_stop filter correctly
	 *
	 * @since 2.1.1
	 * @group user
	 */
	public function test_mapping_ep_stop_filter() {
		$indexable      = ElasticPress\Indexables::factory()->get( 'user' );
		$index_name     = $indexable->get_index_name();
		$settings       = ElasticPress\Elasticsearch::factory()->get_index_settings( $index_name );
		$index_settings = $settings[ $index_name ]['settings'];

		$this->assertContains( 'ep_stop', $index_settings['index.analysis.analyzer.default.filter'] );
		$this->assertSame( '_english_', $index_settings['index.analysis.filter.ep_stop.stopwords'] );

		$change_lang = function ( $lang, $context ) {
			return 'filter_ep_stop' === $context ? '_arabic_' : $lang;
		};
		add_filter( 'ep_analyzer_language', $change_lang, 11, 2 );

		ElasticPress\Elasticsearch::factory()->delete_all_indices();
		$indexable->put_mapping();

		$settings       = ElasticPress\Elasticsearch::factory()->get_index_settings( $index_name );
		$index_settings = $settings[ $index_name ]['settings'];
		$this->assertSame( '_arabic_', $index_settings['index.analysis.filter.ep_stop.stopwords'] );
	}

	/**
	 * Test query_db() function.
	 *
	 * @since 2.5.0
	 * @group user
	 */
	public function test_query_db() {
		$this->ep_factory->user->create_many( 10 );

		$indexable = ElasticPress\Indexables::factory()->get( 'user' );

		$results = $indexable->query_db( [] );

		// 12 because 2 are created by the setup
		$this->assertEquals( 12, $results['total_objects'] );
		$this->assertCount( 12, $results['objects'] );

		$results = $indexable->query_db( [ 'per_page' => 5 ] );
		$this->assertCount( 5, $results['objects'] );
		$this->assertEquals( 12, $results['total_objects'] );

		// // get test_admin user.
		$test_admin = get_user_by( 'login', 'test_admin' );

		$results = $indexable->query_db( [ 'include' => $test_admin->ID ] );
		$this->assertCount( 1, $results['objects'] );
		$this->assertEquals( 1, $results['total_objects'] );

		$results = $indexable->query_db( [ 'exclude' => $test_admin->ID ] );
		$this->assertCount( 11, $results['objects'] );
		$this->assertEquals( 11, $results['total_objects'] );
	}

	/**
	 * Test query_db() function lower and upper limit.
	 *
	 * @since 2.5.0
	 * @group user
	 */
	public function test_query_db_with_limit() {
		$user_1_id = $this->ep_factory->user->create();

		$this->ep_factory->user->create_many( 5 );

		$user_2_id = $this->ep_factory->user->create();
		$indexable = ElasticPress\Indexables::factory()->get( 'user' );

		$results = $indexable->query_db(
			[
				'ep_indexing_lower_limit_object_id' => $user_2_id,
			]
		);

		$this->assertCount( 1, $results['objects'] );
		$this->assertEquals( $user_2_id, $results['objects'][0]->ID );
		$this->assertEquals( 1, $results['total_objects'] );

		$results = $indexable->query_db(
			[
				'ep_indexing_upper_limit_object_id' => $user_1_id,
			]
		);

		$this->assertCount( 3, $results['objects'] );
		$this->assertEquals( 3, $results['total_objects'] );
		$this->assertEquals( $user_1_id, $results['objects'][0]->ID );
	}

	/**
	 * Test query_db() function pagination.
	 *
	 * @since 2.5.0
	 * @group user
	 */
	public function test_query_db_pagination() {

		$user_1_id = get_user_by( 'login', 'admin' )->ID;
		$user_2_id = get_user_by( 'login', 'test_admin' )->ID;
		$user_3_id = $this->ep_factory->user->create();

		$indexable = ElasticPress\Indexables::factory()->get( 'user' );

		$results = $indexable->query_db( [ 'per_page' => 1 ] );
		$this->assertCount( 1, $results['objects'] );
		$this->assertEquals( 3, $results['total_objects'] );
		$this->assertEquals( $user_3_id, $results['objects'][0]->ID );

		// second loop
		$results = $indexable->query_db(
			[
				'per_page'                             => 1,
				'ep_indexing_last_processed_object_id' => $user_3_id,
			]
		);

		$this->assertCount( 1, $results['objects'] );
		$this->assertEquals( 3, $results['total_objects'] );
		$this->assertEquals( $user_2_id, $results['objects'][0]->ID );

		// third loop
		$results = $indexable->query_db(
			[
				'per_page'                             => 1,
				'ep_indexing_last_processed_object_id' => $user_2_id,
			]
		);

		$this->assertCount( 1, $results['objects'] );
		$this->assertEquals( 3, $results['total_objects'] );
		$this->assertEquals( $user_1_id, $results['objects'][0]->ID );
	}

	/**
	 * Test ep_user_pre_query_db_results filter to short-circuit the DB query
	 *
	 * @since 2.5.0
	 * @group user
	 */
	public function test_ep_user_pre_query_db_results_filter() {
		$users = $this->createAndIndexUsers();

		$expected_results = [
			'objects'       => [
				(object) [ 'ID' => $users[0] ],
				(object) [ 'ID' => $users[1] ],
			],
			'total_objects' => 2,
		];

		// Add filter to short-circuit the query
		add_filter(
			'ep_user_pre_query_db_results',
			function () use ( $expected_results ) {
				return $expected_results;
			}
		);

		$user    = new \ElasticPressLabs\Indexable\User\User();
		$results = $user->query_db( [] );

		$this->assertEquals( $expected_results['objects'], $results['objects'] );
		$this->assertEquals( $expected_results['total_objects'], $results['total_objects'] );
		$this->assertEquals( $expected_results['objects'][0]->ID, $results['objects'][0]->ID );
		$this->assertEquals( $expected_results['objects'][1]->ID, $results['objects'][1]->ID );
	}

	/**
	 * Test ep_user_query_db_sql filter to modify the SQL query
	 *
	 * @since 2.5.0
	 * @group user
	 */
	public function test_ep_user_query_db_sql_filter() {
		global $wpdb;

		$user_id = $this->ep_factory->user->create();

		add_filter(
			'ep_user_query_db_sql',
			function () use ( $wpdb, $user_id ) {
				return $wpdb->prepare(
					"SELECT SQL_CALC_FOUND_ROWS ID FROM {$wpdb->users} WHERE ID = %d",
					$user_id
				);
			},
			10,
			2
		);

		add_filter(
			'ep_user_query_db_count_objects_sql',
			function () use ( $wpdb, $user_id ) {
				return $wpdb->prepare(
					"SELECT COUNT(ID) FROM {$wpdb->users} WHERE ID = %d",
					$user_id
				);
			},
			10,
			2
		);

		$user    = new \ElasticPressLabs\Indexable\User\User();
		$results = $user->query_db( [] );

		$this->assertCount( 1, $results['objects'] );
		$this->assertEquals( $user_id, $results['objects'][0]->ID );
		$this->assertEquals( 1, $results['total_objects'] );
	}

	/**
	 * Test that users returned by the ep_wp_query_search_cached_users filter are used without querying Elasticsearch.
	 *
	 * @since 2.6.0
	 * @group user
	 */
	public function test_user_query_with_cached_users() {
		$this->createAndIndexUsers();

		$cached_users = [ 1 ];

		add_filter(
			'ep_wp_query_search_cached_users',
			function () use ( $cached_users ) {
				return $cached_users;
			}
		);

		$user_query = new \WP_User_Query(
			[
				'ep_integrate' => true,
				'fields'       => 'ID',
			]
		);

		$this->assertArrayNotHasKey( 'elasticsearch_success', $user_query->query_vars );
		$this->assertSame( $cached_users, $user_query->results );
	}

	/**
	 * Test queries with arguments not supported in Elasticsearch go to the database
	 *
	 * @since 2.6.0
	 * @group user
	 * @dataProvider unsupported_query_args_provider
	 * @param array $args Query arguments.
	 */
	public function test_unsupported_query_args_use_the_database( array $args ) {
		$this->createAndIndexUsers();

		$subscriber_id = $this->ep_factory->user->create(
			[
				'user_login' => 'quietsubscriber',
				'role'       => 'subscriber',
			]
		);
		$author_id     = $this->ep_factory->user->create(
			[
				'user_login' => 'quietauthor',
				'role'       => 'author',
			]
		);
		self::factory()->post->create(
			[
				'post_author' => $author_id,
				'post_status' => 'publish',
			]
		);

		ElasticPress\Elasticsearch::factory()->refresh_indices();

		$user_query = new \WP_User_Query(
			array_merge(
				[
					'ep_integrate' => true,
					'include'      => [ $subscriber_id, $author_id ],
					'fields'       => 'ID',
				],
				$args
			)
		);

		$this->assertArrayNotHasKey( 'elasticsearch_success', $user_query->query_vars );
		$this->assertEquals( [ $author_id ], array_map( 'intval', $user_query->results ) );

		// Without the argument, Elasticsearch answers and finds both.
		$user_query = new \WP_User_Query(
			[
				'ep_integrate' => true,
				'include'      => [ $subscriber_id, $author_id ],
				'fields'       => 'ID',
			]
		);

		$this->assertTrue( $user_query->query_vars['elasticsearch_success'] );
		$this->assertEqualsCanonicalizing( [ $subscriber_id, $author_id ], array_map( 'intval', $user_query->results ) );
	}

	/**
	 * Data provider for test_unsupported_query_args_use_the_database
	 *
	 * @return array
	 */
	public function unsupported_query_args_provider(): array {
		return [
			'has_published_posts' => [ [ 'has_published_posts' => true ] ],
			'capability'          => [ [ 'capability' => 'edit_posts' ] ],
			'capability__in'      => [ [ 'capability__in' => [ 'edit_posts' ] ] ],
		];
	}

	/**
	 * Test the list of unsupported arguments can be changed
	 *
	 * @since 2.6.0
	 * @group user
	 */
	public function test_unsupported_query_args_filter() {
		$indexable = ElasticPress\Indexables::factory()->get( 'user' );
		$query     = new \WP_User_Query();

		$query->query_vars = [
			'ep_integrate'        => true,
			'who'                 => 'authors',
			'has_published_posts' => true,
			'capability'          => '',
			'capability__not_in'  => [ 'upload_files' ],
		];

		$this->assertSame( [ 'who', 'has_published_posts', 'capability__not_in' ], $indexable->get_unsupported_query_args( $query ) );
		$this->assertFalse( $indexable->elasticpress_enabled( $query ) );

		add_filter( 'ep_user_unsupported_query_args', '__return_empty_array' );

		$this->assertSame( [], $indexable->get_unsupported_query_args( $query ) );
		$this->assertTrue( $indexable->elasticpress_enabled( $query ) );
	}

	/**
	 * Test a deleted user leaves the index when there is no current user (WP-CLI, cron)
	 *
	 * @since 2.6.0
	 * @group user
	 */
	public function test_user_deleted_without_current_user_leaves_the_index() {
		$user_id = $this->ep_factory->user->create( [ 'user_login' => 'tobedeleted' ] );

		ElasticPress\Elasticsearch::factory()->refresh_indices();

		$indexable = ElasticPress\Indexables::factory()->get( 'user' );

		$this->assertNotEmpty( $indexable->get( $user_id ) );

		// Call the hooked method: Co-Authors Plus, loaded in tests, fails on `delete_user` for this user.
		wp_set_current_user( 0 );
		$indexable->sync_manager->action_delete_user( $user_id );

		ElasticPress\Elasticsearch::factory()->refresh_indices();

		$this->assertEmpty( $indexable->get( $user_id ) );
	}

	/**
	 * Test a search with the `ID` column is answered by Elasticsearch
	 *
	 * @since 2.6.0
	 * @group user
	 */
	public function test_user_query_search_with_id_column() {
		list( $user_1, $user_2 ) = $this->createAndIndexUsers();

		// A number: the user with that ID, next to whatever the text columns match (the logins have numbers).
		$user_query = new \WP_User_Query(
			[
				'search'         => (string) $user_2,
				'search_columns' => [ 'ID', 'user_login', 'user_nicename', 'display_name' ],
				'fields'         => 'ID',
			]
		);

		$this->assertTrue( $user_query->query_vars['elasticsearch_success'] );
		$this->assertContains( $user_2, array_map( 'intval', $user_query->results ) );

		// A number no text column has: only the user with that ID.
		$user_query = new \WP_User_Query(
			[
				'search'         => (string) $user_2,
				'search_columns' => [ 'ID', 'user_url' ],
				'fields'         => 'ID',
			]
		);

		$this->assertTrue( $user_query->query_vars['elasticsearch_success'] );
		$this->assertEquals( [ $user_2 ], array_map( 'intval', $user_query->results ) );

		// A word: the text columns still match.
		$user_query = new \WP_User_Query(
			[
				'search'         => 'contributor',
				'search_columns' => [ 'ID', 'user_login' ],
				'fields'         => 'ID',
			]
		);

		$this->assertTrue( $user_query->query_vars['elasticsearch_success'] );
		$this->assertEquals( [ $user_2 ], array_map( 'intval', $user_query->results ) );

		// Only the ID column.
		$user_query = new \WP_User_Query(
			[
				'search'         => (string) $user_1,
				'search_columns' => [ 'ID' ],
				'fields'         => 'ID',
			]
		);

		$this->assertTrue( $user_query->query_vars['elasticsearch_success'] );
		$this->assertEquals( [ $user_1 ], array_map( 'intval', $user_query->results ) );

		$user_query = new \WP_User_Query(
			[
				'search'         => 'contributor',
				'search_columns' => [ 'ID' ],
				'fields'         => 'ID',
			]
		);

		$this->assertTrue( $user_query->query_vars['elasticsearch_success'] );
		$this->assertSame( [], $user_query->results );
	}

	/**
	 * Test the `deleted` field of the document comes from the user's `deleted` field
	 *
	 * @since 2.6.0
	 * @group user
	 */
	public function test_prepare_document_deleted_field() {
		$user_id = self::factory()->user->create();
		$user    = get_user_by( 'id', $user_id );

		$user->data->spam    = '0';
		$user->data->deleted = '1';
		wp_cache_set( $user_id, $user->data, 'users' );

		$document = ElasticPress\Indexables::factory()->get( 'user' )->prepare_document( $user_id );

		$this->assertEquals( 0, $document['spam'] );
		$this->assertEquals( 1, $document['deleted'] );
	}

	/**
	 * Test the REST users search of a visitor only finds users with published posts
	 *
	 * The route searches in the `ID` column for visitors, and asks for `has_published_posts`.
	 * Elasticsearch does not support that argument, so the database has to answer.
	 *
	 * @since 2.6.0
	 * @group user
	 */
	public function test_rest_users_search_as_visitor_only_finds_authors() {
		$this->createAndIndexUsers();

		$subscriber_id = $this->ep_factory->user->create(
			[
				'user_login'   => 'restquiet-subscriber',
				'display_name' => 'restquiet',
				'role'         => 'subscriber',
			]
		);
		$author_id     = $this->ep_factory->user->create(
			[
				'user_login'   => 'restquiet-author',
				'display_name' => 'restquiet',
				'role'         => 'author',
			]
		);
		self::factory()->post->create(
			[
				'post_author' => $author_id,
				'post_status' => 'publish',
			]
		);

		ElasticPress\Elasticsearch::factory()->refresh_indices();

		wp_set_current_user( 0 );

		foreach ( [ 'restquiet', (string) $subscriber_id ] as $search ) {
			$request = new \WP_REST_Request( 'GET', '/wp/v2/users' );
			$request->set_param( 'search', $search );

			$response = rest_get_server()->dispatch( $request );
			$ids      = wp_list_pluck( $response->get_data(), 'id' );

			$this->assertSame( 200, $response->get_status() );
			$this->assertNotContains( $subscriber_id, $ids, "Search: $search" );
		}

		$request = new \WP_REST_Request( 'GET', '/wp/v2/users' );
		$request->set_param( 'search', 'restquiet' );

		$this->assertSame( [ $author_id ], wp_list_pluck( rest_get_server()->dispatch( $request )->get_data(), 'id' ) );
	}
}
