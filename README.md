# ElasticPress Labs

> A developer-focused interface to enabling experimental [ElasticPress plugin](https://github.com/10up/ElasticPress/) features.

[![Support Level](https://img.shields.io/badge/support-active-green.svg)](#support-level) [![Tests](https://github.com/10up/ElasticPressLabs/actions/workflows/test.yml/badge.svg)](https://github.com/10up/ElasticPressLabs/actions/workflows/test.yml) [![Linting](https://github.com/10up/ElasticPressLabs/actions/workflows/lint.yml/badge.svg)](https://github.com/10up/ElasticPressLabs/actions/workflows/lint.yml) [![Release Version](https://img.shields.io/github/release/10up/ElasticPressLabs.svg)](https://github.com/10up/ElasticPressLabs/releases/latest) ![WordPress tested up to version](https://img.shields.io/badge/WordPress-v7.1%20tested-success.svg) [![GPLv2 License](https://img.shields.io/github/license/10up/ElasticPressLabs.svg)](https://github.com/10up/ElasticPressLabs/blob/develop/LICENSE.md)

**Please note:** `trunk` is the stable branch

## Overview

This plugin provides a developer-focused interface to commonly used filters without the need of being fully accessible and skipping the need of providing a streamlined user experience. It's meant to be an easy way to solve common issues without code changes.

## Documentation

ElasticPress Labs acts as an ElasticPress feature and registers its methods through the [ElasticPress Feature API](http://10up.github.io/ElasticPress/tutorial-feature-api.html). In this way the features added to this plugin will be immediately available in the ElasticPress interface.

This plugin provides a simple interface to enable and disable features.

## Requirements

* [Elasticsearch](https://www.elastic.co) 5.2+
* [PHP](https://php.net/) 7.4+
* [WordPress](http://wordpress.org) 6.2+
* [ElasticPress plugin](https://github.com/10up/ElasticPress/) 5.0.0+

AI Chat needs WordPress 7.0+ and ElasticPress 5.3.7+.

## Features

### AI Chat

Answer questions in wp-admin from your published content, with the sources of each answer cited. Answers are checked before they are shown, chat bots let you set up different instructions and models for different uses, and past conversations are listed in a History screen. Requires the Vector Embeddings feature, an AI provider, WordPress 7.0+, and ElasticPress 5.3.7+.

### AI Search Summary

Use the AI Search Summary block in your search results page to display an AI-generated summary of the search results.

The block gets the summary from the `elasticpress-labs/v1/ai-search-summary` REST API endpoint. As the block is displayed to all visitors, the endpoint is public, and every request to it sends a request to the AI service set in the feature. Depending on your traffic, consider:

* caching the summaries, returning the stored one with the `ep_ai_search_summary_pre_response` filter and storing new ones with the `ep_ai_search_summary_post_response` action;
* limiting the number of requests to that endpoint in your server, firewall, or CDN;
* refusing search terms with the `ep_ai_search_summary_is_valid_search_term` filter.

### Boolean Search Operators

Allow users to search using boolean operators such as AND, OR, NOT, and double quotes.

### Co-Authors Plus

If using the Co-Authors Plus plugin and the Protected Content feature, enable this feature to see correct results when listing posts by author name in the Admin Post List screen.

### External Content

List meta keys containing a path or a URL, and ElasticPress will index the content of that path or URL. For example, for a meta key called `meta_key` with `https://wordpress.org/news/wp-json/wp/v2/posts/16837` as its value, the JSON returned by that REST API endpoint will be indexed in a meta key called `ep_external_content_meta_key`.

ElasticPress reads whatever path or URL is stored in the listed meta keys, including files and addresses only the server can reach. Anyone who can edit a post can change its custom fields, so only list meta keys that untrusted users cannot edit, such as keys that start with an underscore (`_`).

### Geo Location

Allow users to search for posts based on their location. Optionally, set a Google Maps API key and easily store coordinates related to your content.

The Google Maps API key is sent to the browser of everyone who can edit posts, so restrict it in the Google Cloud console:

* *API restrictions:* Maps JavaScript API and Places API (New), or Places API if the site still uses the legacy integration.
* *Application restrictions:* your site's address as HTTP referrer (website).

Google does not accept keys restricted by HTTP referrer in the Geocoding API web service. If your code calls `GeoLocation::get_coordinates()`, which makes that request from the server, the key needs the Geocoding API enabled and cannot have an HTTP referrer restriction.

The address, latitude, and longitude are stored in the `ep_address`, `ep_latitude`, and `ep_longitude` post meta fields. These fields are available in the REST API, so they are public for any published post, even if your theme does not display them.

### Meta Key Pattern

Allow and deny meta fields from being indexed using regular expressions.

### Search Algorithm Version

Change the search algorithm used by your site. Current options are:

* *Default:* Use a fuzzy match approach which includes results that have misspellings, and also includes matches on only some of the words in the search. 
* *Version 3.5:* Search for the existence of all words in the search first, then return results based on how closely those words appear.
* *Version 4.0:* Search for all search terms in one field first, then prioritize them over search terms matched in different fields. Used by default on ElasticPress 4.0+. 

### Semantic Search

Search by meaning instead of by keywords. Enable kNN search and select one of the kNN variations in the Search Algorithm Version feature. Requires the Vector Embeddings feature.

### Search Templates

Search templates are Elasticsearch queries stored in [ElasticPress.io](https://www.elasticpress.io/) servers used by the [Search API](https://www.elasticpress.io/documentation/article/instant-results-post-search-api/).

### Users

Improve user search relevancy and query performance.

### Vector Embeddings

Store vector embeddings, a numerical representation of the indexed content that captures semantic relationships, generated with OpenAI or by an external process. Choose which post types, posts, and fields are embedded in the Vector Embeddings settings screen.

### WooCommerce Admin Subscription Search

Integration with the WooCommerce Subscriptions plugin. 

## Screenshots

Grouped as in the ElasticPress Features screen.

### AI

<details>
<summary>1. Vector Embeddings: generate embeddings with OpenAI or an external process.</summary>

![Vector Embeddings: generate embeddings with OpenAI or an external process.](.wordpress-org/screenshot-1.png)

</details>

<details>
<summary>2. Vector Embeddings settings: choose which posts are embedded and which fields are used.</summary>

![Vector Embeddings settings: choose which posts are embedded and which fields are used.](.wordpress-org/screenshot-2.png)

</details>

<details>
<summary>3. Semantic Search: search by meaning, using kNN queries.</summary>

![Semantic Search: search by meaning, using kNN queries.](.wordpress-org/screenshot-3.png)

</details>

<details>
<summary>4. AI Search Summary: show an AI-generated summary of the search results.</summary>

![AI Search Summary: show an AI-generated summary of the search results.](.wordpress-org/screenshot-4.png)

</details>

<!-- TODO (2.6.0): AI Chat screenshots, once the feature is final. -->

### Other

<details>
<summary>5. Boolean Search Operators: allow boolean operators in search queries.</summary>

![Boolean Search Operators: allow boolean operators in search queries.](.wordpress-org/screenshot-5.png)

</details>

<details>
<summary>6. Search Algorithm Version: choose between default, 3.5, 4.0, and the kNN algorithms added by Semantic Search.</summary>

![Search Algorithm Version: choose between default, 3.5, 4.0, and the kNN algorithms added by Semantic Search.](.wordpress-org/screenshot-6.png)

</details>

<details>
<summary>7. Meta Key Pattern: include or exclude meta keys with regular expressions.</summary>

![Meta Key Pattern: include or exclude meta keys with regular expressions.](.wordpress-org/screenshot-7.png)

</details>

<details>
<summary>8. External Content: index the content of paths or URLs stored in meta keys.</summary>

![External Content: index the content of paths or URLs stored in meta keys.](.wordpress-org/screenshot-8.png)

</details>

<details>
<summary>9. Geo Location: search posts based on their location.</summary>

![Geo Location: search posts based on their location.](.wordpress-org/screenshot-9.png)

</details>

<details>
<summary>10. Users: improve user search relevancy and query performance.</summary>

![Users: improve user search relevancy and query performance.](.wordpress-org/screenshot-10.png)

</details>

<details>
<summary>11. Search Templates: use Elasticsearch queries stored in ElasticPress.io.</summary>

![Search Templates: use Elasticsearch queries stored in ElasticPress.io.](.wordpress-org/screenshot-11.png)

</details>

<details>
<summary>12. Search Templates management: create and edit the templates stored in ElasticPress.io.</summary>

![Search Templates management: create and edit the templates stored in ElasticPress.io.](.wordpress-org/screenshot-12.png)

</details>

### Third Party Plugins

<details>
<summary>13. Co-Authors Plus: support for the Co-Authors Plus plugin.</summary>

![Co-Authors Plus: support for the Co-Authors Plus plugin.](.wordpress-org/screenshot-13.png)

</details>

<details>
<summary>14. WooCommerce Admin Subscription Search: search subscriptions in the admin.</summary>

![WooCommerce Admin Subscription Search: search subscriptions in the admin.](.wordpress-org/screenshot-14.png)

</details>

## Frequently Asked Questions

### Where do I report security bugs found in this plugin?

Please report security bugs found in the source code of the ElasticPress Labs plugin through the [Patchstack Vulnerability Disclosure  Program](https://patchstack.com/database/vdp/8c7c16e5-d9f1-48d7-9d44-1ec15688e8ed).  The Patchstack team will assist you with verification, CVE assignment, and notify the developers of this plugin.

## Support Level

**Active:** 10up is actively working on this, and we expect to continue work for the foreseeable future including keeping tested up to the most recent version of WordPress.  Bug reports, feature requests, questions, and pull requests are welcome.

## Changelog

A complete listing of all notable changes to ElasticPress Labs are documented in [CHANGELOG.md](https://github.com/10up/elasticpresslabs/blob/develop/CHANGELOG.md).

## Contributing

Please read [CODE_OF_CONDUCT.md](https://github.com/10up/elasticpresslabs/blob/develop/CODE_OF_CONDUCT.md) for details on our code of conduct, [CONTRIBUTING.md](https://github.com/10up/elasticpresslabs/blob/develop/CONTRIBUTING.md) for details on the process for submitting pull requests to us, and [CREDITS.md](https://github.com/10up/elasticpresslabs/blob/develop/CREDITS.md) for a listing of maintainers of, contributors to, and libraries used by ElasticPress Labs.

## Like what you see?

<p align="center">
<a href="http://10up.com/contact/"><img src="https://10up.com/uploads/2016/10/10up-Github-Banner.png" width="850"></a>
</p>
