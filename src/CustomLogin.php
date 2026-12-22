<?php

declare(strict_types=1);

namespace TheFrosty\CustomLogin;

use Dwnload\WpSettingsApi\Api\Options;
use TheFrosty\CustomLogin\Api\Activator;
use TheFrosty\CustomLogin\Settings\Api\Factory;
use TheFrosty\CustomLogin\Settings\OptionKey;
use TheFrosty\CustomLogin\Settings\OptionValue;
use TheFrosty\CustomLogin\WpAdmin\Extensions;
use TheFrosty\WpUtilities\Plugin\AbstractHookProvider;
use TheFrosty\WpUtilities\Utils\Composer;
use function add_query_arg;
use function admin_url;
use function apply_filters;
use function is_dir;
use function printf;
use function sprintf;
use function trailingslashit;
use function untrailingslashit;
use function update_option;

/**
 * Class CustomLogin
 * @package TheFrosty\CustomLogin
 */
class CustomLogin extends AbstractHookProvider
{

    use Activator;

    public const string API_URL = 'https://frosty.media/';

    /**
     * @deprecated 6.0.1 Use \TheFrosty\WpUtilities\Utils\Composer::BUNDLED_AUTOLOADER.
     */
    public const string BUNDLED_AUTOLOADER = Composer::BUNDLED_AUTOLOADER;
    public const string OPTION = 'custom_login';
    public const string VERSION = '6.2.0';

    /**
     * Where this build gets updates. The source code and the GitHub release zip (`custom-login.zip`, PHP 8.4) update
     * from GitHub releases; the PHP 7.4 build (WordPress.org, `custom-login-php74.zip`) rewrites this to
     * UPDATE_SOURCE_WORDPRESS_ORG (see .github/workflows/build-php74.yml).
     */
    public const string UPDATE_SOURCE = self::UPDATE_SOURCE_GITHUB;
    public const string UPDATE_SOURCE_GITHUB = 'github';
    public const string UPDATE_SOURCE_WORDPRESS_ORG = 'wordpress.org';
    public const string GITHUB_REPOSITORY = 'thefrosty/custom-login';

    // The PHP 8.4 zip; releases also carry custom-login-php74.zip.
    public const string GITHUB_RELEASE_ASSET_PATTERN = '/^custom-login\.zip$/';
    private const string GIT_DIRECTORY = '.git';

    /**
     * Get the API URL.
     * @param string $uri
     * @return string
     */
    public static function getApiUrl(string $uri = ''): string
    {
        return sprintf('%1$s/%2$s', untrailingslashit(getenv('CUSTOM_LOGIN_API_URL') ?: self::API_URL), $uri);
    }

    /**
     * Whether Custom Login was installed with Composer (`composer require thefrosty/custom-login`) rather than from
     * a WordPress.org or GitHub release zip. Release zips bundle their dependencies (`vendor/autoload.php`); the
     * Composer package excludes `/vendor` (see `.gitattributes`), so the site's own autoloader loads them instead.
     * @deprecated 6.0.1 Use \TheFrosty\WpUtilities\Utils\Composer::isComposerInstall().
     * @param string $directory The plugin's directory.
     * @return bool
     */
    public static function isComposerInstall(string $directory): bool
    {
        return Composer::isComposerInstall($directory);
    }

    /**
     * Whether this install updates from GitHub releases: the GitHub release zip (PHP 8.4), unpacked as is. Not the
     * WordPress.org (PHP 7.4) build, which keeps WordPress.org updates; not Composer installs, which update with
     * Composer; and not a git clone, which updates with git.
     * @param string $directory The plugin's directory.
     * @return bool
     */
    public static function updatesFromGitHub(string $directory): bool
    {
        return self::UPDATE_SOURCE === self::UPDATE_SOURCE_GITHUB &&
            !Composer::isComposerInstall($directory) &&
            !is_dir(trailingslashit($directory) . self::GIT_DIRECTORY);
    }

    /**
     * Get the default settings array.
     * @return array<string, array<int, array<string, mixed>>>
     */
    public static function getSettings(): array
    {
        return include __DIR__ . '/../config/settings.php';
    }

    /**
     * Runs on plugin installation.
     * @since 3.1
     * @updated 4.0.0
     */
    public function activate(): void
    {
        $section_id = Factory::getSection(Factory::SECTION_GENERAL);
        $options = Options::getOptions($section_id);
        $options[OptionKey::ACTIVE] = OptionValue::ON;
        update_option($section_id, $options);
    }

    /**
     * Add class hooks.
     */
    public function addHooks(): void
    {
        $this->addFilter('plugin_action_links', [$this, 'pluginActionLinks'], 10, 2);
        $this->addFilter('plugin_row_meta', [$this, 'pluginRowMeta'], 10, 2);
        $this->addAction('init', [$this, 'i18n']);
        $this->addAction('login_head', [$this, 'metaGenerator'], 1);
        do_action(Factory::PREFIX . 'actions');
    }

    /**
     * Plugins row action links.
     * @param string[] $actions An array of plugin action links. By default, this can include
     *                              'activate', 'deactivate', and 'delete'. With Multisite active
     *                              this can also include 'network_active' and 'network_only' items.
     * @param string $plugin_file Path to the plugin file relative to the plugins directory.
     * @return array
     */
    protected function pluginActionLinks(array $actions, string $plugin_file): array
    {
        if ($this->getPlugin()->getBasename() === $plugin_file) {
            array_unshift(
                $actions,
                sprintf(
                    '<a href="%s">%s</a>',
                    esc_url(sprintf(admin_url('options-general.php?page=%s'), $this->getPlugin()->getSlug())),
                    esc_html__('Settings', 'custom-login')
                )
            );

            if (!empty(Extensions::getExtensions())) {
                $actions[] = sprintf(
                    '<a href="%s">%s</a>',
                    add_query_arg('plugin_status', 'all', admin_url('plugins.php')),
                    esc_html__('Show Extensions', 'custom-login')
                );
            }
        }

        return $actions;
    }

    /**
     * Plugin row meta links.
     * @param string[] $plugin_meta An array of the plugin's metadata, including
     *                              the version, author, author URI, and plugin URI.
     * @param string $plugin_file Path to the plugin file relative to the plugins directory.
     * @return array
     */
    protected function pluginRowMeta(array $plugin_meta, string $plugin_file): array
    {
        if ($this->getPlugin()->getBasename() !== $plugin_file) {
            return $plugin_meta;
        }

        $links = [
            sprintf(
                '<a href="%s">%s</a>',
                esc_url(
                    sprintf(
                        admin_url('options-general.php?page=%s/extensions'),
                        $this->getPlugin()->getSlug()
                    )
                ),
                esc_html__('Extension Installer', 'custom-login')
            ),
            sprintf(
                '<a href="%s">%s</a>',
                esc_url('https://frosty.media/plugin/tag/custom-login-extension/'),
                esc_html__('Extensions', 'custom-login')
            ),
        ];

        return array_merge($plugin_meta, $links);
    }

    /**
     * Load plugin translations.
     */
    protected function i18n(): void
    {
        load_plugin_textdomain('custom-login', false, __DIR__ . '/../languages/');
    }

    /**
     * Adds the meta generator into the `<head>`.
     * @since 3.0.0
     * @updated 4.0.0 Add filter to remove generator.
     */
    protected function metaGenerator(): void
    {
        if (apply_filters(sprintf('%1$s_disable_meta_generator', self::OPTION), false) === true) {
            return;
        }
        printf('<meta name="generator" content="Custom Login %1$s">%2$s', self::VERSION, PHP_EOL);
    }
}
