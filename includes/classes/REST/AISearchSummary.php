<?php
/**
 * AI Search Summary REST API Controller.
 *
 * @since 2.4.0
 * @package ElasticPressLabs
 */

namespace ElasticPressLabs\REST;

use ElasticPressLabs\Feature\AISearchSummary as AISearchSummaryFeature;

/**
 * AI Search Summary REST API controller class.
 */
class AISearchSummary {
	/**
	 * The AISearchSummaryFeature instance.
	 *
	 * @var AISearchSummaryFeature
	 */
	protected $feature;

	/**
	 * Class constructor
	 *
	 * @param AISearchSummaryFeature $feature The feature instance.
	 */
	public function __construct( AISearchSummaryFeature $feature ) {
		$this->feature = $feature;
	}

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		register_rest_route(
			'elasticpress-labs/v1',
			'ai-search-summary',
			[
				'callback'            => [ $this, 'get_ai_search_summary_response' ],
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'args'                => [
					'search_query' => [
						'description'       => __( 'The search query.', 'elasticpress-labs' ),
						'type'              => 'string',
						'maxLength'         => $this->get_max_search_term_length(),
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => 'sanitize_text_field',
					],
				],
			],
		);
	}

	/**
	 * The maximum length of the search term, in characters.
	 *
	 * @since 2.6.0
	 * @return int
	 */
	protected function get_max_search_term_length(): int {
		/**
		 * Filters the maximum length of the search term the AI Search Summary endpoint accepts.
		 *
		 * The whole term is sent to the AI service. WordPress itself does not search for terms
		 * longer than 1600 characters: with a higher limit, those get a summary of no posts.
		 *
		 * @since 2.6.0
		 * @hook ep_ai_search_summary_max_search_term_length
		 * @param {int} $length Maximum length, in characters. Default 1600.
		 * @return {int} New maximum length.
		 */
		return max( 1, (int) apply_filters( 'ep_ai_search_summary_max_search_term_length', 1600 ) );
	}

	/**
	 * Get the AI response for a given query.
	 *
	 * @since 2.4.0, 2.6.0 a reply that is not in the expected format is an error.
	 * @param \WP_REST_Request $request Full details about the request.
	 * @return object|\WP_Error
	 */
	public function get_ai_search_summary_response( \WP_REST_Request $request ) {
		$ai_response = $this->feature->get_ai_response( $request['search_query'] );

		if ( is_wp_error( $ai_response ) ) {
			return [
				'class' => str_replace( '_', '-', $ai_response->get_error_code() ),
				'html'  => $ai_response->get_error_message(),
			];
		}

		$html = $this->format_response( $ai_response );

		// The model answered, but not with something that can be shown.
		if ( '' === $html && '' !== trim( (string) $ai_response ) ) {
			return [
				'class' => 'ep-ai-search-summary-unformatted-response',
				'html'  => esc_html__( 'An error occurred. Try again later.', 'elasticpress-labs' ),
			];
		}

		return [
			'class' => 'ep-ai-search-summary-success',
			'html'  => $html,
		];
	}

	/**
	 * Sanitize vectors array.
	 *
	 * @param array $vectors_array Array to be sanitized
	 * @return array
	 */
	public function sanitize_vectors_array( array $vectors_array ): array {
		return array_map( 'floatval', $vectors_array );
	}

	/**
	 * Formats the AI response into a string.
	 *
	 * The reply is written by a model that reads the search term and the content of the posts,
	 * so it is never trusted: only a reply in the expected format is used, its HTML is reduced
	 * to formatting tags and links to this site, and its references are only kept when they are
	 * posts of this site.
	 *
	 * @since 2.4.0, 2.6.0 a reply that is not in the expected format gives an empty string.
	 * @param mixed $ai_response The AI response data to be formatted.
	 * @return string The formatted response as a string.
	 */
	protected function format_response( $ai_response ): string {
		$html = '';
		$data = $this->decode_response( $ai_response );

		if ( null !== $data ) {
			$html       = $this->sanitize_response_html( str_replace( '\\\\', '\\', $data['response'] ) );
			$references = $this->get_references( $data['references'] ?? [] );

			if ( ! empty( $references ) ) {
				$html .= '<div class="ep-ai-search-summary--references">';
				$html .= '<p>' . esc_html__( 'Sources:', 'elasticpress-labs' ) . '</p>';
				$html .= '<ul>';
				foreach ( $references as $reference ) {
					$html .= '<li>';
					$html .= '<a href="' . esc_url( $reference['url'] ) . '" target="_blank" rel="noopener noreferrer">';
					$html .= esc_html( $reference['title'] );
					$html .= '</a>';
					$html .= '</li>';
				}
				$html .= '</ul>';
				$html .= '</div>';
			}
		}

		/**
		 * Filters the formatted HTML response generated from the AI response.
		 *
		 * The value returned is sent to the browser as it is, and displayed as HTML.
		 *
		 * @since 2.5.0
		 * @hook ep_ai_search_summary_formatted_response
		 * @param {string} $html        The formatted HTML response.
		 * @param {mixed}  $ai_response The raw AI response data.
		 * @return {string} Filtered HTML response.
		 */
		return (string) apply_filters( 'ep_ai_search_summary_formatted_response', $html, $ai_response );
	}

	/**
	 * Read the reply of the model: a JSON object with a `response` string and, optionally,
	 * a `references` list. Anything else is not used.
	 *
	 * @since 2.6.0
	 * @param mixed $ai_response The AI response data.
	 * @return array|null The decoded reply, or null when it is not in the expected format.
	 */
	protected function decode_response( $ai_response ): ?array {
		if ( ! is_string( $ai_response ) ) {
			return null;
		}

		$ai_response = trim( $ai_response );

		// Models often wrap JSON in a Markdown code fence, even when told not to.
		if ( preg_match( '/^```[a-z]*\s*(.*?)\s*```$/is', $ai_response, $matches ) ) {
			$ai_response = $matches[1];
		}

		$data = json_decode( trim( $ai_response, "'" ), true );

		if ( ! is_array( $data ) || ! isset( $data['response'] ) || ! is_string( $data['response'] ) ) {
			return null;
		}

		return $data;
	}

	/**
	 * Keep only formatting tags and links to this site in the HTML written by the model.
	 *
	 * @since 2.6.0
	 * @param string $html HTML written by the model.
	 * @return string
	 */
	protected function sanitize_response_html( string $html ): string {
		$text_attributes = [ 'class' => true ];

		$allowed_html = [
			'a'          => [
				'href'  => true,
				'title' => true,
			],
			'b'          => [],
			'blockquote' => [],
			'br'         => [],
			'code'       => [],
			'div'        => $text_attributes,
			'em'         => [],
			'h2'         => [],
			'h3'         => [],
			'h4'         => [],
			'h5'         => [],
			'h6'         => [],
			'i'          => [],
			'li'         => [],
			'ol'         => [],
			'p'          => $text_attributes,
			'pre'        => [],
			'span'       => $text_attributes,
			'strong'     => [],
			'table'      => [],
			'tbody'      => [],
			'td'         => [],
			'th'         => [],
			'thead'      => [],
			'tr'         => [],
			'u'          => [],
			'ul'         => [],
		];

		/**
		 * Filters the HTML tags and attributes kept in the AI Search Summary.
		 *
		 * The summary is written by a model that reads the search term and the content of the
		 * posts. Tags that load something (images, frames, forms) let that text decide what the
		 * visitor's browser requests.
		 *
		 * @since 2.6.0
		 * @hook ep_ai_search_summary_allowed_html
		 * @param {array} $allowed_html Tags and attributes, as wp_kses() expects them.
		 * @return {array} New tags and attributes.
		 */
		$allowed_html = (array) apply_filters( 'ep_ai_search_summary_allowed_html', $allowed_html );

		// wp_kses() removes these tags but keeps what is inside them.
		$html = (string) preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', $html );
		$html = wp_kses( $html, $allowed_html, [ 'http', 'https' ] );

		$processor = new \WP_HTML_Tag_Processor( $html );

		while ( $processor->next_tag( 'a' ) ) {
			$url = $processor->get_attribute( 'href' );

			if ( is_string( $url ) && ! $this->is_link_allowed( $url ) ) {
				$processor->remove_attribute( 'href' );
			}
		}

		return $processor->get_updated_html();
	}

	/**
	 * Whether a link written by the model is kept: by default, only links to this site.
	 *
	 * @since 2.6.0
	 * @param string $url URL of the link.
	 * @return bool
	 */
	protected function is_link_allowed( string $url ): bool {
		$url     = trim( $url );
		$host    = wp_parse_url( $url, PHP_URL_HOST );
		$allowed = is_string( $host )
			? strtolower( $host ) === strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) )
			// A path on this site. `//example.com` has a host, and never gets here.
			: 0 === strpos( $url, '/' );

		/**
		 * Filters whether a link written by the model is kept in the AI Search Summary.
		 *
		 * @since 2.6.0
		 * @hook ep_ai_search_summary_is_link_allowed
		 * @param {bool}   $allowed Whether the link is kept. By default, only links to this site.
		 * @param {string} $url     URL of the link.
		 * @return {bool} New value.
		 */
		return (bool) apply_filters( 'ep_ai_search_summary_is_link_allowed', $allowed, $url );
	}

	/**
	 * The references to list under the summary: the ones that are posts of this site anyone
	 * can view. Their URL and title come from the post, not from the model.
	 *
	 * @since 2.6.0
	 * @param mixed $references References written by the model.
	 * @return array[] `url` and `title` per reference.
	 */
	protected function get_references( $references ): array {
		$posts = [];

		foreach ( is_array( $references ) ? $references : [] as $reference ) {
			$url = is_array( $reference ) ? ( $reference['url'] ?? '' ) : '';

			if ( ! is_string( $url ) || '' === $url || ! $this->is_link_allowed( $url ) ) {
				continue;
			}

			$post = get_post( url_to_postid( $url ) );

			if ( ! $post || '' !== (string) $post->post_password || ! is_post_publicly_viewable( $post ) ) {
				continue;
			}

			$posts[ $post->ID ] = [
				'url'   => (string) get_permalink( $post ),
				'title' => wp_strip_all_tags( get_the_title( $post ) ),
			];
		}

		return array_values( $posts );
	}
}
