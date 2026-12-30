<?php
/**
 * User indexable
 *
 * @since 2.1.0
 * @package ElasticPressLabs
 */

namespace ElasticPressLabs\Indexable\User;

use ElasticPress\Indexable;
use ElasticPress\Elasticsearch;
use WP_User_Query;
use ElasticPress\Utils;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * User indexable class
 */
class User extends Indexable {

	/**
	 * We only need one user index
	 *
	 * @var boolean
	 */
	public $global = true;

	/**
	 * Indexable slug
	 *
	 * @var string
	 */
	public $slug = 'user';

	/**
	 * Flag to indicate if the indexable has support for
	 * `id_range` pagination method during a sync.
	 *
	 * @var boolean
	 * @since 2.5.0
	 */
	public $support_indexing_advanced_pagination = true;

	/**
	 * Instantiate the indexable SyncManager and QueryIntegration, the main responsibles for the WP integration.
	 *
	 * @return void
	 */
	public function setup() {
		$this->labels = [
			'plural'   => esc_html__( 'Users', 'elasticpress-labs' ),
			'singular' => esc_html__( 'User', 'elasticpress-labs' ),
		];

		$this->sync_manager      = new SyncManager( $this->slug );
		$this->query_integration = new QueryIntegration( $this->slug );
	}

	/**
	 * Check if Elasticsearch should answer a user query.
	 *
	 * A query using an argument that is not supported here goes to the database: Elasticsearch
	 * would ignore the argument and return users the query was meant to leave out.
	 *
	 * @since 2.6.0
	 * @param \WP_User_Query $query User query.
	 * @return bool
	 */
	public function elasticpress_enabled( $query ) {
		if ( $query instanceof WP_User_Query && ! empty( $this->get_unsupported_query_args( $query ) ) ) {
			return false;
		}

		return parent::elasticpress_enabled( $query );
	}

	/**
	 * Get the arguments a user query uses that Elasticsearch does not support.
	 *
	 * @since 2.6.0
	 * @param WP_User_Query $query User query.
	 * @return string[]
	 */
	public function get_unsupported_query_args( WP_User_Query $query ): array {
		/**
		 * Filter the `WP_User_Query` arguments that are not supported in Elasticsearch. A query
		 * using any of them is answered by the database.
		 *
		 * Remove an argument from this list only if your code adds support for it, for example
		 * via the `ep_user_formatted_args` filter.
		 *
		 * @since 2.6.0
		 * @hook ep_user_unsupported_query_args
		 * @param {string[]}      $args  Argument names.
		 * @param {WP_User_Query} $query User query.
		 * @return {string[]} New argument names.
		 */
		$unsupported = (array) apply_filters(
			'ep_user_unsupported_query_args',
			[ 'who', 'has_published_posts', 'capability', 'capability__in', 'capability__not_in' ],
			$query
		);

		return array_values(
			array_filter(
				$unsupported,
				static function ( $arg ) use ( $query ) {
					return ! empty( $query->query_vars[ $arg ] );
				}
			)
		);
	}

	/**
	 * Format query vars into ES query
	 *
	 * @param  array          $query_vars WP_User_Query args.
	 * @param  \WP_User_Query $query      User query object
	 * @return array
	 */
	public function format_args( $query_vars, $query ) {
		/**
		 * Handle `number` query var
		 */
		if ( ! empty( $query_vars['number'] ) ) {
			$number = (int) $query_vars['number'];

			// ES have a maximum size allowed so we have to convert "-1" to a maximum size.
			if ( -1 === $number ) {
				/**
				 * Filter max result size if set to -1
				 *
				 * @hook ep_max_results_window
				 * @since 2.1.0
				 * @param  {int} $window Max result window
				 * @return {int} New window
				 */
				$number = apply_filters( 'ep_max_results_window', 10000 );
			}
		} else {
			/** This filter is documented above */
			$number = apply_filters( 'ep_max_results_window', 10000 );
		}

		$formatted_args = [
			'from' => 0,
			'size' => $number,
		];

		$filter = [
			'bool' => [
				'must' => [],
			],
		];

		$use_filters = false;

		/**
		 * Support `blog_id` query arg
		 */
		$blog_id = false;
		if ( isset( $query_vars['blog_id'] ) ) {
			$blog_id = (int) $query_vars['blog_id'];
		}

		/**
		 * Support `role` query arg
		 */
		if ( ! empty( $blog_id ) ) {
			// If a blog id is set, we will apply at least one filter for roles.
			$use_filters = true;

			// If there are no specific roles named, make sure the user is a member of the site.
			if ( empty( $query_vars['role'] ) && empty( $query_vars['role__in'] ) && empty( $query_vars['role__not_in'] ) ) {
				$filter['bool']['must'][] = array(
					'exists' => array(
						'field' => 'capabilities.' . $blog_id . '.roles',
					),
				);
				/**
				 * EP versions prior to 4.1.0 set non-existent roles as `0`.
				 */
				$filter['bool']['must_not'][] = array(
					'term' => array(
						'capabilities.' . $blog_id . '.roles' => 0,
					),
				);
			} elseif ( ! empty( $query_vars['role'] ) ) {
				$roles = (array) $query_vars['role'];

				foreach ( $roles as $role ) {
					$filter['bool']['must'][] = array(
						'terms' => array(
							'capabilities.' . $blog_id . '.roles' => [
								strtolower( $role ),
							],
						),
					);
				}
			} else {
				if ( ! empty( $query_vars['role__in'] ) ) {
					$roles_in = (array) $query_vars['role__in'];

					$roles_in = array_map( 'strtolower', $roles_in );

					$filter['bool']['must'][] = array(
						'terms' => array(
							'capabilities.' . $blog_id . '.roles' => $roles_in,
						),
					);
				}

				if ( ! empty( $query_vars['role__not_in'] ) ) {
					$roles_not_in = (array) $query_vars['role__not_in'];

					foreach ( $roles_not_in as $role ) {
						$filter['bool']['must_not'][] = array(
							'terms' => array(
								'capabilities.' . $blog_id . '.roles' => [
									strtolower( $role ),
								],
							),
						);
					}
				}
			}
		}

		$meta_queries = [];

		/**
		 * Support `meta_key`, `meta_value`, and `meta_compare`
		 */
		if ( ! empty( $query_vars['meta_key'] ) ) {
			$meta_query_array = [
				'key' => $query_vars['meta_key'],
			];

			if ( isset( $query_vars['meta_value'] ) ) {
				$meta_query_array['value'] = $query_vars['meta_value'];
			}

			if ( isset( $query_vars['meta_compare'] ) ) {
				$meta_query_array['compare'] = $query_vars['meta_compare'];
			}

			$meta_queries[] = $meta_query_array;
		}

		/**
		 * 'meta_query' arg support.
		 */
		if ( ! empty( $query_vars['meta_query'] ) ) {
			$meta_queries = array_merge( $meta_queries, $query_vars['meta_query'] );
		}

		if ( ! empty( $meta_queries ) ) {
			$filter['bool']['must'][] = $this->build_meta_query( $meta_queries );

			$use_filters = true;
		}

		/**
		 * Support `fields` query var.
		 */
		if ( isset( $query_vars['fields'] ) && 'all' !== $query_vars['fields'] && 'all_with_meta' !== $query_vars['fields'] ) {
			$fields      = (array) $query_vars['fields'];
			$id_position = array_search( 'id', $fields, true );
			if ( false !== $id_position ) {
				$fields[ $id_position ] = 'ID';
			}
			$formatted_args['_source'] = [
				'includes' => $fields,
			];
		}

		/**
		 * Support `nicename` query var
		 */
		if ( ! empty( $query_vars['nicename'] ) ) {
			$filter['bool']['must'][] = array(
				'terms' => array(
					'user_nicename' => [
						$query_vars['nicename'],
					],
				),
			);

			$use_filters = true;
		}

		/**
		 * Support `nicename` query var
		 */
		if ( ! empty( $query_vars['nicename__not_in'] ) ) {
			$filter['bool']['must'][] = [
				'bool' => [
					'must_not' => [
						[
							'terms' => [
								'user_nicename' => (array) $query_vars['nicename__not_in'],
							],
						],
					],
				],
			];

			$use_filters = true;
		}

		/**
		 * Support `nicename__in` query var
		 */
		if ( ! empty( $query_vars['nicename__in'] ) ) {
			$filter['bool']['must'][] = array(
				'terms' => array(
					'user_nicename' => (array) $query_vars['nicename__in'],
				),
			);

			$use_filters = true;
		}

		/**
		 * Support `login` query var
		 */
		if ( ! empty( $query_vars['login'] ) ) {
			$filter['bool']['must'][] = array(
				'terms' => array(
					'user_login.raw' => [
						$query_vars['login'],
					],
				),
			);

			$use_filters = true;
		}

		/**
		 * Support `login__in` query var
		 */
		if ( ! empty( $query_vars['login__in'] ) ) {
			$filter['bool']['must'][] = array(
				'terms' => array(
					'user_login.raw' => (array) $query_vars['login__in'],
				),
			);

			$use_filters = true;
		}

		/**
		 * Support `login__not_in` query var
		 */
		if ( ! empty( $query_vars['login__not_in'] ) ) {
			$filter['bool']['must'][] = [
				'bool' => [
					'must_not' => [
						[
							'terms' => [
								'user_login.raw' => (array) $query_vars['login__not_in'],
							],
						],
					],
				],
			];

			$use_filters = true;
		}

		/**
		 * Handle `offset` and `paged` query vars. Paged takes priority if both are set.
		 */
		if ( isset( $query_vars['offset'] ) ) {
			$formatted_args['from'] = (int) $query_vars['offset'];
		}

		if ( isset( $query_vars['paged'] ) && $query_vars['paged'] > 1 ) {
			$formatted_args['from'] = $number * ( $query_vars['paged'] - 1 );
		}

		/**
		 * Support `include` parameter
		 */
		if ( ! empty( $query_vars['include'] ) ) {
			$filter['bool']['must'][] = [
				'bool' => [
					'must' => [
						'terms' => [
							'ID' => array_values( (array) $query_vars['include'] ),
						],
					],
				],
			];

			$use_filters = true;
		}

		/**
		 * Support `exclude` parameter
		 */
		if ( ! empty( $query_vars['exclude'] ) ) {
			$filter['bool']['must'][] = [
				'bool' => [
					'must_not' => [
						'terms' => [
							'ID' => array_values( (array) $query_vars['exclude'] ),
						],
					],
				],
			];

			$use_filters = true;
		}

		/**
		 * `who`, `has_published_posts`, and the `capability` arguments are not supported:
		 * queries using them do not get here. See `get_unsupported_query_args()`.
		 */

		/**
		 * Handle `search` query_var
		 */
		if ( ! empty( $query_vars['search'] ) ) {

			/**
			 * Remove *'s from beginning and end of user search string'
			 *
			 * @hook ep_user_search_remove_wildcards
			 * @param {boolean} $remove     True to remove
			 * @param {array}   $query      Current query
			 * @param {array}   $query_vars Query variables
			 * @since 2.1.0
			 * @return  {boolean}
			 */
			if ( apply_filters( 'ep_user_search_remove_wildcards', true, $query, $query_vars ) ) {
				$query_vars['search'] = trim( $query_vars['search'], '*' );
			}

			$search_fields = ( ! empty( $query_vars['search_columns'] ) ) ? $query_vars['search_columns'] : [];

			if ( ! empty( $query_vars['search_fields'] ) ) {
				$search_fields = array_merge( $search_fields, $query_vars['search_fields'] );
			}

			/**
			 * Handle `search_fields` query var and `search_columns`. search_columns is a bit too
			 * simplistic for our needs since we want to be able to search meta too. We just merge
			 * search columns into search_fields. search_fields overwrites search_columns.
			 */
			if ( ! empty( $search_fields ) ) {
				$prepared_search_fields = [];

				// WP_User_Query uses shortened column names so we need to expand those.
				if ( ! empty( $search_fields['login'] ) ) {
					$prepared_search_fields['user_login'] = $search_fields['login'];

					unset( $search_fields['login'] );
				}

				if ( ! empty( $search_fields['url'] ) ) {
					$prepared_search_fields['user_url'] = $search_fields['url'];

					unset( $search_fields['url'] );
				}

				if ( ! empty( $search_fields['nicename'] ) ) {
					$prepared_search_fields['user_nicename'] = $search_fields['nicename'];

					unset( $search_fields['nicename'] );
				}

				if ( ! empty( $search_fields['email'] ) ) {
					$prepared_search_fields['user_email'] = $search_fields['email'];

					unset( $search_fields['email'] );
				}

				if ( ! empty( $search_fields['meta'] ) ) {
					$metas = (array) $search_fields['meta'];

					foreach ( $metas as $meta ) {
						$prepared_search_fields[] = 'meta.' . $meta . '.value';
					}

					unset( $search_fields['meta'] );
				}

				$prepared_search_fields = array_merge( $search_fields, $prepared_search_fields );
			} else {
				$prepared_search_fields = [
					'user_login',
					'user_nicename',
					'display_name',
					'user_url',
					'user_email',
					'meta.first_name',
					'meta.last_name',
					'meta.nickname',
				];
			}

			/**
			 * Filter search fields in user query
			 *
			 * @hook ep_user_search_fields
			 * @param {array} $prepared_search_fields Prepared search fields
			 * @param {array} $query_vars             Query variables
			 * @since 2.1.0
			 * @return {array} Search fields
			 */
			$prepared_search_fields = apply_filters( 'ep_user_search_fields', $prepared_search_fields, $query_vars );

			add_filter( 'ep_user_formatted_args_query', [ $this, 'require_all_url_search_terms' ], 5, 3 );

			/*
			 * `ID` is a number in the index, and a text match on it makes Elasticsearch refuse
			 * the whole query. As WordPress does, search it for the exact number only.
			 */
			$text_search_fields = array_filter(
				$prepared_search_fields,
				static function ( $field ) {
					return 'ID' !== $field;
				}
			);
			$search_by_id       = count( $text_search_fields ) !== count( $prepared_search_fields );
			$id_query           = [];

			if ( $search_by_id && ctype_digit( (string) $query_vars['search'] ) ) {
				$id_query = [
					'term' => [
						'ID' => (int) $query_vars['search'],
					],
				];
			}

			$text_query = [];

			if ( ! empty( $text_search_fields ) ) {
				$text_search_fields = $search_by_id ? array_values( $text_search_fields ) : $prepared_search_fields;
				$search_algorithm   = $this->get_search_algorithm( $query_vars['search'], $text_search_fields, $query_vars );
				$text_query         = $search_algorithm->get_query( 'user', $query_vars['search'], $text_search_fields, $query_vars );
			}

			if ( $text_query && $id_query ) {
				$formatted_args['query'] = [
					'bool' => [
						'should'               => [ $text_query, $id_query ],
						'minimum_should_match' => 1,
					],
				];
			} elseif ( $text_query ) {
				$formatted_args['query'] = $text_query;
			} elseif ( $id_query ) {
				$formatted_args['query'] = $id_query;
			} else {
				// Only `ID` to search in, and the search is not a number: no user matches.
				$formatted_args['query'] = [
					'bool' => [
						'must_not' => [
							[
								'match_all' => [ 'boost' => 1 ],
							],
						],
					],
				];
			}
		} else {
			$formatted_args['query']['match_all'] = [
				'boost' => 1,
			];
		}

		if ( $use_filters ) {
			$formatted_args['post_filter'] = $filter;
		}

		/**
		 * Handle order and orderby
		 */
		if ( ! empty( $query_vars['order'] ) ) {
			$order = trim( strtolower( $query_vars['order'] ) );
		} else {
			$order = 'desc';
		}

		if ( empty( $query_vars['orderby'] ) && ( ! isset( $query_vars['search'] ) || '' === $query_vars['search'] ) ) {
			$query_vars['orderby'] = 'user_login';
		}

		// Set sort type.
		if ( ! empty( $query_vars['orderby'] ) ) {
			$formatted_args['sort'] = $this->parse_orderby( $query_vars['orderby'], $order, $query_vars );
		} else {
			// Default sort is to use the score (based on relevance).
			$formatted_args['sort'] = array(
				array(
					'_score' => array(
						'order' => $order,
					),
				),
			);
		}

		/**
		 * Filter formatted Elasticsearch user query (entire query)
		 *
		 * @hook ep_user_formatted_args_query
		 * @param {array} $formatted_args Formatted Elasticsearch query
		 * @param {array} $query_vars     Query variables
		 * @param {array} $query          Query part
		 * @since 2.1.0
		 * @return  {array} New query
		 */
		return apply_filters( 'ep_user_formatted_args', $formatted_args, $query_vars, $query );
	}

	/**
	 * Require all terms of a URL or domain search to match.
	 *
	 * The analyzer splits `https://example.com/docs` into the terms `https`, `example.com`, and `docs`.
	 * With the default `or` operator, any user whose website shares only `https` or `docs`
	 * would match. Requiring all terms keeps fuzziness and scoring, but drops those users.
	 *
	 * Runs early on `ep_user_formatted_args_query`, so later callbacks can still change it.
	 *
	 * @since 2.6.0
	 * @param array  $query       Elasticsearch query
	 * @param array  $query_vars  Query variables
	 * @param string $search_text Search text
	 * @return array
	 */
	public function require_all_url_search_terms( $query, $query_vars, $search_text ) {
		if ( ! $this->is_url_search( (string) $search_text ) || empty( $query['bool']['should'] ) || ! is_array( $query['bool']['should'] ) ) {
			return $query;
		}

		foreach ( $query['bool']['should'] as &$clause ) {
			if ( ! isset( $clause['multi_match'] ) || isset( $clause['multi_match']['operator'] ) ) {
				continue;
			}

			if ( in_array( $clause['multi_match']['type'] ?? '', [ 'phrase', 'phrase_prefix' ], true ) ) {
				continue;
			}

			$clause['multi_match']['operator'] = 'and';
		}
		unset( $clause );

		return $query;
	}

	/**
	 * Whether a search looks like a URL or a domain.
	 *
	 * Matches `http(s)://` URLs and bare hosts like `example.com` or `www.example.com/path`.
	 * Whitespace and `*` around the search are ignored.
	 *
	 * @since 2.6.0
	 * @param string $search_text Search text
	 * @return bool
	 */
	protected function is_url_search( string $search_text ): bool {
		$search_text = trim( $search_text, " \t\n\r\0\x0B*" );

		return 1 === preg_match( '~^(?:https?://\S+|(?:[\p{L}\p{N}-]+\.)+\p{L}{2,}(?:[:/?#]\S*)?)$~iu', $search_text );
	}

	/**
	 * Convert the alias to a properly-prefixed sort value.
	 *
	 * @param string $orderby Orderby query var
	 * @param string $default_order Order direction
	 * @param array  $query_vars Query vars
	 * @return array
	 */
	public function parse_orderby( $orderby, $default_order, $query_vars ) {
		/**
		 * More params to support
		 *
		 * @todo  Need to support:
		 *
		 * include
		 * login__in
		 * nicename__in
		 * post_count
		 */

		if ( ! is_array( $orderby ) ) {
			$orderby = explode( ' ', $orderby );
		}

		$from_to = [
			'relevance'     => '_score',
			'user_login'    => 'user_login.raw',
			'login'         => 'user_login.raw',
			'id'            => 'ID',
			'display_name'  => 'display_name.sortable',
			'name'          => 'display_name.sortable',
			'nicename'      => 'user_nicename.raw',
			'user_nicename' => 'user_nicename.raw',
			'user_email'    => 'user_email.raw',
			'email'         => 'user_email.raw',
			'user_url'      => 'user_url.raw',
			'url'           => 'user_url.raw',
			'registered'    => 'user_registered',
		];

		$sort = [];

		if ( empty( $orderby ) ) {
			return $sort;
		}

		$unsupported_clauses = [ 'rand', 'include', 'login__in', 'nicename__in', 'post_count' ];

		foreach ( $orderby as $key => $value ) {
			if ( is_string( $key ) ) {
				$orderby_clause = $key;
				$order          = $value;
			} else {
				$orderby_clause = $value;
				$order          = $default_order;
			}

			if ( empty( $orderby_clause ) || in_array( $orderby_clause, $unsupported_clauses, true ) ) {
				continue;
			}

			if ( in_array( $orderby_clause, [ 'meta_value', 'meta_value_num' ], true ) ) {
				if ( empty( $query_vars['meta_key'] ) ) {
					continue;
				} else {
					/*
					 * Fixing a false alarm of PHPCS
					 * phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_value
					 */
					$from_to['meta_value'] = 'meta.' . $query_vars['meta_key'] . '.raw';
					// phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_value

					$from_to['meta_value_num'] = 'meta.' . $query_vars['meta_key'] . '.long';
				}
			}

			$orderby_clause = $from_to[ $orderby_clause ] ?? $orderby_clause;

			$sort[] = array(
				$orderby_clause => array(
					'order' => $order,
				),
			);
		}

		return $sort;
	}

	/**
	 * Query DB for users
	 *
	 * @param array $args Query arguments
	 * @return array
	 */
	public function query_db( $args ) {
		global $wpdb;

		$defaults = [
			'number'                          => 350,
			'offset'                          => 0,
			'orderby'                         => 'ID',
			'order'                           => 'desc',
			'ep_indexing_advanced_pagination' => true,
		];

		if ( isset( $args['per_page'] ) ) {
			$args['number'] = $args['per_page'];
		}

		/**
		 * Filter query database arguments for user indexable
		 *
		 * @hook ep_user_query_db_args
		 * @param {array} $args Database query arguments
		 * @since 2.1.0
		 * @return {array} New arguments
		 */
		$args = apply_filters( 'ep_user_query_db_args', wp_parse_args( $args, $defaults ) );

		$args['order'] = trim( strtolower( $args['order'] ) );

		if ( ! in_array( $args['order'], [ 'asc', 'desc' ], true ) ) {
			$args['order'] = 'desc';
		}

		/**
		 * Filter to short-circuit user DB query.
		 *
		 * @hook ep_user_pre_query_db_results
		 * @param {null|array} $results Return null to run the default query, or an array with results to short-circuit
		 * @param {array} $args Query arguments
		 * @since 2.5.0
		 * @return {null|array} Query results or null
		 */
		$results = apply_filters( 'ep_user_pre_query_db_results', null, $args );
		if ( null !== $results ) {
			return $results;
		}

		$orderby_args = sanitize_sql_orderby( "{$args['orderby']} {$args['order']}" );
		$orderby      = $orderby_args ? sprintf( 'ORDER BY %s', $orderby_args ) : '';

		// Construct WHERE clause based on include and exclude parameters
		$where = [];

		if ( ! empty( $args['include'] ) ) {
			$include_ids = implode( ',', array_map( 'absint', (array) $args['include'] ) );
			$where[]     = "ID IN ($include_ids)";
		}

		if ( ! empty( $args['exclude'] ) ) {
			$exclude_ids = implode( ',', array_map( 'absint', (array) $args['exclude'] ) );
			$where[]     = "ID NOT IN ($exclude_ids)";
		}

		// Disable advanced pagination if we're targeting specific users or using offset
		if ( isset( $args['include'] ) || isset( $args['exclude'] ) || 0 < $args['offset'] ) {
			$args['ep_indexing_advanced_pagination'] = false;
		}

		$where_clause = ! empty( $where ) ? 'WHERE ' . implode( ' AND ', $where ) : '';

		if ( $args['ep_indexing_advanced_pagination'] ) {
			$requested_lower_limit_id = $args['ep_indexing_lower_limit_object_id'] ?? 0;
			$requested_upper_limit_id = $args['ep_indexing_upper_limit_object_id'] ?? PHP_INT_MAX;
			$last_processed_id        = $args['ep_indexing_last_processed_object_id'] ?? null;

			// On the first loop we begin with the requested upper limit ID
			// For subsequent loops, use the last processed ID to paginate
			$upper_limit_range_id = is_numeric( $last_processed_id ) ? $last_processed_id - 1 : $requested_upper_limit_id;

			$range = [
				'upper_limit' => "{$wpdb->users}.ID <= {$upper_limit_range_id}",
				'lower_limit' => "{$wpdb->users}.ID >= {$requested_lower_limit_id}",
			];

			$where        = array_merge( $where, $range );
			$where_clause = 'WHERE ' . implode( ' AND ', $where );

			/**
			 * WP_User_Query doesn't let us get users across all blogs easily. This is the best
			 * way to do that.
			 */
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			$sql = $wpdb->prepare(
				"SELECT ID FROM {$wpdb->users} {$where_clause} {$orderby} LIMIT %d, %d",
				(int) $args['offset'],
				(int) $args['number']
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery

			/**
			 * Filter user indexable DB query SQL.
			 *
			 * @hook ep_user_query_db_sql
			 * @param {string} $sql The SQL query to be executed
			 * @param {array} $args Query arguments
			 * @since 2.5.0
			 * @return {string} Modified SQL query
			 */
			$sql = apply_filters( 'ep_user_query_db_sql', $sql, $args );

			// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$objects = $wpdb->get_results( $sql );
			// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared

			$total_objects = $this->get_total_objects_for_query( $args );
		} else {

			/**
			 * WP_User_Query doesn't let us get users across all blogs easily. This is the best
			 * way to do that.
			 */
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			$sql = $wpdb->prepare(
				"SELECT SQL_CALC_FOUND_ROWS ID FROM {$wpdb->users} {$where_clause} {$orderby} LIMIT %d, %d",
				(int) $args['offset'],
				(int) $args['number']
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery

			/**
			 * Filter user indexable DB query SQL.
			 *
			 * @hook ep_user_query_db_sql
			 * @param {string} $sql The SQL query to be executed
			 * @param {array} $args Query arguments
			 * @since 2.5.0
			 * @return {string} Modified SQL query
			 */
			$sql = apply_filters( 'ep_user_query_db_sql', $sql, $args );

			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
			$objects = $wpdb->get_results( $sql );
			// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$total_objects = ( 0 === count( $objects ) ) ? 0 : (int) $wpdb->get_var( 'SELECT FOUND_ROWS()' );
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		}

		return [
			'objects'       => $objects,
			'total_objects' => $total_objects,
		];
	}

	/**
	 * Get total number of objects for a query
	 *
	 * @param array $query_args Query arguments
	 * @return int Total number of objects
	 * @since 2.5.0
	 */
	protected function get_total_objects_for_query( $query_args ) {
		global $wpdb;

		$normalized_query_args = array_merge(
			$query_args,
			[
				'offset' => 0,
				'paged'  => 1,
			]
		);

		$requested_lower_limit_id = $normalized_query_args['ep_indexing_lower_limit_object_id'] ?? 0;
		$requested_upper_limit_id = $normalized_query_args['ep_indexing_upper_limit_object_id'] ?? PHP_INT_MAX;

		$where = [];

		// Add ID range conditions
		$where['upper_limit'] = "{$wpdb->users}.ID <= " . absint( $requested_upper_limit_id );
		$where['lower_limit'] = "{$wpdb->users}.ID >= " . absint( $requested_lower_limit_id );

		// Include any additional where conditions from the original query
		if ( ! empty( $query_args['include'] ) ) {
			$include_ids = implode( ',', array_map( 'absint', (array) $query_args['include'] ) );
			$where[]     = "ID IN ($include_ids)";
		}

		if ( ! empty( $query_args['exclude'] ) ) {
			$exclude_ids = implode( ',', array_map( 'absint', (array) $query_args['exclude'] ) );
			$where[]     = "ID NOT IN ($exclude_ids)";
		}

		$where_clause = 'WHERE ' . implode( ' AND ', $where );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$sql = "SELECT COUNT(ID) FROM {$wpdb->users} {$where_clause}";

		/**
		 * Filter the SQL query used to count total user objects.
		 *
		 * @hook ep_user_query_db_count_objects_sql
		 * @param {string} $sql The SQL query to count user objects.
		 * @param {array} $normalized_query_args The normalized query arguments.
		 * @since 2.5.0
		 * @return {string} Modified SQL query
		 */
		$sql = apply_filters( 'ep_user_query_db_count_objects_sql', $sql, $normalized_query_args );

		$total_objects = (int) $wpdb->get_var( $sql );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared

		return $total_objects;
	}

	/**
	 * Generate the mapping array
	 *
	 * @return array
	 */
	public function generate_mapping() {
		$es_version = Elasticsearch::factory()->get_elasticsearch_version();
		if ( empty( $es_version ) ) {
			/**
			 * Filter fallback Elasticsearch version
			 *
			 * @since 2.1.0
			 * @hook ep_fallback_elasticsearch_version
			 * @param {string} $version Fall back Elasticsearch version
			 * @return {string} New version
			 */
			$es_version = apply_filters( 'ep_fallback_elasticsearch_version', '2.0' );
		}

		$mapping_file = 'initial.php';

		if ( version_compare( $es_version, '7.0', '>=' ) ) {
			$mapping_file = '7-0.php';
		}

		/**
		 * Filter user indexable mapping file
		 *
		 * @hook ep_user_mapping_file
		 * @param {string} $file Path to file
		 * @since 2.1.0
		 * @return {string} New file path
		 */
		$mapping = require apply_filters( 'ep_user_mapping_file', __DIR__ . '/../../../mappings/user/' . $mapping_file );

		/**
		 * Filter user indexable mapping
		 *
		 * @hook ep_user_mapping
		 * @param {array} $mapping Mapping
		 * @since 2.1.0
		 * @return {array} New mapping
		 */
		$mapping = apply_filters( 'ep_user_mapping', $mapping );

		return $mapping;
	}

	/**
	 * Prepare a user document for indexing
	 *
	 * @param  int $user_id User id
	 * @return array
	 */
	public function prepare_document( $user_id ) {
		$user = get_user_by( 'ID', $user_id );

		if ( empty( $user ) ) {
			return false;
		}

		$user_args = [
			'ID'              => $user_id,
			'user_login'      => $user->user_login,
			'user_email'      => $user->user_email,
			'user_nicename'   => $user->user_nicename,
			'spam'            => $user->spam,
			'deleted'         => $user->deleted,
			'user_status'     => $user->user_status,
			'display_name'    => $user->display_name,
			'user_registered' => $user->user_registered,
			'user_url'        => $user->user_url,
			'capabilities'    => $this->prepare_capabilities( $user_id ),
			'meta'            => $this->prepare_meta_types( $this->prepare_meta( $user_id ) ),
		];

		/**
		 * Filter prepared user document before index
		 *
		 * @hook ep_user_sync_args
		 * @param {array} $user_args Document
		 * @param {int}   $user_id   User ID
		 * @since 2.1.0
		 * @return {array} New document
		 */
		$user_args = apply_filters( 'ep_user_sync_args', $user_args, $user_id );

		return $user_args;
	}

	/**
	 * Prepare capabilities for indexing
	 *
	 * @param int $user_id User ID
	 * @return array
	 */
	public function prepare_capabilities( $user_id ) {
		global $wpdb;

		if ( defined( 'EP_IS_NETWORK' ) && EP_IS_NETWORK ) {
			$sites = Utils\get_sites();
		} else {
			$sites = [
				[
					'blog_id' => (int) get_current_blog_id(),
				],
			];
		}

		$prepared_roles = [];

		foreach ( $sites as $site ) {
			$roles = (array) get_user_meta( $user_id, $wpdb->get_blog_prefix( $site['blog_id'] ) . 'capabilities', true );

			if ( ! empty( $roles ) ) {
				$prepared_roles[ (int) $site['blog_id'] ] = [
					'roles' => array_keys( (array) $roles ),
				];
			}
		}

		return $prepared_roles;
	}

	/**
	 * Prepare meta to send to ES
	 *
	 * @param int $user_id User id
	 * @return array
	 */
	public function prepare_meta( $user_id ) {
		/**
		 * Filter pre-prepare meta for a user
		 *
		 * @hook ep_prepare_user_meta_data
		 * @since 2.1.0
		 * @param {array} $meta Meta data
		 * @param {int} $user_id User ID
		 * @return {array} New meta
		 */
		$meta = apply_filters( 'ep_prepare_user_meta_data', (array) get_user_meta( $user_id ), $user_id );

		if ( empty( $meta ) ) {
			/**
			 * Filter final list of prepared user meta.
			 *
			 * @hook ep_prepared_user_meta
			 * @param {array} $prepared_meta Prepared meta
			 * @param {integer} $user_id User ID
			 * @since 2.1.0
			 * @return {array} Prepared meta
			 */
			return apply_filters( 'ep_prepared_user_meta', [], $user_id );
		}

		$prepared_meta = [];

		/**
		 * Filter indexable private meta for users
		 *
		 * @hook ep_prepare_user_meta_allowed_protected_keys
		 * @param {array} $meta    Meta keys
		 * @param {int}   $user_id User ID
		 * @since 2.1.0
		 * @return {array} New meta array
		 */
		$allowed_protected_keys = apply_filters( 'ep_prepare_user_meta_allowed_protected_keys', [], $user_id );

		/**
		 * Filter out excluded indexable public meta keys for users
		 *
		 * @hook ep_prepare_user_meta_excluded_public_keys
		 * @param {array} $meta    Meta keys
		 * @param {int}   $user_id User ID
		 * @since 2.1.0
		 * @return {array} New meta array
		 */
		$excluded_public_keys = apply_filters(
			'ep_prepare_user_meta_excluded_public_keys',
			[
				'session_tokens',
			],
			$user_id
		);

		foreach ( $meta as $key => $value ) {

			$allow_index = false;

			if ( is_protected_meta( $key ) ) {

				if ( true === $allowed_protected_keys || in_array( $key, $allowed_protected_keys, true ) ) {
					$allow_index = true;
				}
			} elseif ( true !== $excluded_public_keys && ! in_array( $key, $excluded_public_keys, true ) ) {

				$allow_index = true;
			}

			/**
			 * Filter whether to whitelist a specific user meta key
			 *
			 * @hookep_prepare_user_meta_whitelist_key
			 * @param {bool}   $index   True to force index
			 * @param {string} $key     User meta key
			 * @param {int}    $user_id User ID
			 * @since 2.1.0
			 * @return  {bool} New index value
			 */
			if ( true === $allow_index || apply_filters( 'ep_prepare_user_meta_whitelist_key', false, $key, $user_id ) ) {
				$prepared_meta[ $key ] = maybe_unserialize( $value );
			}
		}

		/**
		 * Filter final list of prepared user meta.
		 *
		 * @hook ep_prepared_user_meta
		 * @param {array}   $prepared_meta Prepared meta
		 * @param {integer} $user_id       User ID
		 * @since 2.1.0
		 * @return {array} Prepared meta
		 */
		return apply_filters( 'ep_prepared_user_meta', $prepared_meta, $user_id );
	}
}
