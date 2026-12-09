<?php
defined( 'ABSPATH' ) || exit;
/**
 * Instructions are now cleaned during publishing to remove empty Slate editor artifacts
 * and have schema IDs properly injected. Minimal processing needed here.
 */
if ( ! empty( $args['creation']['instructions'] ) ) {
	$instructions = $args['creation']['instructions'];

	// Only minimal cleanup needed for legacy content compatibility
	$sanitized = str_replace( '<p><br></p>', '', $instructions );

	// Section/subsection headings get their tag by rank, below the "Instructions" title.
	$sanitized = \Mediavine\Create\Creations_Views::rank_headings( $sanitized, $args['creation'] );

	// Add data-step-index attributes to list items for checklist feature
	// This matches the schema IDs already present (id="mv_create_{id}_{index}")
	$step_index = 0;
	$sanitized = preg_replace_callback(
		'/<li([^>]*)>/i',
		function( $matches ) use ( &$step_index ) {
			$attrs = $matches[1];
			// Add data-step-index attribute
			$result = '<li data-step-index="' . $step_index . '"' . $attrs . '>';
			$step_index++;
			return $result;
		},
		$sanitized
	);
?>
	<?php
	// Interactive mode may be on too; the settings screen warns rather than forcing
	// either off. The client only mounts the toggle when hands-free is enabled.
	if ( empty( $args['print'] ) ) {
		?>
	<div class="mv-create-hands-free"></div>
	<?php
	}
	/* @since 1.9.0 mv-create-instructions-slot-v2 is targetted by the MV Web Wrapper. */
	?>
	<div class="mv-create-instructions mv-create-instructions-slot-v2">
		<h2 class="mv-create-instructions-title mv-create-title-secondary"><?php esc_html_e( 'Instructions', 'mediavine-create' ); ?></h2>
		<?php
		// Linked supplies ([cre_supply]) resolve against this card's supplies while its instructions render.
		\Mediavine\Create\Creations_Views_Step_Display::begin( $args['creation'] );
		try {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- sanitized by render_author_html().
			echo \Mediavine\Create\Creations_Views::render_author_html(
				\Mediavine\Create\Shortcodes::unfurl_media_urls(
					'uses' === \Mediavine\Create\Creations_Views_Step_Display::get_option( 'step_supplies' )
						? \Mediavine\Create\Creations_Views_Step_Display::add_ingredient_lines( $sanitized )
						: $sanitized
				)
			);
		} finally {
			\Mediavine\Create\Creations_Views_Step_Display::end();
		}
		?>
	</div>
<?php
}
