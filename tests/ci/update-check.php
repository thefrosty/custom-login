<?php
/**
 * Check whether Custom Login is sent to the WordPress.org plugin update check and can be auto-updated.
 *
 * Runs a sample `api.wordpress.org/plugins/update-check/` request through the `http_request_args` filter, the
 * way `wp_update_plugins()` does, and asks `auto_update_plugin` whether an update may be installed, the way
 * `WP_Automatic_Updater::should_update()` does. This exercises wp-utilities' DisablePluginUpdateCheck and
 * DisablePluginAutoUpdates (both registered by custom-login.php for Composer installs) end to end.
 *
 * Usage: wp eval-file tests/ci/update-check.php <excluded|included|github>
 *   - excluded: Composer installs (no bundled vendor/), which are updated with Composer: not sent to the update
 *     check, never auto-updated, and the Plugins screen shows no auto-updates toggle.
 *   - included: the WordPress.org (PHP 7.4) build, which keeps WordPress.org updates.
 *   - github: the GitHub release zip (PHP 8.4), which updates from GitHub releases (custom-login.zip): not sent to
 *     the WordPress.org update check, auto-updates follow the site setting, and a GitHub update checker is set up.
 *
 * Kept PHP 7.4 compatible: the PHP 7.4 package workflow runs it with PHP 7.4.
 * phpcs:disable PSR1.Files.SideEffects
 */

if (!defined('WP_CLI') || !WP_CLI) {
    exit(1);
}

const CUSTOM_LOGIN_CI_EXPECT_EXCLUDED = 'excluded';
const CUSTOM_LOGIN_CI_EXPECT_INCLUDED = 'included';
const CUSTOM_LOGIN_CI_EXPECT_GITHUB = 'github';
const CUSTOM_LOGIN_CI_GITHUB_URL = 'https://github.com/thefrosty/custom-login/';
const CUSTOM_LOGIN_CI_RELEASE_ASSET = 'custom-login.zip';
const CUSTOM_LOGIN_CI_RELEASE_ASSET_PHP74 = 'custom-login-php74.zip';
const CUSTOM_LOGIN_CI_UPDATE_CHECK_URL = 'https://api.wordpress.org/plugins/update-check/1.1/';
const CUSTOM_LOGIN_CI_OTHER_PLUGIN = 'hello.php';
const CUSTOM_LOGIN_CI_AUTO_UPDATE_TOGGLE = '<a class="toggle-auto-update" href="#">Enable auto-updates</a>';
const CUSTOM_LOGIN_CI_AUTO_UPDATE_NOTE = 'Updates are managed with Composer.';

$expect = $args[0] ?? '';
$modes = [CUSTOM_LOGIN_CI_EXPECT_EXCLUDED, CUSTOM_LOGIN_CI_EXPECT_INCLUDED, CUSTOM_LOGIN_CI_EXPECT_GITHUB];
if (!in_array($expect, $modes, true)) {
    WP_CLI::error(sprintf('Usage: wp eval-file %s <%s>', basename(__FILE__), implode('|', $modes)));
}
// Composer installs and the GitHub release zip don't take the WordPress.org (PHP 7.4) build.
$expect_excluded = $expect !== CUSTOM_LOGIN_CI_EXPECT_INCLUDED;
// Only Composer installs turn auto-updates off.
$expect_auto_updates_off = $expect === CUSTOM_LOGIN_CI_EXPECT_EXCLUDED;

if (!function_exists('get_plugins')) {
    require_once ABSPATH . 'wp-admin/includes/plugin.php';
}

$basename = '';
foreach (array_keys(get_plugins()) as $plugin_file) {
    if (basename($plugin_file) === 'custom-login.php') {
        $basename = $plugin_file;
        break;
    }
}
if ($basename === '' || !is_plugin_active($basename)) {
    WP_CLI::error('Custom Login is not installed and active.');
}

// The body WordPress sends: every installed plugin's headers, keyed by basename (see wp_update_plugins()).
$plugins = [
    'plugins' => [
        $basename => ['Name' => 'Custom Login', 'Version' => '1.0.0'],
        CUSTOM_LOGIN_CI_OTHER_PLUGIN => ['Name' => 'Hello Dolly', 'Version' => '1.0.0'],
    ],
    'active' => [$basename],
];
$request = apply_filters(
    'http_request_args',
    ['body' => ['plugins' => wp_json_encode($plugins)]],
    CUSTOM_LOGIN_CI_UPDATE_CHECK_URL
);
$sent = json_decode($request['body']['plugins'] ?? '', true);
$sent_plugins = $sent['plugins'] ?? [];

if (!isset($sent_plugins[CUSTOM_LOGIN_CI_OTHER_PLUGIN])) {
    WP_CLI::error('Other plugins must still be sent to the update check.');
}

$included = isset($sent_plugins[$basename]);
if ($expect_excluded && $included) {
    WP_CLI::error(sprintf('%s is sent to the WordPress.org update check, but should be excluded.', $basename));
}
if (!$expect_excluded && !$included) {
    WP_CLI::error(sprintf('%s is missing from the WordPress.org update check, but should be included.', $basename));
}

WP_CLI::success(sprintf(
    '%s is %s the WordPress.org update check.',
    $basename,
    $expect_excluded ? 'excluded from' : 'included in'
));

// GitHub release updates: plugin-update-checker hooks `site_transient_update_plugins` with its checker object.
$github_checker = null;
$hook = $GLOBALS['wp_filter']['site_transient_update_plugins'] ?? null;
foreach ($hook instanceof WP_Hook ? $hook->callbacks : [] as $callbacks) {
    foreach ($callbacks as $callback) {
        $object = is_array($callback['function']) ? ($callback['function'][0] ?? null) : null;
        if (is_object($object) && property_exists($object, 'pluginFile') && $object->pluginFile === $basename) {
            $github_checker = $object;
        }
    }
}
if ($expect === CUSTOM_LOGIN_CI_EXPECT_GITHUB) {
    if ($github_checker === null) {
        WP_CLI::error(sprintf('%s has no GitHub update checker.', $basename));
    }
    $api = $github_checker->getVcsApi();
    $property = new ReflectionProperty($api, 'assetFilterRegex');
    $property->setAccessible(true);
    $pattern = $property->getValue($api);
    if ($github_checker->metadataUrl !== CUSTOM_LOGIN_CI_GITHUB_URL || !is_string($pattern)) {
        WP_CLI::error(sprintf('Unexpected GitHub update checker: %s (%s).', $github_checker->metadataUrl, $pattern));
    }
    $matches_zip = preg_match($pattern, CUSTOM_LOGIN_CI_RELEASE_ASSET) === 1;
    if (!$matches_zip || preg_match($pattern, CUSTOM_LOGIN_CI_RELEASE_ASSET_PHP74) === 1) {
        WP_CLI::error(sprintf('The asset pattern %s must match only %s.', $pattern, CUSTOM_LOGIN_CI_RELEASE_ASSET));
    }
    WP_CLI::success(sprintf('%s updates from %s (release asset %s).', $basename, CUSTOM_LOGIN_CI_GITHUB_URL, $pattern));
} elseif ($github_checker !== null) {
    WP_CLI::error(sprintf('%s has a GitHub update checker, but should not.', $basename));
}

// Auto-updates: an offer for Custom Login with auto-updates enabled (`true`), as the background updater asks.
$auto_update = apply_filters('auto_update_plugin', true, (object)['plugin' => $basename]);
$other_auto_update = apply_filters('auto_update_plugin', true, (object)['plugin' => CUSTOM_LOGIN_CI_OTHER_PLUGIN]);
if ($other_auto_update !== true) {
    WP_CLI::error('Other plugins must keep their auto-update setting.');
}
if ($expect_auto_updates_off && $auto_update !== false) {
    WP_CLI::error(sprintf('%s can be auto-updated, but auto-updates should be disabled.', $basename));
}
if (!$expect_auto_updates_off && $auto_update !== true) {
    WP_CLI::error(sprintf('%s auto-updates are disabled, but should follow the site setting.', $basename));
}

// The Plugins screen's auto-updates column.
$toggle = apply_filters('plugin_auto_update_setting_html', CUSTOM_LOGIN_CI_AUTO_UPDATE_TOGGLE, $basename, []);
if ($expect_auto_updates_off && $toggle === CUSTOM_LOGIN_CI_AUTO_UPDATE_TOGGLE) {
    WP_CLI::error(sprintf('%s still shows the auto-updates toggle.', $basename));
}
if ($expect_auto_updates_off && strpos($toggle, CUSTOM_LOGIN_CI_AUTO_UPDATE_NOTE) === false) {
    WP_CLI::error(sprintf('%s is missing the "%s" note.', $basename, CUSTOM_LOGIN_CI_AUTO_UPDATE_NOTE));
}
if (!$expect_auto_updates_off && $toggle !== CUSTOM_LOGIN_CI_AUTO_UPDATE_TOGGLE) {
    WP_CLI::error(sprintf('%s is missing the auto-updates toggle.', $basename));
}

WP_CLI::success(sprintf(
    '%s auto-updates are %s.',
    $basename,
    $expect_auto_updates_off ? 'disabled' : 'unchanged'
));
