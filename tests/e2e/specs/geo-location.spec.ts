import {
	test,
	expect,
	goToAdminPage,
	wpCli,
	wpCliEval,
	activatePlugin,
	deactivatePlugin,
	getEditorFrame,
	refreshIndex,
	maybeDisableFeature,
	maybeEnableFeature,
} from 'elasticpress-playwright-utils';
import { setEpLabsDefaultFeatures } from './utils';

test.describe('Geo Location Feature', { tag: '@geo-location' }, () => {
	test('Can activate the feature and sync automatically', async ({ loggedInPage }) => {
		await maybeDisableFeature('geo_location');

		// Can see the warning if using custom proxy
		await goToAdminPage(loggedInPage, 'admin.php?page=elasticpress');

		// Wait for API request
		const apiResponsePromise = loggedInPage.waitForResponse(
			'**/wp-json/elasticpress/v1/features*',
		);

		await loggedInPage.getByRole('button', { name: 'Other', exact: true }).click();
		await loggedInPage.getByRole('button', { name: 'Geo Location' }).click();

		await loggedInPage.getByLabel('Enable').click();

		// Handle confirmation dialog
		loggedInPage.on('dialog', (dialog) => dialog.accept());
		await loggedInPage.getByRole('button', { name: 'Save and sync now' }).click();

		await apiResponsePromise;

		// Wait for sync messages
		await loggedInPage.getByRole('button', { name: 'Log' }).click();
		const syncMessages = loggedInPage.locator('.ep-sync-messages');
		await expect(syncMessages).toContainText('Mapping sent');
		await expect(syncMessages).toContainText('Sync complete');

		const result = await wpCli('elasticpress list-features');
		expect(result.toString()).toContain('geo_location');
	});

	/**
	 * A Google Maps API key from the environment, or undefined if it is missing or does not
	 * look like one (a placeholder like `0` would make the tests fail instead of skip).
	 *
	 * @param {string} name Environment variable.
	 * @returns {string|undefined} Key.
	 */
	const googleKey = (name: string) =>
		/^AIza[\w-]{35}$/.test(process.env[name] || '') ? process.env[name] : undefined;

	/**
	 * Google Maps API keys. Locally, tests/e2e/.env can have one key per case: `_NEW` (only
	 * Places API (New)), `_LEGACY` (only Places API (Legacy)), and `_BOTH`. On CI, only
	 * GOOGLE_MAPS_API_KEY exists, and it must allow both APIs. Tests that need a key that is
	 * not available are skipped.
	 */
	const keys = {
		new: googleKey('GOOGLE_MAPS_API_KEY_NEW') || googleKey('GOOGLE_MAPS_API_KEY'),
		legacy: googleKey('GOOGLE_MAPS_API_KEY_LEGACY'),
		both: googleKey('GOOGLE_MAPS_API_KEY_BOTH') || googleKey('GOOGLE_MAPS_API_KEY'),
	};

	/**
	 * A key Google does not know.
	 */
	const INVALID_KEY = 'AIzaSyInvalidKeyForElasticPressLabsTests00';

	/**
	 * Read the Geo Location settings, after running some PHP code.
	 *
	 * Reads the last output line, as PHP notices may come before it, and fails the test if
	 * the PHP code failed: wpCliEval() hides errors.
	 *
	 * @param {string} code PHP code to run before the settings are read.
	 * @returns {Promise<object>} Geo Location settings.
	 */
	const getGeoSettings = async (code = '') => {
		const output = await wpCliEval(`
			${code}
			echo "\n" . wp_json_encode( \\ElasticPress\\Utils\\get_option( 'ep_feature_settings' )['geo_location'] );
		`);

		return JSON.parse(output.toString().trim().split('\n').pop());
	};

	/**
	 * Set the Google Maps API key and remove the Places API setting, as on a site before the
	 * update to 2.6.0, then run the upgrade routine if asked.
	 *
	 * @param {string}  key        Google Maps API key.
	 * @param {boolean} runUpgrade Whether to run the upgrade routine.
	 * @returns {Promise<object>} Geo Location settings.
	 */
	const setUpGeoLocation = (key: string, runUpgrade: boolean) =>
		getGeoSettings(`
			foreach ( [ 'ep_feature_settings', 'ep_feature_settings_draft' ] as $option ) {
				$settings = \\ElasticPress\\Utils\\get_option( $option, [] );
				$settings['geo_location']['google_maps_api_key'] = '${key}';
				unset( $settings['geo_location']['google_maps_places_api'] );
				\\ElasticPress\\Utils\\update_option( $option, $settings );
			}
			\\ElasticPress\\Utils\\delete_option( 'ep_hide_ep_labs_geo_location_places_api_legacy_notice' );
			if ( ${runUpgrade ? 'true' : 'false'} ) {
				// As on an update from a version before 2.6.0.
				\\ElasticPress\\Utils\\delete_option( \\ElasticPressLabs\\Upgrades::EARLY_VERSION_OPTION );
				( new \\ElasticPressLabs\\Upgrades() )->upgrade_geo_location_integration( false );
			}
		`);

	/**
	 * Open the Geo Location settings, and wait for its fields: otherwise, a check that a
	 * field is missing passes before the fields render.
	 *
	 * @param {object} page Playwright page.
	 */
	const openGeoSettings = async (page) => {
		await goToAdminPage(page, 'admin.php?page=elasticpress');
		await page.getByRole('button', { name: 'Other', exact: true }).click();
		await page.getByRole('button', { name: 'Geo Location', exact: true }).click();
		await expect(page.getByLabel('Google Maps API Key', { exact: true })).toBeVisible();
		await expect(
			page.getByRole('button', { name: 'Test the Google Maps API key', exact: true }),
		).toBeVisible();
	};

	/**
	 * Save the settings screen.
	 *
	 * @param {object} page Playwright page.
	 */
	const saveSettings = async (page) => {
		const saved = page.waitForResponse(
			(response) =>
				response.url().includes('/elasticpress/v1/features') &&
				response.request().method() === 'POST',
		);

		await page.getByRole('button', { name: 'Save changes', exact: true }).click();
		await saved;
	};

	/**
	 * Test the key in the form, and return the result message.
	 *
	 * @param {object} page Playwright page.
	 * @returns {Promise<string>} Result message.
	 */
	const testKey = async (page) => {
		await page
			.getByRole('button', { name: 'Test the Google Maps API key', exact: true })
			.click();

		const result = page.locator('.ep-labs-geo-places-api__result');
		await expect(result).not.toHaveText(/^(Testing…)?$/, { timeout: 60000 });

		return result.innerText();
	};

	/**
	 * The legacy checkbox.
	 *
	 * @param {object} page Playwright page.
	 * @returns {object} Locator.
	 */
	const legacyCheckbox = (page) =>
		page.getByLabel('Use the legacy Google Maps integration', { exact: true });

	test('Sites updated without a key never get the legacy integration', async ({
		loggedInPage,
	}) => {
		await maybeEnableFeature('geo_location');
		expect(await setUpGeoLocation('', true)).not.toHaveProperty('google_maps_places_api');

		// A key added after the update does not bring the legacy option.
		await openGeoSettings(loggedInPage);
		await loggedInPage
			.getByLabel('Google Maps API Key', { exact: true })
			.fill('key-added-after-the-update');
		await saveSettings(loggedInPage);

		const settings = await getGeoSettings();
		expect(settings.google_maps_api_key).toBe('key-added-after-the-update');
		expect(settings).not.toHaveProperty('google_maps_places_api');

		await openGeoSettings(loggedInPage);
		await expect(legacyCheckbox(loggedInPage)).toHaveCount(0);
	});

	test('Sites updated with a key keep the legacy integration and can switch back and forth', async ({
		loggedInPage,
	}) => {
		await maybeEnableFeature('geo_location');
		expect(await setUpGeoLocation('shared-test-key', true)).toMatchObject({
			google_maps_places_api: 'legacy',
		});

		await openGeoSettings(loggedInPage);

		// The notice asks to move to Places API (New).
		const notice = loggedInPage.getByText(
			'ElasticPress Labs: Geo Location still uses Places API (Legacy)',
		);
		await expect(notice).toBeVisible();
		await expect(notice.getByRole('link', { name: 'Geo Location settings' })).toHaveAttribute(
			'href',
			/admin\.php\?page=elasticpress#\/geo_location$/,
		);

		const key = loggedInPage.getByLabel('Google Maps API Key', { exact: true });
		await expect(legacyCheckbox(loggedInPage)).toBeChecked();
		await expect(key).toHaveValue('shared-test-key');

		for await (const checked of [false, true]) {
			await legacyCheckbox(loggedInPage).setChecked(checked);
			await saveSettings(loggedInPage);

			// Without a successful test, unchecking keeps the setting (and the checkbox).
			expect(await getGeoSettings()).toMatchObject({
				google_maps_api_key: 'shared-test-key',
				google_maps_places_api: checked ? 'legacy' : 'new',
			});

			await openGeoSettings(loggedInPage);
			await expect(legacyCheckbox(loggedInPage)).toBeChecked({ checked });
			await expect(key).toHaveValue('shared-test-key');
			await expect(notice).toHaveCount(checked ? 1 : 0);
		}

		// No checkbox without a key.
		await key.fill('');
		await saveSettings(loggedInPage);
		await openGeoSettings(loggedInPage);
		await expect(legacyCheckbox(loggedInPage)).toHaveCount(0);
	});

	test('Explains why a key does not work, and keeps the legacy integration', async ({
		loggedInPage,
	}) => {
		await maybeEnableFeature('geo_location');
		await setUpGeoLocation('shared-test-key', true);
		await openGeoSettings(loggedInPage);

		// The key in the form is tested, saved or not.
		await loggedInPage.getByLabel('Google Maps API Key', { exact: true }).fill(INVALID_KEY);
		const message = await testKey(loggedInPage);

		expect(message).toContain('Google did not accept the key');
		expect(message).toContain('It does not work with Places API (Legacy).');

		await legacyCheckbox(loggedInPage).setChecked(false);
		await saveSettings(loggedInPage);
		expect(await getGeoSettings()).toMatchObject({ google_maps_places_api: 'new' });
	});

	test('Removes the legacy integration for good once the key works with Places API (New)', async ({
		loggedInPage,
	}) => {
		test.skip(!keys.new, 'No Places API (New) key');

		await maybeEnableFeature('geo_location');
		await setUpGeoLocation(keys.new, true);
		await openGeoSettings(loggedInPage);

		expect(await testKey(loggedInPage)).toContain('The key works with Places API (New).');

		await legacyCheckbox(loggedInPage).setChecked(false);
		await saveSettings(loggedInPage);
		expect(await getGeoSettings()).not.toHaveProperty('google_maps_places_api');

		await openGeoSettings(loggedInPage);
		await expect(legacyCheckbox(loggedInPage)).toHaveCount(0);
		await expect(
			loggedInPage.getByText('Geo Location still uses Places API (Legacy)'),
		).toHaveCount(0);
	});

	test('Keeps the legacy integration while the key only works with Places API (Legacy)', async ({
		loggedInPage,
	}) => {
		test.skip(!keys.legacy, 'No Places API (Legacy) key');

		await maybeEnableFeature('geo_location');
		await setUpGeoLocation(keys.legacy, true);
		await openGeoSettings(loggedInPage);

		const message = await testKey(loggedInPage);
		expect(message).toContain(
			'Google refused the key for Places API (New). Check that the key allows the Maps JavaScript API and Places API (New), and this site’s address.',
		);
		expect(message).toContain('It works with Places API (Legacy).');

		await legacyCheckbox(loggedInPage).setChecked(false);
		await saveSettings(loggedInPage);
		expect(await getGeoSettings()).toMatchObject({ google_maps_places_api: 'new' });
	});

	test('Tells a key over its quota apart from a refused key', async ({ loggedInPage }) => {
		const key = keys.new || keys.both;
		test.skip(!key, 'No Places API (New) key');

		await maybeEnableFeature('geo_location');
		await setUpGeoLocation(key, false);

		// Places API (New) answers this way once the key's project is over its daily quota.
		await loggedInPage
			.context()
			.route('**/google.maps.places.v1.Places/AutocompletePlaces*', (route) =>
				route.fulfill({
					status: 429,
					contentType: 'application/json+protobuf; charset=UTF-8',
					body: JSON.stringify([
						8,
						"Quota exceeded for quota metric 'AutocompletePlacesRequest' and limit 'AutocompletePlacesRequest per day' of service 'places.googleapis.com'.",
					]),
				}),
			);

		await openGeoSettings(loggedInPage);

		expect(await testKey(loggedInPage)).toBe(
			'Google accepted the key, but its project is over its quota for Places API (New). Try again later, or raise the quota in the Google Cloud console.',
		);
	});

	test('Loads the editor scripts and Google Maps only in the post editor', async ({
		loggedInPage,
	}) => {
		await maybeEnableFeature('geo_location');
		await setUpGeoLocation('shared-test-key', false);

		const isLoaded = () =>
			loggedInPage.evaluate(
				() =>
					typeof window.epGeoLocation !== 'undefined' ||
					!!document.querySelector('script[src*="maps.googleapis.com"]'),
			);

		for await (const path of ['index.php', 'admin.php?page=elasticpress', 'edit.php']) {
			await goToAdminPage(loggedInPage, path);
			expect(await isLoaded(), path).toBe(false);
		}

		await goToAdminPage(loggedInPage, 'post-new.php');
		await expect.poll(isLoaded).toBe(true);
	});

	for (const integration of ['Legacy', 'New']) {
		test(`Selects an address using Places API (${integration})`, async ({ loggedInPage }) => {
			const key = integration === 'Legacy' ? keys.legacy || keys.both : keys.new;
			test.skip(!key, `No Places API (${integration}) key`);

			await maybeEnableFeature('geo_location');
			expect(await setUpGeoLocation(key, integration === 'Legacy')).toMatchObject({
				google_maps_api_key: key,
			});
			await goToAdminPage(loggedInPage, 'post-new.php');

			const panel = loggedInPage.getByRole('button', {
				name: 'ElasticPress Geo Location',
				exact: true,
			});

			if ((await panel.getAttribute('aria-expanded')) === 'false') {
				await panel.click();
			}

			if (integration === 'Legacy') {
				const address = loggedInPage.getByRole('textbox', { name: 'Address', exact: true });
				await address.fill('california');
				await loggedInPage.locator('.pac-item').first().click();
			} else {
				// The new widget's input is in a closed shadow root.
				const address = loggedInPage.locator('gmp-place-autocomplete');
				await address.click();

				const predictionsPromise = loggedInPage.waitForResponse(
					(response) =>
						response.url().includes('/AutocompletePlaces') &&
						response.request().postData()?.includes('"california"'),
				);

				await address.pressSequentially('california');
				const predictions = await predictionsPromise;
				await predictions.finished();
				await address.press('ArrowDown');
				await address.press('Enter');
			}

			await expect(loggedInPage.getByLabel('Latitude', { exact: true })).not.toHaveValue('');
			await expect(loggedInPage.getByLabel('Latitude', { exact: true })).not.toHaveValue('0');
			await expect(loggedInPage.getByLabel('Longitude', { exact: true })).not.toHaveValue('');
			await expect(loggedInPage.getByLabel('Longitude', { exact: true })).not.toHaveValue(
				'0',
			);
		});
	}

	test("Can show posts that are near the user's location", async ({ context, loggedInPage }) => {
		await setEpLabsDefaultFeatures();

		await context.grantPermissions(['geolocation']);
		await context.setGeolocation({ latitude: 40.712776, longitude: -74.005974 });

		await maybeEnableFeature('geo_location');

		// Delete all posts
		await wpCliEval(`
			$posts = new \\WP_Query( [ 'post_type' => 'post', 'posts_per_page' => -1 ] );
			foreach ( $posts->posts as $post ) {
				wp_delete_post( $post->ID, true );
			}
			WP_CLI::runcommand( 'elasticpress sync --setup --yes', [ 'return' => true ] );
		`);

		const posts = [
			{
				title: 'Test Geo Location Post - Stamford',
				latitude: 41.05343,
				longitude: -73.538734,
			},
			{
				title: 'Test Geo Location Post - Chicago',
				latitude: 41.878113,
				longitude: -87.629799,
			},
			{
				title: 'Test Geo Location Post - Jersey City',
				latitude: 40.717754,
				longitude: -74,
			},
		];

		for await (const post of posts) {
			// Create a post
			await goToAdminPage(loggedInPage, 'post-new.php');
			// The editor iframe may appear after the page has finished navigating.
			await expect
				.poll(async () => {
					const frame = await getEditorFrame(loggedInPage);
					return frame.locator('h1.editor-post-title__input, #post-title-0').isVisible();
				})
				.toBe(true);
			const editorFrame = await getEditorFrame(loggedInPage);
			await editorFrame
				.locator('h1.editor-post-title__input, #post-title-0')
				.fill(post.title);

			const geoLocationButton = loggedInPage.getByRole('button', {
				name: 'ElasticPress Geo Location',
			});
			const isExpanded = await geoLocationButton.getAttribute('aria-expanded');

			if (isExpanded === 'false') {
				await geoLocationButton.click();
			}

			const latitudeLabel = loggedInPage.locator('label:has-text("Latitude")');
			const latitudeId = await latitudeLabel.getAttribute('for');
			if (latitudeId) {
				await loggedInPage.locator(`#${latitudeId}`).clear();
				await loggedInPage.locator(`#${latitudeId}`).fill(post.latitude.toString());
			}

			const longitudeLabel = loggedInPage.locator('label:has-text("Longitude")');
			const longitudeId = await longitudeLabel.getAttribute('for');
			if (longitudeId) {
				await loggedInPage.locator(`#${longitudeId}`).clear();
				await loggedInPage.locator(`#${longitudeId}`).fill(post.longitude.toString());
			}

			// Publish post
			await loggedInPage.locator('.editor-post-publish-panel__toggle').click();
			await loggedInPage.locator('.editor-post-publish-button').click();
			await expect(
				loggedInPage.locator('.components-snackbar, .components-notice.is-success'),
			).toBeVisible();
		}

		// Verify coordinates persist after reload
		await loggedInPage.reload();

		const geoLocationButton = loggedInPage.getByRole('button', {
			name: 'ElasticPress Geo Location',
		});
		const isExpanded = await geoLocationButton.getAttribute('aria-expanded');

		if (isExpanded === 'false') {
			await geoLocationButton.click();
		}

		const latitudeLabel = loggedInPage.locator('label:has-text("Latitude")');
		const latitudeId = await latitudeLabel.getAttribute('for');
		if (latitudeId) {
			await expect(loggedInPage.locator(`#${latitudeId}`)).toHaveValue('40.717754');
		}

		const longitudeLabel = loggedInPage.locator('label:has-text("Longitude")');
		const longitudeId = await longitudeLabel.getAttribute('for');
		if (longitudeId) {
			await expect(loggedInPage.locator(`#${longitudeId}`)).toHaveValue('-74');
		}

		// Search ordering by distance
		await refreshIndex('post');
		await loggedInPage.goto('/?s=Test+Geo+Location+Post&orderby=geo_distance');

		// Check if only 3 posts are displayed
		await expect(loggedInPage.locator('article.post')).toHaveCount(3);

		// Check if the posts are sorted by distance
		await expect(loggedInPage.locator('article.post')).toHaveCount(3);
		await expect(loggedInPage.locator('article.post:nth-of-type(1) h2')).toContainText(
			'Jersey City',
		);
		await expect(loggedInPage.locator('article.post:nth-of-type(2) h2')).toContainText(
			'Stamford',
		);
		await expect(loggedInPage.locator('article.post:nth-of-type(3) h2')).toContainText(
			'Chicago',
		);
	});

	test('Does not display the field when coordinates are pre-set via a filter', async ({
		loggedInPage,
	}) => {
		await maybeEnableFeature('geo_location');

		// Activate plugin
		await goToAdminPage(loggedInPage, 'plugins.php');
		await activatePlugin(loggedInPage, 'geo-location-pre-geo-points', 'wpCli');

		await goToAdminPage(loggedInPage, 'post-new.php');
		await expect(
			loggedInPage.getByRole('button', { name: 'ElasticPress Geo Location' }),
		).not.toBeVisible();

		await deactivatePlugin(loggedInPage, 'geo-location-pre-geo-points', 'wpCli');
	});

	test('Display an error message using the `epLabs.GeoLocation.currentPositionError` action', async ({
		loggedInPage,
	}) => {
		await maybeEnableFeature('geo_location');

		// Activate plugin
		await activatePlugin(loggedInPage, 'geo-location-js-action', 'wpCli');

		await loggedInPage.addInitScript(() => {
			Object.defineProperty(window.navigator, 'geolocation', {
				value: {
					getCurrentPosition: (success: any, error: any) => {
						error({ code: 1, message: 'User denied' });
					},
				},
				writable: true,
			});
		});

		// Search ordering by distance
		await loggedInPage.goto('/?s=test&orderby=geo_distance');

		await expect(loggedInPage.locator('.ep-geo-location-error')).toContainText('User denied');

		await deactivatePlugin(loggedInPage, 'geo-location-js-action', 'wpCli');
	});

	test('Does not reload forever when the browser does not store the coordinates cookie', async ({
		loggedInPage,
	}) => {
		await maybeEnableFeature('geo_location');

		await loggedInPage.addInitScript(() => {
			Object.defineProperty(window.navigator, 'geolocation', {
				value: {
					getCurrentPosition: (success: any) => {
						success({ coords: { latitude: 40.712776, longitude: -74.005974 } });
					},
				},
				writable: true,
			});

			// Act like a browser that blocks the cookie.
			const cookie = Object.getOwnPropertyDescriptor(Document.prototype, 'cookie')!;
			Object.defineProperty(document, 'cookie', {
				configurable: true,
				get: () => cookie.get!.call(document),
				set: (value: string) => {
					if (!value.startsWith('ep_coordinates=')) {
						cookie.set!.call(document, value);
					}
				},
			});

			// Added before the Geo Location script's own listener on `document`, so it runs first.
			document.addEventListener('DOMContentLoaded', () => {
				(window as any).wp.hooks.addAction(
					'epLabs.GeoLocation.cookieNotStored',
					'ep-test',
					(coords: any) => {
						(window as any).epTestCookieNotStored = coords;
					},
				);
			});
		});

		let loads = 0;
		loggedInPage.on('load', () => {
			loads += 1;
		});

		await loggedInPage.goto('/?s=test&orderby=geo_distance');

		const coords = await loggedInPage.waitForFunction(
			() => (window as any).epTestCookieNotStored,
			null,
			{ timeout: 10000 },
		);

		expect(await coords.evaluate((value: any) => value.latitude)).toBe(40.712776);
		expect(loads).toBe(1);
	});
});
