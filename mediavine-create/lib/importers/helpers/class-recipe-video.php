<?php

namespace Mediavine\Create\Importers\Helpers;

use Mediavine\Create\Importers\MV_Recipe_Importer;
use Mediavine\Create\Plugin;

/**
 * Turns whatever another plugin stored as a recipe's video into Create's video fields.
 *
 * YouTube shows from `external_video`. Everything else shows from `video_shortcode`,
 * with `external_video` alongside it when there's enough for search engines.
 */
class Recipe_Video {

	/**
	 * Video fields for a card.
	 *
	 * @param string $embed    Link, embed code or shortcode.
	 * @param array  $details  What the plugin saved about it: name, description, thumbnailUrl, contentUrl, embedUrl, uploadDate, duration.
	 * @param string $title    Recipe title, for a video without a name.
	 * @param string $importer Importer slug.
	 * @return array Any of video, external_video and video_shortcode.
	 */
	public static function from_embed( $embed, $details, $title, $importer ) {
		$embed   = trim( (string) $embed );
		$details = self::clean( $details );
		$known   = self::identify( [ $embed, self::attribute( 'src', $embed ), self::value( $details, 'contentUrl' ), self::value( $details, 'embedUrl' ) ] );

		$slug = 'MEDIAVINE' === $known['source'] ? $known['id'] : '';
		if ( ! $slug && ! preg_match( '/adthrive|raptive|tiktok/i', $embed ) ) { // They use data-video-id too.
			$slug = MV_Recipe_Importer::extract_mcp_video_slug_from_embed_code( $embed );
		}
		if ( $slug ) {
			$video = MV_Recipe_Importer::get_mcp_video( $slug );
			if ( $video ) {
				return [ 'video' => self::encode( array_merge( $video, [ 'source' => 'MEDIAVINE' ] ), $importer ) ];
			}
		}

		if ( 'YOUTUBE' === $known['source'] ) {
			$details += [
				'thumbnailUrl' => 'https://i.ytimg.com/vi/' . $known['id'] . '/hqdefault.jpg',
				'contentUrl'   => 'https://www.youtube.com/watch?v=' . $known['id'],
				'embedUrl'     => 'https://www.youtube.com/embed/' . $known['id'],
			];
			return [ 'external_video' => self::external( $details, $title, $known, $importer ) ];
		}

		if ( 'VIMEO' === $known['source'] ) {
			$player   = 'https://player.vimeo.com/video/' . $known['id'] . ( $known['hash'] ? '?h=' . $known['hash'] : '' );
			$details += [
				'contentUrl' => 'https://vimeo.com/' . $known['id'],
				'embedUrl'   => $player,
			];
			return [
				'external_video'  => self::external( $details, $title, $known, $importer ),
				'video_shortcode' => sprintf( '<div class="mv-create-iframe"><iframe src="%s" title="%s" frameborder="0" loading="lazy" allow="autoplay; fullscreen; picture-in-picture" allowfullscreen></iframe></div>', esc_url( $player ), esc_attr( self::plain( self::value( $details, 'name' ) ?: $title ) ) ),
			];
		}

		$url = '' !== $embed ? $embed : self::value( $details, 'contentUrl' );
		if ( '' === $url ) {
			return [];
		}
		$fields = [ 'video_shortcode' => self::player( $url, $details ) ];
		if ( $details ) {
			$fields['external_video'] = self::external( $details, $title, $known, $importer );
		}
		return $fields;
	}

	/**
	 * Video fields for a file in the media library.
	 *
	 * @param int    $attachment_id Attachment id.
	 * @param array  $details       See from_embed().
	 * @param string $title         Recipe title, for a video without a name.
	 * @param string $importer      Importer slug.
	 * @return array external_video and video_shortcode. Empty when the file is gone.
	 */
	public static function from_upload( $attachment_id, $details, $title, $importer ) {
		$url = wp_get_attachment_url( $attachment_id );
		if ( ! $url ) {
			return [];
		}
		$file     = wp_get_attachment_metadata( $attachment_id );
		$post     = get_post( $attachment_id );
		$details  = self::clean( $details );
		$details += self::clean(
			[
				'name'         => $post->post_title,
				'description'  => $post->post_content,
				'thumbnailUrl' => (string) wp_get_attachment_image_url( get_post_thumbnail_id( $attachment_id ), 'full' ),
				'uploadDate'   => gmdate( 'c', strtotime( $post->post_date_gmt . ' UTC' ) ),
				'duration'     => empty( $file['length'] ) ? '' : 'PT' . (int) $file['length'] . 'S',
			]
		);
		$details['contentUrl'] = $url; // The saved one goes stale when a site moves.
		$known                 = [
			'source' => 'UPLOAD',
			'id'     => (int) $attachment_id,
		];
		return [
			'external_video'  => self::external( $details, $title, $known, $importer ),
			'video_shortcode' => self::file_shortcode( $url, is_array( $file ) ? $file : [], self::value( $details, 'thumbnailUrl' ) ),
		];
	}

	/**
	 * A video inside a step, as text the step can hold.
	 *
	 * @param mixed $video WP Recipe Maker's step video: type, id and embed.
	 * @return string
	 */
	public static function for_step( $video ) {
		if ( ! is_array( $video ) || empty( $video['type'] ) ) {
			return '';
		}
		if ( 'upload' === $video['type'] ) {
			$id  = isset( $video['id'] ) ? absint( $video['id'] ) : 0;
			$url = $id ? wp_get_attachment_url( $id ) : '';
			return $url ? self::file_shortcode( $url, (array) wp_get_attachment_metadata( $id ), (string) wp_get_attachment_image_url( get_post_thumbnail_id( $id ), 'full' ) ) : '';
		}
		$embed = 'embed' === $video['type'] && isset( $video['embed'] ) ? trim( (string) $video['embed'] ) : '';
		if ( '' === $embed ) {
			return '';
		}
		$known = self::identify( [ $embed, self::attribute( 'src', $embed ) ] );
		if ( 'YOUTUBE' === $known['source'] ) {
			return '[video src="https://www.youtube.com/watch?v=' . $known['id'] . '"]';
		}
		if ( 'VIMEO' === $known['source'] && ! $known['hash'] ) {
			return '[video src="https://vimeo.com/' . $known['id'] . '"]';
		}
		return self::player( $embed, [] );
	}

	/**
	 * Markup that shows a link or embed code.
	 *
	 * @param string $embed   Link, embed code or shortcode.
	 * @param array  $details See from_embed().
	 * @return string
	 */
	private static function player( $embed, $details ) {
		if ( ! self::is_url( $embed ) ) {
			return $embed; // Embed code or a shortcode. It's cleaned whenever it's shown.
		}
		$type = wp_check_filetype( (string) wp_parse_url( $embed, PHP_URL_PATH ), wp_get_mime_types() );
		if ( $type['ext'] && in_array( strtolower( $type['ext'] ), wp_get_video_extensions(), true ) ) {
			return self::file_shortcode( $embed, [], self::value( $details, 'thumbnailUrl' ) );
		}
		$html = (string) wp_oembed_get( $embed );
		// A player that needs its script would show as an empty box, because cards don't print scripts.
		if ( '' !== $html && ( false === stripos( $html, '<script' ) || false !== stripos( $html, '<iframe' ) ) ) {
			return self::plain( $html );
		}
		return sprintf( '<a href="%s">%s</a>', esc_url( $embed ), esc_html( self::plain( self::value( $details, 'name' ) ?: __( 'Watch the video', 'mediavine-create' ) ) ) );
	}

	/**
	 * Text from another site, with nothing WordPress could run as a shortcode.
	 *
	 * @param string $text Text or HTML.
	 * @return string
	 */
	public static function plain( $text ) {
		return preg_replace( [ '/\[|&(?:amp;)*(?:#0*91|#x0*5b|lsqb|lbrack);?/i', '/\]|&(?:amp;)*(?:#0*93|#x0*5d|rsqb|rbrack);?/i' ], [ '(', ')' ], (string) $text );
	}

	/**
	 * WordPress's own player for a video file.
	 *
	 * @param string $url    File address.
	 * @param array  $file   Attachment details, for its size.
	 * @param string $poster Preview image address.
	 * @return string
	 */
	private static function file_shortcode( $url, $file, $poster ) {
		$size = empty( $file['width'] ) || empty( $file['height'] ) ? '' : sprintf( ' width="%d" height="%d"', $file['width'], $file['height'] );
		return '[video' . $size . ' src="' . esc_url_raw( $url ) . '"' . ( $poster ? ' poster="' . esc_url_raw( $poster ) . '"' : '' ) . '][/video]';
	}

	/**
	 * Build the `external_video` field.
	 *
	 * @param array  $details  Cleaned details.
	 * @param string $title    Recipe title.
	 * @param array  $known    source and id.
	 * @param string $importer Importer slug.
	 * @return string JSON.
	 */
	private static function external( $details, $title, $known, $importer ) {
		$details += [ 'name' => html_entity_decode( (string) $title, ENT_QUOTES, 'UTF-8' ) ];
		$details += [ 'description' => $details['name'] ];

		$details['source']  = $known['source'];
		$details['id']      = $known['id'];
		$details['display'] = true;
		return self::encode( $details, $importer );
	}

	/**
	 * Add where a video came from, and encode it.
	 *
	 * @param array  $video    Video.
	 * @param string $importer Importer slug.
	 * @return string JSON.
	 */
	private static function encode( $video, $importer ) {
		$video['imported'] = [
			'importer'         => $importer,
			'imported_on'      => gmdate( 'Y-m-d H:i:s' ),
			'importer_version' => Plugin::VERSION,
		];
		return wp_json_encode( $video );
	}

	/**
	 * The first link that belongs to a video site we know.
	 *
	 * @param string[] $candidates Links, or anything else.
	 * @return array source, id and hash. Empty strings when there's none.
	 */
	private static function identify( $candidates ) {
		foreach ( $candidates as $url ) {
			$url  = 0 === strpos( (string) $url, '//' ) ? 'https:' . $url : (string) $url;
			$host = self::is_url( $url ) ? strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) : '';
			$id   = '';
			$hash = '';
			if ( preg_match( '/(?:^|\.)(?:youtube\.com|youtube-nocookie\.com|youtu\.be)$/', $host ) ) {
				$source = 'YOUTUBE';
				$id     = preg_match( '#(?:[?&]v=|youtu\.be/|/(?:embed|shorts|live|v|e)/)([\w-]{11})(?![\w-])#', $url, $match ) ? $match[1] : '';
			} elseif ( preg_match( '/(?:^|\.)vimeo\.com$/', $host ) ) {
				$source = 'VIMEO';
				if ( preg_match( '#/(\d{5,})(?:/([0-9a-f]+))?(?:[/?\#]|$)#', $url, $match ) ) {
					$id   = $match[1];
					$hash = ! empty( $match[2] ) ? $match[2] : ( preg_match( '/[?&]h=([0-9a-f]+)/', $url, $key ) ? $key[1] : '' );
				}
			} elseif ( preg_match( '/(?:^|\.)mediavine\.com$/', $host ) ) {
				$source = 'MEDIAVINE';
				$id     = MV_Recipe_Importer::extract_video_id_from_video_url( $url );
			}
			if ( $id ) {
				return compact( 'source', 'id', 'hash' );
			}
		}
		return [
			'source' => '',
			'id'     => '',
			'hash'   => '',
		];
	}

	/**
	 * Keep the details that say something, as text.
	 *
	 * @param mixed $details Details.
	 * @return string[]
	 */
	private static function clean( $details ) {
		$clean = [];
		foreach ( [ 'name', 'description', 'thumbnailUrl', 'contentUrl', 'embedUrl', 'uploadDate', 'duration' ] as $key ) {
			$value = is_array( $details ) && isset( $details[ $key ] ) ? $details[ $key ] : '';
			$value = is_array( $value ) ? reset( $value ) : $value;
			$value = is_scalar( $value ) ? trim( (string) $value ) : '';
			if ( '' !== $value && 'PT0S' !== $value ) {
				$clean[ $key ] = $value;
			}
		}
		return $clean;
	}

	/**
	 * One detail, or an empty string.
	 *
	 * @param array  $details Cleaned details.
	 * @param string $key     Key.
	 * @return string
	 */
	private static function value( $details, $key ) {
		return isset( $details[ $key ] ) ? $details[ $key ] : '';
	}

	/**
	 * An attribute's value in a piece of HTML.
	 *
	 * @param string $name Attribute.
	 * @param string $html HTML.
	 * @return string
	 */
	private static function attribute( $name, $html ) {
		return preg_match( '/\s' . $name . '\s*=\s*["\']([^"\']+)["\']/i', $html, $match ) ? html_entity_decode( $match[1], ENT_QUOTES, 'UTF-8' ) : '';
	}

	/**
	 * Whether a text is a web address and nothing else.
	 *
	 * @param string $text Text.
	 * @return bool
	 */
	private static function is_url( $text ) {
		return (bool) preg_match( '#^https?://[^\s<>"\'\[\]]+$#i', $text );
	}
}
