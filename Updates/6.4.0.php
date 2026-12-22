<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\FeinwerkDashboardSharing;

use Piwik\Plugins\FeinwerkDashboardSharing\Dao\Sharing;
use Piwik\Updater;
use Piwik\Updater\Migration\Factory as MigrationFactory;
use Piwik\Updates as PiwikUpdates;

/**
 * Adds the website whose users a dashboard is shared with to the table of the shares (0: a share for everyone or for a
 * list of logins, as all existing ones are). Checks first: nothing to do (and no migration shown) when the column is
 * there or the table does not exist. A small table of the plugin's own, so no major update. The 5.x line has the same
 * change as Updates/5.7.0.php.
 */
class Updates_6_4_0 extends PiwikUpdates
{
    /** @var MigrationFactory */
    private $migration;

    public function __construct(MigrationFactory $factory)
    {
        $this->migration = $factory;
    }

    public function getMigrations(Updater $updater)
    {
        if (!(new Sharing())->lacksSiteColumn()) {
            return array();
        }

        return array($this->migration->db->addColumn('shared_dashboard', 'idsite', Sharing::SITE_COLUMN_TYPE, 'share_to_all'));
    }

    public function doUpdate(Updater $updater)
    {
        $updater->executeMigrations(__FILE__, $this->getMigrations($updater));
    }
}
