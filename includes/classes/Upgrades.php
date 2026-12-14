<?php
/**
 * Upgrade routines.
 *
 * @since 2.6.0
 * @package ElasticPressLabs
 */

namespace ElasticPressLabs;

use ElasticPress\Features;
use ElasticPress\Utils;
use ElasticPressLabs\Feature\Chat\Storage;

/**
 * Runs the routines needed when ElasticPress Labs is updated.
 *
 * Works like the ElasticPress Upgrades class: each routine belongs to the Labs
 * version that introduced it, and runs once when a site moves past that version
 * (on a new install too). There are two kinds of routines:
 *
 * - early routines (`'early' => true`) only change the database. Like the ElasticPress
 *   routines, they run on `init` of the first request after the update, whoever makes it,
 *   so nothing runs with the old data in the meantime;
 * - the other routines may send requests to Elasticsearch, so they run on `admin_init` for
 *   users who can manage ElasticPress (never on front-end requests), one run at a time.
 *
 * Both also run through `wp elasticpress-labs run-upgrades`. Each kind stores the last version
 * whose routines all succeeded, so a failed routine (Elasticsearch down, for example) runs
 * again later. After a failure, automatic runs wait an hour and an admin notice lists the
 * failures. A routine that cannot finish without someone's action (like a sync with
 * `--setup`) does not block the version: a dismissible notice says what to do, and that
 * routine runs again after the next full mapping update to check it.
 *
 * Routines must be idempotent: they can run again with `--routine` or `--force`.
 * A routine receives `$dry_run` and returns
 * `[ 'status' => 'applied'|'pending'|'skipped'|'needs_action'|'failed', 'message' => string ]`.
 * `pending` is what a dry run returns for work it would do.
 */
class Upgrades {
	/**
	 * Option that stores the last Labs version whose routines all ran.
	 */
	const VERSION_OPTION = 'ep_labs_version';

	/**
	 * Option that stores the last Labs version whose early routines all ran.
	 */
	const EARLY_VERSION_OPTION = 'ep_labs_early_version';

	/**
	 * Option that stores the routines to run again on the next admin request, as
	 * `version:routine_id`, after a mapping update.
	 */
	const RECHECK_OPTION = 'ep_labs_upgrade_recheck';

	/**
	 * Option that stores the failures of the last run, for the admin notice.
	 */
	const FAILURES_OPTION = 'ep_labs_upgrade_failures';

	/**
	 * Option that stores the routines of the last run that need someone's action.
	 */
	const ACTIONS_OPTION = 'ep_labs_upgrade_actions';

	/**
	 * Transient that pauses automatic runs after a failure.
	 */
	const BACKOFF_TRANSIENT = 'ep_labs_upgrade_backoff';

	/**
	 * Transient held while an automatic run is in progress.
	 */
	const LOCK_TRANSIENT = 'ep_labs_upgrade_lock';

	/**
	 * Key of the notice listing the routines that need someone's action.
	 */
	const ACTIONS_NOTICE = 'ep_labs_upgrade_actions';

	/**
	 * Result statuses.
	 */
	const APPLIED      = 'applied';
	const PENDING      = 'pending';
	const SKIPPED      = 'skipped';
	const NEEDS_ACTION = 'needs_action';
	const FAILED       = 'failed';

	/**
	 * Hook the automatic run and the failure notice.
	 */
	public function setup() {
		// After ElasticPress registers the features (`plugins_loaded`) and sets up the active ones (`init`, priority 0).
		add_action( 'init', [ $this, 'maybe_run_early' ], 1 );
		add_action( 'admin_init', [ $this, 'maybe_run' ] );
		add_filter( 'ep_admin_notices', [ $this, 'add_failures_notice' ] );
		add_filter( 'ep_admin_notices', [ $this, 'add_actions_notice' ] );
		add_action( 'ep_after_put_mapping', [ $this, 'recheck_actions' ] );
	}

	/**
	 * The routines, grouped by the Labs version that introduced them.
	 *
	 * @return array[] `[ version => [ routine_id => [ 'label' => string, 'callback' => callable, 'early' => bool ] ] ]`
	 */
	public function get_routines(): array {
		$routines = [
			'2.6.0' => [
				'geo_location_integration'  => [
					'label'    => __( 'Keep Places API (Legacy) for Geo Location sites with a Google Maps API key', 'elasticpress-labs' ),
					'callback' => [ $this, 'upgrade_geo_location_integration' ],
					'early'    => true,
				],
				'vector_embeddings_mapping' => [
					'label'    => __( 'Add missing Vector Embeddings fields to the post index mapping', 'elasticpress-labs' ),
					'callback' => [ $this, 'upgrade_vector_embeddings_mapping' ],
				],
				'chat_turns_status'         => [
					'label'    => __( 'Store the turns of Chat conversations with their own comment status', 'elasticpress-labs' ),
					'callback' => [ $this, 'upgrade_chat_turns_status' ],
				],
			],
		];

		/**
		 * Filter the upgrade routines.
		 *
		 * @hook ep_labs_upgrade_routines
		 * @since 2.6.0
		 * @param {array} $routines `[ version => [ routine_id => [ 'label' => string, 'callback' => callable, 'early' => bool ] ] ]`.
		 *                          `early` routines only change the database and run on the first request after an update.
		 * @return {array} New routines
		 */
		$routines = (array) apply_filters( 'ep_labs_upgrade_routines', $routines );

		uksort( $routines, 'version_compare' );

		return $routines;
	}

	/**
	 * The last Labs version whose routines (or early routines) all ran, or false if none did.
	 *
	 * @param bool $early Whether to get the version of the early routines.
	 * @return string|false
	 */
	public function get_stored_version( bool $early = false ) {
		return Utils\get_option( $early ? self::EARLY_VERSION_OPTION : self::VERSION_OPTION, false );
	}

	/**
	 * Run the pending early routines, on any request.
	 *
	 * @since 2.6.0
	 */
	public function maybe_run_early() {
		if ( ELASTICPRESS_LABS_VERSION === $this->get_stored_version( true ) ) {
			return;
		}

		if ( Utils\get_transient( self::BACKOFF_TRANSIENT ) ) {
			return;
		}

		$this->run( [ 'early' => true ] );
	}

	/**
	 * Run the pending routines, and the ones to check again, on admin requests.
	 *
	 * Only for users who can manage ElasticPress, as routines send requests to Elasticsearch
	 * for every site, and only one request runs them at a time.
	 */
	public function maybe_run() {
		if ( wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return;
		}

		$pending = ELASTICPRESS_LABS_VERSION !== $this->get_stored_version();
		$recheck = array_filter( (array) Utils\get_option( self::RECHECK_OPTION, [] ) );

		if ( ! $pending && ! $recheck ) {
			return;
		}

		if ( ! current_user_can( Utils\get_capability() ) ) {
			return;
		}

		if ( Utils\get_transient( self::BACKOFF_TRANSIENT ) || Utils\get_transient( self::LOCK_TRANSIENT ) ) {
			return;
		}

		Utils\set_transient( self::LOCK_TRANSIENT, time(), 5 * MINUTE_IN_SECONDS );

		try {
			if ( $pending ) {
				$this->run( [ 'early' => false ] );
			}

			if ( $recheck ) {
				$results = $this->run( [ 'only' => $recheck ] );

				// After a failure, they are checked again when the backoff ends.
				if ( ! wp_list_filter( $results, [ 'status' => self::FAILED ] ) ) {
					Utils\delete_option( self::RECHECK_OPTION );
				}
			}
		} finally {
			Utils\delete_transient( self::LOCK_TRANSIENT );
		}
	}

	/**
	 * Run routines.
	 *
	 * @param array $args {
	 *     Optional.
	 *
	 *     @type string    $routine Only run the routines of this version, whatever the stored version.
	 *                              The stored version is not changed.
	 *     @type string[]  $only    Only run these routines (`version:routine_id`), whatever the stored
	 *                              version. The stored version is not changed.
	 *     @type bool|null $early   Only run the early routines (true) or the other ones (false).
	 *                              Default null, both.
	 *     @type bool      $force   Run every routine up to the current version.
	 *     @type bool      $dry_run Report what would run. Nothing is changed.
	 * }
	 * @return array[] One row per routine and site: `version`, `routine`, `label`, `early`, `site_id`, `status`, `message`.
	 */
	public function run( array $args = [] ): array {
		$args = wp_parse_args(
			$args,
			[
				'routine' => '',
				'only'    => [],
				'early'   => null,
				'force'   => false,
				'dry_run' => false,
			]
		);

		$routines = $this->select_routines( $args );
		$results  = [];

		foreach ( $this->get_site_ids() as $site_id ) {
			$switched = $this->switch_to_site( $site_id );

			foreach ( $routines as $version => $version_routines ) {
				foreach ( $version_routines as $routine_id => $routine ) {
					$results[] = array_merge(
						[
							'version' => $version,
							'routine' => $routine_id,
							'label'   => $routine['label'] ?? $routine_id,
							'early'   => ! empty( $routine['early'] ),
							'site_id' => get_current_blog_id(),
						],
						$this->run_routine( $routine, (bool) $args['dry_run'] )
					);
				}
			}

			if ( $switched ) {
				restore_current_blog();
			}
		}

		if ( ! $args['dry_run'] ) {
			$this->record( $results, $args );
		}

		return $results;
	}

	/**
	 * Routines to run.
	 *
	 * @param array $args Arguments of `run()`.
	 * @return array[]
	 */
	protected function select_routines( array $args ): array {
		$selected = [];
		$stored   = [
			'early' => $this->get_stored_version( true ),
			'other' => $this->get_stored_version(),
		];

		foreach ( $this->get_routines() as $version => $version_routines ) {
			foreach ( (array) $version_routines as $routine_id => $routine ) {
				$early = ! empty( $routine['early'] );

				if ( null !== $args['early'] && (bool) $args['early'] !== $early ) {
					continue;
				}

				if ( ! empty( $args['only'] ) ) {
					$is_selected = in_array( "{$version}:{$routine_id}", (array) $args['only'], true );
				} elseif ( '' !== (string) $args['routine'] ) {
					$is_selected = (string) $version === (string) $args['routine'];
				} else {
					$routine_stored = $stored[ $early ? 'early' : 'other' ];
					$is_selected    = version_compare( $version, ELASTICPRESS_LABS_VERSION, '<=' )
						&& ( $args['force'] || ! $routine_stored || version_compare( $routine_stored, $version, '<' ) );
				}

				if ( $is_selected ) {
					$selected[ $version ][ $routine_id ] = $routine;
				}
			}
		}

		return $selected;
	}

	/**
	 * Sites the routines run for.
	 *
	 * With ElasticPress network-activated, the version is stored once for the network
	 * and each indexable site has its own indices, so routines run once per site.
	 * Otherwise they run for the current site.
	 *
	 * @return int[]
	 */
	protected function get_site_ids(): array {
		if ( is_multisite() && defined( 'EP_IS_NETWORK' ) && EP_IS_NETWORK ) {
			return array_map( 'absint', wp_list_pluck( Utils\get_sites( 0, true ), 'blog_id' ) );
		}

		return [ get_current_blog_id() ];
	}

	/**
	 * Switch to a site if it is not the current one.
	 *
	 * @param int $site_id Site ID.
	 * @return bool Whether it switched.
	 */
	protected function switch_to_site( int $site_id ): bool {
		if ( ! is_multisite() || get_current_blog_id() === $site_id ) {
			return false;
		}

		switch_to_blog( $site_id );

		return true;
	}

	/**
	 * Run one routine and normalize its result.
	 *
	 * @param array $routine Routine.
	 * @param bool  $dry_run Whether this is a dry run.
	 * @return array `status` and `message`.
	 */
	protected function run_routine( array $routine, bool $dry_run ): array {
		if ( empty( $routine['callback'] ) || ! is_callable( $routine['callback'] ) ) {
			return [
				'status'  => self::FAILED,
				'message' => __( 'The routine callback is not callable.', 'elasticpress-labs' ),
			];
		}

		try {
			$result = call_user_func( $routine['callback'], $dry_run );
		} catch ( \Throwable $th ) {
			return [
				'status'  => self::FAILED,
				'message' => $th->getMessage(),
			];
		}

		$statuses = [ self::APPLIED, self::PENDING, self::SKIPPED, self::NEEDS_ACTION, self::FAILED ];

		if ( ! is_array( $result ) || ! in_array( $result['status'] ?? '', $statuses, true ) ) {
			return [
				'status'  => self::FAILED,
				'message' => __( 'The routine returned an invalid result.', 'elasticpress-labs' ),
			];
		}

		return [
			'status'  => $result['status'],
			'message' => (string) ( $result['message'] ?? '' ),
		];
	}

	/**
	 * Store the outcome of a run.
	 *
	 * Routines that need someone's action are stored for their notice (early routines never
	 * do). The failures of the kinds of routines the run covered replace the stored ones, for
	 * the notice. For each kind without failures, a run of the pending (or all) routines stores
	 * the current version. After a failure, automatic runs pause for an hour.
	 *
	 * @param array $results Run results.
	 * @param array $args    Arguments of `run()`.
	 */
	protected function record( array $results, array $args ) {
		$kinds = null === $args['early'] ? [ true, false ] : [ (bool) $args['early'] ];

		if ( true !== $args['early'] ) {
			$this->record_actions( array_values( wp_list_filter( $results, [ 'status' => self::NEEDS_ACTION ] ) ) );
		}

		$failures = array_values( wp_list_filter( $results, [ 'status' => self::FAILED ] ) );
		$previous = array_filter(
			(array) Utils\get_option( self::FAILURES_OPTION, [] ),
			function ( $failure ) use ( $kinds ) {
				return ! in_array( ! empty( $failure['early'] ), $kinds, true );
			}
		);
		$all      = array_merge( array_values( $previous ), $failures );

		if ( $all ) {
			Utils\update_option( self::FAILURES_OPTION, $all );
		} else {
			Utils\delete_option( self::FAILURES_OPTION );
			Utils\delete_transient( self::BACKOFF_TRANSIENT );
		}

		if ( $failures ) {
			Utils\set_transient( self::BACKOFF_TRANSIENT, time(), HOUR_IN_SECONDS );
		}

		if ( '' !== (string) $args['routine'] || ! empty( $args['only'] ) ) {
			return;
		}

		foreach ( $kinds as $early ) {
			if ( ! wp_list_filter( $failures, [ 'early' => $early ] ) ) {
				Utils\update_option( $early ? self::EARLY_VERSION_OPTION : self::VERSION_OPTION, ELASTICPRESS_LABS_VERSION );
			}
		}
	}

	/**
	 * Store the routines that need someone's action. When they changed, a dismissed notice
	 * shows again.
	 *
	 * @since 2.6.0
	 * @param array $actions Results with the `needs_action` status.
	 */
	protected function record_actions( array $actions ) {
		if ( ! $actions ) {
			Utils\delete_option( self::ACTIONS_OPTION );
			return;
		}

		$messages = wp_list_pluck( $actions, 'message' );
		$previous = wp_list_pluck( (array) Utils\get_option( self::ACTIONS_OPTION, [] ), 'message' );

		if ( $messages !== $previous ) {
			Utils\delete_option( 'ep_hide_' . self::ACTIONS_NOTICE . '_notice' );
		}

		Utils\update_option( self::ACTIONS_OPTION, $actions );
	}

	/**
	 * After an index mapping is put (a sync with `--setup`, for example), run the routines that
	 * needed someone's action again on the next admin request, to check whether it is done.
	 * Only those routines run: the others may depend on the data they found when they ran.
	 *
	 * @since 2.6.0
	 */
	public function recheck_actions() {
		$actions = (array) Utils\get_option( self::ACTIONS_OPTION, [] );

		if ( ! $actions ) {
			return;
		}

		$routines = array_map(
			function ( $action ) {
				return ( $action['version'] ?? '' ) . ':' . ( $action['routine'] ?? '' );
			},
			$actions
		);

		$routines = array_merge( (array) Utils\get_option( self::RECHECK_OPTION, [] ), $routines );

		Utils\update_option( self::RECHECK_OPTION, array_values( array_unique( $routines ) ) );
		Utils\delete_option( self::ACTIONS_OPTION );
	}

	/**
	 * Show what the routines of the last run need someone to do.
	 *
	 * @since 2.6.0
	 * @param array $notices Admin notices.
	 * @return array
	 */
	public function add_actions_notice( $notices ) {
		$actions = Utils\get_option( self::ACTIONS_OPTION, [] );

		if ( empty( $actions ) || ! is_array( $actions ) || Utils\get_option( 'ep_hide_' . self::ACTIONS_NOTICE . '_notice', false ) ) {
			return $notices;
		}

		$items = array_map(
			function ( $action ) {
				return sprintf( '<li>%s</li>', esc_html( $action['message'] ?? '' ) );
			},
			$actions
		);

		$notices[ self::ACTIONS_NOTICE ] = [
			'html'    => __( 'ElasticPress Labs needs your action to finish its update:', 'elasticpress-labs' ) . '<ul>' . implode( '', $items ) . '</ul>',
			'type'    => 'warning',
			'dismiss' => true,
		];

		return $notices;
	}

	/**
	 * Show the failures of the last run.
	 *
	 * @param array $notices Admin notices.
	 * @return array
	 */
	public function add_failures_notice( $notices ) {
		$failures = Utils\get_option( self::FAILURES_OPTION, [] );

		if ( empty( $failures ) || ! is_array( $failures ) ) {
			return $notices;
		}

		$items = array_map(
			function ( $failure ) {
				return sprintf(
					'<li><strong>%1$s</strong> (%2$s): %3$s</li>',
					esc_html( $failure['label'] ?? '' ),
					esc_html( $failure['version'] ?? '' ),
					esc_html( $failure['message'] ?? '' )
				);
			},
			$failures
		);

		$notices['ep_labs_upgrade_failures'] = [
			'html'    => sprintf(
				/* translators: 1: list of failed routines, 2: WP-CLI command */
				__( 'Some ElasticPress Labs upgrade routines failed. They run again automatically in an hour, or when you run %2$s. %1$s', 'elasticpress-labs' ),
				'<ul>' . implode( '', $items ) . '</ul>',
				'<code>wp elasticpress-labs run-upgrades</code>'
			),
			'type'    => 'error',
			'dismiss' => false,
		];

		return $notices;
	}

	/**
	 * Early routine: keep Places API (Legacy) for the address search of sites that already have
	 * a Google Maps API key, active feature or not, as the key may not allow Places API (New).
	 * Sites without a key get nothing, and use Places API (New).
	 *
	 * Only on the update to 2.6.0 (or a new install): run again later (with `--force` or
	 * `--routine`), it would also move sites that added their key after the update.
	 *
	 * @since 2.6.0
	 * @param bool $dry_run Whether this is a dry run.
	 * @return array
	 */
	public function upgrade_geo_location_integration( bool $dry_run ): array {
		$early_version = $this->get_stored_version( true );

		if ( $early_version && version_compare( $early_version, '2.6.0', '>=' ) ) {
			return [
				'status'  => self::SKIPPED,
				'message' => __( 'Only runs on the update to 2.6.0.', 'elasticpress-labs' ),
			];
		}

		$feature = Features::factory()->get_registered_feature( 'geo_location' );

		if ( ! $feature instanceof Feature\GeoLocation ) {
			return [
				'status'  => self::SKIPPED,
				'message' => __( 'Geo Location is not registered.', 'elasticpress-labs' ),
			];
		}

		if ( empty( $feature->get_setting( 'google_maps_api_key' ) ) ) {
			return [
				'status'  => self::SKIPPED,
				'message' => __( 'No Google Maps API key: Geo Location uses Places API (New).', 'elasticpress-labs' ),
			];
		}

		if ( $feature->has_places_api_setting() ) {
			return [
				'status'  => self::SKIPPED,
				'message' => __( 'The Geo Location Places API is already selected.', 'elasticpress-labs' ),
			];
		}

		if ( $dry_run ) {
			return [
				'status'  => self::PENDING,
				'message' => __( 'Would keep Places API (Legacy) for the Geo Location address search.', 'elasticpress-labs' ),
			];
		}

		$feature->set_places_api( Feature\GeoLocation::PLACES_API_LEGACY );

		return [
			'status'  => self::APPLIED,
			'message' => __( 'Kept Places API (Legacy) for the Geo Location address search.', 'elasticpress-labs' ),
		];
	}

	/**
	 * Routine: add missing Vector Embeddings fields to the post index mapping.
	 *
	 * @param bool $dry_run Whether this is a dry run.
	 * @return array
	 */
	public function upgrade_vector_embeddings_mapping( bool $dry_run ): array {
		$feature = Features::factory()->get_registered_feature( 'vector_embeddings' );

		if ( ! $feature ) {
			return [
				'status'  => self::SKIPPED,
				'message' => __( 'Vector Embeddings is not registered.', 'elasticpress-labs' ),
			];
		}

		// Skips the indices while the feature is inactive.
		return $feature->ensure_mapping( $dry_run );
	}

	/**
	 * Give the turns of Chat conversations stored by development versions of 2.6.0 their own
	 * comment status, and remove the email address stored with them.
	 *
	 * Those versions stored the turns as approved comments. Turns of conversations in the trash
	 * also get the new status when they are restored.
	 *
	 * @param bool $dry_run Report only.
	 * @return array `status` and `message`.
	 */
	public function upgrade_chat_turns_status( bool $dry_run ): array {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$comment_ids = array_map(
			'intval',
			$wpdb->get_col(
				$wpdb->prepare(
					"SELECT comment_ID FROM {$wpdb->comments} WHERE comment_type IN ( %s, %s ) AND ( comment_approved = '1' OR comment_author_email <> '' )",
					Storage::COMMENT_TYPE_QUESTION,
					Storage::COMMENT_TYPE_ANSWER
				)
			)
		);

		$trashed = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT pm.post_id, pm.meta_value FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE p.post_type = %s AND pm.meta_key = '_wp_trash_meta_comments_status'",
				Storage::POST_TYPE
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery

		$restores = [];

		foreach ( $trashed as $row ) {
			$statuses = maybe_unserialize( $row->meta_value );

			if ( is_array( $statuses ) && in_array( '1', array_map( 'strval', $statuses ), true ) ) {
				$restores[ (int) $row->post_id ] = $statuses;
			}
		}

		if ( ! $comment_ids && ! $restores ) {
			return [
				'status'  => self::SKIPPED,
				'message' => __( 'No Chat turns to update.', 'elasticpress-labs' ),
			];
		}

		if ( $dry_run ) {
			return [
				'status'  => self::PENDING,
				/* translators: 1: number of turns, 2: number of conversations in the trash */
				'message' => sprintf( __( 'Would update %1$d Chat turns, and %2$d conversations in the trash.', 'elasticpress-labs' ), count( $comment_ids ), count( $restores ) ),
			];
		}

		foreach ( array_chunk( $comment_ids, 500 ) as $chunk ) {
			$ids = implode( ',', array_map( 'intval', $chunk ) );

			// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->comments} SET comment_approved = %s WHERE comment_approved = '1' AND comment_ID IN ( {$ids} )", Storage::TURN_STATUS ) );
			$wpdb->query( "UPDATE {$wpdb->comments} SET comment_author_email = '' WHERE comment_ID IN ( {$ids} )" );
			// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

			clean_comment_cache( $chunk );
		}

		foreach ( $restores as $post_id => $statuses ) {
			foreach ( $statuses as $comment_id => $status ) {
				if ( '1' === (string) $status ) {
					$statuses[ $comment_id ] = Storage::TURN_STATUS;
				}
			}

			update_post_meta( $post_id, '_wp_trash_meta_comments_status', $statuses );
		}

		return [
			'status'  => self::APPLIED,
			/* translators: 1: number of turns, 2: number of conversations in the trash */
			'message' => sprintf( __( 'Updated %1$d Chat turns, and %2$d conversations in the trash.', 'elasticpress-labs' ), count( $comment_ids ), count( $restores ) ),
		];
	}
}
