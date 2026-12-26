<?php
namespace Mediavine\Create;

use Mediavine\Settings;

/**
 * What the card summary shows and how it is arranged, saved as one setting that
 * recipes and How-Tos share.
 *
 * Like the conversion style, the setting holds a preset and only the changes
 * made to it: {"v":1,"preset":"ratings","changes":{"rows":[["rating","jump"]],
 * "frame":"card","align":"center","pieces":{"rating":{"text":"short"}}}}. Where
 * the summary goes ("place") and its button color ("button") sit beside the
 * preset, because another preset shouldn't change them.
 *
 * Reading is forgiving, so an old, damaged or hand-edited value never breaks a
 * post: unknown pieces and values are skipped and the preset fills the gaps.
 */
class Card_Summary_Config {

	const SETTING = 'mv_create_card_summary_design';
	const VERSION = 1;

	const DEFAULT_PRESET = 'ratings';

	/** Longest label a publisher can give a piece. */
	const MAX_LABEL = 40;

	const FRAMES = [ 'none', 'lines', 'card' ];
	const ALIGNS = [ 'left', 'center' ];

	/** The start of the post, under its title, or beside the photo it opens with: Card_Summary_Placement. */
	const PLACES = [ 'start', 'title', 'above', 'below' ];

	/**
	 * The presets. `line` runs every piece together, wrapping where it must; the others are rows.
	 */
	const PRESETS = [
		'ratings' => [
			'line'   => false,
			'frame'  => 'none',
			'align'  => 'left',
			'rows'   => [ [ 'rating', 'print', 'jump' ], [ 'total', 'yield', 'cuisine', 'difficulty' ] ],
			'pieces' => [],
		],
		'line'    => [
			'line'   => true,
			'frame'  => 'none',
			'align'  => 'left',
			'rows'   => [ [ 'rating', 'total', 'cuisine', 'jump' ] ],
			'pieces' => [
				'rating' => [ 'text' => 'short' ],
				'prep'   => [ 'format' => 'short' ],
				'active' => [ 'format' => 'short' ],
				'extra'  => [ 'format' => 'short' ],
				'total'  => [ 'format' => 'short' ],
				'jump'   => [ 'look' => 'link' ],
				'author' => [ 'photo' => 'hide' ],
			],
		],
		'readers' => [
			'line'   => false,
			'frame'  => 'none',
			'align'  => 'center',
			'rows'   => [ [ 'review' ], [ 'rating' ], [ 'total', 'yield', 'difficulty' ], [ 'jump' ] ],
			'pieces' => [],
		],
		'glance'  => [
			'line'   => false,
			'frame'  => 'card',
			'align'  => 'center',
			'rows'   => [ [ 'rating' ], [ 'prep', 'active', 'total', 'yield', 'cuisine', 'difficulty' ], [ 'jump', 'print' ] ],
			'pieces' => [ 'print' => [ 'look' => 'text' ] ],
		],
		'cook'    => [
			'line'   => false,
			'frame'  => 'lines',
			'align'  => 'left',
			'rows'   => [ [ 'author', 'jump' ], [ 'rating' ], [ 'total', 'yield', 'cuisine' ] ],
			'pieces' => [],
		],
		'bold'    => [
			'line'   => false,
			'frame'  => 'card',
			'align'  => 'left',
			'rows'   => [ [ 'rating', 'print', 'jump' ], [ 'total', 'yield', 'cuisine' ] ],
			'pieces' => [],
		],
	];

	/**
	 * The presets with their names, for the settings page and the block.
	 *
	 * @return array[]
	 */
	public static function presets() {
		$text = [
			'ratings' => [ __( 'Ratings first', 'mediavine-create' ), __( 'Stars lead, with the button beside them.', 'mediavine-create' ) ],
			'line'    => [ __( 'Simple', 'mediavine-create' ), __( 'The lightest touch, like a line under your byline.', 'mediavine-create' ) ],
			'readers' => [ __( 'Readers say', 'mediavine-create' ), __( 'Your featured review leads, with the rating behind it.', 'mediavine-create' ) ],
			'glance'  => [ __( 'At a glance', 'mediavine-create' ), __( 'Every time and detail, in the card\'s own box.', 'mediavine-create' ) ],
			'cook'    => [ __( 'Meet the author', 'mediavine-create' ), __( 'You come first. Best if your theme doesn\'t show the author.', 'mediavine-create' ) ],
			'bold'    => [ __( 'Bold card', 'mediavine-create' ), __( 'A framed panel that matches your card.', 'mediavine-create' ) ],
		];

		$presets = [];
		foreach ( self::PRESETS as $key => $preset ) {
			$presets[] = array_merge(
				[
					'value'       => $key,
					'label'       => $text[ $key ][0],
					'description' => $text[ $key ][1],
				],
				$preset
			);
		}

		return $presets;
	}

	/**
	 * Every piece a summary can hold and what can be changed about it.
	 *
	 * `kind` decides which pieces share a row, see normalize_rows(). An option
	 * without `values` is a line of text; its default is the card's own, or
	 * `default`. `help` is a line shown below it.
	 * `howto_label` is the piece's name on How-Tos, where that differs.
	 *
	 * @return array[] Keyed by piece.
	 */
	public static function pieces() {
		// The same design serves both card types, but "Cook time" or "Serves" rarely suits both.
		$labels = [
			'label'       => [ 'label' => __( 'Label on recipes', 'mediavine-create' ) ],
			'howto_label' => [ 'label' => __( 'Label on How-Tos', 'mediavine-create' ) ],
		];
		$format = [
			'label'  => __( 'Format', 'mediavine-create' ),
			'values' => [
				'long'  => __( '1 hour 15 minutes', 'mediavine-create' ),
				'short' => __( '1h 15m', 'mediavine-create' ),
			],
		];
		$shown  = [
			'show' => __( 'Show', 'mediavine-create' ),
			'hide' => __( 'Hide', 'mediavine-create' ),
		];
		$detail = static function ( $name, $howto_name = '' ) use ( $labels ) {
			return array_filter(
				[
					'label'       => $name,
					'howto_label' => $howto_name,
					'kind'        => 'fact',
					'options'     => $labels,
				]
			);
		};
		$time   = static function ( $name, $howto_name = '' ) use ( $detail, $format ) {
			$piece                      = $detail( $name, $howto_name );
			$piece['options']['format'] = $format;

			return $piece;
		};

		return [
			'rating'     => [
				'label'   => __( 'Rating', 'mediavine-create' ),
				'kind'    => 'text',
				'options' => [
					'text' => [
						'label'  => __( 'Beside the stars', 'mediavine-create' ),
						'values' => [
							'full'  => __( '4.6 Stars (27 Reviews)', 'mediavine-create' ),
							'short' => __( '4.6 (27)', 'mediavine-create' ),
							'none'  => __( 'Nothing', 'mediavine-create' ),
						],
					],
				],
			],
			'jump'       => [
				'label'   => __( 'Jump Button', 'mediavine-create' ),
				'kind'    => 'action',
				'options' => $labels + [
					'look' => [
						'label'  => __( 'Style', 'mediavine-create' ),
						'values' => [
							'button' => __( 'Button', 'mediavine-create' ),
							'link'   => __( 'Link', 'mediavine-create' ),
						],
					],
				],
			],
			'print'      => [
				'label'   => __( 'Print', 'mediavine-create' ),
				'kind'    => 'action',
				'options' => [
					'look' => [
						'label'  => __( 'Style', 'mediavine-create' ),
						'values' => [
							'icon' => __( 'Icon', 'mediavine-create' ),
							'text' => __( 'Icon and word', 'mediavine-create' ),
						],
					],
				],
			],
			'favorite'   => [
				'label'   => __( 'Add to Favorites on Google', 'mediavine-create' ),
				'kind'    => 'action',
				'options' => [
					'label' => [
						'label'   => __( 'Label', 'mediavine-create' ),
						'default' => __( 'Add to favorites on Google', 'mediavine-create' ),
						'help'    => __( 'Google recommends its own wording, “Add to favorites”.', 'mediavine-create' ),
					],
				],
			],
			'pin'        => [
				'label'   => __( 'Pin', 'mediavine-create' ),
				'kind'    => 'action',
				'options' => [
					'look' => [
						'label'  => __( 'Style', 'mediavine-create' ),
						'values' => [
							'icon' => __( 'Icon', 'mediavine-create' ),
							'text' => __( 'Icon and word', 'mediavine-create' ),
						],
					],
				],
			],
			'share'      => [
				'label'   => __( 'Share', 'mediavine-create' ),
				'kind'    => 'action',
				'options' => [
					'facebook' => [
						'label'  => 'Facebook',
						'values' => $shown,
					],
					'email'    => [
						'label'  => __( 'Email', 'mediavine-create' ),
						'values' => $shown,
					],
					'x'        => [
						'label'  => 'X',
						'values' => array_reverse( $shown ),
					],
				],
			],
			'total'      => $time( __( 'Total Time', 'mediavine-create' ) ),
			'prep'       => $time( __( 'Prep Time', 'mediavine-create' ) ),
			'active'     => $time( __( 'Cook Time', 'mediavine-create' ), __( 'Active Time', 'mediavine-create' ) ),
			'extra'      => $time( __( 'Additional Time', 'mediavine-create' ) ),
			'yield'      => $detail( __( 'Yield', 'mediavine-create' ), __( 'Makes', 'mediavine-create' ) ),
			'cuisine'    => $detail( __( 'Cuisine', 'mediavine-create' ), __( 'Project Type', 'mediavine-create' ) ),
			'category'   => $detail( __( 'Category', 'mediavine-create' ) ),
			'difficulty' => $detail( __( 'Difficulty', 'mediavine-create' ) ),
			'cost'       => $detail( __( 'Estimated Cost', 'mediavine-create' ) ),
			'review'     => [
				'label'   => __( 'Featured Review', 'mediavine-create' ),
				'kind'    => 'quote',
				'options' => [
					'name' => [
						'label'  => __( 'Reader\'s name', 'mediavine-create' ),
						'values' => $shown,
					],
				],
			],
			'author'     => [
				'label'   => __( 'Author', 'mediavine-create' ),
				'kind'    => 'text',
				'options' => [
					'photo' => [
						'label'  => __( 'Photo', 'mediavine-create' ),
						'values' => $shown,
					],
					'date'  => [
						'label'  => __( 'Date', 'mediavine-create' ),
						'values' => $shown,
					],
				],
			],
		];
	}

	/**
	 * Clean a submitted value for saving: the preset and only what differs from it.
	 *
	 * @param mixed $raw JSON string or array.
	 * @return string JSON, or '' for the default preset unchanged.
	 */
	public static function sanitize( $raw ) {
		$raw    = self::decode( $raw );
		$design = self::resolve( $raw );
		$preset = self::resolve( [ 'preset' => $design['preset'] ] );

		$changes = [];
		foreach ( [ 'rows', 'frame', 'align' ] as $key ) {
			if ( $design[ $key ] !== $preset[ $key ] ) {
				$changes[ $key ] = $design[ $key ];
			}
		}
		foreach ( $design['pieces'] as $piece => $options ) {
			$changed = array_diff_assoc( $options, $preset['pieces'][ $piece ] );
			if ( $changed ) {
				$changes['pieces'][ $piece ] = $changed;
			}
		}
		$apart = array_filter(
			[
				'place'  => 'start' === $design['place'] ? '' : $design['place'],
				'button' => $design['button'],
			]
		);
		if ( ! $changes && ! $apart && self::DEFAULT_PRESET === $design['preset'] ) {
			return '';
		}

		return (string) wp_json_encode(
			array_merge(
				[
					'v'      => self::VERSION,
					'preset' => $design['preset'],
				],
				$apart,
				[ 'changes' => (object) $changes ]
			),
			JSON_UNESCAPED_UNICODE
		);
	}

	/**
	 * The site's design, ready to draw.
	 *
	 * @param string $preset A preset to use instead of the site's design, in the site's button color.
	 * @return array See resolve().
	 */
	public static function current( $preset = '' ) {
		$site = self::resolve( Settings::get_setting( self::SETTING, '' ) );
		if ( is_string( $preset ) && isset( self::PRESETS[ $preset ] ) ) {
			return array_merge( self::resolve( [ 'preset' => $preset ] ), [ 'button' => $site['button'] ] );
		}

		return $site;
	}

	/**
	 * Fill a saved value in from its preset.
	 *
	 * @param mixed $raw JSON string or array.
	 * @return array `preset`, `line`, `frame`, `align`, `place`, `button` ('' or #rrggbb), `rows` and every piece's options in `pieces`.
	 */
	public static function resolve( $raw ) {
		$raw     = self::decode( $raw );
		$key     = isset( $raw['preset'] ) && is_string( $raw['preset'] ) && isset( self::PRESETS[ $raw['preset'] ] ) ? $raw['preset'] : self::DEFAULT_PRESET;
		$preset  = self::PRESETS[ $key ];
		$changes = isset( $raw['changes'] ) && is_array( $raw['changes'] ) ? $raw['changes'] : [];

		$rows   = isset( $changes['rows'] ) ? self::normalize_rows( $changes['rows'], $preset['line'] ) : [];
		$design = [
			'preset' => $key,
			'line'   => $preset['line'],
			'frame'  => isset( $changes['frame'] ) && in_array( $changes['frame'], self::FRAMES, true ) ? $changes['frame'] : $preset['frame'],
			'align'  => isset( $changes['align'] ) && in_array( $changes['align'], self::ALIGNS, true ) ? $changes['align'] : $preset['align'],
			'place'  => isset( $raw['place'] ) && in_array( $raw['place'], self::PLACES, true ) ? $raw['place'] : 'start',
			'button' => isset( $raw['button'] ) && is_string( $raw['button'] ) && preg_match( '/^#[0-9a-f]{6}$/i', $raw['button'] ) ? strtolower( $raw['button'] ) : '',
			'rows'   => $rows ? $rows : $preset['rows'],
			'pieces' => [],
		];

		foreach ( self::pieces() as $piece => $definition ) {
			foreach ( $definition['options'] as $option => $info ) {
				$value = isset( $changes['pieces'][ $piece ][ $option ] ) ? $changes['pieces'][ $piece ][ $option ] : null;
				if ( ! isset( $info['values'] ) ) {
					$design['pieces'][ $piece ][ $option ] = is_string( $value ) ? self::label( $value ) : '';
					continue;
				}
				if ( ! is_string( $value ) || ! isset( $info['values'][ $value ] ) ) {
					$value = isset( $preset['pieces'][ $piece ][ $option ] ) ? $preset['pieces'][ $piece ][ $option ] : key( $info['values'] );
				}
				$design['pieces'][ $piece ][ $option ] = $value;
			}
		}

		return $design;
	}

	/**
	 * Keep only arrangements that look right on any screen.
	 *
	 * A row holds either facts, or the rating and author, then any buttons. A
	 * review gets its own row. Anything else is moved to the next row, not lost.
	 * Unknown and repeated pieces are dropped. The editor offers only places
	 * these rules allow (summaryDesign.ts).
	 *
	 * @param mixed $rows Lists of piece keys.
	 * @param bool  $line One line: everything but the review, in any order.
	 * @return array[] Rows, or [] when nothing usable is left.
	 */
	public static function normalize_rows( $rows, $line ) {
		$pieces = self::pieces();
		$seen   = [];
		$out    = [];
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$content = [];
			$actions = [];
			$kind    = '';
			foreach ( is_array( $row ) ? $row : [] as $piece ) {
				if ( ! is_string( $piece ) || ! isset( $pieces[ $piece ] ) || isset( $seen[ $piece ] ) ) {
					continue;
				}
				$its_kind = $pieces[ $piece ]['kind'];
				if ( $line ) {
					if ( 'quote' !== $its_kind ) {
						$content[]      = $piece;
						$seen[ $piece ] = true;
					}
					continue;
				}
				$seen[ $piece ] = true;
				if ( 'action' === $its_kind ) {
					$actions[] = $piece;
					continue;
				}
				if ( $content && ( $kind !== $its_kind || 'quote' === $kind ) ) {
					$out[]   = $content;
					$content = [];
				}
				$content[] = $piece;
				$kind      = $its_kind;
			}
			if ( 'quote' === $kind && $actions ) {
				$out[]   = $content;
				$content = [];
			}
			$out[] = array_merge( $content, $actions );
		}
		$out = array_values( array_filter( $out ) );

		return $line && $out ? [ array_merge( ...$out ) ] : $out;
	}

	/**
	 * A publisher's own label: plain text, one line, short.
	 *
	 * @param string $label Label.
	 * @return string
	 */
	private static function label( $label ) {
		$label = str_replace( '\\', '', sanitize_text_field( $label ) );

		return trim( function_exists( 'mb_substr' ) ? mb_substr( $label, 0, self::MAX_LABEL ) : substr( $label, 0, self::MAX_LABEL ) );
	}

	/**
	 * Read a stored or submitted value.
	 *
	 * @param mixed $raw JSON string or array.
	 * @return array
	 */
	private static function decode( $raw ) {
		if ( is_string( $raw ) ) {
			$raw = json_decode( $raw, true );
		}

		return is_array( $raw ) ? $raw : [];
	}
}
