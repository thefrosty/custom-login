<?php
/**
 * Plugin Name: Custom Login
 * Plugin URI: https://frosty.media/plugins/custom-login
 * Description: A simple way to customize your WordPress <code>wp-login.php</code> screen! A <a href="https://frosty.media/">Frosty Media</a> plugin.
 * Version: 6.2.1
 * Author: Austin Passy
 * Author URI: https://austin.passy.co
 * Requires at least: 6.7
 * Tested up to: 7.2.0
 * Requires PHP: 8.4
 * Text Domain: custom-login
 * GitHub Plugin URI: https://github.com/thefrosty/custom-login
 * Primary Branch: develop
 * Release Asset: true
 *
 * @copyright 2012 - 2026
 * @author Austin Passy
 * @link https://austin.passy.co/
 * @license https://www.gnu.org/licenses/old-licenses/gpl-2.0.html
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.
 */

use Dwnload\WpSettingsApi\WpSettingsApi;
use TheFrosty\CustomLogin\Api\Cron;
use TheFrosty\CustomLogin\CustomLogin;
use TheFrosty\CustomLogin\ServiceProvider;
use TheFrosty\CustomLogin\Settings\Api\Factory;
use TheFrosty\CustomLogin\Settings\ImportExport;
use TheFrosty\CustomLogin\Settings\Settings;
use TheFrosty\CustomLogin\WpAdmin\Dashboard;
use TheFrosty\CustomLogin\WpAdmin\Extensions;
use TheFrosty\CustomLogin\WpAdmin\SettingsUpgrades;
use TheFrosty\CustomLogin\WpAdmin\Tracking;
use TheFrosty\CustomLogin\WpLogin\Login;
use TheFrosty\WpUtilities\Plugin\PluginFactory;
use TheFrosty\WpUtilities\Utils\Composer;
use TheFrosty\WpUtilities\WpAdmin\DisablePluginAutoUpdates;
use TheFrosty\WpUtilities\WpAdmin\DisablePluginUpdateCheck;
use TheFrosty\WpUtilities\WpAdmin\GitHubUpdateChecker;

/**
 * Maybe trigger an error notice "message" on the `admin_notices` action hook.
 */
add_action('admin_notices', static function (): void {
    $message = apply_filters('custom_login_shutdown_error_message', '');
    if (!is_admin() || empty($message)) {
        return;
    }
    load_plugin_textdomain('custom-login', false, dirname(plugin_basename(__FILE__)) . '/languages/');
    echo wp_kses_post(sprintf('<div class="error">%s</div>', wpautop($message)));
});

if (version_compare(PHP_VERSION, '8.4', '<')) {
    return add_filter('custom_login_shutdown_error_message', static function (): string {
        return sprintf(
            esc_html__(
                'Notice: Custom Login version %1$s requires PHP version >= 8.4, you are running %2$s, all features are currently disabled.',
                'custom-login'
            ),
            get_plugin_data(__FILE__, false, false)['Version'],
            PHP_VERSION
        );
    });
}

// Our functions.php file is autoloaded via composer, so maybe don't include a second autoload if installed globally.
$isLoaded = defined('TheFrosty\CustomLogin\CUSTOM_LOGIN_FUNCTIONS');
if (!is_readable(__DIR__ . '/vendor/autoload.php') && !$isLoaded) {
    return add_filter('custom_login_shutdown_error_message', static function (): string {
        return esc_html__(
            'Error: Custom Login can\'t find the autoload file (if installed from GitHub, please run `composer install`), all features are currently disabled.',
            'custom-login'
        );
    });
}

if (file_exists(__DIR__ . '/vendor/autoload.php') && !$isLoaded) {
    require_once __DIR__ . '/vendor/autoload.php';
}
$plugin = PluginFactory::create('custom-login', __FILE__);
$plugin->addServiceProvider(new ServiceProvider());
$container = $plugin->getContainer();
$isComposerInstall = Composer::isComposerInstall($plugin);
$updatesFromGitHub = CustomLogin::updatesFromGitHub($plugin->getDirectory());
$plugin
    ->add(new Cron())
    // Composer installs are updated with Composer, and the GitHub release zip (PHP 8.4) from GitHub releases: don't
    // offer either one the WordPress.org (PHP 7.4) build.
    ->addIfCondition(DisablePluginUpdateCheck::class, $isComposerInstall || $updatesFromGitHub)
    ->addIfCondition(DisablePluginAutoUpdates::class, $isComposerInstall)
    ->addOnHook(CustomLogin::class, 'plugins_loaded', 5)
    ->addOnHook(Dashboard::class, 'load-index.php', 5, true, [Dashboard::getArgs()])
    ->addOnHook(Extensions::class, 'init', 10, true, [$container])
    ->addOnHook(ImportExport::class, 'init', 10, true, [$container])
    ->addOnHook(Login::class, 'init', 2, null, [$container])
    ->addOnHook(Settings::class, 'init', 10, true, [$container])
    ->addOnHook(SettingsUpgrades::class, 'init', 10, null, [$container])
    ->addOnHook(Tracking::class, 'admin_init', 10, true, [$container]);

if ($updatesFromGitHub) {
    $plugin->add(new GitHubUpdateChecker(
        CustomLogin::GITHUB_REPOSITORY,
        null,
        CustomLogin::GITHUB_RELEASE_ASSET_PATTERN
    ));
}

if ($isComposerInstall) {
    // Shown on the Plugins screen in place of the auto-updates toggle.
    add_filter(DisablePluginAutoUpdates::TAG_SETTING_TEXT, static function (): string {
        return __('Updates are managed with Composer.', 'custom-login');
    });
}

add_action('plugins_loaded', static function () use ($plugin): void {
    do_action('custom_login_loaded_before_initialize', $plugin);
    $plugin->initialize();
});

// Defer the WpSettingsApi until after 'init' for translation's issues triggered in WP >= 6.7.0.
add_action('init', static function () use ($plugin): void {
    $plugin->addOnHook(WpSettingsApi::class, 'init', 5, true, [Factory::getPluginSettings($plugin)]);
    do_action('custom_login_loaded_after_initialize', $plugin);
}, 2);

register_activation_hook(__FILE__, static function (): void {
    // This file must parse on older PHP so it can show the version notice: keep the parentheses.
    // phpcs:ignore TheFrostyCodingStandard.PHP.ParenthesesAroundNew.Unnecessary
    (new CustomLogin())->activate();
});
