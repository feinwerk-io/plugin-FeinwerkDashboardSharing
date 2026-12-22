<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\FeinwerkDashboardSharing;

use Piwik\Db;
use Piwik\Plugins\Dashboard\Model as DashboardModel;
use Piwik\Plugins\FeinwerkDashboardSharing\Dao\Sharing;
use Piwik\Plugins\FeinwerkDashboardSharing\Exception\InvalidRequestException;
use Piwik\Plugins\FeinwerkDashboardSharing\Exception\NotFoundException;

/**
 * Subscribe/sync logic for shared dashboards. A subscription is a real dashboard owned by the
 * subscriber that mirrors a shared source: its layout AND per-widget overrides are overwritten
 * from the source on every sync, so the owner's changes propagate (read-only mirror).
 */
class SharingService
{
    /** Matomo's Dashboard plugin stores dashboard names with at most 100 characters (user_dashboard.name). */
    const DASHBOARD_NAME_MAX_LENGTH = 100;

    /** @var Sharing */
    private $sharing;
    /** @var DashboardModel */
    private $dashboardModel;
    /** @var ShareAccess|null */
    private $shareAccess;

    public function __construct(?Sharing $sharing = null, ?DashboardModel $dashboardModel = null, ?ShareAccess $shareAccess = null)
    {
        $this->shareAccess = $shareAccess;
        $this->sharing = $sharing ?: new Sharing();
        $this->dashboardModel = $dashboardModel ?: new DashboardModel();
    }

    /**
     * Create a linked (auto-synced) dashboard for $subscriberLogin from a share.
     * @param int[]|null $idSites the websites the subscriber has access to (ShareAccess::mySites())
     * @return int the new dashboard id
     */
    public function subscribe($idShare, $subscriberLogin, ?array $idSites = array())
    {
        $share = $this->sharing->getShare($idShare);
        if (!$share) {
            throw new NotFoundException(sprintf('Share not found: idShare %d no longer exists. Shares offered to you: FeinwerkDashboardSharing.getAvailableShares.', $idShare));
        }

        // Idempotent: a double-click, retry or direct request must not create a second copy of the
        // same share; return the dashboard the subscriber already has for it.
        $existing = $this->existingCopy($idShare, $subscriberLogin);
        if ($existing !== null) {
            return $existing;
        }

        $layout = $this->ownerLayout($share['owner_login'], $share['iddashboard']);
        if ($layout === false) {
            throw new NotFoundException(sprintf('Shared dashboard not found: the dashboard of idShare %d no longer exists. Shares offered to you: FeinwerkDashboardSharing.getAvailableShares.', $idShare));
        }

        // Dashboard, overrides and link must appear together or not at all.
        $db = Db::get();
        $db->beginTransaction();
        try {
            // Two subscribes at once wait for each other here; the second one then finds the first one's copy, and a
            // share deleted or changed meanwhile gets no subscription it no longer offers.
            if (!$this->sharing->lockShare($idShare)) {
                throw new NotFoundException(sprintf('Share not found: idShare %d no longer exists. Shares offered to you: FeinwerkDashboardSharing.getAvailableShares.', $idShare));
            }
            // only read here: cleaning up a link whose copy is gone opens a transaction of its own (the daily task
            // removes such a link)
            $existing = $this->existingCopy($idShare, $subscriberLogin, false);
            if ($existing !== null) {
                $db->commit();
                return $existing;
            }
            if (!$this->isOfferedTo($idShare, $subscriberLogin, $idSites)) {
                throw new NotFoundException(sprintf('Share not available: idShare %d is not offered to you. Shares offered to you: FeinwerkDashboardSharing.getAvailableShares.', $idShare));
            }
            $this->storeDefaultDashboardIfNone($subscriberLogin);

            // Use a name that does not collide with the subscriber's existing dashboards, so a
            // same-named dashboard is never confused with / appears to overwrite an existing one.
            $name = $this->uniqueName($subscriberLogin, $share['name']);

            $newIdDashboard = $this->dashboardModel->createNewDashboardForUser($subscriberLogin, $name, $layout);
            // Per-widget overrides are owned by the optional FeinwerkDashboardSegment plugin; it observes this event.
            \Piwik\Piwik::postEvent('FeinwerkDashboardSharing.copyWidgetOverrides',
                array($share['owner_login'], $share['iddashboard'], $subscriberLogin, $newIdDashboard));
            $this->sharing->createLink($subscriberLogin, $newIdDashboard, $idShare);
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
        // The copy may have the id of a dashboard of the subscriber's that was removed while the plugin was not loaded:
        // its shares must not serve the copy. After the commit, as deleting a share opens a transaction of its own.
        $this->forgetSharesOf($subscriberLogin, (int) $newIdDashboard);

        return $newIdDashboard;
    }

    /**
     * The id of the subscriber's copy of this share, or null. With $cleanUp, a subscription whose copy is gone (removed
     * while the plugin was not loaded) is dropped, so subscribing again gives a new copy instead of the removed one's id.
     */
    private function existingCopy($idShare, $subscriberLogin, bool $cleanUp = true): ?int
    {
        $link = $this->sharing->getLinkForShare($idShare, $subscriberLogin);
        if (!$link) {
            return null;
        }
        if (!empty($this->dashboardModel->getLayoutForUser((string) $link['subscriber_login'], (int) $link['iddashboard']))) {
            return (int) $link['iddashboard'];
        }
        if ($cleanUp) {
            $this->forgetDashboard((string) $link['subscriber_login'], (int) $link['iddashboard']);
        }

        return null;
    }

    /** Whether the share is offered to $login (Sharing::getSharesAvailableTo()), not counting own shares. */
    private function isOfferedTo($idShare, $login, ?array $idSites): bool
    {
        foreach ($this->sharing->getSharesAvailableTo($login, $idSites) ?: array() as $share) {
            if ((int) $share['idshare'] === (int) $idShare) {
                return true;
            }
        }

        return false;
    }

    /**
     * Re-sync a subscriber's linked dashboard from its source (overwrites layout + overrides).
     * @param bool|null $changed set to true when the copy's layout was rewritten, false when it was already up to date
     * @return bool true if synced; false if the dashboard is not linked, the copy or the source is gone.
     */
    public function syncLink($subscriberLogin, $idDashboard, &$changed = null)
    {
        $changed = false;
        $link = $this->sharing->getLink($subscriberLogin, $idDashboard);
        if (!$link) {
            return false;
        }
        $copy = $this->sharing->getCopy($subscriberLogin, $idDashboard);
        if (!$copy) {
            // the copy was removed while the plugin was not loaded: its subscription goes too, or it would attach to
            // the next dashboard that gets this id
            $this->forgetDashboard($subscriberLogin, $idDashboard);
            return false;
        }
        $share = $this->sharing->getShare($link['idshare']);
        if (!$share) {
            return false; // share removed: keep the last synced copy as-is
        }
        $layout = $this->ownerLayout($share['owner_login'], $share['iddashboard']);
        if ($layout === false) {
            return false; // source dashboard deleted: keep the last synced copy
        }

        // An unchanged layout is not written again.
        $changed = !isset($copy['layout']) || $copy['layout'] !== $layout;
        if ($changed) {
            $this->dashboardModel->updateLayoutForUser($subscriberLogin, $idDashboard, $layout);
        }

        // The observer replaces the subscriber's overrides (delete, then copy from the source).
        \Piwik\Piwik::postEvent('FeinwerkDashboardSharing.copyWidgetOverrides',
            array($share['owner_login'], $share['iddashboard'], $subscriberLogin, $idDashboard));

        return true;
    }

    /**
     * After the owner renamed a share: each copy that still carries the share's former name (or the numbered form
     * uniqueName() gave it, "Team (2)") takes the new name, unless its subscriber has another dashboard of that name. A
     * name a subscriber gave the copy is theirs and stays. A subscriber who may no longer see the owner's shares (no
     * website in common, ShareAccess) keeps the former name, as their copy keeps its last state: the new name is not
     * theirs to know. One read each of the subscribers, their access and their dashboard names, and one write of all new
     * names (all or none).
     *
     * @param int $idSite the website whose users the share is for, 0: any other share
     */
    public function renameCopies($idShare, $oldName, $newName, string $ownerLogin, int $idSite = 0): void
    {
        $old = mb_substr((string) $oldName, 0, self::DASHBOARD_NAME_MAX_LENGTH);
        $wanted = mb_substr((string) $newName, 0, self::DASHBOARD_NAME_MAX_LENGTH);
        if ($wanted === '' || $wanted === $old) {
            return;
        }
        $links = $this->sharing->getSubscriberLinks($idShare) ?: array();
        if (!$links) {
            return;
        }
        $access = $this->shareAccess ?: new ShareAccess(null, $this->sharing);
        $maySee = array_flip($access->loginsWhoMaySee($ownerLogin, array_map('strval', array_column($links, 'subscriber_login')), $idSite));
        $links = array_filter($links, static function ($link) use ($maySee) {
            return isset($maySee[(string) $link['subscriber_login']]);
        });
        if (!$links) {
            return;
        }
        // Matomo finds a user's dashboards in any case of the login ("ALICE" for alice): so does this map
        $byLogin = array();
        foreach ($this->sharing->dashboardNamesOfLogins(array_column($links, 'subscriber_login')) as $login => $dashboards) {
            $key = mb_strtolower((string) $login);
            $byLogin[$key] = (isset($byLogin[$key]) ? $byLogin[$key] : array()) + $dashboards;
        }
        $renames = array();
        foreach ($links as $link) {
            $login = (string) $link['subscriber_login'];
            $id = (int) $link['iddashboard'];
            $theirs = isset($byLogin[mb_strtolower($login)]) ? $byLogin[mb_strtolower($login)] : array();
            if (!isset($theirs[$id]) || !$this->isNamedFor((string) $theirs[$id], $old)) {
                continue; // the copy is gone, or the subscriber named it
            }
            foreach ($theirs as $otherId => $name) {
                // Matomo stores the names of dashboards made through its API escaped ("R&amp;D")
                if ((int) $otherId !== $id && \Piwik\Common::unsanitizeInputValue((string) $name) === $wanted) {
                    continue 2;
                }
            }
            $renames[] = array($login, $id, $wanted);
        }
        if ($renames) {
            $this->sharing->renameDashboards($renames);
        }
    }

    /** Whether a copy's name is $shareName, or its numbered form as uniqueName() makes it (cut, then " (n)"). */
    private function isNamedFor(string $current, string $shareName): bool
    {
        if ($current === $shareName) {
            return true;
        }

        return preg_match('/^(.*) \((\d+)\)$/su', $current, $m)
            && $m[1] === mb_substr($shareName, 0, self::DASHBOARD_NAME_MAX_LENGTH - mb_strlen(' (' . $m[2] . ')'));
    }

    public function unsubscribe($subscriberLogin, $idDashboard)
    {
        if (!$this->sharing->getLink($subscriberLogin, $idDashboard)) {
            return;
        }
        $this->sharing->deleteLink($subscriberLogin, $idDashboard);
        \Piwik\Piwik::postEvent('FeinwerkDashboardSharing.deleteWidgetOverrides',
            array($subscriberLogin, $idDashboard));

        if ((int) $idDashboard === 1) {
            // Up to 1.0.2 a subscription could take id 1, the user's main dashboard, which Matomo expects to exist:
            // give the user Matomo's default dashboard back there instead of deleting it.
            list($name, $layout) = $this->defaultDashboard();
            $this->dashboardModel->updateLayoutForUser($subscriberLogin, 1, $layout);
            $this->dashboardModel->updateDashboardName($subscriberLogin, 1, $name);
            return;
        }
        $this->dashboardModel->deleteDashboardForUser($idDashboard, $subscriberLogin);
        // a share of the removed copy (possible through the API) goes as well
        $this->forgetSharesOf($subscriberLogin, $idDashboard);
    }

    /**
     * Clean up after one of $login's dashboards was removed outside this plugin (Matomo's "Remove dashboard"):
     * drop the subscription of a removed copy and the shares of a removed source. Matomo reuses the highest id for
     * the user's next dashboard, so a leftover row would attach to that new, unrelated dashboard.
     */
    public function forgetDashboard($login, $idDashboard)
    {
        if ($this->sharing->getLink($login, $idDashboard)) {
            $this->sharing->deleteLink($login, $idDashboard);
            \Piwik\Piwik::postEvent('FeinwerkDashboardSharing.deleteWidgetOverrides', array($login, $idDashboard));
        }
        $this->forgetSharesOf($login, $idDashboard);
    }

    /**
     * Give a share to another user: they get the shared dashboard with its widget settings, or go on with the copy they
     * already have, and the share keeps its recipients and subscribers. The former owner keeps their dashboard, which is
     * not shared any more.
     *
     * @param string $newOwner an existing user, as Matomo stores the login, who may own the share (API::handOverOf())
     * @return array{idshare:int|null, iddashboard:int} idshare: null when the new owner was the only recipient (the share
     *         has ended); iddashboard: the new owner's dashboard
     */
    public function handOver(int $idShare, string $newOwner): array
    {
        // before the new dashboard: it may get the id of a removed one, and what is left of that would attach to it
        $this->forgetRemovedDashboardsOf($newOwner);

        // dashboard, widget settings and share move together or not at all
        /** @var \Piwik\Db\AdapterInterface&\Zend_Db_Adapter_Abstract $db */
        $db = Db::get();
        $db->beginTransaction();
        try {
            $share = $this->sharing->lockShare($idShare) ? $this->sharing->getShare($idShare) : false;
            if ($share) {
                $this->checkMayOwn($share, $newOwner); // owner and website as they are now
            }
            $layout = $share ? $this->ownerLayout($share['owner_login'], $share['iddashboard']) : false;
            if ($layout === false) {
                throw new NotFoundException(sprintf('Share not found: idShare %d no longer exists. All shares: FeinwerkDashboardSharing.getAllShares.', $idShare));
            }
            $link = $this->sharing->getLinkForShare($idShare, $newOwner);
            if ($link) {
                $idDashboard = (int) $link['iddashboard'];
                $this->dashboardModel->updateLayoutForUser($newOwner, $idDashboard, $layout);
                $this->sharing->deleteLink($newOwner, $idDashboard);
            } else {
                $this->storeDefaultDashboardIfNone($newOwner);
                $idDashboard = (int) $this->dashboardModel->createNewDashboardForUser($newOwner, $this->uniqueName($newOwner, $share['name']), $layout);
            }
            \Piwik\Piwik::postEvent('FeinwerkDashboardSharing.copyWidgetOverrides',
                array($share['owner_login'], $share['iddashboard'], $newOwner, $idDashboard));
            $ends = $this->endsWith($share, $newOwner);
            $this->sharing->moveShare($idShare, $newOwner, $idDashboard);
            $this->sharing->removeTarget($idShare, $newOwner);
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
        if ($ends) {
            $ends = $this->sharing->deleteShare($idShare, true); // opens a transaction of its own
        }

        return array('idshare' => $ends ? null : $idShare, 'iddashboard' => $idDashboard);
    }

    /**
     * Whether this user may own the share: not its owner already, and with access to the website whose users it is for.
     *
     * @param array<string,mixed> $share a share row
     * @param string $newOwner an existing user, as Matomo stores the login
     */
    public function checkMayOwn(array $share, string $newOwner): void
    {
        $owner = (string) $share['owner_login'];
        if (LoginMatch::isSame($owner, $newOwner) || $this->sharing->loginOf($owner) === $newOwner) {
            throw new InvalidRequestException(sprintf('newOwnerLogin: "%s" owns this share already. Name another user.', $newOwner));
        }
        $idSite = Sharing::siteOf($share);
        if ($idSite > 0 && !$this->sharing->loginsWithAnySite(array($newOwner), array($idSite))) {
            throw new InvalidRequestException(sprintf('newOwnerLogin: "%s" has no access to the website %d whose users this dashboard is shared with. Give them access first or name another user.', $newOwner, $idSite));
        }
    }

    /**
     * Whether a share has nobody left to receive it once $newOwner owns it: they are the only one in its list.
     *
     * @param array<string,mixed> $share a share row
     */
    public function endsWith(array $share, string $newOwner): bool
    {
        return !(int) $share['share_to_all'] && Sharing::siteOf($share) === 0
            && !$this->sharing->targetsBesides((int) $share['idshare'], $newOwner);
    }

    /** Drop the subscriptions and shares left of dashboards of this user that were removed while the plugin was not loaded. */
    private function forgetRemovedDashboardsOf(string $login): void
    {
        // the dashboards last: a dashboard shared or imported between the reads then finds itself among them
        $ids = array_map('intval', array_column($this->sharing->getSharesByOwner($login) ?: array(), 'iddashboard'));
        foreach ($this->sharing->getCopiesOf($login) as $copies) {
            $ids = array_merge($ids, $copies);
        }
        $exists = $ids ? $this->dashboardKeysOf(array($login)) : array();
        foreach (array_unique($ids) as $idDashboard) {
            if (!isset($exists[mb_strtolower($login) . '|' . $idDashboard])) {
                $this->forgetDashboard($login, $idDashboard);
            }
        }
    }

    /** Delete $login's shares of the dashboard $idDashboard. */
    private function forgetSharesOf($login, $idDashboard): void
    {
        foreach ($this->sharing->getSharesByOwner($login) ?: array() as $share) {
            if ((int) $share['iddashboard'] === (int) $idDashboard) {
                $this->sharing->deleteShareAsRead($share);
            }
        }
    }

    /**
     * Delete the shares whose source dashboard no longer exists (removed while the plugin was inactive, or by any way
     * that bypassed Matomo's "Remove dashboard"; that one is handled at once by forgetDashboard()). Matomo reuses the
     * highest id for the owner's next dashboard, so such a share would otherwise serve that unrelated dashboard to its
     * subscribers. Runs as a daily task and on activation; reads such as getMyShares() only skip these shares.
     *
     * @return int the number of shares deleted
     */
    public function deleteSharesOfRemovedDashboards()
    {
        // two reads instead of one per share; logins compared without case, so a doubt keeps the share. Shares first:
        // a share made between the two reads then finds its dashboard in the second one.
        $shares = $this->sharing->getAllShares();
        if (!$shares) {
            return 0;
        }
        $exists = $this->dashboardKeysOf(array_column($shares, 'owner_login'));
        $deleted = 0;
        foreach ($shares as $share) {
            if (!isset($exists[mb_strtolower((string) $share['owner_login']) . '|' . (int) $share['iddashboard']])) {
                $deleted += (int) $this->sharing->deleteShareAsRead($share);
            }
        }

        return $deleted;
    }

    /**
     * Delete the subscriptions whose copy no longer exists (removed while the plugin was not loaded, or by any way that
     * bypassed Matomo's "Remove dashboard"). Matomo reuses the highest id for the user's next dashboard, which would
     * otherwise turn into a read-only copy and be overwritten from the share. Runs as a daily task and on activation.
     *
     * @return int the number of subscriptions deleted
     */
    public function deleteLinksOfRemovedCopies()
    {
        $links = $this->sharing->getAllLinks();
        if (!$links) {
            return 0;
        }
        $exists = $this->dashboardKeysOf(array_column($links, 'subscriber_login'));
        $deleted = 0;
        foreach ($links as $link) {
            if (!isset($exists[mb_strtolower((string) $link['subscriber_login']) . '|' . (int) $link['iddashboard']])) {
                $this->forgetDashboard((string) $link['subscriber_login'], (int) $link['iddashboard']);
                $deleted++;
            }
        }

        return $deleted;
    }

    /** @return array<string, true> "login|iddashboard" (login in lower case) of every dashboard of these users */
    private function dashboardKeysOf(array $logins): array
    {
        $exists = array();
        foreach ($this->sharing->getDashboardKeysOf($logins) as $row) {
            $exists[mb_strtolower((string) $row['login']) . '|' . (int) $row['iddashboard']] = true;
        }

        return $exists;
    }

    /**
     * A user who never changed their dashboard has only Matomo's built-in default (id 1, not stored), so a new dashboard
     * would get id 1 and take the place of the user's main dashboard. Store that default first, the way Matomo does on the
     * user's first change (default layout, name "Dashboard"), so a subscription gets an id of its own.
     */
    public function storeDefaultDashboardIfNone($login)
    {
        if (!empty($this->dashboardModel->getAllDashboardsForUser($login))) {
            return;
        }
        list($name, $layout) = $this->defaultDashboard();
        $this->dashboardModel->createNewDashboardForUser($login, $name, $layout);
    }

    /** @return array{0:string, 1:string} name and layout of Matomo's built-in default dashboard */
    protected function defaultDashboard()
    {
        return array(\Piwik\Piwik::translate('Dashboard_Dashboard'), (new \Piwik\Plugins\Dashboard\Dashboard())->getDefaultLayout());
    }

    /** The owner's layout, cleaned for the subscriber (see LayoutSanitizer), or false if the source is gone. */
    private function ownerLayout($ownerLogin, $ownerIdDashboard)
    {
        $rows = $this->dashboardModel->getLayoutForUser($ownerLogin, $ownerIdDashboard);
        if (empty($rows) || !isset($rows[0]['layout'])) {
            return false;
        }
        return (new LayoutSanitizer())->sanitize($rows[0]['layout']);
    }

    /** A dashboard name for $login that doesn't collide with their existing dashboards and fits Matomo's column. */
    protected function uniqueName($login, $desiredName)
    {
        $desiredName = mb_substr((string) $desiredName, 0, self::DASHBOARD_NAME_MAX_LENGTH);
        $existing = array();
        foreach ($this->dashboardModel->getAllDashboardsForUser($login) as $d) {
            if (isset($d['name'])) {
                $existing[$d['name']] = true;
            }
        }
        if (!isset($existing[$desiredName])) {
            return $desiredName;
        }
        $i = 2;
        do {
            $suffix = ' (' . $i++ . ')';
            $candidate = mb_substr($desiredName, 0, self::DASHBOARD_NAME_MAX_LENGTH - mb_strlen($suffix)) . $suffix;
        } while (isset($existing[$candidate]));
        return $candidate;
    }
}
