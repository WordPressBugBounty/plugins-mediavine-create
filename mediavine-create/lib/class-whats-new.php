<?php
/**
 * The "What's new" admin notice shown after a feature release.
 *
 * @package Mediavine\Create
 */

namespace Mediavine\Create;

use Mediavine\Settings;

/**
 * Flags a release announcement when a site updates into it, then shows each
 * user a WP admin notice on non-Create screens with a short highlight of the
 * release (the branded sticker). "See what's new" opens the release notes (admin UI,
 * `components/ReleaseNotes`); the notice stays until it's dismissed or the notes are seen.
 *
 * To announce a later release: bump RELEASE and RELEASE_VERSION, and update
 * the highlight in notice().
 */
class Whats_New {

	/**
	 * Announcement key. Stored as the site flag and the per-user dismissed
	 * value, so a new release's notice shows again even to users who
	 * dismissed the last.
	 */
	const RELEASE = '3.2';

	/** Updating from below this version flags the announcement. */
	const RELEASE_VERSION = '3.2.0';

	/** Site option: the release whose announcement is live. */
	const OPTION = 'cre_create_whats_new';

	/** User meta: the last release whose admin notice this user dismissed. */
	const USER_META_NOTICE_DISMISSED = 'cre_create_whats_new_notice_dismissed';

	/** Nonce action / query arg for the notice's dismiss link. */
	const DISMISS_ACTION = 'cre_create_whats_new_dismiss';

	/** The new editor's setting; the highlight mentions it only where it exists. */
	const SETTING_NEW_EDITOR = 'mv_create_new_editor';

	/** Query arg the admin UI reads to open the release notes. */
	const OPEN_PARAM = 'cre_release_notes';

	/**
	 * Instance.
	 *
	 * @var self|null
	 */
	private static $instance = null;

	/**
	 * Get the singleton instance.
	 *
	 * @return self
	 */
	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
			self::$instance->init();
		}
		return self::$instance;
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function init() {
		add_action( Plugin::PLUGIN_DOMAIN . '_plugin_updated', [ $this, 'maybe_flag' ] );
		add_action( 'admin_init', [ $this, 'maybe_dismiss' ] );
		add_action( 'admin_notices', [ $this, 'notice' ] );
	}

	/**
	 * Whether updating from $last_version to $current_version should announce
	 * this release. Fresh installs report their own version as the last one,
	 * so they're never flagged.
	 *
	 * @param string $last_version    Previously installed version.
	 * @param string $current_version Version being installed.
	 * @return bool
	 */
	public static function should_flag( $last_version, $current_version ) {
		return version_compare( (string) $last_version, self::RELEASE_VERSION, '<' )
			&& version_compare( (string) $current_version, self::RELEASE_VERSION, '>=' );
	}

	/**
	 * Flag the announcement on an update into this release.
	 *
	 * @param string $last_version Previously installed version.
	 * @return void
	 */
	public function maybe_flag( $last_version ) {
		if ( self::should_flag( $last_version, Plugin::VERSION ) ) {
			update_option( self::OPTION, self::RELEASE );
		}
	}

	/**
	 * Whether this release's announcement is live on this site.
	 *
	 * @return bool
	 */
	public static function is_live() {
		return self::RELEASE === get_option( self::OPTION );
	}

	/**
	 * Whether the admin notice should still show for the current user: it's
	 * live, they can use Create, they haven't dismissed it or seen this
	 * release's notes, and the plan-choice gate isn't in front of everything.
	 *
	 * @return bool
	 */
	public static function is_notice_pending_for_user() {
		if ( ! self::is_live() || ! \Mediavine\Permissions::is_user_authorized() ) {
			return false;
		}

		$user_id = get_current_user_id();
		if ( ! $user_id || self::RELEASE === get_user_meta( $user_id, self::USER_META_NOTICE_DISMISSED, true ) ) {
			return false;
		}

		$seen = (string) get_user_meta( $user_id, Dashboard_API::USER_META_RELEASE_NOTES_SEEN, true );
		if ( '' !== $seen && version_compare( $seen, self::RELEASE_VERSION, '>=' ) ) {
			return false;
		}

		return ! Plan_Choice::is_choice_required();
	}

	/**
	 * Record that the current user dismissed this release's notice. That also
	 * counts as having seen the release notes, so they don't open by
	 * themselves later.
	 *
	 * @return bool
	 */
	public static function dismiss_notice() {
		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			return false;
		}
		update_user_meta( $user_id, self::USER_META_NOTICE_DISMISSED, self::RELEASE );
		update_user_meta( $user_id, Dashboard_API::USER_META_RELEASE_NOTES_SEEN, Plugin::VERSION );
		return true;
	}

	/**
	 * Handle the notice's nonce-protected dismiss link.
	 *
	 * @return void
	 */
	public function maybe_dismiss() {
		if ( null === Admin_Notice_Helper::get_verified_dismiss_value( self::DISMISS_ACTION ) ) {
			return;
		}
		self::dismiss_notice();
		Admin_Notice_Helper::redirect_after_dismiss( [ self::DISMISS_ACTION ] );
	}

	/**
	 * Whether the current user can open the Create Dashboard (admin-only).
	 *
	 * @return bool
	 */
	public static function can_manage() {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Where "See what's new" goes: the Dashboard for admins, the cards list
	 * for everyone else, with the param that opens the release notes.
	 *
	 * @return string
	 */
	public static function release_notes_url() {
		return add_query_arg(
			array_filter(
				[
					'post_type'      => 'mv_create',
					'page'           => self::can_manage() ? 'create_dashboard' : null,
					self::OPEN_PARAM => 'open',
				]
			),
			admin_url( 'edit.php' )
		);
	}

	/**
	 * The admin notice on non-Create screens: a short highlight of the
	 * release, "See what's new" and "Dismiss". Stays until dismissed.
	 *
	 * @return void
	 */
	public function notice() {
		if ( ! self::is_notice_pending_for_user() || Admin_Notice_Helper::is_create_page() ) {
			return;
		}

		// The editor is Pro (or lent by a Create Studio promo): don't invite a site to try one it can't turn on.
		$has_editor = ! empty( Settings::get_settings( self::SETTING_NEW_EDITOR ) )
			&& GateKeeper::can_access( GateKeeper::FEATURE_NEW_EDITOR );
		Admin_Notice_Helper::print_branded_notice_styles();
		?>
		<div class="notice cre-brand-notice cre-whats-new-notice">
			<span class="cre-brand-mark">
				<?php echo Admin_Notice_Helper::create_mark_svg( 36 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG, attributes escaped in create_mark_svg(). ?>
			</span>
			<div class="cre-brand-text">
				<p class="cre-brand-from"><?php esc_html_e( 'From Create', 'mediavine-create' ); ?></p>
				<p class="cre-brand-message">
					<strong>
						<?php
						/* translators: %s: Create version, e.g. "3.2". */
						echo esc_html( sprintf( __( 'New in Create %s:', 'mediavine-create' ), self::RELEASE ) );
						?>
					</strong>
					<?php
					if ( $has_editor ) {
						esc_html_e( 'ratings from WordPress comments, and a new card editor to try.', 'mediavine-create' );
					} else {
						esc_html_e( 'ratings from WordPress comments.', 'mediavine-create' );
					}
					?>
				</p>
			</div>
			<div class="cre-brand-actions">
				<a href="<?php echo esc_url( self::release_notes_url() ); ?>" class="cre-brand-button">
					<?php esc_html_e( "See what's new", 'mediavine-create' ); ?>
				</a>
				<a href="<?php echo esc_url( Admin_Notice_Helper::get_dismiss_url( self::DISMISS_ACTION ) ); ?>" class="cre-brand-dismiss">
					<?php esc_html_e( 'Dismiss', 'mediavine-create' ); ?>
				</a>
			</div>
		</div>
		<?php
	}
}
