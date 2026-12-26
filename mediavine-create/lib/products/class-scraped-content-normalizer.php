<?php
/**
 * Shared sanitizers for scraped product/list titles and thumbnails.
 *
 * @package Create
 */

namespace Mediavine\Create;

/**
 * Normalizes whitespace in titles and external thumbnail fields on scrape results.
 */
class Scraped_Content_Normalizer {

	/**
	 * Most candidate images kept from one scrape.
	 */
	const MAX_IMAGES = 12;

	/**
	 * Sanitize a scraped title by collapsing newlines and excess whitespace.
	 *
	 * @param string|null $title Raw title.
	 * @return string Sanitized title, or empty string when input is empty.
	 */
	public static function sanitize_title( $title ) {
		if ( empty( $title ) ) {
			return '';
		}

		$title = str_replace( [ "\r\n", "\r", "\n" ], ' ', (string) $title );
		$title = preg_replace( '/\s+/', ' ', $title );

		return trim( $title );
	}

	/**
	 * Copy external_thumbnail_url onto the thumbnail URI fields used by the editor.
	 *
	 * Accepts either an object or an array result shape (Products_API returns both).
	 *
	 * @param array|object $result Scrape or product result.
	 * @return array|object Same type as input, with thumbnail fields set when applicable.
	 */
	public static function apply_external_thumbnail( $result ) {
		if ( is_object( $result ) && ! empty( $result->external_thumbnail_url ) ) {
			$result->thumbnail_id         = null;
			$result->thumbnail_uri        = $result->external_thumbnail_url;
			$result->remote_thumbnail_uri = $result->external_thumbnail_url;
			return $result;
		}

		if ( is_array( $result ) && ! empty( $result['external_thumbnail_url'] ) ) {
			$result['thumbnail_id']         = null;
			$result['thumbnail_uri']        = $result['external_thumbnail_url'];
			$result['remote_thumbnail_uri'] = $result['external_thumbnail_url'];
		}

		return $result;
	}

	/**
	 * Clean the candidate images from a scrape, best first.
	 *
	 * The addresses come from someone else's page, so anything that isn't a plain
	 * public http(s) image address is dropped. This never makes a request or a DNS
	 * lookup; downloads are still checked by mv_create_safe_remote_get().
	 *
	 * @param mixed       $images List of URLs, or of arrays with `url` and optional `alt`, `width`, `height`.
	 * @param string|null $lead   The scrape's main image. Goes first, and is the only image when the list is empty.
	 * @return array[] List of `url` (string), `alt` (string), `width` and `height` (int, 0 when unknown).
	 */
	public static function sanitize_images( $images, $lead = null ) {
		$images = is_array( $images ) ? array_values( $images ) : [];
		if ( ! empty( $lead ) ) {
			array_unshift( $images, $lead );
		}

		$clean = [];
		foreach ( $images as $image ) {
			$image = is_array( $image ) ? $image : [ 'url' => $image ];
			$url   = self::sanitize_image_url( isset( $image['url'] ) ? $image['url'] : '' );
			if ( '' === $url ) {
				continue;
			}

			$alt    = isset( $image['alt'] ) && is_string( $image['alt'] ) ? sanitize_text_field( $image['alt'] ) : '';
			$width  = isset( $image['width'] ) && is_numeric( $image['width'] ) ? max( 0, (int) $image['width'] ) : 0;
			$height = isset( $image['height'] ) && is_numeric( $image['height'] ) ? max( 0, (int) $image['height'] ) : 0;

			$key = self::image_key( $url );
			if ( isset( $clean[ $key ] ) ) {
				// The lead arrives as a bare URL; keep what the list knows about it.
				$clean[ $key ]['alt'] = '' !== $clean[ $key ]['alt'] ? $clean[ $key ]['alt'] : $alt;
				if ( $url === $clean[ $key ]['url'] && ! $clean[ $key ]['width'] ) {
					$clean[ $key ]['width']  = $width;
					$clean[ $key ]['height'] = $height;
				}
				continue;
			}

			if ( count( $clean ) < self::MAX_IMAGES ) {
				$clean[ $key ] = compact( 'url', 'alt', 'width', 'height' );
			}
		}

		return array_values( $clean );
	}

	/**
	 * A scraped image address, or an empty string when it isn't safe to use.
	 *
	 * @param mixed $url Raw address.
	 * @return string
	 */
	private static function sanitize_image_url( $url ) {
		if ( ! is_string( $url ) ) {
			return '';
		}

		$url   = esc_url_raw( html_entity_decode( trim( $url ), ENT_QUOTES, 'UTF-8' ), [ 'http', 'https' ] );
		$parts = $url ? wp_parse_url( $url ) : false;
		if (
			! is_array( $parts ) ||
			empty( $parts['host'] ) ||
			! in_array( strtolower( isset( $parts['scheme'] ) ? $parts['scheme'] : '' ), [ 'http', 'https' ], true ) ||
			isset( $parts['user'] ) ||
			isset( $parts['pass'] ) ||
			( isset( $parts['port'] ) && ! in_array( (int) $parts['port'], [ 80, 443 ], true ) )
		) {
			return '';
		}

		// Stores serve photos from named hosts. Refusing every bare address covers the
		// private ranges and their odd spellings (127.1, 0x7f000001, [::1]) in one rule.
		$labels = explode( '.', rtrim( strtolower( $parts['host'] ), '.' ) );
		$last   = end( $labels );
		if (
			count( $labels ) < 2 ||
			preg_match( '/^(\d+|0x[0-9a-f]*)$/', $last ) ||
			in_array( $last, [ 'local', 'localhost', 'internal', 'lan', 'home', 'corp' ], true ) ||
			false !== strpos( $parts['host'], ':' )
		) {
			return '';
		}

		// Icons and logos, not photos.
		if ( preg_match( '/\.svgz?$/i', isset( $parts['path'] ) ? $parts['path'] : '' ) ) {
			return '';
		}

		return $url;
	}

	/**
	 * What makes two addresses the same photo: stores list one file at several sizes
	 * through its query string. Services that name the photo in the query keep it.
	 *
	 * @param string $url Clean image address.
	 * @return string
	 */
	private static function image_key( $url ) {
		$parts = wp_parse_url( $url );
		$path  = isset( $parts['path'] ) ? $parts['path'] : '';
		$key   = strtolower( $parts['host'] ) . $path;

		if ( ! empty( $parts['query'] ) && ! preg_match( '/\.(jpe?g|png|gif|webp|avif)$/i', $path ) ) {
			$key .= '?' . $parts['query'];
		}

		return $key;
	}
}
