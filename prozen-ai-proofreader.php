<?php
/**
 * Plugin Name:       Prozen AI Proofreader
 * Plugin URI:        https://prozen.ru/prozen-ai-proofreader
 * Description:       Proofread posts directly in WordPress with any AI chat or an OpenAI-compatible API. You approve every fix — formatting and links stay intact.
 * Version:           1.1.0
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

define( 'PROZEN_AIP_VERSION', '1.1.0' );
define( 'PROZEN_AIP_FILE', __FILE__ );

require_once plugin_dir_path( __FILE__ ) . 'includes/settings.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/prompt.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/proofread.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/ai-client.php';

/**
 * On activation: create the settings option without autoload (it may hold an API key).
 */
function prozen_aip_activate() {
	add_option( 'prozen_aip_settings', array(), '', false );
}
register_activation_hook( PROZEN_AIP_FILE, 'prozen_aip_activate' );

/**
 * Migration hook: runs once on plugin update to migrate old settings to new backend system.
 * Can be removed after most users have upgraded.
 */
function prozen_aip_migrate_settings() {
	$installed_version = get_option( 'prozen_aip_installed_version', '0' );
	if ( version_compare( $installed_version, '1.1.0', '>=' ) ) {
		return; // Already migrated.
	}

	$settings = get_option( 'prozen_aip_settings', array() );
	if ( empty( $settings ) ) {
		update_option( 'prozen_aip_installed_version', PROZEN_AIP_VERSION );
		return;
	}

	// If user had OpenAI-compatible API configured, migrate to 'openai_compat' backend.
	$has_openai = ! empty( $settings['base_url'] ) && ! empty( $settings['model'] );
	if ( $has_openai && empty( $settings['ai_backend'] ) ) {
		$settings['ai_backend'] = 'openai_compat';
		update_option( 'prozen_aip_settings', $settings );
	}

	update_option( 'prozen_aip_installed_version', PROZEN_AIP_VERSION );
}
add_action( 'admin_init', 'prozen_aip_migrate_settings' );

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
		'version'         => PROZEN_AIP_VERSION,
		'build'           => $build,
		'extra'           => (string) $settings['extra_blocks'],
		'manualPrompt'    => prozen_aip_build_prompt( 'manual' ),
		'protectedWords'  => prozen_aip_get_protected_words(),
		'apiReady'        => prozen_aip_api_ready() && current_user_can( prozen_aip_capability() ),
		'chunkChars'      => (int) $settings['chunk_chars'],
		'settingsUrl'     => current_user_can( 'manage_options' ) ? admin_url( 'options-general.php?page=prozen-ai-proofreader' ) : '',
		'aiBackend'       => $settings['ai_backend'] ?? 'disabled',
		'wpAiClientModel' => $settings['wp_ai_client_model'] ?? 'default',
	);
	wp_add_inline_script(
		$handle,
		'window.prozenAipConfig = ' . wp_json_encode( $config ) . ';',
		'before'
	);
}
add_action( 'enqueue_block_editor_assets', 'prozen_aip_enqueue_editor_assets' );
