<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\FeinwerkDashboardSharing;

/**
 * Daily clean-up of rows that point at something gone: shares whose source dashboard was removed, subscriptions whose copy
 * was removed (both can happen while the plugin is not loaded, e.g. during an update of Matomo) and shares with a list of
 * logins that has no login left (earlier versions kept them when their last recipient was deleted). Reads never write;
 * these run here and on activation. Rows of deleted users go when Matomo deletes the user and on activation, not daily:
 * a share may name a login that has no user yet.
 */
class Tasks extends \Piwik\Plugin\Tasks
{
    public function schedule()
    {
        $this->daily('deleteSharesOfRemovedDashboards');
        $this->daily('deleteLinksOfRemovedCopies');
        $this->daily('deleteSharesWithoutRecipients');
        $this->daily('deleteSharesOfDeletedWebsites');
    }

    /** @return int the number of shares deleted */
    public function deleteSharesOfRemovedDashboards()
    {
        return (new SharingService())->deleteSharesOfRemovedDashboards();
    }

    /** @return int the number of subscriptions deleted */
    public function deleteLinksOfRemovedCopies()
    {
        return (new SharingService())->deleteLinksOfRemovedCopies();
    }

    /** @return int the number of shares deleted */
    public function deleteSharesWithoutRecipients()
    {
        return (new Dao\Sharing())->deleteSharesWithoutRecipients();
    }

    /** @return int the number of shares deleted */
    public function deleteSharesOfDeletedWebsites()
    {
        return (new Dao\Sharing())->deleteSharesOfDeletedWebsites();
    }
}
