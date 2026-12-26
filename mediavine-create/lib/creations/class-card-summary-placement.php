<?php
namespace Mediavine\Create;

/**
 * Puts the automatic card summary under the post's title, or above or below the
 * photo it opens with.
 *
 * Themes print those in their own way, mostly outside the content and with no hook
 * around them. So the summary is printed in its usual place, marked with
 * where it should go, and moved once the page is complete. When the title or
 * photo can't be found for certain, the summary simply stays at the start of the post.
 */
class Card_Summary_Placement {

	/** Elements that never have an end tag. */
	const VOID_TAGS = [ 'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track', 'wbr' ];

	/** Not where a post's own photo is: menus, sidebars, lists of other posts. */
	const NOT_THE_POST = [ 'nav', 'aside', 'footer', 'li', 'form' ];

	/** Titles laid over a photo or banner, where a summary would be hard to read. Blocksy's type-1 is a plain header. */
	const BANNER = '/^(?!.*data-type=["\']type-1["\']).*\b(wp-block-cover|[\w-]*(hero|banner|overlay)[\w-]*)\b/is';

	/** The author and date line under a title. */
	const BYLINE = '/<time\b|\brel=["\']author|\bclass=["\'][^"\']*(\bvcard\b|byline|posted-|entry-meta|post-meta|post-info|post-author|post-date)/i';

	/** How it went, for the settings editor. */
	const MOVED       = 'moved';
	const ALREADY     = 'already';
	const NO_PHOTO    = 'no-photo';
	const UNSUPPORTED = 'unsupported';

	/**
	 * Read the page once it is complete, and move the summary in it.
	 *
	 * @param int $post_id Post being viewed.
	 */
	public static function start( $post_id ) {
		// Looked up now: too late for queries once the page is being sent.
		$photo = self::photo_name( $post_id );
		$title = get_the_title( $post_id );

		ob_start(
			static function ( $html ) use ( $photo, $title ) {
				return self::place( $html, $photo, $title );
			}
		);
	}

	/**
	 * The featured image's file name without size or extension, which thumbnails,
	 * lazy loaders and image services all keep.
	 *
	 * @param int $post_id Post ID.
	 * @return string '' without a featured image.
	 */
	private static function photo_name( $post_id ) {
		$file = (string) get_post_meta( (int) get_post_thumbnail_id( $post_id ), '_wp_attached_file', true );

		return preg_replace( '/(-scaled|-rotated)?\.\w+$/', '', wp_basename( $file ) );
	}

	/**
	 * Move the marked summary under the title or beside the photo.
	 *
	 * @param string $html  Complete page.
	 * @param string $photo The photo's name from photo_name().
	 * @param string $title The post's title.
	 * @return string The page, unchanged when there is nothing to do.
	 */
	public static function place( $html, $photo, $title = '' ) {
		if ( ! preg_match( '#<(section|div) class="' . Card_Summary::CSS_CLASS . '[^>]* data-place="(title|above|below)"[^>]*>#', $html, $found, PREG_OFFSET_CAPTURE ) ) {
			return $html;
		}
		$from = $found[0][1];
		$end  = strpos( $html, '</' . $found[1][0] . '>', $from );
		if ( false === $end ) {
			return $html;
		}
		$end    += strlen( '</' . $found[1][0] . '>' );
		$summary = substr( $html, $from, $end - $from );
		$page    = substr( $html, 0, $from ) . substr( $html, $end );
		$tree    = self::read( $page );
		if ( ! $tree ) {
			return $html;
		}

		if ( 'title' === $found[2][0] ) {
			$to = self::under_title( $tree, $page, $from, $title );

			return null === $to
				? substr( $page, 0, $from ) . self::report( $summary, self::UNSUPPORTED ) . substr( $page, $from )
				: substr( $page, 0, $to ) . self::report( $summary, self::MOVED ) . substr( $page, $to );
		}

		$before = self::photo_before( $tree, $from, $photo );
		$after  = self::photo_after( $tree, $page, $from );
		$above  = 'above' === $found[2][0];
		$target = $above ? $before : $after;
		$to     = $target ? self::edge( $tree, $page, $target, $above ) : null;

		if ( null !== $to ) {
			return substr( $page, 0, $to ) . self::report( $summary, self::MOVED ) . substr( $page, $to );
		}
		if ( ! $target && ( $above ? $after : $before ) ) {
			$result = self::ALREADY;
		} else {
			$result = $target || '' !== $photo ? self::UNSUPPORTED : self::NO_PHOTO;
		}

		return substr( $page, 0, $from ) . self::report( $summary, $result ) . substr( $page, $from );
	}

	/**
	 * Note the result on the summary, for the settings editor.
	 *
	 * @param string $summary Summary, or the editor's empty slot.
	 * @param string $result  Result.
	 * @return string
	 */
	private static function report( $summary, $result ) {
		return preg_replace( '/ data-place="/', ' data-placed="' . $result . '" data-place="', $summary, 1 );
	}

	/**
	 * List the page's elements with where each starts and ends.
	 *
	 * Forgiving, not a full parser: it only has to know what is around a photo.
	 *
	 * @param string $page Page.
	 * @return array[] `tag`, `attrs`, `parent` (index or -1), `start`, `inside`, `inside_end`, `end`; [] if unreadable.
	 */
	private static function read( $page ) {
		$tags = '~<!--.*?-->|<(script|style|svg|noscript|template|textarea|iframe|title)\b[^>]*>.*?</\1\s*>|<(/?)([a-z][a-z0-9-]*)((?:"[^"]*"|\'[^\']*\'|[^>"\'])*+)>~is';
		if ( ! preg_match_all( $tags, $page, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			return [];
		}

		$tree = [];
		$open = [];
		foreach ( $matches as $match ) {
			if ( empty( $match[3][0] ) ) {
				continue;
			}
			$tag   = strtolower( $match[3][0] );
			$start = $match[0][1];
			$end   = $start + strlen( $match[0][0] );
			if ( '' === $match[2][0] ) {
				$tree[] = [
					'tag'        => $tag,
					'attrs'      => $match[4][0],
					'parent'     => $open ? end( $open ) : -1,
					'start'      => $start,
					'inside'     => $end,
					'inside_end' => $end,
					'end'        => $end,
				];
				if ( ! in_array( $tag, self::VOID_TAGS, true ) ) {
					$open[] = count( $tree ) - 1;
				}
				continue;
			}
			// Close the nearest one of that name, and whatever was left open in it.
			for ( $i = count( $open ) - 1; $i >= 0; $i-- ) {
				if ( $tree[ $open[ $i ] ]['tag'] === $tag ) {
					foreach ( array_splice( $open, $i ) as $closed ) {
						$tree[ $closed ]['inside_end'] = $start;
						$tree[ $closed ]['end']        = $tree[ $closed ]['tag'] === $tag ? $end : $start;
					}
					break;
				}
			}
		}

		return $tree;
	}

	/**
	 * The point after the post's title and the author and date line under it.
	 *
	 * @param array[] $tree  Elements.
	 * @param string  $page  Page.
	 * @param int     $limit Where the summary was.
	 * @param string  $title The post's title.
	 * @return int|null Offset; null when the theme prints no such title before the content, or over a banner.
	 */
	private static function under_title( $tree, $page, $limit, $title ) {
		$title = self::words( $title );
		$at    = null;
		foreach ( $tree as $i => $element ) {
			if ( $element['start'] >= $limit ) {
				break;
			}
			// Some themes use an h1 for the site's name, so the words have to match too.
			if ( 'h1' === $element['tag'] && '' !== $title && self::words( self::inside( $page, $element ) ) === $title ) {
				$at = $i;
			}
		}
		if ( null === $at || self::is_inside( $tree, $tree[ $at ], array_merge( self::NOT_THE_POST, [ 'a', 'button', 'p' ] ) ) ) {
			return null;
		}
		for ( $i = $tree[ $at ]['parent']; $i > -1; $i = $tree[ $i ]['parent'] ) {
			if ( ! in_array( $tree[ $i ]['tag'], [ 'html', 'body' ], true ) && preg_match( self::BANNER, $tree[ $i ]['attrs'] ) ) {
				return null;
			}
		}

		// The line under it may sit beside an element that wraps only the title.
		for ( $i = $at; $i > -1; $i = $tree[ $i ]['parent'] ) {
			$inside = self::inside( $page, $tree[ $i ] );
			if ( self::words( $inside ) !== $title || preg_match( '/<img\b/i', $inside ) ) {
				break;
			}
			$end = self::byline_end( $tree, $page, $tree[ $i ], $limit );
			if ( null !== $end ) {
				return $end;
			}
		}

		return $tree[ $at ]['end'];
	}

	/**
	 * Where the author and date lines right after an element end.
	 *
	 * @param array[] $tree  Elements.
	 * @param string  $page  Page.
	 * @param array   $after Element.
	 * @param int     $limit Where the summary was.
	 * @return int|null Offset, or null without any.
	 */
	private static function byline_end( $tree, $page, $after, $limit ) {
		$end = null;
		foreach ( $tree as $element ) {
			if ( $element['parent'] !== $after['parent'] || $element['start'] < $after['end'] ) {
				continue;
			}
			$html = substr( $page, $element['start'], $element['end'] - $element['start'] );
			if ( $element['end'] > $limit || strlen( self::words( $html ) ) > 300 || preg_match( '/<h[1-6]\b/i', $html ) || ! preg_match( self::BYLINE, $html ) ) {
				break;
			}
			$end = $element['end'];
		}

		return $end;
	}

	/**
	 * What is inside an element.
	 *
	 * @param string $page    Page.
	 * @param array  $element Element.
	 * @return string HTML.
	 */
	private static function inside( $page, $element ) {
		return (string) substr( $page, $element['inside'], $element['inside_end'] - $element['inside'] );
	}

	/**
	 * The words in some HTML, however they are encoded and spaced.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	private static function words( $html ) {
		return trim( (string) preg_replace( '/[\s\x{a0}]+/u', ' ', html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES, 'UTF-8' ) ) );
	}

	/**
	 * The post's photo, printed by the theme before the summary's usual place.
	 *
	 * @param array[] $tree  Elements.
	 * @param int     $limit Where the summary was.
	 * @param string  $photo Photo's name.
	 * @return array|null Element.
	 */
	private static function photo_before( $tree, $limit, $photo ) {
		$named    = null;
		$featured = [];
		foreach ( $tree as $element ) {
			if ( $element['start'] >= $limit ) {
				break;
			}
			if ( 'img' !== $element['tag'] || self::is_inside( $tree, $element, self::NOT_THE_POST ) ) {
				continue;
			}
			if ( '' !== $photo && preg_match( '#/' . preg_quote( rawurlencode( $photo ), '#' ) . '(-\d+x\d+|-scaled|-rotated)?\.\w+#', $element['attrs'] ) ) {
				$named = $element;
			} elseif ( preg_match( '/\bwp-post-image\b/', $element['attrs'] ) ) {
				$featured[] = $element;
			}
		}

		// WordPress's class for featured images will do if the file was renamed, unless other posts have it here too.
		return $named ? $named : ( 1 === count( $featured ) ? $featured[0] : null );
	}

	/**
	 * A photo that comes right after the summary's usual place, with no words between.
	 *
	 * @param array[] $tree Elements.
	 * @param string  $page Page.
	 * @param int     $from Where the summary was.
	 * @return array|null Element.
	 */
	private static function photo_after( $tree, $page, $from ) {
		foreach ( $tree as $element ) {
			if ( $element['start'] < $from || 'img' !== $element['tag'] ) {
				continue;
			}
			$small = preg_match( '/\bwidth=["\']?(\d+)/', $element['attrs'], $width ) && (int) $width[1] < 300;
			$words = trim( wp_strip_all_tags( substr( $page, $from, $element['start'] - $from ) ) );

			return $small || '' !== $words || preg_match( '/\b(avatar|emoji|wp-smiley)\b/', $element['attrs'] ) ? null : $element;
		}

		return null;
	}

	/**
	 * The point just before or after a photo and everything that wraps only it.
	 *
	 * @param array[] $tree   Elements.
	 * @param string  $page   Page.
	 * @param array   $photo  Photo.
	 * @param bool    $before Before it, or after.
	 * @return int|null Offset; null when that point is inside a link or button.
	 */
	private static function edge( $tree, $page, $photo, $before ) {
		$around = $photo;
		while ( $around['parent'] > -1 ) {
			$parent = $tree[ $around['parent'] ];
			$inside = substr( $page, $parent['inside'], $parent['inside_end'] - $parent['inside'] );
			$inside = preg_replace( '~<(figcaption|noscript|script|style)\b.*?</\1\s*>~is', '', $inside );
			if (
				in_array( $parent['tag'], [ 'body', 'main', 'article' ], true )
				|| 1 !== preg_match_all( '/<img\b/i', (string) $inside )
				|| preg_match( '/<(iframe|video|svg|button|input|section)\b/i', $inside )
				|| '' !== trim( str_replace( '&nbsp;', '', wp_strip_all_tags( $inside ) ) )
			) {
				break;
			}
			$around = $parent;
		}

		return self::is_inside( $tree, $around, [ 'a', 'button', 'picture', 'p' ] ) ? null : $around[ $before ? 'start' : 'end' ];
	}

	/**
	 * Whether an element is inside one of these.
	 *
	 * @param array[]  $tree    Elements.
	 * @param array    $element Element.
	 * @param string[] $tags    Tags.
	 * @return bool
	 */
	private static function is_inside( $tree, $element, $tags ) {
		while ( $element['parent'] > -1 ) {
			$element = $tree[ $element['parent'] ];
			if ( in_array( $element['tag'], $tags, true ) ) {
				return true;
			}
		}

		return false;
	}
}
