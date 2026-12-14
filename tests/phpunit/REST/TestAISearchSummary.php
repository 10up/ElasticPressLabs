<?php
/**
 * Test the AI Search Summary REST controller
 *
 * @since 2.6.0
 * @package ElasticPressLabs
 */

namespace ElasticPressLabsTest\REST;

use ElasticPressLabs\Feature\AISearchSummary as AISearchSummaryFeature;
use ElasticPressLabs\REST\AISearchSummary;

/**
 * AISearchSummary test class
 */
class TestAISearchSummary extends \ElasticPressLabsTest\BaseTestCase {
	/**
	 * Search vectors the feature received.
	 *
	 * @var mixed
	 */
	protected $search_vectors = false;

	/**
	 * Setup each test.
	 */
	public function set_up() {
		parent::set_up();

		global $wp_rest_server;

		$wp_rest_server = new \WP_REST_Server();
		add_action( 'rest_api_init', [ new AISearchSummary( new AISearchSummaryFeature() ), 'register_routes' ] );
		do_action( 'rest_api_init', $wp_rest_server );

		add_filter( 'ep_ai_search_summary_pre_response', [ $this, 'get_reply' ], 10, 3 );
	}

	/**
	 * Tear down each test.
	 */
	public function tear_down() {
		global $wp_rest_server;

		$wp_rest_server = null;

		remove_filter( 'ep_ai_search_summary_pre_response', [ $this, 'get_reply' ] );
		parent::tear_down();
	}

	/**
	 * The reply of the model, without calling one. Keeps the vectors the feature received.
	 *
	 * @param null|string $response       Response.
	 * @param string      $search_term    Search term.
	 * @param mixed       $search_vectors Search vectors.
	 * @return string
	 */
	public function get_reply( $response, $search_term, $search_vectors ) {
		$this->search_vectors = $search_vectors;

		return '{"response":"<p>Answer</p>"}';
	}

	/**
	 * Request a summary.
	 *
	 * @param array $params Query parameters.
	 * @return \WP_REST_Response
	 */
	protected function request( array $params ) {
		$request = new \WP_REST_Request( 'GET', '/elasticpress-labs/v1/ai-search-summary' );
		$request->set_query_params( $params );

		return rest_do_request( $request );
	}

	/**
	 * Vectors sent in the request are not used: the search generates its own.
	 *
	 * @group ai-search-summary
	 */
	public function test_search_vectors_from_the_request_are_ignored() {
		foreach ( [ 'abc', [ '0.5', '-1', 2 ] ] as $search_vectors ) {
			$this->search_vectors = false;

			$response = $this->request(
				[
					'search_query'   => 'test',
					'search_vectors' => $search_vectors,
				]
			);

			$this->assertSame( 200, $response->get_status() );
			$this->assertNull( $this->search_vectors );
		}
	}

	/**
	 * Search terms longer than what WordPress searches for are refused.
	 *
	 * @group ai-search-summary
	 */
	public function test_search_query_has_a_maximum_length() {
		$response = $this->request( [ 'search_query' => str_repeat( 'a', 1601 ) ] );

		$this->assertSame( 400, $response->get_status() );
		$this->assertFalse( $this->search_vectors );

		$response = $this->request( [ 'search_query' => str_repeat( 'a', 1600 ) ] );

		$this->assertSame( 200, $response->get_status() );
	}

	/**
	 * The maximum length of the search term can be changed.
	 *
	 * @group ai-search-summary
	 */
	public function test_search_query_maximum_length_filter() {
		global $wp_rest_server;

		$shorter = function ( $length ) {
			$this->assertSame( 1600, $length );
			return 10;
		};
		add_filter( 'ep_ai_search_summary_max_search_term_length', $shorter );

		// The limit is read when the route is registered.
		$wp_rest_server = new \WP_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );

		$too_long = $this->request( [ 'search_query' => str_repeat( 'a', 11 ) ] );
		$accepted = $this->request( [ 'search_query' => str_repeat( 'a', 10 ) ] );

		remove_filter( 'ep_ai_search_summary_max_search_term_length', $shorter );

		$this->assertSame( 400, $too_long->get_status() );
		$this->assertSame( 200, $accepted->get_status() );
	}
}
