<?php
/**
 * Plugin Name:       Prozen AI Proofreader
 * Plugin URI:        https://prozen.ru/prozen-ai-proofreader
 * Description:       Proofread posts directly in WordPress with any AI chat or an OpenAI-compatible API. You approve every fix — formatting and links stay intact.
 * Version:           1.0.2
 * Requires at least: 6.6
 * Requires PHP:      7.4
 * Author:            Igor Torkhov
 * Author URI:        https://prozen.ru
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       prozen-ai-proofreader
 * Domain Path:       /languages
 *
 * @package Prozen_AI_Proofreader
 */

defined( 'ABSPATH' ) || exit;

define( 'PROZEN_AIP_VERSION', '1.0.2' );
define( 'PROZEN_AIP_FILE', __FILE__ );

require_once plugin_dir_path( __FILE__ ) . 'includes/settings.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/prompt.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/proofread.php';

/**
 * On activation: create the settings option without autoload (it may hold an API key).
 */
function prozen_aip_activate() {
	add_option( 'prozen_aip_settings', array(), '', false );
}
register_activation_hook( PROZEN_AIP_FILE, 'prozen_aip_activate' );

/**
 * Load the editor sidebar script (post and page editor only).
 */
function prozen_aip_enqueue_editor_assets() {
	$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
	if ( ! $screen || 'post' !== $screen->base ) {
		return;
	}
	if ( ! current_user_can( 'edit_posts' ) ) {
		return;
	}

	$handle = 'prozen-aip-editor';

	// The file modification time is part of the script version, so browsers and caches
	// always fetch a new build after the file is replaced.
	$asset_path = plugin_dir_path( PROZEN_AIP_FILE ) . 'assets/editor.js';
	$build      = file_exists( $asset_path ) ? gmdate( 'Ymd-His', (int) filemtime( $asset_path ) ) : '';
	$script_ver = '' !== $build ? PROZEN_AIP_VERSION . '.' . $build : PROZEN_AIP_VERSION;

	wp_enqueue_script(
		$handle,
		plugins_url( 'assets/editor.js', PROZEN_AIP_FILE ),
		array(
			'wp-plugins',
			'wp-edit-post',
			'wp-editor',
			'wp-element',
			'wp-components',
			'wp-data',
			'wp-blocks',
			'wp-block-editor',
			'wp-rich-text',
			'wp-primitives',
			'wp-notices',
			'wp-i18n',
			'wp-api-fetch',
		),
		$script_ver,
		true
	);

	// The local languages directory serves as a fallback until community translations are loaded from translate.wordpress.org.
	wp_set_script_translations( $handle, 'prozen-ai-proofreader', plugin_dir_path( PROZEN_AIP_FILE ) . 'languages' );

	$settings = prozen_aip_get_settings();
	$config   = array(
		'version'     => PROZEN_AIP_VERSION,
		'build'       => $build,
		'extra'       => (string) $settings['extra_blocks'],
		'manualPrompt'   => prozen_aip_build_prompt( 'manual' ),
		'protectedWords' => prozen_aip_get_protected_words(),
		'apiReady'    => prozen_aip_api_ready() && current_user_can( prozen_aip_capability() ),
		'chunkChars'  => (int) $settings['chunk_chars'],
		'settingsUrl' => current_user_can( 'manage_options' ) ? admin_url( 'options-general.php?page=prozen-ai-proofreader' ) : '',
	);
	wp_add_inline_script(
		$handle,
		'window.prozenAipConfig = ' . wp_json_encode( $config ) . ';',
		'before'
	);
}
add_action( 'enqueue_block_editor_assets', 'prozen_aip_enqueue_editor_assets' );
