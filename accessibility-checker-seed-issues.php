<?php
/**
 * Plugin Name:       Accessibility Checker — Seed Issues
 * Plugin URI:        https://equalizedigital.com
 * Description:       WP-CLI command to seed synthetic accessibility issues for local/staging testing. Requires Accessibility Checker (free) and WP-CLI.
 * Version:           1.0.0
 * Author:            Equalize Digital
 * Author URI:        https://equalizedigital.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       accessibility-checker-seed-issues
 * Requires at least: 6.4
 * Requires PHP:      8.0
 * Requires Plugins:  accessibility-checker
 *
 * @package AccessibilityCheckerSeedIssues
 */

declare( strict_types=1 );

namespace EqualizeDigital\AccessibilityCheckerSeedIssues;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'EDAC_SEED_VERSION', '1.0.0' );
define( 'EDAC_SEED_PLUGIN_FILE', __FILE__ );
define( 'EDAC_SEED_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );

// ─── Dependency guard: must only run in CLI or via WP-Admin (for activation notices) ───

register_activation_hook( __FILE__, __NAMESPACE__ . '\activate' );

/**
 * Activation hook — verify hard dependencies are met before allowing activation.
 *
 * @throws \RuntimeException If a hard dependency is missing.
 * @return void
 */
function activate(): void {
	$errors = check_hard_dependencies();

	if ( ! empty( $errors ) ) {
		// Deactivate immediately and surface a readable error.
		deactivate_plugins( plugin_basename( EDAC_SEED_PLUGIN_FILE ) );
		wp_die(
			'<strong>' . esc_html__( 'Accessibility Checker — Seed Issues could not be activated:', 'accessibility-checker-seed-issues' ) . '</strong><br><br>'
			. implode( '<br>', array_map( 'esc_html', $errors ) )
			. '<br><br><a href="' . esc_url( admin_url( 'plugins.php' ) ) . '">'
			. esc_html__( '← Back to plugins', 'accessibility-checker-seed-issues' ) . '</a>',
			esc_html__( 'Plugin activation failed', 'accessibility-checker-seed-issues' ),
			array( 'back_link' => false )
		);
	}
}

/**
 * Check all hard dependencies that must be present for this plugin to function.
 *
 * @return string[] List of human-readable error messages; empty if all deps are satisfied.
 */
function check_hard_dependencies(): array {
	$errors = [];

	// 1. PHP version.
	if ( version_compare( PHP_VERSION, '8.0', '<' ) ) {
		$errors[] = sprintf(
			/* translators: %s: current PHP version */
			__( 'PHP 8.0 or higher is required. You are running PHP %s.', 'accessibility-checker-seed-issues' ),
			PHP_VERSION
		);
	}

	// 2. Accessibility Checker (free) must be active.
	if ( ! defined( 'EDAC_VERSION' ) ) {
		$errors[] = __( 'Accessibility Checker (free) must be installed and active.', 'accessibility-checker-seed-issues' );
	}

	// 3. The free plugin must be recent enough to have the CLI bootstrap filter.
	if ( defined( 'EDAC_VERSION' ) && version_compare( EDAC_VERSION, '1.14.0', '<' ) ) {
		$errors[] = sprintf(
			/* translators: %s: minimum required version */
			__( 'Accessibility Checker version 1.14.0 or higher is required (the edac_filter_command_classes filter was introduced then). Current version: %s.', 'accessibility-checker-seed-issues' ),
			EDAC_VERSION
		);
	}

	// 4. CLICommandInterface must be available (confirms CLI bootstrap ran).
	if ( ! interface_exists( \EqualizeDigital\AccessibilityChecker\WPCLI\Command\CLICommandInterface::class ) ) {
		$errors[] = __( 'The Accessibility Checker WP-CLI bootstrap has not run. Ensure WP-CLI is active and the free plugin loaded correctly.', 'accessibility-checker-seed-issues' );
	}

	return $errors;
}

/**
 * Boot the plugin — register the WP-CLI command via the free plugin's filter.
 *
 * Runs on plugins_loaded so all plugins are available for dependency checks.
 *
 * @return void
 */
function boot(): void {
	// Only relevant inside WP-CLI.
	if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
		maybe_show_admin_dependency_notice();
		return;
	}

	$errors = check_hard_dependencies();
	if ( ! empty( $errors ) ) {
		foreach ( $errors as $error ) {
			\WP_CLI::warning( '[accessibility-checker-seed-issues] ' . $error );
		}
		// Don't register the command — it would fail at runtime.
		return;
	}

	// Warn loudly if running on production.
	check_environment_warning();

	require_once EDAC_SEED_PLUGIN_DIR . 'includes/class-seed-issues-command.php';

	add_filter(
		'edac_filter_command_classes',
		static function ( array $commands ): array {
			$commands[] = SeedIssues\Command::class;
			return $commands;
		}
	);
}
add_action( 'plugins_loaded', __NAMESPACE__ . '\boot', 20 );

/**
 * Emit a WP-CLI warning if the current environment looks like production.
 *
 * @return void
 */
function check_environment_warning(): void {
	$env = wp_get_environment_type(); // 'local', 'development', 'staging', 'production'.
	if ( 'production' === $env ) {
		\WP_CLI::warning(
			__( '[accessibility-checker-seed-issues] You appear to be running on a PRODUCTION environment. Seeding fake issues on production is strongly discouraged. Set WP_ENVIRONMENT_TYPE to "local", "development", or "staging" to suppress this warning.', 'accessibility-checker-seed-issues' )
		);
	}
}

/**
 * Show a WP-Admin notice if the free plugin is missing (for non-CLI contexts).
 *
 * @return void
 */
function maybe_show_admin_dependency_notice(): void {
	if ( ! is_admin() ) {
		return;
	}

	$errors = check_hard_dependencies();
	if ( empty( $errors ) ) {
		return;
	}

	add_action(
		'admin_notices',
		static function () use ( $errors ) {
			echo '<div class="notice notice-error"><p><strong>'
				. esc_html__( 'Accessibility Checker — Seed Issues:', 'accessibility-checker-seed-issues' )
				. '</strong> '
				. esc_html__( 'Required dependencies are missing — the WP-CLI command will not be available until the following are resolved:', 'accessibility-checker-seed-issues' )
				. '</p><ul>';
			foreach ( $errors as $error ) {
				echo '<li>' . esc_html( $error ) . '</li>';
			}
			echo '</ul></div>';
		}
	);
}
