<?php
namespace Mediavine\Create;

use Mediavine\Settings;

/**
 * Card summary: a recipe or How-To card's rating, times, details and Jump button
 * near the top of the post, arranged the way the publisher chose.
 *
 * One renderer serves the automatic summary (Jump button hooks), the
 * [cre_card_summary] shortcode, the mv/card-summary block and the settings
 * editor. Card_Summary_Config says what goes where. The markup reuses the
 * card's style class and parts, so the card's style and colors apply to it. It
 * never has `.mv-create-card`, which is how ad scripts find the card. The plan
 * check lives in can_show().
 */
class Card_Summary extends Plugin {

	/** On/off settings, by card type. Lists never get a summary. */
	const SETTINGS = [
		'recipe' => 'mv_create_card_summary_recipe',
		'diy'    => 'mv_create_card_summary_howto',
	];

	const SHORTCODE = 'cre_card_summary';
	const BLOCK     = 'mv/card-summary';
	const CSS_CLASS = 'cre-summary';

	/** Query arg of the settings editor's frame: a real post, shown to admins only. */
	const PREVIEW_ARG = 'cre_summary_preview';

	/** Where the settings editor puts the summary in that post. */
	const SLOT = '<div class="cre-summary-slot"%s></div>';

	/** The card's time fields, by piece. */
	const TIMES = [
		'prep'   => 'prep',
		'active' => 'active',
		'extra'  => 'additional',
		'total'  => 'total',
	];

	/** Icon outlines, 24 by 24. */
	const ICONS = [
		'print'    => 'M7 9V3h10v6M7 18H4v-7h16v7h-3M7 15h10v6H7z',
		'star'     => 'M12 3.2l2.7 5.6 6.1.8-4.5 4.3 1.1 6.1-5.4-3-5.4 3 1.1-6.1L3.2 9.6l6.1-.8z',
		'email'    => 'M3 5.5h18v13H3zM3.5 6l8.5 7 8.5-7',
		'facebook' => 'M14 13.5h2.5l1-4H14v-2c0-1.03 0-2 2-2h1.5V2.14C17.17 2.1 15.94 2 14.64 2 11.93 2 10 3.66 10 6.7v2.8H7v4h3V22h4v-8.5z',
		'x'        => 'M18.244 2.25h3.308l-7.227 8.26 8.502 11.24H16.17l-5.214-6.817L4.99 21.75H1.68l7.73-8.835L1.254 2.25H8.08l4.713 6.231zm-1.161 17.52h1.833L7.084 4.126H5.117z',
		'pin'      => 'M12.017 0C5.396 0 .029 5.367.029 11.987c0 5.079 3.158 9.417 7.618 11.162-.105-.949-.199-2.403.041-3.439.219-.937 1.406-5.957 1.406-5.957s-.359-.72-.359-1.781c0-1.663.967-2.911 2.168-2.911 1.024 0 1.518.769 1.518 1.688 0 1.029-.653 2.567-.992 3.992-.285 1.193.6 2.165 1.775 2.165 2.128 0 3.768-2.245 3.768-5.487 0-2.861-2.063-4.869-5.008-4.869-3.41 0-5.409 2.562-5.409 5.199 0 1.033.394 2.143.889 2.741.099.12.112.225.085.345-.09.375-.293 1.199-.334 1.363-.053.225-.172.271-.401.165-1.495-.69-2.433-2.878-2.433-4.646 0-3.776 2.748-7.252 7.92-7.252 4.158 0 7.392 2.967 7.392 6.923 0 4.135-2.607 7.462-6.233 7.462-1.214 0-2.354-.629-2.758-1.379l-.749 2.848c-.269 1.045-1.004 2.352-1.498 3.146 1.123.345 2.306.535 3.55.535 6.607 0 11.985-5.365 11.985-11.987C23.97 5.39 18.592.026 11.985.026L12.017 0z',
	];

	/** Details that say little without their label, even on one line. */
	const NEEDS_LABEL = [ 'prep', 'active', 'extra', 'difficulty' ];

	/**
	 * Hook the shortcode, the block, the routes, the card's CSS and the settings preview.
	 *
	 * The automatic summary has no hook of its own: Creations_Jump_To_Recipe asks
	 * for_top_of_post() wherever it would add its button.
	 */
	public function init() {
		add_shortcode( self::SHORTCODE, [ __CLASS__, 'render_shortcode' ] );
		add_action( 'init', [ __CLASS__, 'register_block' ] );
		add_action( 'rest_api_init', [ $this, 'register_routes' ] );
		add_action( 'template_redirect', [ __CLASS__, 'prepare_preview' ] );
		// Last, when the page is certain to be shown.
		add_filter( 'template_include', [ __CLASS__, 'prepare_placement' ], PHP_INT_MAX );
		// After Creations_Views registers the card styles.
		add_action( 'wp_enqueue_scripts', [ __CLASS__, 'enqueue_card_style' ], 20 );
	}

	/**
	 * Whether this page may show a summary: a single post, on a plan that includes it.
	 *
	 * Admins trying designs in Settings see it on any plan.
	 *
	 * @return bool
	 */
	private static function can_show() {
		return is_singular()
			&& ! is_feed()
			&& ( GateKeeper::can_access( GateKeeper::FEATURE_CARD_SUMMARY ) || self::is_preview() );
	}

	/**
	 * Whether the automatic summary is on for any of these cards.
	 *
	 * @param array $cards Cards with a `type`.
	 * @return bool
	 */
	private static function is_on( $cards ) {
		foreach ( $cards as $card ) {
			if ( isset( self::SETTINGS[ $card['type'] ] ) && Settings::get_setting( self::SETTINGS[ $card['type'] ], false ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * What goes at the top of a post in place of the Jump button.
	 *
	 * @param string $content Post content.
	 * @return string|null The summary; '' when the post has one placed by hand;
	 *                     null when no summary shows and the Jump button should stay.
	 */
	public static function for_top_of_post( $content ) {
		if ( ! self::can_show() ) {
			return null;
		}

		$by_hand = self::is_placed_by_hand( $content );
		$cards   = Creations_Jump_To_Recipe::find_cards( $content );
		if ( ! $by_hand && ! self::is_preview() && ! self::is_on( $cards ) ) {
			return null;
		}

		$post = get_post();
		if ( ! $post || post_password_required( $post ) ) {
			return null;
		}

		$card = self::find_card( $cards );
		if ( ! $card ) {
			return null;
		}
		if ( self::is_preview() ) {
			$place = self::place();

			return sprintf( self::SLOT, 'start' === $place ? '' : ' data-place="' . esc_attr( $place ) . '"' );
		}
		// The main card decides, so the summary and the Jump button never point at different ones.
		if ( ! $by_hand && ! self::is_on( [ $card ] ) ) {
			return null;
		}
		// An excerpt made from the content should start with the post's own words.
		if ( $by_hand || doing_filter( 'get_the_excerpt' ) ) {
			return '';
		}

		/** This filter is documented in lib/creations/class-creations-jump-to-recipe.php */
		$with_button = apply_filters( 'mv_create_auto_output_jtr_shortcode', true );

		return self::render( $card, Card_Summary_Config::current(), (bool) $with_button, true );
	}

	/**
	 * Where the automatic summary goes: the site's choice, or the one being tried in Settings.
	 *
	 * @return string One of Card_Summary_Config::PLACES.
	 */
	private static function place() {
		if ( self::is_preview() ) {
			$place = isset( $_GET['place'] ) ? sanitize_key( wp_unslash( $_GET['place'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- prepare_preview() checked it.

			return in_array( $place, Card_Summary_Config::PLACES, true ) ? $place : 'start';
		}

		return Card_Summary_Config::current()['place'];
	}

	/**
	 * Get ready to move the automatic summary to the title or photo, on pages that will have one.
	 *
	 * @param string $template Template file, left as it is.
	 * @return string
	 */
	public static function prepare_placement( $template ) {
		$post = get_queried_object();
		if ( $post instanceof \WP_Post && self::can_show() && 'start' !== self::place() ) {
			$cards = Creations_Jump_To_Recipe::find_cards( $post->post_content );
			if ( $cards && ( self::is_preview() || self::is_on( $cards ) ) ) {
				Card_Summary_Placement::start( $post->ID );
			}
		}

		return $template;
	}

	/**
	 * Whether the post has a summary block or shortcode in it.
	 *
	 * Block themes hand over content whose blocks are already rendered, so look
	 * at the saved content too.
	 *
	 * @param string $content Post content.
	 * @return bool
	 */
	private static function is_placed_by_hand( $content ) {
		return false !== strpos( $content, 'class="' . self::CSS_CLASS )
			|| has_shortcode( $content, self::SHORTCODE )
			|| ( function_exists( 'has_block' ) && has_block( self::BLOCK, get_post() ) );
	}

	/**
	 * [cre_card_summary preset="" key=""]
	 *
	 * @param array|string $atts Shortcode attributes.
	 * @return string
	 */
	public static function render_shortcode( $atts ) {
		$atts = shortcode_atts(
			[
				'preset' => '',
				'key'    => 0,
			],
			$atts,
			self::SHORTCODE
		);

		return self::render_placed( $atts['preset'], $atts['key'] );
	}

	/**
	 * Render callback of the mv/card-summary block.
	 *
	 * @param array $attributes Block attributes.
	 * @return string
	 */
	public static function render_block( $attributes ) {
		return self::render_placed(
			isset( $attributes['preset'] ) ? $attributes['preset'] : '',
			isset( $attributes['cardId'] ) ? $attributes['cardId'] : 0
		);
	}

	/**
	 * A summary placed by hand in the current post.
	 *
	 * @param string $preset  A preset, or '' for the site's own design.
	 * @param mixed  $card_id A card in the post, or 0 for its main one.
	 * @return string
	 */
	private static function render_placed( $preset, $card_id ) {
		$post = get_post();
		if ( ! $post || ! self::can_show() || self::is_preview() || post_password_required( $post ) ) {
			return '';
		}

		$card = self::find_card( Creations_Jump_To_Recipe::find_cards( $post->post_content ), absint( $card_id ) );

		return $card ? self::render( $card, Card_Summary_Config::current( $preset ) ) : '';
	}

	/**
	 * Whether this post gets a Jump button: the same settings and per-post opt-out
	 * as the one the summary replaces.
	 *
	 * Themes that place the button themselves keep theirs, so the summary goes without.
	 *
	 * @param string $type Card type.
	 * @return bool
	 */
	private static function can_jump( $type ) {
		$jump = Creations_Jump_To_Recipe::get_instance();

		return Settings::get_setting( 'mv_create_enable_jump_to_recipe', false )
			&& Creations_Jump_To_Recipe::is_jtr_type_allowed( $type )
			&& ! $jump->theme_supports_custom_jtr()
			&& ! get_post_meta( get_the_ID(), 'disable-jtr', true );
	}

	/**
	 * Load the card's style in the page head when a summary will show, so it
	 * never appears unstyled. The card itself loads it later, further down.
	 */
	public static function enqueue_card_style() {
		$post = get_post();
		if ( ! $post || ! self::can_show() ) {
			return;
		}
		$cards = Creations_Jump_To_Recipe::find_cards( $post->post_content );
		if ( $cards && ( self::is_on( $cards ) || self::is_preview() || self::is_placed_by_hand( $post->post_content ) ) ) {
			wp_enqueue_style( 'mv-create-card_' . self::card_style() );
		}
	}

	/**
	 * The style the site's cards use on its current plan.
	 *
	 * @return string
	 */
	private static function card_style() {
		$style = Settings::get_setting( self::$settings_group . '_card_style' );
		$style = GateKeeper::get_accessible_theme( $style ? $style : 'square' );

		return Creations_Views_Themes::is_valid( $style ) ? $style : 'square';
	}

	/**
	 * Pick the card to sum up and read its published details.
	 *
	 * Same choice as the Jump button: of the card types that get the button, the
	 * card that outputs the post's schema, else the first one. Cards that were
	 * never published are passed over.
	 *
	 * @param array $cards   Cards from Creations_Jump_To_Recipe::find_cards().
	 * @param int   $card_id Card to use if it is one of them.
	 * @return array|null `id`, `type`, `title`, `rating` and `facts`, or null when there is nothing to show.
	 */
	private static function find_card( $cards, $card_id = 0 ) {
		if ( ! $cards ) {
			return null;
		}

		$published = [];
		foreach ( JSON_LD_Runtime::get_instance()->get_multiple_cards_published_data( wp_list_pluck( $cards, 'id' ) ) as $id => $json ) {
			$creation = json_decode( (string) $json, true );
			if ( is_array( $creation ) && isset( $creation['type'], self::SETTINGS[ $creation['type'] ] ) ) {
				$published[ (int) $id ] = $creation;
			}
		}

		$cards = array_values(
			array_filter(
				$cards,
				static function ( $card ) use ( $published ) {
					return isset( $published[ (int) $card['id'] ] );
				}
			)
		);
		if ( ! $cards ) {
			return null;
		}

		if ( ! $card_id || ! isset( $published[ $card_id ] ) ) {
			if ( Settings::get_setting( 'mv_create_enable_jump_to_recipe', false ) ) {
				$with_button = array_values(
					array_filter(
						$cards,
						static function ( $card ) use ( $published ) {
							return Creations_Jump_To_Recipe::is_jtr_type_allowed( $published[ (int) $card['id'] ]['type'] );
						}
					)
				);
				$cards       = $with_button ? $with_button : $cards;
			}
			$main    = Creations_Jump_To_Recipe::find_schema_candidate( $cards );
			$card_id = (int) ( $main ? $main['id'] : $cards[0]['id'] );
		}

		// Same rule as the card itself, see Creations_Views::prep_creation_view().
		if ( ! Creations::find_public( $card_id ) && ! Creations_Views::post_shows_its_cards_to_viewer( get_the_ID() ) ) {
			return null;
		}

		$creation = $published[ $card_id ];
		$card     = [
			'id'     => $card_id,
			'type'   => $creation['type'],
			'title'  => isset( $creation['title'] ) ? wp_strip_all_tags( $creation['title'] ) : '',
			'rating' => self::rating( $creation ),
			'facts'  => self::facts( $creation ),
			'pin'    => $creation,
		];

		return $card['rating'] || $card['facts'] ? $card : null;
	}

	/**
	 * The card's average rating, when it has one and cards show ratings.
	 *
	 * @param array $creation Published card data.
	 * @return array|null
	 */
	private static function rating( $creation ) {
		$average = isset( $creation['rating'] ) ? (float) $creation['rating'] : 0;
		$count   = isset( $creation['rating_count'] ) ? (int) $creation['rating_count'] : 0;
		if ( $average <= 0 || $count <= 0 || ! Settings::get_setting( self::$settings_group . '_allow_reviews' ) ) {
			return null;
		}

		return [
			'average' => min( 5, $average ),
			'count'   => $count,
		];
	}

	/**
	 * The card's times and details, with the card's own labels and formatting.
	 *
	 * @param array $creation Published card data.
	 * @return array Facts by piece, each with `label`, `html` and, for times, `seconds`; empty ones left out.
	 */
	private static function facts( $creation ) {
		$howto          = 'diy' === $creation['type'];
		$default_labels = [
			'prep'   => __( 'Prep Time', 'mediavine-create' ),
			'active' => $howto ? __( 'Active Time', 'mediavine-create' ) : __( 'Cook Time', 'mediavine-create' ),
			'extra'  => __( 'Additional Time', 'mediavine-create' ),
			'total'  => __( 'Total Time', 'mediavine-create' ),
		];

		$facts = [];
		foreach ( Creations_Views::prep_creation_times( $creation ) as $time ) {
			$field = isset( $time['class'] ) ? $time['class'] : '';
			$key   = array_search( $field, self::TIMES, true );
			if ( ! $key || '' === trim( wp_strip_all_tags( (string) $time['time'] ) ) ) {
				continue;
			}
			$facts[ $key ] = [
				'label'   => '' !== trim( (string) $time['label'] ) ? $time['label'] : $default_labels[ $key ],
				'html'    => wp_kses_post( trim( $time['time'] ) ),
				'seconds' => isset( $creation[ $field . '_time' ]['original'] ) ? (int) $creation[ $field . '_time' ]['original'] : 0,
			];
		}

		$details = [
			'yield'      => [ $howto ? __( 'Makes', 'mediavine-create' ) : __( 'Yield', 'mediavine-create' ), 'yield' ],
			'cuisine'    => [ $howto ? __( 'Project Type', 'mediavine-create' ) : __( 'Cuisine', 'mediavine-create' ), 'secondary_term_name' ],
			'category'   => [ __( 'Category', 'mediavine-create' ), 'category_name' ],
			'difficulty' => [ __( 'Difficulty', 'mediavine-create' ), 'difficulty' ],
			'cost'       => [ __( 'Estimated Cost', 'mediavine-create' ), 'estimated_cost' ],
		];
		foreach ( $details as $key => list( $label, $field ) ) {
			$value = isset( $creation[ $field ] ) && is_scalar( $creation[ $field ] ) ? trim( wp_strip_all_tags( (string) $creation[ $field ] ) ) : '';
			if ( '' !== $value ) {
				$facts[ $key ] = [
					'label' => $label,
					'html'  => esc_html( $value ),
				];
			}
		}

		return $facts;
	}

	/**
	 * Build the summary.
	 *
	 * @param array $card        Card from find_card().
	 * @param array $design      Design from Card_Summary_Config::resolve().
	 * @param bool  $with_button Whether it may hold the Jump button.
	 * @param bool  $automatic   Whether it goes where the design says, not where someone placed it.
	 * @return string '' when the card has none of the chosen pieces.
	 */
	private static function render( $card, $design, $with_button = true, $automatic = false ) {
		$card['jump'] = $with_button && self::can_jump( $card['type'] );

		$rows    = [];
		$solo    = [];
		$buttons = array_keys( wp_list_filter( Card_Summary_Config::pieces(), [ 'kind' => 'action' ] ) );
		foreach ( $design['rows'] as $row ) {
			$groups = [];
			foreach ( $row as $key ) {
				$piece = self::piece( $key, $card, $design );
				if ( $piece ) {
					$groups[ $design['line'] ? 'line' : $piece['kind'] ][] = '<div class="' . esc_attr( $piece['class'] ) . '">' . $piece['html'] . '</div>';
				}
			}
			if ( $groups ) {
				$rows[] = $groups;
				// Buttons whose neighbors this card has nothing for.
				$solo[] = [ 'action' ] === array_keys( $groups ) && array_diff( $row, $buttons );
			}
		}
		if ( ! $rows ) {
			return '';
		}

		$body = '';
		foreach ( $rows as $i => $groups ) {
			$body .= '<div class="cs-row' . ( $i || isset( $groups['fact'] ) ? '' : ' cs-lead' ) . ( $solo[ $i ] ? ' cs-solo' : '' ) . '">';
			foreach ( $groups as $kind => $pieces ) {
				$body .= '<div class="' . esc_attr( self::group_class( $kind, count( $pieces ) ) ) . '">' . implode( '', $pieces ) . '</div>';
			}
			$body .= '</div>';
		}

		wp_enqueue_style( 'mv-create-card_' . self::card_style() );

		if ( 'diy' === $card['type'] ) {
			/* translators: %s: How-To title */
			$label = '' !== $card['title'] ? sprintf( __( 'How-To summary: %s', 'mediavine-create' ), $card['title'] ) : __( 'How-To summary', 'mediavine-create' );
		} else {
			/* translators: %s: recipe title */
			$label = '' !== $card['title'] ? sprintf( __( 'Recipe summary: %s', 'mediavine-create' ), $card['title'] ) : __( 'Recipe summary', 'mediavine-create' );
		}
		$extra = [ 'aria-label' => $label ];
		if ( $automatic && 'start' !== $design['place'] ) {
			$extra['data-place'] = $design['place'];
		}
		$section = '';
		foreach ( array_merge( self::section_attributes( $design ), $extra ) as $name => $value ) {
			$section .= ' ' . $name . '="' . esc_attr( $value ) . '"';
		}

		// The summary can pass through do_shortcode after it is built, so card text must not form one.
		$no_shortcodes = static function ( $html ) {
			return str_replace( [ '[', ']' ], [ '&#91;', '&#93;' ], $html );
		};

		return '<section' . $no_shortcodes( $section ) . '><style>' . Card_Summary_Styles::CSS . '</style>'
			. '<div class="mv-create-wrapper cs-in">' . $no_shortcodes( $body ) . '</div></section>';
	}

	/**
	 * Attributes of the summary's outer element. The card's classes and colors do the look.
	 *
	 * @param array $design Design.
	 * @return array
	 */
	private static function section_attributes( $design ) {
		$style = self::card_style();
		// Its own class comes first: is_placed_by_hand() and end_of_leading_summary() look for it.
		// mv-unbustable: Mediavine's own class for "no ads inside this", which .mv-create-card also means to it.
		$class     = self::CSS_CLASS . ' mv-create-card-style-' . $style . ' mv-create-no-image mv-create-aggressive-buttons mv-unbustable';
		$uppercase = Settings::get_setting( self::$settings_group . '_force_uppercase' );
		if ( $uppercase || null === $uppercase ) {
			$class .= ' mv-create-has-uppercase';
		}

		$inline = (string) Creations_Views::get_card_inline_style();
		if ( '' !== $design['button'] ) {
			$inline  = '' === trim( $inline ) ? '' : rtrim( trim( $inline ), ';' ) . ';';
			$inline .= '--cs-button:' . $design['button'] . ';--cs-button-text:' . Creations_Views_Colors::contrast_text( $design['button'] );
		}

		return [
			'class'      => $class,
			'style'      => $inline,
			'data-style' => $style,
			'data-line'  => $design['line'] ? '1' : '0',
			'data-frame' => $design['frame'],
			'data-align' => $design['align'],
		];
	}

	/**
	 * Class of the element around neighbors of one kind. The editor builds the same (SummaryCanvas.tsx).
	 *
	 * @param string $kind  text, quote, fact, action or line.
	 * @param int    $count Pieces in it.
	 * @return string
	 */
	private static function group_class( $kind, $count ) {
		if ( 'fact' === $kind ) {
			return 'mv-create-times mv-create-times-' . min( 6, $count );
		}

		return 'action' === $kind ? 'cs-acts' : 'cs-text';
	}

	/**
	 * One piece of the summary.
	 *
	 * @param string $key    Piece key.
	 * @param array  $card Card, plus `jump`: whether the post has a Jump button.
	 * @param array  $design Design.
	 * @return array|null `kind`, `class` and escaped `html`, or null when this card has nothing for it.
	 */
	private static function piece( $key, $card, $design ) {
		$options = $design['pieces'][ $key ];
		if ( isset( $options['howto_label'] ) && 'diy' === $card['type'] ) {
			$options['label'] = $options['howto_label'];
		}
		$kind  = 'fact';
		$class = '';
		switch ( $key ) {
			case 'rating':
				$kind  = 'text';
				$class = 'mv-create-reviews';
				$html  = self::rating_html( $card, $options['text'] );
				break;
			case 'author':
				$kind  = 'text';
				$class = 'cs-by';
				$html  = self::author_html( $options );
				break;
			case 'review':
				$kind  = 'quote';
				$class = 'cs-quote';
				$html  = self::review_html( $card, $options );
				break;
			case 'jump':
				$kind  = 'action';
				$class = 'cs-go';
				$html  = $card['jump'] ? self::jump_html( $card, $options ) : '';
				break;
			case 'print':
				$kind = 'action';
				$html = self::print_html( $card['id'], $options );
				break;
			case 'favorite':
				$kind = 'action';
				$html = self::favorite_html( $options );
				break;
			case 'pin':
				$kind = 'action';
				$html = self::pin_html( $card, $options );
				break;
			case 'share':
				$kind  = 'action';
				$class = 'cs-share';
				$html  = self::share_html( $card, $options );
				break;
			default:
				$class = $design['line'] ? '' : 'mv-create-time mv-create-time-' . $key;
				$html  = isset( $card['facts'][ $key ] ) ? self::fact_html( $key, $card['facts'][ $key ], $options, $design['line'] ) : '';
		}

		return '' === $html ? null : [
			'kind'  => $kind,
			'class' => trim( 'cs-p ' . $class ),
			'html'  => $html,
		];
	}

	/**
	 * A time or detail, in the card's own markup for its style.
	 *
	 * @param string $key     Piece key.
	 * @param array  $fact    Fact from facts().
	 * @param array  $options Piece options.
	 * @param bool   $line    Whether it sits in a one-line summary, where most need no label.
	 * @return string
	 */
	private static function fact_html( $key, $fact, $options, $line ) {
		$own   = '' !== $options['label'];
		$label = $own ? $options['label'] : $fact['label'];
		$value = $fact['html'];
		if ( isset( $options['format'] ) && 'short' === $options['format'] && $fact['seconds'] >= 60 ) {
			$value = esc_html( self::short_time( $fact['seconds'] ) );
		}
		if ( $line ) {
			return ( $own || in_array( $key, self::NEEDS_LABEL, true ) ? '<span class="cs-lbl">' . esc_html( $label ) . '</span> ' : '' ) . '<span>' . $value . '</span>';
		}

		// Same as views/v1/shortcode-mv-create-times.php.
		if ( 'square' === self::card_style() ) {
			return '<strong class="mv-create-time-label mv-create-uppercase mv-create-strong">' . esc_html( $label ) . '</strong> '
				. '<span class="mv-create-time-format">' . $value . '</span>';
		}

		return '<em class="mv-create-time-label mv-create-lowercase mv-create-strong">' . esc_html( $label ) . ':</em> '
			. '<span class="mv-create-time-format mv-create-uppercase">' . $value . '</span>';
	}

	/**
	 * A time in as few letters as possible, e.g. "1h 15m".
	 *
	 * @param int $seconds Seconds.
	 * @return string
	 */
	private static function short_time( $seconds ) {
		$minutes = (int) round( $seconds / 60 );
		$parts   = [
			/* translators: %d: days, shortened, e.g. "2d" */
			[ __( '%dd', 'mediavine-create' ), (int) floor( $minutes / 1440 ) ],
			/* translators: %d: hours, shortened, e.g. "1h" */
			[ __( '%dh', 'mediavine-create' ), (int) floor( $minutes % 1440 / 60 ) ],
			/* translators: %d: minutes, shortened, e.g. "15m" */
			[ __( '%dm', 'mediavine-create' ), $minutes % 60 ],
		];
		$text = [];
		foreach ( $parts as list( $format, $amount ) ) {
			if ( $amount ) {
				$text[] = sprintf( $format, $amount );
			}
		}

		return implode( ' ', $text );
	}

	/**
	 * The Jump button, looking like the card's own buttons.
	 *
	 * @param array $card    Card.
	 * @param array $options Piece options.
	 * @return string
	 */
	private static function jump_html( $card, $options ) {
		$atts = [
			'id'      => absint( $card['id'] ),
			'type'    => $card['type'],
			'classes' => 'link' === $options['look'] ? 'cs-link cs-main' : 'mv-create-button mv-create-print-button cs-jump',
		];
		if ( '' !== $options['label'] ) {
			$atts['link_text'] = $options['label'];
		}

		return (string) Creations_Jump_To_Recipe::get_instance()->render_button( $atts );
	}

	/**
	 * Link to the card's print page.
	 *
	 * @param int   $card_id Card ID.
	 * @param array $options Piece options.
	 * @return string
	 */
	private static function print_html( $card_id, $options ) {
		$url   = get_rest_url( null, '/mv-create/v1/creations/' . $card_id . '/print' );
		$nonce = Creations::print_nonce( $card_id );
		if ( $nonce ) {
			$url = add_query_arg( '_wpnonce', $nonce, $url );
		}

		return self::icon_link( $url, 'print', __( 'Print', 'mediavine-create' ), 'icon' === $options['look'] );
	}

	/**
	 * A plain link with an icon.
	 *
	 * @param string $url       Address.
	 * @param string $icon      Key of ICONS.
	 * @param string $text      Text, for screen readers alone when `$icon_only`.
	 * @param bool   $icon_only Whether to show only the icon.
	 * @return string
	 */
	private static function icon_link( $url, $icon, $text, $icon_only ) {
		$line = in_array( $icon, [ 'print', 'star', 'email' ], true );

		return '<a class="cs-link' . ( $icon_only ? ' cs-icon' : '' ) . '" href="' . esc_url( $url, [ 'http', 'https', 'mailto' ] ) . '"' . ( 'email' === $icon ? '' : ' target="_blank"' ) . ' rel="nofollow noopener">'
			. '<svg viewBox="0 0 24 24" width="18" height="18" '
			. ( $line ? 'fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"' : 'fill="currentColor"' )
			. ' aria-hidden="true" focusable="false"><path d="' . self::ICONS[ $icon ] . '"/></svg>'
			. '<span>' . esc_html( $text ) . '</span></a>';
	}

	/**
	 * Link that opens this site in Google's favorites, formerly preferred sources.
	 *
	 * Google takes whole domains and subdomains, never folders.
	 *
	 * @link https://developers.google.com/search/docs/appearance/preferred-sources
	 *
	 * @param array $options Piece options.
	 * @return string
	 */
	private static function favorite_html( $options ) {
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		if ( '' === $host ) {
			return '';
		}
		$text = '' !== $options['label'] ? $options['label'] : __( 'Add to favorites on Google', 'mediavine-create' );

		return self::icon_link( 'https://www.google.com/preferences/favorites?q=' . rawurlencode( $host ), 'star', $text, false );
	}

	/**
	 * Link that starts a Pin with the card's Pin image, or the post's photo.
	 *
	 * @param array $card  Card.
	 * @param array $options Piece options.
	 * @return string
	 */
	private static function pin_html( $card, $options ) {
		// What the publisher set for the card's own Pin button comes first.
		$saved = isset( $card['pin'] ) ? $card['pin'] : [];
		$own   = static function ( $key ) use ( $saved ) {
			return ! empty( $saved[ $key ] ) && is_scalar( $saved[ $key ] ) ? wp_strip_all_tags( (string) $saved[ $key ] ) : '';
		};
		$image = $own( 'pinterest_img_id' ) ? (string) wp_get_attachment_image_url( (int) $own( 'pinterest_img_id' ), 'full' ) : '';
		$image = $image ? $image : (string) get_the_post_thumbnail_url( null, 'full' );

		$url = add_query_arg(
			array_map(
				'rawurlencode',
				array_filter(
					[
						'url'         => $own( 'pinterest_url' ) ? $own( 'pinterest_url' ) : (string) get_permalink(),
						'media'       => $image ? $image : $own( 'thumbnail_uri' ),
						'description' => $own( 'pinterest_description' ) ? $own( 'pinterest_description' ) : self::share_title( $card ),
					]
				)
			),
			'https://www.pinterest.com/pin/create/button/'
		);

		return self::icon_link( $url, 'pin', __( 'Pin', 'mediavine-create' ), 'icon' === $options['look'] );
	}

	/**
	 * Links that share the post.
	 *
	 * @param array $card  Card.
	 * @param array $options Piece options: each place, shown or hidden.
	 * @return string
	 */
	private static function share_html( $card, $options ) {
		$url   = rawurlencode( (string) get_permalink() );
		$title = rawurlencode( self::share_title( $card ) );
		$links = [
			'facebook' => [ 'https://www.facebook.com/sharer/sharer.php?u=' . $url, __( 'Share on Facebook', 'mediavine-create' ) ],
			'x'        => [ 'https://x.com/intent/post?url=' . $url . '&text=' . $title, __( 'Share on X', 'mediavine-create' ) ],
			'email'    => [ 'mailto:?subject=' . $title . '&body=' . $url, __( 'Share by email', 'mediavine-create' ) ],
		];

		$html = '';
		foreach ( $links as $key => list( $address, $text ) ) {
			if ( 'show' === $options[ $key ] ) {
				$html .= self::icon_link( $address, $key, $text, true );
			}
		}

		return $html;
	}

	/**
	 * What to call the post when it is shared.
	 *
	 * @param array $card Card.
	 * @return string
	 */
	private static function share_title( $card ) {
		$title = html_entity_decode( wp_strip_all_tags( (string) get_the_title() ), ENT_QUOTES, 'UTF-8' );

		return '' !== $title ? $title : $card['title'];
	}

	/**
	 * The card's stars, average and count, linked to the reviews.
	 *
	 * @param array  $card Card.
	 * @param string $text full, short or none.
	 * @return string
	 */
	private static function rating_html( $card, $text ) {
		$rating = $card['rating'];
		if ( ! $rating ) {
			return '';
		}

		$drawn = Creations_Views::render_review_stars( $rating['average'], $rating['count'] );
		if ( ! preg_match( '#<div class="mv-reviews-stars.*?</svg></div>#s', $drawn, $stars ) ) {
			return '';
		}
		$count = '';
		if ( 'short' === $text ) {
			$count = '<span aria-hidden="true">' . esc_html( number_format_i18n( $rating['average'], 1 ) . ' (' . number_format_i18n( $rating['count'] ) . ')' ) . '</span>';
		} elseif ( 'full' === $text && preg_match( '#<div class="mv-reviews-reviewcount">(.*?)</div>#s', $drawn, $full ) ) {
			$count = $full[1];
		}

		$link = self::rating_link( $card );
		$tag  = $link ? 'a' : 'div';

		return '<' . $tag . ' class="mv-reviews"' . $link . '>' . $stars[0]
			. ( $count ? '<div class="mv-reviews-reviewcount">' . $count . '</div>' : '' ) . '</' . $tag . '>';
	}

	/**
	 * Where the rating goes: the reviews, wherever the publisher shows them, else
	 * where the Jump button goes.
	 *
	 * Create's Reviews tab is built in the browser, and only the browser can tell
	 * whether a theme shows comments, so the card's script has the last word
	 * (client/src/ratingLink.js). The address is for when it hasn't run.
	 *
	 * @param array $card Card.
	 * @return string Attributes, or '' for no link: no reviews to show and no Jump button.
	 */
	private static function rating_link( $card ) {
		$comments = Rating_Policy::comments_enabled();
		$count    = (int) get_comments_number();
		$area     = $count || comments_open();
		$reviews  = $comments ? $area : (bool) Settings::get_setting( self::$settings_group . '_enable_public_reviews' );
		if ( ! $reviews && ! $card['jump'] ) {
			return '';
		}

		$jump = $card['jump'] ? '#mv-creation-' . $card['id'] . '-jtr' : '#mv-create-' . $card['id'];
		if ( ! $reviews ) {
			return ' href="' . esc_url( $jump ) . '"';
		}

		$selector = trim( (string) Settings::get_setting( self::$settings_group . '_public_reviews_el', '#comments' ) );
		$selector = '' === $selector ? '#comments' : $selector;
		$href     = $jump;
		if ( $area ) {
			// Without comments yet, themes print only the form. WordPress links to it the same way.
			$usual = $count ? '#comments' : '#respond';
			$href  = '#comments' !== $selector && preg_match( '/^#[\w-]+$/', $selector ) ? $selector : $usual;
		}

		return ' href="' . esc_url( $href ) . '" data-reviews="' . esc_attr( $selector ) . '" data-jump="' . esc_attr( $jump ) . '"';
	}

	/**
	 * The start of the card's featured review, with the reader's shortened name.
	 *
	 * @param array $card  Card.
	 * @param array $options Piece options.
	 * @return string
	 */
	private static function review_html( $card, $options ) {
		if ( ! Settings::get_setting( self::$settings_group . '_allow_reviews' ) ) {
			return '';
		}
		$review = isset( $card['review'] ) ? $card['review'] : Featured_Review::get_featured_for_card( $card['id'] );
		$text   = $review ? trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( (string) $review->review_content ) ) ) : '';
		if ( '' === $text ) {
			return '';
		}

		// Whole sentences while they fit, else the first words.
		$quote = '';
		foreach ( preg_split( '/(?<=[.!?])\s+/u', $text ) as $sentence ) {
			if ( strlen( $quote . $sentence ) > 110 ) {
				break;
			}
			$quote = trim( $quote . ' ' . $sentence );
		}
		if ( '' === $quote ) {
			$quote = wp_trim_words( $text, 20, '…' );
		}
		$name = 'show' === $options['name'] ? Featured_Review::format_reviewer_name( (string) $review->author_name ) : '';

		// Not a <p>: placing ads or a review by paragraph must not count this one.
		/* translators: %s: a reader's review */
		return '<blockquote><span class="cs-words">' . esc_html( sprintf( __( '“%s”', 'mediavine-create' ), $quote ) ) . '</span>'
			. ( $name ? '<cite>' . esc_html( $name ) . '</cite>' : '' ) . '</blockquote>';
	}

	/**
	 * The post author's photo and name, and the date.
	 *
	 * @param array $options Piece options.
	 * @return string
	 */
	private static function author_html( $options ) {
		$post = get_post();
		// Without a post (a sample in Settings), show whoever is looking.
		$author = $post ? $post->post_author : get_current_user_id();
		$name   = $author ? (string) get_the_author_meta( 'display_name', $author ) : '';
		if ( '' === $name ) {
			return '';
		}

		$html = 'show' === $options['photo'] ? (string) get_avatar( $author, 42 ) : '';
		/* translators: %s: author name */
		$html .= '<span class="cs-who"><span class="cs-name">' . esc_html( sprintf( __( 'By %s', 'mediavine-create' ), $name ) ) . '</span>';
		if ( 'show' === $options['date'] ) {
			$updated = $post && get_the_modified_date( 'Ymd', $post ) > get_the_date( 'Ymd', $post );
			$date    = $updated
				/* translators: %s: date */
				? sprintf( __( 'Updated %s', 'mediavine-create' ), get_the_modified_date( '', $post ) )
				: ( $post ? get_the_date( '', $post ) : date_i18n( get_option( 'date_format' ) ) );
			$html .= ' <span class="cs-date">' . esc_html( $date ) . '</span>';
		}

		return $html . '</span>';
	}

	/**
	 * Where a summary that leads the content ends.
	 *
	 * @param string $content Rendered post content.
	 * @return int Offset just past the summary, or 0 when the content doesn't start with one.
	 */
	public static function end_of_leading_summary( $content ) {
		if ( 0 !== strpos( ltrim( $content ), '<section class="' . self::CSS_CLASS ) ) {
			return 0;
		}
		$end = strpos( $content, '</section>' );

		return false === $end ? 0 : $end + strlen( '</section>' );
	}

	/**
	 * Register the block. Its look and card choice are drawn here, not saved.
	 */
	public static function register_block() {
		if ( ! function_exists( 'register_block_type' ) || \WP_Block_Type_Registry::get_instance()->is_registered( self::BLOCK ) ) {
			return;
		}

		register_block_type(
			self::BLOCK,
			[
				'api_version'     => 3,
				'editor_script'   => Admin_Init::blocks_script_handle(),
				'render_callback' => [ __CLASS__, 'render_block' ],
				'attributes'      => [
					'preset' => [
						'type'    => 'string',
						'default' => '',
					],
					'cardId' => [
						'type'    => 'number',
						'default' => 0,
					],
				],
				'supports'        => [
					'html'     => false,
					'reusable' => false,
				],
			]
		);
	}

	/**
	 * Register the block editor's preview route and the settings editor's.
	 */
	public function register_routes() {
		register_rest_route(
			$this->api_route . '/' . $this->api_version,
			'/posts/(?P<id>\d+)/card-summary',
			[
				[
					'methods'             => 'GET',
					'callback'            => [ $this, 'editor_preview' ],
					'permission_callback' => [ \Mediavine\Permissions::class, 'viewer' ],
					'args'                => [
						'cards'  => [
							'type'    => 'array',
							'items'   => [ 'type' => 'integer' ],
							'default' => [],
						],
						'card'   => [
							'type'    => 'integer',
							'default' => 0,
						],
						'preset' => [
							'type'    => 'string',
							'default' => '',
						],
					],
				],
			]
		);

		// On any plan: people can try the editor before upgrading. It saves nothing.
		register_rest_route(
			$this->api_route . '/' . $this->api_version,
			'/card-summary/pieces',
			[
				[
					'methods'             => 'POST',
					'callback'            => [ $this, 'settings_preview' ],
					'permission_callback' => [ \Mediavine\Permissions::class, 'admin' ],
					'args'                => [
						'design' => [
							'type'    => 'string',
							'default' => '',
						],
						'card'   => [
							'type'    => 'integer',
							'default' => 0,
						],
						'sample' => [
							'type'    => 'string',
							'enum'    => [ '', 'recipe-full', 'recipe-sparse', 'diy-full', 'diy-sparse' ],
							'default' => '',
						],
					],
				],
			]
		);
	}

	/**
	 * The summary for the cards now in the block editor, saved or not.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function editor_preview( \WP_REST_Request $request ) {
		if ( ! current_user_can( 'edit_post', absint( $request['id'] ) ) ) {
			return new \WP_Error( 'rest_forbidden', __( 'You can\'t edit this post.', 'mediavine-create' ), [ 'status' => 403 ] );
		}
		if ( ! GateKeeper::can_access( GateKeeper::FEATURE_CARD_SUMMARY ) ) {
			return new \WP_REST_Response( [ 'html' => '' ], 200 );
		}

		$cards = [];
		foreach ( $request['cards'] as $id ) {
			// find_card() goes by the published card's type.
			$cards[] = [ 'id' => (string) absint( $id ) ];
		}

		self::use_post( absint( $request['id'] ) );
		$card = self::find_card( $cards, absint( $request['card'] ) );
		$html = $card ? self::render( $card, Card_Summary_Config::current( $request['preset'] ) ) : '';
		wp_reset_postdata();

		return new \WP_REST_Response(
			[
				'html' => $html,
				'css'  => self::card_css_urls(),
			],
			200
		);
	}

	/**
	 * Everything the settings editor draws with: each piece as readers would see
	 * it, for one card and design. A piece the card has nothing for comes from
	 * the sample card, marked `empty`.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function settings_preview( \WP_REST_Request $request ) {
		$design = Card_Summary_Config::resolve( $request['design'] );
		$picked = $request['card'] ? self::$models_v2->mv_creations->find_one( absint( $request['card'] ) ) : null;
		$post   = $picked && ! empty( $picked->canonical_post_id ) ? get_post( absint( $picked->canonical_post_id ) ) : null;
		if ( $post ) {
			self::use_post( $post->ID );
		}

		$card = null;
		if ( '' !== $request['sample'] ) {
			list( $type, $which ) = explode( '-', $request['sample'] );

			$card = self::sample_card( $type, $which );
		} elseif ( $post ) {
			$card = self::find_card( Creations_Jump_To_Recipe::find_cards( $post->post_content ) );
		}
		$found          = (bool) $card;
		$sample         = self::sample_card( $card ? $card['type'] : 'recipe', 'full' );
		$sample['jump'] = true;
		$card           = $card ? $card : $sample;
		$card['jump']   = self::can_jump( $card['type'] );

		$pieces = [];
		foreach ( array_keys( $design['pieces'] ) as $key ) {
			$piece          = self::piece( $key, $card, $design );
			$pieces[ $key ] = $piece ? $piece : self::piece( $key, $sample, $design );
			if ( ! $pieces[ $key ] ) {
				// Reviews or the Jump button are off for the whole site.
				$pieces[ $key ] = [
					'class' => 'cs-p',
					'html'  => esc_html( Card_Summary_Config::pieces()[ $key ]['label'] ),
				];
			}
			$pieces[ $key ]['empty'] = ! $piece;
		}

		$response = [
			'found'   => $found,
			'type'    => $card['type'],
			// Opens the preview page and nothing else: that page's ads and analytics can read its address.
			'nonce'   => wp_create_nonce( self::PREVIEW_ARG ),
			'section' => self::section_attributes( $design ),
			'pieces'  => $pieces,
			'css'     => self::card_css_urls(),
			'arrange' => Card_Summary_Styles::CSS,
		];
		wp_reset_postdata();

		return new \WP_REST_Response( $response, 200 );
	}

	/**
	 * Made-up cards to try a design with.
	 *
	 * @param string $type  recipe or diy.
	 * @param string $which full or sparse.
	 * @return array Same shape as find_card().
	 */
	private static function sample_card( $type, $which ) {
		$time   = static function ( $label, $minutes, $text ) {
			return [
				'label'   => $label,
				'html'    => esc_html( $text ),
				'seconds' => $minutes * 60,
			];
		};
		$detail = static function ( $label, $text ) {
			return [
				'label' => $label,
				'html'  => esc_html( $text ),
			];
		};
		$howto  = 'diy' === $type;
		$full   = 'full' === $which;

		$yield = $howto
			? $detail( __( 'Makes', 'mediavine-create' ), __( '2 shelves', 'mediavine-create' ) )
			: $detail( __( 'Yield', 'mediavine-create' ), $full ? __( '6 servings', 'mediavine-create' ) : __( '4 servings', 'mediavine-create' ) );
		$card  = [
			'id'     => 0,
			'type'   => $type,
			'title'  => '',
			'rating' => null,
			'review' => false,
			'facts'  => [
				'total' => $time( __( 'Total Time', 'mediavine-create' ), 25, __( '25 minutes', 'mediavine-create' ) ),
				'yield' => $yield,
			],
		];
		if ( ! $full ) {
			return $card;
		}

		$card['rating'] = [
			'average' => 4.6,
			'count'   => 27,
		];
		$card['review'] = (object) [
			'review_content' => __( 'This is my third time making this and it comes out perfect every single time.', 'mediavine-create' ),
			'author_name'    => __( 'Sam P.', 'mediavine-create' ),
		];
		$card['facts']  = [
			'prep'       => $time( __( 'Prep Time', 'mediavine-create' ), 30, __( '30 minutes', 'mediavine-create' ) ),
			'active'     => $time( $howto ? __( 'Active Time', 'mediavine-create' ) : __( 'Cook Time', 'mediavine-create' ), 45, __( '45 minutes', 'mediavine-create' ) ),
			'extra'      => $time( __( 'Additional Time', 'mediavine-create' ), 10, __( '10 minutes', 'mediavine-create' ) ),
			'total'      => $time( __( 'Total Time', 'mediavine-create' ), 85, __( '1 hour 25 minutes', 'mediavine-create' ) ),
			'yield'      => $yield,
			'cuisine'    => $howto
				? $detail( __( 'Project Type', 'mediavine-create' ), __( 'Woodworking', 'mediavine-create' ) )
				: $detail( __( 'Cuisine', 'mediavine-create' ), __( 'Italian', 'mediavine-create' ) ),
			'category'   => $detail( __( 'Category', 'mediavine-create' ), $howto ? __( 'Home Decor', 'mediavine-create' ) : __( 'Dinner', 'mediavine-create' ) ),
			'difficulty' => $detail( __( 'Difficulty', 'mediavine-create' ), __( 'Medium', 'mediavine-create' ) ),
			'cost'       => $detail( __( 'Estimated Cost', 'mediavine-create' ), $howto ? __( '$45', 'mediavine-create' ) : __( '$12', 'mediavine-create' ) ),
		];

		return $card;
	}

	/**
	 * Make a post the current one: the main-card choice and the card's own
	 * visibility rule read it. Follow with wp_reset_postdata().
	 *
	 * @param int $post_id Post ID.
	 */
	private static function use_post( $post_id ) {
		$GLOBALS['post'] = get_post( $post_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Reset by the caller.
		setup_postdata( $GLOBALS['post'] );
	}

	/**
	 * The card's stylesheets, for previews in the admin.
	 *
	 * @return string[]
	 */
	private static function card_css_urls() {
		$styles = wp_styles();
		$handle = 'mv-create-card_' . self::card_style();
		if ( ! isset( $styles->registered[ $handle ] ) ) {
			Creations_Views::get_instance()->register_styles();
		}

		$urls = [];
		foreach ( [ 'mv-create-card-base', $handle ] as $name ) {
			if ( isset( $styles->registered[ $name ] ) ) {
				$urls[] = esc_url_raw( add_query_arg( 'ver', $styles->registered[ $name ]->ver, $styles->registered[ $name ]->src ) );
			}
		}

		return $urls;
	}

	/**
	 * Whether an admin is viewing this page inside the settings editor.
	 *
	 * @return bool
	 */
	private static function is_preview() {
		return (bool) get_query_var( self::PREVIEW_ARG );
	}

	/**
	 * Open a real post for the settings editor, on an admin's signed link.
	 *
	 * The post has the theme around it and an empty slot where its summary goes;
	 * the editor fills the slot. It is the only page where the plan is not
	 * checked, and only for people who manage the site.
	 */
	public static function prepare_preview() {
		if ( empty( $_GET[ self::PREVIEW_ARG ] ) || empty( $_GET['_wpnonce'] ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_GET['_wpnonce'] ) ), self::PREVIEW_ARG ) ) {
			return;
		}

		set_query_var( self::PREVIEW_ARG, 1 );
		nocache_headers();
		add_filter( 'show_admin_bar', '__return_false' ); // phpcs:ignore WordPressVIPMinimum.UserExperience.AdminBarRemoval.RemovalDetected -- Only inside the settings editor's frame.
	}
}
