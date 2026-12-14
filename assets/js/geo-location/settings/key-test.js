/**
 * Window dependencies.
 */
const { testPageUrl } = window.epLabsGeoLocationSettings || {};

/**
 * How long to wait for Google before giving up, in milliseconds.
 */
const TIMEOUT = 20000;

/**
 * Test a Google Maps API key with one Places API, the way the post editor uses it.
 *
 * Each test runs in a new hidden frame with the site's key test page, so Maps JS loads again
 * with the key being tested (it loads only once per page) and Google sees the site's address.
 * The key is sent to the frame with postMessage, never in a URL.
 *
 * @param {string} key Google Maps API key.
 * @param {string} api `new` (Places API (New)) or `legacy` (Places API (Legacy)).
 * @returns {Promise<{ok: boolean, code?: string}>} Whether the key works, or why not.
 */
export default (key, api) =>
	new Promise((resolve) => {
		const iframe = document.createElement('iframe');
		const id = `${Date.now()}-${Math.random().toString(36).slice(2)}`;
		let timer;

		/**
		 * Answer the test once, and remove the frame.
		 *
		 * @param {object} result Test result.
		 */
		const done = (result) => {
			clearTimeout(timer);
			window.removeEventListener('message', onMessage); // eslint-disable-line no-use-before-define
			iframe.remove();
			resolve(result);
		};

		/**
		 * Receive the frame's answer.
		 *
		 * @param {MessageEvent} event Message event.
		 */
		const onMessage = (event) => {
			if (
				event.origin === window.location.origin &&
				event.source === iframe.contentWindow &&
				event.data?.id === id
			) {
				done(event.data.result || { ok: false, code: 'unknown' });
			}
		};

		window.addEventListener('message', onMessage);
		timer = setTimeout(() => done({ ok: false, code: 'timeout' }), TIMEOUT);

		iframe.hidden = true;
		iframe.addEventListener('load', () =>
			iframe.contentWindow.postMessage({ id, key, api }, window.location.origin),
		);
		iframe.src = testPageUrl;
		document.body.appendChild(iframe);
	});
