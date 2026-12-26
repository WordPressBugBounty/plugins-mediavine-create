<?php
namespace Mediavine\Create;

/**
 * How step names, tips and linked words in a card's instructions are shown.
 *
 * Each Card Appearance choice becomes one class on the card
 * (`mv-create-step-names-runin`, `mv-create-step-supplies-pill`, …); the
 * markup is the same for every choice, so a theme only needs CSS per option.
 */
class Creations_Views_Step_Display {

	/**
	 * Setting suffix => [ allowed values, default ].
	 *
	 * @var array<string,array{0:string[],1:string}>
	 */
	const OPTIONS = [
		'step_names'          => [ [ 'hidden', 'runin', 'eyebrow', 'line' ], 'runin' ],
		'step_tips'           => [ [ 'hidden', 'muted', 'rule', 'box', 'italic' ], 'rule' ],
		'step_products'       => [ [ 'hidden', 'underline', 'ext', 'tag' ], 'ext' ],
		'step_supplies'       => [ [ 'hidden', 'bold', 'hover', 'paren', 'pill', 'mark', 'uses' ], 'pill' ],
		'step_tips_color'     => [ [ 'neutral', 'primary', 'secondary' ], 'neutral' ],
		'step_supplies_color' => [ [ 'gold', 'primary', 'secondary' ], 'primary' ],
	];

	/**
	 * Values used instead of the defaults on plans without advanced steps.
	 *
	 * Any plan can name a step in the classic editor, and before step display
	 * those names only fed the recipe schema. Keeping them hidden there means
	 * existing cards don't suddenly show text the publisher can't turn off.
	 * Mirrored by LOCKED_STEP_VALUES in the admin's CardDisplayPanel.
	 *
	 * @var array<string,string>
	 */
	const LOCKED = [
		'step_names' => 'hidden',
	];

	/**
	 * Linked supplies of the card whose instructions are rendering, keyed by uid.
	 *
	 * @var array<string,array{id:int,amount:string,text:string}>|null
	 */
	private static $supplies = null;

	/**
	 * Saved value of a step-display setting, or its locked value (LOCKED, else
	 * the default) when the plan doesn't include advanced steps.
	 *
	 * @param string $suffix  Setting slug after the settings group.
	 * @param string $default Default value.
	 * @return mixed
	 */
	private static function saved( $suffix, $default ) {
		if ( ! GateKeeper::can_access( GateKeeper::FEATURE_ADVANCED_STEPS ) ) {
			return isset( self::LOCKED[ $suffix ] ) ? self::LOCKED[ $suffix ] : $default;
		}
		return \Mediavine\Settings::get_setting( Plugin::$settings_group . '_' . $suffix, $default );
	}

	/**
	 * Current value of one of the OPTIONS settings, falling back to its default.
	 *
	 * @param string $key Key of self::OPTIONS.
	 * @return string
	 */
	public static function get_option( $key ) {
		list( $allowed, $default ) = self::OPTIONS[ $key ];
		$value                     = self::saved( $key, $default );
		return in_array( $value, $allowed, true ) ? $value : $default;
	}

	/**
	 * Card classes for the current choices.
	 *
	 * @return string[]
	 */
	public static function card_classes() {
		$classes = [];
		foreach ( array_keys( self::OPTIONS ) as $key ) {
			$classes[] = 'mv-create-' . str_replace( '_', '-', $key ) . '-' . self::get_option( $key );
		}
		return $classes;
	}

	/**
	 * Strings shown after a run-in step name, by saved key.
	 *
	 * @return array<string,string>
	 */
	public static function separators() {
		return [
			'colon'  => ':',
			'period' => '.',
			'dash'   => ' –',
			'none'   => '',
		];
	}

	/**
	 * Characters shown after a run-in step name (default ":"), safe for a CSS string.
	 *
	 * The saved choice is a key (unknown keys read as the colon). Developers can
	 * change the result with `cre_create_step_name_separator`; whatever comes
	 * back is stripped of characters that could leave the CSS string and cut to
	 * 5 characters.
	 *
	 * @return string
	 */
	public static function step_name_separator() {
		$key = self::saved( 'step_name_separator', 'colon' );
		$all = self::separators();
		$key = is_string( $key ) && isset( $all[ $key ] ) ? $key : 'colon';

		/**
		 * Filters the text shown after a run-in step name.
		 *
		 * @param string $separator Text for the chosen option (":" by default).
		 * @param string $key       Chosen option: colon, period, dash or none.
		 */
		$separator = apply_filters( 'cre_create_step_name_separator', $all[ $key ], $key );
		if ( ! is_string( $separator ) ) {
			return ':';
		}
		// Output safety: the value lands inside a CSS string.
		$separator = preg_replace( '/["\'\\\\<>{};]|[\x00-\x1F\x7F]/u', '', $separator );
		return null === $separator ? ':' : mb_substr( rtrim( $separator ), 0, 5 );
	}

	/**
	 * Label text before a step's ingredient line, by saved key.
	 *
	 * @return array<string,string>
	 */
	public static function supply_labels() {
		return [
			'for_step' => __( 'For this step', 'mediavine-create' ),
			'need'     => __( "You'll need", 'mediavine-create' ),
			'uses'     => __( 'Uses', 'mediavine-create' ),
			'none'     => '',
		];
	}

	/**
	 * Label before a step's ingredient line ("For this step"). Empty means no label.
	 *
	 * Developers can change it with `cre_create_step_supplies_label`.
	 *
	 * @return string
	 */
	public static function ingredient_line_label() {
		$key = self::saved( 'step_supplies_label', 'for_step' );
		$all = self::supply_labels();
		$key = is_string( $key ) && isset( $all[ $key ] ) ? $key : 'for_step';

		/**
		 * Filters the label shown before a step's supply line.
		 *
		 * @param string $label Text for the chosen option ("For this step" by default).
		 * @param string $key   Chosen option: for_step, need, uses or none.
		 */
		$label = apply_filters( 'cre_create_step_supplies_label', $all[ $key ], $key );
		return is_string( $label ) ? trim( $label ) : '';
	}

	/**
	 * Turn `[mv_schema_meta name="…"]` step names into a visible name span.
	 *
	 * JSON-LD reads the shortcode from the stored instructions, so this only
	 * changes what readers see.
	 *
	 * @param string $html Instruction HTML with shortcodes.
	 * @return string
	 */
	public static function render_step_names( $html ) {
		if ( ! is_string( $html ) || false === strpos( $html, '[mv_schema_meta' ) ) {
			return (string) $html;
		}

		$rendered = preg_replace_callback(
			'/' . get_shortcode_regex( [ 'mv_schema_meta' ] ) . '/s',
			function ( $m ) {
				// [[mv_schema_meta]] is an escaped shortcode: leave it whole so do_shortcode() prints the literal text.
				if ( '[' === $m[1] && ']' === $m[6] ) {
					return $m[0];
				}
				$atts = shortcode_parse_atts( $m[3] );
				$name = is_array( $atts ) && isset( $atts['name'] ) ? trim( html_entity_decode( (string) $atts['name'], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) : '';
				if ( '' === $name ) {
					return '';
				}
				// A name already ending in punctuation doesn't get the run-in style's added period.
				$class = preg_match( '/[.!?:;\x{2026}]$/u', $name ) ? 'mv-create-step-name mv-create-step-name-punct' : 'mv-create-step-name';
				return '<span class="' . $class . '">' . esc_html( $name ) . '</span> ';
			},
			$html
		);

		// A regex failure (backtrack limit on huge input) returns null: keep the instructions.
		return null === $rendered ? $html : $rendered;
	}

	/**
	 * Make a card's supplies available to `[cre_supply]` while its instructions render.
	 *
	 * @param array $creation Published card data.
	 */
	public static function begin( $creation ) {
		self::$supplies = [];
		foreach ( [ 'ingredients', 'materials', 'tools' ] as $field ) {
			if ( empty( $creation[ $field ] ) || ! is_array( $creation[ $field ] ) ) {
				continue;
			}
			foreach ( $creation[ $field ] as $group ) {
				foreach ( (array) $group as $supply ) {
					$supply = (array) $supply;
					$uid    = isset( $supply['uid'] ) ? (string) $supply['uid'] : '';
					if ( ! Supplies::is_valid_uid( $uid ) || isset( self::$supplies[ $uid ] ) ) {
						continue;
					}
					self::$supplies[ $uid ] = [
						'id'     => isset( $supply['id'] ) ? (int) $supply['id'] : 0,
						'amount' => self::amount_text( $supply ),
						'text'   => self::supply_text( $supply ),
					];
				}
			}
		}
	}

	/**
	 * A supply's line as plain text. A linked supply marks its link words with
	 * brackets ("2 tsp [vanilla extract]", see Creations_Views::render_supply_link());
	 * readers see the words without them.
	 *
	 * @param array $supply Supply row.
	 * @return string
	 */
	public static function supply_text( $supply ) {
		$text = isset( $supply['original_text'] ) ? (string) $supply['original_text'] : '';
		if ( ! empty( $supply['link'] ) && preg_match( '/([^[]*?)\[(.*)\](.*)/', $text, $m ) ) {
			$text = $m[1] . $m[2] . $m[3];
		}
		return trim( wp_strip_all_tags( $text ) );
	}

	/**
	 * Forget the card set by begin().
	 */
	public static function end() {
		self::$supplies = null;
	}

	/**
	 * A supply's amount as readers see it: "1 cup", "2–3 tbsp".
	 *
	 * The line's own text wins over the amount / unit columns when it starts with an amount and a
	 * known unit, as in unit conversion: old imports saved columns that don't match their text.
	 *
	 * @param array $supply Supply row.
	 * @return string
	 */
	public static function amount_text( $supply ) {
		$amount = isset( $supply['amount'] ) ? trim( (string) $supply['amount'] ) : '';
		$max    = isset( $supply['max_amount'] ) ? trim( (string) $supply['max_amount'] ) : '';
		$unit   = isset( $supply['unit'] ) ? trim( (string) $supply['unit'] ) : '';

		$conversion = Unit_Conversion::get_instance();
		// A row tagged as all item has no separate amount to show.
		$parsed = $conversion->is_excluded_from_conversion( $supply )
			? null
			: $conversion->read_amount_unit( self::supply_text( $supply ) );

		// When the columns agree with the text, show them: they keep the author's "½".
		if ( $parsed && ( $unit !== $parsed['unit'] || $conversion->normalize_amount( $amount ) !== $parsed['amount'] || $conversion->normalize_amount( $max ) !== (string) $parsed['max_amount'] ) ) {
			$amount = $parsed['amount'];
			$max    = (string) $parsed['max_amount'];
			$unit   = $parsed['unit'];
		}

		if ( '' === $amount ) {
			return '';
		}
		if ( '' !== $max && $max !== $amount ) {
			$amount .= '–' . $max;
		}
		return trim( $amount . ' ' . $unit );
	}

	/**
	 * Look up a supply of the rendering card by uid.
	 *
	 * @param string $uid Supply uid.
	 * @return array{id:int,amount:string,text:string}|null
	 */
	public static function get_supply( $uid ) {
		if ( null === self::$supplies || ! is_string( $uid ) || ! isset( self::$supplies[ $uid ] ) ) {
			return null;
		}
		return self::$supplies[ $uid ];
	}

	/**
	 * Add a line listing each step's linked ingredients ("For this step: 1 cup
	 * butter, softened · …") at the end of the step. Only used when the
	 * ingredient display is "uses"; runs before shortcodes expand.
	 *
	 * @param string $html Instruction HTML with shortcodes.
	 * @return string
	 */
	public static function add_ingredient_lines( $html ) {
		if ( null === self::$supplies || ! is_string( $html ) || false === strpos( $html, '[cre_supply' ) ) {
			return (string) $html;
		}

		$label = self::ingredient_line_label();

		// Innermost list items only: a step holding a nested list gets the line on the nested items.
		// Possessive, so a step of any length matches without backtracking (no PCRE/JIT limits).
		$rendered = preg_replace_callback(
			'/(<li\b[^>]*>)((?:[^<]++|<(?!\/?li\b))*+)(<\/li>)/i',
			function ( $m ) use ( $label ) {
				if ( ! preg_match_all( '/(?<!\[)\[cre_supply\s+id=["\']?([A-Za-z0-9_-]{1,16})/', $m[2], $ids ) ) {
					return $m[0];
				}
				$lines = [];
				foreach ( array_unique( $ids[1] ) as $uid ) {
					$supply = self::get_supply( $uid );
					if ( $supply && '' !== $supply['text'] ) {
						$lines[] = esc_html( $supply['text'] );
					}
				}
				if ( ! $lines ) {
					return $m[0];
				}
				$line = '<span class="mv-create-step-uses">'
					. ( '' !== $label ? '<span class="mv-create-step-uses-label">' . esc_html( $label ) . '</span> ' : '' )
					. implode( ' <span aria-hidden="true">·</span> ', $lines )
					. '</span>';
				return $m[1] . $m[2] . $line . $m[3];
			},
			$html
		);

		// A regex failure (backtrack limit on huge input) returns null: keep the instructions.
		return null === $rendered ? $html : $rendered;
	}
}
