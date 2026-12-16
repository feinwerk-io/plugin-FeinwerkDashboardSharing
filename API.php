<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\FeinwerkDashboardSharing;

use Piwik\Piwik;
use Piwik\Plugins\Dashboard\Model as DashboardModel;
use Piwik\Plugins\UsersManager\API as UsersManagerAPI;
use Piwik\Plugins\FeinwerkDashboardSharing\Dao\Sharing;
use Piwik\Plugins\FeinwerkDashboardSharing\Exception\InvalidRequestException;
use Piwik\Plugins\FeinwerkDashboardSharing\Exception\NotFoundException;
use Piwik\Plugins\FeinwerkDashboardSharing\LoginMatch;

/**
 * FeinwerkDashboardSharing API: sharing of dashboards as auto-synced subscriptions.
 *
 * @method static API getInstance()
 */
class API extends \Piwik\Plugin\API
{
    /** The most recipients one share may name (shareDashboard, getSharePreview). */
    const MAX_TARGETS = 500;

    /** @var Sharing */
    private $sharing;
    /** @var SharingService */
    private $sharingService;
    /** @var DashboardModel */
    private $dashboardModel;
    /** @var ShareAccess|null created on first use */
    private $shareAccess;

    public function __construct(
        ?Sharing $sharing = null,
        ?SharingService $sharingService = null,
        ?DashboardModel $dashboardModel = null,
        ?ShareAccess $shareAccess = null
    ) {
        $this->sharing = $sharing ?: new Sharing();
        $this->sharingService = $sharingService ?: new SharingService();
        $this->dashboardModel = $dashboardModel ?: new DashboardModel();
        $this->shareAccess = $shareAccess;
    }

    /**
     * Share one of your dashboards with other users, or change its share: a dashboard has one share, so calling this
     * again for the same dashboard updates that share (name and recipients) instead of adding a second one. Recipients
     * find it with getAvailableShares() and take a synced read-only copy with subscribeToShare(). Subscribers who are no
     * longer among the recipients after an update stop receiving updates; their copy stays as an ordinary dashboard.
     * getSharePreview() tells how many that would be, without changing anything.
     *
     * Target logins are stored as typed and not checked against existing users (checking would let any user find out
     * which logins exist); a login that belongs to nobody matches nobody. A recipient also needs view access to at least
     * one website the owner can see.
     *
     * @unsanitized
     * @param int $idDashboard id of one of your dashboards (Dashboard.getDashboards); 404 if it is not yours, 400 if it
     *                         is a synced copy of someone else's dashboard (getMyLinkedDashboards)
     * @param string $name the name subscribers see for their copy; trimmed, at most 100 characters, empty becomes
     *                     'Shared dashboard'; stored as entered and always output as text. Renaming a share renames
     *                     the copies that still carry its former name, unless a subscriber has another dashboard of
     *                     the new name; a name a subscriber gave their copy stays
     * @param string|array $targetLogins recipients: logins separated by commas (or an array of logins); spaces around a
     *                                   login are removed, a login named twice counts once; at most 500 (400 above);
     *                                   ignored when $shareToAll is true. Default ''
     * @param bool $shareToAll true (1) shares with every user who has a website in common with you, false (0, default)
     *                         only with $targetLogins; false with no target login answers 400
     * @return int the id of the share that was created or updated (idshare)
     */
    public function shareDashboard(int $idDashboard, string $name, $targetLogins = '', bool $shareToAll = false): int
    {
        $login = $this->checkAndGetLogin();
        $this->checkDashboardOwnedBy($login, $idDashboard);
        $this->checkNotACopy($login, $idDashboard);
        $targets = $this->targetsOf($targetLogins, $shareToAll);
        $name = $this->shareName($name);
        if ($idDashboard === 1) {
            // a user who never changed their dashboard has only Matomo's default, not stored yet: store it, so the share
            // has a source (only once the request is valid: a refused one changes nothing)
            $this->sharingService->storeDefaultDashboardIfNone($login);
        }

        $existing = $this->shareOfDashboard($login, $idDashboard);
        if ($existing) {
            $this->sharing->updateShare((int) $existing['idshare'], $name, $shareToAll, $shareToAll ? array() : $targets);
            if (isset($existing['name']) && (string) $existing['name'] !== $name) {
                $this->renameCopiesOf((int) $existing['idshare'], (string) $existing['name'], $name);
            }
            return (int) $existing['idshare'];
        }

        return $this->sharing->createShare($login, $idDashboard, $name, $shareToAll, $shareToAll ? array() : $targets, date('Y-m-d H:i:s'));
    }

    /**
     * The share of one of your dashboards, the one that shareDashboard() would update; use it to show or change the
     * current recipients. A dashboard that is not shared answers with idshare null and empty values.
     *
     * @param int $idDashboard id of one of your dashboards (Dashboard.getDashboards); 404 if it is not yours
     * @return array{idshare:int|null, iddashboard:int, name:string, share_to_all:int, targets:string[], subscribers:int}
     *         idshare: the share's id, null when the dashboard is not shared; share_to_all: 1 shared with everyone,
     *         0 only with targets; targets: the recipients' logins as you typed them; subscribers: how many users have
     *         a synced copy of it
     */
    public function getShareOfDashboard(int $idDashboard): array
    {
        $login = $this->checkAndGetLogin();
        $this->checkDashboardOwnedBy($login, $idDashboard);

        $share = $this->shareOfDashboard($login, $idDashboard);
        if (!$share) {
            return array('idshare' => null, 'iddashboard' => $idDashboard, 'name' => '', 'share_to_all' => 0, 'targets' => array(), 'subscribers' => 0);
        }

        return array(
            'idshare'      => (int) $share['idshare'],
            'iddashboard'  => $idDashboard,
            'name'         => (string) $share['name'],
            'share_to_all' => (int) $share['share_to_all'],
            'targets'      => array_values($this->sharing->getTargets($share['idshare'])),
            'subscribers'  => (int) $this->sharing->getSubscriberCount($share['idshare']),
        );
    }

    /**
     * What shareDashboard() would do with these recipients, without changing anything: whether it creates a share or
     * updates the existing one, and how many current subscribers would stop receiving updates. Takes the same input as
     * shareDashboard() and checks it the same way (the name does not matter here).
     *
     * @param int $idDashboard id of one of your dashboards (Dashboard.getDashboards); 404 if it is not yours
     * @param string|array $targetLogins recipients: logins separated by commas (or an array); ignored when $shareToAll.
     *                                   Default ''
     * @param bool $shareToAll true (1) every user with a website in common, false (0, default) only $targetLogins
     * losingUpdates counts only your own share's subscribers, so it can tell you whether a login is one of them; it says
     * nothing about other users.
     *
     * @return array{idshare:int|null, subscribers:int, losingUpdates:int} idshare: the share that would be updated,
     *         null when a new share would be created; subscribers: its current subscribers; losingUpdates: how many of
     *         them would stop receiving updates (their copy stays as an ordinary dashboard)
     */
    public function getSharePreview(int $idDashboard, $targetLogins = '', bool $shareToAll = false): array
    {
        $login = $this->checkAndGetLogin();
        $this->checkDashboardOwnedBy($login, $idDashboard);
        $this->checkNotACopy($login, $idDashboard);
        $targets = $this->targetsOf($targetLogins, $shareToAll);

        $share = $this->shareOfDashboard($login, $idDashboard);
        if (!$share) {
            return array('idshare' => null, 'subscribers' => 0, 'losingUpdates' => 0);
        }
        $idShare = (int) $share['idshare'];

        return array(
            'idshare'       => $idShare,
            'subscribers'   => (int) $this->sharing->getSubscriberCount($idShare),
            'losingUpdates' => count($this->sharing->getSubscribersLosingAccess($idShare, $shareToAll, $shareToAll ? array() : $targets)),
        );
    }

    /**
     * Stop sharing one of your shares. Its subscribers keep their copy, which no longer receives updates; nobody can
     * subscribe to it any more. getMyShares() shows beforehand how many subscribers a share has.
     *
     * @param int $idShare id of one of your shares (getMyShares); 404 if it is unknown or not yours
     * @return array{idshare:int, subscribers:int} idshare: the deleted share; subscribers: how many copies stopped
     *         receiving updates
     */
    public function unshareDashboard(int $idShare): array
    {
        $login = $this->checkAndGetLogin();
        $share = $this->sharing->getShare($idShare);
        if (!$share || !LoginMatch::isSame((string) $share['owner_login'], $login)) {
            // another user's share answers like an unknown one
            throw new NotFoundException(sprintf('idShare %d is not one of your shares. Your shares: FeinwerkDashboardSharing.getMyShares.', $idShare));
        }
        $subscribers = (int) $this->sharing->getSubscriberCount($idShare);
        $this->sharing->deleteShare($idShare);

        return array('idshare' => $idShare, 'subscribers' => $subscribers);
    }

    /**
     * Your shares, newest first. Shares whose dashboard you have removed are not listed (a daily task deletes them).
     *
     * Over the HTTP API Matomo returns at most 100 rows unless the request says otherwise: filter_limit=-1 returns all,
     * filter_limit and filter_offset page through them.
     *
     * @return array<array{idshare:int, iddashboard:int, name:string, share_to_all:int, targets:string[], subscribers:int, created:string|null}>
     *         iddashboard: your shared dashboard; share_to_all: 1 shared with everyone, 0 only with targets; targets:
     *         the recipients' logins as you typed them; subscribers: how many users have a synced copy; created: when
     *         the share was created (UTC, YYYY-MM-DD HH:MM:SS)
     */
    public function getMyShares(): array
    {
        $login = $this->checkAndGetLogin();
        $mine = array();
        foreach ($this->dashboardModel->getAllDashboardsForUser($login) as $dashboard) {
            $mine[(int) $dashboard['iddashboard']] = true;
        }
        // the dashboard is gone: not listed, and not deleted here (a read never writes)
        $shares = array_values(array_filter($this->sharing->getSharesByOwner($login) ?: array(), static function ($share) use ($mine) {
            return isset($mine[(int) $share['iddashboard']]);
        }));
        if (!$shares) {
            return array();
        }
        // details for all shares at once, not once per share
        $ids = array_map('intval', array_column($shares, 'idshare'));
        $targets = $this->sharing->getTargetsForShares($ids);
        $subscribers = $this->sharing->getSubscriberCounts($ids);

        $result = array();
        foreach ($shares as $share) {
            $id = (int) $share['idshare'];
            $result[] = array(
                'idshare'      => $id,
                'iddashboard'  => (int) $share['iddashboard'],
                'name'         => $share['name'],
                'share_to_all' => (int) $share['share_to_all'],
                'targets'      => isset($targets[$id]) ? $targets[$id] : array(),
                'subscribers'  => isset($subscribers[$id]) ? $subscribers[$id] : 0,
                'created'      => isset($share['ts_created']) ? (string) $share['ts_created'] : null,
            );
        }
        return $result;
    }

    /**
     * Shares of other users that you can subscribe to (shared with everyone or with you, from an owner with whom you
     * have a website in common), without those you already subscribed to. Newest first.
     *
     * Over the HTTP API Matomo returns at most 100 rows unless the request says otherwise: filter_limit=-1 returns all,
     * filter_limit and filter_offset page through them.
     *
     * @return array<array{idshare:int, owner:string, name:string, created:string|null}> idshare: pass it to
     *         subscribeToShare(); owner: the sharing user's login; name: the share's name; created: when it was shared
     *         (UTC, YYYY-MM-DD HH:MM:SS)
     */
    public function getAvailableShares(): array
    {
        $login = $this->checkAndGetLogin();
        $shares = array_values(array_filter($this->sharing->getSharesAvailableTo($login), function ($share) {
            return $this->shareAccess()->isVisibleToCurrentUser($share['owner_login']); // cached per owner
        }));
        if (!$shares) {
            return array();
        }
        // subscriptions and source dashboards for all shares at once, not once per share
        $subscribed = array_flip($this->sharing->getSubscribedShareIds($login));
        $live = array();
        foreach ($this->sharing->getDashboardKeysOf(array_values(array_unique(array_column($shares, 'owner_login')))) as $row) {
            // compared without case, as Matomo's own lookup of a dashboard by login does
            $live[mb_strtolower((string) $row['login']) . '|' . (int) $row['iddashboard']] = true;
        }

        $result = array();
        foreach ($shares as $share) {
            if (isset($subscribed[(int) $share['idshare']])) {
                continue;
            }
            // Skip shares whose source dashboard no longer exists (subscribing would fail anyway).
            // Not deleted here: the caller is not the owner.
            if (!isset($live[mb_strtolower((string) $share['owner_login']) . '|' . (int) $share['iddashboard']])) {
                continue;
            }
            $result[] = array(
                'idshare' => (int) $share['idshare'],
                'owner'   => $share['owner_login'],
                'name'    => $share['name'],
                'created' => isset($share['ts_created']) ? (string) $share['ts_created'] : null,
            );
        }
        return $result;
    }

    /**
     * Subscribe to a share: creates your synced read-only copy of the owner's dashboard, which is brought up to date
     * every time you open it. Subscribing again to the same share returns the same copy.
     *
     * @param int $idShare id of a share offered to you (getAvailableShares); 404 if it is unknown or not offered to you;
     *                     409 if a copy of it is already linked for another spelling of your login
     * @return int the id of your copy (idDashboard)
     */
    public function subscribeToShare(int $idShare): int
    {
        $login = $this->checkAndGetLogin();

        $available = false;
        foreach ($this->sharing->getSharesAvailableTo($login) as $share) {
            if ((int) $share['idshare'] === $idShare && $this->shareAccess()->isVisibleToCurrentUser($share['owner_login'])) {
                $available = true;
                break;
            }
        }
        if (!$available) {
            throw new NotFoundException(sprintf('Share not available: idShare %d is not offered to you. Shares offered to you: FeinwerkDashboardSharing.getAvailableShares.', $idShare));
        }
        return $this->sharingService->subscribe($idShare, $login);
    }

    /**
     * Unsubscribe from a share: your synced copy is deleted. A copy that earlier versions stored at id 1, your main
     * dashboard, is reset to Matomo's default dashboard instead. With dryRun nothing changes and the result tells
     * what would happen.
     *
     * @param int $idDashboard id of one of your synced copies (getMyLinkedDashboards); 404 if it is not one
     * @param bool $dryRun true (1): change nothing, only report; false (0, default): unsubscribe
     * @return array{iddashboard:int, action:string, dryRun:bool} action: 'delete' (the copy is deleted) or 'reset'
     *         (id 1 gets Matomo's default dashboard back); dryRun: whether nothing was changed
     */
    public function unsubscribe(int $idDashboard, bool $dryRun = false): array
    {
        $login = $this->checkAndGetLogin();
        if (!$this->sharing->getLink($login, $idDashboard)) {
            throw new NotFoundException(sprintf('idDashboard %d is not a synced copy of yours. Your synced copies: FeinwerkDashboardSharing.getMyLinkedDashboards.', $idDashboard));
        }
        $action = $idDashboard === 1 ? 'reset' : 'delete';
        if (!$dryRun) {
            $this->sharingService->unsubscribe($login, $idDashboard);
        }

        return array('iddashboard' => $idDashboard, 'action' => $action, 'dryRun' => $dryRun);
    }

    /**
     * Bring one of your synced copies up to date with the owner's dashboard now (the dashboard does this on its own
     * every time the copy is opened). Overwrites the copy's layout when the owner's has changed.
     *
     * @param int $idDashboard id of one of your synced copies (getMyLinkedDashboards); 404 if it is not one
     * @return array{synced:bool, changed:bool} synced: true if the copy was brought up to date; false if the copy, the
     *         share or the owner's dashboard is gone, or you no longer have a website in common with the owner (the copy
     *         stays as it was); changed: true when the copy's layout was rewritten, false when it already matched (the
     *         widgets' own settings may still have been updated)
     */
    public function syncLinkedDashboard(int $idDashboard): array
    {
        $login = $this->checkAndGetLogin();
        $link = $this->sharing->getLink($login, $idDashboard);
        if (!$link) {
            throw new NotFoundException(sprintf('idDashboard %d is not a synced copy of yours. Your synced copies: FeinwerkDashboardSharing.getMyLinkedDashboards.', $idDashboard));
        }
        $share = $this->sharing->getShare($link['idshare']);
        if ($share && !$this->shareAccess()->isVisibleToCurrentUser($share['owner_login'])) {
            return array('synced' => false, 'changed' => false); // no website in common with the owner any more: keep the copy
        }
        $changed = false;
        $synced = $this->sharingService->syncLink($login, $idDashboard, $changed);
        return array('synced' => $synced, 'changed' => $synced && $changed);
    }

    /**
     * Whether one of your dashboards is a synced read-only copy of someone else's share, and whose.
     *
     * @param int $idDashboard id of one of your dashboards
     * @return array{linked:bool, owner?:string} linked: true for a synced copy; owner (only when linked): the login of
     *         the user who shared it, '' when that share no longer exists (the copy then no longer changes)
     */
    public function getLinkInfo(int $idDashboard): array
    {
        $login = $this->checkAndGetLogin();
        $link = $this->sharing->getLink($login, $idDashboard);
        if (!$link) {
            return array('linked' => false);
        }
        $share = $this->sharing->getShare($link['idshare']);
        return array('linked' => true, 'owner' => $share ? $share['owner_login'] : '');
    }

    /**
     * Your synced read-only copies, with the login of the user each one comes from (the dashboard menu marks them).
     *
     * Over the HTTP API Matomo returns at most 100 rows unless the request says otherwise: filter_limit=-1 returns all,
     * filter_limit and filter_offset page through them.
     *
     * @return array<array{iddashboard:int, owner:string}> iddashboard: your copy; owner: the login of the user who
     *         shared it (a copy whose share no longer exists is not listed; getLinkInfo still knows it)
     */
    public function getMyLinkedDashboards(): array
    {
        return $this->sharing->getSubscribedDashboards($this->checkAndGetLogin());
    }

    /**
     * The ids of your dashboards that you share (the dashboard menu marks them). getMyShares() gives the details.
     *
     * Over the HTTP API Matomo returns at most 100 rows unless the request says otherwise: filter_limit=-1 returns all,
     * filter_limit and filter_offset page through them.
     *
     * @return int[] ids of your shared dashboards, ascending, each once
     */
    public function getMySharedDashboardIds(): array
    {
        $ids = array();
        foreach ($this->sharing->getSharesByOwner($this->checkAndGetLogin()) ?: array() as $share) {
            $ids[(int) $share['iddashboard']] = true;
        }
        $ids = array_keys($ids);
        sort($ids);

        return $ids;
    }

    /**
     * The logins you can pick as recipients in the share dialog: every other user, but only for users who may list
     * users (super users and admins, Matomo's UsersManager.getUsers). Everyone else gets an empty list and types the
     * recipients' logins instead; an empty list therefore does not mean that no other user exists.
     *
     * Over the HTTP API Matomo returns at most 100 rows unless the request says otherwise: filter_limit=-1 returns all,
     * filter_limit and filter_offset page through them.
     *
     * @return string[] logins, without your own and without 'anonymous'
     */
    public function getShareableUsers(): array
    {
        $login = $this->checkAndGetLogin();

        // Call the API class directly (a Request::processRequest sub-call mis-resolves the output
        // renderer in some contexts and returns nothing). getUsers() enforces the admin permission
        // itself, so a non-admin simply gets an empty list rather than an error.
        try {
            $users = UsersManagerAPI::getInstance()->getUsers();
        } catch (\Exception $e) {
            return array();
        }

        $result = array();
        foreach ($users as $user) {
            $u = $user['login'];
            if ($u !== $login && $u !== 'anonymous') {
                $result[] = $u;
            }
        }
        return $result;
    }

    /**
     * The dashboard's share that shareDashboard() updates: the newest one where earlier versions left several.
     *
     * @return array|null the share row
     */
    private function shareOfDashboard(string $login, int $idDashboard): ?array
    {
        foreach ($this->sharing->getSharesByOwner($login) ?: array() as $share) { // newest first
            if ((int) $share['iddashboard'] === $idDashboard) {
                return $share;
            }
        }

        return null;
    }

    /**
     * The recipients' logins, trimmed (Matomo 6 no longer trims request values), empty entries dropped; 400 when the
     * share would reach nobody.
     *
     * @param string|array $targetLogins
     * @return string[]
     */
    private function targetsOf($targetLogins, bool $shareToAll): array
    {
        if ($shareToAll) {
            return array(); // shared with everyone: the login list is ignored, as documented
        }
        $targets = is_array($targetLogins) ? $targetLogins : explode(',', (string) $targetLogins);
        $targets = array_values(array_unique(array_filter(array_map(function ($target) {
            return is_scalar($target) ? trim((string) $target) : '';
        }, $targets), static function (string $target): bool {
            return $target !== '';
        })));
        if (count($targets) > self::MAX_TARGETS) {
            throw new InvalidRequestException(sprintf('targetLogins: %d recipients, a share has at most %d. Share with everyone (shareToAll=1) or name fewer recipients.', count($targets), self::MAX_TARGETS));
        }
        foreach ($targets as $target) {
            if (mb_strlen($target) > 100) {
                throw new InvalidRequestException(sprintf('targetLogins: "%s..." is longer than a Matomo login can be (100 characters). Give logins separated by commas.', mb_substr($target, 0, 30)));
            }
        }
        if (empty($targets)) {
            throw new InvalidRequestException('A share needs at least one target user: targetLogins is empty. Give at least one login (comma-separated), or set shareToAll=1.');
        }

        return $targets;
    }

    /** The name becomes the subscribers' dashboard name, which Matomo stores with at most 100 characters. */
    private function shareName(string $name): string
    {
        $name = trim(mb_substr(trim($name), 0, SharingService::DASHBOARD_NAME_MAX_LENGTH));

        return $name === '' ? 'Shared dashboard' : $name;
    }

    private function shareAccess(): ShareAccess
    {
        if ($this->shareAccess === null) {
            $this->shareAccess = new ShareAccess();
        }
        return $this->shareAccess;
    }

    /** The signed-in user's login; anonymous users get Matomo's no-access error. */
    protected function checkAndGetLogin(): string
    {
        Piwik::checkUserIsNotAnonymous();
        return Piwik::getCurrentUserLogin();
    }

    /** The share is updated already: a failed rename of its copies is logged, and the copies keep their names. */
    private function renameCopiesOf(int $idShare, string $oldName, string $newName): void
    {
        try {
            $this->sharingService->renameCopies($idShare, $oldName, $newName);
        } catch (\Throwable $e) {
            try {
                \Piwik\Container\StaticContainer::get(\Piwik\Log\LoggerInterface::class)->warning('FeinwerkDashboardSharing: renaming the copies of share ' . $idShare . ' failed: ' . $e->getMessage());
            } catch (\Throwable $e2) {
                // no logger: nothing else to do
            }
        }
    }

    /** A synced copy is someone else's dashboard: it cannot be shared (400). */
    private function checkNotACopy(string $login, int $idDashboard): void
    {
        if ($this->sharing->getLink($login, $idDashboard)) {
            throw new InvalidRequestException(sprintf('idDashboard %d is a synced copy of someone else\'s dashboard and cannot be shared. Share one of your own dashboards (Dashboard.getDashboards without FeinwerkDashboardSharing.getMyLinkedDashboards).', $idDashboard));
        }
    }

    private function checkDashboardOwnedBy(string $login, int $idDashboard): void
    {
        if ($idDashboard === 1 && empty($this->dashboardModel->getAllDashboardsForUser($login))) {
            return; // Matomo's default dashboard, shown as id 1 until the user first changes it (not stored yet)
        }
        if (!$this->dashboardExists($login, $idDashboard)) {
            throw new NotFoundException(sprintf('Dashboard not found: idDashboard %d is not one of your dashboards. Your dashboards: Dashboard.getDashboards.', $idDashboard));
        }
    }

    /** True when $login has a stored dashboard with this id. */
    private function dashboardExists(string $login, int $idDashboard): bool
    {
        $rows = $this->dashboardModel->getLayoutForUser($login, $idDashboard);
        return !empty($rows);
    }
}
