<?php

namespace Mediavine\Create;

/**
 * Create's content shortcodes (`[mv_img]`, `[mvc_ad]`, `[mv_schema_meta]`,
 * `[cre_tip]`, `[cre_product]`, `[cre_supply]`) and
 * the bare-URL media "unfurling" that feeds `[mv_img url="…"]`.
 *
 * Shortcode tags are registered in Plugin::init(); the tags and the
 * `mv_create_unfurl_media_extensions` filter are public API.
 */
class Shortcodes {

	/**
	 * Per-request cache of product link lookups, keyed by product id.
	 *
	 * @var array<int,string>
	 */
	private static $product_links = [];

	/**
	 * Shortcode tags the instructions editor writes inside a step.
	 *
	 * @var string[]
	 */
	const STEP_TAGS = [ 'cre_tip', 'cre_product', 'cre_supply' ];

	/**
	 * [cre_tip]…[/cre_tip] — a tip attached to an instruction step (HowToTip).
	 *
	 * Inline so it is valid inside an `<li>` and survives wp_kses( 'post' ).
	 * The label is styled (`Tip:`) in CSS; it stays a separate span so JSON-LD
	 * and the checklist can tell the tip apart from the step text.
	 *
	 * @param array|string $atts    Shortcode attributes (unused).
	 * @param string|null  $content Enclosed tip HTML.
	 * @return string
	 */
	public static function cre_tip_shortcode( $atts = [], $content = null ) {
		$content = do_shortcode( (string) $content );
		// A tip holding only a photo has no text but is still content.
		if ( '' === trim( wp_strip_all_tags( $content ) ) && ! preg_match( '/<(?:img|picture|video|audio|iframe|svg)\b/i', $content ) ) {
			return '';
		}

		return '<span class="mv-create-step-tip"><span class="mv-create-step-tip-label">'
			. esc_html__( 'Tip', 'mediavine-create' )
			. '</span> ' . $content . '</span>';
	}

	/**
	 * [cre_product id="123"]words[/cre_product] — words linked to a product.
	 *
	 * `id` is `mv_products.id`. An unknown id, a deleted product, or a product
	 * with no link renders the plain words.
	 *
	 * @param array|string $atts    Shortcode attributes.
	 * @param string|null  $content Enclosed words.
	 * @return string
	 */
	public static function cre_product_shortcode( $atts = [], $content = null ) {
		$content = do_shortcode( (string) $content );
		$atts    = is_array( $atts ) ? $atts : [];
		$id      = isset( $atts['id'] ) ? preg_replace( '/[^0-9]/', '', (string) $atts['id'] ) : '';
		if ( '' === $id || '' === trim( $content ) ) {
			return $content;
		}

		// Product links resolve only inside Create's own card fields (see Creations_Views::render_author_html()).
		// Anywhere else (an ordinary post, a comment, a widget) only the words render, so the shortcode
		// can't be used to look up other products' links.
		if ( ! Creations_Views::is_rendering_author_html() ) {
			return $content;
		}

		// "Hidden" shows the words as plain text.
		if ( 'hidden' === Creations_Views_Step_Display::get_option( 'step_products' ) ) {
			return $content;
		}

		$link = self::get_product_link( (int) $id );
		if ( '' === $link ) {
			return $content;
		}

		// Same target/nofollow conventions as the Products display, plus sponsored.
		return '<a class="mv-create-step-product" href="' . esc_url( $link ) . '" target="_blank" rel="nofollow sponsored noopener">' . $content . '</a>';
	}

	/**
	 * [cre_supply id="k3x9a2"]words[/cre_supply] — words linked to an ingredient.
	 *
	 * `id` is the supply's uid within the card. Inside a card's instructions the
	 * words carry the ingredient's amount and full line for the card's
	 * ingredient display setting (see Creations_Views_Step_Display); an unknown
	 * uid, or any other context, renders the plain words.
	 *
	 * @param array|string $atts    Shortcode attributes.
	 * @param string|null  $content Enclosed words.
	 * @return string
	 */
	public static function cre_supply_shortcode( $atts = [], $content = null ) {
		$content = do_shortcode( (string) $content );
		$atts    = is_array( $atts ) ? $atts : [];
		$uid     = isset( $atts['id'] ) ? (string) $atts['id'] : '';
		if ( '' === trim( $content ) || ! Creations_Views::is_rendering_author_html() ) {
			return $content;
		}

		$supply = Creations_Views_Step_Display::get_supply( $uid );
		if ( ! $supply ) {
			return $content;
		}

		$attrs = ' data-supply="' . esc_attr( $uid ) . '"';
		if ( $supply['id'] ) {
			$attrs .= ' data-ingredient-id="' . esc_attr( (string) $supply['id'] ) . '"';
		}
		if ( '' !== $supply['amount'] ) {
			$attrs .= ' data-amount="' . esc_attr( $supply['amount'] ) . '"';
		}
		if ( '' !== $supply['text'] ) {
			$attrs .= ' data-text="' . esc_attr( $supply['text'] ) . '"';
		}

		return '<span class="mv-create-step-supply"' . $attrs . '>' . $content . '</span>';
	}

	/**
	 * Replace the step shortcodes with their enclosed words, for plain-text
	 * contexts that would otherwise drop them (strip_shortcodes() removes the
	 * enclosed content of every registered tag).
	 *
	 * @param string $html Instruction HTML.
	 * @return string
	 */
	public static function unwrap_step_shortcodes( $html ) {
		if ( ! is_string( $html ) || false === strpos( $html, '[cre_' ) ) {
			return $html;
		}

		$regex = get_shortcode_regex( self::STEP_TAGS );
		// A tip follows the step text with no space of its own ("pan.[cre_tip]Keep…"): keep the words apart once the tag is gone.
		$html = preg_replace( '/(?<=[^\s\[])\[cre_tip\b/', ' [cre_tip', $html );
		// Escaped shortcodes ([[cre_tip]]) are held as placeholders until the loop ends, so a later pass can't unwrap the literal text they left.
		$held = [];
		// Repeat so a tag nested inside another is unwrapped too.
		for ( $i = 0; $i < 3; $i++ ) {
			$html = preg_replace_callback(
				'/' . $regex . '/',
				function ( $m ) use ( &$held ) {
					// [[cre_tip]] is an escaped shortcode: keep the literal text.
					if ( '[' === $m[1] && ']' === $m[6] ) {
						$held[] = substr( $m[0], 1, -1 );
						return "\x01" . ( count( $held ) - 1 ) . "\x02";
					}
					return $m[1] . ( isset( $m[5] ) ? $m[5] : '' ) . $m[6];
				},
				$html,
				-1,
				$count
			);
			if ( ! $count ) {
				break;
			}
		}

		if ( $held ) {
			$html = preg_replace_callback(
				'/\x01(\d+)\x02/',
				function ( $m ) use ( $held ) {
					return $held[ (int) $m[1] ];
				},
				$html
			);
		}

		return $html;
	}

	/**
	 * Look up a product's link, once per request.
	 *
	 * @param int $id mv_products.id
	 * @return string Empty when the product is missing or has no link.
	 */
	private static function get_product_link( $id ) {
		if ( isset( self::$product_links[ $id ] ) ) {
			return self::$product_links[ $id ];
		}

		$link = '';
		if ( $id > 0 && Plugin::$models_v2 && isset( Plugin::$models_v2->mv_products ) ) {
			$product = Plugin::$models_v2->mv_products->find_one( $id );
			if ( is_object( $product ) && ! empty( $product->link ) ) {
				$link = (string) $product->link;
			} elseif ( is_array( $product ) && ! empty( $product['link'] ) ) {
				$link = (string) $product['link'];
			}
		}

		self::$product_links[ $id ] = $link;
		return $link;
	}

	/**
	 * Clear the per-request product link cache (tests, product edits).
	 */
	public static function flush_product_links() {
		self::$product_links = [];
	}

	/**
	 * [mv_schema_meta name="…"] — a hidden span carrying a schema property name.
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string
	 */
	public static function mv_schema_meta_shortcode( $atts ) {
		if ( isset( $atts['name'] ) ) {
			return '<span data-schema-name="' . esc_attr( $atts['name'] ) . '" style="display: none;"></span>';
		}
		return '';
	}

	/**
	 * [mv_img] — an inline image by attachment id or external URL.
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string
	 */
	public static function mv_img_shortcode( $atts ) {
		$a = shortcode_atts(
			[
				'id'      => null,
				'url'     => null,
				'alt'     => null,
				'options' => null,
				'no-pin'  => null, // @todo check for option to turn pinning on or off
			], $atts
		);

		// Externally-hosted image/GIF referenced by URL (pasted in the editor).
		// Rendered as a direct <img> so animated GIFs keep animating and the file
		// never has to be downloaded into the Media Library.
		if ( ! isset( $a['id'] ) && ! empty( $a['url'] ) ) {
			$url = esc_url( $a['url'] );
			if ( empty( $url ) ) {
				return '';
			}

			$attr = [
				'src'     => $url,
				'alt'     => ! empty( $a['alt'] ) ? esc_attr( $a['alt'] ) : '',
				'loading' => 'lazy',
				'class'   => 'mv-img-external',
			];
			if ( isset( $a['no-pin'] ) ) {
				$attr['data-pin-nopin'] = esc_attr( $a['no-pin'] );
			}

			$html = '<img';
			foreach ( $attr as $name => $value ) {
				$html .= ' ' . $name . '="' . $value . '"';
			}
			$html .= ' />';

			return $html;
		}

		if ( isset( $a['id'] ) ) {
			$attr = [];
			if ( isset( $a['no-pin'] ) ) {
				$attr['data-pin-nopin'] = $a['no-pin'];
			}

			if ( isset( $a['options'] ) ) {
				$meta    = wp_prepare_attachment_for_js( $a['id'] );
				$alt     = $meta['alt'];
				$title   = $meta['title'];
				$options = json_decode($a['options'] ?: '{}');

				$class = 'align' . esc_attr( $options->alignment ) . ' size-' . esc_attr( $options->size ) . ' wp-image-' . $a['id'];
				$class = apply_filters( 'get_image_tag_class', $class, $a['id'], $options->alignment, $options->size );

				$attr = [
					'alt'   => $alt,
					'title' => $title,
					'class' => $class,
				];
			}

			$img = wp_get_attachment_image( $a['id'], '', false, $attr );

			return $img;
		}
		return '';
	}

	/**
	 * File extensions that can be referenced by a bare URL in editor content and
	 * "unfurled" into an inline image.
	 *
	 * @return string[]
	 */
	public static function unfurl_media_extensions() {
		/**
		 * Filter the media file extensions that are unfurled from a bare URL into
		 * an inline image in instructions/notes.
		 *
		 * @since 1.9.0
		 *
		 * @param string[] $extensions Lower-case extensions without the leading dot.
		 */
		return apply_filters(
			'mv_create_unfurl_media_extensions',
			[ 'gif', 'jpg', 'jpeg', 'png', 'webp', 'avif', 'svg' ]
		);
	}

	/**
	 * Convert bare image/GIF URLs in editor content into [mv_img url="…"] shortcodes
	 * so they render as inline images (CRE-64 "unfurling").
	 *
	 * Only URLs that stand alone as text are unfurled: a URL that is part of an
	 * attribute value (preceded by =, ', " or /) — e.g. an existing href/src or an
	 * [mv_img url="…"] shortcode — is left untouched, so links and already-inserted
	 * images are not double-wrapped.
	 *
	 * @param string $html Instruction/notes HTML.
	 * @return string
	 */
	public static function unfurl_media_urls( $html ) {
		if ( empty( $html ) || ! is_string( $html ) ) {
			return $html;
		}

		$extensions = array_map( 'preg_quote', self::unfurl_media_extensions() );
		$extensions = implode( '|', $extensions );

		// Lazy body (`+?`) so adjacent bare URLs with no separating space (e.g.
		// `a.com/1.gif,b.com/2.gif`) don't get merged into a single match.
		$pattern = '#(?<![=\'"/])\bhttps?://[^\s<>"\']+?\.(?:' . $extensions . ')(?:[?\#][^\s<>"\']*)?#i';

		return preg_replace_callback(
			$pattern,
			function ( $matches ) {
				$matched = $matches[0];
				$url     = esc_url_raw( $matched );
				if ( empty( $url ) ) {
					return $matched;
				}
				return '[mv_img url="' . $url . '"]';
			},
			$html
		);
	}

	/**
	 * In 1.4.12, we moved ad insertion logic from the admin UI to the client, see #2860.
	 * This shortcode output is intentionally left empty to provide backwards compatibility
	 * with content that includes the old ad target shortcode.
	 */
	public static function mvc_ad_shortcode() {
		return '';
	}
}
