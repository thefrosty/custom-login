<?php
/**
 * Take a license through a failed activation, an activation, a check, a deactivation and a clear.
 *
 * Usage: wp eval-file tests/ci/license-manager.php (needs tests/ci/license-manager-addon.php in mu-plugins)
 *
 * Kept PHP 7.4 compatible: the PHP 7.4 package workflow runs it with PHP 7.4.
 * phpcs:disable PSR1.Files.SideEffects
 */

use Dwnload\EddSoftwareLicenseManager\Edd\License;
use Dwnload\EddSoftwareLicenseManager\Edd\LicenseManager;

if (!defined('WP_CLI') || !WP_CLI) {
    exit(1);
}

$plugin_id = 'custom-login';
$license = str_repeat('a1', 16);
$expires = gmdate('Y-m-d H:i:s', time() + YEAR_IN_SECONDS);
$manager = $GLOBALS[CUSTOM_LOGIN_CI_LICENSE_MANAGER] ?? null;
if (!$manager instanceof LicenseManager) {
    WP_CLI::error('The license manager was not registered.');
}

// The license methods are protected: call them from the class' scope.
$call = static function (string $method, array $response, ...$arguments) use ($manager) {
    $GLOBALS[CUSTOM_LOGIN_CI_STORE_RESPONSE] = $response;

    return Closure::bind(static function () use ($manager, $method, $arguments) {
        return $manager->$method(...$arguments);
    }, null, LicenseManager::class)();
};
$assert = static function (string $label, $expected, $actual): void {
    if ($expected !== $actual) {
        WP_CLI::error(
            sprintf('%s: expected %s, got %s', $label, var_export($expected, true), var_export($actual, true))
        );
    }
    WP_CLI::log("ok: $label");
};

$failed = ['success' => false, 'license' => 'invalid', 'error' => 'item_name_mismatch', 'expires' => $expires];
$assert('a failed activation fails', false, $call('activateLicense', $failed, $license, $plugin_id, 123));
$assert('a failed activation is not saved', '', License::getLicenseKey($plugin_id));

$valid = [
    'success' => true,
    'license' => 'valid',
    'expires' => $expires,
    'license_limit' => 0,
    'site_count' => 1,
];
$call('activateLicense', $valid, $license, $plugin_id, 123);
$assert('an activation saves the key', $license, License::getLicenseKey($plugin_id));
$assert('an activated license is valid', true, License::isActiveValid($plugin_id));
$assert('an activated license is not expired', false, License::isExpired($plugin_id));

$message = $call('checkLicense', $valid, $license, $plugin_id, true);
$assert('a check reports an active license', true, strpos($message, 'License key is active.') !== false);

$call('deactivateLicense', ['success' => true, 'license' => 'deactivated'], $license, $plugin_id, 123);
$assert('a deactivation is saved', 'deactivated', License::getLicenseStatus($plugin_id));

$call('clearLicense', [], $plugin_id);
$assert('clearing deletes the key', '', License::getLicenseKey($plugin_id));

WP_CLI::success('The license manager works on PHP ' . PHP_VERSION . '.');
