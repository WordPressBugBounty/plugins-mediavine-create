<?php

namespace Mediavine;

class Cache_Manager {

	/**
	 * Registered settings that change nothing on a reader's page, so saving them
	 * never purges. Every other registered setting does.
	 */
	const ADMIN_ONLY_SETTINGS = [
		'mv_create_allowed_cpt_types',
		'mv_create_allowed_types',
		'mv_create_api_token',
		'mv_create_api_user_id',
		'mv_create_autosave',
		'mv_create_compact_editor',
		'mv_create_continuous_editor',
		'mv_create_creators_credential_id',
		'mv_create_creators_credential_secret',
		'mv_create_default_access_role',
		'mv_create_default_admin_page',
		'mv_create_default_card_view',
		'mv_create_enable_amazon',
		'mv_create_enable_confetti_shortcut',
		'mv_create_enable_high_contrast',
		'mv_create_enable_importers',
		'mv_create_enable_sync_scroll',
		'mv_create_list_sync_default',
		'mv_create_new_editor',
		'mv_create_paapi_marketplace',
		'mv_create_paapi_tag',
	];

	/**
	 * Cron hook for the purge that follows a settings change.
	 */
	const SETTINGS_PURGE_HOOK = 'mv_create_purge_caches_after_settings_change';

	/**
	 * Seconds to wait after the last settings change before purging, so a run of
	 * autosaves purges the site once.
	 */
	const SETTINGS_PURGE_DELAY = 60;

	/**
	 * Hooks into WordPress to prevent caching of Create REST API responses.
	 *
	 * @return void
	 */
	public static function init() {
		add_filter( 'rest_post_dispatch', [ __CLASS__, 'prevent_rest_api_caching' ], 10, 3 );
		add_action( self::SETTINGS_PURGE_HOOK, [ __CLASS__, 'purge_after_settings_change' ] );
		// Late, so the caching plugins being purged have loaded.
		add_action( 'init', [ __CLASS__, 'maybe_run_due_purge' ], 99 );
	}

	/**
	 * Adds no-cache headers to Create REST API responses.
	 *
	 * Prevents caching plugins (LiteSpeed Cache, etc.) from serving stale
	 * API responses, which causes edits to appear lost in the admin UI.
	 *
	 * @param \WP_REST_Response $response The response object.
	 * @param \WP_REST_Server   $server   The REST server instance.
	 * @param \WP_REST_Request  $request  The request object.
	 * @return \WP_REST_Response
	 */
	public static function prevent_rest_api_caching( $response, $server, $request ) {
		$route = $request->get_route();

		// Only prevent caching on admin editing routes under /creations/.
		// Exclude public read-only endpoints that benefit from caching.
		if (
			preg_match( '#^/mv-create/v1/creations(?:/|$)#', $route )
			&& ! preg_match( '#/(published|json_?ld|print)$#', $route )
		) {
			$response->header( 'Cache-Control', 'no-cache, no-store, must-revalidate' );
			$response->header( 'Pragma', 'no-cache' );
			$response->header( 'Expires', '0' );
		}

		return $response;
	}

	/**
	 * Asks page caches not to keep the page being shown.
	 *
	 * @return void
	 */
	public static function prevent_page_caching() {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- shared by caching plugins
			define( 'DONOTCACHEPAGE', true );
		}
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- third-party LiteSpeed public API
		do_action( 'litespeed_control_set_nocache', 'Create is publishing a card on this page' );
		if ( ! headers_sent() ) {
			nocache_headers();
		}
	}

	/**
	 * Clears single post cache on a variety of caching plugins
	 * @param  int $id  Id of the post
	 * @return void
	 */
	public static function clear_single_by_id( $id ) {
		// Force ID as integer
		$id = (int) $id;

		// Cachify
		if ( class_exists( '\Cachify' ) && method_exists( '\Cachify', 'remove_page_cache_by_post_id' ) ) {
			\Cachify::remove_page_cache_by_post_id( $id );
		}

		// W3TC
		if ( function_exists( 'w3tc_pgcache_flush_post' ) ) {
			w3tc_pgcache_flush_post( $id );
		}

		// WP Fast Cache
		if ( function_exists( 'wp_fast_cache_build_url_from_file' ) && function_exists( 'wp_fast_cache_delete_cached_url' ) ) {
			$permalink = get_permalink( $id );
			if ( ! empty( $permalink ) ) {
				$url = wp_fast_cache_build_url_from_file( $permalink );
				wp_fast_cache_delete_cached_url( $url );
			}
		}

		// WP Fastest Cache
		if ( class_exists( 'WpFastestCache' ) ) {
			$wpfc = new \WpFastestCache();
			$wpfc->singleDeleteCache( false, $id );
		}

		// Comet Cache
		if ( class_exists( '\WebSharks\CometCache\Classes\ApiBase' ) ) {
			\WebSharks\CometCache\Classes\ApiBase::clearPost( $id );
		}

		// WP Super Cache
		if ( file_exists( WP_CONTENT_DIR . '/wp-cache-config.php' ) && function_exists( 'wpsc_delete_post_cache' ) ) {
			wpsc_delete_post_cache( $id );
		}

		// WP Rocket
		if ( function_exists( 'rocket_clean_post' ) ) {
			rocket_clean_post( $id );
		}

		// LiteSpeed Cache (modern action API; no-op when the plugin is absent).
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- third-party LiteSpeed public purge API
		do_action( 'litespeed_purge_post', $id );
	}

	/**
	 * Clears cached copies of one card's print page, and nothing else.
	 *
	 * Only caches that can hold a REST page and clear a single address are asked.
	 *
	 * @param int $creation_id Card ID.
	 * @return void
	 */
	public static function clear_print_page( $creation_id ) {
		$url = get_rest_url( null, '/mv-create/v1/creations/' . (int) $creation_id . '/print' );

		// The addresses the card's print buttons open.
		foreach ( [ $url, add_query_arg( 'ajax', 'true', $url ) ] as $print_url ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- third-party LiteSpeed public purge API
			do_action( 'litespeed_purge_url', $print_url );

			if ( function_exists( 'rocket_clean_files' ) ) {
				rocket_clean_files( [ $print_url ] );
			}
			if ( function_exists( 'w3tc_flush_url' ) ) {
				w3tc_flush_url( $print_url );
			}
			if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
				sg_cachepress_purge_cache( $print_url );
			}
		}
	}

	/**
	 * Clears post cache on a single post or an array of posts
	 * @param  int|array $post_id_or_ids  Id or an array of the post(s) to clear cache
	 * @return void
	 */
	public static function clear_by_id( $post_id_or_ids = [] ) {
		if ( empty( $post_id_or_ids ) ) {
			return;
		}

		if ( is_array( $post_id_or_ids ) ) {
			foreach ( $post_id_or_ids as $id ) {
				self::clear_single_by_id( $id );
			}
			return;
		}
		self::clear_single_by_id( $post_id_or_ids );
	}

	/**
	 * Read the stored values of the reader-facing settings about to be saved.
	 *
	 * @param array $slugs Setting slugs about to be written.
	 * @return array Slug => stored value, for reader-facing settings only.
	 */
	public static function snapshot_settings( array $slugs ) {
		// Some features (Featured Reviews) register through `mv_create_settings`.
		$settings   = apply_filters( 'mv_create_settings', \Mediavine\Create\Settings_Registration::get_settings() );
		$registered = array_flip( array_filter( array_column( $settings, 'slug' ) ) );
		$values     = [];

		foreach ( $slugs as $slug ) {
			if ( is_string( $slug ) && isset( $registered[ $slug ] ) && ! in_array( $slug, self::ADMIN_ONLY_SETTINGS, true ) ) {
				$values[ $slug ] = (string) Settings::get_setting( $slug );
			}
		}

		return $values;
	}

	/**
	 * Queue a page cache purge if a save changed any reader-facing setting.
	 *
	 * Purging a whole site is costly, so saving an unchanged value does nothing,
	 * and each further change pushes the purge back instead of adding another.
	 *
	 * @param array $before Result of snapshot_settings() taken before the save.
	 * @return void
	 */
	public static function purge_if_settings_changed( array $before ) {
		if ( self::snapshot_settings( array_keys( $before ) ) === $before ) {
			return;
		}

		wp_clear_scheduled_hook( self::SETTINGS_PURGE_HOOK );

		if ( true !== wp_schedule_single_event( time() + self::SETTINGS_PURGE_DELAY, self::SETTINGS_PURGE_HOOK ) ) {
			self::purge_after_settings_change();
		}
	}

	/**
	 * Run an overdue settings purge on an ordinary request, for sites where
	 * WP-Cron is slow or disabled.
	 *
	 * @return void
	 */
	public static function maybe_run_due_purge() {
		$due = wp_next_scheduled( self::SETTINGS_PURGE_HOOK );

		if ( $due && $due <= time() && true === wp_unschedule_event( $due, self::SETTINGS_PURGE_HOOK ) ) {
			self::purge_after_settings_change();
		}
	}

	/**
	 * Purge page caches after settings changes.
	 *
	 * @return void
	 */
	public static function purge_after_settings_change() {
		self::purge_full_page_caches( 'Mediavine Create settings change' );
	}

	/**
	 * Purge full-site page caches (and derived artifacts such as UCSS / RUCSS).
	 *
	 * Shared by upgrade-time sweeps that need a domain-wide invalidation rather
	 * than a single-post purge.
	 *
	 * @param string $litespeed_reason Optional reason string for LiteSpeed purge_all.
	 * @return void
	 */
	public static function purge_full_page_caches( $litespeed_reason = 'Mediavine Create cache purge' ) {
		// WP Rocket — clears page caches and the Used CSS table along with them.
		if ( function_exists( 'rocket_clean_domain' ) ) {
			rocket_clean_domain();
		}

		// LiteSpeed Cache — public purge_all() also wipes the UCSS folder.
		if ( class_exists( '\LiteSpeed\Purge' ) && method_exists( '\LiteSpeed\Purge', 'purge_all' ) ) {
			\LiteSpeed\Purge::purge_all( $litespeed_reason );
		}

		// Perfmatters — clears locally generated Used CSS (documented API).
		if ( class_exists( '\Perfmatters\CSS' ) && method_exists( '\Perfmatters\CSS', 'clear_used_css' ) ) {
			\Perfmatters\CSS::clear_used_css();
		}

		// FlyingPress — wipe cache folder (includes used-CSS JSON artifacts).
		// Documented at https://docs.flyingpress.com/en/articles/11406092-programmatically-purge-and-preload-cache
		if ( class_exists( '\FlyingPress\Purge' ) && method_exists( '\FlyingPress\Purge', 'purge_everything' ) ) {
			\FlyingPress\Purge::purge_everything();
		}

		// WP-Optimize page cache.
		if ( function_exists( 'wpo_cache_flush' ) ) {
			wpo_cache_flush();
		}

		// W3 Total Cache.
		if ( function_exists( 'w3tc_flush_all' ) ) {
			w3tc_flush_all();
		}

		// WP Super Cache.
		if ( function_exists( 'wp_cache_clear_cache' ) ) {
			wp_cache_clear_cache();
		}

		// SiteGround Optimizer.
		if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
			sg_cachepress_purge_cache();
		}

		// WP Fastest Cache and Cache Enabler expose purge-everything actions.
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- third-party WP Fastest Cache purge API
		do_action( 'wpfc_clear_all_cache' );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- third-party Cache Enabler purge API
		do_action( 'cache_enabler_clear_complete_cache' );

		// Host and CDN page caches below only clear on post edits on their own,
		// so a tier change otherwise kept serving stale markup for days.

		// BigScoots Cache — Cloudflare-backed edge cache with a one-year TTL.
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound, WordPress.NamingConventions.ValidHookName.UseUnderscores -- third-party BigScoots Cache purge API
		do_action( 'bigscoots/cache/purge/programmatically', 'purge_everything', false );

		// Bluehost / Endurance Page Cache.
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- third-party Endurance Page Cache purge API
		do_action( 'epc_purge' );

		// Nginx Helper (FastCGI / Redis page cache).
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- third-party Nginx Helper purge API
		do_action( 'rt_nginx_helper_purge_all' );

		// Breeze (Cloudways).
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- third-party Breeze purge API
		do_action( 'breeze_clear_all_cache' );

		// Official Cloudflare plugin (APO / plugin-specific page cache). It only
		// exposes its Hooks instance as a global; the method no-ops unless one of
		// those caches is enabled.
		global $cloudflareHooks; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- set by the Cloudflare plugin
		if ( is_object( $cloudflareHooks ) && method_exists( $cloudflareHooks, 'purgeCacheEverything' ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
			$cloudflareHooks->purgeCacheEverything(); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
		}

		// Kinsta — the MU plugin exposes its purger on a global.
		global $kinsta_cache;
		if ( is_object( $kinsta_cache ) && isset( $kinsta_cache->kinsta_cache_purge ) && is_object( $kinsta_cache->kinsta_cache_purge ) && method_exists( $kinsta_cache->kinsta_cache_purge, 'purge_complete_caches' ) ) {
			$kinsta_cache->kinsta_cache_purge->purge_complete_caches();
		}

		// WP Engine — Varnish edge cache plus memcached.
		if ( class_exists( '\WpeCommon' ) ) {
			if ( method_exists( '\WpeCommon', 'purge_varnish_cache' ) ) {
				\WpeCommon::purge_varnish_cache();
			}
			if ( method_exists( '\WpeCommon', 'purge_memcached' ) ) {
				\WpeCommon::purge_memcached();
			}
		}

		// Pantheon Advanced Page Cache / Pantheon MU plugin edge cache.
		if ( function_exists( 'pantheon_wp_clear_edge_all' ) ) {
			pantheon_wp_clear_edge_all();
		}

		// SpinupWP.
		if ( function_exists( 'spinupwp_purge_site' ) ) {
			spinupwp_purge_site();
		}

		// RunCloud Hub.
		if ( class_exists( '\RunCloud_Hub' ) && method_exists( '\RunCloud_Hub', 'purge_cache_all' ) ) {
			\RunCloud_Hub::purge_cache_all();
		}

		// Comet Cache.
		if ( class_exists( '\comet_cache' ) && method_exists( '\comet_cache', 'clear' ) ) {
			\comet_cache::clear();
		}

		// Hummingbird (WPMU DEV).
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- third-party Hummingbird purge API
		do_action( 'wphb_clear_page_cache' );

		/**
		 * Fires after Create has asked every known page cache to purge.
		 *
		 * Lets a host-level cache (or a test) hook the same sweep.
		 *
		 * @since 3.0.1
		 *
		 * @param string $litespeed_reason The reason passed to the purge.
		 */
		do_action( 'mv_create_full_page_caches_purged', $litespeed_reason );
	}
}
