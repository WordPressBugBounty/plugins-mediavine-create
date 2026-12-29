<?php

namespace Mediavine\Create;

use Mediavine\Settings;
use Mediavine\Create\Helpers\Arr;
use Mediavine\Create\Helpers\Str;

class Creations_Views extends Creations {


	public static $instance = null;

	public static $multiple_recipes = false;

	/**
	 * Recipes whose schema is already on the page, as [ card id => true ].
	 *
	 * @var bool[]
	 */
	public static $recipes_with_schema = [];

	public static $multiple_howtos = false;

	public static $multiple_lists = false;

	public static $available_image_sizes = false;

	public static $studio_script_enqueued = false;

	/**
	 * Whether the classic print page being rendered has the Print Picker.
	 *
	 * @var bool
	 */
	private $classic_picker = false;

	/**
	 * Fragments identifying the embed in optimizer exclusion lists (matched
	 * against the script tag or src by WP Rocket / Perfmatters).
	 *
	 * @var string[]
	 */
	const STUDIO_EMBED_EXCLUSIONS = [ 'create-studio-embed', 'create.studio/embed/' ];

	/**
	 * Attributes that tell JS optimizers to leave the Create Studio embed alone.
	 *
	 * Delay-JS features (WP Rocket, Perfmatters, LiteSpeed, Cloudflare Rocket
	 * Loader, etc.) rewrite scripts to wait for a visitor interaction, so the
	 * embed — and every CTA it renders — never runs for visitors who don't
	 * interact. `data-cs-delay-exempt` is a marker for page scans confirming
	 * the exemption shipped; it isn't read by any optimizer.
	 *
	 * @var string
	 */
	const STUDIO_OPTIMIZER_EXEMPT_ATTRIBUTES = 'data-cfasync="false" data-no-defer="1" data-no-optimize="1" data-noptimize="1" nowprocket data-pmdelayedscript="false" data-cs-delay-exempt="1"';

	/**
	 * Tracks whether a Create card has been rendered on the current page.
	 */
	public static $has_card = false;

	/**
	 * Tracks whether the first card's primary image has been rendered with LCP attributes.
	 * Only the first card on the page should get fetchpriority="high".
	 */
	public static $lcp_image_rendered = false;

	public $creations_jump_to_recipe = null;

	public static function get_instance() {
		 if ( null === self::$instance ) {
			self::$instance = new self();
			self::$instance->init();
		}

		return self::$instance;
	}

	/**
	 * Server-render the star-rating markup the Reviews app would otherwise inject
	 * on hydration. Rendering it up front gives the reviews block its final height
	 * at first paint, so mounting the Preact app causes no layout shift (the cause
	 * of the mobile CLS this addresses). The app still hydrates over this markup to
	 * manage live state (submitting a rating); the static output it replaces is the
	 * same size, so the swap is invisible.
	 *
	 * Mirrors the Stars SVG in client/src/Reviews/Stars/index.js and the reviewcount
	 * in client/src/Reviews/Ratings/Base.js — keep the three in sync.
	 *
	 * @param mixed $rating Average rating for the card.
	 * @param mixed $total  Number of ratings.
	 * @return string Inner HTML for the `.mv-create-reviews` container.
	 */
	public static function render_review_stars( $rating, $total ) {
		$total   = (int) $total;
		$rating  = (float) $rating;
		// The app shows the average only when ratings exist; otherwise empty stars.
		$display = $total > 0 ? $rating : 0;
		// Pick a pre-generated clip class (0–50 = 0.0–5.0 stars in 0.1 steps).
		// All styling lives in Stars.scss because the views run through wp_kses,
		// which strips inline `style`; classes survive. See Stars.scss.
		$clip_class = 'mv-stars-r-' . max( 0, min( 50, (int) round( $display * 10 ) ) );

		$paths = '';
		for ( $i = 0; $i < 5; $i++ ) {
			$paths .= '<path d="M6,0,7.875,3.75,12,4.35,9,7.275,9.675,11.4,6,9.45,2.325,11.4,3,7.275,0,4.35l4.125-.6Z" transform="translate(' . ( $i * 14 ) . ')"></path>';
		}

		// width/height give the SVGs an intrinsic size so they stay bounded even
		// before the (async-loaded) card stylesheet applies — otherwise they'd
		// render at the ~150px replaced-element default and flash/shift. CSS
		// overrides both once it loads.
		$empty_svg  = '<svg class="mv-stars-svg mv-stars-empty" width="150" height="25" aria-hidden="true" viewBox="0 0 68 11.4" preserveAspectRatio="none">' . $paths . '</svg>';
		$filled_svg = '<svg class="mv-stars-svg mv-stars-filled ' . $clip_class . '" width="150" height="25" aria-hidden="true" viewBox="0 0 68 11.4" preserveAspectRatio="none">' . $paths . '</svg>';

		$stars = sprintf(
			'<div class="mv-reviews-stars mv-stars mv-star-ratings " role="img" aria-label="%s">%s%s</div>',
			esc_attr( $display . ' out of 5 stars' ),
			$empty_svg,
			$filled_svg
		);

		if ( $total > 0 ) {
			/* translators: %s: average star rating, e.g. "4.9" */
			$stars_label   = sprintf( __( '%s Stars', 'mediavine-create' ), sprintf( '%.1f', $rating ) );
			$reviews_label = $total > 1
				/* translators: %s: number of reviews */
				? sprintf( __( '%s Reviews', 'mediavine-create' ), $total )
				/* translators: %s: number of reviews */
				: sprintf( __( '%s Review', 'mediavine-create' ), $total );
			$count = '<span>' . esc_html( $stars_label . ' (' . $reviews_label . ')' ) . '</span>';
		} else {
			$count = esc_html( __( 'No Ratings', 'mediavine-create' ) );
		}

		return '<div class="mv-reviews"><div>' . $stars . '</div><div class="mv-reviews-reviewcount">' . $count . '</div></div>';
	}

	/**
	 * Enqueue studio script once per page
	 *
	 * Interactive mode features (servings adjustment, interactive widgets) are
	 * tier-gated. If the site doesn't have access, the script is not loaded
	 * and cards display in standard, non-interactive format.
	 */
	public static function enqueue_studio_script() {
		// Studio script powers interactive features (servings, checklists, unit
		// conversion) available to the recipe band (Free+, Pro Guides, Pro Pass)
		// and the guides band — free and Pro Lists are excluded.
		if ( self::$studio_script_enqueued ) {
			return;
		}

		// Load the embed if any of the interactive feature bands are accessible to
		// the effective tier. Loads for free-plus (no recipe floor), skips for
		// Pro Lists (which has none of these recipe/checklist features).
		$should_load_embed =
			   GateKeeper::can_access( GateKeeper::FEATURE_INTERACTIVE_MODE )
			|| GateKeeper::can_access( GateKeeper::FEATURE_SERVINGS_ADJUSTMENT )
			|| GateKeeper::can_access( GateKeeper::FEATURE_UNIT_CONVERSION )
			|| GateKeeper::can_access( GateKeeper::FEATURE_CHECKLISTS );

		if ( ! $should_load_embed ) {
			return;
		}

		$site_url = site_url();

		$logging_enabled = Settings::get_setting('mv_create_enable_logging', false);

		$debug = Plugin_Context::is_dev_mode() || $logging_enabled ? "data-create-studio-debug='true'" : "";
		$timestamp = time();
		$studio_script = self::$create_studio_base_url . "/embed/main.js";
		if ($debug) {
			$studio_script .= "?v=$timestamp";
		}

		$css_url = self::$create_studio_base_url . "/embed/entry.css";
		if ($debug) {
			// JS uses Date.getTime() (milliseconds) for cache-busting; we can't predict
			// that exact value, so skip the CSS preload in debug mode to avoid a wasted
			// preload on a URL that won't match what main.js actually requests.
			$preload_css = false;
		} else {
			$preload_css = true;
		}

		// Emit preconnect + preload hints early in <head> so the browser can
		// fetch main.js and entry.css in parallel during HTML parsing, rather
		// than waiting for main.js to execute and dynamically inject the CSS link.
		add_action('wp_head', function() use ($studio_script, $css_url, $preload_css) {
			echo '<link rel="preconnect" href="https://create.studio" crossorigin>' . "\n";
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- STUDIO_OPTIMIZER_EXEMPT_ATTRIBUTES is a fixed attribute literal.
			printf('<link rel="preload" href="%s" as="script" crossorigin %s>' . "\n", esc_url($studio_script), self::STUDIO_OPTIMIZER_EXEMPT_ATTRIBUTES);
			if ($preload_css) {
				printf('<link rel="preload" href="%s" as="style">' . "\n", esc_url($css_url));
			}
		}, 5);

		// Add script to footer with data attributes
		// Interactive Mode needs the site's review policy even where it runs off-page (Free+ on create.studio).
		$review_policy = Rating_Policy::embed_attribute();

		add_action('wp_footer', function() use ($studio_script, $site_url, $debug, $review_policy) {
			// Exempt attributes go before src: Rocket Loader only honours data-cfasync there.
			// phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedScript -- third-party Create Studio embed with custom module attributes; output dynamically in wp_footer.
			printf('<script defer type="module" id="create-studio-embed" %s data-site-url="%s" data-review-policy="%s" src="%s" %s></script>',
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attribute literal.
			self::STUDIO_OPTIMIZER_EXEMPT_ATTRIBUTES,
			esc_attr($site_url),
			esc_attr($review_policy),
			esc_url($studio_script),
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $debug is a fixed attribute literal or empty, not user input.
			$debug);
		}, 20);

		// Force Autoptimize to NOT aggregate inline scripts so it doesn't break JS
		add_filter('autoptimize_js_include_inline', '__return_false');
		self::$studio_script_enqueued = true;
	}

	function init() {
	   $this->creations_jump_to_recipe = Creations_Jump_To_Recipe::get_instance();
		add_filter( 'mv_create_custom_css_settings_value', 'wp_strip_all_tags' );
		add_action('init', [ $this, 'add_image_sizes' ]);
		add_action('image_size_names_choose', [ $this, 'add_image_size_names' ]);
		add_action('wp_enqueue_scripts', [ $this, 'register_styles' ]);
		add_action('wp_enqueue_scripts', [ $this, 'register_scripts' ]);
		add_action('wp_head', [ $this, 'lists_rounded_corners' ]);
		add_action('wp_footer', [ $this, 'output_custom_css' ], 999);

		add_filter('script_loader_tag', [ $this, 'add_async_attribute' ], 10, 2);
		add_filter('style_loader_tag', [ $this, 'add_async_styles' ], 10, 3);
		add_filter('wp_kses_allowed_html', [ $this, 'allow_data_attributes' ], 10, 2);
		add_filter('wp_kses_uri_attributes', [ $this, 'add_uri_attributes' ]);
		add_filter('mv_create_image_sizes', [ $this, 'disable_image_sizes' ], 20, 2);

		add_shortcode('mv_create', [ $this, 'mv_create_shortcode' ]);
		add_shortcode('mv_recipe', [ $this, 'mv_recipe_shortcode' ]);

		// Theme preview banner for admins
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only presence check for a navigable admin theme-preview URL; not a state change.
		if ( ! empty( $_GET['create_theme'] ) ) {
			add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_theme_preview_banner_assets' ] );
			add_action( 'wp_footer', [ $this, 'render_theme_preview_banner' ] );
		}
		add_action( 'admin_post_mv_create_apply_theme', [ $this, 'handle_apply_theme' ] );

		// If MCP is disabled, we don't want a dead shortcode displayed
		if ( ! shortcode_exists('mv_video') ) {
			add_shortcode('mv_video', '__return_false');
		}
	}

	/**
	 * Allowed social footer icon view suffixes.
	 *
	 * Used to prevent path traversal when building `include` paths from
	 * card/custom-field data (CRE-212).
	 *
	 * @var string[]
	 */
	const ALLOWED_SOCIAL_ICONS = [ 'facebook', 'instagram', 'pinterest' ];

	/**
	 * Allowed list layout view suffixes.
	 *
	 * @var string[]
	 */
	const ALLOWED_LIST_LAYOUTS = [ 'circles', 'grid', 'hero', 'numbered', 'editorial', 'leaderboard', 'ranked', 'ranked-top' ];

	/**
	 * Minimum contrast ratio against white for a derived star fill to be used.
	 *
	 * WCAG's 3:1 floor for non-text graphics would reject star colors that read
	 * fine today (a #333 secondary yields a #999 fill at 2.85:1), so this only
	 * catches fills that are genuinely washed out against the card background.
	 *
	 * @var float
	 */
	const MIN_STAR_CONTRAST = 2.0;

	/**
	 * Priority of the render-scoped `create_wp_kses` allowlist filter. Shared by
	 * add_filter() and remove_filter() so the filter can't outlive the card render.
	 */
	const CARD_KSES_PRIORITY = 2;

	/**
	 * Allowlist a social icon name before it is used in a view path.
	 *
	 * @param mixed $social_icon Candidate icon slug from settings/custom fields.
	 * @return string Allowed icon slug, or empty string when rejected.
	 */
	public static function sanitize_social_icon( $social_icon ) {
		if ( ! is_string( $social_icon ) ) {
			return '';
		}

		$social_icon = strtolower( trim( $social_icon ) );

		return in_array( $social_icon, self::ALLOWED_SOCIAL_ICONS, true ) ? $social_icon : '';
	}

	/**
	 * Allowlist a list layout name before it is used in a view path.
	 *
	 * @param mixed $layout Candidate layout slug from card data.
	 * @return string Allowed layout slug, or empty string when rejected.
	 */
	public static function sanitize_list_layout( $layout ) {
		if ( ! is_string( $layout ) ) {
			return '';
		}

		$layout = strtolower( trim( $layout ) );

		return in_array( $layout, self::ALLOWED_LIST_LAYOUTS, true ) ? $layout : '';
	}

	/**
	 * Gets the opening portion of the social profile link tag
	 *
	 * @param string $social_service Selected social service
	 * @return string HTML output of the opening tag for the social media profile link
	 */
	public static function get_social_link_tag( $social_service ) {
		$tag            = null;
		$social_service = self::sanitize_social_icon( $social_service );
		if ( ! empty( $social_service ) ) {
			$username = Settings::get_setting( 'mv_create_social_cta_' . $social_service . '_user' );

			if ( ! empty( $username ) ) {
				switch ( $social_service ) {
					case 'facebook':
						$link  = 'https://www.facebook.com/' . $username;
						$title = __( 'Facebook Page:', 'mediavine-create' ) . ' ' . $username;
						break;
					case 'instagram':
						$link  = 'https://instagram.com/' . $username;
						$title = __( 'Instagram:', 'mediavine-create' ) . ' ' . $username;
						break;
					case 'pinterest':
						$link  = 'https://www.pinterest.com/' . $username;
						$title = __( 'Pinterest Profile:', 'mediavine-create' ) . ' ' . $username;
						break;
				}

				if ( ! empty( $title ) && ! empty( $link ) ) {
					$tag = '<a href="' . $link . '" title="' . $title . '" class="mv-create-social-link" target="_blank" rel="noreferrer noopener">';
				}
			}
		}

		return $tag;
	}

	/**
	 * Resolve a list's effective layout.
	 *
	 * Lists store an explicit layout per card; an empty value means "follow
	 * the site default" (the mv_create_list_layout setting). Unknown values
	 * fall back to hero so the template dispatch always finds a view.
	 *
	 * @param string|null $layout The list's stored layout (may be empty).
	 * @return string One of hero|grid|circles|numbered.
	 */
	public static function resolve_list_layout( $layout ) {
		$valid = self::ALLOWED_LIST_LAYOUTS;
		if ( ! empty( $layout ) && in_array( $layout, $valid, true ) ) {
			return $layout;
		}
		$default = \Mediavine\Settings::get_setting( self::$settings_group . '_list_layout', 'hero' );
		return in_array( $default, $valid, true ) ? $default : 'hero';
	}

	/**
	 * Whether a list's ranked layouts (Editorial, Leaderboard, Ranked,
	 * Countdown) should print their rank numbers.
	 *
	 * The card's list_rank_display ('show' / 'hide') wins; an empty value
	 * follows the site-wide mv_create_list_show_ranks setting.
	 *
	 * @param array $creation Published creation data.
	 * @return bool
	 */
	public static function show_list_ranks( $creation ) {
		$display = isset( $creation['list_rank_display'] ) ? $creation['list_rank_display'] : '';
		if ( 'hide' === $display ) {
			return false;
		}
		if ( 'show' === $display ) {
			return true;
		}
		$site_default = \Mediavine\Settings::get_setting( self::$settings_group . '_list_show_ranks', true );
		return filter_var( $site_default, FILTER_VALIDATE_BOOLEAN );
	}

	/**
	 * Build the CSS custom properties for the card's color theme.
	 *
	 * Returned as an inline style string applied directly to each
	 * .mv-create-card element. A wp_head <style> block was previously used,
	 * but Remove-Unused-CSS optimizers (WP Rocket RUCSS, etc.) strip it
	 * because the rule body is just custom-property declarations they can't
	 * tie back to a "used" selector. Element style attributes are not
	 * touched by those optimizers.
	 *
	 * @param bool $refresh Recompute and replace the per-request cache. Only needed
	 *                      by tests that change the color settings mid-request.
	 */
	public static function get_card_inline_style( $refresh = false ) {
		static $cached = null;

		if ( $refresh || null === $cached ) {
			$cached = self::build_card_inline_style();
		}
		return $cached;
	}

	/**
	 * Derive the card's color custom properties from the current settings.
	 *
	 * @return string Inline style declarations, space separated.
	 */
	private static function build_card_inline_style() {
		$color           = trim( (string) \Mediavine\Settings::get_setting( 'mv_create_color' ) );
		$secondary_color = trim( (string) \Mediavine\Settings::get_setting( 'mv_create_secondary_color' ) );

		$properties = [];

		$inherit_font_size = \Mediavine\Settings::get_setting( 'mv_create_inherit_theme_fontsize', false );
		if ( $inherit_font_size ) {
			$properties[] = 'font-size: 1em;';
			$properties[] = '--mv-create-base-font-size: 1em;';
			$properties[] = '--mv-create-title-primary: 1.875em;';
			$properties[] = '--mv-create-title-secondary: 1.5em;';
			$properties[] = '--mv-create-subtitles: 1.125em;';
		}

		$has_primary   = ! empty( $color ) && '#' !== $color;
		$has_secondary = ! empty( $secondary_color ) && '#' !== $secondary_color;

		if ( $has_primary ) {
			$properties[] = '--mv-create-base: ' . $color . ' !important;';

			// As with the secondary color below, the alt shade moves away from the
			// base — darker for a light color, lighter for a dark one — and is
			// always emitted. Themes use it as the hover background against
			// --mv-create-text, so leaving it unset for a light primary dropped
			// those hovers onto the stylesheet's own dark fallback: black text on
			// a near-black background for a white primary.
			$color_alt = Creations_Views_Colors::darken( $color, 20 );
			if ( Creations_Views_Colors::is_dark( $color ) ) {
				$color_alt = Creations_Views_Colors::lighten( $color, 20 );
			}
			$properties[] = '--mv-create-alt: ' . $color_alt . ' !important;';
			$properties[] = '--mv-create-alt-text: ' . Creations_Views_Colors::contrast_text( $color_alt ) . ' !important;';

			$color_hover = Creations_Views_Colors::darken( $color_alt, 20 );
			if ( Creations_Views_Colors::is_dark( $color_alt ) ) {
				$color_hover  = Creations_Views_Colors::lighten( $color_alt, 20 );
				$properties[] = '--mv-create-alt-hover: ' . $color_hover . ' !important;';
			}

			$properties[] = '--mv-create-text: ' . Creations_Views_Colors::contrast_text( $color ) . ' !important;';
		}

		if ( $has_secondary ) {
			$properties[] = '--mv-create-secondary-base: ' . $secondary_color . ' !important;';

			// The alt shade moves away from the base — darker for a light color,
			// lighter for a dark one — and is always emitted. Widget CSS pairs it
			// (as the active toggle's background) with --mv-create-secondary-text,
			// so leaving it unset left that text sitting on the stylesheet's own
			// dark fallback: black-on-#333 for a white secondary color.
			$secondary_color_alt = Creations_Views_Colors::darken( $secondary_color, 20 );
			if ( Creations_Views_Colors::is_dark( $secondary_color ) ) {
				$secondary_color_alt = Creations_Views_Colors::lighten( $secondary_color, 20 );
			}
			$properties[] = '--mv-create-secondary-alt: ' . $secondary_color_alt . ' !important;';

			$secondary_color_hover = Creations_Views_Colors::darken( $secondary_color_alt, 20 );
			if ( Creations_Views_Colors::is_dark( $secondary_color_alt ) ) {
				$secondary_color_hover = Creations_Views_Colors::lighten( $secondary_color_alt, 20 );
				$properties[]          = '--mv-create-secondary-alt-hover: ' . $secondary_color_hover . ' !important;';
			}

			$properties[] = '--mv-create-secondary-text: ' . Creations_Views_Colors::contrast_text( $secondary_color ) . ' !important;';
			$properties[] = '--mv-create-secondary-base-trans: ' . Creations_Views_Colors::to_rgba( $secondary_color, 0.8 ) . ' !important;';
			// Stars sit on the card's white background, so a near-white fill is
			// invisible. The default fill is the secondary color mixed halfway to
			// white; when that washes out, fall back to the secondary color
			// itself, and when even that is too pale, emit nothing so the theme's
			// own star color applies.
			$star_fill  = Creations_Views_Colors::mix( $secondary_color, '#fff' );
			$star_hover = $secondary_color;
			if ( Creations_Views_Colors::contrast_ratio( $star_hover, '#ffffff' ) >= self::MIN_STAR_CONTRAST ) {
				if ( Creations_Views_Colors::contrast_ratio( $star_fill, '#ffffff' ) < self::MIN_STAR_CONTRAST ) {
					$star_fill = $star_hover;
				}
				$properties[] = '--mv-star-fill: ' . $star_fill . ' !important;';
				$properties[] = '--mv-star-fill-hover: ' . $star_hover . ' !important;';
			}
		}

		// Step name separator. The card stylesheet falls back to ":", so only a
		// custom one is emitted. Carried on the card itself so renders outside the
		// theme's wp_head (block editor preview, Interactive Mode) get it too.
		$separator = Creations_Views_Step_Display::step_name_separator();
		if ( ':' !== $separator ) {
			$properties[] = '--cre-step-name-sep: "' . $separator . '";';
		}

		return implode( ' ', $properties );
	}

	/**
	 * Output custom CSS in the footer so it loads after all theme stylesheets.
	 *
	 * Theme stylesheets may be enqueued late (during shortcode rendering) or
	 * injected by the dev server, so outputting in wp_footer guarantees the
	 * custom CSS always has the final word on specificity.
	 *
	 * Only outputs on pages where a Create card was rendered.
	 */
	public function output_custom_css() {
		if ( empty( self::$has_card ) ) {
			return;
		}
		$custom_css = \Mediavine\Settings::get_setting( 'mv_create_custom_css' );
		if ( ! empty( $custom_css ) && GateKeeper::can_access( GateKeeper::FEATURE_CUSTOM_CSS ) ) {
			// phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet, WordPress.Security.EscapeOutput.OutputNotEscaped -- intentional late (wp_footer @999) inline dynamic per-card CSS; enqueuing cannot preserve cascade priority. Content stripped of tags before output.
			echo '<style id="mv-create-custom-css">' . wp_strip_all_tags( $custom_css ) . '</style>';
		}
	}

	/**
	 * Disable image sizes, use `mv_create_disable_image_sizes` filter
	 *
	 * @param array  $sizes Image sizes from WordPress
	 * @param string $function Function called by filter (not used)
	 *
	 * @return array
	 */
	public function disable_image_sizes( $sizes, $function ) {

		$sizes_to_disable = json_decode(Settings::get_setting('mv_create_disable_image_sizes', '[]') ?: '[]');
		if ( empty($sizes_to_disable) ) {
			return $sizes;
		}

		foreach ( $sizes_to_disable as $size ) {
			unset($sizes[ $size ]);
		}

		return $sizes;
	}

	public function add_image_sizes() {
		 $img_sizes = apply_filters('mv_create_image_sizes', self::$img_sizes, __FUNCTION__);
		foreach ( $img_sizes as $img_size => $img_meta ) {
			add_image_size($img_size, $img_meta['width'], $img_meta['height'], $img_meta['crop']);
		}
	}

	public function add_image_size_names( $sizes ) {
		$img_sizes                  = apply_filters('mv_create_image_sizes', self::$img_sizes, __FUNCTION__);
		$mv_create_image_size_names = [];

		foreach ( $img_sizes as $img_size => $img_meta ) {
			$mv_create_image_size_names[ $img_size ] = $img_meta['name'];
		}

		$new_sizes = apply_filters('mv_create_image_size_names', $mv_create_image_size_names);
		$sizes     = array_merge($sizes, $new_sizes);

		return $sizes;
	}

	public function allow_data_attributes( $allowed, $context ) {
		if ( 'post' === $context ) {
			$allowed['div']['data-mv-create-total-ratings']     = true;
			$allowed['div']['data-mv-create-rating']            = true;
			$allowed['div']['data-mv-create-id']                = true;
			$allowed['div']['data-mv-pinterest-desc']           = true;
			$allowed['div']['data-mv-pinterest-img-src']        = true;
			$allowed['div']['data-mv-pinterest-url']            = true;
			$allowed['div']['data-mv-create-object-id']         = true;
			$allowed['div']['data-mv-create-assets-url']        = true;
			$allowed['div']['data-mv-rest-url']                 = true;
			$allowed['div']['data-mv-create-list-content-type'] = true;
			$allowed['div']['data-mv-create-link-href']         = true;
			$allowed['div']['data-mv-create-link-target']       = true;
			$allowed['div']['data-disable-chicory']             = true;
			$allowed['div']['data-slot']                        = true;
		}
		$allowed['img']['nopin']          = true;
		$allowed['img']['data-pin-media'] = true;
		$allowed['img']['data-pin-nopin'] = true;

		$allowed['img']['srcset'] = true;
		$allowed['img']['sizes']  = true;

		return $allowed;
	}

	/**
	 * Attributes that hold a web address, so kses drops ones that aren't.
	 *
	 * @param string[] $attributes Attribute names.
	 * @return string[]
	 */
	public function add_uri_attributes( $attributes ) {
		$attributes[] = 'data-mv-print';

		return $attributes;
	}

	/**
	 * Attributes a card's embeds (YouTube, Vimeo, video shortcodes) may keep.
	 *
	 * Only for HTML shown inside a card. Never add iframes to the site-wide
	 * allowlist: comments and other people's posts are saved with it.
	 *
	 * @return array
	 */
	private static function embed_iframe_attributes() {
		return array_fill_keys( [ 'src', 'width', 'height', 'class', 'title', 'loading', 'frameborder', 'allow', 'allowfullscreen' ], true );
	}

	/**
	 * Optionally rewrite card stylesheets to non-render-blocking preload tags.
	 *
	 * The previous markup used rel="stylesheet preload", which every browser
	 * still applies synchronously. The real pattern is rel="preload" as="style"
	 * with an onload swap to stylesheet (plus noscript fallback).
	 *
	 * Gated behind mv_create_async_styles (default false): cards are
	 * server-rendered, so async CSS can flash unstyled above the fold. Opt in
	 * with add_filter( 'mv_create_async_styles', '__return_true' ).
	 *
	 * @param string $tag    Style tag to be outputted.
	 * @param string $handle Style handle.
	 * @param string $href   Stylesheet URL.
	 *
	 * @return string Style tag to be outputted.
	 */
	public function add_async_styles( $tag, $handle, $href ) {
		$prefix = 'mv-create-card_';
		if ( 'mv-create-card-base' !== $handle && substr( $handle, 0, strlen( $prefix ) ) !== $prefix ) {
			return $tag;
		}

		/**
		 * Whether to load card CSS asynchronously via preload.
		 *
		 * Default false to avoid FOUC on server-rendered cards near the top of
		 * the page. When enabled, card CSS leaves the render-blocking-resources
		 * audit; disable again if unstyled flash is unacceptable.
		 *
		 * @param bool   $async  Whether to async-load this card stylesheet.
		 * @param string $handle Style handle being filtered.
		 * @param string $href   Stylesheet URL.
		 */
		if ( ! apply_filters( 'mv_create_async_styles', false, $handle, $href ) ) {
			return $tag;
		}

		// phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet -- style_loader_tag rewrite of an already-enqueued mv-create handle into async preload + noscript fallback.
		$new_tag  = sprintf(
			'<link rel="preload" class="mv-create-styles" href="%s" as="style" onload="%s">',
			esc_url( $href ),
			esc_attr( "this.onload=null;this.rel='stylesheet'" )
		);
		$new_tag .= '<noscript>' . $tag . '</noscript>';

		return $new_tag;
	}

	public function register_styles() {
		$base_url = apply_filters('mv_recipe_stylesheet', Plugin_Context::assets_url() . 'client/build/card-base.' . Plugin::VERSION . '.css');
		wp_register_style('mv-create-card-base', $base_url, [], Plugin::VERSION);

		$card_styles = Creations_Views_Themes::get_style_slugs();
		foreach ( $card_styles as $card_style ) {
			$style_url = apply_filters('mv_recipe_stylesheet', Plugin_Context::assets_url() . "client/build/card-$card_style." . Plugin::VERSION . '.css');
			wp_register_style("mv-create-card_$card_style", $style_url, [ 'mv-create-card-base' ], Plugin::VERSION);
		}
	}

	/**
	 * Remove every `<script>` tag (and its contents) from author-written HTML.
	 *
	 * Shortcodes are left unexpanded, so this is safe for both the render path
	 * (which expands them afterwards) and REST payloads that return raw card
	 * fields to readers such as Create Studio's Interactive Mode.
	 *
	 * @param string $html Author-written HTML.
	 * @return string HTML without script tags, or '' if PCRE failed.
	 */
	public static function strip_author_scripts( $html ) {
		$html = (string) $html;

		// Loop so a tag rebuilt by removing an inner one (`<scr<script></script>ipt>`)
		// is removed too.
		do {
			$before = $html;
			$html   = preg_replace( '#<\s*script\b[^>]*>.*?<\s*/\s*script\s*>#is', '', $html );
			$html   = preg_replace( '#<\s*/?\s*script\b[^>]*>?#i', '', (string) $html );
			if ( null === $html ) {
				// PCRE gave up (backtrack limit); fail closed rather than return unchecked input.
				return '';
			}
		} while ( $html !== $before );

		return $html;
	}

	/**
	 * Apply strip_author_scripts() to every string in a card payload
	 * (objects and arrays are walked recursively).
	 *
	 * @param mixed $value Card object, array, or scalar.
	 * @return mixed The same structure with scripts removed from its strings.
	 */
	public static function strip_author_scripts_deep( $value ) {
		if ( is_string( $value ) ) {
			return false === stripos( $value, 'script' ) ? $value : self::strip_author_scripts( $value );
		}
		if ( is_array( $value ) ) {
			foreach ( $value as $key => $item ) {
				$value[ $key ] = self::strip_author_scripts_deep( $item );
			}
			return $value;
		}
		if ( is_object( $value ) ) {
			foreach ( get_object_vars( $value ) as $key => $item ) {
				$value->{$key} = self::strip_author_scripts_deep( $item );
			}
		}
		return $value;
	}

	/**
	 * Depth of render_author_html() calls in progress: card-only shortcodes check it.
	 *
	 * @var int
	 */
	private static $author_html_depth = 0;

	/**
	 * Whether a Create card field is being rendered right now.
	 *
	 * @return bool
	 */
	public static function is_rendering_author_html() {
		return self::$author_html_depth > 0;
	}

	/**
	 * Expand the shortcodes in author-written card HTML (notes, instructions, the
	 * video shortcode field) and sanitize the result.
	 *
	 * Shortcodes such as third-party video players can emit `<script>` tags, so the
	 * output allows them. Scripts the author typed are removed before expansion, so
	 * the only scripts left are ones a shortcode handler generated — the same trust
	 * core gives shortcode output in post content. Card editors don't need
	 * `unfiltered_html`, so their own markup must never carry a script.
	 *
	 * @param string $html Author-written HTML that may contain shortcodes.
	 * @return string Sanitized HTML.
	 */
	public static function render_author_html( $html ) {
		$html = self::strip_author_scripts( $html );

		$allowed           = wp_kses_allowed_html( 'post' );
		$allowed['iframe'] = array_merge( $allowed['iframe'] ?? [], self::embed_iframe_attributes() );
		$allowed['script'] = [
			'type'           => true,
			'src'            => true,
			'async'          => true,
			'data-noptimize' => true,
		];
		$allowed['source'] = array_merge( (array) ( $allowed['source'] ?? [] ), self::media_source_attributes() );

		self::$author_html_depth++;
		try {
			$rendered = do_shortcode( $html );
		} finally {
			self::$author_html_depth--;
		}

		// Some WordPress versions put an old-IE comment before a player. kses escapes it into visible text.
		$rendered = preg_replace( "#<!--\[if lt IE 9\]><script>document\.createElement\('(?:audio|video)'\);</script><!\[endif\]-->\s*#", '', $rendered );

		return wp_kses( $rendered, $allowed );
	}

	/**
	 * Adds async to enqued script
	 *
	 * @param string $tag script tag to be outputted
	 * @param string $handle enque handle
	 *
	 * @return string script tag to be outputted
	 */
	public function add_async_attribute( $tag, $handle ) {
		$is_module = false;
		foreach ( [ Plugin::PLUGIN_DOMAIN . '/client.js', self::PRINT_SCRIPT_HANDLE ] as $prefix ) {
			if ( substr($handle, 0, strlen($prefix)) === $prefix ) {
				$is_module = true;
				break;
			}
		}
		if ( ! $is_module ) {
			return $tag;
		}

		// Vite ships ESM. Themes without html5 script support emit type="text/javascript" first;
		// browsers honour that and treat the bundle as a classic script. Replace (don't append)
		// type/async/data-noptimize on the src-bearing tag only.
		//
		// remove_attribute() before set_attribute() is deliberate: set_attribute() rewrites only
		// the first occurrence and leaves any duplicate copies in place, while remove_attribute()
		// clears every copy. Without the removal pass a tag that reached us already carrying two
		// of the same attribute would keep the extra one.
		$processor = new \WP_HTML_Tag_Processor( $tag );
		while ( $processor->next_tag( 'script' ) ) {
			if ( null === $processor->get_attribute( 'src' ) ) {
				continue;
			}
			foreach ( [ 'type', 'async', 'data-noptimize' ] as $attribute ) {
				$processor->remove_attribute( $attribute );
			}
			$processor->set_attribute( 'type', 'module' );
			$processor->set_attribute( 'async', true );
			$processor->set_attribute( 'data-noptimize', true );
			break;
		}

		return $processor->get_updated_html();
	}

	public function register_scripts() {
		$handle     = Plugin::PLUGIN_DOMAIN . '/client.js';
		$script_url = Plugin_Context::assets_url() . 'client/build/bundle.' . Plugin::VERSION . '.js';
		$dev_origin = Plugin_Context::dev_asset_origin( 'client' );
		if ( '' !== $dev_origin ) {
			$script_url = $dev_origin . '/bundle.js';
		}
		wp_register_script($handle, $script_url, [], Plugin::VERSION, true);


		// Get user-supplied element to mount reviews UI on, but revert to null if "enable" option isn't set.
		$reviews_div            = \Mediavine\Settings::get_setting(self::$settings_group . '_public_reviews_el');
		$public_reviews_enabled = \Mediavine\Settings::get_setting(self::$settings_group . '_enable_public_reviews');
		if ( empty($public_reviews_enabled) ) {
			$reviews_div = null;
		}

		// Checkbox values are stored as '', '0', '1', 'true' or 'false'; a plain
		// (bool) cast would read 'false' as true.
		$reviews_standalone = filter_var(
			\Mediavine\Settings::get_setting(self::$settings_group . '_public_reviews_when_comments_closed', true),
			FILTER_VALIDATE_BOOLEAN
		);
		// Lets the client tell "closed" from "a comment system that fills in later".
		$comments_status    = is_singular() ? ( comments_open() ? 'open' : 'closed' ) : 'unknown';
		$reviews_placement  = 'after_card' === \Mediavine\Settings::get_setting(self::$settings_group . '_public_reviews_closed_placement') ? 'after_card' : 'after_content';

		// Rating_Policy owns the thresholds (mode, required level and the legacy
		// `mv_create_ratings_*_threshold` filters).
		// In comments mode the CTA stays on; the client routes it to the comment form.
		$review_form_enabled      = Rating_Policy::form_enabled() || Rating_Policy::comments_enabled();
		$ratings_submit_threshold = Rating_Policy::submit_threshold();
		$ratings_prompt_threshold = Rating_Policy::prompt_threshold();

		$px_btwn_ads = \Mediavine\Settings::get_setting(self::$settings_group . '_ad_density');

		wp_localize_script(
			$handle,
			'MV_CREATE_SETTINGS',
			[
				'__API_ROOT__'           => rest_url(),
				'__REVIEWS_DIV__'        => $reviews_div,
				'__REVIEWS_STANDALONE__' => $reviews_standalone,
				'__REVIEWS_PLACEMENT__'  => $reviews_placement,
				'__COMMENTS_STATUS__'    => $comments_status,
				'__PROMPT_THRESHOLD__'   => $ratings_prompt_threshold,
				'__SUBMIT_THRESHOLD__'   => $ratings_submit_threshold,
				'__PX_BETWEEN_ADS__'     => $px_btwn_ads,
				'__USER_ID__'            => get_current_user_id(),
				// The page the reader is on; the comments-mode modal comments there.
				'__POST_ID__'            => is_singular() ? (int) get_queried_object_id() : 0,
				// Lets the comments-mode modal post as the logged-in reader. Empty for
				// visitors, so a cached logged-out page never carries a stale nonce.
				'__REST_NONCE__'         => is_user_logged_in() ? wp_create_nonce( 'wp_rest' ) : '',
				'__REVIEW_LIMITS__'      => [
					'author_name'    => Reviews_API::MAX_AUTHOR_NAME_LENGTH,
					'review_title'   => Reviews_API::MAX_REVIEW_TITLE_LENGTH,
					'review_content' => Reviews_API::MAX_REVIEW_CONTENT_LENGTH,
					'email'          => Reviews_API::MAX_EMAIL_LENGTH,
				],
				'__OPTIONS__'            => [
					// Review INTAKE gate (CRE-297). Display of existing reviews, the
					// aggregate rating and the public reviews tab stay ungated;
					// only the affordances that collect a NEW review are hidden.
					'reviewCollectionEnabled' => GateKeeper::can_access( GateKeeper::FEATURE_REVIEW_COLLECTION ),
					// The in-card CTA opens the review form, so ratings-only mode hides it.
					'reviews_ctas'    => (bool) \Mediavine\Settings::get_setting('mv_create_reviews_ctas', false) && GateKeeper::can_access( GateKeeper::FEATURE_REVIEW_COLLECTION ) && $review_form_enabled,
					'reviewPolicy'    => Rating_Policy::client_settings(),
					// In comments mode, site staff (can moderate comments) see read-only stars.
					'canRate'         => Comment_Ratings::user_can_rate(),
					// Sites that require login to comment: where logged-out readers sign in.
					'commentLoginUrl' => ( get_option( 'comment_registration' ) && ! is_user_logged_in() ) ? wp_login_url( (string) get_permalink() ) : '',
					'jtc_enabled'     => (bool) \Mediavine\Settings::get_setting('mv_create_enable_jump_to_recipe', false),
					'asset_url'       => Plugin_Context::assets_url(),
					'wakeLockEnabled' => (bool) \Mediavine\Settings::get_setting('mv_create_enable_hands_free_mode', false),
					'canReplyToReviews' => \Mediavine\Permissions::is_user_authorized(),
					// Front-end "Feature" action: same rule as the featured endpoint. Logged-in only.
					'canFeatureReviews' => Featured_Review::user_can_feature(),
					// Multi-card posts: the only card whose reviews can be featured here (0 = any).
					'featureCardId'     => ( is_singular() && Featured_Review::user_can_feature() ) ? Featured_Review::post_card_id( (int) get_queried_object_id() ) : 0,
					// Front-end "where should it show?" prompt saves per-post placement meta: edit rights on this post + the feature gate.
					'canSetPostPlacement' => is_singular() && Featured_Review::user_can_set_placement( (int) get_queried_object_id() ),
					'editPostLink'      => ( is_singular() && current_user_can( 'edit_post', (int) get_queried_object_id() ) ) ? (string) get_edit_post_link( (int) get_queried_object_id(), 'raw' ) : '',
					'checklistsEnabled' => (bool) \Mediavine\Settings::get_setting('mv_create_enable_checklists', false) && GateKeeper::can_access( GateKeeper::FEATURE_CHECKLISTS ),
					'checklistSections' => \Mediavine\Settings::get_setting('mv_create_checklist_sections', 'ingredients'),
					'unitConversionEnabled' => (bool) \Mediavine\Settings::get_setting('mv_create_enable_unit_conversion', false) && GateKeeper::can_access( GateKeeper::FEATURE_UNIT_CONVERSION ),
					'interactiveModeEnabled' => GateKeeper::is_interactive_mode_enabled(),
					'interactiveModeCardTypes' => GateKeeper::interactive_mode_card_types(),
					'ctaVariant' => \Mediavine\Settings::get_setting('mv_create_interactive_mode_cta_variant', 'inline-banner'),
					'ctaTitle' => \Mediavine\Settings::get_setting('mv_create_interactive_mode_cta_title', ''),
					'ctaSubtitle' => \Mediavine\Settings::get_setting('mv_create_interactive_mode_cta_subtitle', ''),
				],
			]
		);

		wp_localize_script(
			$handle,
			'MV_CREATE_I18N',
			Translation::client_terms()
		);
	}

	public static function create_wp_kses( $allowed, $context ) {
		// Create card specifics
		$allowed['div']['data-mv-create-total-ratings'] = true;
		$allowed['div']['data-mv-create-rating']        = true;
		$allowed['div']['data-mv-create-id']            = true;
		$allowed['div']['data-mv-pinterest-desc']       = true;
		$allowed['div']['data-mv-pinterest-img-src']    = true;
		$allowed['div']['data-mv-pinterest-url']        = true;
		$allowed['div']['data-mv-create-object-id']     = true;
		$allowed['div']['data-mv-create-assets-url']    = true;
		$allowed['div']['data-mv-rest-url']             = true;
		$allowed['div']['data-derive-font-from']        = true;

		// Video Shortcode
		$allowed['div']['data-value']        = true;
		$allowed['div']['data-sticky']       = true;
		$allowed['div']['data-autoplay']     = true;
		$allowed['div']['data-ratio']        = true;
		$allowed['div']['data-volume']       = true;
		$allowed['iframe'] = array_merge( $allowed['iframe'] ?? [], self::embed_iframe_attributes() );

		$allowed['img']['nopin']          = true;
		$allowed['img']['data-pin-media'] = true;
		$allowed['img']['data-pin-nopin'] = true;

		// The files a [video] or [audio] shortcode plays.
		$allowed['source'] = array_merge( (array) ( $allowed['source'] ?? [] ), self::media_source_attributes() );

		$allowed['input']['type']  = true;
		$allowed['input']['name']  = true;
		$allowed['input']['value'] = true;

		$allowed['button']['data-mv-print'] = true;
		$allowed['button']['rel']           = true;

		$allowed['a']['data-derive-button-from'] = true;
		// List image links are duplicates of the title link; keep them out of the tab order.
		$allowed['a']['tabindex'] = true;

		$allowed['form']['class']  = true;
		$allowed['form']['method'] = true;
		$allowed['form']['action'] = true;
		$allowed['form']['target'] = true;

		// SVGs
		$allowed['svg']  = [
			'class'   => true,
			'xmlns'   => true,
			'width'   => true,
			'height'  => true,
			'viewbox' => true, // <= Must be lower case!
		];
		$allowed['path'] = [
			'd'    => true,
			'fill' => true,
		];

		return $allowed;
	}

	/**
	 * Attributes a `<source>` inside a video or audio player may keep. WordPress's
	 * post allowlist has the players but not their sources, so only cards add it.
	 *
	 * @return array
	 */
	private static function media_source_attributes() {
		return [
			'src'   => true,
			'type'  => true,
			'media' => true,
		];
	}

	/**
	 * Gets all available image size data for MV Create images
	 *
	 * @param string $function Name of function
	 * @return array Image size data for MV Create images
	 */
	public static function get_all_image_sizes( $function = __FUNCTION__ ) {
		// Retrieve from static if available so we don't do this work repeatedly
		if ( empty(self::$available_image_sizes) ) {
			$image_sizes = apply_filters('mv_create_image_sizes', self::$img_sizes, $function);

			// Make sure base sizes exist or we will lose available image sizes
			$image_sizes = Images::get_required_base_sizes($image_sizes);

			self::$available_image_sizes = $image_sizes;
		}

		return self::$available_image_sizes;
	}

	/**
	 * Whether a post may show the cards it names to the current viewer: its
	 * author has Create access (so could have published or placed any card),
	 * and the viewer can read the post and isn't stopped by its password. A
	 * card the post holds (see Card_Placements) isn't shown either way.
	 *
	 * @param int $post_id Post ID.
	 * @param int $card_id Card ID.
	 * @return bool
	 */
	public static function post_shows_its_cards_to_viewer( $post_id, $card_id ) {
		$post = $post_id ? get_post( $post_id ) : null;
		if ( ! $post || post_password_required( $post ) ) {
			return false;
		}
		if ( ! \Mediavine\Permissions::user_has_access( (int) $post->post_author ) || Card_Placements::is_held( $post->ID, $card_id ) ) {
			return false;
		}

		return Creations::is_post_open_to_visitors( $post ) || current_user_can( 'read_post', $post->ID );
	}

	/**
	 * Whether a card may be shown in a post to the current viewer.
	 *
	 * @param int $card_id Card ID.
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function can_show_card_in_post( $card_id, $post_id ) {
		return Creations::find_public( $card_id ) || self::post_shows_its_cards_to_viewer( $post_id, $card_id );
	}

	public static function prep_creation_view( $atts ) {
		$id       = get_current_post_id();
		$creation = self::$models_v2->mv_creations->find_one( $atts['key'] );

		// We need a creation id to move any further, meaning creation does exist.
		if ( empty( $creation->id ) ) {
			return;
		}

		self::maybe_self_heal_post_association( $creation, $id );

		// The key is whatever number the post's author typed, so naming a card
		// is not proof they may show it. A card renders (and republishes) when
		// either this viewer could see it through the public routes, or the
		// post showing it was written by someone with Create access and this
		// viewer can read that post. The second case covers members reading a
		// private post, and cards that were never published (legacy and
		// migrated cards have an empty snapshot and publish on first view).
		// A Contributor's draft or preview naming another author's card
		// therefore renders nothing and publishes nothing.
		$fresh = self::$models_v2->mv_creations->find_one( $creation->id );
		if ( empty( $fresh->id ) ) {
			return;
		}
		if ( ! self::is_publicly_visible( $fresh ) && ! self::post_shows_its_cards_to_viewer( $id, $fresh->id ) ) {
			return;
		}
		$creation = $fresh;

		// This stays forever.
		// This method checks several factors to decide if the card needs
		// to be republished before being displayed. It allows us to add cards
		// to a `republish_queue` when things need to be fixed en masse.
		$creation = empty( $atts['print'] )
			? \Mediavine\Create\Publish::maybe_republish( $creation )
			: \Mediavine\Create\Publish::for_print( $creation );

		$published_creation = json_decode( $creation->published ?: '{}', true );

		if ( $published_creation ) {
			$published_creation = Creations::use_current_home_post( $published_creation, $creation, $id );
		}

		// Merge card-level fields that live outside the published JSON blob.
		// Always use the DB column as source of truth, overriding any stale
		// values that may have been captured in the published JSON at publish time.
		if ( $published_creation ) {
			$card_fields = [ 'video_position', 'products_position', 'products_display_mode', 'products_section_title', 'list_rank_display' ];
			foreach ( $card_fields as $field ) {
				// The section title is text the publisher writes, so an edit waits for publishing.
				if ( 'products_section_title' === $field && array_key_exists( $field, $published_creation ) ) {
					continue;
				}
				if ( isset( $creation->$field ) ) {
					$published_creation[ $field ] = $creation->$field;
				}
			}
		}

		// If a card specifies its own layout (for instance, for Lists)
		// it should override the style. Lists without an explicit layout
		// follow the site-wide default list layout.
		if ( isset( $atts['type'] ) && 'list' === $atts['type'] && empty( $atts['layout'] ) ) {
			$atts['layout'] = self::resolve_list_layout( '' );
		}
		if ( ! empty( $atts['layout'] ) ) {
			$atts['style'] = $atts['layout'];
		}

		if ( $published_creation ) {
			// Resolve the list layout up front so the template dispatch
			// (Creations_Views_Hooks::mv_create_list reads creation['layout'])
			// always sees a concrete layout — an empty stored value means
			// "follow the site default". Doing it here rather than only in
			// Creations_Views_List_Item_Preparer keeps it true for lists with
			// no items, which the preparer returns from early.
			if ( 'list' === $atts['type'] ) {
				$atts['layout']               = self::resolve_list_layout( isset( $published_creation['layout'] ) ? $published_creation['layout'] : '' );
				$published_creation['layout'] = $atts['layout'];
			}

			$classes = Creations_Views_Card_Class_Builder::build_base_classes( $atts );

			// We don't want to waste resources for lists.
			if ( 'list' !== $atts['type'] ) {
				// Make sure products have images.
				if ( $published_creation['products'] ) {
					foreach ( $published_creation['products'] as &$product ) {
						$product['thumbnail_src'] = Products_Map::get_correct_thumbnail_src( $product );
					}
					unset( $product );
				}

				$published_creation = Creations_Views_Social_Footer::prepare( $published_creation, $atts['type'] );
			}

			// Add image tags.
			$img_sizes                    = self::get_all_image_sizes( __FUNCTION__ );
			// Lists honor their own photo ratio (falls back to the site-wide one).
			$img_size                     = 'list' === $atts['type'] ? self::get_list_image_size() : self::get_image_size();
			$published_creation['images'] = \Mediavine\View_Loader::get_mv_image_tags( $published_creation, $img_sizes );

			$classes = Creations_Views_Card_Class_Builder::append_image_classes(
				$classes,
				$atts,
				! is_null( $published_creation['images'] ),
				$img_size
			);
			$published_creation['classes'] = implode( ' ', $classes );

			$published_creation = Creations_Views_Pinterest_Markup::prepare( $published_creation, $img_size );
			$pinterest_location = $published_creation['pinterest_class'];

			// Enable override of author by default copyright.
			if ( \Mediavine\Settings::get_setting( self::$settings_group . '_copyright_override' ) ) {
				$published_creation['author'] = \Mediavine\Settings::get_setting( self::$settings_group . '_copyright_attribution' );
			}

			$published_creation_pinterest_img = wp_get_attachment_image_src( $published_creation['pinterest_img_id'], 'mv_creation_vert' );
			if ( is_array( $published_creation_pinterest_img ) ) {
				$published_creation['pinterest_img'] = $published_creation_pinterest_img[0];
			}

			$published_creation = Creations_Views_List_Item_Preparer::prepare(
				$published_creation,
				$atts,
				$pinterest_location
			);

			// Add unit conversion data if feature is enabled and card is a recipe.
			$uc_is_recipe  = 'recipe' === $atts['type'];

			if ( $uc_is_recipe && self::feature_active_for_card( $published_creation, 'unit_conversion' ) ) {
				$conversion_data = self::get_unit_conversion_data( $creation->id, $published_creation['ingredients'] ?? [] );
				$conversion_data = Unit_Conversion::get_instance()->apply_overrides(
					$conversion_data,
					self::flatten_ingredient_rows( $published_creation['ingredients'] ?? null )
				);
				if ( ! empty( $conversion_data ) ) {
					$published_creation['unit_conversions'] = $conversion_data;
				}
			}

			// Remove hardcoded ad hints from instructions.
			$published_creation['instructions'] = str_replace( '<div class="mv-create-target"><div class="mv_slot_target" data-slot="recipe"></div></div>', '', (string) $published_creation['instructions'] );

			// Step names ([mv_schema_meta name="…"]) become a visible name span; the Card Appearance setting decides how it shows.
			$published_creation['instructions'] = Creations_Views_Step_Display::render_step_names( $published_creation['instructions'] );

			// Sanitize empty-ish fields, which may contain nothing but empty p tags.
			$fields_to_check = [ 'instructions', 'notes' ];

			foreach ( $fields_to_check as $field ) {
				$temp = $published_creation[ $field ];
				// Strip out HTML tags.
				$no_more_tags   = wp_strip_all_tags( $temp ?: '' );
				$no_more_spaces = preg_replace( '/\s+/', '', $no_more_tags );
				// If the -stripped- string doesn't have any content, we set to null.
				// An embed or image on its own is content.
				if ( ! strlen( $no_more_spaces ) && ! preg_match( '/<(iframe|img|video|audio)\b/i', $temp ?: '' ) ) {
					$published_creation[ $field ] = null;
				}
			}

			$published_creation = self::apply_json_ld_guards( $published_creation, $atts, $id );
		}

		return $published_creation;
	}

	/**
	 * Self-heal: when a card renders on a singular post missing from associated_posts,
	 * write the association during render so the card stays linked to that post.
	 *
	 * @param object $creation Creation row.
	 * @param int    $post_id  Current post ID.
	 */
	public static function maybe_self_heal_post_association( $creation, $post_id ) {
		$associated_posts = [];
		if ( ! empty( $creation->associated_posts ) ) {
			$associated_posts = json_decode( $creation->associated_posts ?: '[]' );
		}
		if ( ! is_array( $associated_posts ) ) {
			$associated_posts = [];
		}
		// Only a post a visitor can open links a card to itself; a draft, preview
		// or page builder's editor that merely names the card must not.
		if ( Card_Placements::is_showing_unsaved() ) {
			return;
		}
		$post = $post_id ? get_post( $post_id ) : null;
		if ( ! $post || ! Creations::is_post_open_to_visitors( $post ) ) {
			return;
		}
		if ( is_singular() && ! in_array( $post_id, $associated_posts, true ) ) {
			self::associate_post_with_creation( $creation->id, $post_id );
		}
	}

	/**
	 * Prevent duplicate JSON-LD for the same card type on a page, then mark this
	 * card as having emitted schema when it is canonical and schema is enabled.
	 *
	 * @param array $published_creation Published card data.
	 * @param array $atts               Shortcode attributes.
	 * @param int   $post_id            Current post ID.
	 * @return array
	 */
	public static function apply_json_ld_guards( $published_creation, $atts, $post_id ) {
		$type = isset( $atts['type'] ) ? $atts['type'] : '';

		$already_emitted = [
			'recipe' => self::$multiple_recipes,
			'diy'    => self::$multiple_howtos,
			'list'   => self::$multiple_lists,
		];

		if ( ! isset( $already_emitted[ $type ] ) ) {
			return $published_creation;
		}

		// Another post shown on a recipe post's page (related posts) neither
		// prints its schema here nor uses up this post's.
		if ( JSON_LD_Runtime::is_beside_page_card( $post_id ) ) {
			unset( $published_creation['json_ld'] );
			return $published_creation;
		}

		// A render for the page head or an excerpt is thrown away, so it can't
		// count as printed.
		if ( JSON_LD_Runtime::is_hidden_render( $post_id ) ) {
			if ( ! JSON_LD_Runtime::is_main_hidden_card( $published_creation, $type ) ) {
				unset( $published_creation['json_ld'] );
			}
			return $published_creation;
		}

		// Prevent multiple JSON-LD for Lists and How Tos (and recipes).
		$card_id = isset( $published_creation['id'] ) ? (int) $published_creation['id'] : 0;
		if ( $already_emitted[ $type ] && ( isset( self::$recipes_with_schema[ $card_id ] ) || ! JSON_LD_Runtime::always_has_schema( $published_creation ) ) ) {
			unset( $published_creation['json_ld'] );
		}

		$is_canonical = ( $post_id === (int) $published_creation['canonical_post_id'] );

		// Only set the multi-card flag if JSON-LD is outputted.
		// Reverse of what is used to display JSON-LD: check isset so old cards
		// still display schema, and check empty because of some PHP interpreting
		// `! $var` as strict with 0 strings.
		$schema_suppressed = isset( $published_creation['schema_display'] ) && empty( $published_creation['schema_display'] );

		if ( $is_canonical && ! empty( $published_creation['json_ld'] ) && ! $schema_suppressed ) {
			if ( 'recipe' === $type ) {
				self::$multiple_recipes                = true;
				self::$recipes_with_schema[ $card_id ] = true;
			} elseif ( 'diy' === $type ) {
				self::$multiple_howtos = true;
			} elseif ( 'list' === $type ) {
				self::$multiple_lists = true;
			}
		}

		return $published_creation;
	}

	/**
	 * Gets image size setting
	 * @return string Image size setting
	 */
	public static function get_image_size() {
	   return \Mediavine\Settings::get_setting(self::$settings_group . '_photo_ratio', 'mv_create_16x9');
	}

	/**
	 * Gets the image size (photo ratio) for List cards. Lists can set their own
	 * ratio independent of the site-wide Photo Ratio; the 'default' value (or an
	 * unset setting) defers to get_image_size().
	 *
	 * @return string Image size setting
	 */
	public static function get_list_image_size() {
		$list_ratio = \Mediavine\Settings::get_setting( self::$settings_group . '_list_photo_ratio', 'default' );
		if ( ! empty( $list_ratio ) && 'default' !== $list_ratio ) {
			return $list_ratio;
		}
		return self::get_image_size();
	}

	/**
	 * Performs nutrition logic for frontend card render
	 *
	 * @param array array with nutrition values
	 *
	 * @return array|false updated nutrition values or false if none exist
	 */
	public static function get_nutrition_data( $nutrition ) {
		$nutrition_output = [
			'items' => [],
		];

		if ( ! empty($nutrition) ) {
			$use_ugly_nutrition_display = Settings::get_setting(self::$settings_group . '_use_realistic_nutrition_display');

			// Set the nutrition sugar alcohol and net zero display if it's not set or is using the global setting
			if ( ! isset($nutrition['display_zeros']) || '' === $nutrition['display_zeros'] ) {
				$nutrition['display_zeros'] = Settings::get_setting(
					self::$settings_group . '_display_nutrition_zeros',
					false
				);
			}

			$nutrition_facts = [
				'calories'        => [
					'name'  => __('Calories', 'mediavine-create'),
					'unit'  => null,
					'class' => 'calories',
				],
				'total_fat'       => [
					'name'  => __('Total Fat', 'mediavine-create'),
					'unit'  => 'g',
					'class' => 'total-fat',
				],
				'saturated_fat'   => [
					'name'  => __('Saturated Fat', 'mediavine-create'),
					'unit'  => 'g',
					'class' => 'saturated-fat mv-create-nutrition-indent',
				],
				'trans_fat'       => [
					'name'  => __('Trans Fat', 'mediavine-create'),
					'unit'  => 'g',
					'class' => 'trans-fat mv-create-nutrition-indent',
				],
				'unsaturated_fat' => [
					'name'  => __('Unsaturated Fat', 'mediavine-create'),
					'unit'  => 'g',
					'class' => 'unsaturated-fat mv-create-nutrition-indent',
				],
				'cholesterol'     => [
					'name'  => __('Cholesterol', 'mediavine-create'),
					'unit'  => 'mg',
					'class' => 'cholesterol',
				],
				'sodium'          => [
					'name'  => __('Sodium', 'mediavine-create'),
					'unit'  => 'mg',
					'class' => 'sodium',
				],
				'carbohydrates'   => [
					'name'  => __('Carbohydrates', 'mediavine-create'),
					'unit'  => 'g',
					'class' => 'carbohydrates',
				],
				'net_carbs'       => [
					'name'  => __('Net Carbohydrates', 'mediavine-create'),
					'unit'  => 'g',
					'class' => 'net-carbohydrates mv-create-nutrition-indent',
				],
				'fiber'           => [
					'name'  => __('Fiber', 'mediavine-create'),
					'unit'  => 'g',
					'class' => 'fiber mv-create-nutrition-indent',
				],
				'sugar'           => [
					'name'  => __('Sugar', 'mediavine-create'),
					'unit'  => 'g',
					'class' => 'sugar mv-create-nutrition-indent',
				],
				'sugar_alcohols'  => [
					'name'  => __('Sugar Alcohols', 'mediavine-create'),
					'unit'  => 'g',
					'class' => 'sugar-alcohols mv-create-nutrition-indent',
				],
				'protein'         => [
					'name'  => __('Protein', 'mediavine-create'),
					'unit'  => 'g',
					'class' => 'protein',
				],
			];

			foreach ( $nutrition_facts as $slug => $nutrition_fact ) {
				if ( isset($nutrition[ $slug ]) && ( ! empty($nutrition[ $slug ]) || 0 === $nutrition[ $slug ] || '0' === $nutrition[ $slug ] ) ) {
					$nutrition_label             = ( $use_ugly_nutrition_display ) ? $nutrition_fact['name'] : $nutrition_fact['name'] . ':';
					$nutrition_output['items'][] = [
						'slug'  => $slug,
						'label' => $nutrition_label,
						'value' => $nutrition[ $slug ],
						'unit'  => $nutrition_fact['unit'],
						'class' => $nutrition_fact['class'],
					];
				}
			}
		}

		if ( ! empty($nutrition_output['items']) ) {
			$nutrition_output['number_of_servings'] = $nutrition['number_of_servings'];
			$nutrition_output['serving_size']       = $nutrition['serving_size'];
			$nutrition_output['display_zeros']      = $nutrition['display_zeros'];

			return $nutrition_output;
		}

		return false;
	}

	/**
	 * Build unit conversion data for frontend localization.
	 *
	 * Checks for cached conversions in metadata. If not cached and the feature
	 * is enabled, triggers lazy computation via the Unit_Conversion service.
	 *
	 * When the published ingredients are passed (the card render), the live
	 * conversions are re-keyed onto the published row ids so they line up with
	 * the markup's data-ingredient-id values even before a republish.
	 *
	 * @param int        $creation_id           The creation ID.
	 * @param array|null $published_ingredients Published ingredients, grouped (group => rows).
	 * @return array|null Conversion data for frontend, or null if unavailable.
	 */
	public static function get_unit_conversion_data( $creation_id, $published_ingredients = null ) {
		$converter = Unit_Conversion::get_instance();
		$cached    = Plugin_Context::is_dev_mode() ? null : $converter->get_cached_conversions( $creation_id );

		// Lazy compute on first frontend request if not cached (or dev mode)
		if ( empty( $cached ) ) {
			$result = $converter->convert_creation( $creation_id, false, Unit_Conversion::READER_REQUEST );
			if ( is_wp_error( $result ) ) {
				// Keep what an older version stored; only the rows it couldn't convert are missing.
				$result = $converter->get_cached_conversions( $creation_id, true );
			}
			if ( empty( $result ) ) {
				return null;
			}
			$cached = $result;
		}

		if ( empty( $cached['ingredients'] ) ) {
			return null;
		}

		if ( is_array( $published_ingredients ) ) {
			$cached['ingredients'] = self::rekey_conversions_to_published( $creation_id, $cached['ingredients'], $published_ingredients );
		}

		$default_system = Settings::get_setting( 'mv_create_unit_conversion_default_system', 'auto' );
		$label          = Settings::get_setting( 'mv_create_unit_conversion_label', 'Unit Conversion' );

		return [
			'enabled'        => true,
			'default_system' => $default_system,
			'source_system'  => $cached['source_system'] ?? 'us_customary',
			'label'          => $label,
			'conversions'    => $cached['ingredients'],
			// How this site converts (empty until the publisher saves a style); the widget sends it with its own requests.
			'rules'          => Unit_Conversion::config_rules(),
			// Emitted into data-cs-config so the widget can compare against its
			// own expected schema version and run a fresh fetch when the markup
			// trails it. We emit the version stored alongside the cached blob
			// (sourced from Studio's /conversions/batch response) rather than
			// Unit_Conversion::VERSION, so a schema bump on the server reaches
			// the widget without waiting for a plugin code update.
			'version'        => isset( $cached['version'] ) ? (int) $cached['version'] : Unit_Conversion::VERSION,
		];
	}

	/**
	 * Whether unit conversion or servings adjustment is on for a card.
	 *
	 * The plan must include the feature. "Turn off on every recipe" (the force-off setting) beats a card
	 * set to On. Otherwise the card's mode wins: 'on' or 'off', and '' follows the site-wide setting.
	 *
	 * @param array|object $creation Card (published data or a row).
	 * @param string       $feature  'unit_conversion' or 'servings_adjustment'.
	 * @return bool
	 */
	public static function feature_active_for_card( $creation, $feature ) {
		$gates = [
			'unit_conversion'     => GateKeeper::FEATURE_UNIT_CONVERSION,
			'servings_adjustment' => GateKeeper::FEATURE_SERVINGS_ADJUSTMENT,
		];
		if ( ! isset( $gates[ $feature ] ) || ! GateKeeper::can_access( $gates[ $feature ] ) ) {
			return false;
		}
		if ( Settings::get_setting( 'mv_create_' . $feature . '_force_off', false ) ) {
			return false;
		}
		$creation = (array) $creation;
		$mode     = $creation[ $feature . '_mode' ] ?? '';
		if ( 'on' === $mode ) {
			return true;
		}
		if ( 'off' === $mode ) {
			return false;
		}
		return (bool) Settings::get_setting( 'mv_create_enable_' . $feature, false );
	}

	/**
	 * Flatten grouped ingredients (group => rows) into one list of rows.
	 *
	 * @param array|null $ingredients Grouped ingredients.
	 * @return array
	 */
	private static function flatten_ingredient_rows( $ingredients ) {
		$rows = [];
		if ( ! is_array( $ingredients ) ) {
			return $rows;
		}
		foreach ( $ingredients as $group_rows ) {
			if ( ! is_array( $group_rows ) ) {
				continue;
			}
			foreach ( $group_rows as $row ) {
				$rows[] = (array) $row;
			}
		}
		return $rows;
	}

	/**
	 * Normalize ingredient text for comparing live and published rows.
	 *
	 * @param mixed $text Raw text.
	 * @return string
	 */
	private static function normalize_ingredient_text( $text ) {
		return trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) $text ) ) );
	}

	/**
	 * Re-key live conversions onto the published ingredient rows.
	 *
	 * Until the card is republished, live rows can have new ids, new text under
	 * an old id, or be new altogether.
	 * Each published row is matched to a live row by uid (fallback: exact
	 * normalized text, each live row used once). The conversion is emitted
	 * under the published id only when the live text equals the published
	 * text; otherwise it is omitted and the widget's fallback handles it.
	 *
	 * @param int   $creation_id  Creation ID.
	 * @param array $conversions  Live conversions keyed by live supply id.
	 * @param array $published    Published ingredients grouped (group => rows).
	 * @return array Conversions keyed by published ids.
	 */
	public static function rekey_conversions_to_published( $creation_id, $conversions, $published ) {
		$rows = [];
		foreach ( $published as $group_rows ) {
			if ( ! is_array( $group_rows ) ) {
				continue;
			}
			foreach ( $group_rows as $row ) {
				$rows[] = (array) $row;
			}
		}

		$live = [];
		foreach ( (array) Supplies::get_creation_supplies( $creation_id, 'ingredients' ) as $supply ) {
			$live[ (string) $supply->id ] = $supply;
		}

		$by_uid = [];
		foreach ( $live as $id => $supply ) {
			if ( ! empty( $supply->uid ) ) {
				$by_uid[ (string) $supply->uid ] = (string) $id;
			}
		}

		$used    = [];
		$result  = [];
		$pending = [];

		// First pass: match by uid.
		foreach ( $rows as $i => $row ) {
			$uid = ! empty( $row['uid'] ) ? (string) $row['uid'] : '';
			if ( '' !== $uid && isset( $by_uid[ $uid ] ) && ! isset( $used[ $by_uid[ $uid ] ] ) ) {
				$used[ $by_uid[ $uid ] ] = true;
				self::maybe_assign_conversion( $result, $conversions, $row, $live[ $by_uid[ $uid ] ], $by_uid[ $uid ] );
			} else {
				$pending[] = $i;
			}
		}

		// Second pass: exact normalized text among unused live rows.
		foreach ( $pending as $i ) {
			$row  = $rows[ $i ];
			$text = self::normalize_ingredient_text( $row['original_text'] ?? '' );
			foreach ( $live as $id => $supply ) {
				$id = (string) $id;
				if ( isset( $used[ $id ] ) || self::normalize_ingredient_text( $supply->original_text ) !== $text ) {
					continue;
				}
				$used[ $id ] = true;
				self::maybe_assign_conversion( $result, $conversions, $row, $supply, $id );
				break;
			}
		}

		return $result;
	}

	/**
	 * Copy a live conversion under the published row id when the texts agree.
	 *
	 * @param array  $result      Output map, by reference.
	 * @param array  $conversions Live conversions by live id.
	 * @param array  $row         Published row.
	 * @param object $supply      Live supply row.
	 * @param string $live_id     Live row id.
	 */
	private static function maybe_assign_conversion( &$result, $conversions, $row, $supply, $live_id ) {
		if ( empty( $row['id'] ) || ! isset( $conversions[ $live_id ] ) ) {
			return;
		}
		if ( self::normalize_ingredient_text( $supply->original_text ) !== self::normalize_ingredient_text( $row['original_text'] ?? '' ) ) {
			return;
		}
		$result[ (string) $row['id'] ] = $conversions[ $live_id ];
	}

	/**
	 * Returns true if a list item should render as a section divider.
	 *
	 * Either explicitly content_type='divider', or a legacy text item with
	 * no thumbnail, url, or button text — the pre-2.0 shape that publishers
	 * used as section headings inside numbered lists.
	 *
	 * @param array $item List item data.
	 * @return bool
	 */
	public static function is_list_item_divider( $item ) {
		$type = $item['content_type'] ?? '';
		if ( 'divider' === $type ) {
			return true;
		}
		if ( 'text' !== $type ) {
			return false;
		}
		$has_media  = ! empty( $item['thumbnail_id'] );
		$has_url    = ! empty( $item['url'] );
		$has_button = ! empty( $item['link_text'] ) || ! empty( $item['btn_text'] );
		return ! $has_media && ! $has_url && ! $has_button;
	}

	/**
	 * Resolve the button text for a list item.
	 *
	 * Priority: item link_text > content/type defaults > first custom button option > hardcoded fallback.
	 *
	 * @param array $item List item data with optional link_text, content_type, secondary_type keys.
	 * @return string
	 */
	public static function resolve_list_item_button_text( $item ) {
		if ( ! empty( $item['link_text'] ) ) {
			return $item['link_text'];
		}

		if ( 'product' === ( $item['content_type'] ?? '' ) ) {
			return __( 'View Product', 'mediavine-create' );
		}

		if ( 'recipe' === ( $item['secondary_type'] ?? '' ) ) {
			return __( 'Get the Recipe', 'mediavine-create' );
		}

		if ( 'diy' === ( $item['secondary_type'] ?? '' ) ) {
			return __( 'Read the Guide', 'mediavine-create' );
		}

		$custom_buttons = \Mediavine\Settings::get_setting( self::$settings_group . '_custom_buttons', 'Continue Reading\nRead More\nGet Recipe' );
		$buttons        = preg_split( '/\\\\n|\n/', $custom_buttons );

		$first = trim( $buttons[0] ?? '' );

		return '' !== $first ? $first : __( 'Continue Reading', 'mediavine-create' );
	}

	public static function create_list_item_extra( $item ) {
		ob_start();
		?>
		<div class="mv-list-meta">
			<?php
			if ( isset($item['data']) ) {
				foreach ( $item['data'] as $value ) {
			?>
					<span class="mv-list-meta-item">
						<strong><?php echo esc_html($value[0]); ?></strong> <?php echo wp_kses_post($value[1]); ?>
					</span>
			<?php
				}
			}
			?>
		</div>
	<?php
		$item['extra'] = ob_get_clean();

		// Prevent empty-ish content
		$item['extra'] = preg_replace('/^\s*$/', '', $item['extra']);

		return $item;
	}

	/**
	 * Whether a supply's link opens in a new tab: the author's choice (`new_tab` 1 or 0), else automatic
	 * (links to other sites do, the site's own links don't).
	 *
	 * @param array $supply Supply data with link and optional new_tab.
	 * @return bool
	 */
	public static function supply_link_opens_new_tab( $supply ) {
		$choice = Supplies::normalize_new_tab( isset( $supply['new_tab'] ) ? $supply['new_tab'] : null );
		if ( null !== $choice ) {
			return 1 === $choice;
		}
		// automatic: links to other sites open in a new tab, the site's own links don't
		return strpos( (string) $supply['link'], get_site_url() ) !== 0;
	}

	/**
	 * Renders the anchor markup for a linked supply (ingredient, material, or tool).
	 *
	 * Supplies use a square-bracket convention to mark the linked portion of the
	 * text: in `2 cups [all-purpose flour], sifted`, only "all-purpose flour"
	 * becomes the link text, and the text before/after the brackets renders
	 * around the anchor. When original_text contains no brackets, the entire
	 * text becomes the link text.
	 *
	 * Callers are expected to have already checked that original_text and link
	 * are non-empty.
	 *
	 * @param array $supply Supply data with original_text, link, and optional nofollow / sponsored / new_tab keys.
	 * @return void
	 */
	public static function render_supply_link( $supply ) {
		preg_match( '/([^[]*?)\[(.*)\](.*)/', $supply['original_text'], $matches );
		if ( empty( $matches ) ) {
			$before    = '';
			$after     = '';
			$link_text = $supply['original_text'];
		} else {
			$before    = $matches[1];
			$link_text = $matches[2];
			$after     = $matches[3];
		}

		echo wp_kses_post( $before );
		echo '<a href="' . esc_url( $supply['link'] ) . '"';
		$rel = [];
		if ( ! empty( $supply['nofollow'] ) ) {
			$rel[] = 'nofollow';
		}
		if ( ! empty( $supply['sponsored'] ) ) {
			$rel[] = 'sponsored';
		}
		if ( $rel ) {
			echo ' rel="' . esc_attr( implode( ' ', $rel ) ) . '"';
		}
		if ( self::supply_link_opens_new_tab( $supply ) ) {
			echo ' target="_blank"';
		}
		echo '>';
		echo wp_kses_post( $link_text );
		echo '</a>';
		echo wp_kses_post( $after );
	}

	/**
	 * Builds the link/target rendering context for a linkable list item.
	 *
	 * @param array $item                     List item data.
	 * @param mixed $open_external_in_new_tab Value of the mv_create_external_link_tab setting.
	 * @param mixed $open_internal_in_new_tab Value of the mv_create_internal_link_tab setting.
	 * @return array {
	 *     @type string $target_blank         Empty string or 'target="_blank"'.
	 *     @type string $target_blank_boolean 'false' or 'true'.
	 *     @type string $item_classes         CSS classes for the list item wrapper.
	 *     @type string $product_data_attr    Empty string or a data-mv-product-id attribute.
	 * }
	 */
	public static function get_list_item_link_context( $item, $open_external_in_new_tab, $open_internal_in_new_tab ) {
		$target_blank         = '';
		$target_blank_boolean = 'false';
		// Products and external links open in new tab by default
		if ( $open_external_in_new_tab && isset( $item['content_type'] ) && ( 'external' === $item['content_type'] || 'product' === $item['content_type'] ) ) {
			$target_blank         = 'target="_blank"';
			$target_blank_boolean = 'true';
		}
		if ( $open_internal_in_new_tab && isset( $item['content_type'] ) && ( 'external' !== $item['content_type'] && 'product' !== $item['content_type'] ) ) {
			$target_blank         = 'target="_blank"';
			$target_blank_boolean = 'true';
		}

		// Add product-specific CSS class
		$item_classes = 'mv-art-link mv-list-single mv-list-single-' . esc_attr( $item['relation_id'] );
		if ( 'product' === $item['content_type'] ) {
			$item_classes .= ' mv-list-product';
		}

		// Add product ID for tracking/analytics
		$product_data_attr = '';
		if ( 'product' === $item['content_type'] && ! empty( $item['relation_id'] ) ) {
			$product_data_attr = 'data-mv-product-id="' . esc_attr( $item['relation_id'] ) . '"';
		}

		return [
			'target_blank'         => $target_blank,
			'target_blank_boolean' => $target_blank_boolean,
			'item_classes'         => $item_classes,
			'product_data_attr'    => $product_data_attr,
		];
	}

	/**
	 * Class suffix marking an image container that has no image to hold.
	 *
	 * Layouts that overlay the item title on the image (hero) position the text
	 * absolutely inside the container. With no image the container collapses to
	 * zero height and the overlaid text lands on top of whatever precedes it, so
	 * the empty case gets its own class to opt out of the overlay.
	 *
	 * @param string $img_html Image markup that will be rendered in the container.
	 * @return string Leading-space-prefixed class name, or an empty string.
	 */
	public static function empty_img_container_class( $img_html ) {
		return '' === trim( (string) $img_html ) ? ' mv-list-img-container-empty' : '';
	}

	/**
	 * Renders the section-divider list item markup shared by every list layout.
	 *
	 * Emits the same bytes as the inline template block it replaced: each markup
	 * line is prefixed with $indent, and a trailing $indent reproduces the
	 * indentation the template emitted before its next PHP open tag, keeping
	 * rendered output byte-identical.
	 *
	 * @param array  $item         List item data.
	 * @param array  $allowed_html Allowed HTML tags for the description, per create_wp_kses.
	 * @param string $indent       Leading whitespace matching the calling template's markup depth.
	 * @return void
	 */
	public static function render_list_divider( $item, $allowed_html, $indent = "\t\t\t" ) {
		echo esc_html( $indent ) . '<div id="create-list-item-' . esc_attr( $item['id'] ) . '" class="mv-list-text" data-mv-create-list-content-type="divider">' . "\n";
		echo esc_html( $indent ) . "\t" . '<h2 class="mv-list-single-title">' . esc_html( $item['title'] ) . '</h2>' . "\n";
		echo esc_html( $indent ) . "\t" . '<div class="mv-list-single-description">' . wp_kses( wpautop( $item['description'] ?? '' ), $allowed_html ) . '</div>' . "\n";
		echo esc_html( $indent ) . '</div>' . "\n";
		echo esc_html( $indent );
	}

	/**
	 * Converts the rounded corner setting to a CSS variable
	 *
	 * @return void
	 */
	public function lists_rounded_corners() {
	   $radius_enabled = \Mediavine\Settings::get_setting('mv_create_lists_rounded_corners');
	?>
		<style>
			:root {
				--mv-create-radius: <?php echo esc_attr($radius_enabled); ?>;
				--cre-step-name-sep: "<?php echo Creations_Views_Step_Display::step_name_separator(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- stripped of quotes, backslashes and angle brackets. ?>";
			}
		</style>
	<?php
	}

	// [mv_create] shortcode
	public function mv_create_shortcode( $atts, $content = null ) {
		// Return if no key
		if ( empty($atts['key']) || 'undefined' === $atts['key'] ) {
			return;
		}

		// Base for themes is create
		$atts['base'] = 'create';

		// Use recipe if no type
		if ( empty($atts['type']) ) {
			$atts['type'] = 'recipe';
		}

		// Get version
		$atts['version'] = apply_filters('mv_create_style_version', $this->card_style_version, $atts);

		// Add allowed html for description
		$atts['allowed_html'] = [
			'a'      => [
				'href'   => [],
				'title'  => [],
				'target' => [],
				'rel'    => [],
			],
			'em'     => [],
			'strong' => [],
			'p'      => [],
			'br'     => [],
			'ul'     => [],
			'ol'     => [],
			'li'     => [],
		];

		// Get card style
		$default_card_style = 'square';
		$card_style         = \Mediavine\Settings::get_setting(self::$settings_group . '_card_style');

		if ( ! empty($card_style) ) {
			$default_card_style = $card_style;
		}

		if ( empty($atts['style']) ) {
			$atts['style'] = $default_card_style;
		}

		// Theme preview override (admin only)
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only, capability-gated theme preview; value validated against an allowlist below.
		if ( ! empty( $_GET['create_theme'] ) && current_user_can( 'manage_options' ) ) {
			$preview_theme = sanitize_text_field( wp_unslash( $_GET['create_theme'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only, capability-gated theme preview; value validated against an allowlist below.
			if ( Creations_Views_Themes::is_valid( $preview_theme ) ) {
				$atts['style'] = $preview_theme;
			}
		}

		// Apply theme fallback for gated themes if the effective tier can't access them.
		// Allow admins to preview gated themes via ?create_theme= without fallback.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only, capability-gated theme-preview presence check; not a state change.
		$is_theme_preview = ! empty( $_GET['create_theme'] ) && current_user_can( 'manage_options' );
		if ( ! $is_theme_preview ) {
			$atts['style'] = GateKeeper::get_accessible_theme( $atts['style'] );
		}

		// Print view
		$print = false;
		if ( isset($atts['print']) ) {
			$print = true;
		}
		$atts['print'] = $print;

		// Build layout with card style hooks
		$card_type = 'card';
		if ( 'list' === $atts['type'] ) {
			$card_type = 'list';
		}

		$resolved_style = Creations_Views_Hooks::resolve_style_hooks( $atts['style'], $card_type );
		if ( 'list' === $card_type && $resolved_style !== $atts['style'] ) {
			$atts['style'] = $resolved_style;
		}
		Creations_Views_Hooks::register_style_hooks( $resolved_style, $card_type );

		// Hooks for template overrides cannot be removed unless they are run AFTER we have hooked them
		do_action('mv_create_modify_card_style_hooks', $atts['style'], $atts['type']);

		// Prep creation
		$atts['creation'] = self::prep_creation_view($atts);

		// Adjust video first, then products (products may position relative to video)
		if ( 'list' !== $atts['type'] && ! empty( $atts['creation'] ) ) {
			Creations_Views_Hooks::adjust_video_priority( $atts );
			Creations_Views_Hooks::adjust_products_priority( $atts );
		}

		// Don't display a card if there's no creation data
		if ( empty($atts['creation']) ) {
			Creations_Views_Hooks::unregister_style_hooks( $resolved_style, $card_type );
			return;
		}

		// Don't display a list if there are no list items
		if ( 'list' === $atts['creation']['type'] && empty($atts['creation']['list_items']) ) {
			Creations_Views_Hooks::unregister_style_hooks( $resolved_style, $card_type );
			return;
		}

		$atts['allow_reviews'] = \Mediavine\Settings::get_setting(self::$settings_group . '_allow_reviews');

		$attrs_to_be_normalized = [ 'author', 'notes', 'description', 'instructions' ];

		foreach ( $attrs_to_be_normalized as $attr ) {
			if ( ! empty($atts['creation'][ $attr ]) ) {
				$atts['creation'][ $attr ] = static::normalize_block_tags($atts['creation'][ $attr ]);
				$atts['creation'][ $attr ] = str_replace('&quot;', '"', $atts['creation'][ $attr ]);
			}
		}

		$atts['creation']['secondary_term_label'] = __('Type', 'mediavine-create');
		if ( 'recipe' === $atts['creation']['type'] ) {
			$atts['creation']['secondary_term_label'] = __('Cuisine', 'mediavine-create');
		}
		if ( 'diy' === $atts['creation']['type'] ) {
			$atts['creation']['secondary_term_label'] = __('Project Type', 'mediavine-create');
		}

		$atts['enable_nutrition']                = \Mediavine\Settings::get_setting(self::$settings_group . '_enable_nutrition');
		$atts['use_realistic_nutrition_display'] = \Mediavine\Settings::get_setting(self::$settings_group . '_use_realistic_nutrition_display');
		$atts['ad_density']                      = \Mediavine\Settings::get_setting(self::$settings_group . '_ad_density');

		// Add old keys to array if custom template
		$has_custom_v1_template = apply_filters('mv_create_style_version', false);
		if ( 'v1' === $has_custom_v1_template ) {
			$atts['disable_nutrition'] = ! $atts['enable_nutrition'];
			$atts['disable_reviews']   = ! $atts['allow_reviews'];
		}

		// Widen the kses allowlist only while this card renders. It must be removed with the
		// same priority, and in a finally block, or it stays active for the rest of the
		// request and lets later wp_kses_post() calls (e.g. page builder saves) keep <script>.
		// Nested renders leave the outer render's filter in place.
		$owns_kses_filter = false === has_filter( 'wp_kses_allowed_html', [ $this, 'create_wp_kses' ] );
		if ( $owns_kses_filter ) {
			add_filter( 'wp_kses_allowed_html', [ $this, 'create_wp_kses' ], self::CARD_KSES_PRIORITY, 2 );
		}

		try {
			/**
			 * Fires immediately before Create card template has been built
			 *
			 * @param array $atts All card attributes used to generate card
			 */
			do_action('mv_create_card_before_render', $atts);

			$creation_view = self::$views->get_view('shortcode-mv-create.php', $atts);

			/**
			 * Fires immediately after Create card template has been built
			 *
			 * @param array $atts All card attributes used to generate card
			 * @param array $creation_view Rendered HTML of Create card
			 */
			do_action('mv_create_card_after_render', $atts, $creation_view);
		} finally {
			// Clear style hooks so overlapping actions cannot create duplicate content on the next card.
			Creations_Views_Hooks::unregister_style_hooks( $resolved_style, $card_type );

			if ( $owns_kses_filter ) {
				remove_filter( 'wp_kses_allowed_html', [ $this, 'create_wp_kses' ], self::CARD_KSES_PRIORITY );
			}
		}

		if ( ! empty($creation_view) ) {
			self::$has_card = true;
			// Theme CSS is always PHP-enqueued (card-base + card-{style}). The Vite client no longer
			// imports card-all.scss, so this must run in dev mode as well.
			wp_enqueue_style('mv-create-card_' . $atts['style']);
			wp_enqueue_script(Plugin::PLUGIN_DOMAIN . '/client.js');
			self::enqueue_studio_script();

			// Converts heading tags down if setting requires
			$creation_view = self::adjust_headings_level($creation_view, $atts['creation']);

			/**
			 * Filters the rendered Create card content
			 *
			 * @param array $atts List of attributes used to render card
			 */
			$creation_view = apply_filters('mv_create_card_render', $creation_view, $atts);

			return $creation_view;
		}

		return false;
	}

	public static function prep_creation_times( $creation, array $additionals = [] ) {
		$prepared_times = [];
		$times_to_parse = [
			'prep_time',
			'active_time',
			'additional_time',
			'perform_time',
			'total_time',
		];
		$times_to_parse = apply_filters('mv_times_to_parse', $times_to_parse);

		$creation_times         = [];
		$creation_times_keys    = [];
		$creation_times_objects = Arr::only($creation, $times_to_parse);
		$creation_times_objects = array_filter($creation_times_objects);
		foreach ( $creation_times_objects as $key => $time ) {
			$creation_times[ $key ] = (array) $time;
			$creation_times_keys[]  = $key;
		}
		if ( empty($creation_times) ) {
			return $prepared_times;
		}

		if ( empty($creation['time_display']) ) {
			$creation['time_display'] = 'prep_time,active_time,additional_time';
		}

		$time_display_order = trim($creation['time_display'], ',');
		$time_display_order = explode(',', $time_display_order);
		$time_display_order = array_intersect($time_display_order, $creation_times_keys);
		$localized_labels   = [
			'Prep Time'       => __('Prep Time', 'mediavine-create'),
			'Cook Time'       => __('Cook Time', 'mediavine-create'),
			'Additional Time' => __('Additional Time', 'mediavine-create'),
		];

		foreach ( $time_display_order as $time_display ) {
			$label = '';
			if ( ! empty($creation[ $time_display . '_label' ]) ) {
				$label = $creation[ $time_display . '_label' ];
			}

			if ( array_key_exists($label, $localized_labels) ) {
				$label = $localized_labels[ $label ];
			}

			$prepared_time = static::prep_creation_time($creation_times[ $time_display ], $time_display, $label);
			if ( ! empty($prepared_time) ) {
				$prepared_times[] = $prepared_time;
			}
		}

		if ( count($prepared_times) && ! empty($creation['total_time']) ) {
			$prepared_times[] = static::prep_creation_time($creation['total_time'], 'total_time', __('Total Time', 'mediavine-create'));
		}

		// We will set additionals if DIY type and nothing previously added
		if ( 'diy' === $creation['type'] && empty($additionals) ) {
			$diy_additionals = [
				'difficulty'     => [
					'value' => $creation['difficulty'],
					'label' => __('Difficulty', 'mediavine-create'),
				],
				'estimated_cost' => [
					'value' => $creation['estimated_cost'],
					'label' => __('Estimated Cost', 'mediavine-create'),
				],
			];
			$additionals     = apply_filters('mv_create_diy_additionals', $diy_additionals, $creation);
		}

		if ( ! empty($additionals) ) {
			foreach ( $additionals as $meta => $data ) {
				if ( is_array($data) && ! empty($data['value']) && ! empty($data['label']) ) {
					$prepared_times[] = [
						'time'  => $data['value'],
						'label' => $data['label'],
						'class' => $meta,
					];
				}
			}
		}

		return $prepared_times;
	}

	/**
	 * Preps the creation time for output with localized time ranges.
	 *
	 * @param array|object $time_array Array out times to adjust
	 * @param string       $time_display The type of time passed through to determine the class
	 * @param string       $label The label to be passed through
	 * @return array List containing time's output, label and class
	 */
	public static function prep_creation_time( $time_array, $time_display = '', $label = '' ) {
		$time = [];

		// Force to array if object
		if ( is_object($time_array) ) {
			$time_array = (array) $time_array;
		}

		// Return early if not array
		if ( ! is_array($time_array) ) {
			return $time;
		}

		$prepared_time = [];

		// Prep time formats for translation
		$time_text = [
			'years'   => [
				'single' => __('year', 'mediavine-create'),
				'plural' => __('years', 'mediavine-create'),
			],
			'months'  => [
				'single' => __('month', 'mediavine-create'),
				'plural' => __('months', 'mediavine-create'),
			],
			'days'    => [
				'single' => __('day', 'mediavine-create'),
				'plural' => __('days', 'mediavine-create'),
			],
			'hours'   => [
				'single' => __('hour', 'mediavine-create'),
				'plural' => __('hours', 'mediavine-create'),
			],
			'minutes' => [
				'single' => __('minute', 'mediavine-create'),
				'plural' => __('minutes', 'mediavine-create'),
			],
			'seconds' => [
				'single' => __('second', 'mediavine-create'),
				'plural' => __('seconds', 'mediavine-create'),
			],
		];

		// Create output
		$time_array['output'] = null;
		foreach ( $time_text as $time => $format ) {
			if ( ! empty($time_array[ $time ]) ) {
				$text = $format['single'];
				if ( 1 !== $time_array[ $time ] ) {
					$text = $format['plural'];
				}
				$time_array['output'] .= '<span class="mv-time-part mv-time-' . $time . '">' . $time_array[ $time ] . ' ' . esc_html($text) . '</span> ';
			}
		}
		$prepared_time['time'] = apply_filters('mv_create_time_output', $time_array['output'], $time_array);

		$prepared_time['label'] = $label;
		$prepared_time_class    = explode('_time', $time_display);
		$prepared_time['class'] = $prepared_time_class[0];

		return $prepared_time;
	}

	// [mv_recipe] shortcode
	public function mv_recipe_shortcode( $atts, $content = null ) {
		$creation = self::$models_v2->mv_creations->find_one(
			[
				'where' => [
					'original_object_id' => $atts['post_id'],
				],
			]
		);
		if ( empty($creation->id) ) {
			return false;
		}
		$atts['key']  = $creation->id;
		$atts['type'] = 'recipe';

		return $this->mv_create_shortcode($atts);
	}

	/**
	 * Checks for existence of a custom field for a given Creation and returns its value or a default value.
	 *
	 * @param array  $creation Specifically `$args['creation']` as used in card styles
	 * @param string $slug The slug of the desired custom field
	 * @param string $default The value to return if no custom field data is found
	 * @param bool   $default_check If the value is `default` then use the default value
	 * @return string|mixed
	 */
	public static function get_custom_field( $creation, $slug, $default = '', $default_check = false ) {
		$value = $default;

		// Force array if json string
		if ( ! empty($creation['custom_fields']) && is_string($creation['custom_fields']) ) {
			$creation['custom_fields'] = json_decode($creation['custom_fields'], true);
		}

		if ( ! empty($creation['custom_fields'][ $slug ]) ) {
			$value = $creation['custom_fields'][ $slug ];
		}

		// Use default value if 'default' is the current value
		if ( $default_check && 'default' === $value ) {
			$value = $default;
		}

		return $value;
	}

	/**
	 * Given a string that might contain block tags leftover from EZR, transform into valid HTML
	 *
	 * Supported:
	 *   - [br] --> line break
	 *   - [url:<id>]...[/url] --> <a> tag with href of permalink of post with ID <id>
	 *   - [url...href...]...[/url] --> <a> tag with href
	 *   - [b]...[/b] --> <strong> tag
	 *   - [i]...[/i] --> <em> tag
	 *   - [u]...[/u] --> <u> tag
	 */
	public static function normalize_block_tags( $string ) {
		// Replace line breaks
		$string = str_replace('[br]', '<br/>', $string);

		// Replace strong and em tags
		$string = preg_replace('/\[b](.*?)\[\/b]/', '<strong>$1</strong>', $string);
		$string = preg_replace('/\[i](.*?)\[\/i]/', '<em>$1</em>', $string);
		$string = preg_replace('/\[u](.*?)\[\/u]/', '<u>$1</u>', $string);

		// Replace links with href
		$string = preg_replace('/\[url([^]]+href[^]]+)](.*?)\[\/url]/', '<a $1>$2</a>', $string);

		// Replace links with ids
		$string = preg_replace_callback(
			'/\[url:(\d+)](.*)\[\/url]/',
			function ( $matches ) {
				$permalink = get_the_permalink($matches[1]);

				return '<a href="' . $permalink . '">' . $matches[2] . '</a>';
			},
			$string
		);

		return $string;
	}

	/**
	 * Whether adjust_headings_level() will shift every heading down a level.
	 *
	 * @param array|object $creation Current creation data.
	 *
	 * @return bool
	 */
	public static function headings_are_shifted( $creation ) {
		$creation = (array) $creation;

		return 'h2' === \Mediavine\Settings::get_setting( self::$settings_group . '_primary_headings', 'h2' )
			&& empty( $creation['title_hide'] );
	}

	/**
	 * Retags the headings inside an author field (instructions, notes) by rank.
	 *
	 * The highest heading level present is a "section", every other level is a
	 * "subsection". The final tags sit one (section) and two (subsection) levels
	 * below the card's "Instructions" title: h4/h5 with the H2 setting, h3/h4 with
	 * H1. Because adjust_headings_level() later shifts the whole card view, the
	 * tags emitted here are pre-compensated for that shift so the result is exact.
	 *
	 * @param string       $html     Author HTML.
	 * @param array|object $creation Current creation data.
	 *
	 * @return string
	 */
	public static function rank_headings( $html, $creation ) {
		$html = (string) $html;
		if ( ! preg_match_all( '#<h([1-6])(?=[\s>/])#i', $html, $found ) ) {
			return $html;
		}

		$top = min( array_map( 'intval', $found[1] ) );
		// Pre-shift tags. The global shift maps h3 to h4 and leaves h4/h5 alone.
		$shifted = self::headings_are_shifted( $creation );
		$section = 3;
		$sub     = $shifted ? 5 : 4;

		$tag_for = function ( $level ) use ( $top, $section, $sub ) {
			return $level === $top ? $section : $sub;
		};

		// Opening tags: retag, keep attributes, and add a rank class for the card themes.
		$html = preg_replace_callback(
			'#<h([1-6])(?=[\s>/])([^>]*)>#i',
			function ( $m ) use ( $top, $tag_for ) {
				$level = (int) $m[1];
				$class = $level === $top ? 'mv-create-heading-section' : 'mv-create-heading-subsection';
				$attrs = $m[2];
				if ( preg_match( '/\sclass\s*=\s*(["\'])(.*?)\1/is', $attrs ) ) {
					$attrs = preg_replace( '/(\sclass\s*=\s*)(["\'])(.*?)\2/is', '$1$2$3 ' . $class . '$2', $attrs, 1 );
				} else {
					$attrs .= ' class="' . $class . '"';
				}
				return '<h' . $tag_for( $level ) . $attrs . '>';
			},
			$html
		);

		return preg_replace_callback(
			'#</h([1-6])>#i',
			function ( $m ) use ( $tag_for ) {
				return '</h' . $tag_for( (int) $m[1] ) . '>';
			},
			$html
		);
	}

	/**
	 * Reduces headings from h1s to h2s and down if setting is set
	 *
	 * @param string $creation_view Current output of creation card
	 * @param array  $creation Current creation data
	 *
	 * @return string Output of creation card
	 */
	public static function adjust_headings_level( $creation_view, $creation ) {
		// Only adjust if setting to adjust set to true and title not hidden
		if ( self::headings_are_shifted( $creation ) ) {
			$headings = [
				'<h3'  => '<h4',
				'</h3' => '</h4',
				'<h2'  => '<h3',
				'</h2' => '</h3',
				'<h1'  => '<h2',
				'</h1' => '</h2',
			];

			foreach ( $headings as $old => $new ) {
				$creation_view = str_replace($old, $new, $creation_view);
			}
		}

		return $creation_view;
	}

	/**
	 * Print Pass gate for pages that print on their own (one layout, or the
	 * classic page). On print.grow.me those pages don't print themselves: Grow
	 * prints when the reader signs up, and again on every later load. This
	 * lets Grow's print through once per page per tab, once every page is
	 * ready, so a reload doesn't print again. A reader's own click on a
	 * print button always prints.
	 *
	 * Also run by client/src/Print/__tests__/printPassGate.test.js.
	 *
	 * @return string JavaScript, no script tag.
	 */
	private static function print_pass_gate_js() {
		return <<<'PRINTPASSGATE'
(function(){
	if ( 'print.grow.me' !== location.hostname || window.print.native ) return;
	var native = window.print, key = 'cre-printed:' + location.pathname;
	window.print = function () {
		var e = window.event, tries = 0;
		if ( e && 'click' === e.type ) return native.call( window );
		try {
			if ( sessionStorage.getItem( key ) ) return;
			sessionStorage.setItem( key, '1' );
		} catch ( err ) {}
		// Wait until every page is split (`data-print-ready`, after the photo is
		// in: at most 4 seconds, or 8 with step photos), not just drawn. If that never comes, print
		// anyway once a page is there: the app splits the pages as the print
		// starts. With no page at all after 20 seconds, print what there is.
		( function go() {
			var root = document.getElementById( 'print-root' );
			var ready = document.documentElement.hasAttribute( 'data-print-ready' );
			tries++;
			if ( root && ! ready && ( tries < 60 || ( ! root.querySelector( '.sheet' ) && tries < 135 ) ) ) return setTimeout( go, 150 );
			native.call( window );
		} )();
	};
	window.print.native = native;
})();
PRINTPASSGATE;
	}

	/**
	 * Inline script to disable mediavine pagespeed on print views
	 *
	 * Will only display if `mv-script-wrapper` has been added to page
	 *
	 * @return void
	 */
	public function print_inline_script() {
		 wp_add_inline_script(
			Plugin::PLUGIN_DOMAIN . '/client.js',
			( $this->classic_picker ? '' : self::print_pass_gate_js() ) . '
			window.$mediavine = window.$mediavine || {}
			window.$mediavine.web = window.$mediavine.web || {}
			window.$mediavine.web.disable_pagespeed = true

			;(function(){
				// On Print Pass, Grow prints once the reader signs up.
				if ( "print.grow.me" === location.hostname ) return
				var mvCreatePrint = function(){ window.setTimeout(function(){ window.print() }, 1500) }
				// `load` has already fired when an optimization plugin delays this script.
				if ( "complete" === document.readyState ) {
					mvCreatePrint()
				} else {
					window.addEventListener("load", mvCreatePrint, { once: true })
				}
			})()
		'
		);

		add_filter('mv_trellis_nonasync_js_handles', [ $this, 'disable_client_async' ]);
	}

	/**
	 * make sure trellis adds the inline script for printing cards
	 *
	 * @param array $disallowed_handles array of script handles to exclude from async/defering
	 *
	 * @return array
	 */
	public function disable_client_async( $disallowed_handles ) {
		$disallowed_handles[] = Plugin::PLUGIN_DOMAIN . '/client.js';

		return $disallowed_handles;
	}

	/**
	 * Force every `<meta name="robots">` tag in a chunk of markup to `noindex, nofollow`.
	 *
	 * The print route must never be indexed, but SEO plugins (Yoast, Rank Math, ...)
	 * emit their own site-wide `index, follow` robots tag on every `wp_head()` call.
	 * Core's `wp_robots` filter only covers tags routed through `wp_robots()`; Yoast
	 * additionally prints one from its own head presenter, so the output has to be
	 * corrected after the fact.
	 *
	 * Rewriting rather than deleting is deliberate: `WP_HTML_Tag_Processor` can edit
	 * attributes but not remove nodes, and a duplicated `noindex` is harmless where a
	 * surviving `index` is not.
	 *
	 * @param string $head_html Buffered `wp_head()` output.
	 * @return string
	 */
	public static function neutralize_robots_meta( $head_html ) {
		$head_html = (string) $head_html;
		if ( '' === $head_html ) {
			return $head_html;
		}

		$processor = new \WP_HTML_Tag_Processor( $head_html );
		// Match on get_tag() rather than next_tag( 'meta' ): before WP 6.6 the tag
		// query is case-sensitive and skips uppercase `<META>` tags.
		while ( $processor->next_tag() ) {
			if ( 'META' !== $processor->get_tag() ) {
				continue;
			}
			$name = $processor->get_attribute( 'name' );
			if ( ! is_string( $name ) || 'robots' !== strtolower( trim( $name ) ) ) {
				continue;
			}
			$processor->set_attribute( 'content', 'noindex, nofollow' );
		}

		return $processor->get_updated_html();
	}

	public function print_view( \WP_REST_Request $request ) {
		header('Content-Type: text/html; charset=' . get_option('blog_charset'));
		// Replaces the REST server's plain `noindex`; belt and braces alongside the
		// robots meta emitted at the end of <head>.
		header('X-Robots-Tag: noindex, nofollow');

		$response = $this->print_response( $request );
		if ( 404 === $response['status'] ) {
			header('HTTP/1.0 404 Not Found');
		} elseif ( $response['private'] ) {
			// This callback exits before the REST server adds its own no-cache headers.
			nocache_headers();
		}

		echo $response['body']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built and escaped by print_response().
		exit();
	}

	/**
	 * The print route's status and HTML, without sending anything.
	 *
	 * @param \WP_REST_Request $request Print request.
	 * `private` responses must not be stored: a signed-in viewer can be shown a
	 * draft, and a visitor who entered a post password its locked card.
	 *
	 * @return array{status:int,body:string,private:bool}
	 */
	public function print_response( \WP_REST_Request $request ) {
		$api_services = new \Mediavine\Create\API_Services();
		$params       = $api_services->process_inbound($request);

		// CVE-2026-16992: find_public() has to run above the render path, which
		// reaches Publish::maybe_republish(). Without it, one anonymous GET both
		// disclosed a draft's content and flipped the draft to published.
		$creation = self::find_public( $params['id'] );
		if ( empty($creation) ) {
			return [
				'status'  => 404,
				'body'    => esc_html__('No Card with ID found', 'mediavine-create'),
				'private' => false,
			];
		}

		$query = [];
		foreach ( self::PRINT_PARAMS as $key ) {
			$query[ $key ] = $request->get_param( $key );
		}

		return [
			'status'  => 200,
			// An editor's never-published card gets a snapshot for this response only.
			'body'    => $this->render_print_document( \Mediavine\Create\Publish::for_print( $creation ), $query ),
			'private' => is_user_logged_in() || self::is_password_only( $creation ),
		];
	}

	/**
	 * Query params the print route reads. Everything else (including the
	 * legacy `ajax`) is ignored.
	 */
	const PRINT_PARAMS = [ 'layout', 'embed', 'image', 'preview', '_wpnonce', 'fallback', 'sample' ];

	/**
	 * Reduce raw print query params to the allowlisted flags.
	 *
	 * `preview` (gating bypass for the admin live preview) needs a valid
	 * `wp_rest` nonce and the capability that guards Create's settings. Other
	 * people who may edit cards get `card_preview` instead: the same quiet
	 * preview for the card editor, but only with layouts the plan has.
	 * Values are never echoed: `layout` is only ever compared against the
	 * registry by Print_Layouts::resolve().
	 *
	 * @param array $params Raw params.
	 * `image` is true (show the recipe photo) unless the param is exactly `0`.
	 *
	 * @return array{layout?:string,embed:bool,image:bool,preview:bool,sample?:bool}
	 */
	public static function sanitize_print_params( array $params ) {
		$flag = function ( $key ) use ( $params ) {
			return isset( $params[ $key ] ) && is_scalar( $params[ $key ] ) && '1' === (string) $params[ $key ];
		};

		$clean = [
			'embed'   => $flag( 'embed' ),
			'image'   => ! ( isset( $params['image'] ) && is_scalar( $params['image'] ) && '0' === (string) $params['image'] ),
			'preview' => false,
		];

		if ( isset( $params['layout'] ) && is_string( $params['layout'] ) && '' !== $params['layout'] ) {
			$clean['layout'] = $params['layout'];
		}

		if ( $flag( 'fallback' ) ) {
			$clean['fallback'] = true;
		}

		if ( $flag( 'preview' ) ) {
			$nonce            = isset( $params['_wpnonce'] ) && is_string( $params['_wpnonce'] ) ? $params['_wpnonce'] : '';
			$verified         = '' !== $nonce && false !== wp_verify_nonce( $nonce, 'wp_rest' );
			$clean['preview'] = $verified && true === \Mediavine\Permissions::admin();
			if ( $verified && ! $clean['preview'] && \Mediavine\Permissions::is_user_authorized() ) {
				$clean['card_preview'] = true;
			}
			// The settings preview can show a layout with sample content instead of the card's.
			if ( $clean['preview'] && $flag( 'sample' ) ) {
				$clean['sample'] = true;
			}
		}

		return $clean;
	}

	/**
	 * Render the print document for a card the caller may see.
	 *
	 * The caller must have passed the card through find_public() first.
	 * Classic (today's page, the fallback for every non-recipe card and any
	 * card without a published snapshot) renders the card shortcode inside
	 * the theme's wp_head()/wp_footer(); every other layout gets a minimal
	 * document the print app renders from an embedded JSON payload.
	 *
	 * @param object $creation Card row.
	 * @param array  $params   Raw query params (see PRINT_PARAMS).
	 * @return string HTML.
	 */
	public function render_print_document( $creation, array $params ) {
		$flags   = self::sanitize_print_params( $params );
		$payload = null;

		if ( ! empty( $flags['sample'] ) && isset( $flags['layout'] ) ) {
			$creation = Print_Payload::with_sample( $creation, $flags['layout'] );
		}

		// Layouts render the published snapshot only; a card without one
		// (an editor viewing a never-published card) stays on Classic.
		$card = Print_Payload::card( $creation );
		if ( null !== $card ) {
			$resolve_input = $card;
			if ( ! empty( $creation->type ) ) {
				$resolve_input['type'] = $creation->type;
			}
			$resolve_input['image_url'] = ! empty( $card['image']['url'] ) ? $card['image']['url'] : '';

			// The published choice, like everything else readers print.
			$published                     = json_decode( $creation->published, true );
			$resolve_input['print_layout'] = isset( $published['print_layout'] ) ? $published['print_layout'] : '';

			$resolved = Print_Layouts::resolve( $flags, $resolve_input, $flags['preview'] );
			if ( Print_Layouts::CLASSIC !== $resolved['layout'] ) {
				$payload = Print_Payload::build( $creation, $resolved, $flags, $card );
			}
		}

		$context = $this->print_context( $creation );

		$html = null === $payload
			? $this->render_classic_print( $creation, $context, $flags )
			: $this->render_layout_print( $creation, $context, $payload );

		// The print app marks the links it draws itself (client/src/Print/core/pdf.js).
		return Amazon_Links::mark( $html );
	}

	/**
	 * Title, canonical and hook args shared by every print document.
	 *
	 * @param object $creation Card row.
	 * @return array{title:string,canonical:string,args:array}
	 */
	private function print_context( $creation ) {
		// The row's title can be an autosaved edit that isn't published yet.
		$published   = json_decode( $creation->published ?: '{}', true );
		$card_title  = isset( $published['title'] ) && is_string( $published['title'] ) ? $published['title'] : $creation->title;
		$print_title = apply_filters('mv_create_print_title', esc_html($card_title . ' - ' . get_bloginfo('name')));

		// An orphaned card (no canonical post, e.g. the publisher moved to another
		// card plugin) has no permalink. Emitting an empty canonical/og:url makes the
		// print URL self-canonical, which invites search engines to index it.
		$canonical = '';
		if ( ! empty($creation->canonical_post_id) ) {
			$canonical = get_permalink($creation->canonical_post_id);
		}
		if ( ! is_string($canonical) ) {
			$canonical = '';
		}

		// Use recipe if no type
		$default_type = 'recipe';
		if ( ! empty($creation->type) ) {
			$default_type = $creation->type;
		}

		$card_style = apply_filters('mv_create_print_card_style', 'square');
		$card_style = apply_filters('mv_create_' . $default_type . '_print_card_style', $card_style);

		return [
			'title'     => (string) $print_title,
			'canonical' => $canonical,
			'args'      => [
				'creation'   => $creation,
				'card_style' => $card_style,
				'type'       => $default_type,
			],
		];
	}

	/**
	 * Classic print page: only the recipe and the print hooks' output go on
	 * paper. Ads, consent bars and pop-ups that scripts add stay on screen, and
	 * so do the ad containers the big networks put inside the card. Sticky ads pad
	 * the body, which would add a blank page.
	 *
	 * Some themes turn on view transitions between pages. Opt out: the layout
	 * pages don't load the theme, so the browser would drop the transition and
	 * log an uncaught error (CRE-426). Comes after wp_head(), so it wins.
	 */
	const CLASSIC_PRINT_CSS = '@view-transition{navigation:none}.cre-print-content{display:contents}'
		. '@media print{body{padding-bottom:0!important}body>:not(.cre-print-content),'
		. '.cre-print-content :is(.mv-ad-box,.adthrive-ad,.ezoic-ad,[id^="ezoic-pub-ad"],ins.adsbygoogle,[id^="div-gpt-ad"],[id^="google_ads_iframe"])'
		. '{display:none!important}}';

	/**
	 * Whether a reader can change this card's servings or units, so its
	 * printout may need the amounts they picked.
	 *
	 * @param object $creation Card row.
	 * @return bool
	 */
	private static function can_reader_change_amounts( $creation ) {
		$published = json_decode( ! empty( $creation->published ) ? $creation->published : '{}', true );
		$card      = is_array( $published ) && $published ? $published : $creation;

		return self::feature_active_for_card( $card, 'servings_adjustment' )
			|| self::feature_active_for_card( $card, 'unit_conversion' );
	}

	/**
	 * Load the print app on Classic with its data.
	 *
	 * @param array $payload Print_Payload::classic_amounts().
	 * @return void
	 */
	private function enqueue_classic_print_app( array $payload ) {
		$picker = isset( $payload['toolbar'] ) && 'picker' === $payload['toolbar'];
		$assets = self::print_assets( Print_Layouts::CLASSIC );
		add_action(
			'wp_enqueue_scripts',
			function () use ( $assets ) {
				wp_enqueue_script( $assets['script_handle'], $assets['script_url'], [], $assets['script_ver'], true );
			}
		);
		add_action(
			'wp_footer',
			function () use ( $payload, $picker ) {
				echo self::print_script_fallback( '', $picker ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from JSON-encoded values.
				echo '<script type="application/json" id="cre-print-data">' . Print_Payload::to_json( $payload ) . '</script>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON with JSON_HEX_TAG|AMP|APOS|QUOT: cannot close the tag.
			},
			1
		);
	}

	/**
	 * Today's print page: the card shortcode inside the theme's head and footer.
	 *
	 * @param object     $creation Card row.
	 * @param array      $context  print_context().
	 * @param array      $flags    sanitize_print_params().
	 * @return string
	 */
	private function render_classic_print( $creation, array $context, array $flags ) {
		if ( empty( $flags['embed'] ) && empty( $flags['preview'] ) && self::can_reader_change_amounts( $creation ) ) {
			// The print app puts the servings and units the
			// reader picked on the card on the printout (CRE-427). It runs before
			// the window's load event, which the print dialog below waits for.
			$payload              = Print_Payload::classic_amounts( $creation );
			$this->classic_picker = isset( $payload['toolbar'] ) && 'picker' === $payload['toolbar'];
			$this->enqueue_classic_print_app( $payload );
		}

		// Embedded (admin preview) pages must not open the print dialog.
		if ( empty( $flags['embed'] ) && empty( $flags['preview'] ) ) {
			add_action('wp_enqueue_scripts', [ $this, 'print_inline_script' ]);
		}

		add_action(
			'mv_create_card_footer',
			function ( $args ) {
				if ( empty($args['creation']['canonical_post_id']) ) {
					return;
				}
				$permalink = get_the_permalink($args['creation']['canonical_post_id']);
				if ( empty($permalink) ) {
					return;
				}
				echo '<span class="mv-create-canonical-link">' . esc_url($permalink) . '</span>';
			},
			100
		);

		$print_title  = $context['title'];
		$canonical    = $context['canonical'];
		$card_style   = $context['args']['card_style'];
		$default_type = $context['args']['type'];

		// Do not async styles when in print view
		remove_filter('style_loader_tag', [ $this, 'add_async_styles' ], 10, 3);

		/**
		 * last chance to add/remove things before output
		 */
		do_action('mv_create_card_before_print_render');

		ob_start();
	?>
		<!DOCTYPE html>
		<html>

		<head>
			<title><?php echo esc_html($print_title); ?></title>
			<meta name="pinterest" content="nopin" description="Sorry, you can't pin print pages." />
			<?php if ( ! empty($canonical) ) : ?>
			<meta property="og:url" content="<?php echo esc_url($canonical); ?>" />
			<link rel="canonical" href="<?php echo esc_url($canonical); ?>">
			<?php endif; ?>
			<?php
			do_action(
				'mv_create_print_head',
				[
					'creation'   => $creation,
					'card_style' => $card_style,
					'type'       => $default_type,
				]
			);
			?>
			<?php
			// SEO plugins hook wp_head and emit their own `index, follow` robots tag,
			// which overrides ours for crawlers that take the last directive. Rewrite
			// anything wp_head produced to noindex, then emit ours last as a backstop.
			ob_start();
			wp_head();
			echo self::neutralize_robots_meta( ob_get_clean() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_head() output.
			?>
			<meta name="robots" content="noindex, nofollow">
			<style id="cre-print-recipe-only"><?php echo self::CLASSIC_PRINT_CSS . Amazon_Links::PRINT_CSS; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Constants. ?></style>

		</head>

		<body>

			<div class="cre-print-content">
			<?php
			/**
			 * mv_create_print_before hook.
			 */
			do_action(
				'mv_create_print_before',
				[
					'creation'   => $creation,
					'card_style' => $card_style,
					'type'       => $default_type,
				]
			);

			self::$views->the_view(
				'v1/print-mv-create.php',
				[
					'creation'   => $creation,
					'card_style' => $card_style,
					'type'       => $default_type,
				]
			);

			/**
			 * mv_create_print_after hook.
			 */
			do_action(
				'mv_create_print_after',
				[
					'creation'   => $creation,
					'card_style' => $card_style,
					'type'       => $default_type,
				]
			);
			?>
			</div>

			<?php wp_footer(); ?>
		</body>

		</html>

<?php
		return (string) ob_get_clean();
	}

	/**
	 * A print layout document: no theme head/footer (theme CSS breaks the
	 * paper layout), the layout's stylesheet, the JSON payload and the print
	 * app. The mv_create_print_* hooks fire as on Classic, plus the
	 * cre_create_print_* ones, which also get the layout and payload.
	 *
	 * @param object $creation Card row.
	 * @param array  $context  print_context().
	 * @param array  $payload  Print_Payload::build().
	 * @return string
	 */
	private function render_layout_print( $creation, array $context, array $payload ) {
		$layout   = $payload['layout'];
		$args     = $context['args'];
		$cre_args = array_merge(
			$args,
			[
				'layout'  => $layout,
				'payload' => $payload,
			]
		);

		/** This action is documented in render_classic_print(). */
		do_action('mv_create_card_before_print_render');

		$assets    = self::print_assets( $layout );
		$load_head = self::print_loads_head( $layout, $payload );
		$block_ads = $load_head && self::print_blocks_ads( $layout, $payload );
		$restore   = $load_head ? self::suppress_print_styles( $layout, $assets['style_handle'], $block_ads ) : null;
		wp_register_style( $assets['style_handle'], $assets['style_url'], [], $assets['style_ver'] );
		wp_register_script( $assets['script_handle'], $assets['script_url'], [], $assets['script_ver'], true );
		// This document is the whole response: print our tags even if an
		// earlier render in the same request already did.
		wp_styles()->done  = array_diff( wp_styles()->done, [ $assets['style_handle'] ] );
		wp_scripts()->done = array_diff( wp_scripts()->done, [ $assets['script_handle'] ] );

		$html_classes = [ 'cre-print', 'cre-print-' . sanitize_html_class( $layout ) ];
		if ( ! empty( $payload['embed'] ) ) {
			$html_classes[] = 'cre-print-embed';
		}
		if ( ! empty( $payload['toolbar'] ) ) {
			$html_classes[] = 'cre-pp-' . sanitize_html_class( $payload['toolbar'] );
		}

		ob_start();
		?>
<!DOCTYPE html>
<html <?php echo get_language_attributes(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Core escapes it. ?> class="<?php echo esc_attr( implode( ' ', $html_classes ) ); ?>">
<head>
<meta charset="<?php echo esc_attr( get_option( 'blog_charset' ) ); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?php echo esc_html( $context['title'] ); ?></title>
<meta name="pinterest" content="nopin" description="Sorry, you can't pin print pages." />
		<?php if ( ! empty( $context['canonical'] ) ) : ?>
<meta property="og:url" content="<?php echo esc_url( $context['canonical'] ); ?>" />
<link rel="canonical" href="<?php echo esc_url( $context['canonical'] ); ?>">
		<?php endif; ?>
		<?php
		// Hook output gets the same robots rewrite as Classic's wp_head().
		ob_start();
		do_action( 'mv_create_print_head', $args );
		/**
		 * Fires in the head of a print layout document (not Classic).
		 *
		 * @param array $args {creation, card_style, type, layout, payload}.
		 */
		do_action( 'cre_create_print_head', $cre_args );
		$hooks_html = ob_get_clean();

		// wp_head(): scripts (analytics, consent) only. Theme and plugin styles
		// are stripped; see print_head_html().
		$head_html = $load_head ? self::print_head_html( $layout, 'wp_head', $assets['style_handle'], $block_ads ) : '';

		echo self::neutralize_robots_meta( $hooks_html . $head_html ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Hook and wp_head() output.
		wp_print_styles( [ $assets['style_handle'] ] );
		?>
<style><?php echo Amazon_Links::PRINT_CSS; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Constant. ?></style>
<meta name="robots" content="noindex, nofollow">
</head>
<body>
<noscript><p class="cre-print-noscript"><a href="<?php echo esc_url( $payload['classic_url'] ); ?>"><?php echo esc_html( 'diy' === $args['type'] ? __( 'Open the printable project', 'mediavine-create' ) : __( 'Open the printable recipe', 'mediavine-create' ) ); ?></a></p></noscript>
		<?php
		ob_start();
		do_action( 'mv_create_print_before', $args );
		/**
		 * Fires before the print layout root (not Classic).
		 *
		 * @param array $args {creation, card_style, type, layout, payload}.
		 */
		do_action( 'cre_create_print_before', $cre_args );
		echo self::print_hook_html( (string) ob_get_clean() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Hook output.
		?>
<main id="print-root"></main>
<script type="application/json" id="cre-print-data"><?php echo Print_Payload::to_json( $payload ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON with JSON_HEX_TAG|AMP|APOS|QUOT: cannot close the tag. ?></script>
		<?php
		// Not in the admin preview or an embed: only readers need a page to print.
		if ( ! empty( $payload['toolbar'] ) ) {
			echo self::print_script_fallback( $payload['classic_url'], 'picker' === $payload['toolbar'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from JSON-encoded values.
		}
		wp_print_scripts( [ $assets['script_handle'] ] );
		ob_start();
		do_action( 'mv_create_print_after', $args );
		/**
		 * Fires after the print layout root (not Classic).
		 *
		 * @param array $args {creation, card_style, type, layout, payload}.
		 */
		do_action( 'cre_create_print_after', $cre_args );
		echo self::print_hook_html( (string) ob_get_clean() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Hook output.

		if ( $load_head ) {
			echo self::neutralize_robots_meta( self::print_head_html( $layout, 'wp_footer', $assets['style_handle'], $block_ads ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_footer() output.
		}
		?>
</body>
</html>
		<?php
		$html = (string) ob_get_clean();
		if ( null !== $restore ) {
			$restore();
		}

		return $html;
	}

	/**
	 * Inline script that keeps a print page from staying blank when the print
	 * app can't load. Goes before the app's script tag.
	 *
	 * - On Grow's Print Pass (a copy of the page at print.grow.me) browsers block
	 *   the app unless the site's server lets other domains load its scripts, so
	 *   load the plain build of it, which has no such rule.
	 * - If that isn't possible, or the page is still empty 8 seconds after it
	 *   loaded, go to Classic, which needs no script. On Print Pass that is
	 *   Grow's copy of Classic (`print.grow.me/<base64 address>`), so its
	 *   sign-up still comes first.
	 * - With the Print Picker on Print Pass, ignore print requests that don't come
	 *   straight from a click: once a reader has signed up, Grow opens the print dialog as soon as
	 *   each page loads, often before the app runs. The picker takes over from
	 *   here (client/src/Print/core/printPass.js). If it never appears, stop
	 *   ignoring them and print after all.
	 * - Without the picker, print_pass_gate_js() lets one print through, after sign-up.
	 *
	 * @param string $classic_url Classic print URL, or '' on Classic itself.
	 * @param bool   $picker      Whether the page has the Print Picker.
	 * @return string
	 */
	private static function print_script_fallback( $classic_url = '', $picker = false ) {
		$plain = '';
		if ( '' === Plugin_Context::dev_asset_origin( 'client' ) ) {
			$file  = 'print-plain.' . Plugin::VERSION . '.js';
			$plain = add_query_arg( 'ver', self::print_asset_version( MV_CREATE_DIR . '/client/build/' . $file ), Plugin_Context::assets_url() . 'client/build/' . $file );
		}
		$args = [];
		foreach ( [ self::PRINT_SCRIPT_HANDLE . '-js', esc_url_raw( $plain ), esc_url_raw( $classic_url ) ] as $arg ) {
			$args[] = wp_json_encode( $arg, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS );
		}

		return '<script ' . self::STUDIO_OPTIMIZER_EXEMPT_ATTRIBUTES . '>' . ( $picker ? '' : self::print_pass_gate_js() )
			. '(function(id,plain,classic,picker){'
			. 'var grow="print.grow.me"===location.hostname,held,native=window.print;'
			. 'if(grow&&picker){window.print=function(){var e=window.event;'
			. 'if(e&&"click"===e.type)return native.call(window);held=1};window.print.native=native}'
			// `.sheet` is a rendered page. Ad scripts can put other things in an empty root.
			. 'function leave(){if(!classic||document.querySelector("#print-root .sheet"))return;'
			. 'location.replace((grow?location.origin+"/"+btoa(new URL(classic).href):classic)+location.hash);classic="";return 1}'
			. 'function wait(){setTimeout(function(){if(leave()||!grow||!picker||document.getElementById("cre-pp"))return;window.print=native;held&&native.call(window)},8000)}'
			. 'document.addEventListener("error",function(e){'
			. 'if(!e.target||e.target.id!==id)return;'
			. 'if(!grow||!plain)return leave();'
			. 'var s=document.createElement("script");s.charset="utf-8";s.src=plain;s.addEventListener("error",leave);document.body.appendChild(s)},true);'
			. '"complete"===document.readyState?wait():addEventListener("load",wait)'
			. '})(' . implode( ',', $args ) . ( $picker ? ',1' : '' ) . ")</script>\n";
	}

	/**
	 * Wrap print action hook output so it still prints: the layout stylesheets
	 * hide everything else outside `#print-root` on paper (ads, consent bars).
	 *
	 * @param string $html Captured hook output.
	 * @return string
	 */
	private static function print_hook_html( $html ) {
		return '' === trim( $html ) ? '' : '<div class="cre-print-hook">' . $html . '</div>';
	}

	/**
	 * Whether a print layout document runs the theme's `wp_head()` / `wp_footer()`.
	 *
	 * Default yes (analytics and consent scripts load; styles are stripped, see
	 * suppress_print_styles()). Returning false restores the old behavior of
	 * skipping both entirely.
	 *
	 * @param string $layout  Layout slug.
	 * @param array  $payload Print_Payload::build().
	 * @return bool
	 */
	private static function print_loads_head( $layout, array $payload ) {
		// The admin preview needs no theme scripts (analytics, ads); it also
		// loads every layout in the background, so skipping them keeps it fast.
		$default = empty( $payload['preview'] );

		/**
		 * Filters whether print layout documents (not Classic) run `wp_head()`
		 * and `wp_footer()`.
		 *
		 * @param bool   $load    Default true; false for the admin settings preview.
		 * @param string $layout  Layout slug.
		 * @param array  $payload Print payload.
		 */

		return (bool) apply_filters( 'cre_create_print_load_head', $default, $layout, $payload );
	}

	/**
	 * Whether a print layout document drops known ad network scripts.
	 *
	 * Default no: ads are allowed. The print app keeps the toolbar clear of
	 * sticky ads and the layout stylesheets keep ads off paper
	 * (client/src/Print/core/ads.js, style/_base.scss).
	 *
	 * @param string $layout  Layout slug.
	 * @param array  $payload Print_Payload::build().
	 * @return bool
	 */
	private static function print_blocks_ads( $layout, array $payload ) {
		/**
		 * Filters whether print layout documents (not Classic) drop ad scripts.
		 *
		 * When true, scripts from known ad networks (Mediavine, Raptive,
		 * Ezoic, Monumetric, Journey, Google AdSense / Ad Manager, Freestar,
		 * Sortable, Playwire) are dequeued and stripped from the `wp_head()` /
		 * `wp_footer()` output. Analytics and consent scripts are kept.
		 *
		 * @param bool   $block   Default false: ads are allowed.
		 * @param string $layout  Layout slug.
		 * @param array  $payload Print payload.
		 */
		return (bool) apply_filters( 'cre_create_print_block_ads', false, $layout, $payload );
	}

	/**
	 * Hosts that serve ad network scripts. A script whose `src` is on one of
	 * these (or a subdomain), or an inline loader that names one, is an ad script.
	 */
	const PRINT_AD_HOSTS = [
		'scripts.mediavine.com',
		'adthrive.com',
		'raptive.com',
		'ezoic.net',
		'ezojs.com',
		'ezoic.com',
		'monumetric.com',
		'monu.delivery',
		'scripts.journeymv.com',
		'grow.me',
		'pagead2.googlesyndication.com',
		'securepubads.g.doubleclick.net',
		'freestar.com',
		'pub.network',
		'deployads.com',
		'sortable.com',
		'playwire.com',
		'intergient.com',
		'intergi.com',
	];

	/**
	 * Script handles (and `id="{handle}-js"` attributes) of ad network plugins.
	 */
	const PRINT_AD_HANDLE_PATTERN = '/(?:^|[-_.\/])(?:mediavine|mv-?ads|adthrive|raptive|ezoic|monumetric|journey-?mv|journey-?by-?mediavine|grow-?me|adsense|google-?publisher-?tag|freestar|sortable|playwire)(?:$|[-_.\/])/i';

	/**
	 * Whether a script (handle, `src`, or full `<script>` tag) belongs to a
	 * known ad network.
	 *
	 * @param string $handle Script handle, or ''.
	 * @param string $src    Script URL, or ''.
	 * @param string $body   Inline script text, or ''.
	 * @return bool
	 */
	public static function is_ad_script( $handle, $src = '', $body = '' ) {
		if ( '' !== $handle && 0 !== strpos( $handle, Plugin::PLUGIN_DOMAIN ) && preg_match( self::PRINT_AD_HANDLE_PATTERN, $handle ) ) {
			return true;
		}

		$host = '' !== $src ? strtolower( (string) wp_parse_url( ( 0 === strpos( $src, '//' ) ? 'https:' : '' ) . $src, PHP_URL_HOST ) ) : '';
		foreach ( self::PRINT_AD_HOSTS as $ad_host ) {
			if ( '' !== $host && ( $host === $ad_host || substr( $host, -strlen( '.' . $ad_host ) ) === '.' . $ad_host ) ) {
				return true;
			}
			if ( '' !== $body && false !== stripos( $body, '//' . $ad_host ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a `<script>…</script>` tag loads a known ad network.
	 *
	 * @param string $tag Script markup.
	 * @return bool
	 */
	private static function is_ad_script_tag( $tag ) {
		$processor = new \WP_HTML_Tag_Processor( $tag );
		if ( ! $processor->next_tag( 'script' ) ) {
			return false;
		}
		$id     = (string) $processor->get_attribute( 'id' );
		$handle = (string) preg_replace( '/-js(?:-(?:before|after|extra|translations))?$/', '', $id );
		$src    = (string) $processor->get_attribute( 'src' );
		$body   = '' === $src ? (string) preg_replace( '#^<script\b[^>]*>|</script\s*>$#i', '', $tag ) : '';

		return self::is_ad_script( $handle, $src, $body );
	}

	/**
	 * Core callbacks that inject CSS: [ hook, function ]. Removed while a print
	 * layout runs wp_head()/wp_footer(); missing ones are skipped.
	 */
	const PRINT_STYLE_CALLBACKS = [
		[ 'wp_enqueue_scripts', 'wp_enqueue_global_styles' ],
		[ 'wp_enqueue_scripts', 'wp_enqueue_global_styles_css_custom_properties' ],
		[ 'wp_enqueue_scripts', 'wp_enqueue_classic_theme_styles' ],
		[ 'wp_enqueue_scripts', 'wp_enqueue_stored_styles' ],
		[ 'wp_enqueue_scripts', 'wp_enqueue_block_style' ],
		[ 'wp_head', 'wp_enqueue_global_styles' ],
		[ 'wp_head', 'wp_print_font_faces' ],
		[ 'wp_head', 'wp_print_font_faces_from_style_variations' ],
		[ 'wp_head', 'print_emoji_styles' ],
		[ 'wp_head', 'wp_custom_css_cb' ],
		[ 'wp_head', '_wp_render_title_tag' ],
		[ 'wp_footer', 'wp_enqueue_global_styles' ],
		[ 'wp_footer', 'wp_enqueue_stored_styles' ],
		[ 'wp_footer', 'wp_enqueue_block_template_skip_link' ],
	];

	/**
	 * Keep theme and plugin CSS out of a print layout document that runs
	 * wp_head()/wp_footer(): dequeues every style except the layout's own (and
	 * any `cre_create_print_keep_style` keeps) when styles print, and unhooks
	 * core's CSS injectors. print_head_html() strips whatever still gets through.
	 *
	 * @param string $layout       Layout slug.
	 * @param string $style_handle The layout stylesheet's handle.
	 * @param bool   $block_ads    Also dequeue ad network scripts (print_blocks_ads()).
	 * @return callable Undoes everything (call once the document is built).
	 */
	private static function suppress_print_styles( $layout, $style_handle, $block_ads = false ) {
		$removed = [];
		foreach ( self::PRINT_STYLE_CALLBACKS as list( $hook, $callback ) ) {
			$priority = has_action( $hook, $callback );
			if ( false !== $priority ) {
				remove_action( $hook, $callback, $priority );
				$removed[] = [ $hook, $callback, $priority ];
			}
		}

		$dequeue = function () use ( $layout, $style_handle ) {
			$styles = wp_styles();
			foreach ( (array) $styles->queue as $handle ) {
				if ( $handle === $style_handle || self::print_keeps_style( $handle, $layout ) ) {
					continue;
				}
				wp_dequeue_style( $handle );
			}
		};
		add_action( 'wp_print_styles', $dequeue, PHP_INT_MAX );
		add_action( 'wp_print_footer_scripts', $dequeue, 1 );

		$dequeue_ads = function () {
			$scripts = wp_scripts();
			foreach ( (array) $scripts->queue as $handle ) {
				$src = isset( $scripts->registered[ $handle ] ) && is_string( $scripts->registered[ $handle ]->src ) ? $scripts->registered[ $handle ]->src : '';
				if ( self::is_ad_script( (string) $handle, $src ) ) {
					wp_dequeue_script( $handle );
				}
			}
		};
		if ( $block_ads ) {
			add_action( 'wp_print_scripts', $dequeue_ads, PHP_INT_MAX );
			add_action( 'wp_print_footer_scripts', $dequeue_ads, 1 );
		}

		return function () use ( $removed, $dequeue, $dequeue_ads ) {
			remove_action( 'wp_print_styles', $dequeue, PHP_INT_MAX );
			remove_action( 'wp_print_footer_scripts', $dequeue, 1 );
			remove_action( 'wp_print_scripts', $dequeue_ads, PHP_INT_MAX );
			remove_action( 'wp_print_footer_scripts', $dequeue_ads, 1 );
			foreach ( $removed as list( $hook, $callback, $priority ) ) {
				add_action( $hook, $callback, $priority );
			}
		};
	}

	/**
	 * Whether a publisher keeps a style (handle) or a tag of markup in a print layout.
	 *
	 * @param string $handle_or_tag Style handle, or the `<link>` / `<style>` markup.
	 * @param string $layout        Layout slug.
	 * @return bool
	 */
	private static function print_keeps_style( $handle_or_tag, $layout ) {
		/**
		 * Filters whether a stylesheet stays on a print layout document.
		 *
		 * Print layouts drop every theme and plugin style (they break the paper
		 * layout). Called once with the style's handle when it is dequeued, and
		 * once with the full `<link>` / `<style>` tag when it is stripped from
		 * `wp_head()` / `wp_footer()` output, so match on either.
		 *
		 * @param bool   $keep          Default false.
		 * @param string $handle_or_tag Style handle, or the tag's markup.
		 * @param string $layout        Layout slug.
		 */
		return (bool) apply_filters( 'cre_create_print_keep_style', false, $handle_or_tag, $layout );
	}

	/**
	 * Output of wp_head() or wp_footer() with stylesheets removed.
	 *
	 * `<link rel="stylesheet">`, style preloads and `<style>` blocks go, except
	 * the layout's own stylesheet and anything `cre_create_print_keep_style`
	 * keeps. Scripts are left untouched, except ad network scripts when
	 * `$block_ads` (see is_ad_script()).
	 *
	 * @param string $layout       Layout slug.
	 * @param string $hook         `wp_head` or `wp_footer`.
	 * @param string $style_handle The layout stylesheet's handle.
	 * @param bool   $block_ads    Strip ad network scripts.
	 * @return string
	 */
	private static function print_head_html( $layout, $hook, $style_handle, $block_ads = false ) {
		ob_start();
		do_action( $hook );
		$html = (string) ob_get_clean();

		// Split around scripts and comments so only markup outside them is touched.
		$parts = preg_split( '#(<script\b.*?</script\s*>|<!--.*?-->)#is', $html, -1, PREG_SPLIT_DELIM_CAPTURE );
		if ( ! is_array( $parts ) ) {
			return '';
		}

		$ours = 'id=[\'"]' . preg_quote( $style_handle, '#' ) . '-css[\'"]';
		foreach ( $parts as $i => $part ) {
			if ( 1 === $i % 2 ) {
				// A script or comment.
				if ( $block_ads && 0 === stripos( $part, '<script' ) && self::is_ad_script_tag( $part ) ) {
					$parts[ $i ] = '';
				}
				continue;
			}
			$parts[ $i ] = preg_replace_callback(
				'#<style\b[^>]*>.*?</style\s*>|<link\b[^>]*>#is',
				function ( $m ) use ( $layout, $ours ) {
					$tag = $m[0];
					if ( 0 === stripos( $tag, '<link' ) && ! self::is_style_link( $tag ) ) {
						return $tag;
					}
					if ( preg_match( '#' . $ours . '#i', $tag ) || self::print_keeps_style( $tag, $layout ) ) {
						return $tag;
					}

					return '';
				},
				$part
			);
		}

		return implode( '', $parts );
	}

	/**
	 * Whether a `<link>` tag loads CSS (stylesheet, or a preload/prefetch of a style).
	 *
	 * @param string $tag `<link ...>` markup.
	 * @return bool
	 */
	private static function is_style_link( $tag ) {
		$processor = new \WP_HTML_Tag_Processor( $tag );
		if ( ! $processor->next_tag() ) {
			return false;
		}
		$rel = strtolower( (string) $processor->get_attribute( 'rel' ) );
		$as  = strtolower( (string) $processor->get_attribute( 'as' ) );

		return in_array( 'stylesheet', preg_split( '/\s+/', $rel ), true ) || ( 'style' === $as && 1 === preg_match( '/\b(preload|prefetch)\b/', $rel ) );
	}

	/**
	 * Script and stylesheet for a print layout: built, versioned files, or the
	 * client dev server in dev mode.
	 *
	 * @param string $layout Layout slug.
	 * @return array{script_handle:string,script_url:string,script_ver:string|null,style_handle:string,style_url:string,style_ver:string|null}
	 */
	public static function print_assets( $layout ) {
		$layout     = sanitize_key( $layout );
		$build      = Plugin_Context::assets_url() . 'client/build/';
		$script_url = $build . 'print.' . Plugin::VERSION . '.js';
		$style_url  = $build . 'print-' . $layout . '.' . Plugin::VERSION . '.css';

		// The file names only carry the release version, so a rebuild within a
		// release would be served from browser caches. Version by build time.
		$dir        = MV_CREATE_DIR . '/client/build/';
		$script_ver = self::print_asset_version( $dir . 'print.' . Plugin::VERSION . '.js' );
		$style_ver  = self::print_asset_version( $dir . 'print-' . $layout . '.' . Plugin::VERSION . '.css' );

		$dev_origin = Plugin_Context::dev_asset_origin( 'client' );
		if ( '' !== $dev_origin ) {
			$script_url = $dev_origin . '/print.js';
			$style_url  = $dev_origin . '/src/Print/layouts/' . $layout . '.scss';
			$script_ver = null;
			$style_ver  = null;
		}

		return [
			'script_handle' => self::PRINT_SCRIPT_HANDLE,
			'script_url'    => $script_url,
			'script_ver'    => $script_ver,
			'style_handle'  => 'mv-create-print-' . $layout,
			'style_url'     => $style_url,
			'style_ver'     => $style_ver,
		];
	}

	/**
	 * `ver` for a built print asset: the release plus the file's build time.
	 *
	 * @param string $path Absolute path to the built file.
	 * @return string
	 */
	private static function print_asset_version( $path ) {
		$mtime = file_exists( $path ) ? filemtime( $path ) : false;

		return $mtime ? Plugin::VERSION . '.' . $mtime : Plugin::VERSION;
	}

	/**
	 * Script handle of the print app.
	 */
	const PRINT_SCRIPT_HANDLE = Plugin::PLUGIN_DOMAIN . '/print.js';

	/**
	 * Accessible name for a list item's "Read More" link.
	 *
	 * The visible button text ("Continue Reading", "Get Recipe", ...) is the same
	 * on every item, so screen readers listing a page's links would hear it
	 * repeated with no context. Lead with the visible text (WCAG label-in-name)
	 * and append the item title.
	 *
	 * @param array $item List item to process
	 * @return string
	 */
	public static function list_link_label( $item ) {
		$btn_text = $item['btn_text'] ?? '';
		$title    = $item['title'] ?? '';
		if ( '' === $title ) {
			return $btn_text;
		}

		/* translators: 1: list item button text (e.g. "Read More"), 2: list item title */
		return sprintf( __( '%1$s: %2$s', 'mediavine-create' ), $btn_text, $title );
	}

	/**
	 * Output rel attribute
	 *
	 * @param array   $item
	 * @param boolean $target_blank
	 * @return void|string
	 */
	public static function rel_attribute( $item, $target_blank = true ) {
		if ( ! $target_blank ) {
			return '';
		}

		$rel_string = 'rel="%s"';
		$rel        = [];

		if ( $item['nofollow'] ) {
			$rel[] = 'nofollow';
		}

		$rel[] = 'noopener';

		return sprintf($rel_string, implode(' ', $rel));
	}


	/**
	 * Output list image
	 *
	 * @param array $item List item to process
	 *
	 * @return string
	 */
	public static function img( $item ) {
		$external_thumbnail_url = self::get_external_thumbnail_url($item);
		if ( ! empty($item['asin']) && ! empty($external_thumbnail_url) ) {
			$alt = ! empty( $item['title'] )
				/* translators: %s: list item title */
				? sprintf( __( 'Image for %s', 'mediavine-create' ), $item['title'] )
				: '';
			return sprintf('<img src="%s" alt="%s" data-pin-nopin="true" />', $external_thumbnail_url, esc_attr( $alt ));
		}

		return $item['thumbnail_url'];
	}

	/**
	 * Parse item meta field for external_thumbnail_url
	 *
	 * @param array $item Item to process
	 * @return string
	 */
	public static function get_external_thumbnail_url( $item ) {
		if ( empty($item['meta']) ) {
			return '';
		}

		$meta = json_decode($item['meta'] ?: '{}');
		// Ensure $meta is an object (json_decode can return array if meta contains [])
		if ( ! is_object($meta) || empty($meta->external_thumbnail_url) ) {
			return '';
		}

		return esc_url($meta->external_thumbnail_url);
	}

	/**
	 * Parse item meta field for Amazon product description
	 *
	 * @param array $item Item to process
	 * @return string
	 */
	public static function get_amazon_description( $item ) {
		if ( empty($item['meta']) ) {
			return '';
		}

		$meta = json_decode($item['meta'] ?: '{}');
		// Ensure $meta is an object (json_decode can return array if meta contains [])
		if ( ! is_object($meta) || empty($meta->description) ) {
			return '';
		}

		return $meta->description;
	}


	/**
	 * Validate Pinterest arguments for building
	 *
	 * @param array $item List item details
	 *
	 * @return bool True if args are validated
	 */
	public static function validate_pinterest_args( $item ) {
		// We don't want to add pin buttons to pinterest links
		if ( strpos($item['url'], '//www.pinterest.') || strpos($item['url'], '//pinterest.') ) {
			return false;
		}

		return true;
	}

	/**
	 * Build array of Pinterest arguments
	 *
	 * @param array $item List item details
	 * @param array $args Default item arguments
	 *
	 * @return array Updated item arguments
	 */
	public static function build_pinterest_args( $item, $args ) {
		// If items is not valid, build with an empty array so no button will appear
		if ( ! self::validate_pinterest_args($item) ) {
			return [];
		}

		// Build Pinterest specific args
		if ( ! isset($item['pinterest']) ) {
			$description = $item['description'];
			if ( empty($description) && ! empty($item['asin']) ) {
				$description = self::get_amazon_description($item);
			}

			$args['pinterest'] = [
				'img'         => empty($item['asin']) ? $item['pinterest_url'] : self::get_external_thumbnail_url($item),
				'url'         => $item['url'],
				'description' => Str::truncate(wp_strip_all_tags( $description), 500),
			];
		} else {
			$args['pinterest'] = $item['pinterest'];
		}

		return $args;
	}

	/**
	 * Handle the "Apply Theme" action from the preview banner.
	 */
	public function handle_apply_theme() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'mediavine-create' ) );
		}

		check_admin_referer( 'mv_create_apply_theme' );

		$theme = sanitize_text_field( wp_unslash( $_GET['create_theme'] ?? '' ) );

		if ( ! Creations_Views_Themes::is_valid( $theme ) ) {
			wp_die( esc_html__( 'Invalid theme.', 'mediavine-create' ) );
		}

		if ( ! GateKeeper::can_access_theme( $theme ) ) {
			wp_die(
				esc_html(
					sprintf(
						/* translators: %s: list of subscription plans that unlock the feature (e.g. "Pro Guides or Pro Pass"). */
						__( 'This theme requires a %s plan.', 'mediavine-create' ),
						GateKeeper::required_tiers_label( GateKeeper::theme_feature( $theme ) )
					)
				)
			);
		}

		$before = \Mediavine\Cache_Manager::snapshot_settings( [ self::$settings_group . '_card_style' ] );
		\Mediavine\Settings::update_setting( self::$settings_group . '_card_style', $theme );
		\Mediavine\Cache_Manager::purge_if_settings_changed( $before );

		$referer = wp_get_referer();
		$redirect = $referer ? remove_query_arg( 'create_theme', $referer ) : admin_url();

		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Enqueue CSS/JS for the theme preview banner (?create_theme=).
	 */
	public function enqueue_theme_preview_banner_assets() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$base = Plugin_Context::assets_url() . 'assets/theme-preview-banner/';

		wp_enqueue_style(
			'mv-create-theme-preview-banner',
			$base . 'theme-preview-banner.css',
			[],
			Plugin::VERSION
		);

		wp_enqueue_script(
			'mv-create-theme-preview-banner',
			$base . 'theme-preview-banner.js',
			[],
			Plugin::VERSION,
			true
		);
	}

	/**
	 * Render a floating banner when previewing a card theme via ?create_theme=
	 *
	 * Styled to match the ThemeSelector modal action bar from the admin UI.
	 */
	public function render_theme_preview_banner() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$preview_theme  = sanitize_text_field( wp_unslash( $_GET['create_theme'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only, capability-gated theme-preview banner; not a state change.
		$is_premium    = ! GateKeeper::can_access_theme( $preview_theme );
		$upgrade_url   = GateKeeper::get_upgrade_url();
		$theme_options = Creations_Views_Themes::get_labels();

		if ( ! isset( $theme_options[ $preview_theme ] ) ) {
			return;
		}

		$dismiss_url = remove_query_arg( 'create_theme' );
		$apply_url   = wp_nonce_url(
			add_query_arg(
				[
					'action'       => 'mv_create_apply_theme',
					'create_theme' => $preview_theme,
				],
				admin_url( 'admin-post.php' )
			),
			'mv_create_apply_theme'
		);

		$base_url  = remove_query_arg( 'create_theme' );
		$bar_class = $is_premium ? ' mv-preview-bar--pro' : '';
		?>
		<div id="mv-create-theme-preview-bar" class="<?php echo esc_attr( trim( $bar_class ) ); ?>">
			<div class="mv-preview-bar__inner">
				<div class="mv-preview-bar__info">
					<p class="mv-preview-bar__label"><?php esc_html_e( 'Previewing theme', 'mediavine-create' ); ?></p>
					<p class="mv-preview-bar__name">
						<?php echo esc_html( $theme_options[ $preview_theme ] ); ?>
						<?php if ( $is_premium ) : ?>
							<span class="mv-preview-bar__badge mv-preview-bar__badge--premium">
								<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10" viewBox="0 0 24 24" fill="currentColor" stroke="none"><path d="M12 2l3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01L12 2z"/></svg>
								<?php esc_html_e( 'Premium', 'mediavine-create' ); ?>
							</span>
						<?php else : ?>
							<span class="mv-preview-bar__badge">
								<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
								<?php esc_html_e( 'Preview', 'mediavine-create' ); ?>
							</span>
						<?php endif; ?>
					</p>
				</div>
				<div class="mv-preview-bar__actions">
					<select id="mv-preview-bar-select" class="mv-preview-bar__select">
						<?php foreach ( $theme_options as $value => $label ) :
							$option_label = $label;
							if ( ! GateKeeper::can_access_theme( $value ) ) {
								$option_label .= ' (Premium)';
							}
						?>
							<option
								value="<?php echo esc_url( add_query_arg( 'create_theme', $value, $base_url ) ); ?>"
								<?php selected( $value, $preview_theme ); ?>
							>
								<?php echo esc_html( $option_label ); ?>
							</option>
						<?php endforeach; ?>
					</select>
					<a href="<?php echo esc_url( $dismiss_url ); ?>" class="mv-preview-bar__btn-cancel">
						<?php esc_html_e( 'Cancel', 'mediavine-create' ); ?>
					</a>
					<?php if ( $is_premium ) : ?>
						<a href="<?php echo esc_url( $upgrade_url ); ?>" target="_blank" class="mv-preview-bar__btn-upgrade">
							<?php esc_html_e( 'Upgrade to Unlock', 'mediavine-create' ); ?>
						</a>
					<?php else : ?>
						<a href="<?php echo esc_url( $apply_url ); ?>" class="mv-preview-bar__btn-apply">
							<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20"><path d="M16.707 5.293a1 1 0 010 1.414l-8 8a1 1 0 01-1.414 0l-4-4a1 1 0 011.414-1.414L8 12.586l7.293-7.293a1 1 0 011.414 0z"/></svg>
							<?php esc_html_e( 'Apply Theme', 'mediavine-create' ); ?>
						</a>
					<?php endif; ?>
				</div>
			</div>
		</div>
		<?php
	}
}
