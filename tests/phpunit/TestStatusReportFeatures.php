<?php
/**
 * Test the "Feature Settings" report without API keys
 *
 * @since 2.6.0
 * @package ElasticPressLabsTest
 */

namespace ElasticPressLabsTest;

use ElasticPressLabs\StatusReport\Features;

/**
 * Status Report "Feature Settings" test class
 */
class TestStatusReportFeatures extends BaseTestCase {
	/**
	 * Groups as the report of ElasticPress returns them.
	 *
	 * @return array
	 */
	protected function get_groups(): array {
		return [
			[
				'title'  => 'AI Search Summary',
				'fields' => [
					'api_key'    => [
						'label' => 'api_key',
						'value' => 'sk-proj-abcdefghijklmnop1234',
					],
					'api_url'    => [
						'label' => 'api_url',
						'value' => 'https://api.openai.com/v1/chat/completions',
					],
					'chat_model' => [
						'label' => 'chat_model',
						'value' => 'gpt-5-mini',
					],
				],
			],
			[
				'title'  => 'Vector Embeddings',
				'fields' => [
					'ep_embeddings_api_key' => [
						'label' => 'ep_embeddings_api_key',
						'value' => 'short',
					],
				],
			],
			[
				'title'  => 'Geo Location',
				'fields' => [
					'google_maps_api_key' => [
						'label' => 'google_maps_api_key',
						'value' => '',
					],
					'api_keys_note'       => [
						'label' => 'api_keys_note',
						'value' => 'not a key',
					],
				],
			],
			[
				'title'  => 'Chat',
				'fields' => [
					'rerank_api_key' => [
						'label' => 'rerank_api_key',
						'value' => 'rerank-secret-key-9876',
					],
					'gates'          => [
						'label' => 'gates',
						'value' => [ 'api_key' => 'inside an array' ],
					],
				],
			],
			[ 'title' => 'No fields' ],
		];
	}

	/**
	 * Settings that end with `api_key` only show their last characters. Short ones are hidden
	 * whole, empty ones stay empty, and the other settings are not changed.
	 *
	 * @group status-report
	 */
	public function test_api_keys_are_masked() {
		$groups = $this->get_groups();
		$masked = ( new Features() )->mask_groups( $groups );

		$this->assertSame( '…1234', $masked[0]['fields']['api_key']['value'] );
		$this->assertSame( '[redacted]', $masked[1]['fields']['ep_embeddings_api_key']['value'] );
		$this->assertSame( '', $masked[2]['fields']['google_maps_api_key']['value'] );
		$this->assertSame( '…9876', $masked[3]['fields']['rerank_api_key']['value'] );

		$this->assertStringNotContainsString( 'abcdefghijklmnop', wp_json_encode( $masked ) );
		$this->assertStringNotContainsString( 'rerank-secret', wp_json_encode( $masked ) );

		// Everything else is as it was.
		$groups[0]['fields']['api_key']['value']               = '…1234';
		$groups[1]['fields']['ep_embeddings_api_key']['value'] = '[redacted]';
		$groups[3]['fields']['rerank_api_key']['value']        = '…9876';

		$this->assertSame( $groups, $masked );
	}

	/**
	 * The filter adds and removes settings.
	 *
	 * @group status-report
	 */
	public function test_sensitive_settings_are_filterable() {
		$calls  = [];
		$filter = function ( $is_sensitive, $setting, $feature ) use ( &$calls ) {
			$calls[ $setting ] = [ $is_sensitive, $feature ];

			if ( 'api_url' === $setting ) {
				return true;
			}

			return 'rerank_api_key' === $setting ? false : $is_sensitive;
		};
		add_filter( 'ep_labs_status_report_is_sensitive_setting', $filter, 10, 3 );

		$masked = ( new Features() )->mask_groups( $this->get_groups() );

		remove_filter( 'ep_labs_status_report_is_sensitive_setting', $filter );

		$this->assertSame( '…ions', $masked[0]['fields']['api_url']['value'] );
		$this->assertSame( 'rerank-secret-key-9876', $masked[3]['fields']['rerank_api_key']['value'] );
		$this->assertSame( [ true, 'AI Search Summary' ], $calls['api_key'] );
		$this->assertSame( [ false, 'AI Search Summary' ], $calls['chat_model'] );
	}

	/**
	 * The report of ElasticPress is replaced in the Status Report, unless something else
	 * already replaced it.
	 *
	 * @group status-report
	 */
	public function test_report_is_replaced() {
		$this->assertNotFalse( has_filter( 'ep_status_report_reports', [ '\ElasticPressLabs\StatusReport\Features', 'replace' ] ) );

		$other   = new \ElasticPress\StatusReport\LastSync();
		$reports = Features::replace(
			[
				'last-sync' => $other,
				'features'  => new \ElasticPress\StatusReport\Features(),
			]
		);

		$this->assertInstanceOf( Features::class, $reports['features'] );
		$this->assertInstanceOf( \ElasticPress\StatusReport\Features::class, $reports['features'] );
		$this->assertSame( $other, $reports['last-sync'] );

		$custom = new class() extends \ElasticPress\StatusReport\Features {};

		$this->assertSame( $custom, Features::replace( [ 'features' => $custom ] )['features'] );
		$this->assertSame( [], Features::replace( [] ) );
	}

	/**
	 * The keys saved in the settings of an active feature are not in the report.
	 *
	 * @group status-report
	 */
	public function test_saved_api_key_is_not_in_the_report() {
		$settings = function () {
			return [
				'search' => [
					'active'           => true,
					'made_up_api_key'  => 'sk-live-0123456789abcdef',
					'decaying_enabled' => '1',
				],
			];
		};
		add_filter( 'pre_option_ep_feature_settings', $settings );
		add_filter( 'pre_site_option_ep_feature_settings', $settings );

		\ElasticPress\Features::factory()->setup_features();

		$groups = ( new Features() )->get_groups();

		remove_filter( 'pre_option_ep_feature_settings', $settings );
		remove_filter( 'pre_site_option_ep_feature_settings', $settings );

		$values = [];

		foreach ( $groups as $group ) {
			foreach ( $group['fields'] as $setting => $field ) {
				$values[ $setting ] = $field['value'];
			}
		}

		$this->assertSame( '…cdef', $values['made_up_api_key'] ?? null );
		$this->assertSame( '1', $values['decaying_enabled'] ?? null );
		$this->assertStringNotContainsString( '0123456789ab', wp_json_encode( $groups ) );
	}
}
