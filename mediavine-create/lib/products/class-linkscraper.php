<?php

namespace Mediavine\Create;

class LinkScraper {
	/**
	 * Most of a page to read, in bytes. What we look for sits near the top, and a link
	 * can point at a huge file, which would run PHP out of memory if read whole.
	 */
	const MAX_PAGE_BYTES = 5 * MB_IN_BYTES;

	/**
	 * Answers that mean a site won't serve us right now, rather than a wrong link.
	 */
	const REFUSALS = [ 401, 402, 403, 406, 429, 451, 503 ];

	private $defaults;
	private $methods;

	/**
	 * @param array $defaults Default values for responses.
	 * @param array $methods  Extra methods to try, in addition to OpenGraph and others.
	 *                        Should be passed as an associative array with the keys
	 *                        'title', 'thumbnail_uri', or 'description', and the values
	 *                        being regex patterns used to scrape that property from
	 *                        an HTML document.
	 */
	function __construct(
		$defaults = [
			'title'                => '',
			'remote_thumbnail_uri' => '',
			'description'          => null,
		],
		$methods = []
	) {
		$this->defaults = $defaults;
		$this->methods  = array_merge(
			[
				// Ref: https://regex101.com/r/gM4jyh/1
				'open-graph' => [
					'title'                => '/(?:property="og:title"[^>]+content="([^"]+))|(?:content="([^"]+)[^>]+property="og:title")/',
					'remote_thumbnail_uri' => '/(?:property="og:image"[^>]+content="([^"]+))|(?:content="([^"]+)[^>]+property="og:image")/',
					'description'          => '/(?:property="og:description"[^>]+content="([^"]+))|(?:content="([^"]+)[^>]+property="og:description")/',
				],
				// Amazon product data must come from the Creators API, never from
				// scraping amazon.com — see Bulk_Scrape_API::scrape_amazon_url() and
				// Products_API::scrape(), which both refuse rather than fall back here.
				// These patterns are retained only for non-Amazon pages that happen to
				// use the same markup; they are deliberately not maintained against
				// Amazon's current DOM.
				'amazon'     => [
					'title'                => '/id="productTitle" class="a-size-large">\s*(.*?)\s*<\/span>/s',
					'remote_thumbnail_uri' => '/id="landingImage"\sdata-a-dynamic-image="{&quot;(.*?)&quot;/',
					'description'          => '/name="description" content="(.*?)"/',
				],
				'fallback'   => [
					'title'                => '/<title>(.*?)</',
					'remote_thumbnail_uri' => '/<img src="(.*?)"/',
				],
			], $methods
		);
	}

	/**
	 * Public method to execute a scrape
	 * @param  string $url      URL of resource to be scraped.
	 * @param  array  $priority Array of strings that correspond to scrape methods.
	 *                          Scrapes will be attempted in this order.
	 * @return array            Array
	 */
	public function scrape( $url, $priority = [ 'open-graph', 'amazon', 'fallback' ] ) {
		// Fetch through the SSRF-guarded helper so an authenticated user can't turn
		// this scraper into an SSRF that reflects internal content back in the REST
		// response. The helper validates the initial URL *and every redirect hop*
		// against a guard that (unlike WP's) also blocks link-local (169.254.x) and
		// CGNAT, returning a WP_Error for any unsafe hop.
		$response = mv_create_safe_remote_get( $url, [ 'limit_response_size' => self::MAX_PAGE_BYTES ] );

		// Early return if request fails or was blocked as unsafe.
		if ( is_wp_error( $response ) ) {
			return array_merge( $this->defaults, [ 'source' => 'default' ] );
		}

		// A non-2xx final response is an error/block page (e.g. a WAF 403 titled
		// "PBteen: 403 - Restricted Access"), not the product. Don't scrape it.
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 300 ) {
			return array_merge(
				$this->defaults,
				[
					'source'  => 'default',
					'refused' => in_array( $code, self::REFUSALS, true ),
				]
			);
		}

		// Set some defaults
		$data   = $this->defaults;
		$method = 'default';

		// Fill each property from the highest-priority method that matched it.
		// Stopping at the first method with *any* match loses properties that
		// method didn't cover: an Amazon page has a product image and a meta
		// description but no `og:title`, which used to yield a blank title even
		// though the `<title>` fallback would have found one.
		foreach ( $priority as $method_name ) {
			if ( ! isset( $this->methods[ $method_name ] ) ) {
				continue;
			}

			$matches = $this->process( $response['body'], $this->methods[ $method_name ] );

			if ( ! $matches ) {
				continue;
			}

			// Source reports the first method that contributed anything, as before.
			if ( 'default' === $method ) {
				$method = $method_name;
			}

			foreach ( $matches as $property => $value ) {
				if ( empty( $data[ $property ] ) && ! empty( $value ) ) {
					$data[ $property ] = $value;
				}
			}

			if ( $this->is_complete( $data ) ) {
				break;
			}
		}

		// If we don't have a match, return early with defaults
		if ( 'default' === $method ) {
			return array_merge( $this->defaults, [ 'source' => 'default' ] );
		}

		// Relative image paths are useless to the editor; resolve them against
		// the URL the page was actually served from (after redirects).
		$base           = isset( $response['mv_create_final_url'] ) ? $response['mv_create_final_url'] : $url;
		$data['images'] = $this->find_images( $response['body'], $base );

		if ( ! empty( $data['remote_thumbnail_uri'] ) ) {
			$data['remote_thumbnail_uri'] = \WP_Http::make_absolute_url( $data['remote_thumbnail_uri'], $base );
		}

		return array_merge( $data, [ 'source' => $method ] );
	}

	/**
	 * Every photo the page names for itself: its social images, then the photos in
	 * its product data. Unchecked; Scraped_Content_Normalizer::sanitize_images() does that.
	 *
	 * @param string $body HTML document.
	 * @param string $base URL that relative addresses are resolved against.
	 * @return string[]
	 */
	private function find_images( $body, $base ) {
		$images = [];

		preg_match_all( '/<meta\b[^>]*>/i', $body, $tags );
		foreach ( $tags[0] as $tag ) {
			if (
				preg_match( '/\b(?:property|name)\s*=\s*(["\'])(?:og:image(?::url|:secure_url)?|twitter:image(?::src)?)\1/i', $tag ) &&
				preg_match( '/\bcontent\s*=\s*(["\'])(.*?)\1/is', $tag, $content )
			) {
				$images[] = html_entity_decode( $content[2], ENT_QUOTES, 'UTF-8' );
			}
		}

		preg_match_all( '/<script\b[^>]*application\/ld\+json[^>]*>(.*?)<\/script>/is', $body, $scripts );
		foreach ( $scripts[1] as $json ) {
			$this->collect_product_images( json_decode( trim( $json ), true ), $images );
		}

		$absolute = [];
		foreach ( $images as $image ) {
			$image = trim( $image );
			if ( '' !== $image ) {
				$absolute[] = \WP_Http::make_absolute_url( $image, $base );
			}
		}

		return $absolute;
	}

	/**
	 * Add the photos of the first product found in a page's JSON-LD. Later products
	 * are usually "you may also like", so their photos would be the wrong item.
	 *
	 * @param mixed    $node   Decoded JSON-LD.
	 * @param string[] $images Addresses found so far, added to in place.
	 * @return bool True once a product with photos was found.
	 */
	private function collect_product_images( $node, &$images ) {
		if ( ! is_array( $node ) ) {
			return false;
		}

		$types = isset( $node['@type'] ) ? (array) $node['@type'] : [];
		if ( array_intersect( [ 'Product', 'ProductGroup' ], $types ) && ! empty( $node['image'] ) ) {
			$list = is_array( $node['image'] ) && wp_is_numeric_array( $node['image'] ) ? $node['image'] : [ $node['image'] ];
			foreach ( $list as $image ) {
				if ( is_array( $image ) ) {
					$image = isset( $image['contentUrl'] ) ? $image['contentUrl'] : ( isset( $image['url'] ) ? $image['url'] : '' );
				}
				if ( is_string( $image ) ) {
					$images[] = $image;
				}
			}
			return true;
		}

		foreach ( $node as $child ) {
			if ( $this->collect_product_images( $child, $images ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether every scrapable property already has a value.
	 *
	 * @param array $data Accumulated scrape results.
	 * @return bool True when no further method could add anything.
	 */
	private function is_complete( $data ) {
		foreach ( [ 'title', 'remote_thumbnail_uri', 'description' ] as $property ) {
			if ( empty( $data[ $property ] ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Handles a scrape.
	 * @param  string $body     HTML document
	 * @param  array  $patterns Array of regex patterns. Should have 'title',
	 *                          'remote_thumbnail_uri', and 'description' keys.
	 * @return array|null       Array of match data
	 */
	private function process( $body, $patterns ) {
		// Set bool flag for if we have a match. We might have a partial match,
		// in which case we would want to merge that with our results, but if we
		// don't have any match, we want to return a false-y value instead of defaults.
		$has_match = false;
		$data      = $this->defaults;

		// Check for matches for each property
		$properties = [ 'title', 'remote_thumbnail_uri', 'description' ];
		foreach ( $properties as $property ) {
			$match = null;
			// Skip over methods that don't exist.
			if ( isset( $patterns[ $property ] ) ) {
				preg_match( $patterns[ $property ], $body, $match );

				if ( is_array( $match ) ) {
					// We iterate over each subpattern by starting at 1st index.
					for ( $i = 1; $i < count( $match ); $i++ ) {
						// If a subpattern is matched, use it as the value.
						if ( isset( $match[ $i ] ) && $match[ $i ] && strlen( $match[ $i ] ) ) {
							// We have a match, so we want to return something from this function.
							$has_match         = true;
							$data[ $property ] = trim( $match[ $i ] );
							// We found a match, so we can stop.
							break;
						}
					}
				}
			}
		}

		// Return results
		return $has_match ? $data : null;
	}

}
