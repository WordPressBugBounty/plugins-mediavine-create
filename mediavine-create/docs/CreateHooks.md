# Create Actions and Filters

- **Table of Contents**

# Actions in Create

## `mv_{$name}_queue_action`

Defined in lib/class-publish.php (Create 1.7)
`do_action( 'mv_' . $name . '_queue_action', $id )`

### Parameters

- `$id (int)` ID of item or items being queued

## `mv_create_modify_card_style_hooks`

Defined in lib/creations/class-creations-views.php:1159 (Create 1.7)
`do_action( 'mv_create_modify_card_style_hooks', $style, $type )`
See: `mv_create_settings` or `{settings-slug}_settings_value`

### Parameters

- `$style (string)` Card style. Defined in Settings. Can be any of the following: `square` (Simple Square), `dark` (Dark Simple Square), `centered` (Classy Circle), `centered-dark` (Dark Classy Circle), or `big-image` (Hero Image)
- `$type (string)` Card type. Can be one of the following: `recipe`, `diy`, or `list`

## `mv_create_card_before_render`

Fires immediately before Create card template has been built

Defined in lib/creations/class-creations-views.php:1212 (Create 1.7)
`do_action( 'mv_create_card_before_render', $atts )`

### Parameters

- `$atts (array)` All card attributes used to generate card

## `mv_create_card_after_render`

Fires immediately after Create card template has been built

Defined in lib/creations/class-creations-views.php:1222 (Create 1.7)

### Parameters

- `$atts (array)` All card attributes used to generate card
- `$creation_view (array)` Rendered HTML of Create card

---

## `mv_create_card_before_print_render`

Fires immediately before print view output is generated

Defined at lib/creations/class-creations-views.php:1616 (Create 1.7)

### Parameters

- none

## `mv_create_print_head`

Allow developers to add markup to the print view's `<head>`. Fires after default meta data, but before `wp_head()`. On the new print layouts it also fires (no `wp_head()` there); see `cre_create_print_head`

Defined at lib/creations/class-creations-views.php:1628 (Create 1.7)

### Parameters

- `$args (array)` Arguments to pass to hook

### Parameters for `$args`

- `$creation (array|object)` The current Card to display a print view for
- `$card_style (string)` Can be any of the following: `square` (Simple Square), `dark` (Dark Simple Square), `centered` (Classy Circle), `centered-dark` (Dark Classy Circle), or `big-image` (Hero Image)
- `$type (string)` Card type. Can be one of the following: `recipe`, `diy`, or `list`

### Examples

```php
<?php
do_action(
    'mv_create_print_head', [
        'creation'   => $creation,
        'card_style' => $card_style,
        'type'       => $default_type,
    ]
);
?>
```

## `mv_create_print_before`

Fires before card content output, but after `<body>` tag

Defined at lib/creations/class-creations-views.php:1644 (Create 1.7)

### Parameters

- `$args (array)` Arguments to pass to hook

### Parameters for `$args`

- `$creation (array|object)` The current Card to display a print view for
- `$card_style (string)` Can be any of the following: `square` (Simple Square), `dark` (Dark Simple Square), `centered` (Classy Circle), `centered-dark` (Dark Classy Circle), or `big-image` (Hero Image)
- `$type (string)` Card type. Can be one of the following: `recipe`, `diy`, or `list`

### Examples

```php
<?php
/**
 * mv_create_print_before hook.
 */
do_action(
   'mv_create_print_before', [
      'creation'   => $creation,
      'card_style' => $card_style,
      'type'       => $default_type,
   ]
);

```

## `mv_create_print_after`

Fires after card content output, but before closing `</body>` tag

Defined at lib/creations/class-creations-views.php:1644 (Create 1.7)

### Parameters

- `$args (array)` Arguments to pass to hook

### Parameters for `$args`

- `$creation (array|object)` The current Card to display a print view for
- `$card_style (string)` Can be any of the following: `square` (Simple Square), `dark` (Dark Simple Square), `centered` (Classy Circle), `centered-dark` (Dark Classy Circle), or `big-image` (Hero Image)
- `$type (string)` Card type. Can be one of the following: `recipe`, `diy`, or `list`

### **Examples**

```php
<?php
/**
 * mv_create_print_before hook.
 */
do_action(
   'mv_create_print_before', [
      'creation'   => $creation,
      'card_style' => $card_style,
      'type'       => $default_type,
   ]
);
```

## `cre_create_print_head`, `cre_create_print_before`, `cre_create_print_after`

Fire on the print page when it renders one of the new print layouts (anything but Classic). `cre_create_print_head` fires in `<head>` (after the default meta, before the layout stylesheet is printed), `cre_create_print_before` before the layout root, `cre_create_print_after` after the print script.

On the new layouts, only the recipe and what these `*_before` / `*_after` hooks print appear on paper; anything else on the page (ads, consent bars) is screen only.

New layouts run `wp_head()` / `wp_footer()` so analytics, consent and ad scripts load, but every theme and plugin stylesheet is stripped so theme CSS can't break the paper layout (see `cre_create_print_load_head`, `cre_create_print_keep_style` and `cre_create_print_block_ads`). `mv_create_print_head`, `mv_create_print_before` and `mv_create_print_after` still fire on these pages too (each just before its `cre_create_` twin, with the original `$args`), and still fire on Classic. Robots meta printed by `*_print_head` hooks is rewritten to `noindex`, as on Classic.

Applied in `lib/creations/class-creations-views.php` (`render_print_document()`)

### Parameters

- `$args (array)` Everything the `mv_create_print_*` actions get, plus:
  - `$layout (string)` Layout slug being rendered, e.g. `two-column`
  - `$payload (array)` The print payload (see `cre_create_print_payload`)

### Examples

```php
add_action( 'cre_create_print_head', function ( $args ) {
	if ( 'large-print' === $args['layout'] ) {
		echo '<style>.cre-print-large-print h1 { letter-spacing: .02em; }</style>';
	}
} );
```

## Creations API Modification Actions

<aside>
👉🏼 These actions should be changed to either use [`apply_filters`](https://developer.wordpress.org/reference/functions/apply_filters/) or [`do_action_ref_array`](https://developer.wordpress.org/reference/functions/do_action_ref_array/), since they're modifying data instead of outputting data.

</aside>

## `mv_pre_create_card`

Allows modification of request parameters before card is created.

Defined at lib/creations/class-creations-api.php

### Parameters

- `$params (array)` Request parameters to be modified. In a hooked function, `$params` will need to be passed by reference for changes to be reflected in the parent method.

## `mv_pre_create_{$type}_card`

Similar to `mv_pre_create_card`, except targets a specific card type.

Defined at lib/creations/class-creations-api.php

## `mv_post_create_card`

Modify card data after card has been created but before the data is returned by the API

Defined at lib/creations/class-creations-api.php

### Parameters

- `$creation (object?)` Card data to be modified. In a hooked function, `$creation` will need to be passed by reference for changes to be reflected in the parent method.

## `mv_post_create_{$type}_card`

Similar to `mv_post_create_card`, except targets a specific card type.

Defined at lib/creations/class-creations-api.php

## `mv_pre_update_card`

Defined at lib/creations/class-creations-api.php

### Parameters

- `$data`

## `mv_pre_update_{$type}_card`

Defined at lib/creations/class-creations-api.php

### Parameters

- `$data`

## `mv_post_update_card`

Defined at lib/creations/class-creations-api.php

### Parameters

- `$updated`

## `mv_post_update_{$type}_card`

Defined at lib/creations/class-creations-api.php

### Parameters

- `$updated`

# Filters in Create

## Filter: mv_create_trusted_proxy_ips

_Added 2026-07-17._

```php
apply_filters( 'mv_create_trusted_proxy_ips', false ): bool|string[]
```

Applied in `lib/reviews/class-reviews-api.php` (`get_client_ip()`), which backs the per-IP review-submission rate limit.

By default review rate limiting keys on `REMOTE_ADDR` only, because forwarded headers (`X-Forwarded-For` / `X-Real-IP`) are trivially spoofable and would otherwise let a client bypass the 5/hour limit. Sites genuinely behind a trusted reverse proxy (Cloudflare, Nginx, an ALB, etc.) can opt back into reading the forwarded client IP:

- Return `true` to always trust the forwarded headers.
- Return an array of proxy IPs to trust the forwarded headers **only** when the immediate peer (`REMOTE_ADDR`) is one of those IPs.
- Return `false` (default) to never trust them.

**Returns**

- `bool|string[]` — `true`, an allow-list of trusted proxy IPs, or `false`.

## Filter: mv_create_is_pro

_Added/updated 2026-06-26._

```php
apply_filters( 'mv_create_is_pro', false ): bool
```

Applied in `class-plugin.php` (and consumed via `Plugin::is_pro()`).

Returns `true` when the site's **effective subscription tier is anything other than `free`** — i.e. any paid tier (`pro-guides`, `pro-lists`, `pro`), `free-plus`, or an active trial. The semantics are intentionally kept stable for third-party themes/plugins that key on "is this a non-free Create site?"; the free-plus recipe-eligibility floor does **not** flip this filter to `false`.

**Returns**

- `bool` — whether the effective tier is anything other than `free`.

## Filter: mv_create_effective_tier

_Added 2026-06-26._

```php
apply_filters( 'mv_create_effective_tier', $tier ): string $tier
```

Applied in `class-plugin.php`.

Returns the canonical, trial-aware effective tier slug: one of `free`, `free-plus`, `pro-guides`, `pro-lists`, `pro`. During an active trial it resolves to `pro` (Pro Pass). Use this for granular tier-aware behavior instead of the binary `mv_create_is_pro`. (`pro` is the shipped slug and keeps its "full access" meaning; unknown slugs fail closed to `free`.)

**Returns**

- `string` — the canonical effective tier slug.

## Filter: mv_create_tier_floor

_Added 2026-08-25 (CRE-296). Rewritten 2026-09-25 for Create 3.0's explicit plan choice, which replaced the CRE-296 automatic free-plus floor before it ever shipped._

```php
apply_filters( 'mv_create_tier_floor', $tier, $choice ): string $tier
```

Applied in `GateKeeper::default_tier()`.

The tier a site falls back to when Create Studio has never told it what it is entitled to — no stored `mv_create_subscription_tier` value, because the site has never connected, was disconnected, or has not yet synced. Resolves to `free-plus` only if the publisher explicitly chose Free+ via the Create 3.0 plan-choice gate (`GateKeeper::set_free_plan_choice()` / `Plan_Choice`); otherwise `free`. There is no more automatic grant — installation alone no longer entitles a site to Free+, an admin has to choose it.

The floor never overrides a real answer — any explicitly stored tier, including a genuine Studio downgrade to `free`, short-circuits it. Use this to pin a fleet to plain `free` regardless of the publisher's recorded choice.

**Parameters**

- `$tier` `string` — the resolved floor tier (`free` or `free-plus`).
- `$choice` `string` — the publisher's recorded free-plan choice: `''` (none yet), `'free'`, or `'free-plus'`.

**Returns**

- `string` — a tier slug; anything unknown is normalized to `free`.

## Filter: mv_create_init_settings

```php
apply_filters( 'mv_create_init_settings', $settings ): array $settings 
```

Applied in `class-plugin.php`

<aside>
⚠️ Should not be used by non-Create developers, unless they *really* know what they're doing

</aside>

**Parameters**

- `$settings` - An array of settings data to be processed and added to the `mv_settings` DB table

**Returns**

- Array of settings to register in the DB

## Filter: mv_create_fields

```php
apply_filters( 'mv_create_fields', $fields ): array $fields
```

Applied in `admin/class-admin-init.php`

Manages default custom field registration.

**Parameters**

- `$fields` - An array of custom fields

**Returns**

- Array of custom fields

## Filter: mv_create_localized_admin_settings

```php
apply_filters( 'mv_create_localized_admin_settings', $settings ): array $settings
```

Applied in `admin/class-admin-init.php`

Gets settings to localize for frontend

**Parameters**

- `$settings` - An array of custom settings

**Returns**

- Array of custom settings

## Filter: {$namespace}_meta_fields

```php
apply_filters( $this->namespace . '_meta_fields', [] ) : array $fields // $fields is empty by default
```

Applied in `lib/class-custom-content.php`

A dynamic filter that adds meta fields to TinyMCE and Gutenberg editors. `$this->namespace` is a value passed in when the `Custom_Content` class is initialized. Defaults to `'mv-create'`

**Parameters**

- `$fields` - An array of custom fields

**Returns**

- Array of custom fields

## Filter: {$namespace}_content_blocks

```php
apply_filters( $this->namespace . '_content_blocks', [] ) : array $content_blocks // $content_blocks is empty by default
```

Applied in `lib/class-custom-content.php`

A dynamic filter that adds content blocks to Gutenberg editor. `$this->namespace` is a value passed in when the `Custom_Content` class is initialized. Defaults to `'mv-create'`

**Parameters**

- `$content_blocks` - An array of custom blocks to add to Gutenberg

**Returns**

- Array of custom blocks

## Filter: mv_publish_create_settings

```php
apply_filters( 'mv_publish_create_settings', $create_settings ) : array $create_settings
```

Applied in `lib/class-publish.php`

Allow users to add or modify Create settings

**Parameters**

- `$create_settings` - Array of settings

**Returns**

- Array of settings

Usage Example (found in `class-plugin.php`):

```php
add_filter(
   'mv_publish_create_settings', function ( $arr ) {
      // Get the authenticated user to assign the copyright attribution if none has been set in settings.
      $user = wp_get_current_user();
      $arr[ \Mediavine\Create\Plugin::$settings_group. '_copyright_attribution' ] = $user->display_name;

      // Assign the default settings. These can be overwritten by using this filter.
      foreach ( \Mediavine\Create\Plugin::$create_settings_slugs as $slug ) {
         $setting = \Mediavine\Settings::get_setting( $slug );
         if ( $setting ) {
            $arr[ $slug ] = $setting;
         }
      }
      return $arr;
   }
);
```

## Filter: mv_times_to_parse

```php
apply_filters( 'mv_times_to_parse', $times_to_parse ) : array $times_to_parse
```

Applied in `lib/class-publish.php`

Allow users to modify available time labels in Create

**Parameters**

- `$times_to_parse` - Array of time labels to parse

**Returns**

- Array of time labels

Usage Example (Found in `lib/class-publish.php`)

```php
$times_to_parse = [
	'prep_time',
	'active_time',
	'additional_time',
	'perform_time',
	'total_time',
];

//...

$times_to_parse = apply_filters( 'mv_times_to_parse', $times_to_parse );
```

## Filter: mv_time_units_to_parse

```php
apply_filters( 'mv_time_units_to_parse', $time_units_to_parse ) : array $time_units_to_parse
```

Applied in `lib/class-publish.php`

Allow users to modify available time units in Create

**Parameters**

- `$time_units_to_parse` - Array of time units to parse

**Returns**

- Array of time units

Usage Example (Found in `lib/class-publish.php`)

```php
$units_to_parse = apply_filters(
	'mv_time_units_to_parse', [
		'years'   => 31536000,
		'months'  => 2628000,
		'days'    => 86400,
		'hours'   => 3600,
		'minutes' => 60,
		'seconds' => 1,
	]
);
```

## Filter: mv_{$view_base}_style_version

```php
apply_filters( 'mv_' . $view_base . '_style_version', false ) : boolean $has_custom_style
```

Applied in `lib/class-view-loader.php`

Allow theme developers to override Create's default templates. `$view_base` defaults to `'create'`

<aside>
💡 `$view_base` is being detected as not defined in PhpStorm. Looks like there's an array loop and `explode` statement involved. Some additional code hinting may clear up this issue, otherwise it appears as if this filter would never actually work.

</aside>

**Parameters**

- `$has_custom_style` - Flag for determining if a theme template is active

**Returns**

- `true` if a theme developer has explicitly overridden `mv_create_style_version`. otherwise `false`

## Filter: mv_{$view_base}_view_theme_dir

```php
apply_filters( 'mv_' . $view_base . '_view_theme_dir', 'mv_create' ) : string $view_base
```

Applied in `lib/class-view-loader.php`

Allow theme developers to change the base directory name inside their theme from `'mv_create'` to one of their choosing. Works in conjunction with `mv_{$view_base}_style_version`

**Parameters**

- `$view_base` - Determines the theme base. Defaults to `mv_create`

**Returns**

- `string` Name of theme base if overridden. Otherwise defaults to `mv_create`

## Filter: mv_locate_view

```php
apply_filters( 'mv_locate_view', $view, $view_name, $view_style, $default_path ) : string $view
```

Applied in `lib/class-view-loader.php`

May allow theme developers to change the template path to one of their choosing.

**Parameters**

- `$view` - Default parameter passed by `apply_filters`. Default view being modified.
- `$view_name` -
- `$view_style` -
- `$default_path` -

**Returns**

- `string` Template path is overridden

## Filter: mv_create_jtr_button_filter

```php
apply_filters( 'mv_create_jtr_button_filter', 'the_content' ) : string $jtr_button_filter
```

Applied in `lib/creations/class-creations-jump-to-recipe.php`

Filters the hook used for the jump to recipe button output

## Filter: mv_create_jtr_screen_reader_filter

```php
apply_filters( 'mv_create_jtr_screen_reader_filter', 'wp_footer' ) : string $jtr_screen_reader_filter
```

Applied in `lib/creations/class-creations-jump-to-recipe.php`

<aside>
💡 These two filters above should be left alone, except by Create devs

</aside>

## Filter: mv_create_auto_output_jtr_shortcode

```php
apply_filters( 'mv_create_auto_output_jtr_shortcode', true ) : boolean $display_jtr
```

Applied in `lib/creations/class-creations-jump-to-recipe.php`

Allows theme developers to prevent output of JTR button in favor of using the `[mv_create_jtr]` shortcode.

**Parameters**

- `$display_jtr` Boolean flag to turn off JTR output. Defaults to `true`

**Returns**

- `boolean` Prevents or allows output of JTR button

## Filter: mv_create_screen_reader_skip_to_card_class

```php
apply_filters( 'mv_create_screen_reader_skip_to_card_class', $screen_reader_class ) : string $screen_reader_class
```

Applied in `lib/creations/class-creations-jump-to-recipe.php`

Filters the screen reader class used by Create. Allows theme developers to add additional classes  alongside the screen reader class, or even remove it to replace it with their own.

**Parameters**

- `$screen_reader_class` - Default screen-reader class. Can be overridden or added to

**Returns**

- `string` Screen-reader class

## Filter: mv_create_screen_reader_skip_to_card_css

```php
apply_filters( 'mv_create_screen_reader_skip_to_card_css', $screen_reader_css ) : string $screen_reader_css
```

Applied in `lib/creations/class-creations-jump-to-recipe.php`

Filters the screen reader CSS added by Create.

**Parameters**

- `$screen_reader_css` - CSS to be filtered

**Returns**

- `string` Screen-reader CSS

## Filter: mv_create_image_sizes

<aside>
💡 3rd party devs should leave this filter alone, as it's not clear what it does from looking at source code

</aside>

```php
apply_filters( 'mv_create_image_sizes', $image_sizes, $function ) : array $image_sizes
```

Applied in `lib/creations/class-creations-views.php`

Filters Create's default image sizes array

**Parameters**

- `$image_sizes` - Array of image sizes
- `$function` - Passes the name of the function where filter is applied

**Returns**

- `array`- Array of image sizes

## Filter: mv_create_image_size_names

<aside>
💡 3rd party devs should leave this filter alone, as it's not clear what it does from looking at source code

</aside>

```php
apply_filters( 'mv_create_image_size_names', $image_size_names ) : array $image_size_names
```

Applied in `lib/creations/class-creations-views.php`

Filters image size names

**Parameters**

- `$image_size_names` - Array of image size names

**Returns**

- `array` - Array of image size names

## Filter: mv_recipe_stylesheet

```php
apply_filters( 'mv_recipe_stylesheet', $recipe_stylesheet_url ) : string $recipe_stylesheet_url
```

Applied in `lib/creations/class-creations-views.php`

Allows developers to override Create's default Recipe card stylesheets.

**Parameters**

- `$recipe_stylesheet_url` Default Create Card stylesheet

**Returns**

- `string` Create Card stylesheet

<aside>
👉🏽 There is room for improvement of this filter. It currently runs inside a loop, with the card type added to the stylesheet url. Adding an additional parameter such as `$card_style` would allow 3rd party devs to override Create's styles for specific card styles instead of using a brute-force "all-in" method.

</aside>

## Filter: mv_create_review_mode

```php
apply_filters( 'mv_create_review_mode', $mode ) : string $mode
```

Applied in `lib/reviews/class-rating-policy.php`

Overrides how readers leave feedback. `'reviews'` opens a review form after a rating; `'ratings'` saves every rating on click with no form; `'comments'` collects ratings through the native WordPress comment form (Pro Guides / Pro, `GateKeeper::FEATURE_REVIEW_COMMENTS`; sites without the tier fall back to `'reviews'`). Any other value falls back to `'reviews'`.

**Parameters**

- `$mode` The stored "How Readers Leave Feedback" setting

**Returns**

- `string` `'reviews'`, `'ratings'` or `'comments'`

## Filter: mv_create_ratings_prompt_threshold

```php
apply_filters( 'mv_create_ratings_prompt_threshold', $mv_create_ratings_prompt_threshold ) : float $mv_create_ratings_prompt_threshold
```

Applied in `lib/reviews/class-rating-policy.php` (`Rating_Policy::prompt_threshold()`), used by the card script and the Reviews API

Allows developers to override Create's default ratings prompt threshold: ratings at or above it never open the review form. Defaults to 5.5 (the form always opens) with the review form on, 0.5 in Ratings-only mode

**Parameters**

- `$mv_create_ratings_prompt_threshold` Default ratings prompt threshold

**Returns**

- `float` Ratings prompt threshold

## Filter: cre_create_republish_stuck_edits

```php
apply_filters( 'cre_create_republish_stuck_edits', $republish ) : bool $republish
```

Applied in `lib/creations/class-stuck-edits.php`, before each batch

Versions 3.4.0 to 3.4.2 didn't publish a card's autosaved edits when its post was updated. After updating from one of them, Create publishes those cards once, in the background. Return false before updating (in an mu-plugin) to leave them as they are. Once a batch has seen false, it doesn't start again.

**Parameters**

- `$republish` Default: true

**Returns**

- `bool` Whether to publish them

## Filter: cre_create_user_can_rate

```php
apply_filters( 'cre_create_user_can_rate', $can, $user_id ) : bool $can
```

Applied in `lib/reviews/class-comment-ratings.php` (`Comment_Ratings::user_can_rate()`), used by the card script, the comment form and the comment-rating endpoint

Whether a user may leave star ratings on cards. Site staff (users who can moderate comments) can still comment and reply, but don't rate, so their own ratings don't skew their cards. Return true to let staff rate.

**Parameters**

- `$can` Default: false for users with `moderate_comments`, true otherwise (including visitors)
- `$user_id` User ID (0 for visitors)

**Returns**

- `bool` Whether the user may rate

## Filter: cre_create_step_name_separator

```php
apply_filters( 'cre_create_step_name_separator', $separator, $key ) : string $separator
```

Applied in `lib/creations/class-creations-views-step-display.php` (`Creations_Views_Step_Display::step_name_separator()`)

The text shown after a run-in step name ("Mix: Stir the…"). Publishers choose from a few options in Settings; use this filter for anything else. The result is printed inside a CSS string, so quotes, backslashes, `<`, `>`, braces, semicolons and control characters are removed and it is cut to 5 characters.

**Parameters**

- `$separator` Text for the chosen option: `:`, `.`, ` –` or empty
- `$key` Chosen option: `colon`, `period`, `dash` or `none`

**Returns**

- `string` Text after the step name

**Example**

```php
add_filter( 'cre_create_step_name_separator', function ( $separator, $key ) {
	return 'dash' === $key ? ' —' : $separator;
}, 10, 2 );
```

## Filter: cre_create_step_supplies_label

```php
apply_filters( 'cre_create_step_supplies_label', $label, $key ) : string $label
```

Applied in `lib/creations/class-creations-views-step-display.php` (`Creations_Views_Step_Display::ingredient_line_label()`)

The label before a step's supply line, when Linked Supplies is "Supply line under the step". Publishers choose from a few options in Settings; use this filter for anything else. Return an empty string for no label. The label is escaped when printed.

**Parameters**

- `$label` Translated text for the chosen option: "For this step", "You'll need", "Uses" or empty
- `$key` Chosen option: `for_step`, `need`, `uses` or `none`

**Returns**

- `string` Label text

**Example**

```php
add_filter( 'cre_create_step_supplies_label', function ( $label, $key ) {
	return 'for_step' === $key ? 'Ingredients for this step' : $label;
}, 10, 2 );
```

## Filter: cre_create_comment_system

```php
apply_filters( 'cre_create_comment_system', $system ) : string $system
```

Applied in `lib/reviews/class-comments-setup.php` (`Comments_Setup::detect_system()`), used by the WordPress-comments setup wizard

The comment system the wizard detected. `native` and `trellis` are supported; `wpdiscuz`, `jetpack`, `disqus` and `closed` block switching to comments mode. Override it when detection is wrong, e.g. a comment plugin Create doesn't recognize, or one you've switched off on recipe posts.

**Parameters**

- `$system` One of `native`, `trellis`, `wpdiscuz`, `jetpack`, `disqus`, `closed`

**Returns**

- `string` Comment system ID

## Filter: cre_create_print_layouts

```php
apply_filters( 'cre_create_print_layouts', $layouts ) : array $layouts
```

Applied in `lib/print/class-print-layouts.php` (`Print_Layouts::get_layouts()`), used by Settings → Print, the print page and the reader Print Picker

The print layout registry. Relabel or describe layouts, or remove ones you never want offered. Plan gates can't be changed here: each layout's gate comes from your plan (unknown slugs count as premium), and `classic` is always kept. Slugs must be `sanitize_key()`-safe.

**Parameters**

- `$layouts` Slug => `{label, reader_label (the short name readers see in the Print Picker; defaults to label), description, orientation (portrait|landscape), group (quick|binder|pdf), image_size, photo (whether it has a photo slot; defaults to whether it sets image_size), card_types (the cards it prints: `recipe`, `diy` or both; defaults to `recipe`), howto_description (its description for How-Tos, where that differs)}`

**Returns**

- `array` The registry

## Filter: cre_create_print_layout

```php
apply_filters( 'cre_create_print_layout', $result, $params, $creation_payload, $bypass_gates ) : array $result
```

Applied in `lib/print/class-print-layouts.php` (`Print_Layouts::resolve()`), used by the print page

The layout a print request resolved to. Return a different registered `layout` to override it; an unknown slug falls back to Classic, and `orientation` always follows the layout.

**Parameters**

- `$result` `{layout, orientation, why, requested, downgraded, suggestion}`
- `$params` Allowlisted request params (`layout`, `embed`, `image`, `preview`)
- `$creation_payload` The card (array, object or null)
- `$bypass_gates` Whether plan gating was bypassed (admin preview)

**Returns**

- `array` The resolved layout

## Filter: cre_create_print_payload

```php
apply_filters( 'cre_create_print_payload', $payload, $creation, $resolved ) : array $payload
```

Applied in `lib/print/class-print-payload.php` (`Print_Payload::build()`), used by the print page for every layout but Classic

The data a print layout renders from: the card (from its published version only), branding, QR code, translated strings and page flags. It reaches the page as JSON; text is escaped and HTML fields are re-sanitized to inline-only markup by the print script, so keep any HTML you add simple. Products whose link goes to Amazon are flagged `amazon` (again after this filter): their link works on screen but is left off paper and PDFs.

**Parameters**

- `$payload` Print payload (`card`, `layout`, `orientation`, `group`, `brand`, `qr`, `strings`, `embed`, `preview`, `toolbar`, `autoprint`, `picker`, …)
- `$creation` The card row
- `$resolved` Result of `cre_create_print_layout`

**Returns**

- `array` Print payload

## Filter: cre_create_print_load_head

```php
apply_filters( 'cre_create_print_load_head', $load, $layout, $payload ) : bool $load
```

Applied in `lib/creations/class-creations-views.php` (`print_loads_head()`), used by the print page for every layout but Classic

Whether the print layout page runs the theme's `wp_head()` / `wp_footer()`. Stylesheets from them are always stripped. Default true, false for the admin settings preview.

**Parameters**

- `$load` Default true
- `$layout` Layout slug
- `$payload` Print payload

**Returns**

- `bool` Whether to run `wp_head()` / `wp_footer()`

## Filter: cre_create_print_block_ads

```php
apply_filters( 'cre_create_print_block_ads', $block, $layout, $payload ) : bool $block
```

Applied in `lib/creations/class-creations-views.php` (`print_blocks_ads()`), used by the print page for every layout but Classic when it runs `wp_head()` / `wp_footer()`

Whether ad scripts are kept off the print page. Ads are allowed by default: the Print Picker moves clear of sticky ads, and ads never appear on the printed page or in a saved PDF. When true, scripts from known ad networks are dequeued and removed from the `wp_head()` / `wp_footer()` output: Mediavine, Raptive (AdThrive), Ezoic, Monumetric, Journey (Grow), Google AdSense and Ad Manager, Freestar, Sortable and Playwire. A script matches by its address, its handle, or an inline loader that names one of those addresses. Analytics and consent scripts are kept.

**Parameters**

- `$block` Default false
- `$layout` Layout slug
- `$payload` Print payload

**Returns**

- `bool` Whether to drop ad scripts

```php
// No ads on print pages.
add_filter( 'cre_create_print_block_ads', '__return_true' );
```

## Filter: cre_create_print_keep_style

```php
apply_filters( 'cre_create_print_keep_style', $keep, $handle_or_tag, $layout ) : bool $keep
```

Applied in `lib/creations/class-creations-views.php`, used by the print page for every layout but Classic

Whether a stylesheet stays on a print layout page. Called once with the style's handle when it is dequeued, and once with the full `<link>` / `<style>` tag when it is stripped from `wp_head()` / `wp_footer()` output, so match on either.

**Parameters**

- `$keep` Default false
- `$handle_or_tag` Style handle, or the tag's markup
- `$layout` Layout slug

**Returns**

- `bool` Whether to keep the style

## Filter: cre_create_print_brand

```php
apply_filters( 'cre_create_print_brand', $brand ) : array $brand
```

Applied in `lib/print/class-print-payload.php` (`Print_Payload::brand()`), used when branding is on (Pro Pass)

Branding on the new print layouts and PDFs. A blank Accent Color uses the card theme color when it shows on white paper (at least 3:1 contrast), otherwise `#333333`; a blank Heading Color uses `#242424`. Colors that aren't hex values are dropped back to these.

**Parameters**

- `$brand` `{name, url, mark (logo URL), colors: {accent, heading}}`

**Returns**

- `array` Branding

## Filter: cre_create_print_qr_url

```php
apply_filters( 'cre_create_print_qr_url', $url, $permalink, $is_pdf ) : string $url
```

Applied in `lib/print/class-print-payload.php` (`Print_Payload::qr()`)

Where the printout's QR code points. Not called when the card's post isn't public (no QR code prints).

**Parameters**

- `$url` Card post URL with `utm_source=print` (or `pdf`) and `utm_medium=qr`
- `$permalink` Card post URL
- `$is_pdf` Whether the layout is in the Best as PDF group

**Returns**

- `string` QR code URL

## Filter: cre_create_print_image_size

```php
apply_filters( 'cre_create_print_image_size', $size, $attachment_id, $layout ) : string $size
```

Applied in `lib/print/class-print-payload.php`, used for the card photo on the new print layouts

Each layout asks for the size that fits its photo slot (the registry's `image_size`): small slots use Create's pre-cropped sizes (`mv_create_4x3_high_res`, `mv_create_1x1_high_res`), large slots use `2048x2048`, then `1536x1536`, `large` and `full`. If the attachment doesn't have the size, the next one that exists is used, so a photo is never upscaled.

**Parameters**

- `$size` Registered image size. Default is the layout's preferred size (e.g. `2048x2048`, `mv_create_4x3_high_res`)
- `$attachment_id` Attachment ID
- `$layout` Layout slug (e.g. `pdf-cookbook`)

**Returns**

- `string` Image size name

## Filter: mv_create_ratings_submit_threshold

```php
apply_filters( 'mv_create_ratings_submit_threshold', $mv_create_ratings_submit_threshold ) : float $mv_create_ratings_submit_threshold
```

Applied in `lib/reviews/class-rating-policy.php` (`Rating_Policy::submit_threshold()`), used by the card script and the Reviews API

Allows developers to override Create's default ratings submit threshold: ratings at or above it save without a written review. Defaults to the "Require a written review for ratings of" setting + 0.5 (e.g. 3.5), or 0.5 in Ratings-only mode

**Parameters**

- `$mv_create_ratings_prompt_threshold` Default ratings submit threshold

**Returns**

- `float` Ratings submit threshold

## Filter: mv_create_style_version

```php
apply_filters( 'mv_create_style_version', $card_style_version, $attributes ) : string $card_style_version
```

Applied in `lib/creations/class-creations-views.php`

Allows developers to override stylesheet version for `mv_create_card` short-code

**Parameters**

- `$card_style_version` Default style version
- `$attributes` Available short-code attributes

**Returns**

- `string` Ratings submit threshold

## Filter: mv_create_card_render

```php
apply_filters( 'mv_create_card_render', $creation_view, $attributes ) : string $creation_view
```

Applied in `lib/creations/class-creations-views.php`

Allows developers to modify the short-code data before it is outputted

**Parameters**

- `$creation_view` Default style version
- `$attributes` Available short-code attributes

**Returns**

- `string` Ratings submit threshold

## Filter: mv_create_diy_additionals

```php
apply_filters( 'mv_create_diy_additionals', $diy_additionals, $creation ) : array $diy_additionals
```

Applied in `lib/creations/class-creations-views.php`

Allows developers to modify the short-code data for How-Tos before it is outputted

**Parameters**

- `$diy_additionals` Additional parameters specific to How-To Cards
- `$creation` Available short-code attributes

**Returns**

- `array` Modified additional parameters specific to How-To Cards

## Filter: mv_create_time_output

```php
apply_filters( 'mv_create_time_output', $time_output, $time_array ) : string $time_output
```

Applied in `lib/creations/class-creations-views.php`

Allows developers to modify card time output

**Parameters**

- `$time_output` The original time string to be included as part of the card output
- `$time_array` Array of time attributes used to build the string

**Returns**

- `string` Modified card time string

## Filter: mv_create_print_title

```php
apply_filters( 'mv_create_print_title', $creation_title ) : string $creation_title
```

Applied in `lib/creations/class-creations-views.php`

Allows developers to modify the card title for print views

**Parameters**

- `$creation_title` The original card title for print views

**Returns**

- `string` Modified card title

## Filter: mv_create_{$default_type}_print_card_style

```php
apply_filters( 'mv_create_{$default_type}_print_card_style', $card_style ) : string $card_style
```

Applied in `lib/creations/class-creations-views.php`

Allows developers to modify the card style of a specific type (Recipes or How-Tos) for print views

**Parameters**

- `$card_style` The original card style for print views. Defaults to `'square'`

**Returns**

- `string` Modified card style

## Filter: {$namespace}_meta_fields

```php
apply_filters( '{$namespace}_meta_fields', $meta ) : array $meta
```

Applied in `lib/creations/class-creations-meta-blocks.php`

Allow devs to filter blocks array before registering

**Parameters**

- `$meta` Meta blocks to filter. Defaults to `[]`

**Returns**

- `array` Modified list of meta blocks

## Filter: mv_create_dbi_update_remove_original_object_id

```php
apply_filters( 'mv_create_dbi_update_remove_original_object_id', $should_remove_id ) : boolean $should_remove_id
```

Applied in `lib/creations/class-creations-api.php`

**Parameters**

- `$should_remove_id` The flag that determines whether or not the original object id should be removed. Defaults to `true`

**Returns**

- `boolean` Remove original object id

## Filter: mv_test_is_main_query

```php
apply_filters( 'mv_test_is_main_query', is_main_query() ) : boolean $is_main_query
```

Applied in `lib/creations/class-creations.php`

This filter only exists for unit tests, since `is_main_query()` will always return false in unit tests. 3rd party devs should not touch this filter.

**Parameters**

- `$is_main_query` Flag to check if the query running on the page is the main one. Defaults to value of `is_main_query()`

**Returns**

- `boolean` Is the query running the main query. Default to value of `is_main_query()`

## Filter: mv_create_card_pre_publish_data

```php
apply_filters( 'mv_create_card_pre_publish_data', $creation ) : object $creation
```

Applied in `lib/creations/class-creations.php`

Allow devs to filter the Create card data prior to publish

**Parameters**

- `$creation` Create card data

**Returns**

- `object` Modified Creation object

## Filter: mv_create_is_theme_genesis

```php
apply_filters( 'mv_create_is_theme_genesis', $is_theme_genesis ) : boolean $is_theme_genesis
```

Applied in `lib/helpers/functions-helpers.php`

Overrides if theme is Genesis. For PHPUnit tests only

**Parameters**

- `$is_theme_genesis` Overrides if theme is Genesis

**Returns**

- `boolean`

## Filter: mv_create_is_theme_trellis

```php
apply_filters( 'mv_create_is_theme_trellis', $is_theme_trellis ) : boolean $is_theme_trellis
```

Applied in `lib/helpers/functions-helpers.php`

Overrides if theme is Trellis. For PHPUnit tests only

**Parameters**

- `$is_theme_trellis` Overrides if theme is Trellis

**Returns**

- `boolean`

## Filter: mv_create_doing_filter_{$filter}

```php
apply_filters( 'mv_create_doing_filter_{$filter}', $doing_filter ) : boolean $doing_filter
```

Applied in `lib/helpers/functions-helpers.php`

Overrides if the filter is currently being processed. For PHPUnit tests only

**Parameters**

- `$doing_filter` Is filter currently running?

**Returns**

- `boolean`

## Filter: mv_create_current_post_id

```php
apply_filters( 'mv_create_current_post_id', $post_id ) : int $post_id
```

Applied in `lib/helpers/functions-helpers.php`

**Parameters**

- `$post_id`

**Returns**

- `int` Post ID

## Filter: mv_create_plugin_class_checks

```php
apply_filters( 'mv_create_plugin_class_checks', $class_checks ) : array $class_checks
```

Applied in `lib/helpers/class-plugin-checker.php`

Filters the plugin slugs and class names to check for active plugins. 3rd party devs shouldn't have to touch this filter.

**Parameters**

- `$class_checks` Array with plugin slug as keys and classes to check in a value array

**Returns**

- `array` Modified array with plugin slug as keys and classes to check in a value array

## Filter: mv_create_plugin_function_checks

```php
apply_filters( 'mv_create_plugin_function_checks', $function_checks ) : array $function_checks
```

Applied in `lib/helpers/class-plugin-checker.php`

Filters the plugin slugs and function names to check for active plugins. 3rd party devs shouldn't have to touch this filter.

**Parameters**

- `$function_checks` Array with plugin slug as keys and functions to check in a value array

**Returns**

- `array` Modified array with plugin slug as keys and functions to check in a value array

## Filter: mv_create_plugin_function_checks

```php
apply_filters( 'mv_create_plugin_function_checks', $function_checks ) : array $function_checks
```

Applied in `lib/helpers/class-plugin-checker.php`

Filters the plugin slugs and function names to check for active plugins. 3rd party devs shouldn't have to touch this filter.

**Parameters**

- `$function_checks` Array with plugin slug as keys and functions to check in a value array

**Returns**

- `array` Modified array with plugin slug as keys and functions to check in a value array

## Filter: mv_create_plugin_function_checks

```php
apply_filters( 'mv_create_plugin_function_checks', $function_checks ) : array $function_checks
```

Applied in `lib/helpers/class-plugin-checker.php`

Filters the plugin slugs and function names to check for active plugins. 3rd party devs shouldn't have to touch this filter.

**Parameters**

- `$function_checks` Array with plugin slug as keys and functions to check in a value array

**Returns**

- `array` Modified array with plugin slug as keys and functions to check in a value array

## Filter: mv_generate_intermediate_sizes_return_early

```php
apply_filters( 'mv_generate_intermediate_sizes_return_early', $return_early ) : bool $return_early
```

Applied in `lib/images/class-images.php`

Filters to return early from generate_intermediate_sizes. Some servers have issues with the core `wp_generate_attachment_metadata` function

**Parameters**

- `$return_early` Default 'false'. Return 'true' to return early

**Returns**

- `bool`

## Filter: mv_intermediate_image_sizes_advanced

```php
apply_filters( 'mv_intermediate_image_sizes_advanced', $img_sizes, $image_id ) : array $img_sizes
```

Applied in `lib/images/class-images.php`

Filters the array of available image sizes.

**Parameters**

- `$img_sizes` Array of image sizes to filter
- `$image_id` ID of image being filtered

**Returns**

- `bool`

## Filter: mv_create_image_resolutions

```php
apply_filters( 'mv_create_image_resolutions', $resolution ) : array $resolution
```

Applied in `lib/images/class-images.php`

Filters the array of Create's default image resolution sizes

**Parameters**

- `$resolution` Default image resolution sizes

**Returns**

- `array`

## Filter: mv_create_json_ld_build_creation

```php
apply_filters( 'mv_create_json_ld_build_creation', $creation, $type ) : array|object $creation
```

Applied in `lib/json-ld/class-json-ld.php`

Filters the Creation object before JSON+LD is outputted

**Parameters**

- `$creation` The Creation object to modify
- `$type` The Creation type

**Returns**

- `array|object`

## Filter: mv_create_json_ld_build_creation_{$type}

```php
apply_filters( 'mv_create_json_ld_build_creation_{$type}', $creation ) : array|object $creation
```

Applied in `lib/json-ld/class-json-ld.php`

Filters the Creation object by type before JSON+LD is outputted

**Parameters**

- `$creation` The Creation object to modify

**Returns**

- `array|object`

## Filter: mv_schema_types

```php
apply_filters( 'mv_schema_types', $schema_types, $type, $creation ) : array $schema_types
```

Applied in `lib/json-ld/class-json-ld.php`

Filters the available schema types

**Parameters**

- `$schema_types` Array of schema types to modify
- `$type` The Creation type
- `$creation` The Creation object

**Returns**

- `array`

## Filter: mv_create_json_ld_output

```php
apply_filters( 'mv_create_json_ld_output', $json_ld, $type, $creation ) : array $json_ld
```

Applied in `lib/json-ld/class-json-ld.php`

Filters the JSON+LD array before output

**Parameters**

- `$json_ld` JSON+LD array to modify
- `$type` The Creation type
- `$creation` The Creation object

**Returns**

- `array`

## Filter: mv_create_json_ld_output_{$type}

```php
apply_filters( 'mv_create_json_ld_output_{$type}', $json_ld, $creation ) : array $json_ld
```

Applied in `lib/json-ld/class-json-ld.php`

Filters the JSON+LD array by type before output

**Parameters**

- `$json_ld` JSON+LD array to modify
- `$creation` The Creation object

**Returns**

- `array`

## Filter: mv_create_json_ld_step_sections

```php
apply_filters( 'mv_create_json_ld_step_sections', $use_sections, $creation, $schema_prop ) : bool $use_sections
```

Applied in `lib/json-ld/class-json-ld-types.php`

Filters whether headings in a card's instructions group the steps under them into `HowToSection`s. Return `false` to output a flat `HowToStep` list.

**Parameters**

- `$use_sections` Whether to output HowToSections. Default `true`
- `$creation` The Creation data
- `$schema_prop` Schema property name (e.g. `recipeInstructions`)

**Returns**

- `bool`

## Filter: mv_json_ld_value_

```php
apply_filters( 'mv_json_ld_value_', $value, $schema_type, $schema_prop, $json_ld, $creation ) : mixed $value
```

Applied in `lib/json-ld/class-json-ld-types.php`

Filters the JSON+LD value

**Parameters**

- `$value` Value to be filtered
- `$schema_type`Yype of schema (e.g. string, integer, time)
- `$schema_prop` Property name of the schema item
- `$json_ld` The current build of the JSON-LD array
- `$creation` The full creation array for relationships

**Returns**

- `array`

## Filter: mv_json_ld_value_type_{$schema_type}

```php
apply_filters( 'mv_json_ld_value_type_' . $schema_type, $value, $schema_type, $schema_prop, $json_ld, $creation ) : mixed $value
```

Applied in `lib/json-ld/class-json-ld-types.php`

Filters the JSON+LD value by schema type

**Parameters**

- `$value` Value to be filtered
- `$schema_type`Yype of schema (e.g. string, integer, time)
- `$schema_prop` Property name of the schema item
- `$json_ld` The current build of the JSON-LD array
- `$creation` The full creation array for relationships

**Returns**

- `array`

## Filter: mv_create_image_resolutions

```php
apply_filters('mv_create_image_resolutions', $create_image_sizes) : array $create_image_sizes
```

Applied in `lib/json-ld/class-json-ld-types.php`

Allow users to filter which resolutions are included in JSON-LD

**Parameters**

- `$create_image_sizes` Value to be filtered

Default `$create_image_sizes`:

```php
[
   '_medium_res',
   '_medium_high_res',
   '_high_res',
]
```

**Returns**

- `array`

## Filter: mv_json_ld_nutrition_map

```php
apply_filters('mv_json_ld_nutrition_map', $nutrition_map) : array $nutrition_map
```

Applied in `lib/json-ld/class-json-ld-types.php`

Allow users to filter the nutrition map for JSON-LD

**Parameters**

- `$nutrition_map` Nutrition map to be filtered

Default `$nutrition_map`:

```php
[
			'calories'        => [
			   'schema' => 'calories',
			   'text'   => __( ' calories', 'mediavine' ),
			],
			'carbohydrates'   => [
			   'schema' => 'carbohydrateContent',
			   'text'   => __( ' grams carbohydrates', 'mediavine' ),
			],
			'cholesterol'     => [
			   'schema' => 'cholesterolContent',
			   'text'   => __( ' milligrams cholesterol', 'mediavine' ),
			],
			'total_fat'       => [
			   'schema' => 'fatContent',
			   'text'   => __( ' grams fat', 'mediavine' ),
			],
			'fiber'           => [
			   'schema' => 'fiberContent',
			   'text'   => __( ' grams fiber', 'mediavine' ),
			],
			'protein'         => [
			   'schema' => 'proteinContent',
			   'text'   => __( ' grams protein', 'mediavine' ),
			],
			'saturated_fat'   => [
			   'schema' => 'saturatedFatContent',
			   'text'   => __( ' grams saturated fat', 'mediavine' ),
			],
			'serving_size'    => [
			   'schema' => 'servingSize',
			   'text'   => null,
			],
			'sodium'          => [
			   'schema' => 'sodiumContent',
			   'text'   => __( ' milligrams sodium', 'mediavine' ),
			],
			'sugar'           => [
			   'schema' => 'sugarContent',
			   'text'   => __( ' grams sugar', 'mediavine' ),
			],
			'trans_fat'       => [
			   'schema' => 'transFatContent',
			   'text'   => __( ' grams trans fat', 'mediavine' ),
			],
			'unsaturated_fat' => [
			   'schema' => 'unsaturatedFatContent',
			   'text'   => __( ' grams unsaturated fat', 'mediavine' ),
			],
]
```

**Returns**

- `array`

## Filter: mv_create_json_ld

```php
apply_filters('mv_create_json_ld', $json_ld, $creations, $post_id) : array $json_ld
```

Applied in `lib/json-ld/class-json-ld-runtime.php`

Filters the JSON-LD schema to go in a script tag in `wp_head`

**Parameters**

- `$json_ld` Encoded json object of JSON-LD schema
- `$creations` List of creations in an `id` => `published_data` format
- `$post_id`Id of the current post

**Returns**

- `array`

## Filter: mv_create_amazon_rate_limit

```php
apply_filters( 'mv_create_amazon_rate_limit', $amazon_rate_limit ) : int $amazon_rate_limit
```

Applied in `lib/products/class-products.php`

Filters the JSON-LD schema to go in a script tag in `wp_head`

**Parameters**

- `$amazon_rate_limit` Rate limit time in seconds. Defaults to 3 hours (10800 seconds)

**Returns**

- `int`

## Filter: mv_create_amazon_rate_limit

```php
apply_filters( 'mv_create_amazon_rate_limit', $amazon_rate_limit ) : int $amazon_rate_limit
```

Applied in `lib/products/class-products.php`

Filters the JSON-LD schema to go in a script tag in `wp_head`

**Parameters**

- `$amazon_rate_limit` Rate limit time in seconds. Defaults to 3 hours (10800 seconds)

**Returns**

- `int`

## Filter: mv_create_amazon_rate_limit

```php
apply_filters( 'mv_create_amazon_rate_limit', $amazon_rate_limit ) : int $amazon_rate_limit
```

Applied in `lib/products/class-products.php`

Filters the Amazon rate limit frequency

**Parameters**

- `$amazon_rate_limit` Rate limit time in seconds. Defaults to 3 hours (10800 seconds)

**Returns**

- `int`

## Filter: mv_create_ratings_submit_threshold

```php
apply_filters( 'mv_create_ratings_submit_threshold', $limit_threshold ): int $limit_threshold
```

Applied in `lib/reviews/class-reviews-api.php`

Filters the ratings threshold limit.

**Parameters**

- `$limit_threshold` Ratings threshold value. Defaults to 4

**Returns**

- `int`

## Filter: mv_create_enable_text_review_modal

```php
apply_filters( 'mv_create_enable_text_review_modal', $enable_text_reviews ) : boolean $enable_text_review
```

Applied in `lib/reviews/class-reviews-models.php`

Enables the review modal

**Parameters**

- `$enable_text_reviews` Allows users to filter the boolean that enables the modal. Defaults to true

**Returns**

- `int`

## Filter: mv_create_maximum_number_of_revisions

```php
apply_filters( 'mv_create_maximum_number_of_revisions', $max_reviews ) : int $max_reviews
```

Applied in `lib/revisions/class-revisions.php`

Modify the maximum number of Create card revisions for a given Create card. Defaults to `15`.

**Parameters**

- `$max_reviews` Maximum number of revisions

**Returns**

- `int`

## Filter: {$setting_slug}_settings_value

```php
apply_filters( "{$setting_slug}_settings_value", $value ) : mixed $value
```

Applied in `lib/settings/class-settings-api.php`

Allows users to modify value for a specific setting.

**Parameters**

- `$value` Value to modify

**Returns**

- `mixed`

## Filter: mv_create_settings

```php
apply_filters( 'mv_create_settings', $settings ) : array $settings
```

Applied in `lib/settings/class-settings.php`

Allows users to filter the settings array

**Parameters**

- `$settings` Entire Create Settings array

**Returns**

- `array`

## Filter: mv_create_settings

```php
apply_filters( 'mv_create_settings', $settings ) : array $settings
```

Applied in `lib/settings/class-settings.php`

Allows users to filter the settings array

**Parameters**

- `$settings` Entire Create Settings array

**Returns**

- `array`

## Filter: mv_custom_schema

```php
apply_filters( 'mv_custom_schema', $tables ) : array $tables
```

Applied in `lib/db-interface/class-mv-dbi.php`

Allows users to filter the schema array used for building tables.

Example of `$tables` array passed to `mv_custom_schema` filter.

```php
function custom_schema( $tables ) {
    $tables[] = [
			'version'    => self::DB_VERSION, // current DB version
			'table_name' => $this->table_name, // name of table from model
			'schema'     => $this->schema, // schema property that defines table from model
    ];
}
add_filter( 'mv_custom_schema', 'custom_schema' );

```

**Parameters**

- `$tables` Array of table schemas to modify

**Returns**

- `array`

## Filter: mv_custom_tables

```php
apply_filters( 'mv_custom_tables', $tables ) : array $tables
```

Applied in `lib/db-interface/class-mv-dbi.php`

Allows users to filter the schema array used for building tables.

Example of `$tables` array passed to `mv_custom_tables` filter

```php
function create_custom_tables( $custom_tables ) {

		$custom_tables[] = [
			'version'    => self::DB_VERSION,
			'table_name' => 'mv_notifications',
			'sql'        => "
				id bigint(20) NOT NULL AUTO_INCREMENT,
				type varchar(20) NOT NULL DEFAULT 'notice',
				message mediumtext NOT NULL default '',
				status tinytext,
				active boolean NOT NULL default 1,
				origin mediumtext,
				origin_id tinytext,
				link mediumtext,
				expires bigint(20) NOT NULL,
				created datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
				modified datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
				PRIMARY KEY  (id)",
		];

    return $custom_tables;

}

add_filter( 'mv_custom_tables', 'create_custom_tables' );
```

**Parameters**

- `$tables` Array of table schemas to modify

**Returns**

- `array`

## Filter: cre_create_is_showing_unsaved

Applied in `lib/creations/class-card-placements.php`

Whether this request shows changes to a post that may not be saved, such as a page builder drawing its editor. Create already knows WordPress previews, Elementor and Beaver Builder. Return `true` for another builder's editor or preview requests, so a card in them isn't counted as placed.

```php
apply_filters( 'cre_create_is_showing_unsaved', $unsaved ) : bool $unsaved
```

## Filter: mv_dbi_after_find

Applied in `lib/db-interface/class-mv-dbi.php`

Allows users to filter the schema array used for building tables.

Filters below are a WIP
```php
apply_filters( 'mv_dbi_before_create', $data, $table_name );
apply_filters( 'mv_dbi_after_create', $data, $table_name );
apply_filters( 'mv_create_allow_normalized_null', false );
apply_filters( 'mv_dbi_before_update', $data, $table_name );
apply_filters( 'mv_dbi_after_update', $data, $table_name );
apply_filters( 'mv_create_allow_normalized_null', false );
apply_filters( 'mv_dbi_after_find', $item, $table_name );
apply_filters( 'mv_dbi_before_delete', $data, $table_name );
apply_filters( 'mv_dbi_after_delete', $data, $table_name );
apply_filters( "mv_db_select_one_defaults_{$table_name}", $params )
apply_filters( "mv_db_update_defaults_{$table_name}", $params)
```
