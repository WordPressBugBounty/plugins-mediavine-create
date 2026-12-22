<?php
/**
 * Print layouts: the data a print layout renders from (CRE-408).
 *
 * @package Create
 */

namespace Mediavine\Create;

use Mediavine\Settings;

/**
 * Print payload.
 *
 * Builds the JSON the print app (`client/src/Print/`) renders a layout from.
 * The print route is public, so everything here comes from the card's
 * **published** snapshot (never the draft row), is allowlisted field by field,
 * and author HTML is reduced to an inline-only allowlist. The route embeds the
 * result with Print_Payload::to_json(), which escapes it for a `<script>` tag.
 */
class Print_Payload {

	/**
	 * Payload format version, bumped on breaking shape changes.
	 */
	const VERSION = 1;

	/**
	 * Heading color when the publisher leaves it blank.
	 */
	const DEFAULT_HEADING_COLOR = '#242424';

	/**
	 * Accent color when the print accent is blank and the card color is unset
	 * or too light to read on paper.
	 */
	const DEFAULT_ACCENT_COLOR = '#333333';

	/**
	 * Card color the print accent inherits when its own setting is blank.
	 */
	const ACCENT_INHERIT_SETTING = 'mv_create_color';

	/**
	 * Minimum contrast against white paper (WCAG non-text, 3:1) for the card
	 * color to stand in as the accent. Lighter card colors (the near-white
	 * defaults many themes ship) would vanish on paper.
	 */
	const MIN_ACCENT_CONTRAST = 3.0;

	/**
	 * Card fields copied as plain text.
	 */
	const TEXT_FIELDS = [ 'title', 'author', 'yield', 'category_name', 'difficulty', 'estimated_cost', 'keywords' ];

	/**
	 * Card fields kept as (inline-only) HTML.
	 */
	const HTML_FIELDS = [ 'description', 'instructions', 'notes' ];

	/**
	 * Time fields, in display order.
	 */
	const TIME_FIELDS = [ 'prep_time', 'active_time', 'additional_time', 'perform_time', 'total_time' ];

	/**
	 * Nutrition fields copied as plain text.
	 */
	const NUTRITION_FIELDS = [
		'serving_size',
		'number_of_servings',
		'calories',
		'total_fat',
		'saturated_fat',
		'trans_fat',
		'unsaturated_fat',
		'cholesterol',
		'sodium',
		'carbohydrates',
		'net_carbs',
		'fiber',
		'sugar',
		'sugar_alcohols',
		'protein',
	];

	/**
	 * Supply groups in the published snapshot, keyed by supply type.
	 */
	const SUPPLY_KEYS = [ 'ingredients', 'materials', 'tools' ];

	/**
	 * Build the payload for one print request.
	 *
	 * @param object     $creation Card row, already passed through Creations::find_public().
	 * @param array      $resolved Print_Layouts::resolve() result.
	 * @param array      $flags    `embed`, `preview` (bool each) and `image` (false hides the recipe photo).
	 * @param array|null $card     Print_Payload::card() result, when already built.
	 * @return array|null Null when the card has no usable published snapshot.
	 */
	public static function build( $creation, array $resolved, array $flags = [], $card = null ) {
		$card = is_array( $card ) ? $card : self::card( $creation );
		if ( null === $card ) {
			return null;
		}

		$preview  = ! empty( $flags['preview'] );
		$branding = GateKeeper::can_access( GateKeeper::FEATURE_PRINT_BRANDING );
		$qr       = GateKeeper::can_access( GateKeeper::FEATURE_PRINT_LAYOUTS );
		$layout   = Print_Layouts::get_layout( $resolved['layout'] );

		// The photo is sized for this layout's photo slot.
		if ( ! empty( $card['image']['id'] ) ) {
			$card['image'] = self::image( $card['image']['id'], (string) $resolved['layout'] );
		}

		$card  = self::expand_wrapped_text( $card, $creation );
		$group = $layout ? $layout['group'] : Print_Layouts::GROUP_QUICK;

		$payload = [
			'version'     => self::VERSION,
			'layout'      => (string) $resolved['layout'],
			'orientation' => (string) $resolved['orientation'],
			'group'       => $group,
			'card'        => $card,
			'site'        => [
				'name' => wp_strip_all_tags( (string) get_bloginfo( 'name' ) ),
				'url'  => esc_url_raw( home_url( '/' ) ),
			],
			'brand'       => $branding ? self::brand() : null,
			'qr'          => self::qr( $card['canonical_post_permalink'], Print_Layouts::GROUP_PDF === $group, $qr ),
			'strings'     => self::strings(),
			'show_image'  => ! isset( $flags['image'] ) || (bool) $flags['image'],
			'embed'       => ! empty( $flags['embed'] ),
			'preview'     => $preview,
			'classic_url' => esc_url_raw( self::classic_url( (int) $creation->id ) ),
		];
		$payload = array_merge( $payload, self::toolbar( $flags, (int) $creation->id, ! empty( $card['image']['id'] ) ? (int) $card['image']['id'] : 0, $payload['layout'] ) );

		/**
		 * Filters the data a print layout renders from.
		 *
		 * Values reach the page as JSON and are rendered by the print app,
		 * which escapes text and re-sanitizes HTML fields. Keep HTML inline-only.
		 *
		 * @param array  $payload  Print payload.
		 * @param object $creation Card row.
		 * @param array  $resolved Print_Layouts::resolve() result.
		 */
		$filtered = apply_filters( 'cre_create_print_payload', $payload, $creation, $resolved );

		return is_array( $filtered ) ? $filtered : $payload;
	}

	/**
	 * JSON for a `<script type="application/json">` tag: `<`, `>`, `&`, `'`
	 * and `"` are escaped as \u sequences, so the payload can never close the
	 * tag or start markup.
	 *
	 * @param array $payload Payload.
	 * @return string
	 */
	public static function to_json( array $payload ) {
		$json = wp_json_encode( $payload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE );

		return is_string( $json ) ? $json : '{}';
	}

	/**
	 * The card fields a layout needs, from the published snapshot.
	 *
	 * @param object $creation Card row.
	 * @return array|null
	 */
	public static function card( $creation ) {
		if ( empty( $creation->published ) || ! is_string( $creation->published ) ) {
			return null;
		}

		$published = json_decode( $creation->published, true );
		if ( ! is_array( $published ) || empty( $published ) ) {
			return null;
		}

		$card = [
			'id'   => (int) $creation->id,
			'type' => isset( $published['type'] ) ? sanitize_key( (string) $published['type'] ) : 'recipe',
		];

		foreach ( self::TEXT_FIELDS as $field ) {
			$card[ $field ] = isset( $published[ $field ] ) && is_scalar( $published[ $field ] ) ? self::plain( $published[ $field ] ) : '';
		}

		// Same author override as the card itself.
		if ( Settings::get_setting( Plugin::$settings_group . '_copyright_override' ) ) {
			$card['author'] = self::plain( (string) Settings::get_setting( Plugin::$settings_group . '_copyright_attribution' ) );
		}

		foreach ( self::HTML_FIELDS as $field ) {
			$card[ $field ] = isset( $published[ $field ] ) && is_string( $published[ $field ] ) ? self::html( $published[ $field ] ) : '';
		}

		$card['description_hide'] = ! empty( $published['description_hide'] ) && '0' !== (string) $published['description_hide'];

		$card = array_merge( $card, self::times( $published ) );

		$card['supplies']  = self::supplies( $published );
		$card['nutrition'] = self::nutrition( isset( $published['nutrition'] ) ? $published['nutrition'] : [] );
		$card['products']  = self::products( isset( $published['products'] ) ? $published['products'] : [] );

		$card['canonical_post_permalink'] = self::permalink( isset( $published['canonical_post_id'] ) ? $published['canonical_post_id'] : ( isset( $creation->canonical_post_id ) ? $creation->canonical_post_id : 0 ) );

		$image         = self::image( isset( $published['thumbnail_id'] ) ? $published['thumbnail_id'] : 0 );
		$card['image'] = $image;

		return $card;
	}

	/**
	 * The accent a blank print accent resolves to: the card color when it is
	 * set and dark enough to read on white paper, else DEFAULT_ACCENT_COLOR.
	 *
	 * The admin Print panel mirrors this from the setting's `data`
	 * (`default_color`, `inherit_color`, `inherit_min_contrast`).
	 *
	 * @param string|null $card_color Card color; null reads the setting.
	 * @return string Hex color.
	 */
	public static function default_accent_color( $card_color = null ) {
		if ( null === $card_color ) {
			$card_color = Settings::get_setting( self::ACCENT_INHERIT_SETTING, '' );
		}
		$card_color = sanitize_hex_color( trim( (string) $card_color ) );

		if ( $card_color && Creations_Views_Colors::contrast_ratio( $card_color, '#ffffff' ) >= self::MIN_ACCENT_CONTRAST ) {
			return $card_color;
		}

		return self::DEFAULT_ACCENT_COLOR;
	}

	/**
	 * Brand settings for branded layouts.
	 *
	 * Null when the publisher turned "Show branding on printouts" off: layouts
	 * then print neutral (no logo, no name, default colors). `name` is the
	 * custom brand name, else the site name, and '' when the publisher hid the
	 * name (the logo still prints).
	 *
	 * @return array{name:string,url:string,mark:string,colors:array{accent:string,heading:string}}|null
	 */
	public static function brand() {
		if ( ! wp_validate_boolean( Settings::get_setting( Print_Layouts::SETTING_BRANDING, true ) ) ) {
			return null;
		}

		$mark    = '';
		$logo_id = absint( Settings::get_setting( Print_Layouts::SETTING_LOGO, 0 ) );
		if ( $logo_id && wp_attachment_is_image( $logo_id ) ) {
			$src = wp_get_attachment_image_src( $logo_id, 'medium' );
			if ( is_array( $src ) && ! empty( $src[0] ) ) {
				$mark = esc_url_raw( $src[0] );
			}
		}

		$name = '';
		if ( wp_validate_boolean( Settings::get_setting( Print_Layouts::SETTING_BRAND_NAME_SHOW, true ) ) ) {
			$name = trim( wp_strip_all_tags( (string) Settings::get_setting( Print_Layouts::SETTING_BRAND_NAME, '' ) ) );
			if ( '' === $name ) {
				$name = wp_strip_all_tags( (string) get_bloginfo( 'name' ) );
			}
		}

		$accent  = sanitize_hex_color( (string) Settings::get_setting( Print_Layouts::SETTING_ACCENT_COLOR, '' ) );
		$heading = sanitize_hex_color( (string) Settings::get_setting( Print_Layouts::SETTING_HEADING_COLOR, '' ) );

		$brand = [
			'name'   => $name,
			'url'    => esc_url_raw( home_url( '/' ) ),
			'mark'   => $mark,
			'colors' => [
				'accent'  => $accent ? $accent : self::default_accent_color(),
				'heading' => $heading ? $heading : self::DEFAULT_HEADING_COLOR,
			],
		];

		/**
		 * Filters the branding print layouts use.
		 *
		 * `colors` values must be hex colors; anything else is dropped.
		 *
		 * @param array $brand {name, url, mark, colors: {accent, heading}}.
		 */
		$filtered = apply_filters( 'cre_create_print_brand', $brand );
		if ( ! is_array( $filtered ) ) {
			return $brand;
		}

		$colors = [];
		foreach ( [ 'accent', 'heading' ] as $key ) {
			$value          = isset( $filtered['colors'][ $key ] ) ? sanitize_hex_color( (string) $filtered['colors'][ $key ] ) : '';
			$colors[ $key ] = $value ? $value : $brand['colors'][ $key ];
		}

		return [
			'name'   => isset( $filtered['name'] ) ? wp_strip_all_tags( (string) $filtered['name'] ) : $brand['name'],
			'url'    => isset( $filtered['url'] ) ? esc_url_raw( (string) $filtered['url'] ) : $brand['url'],
			'mark'   => isset( $filtered['mark'] ) ? esc_url_raw( (string) $filtered['mark'] ) : $brand['mark'],
			'colors' => $colors,
		];
	}

	/**
	 * The QR code: target URL (card post + UTM) and the line beside it.
	 *
	 * While branding is locked the QR code always prints with the default text.
	 *
	 * @param string $permalink Card post URL, or ''.
	 * @param bool   $is_pdf    "Best as PDF" layouts tag the link `utm_source=pdf`.
	 * @param bool   $customize Whether the plan can turn the code off or change its text.
	 * @return array{enabled:bool,url:string,text:string,default_text:string}
	 */
	public static function qr( $permalink, $is_pdf, $customize ) {
		$enabled = true;
		$text    = '';
		if ( $customize ) {
			$enabled = (bool) wp_validate_boolean( Settings::get_setting( Print_Layouts::SETTING_QR, true ) );
			$text    = trim( wp_strip_all_tags( (string) Settings::get_setting( Print_Layouts::SETTING_QR_TEXT, '' ) ) );
		}
		if ( '' === $text ) {
			$text = self::default_qr_text();
		}

		$url = '';
		if ( '' !== $permalink ) {
			$url = add_query_arg(
				[
					'utm_source' => $is_pdf ? 'pdf' : 'print',
					'utm_medium' => 'qr',
				],
				$permalink
			);

			/**
			 * Filters where the print QR code points.
			 *
			 * @param string $url       Card post URL with UTM parameters.
			 * @param string $permalink Card post URL.
			 * @param bool   $is_pdf    Whether the layout is in the "Best as PDF" group.
			 */
			$url = esc_url_raw( (string) apply_filters( 'cre_create_print_qr_url', $url, $permalink, $is_pdf ) );
		}

		return [
			'enabled'      => $enabled && '' !== $url,
			'url'          => $url,
			'text'         => $text,
			'default_text' => self::default_qr_text(),
		];
	}

	/**
	 * The QR line when the publisher leaves it blank.
	 *
	 * @return string
	 */
	public static function default_qr_text() {
		return __( 'Scan to rate this recipe, see step-by-step photos, or cook hands-free on your phone.', 'mediavine-create' );
	}

	/**
	 * Print URL that forces Classic: the no-JS and renderer-error fallback.
	 *
	 * @param int $id Card ID.
	 * @return string
	 */
	public static function classic_url( $id ) {
		$url   = add_query_arg(
			[
				'layout'   => Print_Layouts::CLASSIC,
				'fallback' => '1',
			],
			rest_url( 'mv-create/v1/creations/' . (int) $id . '/print' )
		);
		$nonce = \Mediavine\Create\Creations::print_nonce( $id );

		// Only set for an editor viewing a card that isn't public yet.
		return $nonce ? add_query_arg( '_wpnonce', $nonce, $url ) : $url;
	}

	/**
	 * Translated UI strings for the print app (client.js and its i18n aren't
	 * loaded on print layout pages). `%s` / `%1$s` are filled in by the app.
	 *
	 * @return array<string,string>
	 */
	public static function strings() {
		return [
			// Section headings.
			'ingredients'           => __( 'Ingredients', 'mediavine-create' ),
			'ing_cont'              => __( '(cont.)', 'mediavine-create' ),
			'instructions'          => __( 'Instructions', 'mediavine-create' ),
			'preparation'           => __( 'Preparation', 'mediavine-create' ),
			'notes'                 => __( 'Notes', 'mediavine-create' ),
			'equipment'             => __( 'Equipment', 'mediavine-create' ),
			'nutrition'             => __( 'Nutrition', 'mediavine-create' ),
			/* translators: %s: serving size, e.g. "1 cup" */
			'per_serving'           => __( 'per %s', 'mediavine-create' ),
			'yield'                 => __( 'Yield', 'mediavine-create' ),
			// Times.
			/* translators: %d: number of minutes */
			'time_min'              => __( '%d min', 'mediavine-create' ),
			/* translators: %d: number of hours */
			'time_hr'               => __( '%d hr', 'mediavine-create' ),
			// Byline.
			/* translators: %s: author name */
			'by_author'             => __( 'By %s', 'mediavine-create' ),
			// Page 2 and trimmed notes.
			/* translators: 1: recipe title, 2: page number */
			'running_head'          => __( '%1$s — p. %2$s', 'mediavine-create' ),
			/* translators: %s: website address */
			'more_tips_at'          => __( 'More tips at %s', 'mediavine-create' ),
			/* translators: %s: website address */
			'tips_notes_at'         => __( 'Tips and notes at %s', 'mediavine-create' ),
			/* translators: %s: website address */
			'more_recipes_at'       => __( 'More recipes at %s', 'mediavine-create' ),
			// Nutrition labels and units.
			'n_calories'            => __( 'Calories', 'mediavine-create' ),
			'n_total_fat'           => __( 'Fat', 'mediavine-create' ),
			'n_saturated_fat'       => __( 'Sat. fat', 'mediavine-create' ),
			'n_trans_fat'           => __( 'Trans fat', 'mediavine-create' ),
			'n_unsaturated_fat'     => __( 'Unsat. fat', 'mediavine-create' ),
			'n_cholesterol'         => __( 'Cholesterol', 'mediavine-create' ),
			'n_sodium'              => __( 'Sodium', 'mediavine-create' ),
			'n_carbohydrates'       => __( 'Carbs', 'mediavine-create' ),
			'n_net_carbs'           => __( 'Net carbs', 'mediavine-create' ),
			'n_fiber'               => __( 'Fiber', 'mediavine-create' ),
			'n_sugar'               => __( 'Sugar', 'mediavine-create' ),
			'n_sugar_alcohols'      => __( 'Sugar alcohols', 'mediavine-create' ),
			'n_protein'             => __( 'Protein', 'mediavine-create' ),
			'unit_g'                => _x( 'g', 'grams, nutrition unit', 'mediavine-create' ),
			'unit_mg'               => _x( 'mg', 'milligrams, nutrition unit', 'mediavine-create' ),
			// ink-saver layout.
			// test-kitchen layout.
			/* translators: %d: number of hours (2 or more) */
			'time_hrs'              => __( '%d hrs', 'mediavine-create' ),
			'tk_serves'             => __( 'Serves', 'mediavine-create' ),
			'tk_difficulty'         => __( 'Difficulty', 'mediavine-create' ),
			'tk_cost'               => __( 'Cost', 'mediavine-create' ),
			'tk_why'                => __( 'Why This Recipe Works', 'mediavine-create' ),
			'tk_tips'               => __( 'Tips', 'mediavine-create' ),
			'tk_instructions_cont'  => __( 'Instructions (continued)', 'mediavine-create' ),
			/* translators: %s: serving size, e.g. "1 cup" */
			'tk_per'                => __( 'Per %s', 'mediavine-create' ),
			'tk_per_serving'        => __( 'Per serving', 'mediavine-create' ),
			'tk_n_saturated_fat'    => __( 'Sat Fat', 'mediavine-create' ),
			'tk_n_trans_fat'        => __( 'Trans Fat', 'mediavine-create' ),
			'tk_n_unsaturated_fat'  => __( 'Unsat Fat', 'mediavine-create' ),
			'tk_n_cholesterol'      => __( 'Chol', 'mediavine-create' ),
			'tk_n_net_carbs'        => __( 'Net Carbs', 'mediavine-create' ),
			'tk_n_sugar_alcohols'   => __( 'Sugar Alc', 'mediavine-create' ),
			'tk_cta_lead'           => __( 'Scan to rate this recipe,', 'mediavine-create' ),
			'tk_cta_rest'           => __( 'see step-by-step photos, or cook hands-free on your phone.', 'mediavine-create' ),
			// large-print layout.
			'lp_makes'              => __( 'Makes', 'mediavine-create' ),
			'lp_steps'              => __( 'Steps', 'mediavine-create' ),
			'lp_steps_continued'    => __( 'Steps (continued)', 'mediavine-create' ),
			'lp_continued'          => __( '(continued)', 'mediavine-create' ),
			'lp_continued_p2'       => __( 'Continued on page 2', 'mediavine-create' ),
			'lp_notes_p2'           => __( 'Notes on page 2', 'mediavine-create' ),
			'lp_notes_nutrition_p2' => __( 'Notes and nutrition on page 2', 'mediavine-create' ),
			/* translators: %d: page number */
			'lp_page'               => __( 'p. %d', 'mediavine-create' ),
			/* translators: %s: serving size, e.g. "1 cup" */
			'lp_nutrition_serving'  => __( 'Nutrition per serving (%s)', 'mediavine-create' ),
			'lp_foot_cta'           => __( 'Scan to cook hands-free on your phone', 'mediavine-create' ),
			'lp_foot_sub'           => __( 'Screen stays on and steps are read aloud. You can also see step photos and rate this recipe.', 'mediavine-create' ),
			'lp_n_calories'         => __( 'calories', 'mediavine-create' ),
			'lp_n_fat'              => __( 'fat', 'mediavine-create' ),
			'lp_n_sat_fat'          => __( 'saturated fat', 'mediavine-create' ),
			'lp_n_carbs'            => __( 'carbs', 'mediavine-create' ),
			'lp_n_fiber'            => __( 'fiber', 'mediavine-create' ),
			'lp_n_sugar'            => __( 'sugar', 'mediavine-create' ),
			'lp_n_protein'          => __( 'protein', 'mediavine-create' ),
			'lp_n_cholesterol'      => __( 'cholesterol', 'mediavine-create' ),
			'lp_n_sodium'           => __( 'sodium', 'mediavine-create' ),
			// photo-header layout.
			'ph_difficulty'         => __( 'Difficulty', 'mediavine-create' ),
			/* translators: %d: page number */
			'ph_page'               => __( 'p. %d', 'mediavine-create' ),
			'ph_notes_p2'           => __( 'Notes on page 2', 'mediavine-create' ),
			'ph_notes_nutrition_p2' => __( 'Notes and nutrition on page 2', 'mediavine-create' ),
			/* translators: %s: author name */
			'ph_recipe_by'          => __( 'Recipe by %s', 'mediavine-create' ),
			// PDF styles (recipe binder, minimal, cookbook, magazine spread).
			'pdf_recipe'            => __( 'Recipe', 'mediavine-create' ),
			'pdf_difficulty'        => __( 'Difficulty', 'mediavine-create' ),
			'pdf_est_cost'          => __( 'Est. cost', 'mediavine-create' ),
			/* translators: %s: serving size, e.g. 1 cup */
			'pdf_per'               => __( 'Per %s', 'mediavine-create' ),
			'pdf_serving'           => __( 'serving', 'mediavine-create' ),
			/* translators: %s: number of servings */
			'pdf_servings'          => __( '%s servings', 'mediavine-create' ),
			'pdf_directions'        => __( 'Directions', 'mediavine-create' ),
			'pdf_method'            => __( 'Method', 'mediavine-create' ),
			'pdf_you_need'          => __( 'You’ll need', 'mediavine-create' ),
			'pdf_cooks_notes'       => __( 'Cook’s notes', 'mediavine-create' ),
			'pdf_tools_products'    => __( 'Tools & products', 'mediavine-create' ),
			'pdf_equip_products'    => __( 'Equipment & products', 'mediavine-create' ),
			'pdf_in_my_kitchen'     => __( 'In my kitchen', 'mediavine-create' ),
			'pdf_shop_recipe'       => __( 'Shop the recipe', 'mediavine-create' ),
			/* translators: %s: section heading, e.g. Directions */
			'pdf_continued'         => __( '%s (continued)', 'mediavine-create' ),
			/* translators: %s: site name */
			'pdf_affiliate'         => __( 'Affiliate links: %s may earn a small commission on purchases, at no extra cost to you.', 'mediavine-create' ),
			'pdf_read_all_tips'     => __( 'Read all tips', 'mediavine-create' ),
			'pdf_read_tips_notes'   => __( 'Read the tips and notes', 'mediavine-create' ),
			'pdf_scan_cta'          => __( 'Scan or tap to rate this recipe or open cook mode', 'mediavine-create' ),
			'pdf_rate_recipe'       => __( 'Rate this recipe', 'mediavine-create' ),
			'pdf_cook_mode'         => __( 'Open cook mode', 'mediavine-create' ),
			/* translators: %s: author name */
			'pdf_recipe_by'         => __( 'Recipe by %s', 'mediavine-create' ),
			/* translators: %s: author name */
			'pdf_from_kitchen'      => __( 'From the kitchen of %s', 'mediavine-create' ),
			'ph_n_calories'         => __( 'calories', 'mediavine-create' ),
			'ph_n_fat'              => __( 'fat', 'mediavine-create' ),
			'ph_n_sat_fat'          => __( 'sat. fat', 'mediavine-create' ),
			'ph_n_carbs'            => __( 'carbs', 'mediavine-create' ),
			'ph_n_fiber'            => __( 'fiber', 'mediavine-create' ),
			'ph_n_sugar'            => __( 'sugar', 'mediavine-create' ),
			'ph_n_protein'          => __( 'protein', 'mediavine-create' ),
			'ph_n_cholesterol'      => __( 'cholesterol', 'mediavine-create' ),
			'ph_n_sodium'           => __( 'sodium', 'mediavine-create' ),
			// On-page toolbar (Print Picker), screen only.
			'pp_toolbar'            => __( 'Print options', 'mediavine-create' ),
			'pp_print'              => __( 'Print', 'mediavine-create' ),
			'pp_back'               => __( 'Back to recipe', 'mediavine-create' ),
			'pp_choose'             => __( 'Choose a layout', 'mediavine-create' ),
			'pp_layouts'            => __( 'Layouts', 'mediavine-create' ),
			'pp_photo'              => __( 'Print photo', 'mediavine-create' ),
			'pp_portrait'           => __( 'Portrait', 'mediavine-create' ),
			'pp_landscape'          => __( 'Landscape', 'mediavine-create' ),
			/* translators: %s: number of printed pages (1) */
			'pp_page'               => __( '%s page', 'mediavine-create' ),
			/* translators: %s: number of printed pages (more than 1) */
			'pp_pages'              => __( '%s pages', 'mediavine-create' ),
			'pp_loading'            => __( 'Loading…', 'mediavine-create' ),
			'pp_printout'           => __( 'Your printout', 'mediavine-create' ),
			'pp_group_quick'        => Print_Layouts::group_labels()[ Print_Layouts::GROUP_QUICK ],
			'pp_group_binder'       => Print_Layouts::group_labels()[ Print_Layouts::GROUP_BINDER ],
			'pp_group_pdf'          => Print_Layouts::group_labels()[ Print_Layouts::GROUP_PDF ],
			// "Save as PDF" tip, by platform. Always followed by pp_tip_links.
			'pp_tip_mac'            => __( 'In the print window, set Destination (or the PDF menu in Safari) to Save as PDF.', 'mediavine-create' ),
			'pp_tip_win'            => __( 'In the print window, pick Save as PDF or Microsoft Print to PDF as the printer.', 'mediavine-create' ),
			'pp_tip_ios'            => __( 'Tap Print, then the Share button › Save to Files.', 'mediavine-create' ),
			'pp_tip_android'        => __( 'In the print window, choose Save as PDF as the printer.', 'mediavine-create' ),
			'pp_tip_links'          => __( 'Links stay clickable.', 'mediavine-create' ),
		];
	}

	/**
	 * The screen-only toolbar on the print page.
	 *
	 * - Admin preview and embeds: none, and never the print dialog.
	 * - Picker mode with two or more offered layouts: the Print Picker
	 *   (`toolbar: picker`), with every offered, accessible layout.
	 * - Otherwise the reader has one option: a slim bar (`toolbar: slim`) and
	 *   the print dialog opens by itself once the layout is ready.
	 *
	 * @param array  $flags    sanitize_print_params().
	 * @param int    $id       Card ID.
	 * @param int    $image_id Card photo attachment ID, or 0.
	 * @param string $selected The layout on the page.
	 * @return array{toolbar:string,autoprint:bool,picker:array|null}
	 */
	public static function toolbar( array $flags, $id, $image_id, $selected ) {
		if ( ! empty( $flags['embed'] ) || ! empty( $flags['preview'] ) ) {
			return [
				'toolbar'   => '',
				'autoprint' => false,
				'picker'    => null,
			];
		}

		$choices = Print_Layouts::reader_choices();
		if ( count( $choices ) < 2 ) {
			return [
				'toolbar'   => 'slim',
				'autoprint' => true,
				'picker'    => null,
			];
		}

		return [
			'toolbar'   => 'picker',
			'autoprint' => false,
			'picker'    => self::picker( $choices, $selected, $id, $image_id ),
		];
	}

	/**
	 * The Print Picker's layouts: reader name, purpose group, orientation,
	 * whether it has a photo slot, its stylesheet (`css`) and, for photo
	 * layouts, the photo sized for its slot.
	 *
	 * @param string[] $slugs    Offered, accessible slugs in display order.
	 * @param string   $selected The layout on the page.
	 * @param int      $id       Card ID.
	 * @param int      $image_id Card photo attachment ID, or 0.
	 * @return array{layouts:array[],selected:string}
	 */
	public static function picker( array $slugs, $selected, $id, $image_id ) {
		$layouts = [];
		foreach ( $slugs as $slug ) {
			$layout = Print_Layouts::get_layout( $slug );
			if ( null === $layout ) {
				continue;
			}

			$entry = [
				'slug'        => $slug,
				'label'       => $layout['reader_label'],
				'group'       => $layout['group'],
				'orientation' => $layout['orientation'],
				'photo'       => $layout['photo'],
			];

			$assets       = Creations_Views::print_assets( $slug );
			$entry['css'] = esc_url_raw( $assets['style_ver'] ? add_query_arg( 'ver', $assets['style_ver'], $assets['style_url'] ) : $assets['style_url'] );
			if ( $entry['photo'] && $image_id ) {
				$entry['image'] = self::image( $image_id, $slug );
			}

			$layouts[] = $entry;
		}

		return [
			'layouts'  => $layouts,
			'selected' => (string) $selected,
		];
	}

	/**
	 * What Classic needs to print the reader's servings and units when it has
	 * no toolbar: just enough for the print app to know it's on Classic.
	 *
	 * @param object $creation Card row.
	 * @return array
	 */
	public static function classic_amounts( $creation ) {
		return [
			'version' => self::VERSION,
			'layout'  => Print_Layouts::CLASSIC,
			'card'    => [ 'id' => (int) $creation->id ],
			'toolbar' => '',
		];
	}

	/**
	 * Times as seconds plus their labels. Only the times the card shows (its
	 * `time_display`) are kept; the rest are 0.
	 *
	 * @param array $published Published snapshot.
	 * @return array
	 */
	private static function times( array $published ) {
		$display = ! empty( $published['time_display'] ) && is_string( $published['time_display'] )
			? array_filter( array_map( 'trim', explode( ',', $published['time_display'] ) ) )
			: [ 'prep_time', 'active_time', 'additional_time' ];

		$labels = [
			'prep_time'       => __( 'Prep Time', 'mediavine-create' ),
			'active_time'     => __( 'Cook Time', 'mediavine-create' ),
			'additional_time' => __( 'Additional Time', 'mediavine-create' ),
			'perform_time'    => __( 'Perform Time', 'mediavine-create' ),
			'total_time'      => __( 'Total Time', 'mediavine-create' ),
		];
		// Stored labels that are the English defaults get translated, like the card does.
		$localized = [
			'Prep Time'       => $labels['prep_time'],
			'Cook Time'       => $labels['active_time'],
			'Additional Time' => $labels['additional_time'],
		];

		$out   = [];
		$shown = 0;
		foreach ( self::TIME_FIELDS as $field ) {
			$seconds = self::seconds( isset( $published[ $field ] ) ? $published[ $field ] : 0 );
			if ( 'total_time' !== $field && ! in_array( $field, $display, true ) ) {
				$seconds = 0;
			}
			if ( 'total_time' !== $field && $seconds ) {
				++$shown;
			}
			$out[ $field ] = $seconds;

			if ( 'total_time' === $field ) {
				$out[ $field . '_label' ] = $labels['total_time'];
				continue;
			}
			$label = isset( $published[ $field . '_label' ] ) && is_string( $published[ $field . '_label' ] ) ? trim( $published[ $field . '_label' ] ) : '';
			if ( isset( $localized[ $label ] ) ) {
				$label = $localized[ $label ];
			}
			$out[ $field . '_label' ] = '' !== $label ? self::plain( $label ) : $labels[ $field ];
		}

		// The card only shows a total next to other times.
		if ( ! $shown ) {
			$out['total_time'] = 0;
		}

		return $out;
	}

	/**
	 * A stored time (object with `original` seconds, or a number) as seconds.
	 *
	 * @param mixed $value Stored time.
	 * @return int
	 */
	private static function seconds( $value ) {
		if ( is_array( $value ) || is_object( $value ) ) {
			$value = (array) $value;
			$value = isset( $value['original'] ) ? $value['original'] : 0;
		}

		return is_numeric( $value ) ? max( 0, (int) $value ) : 0;
	}

	/**
	 * Ingredients, materials and tools as one flat list.
	 *
	 * @param array $published Published snapshot.
	 * @return array[] {type, group, position, original_text (inline HTML), amount, unit, item, note}
	 */
	private static function supplies( array $published ) {
		$out = [];
		foreach ( self::SUPPLY_KEYS as $key ) {
			if ( empty( $published[ $key ] ) || ! is_array( $published[ $key ] ) ) {
				continue;
			}
			// Grouped ({group: [items]}) or a plain list.
			$lists = array_values( $published[ $key ] );
			if ( isset( $lists[0] ) && is_array( $lists[0] ) && isset( $lists[0]['original_text'] ) ) {
				$lists = [ $published[ $key ] ];
			}
			foreach ( $lists as $list ) {
				if ( ! is_array( $list ) ) {
					continue;
				}
				foreach ( $list as $supply ) {
					if ( ! is_array( $supply ) || ! isset( $supply['original_text'] ) ) {
						continue;
					}
					$out[] = [
						'id'            => isset( $supply['id'] ) && is_numeric( $supply['id'] ) ? (int) $supply['id'] : 0,
						'type'          => ! empty( $supply['type'] ) ? sanitize_key( (string) $supply['type'] ) : $key,
						'group'         => ! empty( $supply['group'] ) ? self::plain( (string) $supply['group'] ) : 'mv-has-no-group',
						'position'      => isset( $supply['position'] ) && is_numeric( $supply['position'] ) ? (int) $supply['position'] : count( $out ),
						'original_text' => self::html( (string) $supply['original_text'] ),
						'amount'        => isset( $supply['amount'] ) && is_scalar( $supply['amount'] ) ? self::plain( $supply['amount'] ) : '',
						'unit'          => isset( $supply['unit'] ) && is_scalar( $supply['unit'] ) ? self::plain( $supply['unit'] ) : '',
						'item'          => isset( $supply['item'] ) && is_scalar( $supply['item'] ) ? self::plain( $supply['item'] ) : '',
						'note'          => isset( $supply['note'] ) && is_scalar( $supply['note'] ) ? self::plain( $supply['note'] ) : '',
					];
				}
			}
		}

		return $out;
	}

	/**
	 * Nutrition values as text; empty fields dropped.
	 *
	 * @param mixed $nutrition Published nutrition.
	 * @return array<string,string|bool>
	 */
	private static function nutrition( $nutrition ) {
		$nutrition = is_array( $nutrition ) ? $nutrition : (array) $nutrition;
		$out       = [];
		foreach ( self::NUTRITION_FIELDS as $field ) {
			if ( isset( $nutrition[ $field ] ) && is_scalar( $nutrition[ $field ] ) && '' !== trim( (string) $nutrition[ $field ] ) ) {
				$out[ $field ] = self::plain( $nutrition[ $field ] );
			}
		}
		$out['display_zeros'] = ! empty( $nutrition['display_zeros'] ) && '0' !== (string) $nutrition['display_zeros'];

		return $out;
	}

	/**
	 * Recommended products: title and link.
	 *
	 * @param mixed $products Published products.
	 * @return array[]
	 */
	private static function products( $products ) {
		$out = [];
		if ( ! is_array( $products ) ) {
			return $out;
		}
		foreach ( $products as $product ) {
			$product = (array) $product;
			$title   = isset( $product['title'] ) && is_scalar( $product['title'] ) ? self::plain( $product['title'] ) : '';
			if ( '' === $title ) {
				continue;
			}
			$link  = isset( $product['link'] ) && is_string( $product['link'] ) ? esc_url_raw( $product['link'], [ 'http', 'https' ] ) : '';
			$out[] = [
				'title' => $title,
				'link'  => $link,
			];
		}

		return $out;
	}

	/**
	 * The card post's URL, only when that post is open to visitors.
	 *
	 * @param mixed $post_id Canonical post ID.
	 * @return string
	 */
	private static function permalink( $post_id ) {
		$post = $post_id ? get_post( (int) $post_id ) : null;
		if ( ! $post || post_password_required( $post ) || ! Creations::is_post_open_to_visitors( $post ) ) {
			return '';
		}

		$url = get_permalink( $post );

		return is_string( $url ) ? esc_url_raw( $url ) : '';
	}

	/**
	 * The card photo, from the size that fits the layout's photo slot.
	 *
	 * @param mixed  $attachment_id Thumbnail attachment ID.
	 * @param string $layout        Layout slug, or '' for the generic size.
	 * @return array{id:int,url:string,width:int,height:int}|null
	 */
	private static function image( $attachment_id, $layout = '' ) {
		$attachment_id = absint( $attachment_id );
		if ( ! $attachment_id || ! wp_attachment_is_image( $attachment_id ) ) {
			return null;
		}

		$entry      = $layout ? Print_Layouts::get_layout( $layout ) : null;
		$candidates = $entry && ! empty( $entry['image_size'] ) ? $entry['image_size'] : [ 'large', 'full' ];

		/**
		 * Filters the image size print layouts use for the card photo.
		 *
		 * Defaults to the size that fits the layout's photo slot. If the
		 * attachment doesn't have the size, the next best one is used.
		 *
		 * @param string $size          Registered image size.
		 * @param int    $attachment_id Attachment ID.
		 * @param string $layout        Layout slug ('' when none).
		 */
		$size = apply_filters( 'cre_create_print_image_size', $candidates[0], $attachment_id, (string) $layout );
		if ( is_string( $size ) && '' !== $size && $size !== $candidates[0] ) {
			array_unshift( $candidates, $size );
		}

		$src = wp_get_attachment_image_src( $attachment_id, self::available_size( $attachment_id, $candidates ) );
		if ( ! is_array( $src ) || empty( $src[0] ) ) {
			return null;
		}

		return [
			'id'     => $attachment_id,
			'url'    => esc_url_raw( $src[0] ),
			'width'  => (int) $src[1],
			'height' => (int) $src[2],
		];
	}

	/**
	 * The first size the attachment actually has. WordPress quietly returns
	 * the original (or a smaller image) for a size it never generated, so
	 * check the attachment's metadata instead. Never upscales; `full` always exists.
	 *
	 * @param int      $attachment_id Attachment ID.
	 * @param string[] $candidates    Size names, best first.
	 * @return string
	 */
	public static function available_size( $attachment_id, array $candidates ) {
		foreach ( $candidates as $size ) {
			if ( ! is_string( $size ) ) {
				continue;
			}
			if ( 'full' === $size ) {
				return $size;
			}
			if ( self::has_size( $attachment_id, $size ) ) {
				// A modest original (no 1536/2048 size) beats `large` when `full` is also allowed.
				if ( 'large' === $size && in_array( 'full', $candidates, true ) && self::full_beats_large( $attachment_id ) ) {
					return 'full';
				}
				return $size;
			}

			// Create's cropped sizes are built lazily (as the card does on render).
			if ( 0 === strpos( $size, 'mv_create_' ) ) {
				Images::check_image_size( $attachment_id, [], $size );
				if ( self::has_size( $attachment_id, $size ) ) {
					return $size;
				}
			}
		}

		return 'full';
	}

	/**
	 * Whether the original is wider than `large` yet small enough to embed (≤ 2048px).
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool
	 */
	private static function full_beats_large( $attachment_id ) {
		$meta = wp_get_attachment_metadata( $attachment_id );
		if ( ! is_array( $meta ) || empty( $meta['width'] ) || empty( $meta['sizes']['large']['width'] ) ) {
			return false;
		}
		$full  = max( (int) $meta['width'], (int) ( $meta['height'] ?? 0 ) );
		$large = max( (int) $meta['sizes']['large']['width'], (int) ( $meta['sizes']['large']['height'] ?? 0 ) );

		return $full > $large && $full <= 2048;
	}

	/**
	 * Whether the attachment's metadata lists a generated size.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $size          Size name.
	 * @return bool
	 */
	private static function has_size( $attachment_id, $size ) {
		$meta = wp_get_attachment_metadata( $attachment_id );

		return is_array( $meta ) && isset( $meta['sizes'][ $size ] );
	}

	/**
	 * Plain text: tags stripped, entities decoded (the app escapes on output).
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	private static function plain( $value ) {
		return trim( html_entity_decode( wp_strip_all_tags( (string) $value ), ENT_QUOTES, 'UTF-8' ) );
	}

	/**
	 * Author HTML reduced to what a print layout shows: block structure
	 * (paragraphs, headings, lists) and inline emphasis, no attributes.
	 * Card shortcodes are flattened to their words; the rest are removed.
	 *
	 * @param string $html   Author HTML.
	 * @param bool   $expand Run other shortcodes that wrap words (see expand_text_shortcodes()).
	 * @return string
	 */
	public static function html( $html, $expand = false ) {
		$html = Creations_Views::strip_author_scripts( (string) $html );
		$html = (string) preg_replace( '#<\s*(style|noscript|template|iframe|object)\b[^>]*>.*?<\s*/\s*\1\s*>#is', '', $html );
		$html = self::flatten_shortcodes( $html, $expand );

		return trim( wp_kses( $html, self::allowed_html() ) );
	}

	/**
	 * Structure and emphasis only: no attributes anywhere. Block wrappers stay
	 * so the print app can tell where one line ends and the next begins.
	 *
	 * @return array
	 */
	public static function allowed_html() {
		$tags = [ 'p', 'br', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'li', 'strong', 'b', 'em', 'i', 'sup', 'sub', 'div', 'section', 'article', 'blockquote', 'pre', 'table', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td', 'dl', 'dt', 'dd', 'figcaption' ];

		return array_fill_keys( $tags, [] );
	}

	/**
	 * Turn card shortcodes into print text: tips keep a "Tip:" label, step
	 * names become bold run-ins, linked words keep their words, and every
	 * other registered shortcode (images, ads, video) is removed. With
	 * `$expand`, other shortcodes that wrap words keep what the card shows.
	 *
	 * @param string $html   Author HTML.
	 * @param bool   $expand Keep what other word-wrapping shortcodes show.
	 * @return string
	 */
	private static function flatten_shortcodes( $html, $expand = false ) {
		if ( false === strpos( $html, '[' ) ) {
			return $html;
		}

		$tags  = [ 'cre_tip', 'cre_supply', 'cre_product', 'mv_schema_meta' ];
		$regex = '/' . get_shortcode_regex( $tags ) . '/s';

		$html = (string) preg_replace_callback(
			$regex,
			function ( $m ) {
				// [[tag]] is an escaped shortcode: print it literally.
				if ( '[' === $m[1] && ']' === $m[6] ) {
					return substr( $m[0], 1, -1 );
				}
				$content = isset( $m[5] ) ? self::flatten_shortcodes( $m[5] ) : '';
				switch ( $m[2] ) {
					case 'cre_tip':
						return '' === trim( wp_strip_all_tags( $content ) ) ? '' : ' <em>' . esc_html__( 'Tip:', 'mediavine-create' ) . '</em> ' . $content;
					case 'mv_schema_meta':
						$atts = shortcode_parse_atts( $m[3] );
						$name = is_array( $atts ) && isset( $atts['name'] ) ? trim( html_entity_decode( (string) $atts['name'], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) : '';
						if ( '' === $name ) {
							return '';
						}
						// Run-in name, like the card's run-in style: add a period unless it ends in punctuation.
						$stop = preg_match( '/[.!?:;\x{2026}]$/u', $name ) ? '' : '.';
						return '<strong>' . esc_html( $name . $stop ) . '</strong> ';
					default:
						return $content;
				}
			},
			$html
		);

		return strip_shortcodes( $expand ? self::expand_text_shortcodes( $html ) : $html );
	}

	/**
	 * Re-read the HTML fields that use wrapping shortcodes, running them.
	 *
	 * Only for a layout that is about to print: Classic runs the card's
	 * shortcodes itself, and one that counts its calls must not run twice.
	 *
	 * @param array  $card     Print_Payload::card() result.
	 * @param object $creation Card row.
	 * @return array
	 */
	private static function expand_wrapped_text( array $card, $creation ) {
		$published = json_decode( isset( $creation->published ) ? (string) $creation->published : '', true );
		foreach ( self::HTML_FIELDS as $field ) {
			if ( isset( $published[ $field ] ) && is_string( $published[ $field ] ) && false !== strpos( $published[ $field ], '[/' ) ) {
				$card[ $field ] = self::html( $published[ $field ], true );
			}
		}

		return $card;
	}

	/**
	 * Remove what can't print from a shortcode's output, contents included.
	 *
	 * @param mixed $output Shortcode output.
	 * @return string
	 */
	public static function strip_unprintable( $output ) {
		return (string) preg_replace( '#<\s*(style|script|noscript|template|iframe|object|figure)\b[^>]*>.*?<\s*/\s*\1\s*>#is', '', (string) $output );
	}

	/**
	 * Expand registered shortcodes that wrap words (a styled box around a step),
	 * so those words print. They run the way the card runs them, so one that
	 * hides its content (members only) still hides it. Media shortcodes and
	 * ones with nothing or only a URL inside (images, ads, embeds) are left
	 * for strip_shortcodes().
	 *
	 * @param string $html Author HTML, card shortcodes already flattened.
	 * @return string
	 */
	private static function expand_text_shortcodes( $html ) {
		if ( false === strpos( $html, '[/' ) ) {
			return $html;
		}

		return (string) preg_replace_callback(
			'/' . get_shortcode_regex() . '/s',
			function ( $m ) {
				if ( in_array( $m[2], [ 'caption', 'wp_caption', 'gallery', 'playlist', 'audio', 'video', 'embed' ], true ) ) {
					return $m[0];
				}
				$text = trim( wp_strip_all_tags( strip_shortcodes( isset( $m[5] ) ? $m[5] : '' ) ) );
				if ( '' === $text || preg_match( '#^https?://\S+$#i', $text ) || ( '[' === $m[1] && ']' === $m[6] ) ) {
					return $m[0];
				}

				add_filter( 'do_shortcode_tag', [ __CLASS__, 'strip_unprintable' ], PHP_INT_MAX );
				try {
					return Creations_Views::render_author_html( $m[0] );
				} finally {
					remove_filter( 'do_shortcode_tag', [ __CLASS__, 'strip_unprintable' ], PHP_INT_MAX );
				}
			},
			$html
		);
	}
}
