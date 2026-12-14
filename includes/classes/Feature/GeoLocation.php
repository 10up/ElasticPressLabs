<?php
/**
 * Geo Location Feature
 *
 * @package ElasticPressLabs
 * @since 2.4.0
 */

namespace ElasticPressLabs\Feature;

use ElasticPress\Feature;
use ElasticPress\FeatureRequirementsStatus;
use ElasticPress\Features;
use ElasticPressLabs\Utils;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * GeoLocation feature.
 */
class GeoLocation extends Feature {
	/**
	 * Setting with the Places API the address search uses, named like Google names them:
	 * `legacy` (Places API (Legacy)) or `new` (Places API (New)). Without it, the search uses
	 * Places API (New). Only sites that had a key before Places API (New) have it.
	 *
	 * @since 2.6.0
	 */
	const PLACES_API_SETTING = 'google_maps_places_api';

	/**
	 * Places API (Legacy).
	 *
	 * @since 2.6.0
	 */
	const PLACES_API_LEGACY = 'legacy';

	/**
	 * Places API (New), the default.
	 *
	 * @since 2.6.0
	 */
	const PLACES_API_NEW = 'new';

	/**
	 * Field type of the Places API setting: the legacy checkbox and the key test button.
	 *
	 * @since 2.6.0
	 */
	const PLACES_API_FIELD_TYPE = 'ep_labs_geo_location_places_api';

	/**
	 * `admin-post.php` action of the page the key test runs in.
	 *
	 * @since 2.6.0
	 */
	const KEY_TEST_ACTION = 'ep_labs_geo_location_key_test';

	/**
	 * Key of the notice asking sites on Places API (Legacy) to move.
	 *
	 * @since 2.6.0
	 */
	const LEGACY_NOTICE = 'ep_labs_geo_location_places_api_legacy';

	/**
	 * Whether it is needed to get user coordinates or not.
	 *
	 * @var boolean
	 */
	protected $user_coordinates_needed = false;

	/**
	 * Initialize feature setting it's config
	 */
	public function __construct() {
		$this->slug = 'geo_location';

		$this->requires_install_reindex = true;

		$this->docs_url = 'https://www.elasticpress.io/documentation/article/geo-location-sorting-and-filtering-content-based-on-coordinates/';

		if ( ! defined( 'EP_VERSION' ) || version_compare( EP_VERSION, '5.2.0', '<' ) ) {
			$this->set_i18n_strings();
		}

		parent::__construct();
	}

	/**
	 * Sets i18n strings.
	 *
	 * @return void
	 */
	public function set_i18n_strings(): void {
		$this->title = esc_html__( 'Geo Location', 'elasticpress-labs' );

		$this->summary = sprintf(
			/* translators: %1$s and %2$s are the opening and closing <a> tags, respectively */
			__( 'Allow users to search for posts based on their location. %1$sLearn more about it.%2$s', 'elasticpress-labs' ),
			'<a href="' . esc_url( $this->docs_url ) . '">',
			'</a>',
		);
	}

	/**
	 * Set the `settings_schema` attribute
	 *
	 * @return void
	 */
	public function set_settings_schema(): void {
		$this->settings_schema = [
			[
				'default' => '',
				'help'    => __( 'Providing a Google Maps API key enables an autocomplete address field that automatically fetches the latitude and longitude. This key is visible to everyone who can edit posts, so restrict it in the Google Cloud console: limit it to the APIs this feature uses, and to your site\'s address as HTTP referrer.', 'elasticpress-labs' ),
				'key'     => 'google_maps_api_key',
				'label'   => __( 'Google Maps API Key', 'elasticpress-labs' ),
				'type'    => 'text',
			],
		];

		// The key test button, and the legacy checkbox for sites that have the setting.
		if ( self::is_places_api_field_supported() ) {
			$this->settings_schema[] = [
				'help'  => __( 'Use the previous address search instead of Places API (New). Requires Places API (Legacy) enabled for your project and allowed by your key.', 'elasticpress-labs' ),
				'key'   => self::PLACES_API_SETTING,
				'label' => __( 'Use the legacy Google Maps integration', 'elasticpress-labs' ),
				'type'  => self::PLACES_API_FIELD_TYPE,
			];
		}
	}

	/**
	 * Returns requirements status of feature
	 *
	 * Requires the search feature to be activated
	 *
	 * @return FeatureRequirementsStatus
	 */
	public function requirements_status() {
		/** Features Class @var Features $features */
		$features = Features::factory();

		/** Search Feature @var Feature\Search\Search $search */
		$search = $features->get_registered_feature( 'search' );

		if ( ! $search->is_active() ) {
			return new FeatureRequirementsStatus( 2, esc_html__( 'This feature requires the "Post Search" feature to be enabled', 'elasticpress-labs' ) );
		}

		if ( version_compare( (string) \ElasticPress\Elasticsearch::factory()->get_elasticsearch_version(), '7.0', '<' ) ) {
			return new FeatureRequirementsStatus( 2, esc_html__( 'This feature requires Elasticsearch 7.0 or higher', 'elasticpress-labs' ) );
		}

		return new FeatureRequirementsStatus( 1 );
	}

	/**
	 * Setup all feature hooks
	 *
	 * @return void
	 */
	public function setup(): void {
		if ( empty( $this->get_setting( 'active' ) ) ) {
			return;
		}

		// How the coordinates of the posts are stored
		add_filter( 'ep_post_mapping', [ $this, 'add_mapping' ], 20, 2 );
		add_filter( 'ep_post_sync_args', [ $this, 'add_post_sync_args' ], 10, 2 );
		add_filter( 'ep_formatted_args', [ $this, 'formatted_args' ], 10, 2 );

		// How we allow users to manage post coordinates
		add_action( 'enqueue_block_editor_assets', [ $this, 'admin_scripts' ] );
		add_action( 'init', [ $this, 'register_meta' ] );

		// How we conditionally change queries to sort (and filter) on distances
		add_action( 'pre_get_posts', [ $this, 'maybe_orderby_geo_distance' ] );
		add_filter( 'ep_allowed_request_orderby', [ $this, 'allow_geo_distance_request_orderby' ] );

		// How we conditionally include the JS to ask for user coordinates
		add_action( 'wp_footer', [ $this, 'maybe_ask_user_coordinates' ], 19 );
	}

	/**
	 * Add mapping for geo_point.
	 *
	 * @param array $mapping Mapping.
	 * @return array Mapping.
	 */
	public function add_mapping( $mapping ): array {
		$mapping['mappings']['properties']['geo_point'] = [
			'properties' => [
				'location' => [
					'type'             => 'geo_point',
					'ignore_malformed' => true,
				],
			],
		];

		return $mapping;
	}

	/**
	 * Add geo_point to post sync args.
	 *
	 * @param array   $post_args Post arguments.
	 * @param integer $post_id   Post ID.
	 * @return array Post sync args.
	 */
	public function add_post_sync_args( $post_args, $post_id ): array {
		/**
		 * Filter the geo points before they are retrieved from the post meta.
		 *
		 * @since 2.4.0
		 * @hook ep_geo_location_pre_geo_points
		 * @param {array|false} $pre_geo_points Pre geo points.
		 * @param {array} $post_args Post args.
		 * @param {int} $post_id Post ID.
		 * @return {array|false} Pre geo points.
		 */
		$geo_points = apply_filters( 'ep_geo_location_pre_geo_points', false, $post_args, $post_id );

		if ( false === $geo_points ) {
			$geo_points = [
				'lat' => (float) get_post_meta( $post_id, 'ep_latitude', true ),
				'lon' => (float) get_post_meta( $post_id, 'ep_longitude', true ),
			];
		}

		/**
		 * Filter the geo points before they are added to the post sync args.
		 *
		 * @since 2.4.0
		 * @hook ep_geo_location_geo_points
		 * @param {array} $geo_points Geo points.
		 * @param {array} $post_args Post args.
		 * @param {int} $post_id Post ID.
		 * @return {array} Geo points.
		 */
		$geo_points = apply_filters( 'ep_geo_location_geo_points', (array) $geo_points, $post_args, $post_id );

		// bail if no latitude or longitude.
		if ( empty( $geo_points['lat'] ) || empty( $geo_points['lon'] ) ) {
			return $post_args;
		}

		$post_args['geo_point'] = [
			'location' => [
				'lat' => $geo_points['lat'],
				'lon' => $geo_points['lon'],
			],
		];

		return $post_args;
	}

	/**
	 * Add geo_distance to post filter
	 *
	 * @param array $formatted_args Formatted args.
	 * @param array $args           Args.
	 * @return array Formatted args.
	 */
	public function formatted_args( $formatted_args, $args ): array {
		// Add geo_distance filter if provided
		if ( isset( $args['geo_distance'] ) && isset( $args['geo_distance']['distance'] ) ) {
			$formatted_args['post_filter']['bool']['filter']['geo_distance'] = $args['geo_distance'];
		}

		// Process sorting by geo_distance
		if ( ! empty( $formatted_args['sort'] ) ) {
			$formatted_args['sort'] = $this->process_geo_distance_sort( $formatted_args['sort'], $args );

			if ( empty( $formatted_args['sort'] ) ) {
				unset( $formatted_args['sort'] );
			}
		}

		return $formatted_args;
	}

	/**
	 * Enqueue the post editor scripts: the Geo Location panel and, with a key, Google Maps.
	 *
	 * Only in the block editor of posts, where the panel is.
	 *
	 * @return void
	 */
	public function admin_scripts(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( ! $screen || 'post' !== $screen->base ) {
			return;
		}

		$google_maps_api_key = $this->get_setting( 'google_maps_api_key' );
		$dependencies        = (array) Utils\get_asset_info( 'geo-location-editor-script', 'dependencies' );

		if ( ! empty( $google_maps_api_key ) ) {
			$dependencies[] = 'google-places-api';
		}

		wp_enqueue_script(
			'ep_geo_location_editor_script',
			ELASTICPRESS_LABS_URL . 'dist/js/geo-location-editor-script.js',
			$dependencies,
			Utils\get_asset_info( 'geo-location-editor-script', 'version' ),
			true
		);

		wp_set_script_translations( 'ep_geo_location_editor_script', 'elasticpress-labs' );

		wp_localize_script(
			'ep_geo_location_editor_script',
			'epGeoLocation',
			[
				'hasMapKey'       => ! empty( $google_maps_api_key ),
				'isExternalMeta'  => has_filter( 'ep_geo_location_pre_geo_points' ),
				'autocompleteApi' => $this->get_places_api(),
			]
		);

		if ( ! empty( $google_maps_api_key ) ) {
			$google_places_api_url = add_query_arg(
				[
					'key'       => $google_maps_api_key,
					'libraries' => 'places',
				],
				'https://maps.googleapis.com/maps/api/js'
			);

			wp_enqueue_script(
				'google-places-api',
				$google_places_api_url,
				[],
				ELASTICPRESS_LABS_VERSION,
				true
			);
		}
	}

	/**
	 * The Places API the address search uses: `legacy` or `new`.
	 *
	 * @since 2.6.0
	 * @return string
	 */
	public function get_places_api(): string {
		return self::PLACES_API_LEGACY === $this->get_setting( self::PLACES_API_SETTING ) ? self::PLACES_API_LEGACY : self::PLACES_API_NEW;
	}

	/**
	 * Whether the site has the Places API setting, so it shows the legacy checkbox.
	 *
	 * @since 2.6.0
	 * @return bool
	 */
	public function has_places_api_setting(): bool {
		return array_key_exists( self::PLACES_API_SETTING, $this->get_settings() );
	}

	/**
	 * Set the Places API setting, or remove it with null.
	 *
	 * Changes the saved settings and, when it has the feature, the draft the settings screen uses.
	 *
	 * @since 2.6.0
	 * @param string|null $value `legacy`, `new`, or null to remove the setting.
	 */
	public function set_places_api( ?string $value ): void {
		foreach ( [ 'ep_feature_settings', 'ep_feature_settings_draft' ] as $option ) {
			$settings = \ElasticPress\Utils\get_option( $option, [] );

			if ( ! is_array( $settings ) || ! isset( $settings[ $this->slug ] ) || ! is_array( $settings[ $this->slug ] ) ) {
				continue;
			}

			if ( null === $value ) {
				if ( ! array_key_exists( self::PLACES_API_SETTING, $settings[ $this->slug ] ) ) {
					continue;
				}

				unset( $settings[ $this->slug ][ self::PLACES_API_SETTING ] );
			} else {
				$settings[ $this->slug ][ self::PLACES_API_SETTING ] = $value;
			}

			\ElasticPress\Utils\update_option( $option, $settings );
		}
	}

	/**
	 * Whether this ElasticPress version renders Labs field types on the features screen.
	 *
	 * @since 2.6.0
	 * @return bool
	 */
	public static function is_places_api_field_supported(): bool {
		return function_exists( '\ElasticPress\Utils\get_settings_field_types' );
	}

	/**
	 * Hook what the features screen needs, active feature or not: the Places API field, its
	 * script, the page the key test runs in, the setting's sanitization, and the notice for
	 * sites on Places API (Legacy).
	 *
	 * @since 2.6.0
	 */
	public function setup_settings_screen(): void {
		add_filter( 'ep_sanitize_feature_settings', [ $this, 'sanitize_places_api_setting' ], 10, 2 );
		add_filter( 'ep_admin_notices', [ $this, 'add_legacy_notice' ] );

		if ( ! self::is_places_api_field_supported() ) {
			return;
		}

		add_filter( 'ep_settings_field_types', [ $this, 'add_settings_field_types' ] );
		// Before ElasticPress (10), so the control is registered when the screen renders.
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_settings_script' ], 9 );
		add_action( 'admin_post_' . self::KEY_TEST_ACTION, [ $this, 'render_key_test_page' ] );
	}

	/**
	 * Add the Places API field type.
	 *
	 * @since 2.6.0
	 * @param string[] $types Field types.
	 * @return string[]
	 */
	public function add_settings_field_types( $types ) {
		$types   = (array) $types;
		$types[] = self::PLACES_API_FIELD_TYPE;

		return $types;
	}

	/**
	 * Enqueue the script that renders the Places API field on the features screen.
	 *
	 * @since 2.6.0
	 * @return void
	 */
	public function enqueue_settings_script(): void {
		if ( ! class_exists( '\ElasticPress\Screen' ) || 'dashboard' !== \ElasticPress\Screen::factory()->get_current_screen() ) {
			return;
		}

		$asset = Utils\get_asset_info( 'geo-location-settings-script' );

		if ( empty( $asset ) ) {
			return;
		}

		wp_enqueue_script(
			'ep_geo_location_settings_script',
			ELASTICPRESS_LABS_URL . 'dist/js/geo-location-settings-script.js',
			$asset['dependencies'],
			$asset['version'],
			true
		);

		wp_set_script_translations( 'ep_geo_location_settings_script', 'elasticpress-labs' );

		wp_enqueue_style(
			'ep_geo_location_settings_script',
			ELASTICPRESS_LABS_URL . 'dist/css/geo-location-settings-script.css',
			[],
			$asset['version']
		);

		wp_localize_script(
			'ep_geo_location_settings_script',
			'epLabsGeoLocationSettings',
			[
				'fieldType'   => self::PLACES_API_FIELD_TYPE,
				// Relative to the features screen, so the frame always has the screen's origin.
				'testPageUrl' => 'admin-post.php?action=' . self::KEY_TEST_ACTION,
			]
		);
	}

	/**
	 * Keep only known values of the Places API setting. An empty value (the settings screen
	 * sends it after a successful Places API (New) test) removes the setting for good.
	 *
	 * @since 2.6.0
	 * @param array                 $settings All features' settings about to be saved.
	 * @param \ElasticPress\Feature $feature  The feature being saved.
	 * @return array
	 */
	public function sanitize_places_api_setting( $settings, $feature ) {
		if ( ! is_array( $settings ) || ! $feature instanceof self || ! isset( $settings[ $this->slug ] ) || ! is_array( $settings[ $this->slug ] ) ) {
			return $settings;
		}

		if ( ! array_key_exists( self::PLACES_API_SETTING, $settings[ $this->slug ] ) ) {
			return $settings;
		}

		$value = $settings[ $this->slug ][ self::PLACES_API_SETTING ];

		if ( ! in_array( $value, [ self::PLACES_API_LEGACY, self::PLACES_API_NEW ], true ) ) {
			unset( $settings[ $this->slug ][ self::PLACES_API_SETTING ] );
		}

		return $settings;
	}

	/**
	 * Ask sites still on Places API (Legacy) to test their key with Places API (New).
	 *
	 * @since 2.6.0
	 * @param array $notices Admin notices.
	 * @return array
	 */
	public function add_legacy_notice( $notices ) {
		if (
			! $this->is_active()
			|| self::PLACES_API_LEGACY !== $this->get_places_api()
			|| empty( $this->get_setting( 'google_maps_api_key' ) )
			|| \ElasticPress\Utils\get_option( 'ep_hide_' . self::LEGACY_NOTICE . '_notice', false )
		) {
			return $notices;
		}

		$settings_url = ( defined( 'EP_IS_NETWORK' ) && EP_IS_NETWORK )
			? network_admin_url( 'admin.php?page=elasticpress#/' . $this->slug )
			: admin_url( 'admin.php?page=elasticpress#/' . $this->slug );

		$notices[ self::LEGACY_NOTICE ] = [
			'html'    => sprintf(
				/* translators: %s: URL of the Geo Location settings */
				__( 'ElasticPress Labs: Geo Location still uses Places API (Legacy) for its address search. In the <a href="%s">Geo Location settings</a>, test your Google Maps API key with Places API (New), then uncheck "Use the legacy Google Maps integration" and save.', 'elasticpress-labs' ),
				esc_url( $settings_url )
			),
			'type'    => 'warning',
			'dismiss' => true,
		];

		return $notices;
	}

	/**
	 * Print the page the key test runs in, and stop.
	 *
	 * @since 2.6.0
	 * @return void
	 */
	public function render_key_test_page(): void {
		if ( ! current_user_can( \ElasticPress\Utils\get_capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to test the key.', 'elasticpress-labs' ), '', [ 'response' => 403 ] );
		}

		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );

		echo $this->get_key_test_page(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static markup.
		exit;
	}

	/**
	 * The page the key test runs in.
	 *
	 * The settings screen opens it in a hidden frame for each test, so Maps JS loads again with
	 * the key being tested (it loads only once per page), and Google sees the site's address,
	 * as it does in the editor. The frame receives `{ id, key, api }` from the screen (same
	 * origin only, so the key is never in a URL), tries one Places API, and answers
	 * `{ id, result: { ok, code } }`.
	 *
	 * @since 2.6.0
	 * @return string
	 */
	public function get_key_test_page(): string {
		$script = <<<'JS'
window.addEventListener('message', (event) => {
	if (event.origin !== window.location.origin || !event.data || !event.data.key) {
		return;
	}

	const { id, key, api } = event.data;
	let reported = false;

	const report = (result) => {
		if (!reported) {
			reported = true;
			window.parent.postMessage({ id, result }, window.location.origin);
		}
	};

	window.gm_authFailure = () => report({ ok: false, code: 'auth' });

	window.epLabsGeoLocationKeyTest = async () => {
		try {
			await window.google.maps.importLibrary('places');

			if (api === 'new') {
				await window.google.maps.places.AutocompleteSuggestion.fetchAutocompleteSuggestions({ input: 'New York' });
			} else {
				await new window.google.maps.places.AutocompleteService().getPlacePredictions({ input: 'New York' });
			}

			// Google rejects a key for an address or API a moment after the first request works.
			setTimeout(() => report({ ok: true }), 1500);
		} catch (error) {
			report({ ok: false, code: String((error && (error.code || error.message)) || error).slice(0, 100) });
		}
	};

	const script = document.createElement('script');
	script.src = 'https://maps.googleapis.com/maps/api/js?key=' + encodeURIComponent(key) + '&v=weekly&loading=async&callback=epLabsGeoLocationKeyTest';
	script.onerror = () => report({ ok: false, code: 'load' });
	document.head.appendChild(script);
});
JS;

		return '<!doctype html><html><head><meta charset="utf-8"><meta name="robots" content="noindex"></head><body><script>' . $script . '</script></body></html>';
	}

	/**
	 * Register meta fields
	 *
	 * @return void
	 */
	public function register_meta(): void {
		register_post_meta(
			'',
			'ep_latitude',
			[
				'type'         => 'number',
				'description'  => esc_html__( 'Latitude', 'elasticpress-labs' ),
				'single'       => true,
				'show_in_rest' => true,
			]
		);

		register_post_meta(
			'',
			'ep_longitude',
			[
				'type'         => 'number',
				'description'  => esc_html__( 'Longitude', 'elasticpress-labs' ),
				'single'       => true,
				'show_in_rest' => true,
			]
		);

		register_post_meta(
			'',
			'ep_address',
			[
				'type'         => 'string',
				'description'  => esc_html__( 'Address', 'elasticpress-labs' ),
				'single'       => true,
				'show_in_rest' => true,
			]
		);
	}

	/**
	 * Get coordinates for an address.
	 *
	 * @param string $address Address.
	 * @return array Coordinates.
	 */
	public function get_coordinates( $address ): array {
		$settings = $this->get_settings();
		if ( empty( $settings['google_maps_api_key'] ) ) {
			return [];
		}

		$url = add_query_arg(
			[
				'address' => rawurldecode( $address ),
				'key'     => $settings['google_maps_api_key'],
			],
			'https://maps.googleapis.com/maps/api/geocode/json'
		);

		$response = wp_remote_get( $url );
		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			return [];
		}

		$body = wp_remote_retrieve_body( $response );
		$data = json_decode( $body );
		if ( empty( $data->results ) ) {
			return [];
		}

		$location = $data->results[0]->geometry->location;
		return [
			'lat' => $location->lat,
			'lon' => $location->lng,
		];
	}

	/**
	 * Change search query to sort by geo_distance.
	 *
	 * @param WP_Query $query The WP_Query object.
	 * @return void
	 */
	public function maybe_orderby_geo_distance( $query ): void {
		if ( ! in_array( 'geo_distance', (array) $query->get( 'orderby' ), true ) ) {
			return;
		}

		$user_coordinates = $this->get_user_coordinates();
		if ( ! $user_coordinates ) {
			// Only ask user coordinates if the WP_Query does not have its own coords.
			if ( empty( $query->get( 'geo_distance' ) ) ) {
				$this->user_coordinates_needed = true;
			}

			return;
		}

		/**
		 * If orderby is an indexed array, like [ 'geo_distance' => 'asc ], for example,
		 * we don't need to change it. Otherwise, we try to make geo_distance ASC, but
		 * keep everything else untouched (_score, for example, will likely be DESC).
		 */
		$orderby = (array) $query->get( 'orderby' );
		if ( ! isset( $orderby['geo_distance'] ) ) {
			$order = $query->get( 'order' ) ? $query->get( 'order' ) : 'asc';
			if ( count( $orderby ) === 1 ) {
				$query->set( 'order', $order );
			} else {
				$geo_distance_key = array_search( 'geo_distance', $orderby, true );
				unset( $orderby[ $geo_distance_key ] );
				$query->set( 'orderby', array_merge( [ 'geo_distance' => $order ], $orderby ) );
			}
		}

		if ( empty( $query->get( 'geo_distance' ) ) ) {
			$query->set( 'geo_distance', [ 'geo_point.location' => $user_coordinates ] );
		}
	}

	/**
	 * Let visitors sort by distance through the URL (`?orderby=geo_distance`). Since 5.3.7,
	 * ElasticPress removes the `orderby` values from the URL that are not in its list.
	 *
	 * @since 2.6.0
	 * @param array $allowed Allowed `orderby` values.
	 * @return array
	 */
	public function allow_geo_distance_request_orderby( $allowed ): array {
		$allowed   = (array) $allowed;
		$allowed[] = 'geo_distance';

		return $allowed;
	}

	/**
	 * Process sorting by geo_distance.
	 *
	 * @param array $sort The sort array from formatted_args.
	 * @param array $args The original query args.
	 *
	 * @return array The updated sort array.
	 */
	protected function process_geo_distance_sort( $sort, $args ): array {
		foreach ( $sort as $key => &$sort_item ) {
			if ( isset( $sort_item['geo_distance'] ) ) {
				// Get the geo_distance info from the args and add them into sort_item
				if ( isset( $args['geo_distance']['geo_point.location'] ) ) {
					$sort_item['_geo_distance'] = array_merge(
						$sort_item['geo_distance'],
						[
							'geo_point.location' => $args['geo_distance']['geo_point.location'],
						]
					);
				}

				// Remove the old 'geo_distance' key
				unset( $sort_item['geo_distance'] );

				if ( empty( $sort_item ) ) {
					unset( $sort[ $key ] );
				}
			}
		}

		return $sort;
	}

	/**
	 * If user coordinates are needed, include the JS to ask for it.
	 *
	 * @return void
	 */
	public function maybe_ask_user_coordinates() {
		/**
		 * Filter whether a JS script to ask user coordinates should or not be included.
		 *
		 * This is useful if you want to include your own script to ask for user coordinates. If that is the case,
		 * the script should set a cookie named `ep_coordinates` with `<latitude>,<longitude>` as its value.
		 *
		 * @since 2.4.0
		 * @hook ep_geo_location_ask_user_coordinates
		 * @param {bool} $should_ask_user_coordinates Whether a JS script to ask user coordinates should or not be included.
		 * @return {bool} New $should_ask_user_coordinates value.
		 */
		$should_ask_user_coordinates = apply_filters( 'ep_geo_location_ask_user_coordinates', $this->user_coordinates_needed );

		if ( ! $should_ask_user_coordinates ) {
			return;
		}

		wp_enqueue_script(
			'ep_geo_location_script',
			ELASTICPRESS_LABS_URL . 'dist/js/geo-location-script.js',
			Utils\get_asset_info( 'geo-location-script', 'dependencies' ),
			Utils\get_asset_info( 'geo-location-script', 'version' ),
			true
		);
	}

	/**
	 * Get user coordinates from the cookie.
	 *
	 * @return array|null
	 */
	protected function get_user_coordinates() {
		$user_coordinates = null;

		if ( ! empty( $_COOKIE['ep_coordinates'] ) ) {
			$coordinates = explode( ',', sanitize_text_field( wp_unslash( $_COOKIE['ep_coordinates'] ) ) );
			$lat         = $coordinates[0] ?? '';
			$lon         = $coordinates[1] ?? '';

			if ( ! empty( $lat ) && ! empty( $lon ) ) {
				$user_coordinates = [
					'lat' => (string) sanitize_text_field( $lat ),
					'lon' => (string) sanitize_text_field( $lon ),
				];
			}
		}

		/**
		 * Filter the user coordinates.
		 *
		 * @since 2.4.0
		 * @hook ep_geo_location_user_coordinates
		 * @param {array|null} $user_coordinates Array with 'lat' and 'lon' keys or null.
		 * @return {array|null} New $user_coordinates value.
		 */
		return apply_filters( 'ep_geo_location_user_coordinates', $user_coordinates );
	}
}
