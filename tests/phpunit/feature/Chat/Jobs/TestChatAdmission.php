<?php
/**
 * Test Chat question admission
 *
 * @since 2.6.0
 * @package ElasticPressLabsTest
 */

namespace ElasticPressLabsTest;

use ElasticPressLabs\Feature\Chat\Jobs\Admission;
use ElasticPressLabs\Feature\Chat\Storage;

/**
 * Chat admission test class
 */
class TestChatAdmission extends \WP_UnitTestCase {
	/**
	 * Whether the user's admission lock is free.
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	protected function is_lock_free( int $user_id ): bool {
		global $wpdb;

		return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_FREE_LOCK(%s)', ( new Admission() )->get_lock_name( $user_id ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * The lock name fits MySQL's 64 characters with any table prefix, and differs per user.
	 *
	 * @group chat
	 */
	public function test_lock_name() {
		global $wpdb;

		$admission = new Admission();
		$prefix    = $wpdb->prefix;

		$wpdb->prefix = str_repeat( 'a', 60 ) . '_';
		$long         = $admission->get_lock_name( 123456789 );

		$wpdb->prefix = $prefix;

		$this->assertLessThanOrEqual( 64, strlen( $long ) );
		$this->assertNotSame( $long, $admission->get_lock_name( 123456789 ) );
		$this->assertNotSame( $admission->get_lock_name( 1 ), $admission->get_lock_name( 2 ) );
	}

	/**
	 * The lock is held while the callback runs and released after, even when it throws.
	 *
	 * @group chat
	 */
	public function test_lock_is_held_during_callback_and_released() {
		$admission = new Admission();

		$this->assertTrue( $this->is_lock_free( 7 ) );
		$this->assertSame(
			'held',
			$admission->with_lock(
				7,
				function () {
					return $this->is_lock_free( 7 ) ? 'free' : 'held';
				}
			)
		);
		$this->assertTrue( $this->is_lock_free( 7 ) );

		try {
			$admission->with_lock(
				7,
				static function () {
					throw new \RuntimeException( 'boom' );
				}
			);
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'boom', $e->getMessage() );
		}

		$this->assertTrue( $this->is_lock_free( 7 ) );
	}

	/**
	 * The cap and Retry-After are filterable and never below 1.
	 *
	 * @group chat
	 */
	public function test_cap_and_retry_after_filters() {
		$admission = new Admission();

		$this->assertSame( 1, $admission->get_max_in_flight( 1 ) );
		$this->assertSame( 10, $admission->get_retry_after( 1 ) );

		add_filter( 'ep_chat_max_in_flight', '__return_zero' );
		add_filter(
			'ep_chat_retry_after',
			static function () {
				return 30;
			}
		);

		$this->assertSame( 1, $admission->get_max_in_flight( 1 ) );
		$this->assertSame( 30, $admission->get_retry_after( 1 ) );
	}

	/**
	 * A user who asked the most questions allowed in the last hour waits until the oldest of
	 * them is an hour old; older questions and other users' questions do not count.
	 *
	 * @group chat
	 */
	public function test_hourly_cap() {
		$admission = new Admission();
		$user_id   = self::factory()->user->create();
		$other_id  = self::factory()->user->create();
		$key       = $admission->get_meta_key( Admission::KIND_QUESTION );
		$ago       = static function ( int $minutes ) {
			return time() - $minutes * MINUTE_IN_SECONDS;
		};

		$this->assertSame( 30, $admission->get_max_per_hour( $user_id ) );

		add_filter(
			'ep_chat_max_questions_per_hour',
			static function () {
				return 3;
			}
		);

		update_user_meta( $user_id, $key, [ $ago( 90 ), $ago( 50 ), $ago( 20 ) ] );
		update_user_meta( $other_id, $key, [ $ago( 5 ), $ago( 4 ), $ago( 3 ) ] );

		$this->assertTrue( $admission->check_cap( $user_id ) );

		$admission->record_question( $user_id );

		$refused = $admission->check_cap( $user_id );

		$this->assertWPError( $refused );
		$this->assertSame( Admission::ERROR_RATE_LIMITED, $refused->get_error_code() );
		$this->assertSame( 429, $refused->get_error_data()['status'] );
		// The oldest counted question was asked 50 minutes ago: about 10 minutes to wait.
		$this->assertEqualsWithDelta( 10 * MINUTE_IN_SECONDS, $refused->get_error_data()['retry_after'], 5 );
		$this->assertStringContainsString( 'Try again in 10 minutes.', $refused->get_error_message() );

		// Recording dropped the question from more than an hour ago.
		$this->assertCount( 3, get_user_meta( $user_id, $key, true ) );

		add_filter( 'ep_chat_max_questions_per_hour', '__return_zero', 20 );

		$this->assertTrue( $admission->check_cap( $user_id ), '0 means no limit.' );
	}

	/**
	 * The hourly count does not come from the conversations: the stored questions of a user,
	 * whatever happens to them, do not change it.
	 *
	 * @group chat
	 */
	public function test_hourly_cap_ignores_stored_questions() {
		$admission = new Admission();
		$storage   = new Storage();
		$user_id   = self::factory()->user->create();

		$storage->register_post_type();
		wp_set_current_user( $user_id );

		add_filter(
			'ep_chat_max_questions_per_hour',
			static function () {
				return 2;
			}
		);

		foreach ( [ 'First question', 'Second question' ] as $question ) {
			$accepted = $storage->accept_question( $question );

			$storage->set_status( (int) $accepted['question_id'], Storage::STATUS_DONE );
			$admission->record_question( $user_id );

			$ids[] = $accepted;
		}

		$this->assertWPError( $admission->check_cap( $user_id ) );

		wp_trash_post( $ids[0]['ep_chat_id'] );
		wp_delete_post( $ids[1]['ep_chat_id'], true );

		$this->assertWPError( $admission->check_cap( $user_id ), 'Trashed and deleted conversations still count.' );
	}

	/**
	 * The record of a user is a protected meta key, one per site, and never longer than the limit.
	 *
	 * @group chat
	 */
	public function test_hourly_record() {
		$admission = new Admission();
		$user_id   = self::factory()->user->create();
		$key       = $admission->get_meta_key( Admission::KIND_QUESTION );

		$this->assertTrue( is_protected_meta( $key, 'user' ) );
		$this->assertStringEndsWith( '_' . get_current_blog_id(), $key );
		$this->assertNotSame( $key, $admission->get_meta_key( Admission::KIND_SEARCH ) );

		add_filter(
			'ep_chat_max_questions_per_hour',
			static function () {
				return 2;
			}
		);

		$admission->record_question( $user_id );
		$admission->record_question( $user_id );
		$admission->record_question( $user_id );

		$this->assertCount( 2, get_user_meta( $user_id, $key, true ) );

		// Nothing is recorded without a limit, or without a user.
		add_filter( 'ep_chat_max_questions_per_hour', '__return_zero', 20 );
		delete_user_meta( $user_id, $key );

		$admission->record_question( $user_id );
		$admission->record_question( 0 );

		$this->assertSame( '', get_user_meta( $user_id, $key, true ) );
	}

	/**
	 * Searches have their own hourly limit: 10 for each question per hour, filterable, counted
	 * apart from the questions.
	 *
	 * @group chat
	 */
	public function test_hourly_search_cap() {
		$admission = new Admission();
		$user_id   = self::factory()->user->create();
		$other_id  = self::factory()->user->create();

		$this->assertSame( 300, $admission->get_max_searches_per_hour( $user_id ) );

		$questions = static function () {
			return 2;
		};
		add_filter( 'ep_chat_max_questions_per_hour', $questions );

		$this->assertSame( 20, $admission->get_max_searches_per_hour( $user_id ) );

		$searches = static function ( $max ) {
			return 20 === $max ? 2 : $max;
		};
		add_filter( 'ep_chat_max_searches_per_hour', $searches );

		update_user_meta( $user_id, $admission->get_meta_key( Admission::KIND_SEARCH ), [ time() - 70 * MINUTE_IN_SECONDS, time() - 45 * MINUTE_IN_SECONDS ] );

		$this->assertTrue( $admission->admit_search( $user_id ) );

		$refused = $admission->admit_search( $user_id );

		$this->assertWPError( $refused );
		$this->assertSame( Admission::ERROR_RATE_LIMITED, $refused->get_error_code() );
		$this->assertSame( 429, $refused->get_error_data()['status'] );
		$this->assertEqualsWithDelta( 15 * MINUTE_IN_SECONDS, $refused->get_error_data()['retry_after'], 5 );
		$this->assertStringContainsString( 'You have searched 2 times in the last hour', $refused->get_error_message() );

		// A refused search is not recorded, other users are not affected, and questions are counted apart.
		$this->assertCount( 2, get_user_meta( $user_id, $admission->get_meta_key( Admission::KIND_SEARCH ), true ) );
		$this->assertTrue( $admission->admit_search( $other_id ) );
		$this->assertTrue( $admission->check_cap( $user_id ) );

		// No limit for questions means no limit for searches.
		remove_filter( 'ep_chat_max_searches_per_hour', $searches );
		add_filter( 'ep_chat_max_questions_per_hour', '__return_zero', 20 );

		$this->assertSame( 0, $admission->get_max_searches_per_hour( $user_id ) );
		$this->assertTrue( $admission->admit_search( $user_id ) );
	}

	/**
	 * Ask a question that is queued or running.
	 *
	 * @param Storage $storage    Storage.
	 * @param string  $text       Question text.
	 * @param int     $ep_chat_id Conversation, or 0 for a new one.
	 * @param int     $idle       Seconds since its last activity.
	 * @return array Accepted question.
	 */
	protected function ask_active( Storage $storage, string $text, int $ep_chat_id = 0, int $idle = 0 ): array {
		$accepted = $storage->accept_question( $text, $ep_chat_id );

		$storage->claim_question( $accepted['question_id'] );
		update_comment_meta( $accepted['question_id'], Storage::META_HEARTBEAT, time() - $idle );

		return $accepted;
	}

	/**
	 * Admission looks at running questions a page at a time: live ones still
	 * decide the cap and the duplicate, and stale ones are timed out, even
	 * when there are more of them than fit in one page.
	 *
	 * @group chat
	 * @group chat-bounded-queries
	 */
	public function test_in_flight_is_paged() {
		$storage = new Storage();
		$storage->register_post_type();

		$user_id = self::factory()->user->create( [ 'role' => 'editor' ] );
		wp_set_current_user( $user_id );

		// Only the in-flight cap is under test.
		add_filter( 'ep_chat_max_questions_per_hour', '__return_zero' );

		$stale = [];

		foreach ( range( 1, 60 ) as $i ) {
			$stale[] = $this->ask_active( $storage, "Stale question $i?", 0, DAY_IN_SECONDS )['question_id'];
		}

		$live = $this->ask_active( $storage, 'Live question?' );

		$limits = [];

		add_filter(
			'comments_clauses',
			static function ( $clauses, $query ) use ( &$limits ) {
				// Counting questions in a conversation returns no rows.
				if ( empty( $query->query_vars['count'] ) ) {
					$limits[] = $clauses['limits'];
				}

				return $clauses;
			},
			10,
			2
		);

		$admission = new Admission();

		// One live question fills the default cap of 1.
		$refused = $admission->check_cap( $user_id );

		$this->assertWPError( $refused );
		$this->assertSame( Admission::ERROR_RATE_LIMITED, $refused->get_error_code() );
		$this->assertTrue( $admission->check_cap( $user_id, $live['ep_chat_id'] ), 'A follow-up joins its own conversation.' );
		$this->assertSame( $live['question_id'], $admission->find_duplicate( $user_id, 0, 'live QUESTION?' ) );

		// Every stale question was timed out, across pages.
		foreach ( $stale as $question_id ) {
			$this->assertSame( Storage::STATUS_ERROR, $storage->get_status( $question_id, true ) );
		}

		$this->assertNotEmpty( $limits );
		$this->assertNotContains( '', $limits );
	}
}
