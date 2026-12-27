<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\FeinwerkDashboardSharing;

use Piwik\Menu\MenuAdmin;
use Piwik\Piwik;
use Piwik\Plugins\FeinwerkDashboardSharing\ConnectorInstaller\ConnectorInstaller;

/**
 * Admin menu: the shared dashboards of all users (super users), and the Feinwerk Connector installer. Everything else
 * happens on the dashboard.
 */
class Menu extends \Piwik\Plugin\Menu
{
    public function configureAdminMenu(MenuAdmin $menu)
    {
        if (Piwik::hasUserSuperUserAccess()) {
            $menu->addSystemItem('FeinwerkDashboardSharing_AdminMenu', $this->urlForAction('sharedDashboards'), 17); // after Users
        }
        $this->addConnectorInstaller($menu);
    }

    /**
     * Kit: "Feinwerk Plugins" > "Feinwerk Connector installieren" (or "aktivieren") for super users while the connector
     * is not active, once across all Feinwerk plugins, for the newest page (ConnectorInstaller::claim()). The connector's own entries take the
     * same section once it is active. Never breaks the menu.
     */
    private function addConnectorInstaller(MenuAdmin $menu): void
    {
        try {
            $env = ConnectorInstaller::environment();
            if (ConnectorInstaller::decide($env) === ConnectorInstaller::HIDDEN) {
                return;
            }
            $older = ConnectorInstaller::claim();
            if ($older === null) {
                return;
            }
            if ($older !== '') {
                $menu->remove($older . '_ConnectorInstallerSection');
            }
            // the icon of the connector's own section. Matomo applies a section icon only when the section itself is
            // added as an entry (as PrivacyManager does): without it the left menu shows its default arrow.
            $menu->registerMenuIcon('FeinwerkDashboardSharing_ConnectorInstallerSection', 'icon-marketplace');
            $menu->addItem('FeinwerkDashboardSharing_ConnectorInstallerSection', null, [], 1);
            $menu->addItem(
                'FeinwerkDashboardSharing_ConnectorInstallerSection',
                ConnectorInstaller::usableFiles($env)
                    ? 'FeinwerkDashboardSharing_ConnectorInstallerMenuActivate'
                    : 'FeinwerkDashboardSharing_ConnectorInstallerMenu',
                $this->urlForAction('connectorInstaller'),
                1
            );
        } catch (\Throwable $e) {
            // an installer entry never breaks Matomo's menu
        }
    }
}
