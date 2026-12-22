<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\FeinwerkDashboardSharing;

use Piwik\Access;
use Piwik\Piwik;
use Piwik\Plugins\FeinwerkDashboardSharing\Dao\Sharing;
use Piwik\Plugins\UsersManager\Model as UsersModel;

/**
 * Who may see a share offered to them (to everyone, to a list of logins that names them, or to the users of a website):
 * super users always; everyone else only when they have at least one website in common with its owner (any access level),
 * and for the users of a website exactly this one. A share for the users of a website also needs an owner who has access
 * to it: without one it rests for everybody, super users included. So owner logins and share names never reach users of
 * other websites, who could not see those users in Matomo either.
 */
class ShareAccess
{
    /** @var UsersModel */
    private $users;

    /** @var Sharing|null */
    private $sharing;

    /** @var array<string, int[]|true> websites per owner login (true = super user), cached for the request */
    private $ownerSites = array();

    public function __construct(?UsersModel $users = null, ?Sharing $sharing = null)
    {
        $this->users = $users ?: new UsersModel();
        $this->sharing = $sharing;
    }

    /**
     * Those of these shares the current user may see, in the given order. The owners are read together, so the number of
     * reads does not grow with the shares.
     *
     * @param array<array<string,mixed>> $shares share rows (owner_login, idsite)
     * @return array<array<string,mixed>>
     */
    public function visibleShares(array $shares): array
    {
        if (!$shares) {
            return array();
        }
        $mySites = $this->mySites();
        if ($mySites === array()) {
            return array();
        }
        $owners = array();
        $siteOwners = array();
        $sites = array();
        foreach ($shares as $share) {
            $idSite = Sharing::siteOf($share);
            if ($idSite === 0) {
                $owners[] = (string) $share['owner_login'];
            } elseif ($mySites === null || in_array($idSite, $mySites, true)) {
                $siteOwners[] = (string) $share['owner_login'];
                $sites[$idSite] = $idSite;
            }
        }
        $inCommon = $owners && $mySites !== null ? array_flip($this->sharing()->loginsWithAnySite($owners, $mySites)) : array();
        $theirs = $siteOwners ? $this->sharing()->accessTo($siteOwners, $sites) : array();

        return array_values(array_filter($shares, static function ($share) use ($mySites, $inCommon, $theirs, $sites) {
            $owner = (string) $share['owner_login'];
            $idSite = Sharing::siteOf($share);
            if ($idSite === 0) {
                return $mySites === null || isset($inCommon[$owner]);
            }

            return isset($sites[$idSite], $theirs[$owner]) && ($theirs[$owner] === true || isset($theirs[$owner][$idSite]));
        }));
    }

    /** @return int[]|null the websites the current user has access to, null for a super user (all) */
    public function mySites(): ?array
    {
        return $this->currentUserIsSuperUser() ? null : array_values(array_map('intval', $this->currentUserSiteIds()));
    }

    /** @param array<string,mixed> $share a share row */
    public function isVisible(array $share): bool
    {
        return count($this->visibleShares(array($share))) === 1;
    }

    /**
     * The same rule for many other users at once: those of $logins who may see a share of $ownerLogin.
     *
     * @param string[] $logins
     * @param int $idSite the website whose users the share is for, 0: any other share
     * @return string[]
     */
    public function loginsWhoMaySee(string $ownerLogin, array $logins, int $idSite = 0): array
    {
        if (!$logins) {
            return array();
        }
        if ($idSite > 0) {
            if (!$this->sharing()->accessTo(array($ownerLogin), array($idSite))) {
                return array();
            }

            return $this->sharing()->loginsWithAnySite($logins, array($idSite));
        }
        $allowed = $this->sharing()->loginsWithAccess($logins, $this->ownerSiteIds($ownerLogin) === true ? null : $ownerLogin);

        return array_values(array_filter($logins, static function ($login) use ($allowed) {
            return isset($allowed[mb_strtolower((string) $login)]);
        }));
    }

    /** @return int[]|true the websites $login has any access to, or true for a super user */
    private function ownerSiteIds(string $login)
    {
        if (!array_key_exists($login, $this->ownerSites)) {
            $user = $this->users->getUser($login);
            if (empty($user)) {
                $sites = array();
            } elseif (!empty($user['superuser_access'])) {
                $sites = true;
            } else {
                $sites = array_map(function ($row) {
                    return (int) $row['site'];
                }, $this->users->getSitesAccessFromUser($login));
            }
            $this->ownerSites[$login] = $sites;
        }

        return $this->ownerSites[$login];
    }

    private function sharing(): Sharing
    {
        if ($this->sharing === null) {
            $this->sharing = new Sharing();
        }

        return $this->sharing;
    }

    protected function currentUserIsSuperUser(): bool
    {
        return Piwik::hasUserSuperUserAccess();
    }

    /** @return int[] */
    protected function currentUserSiteIds(): array
    {
        return Access::getInstance()->getSitesIdWithAtLeastViewAccess();
    }
}
