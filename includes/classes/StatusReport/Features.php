<?php
/**
 * Feature settings of the ElasticPress Status Report, without the API keys
 *
 * @since 2.6.0
 * @package ElasticPressLabs
 */

namespace ElasticPressLabs\StatusReport;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * The "Feature Settings" report of ElasticPress lists every saved setting of the active
 * features as it is, and the report is made to be copied into support requests. This one
 * shows only the last characters of the settings that hold a secret, like API keys.
 */
class Features extends \ElasticPress\StatusReport\Features {
	/**
	 * How many characters of a secret are shown, the last ones.
	 *
	 * @var int
	 */
	const VISIBLE_CHARACTERS = 4;

	/**
	 * Replace the report of ElasticPress with this one.
	 *
	 * A report another plugin already replaced is left as it is.
	 *
	 * @param array $reports Reports of the Status Report page.
	 * @return array
	 */
	public static function replace( $reports ) {
		if ( is_array( $reports ) && isset( $reports['features'] ) && \ElasticPress\StatusReport\Features::class === get_class( $reports['features'] ) ) {
			$reports['features'] = new self();
		}

		return $reports;
	}

	/**
	 * Return the report fields
	 *
	 * @return array
	 */
	public function get_groups(): array {
		return $this->mask_groups( parent::get_groups() );
	}

	/**
	 * Mask the settings that hold a secret in the groups of the report.
	 *
	 * @param array $groups Groups of the report: one per feature, with its settings as fields.
	 * @return array
	 */
	public function mask_groups( array $groups ): array {
		foreach ( $groups as $index => $group ) {
			if ( empty( $group['fields'] ) || ! is_array( $group['fields'] ) ) {
				continue;
			}

			foreach ( $group['fields'] as $setting => $field ) {
				if ( ! is_array( $field ) || ! isset( $field['value'] ) || ! is_scalar( $field['value'] ) ) {
					continue;
				}

				if ( $this->is_sensitive( (string) $setting, (string) ( $group['title'] ?? '' ) ) ) {
					$groups[ $index ]['fields'][ $setting ]['value'] = $this->mask( (string) $field['value'] );
				}
			}
		}

		return $groups;
	}

	/**
	 * Whether a setting holds a secret. By default, the settings whose key ends with `api_key`.
	 *
	 * @param string $setting Setting key.
	 * @param string $feature Title of the feature, as the report shows it.
	 * @return bool
	 */
	protected function is_sensitive( string $setting, string $feature ): bool {
		$is_sensitive = 'api_key' === substr( $setting, -7 );

		/**
		 * Filters whether a feature setting is masked in the "Feature Settings" of the Status Report.
		 *
		 * @since 2.6.0
		 * @hook ep_labs_status_report_is_sensitive_setting
		 * @param {bool}   $is_sensitive Whether the setting is masked. By default, when its key ends with `api_key`.
		 * @param {string} $setting      Setting key.
		 * @param {string} $feature      Title of the feature, as the report shows it.
		 * @return {bool} New value.
		 */
		return (bool) apply_filters( 'ep_labs_status_report_is_sensitive_setting', $is_sensitive, $setting, $feature );
	}

	/**
	 * The masked form of a secret: its last characters, enough to tell which one is set. A value
	 * too short to keep secret that way is hidden whole, and an empty one stays empty.
	 *
	 * @param string $value Value of the setting.
	 * @return string
	 */
	protected function mask( string $value ): string {
		if ( '' === $value ) {
			return '';
		}

		if ( strlen( $value ) < 3 * self::VISIBLE_CHARACTERS ) {
			return '[redacted]';
		}

		return '…' . substr( $value, -self::VISIBLE_CHARACTERS );
	}
}
