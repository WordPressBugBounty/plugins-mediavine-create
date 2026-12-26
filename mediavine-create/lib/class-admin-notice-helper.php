<?php
namespace Mediavine\Create;

/**
 * Shared helpers for admin notice dismissal and Create admin page detection.
 */
class Admin_Notice_Helper {

	/**
	 * Whether the current (or given) admin request URI is a Create plugin page.
	 *
	 * Uses the same URL param list as Admin_Init, without the post-editor
	 * special-case that loads Create scripts on arbitrary post types.
	 *
	 * @param string|null $request_uri Optional URI; defaults to $_SERVER['REQUEST_URI'].
	 * @return bool
	 */
	public static function is_create_page( $request_uri = null ) {
		if ( null === $request_uri ) {
			$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		}

		if ( ! is_string( $request_uri ) || '' === $request_uri ) {
			return false;
		}

		/**
		 * Filters the Create admin URL strings checked against.
		 *
		 * @param array $mv_create_url_params List of URL strings to check.
		 */
		$needles = apply_filters( 'mv_create_url_params', Admin_Init::$mv_create_url_params );

		foreach ( $needles as $needle ) {
			if ( false !== strpos( $request_uri, $needle ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Build a nonce-protected dismiss URL for the given action.
	 *
	 * @param string $action Dismiss action slug (also used as the nonce action).
	 * @param string $value  Value for the GET param (default '1').
	 * @return string
	 */
	public static function get_dismiss_url( $action, $value = '1' ) {
		return wp_nonce_url(
			add_query_arg( $action, $value ),
			$action
		);
	}

	/**
	 * If the current request is a valid dismiss for $action, return the value; else null.
	 *
	 * @param string $action Dismiss action slug / nonce action.
	 * @return string|null
	 */
	public static function get_verified_dismiss_value( $action ) {
		if ( ! isset( $_GET[ $action ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified below.
			return null;
		}

		if ( ! isset( $_GET['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), $action ) ) {
			return null;
		}

		return sanitize_text_field( wp_unslash( $_GET[ $action ] ) );
	}

	/**
	 * Redirect back after dismiss, stripping dismiss query args and the nonce.
	 *
	 * @param string[] $query_args Args to remove (in addition to _wpnonce).
	 * @return void
	 */
	public static function redirect_after_dismiss( array $query_args ) {
		$redirect_url = remove_query_arg( array_merge( $query_args, [ '_wpnonce' ] ) );
		wp_safe_redirect( $redirect_url );
		exit;
	}

	/**
	 * The Create logo mark (eight colored petals) as inline SVG, for notices.
	 * Petal paths match admin/ui's CreateMark.
	 *
	 * @param int $size Width and height in pixels.
	 * @return string SVG markup.
	 */
	public static function create_mark_svg( $size = 26 ) {
		$petals = [
			[ '#00bd7e', 'm 0,0 -2.824,2.097 -2.804,-2.121 c -0.747,-0.567 -18.275,-14.035 -18.195,-31.413 0.072,-17.379 17.729,-30.686 18.48,-31.245 l 2.824,-2.097 2.805,2.124 c 0.746,0.564 18.275,14.039 18.192,31.406 C 18.406,-13.865 0.751,-0.557 0,0', 'matrix(1.3333333,0,0,-1.3333333,137.06827,2.79601)' ],
			[ '#5870ac', 'm 0,0 -2.824,2.097 -2.804,-2.121 c -0.747,-0.567 -18.275,-14.035 -18.195,-31.413 0.072,-17.379 17.729,-30.686 18.48,-31.245 l 2.824,-2.097 2.805,2.124 c 0.746,0.564 18.275,14.039 18.192,31.406 C 18.406,-13.865 0.751,-0.557 0,0', 'matrix(0.94276705,0.94285098,0.94285098,-0.94276705,228.44603,43.59868)' ],
			[ '#243c4a', 'M 0,0 C -0.566,0.747 -14.039,18.276 -31.408,18.192 -48.79,18.122 -62.098,0.466 -62.656,-0.286 l -2.097,-2.824 2.123,-2.804 c 0.565,-0.746 14.034,-18.275 31.411,-18.194 17.38,0.072 30.688,17.729 31.245,18.481 l 2.098,2.822 z', 'matrix(1.3333333,0,0,-1.3333333,264.17827,129.55986)' ],
			[ '#827a9f', 'M 0,0 C -12.342,12.241 -34.236,9.167 -35.162,9.03 L -38.641,8.516 -39.124,5.03 c -0.128,-0.926 -2.998,-22.844 9.346,-35.075 12.34,-12.239 34.235,-9.164 35.161,-9.027 l 3.48,0.514 0.482,3.484 C 9.473,-34.146 12.34,-12.223 0,0', 'matrix(1.3333333,0,0,-1.3333333,216.23493,176.3508)' ],
			[ '#5f3553', 'm 0,0 -2.824,2.095 -2.804,-2.124 c -0.747,-0.564 -18.275,-14.032 -18.195,-31.411 0.072,-17.379 17.729,-30.686 18.48,-31.244 l 2.824,-2.097 2.805,2.124 c 0.746,0.566 18.275,14.038 18.192,31.406 C 18.406,-13.867 0.751,-0.559 0,0', 'matrix(1.3333333,0,0,-1.3333333,137.06827,180.634)' ],
			[ '#dc4f3f', 'm 0,0 -0.514,3.48 -3.484,0.482 c -0.928,0.129 -22.85,2.995 -35.073,-9.345 -12.241,-12.343 -9.167,-34.237 -9.03,-35.161 l 0.514,-3.48 3.485,-0.482 c 0.927,-0.129 22.845,-2.999 35.077,9.344 C 3.212,-22.821 0.137,-0.927 0,0', 'matrix(1.3333333,0,0,-1.3333333,102.69467,169.34893)' ],
			[ '#f8b0aa', 'M 0,0 C -0.566,0.747 -14.039,18.276 -31.408,18.192 -48.79,18.122 -62.098,0.466 -62.656,-0.286 l -2.097,-2.824 2.123,-2.804 c 0.565,-0.746 14.034,-18.275 31.411,-18.194 17.38,0.072 30.687,17.729 31.245,18.481 l 2.097,2.822 z', 'matrix(1.3333333,0,0,-1.3333333,86.33733,129.55986)' ],
			[ '#ffd267', 'm 0,0 c -12.342,12.241 -34.236,9.168 -35.162,9.031 l -3.479,-0.514 -0.483,-3.484 c -0.128,-0.928 -2.998,-22.845 9.346,-35.078 12.34,-12.236 34.235,-9.162 35.161,-9.026 l 3.48,0.514 0.481,3.486 C 9.473,-34.143 12.34,-12.222 0,0', 'matrix(1.3333333,0,0,-1.3333333,90.4824,50.6004)' ],
		];
		$paths  = '';
		foreach ( $petals as $petal ) {
			$paths .= sprintf( '<path fill="%s" d="%s" transform="%s"/>', esc_attr( $petal[0] ), esc_attr( $petal[1] ), esc_attr( $petal[2] ) );
		}
		return sprintf(
			'<svg width="%1$d" height="%1$d" viewBox="0 0 267.01025 267.00867" aria-hidden="true" focusable="false">%2$s</svg>',
			(int) $size,
			$paths
		);
	}

	/**
	 * Print the Create-branded notice styles once per page: a "sticker" like
	 * the Plans page (white card, leaf border with a hard offset shadow, color
	 * mark, rounded display type, pill button). Markup:
	 * div.notice.cre-brand-notice > .cre-brand-mark + .cre-brand-text + .cre-brand-actions.
	 *
	 * @return void
	 */
	public static function print_branded_notice_styles() {
		static $printed = false;
		if ( $printed ) {
			return;
		}
		$printed = true;
		?>
		<style>
			.notice.cre-brand-notice{--cre-c:#00bd7e;--cre-ink:#243c4a;--cre-display:ui-rounded,"SF Pro Rounded","Segoe UI Rounded","Nunito","Varela Round",system-ui,sans-serif;display:flex;align-items:center;flex-wrap:wrap;gap:12px 16px;margin:14px 8px 20px 0;padding:14px 18px;background:#fff;border:3px solid var(--cre-c);border-radius:18px;box-shadow:6px 6px 0 var(--cre-c);color:var(--cre-ink)}
			.cre-brand-notice .cre-brand-mark{flex:none;display:flex}
			.cre-brand-notice .cre-brand-text{flex:1;min-width:220px}
			.cre-brand-notice .cre-brand-text p{margin:0;padding:0}
			.cre-brand-notice .cre-brand-from{font-family:var(--cre-display);font-weight:800;font-size:12px;letter-spacing:.04em;text-transform:uppercase;color:#5c717e}
			.cre-brand-notice .cre-brand-message{font-family:var(--cre-display);font-size:16px;line-height:1.35;font-weight:600;color:var(--cre-ink)}
			.cre-brand-notice .cre-brand-message strong{font-weight:800}
			.cre-brand-notice .cre-brand-actions{display:flex;align-items:center;gap:14px;flex-wrap:wrap}
			.cre-brand-notice .cre-brand-button{display:inline-block;padding:7px 14px;border:2px solid var(--cre-ink);border-radius:999px;background:var(--cre-c);box-shadow:3px 3px 0 var(--cre-ink);color:#0d2a1f;font-family:var(--cre-display);font-size:14px;font-weight:800;text-decoration:none;transition:transform .15s,box-shadow .15s}
			.cre-brand-notice .cre-brand-button:hover,.cre-brand-notice .cre-brand-button:focus{color:#0d2a1f;transform:translate(-1px,-2px);box-shadow:4px 5px 0 var(--cre-ink)}
			.cre-brand-notice .cre-brand-button:focus{outline:2px solid var(--cre-ink);outline-offset:3px}
			.cre-brand-notice .cre-brand-dismiss{color:#5c717e}
			.cre-brand-notice .cre-brand-dismiss:hover,.cre-brand-notice .cre-brand-dismiss:focus{color:var(--cre-ink)}
			.cre-brand-notice button.cre-brand-button,.cre-brand-notice button.cre-brand-dismiss{cursor:pointer}
			.cre-brand-notice button.cre-brand-dismiss{padding:4px;border:0;background:none;font:inherit;text-decoration:underline}
			.cre-brand-notice .cre-brand-error{color:#b32d2e;font-weight:600}
			@media (prefers-reduced-motion:reduce){.cre-brand-notice .cre-brand-button{transition:none}}
		</style>
		<?php
	}
}
