/**
 * WordPress dependencies.
 */
import apiFetch from '@wordpress/api-fetch';
import { BaseControl, Button, ComboboxControl } from '@wordpress/components';
import { useState, useSyncExternalStore, WPElement } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies.
 */
import {
	isModelUnavailable,
	ModelUnavailableMessage,
	withCurrentModel,
} from '../chat-shared/model-availability';

/**
 * Window dependencies.
 */
const { modelErrors = {}, refreshEndpoint } = window.epChatSettings || {};

/**
 * Models and provider errors from "Refresh models", shared by every model field. Null until a
 * refresh: each field then uses the options and errors the screen loaded with.
 *
 * @type {{models: Array<{value: string, label: string}>, errors: object}|null}
 */
let refreshedModels = null;

const listeners = new Set();

const subscribe = (listener) => {
	listeners.add(listener);

	return () => listeners.delete(listener);
};

const getRefreshedModels = () => refreshedModels;

const setRefreshedModels = (list) => {
	refreshedModels = list;
	listeners.forEach((listener) => listener());
};

/**
 * A model of the Chat feature: the ElasticPress combobox, with the models of the last refresh
 * once "Refresh models" ran. A model that is no longer listed stays, so the field never clears
 * a value by itself, and is flagged: the settings cannot be saved with it.
 *
 * @param {object} props Props from the ElasticPress settings control.
 * @param {boolean} props.disabled Whether the field is disabled.
 * @param {WPElement} props.help Help text.
 * @param {string} props.label Label.
 * @param {Function} props.onChange Change handler.
 * @param {Array} props.options Options from the screen: the empty option, then the models.
 * @param {string} props.value Value.
 * @returns {WPElement}
 */
export const ModelControl = ({ disabled, help, label, onChange, options = [], value }) => {
	const refreshed = useSyncExternalStore(subscribe, getRefreshedModels);
	const [emptyOption, ...loadedModels] = options;
	const models = refreshed ? refreshed.models : loadedModels;
	const isUnavailable = isModelUnavailable(
		value,
		models,
		refreshed ? refreshed.errors : modelErrors,
	);
	const fieldOptions = withCurrentModel(
		[...(emptyOption ? [emptyOption] : []), ...models],
		value,
		isUnavailable,
		loadedModels.find((option) => option.value === value)?.label,
	);

	return (
		<>
			<ComboboxControl
				allowReset
				className={`ep-chat-model-control${isUnavailable ? ' is-unavailable' : ''}`}
				disabled={disabled}
				help={help}
				label={label}
				onChange={(next) => onChange(next ?? '')}
				options={fieldOptions}
				value={value}
				__nextHasNoMarginBottom
				__next40pxDefaultSize
			/>
			{isUnavailable ? (
				<ModelUnavailableMessage
					message={__(
						'The AI providers no longer offer this model. Choose another one, or clear the field, to save the settings.',
						'elasticpress-labs',
					)}
				/>
			) : null}
		</>
	);
};

/**
 * "Refresh models": drops the cached list on the server, asks the AI providers again, and
 * gives every model field the new list, keeping the values not saved yet.
 *
 * @param {object} props Props from the ElasticPress settings control.
 * @param {boolean} props.disabled Whether the field is disabled.
 * @param {WPElement} props.help Help text.
 * @param {string} props.label Button text.
 * @returns {WPElement}
 */
export const RefreshModelsControl = ({ disabled, help, label }) => {
	const [isBusy, setIsBusy] = useState(false);
	const [result, setResult] = useState(null);

	const onClick = async () => {
		setIsBusy(true);
		setResult(null);

		try {
			const response = await apiFetch({ path: refreshEndpoint, method: 'POST' });

			setRefreshedModels({
				models: Array.isArray(response.models) ? response.models : [],
				errors: response.errors || {},
			});
			setResult({
				success: !Object.keys(response.errors || {}).length,
				message: response.message,
			});
		} catch (e) {
			setResult({
				success: false,
				message: e.message || __('The models could not be refreshed.', 'elasticpress-labs'),
			});
		} finally {
			setIsBusy(false);
		}
	};

	let resultClass = '';

	if (result) {
		resultClass = result.success ? ' is-success' : ' is-error';
	}

	return (
		<BaseControl className="ep-chat-models-refresh" help={help} __nextHasNoMarginBottom>
			<div className="ep-chat-models-refresh__row">
				<Button
					disabled={disabled || isBusy}
					isBusy={isBusy}
					onClick={onClick}
					variant="secondary"
				>
					{label}
				</Button>
				<span className={`ep-chat-models-refresh__result${resultClass}`} role="status">
					{isBusy ? __('Refreshing…', 'elasticpress-labs') : result?.message}
				</span>
			</div>
		</BaseControl>
	);
};
