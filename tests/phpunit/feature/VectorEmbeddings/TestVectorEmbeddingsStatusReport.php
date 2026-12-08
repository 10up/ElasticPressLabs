<?php
/**
 * Test the Vector Embeddings status report
 *
 * @since 2.6.0
 * @package ElasticPressLabs
 */

namespace ElasticPressLabsTest;

use ElasticPressLabs\Feature\VectorEmbeddings\StatusReport;

/**
 * Vector Embeddings status report test class
 */
class TestVectorEmbeddingsStatusReport extends \WP_UnitTestCase {

	/**
	 * Call a protected method of the report.
	 *
	 * @param string $method Method name.
	 * @param array  $args   Method arguments.
	 * @return mixed
	 */
	protected function call_report_method( string $method, array $args ) {
		$report = new StatusReport();
		$method = new \ReflectionMethod( $report, $method );
		$method->setAccessible( true );

		return $method->invokeArgs( $report, $args );
	}

	/**
	 * Both fields can contain post links, so they ask ElasticPress to render their values as HTML.
	 *
	 * @group vector-embeddings
	 */
	public function test_fields_allow_html() {
		$groups = ( new StatusReport() )->get_groups();

		$this->assertCount( 2, $groups[0]['fields'] );

		foreach ( $groups[0]['fields'] as $field ) {
			$this->assertTrue( $field['allow_html'] );
		}
	}

	/**
	 * Posts the current user can edit are listed as escaped links to their edit screen.
	 *
	 * @group vector-embeddings
	 */
	public function test_post_link_for_an_editable_post() {
		wp_set_current_user( $this->factory->user->create( [ 'role' => 'administrator' ] ) );
		$post_id = $this->factory->post->create();

		$this->assertSame(
			'<a href="' . esc_url( get_edit_post_link( $post_id ) ) . '">' . $post_id . '</a>',
			$this->call_report_method( 'get_post_link', [ $post_id ] )
		);
	}

	/**
	 * Posts without an edit link (deleted, or not editable by the current user) are listed by ID only.
	 *
	 * @group vector-embeddings
	 */
	public function test_post_link_without_an_edit_link() {
		$post_id = $this->factory->post->create();

		wp_set_current_user( $this->factory->user->create( [ 'role' => 'subscriber' ] ) );
		$this->assertSame( (string) $post_id, $this->call_report_method( 'get_post_link', [ $post_id ] ) );

		wp_set_current_user( $this->factory->user->create( [ 'role' => 'administrator' ] ) );
		wp_delete_post( $post_id, true );
		$this->assertSame( (string) $post_id, $this->call_report_method( 'get_post_link', [ $post_id ] ) );
	}

	/**
	 * Post IDs that are not numbers are cast to integers.
	 *
	 * @group vector-embeddings
	 */
	public function test_post_link_casts_the_id() {
		$this->assertSame( '0', $this->call_report_method( 'get_post_link', [ '<b>1</b>' ] ) );
	}

	/**
	 * The count comes first, followed by the list, which ends with "and more" when not every post is listed.
	 *
	 * @group vector-embeddings
	 */
	public function test_format_count_and_list() {
		$post_ids = $this->factory->post->create_many( 2 );

		$this->assertSame( '0', $this->call_report_method( 'format_count_and_list', [ 0, [] ] ) );
		$this->assertSame(
			"2 ({$post_ids[0]} and {$post_ids[1]})",
			$this->call_report_method( 'format_count_and_list', [ 2, $post_ids ] )
		);
		$this->assertSame(
			"15 ({$post_ids[0]}, {$post_ids[1]}, and more)",
			$this->call_report_method( 'format_count_and_list', [ 15, $post_ids ] )
		);
	}
}
