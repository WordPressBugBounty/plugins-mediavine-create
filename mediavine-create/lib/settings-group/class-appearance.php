<?php


namespace Mediavine\Create\Settings;

use Mediavine\Create\Plugin;
use Mediavine\Create\GateKeeper;


class Appearance implements Settings_Group {
	public static function settings() {
		return [
			// Theme subgroup
			[
				'slug'  => Plugin::$settings_group . '_card_style',
				'value' => 'square',
				'group' => Plugin::$settings_group . '_appearance',
				'order' => 0,
				'data'  => [
					'type'          => 'theme_select',
					'label'         => __( 'Card Style', 'mediavine-create' ),
					'default_label' => __( 'Simple Square', 'mediavine-create' ),
					'subgroup'      => 'theme',
					'options'       => [
						[
							'label' => __( 'Editorial', 'mediavine-create' ),
							'value' => 'editorial',
							'image' => mv_create_plugin_dir_url( 'admin/img/card-style-editorial.webp' ),
							'title' => __( 'Editorial<br>by Mischief Marmot', 'mediavine-create' ),
							'gated' => GateKeeper::theme_feature( 'editorial' ),
						],
						[
							'label' => __( 'Modern Elegant', 'mediavine-create' ),
							'value' => 'modern',
							'image' => mv_create_plugin_dir_url( 'admin/img/card-style-modern.webp' ),
							'title' => __( 'Modern Elegant<br>by Mischief Marmot', 'mediavine-create' ),
							'gated' => GateKeeper::theme_feature( 'modern' ),
						],
						[
							'label' => __( 'Hero Image by Purr Design', 'mediavine-create' ),
							'value' => 'big-image',
							'image' => mv_create_plugin_dir_url( 'admin/img/card-style-big-image.webp' ),
							/* translators: credit name and url */
							'title' => sprintf( __( 'Hero Image<br>by %s', 'mediavine-create' ), '<a href="https://www.purrdesign.com/" target="_blank">Purr Design<span class="dashicons dashicons-external"></span></a>' ),
						],
						[
							'label' => __( 'Simple Square by Purr Design', 'mediavine-create' ),
							'value' => 'square',
							'image' => mv_create_plugin_dir_url( 'admin/img/card-style-default.webp' ),
							/* translators: credit name and url */
							'title' => sprintf( __( 'Simple Square<br>by %s', 'mediavine-create' ), '<a href="https://www.purrdesign.com/" target="_blank">Purr Design<span class="dashicons dashicons-external"></span></a>' ),
						],
						[
							'label' => __( 'Dark Simple Square by Purr Design', 'mediavine-create' ),
							'value' => 'dark',
							'image' => mv_create_plugin_dir_url( 'admin/img/card-style-dark.webp' ),
							/* translators: credit name and url */
							'title' => sprintf( __( 'Dark Simple Square<br>by %s', 'mediavine-create' ), '<a href="https://www.purrdesign.com/" target="_blank">Purr Design<span class="dashicons dashicons-external"></span></a>' ),
						],
						[
							'label' => __( 'Classy Circle by Purr Design', 'mediavine-create' ),
							'value' => 'centered',
							'image' => mv_create_plugin_dir_url( 'admin/img/card-style-centered.webp' ),
							/* translators: credit name and url */
							'title' => sprintf( __( 'Classy Circle<br>by %s', 'mediavine-create' ), '<a href="https://www.purrdesign.com/" target="_blank">Purr Design<span class="dashicons dashicons-external"></span></a>' ),
						],
						[
							'label' => __( 'Dark Classy Circle by Purr Design', 'mediavine-create' ),
							'value' => 'centered-dark',
							'image' => mv_create_plugin_dir_url( 'admin/img/card-style-centered-dark.webp' ),
							/* translators: credit name and url */
							'title' => sprintf( __( 'Dark Classy Circle<br>by %s', 'mediavine-create' ), '<a href="https://www.purrdesign.com/" target="_blank">Purr Design<span class="dashicons dashicons-external"></span></a>' ),
						],

					],
				],
			],
			[
				'slug'  => Plugin::$settings_group . '_color',
				'value' => null,
				'group' => Plugin::$settings_group . '_appearance',
				'order' => 5,
				'data'  => [
					'type'         => 'color_picker',
					'label'        => __( 'Theme Colors', 'mediavine-create' ),
					'instructions' => null,
					'subgroup'     => 'theme',
				],
			],
			// Card Display subgroup
			[
				'slug'  => Plugin::$settings_group . '_photo_ratio',
				'value' => 'mv_create_no_ratio',
				'group' => Plugin::$settings_group . '_appearance',
				'order' => 30,
				'data'  => [
					'type'          => 'select',
					'label'         => __( 'Photo Ratio', 'mediavine-create' ),
					'instructions'  => __( 'Select an aspect ratio for photo display on cards and lists. Circles list layout and Classy Circle card style will ignore this setting.', 'mediavine-create' ),
					'default_label' => __( 'No fixed ratio', 'mediavine-create' ),
					'subgroup'      => 'card_display',
					'options'       => [
						[
							'label' => __( 'No fixed ratio', 'mediavine-create' ),
							'value' => 'mv_create_no_ratio',
						],
						[
							'label' => '1x1',
							'value' => 'mv_create_1x1',
						],
						[
							'label' => '4x3',
							'value' => 'mv_create_4x3',
						],
						[
							'label' => '16x9',
							'value' => 'mv_create_16x9',
						],
					],
				],
			],
			[
				'slug'  => Plugin::$settings_group . '_enable_print_thumbnails',
				'value' => true,
				'group' => Plugin::$settings_group . '_appearance',
				'order' => 35,
				'data'  => [
					'type'          => 'checkbox',
					'label'         => __( 'Enable Print Thumbnails', 'mediavine-create' ),
					'instructions'  => __( 'By default, card thumbnails will display in the print view. This can be disabled.', 'mediavine-create' ),
					'default_label' => __( 'Enabled', 'mediavine-create' ),
					'subgroup'      => 'card_display',
				],
			],
			[
				'slug'  => Plugin::$settings_group . '_pinterest_location',
				'value' => 'mv-pinterest-btn-right',
				'group' => Plugin::$settings_group . '_appearance',
				'order' => 40,
				'data'  => [
					'type'          => 'select',
					'label'         => __( 'Pinterest Button Location', 'mediavine-create' ),
					'instructions'  => __( 'Select location for Pinterest button. Note: On the list card styles Numbered and Circles, the Pinterest button will still display to the right.', 'mediavine-create' ),
					'default_label' => __( 'Top Right', 'mediavine-create' ),
					'subgroup'      => 'card_display',
					'options'       => [
						[
							'label' => __( 'Off', 'mediavine-create' ),
							'value' => 'off',
						],
						[
							'label' => __( 'Top Left', 'mediavine-create' ),
							'value' => 'mv-pinterest-btn-left',
						],
						[
							'label' => __( 'Inside Top Left', 'mediavine-create' ),
							'value' => 'mv-pinterest-btn-left-inside',
						],
						[
							'label' => __( 'Inside Top Right', 'mediavine-create' ),
							'value' => 'mv-pinterest-btn-right-inside',
						],
						[
							'label' => __( 'Top Right', 'mediavine-create' ),
							'value' => 'mv-pinterest-btn-right',
						],
					],
				],
			],
			[
				'slug'  => Plugin::$settings_group . '_force_uppercase',
				'value' => true,
				'group' => Plugin::$settings_group . '_appearance',
				'order' => 50,
				'data'  => [
					'type'          => 'checkbox',
					'label'         => __( 'Force Uppercase', 'mediavine-create' ),
					'instructions'  => __( 'By default, recipe cards show some pieces of text as all-uppercase, which for certain typefaces may not be desired.', 'mediavine-create' ),
					'default_label' => __( 'Enabled', 'mediavine-create' ),
					'subgroup'      => 'card_display',
				],
			],
			[
				'slug'  => Plugin::$settings_group . '_inherit_theme_fontsize',
				'value' => false,
				'group' => Plugin::$settings_group . '_appearance',
				'order' => 51,
				'data'  => [
					'type'          => 'checkbox',
					'label'         => __( 'Use Theme Body Font Size', 'mediavine-create' ),
					'instructions'  => __( 'If enabled, the Create card body font size will match that of the theme.', 'mediavine-create' ),
					'default_label' => __( 'Disabled', 'mediavine-create' ),
					'subgroup'      => 'card_display',
				],
			],
			[
				'slug'  => Plugin::$settings_group . '_center_cards',
				'value' => true,
				'group' => Plugin::$settings_group . '_appearance',
				'order' => 65,
				'data'  => [
					'type'          => 'checkbox',
					'label'         => __( 'Center Full Width Cards', 'mediavine-create' ),
					'instructions'  => __( 'When a card reaches its max width of 700px, center the card within the content area.', 'mediavine-create' ),
					'default_label' => __( 'Enabled', 'mediavine-create' ),
					'subgroup'      => 'card_display',
				],
			],
			// Instruction steps (Card Display panel): how step names, tips and linked words show. One card class per setting (Creations_Views_Step_Display).
			[
				'slug'  => Plugin::$settings_group . '_step_names',
				'value' => 'runin',
				'group' => Plugin::$settings_group . '_appearance',
				'order' => 80,
				'data'  => [
					'type'          => 'select',
					'label'         => __( 'Step Names', 'mediavine-create' ),
					'instructions'  => __( 'How a step\'s name shows with its text.', 'mediavine-create' ),
					'default_label' => __( 'Bold, before the step', 'mediavine-create' ),
					'subgroup'      => 'card_display',
					'gated'         => GateKeeper::FEATURE_ADVANCED_STEPS,
					'options'       => [
						[
							'label' => __( 'Hidden', 'mediavine-create' ),
							'short' => __( 'Hidden', 'mediavine-create' ),
							'value' => 'hidden',
						],
						[
							'label' => __( 'Bold, before the step', 'mediavine-create' ),
							'short' => __( 'Bold before', 'mediavine-create' ),
							'value' => 'runin',
						],
						[
							'label' => __( 'Small label above the step', 'mediavine-create' ),
							'short' => __( 'Label above', 'mediavine-create' ),
							'value' => 'eyebrow',
						],
						[
							'label' => __( 'Bold line above the step', 'mediavine-create' ),
							'short' => __( 'Bold line above', 'mediavine-create' ),
							'value' => 'line',
						],
					],
				],
			],
			[
				'slug'  => Plugin::$settings_group . '_step_name_separator',
				'value' => 'colon',
				'group' => Plugin::$settings_group . '_appearance',
				'order' => 81,
				'data'  => [
					'type'               => 'select',
					'label'              => __( 'Step Name Separator', 'mediavine-create' ),
					'instructions'       => __( 'Shown after a step\'s name when Step Names is "Bold, before the step".', 'mediavine-create' ),
					'default_label'      => __( 'Colon', 'mediavine-create' ),
					'subgroup'           => 'card_display',
					'gated'              => GateKeeper::FEATURE_ADVANCED_STEPS,
					'dependent_on_value' => [
						'slug'  => Plugin::$settings_group . '_step_names',
						'oneOf' => [ 'runin' ],
					],
					'options'            => [
						[
							'label' => __( 'Colon', 'mediavine-create' ),
							'short' => ':',
							'value' => 'colon',
						],
						[
							'label' => __( 'Period', 'mediavine-create' ),
							'short' => '.',
							'value' => 'period',
						],
						[
							'label' => __( 'Dash', 'mediavine-create' ),
							'short' => '–',
							'value' => 'dash',
						],
						[
							'label' => __( 'Nothing after the name', 'mediavine-create' ),
							'short' => __( 'None', 'mediavine-create' ),
							'value' => 'none',
						],
					],
				],
			],
			[
				'slug'  => Plugin::$settings_group . '_step_tips',
				'value' => 'rule',
				'group' => Plugin::$settings_group . '_appearance',
				'order' => 82,
				'data'  => [
					'type'          => 'select',
					'label'         => __( 'Step Tips', 'mediavine-create' ),
					'instructions'  => __( 'How a tip shows under its step.', 'mediavine-create' ),
					'default_label' => __( 'Line at the side', 'mediavine-create' ),
					'subgroup'      => 'card_display',
					'gated'         => GateKeeper::FEATURE_ADVANCED_STEPS,
					'options'       => [
						[
							'label' => __( 'Hidden', 'mediavine-create' ),
							'short' => __( 'Hidden', 'mediavine-create' ),
							'value' => 'hidden',
						],
						[
							'label' => __( 'Small muted text', 'mediavine-create' ),
							'short' => __( 'Muted', 'mediavine-create' ),
							'value' => 'muted',
						],
						[
							'label' => __( 'Line at the side', 'mediavine-create' ),
							'short' => __( 'Side line', 'mediavine-create' ),
							'value' => 'rule',
						],
						[
							'label' => __( 'Shaded box', 'mediavine-create' ),
							'short' => __( 'Shaded box', 'mediavine-create' ),
							'value' => 'box',
						],
						[
							'label' => __( 'Italic', 'mediavine-create' ),
							'short' => __( 'Italic', 'mediavine-create' ),
							'value' => 'italic',
						],
					],
				],
			],
			[
				'slug'  => Plugin::$settings_group . '_step_tips_color',
				'value' => 'neutral',
				'group' => Plugin::$settings_group . '_appearance',
				'order' => 83,
				'data'  => [
					'type'               => 'select',
					'label'              => __( 'Tip Accent Color', 'mediavine-create' ),
					'instructions'       => __( 'Color of the side line, shaded box and bulb on a step tip.', 'mediavine-create' ),
					'default_label'      => __( 'Neutral', 'mediavine-create' ),
					'subgroup'           => 'card_display',
					'gated'              => GateKeeper::FEATURE_ADVANCED_STEPS,
					'options'            => [
						[
							'label' => __( 'Neutral', 'mediavine-create' ),
							'short' => __( 'Neutral', 'mediavine-create' ),
							'value' => 'neutral',
						],
						[
							'label' => __( 'Primary color', 'mediavine-create' ),
							'short' => __( 'Primary', 'mediavine-create' ),
							'value' => 'primary',
						],
						[
							'label' => __( 'Secondary color', 'mediavine-create' ),
							'short' => __( 'Secondary', 'mediavine-create' ),
							'value' => 'secondary',
						],
					],
					'dependent_on_value' => [
						'slug'  => Plugin::$settings_group . '_step_tips',
						'oneOf' => [ 'rule', 'box' ],
					],
				],
			],
			[
				'slug'  => Plugin::$settings_group . '_step_products',
				'value' => 'ext',
				'group' => Plugin::$settings_group . '_appearance',
				'order' => 84,
				'data'  => [
					'type'          => 'select',
					'label'         => __( 'Linked Products', 'mediavine-create' ),
					'instructions'  => __( 'How words linked to one of the card\'s products show in the instructions.', 'mediavine-create' ),
					'default_label' => __( 'Underline with arrow', 'mediavine-create' ),
					'subgroup'      => 'card_display',
					'gated'         => GateKeeper::FEATURE_ADVANCED_STEPS,
					'options'       => [
						[
							'label' => __( 'Hidden', 'mediavine-create' ),
							'short' => __( 'Hidden', 'mediavine-create' ),
							'value' => 'hidden',
						],
						[
							'label' => __( 'Underline', 'mediavine-create' ),
							'short' => __( 'Underline', 'mediavine-create' ),
							'value' => 'underline',
						],
						[
							'label' => __( 'Underline with arrow', 'mediavine-create' ),
							'short' => __( 'Underline + arrow', 'mediavine-create' ),
							'value' => 'ext',
						],
						[
							'label' => __( 'Tag icon', 'mediavine-create' ),
							'short' => __( 'Tag icon', 'mediavine-create' ),
							'value' => 'tag',
						],
					],
				],
			],
			[
				'slug'  => Plugin::$settings_group . '_step_supplies',
				'value' => 'pill',
				'group' => Plugin::$settings_group . '_appearance',
				'order' => 85,
				'data'  => [
					'type'          => 'select',
					'label'         => __( 'Linked Supplies', 'mediavine-create' ),
					'instructions'  => __( 'How words linked to an ingredient, tool or material show in the instructions.', 'mediavine-create' ),
					'default_label' => __( 'Amount before the word', 'mediavine-create' ),
					'subgroup'      => 'card_display',
					'gated'         => GateKeeper::FEATURE_ADVANCED_STEPS,
					'options'       => [
						[
							'label' => __( 'Hidden', 'mediavine-create' ),
							'short' => __( 'Hidden', 'mediavine-create' ),
							'value' => 'hidden',
						],
						[
							'label' => __( 'Bold', 'mediavine-create' ),
							'short' => __( 'Bold', 'mediavine-create' ),
							'value' => 'bold',
						],
						[
							'label' => __( 'Amount on hover or tap', 'mediavine-create' ),
							'short' => __( 'On hover', 'mediavine-create' ),
							'value' => 'hover',
						],
						[
							'label' => __( 'Amount after the word', 'mediavine-create' ),
							'short' => __( 'After word', 'mediavine-create' ),
							'value' => 'paren',
						],
						[
							'label' => __( 'Amount before the word', 'mediavine-create' ),
							'short' => __( 'Before word', 'mediavine-create' ),
							'value' => 'pill',
						],
						[
							'label' => __( 'Highlighted; tap to find it in the ingredients', 'mediavine-create' ),
							'short' => __( 'Highlighted', 'mediavine-create' ),
							'value' => 'mark',
						],
						[
							'label' => __( 'Supply line under the step', 'mediavine-create' ),
							'short' => __( 'Line below', 'mediavine-create' ),
							'value' => 'uses',
						],
					],
				],
			],
			[
				'slug'  => Plugin::$settings_group . '_step_supplies_color',
				'value' => 'primary',
				'group' => Plugin::$settings_group . '_appearance',
				'order' => 86,
				'data'  => [
					'type'               => 'select',
					'label'              => __( 'Highlight Color', 'mediavine-create' ),
					'instructions'       => __( 'Color of the highlight behind a linked word.', 'mediavine-create' ),
					'default_label'      => __( 'Primary color', 'mediavine-create' ),
					'subgroup'           => 'card_display',
					'gated'              => GateKeeper::FEATURE_ADVANCED_STEPS,
					'options'            => [
						[
							'label' => __( 'Gold', 'mediavine-create' ),
							'short' => __( 'Gold', 'mediavine-create' ),
							'value' => 'gold',
						],
						[
							'label' => __( 'Primary color', 'mediavine-create' ),
							'short' => __( 'Primary', 'mediavine-create' ),
							'value' => 'primary',
						],
						[
							'label' => __( 'Secondary color', 'mediavine-create' ),
							'short' => __( 'Secondary', 'mediavine-create' ),
							'value' => 'secondary',
						],
					],
					'dependent_on_value' => [
						'slug'  => Plugin::$settings_group . '_step_supplies',
						'oneOf' => [ 'mark' ],
					],
				],
			],
			[
				'slug'  => Plugin::$settings_group . '_step_supplies_label',
				'value' => 'for_step',
				'group' => Plugin::$settings_group . '_appearance',
				'order' => 87,
				'data'  => [
					'type'               => 'select',
					'label'              => __( 'Supply Line Label', 'mediavine-create' ),
					'instructions'       => __( 'Shown before the supply line when Linked Supplies is set to "Supply line under the step".', 'mediavine-create' ),
					'default_label'      => __( 'For this step', 'mediavine-create' ),
					'subgroup'           => 'card_display',
					'gated'              => GateKeeper::FEATURE_ADVANCED_STEPS,
					'dependent_on_value' => [
						'slug'  => Plugin::$settings_group . '_step_supplies',
						'oneOf' => [ 'uses' ],
					],
					'options'            => [
						[
							'label' => __( 'For this step', 'mediavine-create' ),
							'short' => __( 'For this step', 'mediavine-create' ),
							'value' => 'for_step',
						],
						[
							'label' => __( 'You\'ll need', 'mediavine-create' ),
							'short' => __( 'You\'ll need', 'mediavine-create' ),
							'value' => 'need',
						],
						[
							'label' => __( 'Uses', 'mediavine-create' ),
							'short' => __( 'Uses', 'mediavine-create' ),
							'value' => 'uses',
						],
						[
							'label' => __( 'No label', 'mediavine-create' ),
							'short' => __( 'None', 'mediavine-create' ),
							'value' => 'none',
						],
					],
				],
			],
			// CSS Overrides subgroup
			[
				'slug'  => Plugin::$settings_group . '_aggressive_lists',
				'value' => false,
				'group' => Plugin::$settings_group . '_appearance',
				'order' => 55,
				'data'  => [
					'type'          => 'checkbox',
					'label'         => __( 'Aggressive List CSS', 'mediavine-create' ),
					'instructions'  => __( 'Some themes may remove bullets and numbers from lists. This forces them to display in Create Cards.', 'mediavine-create' ),
					'default_label' => __( 'Disabled', 'mediavine-create' ),
					'subgroup'      => 'css_overrides',
				],
			],
			[
				'slug'  => Plugin::$settings_group . '_aggressive_buttons',
				'value' => false,
				'group' => Plugin::$settings_group . '_appearance',
				'order' => 60,
				'data'  => [
					'type'          => 'checkbox',
					'label'         => __( 'Aggressive Buttons CSS', 'mediavine-create' ),
					'instructions'  => __( "Some themes may not have button styles, or they won't look good with your theme. This forces a generic button style.", 'mediavine-create' ),
					'default_label' => __( 'Disabled', 'mediavine-create' ),
					'subgroup'      => 'css_overrides',
				],
			],
			[
				'slug'  => Plugin::$settings_group . '_aggressive_widgets',
				'value' => false,
				'group' => Plugin::$settings_group . '_appearance',
				'order' => 61,
				'data'  => [
					'type'          => 'checkbox',
					'label'         => __( 'Aggressive Widget CSS', 'mediavine-create' ),
					'instructions'  => __( 'Some themes override font sizes and spacing on card widgets (servings adjuster, unit conversion). This forces the intended widget styling.', 'mediavine-create' ),
					'default_label' => __( 'Disabled', 'mediavine-create' ),
					'subgroup'      => 'css_overrides',
				],
			],
			[
				'slug'  => Plugin::$settings_group . '_aggressive_nutrition',
				'value' => false,
				'group' => Plugin::$settings_group . '_appearance',
				'order' => 62,
				'data'  => [
					'type'          => 'checkbox',
					'label'         => __( 'Aggressive Nutrition CSS', 'mediavine-create' ),
					'instructions'  => __( 'Some themes override font sizes and spacing in the nutrition label. This forces the intended nutrition styling.', 'mediavine-create' ),
					'default_label' => __( 'Disabled', 'mediavine-create' ),
					'subgroup'      => 'css_overrides',
				],
			],
			[
				'slug'  => Plugin::$settings_group . '_custom_css',
				'value' => '',
				'group' => Plugin::$settings_group . '_appearance',
				'order' => 70,
				'data'  => [
					'type'         => 'textarea',
					'label'        => __( 'Custom CSS', 'mediavine-create' ),
					'instructions' => __( 'Add custom CSS to style Create cards. Use .mv-create-card as the root selector. Example: <code>.mv-create-card .mv-create-title-primary { font-size: 24px; }</code>', 'mediavine-create' ),
					'subgroup'     => 'css_overrides',
					'gated'        => GateKeeper::FEATURE_CUSTOM_CSS,
				],
			],
		];
	}
}
