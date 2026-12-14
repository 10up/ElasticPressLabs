<?php
/**
 * Test synonym feature
 *
 * @package ElasticPressLabs
 */

namespace ElasticPressLabsTest;

use ElasticPressLabs;

/**
 * Meta Key Pattern test class
 */
class TestMetaKeyPattern extends \WP_UnitTestCase {

	/**
	 * Setup each test.
	 */
	public function set_up() {
		parent::set_up();

		$instance = new ElasticPressLabs\Feature\MetaKeyPattern();
		\ElasticPress\Features::factory()->register_feature( $instance );
	}

	/**
	 * Get Meta Key Pattern feature
	 *
	 * @return MetaKeyPattern
	 */
	protected function get_feature() {
		return \ElasticPress\Features::factory()->get_registered_feature( 'meta_key_pattern' );
	}

	/**
	 * Get protected function as public
	 *
	 * @param string $function_name Function name
	 * @param string $class_name    Class name
	 * @return ReflectionClass
	 */
	protected function get_private_function( $function_name, $class_name = 'ElasticPressLabs\Feature\MetaKeyPattern' ) {
		$reflector = new \ReflectionClass( $class_name );
		$function  = $reflector->getMethod( $function_name );
		$function->setAccessible( true );

		return $function;
	}

	/**
	 * Test construct
	 *
	 * @group MetaKeyPattern
	 */
	public function testConstruct() {
		$instance = $this->get_feature();
		$instance->set_i18n_strings();

		$this->assertEquals( 'meta_key_pattern', $instance->slug );
		$this->assertEquals( 'Meta Key Pattern', $instance->title );
	}

	/**
	 * Test the `output_feature_box_summary` method.
	 *
	 * @group MetaKeyPattern
	 */
	public function testBoxSummary() {
		ob_start();
		$this->get_feature()->output_feature_box_summary();
		$output = ob_get_clean();

		$this->assertStringContainsString( 'Include or exclude meta key patterns.', $output );
	}

	/**
	 * Test the `is_match` method.
	 *
	 * @group MetaKeyPattern
	 */
	public function testIsMatch() {
		$feature  = $this->get_feature();
		$function = $this->get_private_function( 'is_match' );

		$this->assertTrue( $function->invokeArgs( $feature, array( 'meta_key_lorem', '/^meta_/' ) ) );
		$this->assertFalse( $function->invokeArgs( $feature, array( 'meta_key_lorem', '/^_meta_/' ) ) );
		$this->assertFalse( $function->invokeArgs( $feature, array( 'meta_key_lorem', '' ) ) );
		$this->assertFalse( $function->invokeArgs( $feature, array( 'meta_key_lorem', '//' ) ) );
	}

	/**
	 * Test the `has_delimiters` method.
	 *
	 * @group MetaKeyPattern
	 */
	public function testHasDelimiters() {
		$feature  = $this->get_feature();
		$function = $this->get_private_function( 'has_delimiters' );

		$this->assertTrue( $function->invokeArgs( $feature, array( '/^meta_/' ) ) );
		$this->assertFalse( $function->invokeArgs( $feature, array( '^meta_' ) ) );
		$this->assertFalse( $function->invokeArgs( $feature, array( '' ) ) );
		$this->assertFalse( $function->invokeArgs( $feature, array( 'm' ) ) );
	}

	/**
	 * Test the `remove_delimiters` method.
	 *
	 * @group MetaKeyPattern
	 */
	public function testRemoveDelimiters() {
		$feature  = $this->get_feature();
		$function = $this->get_private_function( 'remove_delimiters' );

		$this->assertSame( '^meta_', $function->invokeArgs( $feature, array( '/^meta_/' ) ) );
		$this->assertEmpty( $function->invokeArgs( $feature, array( '//' ) ) );
	}

	/**
	 * Test the `prepare_regex` method.
	 *
	 * @group MetaKeyPattern
	 */
	public function testPrepareRegex() {
		$feature  = $this->get_feature();
		$function = $this->get_private_function( 'prepare_regex' );

		$this->assertSame( '/_http:\/\//', $function->invokeArgs( $feature, array( '/_http:///' ) ) );
		$this->assertSame( '/^_meta/', $function->invokeArgs( $feature, array( '^_meta' ) ) );
	}

	/**
	 * Activate the feature with the given allow patterns and set up its hooks.
	 *
	 * @param string $allow_patterns Allow patterns, one per line.
	 * @return ElasticPressLabs\Feature\MetaKeyPattern
	 */
	protected function set_up_feature( string $allow_patterns ) {
		\ElasticPress\Features::factory()->update_feature(
			'meta_key_pattern',
			[
				'active'                 => true,
				'meta_key_allow_pattern' => $allow_patterns,
			]
		);

		$feature = $this->get_feature();
		$feature->setup();

		return $feature;
	}

	/**
	 * Preparing posts adds no callbacks, and each post only allows its own matching keys.
	 *
	 * @since 2.6.0
	 * @group MetaKeyPattern
	 */
	public function test_prepare_meta_allows_only_the_keys_of_each_post() {
		global $wp_filter;

		$this->set_up_feature( '^_allowed_' );

		$post_indexable = \ElasticPress\Indexables::factory()->get( 'post' );
		$callbacks      = count( $wp_filter['ep_prepare_meta_allowed_protected_keys']->callbacks, COUNT_RECURSIVE );

		foreach ( [ 'one', 'two', 'three' ] as $suffix ) {
			$post_id = $this->factory->post->create();
			update_post_meta( $post_id, "_allowed_{$suffix}", 'value' );
			update_post_meta( $post_id, '_denied', 'value' );

			$meta = $post_indexable->prepare_meta( get_post( $post_id ) );

			$this->assertArrayHasKey( "_allowed_{$suffix}", $meta );
			$this->assertArrayNotHasKey( '_denied', $meta );
		}

		$this->assertSame( $callbacks, count( $wp_filter['ep_prepare_meta_allowed_protected_keys']->callbacks, COUNT_RECURSIVE ) );
		$this->assertSame( [], apply_filters( 'ep_prepare_meta_allowed_protected_keys', [], get_post( $post_id ) ) );
	}

	/**
	 * The matching meta keys used for weighting are kept in a transient, also when there are none.
	 *
	 * @since 2.6.0
	 * @group MetaKeyPattern
	 */
	public function test_weighting_meta_keys_are_kept_in_a_transient() {
		$queries = 0;

		add_filter(
			'query',
			function ( $query ) use ( &$queries ) {
				if ( false !== strpos( $query, 'SELECT DISTINCT meta_key' ) ) {
					++$queries;
				}

				return $query;
			}
		);

		$feature = $this->set_up_feature( "^_weighted_|3\n^_none_" );
		$post_id = $this->factory->post->create();
		update_post_meta( $post_id, '_weighted_key', 'value' );

		$config = $feature->update_weighting_configuration_for_search( [ 'post' => [] ] );

		$this->assertSame(
			[
				'enabled' => 1,
				'weight'  => 3,
			],
			$config['post']['meta._weighted_key.value']
		);
		$this->assertSame( [ '_weighted_key' ], get_transient( 'custom_ep_distinct_post_meta' ) );

		$feature->update_weighting_configuration_for_search( [ 'post' => [] ] );
		$this->assertSame( 1, $queries );

		delete_post_meta( $post_id, '_weighted_key' );
		$feature = $this->set_up_feature( '^_none_' );

		$feature->update_weighting_configuration_for_search( [ 'post' => [] ] );
		$feature->update_weighting_configuration_for_search( [ 'post' => [] ] );
		$this->assertSame( [], get_transient( 'custom_ep_distinct_post_meta' ) );
		$this->assertSame( 2, $queries );
	}

	/**
	 * The transient is deleted when a post gets a new matching key and when the settings are saved.
	 *
	 * @since 2.6.0
	 * @group MetaKeyPattern
	 */
	public function test_weighting_meta_keys_transient_is_deleted() {
		$feature = $this->set_up_feature( '^_weighted_' );
		$post_id = $this->factory->post->create();

		set_transient( 'custom_ep_distinct_post_meta', [ '_weighted_known' ] );

		add_post_meta( $post_id, '_weighted_known', 'value' );
		add_post_meta( $post_id, '_other', 'value' );
		$this->assertSame( [ '_weighted_known' ], get_transient( 'custom_ep_distinct_post_meta' ) );

		add_post_meta( $post_id, '_weighted_new', 'value' );
		$this->assertFalse( get_transient( 'custom_ep_distinct_post_meta' ) );

		set_transient( 'custom_ep_distinct_post_meta', [ '_weighted_known' ] );
		$feature->after_save_settings( 'meta_key_pattern' );
		$this->assertFalse( get_transient( 'custom_ep_distinct_post_meta' ) );
	}
}
