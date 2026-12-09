/**
 * WordPress dependencies.
 */
import { WPElement } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Styles.
 */
import './model-availability.css';

/**
 * Separator between the provider ID and the model ID (Models::SEPARATOR).
 *
 * @type {string}
 */
const SEPARATOR = '::';

/**
 * Whether a model value cannot be saved: it is not listed, and its provider's list did not fail
 * (a model of a provider that failed is kept, see Models::is_valid()).
 *
 * @param {string} value Model value (`provider::model`).
 * @param {Array<{value: string}>} models Listed models.
 * @param {object} errors Provider ID => error message, for the providers whose list failed.
 * @returns {boolean}
 */
export const isModelUnavailable = (value, models, errors = {}) => {
	if (!value || models.some((model) => model.value === value)) {
		return false;
	}

	const provider = value.split(SEPARATOR)[0];

	return !Object.prototype.hasOwnProperty.call(errors || {}, provider);
};

/**
 * Options for a model combobox: the given ones, plus the current value when it is not listed,
 * so the field still shows it. A value that cannot be saved says so in its label.
 *
 * @param {Array<{value: string, label: string}>} options Options.
 * @param {string} value Current value.
 * @param {boolean} isUnavailable Whether the value cannot be saved.
 * @param {string} label Label of the value, when known.
 * @returns {Array<{value: string, label: string}>}
 */
export const withCurrentModel = (options, value, isUnavailable, label = '') => {
	if (!value || options.some((option) => option.value === value)) {
		return options;
	}

	return [
		...options,
		{
			value,
			label: isUnavailable
				? /* translators: %s: model */
					sprintf(__('%s (not available)', 'elasticpress-labs'), label || value)
				: label || value,
		},
	];
};

/**
 * The line under a model field whose model cannot be saved.
 *
 * @param {object} props Component props.
 * @param {string} props.message What to do.
 * @returns {WPElement}
 */
export const ModelUnavailableMessage = ({ message }) => (
	<p className="ep-chat-model-unavailable" role="alert">
		{message}
	</p>
);
