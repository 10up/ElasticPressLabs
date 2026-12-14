/**
 * WordPress dependencies.
 */
import { BaseControl, Button, CheckboxControl } from '@wordpress/components';
import { useEffect, useRef, useState, WPElement } from '@wordpress/element';
import { addFilter } from '@wordpress/hooks';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies.
 */
import testKey from './key-test';
import './style.css';

/**
 * Window dependencies.
 */
const { fieldType } = window.epLabsGeoLocationSettings || {};

/**
 * Values of the Places API setting.
 */
const LEGACY = 'legacy';
const NEW = 'new';

/**
 * Describe a failed test.
 *
 * @param {object} result Test result.
 * @param {string} apiName Name of the tested API.
 * @returns {string} Message.
 */
const describeFailure = (result, apiName) => {
	if (result.code === 'timeout' || result.code === 'load') {
		return __(
			'Google Maps did not answer. Check your connection and try again.',
			'elasticpress-labs',
		);
	}

	// Places API (New) answers 3 (invalid argument) for a key that does not exist.
	if (result.code === '3') {
		return __(
			'Google did not accept the key. Check that it was copied correctly.',
			'elasticpress-labs',
		);
	}

	// Places API (New) answers 8 (resource exhausted) when the key's project is out of quota.
	if (result.code === '8') {
		return sprintf(
			/* translators: %s: Google API name, like Places API (New) */
			__(
				'Google accepted the key, but its project is over its quota for %s. Try again later, or raise the quota in the Google Cloud console.',
				'elasticpress-labs',
			),
			apiName,
		);
	}

	return sprintf(
		/* translators: %1$s: Google API name, like Places API (New) */
		__(
			'Google refused the key for %1$s. Check that the key allows the Maps JavaScript API and %1$s, and this site’s address.',
			'elasticpress-labs',
		),
		apiName,
	);
};

/**
 * The Places API field of Geo Location: the key test button and, on sites that had a key
 * before Places API (New), the checkbox to keep using Places API (Legacy).
 *
 * Unchecked, the setting is saved as `new`. Once the key worked with Places API (New) on this
 * screen, it is saved empty instead, which removes the setting (and the checkbox) for good.
 *
 * @param {object} props Props from the ElasticPress settings control.
 * @param {boolean} props.disabled Whether the field is disabled.
 * @param {WPElement} props.help Help text of the checkbox.
 * @param {string} props.label Label of the checkbox.
 * @param {Function} props.onChange Change handler.
 * @param {string|undefined} props.value Setting value: `legacy`, `new`, empty, or undefined.
 * @param {object} props.values The feature's current setting values, saved or not.
 * @returns {WPElement}
 */
const PlacesApiControl = ({ disabled, help, label, onChange, value, values = {} }) => {
	const key = String(values.google_maps_api_key || '').trim();
	const currentKey = useRef(key);
	const hasSetting = useRef(value === LEGACY || value === NEW).current;

	const [isBusy, setIsBusy] = useState(false);
	const [results, setResults] = useState(null);
	const [workingKey, setWorkingKey] = useState(null);

	const showCheckbox = hasSetting && key !== '';
	const isLegacy = value === LEGACY;
	const newWorks = workingKey !== null && workingKey === key;

	currentKey.current = key;

	// A result describes the key that was tested.
	useEffect(() => setResults(null), [key]);

	// Unchecked: `new`, or empty (remove the setting) once the key worked with Places API (New).
	useEffect(() => {
		if (!hasSetting || isLegacy) {
			return;
		}

		const next = newWorks ? '' : NEW;

		if (value !== next) {
			onChange(next);
		}
	}, [hasSetting, isLegacy, newWorks, onChange, value]);

	const onTest = async () => {
		const testedKey = key;

		setIsBusy(true);
		setResults(null);

		const tested = { new: await testKey(testedKey, 'new') };

		if (showCheckbox) {
			tested.legacy = await testKey(testedKey, 'legacy');
		}

		setIsBusy(false);

		if (currentKey.current !== testedKey) {
			return;
		}

		setWorkingKey(tested.new.ok ? testedKey : null);
		setResults(tested);
	};

	let message = '';
	let messageClass = '';

	if (results) {
		const parts = [];

		if (results.new.ok) {
			parts.push(__('The key works with Places API (New).', 'elasticpress-labs'));

			if (showCheckbox) {
				parts.push(
					isLegacy
						? __(
								'Uncheck “Use the legacy Google Maps integration” and save to start using it.',
								'elasticpress-labs',
							)
						: __('Save the settings to keep using it.', 'elasticpress-labs'),
				);
			}
		} else {
			parts.push(describeFailure(results.new, __('Places API (New)', 'elasticpress-labs')));
		}

		if (results.legacy) {
			parts.push(
				results.legacy.ok
					? __('It works with Places API (Legacy).', 'elasticpress-labs')
					: __('It does not work with Places API (Legacy).', 'elasticpress-labs'),
			);
		}

		message = parts.join(' ');
		messageClass = results.new.ok ? ' is-success' : ' is-error';
	}

	return (
		<BaseControl className="ep-labs-geo-places-api" __nextHasNoMarginBottom>
			{showCheckbox && (
				<CheckboxControl
					checked={isLegacy}
					disabled={disabled}
					help={help}
					label={label}
					onChange={(checked) => onChange(checked ? LEGACY : newWorks ? '' : NEW)} // eslint-disable-line no-nested-ternary
					__nextHasNoMarginBottom
				/>
			)}
			<div className="ep-labs-geo-places-api__test">
				<Button
					disabled={disabled || isBusy || key === ''}
					isBusy={isBusy}
					onClick={onTest}
					variant="secondary"
				>
					{__('Test the Google Maps API key', 'elasticpress-labs')}
				</Button>
				<span className={`ep-labs-geo-places-api__result${messageClass}`} role="status">
					{isBusy ? __('Testing…', 'elasticpress-labs') : message}
				</span>
			</div>
			<p className="ep-labs-geo-places-api__help">
				{__(
					'Tests the key above, saved or not, the way the post editor uses it. Each test sends one or two requests to Google.',
					'elasticpress-labs',
				)}
			</p>
		</BaseControl>
	);
};

addFilter('ep.Features.Control', 'elasticpress-labs/geo-location-places-api', (component, type) =>
	type === fieldType ? PlacesApiControl : component,
);
