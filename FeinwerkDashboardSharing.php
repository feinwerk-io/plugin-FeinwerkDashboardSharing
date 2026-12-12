<?php
/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\FeinwerkDashboardSharing;

use Piwik\Common;
use Piwik\Option;
use Piwik\Piwik;

class FeinwerkDashboardSharing extends \Piwik\Plugin
{
    /** options of the feedback question that 5.0.0 and 6.0.0-beta.1 had; only cleaned up now */
    private const FEEDBACK_OPTION_PREFIX = 'fwsh_feedback.';

    public function registerEvents()
    {
        return array(
            'AssetManager.getJavaScriptFiles'        => 'getJsFiles',
            'AssetManager.getStylesheetFiles'        => 'getStylesheetFiles',
            'Translate.getClientSideTranslationKeys' => 'getClientSideTranslationKeys',
            'Db.getTablesInstalled'                  => 'getTablesInstalled',
            'UsersManager.deleteUser'                => 'deleteUser',
            'API.Dashboard.removeDashboard.end'      => 'onDashboardRemoved',
            // after Matomo's own segment selector, which uses the same event
            'Template.nextToCalendar'                => array('function' => 'renderTopControlSlot', 'after' => true),
        );
    }

    /**
     * A place in Matomo's bar at the top (website, date, segment, Manage Dashboard), after the segment selector. While an
     * editable dashboard is shown, the script puts the share buttons into it; elsewhere it stays empty (display: contents,
     * so it takes no room). Where the bar is missing, the script puts the buttons above the widgets instead.
     */
    public function renderTopControlSlot(&$out)
    {
        $out .= '<div id="fwsh-topcontrol-slot" class="fwsh-topControlSlot"></div>';
    }

    /**
     * Matomo's "Remove dashboard" goes through the API (Dashboard.removeDashboard); forget the shares and the
     * subscription of the removed dashboard. Fired only after the removal succeeded.
     */
    public function onDashboardRemoved(&$returnedValue, $extraInfo)
    {
        $params = isset($extraInfo['parameters']) && is_array($extraInfo['parameters']) ? $extraInfo['parameters'] : array();
        $idDashboard = isset($params['idDashboard']) ? (int) $params['idDashboard'] : 0;
        $login = !empty($params['login']) ? (string) $params['login'] : Piwik::getCurrentUserLogin();
        if ($idDashboard <= 0 || $login === '' || $login === 'anonymous') {
            return;
        }
        // A super user may name the user in another spelling ("ALICE"); Matomo found the dashboard by its own collation,
        // the plugin compares exactly: use the stored spelling of that user.
        $login = (new Dao\Sharing())->storedLogin($login);
        (new SharingService())->forgetDashboard($login, $idDashboard);
    }

    public function getJsFiles(&$jsFiles)
    {
        // the top-bar fit shared with FeinwerkDashboardSegment (byte-identical copy); before the plugin's script
        $jsFiles[] = 'plugins/FeinwerkDashboardSharing/javascripts/fwtopbar.js';
        $jsFiles[] = 'plugins/FeinwerkDashboardSharing/javascripts/dashboardSharing.js';
        // kit: the connector installer page (busy button)
        $jsFiles[] = 'plugins/FeinwerkDashboardSharing/javascripts/connectorinstaller.js';
    }

    public function getStylesheetFiles(&$stylesheets)
    {
        $stylesheets[] = 'plugins/FeinwerkDashboardSharing/stylesheets/dashboardSharing.less';
        // the dialog's main action in a colour with enough contrast (plain CSS with color-mix())
        $stylesheets[] = 'plugins/FeinwerkDashboardSharing/stylesheets/primaryButton.css';
        // kit: the connector installer page (steps, password note)
        $stylesheets[] = 'plugins/FeinwerkDashboardSharing/stylesheets/connectorinstaller.css';
    }

    public function getClientSideTranslationKeys(&$keys)
    {
        $keys[] = 'FeinwerkDashboardSharing_ShareDashboard';
        $keys[] = 'FeinwerkDashboardSharing_SharedDashboards';
        $keys[] = 'FeinwerkDashboardSharing_ShareButton';
        $keys[] = 'FeinwerkDashboardSharing_ShareButtonTooltip';
        $keys[] = 'FeinwerkDashboardSharing_ImportButton';
        $keys[] = 'FeinwerkDashboardSharing_ImportButtonTooltip';
        $keys[] = 'FeinwerkDashboardSharing_ShareName';
        $keys[] = 'FeinwerkDashboardSharing_SubscribedDone';
        $keys[] = 'FeinwerkDashboardSharing_ImportIntro';
        $keys[] = 'FeinwerkDashboardSharing_SharedBy';
        $keys[] = 'FeinwerkDashboardSharing_UnshareConfirmNoSubscribers';
        $keys[] = 'FeinwerkDashboardSharing_ShareStatusWith';
        $keys[] = 'FeinwerkDashboardSharing_ShareStatusAll';
        $keys[] = 'FeinwerkDashboardSharing_OtherShares';
        $keys[] = 'FeinwerkDashboardSharing_ShareStopped';
        $keys[] = 'FeinwerkDashboardSharing_ShareAlreadyShared';
        $keys[] = 'FeinwerkDashboardSharing_UpdateShareSubmit';
        $keys[] = 'FeinwerkDashboardSharing_ShareSaved';
        $keys[] = 'FeinwerkDashboardSharing_ShareUpdated';
        $keys[] = 'FeinwerkDashboardSharing_ShareUpdateLosing';
        $keys[] = 'FeinwerkDashboardSharing_ShareWhoTitle';
        $keys[] = 'FeinwerkDashboardSharing_ShareToAll';
        $keys[] = 'FeinwerkDashboardSharing_ShareSpecificUsers';
        $keys[] = 'FeinwerkDashboardSharing_ShareEnterLogins';
        $keys[] = 'FeinwerkDashboardSharing_ShareUsersAdminOnly';
        $keys[] = 'FeinwerkDashboardSharing_ShareSubmit';
        $keys[] = 'FeinwerkDashboardSharing_Cancel';
        $keys[] = 'FeinwerkDashboardSharing_Close';
        $keys[] = 'FeinwerkDashboardSharing_Unshare';
        $keys[] = 'FeinwerkDashboardSharing_Subscribe';
        $keys[] = 'FeinwerkDashboardSharing_Unsubscribe';
        $keys[] = 'FeinwerkDashboardSharing_Subscribers';
        $keys[] = 'FeinwerkDashboardSharing_NoAvailableShares';
        $keys[] = 'FeinwerkDashboardSharing_SyncedBadge';
        $keys[] = 'FeinwerkDashboardSharing_SyncedNotice';
        $keys[] = 'FeinwerkDashboardSharing_ShareToAllLabel';
        $keys[] = 'FeinwerkDashboardSharing_ShareError';
        $keys[] = 'FeinwerkDashboardSharing_DefaultShareName';
        $keys[] = 'FeinwerkDashboardSharing_UnshareConfirm';
        $keys[] = 'FeinwerkDashboardSharing_UnsubscribeConfirm';
        $keys[] = 'FeinwerkDashboardSharing_UnsubscribeConfirmButton';
        $keys[] = 'FeinwerkDashboardSharing_ShareNeedsTarget';
        $keys[] = 'FeinwerkDashboardSharing_ErrorDashboardGone';
        $keys[] = 'FeinwerkDashboardSharing_ErrorShareGone';
        $keys[] = 'FeinwerkDashboardSharing_ErrorConflict';
    }

    public function getTablesInstalled(&$allTablesInstalled)
    {
        $allTablesInstalled[] = Common::prefixTable('shared_dashboard');
        $allTablesInstalled[] = Common::prefixTable('shared_dashboard_target');
        $allTablesInstalled[] = Common::prefixTable('shared_dashboard_link');
    }

    public function install()
    {
        (new Dao\Sharing())->install();
    }

    /**
     * Users deleted while the plugin was inactive left their rows behind: remove them before they can match a new user.
     * Dashboards removed meanwhile left their shares: remove those before the ids are reused (also a daily task).
     */
    public function activate()
    {
        try {
            (new Dao\Sharing())->deleteRowsOfDeletedUsers();
        } catch (\Exception $e) {
            // A failed cleanup must not keep the plugin from being activated.
            \Piwik\Log::warning('FeinwerkDashboardSharing: removing rows of deleted users failed: ' . $e->getMessage());
        }
        try {
            (new SharingService())->deleteSharesOfRemovedDashboards();
        } catch (\Exception $e) {
            \Piwik\Log::warning('FeinwerkDashboardSharing: removing shares of removed dashboards failed: ' . $e->getMessage());
        }
    }

    public function uninstall()
    {
        (new Dao\Sharing())->uninstall();
        // the throttles of the feedback question that 5.0.0 and 6.0.0-beta.1 had (removed again)
        Option::deleteLike(str_replace('_', '\\_', self::FEEDBACK_OPTION_PREFIX) . '%');
    }

    public function deleteUser($userLogin)
    {
        (new Dao\Sharing())->deleteAllForUser($userLogin);
        // the user's throttles of that former feedback question ("_" is a LIKE wildcard; the login was stored as md5)
        Option::deleteLike(str_replace('_', '\\_', self::FEEDBACK_OPTION_PREFIX . md5((string) $userLogin) . '.') . '%');
    }
}
