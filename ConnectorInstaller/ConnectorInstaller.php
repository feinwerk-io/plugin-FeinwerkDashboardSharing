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
use Piwik\Option;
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
    /** the config file activatedInFile() looks at, Matomo's own by default (tests name another one) */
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
    /** one entry across all Feinwerk plugins: claim() */
    public const CLAIM = 'fwconnector.installer.claimed';
    /** one more with every change of this page: the entry leads to the newest page of the active plugins */
    public const VERSION = 1;
    /** environment() once per request (the menu hook runs on every admin page) */
    public const ENV_CACHE = 'fwconnector.installer.env.FeinwerkDashboardSharing';

    /** one installation at a time, whichever Feinwerk plugin's page started it; lockName() adds a hash of the Matomo */
    private const LOCK = 'fwconnector.installer.';

    /** option: start, number of files and bytes of the installation that copies now, or that died while it did */
    private const COPYING = 'fwconnector.installer.copying';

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
     *   own plugin list offers no Activate for them either; so do the files of an installation that did not end);
     * - console: such files are there, plugin administration switched off (activate on the command line);
     * - install: Matomo would offer its own one-click install (plugin administration, Marketplace, internet features,
     *   automatic updates possible: the same rule as the Install button of Matomo's Marketplace);
     * - manual: everything else, with instructions instead of a button; also for a linked folder or a git checkout whose
     *   files do not fit, because an installation would empty it.
     *
     * @param array{superUser: bool, enabled: bool, active: bool, present: bool, wordpress: bool, phpOk: bool,
     *              pluginsAdmin: bool, marketplace: bool, internet: bool, autoUpdate: bool, checkout?: bool, unfinished?: bool} $env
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
     * Whether the connector's files are there, all of them, and fit this Matomo and PHP (its plugin.json requirements); only
     * then can it simply be activated. Pure.
     *
     * @param array<string, bool> $env
     */
    public static function usableFiles(array $env): bool
    {
        return $env['present'] && ($env['compatible'] ?? true) && !($env['unfinished'] ?? false);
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

    /** Where Matomo's installer puts the connector: it empties this folder first. */
    private static function targetFolder(): string
    {
        return (empty($GLOBALS['MATOMO_PLUGIN_COPY_DIR']) ? PluginManager::getPluginsDirectory() : $GLOBALS['MATOMO_PLUGIN_COPY_DIR'])
            . self::CONNECTOR;
    }

    /**
     * Installs the connector with Matomo's installer. It counts as installed only with all its files: when the disk is full,
     * Matomo can unpack files that are cut off, without an error. An option holds what has to be there from the moment before
     * Matomo empties the folder until the end, so also after a request that died (unfinished()).
     *
     * @param object|null $client default: Matomo's own client of its Marketplace
     */
    public static function install(?object $client = null): void
    {
        $before = (string) Option::get(self::COPYING);
        $folder = self::targetFolder();
        $there = [@filemtime($folder), self::measure($folder)];
        try {
            self::pluginInstaller($client)->installOrUpdatePluginFromMarketplace(self::CONNECTOR);
            clearstatcache();
            [, $files, $bytes] = self::copying();
            if ($files > 0 && self::measure($folder) !== [$files, $bytes]) {
                throw new FailedCopyException(Piwik::translate('General_ExceptionFileIntegrity', self::CONNECTOR));
            }
        } catch (FailedCopyException $e) {
            // half a connector may be there: the option stays until removeLeftovers() has removed it
            throw $e;
        } catch (\Throwable $e) {
            clearstatcache();
            if ([@filemtime($folder), self::measure($folder)] === $there) {
                // stopped before Matomo copied anything: the files are what they were
                self::note($before);
            }
            // else Matomo has copied and stumbled afterwards, over a cache for example: the option tells whether all files are there
            throw $e;
        }
        self::note('');
    }

    /** Never throws: without the note the files decide. */
    private static function note(string $copying): void
    {
        try {
            if ($copying === '') {
                Option::delete(self::COPYING);
            } else {
                Option::set(self::COPYING, $copying);
            }
        } catch (\Throwable $e) {
            // no connection to the database any more
        }
    }

    /** @return array{int, int, int} start (0: none), number of files, bytes */
    private static function copying(): array
    {
        $values = array_map('intval', explode(' ', (string) Option::get(self::COPYING)));

        return [$values[0], $values[1] ?? 0, $values[2] ?? 0];
    }

    /**
     * What a ZIP holds of the connector, as measure() counts it in a folder.
     *
     * @return array{int, int}
     */
    private static function measureZip(string $zip): array
    {
        $files = $bytes = 0;
        foreach ((new \PclZip($zip))->listContent() ?: [] as $entry) {
            if (empty($entry['folder']) && strpos((string) $entry['stored_filename'], self::CONNECTOR . '/') === 0) {
                $files++;
                $bytes += (int) $entry['size'];
            }
        }

        return [$files, $bytes];
    }

    /** @return array{int, int} the number of files in a folder and below, and their bytes */
    private static function measure(string $folder): array
    {
        $files = $bytes = 0;
        foreach (self::entries($folder) as $entry) {
            $path = $folder . '/' . $entry;
            if (is_dir($path) && !is_link($path)) {
                [$more, $size] = self::measure($path);
                $files += $more;
                $bytes += $size;
            } else {
                $files++;
                $bytes += (int) @filesize($path);
            }
        }

        return [$files, $bytes];
    }

    /** @return string[] what a folder holds (opendir() as in Matomo's own installer: some servers switch scandir() off) */
    private static function entries(string $folder): array
    {
        $entries = [];
        $handle = is_dir($folder) ? @opendir($folder) : false;
        while ($handle && ($entry = readdir($handle)) !== false) {
            if ($entry !== '.' && $entry !== '..') {
                $entries[] = $entry;
            }
        }
        if ($handle) {
            closedir($handle);
        }

        return $entries;
    }

    /**
     * Whether the connector's files belong to an installation that still copies or that died while it did (time limit, memory).
     * Activated, half a connector can stop every page of Matomo. This page's installation has noted what has to be there; one of Matomo's
     * own Marketplace leaves the unpacked files it copies from, in a folder of its own that it deletes at the end. Files that
     * are more than ten minutes younger have been put there since then. Compared with the note only the very same files count
     * as complete. Unpacked files can be a part themselves, when the request died while Matomo unpacked: after ten minutes
     * the connector is complete unless it has less than they have.
     *
     * @param string|null $downloads default: Matomo's folder for unpacked plugins
     */
    public static function unfinished(string $folder, ?string $downloads = null): bool
    {
        [$begun, $files, $bytes] = self::copying();
        $copied = max((int) @filemtime($folder), (int) @filemtime($folder . '/plugin.json'));
        $recent = time() - 600;
        $there = null;
        if ($begun > 0 && $copied <= $begun + 600) {
            $there = self::measure($folder);
            if ($there !== [$files, $bytes]) {
                return true;
            }
        }
        foreach (self::unpackedAt($downloads) as $source => $time) {
            if ($time > $recent || abs($copied - $time) <= 600) {
                $there = $there ?? self::measure($folder);
                $unpacked = self::measure($source);
                // while it may still run, the files can also be the ones it is about to delete
                if ($time > $recent ? $there !== $unpacked : $there[0] < $unpacked[0] || $there[1] < $unpacked[1]) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Matomo's installer with a client of its Marketplace that stops when a download brought no file.
     *
     * @param object|null $client default: Matomo's own client
     */
    public static function pluginInstaller(?object $client = null): PluginInstaller
    {
        return new PluginInstaller(self::checkedClient($client ?? StaticContainer::get('Piwik\\Plugins\\Marketplace\\Api\\Client')));
    }

    /** Stands in for Matomo's client of its Marketplace: a download without a file is an error, a file is measured before Matomo goes on. */
    private static function checkedClient(object $client): object
    {
        $downloaded = static function (string $zip): void {
            Option::set(self::COPYING, implode(' ', array_merge([time()], self::measureZip($zip))));
        };

        return new class ($client, $downloaded) {
            private object $client;
            private \Closure $downloaded;

            public function __construct(object $client, \Closure $downloaded)
            {
                $this->client = $client;
                $this->downloaded = $downloaded;
            }

            /** @param string $name */
            public function download($name): string
            {
                $file = $this->client->download($name);
                if (!is_string($file) || !is_file($file)) {
                    throw new \RuntimeException(Piwik::translate('General_DownloadFail_HttpRequestFail'));
                }
                ($this->downloaded)($file);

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
            $folder = $folder ?? self::targetFolder();
            if (!is_link($folder) && !self::anotherInstallationRuns($downloads)) {
                Filesystem::unlinkRecursive($folder, true);
            }
            clearstatcache();
            if (!file_exists($folder)) {
                self::note('');
            }
        } catch (\Throwable $e) {
            // the files stay, and the note with them: unfinished()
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

    /**
     * The connectors in Matomo's folder for unpacked plugins (Matomo deletes each one at the end).
     *
     * @return array<string, int> folder => when it was unpacked
     */
    private static function unpackedAt(?string $downloads): array
    {
        $downloads = $downloads ?? StaticContainer::get('path.tmp') . PluginInstaller::PATH_TO_DOWNLOAD;
        $times = [];
        foreach (self::entries($downloads) as $entry) {
            $folder = $downloads . $entry . '/' . self::CONNECTOR;
            if (is_dir($folder)) {
                // false: deleted this very moment, so that installation has just ended and its connector is complete
                $times[$folder] = @filemtime($downloads . $entry) ?: time();
            }
        }

        return $times;
    }

    /**
     * Before a click installs or activates: waits until no other click does (reloaded and clicked again, a second super user,
     * another Feinwerk plugin's page). Two installations at the same time empty the folder under each other, and one of them
     * can activate half a connector. The lock is in the database, so it holds for all web servers that use the same database
     * server, and the database frees it when a request dies. Matomo's own Marketplace does not know it, and the files of
     * a request that died are still there: unfinished().
     *
     * @return string FREE, BUSY or DONE; after FREE and DONE endTurn() gives the turn back
     */
    public static function claimTurn(): string
    {
        try {
            if (!Db::getDbLock(self::lockName(), self::$waitSeconds)) {
                return self::BUSY;
            }
            self::keepConnection();
            // this request has read its config before the other one ended: look at the file again. Compared with that config, not
            // with the plugin manager: an old connector that Matomo does not load is in both, and this click updates it
            $before = (array) (Config::getInstance()->Plugins['Plugins'] ?? []);

            return !in_array(self::CONNECTOR, $before, true) && self::activatedInFile() ? self::DONE : self::FREE;
        } catch (\Throwable $e) {
            // a database without named locks, a config file that cannot be read: the click goes on as it did without them
            return self::FREE;
        }
    }

    /**
     * The connection to the database is idle while Matomo downloads, up to a minute. A server that ends idle connections sooner
     * would end the lock with it, and Matomo could not save the activation.
     */
    private static function keepConnection(): void
    {
        try {
            // compared here: MySQL 8 refuses GREATEST() as the value of this variable
            if ((int) Db::fetchOne('SELECT @@SESSION.wait_timeout') < 600) {
                Db::exec('SET SESSION wait_timeout = 600');
            }
        } catch (\Throwable $e) {
            // the server's own limit stays
        }
    }

    /** Whether the config file has the connector as an active plugin now, whatever this request has loaded. */
    private static function activatedInFile(): bool
    {
        $config = Config::getInstance();
        $now = new GlobalSettingsProvider($config->getGlobalPath(), self::$configFile ?? $config->getLocalPath(), $config->getCommonPath());

        return in_array(self::CONNECTOR, (array) ($now->getSection('Plugins')['Plugins'] ?? []), true);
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
     * doubt: hidden).
     *
     * @param bool $byFile after a failed activation: Matomo counts a plugin as active before it writes the config file, also
     *                     when it cannot write it. The file decides then
     * @return array<string, bool>
     */
    public static function environment(bool $byFile = false): array
    {
        try {
            $cache = Cache::getTransientCache();
            $cached = $cache->fetch(self::ENV_CACHE);
            if (is_array($cached)) {
                return $cached;
            }
            $env = self::readEnvironment($byFile);
            $cache->save(self::ENV_CACHE, $env);

            return $env;
        } catch (\Throwable $e) {
            return self::readEnvironment($byFile);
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
        // another request may have written it
        Option::clearCachedOption(self::COPYING);
        try {
            Cache::getTransientCache()->delete(self::ENV_CACHE);
        } catch (\Throwable $e) {
            // no cache (a script or a test): environment() reads anew anyway
        }
    }

    /** @return array<string, bool> */
    private static function readEnvironment(bool $byFile): array
    {
        $env = array_fill_keys(
            ['superUser', 'enabled', 'active', 'present', 'compatible', 'wordpress', 'phpOk', 'pluginsAdmin', 'marketplace',
             'internet', 'autoUpdate', 'checkout', 'unfinished'],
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
            $env['active'] = $manager->isPluginActivated(self::CONNECTOR) && $manager->isPluginLoaded(self::CONNECTOR)
                && (!$byFile || self::activatedInFile());
            if ($env['active'] || !$env['enabled']) {
                return $env;
            }
            // the files decide (a link or a git checkout counts too), no directory scan
            $folder = PluginManager::getPluginDirectory(self::CONNECTOR);
            $env['present'] = self::filesPresent($folder);
            // Matomo may find the connector in another folder than the one its installer empties, or name a link's target
            $env['checkout'] = self::isCheckout($folder) || self::isCheckout(self::targetFolder());
            $env['compatible'] = $env['present'] && self::requirementsMet();
            $env['unfinished'] = $env['compatible'] && !$env['checkout'] && self::unfinished($folder);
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
     * Claims the menu entry for this request. The newest page wins, whatever the order of the plugins: a plugin that has not
     * been updated for a while would lead to a page without the later corrections.
     *
     * @param \Matomo\Cache\Cache|null $cache Matomo's transient cache (null: the request's)
     * @return string|null null: another plugin shows the entry; '': this one does; a plugin's name: this one does, and that
     *                     plugin's entry has to go
     */
    public static function claim(string $plugin = self::PLUGIN, $cache = null): ?string
    {
        try {
            $cache = $cache ?? Cache::getTransientCache();
            $owner = (string) $cache->fetch(self::CLAIM);
            if ($owner !== '' && $owner !== $plugin) {
                $version = 'Piwik\\Plugins\\' . $owner . '\\ConnectorInstaller\\ConnectorInstaller::VERSION';
                if (defined($version) && constant($version) >= self::VERSION) {
                    return null;
                }
            }
            $cache->save(self::CLAIM, $plugin);

            return $owner === $plugin ? '' : $owner;
        } catch (\Throwable $e) {
            return '';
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
