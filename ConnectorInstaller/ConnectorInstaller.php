<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\FeinwerkDashboardSharing\ConnectorInstaller;

use Piwik\Application\Kernel\GlobalSettingsProvider;
use Piwik\Cache;
use Piwik\Config;
use Piwik\Container\StaticContainer;
use Piwik\Db;
use Piwik\Exception\FailedCopyException;
use Piwik\Filesystem;
use Piwik\Piwik;
use Piwik\Plugin\Dependency;
use Piwik\Plugin\Manager as PluginManager;
use Piwik\Plugin\MetadataLoader;
use Piwik\Plugins\CorePluginsAdmin\PluginInstaller;
use Piwik\SettingsPiwik;
use Piwik\Translation\Translator;

/**
 * Feinwerk kit: a small installer for the Feinwerk Marketplace Connector in every Feinwerk plugin.
 *
 * One Administration entry for super users while the connector is not active; one click installs it through Matomo's own
 * Marketplace installer (the path of the Install button of Matomo's Marketplace) and activates it, after Matomo's
 * password check. Only Matomo APIs and the plugin name: never the connector's classes (it is absent or switched off when
 * this shows). Not a promotion: `promotions = 0` does not hide it; `connector_installer = 0` in the plugin's section or
 * in [FeinwerkMarketplaceConnector] does.
 */
final class ConnectorInstaller
{
    /** how long a click waits for another installation, in seconds (tests shorten it) */
    public static int $waitSeconds = 20;
    /** the config file claimTurn() looks at, Matomo's own by default (tests name another one) */
    public static ?string $configFile = null;

    public const CONNECTOR = 'FeinwerkMarketplaceConnector';
    public const PLUGIN = 'FeinwerkDashboardSharing';
    public const SWITCH = 'connector_installer';
    public const NONCE = 'FeinwerkDashboardSharing.connectorInstaller';
    /** the connector needs PHP 8.1 (its plugin.json) */
    public const PHP_FLOOR = '8.1.0';
    /** where the super user lands after the click: the connector's Discover tab (Connect, "Show Feinwerk plugins") */
    public const CONNECTOR_URL = 'index.php?module=FeinwerkMarketplaceConnector&action=index';
    /** this plugin's installer page, also the target of the connector tip where the page is offered */
    public const PAGE_URL = 'index.php?module=FeinwerkDashboardSharing&action=connectorInstaller';
    /** where the page sends a super user when it has nothing to offer (switched off) */
    public const ADMIN_HOME_URL = 'index.php?module=CoreAdminHome&action=home';
    /** activation where plugin administration is switched off (an identifier admins type, not a translation) */
    public const CONSOLE_COMMAND = './console plugin:activate FeinwerkMarketplaceConnector';
    /** one entry across all Feinwerk plugins: the first that builds the menu claims it */
    public const CLAIM = 'fwconnector.installer.claimed';
    /** environment() once per request (the menu hook runs on every admin page) */
    public const ENV_CACHE = 'fwconnector.installer.env.FeinwerkDashboardSharing';

    /** one installation at a time, whichever Feinwerk plugin's page started it; lockName() adds a hash of the Matomo */
    private const LOCK = 'fwconnector.installer.';

    /** claimTurn(): this click goes on */
    public const FREE = 'free';
    /** claimTurn(): another installation still runs, nothing may be done now */
    public const BUSY = 'busy';
    /** claimTurn(): another installation has activated the connector while this click waited */
    public const DONE = 'done';

    public const HIDDEN = 'hidden';
    public const INSTALL = 'install';
    public const ACTIVATE = 'activate';
    public const CONSOLE = 'console';
    public const MANUAL = 'manual';
    public const PHP = 'php';
    public const WORDPRESS = 'wordpress';

    /**
     * What the page offers. Pure.
     *
     * - hidden: no super user, switched off, or the connector is active;
     * - wordpress: Matomo for WordPress (the connector installs there as a WordPress plugin, never inside Matomo);
     * - php: PHP below the connector's floor;
     * - activate: its files are there (also a link or a git checkout) and fit this Matomo and PHP, plugin
     *   administration allowed (files that do not fit count as missing: the install below updates them, as Matomo's
     *   own plugin list offers no Activate for them either);
     * - console: such files are there, plugin administration switched off (activate on the command line);
     * - install: Matomo would offer its own one-click install (plugin administration, Marketplace, internet features,
     *   automatic updates possible: the same rule as the Install button of Matomo's Marketplace);
     * - manual: everything else, with instructions instead of a button; also for a linked folder or a git checkout whose
     *   files do not fit, because an installation would empty it.
     *
     * @param array{superUser: bool, enabled: bool, active: bool, present: bool, wordpress: bool, phpOk: bool,
     *              pluginsAdmin: bool, marketplace: bool, internet: bool, autoUpdate: bool, checkout?: bool} $env
     */
    public static function decide(array $env): string
    {
        if (!$env['superUser'] || !$env['enabled'] || $env['active']) {
            return self::HIDDEN;
        }
        if ($env['wordpress']) {
            return self::WORDPRESS;
        }
        if (!$env['phpOk']) {
            return self::PHP;
        }
        if (self::usableFiles($env)) {
            return $env['pluginsAdmin'] ? self::ACTIVATE : self::CONSOLE;
        }

        return $env['pluginsAdmin'] && $env['marketplace'] && $env['internet'] && $env['autoUpdate'] && !($env['checkout'] ?? false)
            ? self::INSTALL
            : self::MANUAL;
    }

    /**
     * Where both actions send the super user instead of showing the page: the connector's own pages once it is active,
     * Matomo's admin home when the installer is switched off; null when the page has something to offer. Pure.
     *
     * @param array<string, bool> $env
     */
    public static function redirectFor(array $env): ?string
    {
        if (self::decide($env) !== self::HIDDEN) {
            return null;
        }

        return $env['active'] ? self::CONNECTOR_URL : self::ADMIN_HOME_URL;
    }

    /**
     * Whether the connector's files are there and fit this Matomo and PHP (its plugin.json requirements); only then
     * can it simply be activated. Pure.
     *
     * @param array<string, bool> $env
     */
    public static function usableFiles(array $env): bool
    {
        return $env['present'] && ($env['compatible'] ?? true);
    }

    /**
     * Whether a folder holds the connector: its plugin.json and its main file. Without the main file Matomo would activate an
     * empty plugin in its place.
     */
    public static function filesPresent(string $folder): bool
    {
        return is_file($folder . '/plugin.json') && is_file($folder . '/' . self::CONNECTOR . '.php');
    }

    /** A linked folder or a git checkout: Matomo's installer would empty it, for a link its target, so nothing is installed there. */
    public static function isCheckout(string $folder): bool
    {
        return is_link($folder) || file_exists($folder . '/.git');
    }

    /**
     * Matomo's installer with a client of its Marketplace that stops when a download brought no file: not every Matomo version
     * checks that itself.
     *
     * @param object|null $client default: Matomo's own client
     */
    public static function pluginInstaller(?object $client = null): PluginInstaller
    {
        return new PluginInstaller(self::checkedClient($client ?? StaticContainer::get('Piwik\\Plugins\\Marketplace\\Api\\Client')));
    }

    /** Stands in for Matomo's client of its Marketplace: a download without a file is an error. */
    private static function checkedClient(object $client): object
    {
        return new class ($client) {
            private object $client;

            public function __construct(object $client)
            {
                $this->client = $client;
            }

            /** @param string $name */
            public function download($name): string
            {
                $file = $this->client->download($name);
                if (!is_string($file) || !is_file($file)) {
                    throw new \RuntimeException(Piwik::translate('General_DownloadFail_HttpRequestFail'));
                }

                return $file;
            }

            /**
             * Everything else is up to Matomo's client.
             *
             * @param array<int, mixed> $arguments
             * @return mixed
             */
            public function __call(string $method, array $arguments)
            {
                return $this->client->$method(...$arguments);
            }
        };
    }

    /**
     * Removes what an installation left that stopped while Matomo copied the files (disk full): half a connector, once
     * activated, can stop every page of Matomo. Matomo empties the folder before it copies, so what lies in it comes from this
     * attempt, or is an old file that Matomo meant to replace and could not delete. A linked folder leads to another place,
     * so nothing is deleted there. Nothing either while another installation runs: it has emptied the folder, which stopped
     * this one, and the files are its own. Never throws.
     *
     * @param array{partial: bool} $result of run()
     * @param string|null $folder null: where Matomo's installer puts the connector
     * @param string|null $downloads null: where Matomo's installer unpacks
     */
    public static function removeLeftovers(array $result, ?string $folder = null, ?string $downloads = null): void
    {
        if (!$result['partial']) {
            return;
        }
        try {
            $folder = $folder ?? (empty($GLOBALS['MATOMO_PLUGIN_COPY_DIR']) ? PluginManager::getPluginsDirectory() : $GLOBALS['MATOMO_PLUGIN_COPY_DIR'])
                . self::CONNECTOR;
            if (!is_link($folder) && !self::anotherInstallationRuns($downloads)) {
                Filesystem::unlinkRecursive($folder, true);
            }
        } catch (\Throwable $e) {
            // the files stay: leftHalfInstalled() then offers the installation again
        }
    }

    /**
     * Whether somebody else is installing the connector right now, on this page or in Matomo's Marketplace. Matomo unpacks each
     * installation into a folder of its own and deletes that at the end, also after a failure: this attempt's is gone by
     * now. One older than ten minutes is the rest of a request that was killed.
     */
    private static function anotherInstallationRuns(?string $downloads): bool
    {
        $unpacked = self::unpackedAt($downloads);

        return $unpacked !== [] && max($unpacked) > time() - 600;
    }

    /** @return int[] when the connectors in Matomo's folder for unpacked plugins were unpacked (Matomo deletes each one at the end) */
    private static function unpackedAt(?string $downloads): array
    {
        $downloads = $downloads ?? StaticContainer::get('path.tmp') . PluginInstaller::PATH_TO_DOWNLOAD;
        $times = [];
        foreach (is_dir($downloads) ? scandir($downloads) ?: [] : [] as $entry) {
            if ($entry !== '.' && $entry !== '..' && is_dir($downloads . $entry . '/' . self::CONNECTOR)) {
                // false: deleted this very moment, so that installation has just ended and its connector is complete
                $times[] = @filemtime($downloads . $entry) ?: time();
            }
        }

        return $times;
    }

    /**
     * Whether files are there after an installation that failed: what removeLeftovers() could not or must not delete, or the
     * rest of an earlier attempt. Nobody knows whether they are complete, so the page offers the installation again and never
     * their activation. Pure.
     *
     * @param array{failed: string} $result of run()
     * @param array<string, bool> $env read after the attempt
     */
    public static function leftHalfInstalled(array $result, array $env): bool
    {
        return $result['failed'] === 'install' && self::usableFiles($env);
    }

    /**
     * What a click whose turn it is does: INSTALL, ACTIVATE or, with any other state, nothing but show the page. Complete files
     * are activated. Beside an unpacked connector that is fresh or as old as they are, they may not be complete: that
     * installation still copies (Matomo's own Marketplace) or died while it did. Then the click installs. Where this Matomo
     * offers no installation, it waits for one that may still run (BUSY) and otherwise goes by the files.
     *
     * @param array<string, bool> $env read in this turn
     * @param bool $install the click asks for an installation, whatever is there
     * @param string|null $downloads default: Matomo's folder for unpacked plugins
     * @param string|null $folder default: the connector's folder
     */
    public static function step(array $env, bool $install, ?string $downloads = null, ?string $folder = null): string
    {
        $anew = self::decide(self::withoutUsableFiles($env));
        $state = $install ? $anew : self::decide($env);
        if ($state !== self::ACTIVATE) {
            return $state;
        }
        try {
            clearstatcache();
            $running = $unfinished = self::anotherInstallationRuns($downloads);
            $copied = (int) @filemtime($folder ?? PluginManager::getPluginDirectory(self::CONNECTOR));
            foreach (self::unpackedAt($downloads) as $unpacked) {
                $unfinished = $unfinished || abs($copied - $unpacked) <= 600;
            }
        } catch (\Throwable $e) {
            // e.g. a server where PHP may not list folders: the files decide
            return self::ACTIVATE;
        }
        if ($unfinished && $anew === self::INSTALL) {
            return self::INSTALL;
        }

        return $running ? self::BUSY : self::ACTIVATE;
    }

    /**
     * Before a click installs or activates: waits until no other click does (reloaded and clicked again, a second super user,
     * another Feinwerk plugin's page). Two installations at the same time empty the folder under each other, and one of them
     * can activate half a connector. The lock is in the database, so it holds for all web servers that use the same database
     * server, and the database frees it when a request dies. Matomo's own Marketplace does not know it, and the files of
     * a request that died are still there: step().
     *
     * @return string FREE, BUSY or DONE; after FREE and DONE endTurn() gives the turn back
     */
    public static function claimTurn(): string
    {
        try {
            if (!Db::getDbLock(self::lockName(), self::$waitSeconds)) {
                return self::BUSY;
            }
            // this request has read its config before the other one ended: look at the file again. Compared with that config, not
            // with the plugin manager: an old connector that Matomo does not load is in both, and this click updates it
            $config = Config::getInstance();
            $now = new GlobalSettingsProvider($config->getGlobalPath(), self::$configFile ?? $config->getLocalPath(), $config->getCommonPath());
            $before = (array) ($config->Plugins['Plugins'] ?? []);

            return !in_array(self::CONNECTOR, $before, true) && in_array(self::CONNECTOR, (array) ($now->getSection('Plugins')['Plugins'] ?? []), true)
                ? self::DONE
                : self::FREE;
        } catch (\Throwable $e) {
            // a database without named locks, a config file that cannot be read: the click goes on as it did without them
            return self::FREE;
        }
    }

    public static function endTurn(): void
    {
        try {
            Db::releaseDbLock(self::lockName());
        } catch (\Throwable $e) {
            // the database frees it at the end of the request
        }
    }

    /** The names of such locks apply to the whole database server: another Matomo there must not wait for this one. */
    private static function lockName(): string
    {
        $database = Config::getInstance()->database;

        return self::LOCK . substr(md5(($database['dbname'] ?? '') . '|' . ($database['tables_prefix'] ?? '')), 0, 16);
    }

    /**
     * The same situation with files that cannot simply be activated, so that the page offers the installation. Pure.
     *
     * @param array<string, bool> $env
     * @return array<string, bool>
     */
    public static function withoutUsableFiles(array $env): array
    {
        return ['compatible' => false] + $env;
    }

    /**
     * One config section's switch, read like `promotions`: 0, off, no, false and an empty value switch it off.
     *
     * @param array<string, mixed> $section
     */
    public static function switchOnBy(array $section): bool
    {
        if (!array_key_exists(self::SWITCH, $section)) {
            return true;
        }
        $value = $section[self::SWITCH];

        return $value !== false && $value !== null
            && !in_array(strtolower(trim((string) $value)), ['0', '', 'off', 'no', 'false'], true);
    }

    /**
     * The current request's situation, computed once per request (Matomo's transient cache); never throws (on any
     * doubt: hidden). @return array<string, bool>
     */
    public static function environment(): array
    {
        try {
            $cache = Cache::getTransientCache();
            $cached = $cache->fetch(self::ENV_CACHE);
            if (is_array($cached)) {
                return $cached;
            }
            $env = self::readEnvironment();
            $cache->save(self::ENV_CACHE, $env);

            return $env;
        } catch (\Throwable $e) {
            return self::readEnvironment();
        }
    }

    /**
     * Drops the request's snapshot, so the next environment() reads the situation again: after an install attempt the
     * page and the admin menu built later in the same request show its outcome (after a failed activation: Activate, not
     * Install). Never throws.
     */
    public static function forgetEnvironment(): void
    {
        // PHP remembers whether a file was there, and its time, within a request
        clearstatcache();
        try {
            Cache::getTransientCache()->delete(self::ENV_CACHE);
        } catch (\Throwable $e) {
            // no cache (a script or a test): environment() reads anew anyway
        }
    }

    /** @return array<string, bool> */
    private static function readEnvironment(): array
    {
        $env = array_fill_keys(
            ['superUser', 'enabled', 'active', 'present', 'compatible', 'wordpress', 'phpOk', 'pluginsAdmin', 'marketplace',
             'internet', 'autoUpdate', 'checkout'],
            false
        );
        try {
            $env['superUser'] = Piwik::hasUserSuperUserAccess();
            if (!$env['superUser']) {
                return $env;
            }
            $config = Config::getInstance();
            $own = $config->{self::PLUGIN};
            $connector = $config->{self::CONNECTOR};
            $env['enabled'] = self::switchOnBy(is_array($own) ? $own : []) && self::switchOnBy(is_array($connector) ? $connector : []);
            $manager = PluginManager::getInstance();
            // activated in the config but not loaded (its requirements missing, e.g. an old connector after Matomo's
            // major update) counts as not active: the page offers the update
            $env['active'] = $manager->isPluginActivated(self::CONNECTOR) && $manager->isPluginLoaded(self::CONNECTOR);
            if ($env['active'] || !$env['enabled']) {
                return $env;
            }
            // the files decide (a link or a git checkout counts too), no directory scan
            $folder = PluginManager::getPluginDirectory(self::CONNECTOR);
            $env['present'] = self::filesPresent($folder);
            $env['checkout'] = self::isCheckout($folder);
            $env['compatible'] = $env['present'] && self::requirementsMet();
            $env['wordpress'] = defined('ABSPATH') && function_exists('matomo_add_plugin');
            $env['phpOk'] = version_compare(PHP_VERSION, self::PHP_FLOOR, '>=');
            $env['pluginsAdmin'] = \Piwik\Plugins\CorePluginsAdmin\CorePluginsAdmin::isPluginsAdminEnabled();
            $env['marketplace'] = class_exists('Piwik\\Plugins\\Marketplace\\Marketplace')
                && \Piwik\Plugins\Marketplace\Marketplace::isMarketplaceEnabled();
            $env['internet'] = SettingsPiwik::isInternetEnabled();
            $env['autoUpdate'] = SettingsPiwik::isAutoUpdatePossible();
        } catch (\Throwable $e) {
            $env['superUser'] = false;
        }

        return $env;
    }

    /**
     * Claims the menu entry for this request: true when it was free or is already this plugin's, false when another
     * Feinwerk plugin shows it.
     *
     * @param \Matomo\Cache\Cache|null $cache Matomo's transient cache (null: the request's)
     */
    public static function claim(string $plugin = self::PLUGIN, $cache = null): bool
    {
        try {
            $cache = $cache ?? Cache::getTransientCache();
            $owner = $cache->fetch(self::CLAIM);
            if ($owner === false || $owner === null || $owner === '') {
                $cache->save(self::CLAIM, $plugin);

                return true;
            }

            return $owner === $plugin;
        } catch (\Throwable $e) {
            return true;
        }
    }

    /**
     * The click: installs the connector when its files are missing, then activates it. Never throws; a failure comes back
     * with Matomo's message (as HTML only where Matomo's exception says so, as its own Marketplace does) and the step that
     * failed: after 'install' the page also shows the way by hand. 'partial': the installation stopped while Matomo copied
     * the files (removeLeftovers()).
     *
     * @param callable(): void $install  Matomo's Marketplace installer for the connector
     * @param callable(): void $activate Matomo's plugin manager
     * @return array{ok: bool, message: string, html: bool, failed: string, partial: bool} failed: 'install', 'activate' or ''
     */
    public static function run(bool $present, callable $install, callable $activate): array
    {
        $step = $present ? 'activate' : 'install';
        try {
            if (!$present) {
                $install();
                $step = 'activate';
            }
            $activate();

            return ['ok' => true, 'message' => '', 'html' => false, 'failed' => '', 'partial' => false];
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'message' => $e->getMessage(),
                'html' => method_exists($e, 'isHtmlMessage') && (bool) $e->isHtmlMessage(),
                'failed' => $step,
                'partial' => $step === 'install' && $e instanceof FailedCopyException,
            ];
        }
    }

    /**
     * Whether the connector's plugin.json requirements (Matomo, PHP) are met here; on any doubt (an unreadable
     * plugin.json) no: the page then offers the install, which replaces the files, never an activation that would
     * fail on the same file.
     */
    private static function requirementsMet(): bool
    {
        try {
            $info = (new MetadataLoader(self::CONNECTOR))->load();
            $require = is_array($info['require'] ?? null) ? $info['require'] : [];

            return (new Dependency())->getMissingDependencies($require) === [];
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** The user's interface language for the page's <html lang> and piwik.language ('' when unknown). */
    public static function pageLanguage(): string
    {
        try {
            return (string) StaticContainer::get(Translator::class)->getCurrentLanguage();
        } catch (\Throwable $e) {
            return '';
        }
    }

    /** The connector on plugins.matomo.org and as a ZIP from the Feinwerk store, for the manual way. @return array<string, string> */
    public static function manualLinks(): array
    {
        $campaign = 'mtm_campaign=connector-installer&mtm_source=' . self::PLUGIN;

        return [
            'marketplace' => 'https://plugins.matomo.org/' . self::CONNECTOR . '?' . $campaign,
            'download' => 'https://plugins.feinwerk.io/connector/download?' . $campaign,
        ];
    }

    /** Matomo Analytics, Marketplace in WordPress ('' outside WordPress). */
    public static function wordpressUrl(): string
    {
        return function_exists('admin_url') ? (string) admin_url('admin.php?page=matomo-marketplace&tab=install') : '';
    }
}
