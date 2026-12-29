<?php
/**
 * Shared scrape primitives: Amazon Creators API, Create Studio services API, local LinkScraper.
 *
 * Callers compose these methods; there is no single orchestrator. Documented policies:
 *
 * - scrape_external(): Studio services when connected, else local LinkScraper; also
 *   falls back to local on services network/HTTP/empty failures. Surfaces Studio's
 *   own 429 as rate_limited without local fallback; a store's 429 is a failure like any other. Used by Bulk_Scrape_API and by
 *   Products_API::scrape_non_amazon when no ASIN is present.
 * - scrape_amazon(): Amazon Creators API only. Products_API returns wp_error (including 429) to
 *   the client. Bulk_Scrape_API falls through to scrape_external() on empty/error
 *   when affiliates are configured.
 *
 * Previously Products_API returned HTTP 401 `not_connected` when Studio was
 * disconnected; scrape_external() now uses the local LinkScraper fallback instead.
 *
 * @package Create
 */

namespace Mediavine\Create;

use Mediavine\Settings;
use Mediavine\Create\Helpers\Str;

/**
 * Scraper_Service shares Creators API / Studio / local scrape implementations.
 */
class Scraper_Service {

	/**
	 * Longest wait to ask for before trying again, in seconds.
	 */
	const MAX_RETRY_AFTER = 60;

	/**
	 * Create Studio services base URL.
	 *
	 * @var string
	 */
	private $services_api_url;

	/**
	 * @param string|null $services_api_url Override for tests; defaults to Plugin::$services_api_url.
	 */
	public function __construct( $services_api_url = null ) {
		$this->services_api_url = $services_api_url ? $services_api_url : Plugin::$services_api_url;
	}

	/**
	 * Attempt an Amazon Creators API scrape for an Amazon URL / ASIN.
	 *
	 * @param string      $url  URL (used to derive ASIN when not provided).
	 * @param string|null $asin Optional ASIN.
	 * @return array Success, empty, rate_limited (+ wp_error), wp_error, or skipped (no ASIN).
	 */
	public function scrape_amazon( $url, $asin = null ) {
		$amazon = Amazon_Adapter::get_instance();

		if ( empty( $asin ) ) {
			$asin = $amazon->get_asin_from_link( $url );
		}

		if ( empty( $asin ) || Str::length( $asin ) !== 10 ) {
			return [
				'status' => 'skipped',
				'reason' => 'no_asin',
			];
		}

		$products = $amazon->get_products_by_asin( $asin );

		if ( is_wp_error( $products ) ) {
			$error_data = $products->get_error_data();
			if ( isset( $error_data['status'] ) && 429 === (int) $error_data['status'] ) {
				return [
					'rate_limited' => true,
					'retry_after'  => 60,
					'wp_error'     => $products,
				];
			}

			return [
				'status'   => 'error',
				'wp_error' => $products,
				'asin'     => $asin,
			];
		}

		if ( empty( $products[ $asin ] ) ) {
			return [
				'status' => 'empty',
				'asin'   => $asin,
			];
		}

		$product = $products[ $asin ];
		$title   = Scraped_Content_Normalizer::sanitize_title(
			isset( $product['title'] ) ? $product['title'] : ''
		);

		return [
			'status'                 => 'success',
			'source'                 => 'amazon',
			'asin'                   => $asin,
			'data'                   => $product,
			// Convenience fields used by bulk scrape formatting.
			'title'                  => $title,
			'description'            => isset( $product['description'] ) ? $product['description'] : $title,
			'external_thumbnail_url' => isset( $product['external_thumbnail_url'] ) ? $product['external_thumbnail_url'] : null,
		];
	}

	/**
	 * Scrape via Create Studio services API, falling back to local LinkScraper.
	 *
	 * @param string $url URL to scrape.
	 * @return array
	 */
	public function scrape_external( $url ) {
		$api_token_setting = Settings::get_settings( 'mv_create_api_token' );

		if ( empty( $api_token_setting ) || empty( $api_token_setting->value ) ) {
			return $this->scrape_local( $url );
		}

		// Non-critical: scrape_local() is the fallback, so an open breaker just
		// means going straight to it. Scrapes routinely exceed VIP's 3s default.
		$response = Create_Studio_Client::request(
			'POST',
			'/scraper/scrape',
			[ 'url' => $url ],
			$api_token_setting->value,
			[
				'base_url'      => $this->services_api_url,
				'timeout'       => 15,
				'critical'      => false,
				'record_health' => false,
				// Studio relays the target site's 5xx/timeouts; those say nothing about Studio.
				'trip_breaker'  => false,
			]
		);

		if ( is_wp_error( $response ) ) {
			return $this->scrape_local( $url );
		}

		$status_code = $response['status_code'];

		if ( $this->is_studio_limit( $response ) ) {
			$headers     = $response['headers'];
			$retry_after = isset( $headers['retry-after'] ) ? (int) $headers['retry-after'] : 0;

			return [
				'rate_limited' => true,
				'retry_after'  => $retry_after > 0 ? min( $retry_after, self::MAX_RETRY_AFTER ) : 30,
			];
		}

		if ( $status_code < 200 || $status_code >= 300 ) {
			$result = $this->scrape_local( $url );
			if ( 'error' === $result['status'] ) {
				$message = $this->get_studio_error( $response );
				if ( $message ) {
					$result['error'] = $message;
				} elseif ( 429 === (int) $status_code ) {
					$result['error'] = $this->get_refusal_message();
				}
			}
			return $result;
		}

		$data = $response['data'];

		if ( empty( $data ) || ! isset( $data['data'] ) ) {
			return $this->scrape_local( $url );
		}

		$scraped_data = $data['data'];

		$thumbnail    = null;
		$image_fields = [ 'lead_image_url', 'image', 'og_image', 'thumbnail', 'external_thumbnail_url', 'remote_thumbnail_uri' ];
		foreach ( $image_fields as $field ) {
			if ( ! empty( $scraped_data[ $field ] ) ) {
				$thumbnail = $scraped_data[ $field ];
				break;
			}
		}

		$description = '';
		$desc_fields = [ 'description', 'dek', 'excerpt' ];
		foreach ( $desc_fields as $field ) {
			if ( ! empty( $scraped_data[ $field ] ) ) {
				$description = $scraped_data[ $field ];
				break;
			}
		}

		$thumbnail_alt = '';
		$alt_fields    = [ 'lead_image_alt', 'image_alt', 'og_image_alt' ];
		foreach ( $alt_fields as $field ) {
			if ( ! empty( $scraped_data[ $field ] ) ) {
				$thumbnail_alt = $scraped_data[ $field ];
				break;
			}
		}

		$title = Scraped_Content_Normalizer::sanitize_title(
			Scraped_Content_Normalizer::strip_shortcodes( isset( $scraped_data['title'] ) ? $scraped_data['title'] : '' )
		);

		// Shape compatible with Products_API (legacy services payload) and bulk.
		$normalized = array_merge(
			$scraped_data,
			[
				'title'                  => $title,
				'description'            => Scraped_Content_Normalizer::strip_shortcodes( $description ),
				'external_thumbnail_url' => $thumbnail,
				'remote_thumbnail_uri'   => $thumbnail,
				'thumbnail_uri'          => $thumbnail,
				'thumbnail_alt'          => $thumbnail_alt,
				// Studio versions without `images` leave just the lead image here.
				'images'                 => Scraped_Content_Normalizer::sanitize_images(
					isset( $scraped_data['images'] ) ? $scraped_data['images'] : [],
					$thumbnail
				),
				'source'                 => isset( $scraped_data['source'] ) ? $scraped_data['source'] : 'external-service',
			]
		);

		return [
			'status' => 'success',
			'source' => 'external-service',
			'data'   => $normalized,
		];
	}

	/**
	 * Whether Studio itself is asking us to slow down.
	 *
	 * Studio used to pass a store's 429 on as its own. That one has neither a wait
	 * time nor the wording of Studio's own limit.
	 *
	 * @param array $response Create_Studio_Client response.
	 * @return bool
	 */
	private function is_studio_limit( $response ) {
		if ( 429 !== (int) $response['status_code'] ) {
			return false;
		}

		$data = is_array( $response['data'] ) ? $response['data'] : [];

		return isset( $response['headers']['retry-after'] )
			|| in_array( 'Too many requests, please try again later', [ $data['error'] ?? '', $data['message'] ?? '' ], true );
	}

	/**
	 * Studio's explanation of why a store's page couldn't be read, if it gave one.
	 *
	 * @param array $response Create_Studio_Client response.
	 * @return string
	 */
	private function get_studio_error( $response ) {
		$message = isset( $response['data']['message'] ) ? $response['data']['message'] : '';

		// Studio answers 502 for a store's error. Older versions say no more than this.
		if ( 502 !== (int) $response['status_code'] || ! is_string( $message ) || 'Internal server error' === $message ) {
			return '';
		}

		return sanitize_text_field( $message );
	}

	/**
	 * What to say when a store won't let us read its page. Same wording as Studio's.
	 *
	 * @return string
	 */
	private function get_refusal_message() {
		return __( "Couldn't import from this site. It may be busy or limiting automatic requests right now, or it may not allow them. Try again later, or add the details by hand.", 'mediavine-create' );
	}

	/**
	 * Scrape using the local LinkScraper.
	 *
	 * @param string $url URL to scrape.
	 * @return array
	 */
	public function scrape_local( $url ) {
		$scraper = new LinkScraper();
		$result  = $scraper->scrape( $url );

		if ( empty( $result['title'] ) && empty( $result['remote_thumbnail_uri'] ) ) {
			return [
				'status' => 'error',
				'error'  => ! empty( $result['refused'] )
					? $this->get_refusal_message()
					: __( 'Could not scrape URL. No title or image found.', 'mediavine-create' ),
			];
		}

		$title     = Scraped_Content_Normalizer::sanitize_title( Scraped_Content_Normalizer::strip_shortcodes( isset( $result['title'] ) ? $result['title'] : '' ) );
		$thumbnail = isset( $result['remote_thumbnail_uri'] ) ? $result['remote_thumbnail_uri'] : null;

		$normalized = [
			'title'                  => $title,
			'description'            => Scraped_Content_Normalizer::strip_shortcodes( isset( $result['description'] ) ? $result['description'] : '' ),
			'external_thumbnail_url' => $thumbnail,
			'remote_thumbnail_uri'   => $thumbnail,
			'thumbnail_uri'          => $thumbnail,
			'images'                 => Scraped_Content_Normalizer::sanitize_images(
				isset( $result['images'] ) ? $result['images'] : [],
				$thumbnail
			),
			'source'                 => isset( $result['source'] ) ? $result['source'] : 'local-scraper',
		];

		return [
			'status' => 'success',
			'source' => 'local-scraper',
			'data'   => $normalized,
		];
	}
}
