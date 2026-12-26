<?php
/**
 * Print layouts: registry, resolution and the Auto orientation heuristic (CRE-408).
 *
 * @package Create
 */

namespace Mediavine\Create;

use Mediavine\Settings;

/**
 * Print layouts.
 *
 * One registry describes every print layout (label, reader label, description,
 * orientation, purpose group, photo slot, gate). The print settings' option
 * lists, the print route and the on-page Print Picker all read it, so a
 * layout's copy and gate live in exactly one place. Which layout needs which plan lives in GateKeeper
 * (`$gated_print_layouts`); this class only asks.
 *
 * Gating is applied at render time only: stored settings are never rewritten
 * on a downgrade, so a site that upgrades again gets its saved choices back.
 */
class Print_Layouts {

	/**
	 * Settings (registered in Settings\Print_Settings).
	 */
	const SETTING_MODE             = 'mv_create_print_mode';
	const SETTING_ORIENTATION      = 'mv_create_print_orientation';
	const SETTING_LAYOUT_PORTRAIT  = 'mv_create_print_layout_portrait';
	const SETTING_LAYOUT_LANDSCAPE = 'mv_create_print_layout_landscape';
	const SETTING_OFFERED_LAYOUTS  = 'mv_create_print_offered_layouts';
	const SETTING_PICKER_DEFAULT   = 'mv_create_print_picker_default';
	const SETTING_BRANDING         = 'mv_create_print_branding';
	const SETTING_LOGO             = 'mv_create_print_logo';
	const SETTING_BRAND_NAME       = 'mv_create_print_brand_name';
	const SETTING_BRAND_NAME_SHOW  = 'mv_create_print_brand_name_show';
	const SETTING_ACCENT_COLOR     = 'mv_create_print_accent_color';
	const SETTING_HEADING_COLOR    = 'mv_create_print_heading_color';
	const SETTING_QR               = 'mv_create_print_qr';
	const SETTING_QR_TEXT          = 'mv_create_print_qr_text';

	/**
	 * How-To cards have their own choice, so a site's recipe layouts never
	 * change its How-To printouts. Branding and the QR switch are shared.
	 */
	const SETTING_HOWTO_MODE    = 'mv_create_print_howto_mode';
	const SETTING_HOWTO_LAYOUT  = 'mv_create_print_howto_layout';
	const SETTING_HOWTO_OFFERED = 'mv_create_print_howto_offered_layouts';
	const SETTING_HOWTO_QR_TEXT = 'mv_create_print_howto_qr_text';

	/**
	 * Today's print page. Always available, never gated, the last fallback.
	 */
	const CLASSIC = 'classic';

	/**
	 * What the Print Picker gives in Classic's place.
	 */
	const TWO_COLUMN = 'two-column';

	/**
	 * Purpose groups, in the order readers and the admin see them. Every layout
	 * prints from the browser; the `pdf` group is laid out for saving as a PDF
	 * (color, clickable links).
	 */
	const GROUP_QUICK  = 'quick';
	const GROUP_BINDER = 'binder';
	const GROUP_PDF    = 'pdf';
	const GROUPS       = [ self::GROUP_QUICK, self::GROUP_BINDER, self::GROUP_PDF ];

	const PORTRAIT  = 'portrait';
	const LANDSCAPE = 'landscape';
	const AUTO      = 'auto';

	const MODE_CHOOSE = 'choose';
	const MODE_PICKER = 'picker';
	/**
	 * The publisher asked for the original print page: no layouts, no options.
	 */
	const MODE_CLASSIC = 'classic';

	/**
	 * Setting defaults.
	 */
	const DEFAULT_MODE             = self::MODE_CHOOSE;
	const DEFAULT_ORIENTATION      = self::PORTRAIT;
	const DEFAULT_LAYOUT_PORTRAIT  = self::CLASSIC;
	const DEFAULT_LAYOUT_LANDSCAPE = 'landscape-columns';
	const DEFAULT_OFFERED_LAYOUTS  = [ 'ink-saver', 'two-column', 'large-print', 'pdf-recipe-binder', 'landscape-columns', 'pdf-cookbook', 'pdf-minimal', 'pdf-magazine-spread' ];
	const DEFAULT_PICKER_DEFAULT   = 'two-column';
	const DEFAULT_HOWTO_MODE       = self::MODE_CLASSIC;
	const DEFAULT_HOWTO_LAYOUT     = 'photo-steps';
	const DEFAULT_HOWTO_OFFERED    = [ 'ink-saver', 'two-column', 'large-print', 'photo-steps', 'project-checklist' ];

	/**
	 * Card types the new layouts render. List cards stay on Classic. Each
	 * layout says which of these it prints (`card_types`).
	 */
	const RECIPE     = 'recipe';
	const HOWTO      = 'diy';
	const CARD_TYPES = [ self::RECIPE, self::HOWTO ];

	/**
	 * Photo sizes for a layout's photo slot, best first. Large slots ask for
	 * WP core's 2048px size, then step down; `full` is the last resort.
	 *
	 * @var string[]
	 */
	const SIZES_LARGE = [ '2048x2048', '1536x1536', 'large', 'full' ];

	/**
	 * Every layout, keyed by stored slug, in display order (grouped by purpose).
	 *
	 * Each entry: `label` (admin name), `reader_label` (the short name readers
	 * see in the Print Picker), `description`, `orientation`
	 * (portrait|landscape), `group` (quick|binder|pdf), `image_size` (a
	 * registered size name, or a list of them best first, matched to the
	 * layout's photo slot; layouts without a photo use `large`), `photo`
	 * (whether the layout has a photo slot: defaults to whether it declares an
	 * `image_size`), `card_types` (the cards it prints, `recipe` unless set),
	 * `howto_description` (its description for How-Tos, where that differs)
	 * and `gated` (GateKeeper feature, or null when free).
	 * Filterable through `cre_create_print_layouts`; `gated` always comes from
	 * GateKeeper and `classic` can't be removed.
	 *
	 * @return array<string,array{label:string,reader_label:string,description:string,orientation:string,group:string,image_size:string[],photo:bool,card_types:string[],howto_description:string,gated:string|null}>
	 */
	public static function get_layouts() {
		$layouts = [
			'classic'             => [
				'label'       => __( 'Classic', 'mediavine-create' ),
				'description' => __( 'Today’s print page: your card as it looks on your site.', 'mediavine-create' ),
				'orientation' => self::PORTRAIT,
				'group'       => self::GROUP_QUICK,
				'card_types'  => self::CARD_TYPES,
			],
			'ink-saver'           => [
				'label'       => __( 'Ink saver', 'mediavine-create' ),
				'description' => __( 'Text only with light rules. Uses the least ink.', 'mediavine-create' ),
				'orientation' => self::PORTRAIT,
				'group'       => self::GROUP_QUICK,
				'card_types'  => self::CARD_TYPES,
			],
			'two-column'          => [
				'label'             => __( 'Two-column', 'mediavine-create' ),
				'description'       => __( 'Ingredients on the left, steps on the right. Fits one page.', 'mediavine-create' ),
				'orientation'       => self::PORTRAIT,
				'group'             => self::GROUP_QUICK,
				'image_size'        => 'mv_create_4x3_high_res',
				'card_types'        => self::CARD_TYPES,

				'howto_description' => __( 'Materials and tools on the left, steps with small photos on the right.', 'mediavine-create' ),
			],
			'large-print'         => [
				'label'             => __( 'Large print', 'mediavine-create' ),
				'description'       => __( 'Big type and checkboxes for reading at the counter.', 'mediavine-create' ),
				'orientation'       => self::PORTRAIT,
				'group'             => self::GROUP_QUICK,
				'card_types'        => self::CARD_TYPES,

				'howto_description' => __( 'Big type and checkboxes for reading from across the workbench.', 'mediavine-create' ),
			],
			'photo-steps'         => [
				'label'       => __( 'Photo steps', 'mediavine-create' ),
				'description' => __( 'A photo beside every step, so readers can match their work to yours.', 'mediavine-create' ),
				'orientation' => self::PORTRAIT,
				'group'       => self::GROUP_QUICK,
				'image_size'  => 'mv_create_4x3_high_res',
				'card_types'  => [ self::HOWTO ],
			],
			'pattern'             => [
				'label'       => __( 'Pattern', 'mediavine-create' ),
				'description' => __( 'For knitting, crochet and sewing: materials, sizes, gauge and abbreviations at the top, then rows in two columns with boxes to tick. Put sizes, gauge and abbreviations in the card’s Notes, and start each row with its number, like “Row 1:”.', 'mediavine-create' ),
				'orientation' => self::PORTRAIT,
				'group'       => self::GROUP_QUICK,
				'image_size'  => self::SIZES_LARGE,
				'card_types'  => [ self::HOWTO ],
			],
			// Activity: cards and settings keep the slug it was saved with first.
			'kids-activity'       => [
				'label'       => __( 'Activity', 'mediavine-create' ),
				'description' => __( 'For crafts, classrooms and group projects: a big picture, what you need, then large numbers and large type. Looks good with or without step photos.', 'mediavine-create' ),
				'orientation' => self::PORTRAIT,
				'group'       => self::GROUP_QUICK,
				'image_size'  => 'mv_create_4x3_high_res',
				'card_types'  => [ self::HOWTO ],
			],
			'project-checklist'   => [
				'label'       => __( 'Project', 'mediavine-create' ),
				'description' => __( 'Materials and tools to gather, then steps to tick off, with room for measurements.', 'mediavine-create' ),
				'orientation' => self::PORTRAIT,
				'group'       => self::GROUP_QUICK,
				'card_types'  => [ self::HOWTO ],
			],
			'pdf-recipe-binder'   => [
				'label'       => __( 'Recipe binder', 'mediavine-create' ),
				'description' => __( 'A recipe-binder sheet: colored header, boxed times and room for your own notes.', 'mediavine-create' ),
				'orientation' => self::PORTRAIT,
				'group'       => self::GROUP_BINDER,
				'image_size'  => 'mv_create_4x3_high_res',
			],
			'test-kitchen'        => [
				'label'       => __( 'Test kitchen', 'mediavine-create' ),
				'description' => __( 'Dense and structured, like a cookbook.', 'mediavine-create' ),
				'orientation' => self::PORTRAIT,
				'group'       => self::GROUP_BINDER,
			],
			'landscape-columns'   => [
				'label'        => __( 'Landscape three-column', 'mediavine-create' ),
				'reader_label' => __( 'Three-column', 'mediavine-create' ),
				'description'  => __( 'Ingredients, then steps across two columns.', 'mediavine-create' ),
				'orientation'  => self::LANDSCAPE,
				'group'        => self::GROUP_BINDER,
				'image_size'   => 'mv_create_4x3_high_res',
			],
			'landscape-split'     => [
				'label'        => __( 'Landscape split', 'mediavine-create' ),
				'reader_label' => __( 'Split', 'mediavine-create' ),
				'description'  => __( 'Photo and ingredients left, steps right.', 'mediavine-create' ),
				'orientation'  => self::LANDSCAPE,
				'group'        => self::GROUP_BINDER,
				'image_size'   => self::SIZES_LARGE,
			],
			'photo-header'        => [
				'label'       => __( 'Magazine with photo', 'mediavine-create' ),
				'description' => __( 'Your photo across the top, two columns below.', 'mediavine-create' ),
				'orientation' => self::PORTRAIT,
				'group'       => self::GROUP_BINDER,
				'image_size'  => self::SIZES_LARGE,
			],
			'pdf-cookbook'        => [
				'label'       => __( 'Cookbook', 'mediavine-create' ),
				'description' => __( 'A full-width photo, serif type and a tinted ingredients column.', 'mediavine-create' ),
				'orientation' => self::PORTRAIT,
				'group'       => self::GROUP_PDF,
				'image_size'  => self::SIZES_LARGE,
			],
			'pdf-minimal'         => [
				'label'       => __( 'Minimal', 'mediavine-create' ),
				'description' => __( 'Clean type and white space, with color only on numbers and links.', 'mediavine-create' ),
				'orientation' => self::PORTRAIT,
				'group'       => self::GROUP_PDF,
				'image_size'  => 'mv_create_1x1_high_res',
			],
			'pdf-magazine-spread' => [
				'label'       => __( 'Magazine spread', 'mediavine-create' ),
				'description' => __( 'Landscape: your photo on one side, the recipe on the other.', 'mediavine-create' ),
				'orientation' => self::LANDSCAPE,
				'group'       => self::GROUP_PDF,
				'image_size'  => self::SIZES_LARGE,
			],
		];

		/**
		 * Filters the print layout registry.
		 *
		 * Gates can't be changed here: every layout's `gated` comes from
		 * GateKeeper (unknown slugs are premium). `classic` is always kept.
		 *
		 * @param array $layouts Slug => {label, reader_label, description, orientation, group, image_size, photo, card_types, howto_description}.
		 */
		$filtered = apply_filters( 'cre_create_print_layouts', $layouts );
		$filtered = is_array( $filtered ) ? $filtered : $layouts;

		$normalized = [];
		foreach ( $filtered as $slug => $layout ) {
			if ( ! is_string( $slug ) || sanitize_key( $slug ) !== $slug || ! is_array( $layout ) ) {
				continue;
			}

			$label      = isset( $layout['label'] ) ? (string) $layout['label'] : $slug;
			$image_size = isset( $layout['image_size'] ) ? $layout['image_size'] : null;

			$normalized[ $slug ] = [
				'label'             => $label,
				'reader_label'      => isset( $layout['reader_label'] ) && '' !== (string) $layout['reader_label'] ? (string) $layout['reader_label'] : $label,
				'description'       => isset( $layout['description'] ) ? (string) $layout['description'] : '',
				'orientation'       => ( isset( $layout['orientation'] ) && self::LANDSCAPE === $layout['orientation'] ) ? self::LANDSCAPE : self::PORTRAIT,
				'group'             => ( isset( $layout['group'] ) && in_array( $layout['group'], self::GROUPS, true ) ) ? $layout['group'] : self::GROUP_QUICK,
				'image_size'        => self::normalize_image_sizes( $image_size ),
				'photo'             => isset( $layout['photo'] ) ? (bool) $layout['photo'] : ! empty( $image_size ),
				'card_types'        => isset( $layout['card_types'] ) ? array_values( array_intersect( self::CARD_TYPES, (array) $layout['card_types'] ) ) : [ self::RECIPE ],

				'howto_description' => isset( $layout['howto_description'] ) ? (string) $layout['howto_description'] : '',

				'gated'             => GateKeeper::print_layout_feature( $slug ),
			];
		}

		// Classic is the last fallback everywhere: always present, portrait, ungated.
		if ( isset( $normalized[ self::CLASSIC ] ) ) {
			$normalized[ self::CLASSIC ]['orientation'] = self::PORTRAIT;
			$normalized[ self::CLASSIC ]['card_types']  = self::CARD_TYPES;
		} else {
			$classic                 = $layouts[ self::CLASSIC ];
			$classic['reader_label'] = $classic['label'];
			$classic['image_size']   = self::normalize_image_sizes( null );
			$classic['photo']        = false;

			$classic['howto_description'] = '';
			$classic['gated']             = null;
			$normalized                   = [ self::CLASSIC => $classic ] + $normalized;
		}

		return $normalized;
	}

	/**
	 * Reader-facing names of the purpose groups, in display order.
	 *
	 * @return array<string,string> Group key => name.
	 */
	public static function group_labels() {
		return [
			self::GROUP_QUICK  => __( 'Quick Prints', 'mediavine-create' ),
			self::GROUP_BINDER => __( 'Quality Prints', 'mediavine-create' ),
			self::GROUP_PDF    => __( 'Best as PDF', 'mediavine-create' ),
		];
	}

	/**
	 * A registry `image_size` as a clean list of size names, best first,
	 * always ending in `large` then `full`.
	 *
	 * @param mixed $sizes Size name, list of names, or null.
	 * @return string[]
	 */
	private static function normalize_image_sizes( $sizes ) {
		$list = [];
		foreach ( (array) $sizes as $size ) {
			if ( is_string( $size ) && '' !== $size ) {
				$list[] = $size;
			}
		}
		$list[] = 'large';
		$list[] = 'full';

		return array_values( array_unique( $list ) );
	}

	/**
	 * One registry entry, or null for an unknown slug.
	 *
	 * @param string $slug Layout slug.
	 * @return array|null
	 */
	public static function get_layout( $slug ) {
		if ( ! is_string( $slug ) ) {
			return null;
		}

		$layouts = self::get_layouts();

		return isset( $layouts[ $slug ] ) ? $layouts[ $slug ] : null;
	}

	/**
	 * Slugs in display order (purpose group, then registry order), optionally
	 * narrowed by orientation and group.
	 *
	 * @param string|null $orientation `portrait`, `landscape`, or null for both.
	 * @param string|null $group       `quick`, `binder`, `pdf`, or null for all.
	 * @param string      $card_type   Only layouts that print this card type.
	 * @return string[]
	 */
	public static function get_slugs( $orientation = null, $group = null, $card_type = self::RECIPE ) {
		$layouts = self::get_layouts();
		$slugs   = [];
		foreach ( self::GROUPS as $g ) {
			if ( null !== $group && $group !== $g ) {
				continue;
			}
			foreach ( $layouts as $slug => $layout ) {
				if ( $g !== $layout['group'] || ! in_array( $card_type, $layout['card_types'], true ) ) {
					continue;
				}
				if ( null !== $orientation && $orientation !== $layout['orientation'] ) {
					continue;
				}
				$slugs[] = $slug;
			}
		}

		return $slugs;
	}

	/**
	 * Registry entries as setting `data.options`, with each option's gate.
	 *
	 * Same option shape as the card_style setting (`label`, `value`, optional
	 * `gated`), plus `description`, `orientation` and `group` so the admin
	 * needs no copy of the registry.
	 *
	 * @param string|null $orientation `portrait`, `landscape`, or null for both.
	 * @param string      $card_type   `recipe` or `diy`.
	 * @return array[]
	 */
	public static function setting_options( $orientation = null, $card_type = self::RECIPE ) {
		$layouts = self::get_layouts();
		$options = [];

		foreach ( self::get_slugs( $orientation, null, $card_type ) as $slug ) {
			$howto  = self::HOWTO === $card_type && '' !== $layouts[ $slug ]['howto_description'];
			$gate   = GateKeeper::print_layout_feature( $slug, $card_type );
			$option = [
				'label'       => $layouts[ $slug ]['label'],
				'value'       => $slug,
				'description' => $layouts[ $slug ][ $howto ? 'howto_description' : 'description' ],
				'orientation' => $layouts[ $slug ]['orientation'],
				'group'       => $layouts[ $slug ]['group'],
			];
			if ( null !== $gate ) {
				$option['gated'] = $gate;
			}
			$options[] = $option;
		}

		return $options;
	}

	/**
	 * The purpose groups as setting `data.groups` (admin subheadings).
	 *
	 * @return array[] [{value, label}], in display order.
	 */
	public static function setting_groups() {
		$groups = [];
		foreach ( self::group_labels() as $value => $label ) {
			$groups[] = [
				'value' => $value,
				'label' => $label,
			];
		}

		return $groups;
	}

	/**
	 * Validate a raw layout slug (e.g. a query param) against the registry.
	 *
	 * Never echoes the input: returns a registered slug or ''.
	 *
	 * @param mixed  $raw       Raw value.
	 * @param string $card_type The layout must print this card type.
	 * @return string Registered slug, or '' when invalid.
	 */
	public static function sanitize_layout_slug( $raw, $card_type = self::RECIPE ) {
		$layout = is_string( $raw ) && '' !== $raw ? self::get_layout( $raw ) : null;

		return null !== $layout && in_array( $card_type, $layout['card_types'], true ) ? $raw : '';
	}

	/**
	 * Decode a stored layout list (JSON string or array) into registered
	 * print layout slugs, in display order, without duplicates.
	 *
	 * @param mixed  $value     Stored value.
	 * @param string $card_type `recipe` or `diy`.
	 * @return string[] Possibly empty.
	 */
	public static function decode_layout_list( $value, $card_type = self::RECIPE ) {
		if ( is_string( $value ) ) {
			$value = json_decode( $value, true );
		}
		if ( ! is_array( $value ) ) {
			return [];
		}

		$wanted = array_filter( $value, 'is_string' );

		return array_values( array_intersect( self::get_slugs( null, null, $card_type ), $wanted ) );
	}

	/**
	 * The publisher's print mode, as stored (`choose`, `picker` or `classic`).
	 *
	 * @param string $card_type `recipe` or `diy`.
	 * @return string
	 */
	public static function get_stored_mode( $card_type = self::RECIPE ) {
		$howto   = self::HOWTO === $card_type;
		$default = $howto ? self::DEFAULT_HOWTO_MODE : self::DEFAULT_MODE;
		$mode    = Settings::get_setting( $howto ? self::SETTING_HOWTO_MODE : self::SETTING_MODE, $default );

		return in_array( $mode, [ self::MODE_CHOOSE, self::MODE_PICKER, self::MODE_CLASSIC ], true ) ? $mode : $default;
	}

	/**
	 * The print mode readers get: `picker` only while the Print Picker is accessible.
	 *
	 * How-Tos stay on Classic, whatever is stored, until the plan has their layouts.
	 *
	 * @param bool   $bypass_gates Ignore gating (admin preview).
	 * @param string $card_type    `recipe` or `diy`.
	 * @return string
	 */
	public static function get_mode( $bypass_gates = false, $card_type = self::RECIPE ) {
		$mode = self::get_stored_mode( $card_type );

		if ( self::HOWTO === $card_type ) {
			return $bypass_gates || GateKeeper::can_access( GateKeeper::FEATURE_PRINT_HOWTO ) ? $mode : self::MODE_CLASSIC;
		}

		if ( self::MODE_PICKER === $mode && ! $bypass_gates && ! GateKeeper::can_access( GateKeeper::FEATURE_PRINT_PICKER ) ) {
			return self::MODE_CHOOSE;
		}

		return $mode;
	}

	/**
	 * Layouts offered in the Print Picker, in display order. Classic is not one
	 * of them: a saved list that names it gets Two-column there instead. The
	 * stored value is left as the publisher saved it.
	 *
	 * @param bool   $apply_gates Drop layouts the site can't access (render time).
	 * @param string $card_type   `recipe` or `diy`.
	 * @return string[] Never empty.
	 */
	public static function get_offered_layouts( $apply_gates = true, $card_type = self::RECIPE ) {
		if ( self::HOWTO === $card_type ) {
			if ( $apply_gates && ! GateKeeper::can_access( GateKeeper::FEATURE_PRINT_HOWTO ) ) {
				return [ self::CLASSIC ];
			}
			$offered = array_values( array_diff( self::decode_layout_list( Settings::get_setting( self::SETTING_HOWTO_OFFERED ), self::HOWTO ), [ self::CLASSIC ] ) );
			$offered = $offered ? $offered : self::decode_layout_list( self::DEFAULT_HOWTO_OFFERED, self::HOWTO );

			return $offered ? $offered : [ self::CLASSIC ];
		}

		$offered = self::decode_layout_list( Settings::get_setting( self::SETTING_OFFERED_LAYOUTS ) );
		if ( empty( $offered ) ) {
			$offered = self::decode_layout_list( self::DEFAULT_OFFERED_LAYOUTS );
		}

		if ( in_array( self::CLASSIC, $offered, true ) ) {
			$offered = self::decode_layout_list( array_merge( array_diff( $offered, [ self::CLASSIC ] ), [ self::TWO_COLUMN ] ) );
		}

		if ( $apply_gates ) {
			$offered = array_values( array_filter( $offered, [ GateKeeper::class, 'can_access_print_layout' ] ) );
		}

		return empty( $offered ) ? [ self::CLASSIC ] : $offered;
	}

	/**
	 * The layout the Print Picker starts on: the stored default when it is
	 * offered (and accessible), else the first offered layout.
	 *
	 * @param bool   $apply_gates Drop layouts the site can't access (render time).
	 * @param string $card_type   `recipe` or `diy`.
	 * @return string
	 */
	public static function get_picker_default( $apply_gates = true, $card_type = self::RECIPE ) {
		$offered = self::get_offered_layouts( $apply_gates, $card_type );
		$default = self::HOWTO === $card_type
			? self::get_howto_layout()
			: Settings::get_setting( self::SETTING_PICKER_DEFAULT, self::DEFAULT_PICKER_DEFAULT );
		if ( self::CLASSIC === $default ) {
			$default = self::TWO_COLUMN;
		}

		return in_array( $default, $offered, true ) ? $default : $offered[0];
	}

	/**
	 * The publisher's How-To layout: what readers get, or what the Print
	 * Picker starts on.
	 *
	 * @return string
	 */
	public static function get_howto_layout() {
		$stored = self::sanitize_layout_slug( Settings::get_setting( self::SETTING_HOWTO_LAYOUT, self::DEFAULT_HOWTO_LAYOUT ), self::HOWTO );

		return '' !== $stored ? $stored : self::DEFAULT_HOWTO_LAYOUT;
	}

	/**
	 * The card's own print layout, or '' when it follows the site's settings:
	 * nothing chosen, no plan for it, or a layout that is gone, locked or for
	 * another card type. The stored choice is never changed.
	 *
	 * @param mixed  $stored    The published card's `print_layout`.
	 * @param string $card_type `recipe` or `diy`.
	 * @return string
	 */
	public static function card_layout( $stored, $card_type = self::RECIPE ) {
		$slug = self::sanitize_layout_slug( $stored, $card_type );
		if ( '' === $slug || ! GateKeeper::can_access( GateKeeper::FEATURE_PRINT_CARD_LAYOUT ) ) {
			return '';
		}

		return GateKeeper::can_access_print_layout( $slug, $card_type ) ? $slug : '';
	}

	/**
	 * Whether publishing gives the card a different print layout than readers have now.
	 *
	 * @param int    $creation_id Card ID.
	 * @param object $new         The card about to be published.
	 * @return bool
	 */
	public static function card_layout_changed( $creation_id, $new ) {
		$row = Plugin::$models_v2->mv_creations->find_one( $creation_id );
		$old = $row && ! empty( $row->published ) ? json_decode( $row->published, true ) : null;
		if ( ! is_array( $old ) ) {
			return false;
		}

		return ( empty( $old['print_layout'] ) ? '' : $old['print_layout'] ) !== ( empty( $new->print_layout ) ? '' : $new->print_layout );
	}

	/**
	 * The stored layout for one orientation, validated against the registry.
	 *
	 * @param string $orientation `portrait` or `landscape`.
	 * @return string
	 */
	public static function get_orientation_layout( $orientation ) {
		if ( self::LANDSCAPE === $orientation ) {
			$stored = self::sanitize_layout_slug( Settings::get_setting( self::SETTING_LAYOUT_LANDSCAPE, self::DEFAULT_LAYOUT_LANDSCAPE ) );
			$layout = self::get_layout( $stored );

			return ( $layout && self::LANDSCAPE === $layout['orientation'] ) ? $stored : self::DEFAULT_LAYOUT_LANDSCAPE;
		}

		$stored = self::sanitize_layout_slug( Settings::get_setting( self::SETTING_LAYOUT_PORTRAIT, self::DEFAULT_LAYOUT_PORTRAIT ) );
		$layout = self::get_layout( $stored );

		return ( $layout && self::PORTRAIT === $layout['orientation'] ) ? $stored : self::DEFAULT_LAYOUT_PORTRAIT;
	}

	/**
	 * Resolve the one layout a print request renders.
	 *
	 * Order: card type (Lists ⇒ classic; How-Tos read their own settings) ⇒ the card's own
	 * layout (`print_layout`, see card_layout()) ⇒ `layout` param ⇒
	 * mode default (Picker default, or the orientation's layout with Auto
	 * deciding per recipe) ⇒ GateKeeper::get_accessible_print_layout().
	 *
	 * Without `$bypass_gates` a `layout` param is honored only when it is
	 * `classic` or a layout the publisher exposes (in Picker mode `classic`
	 * needs `fallback`, the print page's own no-JS / renderer-error escape
	 * hatch): an offered layout in Picker mode, the configured
	 * portrait/landscape layout otherwise. Anything else falls back to the
	 * default. With `$bypass_gates` (nonce-checked admin preview) any
	 * registered layout is honored ungated. `card_preview` (an editor previewing
	 * a card) honors any layout the plan has. Neither preview uses the card's own
	 * layout: they show the site's settings unless `layout` names one.
	 *
	 * @param array             $params           Request params: `layout` (string).
	 * @param array|object|null $creation_payload The card (array or object) with at least `type`;
	 *                                            for Auto also `supplies`, `instructions`,
	 *                                            `notes` and an image (see suggest_orientation()).
	 * @param bool              $bypass_gates     Ignore gating (admin preview only).
	 * @return array{layout:string,orientation:string,why:string,requested:string,downgraded:bool,suggestion:array|null}
	 *     `why` is one of: card_type, card, param, picker_default, setting, auto.
	 *     `requested` is the slug before gating; `downgraded` is true when gating changed it.
	 *     `suggestion` is the suggest_orientation() result when Auto decided, else null.
	 */
	public static function resolve( array $params, $creation_payload = null, $bypass_gates = false ) {
		$payload    = self::payload_to_array( $creation_payload );
		$why        = '';
		$requested  = '';
		$suggestion = null;

		$type = isset( $payload['type'] ) ? (string) $payload['type'] : '';
		if ( '' !== $type && ! in_array( $type, self::CARD_TYPES, true ) ) {
			$why       = 'card_type';
			$requested = self::CLASSIC;
		}

		// The classic print page: no param or other print setting changes it.
		$type  = self::HOWTO === $type ? self::HOWTO : self::RECIPE;
		$howto = self::HOWTO === $type;

		$card_preview = ! empty( $params['card_preview'] );
		// The print page's own way out when a layout can't render still gets Classic.
		$escape = ! empty( $params['fallback'] ) && isset( $params['layout'] ) && self::CLASSIC === $params['layout'];
		if ( '' === $why && ! $bypass_gates && ! $card_preview && ! $escape ) {
			$own = self::card_layout( isset( $payload['print_layout'] ) ? $payload['print_layout'] : '', $type );
			if ( '' !== $own ) {
				$why       = 'card';
				$requested = $own;
			}
		}

		if ( '' === $why && $card_preview && isset( $params['layout'] ) ) {
			$requested = self::sanitize_layout_slug( $params['layout'], $type );
			$why       = '' !== $requested ? 'param' : '';
		}

		if ( '' === $why && ! $bypass_gates && self::MODE_CLASSIC === self::get_mode( false, $type ) ) {
			$why       = 'setting';
			$requested = self::CLASSIC;
		}

		// Explicit layout param.
		if ( '' === $why && isset( $params['layout'] ) ) {
			$param = self::sanitize_layout_slug( $params['layout'], $type );
			// Classic left the Print Picker, so an old link to it gets Two-column
			// (the picker's default where Two-column isn't offered).
			// The print page's own fallback to Classic says so and still gets it.
			if ( self::CLASSIC === $param && ! $bypass_gates && empty( $params['fallback'] ) && self::MODE_PICKER === self::get_mode( false, $type ) ) {
				$param = $howto ? '' : self::TWO_COLUMN;
			}
			if ( '' !== $param && ( $bypass_gates || self::param_is_exposed( $param, $type ) ) ) {
				$why       = 'param';
				$requested = $param;
			}
		}

		// Publisher defaults.
		if ( '' === $why ) {
			if ( self::MODE_PICKER === self::get_mode( $bypass_gates, $type ) ) {
				$why       = 'picker_default';
				$requested = self::get_picker_default( ! $bypass_gates, $type );
			} elseif ( $howto ) {
				$why       = 'setting';
				$requested = self::get_howto_layout();
			} else {
				$orientation = self::get_effective_orientation_setting( $bypass_gates );
				$why         = 'setting';
				if ( self::AUTO === $orientation ) {
					$why         = 'auto';
					$suggestion  = self::suggest_orientation( $payload );
					$orientation = $suggestion['orientation'];
				}
				$requested = self::get_orientation_layout( $orientation );
			}
		}

		$layout = ( $bypass_gates || 'card_type' === $why ) ? $requested : GateKeeper::get_accessible_print_layout( $requested, $type );

		$result = [
			'layout'      => $layout,
			'orientation' => '',
			'why'         => $why,
			'requested'   => $requested,
			'downgraded'  => $layout !== $requested,
			'suggestion'  => $suggestion,
		];

		/**
		 * Filters the resolved print layout.
		 *
		 * The returned `layout` must be a registered slug; anything else
		 * falls back to Classic. `orientation` always follows the layout.
		 *
		 * @param array             $result           See Print_Layouts::resolve().
		 * @param array             $params           Request params.
		 * @param array|object|null $creation_payload The card.
		 * @param bool              $bypass_gates     Whether gating was bypassed.
		 */
		$filtered = apply_filters( 'cre_create_print_layout', $result, $params, $creation_payload, $bypass_gates );
		if ( is_array( $filtered ) && isset( $filtered['layout'] ) ) {
			$result = array_merge( $result, $filtered );
		}

		$entry = self::get_layout( $result['layout'] );
		if ( null === $entry ) {
			$result['layout'] = self::CLASSIC;
			$entry            = self::get_layout( self::CLASSIC );
		}
		$result['orientation'] = $entry['orientation'];

		return $result;
	}

	/**
	 * Whether a reader-supplied layout param names a layout the publisher exposes.
	 *
	 * @param string $slug      Registered print layout slug.
	 * @param string $card_type `recipe` or `diy`.
	 * @return bool
	 */
	private static function param_is_exposed( $slug, $card_type = self::RECIPE ) {
		if ( self::CLASSIC === $slug ) {
			return true;
		}

		if ( self::MODE_PICKER === self::get_mode( false, $card_type ) ) {
			return in_array( $slug, self::get_offered_layouts( true, $card_type ), true );
		}

		if ( self::HOWTO === $card_type ) {
			return self::get_howto_layout() === $slug;
		}

		$exposed = [ self::get_orientation_layout( self::PORTRAIT ) ];
		if ( self::PORTRAIT !== self::get_effective_orientation_setting( false ) ) {
			$exposed[] = self::get_orientation_layout( self::LANDSCAPE );
		}

		return in_array( $slug, $exposed, true );
	}

	/**
	 * The stored orientation, narrowed to `portrait` while landscape/Auto are locked.
	 *
	 * @param bool $bypass_gates Ignore gating (admin preview).
	 * @return string `portrait`, `landscape` or `auto`.
	 */
	private static function get_effective_orientation_setting( $bypass_gates ) {
		$orientation = Settings::get_setting( self::SETTING_ORIENTATION, self::DEFAULT_ORIENTATION );
		if ( ! in_array( $orientation, [ self::PORTRAIT, self::LANDSCAPE, self::AUTO ], true ) ) {
			return self::DEFAULT_ORIENTATION;
		}

		if ( self::PORTRAIT !== $orientation && ! $bypass_gates && ! GateKeeper::can_access( GateKeeper::FEATURE_PRINT_LAYOUTS ) ) {
			return self::PORTRAIT;
		}

		return $orientation;
	}

	/**
	 * Layouts the reader can switch between on the print page: the offered,
	 * accessible layouts in picker mode. Empty in "Choose for the reader" mode.
	 *
	 * @param string $card_type `recipe` or `diy`.
	 * @return string[]
	 */
	public static function reader_choices( $card_type = self::RECIPE ) {
		return self::MODE_PICKER === self::get_mode( false, $card_type ) ? self::get_offered_layouts( true, $card_type ) : [];
	}

	/**
	 * Suggest a print orientation for a recipe from its data (the Auto setting).
	 *
	 * PHP port of `.context/print-layouts/variants/layout-suggest.js` (pure
	 * arithmetic, calibrated against rendered Letter PDFs). Both orientations
	 * have the same printable area; the estimate is each layout's height
	 * demand in text lines divided by its capacity. Landscape wins when
	 * portrait overflows (> 1.0) and landscape is at least 0.06 less crowded.
	 * Parity with the JS is pinned by tests/fixtures/print/layout-suggest-cases.json.
	 *
	 * @param array $payload Card data: `supplies` (list of {type, group, original_text}),
	 *                       `instructions` (HTML), `notes` (HTML), and an image
	 *                       (`thumbnail_uri`, `image_url` or `local_image`).
	 * @return array{orientation:string,confidence:float,reasons:string[],estimate:array{portrait:float,landscape:float},features:array}
	 */
	public static function suggest_orientation( array $payload ) {
		// Column capacities in 10.5pt lines and characters per line, measured
		// from the rendered Two-column and Landscape three-column layouts.
		$p = [
			'ing_chars'   => 36,
			'step_chars'  => 68,
			'notes_chars' => 62,
			'head'        => 9,
			'foot'        => 5,
			'lines'       => 48,
		];
		$l = [
			'col_chars' => 46,
			'foot'      => 5,
			'col_lines' => 30,
		];

		$f = self::suggest_features( $payload );

		// Portrait: ingredients beside steps, notes full width in two columns below.
		$ing_p = 0;
		foreach ( $f['ing_lens'] as $n ) {
			$ing_p += self::text_lines( $n, $p['ing_chars'] );
		}
		$ing_p += $f['headings'] * 1.6 + 2;

		$step_p = 0;
		foreach ( $f['step_lens'] as $n ) {
			$step_p += self::text_lines( $n, $p['step_chars'] ) + 0.35;
		}
		$step_p += $f['stepGroups'] * 1.6 + 2;

		$notes_p = $f['notes'] ? ceil( $f['notes'] / $p['notes_chars'] ) / 2 * 0.9 + 2.5 : 0;

		// Both layouts first set notes in smaller type: notes × 0.8.
		$portrait = ( $p['head'] + max( $ing_p, $step_p ) + $notes_p * 0.8 + $p['foot'] ) / $p['lines'];

		// Landscape: col 1 = ingredients + QR; cols 2–3 = steps then notes.
		$ing_l = 0;
		foreach ( $f['ing_lens'] as $n ) {
			$ing_l += self::text_lines( $n, $l['col_chars'] );
		}
		$ing_l += $f['headings'] * 1.6 + 2;

		$step_l = 0;
		foreach ( $f['step_lens'] as $n ) {
			$step_l += self::text_lines( $n, $l['col_chars'] ) + 0.4;
		}
		$step_l += $f['stepGroups'] * 1.6 + 2;

		$notes_l = $f['notes'] ? ceil( $f['notes'] / $l['col_chars'] ) * 0.82 + 2 : 0;

		// The QR footer sits under the ingredients when there is room, else it ends the step flow.
		$qr_in_col1 = $ing_l + $l['foot'] <= $l['col_lines'];
		$col1       = ( $ing_l + ( $qr_in_col1 ? $l['foot'] : 0 ) ) / $l['col_lines'];
		$flow       = ( $step_l + $notes_l * 0.8 + ( $qr_in_col1 ? 0 : $l['foot'] ) ) / ( 2 * $l['col_lines'] );
		$landscape  = max( $col1, $flow );

		$gain    = $portrait - $landscape;
		$wasted  = $ing_p - $step_p;
		$reasons = [];

		if ( $portrait > 1.0 && $gain > 0.06 ) {
			$orientation = self::LANDSCAPE;
			if ( $f['ingredients'] >= 15 || $f['ingredientGroups'] >= 2 ) {
				$reasons[] = $f['ingredientGroups'] > 1
					/* translators: 1: number of ingredients, 2: number of ingredient groups */
					? sprintf( _n( '%1$d ingredients in %2$d groups — a wide page keeps the whole list in its own column beside the steps', '%1$d ingredients in %2$d groups — a wide page keeps the whole list in its own column beside the steps', $f['ingredients'], 'mediavine-create' ), $f['ingredients'], $f['ingredientGroups'] )
					/* translators: %d: number of ingredients */
					: sprintf( _n( '%d ingredient — a wide page keeps the whole list in its own column beside the steps', '%d ingredients — a wide page keeps the whole list in its own column beside the steps', $f['ingredients'], 'mediavine-create' ), $f['ingredients'] );
			}
			if ( $wasted > -6 ) {
				$reasons[] = __( 'On a tall page the ingredient list runs about as long as the steps, so notes get pushed to the bottom', 'mediavine-create' );
			}
			if ( $f['notes'] > 600 ) {
				/* translators: %s: number of characters in the notes */
				$reasons[] = sprintf( __( 'Long notes (%s characters) flow into the third column instead of crowding the bottom of the page', 'mediavine-create' ), number_format_i18n( $f['notes'] ) );
			} elseif ( $f['notes'] > 300 ) {
				$reasons[] = __( 'Notes fit beside the last steps instead of in a band at the bottom', 'mediavine-create' );
			}
			if ( $f['steps'] >= 12 || $f['stepGroups'] >= 2 ) {
				$reasons[] = $f['stepGroups'] >= 2
					/* translators: 1: number of steps, 2: number of stages */
					? sprintf( _n( '%1$d step in %2$d stages read across two short columns', '%1$d steps in %2$d stages read across two short columns', $f['steps'], 'mediavine-create' ), $f['steps'], $f['stepGroups'] )
					/* translators: %d: number of steps */
					: sprintf( _n( '%d step read across two short columns', '%d steps read across two short columns', $f['steps'], 'mediavine-create' ), $f['steps'] );
			}
			$reasons[] = __( 'Fits one page at a larger type size in landscape than in portrait', 'mediavine-create' );
			if ( $f['photo'] && $col1 > 0.85 ) {
				$reasons[] = __( 'Trade-off: the ingredient column is full, so the photo is left off to keep type large', 'mediavine-create' );
			}
			if ( $f['longestIngredient'] > 90 ) {
				/* translators: %d: number of characters */
				$reasons[] = sprintf( __( 'Trade-off: the longest ingredient line (%d characters) wraps in the narrower landscape column', 'mediavine-create' ), $f['longestIngredient'] );
			}
		} else {
			$orientation = self::PORTRAIT;
			$reasons[]   = $portrait <= 1.0
				? __( 'Fits one portrait page at full type size — keep the familiar printout', 'mediavine-create' )
				: __( 'Landscape would not fit noticeably more on the page', 'mediavine-create' );
			if ( $f['ingredients'] < 15 && $f['ingredientGroups'] < 2 ) {
				/* translators: %d: number of ingredients */
				$reasons[] = sprintf( __( 'Short ingredient list (%d) sits comfortably beside the steps', 'mediavine-create' ), $f['ingredients'] );
			}
			if ( $f['notes'] <= 300 ) {
				$reasons[] = $f['notes']
					? __( 'Short notes fit under the steps', 'mediavine-create' )
					: __( 'No notes to place', 'mediavine-create' );
			} elseif ( $portrait <= 1.0 ) {
				/* translators: %s: number of characters in the notes */
				$reasons[] = sprintf( __( 'Notes (%s characters) still fit under the steps in slightly smaller type', 'mediavine-create' ), number_format_i18n( $f['notes'] ) );
			}
			if ( $f['photo'] ) {
				$reasons[] = __( 'Portrait leaves room for the photo at the top', 'mediavine-create' );
			}
		}

		// Confidence: distance from the decision boundary, 0.5–0.95.
		$margin     = self::LANDSCAPE === $orientation
			? min( $portrait - 1.0, $gain - 0.06 )
			: max( 1.0 - $portrait, 0.06 - $gain );
		$confidence = self::js_round( max( 0.5, min( 0.95, 0.6 + $margin * 2.5 ) ), 2 );

		return [
			'orientation' => $orientation,
			'confidence'  => $confidence,
			'reasons'     => $reasons,
			'estimate'    => [
				'portrait'  => self::js_round( $portrait, 2 ),
				'landscape' => self::js_round( $landscape, 2 ),
			],
			'features'    => [
				'ingredients'       => $f['ingredients'],
				'ingredientGroups'  => $f['ingredientGroups'],
				'longestIngredient' => $f['longestIngredient'],
				'steps'             => $f['steps'],
				'stepGroups'        => $f['stepGroups'],
				'avgStep'           => $f['avgStep'],
				'maxStep'           => $f['maxStep'],
				'notes'             => $f['notes'],
				'photo'             => $f['photo'],
			],
		];
	}

	/**
	 * Measure the card for suggest_orientation().
	 *
	 * @param array $payload Card data.
	 * @return array
	 */
	private static function suggest_features( array $payload ) {
		$supplies = isset( $payload['supplies'] ) && is_array( $payload['supplies'] ) ? $payload['supplies'] : [];

		$ing_lens = [];
		$groups   = [];
		foreach ( $supplies as $supply ) {
			$supply = (array) $supply;
			if ( ! isset( $supply['type'] ) || 'ingredients' !== $supply['type'] ) {
				continue;
			}
			$group = ! empty( $supply['group'] ) ? (string) $supply['group'] : 'mv-has-no-group';
			if ( ! in_array( $group, $groups, true ) ) {
				$groups[] = $group;
			}
			$ing_lens[] = self::js_length( self::strip_text( isset( $supply['original_text'] ) ? $supply['original_text'] : '' ) );
		}

		// The unnamed lead group only counts once named groups exist.
		$named = count( array_diff( $groups, [ 'mv-has-no-group' ] ) );

		$instructions = isset( $payload['instructions'] ) ? (string) $payload['instructions'] : '';
		$step_lens    = [];
		if ( preg_match_all( '/<li[\s\S]*?<\/li>/i', $instructions, $matches ) ) {
			foreach ( $matches[0] as $item ) {
				$text = self::strip_text( $item );
				if ( '' !== $text ) {
					$step_lens[] = self::js_length( $text );
				}
			}
		}
		$step_groups = preg_match_all( '/<h[1-6]/i', $instructions );

		$photo = false;
		foreach ( [ 'local_image', 'thumbnail_uri', 'image_url' ] as $key ) {
			if ( ! empty( $payload[ $key ] ) ) {
				$photo = true;
				break;
			}
		}

		return [
			'ingredients'       => count( $ing_lens ),
			'ingredientGroups'  => $named ? count( $groups ) : 0,
			'headings'          => $named,
			'longestIngredient' => $ing_lens ? max( $ing_lens ) : 0,
			'ing_lens'          => $ing_lens,
			'steps'             => count( $step_lens ),
			'stepGroups'        => (int) $step_groups,
			'avgStep'           => $step_lens ? (int) self::js_round( array_sum( $step_lens ) / count( $step_lens ), 0 ) : 0,
			'maxStep'           => $step_lens ? max( $step_lens ) : 0,
			'step_lens'         => $step_lens,
			'notes'             => self::js_length( self::strip_text( isset( $payload['notes'] ) ? $payload['notes'] : '' ) ),
			'photo'             => $photo,
		];
	}

	/**
	 * Card HTML to measurable plain text (shortcodes, tags and entities removed).
	 *
	 * Matches the JS `strip()`: entities count as one character, whitespace
	 * (incl. Unicode spaces, as JS `\s`) collapses to one space.
	 *
	 * @param mixed $html Card HTML.
	 * @return string
	 */
	private static function strip_text( $html ) {
		$text = wp_check_invalid_utf8( (string) $html, true );
		$ws   = '[\s\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}]';

		$text = preg_replace( '/\[[^\]]*\]/u', '', $text );
		$text = preg_replace( '/<[^>]+>/u', ' ', $text );
		$text = str_replace( '&nbsp;', ' ', $text );
		$text = preg_replace( '/&[a-z#0-9]+;/iu', 'x', $text );
		$text = preg_replace( '/' . $ws . '+/u', ' ', $text );
		$text = preg_replace( '/^' . $ws . '+|' . $ws . '+$/u', '', $text );

		return is_string( $text ) ? $text : '';
	}

	/**
	 * String length in UTF-16 code units, as JS `String#length` counts it.
	 *
	 * @param string $text UTF-8 text.
	 * @return int
	 */
	private static function js_length( $text ) {
		if ( '' === $text ) {
			return 0;
		}

		return (int) preg_match_all( '/./us', $text ) + (int) preg_match_all( '/[\x{10000}-\x{10FFFF}]/u', $text );
	}

	/**
	 * Lines a text of `$length` characters wraps to at `$per_line` characters.
	 *
	 * @param int $length   Characters.
	 * @param int $per_line Characters per line.
	 * @return int
	 */
	private static function text_lines( $length, $per_line ) {
		return (int) max( 1, ceil( $length / $per_line ) );
	}

	/**
	 * Round like JS `Math.round(x * 10^p) / 10^p` (half up, not half away from zero).
	 *
	 * @param float $value     Value.
	 * @param int   $precision Decimal places.
	 * @return float
	 */
	private static function js_round( $value, $precision ) {
		$factor = pow( 10, $precision );

		return floor( $value * $factor + 0.5 ) / $factor;
	}

	/**
	 * Normalize a creation (array, object or null) into an array.
	 *
	 * @param mixed $creation_payload Card.
	 * @return array
	 */
	private static function payload_to_array( $creation_payload ) {
		if ( is_object( $creation_payload ) ) {
			return get_object_vars( $creation_payload );
		}

		return is_array( $creation_payload ) ? $creation_payload : [];
	}
}
