<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\FeinwerkDashboardSharing;

/**
 * Daily clean-up of shares whose source dashboard is gone (SharingService::deleteSharesOfRemovedDashboards()). Until
 * 6.0.0 / 5.3.0 getMyShares() did this as a side effect of listing; a read no longer writes.
 */
class Tasks extends \Piwik\Plugin\Tasks
{
    public function schedule()
    {
        $this->daily('deleteSharesOfRemovedDashboards');
    }

    /** @return int the number of shares deleted */
    public function deleteSharesOfRemovedDashboards()
    {
        return (new SharingService())->deleteSharesOfRemovedDashboards();
    }
}
