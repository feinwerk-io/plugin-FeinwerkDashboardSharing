<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\FeinwerkDashboardSharing;

use Piwik\Access;
use Piwik\Common;
use Piwik\Container\StaticContainer;
use Piwik\DataTable\Renderer\Json;
use Piwik\Nonce;
use Piwik\Piwik;
use Piwik\Plugin\Menu;
use Piwik\Site;
use Piwik\Plugin\Manager as PluginManager;
use Piwik\Plugins\FeinwerkDashboardSharing\ConnectorInstaller\ConnectorInstaller;
use Piwik\Url;
use Piwik\View;

class Controller extends \Piwik\Plugin\Controller
{
    public function shareDashboard()
    {
        $this->checkTokenInUrl();
        Piwik::checkUserIsNotAnonymous();

        $idDashboard  = Common::getRequestVar('idDashboard', 0, 'int');
        $name         = Common::unsanitizeInputValue(Common::getRequestVar('name', '', 'string'));
        $targetLogins = Common::getRequestVar('targetLogins', '', 'string');
        $shareToAll   = Common::getRequestVar('shareToAll', 0, 'int') === 1;

        $usersOfSite  = Common::getRequestVar('usersOfSite', 0, 'int');

        $idShare = API::getInstance()->shareDashboard($idDashboard, $name, $targetLogins, $shareToAll, $usersOfSite);

        Json::sendHeaderJSON();
        return json_encode(array('result' => 'success', 'idShare' => $idShare));
    }

    public function unshareDashboard()
    {
        $this->checkTokenInUrl();
        Piwik::checkUserIsNotAnonymous();

        $result = API::getInstance()->unshareDashboard(Common::getRequestVar('idShare', 0, 'int'));

        Json::sendHeaderJSON();
        return json_encode(array_merge(array('result' => 'success'), $result));
    }

    /**
     * The dialog's prefill: the share that sharing this dashboard again updates (API::getShareOfDashboard()), and the
     * website that is open (open_site: idsite and name, null without access), whose users the dialog offers.
     */
    public function getShareOfDashboard()
    {
        Piwik::checkUserIsNotAnonymous();
        Common::sendHeader('Cache-Control: no-store, no-cache, must-revalidate');
        Json::sendHeaderJSON();
        $share = API::getInstance()->getShareOfDashboard(Common::getRequestVar('idDashboard', 0, 'int'));
        $idSite = $this->visibleSite();
        $share['open_site'] = $idSite ? array('idsite' => $idSite, 'name' => Common::unsanitizeInputValue(Site::getNameFor($idSite))) : null;

        return json_encode($share);
    }

    /** Before an update: how many subscribers would stop receiving updates (API::getSharePreview()). */
    public function getSharePreview()
    {
        Piwik::checkUserIsNotAnonymous();
        Common::sendHeader('Cache-Control: no-store, no-cache, must-revalidate');

        $result = API::getInstance()->getSharePreview(
            Common::getRequestVar('idDashboard', 0, 'int'),
            Common::getRequestVar('targetLogins', '', 'string'),
            Common::getRequestVar('shareToAll', 0, 'int') === 1,
            Common::getRequestVar('usersOfSite', 0, 'int')
        );

        Json::sendHeaderJSON();
        return json_encode($result);
    }

    public function getMyShares()
    {
        Piwik::checkUserIsNotAnonymous();
        Json::sendHeaderJSON();
        return json_encode(API::getInstance()->getMyShares());
    }

    public function getAvailableShares()
    {
        Piwik::checkUserIsNotAnonymous();
        Json::sendHeaderJSON();
        return json_encode(API::getInstance()->getAvailableShares());
    }

    /**
     * The link an owner sends to the recipients. Whoever is not signed in signs in first and comes back here. It leads
     * into Matomo, on the named website if the user may see it, else on their default one, and never looks the share up:
     * the page asks getShareForMe() then, so the redirect says nothing about a share that is not offered to the user.
     * The share goes to the next page in the session and not in the address: Matomo builds a page's menu links from its
     * address, so the dialog would open again on every page after it.
     */
    public function openShare()
    {
        Piwik::checkUserIsNotAnonymous();
        $idShare = Common::getRequestVar('idShare', 0, 'int');
        try {
            $params = (new Menu())->urlForDefaultUserParams($this->visibleSite());
        } catch (\Exception $e) {
            $params = null; // no website at all: Matomo's own page says so
        }
        if ($params === null) {
            $this->redirectToIndex('CoreHome', 'index');

            return '';
        }
        LinkedShare::remember($idShare);
        Url::redirectToUrl('index.php?module=CoreHome&action=index&' . Url::getQueryStringFromParameters($params));

        return '';
    }

    /** The request's website if the user has access to it, else 0. */
    private function visibleSite(): int
    {
        $idSite = Common::getRequestVar('idSite', 0, 'int');

        return in_array($idSite, array_map('intval', Access::getInstance()->getSitesIdWithAtLeastViewAccess()), true) ? $idSite : 0;
    }

    /** What the share of such a link is for the user (API::getShareForMe()). */
    public function getShareForMe()
    {
        Piwik::checkUserIsNotAnonymous();
        Common::sendHeader('Cache-Control: no-store, no-cache, must-revalidate');
        Json::sendHeaderJSON();
        return json_encode(API::getInstance()->getShareForMe(Common::getRequestVar('idShare', 0, 'int')));
    }

    public function subscribeToShare()
    {
        $this->checkTokenInUrl();
        Piwik::checkUserIsNotAnonymous();

        $idDashboard = API::getInstance()->subscribeToShare(Common::getRequestVar('idShare', 0, 'int'));

        Json::sendHeaderJSON();
        return json_encode(array('result' => 'success', 'idDashboard' => $idDashboard));
    }

    public function unsubscribe()
    {
        $this->checkTokenInUrl();
        Piwik::checkUserIsNotAnonymous();

        $result = API::getInstance()->unsubscribe(Common::getRequestVar('idDashboard', 0, 'int'));

        Json::sendHeaderJSON();
        return json_encode(array_merge(array('result' => 'success'), $result));
    }

    public function keepCopy()
    {
        $this->checkTokenInUrl();
        Piwik::checkUserIsNotAnonymous();

        $result = API::getInstance()->keepCopy(Common::getRequestVar('idDashboard', 0, 'int'));

        Json::sendHeaderJSON();
        return json_encode(array_merge(array('result' => 'success'), $result));
    }

    public function syncLinkedDashboard()
    {
        $this->checkTokenInUrl();
        Piwik::checkUserIsNotAnonymous();

        $result = API::getInstance()->syncLinkedDashboard(Common::getRequestVar('idDashboard', 0, 'int'));

        Json::sendHeaderJSON();
        return json_encode($result);
    }

    public function getLinkInfo()
    {
        Piwik::checkUserIsNotAnonymous();
        Json::sendHeaderJSON();
        return json_encode(API::getInstance()->getLinkInfo(Common::getRequestVar('idDashboard', 0, 'int')));
    }

    public function getShareableUsers()
    {
        Piwik::checkUserIsNotAnonymous();
        Common::sendHeader('Cache-Control: no-store, no-cache, must-revalidate');
        Json::sendHeaderJSON();
        return json_encode(API::getInstance()->getShareableUsers());
    }

    public function getMyLinkedDashboards()
    {
        Piwik::checkUserIsNotAnonymous();
        Common::sendHeader('Cache-Control: no-store, no-cache, must-revalidate');
        Json::sendHeaderJSON();
        return json_encode(API::getInstance()->getMyLinkedDashboards());
    }

    /**
     * What the dashboard menu and the bar at the top show, in one request per page: the user's synced copies, the
     * dashboards they share and how many shared dashboards wait for them (the number on the Import button).
     */
    public function getMenuMarkers()
    {
        Piwik::checkUserIsNotAnonymous();
        Common::sendHeader('Cache-Control: no-store, no-cache, must-revalidate');
        Json::sendHeaderJSON();
        $api = API::getInstance();
        return json_encode(array(
            'copies'  => $api->getMyLinkedDashboards(),
            'shared'  => $api->getMySharedDashboardIds(),
            'waiting' => count($api->getAvailableShares()),
        ));
    }

    /** Administration, Shared dashboards: the shares of all users, to hand one over. Super users only. */
    public function sharedDashboards()
    {
        Piwik::checkUserHasSuperUserAccess();
        $view = new View('@FeinwerkDashboardSharing/sharedDashboards');
        // an admin page without a website, as in renderConnectorInstaller()
        $this->setBasicVariablesView($view);
        \Piwik\Plugin\ControllerAdmin::setBasicVariablesAdminView($view);
        $view->language = ConnectorInstaller::pageLanguage();

        return $view->render();
    }

    public function getAllShares()
    {
        Piwik::checkUserHasSuperUserAccess();
        Json::sendHeaderJSON();
        return json_encode(API::getInstance()->getAllShares());
    }

    public function getHandOverPreview()
    {
        Piwik::checkUserHasSuperUserAccess();
        Json::sendHeaderJSON();
        return json_encode(API::getInstance()->getHandOverPreview(
            Common::getRequestVar('idShare', 0, 'int'),
            Common::unsanitizeInputValue(Common::getRequestVar('newOwnerLogin', '', 'string'))
        ));
    }

    public function handOverShare()
    {
        $this->checkTokenInUrl();
        Piwik::checkUserHasSuperUserAccess();
        $result = API::getInstance()->handOverShare(
            Common::getRequestVar('idShare', 0, 'int'),
            Common::unsanitizeInputValue(Common::getRequestVar('newOwnerLogin', '', 'string'))
        );

        Json::sendHeaderJSON();
        return json_encode(array_merge(array('result' => 'success'), $result));
    }

    /**
     * Kit: the Feinwerk Connector installer page (ConnectorInstaller/ConnectorInstaller.php). Super users only.
     */
    public function connectorInstaller()
    {
        Piwik::checkUserHasSuperUserAccess();
        $env = ConnectorInstaller::environment();
        $redirect = ConnectorInstaller::redirectFor($env);
        if ($redirect !== null) {
            Url::redirectToUrl($redirect);

            return '';
        }

        return $this->renderConnectorInstaller($env, null);
    }

    /**
     * Kit: the click. Matomo's password check first (it comes back here by GET with these parameters), then the nonce
     * (verified and discarded, as Matomo's own install action does), then install when the files are missing, and
     * activate. Success: on to the connector; any failure: back on the page with Matomo's reason.
     */
    public function connectorInstallerRun()
    {
        Piwik::checkUserHasSuperUserAccess();
        $env = ConnectorInstaller::environment();
        $redirect = ConnectorInstaller::redirectFor($env);
        if ($redirect !== null) {
            // active: the connector; switched off: admin home (never the page's "open the connector" fallback)
            Url::redirectToUrl($redirect);

            return '';
        }
        // "try again" after an installation that stopped halfway: install, do not activate the files it left. Every other
        // click decides by the files, so it activates a connector that was put there by hand in the meantime
        $install = Common::getRequestVar('install', 0, 'int') === 1;
        if ($install) {
            $env = ConnectorInstaller::withoutUsableFiles($env);
        }
        $state = ConnectorInstaller::decide($env);
        if ($state !== ConnectorInstaller::INSTALL && $state !== ConnectorInstaller::ACTIVATE) {
            return $this->renderConnectorInstaller($env, null);
        }

        $nonce = Common::getRequestVar('nonce', '', 'string');
        $retry = Common::getRequestVar('retry', 0, 'int') === 1;
        $verified = StaticContainer::get(\Piwik\Plugins\Login\PasswordVerifier::class)->requirePasswordVerifiedRecently([
            'module' => ConnectorInstaller::PLUGIN,
            'action' => 'connectorInstallerRun',
            'nonce' => $nonce,
            'retry' => $retry ? 1 : 0,
            'install' => $install ? 1 : 0,
        ]);
        if (!$verified) {
            // Matomo is sending the user to its password page (it returns only when its redirect is off)
            return '';
        }

        $nonceError = Nonce::verifyNonceWithErrorMessage(ConnectorInstaller::NONCE, $nonce);
        if ($nonceError !== '') {
            // An expired nonce or Matomo's referrer check (seen right after its password step, e.g. after an SSO login):
            // nothing is installed, the page comes back with a fresh button and a short note. A second failure in a row
            // has a lasting cause (proxy, trusted host, origin): then Matomo's own reason, which may hold its FAQ link.
            return $retry
                ? $this->renderConnectorInstaller($env, ['ok' => false, 'message' => $nonceError, 'html' => true], false, $install)
                : $this->renderConnectorInstaller($env, null, true, $install);
        }
        $turn = ConnectorInstaller::claimTurn();
        if ($turn === ConnectorInstaller::BUSY) {
            // the other installation takes longer than a click may wait: nothing is done, the button stays
            $anew = ConnectorInstaller::withoutUsableFiles($env);

            return $this->renderConnectorInstaller(ConnectorInstaller::decide($anew) === ConnectorInstaller::INSTALL ? $anew : $env, null, false, $install, true);
        }
        try {
            Nonce::discardNonce(ConnectorInstaller::NONCE);
            if ($turn === ConnectorInstaller::DONE) {
                ConnectorInstaller::endTurn();
                Url::redirectToUrl(ConnectorInstaller::CONNECTOR_URL);

                return '';
            }

            return $this->installConnector($install);
        } finally {
            ConnectorInstaller::endTurn();
        }
    }

    /**
     * Kit: the click's work, while no other click installs.
     *
     * @param bool $install install, also when files are there
     */
    private function installConnector(bool $install): string
    {
        // another click may have installed the connector, or removed half of one, while this one waited for its turn
        ConnectorInstaller::forgetEnvironment();
        $env = ConnectorInstaller::environment();
        $step = ConnectorInstaller::step($env, $install);
        if ($step !== ConnectorInstaller::INSTALL && $step !== ConnectorInstaller::ACTIVATE) {
            return $this->renderConnectorInstaller($env, null, false, false, $step === ConnectorInstaller::BUSY);
        }
        $result = ConnectorInstaller::run(
            $step === ConnectorInstaller::ACTIVATE,
            static function (): void {
                ConnectorInstaller::pluginInstaller()->installOrUpdatePluginFromMarketplace(ConnectorInstaller::CONNECTOR);
            },
            static function (): void {
                PluginManager::getInstance()->activatePlugin(ConnectorInstaller::CONNECTOR);
            }
        );
        if ($result['ok']) {
            // the redirect ends the request
            ConnectorInstaller::endTurn();
            Url::redirectToUrl(ConnectorInstaller::CONNECTOR_URL);
        }

        ConnectorInstaller::removeLeftovers($result);
        // the snapshot is from before the click: read the situation the attempt left (downloaded but not activated)
        ConnectorInstaller::forgetEnvironment();
        $env = ConnectorInstaller::environment();
        $install = ConnectorInstaller::leftHalfInstalled($result, $env);

        return $this->renderConnectorInstaller($install ? ConnectorInstaller::withoutUsableFiles($env) : $env, $result, false, $install);
    }

    /**
     * @param array<string, bool> $env
     * @param array{ok: bool, message: string, html: bool, failed?: string}|null $result
     * @param bool $clickAgain the nonce no longer matched: a fresh button and a short note
     * @param bool $install the next click installs, also when files are there
     * @param bool $busy another click's installation still runs
     */
    private function renderConnectorInstaller(array $env, ?array $result, bool $clickAgain = false, bool $install = false, bool $busy = false): string
    {
        $view = new View('@FeinwerkDashboardSharing/connectorInstaller');
        // an admin page without a website: setGeneralVariablesView() needs idSite (the menu entry is reached from
        // admin pages without one); the admin variables also send X-Frame-Options as enable_framed_settings says
        $this->setBasicVariablesView($view);
        \Piwik\Plugin\ControllerAdmin::setBasicVariablesAdminView($view);
        $state = ConnectorInstaller::decide($env);
        $view->installerState = $state;
        $view->installerError = $result !== null && !$result['ok'] ? $result : null;
        $view->installerNonce = $state === ConnectorInstaller::INSTALL || $state === ConnectorInstaller::ACTIVATE
            ? Nonce::getNonce(ConnectorInstaller::NONCE)
            : '';
        $view->installerLinks = ConnectorInstaller::manualLinks();
        $view->installerWordPressUrl = ConnectorInstaller::wordpressUrl();
        $view->installerConnectorUrl = ConnectorInstaller::CONNECTOR_URL;
        $view->installerPhpFloor = ConnectorInstaller::PHP_FLOOR;
        $view->installerPluginsAdmin = $env['pluginsAdmin'];
        $view->installerConsoleCommand = ConnectorInstaller::CONSOLE_COMMAND;
        $view->installerClickAgain = $clickAgain;
        $view->installerBusy = $busy;
        $view->installerInstallAnyway = $install;
        // <html lang> and piwik.language: setBasicVariablesView() does not set them on this page
        $view->language = ConnectorInstaller::pageLanguage();

        return $view->render();
    }
}
