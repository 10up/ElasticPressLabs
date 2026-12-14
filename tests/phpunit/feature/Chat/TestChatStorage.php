<?php
/**
 * Test Chat storage primitives
 *
 * @since 2.6.0
 * @package ElasticPressLabs
 */

namespace ElasticPressLabsTest;

use ElasticPress\Features;
use ElasticPress\Utils;
use ElasticPressLabs\Feature\Chat\Chat;
use ElasticPressLabs\Feature\Chat\Storage;
use ElasticPressLabs\Feature\VectorEmbeddings\VectorEmbeddings;

/**
 * Chat storage test class
 */
class TestChatStorage extends \WP_UnitTestCase {
	/**
	 * Storage instance.
	 *
	 * @var Storage
	 */
	protected $storage;

	/**
	 * Setup each test.
	 */
	public function set_up() {
		parent::set_up();

		Features::factory()->register_feature( new VectorEmbeddings() );
		Features::factory()->register_feature( new Chat() );

		$this->storage = new Storage();
		$this->storage->setup();
		$this->storage->register_post_type();

		$user_id = $this->factory()->user->create( [ 'role' => 'administrator' ] );
		$user    = get_user_by( 'id', $user_id );
		$user->add_cap( Utils\get_capability( 'chat' ) );
		wp_set_current_user( $user_id );
	}

	/**
	 * Test the conversation post type is private and has no UI.
	 *
	 * @group chat
	 */
	public function test_registers_private_conversation_post_type() {
		$post_type = get_post_type_object( Storage::POST_TYPE );

		$this->assertNotNull( $post_type );
		$this->assertFalse( $post_type->public );
		$this->assertFalse( $post_type->publicly_queryable );
		$this->assertFalse( $post_type->show_ui );
		$this->assertTrue( $post_type->exclude_from_search );
		$this->assertTrue( $post_type->map_meta_cap );
		$this->assertSame( 'edit_posts', $post_type->cap->create_posts );
		$this->assertSame( 'read_private_posts', $post_type->cap->read_private_posts );
		$this->assertSame( 'edit_others_posts', $post_type->cap->edit_others_posts );
	}

	/**
	 * Test a conversation stores no feature configuration.
	 *
	 * @group chat
	 */
	public function test_create_conversation_does_not_store_configuration() {
		$conversation_id = $this->storage->create_conversation( 'Climate thread' );

		$this->assertIsInt( $conversation_id );
		$this->assertSame( Storage::POST_TYPE, get_post_type( $conversation_id ) );
		$this->assertSame( 'private', get_post_status( $conversation_id ) );
		$this->assertSame( 'Climate thread', get_post( $conversation_id )->post_title );
		$this->assertSame( [], get_post_meta( $conversation_id ) );
	}

	/**
	 * Test questions and answers are stored as comments.
	 *
	 * @group chat
	 */
	public function test_stores_turns_as_comments_with_question_status() {
		$conversation_id = $this->storage->create_conversation();
		$question_id     = $this->storage->add_question( $conversation_id, 'What is climate change?' );

		$this->assertIsInt( $question_id );
		$this->assertSame( Storage::STATUS_QUEUED, $this->storage->get_status( $question_id ) );

		$answer_id = $this->storage->add_answer(
			$conversation_id,
			'A long-term shift in temperatures.',
			[ 'citations' => [ 1 ] ],
			$question_id
		);

		$this->assertIsInt( $answer_id );
		$this->assertTrue( $this->storage->set_status( $question_id, Storage::STATUS_DONE ) );
		$this->assertSame( Storage::STATUS_DONE, $this->storage->get_status( $question_id ) );

		$question = get_comment( $question_id );
		$answer   = get_comment( $answer_id );

		$this->assertSame( Storage::COMMENT_TYPE_QUESTION, $question->comment_type );
		$this->assertSame( Storage::COMMENT_TYPE_ANSWER, $answer->comment_type );
		$this->assertSame( $question_id, (int) $answer->comment_parent );
		$this->assertSame( [ 'citations' => [ 1 ] ], get_comment_meta( $answer_id, Storage::META_PAYLOAD, true ) );

		$turns = $this->storage->get_turns( $conversation_id );

		$this->assertCount( 2, $turns );
		$this->assertSame( 'user', $turns[0]['role'] );
		$this->assertSame( 'assistant', $turns[1]['role'] );
		$this->assertSame( Storage::STATUS_DONE, $turns[0]['status'] );
		$this->assertSame( Storage::STATUS_DONE, $turns[1]['status'] );
	}

	/**
	 * Test Chat comments are omitted from default comment queries.
	 *
	 * @group chat
	 */
	public function test_chat_comments_are_excluded_from_default_queries() {
		$conversation_id = $this->storage->create_conversation();
		$this->storage->add_question( $conversation_id, 'What is climate change?' );

		$post_id = $this->factory()->post->create();
		$this->factory()->comment->create( [ 'comment_post_ID' => $post_id ] );

		$default = get_comments( [ 'status' => 'approve' ] );
		$types   = wp_list_pluck( $default, 'comment_type' );

		$this->assertNotContains( Storage::COMMENT_TYPE_QUESTION, $types );
		$this->assertNotContains( Storage::COMMENT_TYPE_ANSWER, $types );

		$explicit = get_comments(
			[
				'post_id' => $conversation_id,
				'type'    => Storage::COMMENT_TYPE_QUESTION,
				'status'  => Storage::TURN_STATUS,
			]
		);

		$this->assertCount( 1, $explicit );
	}

	/**
	 * Test empty turns and invalid conversations are rejected.
	 *
	 * @group chat
	 */
	public function test_rejects_empty_turns_and_invalid_conversations() {
		$empty = $this->storage->add_question( 1, '   ' );
		$this->assertWPError( $empty );
		$this->assertSame( 'ep_chat_empty_turn', $empty->get_error_code() );

		$post_id = $this->factory()->post->create();
		$wrong   = $this->storage->add_question( $post_id, 'What is climate change?' );
		$this->assertWPError( $wrong );
		$this->assertSame( 'ep_chat_invalid_conversation', $wrong->get_error_code() );
	}

	/**
	 * Test conversations are not an indexable post type.
	 *
	 * @group chat
	 */
	public function test_conversations_are_not_indexable() {
		$types = apply_filters( 'ep_indexable_post_types', [ Storage::POST_TYPE => Storage::POST_TYPE ] );

		$this->assertArrayNotHasKey( Storage::POST_TYPE, $types );
	}

	/**
	 * Test accepting a question creates a titled conversation and queued comment.
	 *
	 * @group chat
	 */
	public function test_accept_question_uses_question_as_title() {
		$accepted = $this->storage->accept_question( 'What share of adults use social media?' );

		$this->assertIsArray( $accepted );
		$this->assertSame(
			'What share of adults use social media?',
			get_post( $accepted['ep_chat_id'] )->post_title
		);
		$this->assertSame(
			Storage::STATUS_QUEUED,
			$this->storage->get_status( $accepted['question_id'] )
		);

		$loaded = $this->storage->get( $accepted['ep_chat_id'] );

		$this->assertSame( $accepted['ep_chat_id'], $loaded['ep_chat_id'] );
		$this->assertCount( 1, $loaded['turns'] );
		$this->assertSame( [], $loaded['turns'][0]['payload'] );
	}

	/**
	 * Test completing a question stores the answer payload and status.
	 *
	 * @group chat
	 */
	public function test_complete_question_stores_answer_payload() {
		$accepted  = $this->storage->accept_question( 'What is climate change?' );
		$answer_id = $this->storage->complete_question(
			$accepted['ep_chat_id'],
			$accepted['question_id'],
			'A long-term shift in temperatures.',
			[ 'hits' => [ [ 'id' => 1 ] ] ],
			Storage::STATUS_DONE
		);

		$this->assertIsInt( $answer_id );
		$this->assertSame(
			Storage::STATUS_DONE,
			$this->storage->get_status( $accepted['question_id'] )
		);

		$loaded = $this->storage->get( $accepted['ep_chat_id'] );

		$this->assertCount( 2, $loaded['turns'] );
		// Loading adds each source's notes (none here); nothing is cited, so no citation.
		$this->assertSame(
			[
				'hits' => [
					[
						'id'    => 1,
						'notes' => [],
					],
				],
			],
			$loaded['turns'][1]['payload']
		);
	}

	/**
	 * Test worker context is stored on the question comment.
	 *
	 * @group chat
	 */
	public function test_job_context_is_stored_on_the_question() {
		$accepted = $this->storage->accept_question( 'What is ElasticPress?' );
		$history  = [
			[
				'role'    => 'user',
				'content' => 'Earlier question',
			],
		];

		$this->assertTrue(
			$this->storage->set_job_context( $accepted['question_id'], 42, $history )
		);

		$context = $this->storage->get_job_context( $accepted['question_id'] );

		$this->assertSame( $accepted['ep_chat_id'], $context['ep_chat_id'] );
		$this->assertSame( 'What is ElasticPress?', $context['question'] );
		$this->assertSame( 42, $context['bot_id'] );
		$this->assertSame( $history, $context['messages'] );
		$this->assertSame( 0, $context['answer_id'] );
	}

	/**
	 * Test get rejects unknown IDs.
	 *
	 * @group chat
	 */
	public function test_get_rejects_unknown_conversation() {
		$missing = $this->storage->get( 999999 );

		$this->assertWPError( $missing );
		$this->assertSame( 'ep_chat_invalid_conversation', $missing->get_error_code() );
		$this->assertSame( 404, $missing->get_error_data()['status'] );
	}

	/**
	 * Turns are stored with their own comment status and without the email of who asked, so
	 * comment queries do not find them even when nothing excludes them (Chat off, Labs off).
	 *
	 * @group chat
	 */
	public function test_turns_have_their_own_status() {
		$conversation_id = $this->storage->create_conversation();
		$question_id     = $this->storage->add_question( $conversation_id, 'What is climate change?' );
		$answer_id       = $this->storage->add_answer( $conversation_id, 'A long-term shift.', [], $question_id );

		foreach ( [ $question_id, $answer_id ] as $id ) {
			$turn = get_comment( $id );

			$this->assertSame( Storage::TURN_STATUS, $turn->comment_approved );
			$this->assertSame( '', $turn->comment_author_email );
			$this->assertSame( get_current_user_id(), (int) $turn->user_id );
		}

		// As when ElasticPress Labs is not loaded.
		remove_action( 'pre_get_comments', [ Storage::class, 'exclude_chat_comments' ] );

		$found = [];

		foreach ( [ 'approve', 'all', 'hold', 'spam', 'trash' ] as $status ) {
			$found = array_merge( $found, get_comments( [ 'status' => $status ] ) );
			$found = array_merge(
				$found,
				get_comments(
					[
						'status'  => $status,
						'post_id' => $conversation_id,
					]
				)
			);
		}

		add_action( 'pre_get_comments', [ Storage::class, 'exclude_chat_comments' ] );

		$this->assertSame( [], $found );
		$this->assertSame( 0, (int) get_post( $conversation_id )->comment_count );
		$this->assertCount( 2, $this->storage->get_turns( $conversation_id ) );
	}

	/**
	 * Trashing and restoring a conversation keeps the status of its turns.
	 *
	 * @group chat
	 */
	public function test_turns_keep_their_status_after_trash_and_restore() {
		$conversation_id = $this->storage->create_conversation();
		$question_id     = $this->storage->add_question( $conversation_id, 'What is climate change?' );

		wp_trash_post( $conversation_id );

		$this->assertSame( 'post-trashed', get_comment( $question_id )->comment_approved );

		wp_untrash_post( $conversation_id );

		$this->assertSame( Storage::TURN_STATUS, get_comment( $question_id )->comment_approved );
		$this->assertCount( 1, $this->storage->get_turns( $conversation_id ) );
	}

	/**
	 * Nobody edits a turn as a comment: not who asked, and not who moderates comments. Other
	 * comments are not affected.
	 *
	 * @group chat
	 */
	public function test_turns_cannot_be_edited_as_comments() {
		$conversation_id = $this->storage->create_conversation();
		$question_id     = $this->storage->add_question( $conversation_id, 'What is climate change?' );
		$comment_id      = $this->factory()->comment->create( [ 'comment_post_ID' => $this->factory()->post->create() ] );

		$this->assertTrue( current_user_can( 'edit_post', $conversation_id ) );
		$this->assertTrue( current_user_can( 'moderate_comments' ) );
		$this->assertFalse( current_user_can( 'edit_comment', $question_id ) );
		$this->assertTrue( current_user_can( 'edit_comment', $comment_id ) );

		// The hooks do not depend on Chat being set up.
		$this->assertNotFalse( has_filter( 'map_meta_cap', [ Storage::class, 'deny_editing_turns' ] ) );
	}

	/**
	 * The comments REST routes do not know the turns, even for who moderates comments.
	 *
	 * @group chat
	 */
	public function test_turns_are_not_in_the_comments_rest_routes() {
		global $wp_rest_server, $wp_filter;

		// Only the comments routes, registered on `rest_api_init` as WordPress asks, without the routes of the rest of the site.
		$hooked         = $wp_filter['rest_api_init'] ?? null;
		$wp_rest_server = new \WP_REST_Server();

		remove_all_actions( 'rest_api_init' );
		add_action( 'rest_api_init', [ new \WP_REST_Comments_Controller(), 'register_routes' ] );
		do_action( 'rest_api_init', $wp_rest_server );

		if ( $hooked ) {
			$wp_filter['rest_api_init'] = $hooked; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		}

		$conversation_id = $this->storage->create_conversation();
		$question_id     = $this->storage->add_question( $conversation_id, 'What is climate change?' );
		$answer_id       = $this->storage->add_answer( $conversation_id, 'A long-term shift.', [], $question_id );
		$comment_id      = $this->factory()->comment->create( [ 'comment_post_ID' => $this->factory()->post->create() ] );

		$requests = [
			[ 'GET', [] ],
			[ 'POST', [ 'content' => 'FORGED' ] ],
			[ 'POST', [ 'date_gmt' => '2000-01-01T00:00:00' ] ],
			[ 'DELETE', [ 'force' => true ] ],
		];

		foreach ( $requests as [ $method, $params ] ) {
			$request = new \WP_REST_Request( $method, '/wp/v2/comments/' . $answer_id );
			$request->set_body_params( $params );

			$response = rest_do_request( $request );

			$this->assertSame( 404, $response->get_status(), $method );
			$this->assertSame( 'rest_comment_invalid_id', $response->get_data()['code'] );
		}

		$this->assertSame( 'A long-term shift.', get_comment( $answer_id )->comment_content );

		// Other comments still work.
		$this->assertSame( 200, rest_do_request( new \WP_REST_Request( 'GET', '/wp/v2/comments/' . $comment_id ) )->get_status() );

		// The collection, asking for the turns as someone who moderates comments.
		foreach ( [ Storage::COMMENT_TYPE_QUESTION, Storage::COMMENT_TYPE_ANSWER ] as $type ) {
			$request = new \WP_REST_Request( 'GET', '/wp/v2/comments' );
			foreach ( [ Storage::TURN_STATUS, 'all', 'approve' ] as $status ) {
				$request->set_query_params(
					[
						'type'   => $type,
						'status' => $status,
					]
				);

				$response = rest_do_request( $request );

				$this->assertSame( 200, $response->get_status(), "$type $status" );
				$this->assertSame( [], $response->get_data(), "$type $status" );
			}
		}

		$wp_rest_server = null;
	}
}
