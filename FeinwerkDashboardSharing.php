<?php
/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\FeinwerkDashboardSharing;

use Piwik\Common;
use Piwik\Container\StaticContainer;
use Piwik\Log\LoggerInterface;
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
            'SitesManager.deleteSite.end'            => 'onSiteDeleted',
            'API.Dashboard.removeDashboard.end'      => 'onDashboardRemoved',
            'API.Dashboard.createNewDashboardForUser.end' => 'onDashboardCreated',
            'API.Dashboard.copyDashboardToUser.end'  => 'onDashboardCopied',
            // after Matomo's own segment selector, which uses the same event
            'Template.nextToCalendar'                => array('function' => 'renderTopControlSlot', 'after' => true),
        );
    }

    /**
     * A place in Matomo's bar at the top (website, date, segment, Manage Dashboard), after the segment selector. While a
     * dashboard of the user's own or a synced copy is shown, the script puts its buttons into it; elsewhere it stays
     * empty (display: contents, so it takes no room). After a recipient's link it also tells the script which share to
     * open the import dialog for.
     */
    public function renderTopControlSlot(&$out)
    {
        $idShare = LinkedShare::take();
        $out .= '<div id="fwsh-topcontrol-slot" class="fwsh-topControlSlot"' . ($idShare > 0 ? ' data-fwsh-share="' . $idShare . '"' : '') . '></div>';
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
        $this->forgetDashboardOf($login, $idDashboard);
    }

    /**
     * A new dashboard can take the id of a copy or a shared dashboard that was removed while the plugin was not loaded
     * (Matomo reuses the highest id): whatever this plugin still knows under that id is not this dashboard. Fired after
     * Matomo has created it.
     */
    public function onDashboardCreated(&$returnedValue, $extraInfo)
    {
        $params = isset($extraInfo['parameters']) && is_array($extraInfo['parameters']) ? $extraInfo['parameters'] : array();
        $this->forgetDashboardOf(isset($params['login']) ? (string) $params['login'] : '', (int) $returnedValue);
    }

    /** The same for a dashboard copied to another user (Manage Dashboard, "Copy dashboard to user"). */
    public function onDashboardCopied(&$returnedValue, $extraInfo)
    {
        $params = isset($extraInfo['parameters']) && is_array($extraInfo['parameters']) ? $extraInfo['parameters'] : array();
        $this->forgetDashboardOf(isset($params['copyToUser']) ? (string) $params['copyToUser'] : '', (int) $returnedValue);
    }

    /**
     * Forget the share and the subscription of one dashboard. Never throws into Matomo's request: the dashboard change
     * itself has already happened. A failure (a database error) is logged; after a removal the daily clean-up catches
     * what is left, after a create or copy a leftover subscription stays on the new dashboard.
     */
    private function forgetDashboardOf(string $login, int $idDashboard): void
    {
        if ($idDashboard <= 0 || $login === '' || $login === 'anonymous') {
            return;
        }
        try {
            // A super user may name the user in another spelling ("ALICE"); Matomo found the dashboard by its own
            // collation, the plugin compares exactly: use the stored spelling of that user.
            $login = (new Dao\Sharing())->storedLogin($login);
            (new SharingService())->forgetDashboard($login, $idDashboard);
        } catch (\Throwable $e) {
            $this->logWarning('forgetting dashboard ' . $idDashboard . ' failed: ' . $e->getMessage());
        }
    }

    private function logWarning(string $message): void
    {
        try {
            StaticContainer::get(LoggerInterface::class)->warning('FeinwerkDashboardSharing: ' . $message);
        } catch (\Throwable $e) {
            // no logger: nothing else to do
        }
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
        $keys[] = 'FeinwerkDashboardSharing_ShareStoppedNone';
        $keys[] = 'FeinwerkDashboardSharing_ShareAlreadyShared';
        $keys[] = 'FeinwerkDashboardSharing_ShareSearchUsers';
        $keys[] = 'FeinwerkDashboardSharing_ShareNoUsersFound';
        $keys[] = 'FeinwerkDashboardSharing_ShareSelectedUsers';
        $keys[] = 'FeinwerkDashboardSharing_ShareOtherUsers';
        $keys[] = 'FeinwerkDashboardSharing_ShareAndMore';
        $keys[] = 'FeinwerkDashboardSharing_ShareTooManyTargets';
        $keys[] = 'FeinwerkDashboardSharing_LoadError';
        $keys[] = 'FeinwerkDashboardSharing_TryAgain';
        $keys[] = 'FeinwerkDashboardSharing_ImportCountOne';
        $keys[] = 'FeinwerkDashboardSharing_ImportCountMany';
        $keys[] = 'FeinwerkDashboardSharing_ShareButtonShared';
        $keys[] = 'FeinwerkDashboardSharing_ShareButtonSharedTooltip';
        $keys[] = 'FeinwerkDashboardSharing_SharedByYouBadge';
        $keys[] = 'FeinwerkDashboardSharing_KeepCopy';
        $keys[] = 'FeinwerkDashboardSharing_KeepCopyConfirm';
        $keys[] = 'FeinwerkDashboardSharing_KeepCopyConfirmNotUpdated';
        $keys[] = 'FeinwerkDashboardSharing_KeepCopyConfirmButton';
        $keys[] = 'FeinwerkDashboardSharing_KeepCopyDone';
        $keys[] = 'FeinwerkDashboardSharing_ShareToSite';
        $keys[] = 'FeinwerkDashboardSharing_ShareToSiteHint';
        $keys[] = 'FeinwerkDashboardSharing_ShareStatusSite';
        $keys[] = 'FeinwerkDashboardSharing_ShareStatusSitePaused';
        $keys[] = 'FeinwerkDashboardSharing_ShareToSiteLabel';
        $keys[] = 'FeinwerkDashboardSharing_CopyNotUpdatedNoticeSite';
        $keys[] = 'FeinwerkDashboardSharing_AdminNoShares';
        $keys[] = 'FeinwerkDashboardSharing_AdminDashboard';
        $keys[] = 'FeinwerkDashboardSharing_AdminOwner';
        $keys[] = 'FeinwerkDashboardSharing_AdminRecipients';
        $keys[] = 'FeinwerkDashboardSharing_AdminSubscribers';
        $keys[] = 'FeinwerkDashboardSharing_AdminLabel';
        $keys[] = 'FeinwerkDashboardSharing_HandOver';
        $keys[] = 'FeinwerkDashboardSharing_HandOverTitle';
        $keys[] = 'FeinwerkDashboardSharing_HandOverIntro';
        $keys[] = 'FeinwerkDashboardSharing_HandOverTo';
        $keys[] = 'FeinwerkDashboardSharing_HandOverEnds';
        $keys[] = 'FeinwerkDashboardSharing_HandOverLosing';
        $keys[] = 'FeinwerkDashboardSharing_HandOverDone';
        $keys[] = 'FeinwerkDashboardSharing_HandOverNeedsUser';
        $keys[] = 'FeinwerkDashboardSharing_HandOverNoUser';
        $keys[] = 'FeinwerkDashboardSharing_HandOverIsOwner';
        $keys[] = 'FeinwerkDashboardSharing_HandOverNeedsSiteUser';
        $keys[] = 'FeinwerkDashboardSharing_ShareCopyLink';
        $keys[] = 'FeinwerkDashboardSharing_ShareChange';
        $keys[] = 'FeinwerkDashboardSharing_ShareLinkCopied';
        $keys[] = 'FeinwerkDashboardSharing_ShareLinkField';
        $keys[] = 'FeinwerkDashboardSharing_LinkOwnShare';
        $keys[] = 'FeinwerkDashboardSharing_LinkNotForYou';
        $keys[] = 'FeinwerkDashboardSharing_LinkTitle';
        $keys[] = 'FeinwerkDashboardSharing_LinkCopyHint';
        $keys[] = 'FeinwerkDashboardSharing_ImportButtonWaiting';
        $keys[] = 'FeinwerkDashboardSharing_ImportButtonShortWaiting';
        $keys[] = 'FeinwerkDashboardSharing_ImportButtonWaitingTooltip';
        $keys[] = 'FeinwerkDashboardSharing_NoSharesYet';
        $keys[] = 'FeinwerkDashboardSharing_ShareSelectedNames';
        $keys[] = 'FeinwerkDashboardSharing_ShareShowAllUsers';
        $keys[] = 'FeinwerkDashboardSharing_ShareEnterLoginsLink';
        $keys[] = 'FeinwerkDashboardSharing_ShareAddLogin';
        $keys[] = 'FeinwerkDashboardSharing_ImportSearch';
        $keys[] = 'FeinwerkDashboardSharing_ImportNoMatch';
        $keys[] = 'FeinwerkDashboardSharing_ImportShowAll';
        $keys[] = 'FeinwerkDashboardSharing_ImportButtonShort';
        $keys[] = 'FeinwerkDashboardSharing_ShareLoginsLabel';
        $keys[] = 'FeinwerkDashboardSharing_ShareLoginsHelp';
        $keys[] = 'FeinwerkDashboardSharing_ShareNoOtherUsers';
        $keys[] = 'FeinwerkDashboardSharing_UpdateShareSubmit';
        $keys[] = 'FeinwerkDashboardSharing_ShareSaved';
        $keys[] = 'FeinwerkDashboardSharing_ShareUpdated';
        $keys[] = 'FeinwerkDashboardSharing_ShareUpdateLosing';
        $keys[] = 'FeinwerkDashboardSharing_ShareWhoTitle';
        $keys[] = 'FeinwerkDashboardSharing_ShareToAll';
        $keys[] = 'FeinwerkDashboardSharing_ShareSpecificUsers';
        $keys[] = 'FeinwerkDashboardSharing_ShareEnterLogins';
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
        $keys[] = 'FeinwerkDashboardSharing_CopyNotUpdatedNotice';
        $keys[] = 'FeinwerkDashboardSharing_ShareToAllLabel';
        $keys[] = 'FeinwerkDashboardSharing_ShareError';
        $keys[] = 'FeinwerkDashboardSharing_DefaultShareName';
        $keys[] = 'FeinwerkDashboardSharing_UnshareConfirm';
        $keys[] = 'FeinwerkDashboardSharing_UnsubscribeConfirm';
        $keys[] = 'FeinwerkDashboardSharing_UnsubscribeConfirmNotUpdated';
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
     * Dashboards and copies removed meanwhile left their shares and subscriptions: remove those before the ids are
     * reused (also daily tasks).
     */
    public function activate()
    {
        // A failed cleanup must not keep the plugin from being activated; the daily tasks retry the removed dashboards and
        // copies, the rows of deleted users wait for the next activation.
        try {
            (new Dao\Sharing())->deleteRowsOfDeletedUsers();
        } catch (\Throwable $e) {
            $this->logWarning('removing rows of deleted users failed: ' . $e->getMessage());
        }
        try {
            (new SharingService())->deleteSharesOfRemovedDashboards();
        } catch (\Throwable $e) {
            $this->logWarning('removing shares of removed dashboards failed: ' . $e->getMessage());
        }
        try {
            (new SharingService())->deleteLinksOfRemovedCopies();
        } catch (\Throwable $e) {
            $this->logWarning('removing subscriptions of removed copies failed: ' . $e->getMessage());
        }
        try {
            (new Dao\Sharing())->deleteSharesOfDeletedWebsites();
        } catch (\Throwable $e) {
            $this->logWarning('removing shares of deleted websites failed: ' . $e->getMessage());
        }
    }

    public function uninstall()
    {
        (new Dao\Sharing())->uninstall();
        // the throttles of the feedback question that 5.0.0 and 6.0.0-beta.1 had (removed again)
        Option::deleteLike(str_replace('_', '\\_', self::FEEDBACK_OPTION_PREFIX) . '%');
    }

    /** A website was deleted: the shares for its users end with it. Never breaks off the deletion; the daily task retries. */
    public function onSiteDeleted($idSite)
    {
        try {
            if ((int) $idSite > 0) {
                (new Dao\Sharing())->deleteSharesOfDeletedWebsites((int) $idSite);
            }
        } catch (\Throwable $e) {
            $this->logWarning('removing the shares of a deleted website failed: ' . $e->getMessage());
        }
    }

    public function deleteUser($userLogin)
    {
        try {
            (new Dao\Sharing())->deleteAllForUser($userLogin);
        } catch (\Throwable $e) {
            // Matomo 5.0 posts this event in the middle of the user's deletion: never break it off; the clean-up at the
            // plugin's next activation removes the rows
            $this->logWarning('removing the rows of a deleted user failed: ' . $e->getMessage());
        }
        // the user's throttles of that former feedback question ("_" is a LIKE wildcard; the login was stored as md5)
        Option::deleteLike(str_replace('_', '\\_', self::FEEDBACK_OPTION_PREFIX . md5((string) $userLogin) . '.') . '%');
    }
}
