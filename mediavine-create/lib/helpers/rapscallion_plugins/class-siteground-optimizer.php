<?php

namespace Mediavine\Create;

/**
 * SiteGround Optimizer (Speed Optimizer, sg-cachepress) JavaScript compatibility.
 *
 * Verified against Speed Optimizer 7.8.7 source (core/Minifier/Minifier.php,
 * core/Combinator/Js_Combinator.php,
 * core/Front_End_Optimization/Front_End_Optimization.php).
 *
 * Minify copies a script whose handle contains a slash, such as
 * `mv_create/client.js`, to `mv_create-client.js.min.css`. The browser refuses
 * a module served as CSS, so the card's rating stars never become clickable.
 * Combine folds module scripts into one classic script, which cannot run them.
 *
 * Class name uses a single capital in "Siteground" so the rascal autoloader
 * picks it up.
 */
class Siteground_Optimizer extends Rascal_Plugin {
	protected $slug        = 'siteground-optimizer';
	protected $class_check = [ 'SiteGround_Optimizer\Options\Options' ];

	/**
	 * Runs necessary hooks if SiteGround Optimizer is activated.
	 *
	 * @return void
	 */
	public function register_plugin_disable() {
		add_filter( 'sgo_js_minify_exclude', [ $this, 'exclude_script_handles' ] );
		add_filter( 'sgo_javascript_combine_exclude', [ $this, 'exclude_script_handles' ] );
		add_filter( 'sgo_js_async_exclude', [ $this, 'exclude_script_handles' ] );
		add_filter( 'sgo_javascript_combine_excluded_inline_content', [ $this, 'exclude_inline_settings' ] );
		add_filter( 'sgo_javascript_combine_excluded_external_paths', [ $this, 'exclude_studio_embed' ] );
	}

	/**
	 * Keep Create's ES module bundles out of minify, combine and defer.
	 *
	 * @param array $handles Script handles SiteGround Optimizer must not touch.
	 * @return array
	 */
	public function exclude_script_handles( $handles ) {
		return $this->append( $handles, [ Plugin::PLUGIN_DOMAIN . '/client.js', Creations_Views::PRINT_SCRIPT_HANDLE ] );
	}

	/**
	 * Keep `MV_CREATE_SETTINGS` in place: the bundle reads it as soon as it runs.
	 *
	 * @param array $excluded Inline script fragments Combine must leave alone.
	 * @return array
	 */
	public function exclude_inline_settings( $excluded ) {
		return $this->append( $excluded, [ 'MV_CREATE_SETTINGS' ] );
	}

	/**
	 * Keep the Create Studio embed, an external module, out of Combine.
	 *
	 * @param array $paths URL fragments of external scripts Combine must leave alone.
	 * @return array
	 */
	public function exclude_studio_embed( $paths ) {
		return $this->append( $paths, Creations_Views::STUDIO_EMBED_EXCLUSIONS );
	}

	/**
	 * Add entries to a filtered list, keeping what is already there.
	 *
	 * @param mixed $list    Value passed to the filter.
	 * @param array $entries Entries to add.
	 * @return array
	 */
	private function append( $list, array $entries ) {
		if ( ! is_array( $list ) ) {
			$list = [];
		}

		return array_values( array_unique( array_merge( $list, $entries ) ) );
	}
}
