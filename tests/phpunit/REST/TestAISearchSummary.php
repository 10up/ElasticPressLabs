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
	 * What the model replies in the test.
	 *
	 * @var string
	 */
	protected $reply = '{"response":"<p>Answer</p>"}';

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

		return $this->reply;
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

	/**
	 * Request a summary with a reply of the model.
	 *
	 * @param string $reply What the model replies.
	 * @return array `class` and `html`.
	 */
	protected function get_summary( string $reply ): array {
		$this->reply = $reply;

		return $this->request( [ 'search_query' => 'test' ] )->get_data();
	}

	/**
	 * A reply that is not the expected JSON is never sent to the browser.
	 *
	 * @dataProvider unexpected_replies
	 * @group ai-search-summary
	 * @param string $reply What the model replies.
	 */
	public function test_reply_in_another_format_is_not_displayed( string $reply ) {
		$summary = $this->get_summary( $reply );

		$this->assertSame( 'ep-ai-search-summary-unformatted-response', $summary['class'] );
		$this->assertStringNotContainsString( '<', $summary['html'] );
		$this->assertStringNotContainsString( 'onerror', $summary['html'] );
	}

	/**
	 * Replies that are not the expected JSON.
	 *
	 * @return array[]
	 */
	public function unexpected_replies(): array {
		return [
			'text with markup' => [ 'Sure! <img src=x onerror="alert(1)">' ],
			'another key'      => [ '{"answer":"<img src=x onerror=alert(1)>"}' ],
			'response as list' => [ '{"response":["<img src=x onerror=alert(1)>"]}' ],
			'a JSON string'    => [ '"<img src=x onerror=alert(1)>"' ],
		];
	}

	/**
	 * A reply wrapped in a Markdown code fence is read, and sanitized like any other.
	 *
	 * @group ai-search-summary
	 */
	public function test_reply_in_a_code_fence_is_read() {
		$summary = $this->get_summary( "```json\n{\"response\":\"<p>Fine <img src=x onerror=alert(1)></p>\"}\n```" );

		$this->assertSame( 'ep-ai-search-summary-success', $summary['class'] );
		$this->assertSame( '<p>Fine </p>', $summary['html'] );
	}

	/**
	 * Only formatting tags and links to this site are kept.
	 *
	 * @group ai-search-summary
	 */
	public function test_reply_html_is_reduced_to_formatting() {
		$response = '<div class="epio-response" onclick="alert(1)"><strong>Hi</strong>'
			. '<img src="https://attacker.example/p.gif?d=leak">'
			. '<script>alert(1)</script><style>p{}</style>'
			. '<form action="https://attacker.example"><input name="pwd"></form>'
			. '<iframe srcdoc="x"></iframe>'
			. '<a href="https://attacker.example/login">Log in</a>'
			. '<a href="//attacker.example/login">Log in again</a>'
			. '<a href="javascript:alert(1)">Click</a>'
			. '<a href="' . home_url( '/about/' ) . '">About</a>'
			. '<a href="/contact/">Contact</a></div>';

		$summary = $this->get_summary( wp_json_encode( [ 'response' => $response ] ) );

		$expected = '<div class="epio-response"><strong>Hi</strong>'
			. '<a >Log in</a><a >Log in again</a><a >Click</a>'
			. '<a href="' . home_url( '/about/' ) . '">About</a>'
			. '<a href="/contact/">Contact</a></div>';

		$this->assertSame( 'ep-ai-search-summary-success', $summary['class'] );
		$this->assertSame( $expected, $summary['html'] );
	}

	/**
	 * The filters change the tags and the links that are kept.
	 *
	 * @group ai-search-summary
	 */
	public function test_allowed_html_and_links_are_filterable() {
		$allow_images = function ( $allowed_html ) {
			$allowed_html['img'] = [ 'src' => true ];
			return $allowed_html;
		};
		$allow_docs   = function ( $allowed, $url ) {
			return $allowed || 0 === strpos( $url, 'https://docs.example.org/' );
		};

		add_filter( 'ep_ai_search_summary_allowed_html', $allow_images );
		add_filter( 'ep_ai_search_summary_is_link_allowed', $allow_docs, 10, 2 );

		$response = '<img src="https://cdn.example.org/a.png"><a href="https://docs.example.org/a">Docs</a><a href="https://attacker.example/">No</a>';
		$summary  = $this->get_summary( wp_json_encode( [ 'response' => $response ] ) );

		remove_filter( 'ep_ai_search_summary_allowed_html', $allow_images );
		remove_filter( 'ep_ai_search_summary_is_link_allowed', $allow_docs, 10 );

		$this->assertSame( '<img src="https://cdn.example.org/a.png"><a href="https://docs.example.org/a">Docs</a><a >No</a>', $summary['html'] );
	}

	/**
	 * Only posts of this site that anyone can view are listed as sources, with their own title.
	 *
	 * @group ai-search-summary
	 */
	public function test_references_are_limited_to_viewable_posts() {
		$public   = self::factory()->post->create( [ 'post_title' => 'Real <em>title</em>' ] );
		$draft    = self::factory()->post->create( [ 'post_status' => 'draft' ] );
		$password = self::factory()->post->create( [ 'post_password' => 'secret' ] );

		$reply = [
			'response'   => '<p>Answer</p>',
			'references' => [
				[
					'url'   => 'https://attacker.example/phish',
					'title' => 'Official source',
				],
				[
					'url'   => get_permalink( $public ),
					'title' => 'A title the model made up',
				],
				[
					'url'   => get_permalink( $public ),
					'title' => 'The same post again',
				],
				[
					'url'   => add_query_arg( 'p', $draft, home_url( '/' ) ),
					'title' => 'Draft',
				],
				[
					'url'   => get_permalink( $password ),
					'title' => 'Protected',
				],
				[ 'title' => 'No URL' ],
				'not an array',
			],
		];

		$summary = $this->get_summary( wp_json_encode( $reply ) );

		$expected = '<p>Answer</p><div class="ep-ai-search-summary--references"><p>Sources:</p><ul>'
			. '<li><a href="' . esc_url( get_permalink( $public ) ) . '" target="_blank" rel="noopener noreferrer">Real title</a></li>'
			. '</ul></div>';

		$this->assertSame( $expected, $summary['html'] );
	}

	/**
	 * No sources block when none of the references is kept.
	 *
	 * @group ai-search-summary
	 */
	public function test_no_references_block_without_valid_references() {
		$reply = [
			'response'   => '<p>Answer</p>',
			'references' => [
				[
					'url'   => 'https://attacker.example/phish',
					'title' => 'Official source',
				],
			],
		];

		$this->assertSame( '<p>Answer</p>', $this->get_summary( wp_json_encode( $reply ) )['html'] );

		$reply['references'] = 'none';

		$this->assertSame( '<p>Answer</p>', $this->get_summary( wp_json_encode( $reply ) )['html'] );
	}
}
