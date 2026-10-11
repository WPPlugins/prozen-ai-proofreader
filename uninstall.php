<?php
/**
 * Uninstall cleanup for Prozen AI Proofreader.
 *
 * @package Prozen_AI_Proofreader
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'prozen_aip_settings' );
