<?php
/**
 * Entry point of uninstall.php.
 *
 * @package EinvoiceMatbao
 */

namespace LTTech\EinvoiceMatbao\Uninstall;

/**
 * Runs the uninstall, with monitoring when `vendor/` exists and without it otherwise.
 */
final class UninstallEntry {

	/**
	 * Uninstalls the plugin located in $plugin_dir.
	 *
	 * @param string $plugin_dir Plugin directory.
	 */
	public static function run( string $plugin_dir ): void {
		if ( ! class_exists( Uninstaller::class, false ) ) {
			require_once __DIR__ . '/Uninstaller.php';
		}

		$autoload = $plugin_dir . '/vendor/autoload.php';
		if ( ! is_readable( $autoload ) ) {
			Uninstaller::run();
			return;
		}

		// WordPress does not load the main plugin file on uninstall, so its constants are missing.
		$main_file = $plugin_dir . '/einvoice-matbao.php';
		if ( ! defined( 'EINVOICE_MATBAO_FILE' ) ) {
			define( 'EINVOICE_MATBAO_FILE', $main_file );
		}
		if ( ! defined( 'EINVOICE_MATBAO_VERSION' ) ) {
			define( 'EINVOICE_MATBAO_VERSION', self::version_from_header( $main_file ) );
		}

		require_once $autoload;
		\LTTech\EinvoiceMatbao\Monitoring\UninstallReporter::run( array( Uninstaller::class, 'run' ) );
	}

	/**
	 * Plugin version from the main file header.
	 *
	 * @param string $file Main plugin file.
	 */
	public static function version_from_header( string $file ): string {
		$data = get_file_data( $file, array( 'Version' => 'Version' ) );

		return $data['Version'];
	}
}
