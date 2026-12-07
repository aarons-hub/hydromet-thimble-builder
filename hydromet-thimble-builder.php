<?php

/**
 * Plugin Name:       Hydromet Thimble Builder
 * Description:       Flanged thimble builder with 3D model, DXF drawing and quote requests. Add it with the "Thimble builder" block or the [hydromet_thimble_builder] shortcode.
 * Version:           1.0.1
 * Requires at least: 6.9
 * Requires PHP:      8.1
 * Author:            Hydromet
 * Text Domain:       hydromet-thimble-builder
 *
 * @package Hydromet_Thimble_Builder
 */
defined('ABSPATH') || exit;

define('HTB_VERSION', '1.0.0');
define('HTB_FILE', __FILE__);
define('HTB_DIR', plugin_dir_path(__FILE__));
define('HTB_URL', plugin_dir_url(__FILE__));

require_once HTB_DIR . 'includes/class-htb-core.php';
require_once HTB_DIR . 'includes/class-htb-drawing.php';
require_once HTB_DIR . 'includes/class-htb-quotes.php';
require_once HTB_DIR . 'includes/class-htb-rest.php';

/**
 * Where quote requests go. Change with:
 * add_filter( 'hydromet_thimble_sales_email', fn() => 'someone@hydromet.net.au' );
 */
function htb_sales_email()
{
	return apply_filters('hydromet_thimble_sales_email', 'sales@hydromet.net.au');
}

add_action('init', 'htb_init');

function htb_init()
{
	add_shortcode('hydromet_thimble_builder', 'htb_render');
	register_block_type(
		HTB_DIR . 'blocks/thimble-builder',
		array('render_callback' => 'htb_render_block')
	);
	HTB_Quotes::register_post_type();
}

add_action('rest_api_init', array('HTB_Rest', 'register_routes'));
HTB_Quotes::hooks();

function htb_render_block($attributes, $content = '', $block = null)
{
	$html = htb_render();
	return '' === $html ? '' : '<div ' . get_block_wrapper_attributes() . '>' . $html . '</div>';
}

/**
 * Builder markup. Loads its CSS, fonts and JS only on pages where it is rendered.
 * The builder uses fixed element IDs, so only the first instance on a page is output.
 */
function htb_render()
{
	static $done = false;
	if ($done) {
		return '';
	}
	$done = true;

	$css_ver = HTB_VERSION . '.' . filemtime(HTB_DIR . 'assets/styles.css');
	$js_ver = HTB_VERSION . '.' . filemtime(HTB_DIR . 'assets/app.js');

	wp_enqueue_style('htb-inter', 'https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&display=swap', array(), null);  // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion
	wp_enqueue_style('htb-builder', HTB_URL . 'assets/styles.css', array('htb-inter'), $css_ver);

	// app.js is an ES module (it imports three.js dynamically). In the footer, so it also works when rendered after wp_head.
	wp_register_script_module('hydromet-thimble-builder', HTB_URL . 'assets/app.js', array(), $js_ver, array('in_footer' => true));
	wp_enqueue_script_module('hydromet-thimble-builder');

	ob_start();
	include HTB_DIR . 'includes/markup.php';
	return ob_get_clean();
}

/**
 * Forminator quote form: pass the design to a Hidden field.
 *
 * In the Forminator form, add a Hidden field with Default value "Custom value" and the value "thimble-design".
 * The builder's script replaces that value in the browser with the design code, summary and a link to the design.
 * Forminator normally recalculates Hidden field values on the server and ignores what the browser sent, so for
 * this one field we use the submitted text instead (plain text only, length limited).
 */
const HTB_FORMINATOR_MARKER = 'thimble-design';

add_filter('forminator_field_hidden_field_value', 'htb_forminator_design_value', 10, 3);

function htb_forminator_design_value($value, $saved_value, $field)
{
	if ('custom_value' !== $saved_value || HTB_FORMINATOR_MARKER !== trim((string) $value)) {
		return $value;
	}
	$id = is_array($field) ? (string) ($field['element_id'] ?? '') : '';
	// Forminator has already checked its nonce when it reads submitted values. When rendering the form there is no
	// submitted value, so the marker stays in the markup for the script to find.
	// phpcs:ignore WordPress.Security.NonceVerification.Missing
	if ('' === $id || !isset($_POST[$id]) || is_array($_POST[$id])) {
		return $value;
	}
	$posted = sanitize_text_field(wp_unslash($_POST[$id]));  // phpcs:ignore WordPress.Security.NonceVerification.Missing
	if ('' === $posted || HTB_FORMINATOR_MARKER === $posted) {
		return 'Not sent (the thimble builder did not load)';
	}
	return mb_substr($posted, 0, 600);
}
