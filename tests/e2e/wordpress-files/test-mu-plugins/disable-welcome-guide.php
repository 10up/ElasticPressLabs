<?php
/**
 * Plugin Name: Disable Welcome Guide
 * Description: Disable Welcome Guide automatically on fresh WordPress install
 * Version:     1.0.0
 * Author:      10up Inc.
 * License:     GPLv2 or later
 *
 * @package ElasticPress_Tests_E2e
 */

/*
 * The editors read the user's preferences from this user meta while the page is built. On a fresh
 * install it does not exist yet, so the welcome guides would show on the first visit, before the
 * script below runs. Without saved preferences, start with the guides closed.
 */
add_filter(
	'default_user_metadata',
	function ( $value, $object_id, $meta_key, $single ) {
		global $wpdb;

		if ( $wpdb->get_blog_prefix() . 'persisted_preferences' !== $meta_key ) {
			return $value;
		}

		$preferences = [
			'core/edit-post'    => [ 'welcomeGuide' => false ],
			'core/edit-widgets' => [ 'welcomeGuide' => false ],
		];

		return $single ? $preferences : [ $preferences ];
	},
	10,
	4
);

add_action(
	'enqueue_block_editor_assets',
	function () {
		wp_add_inline_script(
			'wp-data',
			"window.onload = function() {
				wp.data.dispatch('core/preferences').set('core/edit-widgets', 'welcomeGuide', false);
				wp.data.dispatch('core/preferences').set('core/edit-post', 'welcomeGuide', false);
			}"
		);
	},
	999
);
