<?php
/**
 * Chat models REST controller.
 *
 * @since 2.6.0
 * @package ElasticPressLabs
 */

namespace ElasticPressLabs\REST;

use ElasticPressLabs\Feature\Chat\Models;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * `POST elasticpress-labs/v1/chat-models/refresh`: drop the cached list of models and ask the
 * AI providers again, for "Refresh models" on the Chat settings.
 */
class ChatModels {
	/**
	 * Register the route.
	 *
	 * @return void
	 */
	public function register_routes() {
		register_rest_route(
			'elasticpress-labs/v1',
			'chat-models/refresh',
			[
				'methods'             => 'POST',
				'callback'            => [ $this, 'refresh' ],
				'permission_callback' => [ $this, 'check_permission' ],
			]
		);
	}

	/**
	 * Only who can change ElasticPress settings.
	 *
	 * @return bool
	 */
	public function check_permission(): bool {
		return current_user_can( \ElasticPress\Utils\get_capability() );
	}

	/**
	 * Refresh the list.
	 *
	 * @return \WP_REST_Response `models` (value, label), `errors` (provider ID => message), and
	 *                           `message`, a line that says what was found.
	 */
	public function refresh() {
		$list   = Models::refresh();
		$models = array_map(
			static function ( $model ) {
				return [
					'value' => $model['value'],
					'label' => $model['label'],
				];
			},
			$list['models']
		);

		$message = sprintf(
			/* translators: %d: number of models */
			_n( 'Found %d model.', 'Found %d models.', count( $models ), 'elasticpress-labs' ),
			count( $models )
		);

		foreach ( $list['errors'] as $provider => $error ) {
			/* translators: 1: AI provider ID, 2: error message */
			$message .= ' ' . sprintf( __( 'The models of %1$s could not be loaded (%2$s).', 'elasticpress-labs' ), $provider, $error );
		}

		return rest_ensure_response(
			[
				'models'  => $models,
				'errors'  => (object) $list['errors'],
				'message' => $message,
			]
		);
	}
}
