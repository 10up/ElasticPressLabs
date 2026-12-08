<?php
/**
 * Test the choice between Places API (Legacy) and Places API (New) in Geo Location
 *
 * @since 2.6.0
 * @package ElasticPressLabs
 */

namespace ElasticPressLabsTest;

use ElasticPress\Features;
use ElasticPress\Utils;
use ElasticPressLabs\Feature\GeoLocation;
use ElasticPressLabs\Upgrades;

/**
 * Geo Location Places API test class
 */
class TestGeoLocationPlacesApi extends \WP_UnitTestCase {
	/**
	 * Setup each test.
	 */
	public function set_up() {
		parent::set_up();

		Utils\delete_option( 'ep_feature_settings' );
		Utils\delete_option( 'ep_feature_settings_draft' );
		Utils\delete_option( Upgrades::EARLY_VERSION_OPTION );
		Utils\delete_option( 'ep_hide_' . GeoLocation::LEGACY_NOTICE . '_notice' );

		wp_set_current_user( $this->factory()->user->create( [ 'role' => 'administrator' ] ) );
	}

	/**
	 * Tear down each test.
	 */
	public function tear_down() {
		set_current_screen( 'front' );
		wp_dequeue_script( 'ep_geo_location_editor_script' );
		wp_dequeue_script( 'google-places-api' );

		parent::tear_down();
	}

	/**
	 * Get the feature.
	 *
	 * @return GeoLocation
	 */
	protected function get_feature(): GeoLocation {
		return Features::factory()->get_registered_feature( 'geo_location' );
	}

	/**
	 * Store the Geo Location settings (inactive unless set), and the draft the settings screen
	 * uses. Search is active, as Geo Location requires it.
	 *
	 * @param array $settings Geo Location settings.
	 */
	protected function set_settings( array $settings ) {
		$all = [
			'search'       => [ 'active' => true ],
			'geo_location' => array_merge( [ 'active' => false ], $settings ),
		];

		Utils\update_option( 'ep_feature_settings', $all );
		Utils\update_option( 'ep_feature_settings_draft', $all );
	}

	/**
	 * The saved Geo Location settings, or the draft.
	 *
	 * @param string $option Option name.
	 * @return array
	 */
	protected function get_settings( string $option = 'ep_feature_settings' ): array {
		return Utils\get_option( $option )['geo_location'] ?? [];
	}

	/**
	 * Run the upgrade routine.
	 *
	 * @param bool $dry_run Whether this is a dry run.
	 * @return array
	 */
	protected function run_routine( bool $dry_run = false ): array {
		return ( new Upgrades() )->upgrade_geo_location_integration( $dry_run );
	}

	/**
	 * The upgrade routine is an early one, and keeps Places API (Legacy) for sites that have a
	 * key, even with the feature inactive, in the saved settings and in the draft.
	 *
	 * @group geo-location
	 */
	public function test_routine_keeps_legacy_for_sites_with_a_key() {
		$this->assertTrue( ( new Upgrades() )->get_routines()['2.6.0']['geo_location_integration']['early'] );

		$this->set_settings(
			[
				'active'              => false,
				'google_maps_api_key' => 'key',
			]
		);

		$this->assertSame( Upgrades::APPLIED, $this->run_routine()['status'] );
		$this->assertSame( 'legacy', $this->get_settings()[ GeoLocation::PLACES_API_SETTING ] );
		$this->assertSame( 'legacy', $this->get_settings( 'ep_feature_settings_draft' )[ GeoLocation::PLACES_API_SETTING ] );
		$this->assertSame( 'legacy', $this->get_feature()->get_places_api() );
	}

	/**
	 * Sites without a key get nothing: no setting and no other option.
	 *
	 * @group geo-location
	 */
	public function test_routine_adds_nothing_without_a_key() {
		global $wpdb;

		$this->set_settings( [ 'google_maps_api_key' => '' ] );
		$options = $wpdb->get_col( "SELECT option_name FROM {$wpdb->options}" );

		$this->assertSame( Upgrades::SKIPPED, $this->run_routine()['status'] );
		$expected = [
			'active'              => false,
			'google_maps_api_key' => '',
		];
		$this->assertSame( $expected, $this->get_settings() );
		$this->assertSame( $expected, $this->get_settings( 'ep_feature_settings_draft' ) );
		$this->assertSame( $options, $wpdb->get_col( "SELECT option_name FROM {$wpdb->options}" ) );
		$this->assertSame( 'new', $this->get_feature()->get_places_api() );
	}

	/**
	 * The routine keeps the choice of a site that has the setting, and a dry run changes nothing.
	 *
	 * @group geo-location
	 */
	public function test_routine_keeps_existing_choice_and_dry_run() {
		$this->set_settings(
			[
				'google_maps_api_key'           => 'key',
				GeoLocation::PLACES_API_SETTING => 'new',
			]
		);

		$this->assertSame( Upgrades::SKIPPED, $this->run_routine()['status'] );
		$this->assertSame( 'new', $this->get_settings()[ GeoLocation::PLACES_API_SETTING ] );

		$this->set_settings( [ 'google_maps_api_key' => 'key' ] );

		$this->assertSame( Upgrades::PENDING, $this->run_routine( true )['status'] );
		$this->assertFalse( $this->get_feature()->has_places_api_setting() );
	}

	/**
	 * Once the early routines of 2.6.0 ran, running the routine again (with `--force` or
	 * `--routine`) changes nothing: a site that added its key later keeps Places API (New).
	 *
	 * @group geo-location
	 */
	public function test_routine_only_runs_on_the_update_to_2_6_0() {
		$this->set_settings( [ 'google_maps_api_key' => 'key-added-later' ] );

		Utils\update_option( Upgrades::EARLY_VERSION_OPTION, '2.6.0' );
		$result = $this->run_routine();

		$this->assertSame( Upgrades::SKIPPED, $result['status'] );
		$this->assertSame( 'Only runs on the update to 2.6.0.', $result['message'] );
		$this->assertFalse( $this->get_feature()->has_places_api_setting() );

		// From an older version, it runs.
		Utils\update_option( Upgrades::EARLY_VERSION_OPTION, '2.5.2' );
		$this->assertSame( Upgrades::APPLIED, $this->run_routine()['status'] );
	}

	/**
	 * Saving the settings of a new site never adds the setting.
	 *
	 * @group geo-location
	 */
	public function test_saving_settings_does_not_add_the_setting() {
		Features::factory()->update_feature( 'geo_location', [ 'google_maps_api_key' => 'key' ] );

		$this->assertArrayNotHasKey( GeoLocation::PLACES_API_SETTING, $this->get_settings() );
		$this->assertArrayNotHasKey( GeoLocation::PLACES_API_SETTING, $this->get_settings( 'ep_feature_settings_draft' ) );
		$this->assertSame( 'new', $this->get_feature()->get_places_api() );
	}

	/**
	 * Saved from the settings screen, `legacy` and `new` are kept. An empty value (sent after a
	 * successful Places API (New) test) or an unknown one removes the setting, in the saved
	 * settings and the draft.
	 *
	 * @group geo-location
	 */
	public function test_saving_the_setting() {
		$this->set_settings(
			[
				'google_maps_api_key'           => 'key',
				GeoLocation::PLACES_API_SETTING => 'legacy',
			]
		);

		foreach ( [ 'new', 'legacy' ] as $value ) {
			Features::factory()->update_feature( 'geo_location', [ GeoLocation::PLACES_API_SETTING => $value ] );
			$this->assertSame( $value, $this->get_settings()[ GeoLocation::PLACES_API_SETTING ] );
			$this->assertSame( $value, $this->get_feature()->get_places_api() );
		}

		foreach ( [ '', 'v3' ] as $value ) {
			Features::factory()->update_feature( 'geo_location', [ GeoLocation::PLACES_API_SETTING => $value ] );
			$this->assertArrayNotHasKey( GeoLocation::PLACES_API_SETTING, $this->get_settings(), "Saving '{$value}'" );
			$this->assertArrayNotHasKey( GeoLocation::PLACES_API_SETTING, $this->get_settings( 'ep_feature_settings_draft' ), "Saving '{$value}'" );
			$this->assertSame( 'key', $this->get_settings()['google_maps_api_key'] );
			$this->assertSame( 'new', $this->get_feature()->get_places_api() );

			Features::factory()->update_feature( 'geo_location', [ GeoLocation::PLACES_API_SETTING => 'legacy' ] );
		}
	}

	/**
	 * The settings screen has the Places API field (the key test and the legacy checkbox), with
	 * no default, so new sites never save it.
	 *
	 * @group geo-location
	 */
	public function test_settings_screen_field() {
		if ( ! GeoLocation::is_places_api_field_supported() ) {
			$this->markTestSkipped( 'This ElasticPress version cannot render Labs field types.' );
		}

		$this->assertContains( GeoLocation::PLACES_API_FIELD_TYPE, \ElasticPress\Utils\get_settings_field_types() );

		$feature = $this->get_feature();
		$feature->reset_settings_schema();
		$fields = wp_list_filter( $feature->get_settings_schema(), [ 'key' => GeoLocation::PLACES_API_SETTING ] );

		$this->assertCount( 1, $fields );
		$field = reset( $fields );
		$this->assertSame( GeoLocation::PLACES_API_FIELD_TYPE, $field['type'] );
		$this->assertArrayNotHasKey( 'default', $field );
	}

	/**
	 * Sites on Places API (Legacy) with the feature active and a key get a dismissible notice.
	 *
	 * @group geo-location
	 */
	public function test_legacy_notice() {
		$feature = $this->get_feature();
		$legacy  = [
			'active'                        => true,
			'google_maps_api_key'           => 'key',
			GeoLocation::PLACES_API_SETTING => 'legacy',
		];

		$this->set_settings( $legacy );
		$notices = $feature->add_legacy_notice( [] );
		$this->assertArrayHasKey( GeoLocation::LEGACY_NOTICE, $notices );
		$this->assertTrue( $notices[ GeoLocation::LEGACY_NOTICE ]['dismiss'] );
		$this->assertStringStartsWith( 'ElasticPress Labs: Geo Location still uses Places API (Legacy)', $notices[ GeoLocation::LEGACY_NOTICE ]['html'] );
		$this->assertStringContainsString( 'href="' . admin_url( 'admin.php?page=elasticpress#/geo_location' ) . '"', $notices[ GeoLocation::LEGACY_NOTICE ]['html'] );

		foreach (
			[
				'new'      => [ GeoLocation::PLACES_API_SETTING => 'new' ],
				'inactive' => [ 'active' => false ],
				'no key'   => [ 'google_maps_api_key' => '' ],
			] as $case => $change
		) {
			$this->set_settings( array_merge( $legacy, $change ) );
			$this->assertSame( [], $feature->add_legacy_notice( [] ), $case );
		}

		$this->set_settings( $legacy );
		Utils\update_option( 'ep_hide_' . GeoLocation::LEGACY_NOTICE . '_notice', true );
		$this->assertSame( [], $feature->add_legacy_notice( [] ), 'dismissed' );
	}

	/**
	 * The page the key test runs in is only for users who can change the settings, and only
	 * answers its own origin.
	 *
	 * @group geo-location
	 */
	public function test_key_test_page() {
		$page = $this->get_feature()->get_key_test_page();

		$this->assertStringContainsString( 'event.origin !== window.location.origin', $page );
		$this->assertStringContainsString( 'window.parent.postMessage({ id, result }, window.location.origin)', $page );

		wp_set_current_user( $this->factory()->user->create( [ 'role' => 'editor' ] ) );

		$this->expectException( \WPDieException::class );
		$this->get_feature()->render_key_test_page();
	}

	/**
	 * The editor scripts (and Google Maps) load only in the post editor.
	 *
	 * @group geo-location
	 */
	public function test_editor_scripts_only_in_the_post_editor() {
		$this->set_settings(
			[
				'google_maps_api_key'           => 'key',
				GeoLocation::PLACES_API_SETTING => 'legacy',
			]
		);

		set_current_screen( 'dashboard' );
		$this->get_feature()->admin_scripts();
		$this->assertFalse( wp_script_is( 'ep_geo_location_editor_script', 'enqueued' ) );
		$this->assertFalse( wp_script_is( 'google-places-api', 'enqueued' ) );

		set_current_screen( 'post' );
		$this->get_feature()->admin_scripts();
		$this->assertTrue( wp_script_is( 'ep_geo_location_editor_script', 'enqueued' ) );
		$this->assertTrue( wp_script_is( 'google-places-api', 'enqueued' ) );
		$this->assertStringContainsString( '"autocompleteApi":"legacy"', wp_scripts()->get_data( 'ep_geo_location_editor_script', 'data' ) );
	}
}
