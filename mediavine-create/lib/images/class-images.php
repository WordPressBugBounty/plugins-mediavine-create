<?php
namespace Mediavine\Create;

use Mediavine\Models;
use Mediavine\MV_DBI;
use Mediavine\Create\Helpers\Arr;
use Mediavine\Create\Helpers\Str;
use WP_REST_Server;

class Images {

	const DB_VERSION = '0.1.0';

	/**
	 * WP-Cron hook that advances the deferred image size queue.
	 */
	const QUEUE_CRON_HOOK = 'mv_create_step_image_queue';

	public $api_route = 'mv-images';

	public $api_version = 'v1';

	public static $api_services = null;

	public static $models = null;

	public $images_table = 'mv_images';

	public $images_api = null;

	public $images_models = null;

	public $images_views = null;

	/**
	 * @var Queue
	 */
	public static $image_queue = null;

	public static $image_sizes = null;

	/**
	 * Get size information for all currently-registered image sizes.
	 *
	 * @param array $image_sizes Array of image sizes
	 *
	 * @return array $sizes Data for all currently-registered image sizes.
	 * @uses   get_intermediate_image_sizes()
	 * @global $_wp_additional_image_sizes
	 */
	public static function get_image_sizes( $image_sizes = null ) {
		global $_wp_additional_image_sizes;

		$sizes = [];
		if ( empty( $image_sizes ) ) {
			$image_sizes = get_intermediate_image_sizes();
		}

		foreach ( $image_sizes as $_size ) {
			if ( in_array( $_size, [ 'thumbnail', 'medium', 'medium_large', 'large', 'full' ], true ) ) {
				$sizes[ $_size ]['width']  = get_option( "{$_size}_size_w" );
				$sizes[ $_size ]['height'] = get_option( "{$_size}_size_h" );
				$sizes[ $_size ]['crop']   = (bool) get_option( "{$_size}_crop" );
			} elseif ( isset( $_wp_additional_image_sizes[ $_size ] ) ) {
				$sizes[ $_size ] = [
					'width'  => $_wp_additional_image_sizes[ $_size ]['width'],
					'height' => $_wp_additional_image_sizes[ $_size ]['height'],
					'crop'   => $_wp_additional_image_sizes[ $_size ]['crop'],
				];
			}
		}

		return $sizes;
	}

	/**
	 * If we have functions that are needed, then load them
	 */
	public static function load_missing_wp_functions() {
		// if used as part of a queue, maybe require_once would be better?
		if ( ! function_exists( 'wp_generate_attachment_metadata' ) ) {
			include ABSPATH . 'wp-admin/includes/image.php';
		}

		if ( ! function_exists( 'wp_get_current_user' ) ) {
			include ABSPATH . 'wp-includes/pluggable.php';
		}
	}


	/**
	 * Defer image size generation
	 *
	 * @param int   $image_id Attachment image ID
	 * @param array $img_sizes Array of Created-supported image sizes. @see Creations_Views::add_images_to_creation()
	 *
	 * @return bool|void
	 */
	public static function generate_intermediate_sizes_deferred( $image_id, $img_sizes ) {
		self::load_missing_wp_functions();

		// this can happen if a card is published without an image
		if ( 0 === $image_id ) {
			return false;
		}

		$original_attach_data = wp_get_attachment_metadata( $image_id );
		if ( ! isset( $original_attach_data['sizes'] ) ) {
			return false;
		}

		if ( in_array( 'mv_create_1x1', array_keys( $original_attach_data['sizes'] ), true ) ) {
			return false;
		}

		$has_queued = self::$image_queue->dump();
		$ids        = wp_list_pluck( $has_queued, 'id' ); // wp_list_pluck can be intensive–perhaps array_filter could be used instead?
		if ( in_array( $image_id, $ids, true ) ) {
			return false;
		}

		self::$image_queue->push(
			[
				'id'    => $image_id,
				'sizes' => $img_sizes,
				'meta'  => $original_attach_data,
			]
		);

		self::schedule_queue_step();
	}

	/**
	 * Schedule a single WP-Cron event to process the image queue if none is pending.
	 *
	 * @param int|null $timestamp Unix timestamp to run the event. Defaults to now.
	 * @return void
	 */
	public static function schedule_queue_step( $timestamp = null ) {
		if ( wp_next_scheduled( self::QUEUE_CRON_HOOK ) ) {
			return;
		}

		if ( null === $timestamp ) {
			$timestamp = time();
		}

		wp_schedule_single_event( $timestamp, self::QUEUE_CRON_HOOK );
	}

	/**
	 * Generates all image sizes of an image uploaded to media
	 *
	 * Image sizes can be filtered with mv_intermediate_image_sizes_advanced
	 *
	 * @param int|string                 $image_id Attachment ID of the thumbnail
	 * @param array  List of image sizes
	 * @param array Attachment meta-data
	 *
	 * @return array|bool|int      Generated attachment metadata including new sizes
	 */
	public static function generate_intermediate_sizes( $image_id, array $img_sizes = [], array $original_attach_data = [] ) {
		self::load_missing_wp_functions();

		// $original_attach_data could be empty if generate_intermediate_sizes is called outside of a queue
		// check and populate accordingly
		if ( empty( $original_attach_data ) ) {
			$original_attach_data = wp_get_attachment_metadata( $image_id );
		}

		/**
		 * Filters to return early from generate_intermediate_sizes
		 *
		 * We have found some servers have issues with the core `wp_generate_attachment_metadata` function
		 *
		 * @param bool Default 'false'. Return 'true' to return early
		 *
		 * @return bool
		 */
		$return_early = apply_filters( 'mv_generate_intermediate_sizes_return_early', false );
		if ( $return_early ) {
			return $original_attach_data;
		}

		/**
		 * TODO: add Sentry reporting
		 */
		if ( 'array' !== gettype( $original_attach_data ) ) {
			return false;
		}

		// Filter out currently existing sizes
		if ( ! empty( $original_attach_data['sizes'] ) ) {
			foreach ( $img_sizes as $img_size => $img_meta ) {
				if ( ! empty( $original_attach_data['sizes'][ $img_size ] ) ) {
					unset( $img_sizes[ $img_size ] );
				}
			}
		}

		self::get_mv_intermediate_image_sizes( $img_sizes, $image_id );

		$attached_file = get_attached_file( $image_id );

		// No file found, so we will just return the current data
		if ( ! empty( $attached_file ) && 'string' !== gettype( $attached_file ) ) {
			return $original_attach_data;
		}

		$new_attach_data = wp_generate_attachment_metadata( $image_id, $attached_file );

		// Merge to original attach data so we don't lose other image sizes or metadata
		if ( ! empty( $new_attach_data['sizes'] ) ) {
			if ( ! empty( $original_attach_data['sizes'] ) ) {
				$original_attach_data['sizes'] = array_merge( $original_attach_data['sizes'], $new_attach_data['sizes'] );
			} else {
				$original_attach_data['sizes'] = $new_attach_data['sizes'];
			}
		}

		wp_update_attachment_metadata( $image_id, $original_attach_data );
	}

	/**
	 * Generate and persist base WordPress attachment metadata for an image.
	 *
	 * Used after sideloading an image (see {@see self::download_image_from_url()})
	 * and to backfill images that were imported without metadata. Only the
	 * standard WordPress sub-sizes are generated here — the Create-specific
	 * `mv_create_*` sizes are stripped by the global
	 * `disable_intermediate_image_sizes` filter and generated lazily on render
	 * (see {@see self::check_image_size()}) — keeping this light enough to run
	 * inline during REST requests without timing out on bulk operations.
	 *
	 * Generation is wrapped defensively so a single unreadable or oversized image
	 * cannot abort a larger request (such as a bulk list scrape downloading many
	 * images at once).
	 *
	 * @param int         $attach_id Attachment ID.
	 * @param string|null $file      Optional absolute path to the file. Looked up when omitted.
	 *
	 * @return array|false Generated attachment metadata, or false on failure.
	 */
	public static function generate_base_attachment_metadata( $attach_id, $file = null ) {
		$attach_id = (int) $attach_id;
		if ( ! $attach_id ) {
			return false;
		}

		self::load_missing_wp_functions();

		if ( empty( $file ) ) {
			$file = get_attached_file( $attach_id );
		}

		if ( empty( $file ) || ! file_exists( $file ) ) {
			return false;
		}

		try {
			$attach_data = wp_generate_attachment_metadata( $attach_id, $file );
		} catch ( \Throwable $e ) {
			return false;
		}

		if ( empty( $attach_data ) ) {
			return false;
		}

		wp_update_attachment_metadata( $attach_id, $attach_data );

		return $attach_data;
	}

	/**
	 * Get the Create image sizes
	 *
	 * @param array $img_sizes
	 * @param int   $image_id
	 */
	public static function get_mv_intermediate_image_sizes( $img_sizes, $image_id ) {

		self::$image_sizes = apply_filters( 'mv_intermediate_image_sizes_advanced', $img_sizes, $image_id );

		add_filter(
			'intermediate_image_sizes_advanced',
			[ 'Mediavine\Create\Images', 'set_intermediate_image_sizes_for_generation' ],
			556
		);
	}

	/**
	 * Set Create-specific image sizes for generation
	 *
	 * @param array $new_sizes Associative array of image sizes to be created.
	 *
	 * @return array
	 */
	public static function set_intermediate_image_sizes_for_generation( $new_sizes ) {
		// Pull attachment meta-data and look for "generated" flag
		$sizes_to_generate = self::$image_sizes;

		if ( ! empty( $sizes_to_generate ) ) {
			return $sizes_to_generate;
		} else {
			return $new_sizes;
		}
	}

	/**
	 * Prepare image metadata
	 *
	 * @param array $params
	 *
	 * @return array with additional values
	 */
	public static function prep_image( $params ) {
		if ( ! empty( $params['object_id'] ) ) {
			if ( empty( $params['image_size'] ) ) {
				$params['image_size'] = 'full';
			}

			$image_meta = wp_get_attachment_metadata( $params['object_id'] );
			$image_data = wp_get_attachment_image_src( $params['object_id'], $params['image_size'] );
			$image_full = wp_get_attachment_image_src( $params['object_id'], 'full' );

			$params['image_url']           = $image_data ? $image_data[0] : null;
			$params['image_url_full_size'] = $image_full ? $image_full[0] : null;
			$params['image_srcset']        = ''; // wpdb:insert won't insert NULL
			$params['image_srcset_sizes']  = ''; // wpdb:insert won't insert NULL

			// A video has metadata but no image source.
			if ( is_array( $image_meta ) && $image_data ) {
				$size_array   = [ $image_data[1], $image_data[2] ];
				$srcset       = wp_calculate_image_srcset( $size_array, $image_data[0], $image_meta, $params['object_id'] );
				$srcset_sizes = wp_calculate_image_sizes( $size_array, $image_data[0], $image_meta, $params['object_id'] );

				if ( $srcset && $srcset_sizes ) {
					$params['image_srcset']       = $srcset;
					$params['image_srcset_sizes'] = $srcset_sizes;
				}
			}
		}

		return $params;
	}

	/**
	 * Returns HTML image with srcset data
	 *
	 * @param array|string $image Image array with 'image_url', 'image_srcset'
	 *                      (optional), and 'image_srcset_sizes' (optional).
	 *                      String also accepted with just image URL.
	 * @param string       $image_alt_text Image alt text
	 *
	 * @return string HTML <img> tag
	 */
	public static function mv_image_tag( $image, $image_meta, $image_alt_text = null ) {
		$img_tag    = null;
		$img_url    = null;
		$img_class  = null;
		$srcset     = null;
		$pinterest  = null;
		$attributes = ' ';

		if ( is_string( $image ) ) {
			$img_url = esc_url( $image );
		}

		if ( is_array( $image ) ) {
			if ( ! empty( $image['image_url'] ) ) {
				$img_url = esc_url( $image['image_url'] );
			}
			$srcset_data = self::get_render_srcset( $image );
			if ( $srcset_data ) {
				$srcset = ' srcset="' . esc_attr( $srcset_data['srcset'] ) . '" sizes="' . esc_attr( $srcset_data['sizes'] ) . '"';
			}
		}

		if ( ! empty( $image_meta['class'] ) ) {
			$img_class = ' class="' . $image_meta['class'] . '"';
		}

		// $image can be a bare URL string (see docblock and line above), so only
		// read the size when it is the documented array form. Accessing a string
		// offset by key would fatal on PHP 8.
		$image_size = is_array( $image ) && isset( $image['image_size'] ) ? $image['image_size'] : null;
		if ( 'mv_create_vert' !== $image_size ) {
			$attributes .= 'data-pin-nopin="true" ';
		}

		// Always display alt attribute, even if empty for HTML validation
		$attributes .= 'alt="' . esc_attr( $image_alt_text ) . '" ';

		// Add width and height attributes to prevent CLS
		if ( ! empty( $image_meta['width'] ) && ! empty( $image_meta['height'] ) ) {
			$img_width  = intval( $image_meta['width'] );
			$img_height = intval( $image_meta['height'] );

			// For unconstrained sizes (height 9999), use actual image dimensions
			if ( $img_height >= 9999 && is_array( $image ) && ! empty( $image['object_id'] ) ) {
				$actual_size = wp_get_attachment_image_src( $image['object_id'], $image['image_size'] );
				if ( ! empty( $actual_size ) ) {
					$img_width  = $actual_size[1];
					$img_height = $actual_size[2];
				}
			}

			if ( $img_height < 9999 ) {
				$attributes .= 'width="' . $img_width . '" ';
				$attributes .= 'height="' . $img_height . '" ';
			}
		}

		// Add fetchpriority for the first card image (LCP optimization)
		if ( ! Creations_Views::$lcp_image_rendered ) {
			$attributes .= 'fetchpriority="high" ';
			Creations_Views::$lcp_image_rendered = true;
		}

		// Full resolution image for pinterest
		if ( ! empty( $image['image_url_full_size'] ) && $image['image_url_full_size'] !== $img_url ) {
			$pinterest = ' data-pin-media="' . $image['image_url_full_size'] . '"';
		}

		if ( ! empty( $img_url ) ) {
			$img_tag = '<img src="' . $img_url . '"' . $img_class . $attributes . $srcset . $pinterest . '>';
		}

		return $img_tag;
	}

	/**
	 * Get srcset/sizes for a card image, calculated at render time.
	 *
	 * The srcset stored in mv_images is calculated when the image is saved, so it
	 * goes stale when uploads move to a CDN/offload bucket (e.g. Cloudflare R2)
	 * or an offload plugin only filters srcset URLs on the front end. Stale
	 * candidates 404 and browsers pick them over a working src, leaving a
	 * broken image. Recalculating here runs core's current srcset filters, and
	 * candidates are then moved to src's folder for offload plugins that only
	 * rewrite attachment URLs (not srcset).
	 *
	 * @param array $image Card image row with 'image_url' and optionally 'object_id',
	 *                     'image_srcset', and 'image_srcset_sizes'.
	 *
	 * @return array{srcset: string, sizes: string}|null
	 */
	public static function get_render_srcset( $image ) {
		if ( empty( $image['image_url'] ) ) {
			return null;
		}

		if ( ! empty( $image['object_id'] ) ) {
			$image_meta = wp_get_attachment_metadata( (int) $image['object_id'] );

			if ( is_array( $image_meta ) ) {
				$size_array = wp_image_src_get_dimensions( $image['image_url'], $image_meta, (int) $image['object_id'] );

				if ( $size_array ) {
					$srcset = wp_calculate_image_srcset( $size_array, $image['image_url'], $image_meta, (int) $image['object_id'] );
					$sizes  = wp_calculate_image_sizes( $size_array, $image['image_url'], $image_meta, (int) $image['object_id'] );

					if ( $srcset && $sizes ) {
						return [
							'srcset' => self::rebase_srcset_to_src( $srcset, $image['image_url'], $image_meta ),
							'sizes'  => $sizes,
						];
					}
				}
			}
		}

		// Fall back to the stored srcset, but only if every candidate lives on
		// the same host as src — a host mismatch means the stored URLs are stale.
		if ( empty( $image['image_srcset'] ) || empty( $image['image_srcset_sizes'] ) ) {
			return null;
		}

		$src_host = wp_parse_url( $image['image_url'], PHP_URL_HOST );
		foreach ( explode( ',', $image['image_srcset'] ) as $candidate ) {
			$candidate_url = strtok( trim( $candidate ), ' ' );
			if ( wp_parse_url( $candidate_url, PHP_URL_HOST ) !== $src_host ) {
				return null;
			}
		}

		return [
			'srcset' => $image['image_srcset'],
			'sizes'  => $image['image_srcset_sizes'],
		];
	}

	/**
	 * Point srcset candidates at the same folder as src.
	 *
	 * Core builds srcset URLs from the local uploads base URL. Offload plugins
	 * that rewrite attachment URLs (so src is on the CDN) but don't filter
	 * wp_calculate_image_srcset leave every candidate pointing at local files
	 * that no longer exist. All sizes of an attachment share one folder, so
	 * src's folder is where the other sizes live too.
	 *
	 * @param string $srcset     Srcset from wp_calculate_image_srcset().
	 * @param string $image_src  Card image src URL.
	 * @param array  $image_meta Attachment metadata.
	 *
	 * @return string
	 */
	public static function rebase_srcset_to_src( $srcset, $image_src, $image_meta ) {
		if ( empty( $image_meta['file'] ) ) {
			return $srcset;
		}

		$relative_dir = _wp_get_attachment_relative_path( $image_meta['file'] );
		$local_dir    = trailingslashit( wp_get_upload_dir()['baseurl'] ) . ( $relative_dir ? trailingslashit( $relative_dir ) : '' );
		$src_dir      = trailingslashit( dirname( strtok( $image_src, '?#' ) ) );

		// Compare without scheme; core may switch srcset URLs to https to match src.
		$local_dir_no_scheme = preg_replace( '#^https?:#', '', $local_dir );
		if ( preg_replace( '#^https?:#', '', $src_dir ) === $local_dir_no_scheme ) {
			return $srcset;
		}

		// Callback so "$" or "\" in src's folder isn't read as a backreference.
		return preg_replace_callback(
			'#https?:' . preg_quote( $local_dir_no_scheme, '#' ) . '#',
			static function () use ( $src_dir ) {
				return $src_dir;
			},
			$srcset
		);
	}

	public static function is_image_correct_dimensions( $img_id, $img_size ) {
		$img_meta  = wp_get_attachment_image_src( $img_id, $img_size );
		$size_meta = self::get_image_sizes( [ $img_size ] );

		if ( is_array( $img_meta ) && is_array( $size_meta )
			&& ! empty( $size_meta[ $img_size ] )
			&& $img_meta[1] >= $size_meta[ $img_size ]['width']
			&& $img_meta[2] >= $size_meta[ $img_size ]['height']
		) {
			return true;
		}
		return false;
	}

	/**
	 * Ordered list of Create image resolution suffixes (low → high).
	 *
	 * Filterable via `mv_create_image_resolutions` so card rendering, JSON-LD,
	 * and internal size selection stay in sync when the list is customized.
	 *
	 * @return array
	 */
	public static function resolutions() {
		return apply_filters(
			'mv_create_image_resolutions',
			[
				'_medium_res',
				'_medium_high_res',
				'_high_res',
			]
		);
	}

	/**
	 * Whether an image size name already includes a resolution suffix.
	 *
	 * Callers that pick the best size via get_highest_available_image_size()
	 * should skip these variants so each base size is processed once.
	 *
	 * @param string $image_size Image size name (e.g. mv_create_1x1_high_res).
	 * @return bool
	 */
	public static function size_has_resolution_suffix( $image_size ) {
		foreach ( self::resolutions() as $resolution ) {
			// Match the historic truthy-strpos check: suffixes never appear at
			// offset 0 for Create size names (they always follow a base size).
			if ( strpos( $image_size, $resolution ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Prepends base sizes for each ratio if they don't exist using the lowest available matching ratio
	 *
	 * @param array $current_sizes Current list of sizes with data
	 * @return array List of sizes with required base ratios
	 */
	public static function get_required_base_sizes( $current_sizes ) {
		$required_ratios = [
			'1x1',
			'4x3',
			'16x9',
		];
		$resolutions     = self::resolutions();
		foreach ( $required_ratios as $required_ratio ) {
			if ( ! array_key_exists( 'mv_create_' . $required_ratio, $current_sizes ) ) {
				// Add first matching ratio
				foreach ( $resolutions as $resolution ) {
					if ( array_key_exists( 'mv_create_' . $required_ratio . $resolution, $current_sizes ) ) {
						// Reverse results we need these at the beginning of the array
						$current_sizes = array_reverse( $current_sizes, true );

						$current_sizes[ 'mv_create_' . $required_ratio ] = $current_sizes[ 'mv_create_' . $required_ratio . $resolution ];

						// Correct the image size if it exists
						if ( array_key_exists( 'image_size', $current_sizes[ 'mv_create_' . $required_ratio ] ) ) {
							$current_sizes[ 'mv_create_' . $required_ratio ]['image_size'] = 'mv_create_' . $required_ratio;
						}

						// Reset the array order
						$current_sizes = array_reverse( $current_sizes, true );
					break;
					}
				}
			}
		}

		return $current_sizes;
	}

	/**
	 * Guarantees that available image sizes are an associative array
	 *
	 * @param array $available_sizes Current array of image sizes
	 * @return array Associative array of index sizes
	 */
	public static function get_available_image_sizes( $available_sizes ) {
		if ( ! Arr::isAssoc( $available_sizes ) ) {
			$fixed_available_sizes = [];
			foreach ( $available_sizes as $available_size ) {
				if ( ! empty( $available_size['image_size'] ) ) {
					$fixed_available_sizes[ $available_size['image_size'] ] = $available_size;
				}
			}
			$available_sizes = $fixed_available_sizes;
		}

		// Make sure base sizes exist or we will lose available image sizes
		$available_sizes = self::get_required_base_sizes( $available_sizes );

		return $available_sizes;
	}


	/**
	 * Finds the highest available resolution with the correct ratio
	 *
	 * When a hard-cropped intermediate is missing from attachment metadata and
	 * the original is larger than that registered size, returns 'full' instead
	 * of the base size name. Passing a missing base size into
	 * wp_get_attachment_image() makes core's image_downsize() constrain the
	 * full-res URL to the base dimensions (e.g. 180px for a square source
	 * against mv_create_16x9), which stamps a tiny sizes attribute and causes
	 * browsers to pick a grainy srcset candidate.
	 *
	 * Unconstrained sizes (height sentinel 9999, e.g. mv_create_vert) are
	 * never rewritten to 'full' — callers like View_Loader key off the Create
	 * size name, and downsize correctly only caps width for those sizes.
	 *
	 * @param int    $img_id Image ID
	 * @param string $img_size Un-suffixed size resolution to test against
	 * @param array  $available_sizes (Optional) List of sizes to test against
	 * @return  string                    Highest possible resolution image size
	 */
	public static function get_highest_available_image_size( $img_id, $img_size, $available_sizes = null ) {
		$prefix      = $img_size;
		$image_sizes = self::get_image_sizes();
		$resolutions = self::resolutions();

		foreach ( $image_sizes as $size => $size_meta ) {
			foreach ( $resolutions as $resolution ) {
				if ( is_array( $available_sizes ) ) {
					// Don't check images that aren't available
					if ( empty( $available_sizes[ $prefix . $resolution ] ) ) {
						continue;
					}
				}

				if ( $size === $prefix . $resolution ) {
					$is_bigger_size = static::is_image_correct_dimensions( $img_id, $size );
					if ( $is_bigger_size ) {
						$img_size = $size;
					}
				}
			}
		}

		$meta = wp_get_attachment_metadata( $img_id );
		if ( ! empty( $meta['sizes'][ $img_size ] ) ) {
			return $img_size;
		}

		$registered = self::get_image_sizes( [ $img_size ] );
		if ( empty( $registered[ $img_size ] ) ) {
			return $img_size;
		}

		// Soft / unconstrained sizes use height 9999 as a sentinel — never fall
		// back to full based on dimension math that cannot succeed.
		if ( self::is_unconstrained_image_size( $registered[ $img_size ] ) ) {
			return $img_size;
		}

		if (
			! empty( $meta['width'] ) &&
			! empty( $meta['height'] ) &&
			(
				(int) $meta['width'] > (int) $registered[ $img_size ]['width'] ||
				(int) $meta['height'] > (int) $registered[ $img_size ]['height']
			)
		) {
			return 'full';
		}

		return $img_size;
	}

	/**
	 * Advance the deferred image size queue by one item.
	 *
	 * Intended for WP-Cron (see process_image_queue). Keeps a cheap empty-queue
	 * exit so accidental callers do not pay for lock/transient work.
	 *
	 * The queue lock transient already has a TTL (lock_timeout); do not unlock
	 * before stepping — that defeated concurrency protection.
	 *
	 * @return mixed Result of Queue::step — null if empty, false if locked, else callback result.
	 */
	public function step_queue() {
		if ( empty( self::$image_queue->dump() ) ) {
			return null;
		}

		return self::$image_queue->step(
			function ( $item ) {
				self::generate_intermediate_sizes( $item['id'], $item['sizes'], $item['meta'] );
			}
		);
	}

	/**
	 * WP-Cron callback: step one queued image, then re-schedule while work remains.
	 *
	 * @return void
	 */
	public function process_image_queue() {
		$result = $this->step_queue();

		// Another request holds the lock — try again shortly.
		if ( false === $result ) {
			self::schedule_queue_step( time() + 30 );
			return;
		}

		if ( ! empty( self::$image_queue->dump() ) ) {
			self::schedule_queue_step();
		}
	}

	/**
	 * Checks that Create sizes exist for ID and generates if they don't
	 *
	 * Probes $size (default mv_create_1x1). Callers that render a different
	 * ratio must pass that size — otherwise an attachment that already has
	 * 1x1 crops will early-return and never generate the ratio actually needed
	 * (e.g. 16:9 on numbered lists). Images smaller than the probed size will
	 * regenerate on each check; that should be rare.
	 *
	 * Unconstrained sizes (height 9999) never match registered dimensions
	 * exactly, so those are treated as present once the metadata key exists.
	 *
	 * @param int|string $image_id ID of the image to check
	 * @param array      $create_image_sizes Sizes to be generated if they exist
	 * @param string     $size Size name to probe for existence
	 * @param boolean    $return Return the $image_meta
	 * @return array|void Image meta if $return is true
	 */
	public static function check_image_size( $image_id, $create_image_sizes = [], $size = 'mv_create_1x1', $return = false ) {
		$image_sizes = self::get_image_sizes();

		// We will check for our 1x1 image, but in the case it's been filtered out, we return
		if ( empty( $image_sizes[ $size ] ) ) {
			return;
		}

		$registered = $image_sizes[ $size ];

		// Soft / unconstrained sizes: registered height is a sentinel (9999),
		// so exact dimension matching never succeeds. Presence in metadata is
		// enough to avoid regenerating on every page load.
		if ( self::is_unconstrained_image_size( $registered ) ) {
			$attach_meta = wp_get_attachment_metadata( $image_id );
			if ( ! empty( $attach_meta['sizes'][ $size ] ) ) {
				if ( $return ) {
					return wp_get_attachment_image_src( $image_id, $size );
				}

				return;
			}
		} else {
			$image_meta = wp_get_attachment_image_src( $image_id, $size );

			// Check given image with correct size and return true if correct
			if (
				! empty( $image_meta ) &&
				(int) $registered['width'] === (int) $image_meta[1] &&
				(int) $registered['height'] === (int) $image_meta[2]
			) {
				if ( $return ) {
					return $image_meta;
				}

				return;
			}
		}

		// Generate image sizes
		self::generate_intermediate_sizes( $image_id, $image_sizes );

		if ( $return ) {
			return wp_get_attachment_image_src( $image_id, $size );
		}
	}

	/**
	 * Whether a registered Create size uses an unconstrained height sentinel.
	 *
	 * @param array $size_meta Registered size meta with width/height.
	 * @return bool
	 */
	public static function is_unconstrained_image_size( $size_meta ) {
		return is_array( $size_meta )
			&& ! empty( $size_meta['height'] )
			&& (int) $size_meta['height'] >= 9999;
	}

	/**
	 * Largest image file to import, in bytes. Real photos are well under this.
	 */
	const MAX_IMPORT_BYTES = 25 * MB_IN_BYTES;

	/**
	 * Most pixels to import. A small file can still unpack into a picture that takes
	 * minutes to resize.
	 */
	const MAX_IMPORT_PIXELS = 100000000;

	/**
	 * Images this request skipped for being too large: the attachment each item keeps
	 * instead (0 for none), by image URL.
	 *
	 * @var int[]
	 */
	private static $skipped_large_images = [];

	/**
	 * Note that an item keeps another image in place of one that was too large.
	 *
	 * @param string $url           URL that was skipped. Ignored if it wasn't.
	 * @param int    $attachment_id Attachment the item keeps.
	 */
	public static function keep_instead_of_large_image( $url, $attachment_id ) {
		if ( isset( self::$skipped_large_images[ $url ] ) ) {
			self::$skipped_large_images[ $url ] = (int) $attachment_id;
		}
	}

	/**
	 * Tell the editor which images a save left out for being too large, and what is saved instead.
	 *
	 * @param \WP_HTTP_Response $response REST response.
	 *
	 * @return \WP_HTTP_Response
	 */
	public static function add_large_image_header( $response ) {
		if ( self::$skipped_large_images && $response instanceof \WP_HTTP_Response ) {
			$value = '';
			$sent  = [];
			foreach ( self::$skipped_large_images as $url => $id ) {
				$sent[ $url ] = [
					'id'  => $id,
					'uri' => $id ? (string) wp_get_attachment_url( $id ) : '',
				];
				$next         = rawurlencode( wp_json_encode( $sent ) );
				// Servers limit header size. The next save reports the rest.
				if ( strlen( $next ) > 4000 ) {
					break;
				}
				$value = $next;
			}
			$response->header( 'X-Create-Image-Too-Large', $value ? $value : '1' );
			self::$skipped_large_images = [];
		}

		return $response;
	}

	/**
	 * Whether WordPress can resize an image without running PHP out of memory. That is
	 * a fatal error, so it has to be worked out beforehand.
	 *
	 * @param string $file      Path to the image.
	 * @param string $mime_type Image mime type.
	 *
	 * @return bool
	 */
	private static function can_resize_image( $file, $mime_type ) {
		$size = @getimagesize( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- unreadable images are handled below.
		if ( empty( $size[0] ) || empty( $size[1] ) ) {
			return true;
		}

		$pixels = $size[0] * $size[1];
		if ( $pixels > self::MAX_IMPORT_PIXELS ) {
			return false;
		}

		// Only PHP's own copy of GD counts against the memory limit; Imagick and a system GD don't.
		$editor = _wp_image_editor_choose(
			[
				'path'      => $file,
				'mime_type' => $mime_type,
			]
		);
		if ( ! $editor || ! is_a( $editor, 'WP_Image_Editor_GD', true ) || ! defined( 'GD_BUNDLED' ) || ! GD_BUNDLED ) {
			return true;
		}

		// WordPress does the same before it resizes.
		wp_raise_memory_limit( 'image' );
		$limit = wp_convert_hr_to_bytes( ini_get( 'memory_limit' ) );
		if ( $limit <= 0 ) {
			return true;
		}

		// GD holds 4 bytes a pixel, plus the file while it opens or the smaller copies (about 40 MB at most) after.
		$original = $pixels * 4;
		$needed   = $original + max( filesize( $file ), min( $original, 40 * MB_IN_BYTES ) );

		return memory_get_usage() + $needed < $limit;
	}

	/**
	 * Build the filename, including extension, a sideloaded image should be saved as.
	 *
	 * The extension follows the real mime type of the image rather than the URL, so a
	 * PNG served from an extension-less (or mislabeled) URL is not saved as a `.jpg`.
	 *
	 * @param string       $img_src   URL the image was downloaded from.
	 * @param string|false $mime_type Detected mime type of the image data, if any.
	 *
	 * @return string Sanitized filename. Not yet checked for uniqueness.
	 */
	public static function get_sideload_filename( $img_src, $mime_type = false ) {
		// Use the URL path only, so a query string doesn't end up in the filename.
		$url_path = wp_parse_url( $img_src, PHP_URL_PATH );
		$img_name = sanitize_file_name( basename( (string) $url_path ) );
		if ( '' === $img_name ) {
			$img_name = 'image';
		}

		$url_filetype = wp_check_filetype( $img_name, null );

		// The URL's extension already matches the image (or we can't tell what the image is).
		if ( $url_filetype['type'] && ( ! $mime_type || $url_filetype['type'] === $mime_type ) ) {
			return $img_name;
		}

		$extension = 'jpg';
		if ( $mime_type ) {
			$extensions = array_search( $mime_type, wp_get_mime_types(), true );
			if ( $extensions ) {
				$extension = explode( '|', $extensions )[0];
			}
		}

		// Swap out a recognized-but-wrong extension; otherwise there is none to replace.
		if ( $url_filetype['ext'] ) {
			$img_name = substr( $img_name, 0, -1 * ( strlen( $url_filetype['ext'] ) + 1 ) );
		}

		return $img_name . '.' . $extension;
	}

	/**
	 * Download an image from a url and add to WP Media library
	 *
	 * @param string $img_src       URL of the image to download.
	 * @param int    $attachment_id Attachment to keep if the download is the same file.
	 *
	 * @return false|int|\WP_Error|null
	 */
	public static function download_image_from_url( $img_src, $attachment_id = 0 ) {
		// Validate URL before attempting to download
		if ( empty( $img_src ) || ! is_string( $img_src ) || ! wp_http_validate_url( $img_src ) ) {
			return false;
		}

		self::load_missing_wp_functions();
		if ( ! function_exists( 'wp_tempnam' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		$tmp_file = wp_tempnam( 'mv-create-sideload' );
		if ( ! $tmp_file ) {
			return false;
		}

		$attach_id = self::import_image( $img_src, $tmp_file, $attachment_id );
		wp_delete_file( $tmp_file );

		return $attach_id;
	}

	/**
	 * Download an image to a temporary file, check it and add it to the Media Library.
	 *
	 * @param string $img_src       URL of the image to download.
	 * @param string $tmp_file      Path to an empty temporary file. The caller deletes it.
	 * @param int    $attachment_id Attachment to keep if the download is the same file.
	 *
	 * @return false|int|\WP_Error|null
	 */
	private static function import_image( $img_src, $tmp_file, $attachment_id = 0 ) {
		$origin = $img_src;

		// Fetch image data. The URL is author-supplied, so every redirect hop is checked too.
		// It goes straight to a file: an image held in memory can run PHP out of it.
		$img_response = mv_create_safe_remote_get(
			$img_src, [
				// this prevents servers from rejecting download requests based on the user-agent
				'user-agent'          => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/90.0.4430.85 Safari/537.36',
				'stream'              => true,
				'filename'            => $tmp_file,
				'limit_response_size' => self::MAX_IMPORT_BYTES + 1,
			]
		);

		// Checked before errors: a huge file usually times out after the limit is reached.
		clearstatcache( true, $tmp_file );
		if ( file_exists( $tmp_file ) && filesize( $tmp_file ) > self::MAX_IMPORT_BYTES ) {
			self::$skipped_large_images[ $img_src ] = 0;
			return false;
		}

		$http_code = wp_remote_retrieve_response_code( $img_response );
		if ( is_wp_error( $img_response ) || ( 200 !== $http_code ) ) {
			// Handle error
			return false;
		}

		// A plugin that answers requests itself (pre_http_request) may return the body instead.
		$body = wp_remote_retrieve_body( $img_response );
		if ( '' !== $body && ! filesize( $tmp_file ) ) {
			file_put_contents( $tmp_file, $body );
		}

		// Only real images belong in the Media Library; never save another kind of response.
		$mime_type = wp_get_image_mime( $tmp_file );
		if ( ! $mime_type || 0 !== strpos( $mime_type, 'image/' ) ) {
			return false;
		}

		if ( $attachment_id && self::is_attachment_copy( $tmp_file, $attachment_id ) ) {
			// Found by this address next time, like any imported image.
			add_post_meta( $attachment_id, 'origin_uri', $origin );
			return $attachment_id;
		}

		if ( ! self::can_resize_image( $tmp_file, $mime_type ) ) {
			self::$skipped_large_images[ $img_src ] = 0;
			return false;
		}

		$upload_dir = wp_upload_dir();

		// Save as WP attachment
		// Check folder permission and define file location
		if ( wp_mkdir_p( $upload_dir['path'] ) ) {
			$path = $upload_dir['path'] . '/';
		} else {
			$path = $upload_dir['basedir'] . '/';
		}

		// The extension must be settled before the uniqueness check. Extension-less
		// URLs (image services, CDNs) used to get `.jpg` appended afterwards, so
		// every such download landed on the same file and overwrote the last one.
		$img_name = self::get_sideload_filename( $img_src, $mime_type );
		$filename = wp_unique_filename( $path, $img_name );
		$file     = $path . $filename;

		$wp_filetype = wp_check_filetype( $filename, null );

		// Bail out if the file could not be written; continuing would create an
		// attachment record pointing at a missing/empty file.
		if ( ! copy( $tmp_file, $file ) ) {
			return false;
		}

		$attachment = [
			'post_mime_type' => $wp_filetype['type'] ? $wp_filetype['type'] : 'image/jpeg',
			'post_title'     => $filename,
			'post_content'   => '',
			'post_status'    => 'inherit',
		];

		// Create the attachment
		$attach_id = wp_insert_attachment( $attachment, $file );

		if ( 0 === $attach_id ) {
			return null;
		}

		update_post_meta( $attach_id, 'origin_uri', $origin );

		// Generate base attachment metadata so the media library, srcset, and
		// image optimizers have valid data. This must run even during REST
		// requests (list scraping, product/import downloads); deferring it left
		// sideloaded attachments with no `_wp_attachment_metadata` at all. The
		// global `disable_intermediate_image_sizes` filter limits this to the
		// standard WordPress sub-sizes — the heavier mv_create_* sizes are built
		// lazily on render (see check_image_size) — so it stays lightweight.
		self::generate_base_attachment_metadata( $attach_id, $file );

		return $attach_id;
	}

	/**
	 * Given an image URL, return thumbnail id. Fetches based on the following strategy:
	 * - Check for existing image with http, then https
	 * - Fetch external image based on url
	 * - Fetch external image based on url prepended with https
	 * - Fetch external image based on url prepended with http
	 * - Return 0 (image does not exist)
	 *
	 * @param  string $url           String url that should reference an image
	 * @param  int    $current_id    Attachment to keep if the image has to be downloaded and is the same file.
	 * @return number Attachment id
	 */
	public static function get_attachment_id_from_url( $url, $current_id = 0 ) {
		$attachment_id = null;

		// Validate URL format before processing
		if ( empty( $url ) || ! is_string( $url ) || ! wp_http_validate_url( $url ) ) {
			return $attachment_id;
		}

		$postmeta = new \Mediavine\MV_DBI( 'postmeta' );
		$postmeta->set_order_by( 'post_id' ); // override default order column `created`
		// WordPress linter is claiming meta_key and meta_value are "possible" slow queries
		$result = $postmeta->select_one(
			[
				'where' => [
					'meta_key'   => 'origin_uri', // @phpcs:ignore
					'meta_value' => $url, // @phpcs:ignore
				],
			]
		);

		if ( ! empty( $result->post_id ) ) {
			return $result->post_id;
		}

		$posts_model = new \Mediavine\MV_DBI( 'posts' );

		$stripped       = explode( '//', $url );
		$protocol       = $stripped[0];
		$uri            = $stripped[1];
		$attachment_url = $protocol . '//' . $uri;

		// Get the upload directory paths
		$upload_dir_paths = wp_upload_dir();

		// Make sure the upload path base directory exists in the attachment URL, to verify that we're working with a media library image
		if ( false !== strpos( $attachment_url, $upload_dir_paths['baseurl'] ) ) {

			$relative = ltrim( explode( $upload_dir_paths['baseurl'], $attachment_url, 2 )[1], '/' );
			$matches  = self::find_attachments_by_file( rawurldecode( strtok( $relative, '?#' ) ) );
			if ( $matches ) {
				return $matches[0];
			}

			// Strip the thumbnail dimensions from the url
			$attachment_url = preg_replace( '/-\d+x\d+(?=\.(jpg|jpeg|png|gif)$)/i', '', $attachment_url );

			// Find the attachment post by guid
			$local_attachment = attachment_url_to_postid( $attachment_url );

			if ( ! empty( $local_attachment ) ) {
				return $local_attachment;
			}
		}

		// Sometimes, the URL part is stripped and just the filepath exists ¯\_(ツ)_/¯
		// Also, if someone has their `siteurl` configured as `http://` when SSL is active and it should be `https://`,
		// we need to remove the protocol from the URLs in order to get a match.
		$url_without_protocol              = explode( '//', $url )[1];
		$upload_dir_paths_without_protocol = explode( '//', $upload_dir_paths['baseurl'] )[1];
		$file_path                         = Str::replace( $upload_dir_paths_without_protocol . DIRECTORY_SEPARATOR, '', $url_without_protocol );
		$result                            = $postmeta->find_one(
			[
				'col' => 'meta_value',
				'key' => $file_path,
			]
		);

		if ( isset( $result->post_id ) ) {
			return $result->post_id;
		}

		// If that failed, try downloading the image from the original $url
		$attachment_id_from_url = self::download_image_from_url( $url, $current_id );

		if ( $attachment_id_from_url ) {
			return $attachment_id_from_url;
		}

		// Still failed? Wow. Try from the formatted $attachment_url
		$attachment_id_from_url = $attachment_url !== $url ? self::download_image_from_url( $attachment_url, $current_id ) : false;

		if ( $attachment_id_from_url ) {
			return $attachment_id_from_url;
		}

		// Oh well, return 0
		return $attachment_id;
	}

	/**
	 * Attachment id for an item's image URL, keeping the item's current attachment
	 * when the URL is one of that attachment's own addresses. The URL decides: it can
	 * be a newly chosen photo with the old attachment still beside it.
	 *
	 * @param string $url           Image URL.
	 * @param int    $attachment_id The item's current attachment id, if any.
	 * @return int|null Attachment id.
	 */
	public static function refresh_attachment_id_from_url( $url, $attachment_id ) {
		if ( $attachment_id && is_string( $url ) && self::is_attachment_address( $url, (int) $attachment_id ) ) {
			return $attachment_id;
		}

		return self::get_attachment_id_from_url( $url, (int) $attachment_id );
	}

	/**
	 * Whether a URL is certain to be an attachment's own photo, at any size.
	 *
	 * The file name alone isn't proof on another domain, because many sites have an
	 * image.jpg from the same month. It has to be in the folder of an address this
	 * attachment is known by: here, or where it was first uploaded (its guid, which a
	 * staging copy keeps from the live site).
	 *
	 * @param string $url           Image URL.
	 * @param int    $attachment_id Attachment id.
	 * @return bool
	 */
	private static function is_attachment_address( $url, $attachment_id ) {
		$own = wp_get_attachment_url( $attachment_id );
		if ( ! $own ) {
			return false;
		}
		// Image services can give each size an address of its own.
		if ( $own === $url || wp_get_attachment_image_url( $attachment_id, 'medium' ) === $url || wp_get_attachment_image_url( $attachment_id, 'large' ) === $url ) {
			return true;
		}

		$file = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );
		if ( '' === $file ) {
			return false;
		}
		$folder    = false !== strpos( $file, '/' ) ? dirname( $file ) . '/' : '';
		$split_url = static function ( $address ) {
			$path = strtok( preg_replace( '#^https?://(www\.)?#i', '', $address ), '?#' );
			return [ dirname( $path ) . '/', rawurldecode( wp_basename( $path ) ) ];
		};

		// Compare folders first: it costs nothing, and most addresses are another site's.
		list( $url_folder, $url_name )   = $split_url( $url );
		list( $guid_folder, $guid_name ) = $split_url( get_post_field( 'guid', $attachment_id, 'raw' ) );
		$is_own_folder                   = $split_url( $own )[0] === $url_folder;
		$is_guid_folder                  = $guid_folder === $url_folder && '/' . $folder === substr( $guid_folder, -1 * strlen( '/' . $folder ) );
		if ( ! $is_own_folder && ! $is_guid_folder ) {
			return false;
		}

		// The first site can have a soup.webp of its own beside this soup.jpg, so another
		// format counts there only when its name says what it was made from.
		$is_converted = $is_own_folder || in_array( $url_name, self::get_attachment_file_names( $attachment_id ), true ) || preg_match( '/\.(jpe?g|png|gif)\.\w+$/i', $url_name );
		if ( ! in_array( $attachment_id, self::find_attachments_by_file( $folder . $url_name, (bool) $is_converted ), true ) ) {
			return false;
		}

		// An import can rename a photo and keep the guid, so the guid has to lead back to it too.
		return $is_own_folder || in_array( $attachment_id, self::find_attachments_by_file( $folder . $guid_name, true ), true );
	}

	/**
	 * Attachments a file in the uploads folder belongs to. The file can be the photo
	 * itself, a resized copy, or the original of one WordPress scaled down.
	 *
	 * More than one only when several attachments share a file, as translation plugins
	 * do. None when the file could belong to different photos.
	 *
	 * @param string $file      Path in the uploads folder.
	 * @param bool   $converted Whether a WebP or AVIF can belong to a photo in another format.
	 * @return int[]
	 */
	private static function find_attachments_by_file( $file, $converted = false ) {
		$extension = strtolower( pathinfo( $file, PATHINFO_EXTENSION ) );
		if ( ! in_array( $extension, [ 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif' ], true ) ) {
			return [];
		}

		// photo.jpg.webp, saved beside photo.jpg.
		$is_converted = $converted && in_array( $extension, [ 'webp', 'avif' ], true );
		$tries        = [ [ $file ] ];
		$paths        = [ $file ];
		if ( $is_converted && preg_match( '/\.(jpe?g|png|gif)\.\w+$/i', $file ) ) {
			$paths = [ preg_replace( '/\.\w+$/', '', $file ) ];
		}
		// The name as it is first: a photo can be uploaded as plan-300x200.jpg.
		$paths[] = preg_replace( '/-\d+x\d+(?=\.\w+$)/', '', $paths[0] );
		foreach ( $paths as $path ) {
			$tries[] = [ $path, preg_replace( '/(?=\.\w+$)/', '-scaled', $path ), preg_replace( '/(?=\.\w+$)/', '-rotated', $path ) ];
		}
		if ( $is_converted && $paths[0] === $file ) {
			foreach ( $paths as $path ) {
				$try = [];
				foreach ( [ 'jpg', 'jpeg', 'png', 'gif', 'JPG', 'JPEG', 'PNG', 'GIF' ] as $other ) {
					foreach ( [ '', '-scaled', '-rotated' ] as $suffix ) {
						$try[] = preg_replace( '/\.\w+$/', "$suffix.$other", $path );
					}
				}
				$tries[] = $try;
			}
		}

		global $wpdb;
		foreach ( $tries as $try ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value IN (" . implode( ', ', array_fill( 0, count( $try ), '%s' ) ) . ') ORDER BY post_id', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- placeholders only.
					$try
				)
			);
			// The database ignores case and accents; file names don't.
			$rows = array_filter(
				$rows,
				static function ( $row ) use ( $try ) {
					return in_array( $row->meta_value, $try, true );
				}
			);
			if ( $rows ) {
				$files = array_unique( wp_list_pluck( $rows, 'meta_value' ) );
				return 1 === count( $files ) ? array_map( 'intval', array_values( wp_list_pluck( $rows, 'post_id' ) ) ) : [];
			}
		}

		return [];
	}

	/**
	 * Names of an attachment's own files, at every size and format WordPress knows of.
	 *
	 * @param int $attachment_id Attachment id.
	 * @return string[]
	 */
	private static function get_attachment_file_names( $attachment_id ) {
		$meta  = wp_get_attachment_metadata( $attachment_id, true );
		$meta  = is_array( $meta ) ? $meta : [];
		$names = [ get_post_meta( $attachment_id, '_wp_attached_file', true ), $meta['original_image'] ?? '' ];
		foreach ( array_merge( [ $meta ], $meta['sizes'] ?? [] ) as $size ) {
			$names[] = $size['file'] ?? '';
			// Other formats, added by image plugins.
			foreach ( $size['sources'] ?? [] as $source ) {
				$names[] = $source['file'] ?? '';
			}
		}

		return array_unique( array_filter( array_map( 'wp_basename', $names ) ) );
	}

	/**
	 * Whether a downloaded image is byte for byte one of an attachment's files.
	 *
	 * @param string $tmp_file      Path to the download.
	 * @param int    $attachment_id Attachment id.
	 * @return bool
	 */
	private static function is_attachment_copy( $tmp_file, $attachment_id ) {
		$file = get_attached_file( $attachment_id );
		if ( ! $file ) {
			return false;
		}

		clearstatcache( true, $tmp_file );
		$size = filesize( $tmp_file );
		foreach ( self::get_attachment_file_names( $attachment_id ) as $name ) {
			$path = dirname( $file ) . '/' . $name;
			if ( file_exists( $path ) && filesize( $path ) === $size && md5_file( $path ) === md5_file( $tmp_file ) ) {
				return true;
			}
		}

		return false;
	}

	public function init() {
		$this->images_api = new Images_API();
		$this->images_api->init();

		$this->images_models = new Images_Models();
		$this->images_models->init();

		self::$image_queue = new \Mediavine\Create\Queue(
			[
				'queue_name'     => 'mv_image_queue',
				'transient_name' => 'mv_image_queue_lock',
				'lock_timeout'   => 300,
				'auto_unlock'    => true,
			]
		);

		self::$api_services = API_Services::get_instance();

		self::$models             = new \stdClass();
		self::$models->{'images'} = new MV_DBI( $this->images_table );

		add_action( self::QUEUE_CRON_HOOK, [ $this, 'process_image_queue' ] );
		add_action( 'edit_attachment', [ $this, 'updated_image' ] );
		add_action( 'rest_api_init', [ $this, 'images_routes' ] );
		add_filter( 'rest_post_dispatch', [ __CLASS__, 'add_large_image_header' ] );
		add_filter( 'intermediate_image_sizes_advanced', [ $this, 'disable_intermediate_image_sizes' ], 555 );
		// Client-side media processing (WP 7.1+ editor, 7.2+ media library/modal) skips the filter
		// above: the browser generates whatever the REST response's `missing_image_sizes` lists.
		add_filter( 'wp_get_missing_image_subsizes', [ $this, 'disable_intermediate_image_sizes' ], 555 );
	}

	/**
	 * Disable Create image sizes to prevent automatic generation on upload
	 *
	 * @param array $new_sizes Associative array of image sizes to be created.
	 *
	 * @return array Array with mv_create_ images stripped out
	 */
	public function disable_intermediate_image_sizes( $new_sizes ) {

		// filter out mv_create_* sizes
		return array_filter(
			$new_sizes,
			static function ( $key ) {
				return ! ( strpos( $key, 'mv_create' ) !== false );
			}, ARRAY_FILTER_USE_KEY
		);
	}

	public function updated_image( $image_id ) {
		$args          = [
			'limit' => 500, // Should never reach this, but will prevent a timeout
			'where' => [
				'object_id' => (int) $image_id,
			],
		];
		$affected_rows = self::$models->images->find( $args );

		// TODO: Create update in bulk method in ORM
		foreach ( $affected_rows as $row ) {
			$updated_image = self::prep_image( (array) $row );
			self::$models->images->update( $updated_image, $updated_image['id'], false );
		}

		// TODO: Run publish recipe function after image table updated
		do_action( 'mv_image_updated', $image_id );
	}

	public function images_routes() {

		$route_namespace = $this->api_route . '/' . $this->api_version;

		register_rest_route(
			$route_namespace, '/images', [
				[
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => [ $this->images_api, 'create_image' ],
					'permission_callback' => [ \Mediavine\Permissions::class, 'editor' ],
				],
				[
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => [ $this->images_api, 'read_images' ],
					'permission_callback' => [ \Mediavine\Permissions::class, 'editor' ],
				],
			]
		);

		register_rest_route(
			$route_namespace, '/images/bulk', [
				[
					'methods'             => WP_REST_server::READABLE,
					'callback'            => [ $this->images_api, 'fetch_media_urls' ],
					'permission_callback' => [ \Mediavine\Permissions::class, 'editor' ],
				],
			]
		);

		register_rest_route(
			$route_namespace, '/images/(?P<id>\d+)', [
				[
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => [ $this->images_api, 'read_single_image' ],
					'args'                => \Mediavine\Create\API\V1\CreationsArgs\validate_id(),
					'permission_callback' => [ \Mediavine\Permissions::class, 'editor' ],
				],
				[
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => [ $this->images_api, 'update_single_image' ],
					'args'                => \Mediavine\Create\API\V1\CreationsArgs\validate_id(),
					'permission_callback' => [ \Mediavine\Permissions::class, 'editor' ],
				],
				[
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => [ $this->images_api, 'delete_single_image' ],
					'args'                => \Mediavine\Create\API\V1\CreationsArgs\validate_id(),
					'permission_callback' => [ \Mediavine\Permissions::class, 'editor' ],
				],
			]
		);

		register_rest_route(
			$route_namespace, '/images/verify-integrity', [
				[
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => [ $this->images_api, 'verify_integrity' ],
					'permission_callback' => [ \Mediavine\Permissions::class, 'editor' ],
				],
			]
		);

	}
}
