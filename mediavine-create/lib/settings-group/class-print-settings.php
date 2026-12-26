<?php

namespace Mediavine\Create\Settings;

use Mediavine\Create\GateKeeper;
use Mediavine\Create\Plugin;
use Mediavine\Create\Print_Payload;
use Mediavine\Create\Print_Layouts;

/**
 * Print settings (CRE-408): how readers print, layouts and branding.
 *
 * Every layout option list comes from the Print_Layouts registry, so labels,
 * descriptions, orientation, purpose group and per-option gates reach the
 * admin through `data.options` (group headings through `data.groups`) with no
 * TypeScript copy. Gates are enforced at render time
 * (Print_Layouts::resolve() / get_offered_layouts()); stored values are never
 * rewritten on a downgrade.
 */
class Print_Settings implements Settings_Group {

	/**
	 * Admin subgroup every print setting renders under.
	 */
	const SUBGROUP = 'print_layouts';

	/**
	 * The print settings.
	 *
	 * @return array[]
	 */
	public static function settings() {
		$group = Plugin::$settings_group . '_print';

		$picker_only = [
			'slug'  => Print_Layouts::SETTING_MODE,
			'oneOf' => [ Print_Layouts::MODE_PICKER ],
		];
		$choose_only = [
			'slug'  => Print_Layouts::SETTING_MODE,
			'oneOf' => [ Print_Layouts::MODE_CHOOSE ],
		];

		return [
			[
				'slug'  => Print_Layouts::SETTING_MODE,
				'value' => Print_Layouts::DEFAULT_MODE,
				'group' => $group,
				'order' => 10,
				'data'  => [
					'type'          => 'select',
					'subgroup'      => self::SUBGROUP,
					'label'         => __( 'How Readers Print', 'mediavine-create' ),
					'instructions'  => __( 'Choose for the reader: Print gives every reader the layout you pick. Let readers choose: the print page opens with the Print Picker, where readers pick from the layouts you offer. Use the classic print page: readers get the original one.', 'mediavine-create' ),
					'default_label' => __( 'Use the classic print page', 'mediavine-create' ),
					'options'       => [
						[
							'label'       => __( 'Use the classic print page', 'mediavine-create' ),
							'value'       => Print_Layouts::MODE_CLASSIC,
							'description' => __( 'Readers get the original print page. The new layouts and options are turned off.', 'mediavine-create' ),
						],
						[
							'label'       => __( 'Choose for the reader', 'mediavine-create' ),
							'value'       => Print_Layouts::MODE_CHOOSE,
							'gated'       => GateKeeper::FEATURE_PRINT_TWO_COLUMN,
							'description' => __( 'Print gives every reader the layout you pick.', 'mediavine-create' ),
						],
						[
							'label'       => __( 'Let readers choose', 'mediavine-create' ),
							'value'       => Print_Layouts::MODE_PICKER,
							'gated'       => GateKeeper::FEATURE_PRINT_PICKER,
							'description' => __( 'The print page opens with the Print Picker: readers pick from layouts you offer.', 'mediavine-create' ),
						],
					],
				],
			],
			[
				'slug'  => Print_Layouts::SETTING_ORIENTATION,
				'value' => Print_Layouts::DEFAULT_ORIENTATION,
				'group' => $group,
				'order' => 20,
				'data'  => [
					'type'               => 'select',
					'subgroup'           => self::SUBGROUP,
					'label'              => __( 'Orientation', 'mediavine-create' ),
					'instructions'       => __( 'Auto prints each recipe whichever way fits it on one page.', 'mediavine-create' ),
					'default_label'      => __( 'Portrait', 'mediavine-create' ),
					'dependent_on_value' => $choose_only,
					'options'            => [
						[
							'label' => __( 'Portrait', 'mediavine-create' ),
							'value' => Print_Layouts::PORTRAIT,
						],
						[
							'label' => __( 'Landscape', 'mediavine-create' ),
							'value' => Print_Layouts::LANDSCAPE,
							'gated' => GateKeeper::FEATURE_PRINT_LAYOUTS,
						],
						[
							'label' => __( 'Auto', 'mediavine-create' ),
							'value' => Print_Layouts::AUTO,
							'gated' => GateKeeper::FEATURE_PRINT_LAYOUTS,
						],
					],
				],
			],
			[
				'slug'  => Print_Layouts::SETTING_LAYOUT_PORTRAIT,
				'value' => Print_Layouts::DEFAULT_LAYOUT_PORTRAIT,
				'group' => $group,
				'order' => 30,
				'data'  => [
					'type'               => 'select',
					'subgroup'           => self::SUBGROUP,
					'label'              => __( 'Portrait Layout', 'mediavine-create' ),
					'instructions'       => __( 'The layout readers get when a recipe prints on a tall page.', 'mediavine-create' ),
					'default_label'      => __( 'Classic', 'mediavine-create' ),
					'dependent_on_value' => $choose_only,
					'options'            => Print_Layouts::setting_options( Print_Layouts::PORTRAIT ),
					'groups'             => Print_Layouts::setting_groups(),
				],
			],
			[
				'slug'  => Print_Layouts::SETTING_LAYOUT_LANDSCAPE,
				'value' => Print_Layouts::DEFAULT_LAYOUT_LANDSCAPE,
				'group' => $group,
				'order' => 40,
				'data'  => [
					'type'               => 'select',
					'subgroup'           => self::SUBGROUP,
					'label'              => __( 'Landscape Layout', 'mediavine-create' ),
					'instructions'       => __( 'The layout readers get when a recipe prints on a wide page (Landscape or Auto orientation).', 'mediavine-create' ),
					'default_label'      => __( 'Landscape three-column', 'mediavine-create' ),
					'dependent_on_value' => [
						'slug'  => Print_Layouts::SETTING_ORIENTATION,
						'oneOf' => [ Print_Layouts::LANDSCAPE, Print_Layouts::AUTO ],
					],
					'options'            => Print_Layouts::setting_options( Print_Layouts::LANDSCAPE ),
					'groups'             => Print_Layouts::setting_groups(),
				],
			],
			[
				'slug'  => Print_Layouts::SETTING_OFFERED_LAYOUTS,
				'value' => wp_json_encode( Print_Layouts::DEFAULT_OFFERED_LAYOUTS ),
				'group' => $group,
				'order' => 50,
				'data'  => [
					'type'               => 'multiselect',
					'subgroup'           => self::SUBGROUP,
					'label'              => __( 'Layouts Readers Can Choose From', 'mediavine-create' ),
					'instructions'       => __( 'The layouts offered in the Print Picker. Offer at least one.', 'mediavine-create' ),
					'default_label'      => __( 'Ink saver, Two-column, Large print, Recipe binder, Landscape three-column, Cookbook, Minimal, Magazine spread', 'mediavine-create' ),
					'gated'              => GateKeeper::FEATURE_PRINT_PICKER,
					'dependent_on_value' => $picker_only,
					'options'            => Print_Layouts::setting_options(),
					'groups'             => Print_Layouts::setting_groups(),
				],
			],
			[
				'slug'  => Print_Layouts::SETTING_PICKER_DEFAULT,
				'value' => Print_Layouts::DEFAULT_PICKER_DEFAULT,
				'group' => $group,
				'order' => 60,
				'data'  => [
					'type'               => 'select',
					'subgroup'           => self::SUBGROUP,
					'label'              => __( 'Print Picker Default', 'mediavine-create' ),
					'instructions'       => __( 'The layout the Print Picker starts on. If it isn’t offered, the first offered layout is used.', 'mediavine-create' ),
					'default_label'      => __( 'Two-column', 'mediavine-create' ),
					'gated'              => GateKeeper::FEATURE_PRINT_PICKER,
					'dependent_on_value' => $picker_only,
					'options'            => Print_Layouts::setting_options(),
					'groups'             => Print_Layouts::setting_groups(),
				],
			],
			[
				'slug'  => Print_Layouts::SETTING_BRANDING,
				'value' => true,
				'group' => $group,
				'order' => 65,
				'data'  => [
					'type'          => 'checkbox',
					'subgroup'      => self::SUBGROUP,
					'label'         => __( 'Show Branding on Printouts', 'mediavine-create' ),
					'instructions'  => __( 'Your logo, name and colors. Turn off for a neutral printout with no logo or name. The QR code is a separate setting.', 'mediavine-create' ),
					'default_label' => __( 'Enabled', 'mediavine-create' ),
					'gated'         => GateKeeper::FEATURE_PRINT_BRANDING,
				],
			],
			[
				'slug'  => Print_Layouts::SETTING_LOGO,
				'value' => 0,
				'group' => $group,
				'order' => 70,
				'data'  => [
					'type'          => 'image',
					'subgroup'      => self::SUBGROUP,
					'label'         => __( 'Logo', 'mediavine-create' ),
					'instructions'  => __( 'Top of every printout. If left blank, your site name will display.', 'mediavine-create' ),
					'default_label' => __( 'Site name', 'mediavine-create' ),
					'gated'         => GateKeeper::FEATURE_PRINT_BRANDING,
					'dependent_on'  => Print_Layouts::SETTING_BRANDING,
				],
			],
			[
				'slug'  => Print_Layouts::SETTING_BRAND_NAME,
				'value' => '',
				'group' => $group,
				'order' => 72,
				'data'  => [
					'type'          => 'text',
					'subgroup'      => self::SUBGROUP,
					'label'         => __( 'Brand Name', 'mediavine-create' ),
					'instructions'  => __( 'If left blank, your site name will display.', 'mediavine-create' ),
					'default_label' => __( 'Site name', 'mediavine-create' ),
					'gated'         => GateKeeper::FEATURE_PRINT_BRANDING,
					'dependent_on'  => Print_Layouts::SETTING_BRANDING,
				],
			],
			[
				'slug'  => Print_Layouts::SETTING_BRAND_NAME_SHOW,
				'value' => true,
				'group' => $group,
				'order' => 74,
				'data'  => [
					'type'          => 'checkbox',
					'subgroup'      => self::SUBGROUP,
					'label'         => __( 'Show Brand Name', 'mediavine-create' ),
					'instructions'  => __( 'Turn off to print your logo without a name beside it.', 'mediavine-create' ),
					'default_label' => __( 'Enabled', 'mediavine-create' ),
					'gated'         => GateKeeper::FEATURE_PRINT_BRANDING,
					'dependent_on'  => Print_Layouts::SETTING_BRANDING,
				],
			],
			[
				'slug'  => Print_Layouts::SETTING_ACCENT_COLOR,
				'value' => '',
				'group' => $group,
				'order' => 80,
				'data'  => [
					'type'                 => 'color',
					'subgroup'             => self::SUBGROUP,
					'label'                => __( 'Accent Color', 'mediavine-create' ),
					'instructions'         => __( 'Links, step numbers and rules. If left blank, your card’s theme color is used, or dark gray if it is too light to show on paper.', 'mediavine-create' ),
					'default_label'        => __( 'Card theme color, or dark gray (#333333) if it is too light', 'mediavine-create' ),
					'gated'                => GateKeeper::FEATURE_PRINT_BRANDING,
					// Effective default, resolved by Print_Payload::default_accent_color():
					// inherit_color's value when it has at least inherit_min_contrast
					// against white, else default_color. The admin mirrors this.
					'default_color'        => Print_Payload::DEFAULT_ACCENT_COLOR,
					'inherit_color'        => Print_Payload::ACCENT_INHERIT_SETTING,
					'inherit_min_contrast' => Print_Payload::MIN_ACCENT_CONTRAST,
					'dependent_on'         => Print_Layouts::SETTING_BRANDING,
				],
			],
			[
				'slug'  => Print_Layouts::SETTING_HEADING_COLOR,
				'value' => '',
				'group' => $group,
				'order' => 90,
				'data'  => [
					'type'          => 'color',
					'subgroup'      => self::SUBGROUP,
					'label'         => __( 'Heading Color', 'mediavine-create' ),
					'instructions'  => __( 'Recipe title and section headings. If left blank, dark gray (#242424) is used.', 'mediavine-create' ),
					'default_label' => __( 'Dark gray (#242424)', 'mediavine-create' ),
					'gated'         => GateKeeper::FEATURE_PRINT_BRANDING,
					'default_color' => Print_Payload::DEFAULT_HEADING_COLOR,
					'dependent_on'  => Print_Layouts::SETTING_BRANDING,
				],
			],
			[
				'slug'  => Print_Layouts::SETTING_QR,
				'value' => true,
				'group' => $group,
				'order' => 100,
				'data'  => [
					'type'          => 'checkbox',
					'subgroup'      => self::SUBGROUP,
					'label'         => __( 'QR Code', 'mediavine-create' ),
					'instructions'  => __( 'In the footer, linking back to the recipe.', 'mediavine-create' ),
					'default_label' => __( 'Enabled', 'mediavine-create' ),
					'gated'         => GateKeeper::FEATURE_PRINT_LAYOUTS,
				],
			],
			[
				'slug'  => Print_Layouts::SETTING_QR_TEXT,
				'value' => '',
				'group' => $group,
				'order' => 110,
				'data'  => [
					'type'          => 'text',
					'subgroup'      => self::SUBGROUP,
					'label'         => __( 'QR Code Text', 'mediavine-create' ),
					'instructions'  => __( 'If left blank, "Scan to rate this recipe, see step-by-step photos, or cook hands-free on your phone." will display.', 'mediavine-create' ),
					'default_label' => __( 'Scan to rate this recipe, see step-by-step photos, or cook hands-free on your phone.', 'mediavine-create' ),
					'placeholder'   => __( 'Scan to rate this recipe, see step-by-step photos, or cook hands-free on your phone.', 'mediavine-create' ),
					'gated'         => GateKeeper::FEATURE_PRINT_LAYOUTS,
					'dependent_on'  => Print_Layouts::SETTING_QR,
				],
			],
			// How-To cards: their own choice, so recipe layouts never change them (CRE-409).
			[
				'slug'  => Print_Layouts::SETTING_HOWTO_MODE,
				'value' => Print_Layouts::DEFAULT_HOWTO_MODE,
				'group' => $group,
				'order' => 120,
				'data'  => [
					'type'          => 'select',
					'subgroup'      => self::SUBGROUP,
					'label'         => __( 'How Readers Print How-Tos', 'mediavine-create' ),
					'instructions'  => __( 'The same three choices as recipes, for your How-To cards.', 'mediavine-create' ),
					'default_label' => __( 'Use the classic print page', 'mediavine-create' ),
					'gated'         => GateKeeper::FEATURE_PRINT_HOWTO,
					'options'       => [
						[
							'label'       => __( 'Use the classic print page', 'mediavine-create' ),
							'value'       => Print_Layouts::MODE_CLASSIC,
							'description' => __( 'Readers get the original print page for How-Tos.', 'mediavine-create' ),
						],
						[
							'label'       => __( 'Choose for the reader', 'mediavine-create' ),
							'value'       => Print_Layouts::MODE_CHOOSE,
							'gated'       => GateKeeper::FEATURE_PRINT_HOWTO,
							'description' => __( 'Print gives every reader the layout you pick.', 'mediavine-create' ),
						],
						[
							'label'       => __( 'Let readers choose', 'mediavine-create' ),
							'value'       => Print_Layouts::MODE_PICKER,
							'gated'       => GateKeeper::FEATURE_PRINT_HOWTO,
							'description' => __( 'The print page opens with the Print Picker: readers pick from layouts you offer.', 'mediavine-create' ),
						],
					],
				],
			],
			[
				'slug'  => Print_Layouts::SETTING_HOWTO_LAYOUT,
				'value' => Print_Layouts::DEFAULT_HOWTO_LAYOUT,
				'group' => $group,
				'order' => 130,
				'data'  => [
					'type'               => 'select',
					'subgroup'           => self::SUBGROUP,
					'label'              => __( 'How-To Layout', 'mediavine-create' ),
					'instructions'       => __( 'The layout readers get when they print a How-To, or the one the Print Picker starts on.', 'mediavine-create' ),
					'default_label'      => __( 'Photo steps', 'mediavine-create' ),
					'gated'              => GateKeeper::FEATURE_PRINT_HOWTO,
					'dependent_on_value' => [
						'slug'  => Print_Layouts::SETTING_HOWTO_MODE,
						'oneOf' => [ Print_Layouts::MODE_CHOOSE, Print_Layouts::MODE_PICKER ],
					],
					'options'            => Print_Layouts::setting_options( null, Print_Layouts::HOWTO ),
					'groups'             => Print_Layouts::setting_groups(),
				],
			],
			[
				'slug'  => Print_Layouts::SETTING_HOWTO_OFFERED,
				'value' => wp_json_encode( Print_Layouts::DEFAULT_HOWTO_OFFERED ),
				'group' => $group,
				'order' => 140,
				'data'  => [
					'type'               => 'multiselect',
					'subgroup'           => self::SUBGROUP,
					'label'              => __( 'How-To Layouts Readers Can Choose From', 'mediavine-create' ),
					'instructions'       => __( 'The layouts offered in the Print Picker on How-Tos. Offer at least one. Pattern suits knitting, crochet and sewing, and Activity suits crafts and classrooms, so add them if that’s what you publish.', 'mediavine-create' ),
					'default_label'      => __( 'Ink saver, Two-column, Large print, Photo steps, Project', 'mediavine-create' ),
					'gated'              => GateKeeper::FEATURE_PRINT_HOWTO,
					'dependent_on_value' => [
						'slug'  => Print_Layouts::SETTING_HOWTO_MODE,
						'oneOf' => [ Print_Layouts::MODE_PICKER ],
					],
					'options'            => Print_Layouts::setting_options( null, Print_Layouts::HOWTO ),
					'groups'             => Print_Layouts::setting_groups(),
				],
			],
			[
				'slug'  => Print_Layouts::SETTING_HOWTO_QR_TEXT,
				'value' => '',
				'group' => $group,
				'order' => 150,
				'data'  => [
					'type'          => 'text',
					'subgroup'      => self::SUBGROUP,
					'label'         => __( 'QR Code Text on How-Tos', 'mediavine-create' ),
					'instructions'  => __( 'If left blank, "Scan to see the photos up close, ask a question or rate this project." will display.', 'mediavine-create' ),
					'default_label' => Print_Payload::default_qr_text( Print_Layouts::HOWTO ),
					'placeholder'   => Print_Payload::default_qr_text( Print_Layouts::HOWTO ),
					'gated'         => GateKeeper::FEATURE_PRINT_HOWTO,
					'dependent_on'  => Print_Layouts::SETTING_QR,
				],
			],
		];
	}

	/**
	 * Whether a slug is a print setting with its own sanitizer.
	 *
	 * @param string $slug Setting slug.
	 * @return bool
	 */
	public static function handles( $slug ) {
		return in_array(
			$slug,
			[
				Print_Layouts::SETTING_MODE,
				Print_Layouts::SETTING_ORIENTATION,
				Print_Layouts::SETTING_LAYOUT_PORTRAIT,
				Print_Layouts::SETTING_LAYOUT_LANDSCAPE,
				Print_Layouts::SETTING_OFFERED_LAYOUTS,
				Print_Layouts::SETTING_PICKER_DEFAULT,
				Print_Layouts::SETTING_LOGO,
				Print_Layouts::SETTING_ACCENT_COLOR,
				Print_Layouts::SETTING_HEADING_COLOR,
				Print_Layouts::SETTING_HOWTO_MODE,
				Print_Layouts::SETTING_HOWTO_LAYOUT,
				Print_Layouts::SETTING_HOWTO_OFFERED,
			],
			true
		);
	}

	/**
	 * Sanitize a print setting value (called from Settings::sanitize_setting_value()).
	 *
	 * Allowlists fall back to the setting's default. The checkboxes and the two
	 * text fields use the default sanitize_text_field path.
	 *
	 * @param string $slug  Setting slug (see handles()).
	 * @param mixed  $value Raw value.
	 * @return mixed Sanitized value.
	 */
	public static function sanitize( $slug, $value ) {
		switch ( $slug ) {
			case Print_Layouts::SETTING_MODE:
				return self::allowlist( $value, [ Print_Layouts::MODE_CHOOSE, Print_Layouts::MODE_PICKER, Print_Layouts::MODE_CLASSIC ], Print_Layouts::DEFAULT_MODE );

			case Print_Layouts::SETTING_ORIENTATION:
				return self::allowlist( $value, [ Print_Layouts::PORTRAIT, Print_Layouts::LANDSCAPE, Print_Layouts::AUTO ], Print_Layouts::DEFAULT_ORIENTATION );

			case Print_Layouts::SETTING_LAYOUT_PORTRAIT:
				return self::allowlist( $value, Print_Layouts::get_slugs( Print_Layouts::PORTRAIT ), Print_Layouts::DEFAULT_LAYOUT_PORTRAIT );

			case Print_Layouts::SETTING_LAYOUT_LANDSCAPE:
				return self::allowlist( $value, Print_Layouts::get_slugs( Print_Layouts::LANDSCAPE ), Print_Layouts::DEFAULT_LAYOUT_LANDSCAPE );

			case Print_Layouts::SETTING_OFFERED_LAYOUTS:
				$offered = Print_Layouts::decode_layout_list( $value );

				return wp_json_encode( $offered ? $offered : Print_Layouts::DEFAULT_OFFERED_LAYOUTS );

			case Print_Layouts::SETTING_PICKER_DEFAULT:
				// Registry allowlist only. "Must be offered" is enforced when
				// read (Print_Layouts::get_picker_default()): the admin saves
				// offered + default as separate debounced writes, so checking it
				// here would race and could overwrite a fresh "Make default".
				return self::allowlist( $value, Print_Layouts::get_slugs(), Print_Layouts::DEFAULT_PICKER_DEFAULT );

			case Print_Layouts::SETTING_HOWTO_MODE:
				return self::allowlist( $value, [ Print_Layouts::MODE_CHOOSE, Print_Layouts::MODE_PICKER, Print_Layouts::MODE_CLASSIC ], Print_Layouts::DEFAULT_HOWTO_MODE );

			case Print_Layouts::SETTING_HOWTO_LAYOUT:
				return self::allowlist( $value, Print_Layouts::get_slugs( null, null, Print_Layouts::HOWTO ), Print_Layouts::DEFAULT_HOWTO_LAYOUT );

			case Print_Layouts::SETTING_HOWTO_OFFERED:
				$offered = Print_Layouts::decode_layout_list( $value, Print_Layouts::HOWTO );

				return wp_json_encode( $offered ? $offered : Print_Layouts::DEFAULT_HOWTO_OFFERED );

			case Print_Layouts::SETTING_LOGO:
				$id = absint( $value );

				return ( $id && wp_attachment_is_image( $id ) ) ? $id : 0;

			case Print_Layouts::SETTING_ACCENT_COLOR:
			case Print_Layouts::SETTING_HEADING_COLOR:
				$color = sanitize_hex_color( is_string( $value ) ? trim( $value ) : '' );

				return $color ? $color : '';
		}

		return sanitize_text_field( $value );
	}

	/**
	 * Keep a value only if it is one of the allowed strings.
	 *
	 * @param mixed    $value    Raw value.
	 * @param string[] $allowed  Allowed values.
	 * @param string   $fallback Value used otherwise.
	 * @return string
	 */
	private static function allowlist( $value, array $allowed, $fallback ) {
		return ( is_string( $value ) && in_array( $value, $allowed, true ) ) ? $value : $fallback;
	}
}
