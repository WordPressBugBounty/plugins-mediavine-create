<?php

namespace Mediavine\Create\Importers\Helpers;

/**
 * Finds recipe cards in raw post content, by exact position and exact id.
 *
 * The importers swap only the bytes this returns, so everything else in the
 * post stays as it was. Anything it can't read with certainty comes back with a
 * `problem`, and callers must then leave the post alone.
 */
class Embed_Locator {

	/**
	 * How each plugin writes its cards.
	 *
	 * @var array
	 */
	private static $formats = [
		'recipe_maker' => [
			'block'     => 'wp-recipe-maker/recipe',
			'shortcode' => 'wprm-recipe',
			'attribute' => 'id',
			'marker'    => true,
			'needles'   => [ 'wprm', 'wp-recipe-maker/recipe' ], // Older blocks only have their name and an id.
			'widget'    => 'wprm_recipe_id',
		],
		'tasty'        => [
			'block'     => 'wp-tasty/tasty-recipe',
			'shortcode' => 'tasty-recipe',
			'attribute' => 'id',
			'marker'    => false,
			'needles'   => [ 'tasty-recipe' ],
			'widget'    => 'recipe_id',
		],
		'create'       => [
			'block'     => 'mv/recipe',
			'shortcode' => 'mv_create',
			'attribute' => 'key',
			'marker'    => false,
			'needles'   => [ 'mv_create' ],
		],
	];

	const MARKER_START = '/<!--WPRM Recipe (\d+)-->/';
	const MARKER_END   = '<!--End WPRM Recipe-->';

	/**
	 * Whether this class knows how a plugin writes its cards.
	 *
	 * @param string $format Importer slug, or 'create'.
	 * @return bool
	 */
	public static function supports( $format ) {
		return isset( self::$formats[ $format ] );
	}

	/**
	 * Every post holding one of these cards contains one of these, to narrow a database search.
	 *
	 * @param string $format Importer slug, or 'create'.
	 * @return string[]
	 */
	public static function needles( $format ) {
		return self::$formats[ $format ]['needles'];
	}

	/**
	 * Recipes a page builder's saved layout holds, as shortcodes or as the plugin's own Elementor widget.
	 *
	 * @param string $layout Layout data, however the builder stores it.
	 * @param string $format Importer slug.
	 * @return int[]
	 */
	public static function ids_in_layout( $layout, $format ) {
		$rules = self::$formats[ $format ];
		$quote = '(?:&quot;|[^\w\]])*';
		$ways  = [
			'\[' . preg_quote( $rules['shortcode'], '/' ) . '(?![\w-])[^\]]*?\bid\s*=' . $quote . '(\d+)',
			'\b' . $rules['widget'] . $quote . ':' . $quote . '(\d+)',
			'<!--WPRM Recipe (\d+)-->',
		];
		$ids   = [];
		foreach ( $rules['marker'] ? $ways : array_slice( $ways, 0, 2 ) as $way ) {
			self::match_all( '/' . $way . '/', $layout, $matches, PREG_PATTERN_ORDER );
			$ids = array_merge( $ids, array_map( 'intval', $matches[1] ) );
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * The shortcode a plugin registers for its cards.
	 *
	 * @param string $format Importer slug, or 'create'.
	 * @return string
	 */
	public static function shortcode( $format ) {
		return self::$formats[ $format ]['shortcode'];
	}

	/**
	 * Which recipe a card's shortcode, or the start of its block, points to.
	 *
	 * @param string $text Shortcode, or block name and settings.
	 * @return array|null source and id, or null when it's another plugin's card.
	 */
	public static function identify( $text ) {
		foreach ( self::$formats as $format => $rules ) {
			if ( 'create' === $format ) {
				continue;
			}
			$start = '(?:\[' . preg_quote( $rules['shortcode'], '/' ) . '|(?:<!--\s+wp:)?' . preg_quote( $rules['block'], '/' ) . ')';
			if ( preg_match( '/^\s*' . $start . '(?![\w-])(.*)$/s', (string) $text, $matches ) ) {
				$id = preg_match( '/\bid["\']?\s*[=:]\s*["\']?(\d+)/', $matches[1], $found ) ? (int) $found[1] : 0;
				return [
					'source' => $format,
					'id'     => $id,
				];
			}
		}
		return null;
	}

	/**
	 * Find every card, in the order they appear.
	 *
	 * @param string $content Raw post content.
	 * @param string $format  Importer slug, or 'create'.
	 * @return array[] {
	 *     @type int    $start   Byte offset.
	 *     @type int    $length  Length in bytes.
	 *     @type int    $id      Recipe or card id. 0 when it can't be read.
	 *     @type bool   $block   Whether the card is a whole block, so a block can take its place.
	 *     @type string $problem Empty, or why the card can't be replaced safely.
	 * }
	 * @throws \RuntimeException When the content can't be searched.
	 */
	public static function find( $content, $format ) {
		$content = (string) $content;
		if ( ! self::supports( $format ) || str_ireplace( self::needles( $format ), '', $content ) === $content ) {
			return [];
		}

		$rules      = self::$formats[ $format ];
		$delimiters = self::block_delimiters( $content );

		$found = self::find_blocks( $content, $rules, $delimiters );
		if ( $rules['marker'] ) {
			$found = array_merge( $found, self::find_markers( $content, $found ) );
		}
		$found = array_merge( $found, self::find_shortcodes( $content, $rules, $found, $delimiters ) );

		usort(
			$found,
			function ( $a, $b ) {
				return $a['start'] <=> $b['start'];
			}
		);

		return $found;
	}

	/**
	 * Every block delimiter comment, with its position.
	 *
	 * @param string $content Raw post content.
	 * @return array[] start, length, type (opener|closer|void), name, attrs.
	 */
	private static function block_delimiters( $content ) {
		if ( ! class_exists( 'WP_Block_Parser' ) || false === strpos( $content, '<!-- ' ) ) {
			return [];
		}

		$parser           = new \WP_Block_Parser();
		$parser->document = $content;
		$parser->offset   = 0;
		$types            = [
			'block-opener' => 'opener',
			'block-closer' => 'closer',
			'void-block'   => 'void',
		];
		$delimiters       = [];

		while ( true ) {
			list( $type, $name, $attrs, $start, $length ) = $parser->next_token();
			if ( ! isset( $types[ $type ] ) ) {
				break;
			}
			$delimiters[]   = [
				'start'  => $start,
				'length' => $length,
				'type'   => $types[ $type ],
				'name'   => $name,
				'attrs'  => (array) $attrs,
			];
			$parser->offset = $start + $length;
		}

		return $delimiters;
	}

	/**
	 * Find the plugin's own blocks.
	 *
	 * @param string $content    Raw post content.
	 * @param array  $rules      Format rules.
	 * @param array  $delimiters Block delimiters.
	 * @return array[]
	 */
	private static function find_blocks( $content, $rules, $delimiters ) {
		$found = [];
		$count = count( $delimiters );

		for ( $i = 0; $i < $count; $i++ ) {
			$open = $delimiters[ $i ];
			if ( $open['name'] !== $rules['block'] || 'closer' === $open['type'] ) {
				continue;
			}

			$id = isset( $open['attrs']['id'] ) ? self::to_id( $open['attrs']['id'] ) : 0;
			if ( 'void' === $open['type'] ) {
				$found[] = self::embed( $open['start'], $open['length'], $id, true );
				continue;
			}

			// A card block holds no other blocks, so its closer has to come next.
			$close = isset( $delimiters[ $i + 1 ] ) ? $delimiters[ $i + 1 ] : null;
			if ( ! $close || 'closer' !== $close['type'] || $close['name'] !== $rules['block'] ) {
				$found[] = self::embed( $open['start'], $open['length'], $id, true, 'unclosed' );
				continue;
			}

			$inner_start = $open['start'] + $open['length'];
			$inner       = substr( $content, $inner_start, $close['start'] - $inner_start );
			$problem     = self::check_block_content( $inner, $rules, $id );
			$found[]     = self::embed( $open['start'], $close['start'] + $close['length'] - $open['start'], $id, true, $problem );
			$i++;
		}

		return $found;
	}

	/**
	 * Check that a card block holds its own card and nothing else.
	 *
	 * @param string $inner Content between the block's delimiters.
	 * @param array  $rules Format rules.
	 * @param int    $id    Id from the block's settings. Filled in from the content when missing.
	 * @return string Problem, or empty.
	 */
	private static function check_block_content( $inner, $rules, &$id ) {
		$cards = $rules['marker'] ? self::find_markers( $inner, [] ) : [];
		$cards = array_merge( $cards, self::find_shortcodes( $inner, $rules, $cards, [] ) );

		usort(
			$cards,
			function ( $a, $b ) {
				return $b['start'] <=> $a['start'];
			}
		);

		foreach ( $cards as $card ) {
			if ( $card['problem'] ) {
				return $card['problem'];
			}
			if ( ! $id ) {
				$id = $card['id'];
			}
			if ( $card['id'] !== $id ) {
				return 'two_ids';
			}
			$inner = substr_replace( $inner, '', $card['start'], $card['length'] );
		}

		return self::has_content( $inner ) ? 'mixed' : '';
	}

	/**
	 * Whether HTML holds anything a reader would miss. Empty wrappers don't count.
	 *
	 * @param string $html HTML.
	 * @return bool
	 */
	private static function has_content( $html ) {
		$html = preg_replace( '#</?(?:div|p|span|br)\b[^>]*>#i', '', $html );
		return '' !== trim( str_replace( '&nbsp;', '', $html ) );
	}

	/**
	 * Find the HTML copies WP Recipe Maker saves between its two marker comments.
	 *
	 * @param string $content Raw post content.
	 * @param array  $claimed Cards already found.
	 * @return array[]
	 */
	private static function find_markers( $content, $claimed ) {
		$found = [];
		if ( ! self::match_all( self::MARKER_START, $content, $matches, PREG_OFFSET_CAPTURE ) ) {
			return $found;
		}

		foreach ( $matches[0] as $i => $match ) {
			list( $text, $start ) = $match;
			if ( self::inside( $start, $claimed ) ) {
				continue;
			}

			$id   = self::to_id( $matches[1][ $i ][0] );
			$from = $start + strlen( $text );
			$end  = strpos( $content, self::MARKER_END, $from );
			$next = isset( $matches[0][ $i + 1 ] ) ? $matches[0][ $i + 1 ][1] : null;

			if ( false === $end || ( null !== $next && $next < $end ) ) {
				$found[] = self::embed( $start, strlen( $text ), $id, false, 'unclosed' );
				continue;
			}

			$body    = substr( $content, $from, $end - $from );
			$problem = preg_match( '#<!--\s+/?wp:#', $body ) ? 'mixed' : '';
			$found[] = self::embed( $start, $end + strlen( self::MARKER_END ) - $start, $id, false, $problem );
		}

		return $found;
	}

	/**
	 * Find shortcodes outside the cards already found.
	 *
	 * @param string $content    Raw post content.
	 * @param array  $rules      Format rules.
	 * @param array  $claimed    Cards already found.
	 * @param array  $delimiters Block delimiters.
	 * @return array[]
	 */
	private static function find_shortcodes( $content, $rules, $claimed, $delimiters ) {
		$tag   = $rules['shortcode'];
		$found = [];
		if ( ! self::match_all( '/' . get_shortcode_regex( [ $tag ] ) . '/s', $content, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			return $found;
		}

		$tags = self::html_tags( $content );

		foreach ( $matches as $match ) {
			$before = isset( $match[1] ) ? $match[1][0] : '';
			$after  = isset( $match[6] ) ? $match[6][0] : '';
			if ( '[' === $before && ']' === $after ) {
				continue; // [[shortcode]] prints the code, it isn't a card.
			}

			$start  = $match[0][1] + strlen( $before );
			$length = strlen( $match[0][0] ) - strlen( $before ) - strlen( $after );
			if ( self::inside( $start, $claimed ) ) {
				continue;
			}

			$attributes = shortcode_parse_atts( $match[3][0] );
			$id         = is_array( $attributes ) && isset( $attributes[ $rules['attribute'] ] ) ? self::to_id( $attributes[ $rules['attribute'] ] ) : 0;
			$text       = substr( $content, $start, $length );

			if ( false !== strpos( $text, "[/$tag]" ) ) {
				$found[] = self::embed( $start, $length, $id, false, 'mixed' );
				continue;
			}

			$holder = self::inside( $start, $delimiters );
			if ( $holder ) {
				$found[] = self::embed( $start, $length, $id, false, 'settings' );
				continue;
			}

			$holder = self::inside( $start, $tags );
			if ( $holder ) {
				if ( ! $holder['comment'] ) { // WordPress doesn't run shortcodes in comments.
					$found[] = self::embed( $start, $length, $id, false, 'settings' );
				}
				continue;
			}

			// A Shortcode block holding only this card is replaced whole.
			$block = self::shortcode_block( $content, $delimiters, $start, $length );
			if ( $block ) {
				$found[] = self::embed( $block[0], $block[1], $id, true );
				continue;
			}

			$found[] = self::embed( $start, $length, $id, false );
		}

		return $found;
	}

	/**
	 * Position of the Shortcode block that holds this shortcode and nothing else.
	 *
	 * @param string $content    Raw post content.
	 * @param array  $delimiters Block delimiters.
	 * @param int    $start      Shortcode offset.
	 * @param int    $length     Shortcode length.
	 * @return array|null Start and length.
	 */
	private static function shortcode_block( $content, $delimiters, $start, $length ) {
		foreach ( $delimiters as $i => $open ) {
			if ( 'core/shortcode' !== $open['name'] || 'opener' !== $open['type'] || empty( $delimiters[ $i + 1 ] ) ) {
				continue;
			}
			$close = $delimiters[ $i + 1 ];
			$from  = $open['start'] + $open['length'];
			if ( 'closer' !== $close['type'] || $start < $from || $start > $close['start'] ) {
				continue;
			}
			$around = substr( $content, $from, $start - $from ) . substr( $content, $start + $length, $close['start'] - $start - $length );
			return '' === trim( $around ) ? [ $open['start'], $close['start'] + $close['length'] - $open['start'] ] : null;
		}
		return null;
	}

	/**
	 * Every HTML tag and comment, with its position.
	 *
	 * @param string $content Raw post content.
	 * @return array[] start, length, comment.
	 */
	private static function html_tags( $content ) {
		$tags = [];
		self::match_all( '#<!--.*?-->|</?[a-z](?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+>#is', $content, $matches, PREG_OFFSET_CAPTURE );
		foreach ( $matches[0] as $match ) {
			$tags[] = [
				'start'   => $match[1],
				'length'  => strlen( $match[0] ),
				'comment' => 0 === strpos( $match[0], '<!--' ),
			];
		}
		return $tags;
	}

	/**
	 * Run preg_match_all(), but never mistake a failed search for "nothing found".
	 *
	 * @param string $pattern Pattern.
	 * @param string $content Content.
	 * @param array  $matches Matches, by reference.
	 * @param int    $flags   Flags.
	 * @return int Number of matches.
	 * @throws \RuntimeException When the content can't be searched.
	 */
	private static function match_all( $pattern, $content, &$matches, $flags ) {
		$count = preg_match_all( $pattern, $content, $matches, $flags );
		if ( false === $count ) {
			throw new \RuntimeException( 'Content could not be searched: ' . preg_last_error() );
		}
		return $count;
	}

	/**
	 * The range an offset falls in.
	 *
	 * @param int   $offset Byte offset.
	 * @param array $ranges Items with start and length.
	 * @return array|null
	 */
	private static function inside( $offset, $ranges ) {
		foreach ( $ranges as $range ) {
			if ( $offset >= $range['start'] && $offset < $range['start'] + $range['length'] ) {
				return $range;
			}
		}
		return null;
	}

	/**
	 * Read an id. Anything but a plain positive whole number is 0.
	 *
	 * @param mixed $value Raw id.
	 * @return int
	 */
	private static function to_id( $value ) {
		return is_scalar( $value ) && preg_match( '/^\s*\d+\s*$/', (string) $value ) ? (int) $value : 0;
	}

	/**
	 * Build a result row.
	 *
	 * @param int    $start   Byte offset.
	 * @param int    $length  Length in bytes.
	 * @param int    $id      Recipe or card id.
	 * @param bool   $block   Whether the card is a whole block.
	 * @param string $problem Why the card can't be replaced safely.
	 * @return array
	 */
	private static function embed( $start, $length, $id, $block, $problem = '' ) {
		return compact( 'start', 'length', 'id', 'block', 'problem' );
	}
}
