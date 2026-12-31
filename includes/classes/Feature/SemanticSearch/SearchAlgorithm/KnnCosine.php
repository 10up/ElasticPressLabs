<?php
/**
 * kNN search algorithm
 *
 * @since 2.4.0
 * @package elasticpress
 */

namespace ElasticPressLabs\Feature\SemanticSearch\SearchAlgorithm;

if ( ! defined( 'ABSPATH' ) ) {
	// @codeCoverageIgnoreStart
	exit; // Exit if accessed directly.
	// @codeCoverageIgnoreEnd
}

/**
 * kNN search algorithm class.
 */
class KnnCosine extends SearchAlgorithm {
	/**
	 * Search algorithm slug.
	 *
	 * @return string
	 */
	public function get_slug(): string {
		return 'knn_cosine';
	}

	/**
	 * Search algorithm name.
	 *
	 * @return string
	 */
	public function get_name(): string {
		return esc_html__( 'kNN Cosine', 'elasticpress-labs' );
	}

	/**
	 * Search algorithm description.
	 *
	 * @return string
	 */
	public function get_description(): string {
		return esc_html__( 'Search using Elasticsearch kNN Cosine.', 'elasticpress-labs' );
	}

	/**
	 * Return the whole ES query
	 *
	 * @param array     $formatted_args Formatted Elasticsearch query
	 * @param array     $args           The WP_Query variables
	 * @param \WP_Query $query          The WP_Query object
	 * @return array
	 */
	public function get_es_query( $formatted_args, $args, $query ): array {
		if ( ! $query->is_search() ) {
			return $formatted_args;
		}

		$query_embedding = $this->get_search_term_vector( $args, $query->query_vars['s'] );
		if ( empty( $query_embedding ) ) {
			return $formatted_args;
		}

		$semantic_search_feature = \ElasticPress\Features::factory()->get_registered_feature( 'semantic_search' );

		return [
			'from'        => $formatted_args['from'],
			'size'        => $formatted_args['size'],
			'post_filter' => $formatted_args['post_filter'],
			'min_score'   => $semantic_search_feature->get_min_score(),
			'query'       => [
				'bool' => [
					'must' => [
						[
							'nested' => [
								'path'       => 'chunks',
								// Score posts by their best chunk, as the kNN algorithm does.
								'score_mode' => 'max',
								'inner_hits' => $this->get_chunks_inner_hits(),
								'query'      => [
									'script_score' => [
										'query'  => [
											'match_all' => (object) [],
										],
										'script' => [
											// Same 0 to 1 scale as the kNN algorithm, so the minimum score means the same in both.
											'source' => '(cosineSimilarity(params.query_vector, "chunks.vector") + 1.0) / 2',
											'params' => [
												'query_vector' => $query_embedding,
											],
										],
									],
								],
							],
						],
					],
				],
			],
		];
	}
}
