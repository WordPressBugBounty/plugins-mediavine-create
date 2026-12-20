<?php defined( 'ABSPATH' ) || exit; ?>
<?php
if ( ! $args['print'] ) {
	$print_url   = get_rest_url( null, '/mv-create/v1/creations/' . $args['creation']['id'] . '/print' );
	$print_nonce = \Mediavine\Create\Creations::print_nonce( $args['creation']['id'] );
	$button_url  = $print_url;
	if ( $print_nonce ) {
		$button_url = add_query_arg( '_wpnonce', $print_nonce, $button_url );
	}
	?>
	<form
		class="mv-create-print-form"
		method="get"
		target="_blank"
		action="<?php echo esc_url( $print_url ); ?>"
		><?php if ( $print_nonce ) { ?><input type="hidden" name="_wpnonce" value="<?php echo esc_attr( $print_nonce ); ?>"><?php } ?><button
			class="mv-create-button mv-create-print-button"
			data-mv-print="<?php echo esc_url( $button_url ); ?>"
		><?php esc_html_e( 'Print', 'mediavine-create' ); ?></button></form>
<?php
}
