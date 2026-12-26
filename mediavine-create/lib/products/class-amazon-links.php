<?php
/**
 * Amazon links: which links count, and keeping them off paper.
 *
 * @package Create
 */

namespace Mediavine\Create;

/**
 * Amazon's Associates policies ban affiliate links "in connection with any
 * printed material, ebook, mailing". A link without a tag can still be an
 * affiliate one, so every Amazon link counts.
 *
 * On print pages each one gets PRINT_CLASS, and PRINT_CSS takes the link away
 * on paper only. No script or print event is involved, so it holds however the
 * reader prints, and the page on screen never changes.
 */
class Amazon_Links {

	/**
	 * Class on links that must not reach paper. Doesn't say "amazon": ad
	 * blockers hide elements by such names.
	 */
	const PRINT_CLASS = 'cre-no-print-link';

	/**
	 * With `display: contents` the link has no box of its own, so browsers have
	 * nothing to make clickable in a PDF; its words and photo still print.
	 * `::after` stops themes that print each link's address. `:not(#_)` only
	 * adds weight, to win over a theme's own `!important`.
	 */
	const PRINT_CSS = '@media print{a.cre-no-print-link:not(#_){display:contents!important;color:inherit!important}'
		. 'a.cre-no-print-link:not(#_)::before,a.cre-no-print-link:not(#_)::after{content:none!important}}';

	/**
	 * Whether a link's own address goes to Amazon: any Amazon store, its short
	 * links, or another service's link that carries an Amazon address inside it.
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	public static function is_amazon( $url ) {
		$host = strtolower( rtrim( (string) wp_parse_url( $url, PHP_URL_HOST ), '.' ) );
		if ( preg_match( '/(?:^|\.)(?:amazon\.(?:com?\.)?[a-z]{2,3}|amzn\.[a-z]{2,4}|a\.co|amzlink\.to)$/', $host ) ) {
			return true;
		}

		$rest = strtolower( rawurldecode( rawurldecode( (string) preg_replace( '#^(?:https?:)?//[^/?\#]*#i', '', $url ) ) ) );

		return 1 === preg_match( '#(?://|[=/]www\.|[=/]smile\.)(?:[a-z0-9-]+\.)*(?:amazon\.(?:com?\.)?[a-z]{2,3}|amzn\.[a-z]{2,4}|a\.co)(?![a-z0-9.-])#', $rest );
	}

	/**
	 * The links that go to Amazon: by their own address, or because Create
	 * knows the product is Amazon's (a publisher's own redirect, `/go/pan`).
	 *
	 * @param string[] $urls URLs.
	 * @return string[] The ones that do, as given.
	 */
	public static function find( array $urls ) {
		global $wpdb;

		$urls  = array_values( array_unique( array_filter( $urls ) ) );
		$found = array_filter( $urls, [ __CLASS__, 'is_amazon' ] );

		// What a product saved with this address would have as its link.
		$rest = [];
		foreach ( array_diff( $urls, $found ) as $url ) {
			$rest[ $url ] = esc_url_raw( preg_match( '#^/(?!/)#', $url ) ? home_url( $url ) : $url, [ 'http', 'https' ] );
		}
		$rest = array_filter( $rest );
		if ( $rest ) {
			$marks = implode( ',', array_fill( 0, count( $rest ), '%s' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $marks is only %s placeholders.
			$known = $wpdb->get_col( $wpdb->prepare( "SELECT link FROM {$wpdb->prefix}mv_products WHERE asin <> '' AND link IN ($marks)", array_values( $rest ) ) );
			$found = array_merge( $found, array_keys( array_intersect( $rest, $known ) ) );
		}

		return array_values( $found );
	}

	/**
	 * Give every Amazon link in a page PRINT_CLASS.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	public static function mark( $html ) {
		$amazon = self::find( self::each_link( $html ) );
		if ( $amazon ) {
			self::each_link( $html, $amazon );
		}

		return $html;
	}

	/**
	 * Every link address in some HTML; marks the ones in `$mark` on the way.
	 *
	 * @param string   $html HTML, updated in place.
	 * @param string[] $mark Addresses to give PRINT_CLASS.
	 * @return string[]
	 */
	private static function each_link( &$html, array $mark = [] ) {
		$urls = [];
		$tags = new \WP_HTML_Tag_Processor( $html );
		// get_tag(), not next_tag( 'a' ): before WP 6.6 the query skips uppercase tags.
		while ( $tags->next_tag() ) {
			$url = 'A' === $tags->get_tag() ? $tags->get_attribute( 'href' ) : null;
			if ( ! is_string( $url ) ) {
				continue;
			}
			$url    = trim( $url );
			$urls[] = $url;
			if ( in_array( $url, $mark, true ) ) {
				$tags->add_class( self::PRINT_CLASS );
			}
		}
		$html = $tags->get_updated_html();

		return $urls;
	}
}
