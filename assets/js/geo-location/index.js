/**
 * WordPress dependencies.
 */
import { doAction } from '@wordpress/hooks';

const setCookie = (name, value, originalAttributes = {}) => {
	const attributes = {
		path: '/',
		// add other defaults here if necessary
		...originalAttributes,
	};

	if (attributes.expires instanceof Date) {
		attributes.expires = attributes.expires.toUTCString();
	}

	let updatedCookie = `${encodeURIComponent(name)}=${encodeURIComponent(value)}`;

	Object.keys(attributes).forEach((attributeKey) => {
		updatedCookie += `; ${attributeKey}`;
		const attributeValue = attributes[attributeKey];
		if (attributeValue !== true) {
			updatedCookie += `=${attributeValue}`;
		}
	});

	document.cookie = updatedCookie;
};

const getCookie = (name) =>
	`; ${document.cookie}`
		.split(`; ${encodeURIComponent(name)}=`)
		.pop()
		.split(';')[0];

document.addEventListener('DOMContentLoaded', () => {
	if (navigator.geolocation) {
		navigator.geolocation.getCurrentPosition(
			(position) => {
				const { latitude, longitude } = position.coords;
				const cookieCurrentValue = getCookie('ep_coordinates');

				// Browsers drop Secure cookies on HTTP pages, except sometimes on localhost.
				setCookie('ep_coordinates', `${latitude},${longitude}`, {
					...(window.location.protocol === 'https:' ? { secure: true } : {}),
					'max-age': 3600,
				});

				if (cookieCurrentValue) {
					return;
				}

				// Reloading without the cookie would ask for the position and reload again, forever.
				if (!getCookie('ep_coordinates')) {
					/**
					 * Allow handling the case where the browser did not store the
					 * coordinates cookie, for example when cookies are blocked.
					 *
					 * @action epLabs.GeoLocation.cookieNotStored
					 * @since 2.6.0
					 *
					 * @param {object} coords Coordinates of the user.
					 */
					doAction('epLabs.GeoLocation.cookieNotStored', position.coords);
					return;
				}

				window.location.reload();
			},
			(error) => {
				/**
				 * Allow handle any errors with the geolocation API, including when the
				 * user does not allow it.
				 *
				 * @action epLabs.GeoLocation.currentPositionError
				 * @since 2.4.0
				 *
				 * @param {object} error Error.
				 */
				doAction('epLabs.GeoLocation.currentPositionError', error);
			},
		);
	} else {
		/**
		 * Allow actions to be run when the geolocation API is not available.
		 *
		 * @action epLabs.GeoLocation.apiNotAvailable
		 * @since 2.4.0
		 */
		doAction('epLabs.GeoLocation.apiNotAvailable');
	}
});
