<?php
/**
 * Must-use plugin that registers a license manager for Custom Login, the way a paid extension does, so the bundled
 * dwnload/edd-software-license-manager runs on the PHP version under test. The store is faked, nothing is requested.
 *
 * Used by `.github/workflows/php74.yml` with tests/ci/license-manager.php. Kept PHP 7.4 compatible.
 * phpcs:disable PSR1.Files.SideEffects
 */

use Dwnload\EddSoftwareLicenseManager\Edd\LicenseManager;

const CUSTOM_LOGIN_CI_STORE_URL = 'https://store.example.test/';
const CUSTOM_LOGIN_CI_STORE_RESPONSE = 'custom_login_ci_store_response';
const CUSTOM_LOGIN_CI_LICENSE_MANAGER = 'custom_login_ci_license_manager';

add_action('custom_login_loaded_before_initialize', static function ($plugin): void {
    $GLOBALS[CUSTOM_LOGIN_CI_LICENSE_MANAGER] = new LicenseManager($plugin, [
        'api_url' => CUSTOM_LOGIN_CI_STORE_URL,
        'item_id' => 123,
        'item_name' => 'CI Extension',
        'license' => '',
        'version' => '1.0.0',
    ]);
    $plugin->add($GLOBALS[CUSTOM_LOGIN_CI_LICENSE_MANAGER]);
});

add_filter('pre_http_request', static function ($response, $args, $url) {
    if (strpos($url, CUSTOM_LOGIN_CI_STORE_URL) !== 0) {
        return $response;
    }

    return [
        'headers' => [],
        'body' => wp_json_encode($GLOBALS[CUSTOM_LOGIN_CI_STORE_RESPONSE] ?? []),
        'response' => ['code' => 200, 'message' => 'OK'],
        'cookies' => [],
        'filename' => null,
    ];
}, 10, 3);
