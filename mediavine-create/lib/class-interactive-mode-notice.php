<?php
/**
 * The "Interactive Mode is included in your plan, but it's off" notice.
 *
 * @package Mediavine\Create
 */

namespace Mediavine\Create;

use Mediavine\Settings;

/**
 * Offers Interactive Mode to a paying site that has it off, mostly because a
 * version before 3.0 switched it off on Free without asking.
 *
 * It only offers. "Turn it on" and "No thanks" both save the setting the normal
 * way, and any such save is the site's choice: it ends the notice for everyone.
 *
 * GateKeeper::restore_unchosen_interactive_mode() turns it back on by itself for
 * sites that provably never chose. It goes first; this covers the rest.
 */
class Interactive_Mode_Notice {

	const SLUG = 'mv_create_enable_interactive_mode';

	/** Site option: someone saved the toggle in the plugin since 3.4.0. */
	const OPTION_CHOSEN = 'cre_create_interactive_mode_chosen';

	/** Site option: Create Studio's last clear answer, 'on' (no opt-out saved there) or 'off'. */
	const OPTION_STUDIO_STATE = 'cre_create_interactive_mode_studio_state';

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_notices', [ __CLASS__, 'notice' ] );
	}

	/**
	 * Remember that the site made its choice.
	 *
	 * @return void
	 */
	public static function record_choice() {
		update_option( self::OPTION_CHOSEN, '1', false );
		delete_option( self::OPTION_STUDIO_STATE );
	}

	/**
	 * Whether the site made its choice.
	 *
	 * @return bool
	 */
	public static function has_chosen() {
		return (bool) get_option( self::OPTION_CHOSEN );
	}

	/**
	 * Whether this site has Interactive Mode off on a plan that includes it,
	 * without having chosen that in the plugin. Says nothing about Studio.
	 *
	 * Not Basic, where it starts off by design, nor Free+, where it's always on.
	 * A feature promo isn't a plan, so this asks the plan and not can_access().
	 *
	 * @return bool
	 */
	private static function is_off_on_a_plan_with_it() {
		if ( self::has_chosen() || ! Create_Studio_Client::is_site_connected() || ! Settings::get_setting( GateKeeper::SETTING_SUBSCRIPTION_SYNCED_AT ) ) {
			return false;
		}

		$tier = GateKeeper::get_effective_tier();
		if ( in_array( $tier, [ GateKeeper::TIER_FREE_PLUS, GateKeeper::TIER_BASIC ], true ) || ! GateKeeper::tier_allows( $tier, GateKeeper::FEATURE_INTERACTIVE_MODE ) ) {
			return false;
		}

		$setting = Settings::get_settings( self::SLUG );

		return ! empty( $setting->id ) && empty( $setting->value );
	}

	/**
	 * Ask Create Studio whether someone opted out there. Part of the plan sync,
	 * so no admin page waits for it, and only for sites that could see the notice.
	 *
	 * @param string   $site_url The site's address in Create Studio.
	 * @param int|null $timeout  Optional request timeout in seconds.
	 * @return void
	 */
	public static function refresh_studio_state( $site_url, $timeout = null ) {
		if ( ! self::is_off_on_a_plan_with_it() ) {
			delete_option( self::OPTION_STUDIO_STATE );
			return;
		}

		$on = Create_Studio_Client::is_interactive_mode_on( $site_url, $timeout );
		if ( null !== $on ) {
			self::set_studio_state( $on );
		}
	}

	/**
	 * Store what Create Studio has saved.
	 *
	 * @param bool $on Whether it's on there.
	 * @return void
	 */
	public static function set_studio_state( $on ) {
		update_option( self::OPTION_STUDIO_STATE, $on ? 'on' : 'off', false );
	}

	/**
	 * Whether to offer Interactive Mode to the current user. Any doubt means no.
	 *
	 * @return bool
	 */
	public static function should_show() {
		return current_user_can( 'manage_options' )
			&& 'on' === get_option( self::OPTION_STUDIO_STATE )
			&& ! get_option( GateKeeper::OPTION_UNCHOSEN_INTERACTIVE_MODE_OFF )
			&& self::is_off_on_a_plan_with_it()
			&& ! Plan_Choice::is_choice_required();
	}

	/**
	 * Everything both notices print, or null when there is nothing to show.
	 *
	 * @return array|null
	 */
	public static function data() {
		if ( ! self::should_show() ) {
			return null;
		}

		return [
			'id'          => (int) Settings::get_settings( self::SLUG )->id,
			'slug'        => self::SLUG,
			'title'       => __( "Interactive Mode is included in your plan, but it's off.", 'mediavine-create' ),
			'text'        => __( 'Readers get a full-screen, step-by-step view of your recipes and How-Tos, with timers and checklists.', 'mediavine-create' ),
			'handsFree'   => Settings::get_setting( 'mv_create_enable_hands_free_mode' )
				? __( "Hands-free Mode is on too. We don't recommend using both.", 'mediavine-create' )
				: '',
			'turnOn'      => __( 'Turn it on', 'mediavine-create' ),
			'noThanks'    => __( 'No thanks', 'mediavine-create' ),
			'saving'      => __( 'Saving…', 'mediavine-create' ),
			'turnedOn'    => __( 'Interactive Mode is on.', 'mediavine-create' ),
			'declined'    => __( "Okay, it stays off. We won't ask again.", 'mediavine-create' ),
			'error'       => __( "That didn't save. Please try again.", 'mediavine-create' ),
			'settingText' => __( 'See the setting', 'mediavine-create' ),
			'settingUrl'  => esc_url_raw( admin_url( 'edit.php?post_type=mv_create&page=settings&setting=' . self::SLUG ) ),
		];
	}

	/**
	 * The notice on wp-admin screens. Create's own screens show the React twin
	 * (admin UI, `components/InteractiveModeNotice`). Waits for "What's new".
	 *
	 * @return void
	 */
	public static function notice() {
		if ( Admin_Notice_Helper::is_create_page() || Whats_New::is_notice_pending_for_user() ) {
			return;
		}

		$data = self::data();
		if ( ! $data ) {
			return;
		}

		wp_enqueue_script(
			'cre-interactive-mode-notice',
			Plugin_Context::assets_url() . 'admin/ui/static/interactive-mode-notice.js',
			[],
			Plugin::VERSION,
			true
		);
		wp_localize_script(
			'cre-interactive-mode-notice',
			'creInteractiveModeNotice',
			$data + [
				'url'   => esc_url_raw( rest_url( 'mv-settings/v1/settings/' . $data['id'] ) ),
				'nonce' => wp_create_nonce( 'wp_rest' ),
			]
		);

		Admin_Notice_Helper::print_branded_notice_styles();
		?>
		<div class="notice cre-brand-notice" id="cre-interactive-mode-notice" role="region" aria-labelledby="cre-interactive-mode-title">
			<span class="cre-brand-mark">
				<?php echo Admin_Notice_Helper::create_mark_svg( 36 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG, attributes escaped in create_mark_svg(). ?>
			</span>
			<div class="cre-brand-text">
				<p class="cre-brand-from"><?php esc_html_e( 'From Create', 'mediavine-create' ); ?></p>
				<p class="cre-brand-message" id="cre-interactive-mode-title" tabindex="-1"><strong><?php echo esc_html( $data['title'] ); ?></strong></p>
				<p data-cre-details><?php echo esc_html( $data['text'] ); ?></p>
				<?php if ( $data['handsFree'] ) : ?>
					<p data-cre-details><?php echo esc_html( $data['handsFree'] ); ?></p>
				<?php endif; ?>
				<p><a href="<?php echo esc_url( $data['settingUrl'] ); ?>"><?php echo esc_html( $data['settingText'] ); ?></a></p>
				<p class="cre-brand-error" role="alert" data-cre-error></p>
			</div>
			<div class="cre-brand-actions">
				<button type="button" class="cre-brand-button" data-cre-save="on"><?php echo esc_html( $data['turnOn'] ); ?></button>
				<button type="button" class="cre-brand-dismiss" data-cre-save="off"><?php echo esc_html( $data['noThanks'] ); ?></button>
			</div>
		</div>
		<?php
	}
}
