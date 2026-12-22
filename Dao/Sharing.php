<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\FeinwerkDashboardSharing\Dao;

use Piwik\Common;
use Piwik\Db;
use Piwik\DbHelper;
use Piwik\Plugins\FeinwerkDashboardSharing\Exception\LinkedForAnotherUserException;
use Piwik\Plugins\FeinwerkDashboardSharing\Exception\NotFoundException;
use Piwik\Plugins\FeinwerkDashboardSharing\LoginMatch;
use Piwik\Plugins\UsersManager\Model as UsersModel;

/**
 * Registry of shared dashboards. A share makes one of the owner's dashboards importable by other
 * users — either by everyone (share_to_all) or by a list of target logins. Importing creates an
 * independent copy for the recipient (handled elsewhere); this Dao only tracks availability.
 *
 * The login columns have the binary collation of their character set (new installs, and the update for existing
 * tables), so the database compares logins exactly. Every row found by a login is still checked again with an exact
 * comparison (LoginMatch) before it is used or changed: until that update has run, a table may compare logins with a
 * collation that treats two different Matomo users as one.
 */
class Sharing
{
    /** table (without prefix) => its login column */
    private const LOGIN_COLUMNS = array(
        'shared_dashboard'        => 'owner_login',
        'shared_dashboard_target' => 'target_login',
        'shared_dashboard_link'   => 'subscriber_login',
    );

    /** the website whose users a share is for, 0: none */
    public const SITE_COLUMN_TYPE = 'INT(10) UNSIGNED NOT NULL DEFAULT 0';

    private $shareTable = 'shared_dashboard';
    private $targetTable = 'shared_dashboard_target';
    private $linkTable = 'shared_dashboard_link';
    private $sharePrefixed;
    private $targetPrefixed;
    private $linkPrefixed;
    /** @var callable(string): string the stored login of the Matomo user a login resolves to, '' if none */
    private $canonicalLogin;

    /** @param callable(string): string|null $canonicalLogin test seam; default: Matomo's user lookup */
    public function __construct(?callable $canonicalLogin = null)
    {
        $this->sharePrefixed = Common::prefixTable($this->shareTable);
        $this->targetPrefixed = Common::prefixTable($this->targetTable);
        $this->linkPrefixed = Common::prefixTable($this->linkTable);
        $this->canonicalLogin = $canonicalLogin ?: static function (string $login): string {
            $user = (new UsersModel())->getUser($login);

            return isset($user['login']) ? (string) $user['login'] : ''; // no user: Matomo 5.0 answers false or []
        };
    }

    public function install()
    {
        DbHelper::createTable($this->shareTable, "
            `idshare` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `owner_login` VARCHAR(100) NOT NULL,
            `iddashboard` INT(10) UNSIGNED NOT NULL,
            `name` VARCHAR(150) NOT NULL DEFAULT '',
            `share_to_all` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
            `idsite` " . self::SITE_COLUMN_TYPE . ",
            `ts_created` DATETIME NULL DEFAULT NULL,
            PRIMARY KEY (`idshare`),
            KEY `owner` (`owner_login`)");

        DbHelper::createTable($this->targetTable, "
            `idshare` INT(10) UNSIGNED NOT NULL,
            `target_login` VARCHAR(100) NOT NULL,
            PRIMARY KEY (`idshare`, `target_login`),
            KEY `target` (`target_login`)");

        // A subscriber's local dashboard that mirrors a shared source (auto-synced on open).
        DbHelper::createTable($this->linkTable, "
            `subscriber_login` VARCHAR(100) NOT NULL,
            `iddashboard` INT(10) UNSIGNED NOT NULL,
            `idshare` INT(10) UNSIGNED NOT NULL,
            PRIMARY KEY (`subscriber_login`, `iddashboard`),
            KEY `idshare` (`idshare`)");

        // the tables' character set is the server's or Matomo's choice: give each login column its binary collation
        foreach (self::LOGIN_COLUMNS as $table => $column) {
            $type = $this->exactLoginColumnType($table, $column);
            if ($type !== null) {
                Db::exec(sprintf('ALTER TABLE `%s` MODIFY COLUMN `%s` %s', Common::prefixTable($table), $column, $type));
            }
        }
    }

    /**
     * The website whose users a share is for, or 0 for every other share (and for all of them until the update has added
     * the column).
     *
     * @param array<string,mixed> $share a share row
     */
    public static function siteOf(array $share): int
    {
        return isset($share['idsite']) ? (int) $share['idsite'] : 0;
    }

    /** Whether the share table exists and lacks the column of the website (the update adds it). */
    public function lacksSiteColumn(): bool
    {
        $columns = array_column(Db::fetchAll(
            'SELECT `COLUMN_NAME` AS `name` FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = ?',
            array($this->sharePrefixed)
        ), 'name');

        return $columns && !in_array('idsite', $columns, true);
    }

    /** @return array<string,string> table (without prefix) => its login column */
    public static function loginColumns()
    {
        return self::LOGIN_COLUMNS;
    }

    /**
     * The column type that makes a login column compare exactly (the binary collation of the column's own character
     * set), or null when the column already compares exactly or does not exist. install() and the update for existing
     * tables both use it.
     *
     * @param string $table without prefix
     */
    public function exactLoginColumnType($table, $column)
    {
        $info = Db::fetchRow(
            'SELECT `CHARACTER_SET_NAME` AS cs, `COLLATION_NAME` AS coll FROM `information_schema`.`COLUMNS`
              WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = ? AND `COLUMN_NAME` = ?',
            array(Common::prefixTable($table), $column)
        );
        if (empty($info) || empty($info['cs']) || substr((string) $info['coll'], -4) === '_bin') {
            return null;
        }
        if (!preg_match('/^[a-z0-9]+$/', (string) $info['cs'])) {
            return null;
        }

        return sprintf('VARCHAR(100) CHARACTER SET %1$s COLLATE %1$s_bin NOT NULL', $info['cs']);
    }

    public function uninstall()
    {
        Db::query(sprintf('DROP TABLE IF EXISTS `%s`', $this->sharePrefixed));
        Db::query(sprintf('DROP TABLE IF EXISTS `%s`', $this->targetPrefixed));
        Db::query(sprintf('DROP TABLE IF EXISTS `%s`', $this->linkPrefixed));
    }

    // ---- subscriptions (links) --------------------------------------------------------------

    public function createLink($subscriberLogin, $idDashboard, $idShare)
    {
        // The key (subscriber, dashboard) compares the login with the table's collation, so it may be held by another
        // login. Update only the user's own row; otherwise a plain insert: a key that another login holds, or that a
        // parallel request took meanwhile, ends in a duplicate-key error (and the caller's rollback), never in an
        // overwrite. This holds under every isolation level.
        $rows = Db::fetchAll(
            sprintf('SELECT `subscriber_login` FROM `%s` WHERE `subscriber_login` = ? AND `iddashboard` = ?', $this->linkPrefixed),
            array($subscriberLogin, (int) $idDashboard)
        );
        $own = LoginMatch::rowsOf($rows, 'subscriber_login', (string) $subscriberLogin);
        if (count($rows) !== count($own)) {
            throw new LinkedForAnotherUserException();
        }
        if ($own) {
            // the key matches exactly one row under the collation, and it is the user's own
            Db::query(
                sprintf('UPDATE `%s` SET `idshare` = ? WHERE `subscriber_login` = ? AND `iddashboard` = ?', $this->linkPrefixed),
                array((int) $idShare, $subscriberLogin, (int) $idDashboard)
            );
            return;
        }
        Db::query(
            sprintf('INSERT INTO `%s` (`subscriber_login`, `iddashboard`, `idshare`) VALUES (?, ?, ?)', $this->linkPrefixed),
            array($subscriberLogin, (int) $idDashboard, (int) $idShare)
        );
    }

    /** @return array|false the link row for a subscriber's dashboard, or false if not linked */
    public function getLink($subscriberLogin, $idDashboard)
    {
        $rows = Db::fetchAll(
            sprintf('SELECT * FROM `%s` WHERE `subscriber_login` = ? AND `iddashboard` = ?', $this->linkPrefixed),
            array($subscriberLogin, (int) $idDashboard)
        );
        $own = LoginMatch::rowsOf($rows, 'subscriber_login', (string) $subscriberLogin);

        return $own ? $own[0] : false;
    }

    public function isSubscribed($idShare, $subscriberLogin)
    {
        return $this->getLinkForShare($idShare, $subscriberLogin) !== false;
    }

    /** @return array|false the subscriber's link row for a given share, or false if not subscribed */
    public function getLinkForShare($idShare, $subscriberLogin)
    {
        $rows = Db::fetchAll(
            sprintf('SELECT * FROM `%s` WHERE `idshare` = ? AND `subscriber_login` = ?', $this->linkPrefixed),
            array((int) $idShare, $subscriberLogin)
        );
        $own = LoginMatch::rowsOf($rows, 'subscriber_login', (string) $subscriberLogin);

        return $own ? $own[0] : false;
    }

    public function getSubscriberCount($idShare)
    {
        return (int) Db::fetchOne(
            sprintf('SELECT COUNT(*) FROM `%s` WHERE `idshare` = ?', $this->linkPrefixed),
            array((int) $idShare)
        );
    }

    public function deleteLink($subscriberLogin, $idDashboard)
    {
        if ($this->getLink($subscriberLogin, $idDashboard) === false) {
            return; // the key matches only another user's row (or none): leave it
        }
        Db::query(
            sprintf('DELETE FROM `%s` WHERE `subscriber_login` = ? AND `iddashboard` = ?', $this->linkPrefixed),
            array($subscriberLogin, (int) $idDashboard)
        );
    }

    public function deleteLinksForShare($idShare)
    {
        Db::query(sprintf('DELETE FROM `%s` WHERE `idshare` = ?', $this->linkPrefixed), array((int) $idShare));
    }

    /**
     * Dashboards the given user has subscribed to (linked), with the source owner.
     * @return array<array{iddashboard:int, owner:string}>
     */
    public function getSubscribedDashboards($subscriberLogin)
    {
        $rows = Db::fetchAll(
            sprintf(
                'SELECT l.`iddashboard`, l.`subscriber_login`, s.`owner_login`
                 FROM `%s` l JOIN `%s` s ON l.`idshare` = s.`idshare`
                 WHERE l.`subscriber_login` = ?',
                $this->linkPrefixed,
                $this->sharePrefixed
            ),
            array($subscriberLogin)
        );
        $result = array();
        foreach (LoginMatch::rowsOf($rows, 'subscriber_login', (string) $subscriberLogin) as $row) {
            $result[] = array('iddashboard' => (int) $row['iddashboard'], 'owner' => $row['owner_login']);
        }
        return $result;
    }

    /**
     * @param string[] $targetLogins
     * @param int $idSite share with the users of this website (then neither $shareToAll nor $targetLogins), 0: no website
     * @return int new idshare
     */
    public function createShare($ownerLogin, $idDashboard, $name, $shareToAll, array $targetLogins, $now, int $idSite = 0)
    {
        $db = Db::get();
        $db->beginTransaction();
        try {
            $db->insert($this->sharePrefixed, ($idSite > 0 ? array('idsite' => $idSite) : array()) + array(
                'owner_login'  => $ownerLogin,
                'iddashboard'  => (int) $idDashboard,
                'name'         => $name,
                'share_to_all' => $shareToAll ? 1 : 0,
                'ts_created'   => $now,
            ));
            $idShare = (int) $db->lastInsertId();

            foreach (array_unique($targetLogins) as $login) {
                if ($login === '') {
                    continue;
                }
                $db->insert($this->targetPrefixed, array('idshare' => $idShare, 'target_login' => $login));
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
        return $idShare;
    }

    /**
     * Change a share in place (one share per dashboard; sharing again updates it): name, share to
     * everyone, targets. Subscribers who no longer receive the share lose their subscription, as with deleteShare(): the
     * link row goes, their copy stays as an ordinary dashboard. One transaction.
     *
     * @param string[] $targetLogins as the owner typed them; ignored when $shareToAll
     * @param int $idSite share with the users of this website (then neither $shareToAll nor $targetLogins), 0: no website
     * @param string $owner whose share the caller has read; if it was handed over since, nothing changes. '': do not ask
     * @return int the number of subscriptions that ended
     */
    public function updateShare($idShare, $name, $shareToAll, array $targetLogins, int $idSite = 0, string $owner = '')
    {
        $idShare = (int) $idShare;
        $targets = $shareToAll ? array() : array_values(array_unique(array_filter(array_map('strval', $targetLogins), static function (string $login): bool {
            return $login !== '';
        })));
        // the user lookups before the transaction, each target once
        $resolve = $this->resolverFor($targets);
        $db = Db::get();
        $db->beginTransaction();
        try {
            $share = $this->lockShare($idShare) ? $this->getShare($idShare) : false;
            if (!$share || ($owner !== '' && (string) $share['owner_login'] !== $owner)) {
                // deleted or handed over meanwhile: no targets for a share that is gone
                throw new NotFoundException(sprintf('Share not found: idShare %d no longer exists.', $idShare));
            }
            // the website only where one comes or goes: every other update works without its column
            $formerSite = self::siteOf($share);
            $withSite = $idSite > 0 || $formerSite > 0;
            Db::query(
                sprintf('UPDATE `%s` SET `name` = ?, `share_to_all` = ?%s WHERE `idshare` = ?', $this->sharePrefixed, $withSite ? ', `idsite` = ?' : ''),
                array_merge(array($name, $shareToAll ? 1 : 0), $withSite ? array($idSite) : array(), array($idShare))
            );
            Db::query(sprintf('DELETE FROM `%s` WHERE `idshare` = ?', $this->targetPrefixed), array($idShare));
            foreach ($targets as $login) {
                $db->insert($this->targetPrefixed, array('idshare' => $idShare, 'target_login' => $login));
            }
            $losing = $this->losing($idShare, (bool) $shareToAll, $targets, $resolve, $idSite, $formerSite);
            foreach ($losing as $link) {
                Db::query(
                    sprintf('DELETE FROM `%s` WHERE `idshare` = ? AND `subscriber_login` = ? AND `iddashboard` = ?', $this->linkPrefixed),
                    array($idShare, $link['subscriber_login'], (int) $link['iddashboard'])
                );
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }

        return count($losing);
    }

    /**
     * The subscriptions of a share that would end if its recipients became $shareToAll / $targetLogins / the users of
     * $idSite (read only; updateShare() ends them). Matched as getSharesAvailableTo() does (LoginMatch).
     *
     * @param string[] $targetLogins
     * @return array<array{subscriber_login:string, iddashboard:int}>
     */
    public function getSubscribersLosingAccess($idShare, $shareToAll, array $targetLogins, int $idSite = 0)
    {
        $formerSite = $idSite > 0 ? self::siteOf($this->getShare($idShare) ?: array()) : 0;

        return $this->losing($idShare, (bool) $shareToAll, $targetLogins, $this->resolverFor($shareToAll ? array() : $targetLogins), $idSite, $formerSite);
    }

    /**
     * @param callable(string): string $resolve
     * @param int $formerSite the website whose users the share is for now, 0: none
     */
    private function losing($idShare, bool $shareToAll, array $targetLogins, callable $resolve, int $idSite, int $formerSite)
    {
        if ($idSite > 0 && $idSite === $formerSite) {
            return array(); // whoever does not see the website at the moment has a paused copy, which goes on later
        }
        $links = Db::fetchAll(
            sprintf('SELECT `subscriber_login`, `iddashboard` FROM `%s` WHERE `idshare` = ?', $this->linkPrefixed),
            array((int) $idShare)
        );
        if ($idSite > 0) {
            $users = $this->accessTo(array_column($links, 'subscriber_login'), array($idSite));

            return array_values(array_filter($links, static function ($link) use ($users) {
                return !isset($users[(string) $link['subscriber_login']]);
            }));
        }

        return array_values(array_filter($links, static function ($link) use ($shareToAll, $targetLogins, $resolve) {
            return !LoginMatch::staysTargeted((string) $link['subscriber_login'], $shareToAll, $targetLogins, $resolve);
        }));
    }

    /**
     * The Matomo user each target login resolves to, looked up once per distinct target (not once per subscriber and
     * target): Matomo's own lookup (UsersManager\Model::getUser) decides, with its rules for logins in another case.
     *
     * @param string[] $targetLogins
     * @return callable(string): string
     */
    private function resolverFor(array $targetLogins)
    {
        $resolved = array();
        foreach (array_unique(array_map('strval', $targetLogins)) as $target) {
            $resolved[$target] = (string) call_user_func($this->canonicalLogin, $target);
        }
        $canonical = $this->canonicalLogin;

        return static function (string $login) use ($resolved, $canonical): string {
            return array_key_exists($login, $resolved) ? $resolved[$login] : (string) $canonical($login);
        };
    }

    /**
     * One of $login's dashboards as Matomo stores it (its user_dashboard table, read only): name and layout, or false
     * when there is no such row.
     *
     * @return array{name:string, layout:string}|false
     */
    public function getCopy($login, $idDashboard)
    {
        $row = Db::fetchRow(
            sprintf('SELECT `name`, `layout` FROM `%s` WHERE `login` = ? AND `iddashboard` = ?', Common::prefixTable('user_dashboard')),
            array((string) $login, (int) $idDashboard)
        );

        return is_array($row) && $row ? $row : false;
    }

    /**
     * The names of the dashboards of these logins (no layouts), in reads of at most 500 logins.
     *
     * @return array<string, array<int, string>> login => (id => name), as Matomo stores them
     */
    public function dashboardNamesOfLogins(array $logins)
    {
        $names = array();
        foreach (array_chunk(array_values(array_unique(array_map('strval', $logins))), 500) as $chunk) {
            $rows = Db::fetchAll(
                sprintf('SELECT `login`, `iddashboard`, `name` FROM `%s` WHERE `login` IN (%s)', Common::prefixTable('user_dashboard'), implode(',', array_fill(0, count($chunk), '?'))),
                $chunk
            );
            foreach ($rows as $row) {
                $names[(string) $row['login']][(int) $row['iddashboard']] = (string) $row['name'];
            }
        }

        return $names;
    }

    /**
     * Those of these logins who are super users or have any access to a website that $ownerLogin has access to as well, in
     * reads of at most 500 logins.
     *
     * @param string[] $logins
     * @param string|null $ownerLogin null: any website (the owner is a super user)
     * @return array<string, true> by login in lower case (Matomo finds a user in any case of the login)
     */
    public function loginsWithAccess(array $logins, ?string $ownerLogin): array
    {
        $access = Common::prefixTable('access');
        // as Matomo reads a user's access: rows of a website that no longer exists do not count
        $query = sprintf('SELECT DISTINCT a.`login` FROM `%s` a INNER JOIN `%s` s ON s.`idsite` = a.`idsite`', $access, Common::prefixTable('site'));
        $bind = array();
        if ($ownerLogin !== null) {
            $query .= sprintf(' INNER JOIN `%s` o ON o.`idsite` = a.`idsite` AND o.`login` = ?', $access);
            $bind[] = $ownerLogin;
        }
        $superUsers = sprintf('SELECT `login` FROM `%s` WHERE `superuser_access` = 1', Common::prefixTable('user'));

        $found = array();
        foreach (array_chunk(array_values(array_unique(array_map('strval', $logins))), 500) as $chunk) {
            $in = '(' . implode(',', array_fill(0, count($chunk), '?')) . ')';
            $rows = array_merge(
                Db::fetchAll($superUsers . ' AND `login` IN ' . $in, $chunk),
                Db::fetchAll($query . ' WHERE a.`login` IN ' . $in, array_merge($bind, $chunk))
            );
            foreach ($rows as $row) {
                $found[mb_strtolower((string) $row['login'])] = true;
            }
        }

        return $found;
    }

    /**
     * Those of these logins who are super users or have any access to at least one of these websites, in reads of at most
     * 500 logins and 500 websites. A website that no longer exists does not count, nor access left of a deleted user.
     *
     * @param string[] $logins
     * @param int[] $idSites
     * @return string[] logins as given; one that Matomo stores in another case counts, unless that spelling was asked for
     *                  itself (two users)
     */
    public function loginsWithAnySite(array $logins, array $idSites): array
    {
        return array_map('strval', array_keys($this->accessTo($logins, $idSites, false)));
    }

    /**
     * Which of these websites each of these logins has any access to, by the rules of loginsWithAnySite().
     *
     * @param string[] $logins
     * @param int[] $idSites
     * @param bool $eachSite false: one website per login and read is enough (whether there is any)
     * @return array<string, true|array<int, true>> by login as given: true for a super user, else the websites as keys;
     *                                              a login with access to none of them is missing
     */
    public function accessTo(array $logins, array $idSites, bool $eachSite = true): array
    {
        $logins = array_values(array_unique(array_map('strval', $logins)));
        $sites = array_chunk(self::ids($idSites), 500);
        $asked = array_flip($logins);
        $found = array(); // by the login as Matomo stores it
        foreach (array_chunk($logins, 500) as $chunk) {
            $in = '(' . implode(',', array_fill(0, count($chunk), '?')) . ')';
            $users = array();
            $stored = array(); // by the login in lower case
            foreach (Db::fetchAll(sprintf('SELECT `login`, `superuser_access` FROM `%s` WHERE `login` IN %s', Common::prefixTable('user'), $in), $chunk) as $user) {
                $users[(string) $user['login']] = true;
                $stored[mb_strtolower((string) $user['login'])] = (string) $user['login'];
                if ((int) $user['superuser_access'] === 1) {
                    $found[(string) $user['login']] = true;
                }
            }
            foreach ($users ? $sites : array() as $ids) {
                $read = sprintf(
                    'SELECT a.`login`, %s AS `idsite` FROM `%s` a INNER JOIN `%s` s ON s.`idsite` = a.`idsite` WHERE a.`login` IN %s AND a.`idsite` IN (%s)%s',
                    $eachSite ? 'a.`idsite`' : 'MIN(a.`idsite`)',
                    Common::prefixTable('access'),
                    Common::prefixTable('site'),
                    $in,
                    implode(',', $ids),
                    $eachSite ? '' : ' GROUP BY a.`login`'
                );
                foreach (Db::fetchAll($read, $chunk) as $row) {
                    $login = (string) $row['login'];
                    $user = $stored[mb_strtolower($login)] ?? null;
                    if ($user !== null && !isset($users[$login]) && (!isset($asked[$login]) || !isset($asked[$user]))) {
                        // an access that Matomo 5.0 stored as the caller spelled the login: Matomo finds it in any case
                        $login = $user;
                    }
                    if (isset($users[$login]) && (!isset($found[$login]) || is_array($found[$login]))) {
                        $found[$login][(int) $row['idsite']] = true;
                    }
                }
            }
        }

        $otherCase = array();
        foreach ($found as $login => $access) {
            if (!isset($asked[$login])) {
                $otherCase[mb_strtolower((string) $login)] = $access;
            }
        }
        $result = array();
        foreach ($logins as $login) {
            $lower = mb_strtolower($login);
            if (isset($found[$login])) {
                $result[$login] = $found[$login];
            } elseif (isset($otherCase[$lower])) {
                $result[$login] = $otherCase[$lower];
            }
        }

        return $result;
    }

    /**
     * The names of these websites, as text.
     *
     * @param int[] $idSites
     * @return array<int, string> by id; a website that does not exist is missing
     */
    public function siteNames(array $idSites): array
    {
        $names = array();
        foreach (array_chunk(self::ids($idSites), 500) as $ids) {
            foreach (Db::fetchAll(sprintf('SELECT `idsite`, `name` FROM `%s` WHERE `idsite` IN (%s)', Common::prefixTable('site'), implode(',', $ids))) as $row) {
                $names[(int) $row['idsite']] = Common::unsanitizeInputValue((string) $row['name']);
            }
        }

        return $names;
    }

    /**
     * New names for dashboards in Matomo's user_dashboard table, in one transaction (all or none).
     *
     * @param array<array{0:string, 1:int, 2:string}> $renames login, dashboard id, new name
     */
    public function renameDashboards(array $renames)
    {
        $db = Db::get();
        $db->beginTransaction();
        try {
            foreach ($renames as $rename) {
                Db::query(
                    sprintf('UPDATE `%s` SET `name` = ? WHERE `login` = ? AND `iddashboard` = ?', Common::prefixTable('user_dashboard')),
                    array((string) $rename[2], (string) $rename[0], (int) $rename[1])
                );
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }

    /** @return array<int, array{subscriber_login:string, iddashboard:int}> the subscriptions of one share */
    public function getSubscriberLinks($idShare)
    {
        return Db::fetchAll(
            sprintf('SELECT `subscriber_login`, `iddashboard` FROM `%s` WHERE `idshare` = ?', $this->linkPrefixed),
            array((int) $idShare)
        );
    }

    /** @return array<int, array{subscriber_login:string, iddashboard:int}> every subscription */
    public function getAllLinks()
    {
        return Db::fetchAll(sprintf('SELECT `subscriber_login`, `iddashboard` FROM `%s`', $this->linkPrefixed));
    }

    /**
     * Locks the share's row until the open transaction ends (two subscribes, an update and a subscribe wait for each
     * other). Call inside a transaction.
     *
     * @return bool false when the share does not exist (any more)
     */
    public function lockShare($idShare)
    {
        return (bool) Db::fetchOne(
            sprintf('SELECT `idshare` FROM `%s` WHERE `idshare` = ? FOR UPDATE', $this->sharePrefixed),
            array((int) $idShare)
        );
    }

    /** Every share of every owner, oldest first (for the clean-up of shares whose source dashboard is gone). */
    public function getAllShares()
    {
        return Db::fetchAll(sprintf('SELECT * FROM `%s` ORDER BY `idshare`', $this->sharePrefixed));
    }

    /** The login as Matomo stores it, for a login typed in any case; '' if no user has it. */
    public function loginOf(string $login): string
    {
        return $login === '' ? '' : ($this->canonicalLogin)($login);
    }

    /** Give the share to another user: its source is this dashboard of theirs from now on. */
    public function moveShare(int $idShare, string $newOwner, int $idDashboard): void
    {
        Db::query(
            sprintf('UPDATE `%s` SET `owner_login` = ?, `iddashboard` = ? WHERE `idshare` = ?', $this->sharePrefixed),
            array($newOwner, $idDashboard, $idShare)
        );
    }

    /**
     * The recipients in a share's list that are not this user, as typed.
     *
     * @return string[]
     */
    public function targetsBesides(int $idShare, string $login): array
    {
        $mine = $this->targetsMeaning($idShare, $login);

        return array_values(array_filter($this->getTargets($idShare), static function ($target) use ($mine) {
            return !in_array((string) $target, $mine, true);
        }));
    }

    /** Take this user out of a share's list of recipients. */
    public function removeTarget(int $idShare, string $login): void
    {
        foreach ($this->targetsMeaning($idShare, $login) as $target) {
            Db::query(
                sprintf('DELETE FROM `%s` WHERE `idshare` = ? AND `target_login` = ?', $this->targetPrefixed),
                array($idShare, $target)
            );
        }
    }

    /** @return string[] the entries of a share's list that mean this user, as typed */
    private function targetsMeaning(int $idShare, string $login): array
    {
        $rows = Db::fetchAll(
            sprintf('SELECT `target_login` FROM `%s` WHERE `idshare` = ? AND ' . self::loginOrAnyCase('target_login'), $this->targetPrefixed),
            array($idShare, $login, $login)
        );

        return array_values(array_filter(array_map('strval', array_column($rows, 'target_login')), function ($target) use ($login) {
            return LoginMatch::targetIs($target, $login, $this->canonicalLogin);
        }));
    }

    public function getShare($idShare)
    {
        return Db::fetchRow(
            sprintf('SELECT * FROM `%s` WHERE `idshare` = ?', $this->sharePrefixed),
            array((int) $idShare)
        );
    }

    /**
     * The targets of several shares in one query (getMyShares lists many shares).
     *
     * @param int[] $idShares
     * @return array<int, string[]> targets by share id, in the order getTargets() returns them; shares without targets
     *                              are missing
     */
    public function getTargetsForShares(array $idShares)
    {
        $ids = self::ids($idShares);
        if (!$ids) {
            return array();
        }
        $rows = Db::fetchAll(sprintf(
            'SELECT `idshare`, `target_login` FROM `%s` WHERE `idshare` IN (%s) ORDER BY `idshare`, `target_login`',
            $this->targetPrefixed,
            implode(',', $ids)
        ));
        $result = array();
        foreach ($rows as $row) {
            $result[(int) $row['idshare']][] = $row['target_login'];
        }

        return $result;
    }

    /**
     * The subscriber counts of several shares in one query.
     *
     * @param int[] $idShares
     * @return array<int, int> count by share id; shares without subscribers are missing
     */
    public function getSubscriberCounts(array $idShares)
    {
        $ids = self::ids($idShares);
        if (!$ids) {
            return array();
        }
        $rows = Db::fetchAll(sprintf(
            'SELECT `idshare`, COUNT(*) AS `subscribers` FROM `%s` WHERE `idshare` IN (%s) GROUP BY `idshare`',
            $this->linkPrefixed,
            implode(',', $ids)
        ));
        $result = array();
        foreach ($rows as $row) {
            $result[(int) $row['idshare']] = (int) $row['subscribers'];
        }

        return $result;
    }

    /**
     * The copies $subscriberLogin has of shares, in one query; compared exactly as isSubscribed() does. A copy may have
     * been removed while the plugin was not loaded: its subscription is listed all the same.
     *
     * @return array<int, int[]> ids of the copies by share id; one that was removed may stand beside a newer one
     */
    public function getCopiesOf($subscriberLogin): array
    {
        $rows = Db::fetchAll(
            sprintf('SELECT `idshare`, `iddashboard`, `subscriber_login` FROM `%s` WHERE `subscriber_login` = ?', $this->linkPrefixed),
            array($subscriberLogin)
        );

        $copies = array();
        foreach (LoginMatch::rowsOf($rows, 'subscriber_login', (string) $subscriberLogin) as $row) {
            $copies[(int) $row['idshare']][] = (int) $row['iddashboard'];
        }

        return $copies;
    }

    /**
     * Login and id of the dashboards Matomo stores for these logins (its user_dashboard table, read only), in one query:
     * whether a share's source dashboard still exists.
     *
     * @param string[] $logins
     * @return array<array{login:string, iddashboard:int}>
     */
    public function getDashboardKeysOf(array $logins)
    {
        $logins = array_values(array_unique(array_map('strval', $logins)));
        if (!$logins) {
            return array();
        }

        return Db::fetchAll(
            sprintf(
                'SELECT `login`, `iddashboard` FROM `%s` WHERE `login` IN (%s)',
                Common::prefixTable('user_dashboard'),
                implode(',', array_fill(0, count($logins), '?'))
            ),
            $logins
        );
    }

    /** @return int[] positive share ids, each once */
    private static function ids(array $idShares)
    {
        return array_values(array_unique(array_filter(array_map('intval', $idShares), static function ($id) {
            return $id > 0;
        })));
    }

    public function getTargets($idShare)
    {
        $rows = Db::fetchAll(
            sprintf('SELECT `target_login` FROM `%s` WHERE `idshare` = ? ORDER BY `target_login`', $this->targetPrefixed),
            array((int) $idShare)
        );
        return array_map(function ($r) { return $r['target_login']; }, $rows);
    }

    public function getSharesByOwner($ownerLogin)
    {
        $rows = Db::fetchAll(
            sprintf('SELECT * FROM `%s` WHERE `owner_login` = ? ORDER BY `idshare` DESC', $this->sharePrefixed),
            array($ownerLogin)
        );

        return LoginMatch::rowsOf($rows, 'owner_login', (string) $ownerLogin);
    }

    /**
     * Shares the given user may import: shared to everyone, explicitly to them, or with the users of one of $idSites (the
     * websites this user has access to; null: a super user, any website); never their own. The owner and the
     * targets are compared exactly; a target typed in another case still counts when Matomo resolves it to this user.
     * Targets stay as the owner typed them (writing the resolved login would show a user's real login to an owner who
     * may not list users), so the lookup also finds every case of the login and LoginMatch::targetIs() decides.
     */
    public function getSharesAvailableTo($login, ?array $idSites = array())
    {
        $login = (string) $login;
        $mine = array();
        $targets = Db::fetchAll(
            sprintf('SELECT `idshare`, `target_login` FROM `%s` WHERE ' . self::loginOrAnyCase('target_login'), $this->targetPrefixed),
            array($login, $login)
        );
        // Matomo's lookup once per spelling, not once per share
        $canonical = $this->resolverFor(array_filter(array_column($targets, 'target_login'), static function ($target) use ($login) {
            return (string) $target !== $login;
        }));
        foreach ($targets as $row) {
            if (LoginMatch::targetIs((string) $row['target_login'], $login, $canonical)) {
                $mine[(int) $row['idshare']] = true;
            }
        }

        // neither for everyone nor with a list: for the users of a website (its column is read from the row, so this works
        // before the update has added it)
        $where = sprintf('s.`share_to_all` = 1 OR NOT EXISTS (SELECT 1 FROM `%s` t WHERE t.`idshare` = s.`idshare`)', $this->targetPrefixed);
        if ($mine) {
            $where .= sprintf(' OR s.`idshare` IN (%s)', implode(',', array_keys($mine)));
        }
        $shares = Db::fetchAll(sprintf('SELECT s.* FROM `%s` s WHERE %s ORDER BY s.`idshare` DESC', $this->sharePrefixed, $where));

        $sites = $idSites === null ? null : array_flip(array_map('intval', $idSites));

        return array_values(array_filter($shares, static function ($share) use ($login, $mine, $sites) {
            if (LoginMatch::isSame((string) $share['owner_login'], $login)) {
                return false;
            }
            $idSite = self::siteOf($share);
            if ($idSite > 0) {
                return $sites === null || isset($sites[$idSite]);
            }

            return (int) $share['share_to_all'] === 1 || isset($mine[(int) $share['idshare']]);
        }));
    }

    /**
     * @param bool $onlyWithoutRecipients delete it only if it still has no recipient, asked under the share's lock: its
     *                                    owner may have chosen new ones since the caller looked
     * @param (callable(array<string,mixed>): bool)|null $onlyIf delete it only if this holds for its row, asked in the same way
     * @return bool false when the share was kept
     */
    public function deleteShare($idShare, bool $onlyWithoutRecipients = false, ?callable $onlyIf = null)
    {
        $db = Db::get();
        $db->beginTransaction();
        try {
            $delete = true;
            if ($onlyWithoutRecipients || $onlyIf) {
                $share = $this->lockShare($idShare) ? $this->getShare($idShare) : false;
                $delete = $share && (!$onlyIf || $onlyIf($share))
                    && (!$onlyWithoutRecipients || in_array((int) $idShare, $this->sharesWithoutRecipients(), true));
            }
            if ($delete) {
                Db::query(sprintf('DELETE FROM `%s` WHERE `idshare` = ?', $this->sharePrefixed), array((int) $idShare));
                Db::query(sprintf('DELETE FROM `%s` WHERE `idshare` = ?', $this->targetPrefixed), array((int) $idShare));
                $this->deleteLinksForShare($idShare);
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }

        return $delete;
    }

    /**
     * Delete a share the caller has read before, unless it was handed over since: then it belongs to somebody else.
     *
     * @param array<string,mixed> $share a share row
     * @return bool false when the share was kept, or is gone already
     */
    public function deleteShareAsRead(array $share): bool
    {
        return $this->deleteShare($share['idshare'], false, static function (array $now) use ($share): bool {
            return (string) $now['owner_login'] === (string) $share['owner_login'] && (int) $now['iddashboard'] === (int) $share['iddashboard'];
        });
    }

    /**
     * Remove shares, target rows and subscriptions of logins that no longer exist, then shares with a list of logins
     * whose last login is gone. UsersManager.deleteUser cleans up while the plugin is active; a user deleted while it
     * was inactive would otherwise leave rows behind, and a new user with the same login would see the shares meant
     * for the old one. The user logins are read once and compared in PHP (no JOIN): core's user table may have another
     * collation.
     */
    public function deleteRowsOfDeletedUsers()
    {
        // UNION ALL and an exact de-duplication here: a plain UNION would fold "Bob" and "bob" into one value under the
        // table's collation, and the rows of the other spelling would never be checked.
        $rows = Db::fetchAll(sprintf(
            'SELECT `owner_login` AS `login` FROM `%s` UNION ALL SELECT `target_login` FROM `%s` UNION ALL SELECT `subscriber_login` FROM `%s`',
            $this->sharePrefixed,
            $this->targetPrefixed,
            $this->linkPrefixed
        ));
        $logins = array();
        foreach ($rows as $row) {
            $logins[(string) $row['login']] = true;
        }
        // one read of the user logins, compared without case (as the user table does), so a doubt keeps the rows
        $users = array();
        foreach (Db::fetchAll(sprintf('SELECT `login` FROM `%s`', Common::prefixTable('user'))) as $row) {
            $users[mb_strtolower((string) $row['login'])] = true;
        }
        foreach (array_keys($logins) as $login) {
            if (!isset($users[mb_strtolower((string) $login)])) {
                $this->deleteAllForUser((string) $login);
            }
        }

        $this->deleteSharesWithoutRecipients();
    }

    /**
     * Delete the shares with a list of logins whose last login is gone: nobody can subscribe to them any more, and their
     * dashboard would still be shown as shared. A login without a Matomo user counts as a recipient (the user may come).
     *
     * @return int the number of shares deleted
     */
    public function deleteSharesWithoutRecipients(): int
    {
        $deleted = 0;
        foreach ($this->sharesWithoutRecipients() as $idShare) {
            if ($this->deleteShare($idShare, true)) {
                $deleted++;
            }
        }

        return $deleted;
    }

    /** @return int[] the ids of the shares with a list of logins that has no login left (not those for a website's users) */
    private function sharesWithoutRecipients(): array
    {
        $shares = Db::fetchAll(sprintf(
            'SELECT s.* FROM `%s` s WHERE s.`share_to_all` = 0
             AND NOT EXISTS (SELECT 1 FROM `%s` t WHERE t.`idshare` = s.`idshare`)',
            $this->sharePrefixed,
            $this->targetPrefixed
        ));

        return array_map('intval', array_column(array_filter($shares, static function ($share): bool {
            return self::siteOf($share) === 0;
        }), 'idshare'));
    }

    /**
     * Delete the shares for the users of websites that no longer exist, all of them or those of one website. Their copies
     * stay as ordinary dashboards.
     *
     * @param int $idSite the website that was deleted; 0: look for all
     * @return int the number of shares deleted
     */
    public function deleteSharesOfDeletedWebsites(int $idSite = 0): int
    {
        $sites = array();
        foreach (Db::fetchAll(sprintf('SELECT * FROM `%s`', $this->sharePrefixed)) as $share) {
            if (self::siteOf($share) > 0 && ($idSite === 0 || self::siteOf($share) === $idSite)) {
                $sites[(int) $share['idshare']] = self::siteOf($share);
            }
        }
        $existing = $idSite === 0 ? $this->siteNames($sites) : array();
        $deleted = 0;
        foreach ($sites as $idShare => $site) {
            $stillOfSite = static function (array $share) use ($site): bool {
                return self::siteOf($share) === $site;
            };
            if (!isset($existing[$site]) && $this->deleteShare($idShare, false, $stillOfSite)) {
                $deleted++;
            }
        }

        return $deleted;
    }

    /**
     * Remove shares owned by, target rows referencing, and subscriptions of a deleted user, then the shares that have no
     * recipient left. $login is the login as the deletion named it (Matomo passes the caller's spelling, after the user
     * row is gone), so rows are looked up in every case of it. A row found that way goes when
     * LoginMatch::goesWithDeletedUser() says it belongs to that user or to no user; rows of another existing user stay.
     */
    public function deleteAllForUser($login)
    {
        $login = (string) $login;
        $resolved = array();
        $canonical = function (string $candidate) use (&$resolved): string {
            if (!array_key_exists($candidate, $resolved)) {
                $resolved[$candidate] = (string) ($this->canonicalLogin)($candidate);
            }

            return $resolved[$candidate];
        };
        $stored = $canonical($login);
        $goes = static function (string $rowLogin) use ($login, $stored, $canonical): bool {
            return LoginMatch::goesWithDeletedUser($rowLogin, $login, $stored, $canonical);
        };

        $owned = Db::fetchAll(
            sprintf('SELECT `idshare`, `owner_login`, `iddashboard` FROM `%s` WHERE ' . self::loginOrAnyCase('owner_login'), $this->sharePrefixed),
            array($login, $login)
        );
        foreach ($owned as $row) {
            if ($goes((string) $row['owner_login'])) {
                $this->deleteShareAsRead($row);
            }
        }

        $targets = Db::fetchAll(
            sprintf('SELECT `idshare`, `target_login` FROM `%s` WHERE ' . self::loginOrAnyCase('target_login'), $this->targetPrefixed),
            array($login, $login)
        );
        $this->deleteByStoredLogin($this->targetPrefixed, 'target_login', 'idshare', array_filter($targets, static function ($row) use ($goes) {
            return $goes((string) $row['target_login']);
        }));

        $links = Db::fetchAll(
            sprintf('SELECT `subscriber_login`, `iddashboard` FROM `%s` WHERE ' . self::loginOrAnyCase('subscriber_login'), $this->linkPrefixed),
            array($login, $login)
        );
        $this->deleteByStoredLogin($this->linkPrefixed, 'subscriber_login', 'iddashboard', array_filter($links, static function ($row) use ($goes) {
            return $goes((string) $row['subscriber_login']);
        }));

        if ($targets) {
            $this->deleteSharesWithoutRecipients();
        }
    }

    /**
     * Delete the given rows, each by the login stored in it plus its id. The login and the id are the primary key, and
     * under any collation a key matches at most one row (a table without the binary collation cannot hold two logins it
     * compares as equal under one id), so exactly the given rows go.
     *
     * @param array<array<string,mixed>> $rows
     */
    private function deleteByStoredLogin($table, $loginColumn, $idColumn, array $rows)
    {
        $idsByLogin = array();
        foreach ($rows as $row) {
            $idsByLogin[(string) $row[$loginColumn]][] = (int) $row[$idColumn];
        }
        foreach ($idsByLogin as $stored => $ids) {
            Db::query(
                sprintf('DELETE FROM `%s` WHERE `%s` = ? AND `%s` IN (%s)', $table, $loginColumn, $idColumn,
                    implode(',', array_fill(0, count($ids), '?'))),
                array_merge(array((string) $stored), $ids)
            );
        }
    }

    /**
     * A condition that finds a login in every case (bound twice): the login columns compare exactly once the update has
     * given them the binary collation, while targets keep the case the owner typed and deletions name the login as the
     * caller spelled it. LoginMatch decides which of the rows found belong to the user.
     */
    private static function loginOrAnyCase($column)
    {
        return sprintf('(`%1$s` = ? OR LOWER(`%1$s`) = LOWER(?))', $column);
    }

    /** The stored spelling of a Matomo user's login, or $login itself when Matomo knows no such user. */
    public function storedLogin($login)
    {
        $stored = (string) ($this->canonicalLogin)((string) $login);

        return $stored !== '' ? $stored : (string) $login;
    }
}
