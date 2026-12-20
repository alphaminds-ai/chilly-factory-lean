<?php
/**
 * Plugin Name: Example Hello
 * Description: Scaffolded plugin (SPEC-46). Tighten before use.
 * Version: 0.1.0
 * Text Domain: example-hello
 *
 * @package example_hello
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Register the settings page. Capability gates viewing and saving.
 */
function example_hello_add_page(): void {
	add_options_page(
		esc_html__( 'Example Hello', 'example-hello' ),
		esc_html__( 'Example Hello', 'example-hello' ),
		'manage_options',
		'example-hello',
		'example_hello_render_page'
	);
}
add_action( 'admin_menu', 'example_hello_add_page' );

/**
 * Handle the form. Capability and nonce verified before any write.
 */
function example_hello_handle_save(): void {
	if ( ! isset( $_POST['example_hello_nonce'] ) ) {
		return;
	}
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Unauthorized.', 'example-hello' ) );
	}
	$nonce = sanitize_text_field( wp_unslash( $_POST['example_hello_nonce'] ) );
	if ( ! wp_verify_nonce( $nonce, 'example_hello_save' ) ) {
		wp_die( esc_html__( 'Invalid nonce.', 'example-hello' ) );
	}
	$label = isset( $_POST['example_hello_label'] )
		? sanitize_text_field( wp_unslash( $_POST['example_hello_label'] ) )
		: '';
	update_option( 'example_hello_label', $label );
}
add_action( 'admin_init', 'example_hello_handle_save' );

/**
 * Render the screen. Capability checked before any output; escaped.
 */
function example_hello_render_page(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Unauthorized.', 'example-hello' ) );
	}
	$label = (string) get_option( 'example_hello_label', '' );
	?>
	<div class="wrap">
		<h1><?php echo esc_html__( 'Example Hello', 'example-hello' ); ?></h1>
		<form method="post" action="">
			<?php wp_nonce_field( 'example_hello_save', 'example_hello_nonce' ); ?>
			<input type="text" name="example_hello_label"
				value="<?php echo esc_attr( $label ); ?>" />
			<p><?php echo esc_html( $label ); ?></p>
			<?php submit_button( esc_html__( 'Save', 'example-hello' ) ); ?>
		</form>
	</div>
	<?php
}

/**
 * Hello marker shortcode and footer marker for staging smoke.
 */
function example_hello_marker(): string {
	return '<p data-example-hello="1">' .
		esc_html__( 'Hello from example-hello', 'example-hello' ) . '</p>';
}
add_shortcode( 'example_hello', 'example_hello_marker' );

/**
 * Print the hello marker in the footer (escaped, no user input).
 */
function example_hello_footer(): void {
	echo wp_kses_post( example_hello_marker() );
}
add_action( 'wp_footer', 'example_hello_footer' );
