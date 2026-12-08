<?php
/**
 * Runs when WordPress deletes the plugin (not on deactivation).
 *
 * Loads the entry file directly so it works without `vendor/` and without WooCommerce.
 *
 * @package EinvoiceMatbao
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/src/Uninstall/UninstallEntry.php';

LTTech\EinvoiceMatbao\Uninstall\UninstallEntry::run( __DIR__ );
