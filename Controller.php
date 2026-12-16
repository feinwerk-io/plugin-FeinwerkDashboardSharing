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
use Piwik\DataTable\Renderer\Json;
use Piwik\Nonce;
use Piwik\Piwik;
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

        $idShare = API::getInstance()->shareDashboard($idDashboard, $name, $targetLogins, $shareToAll);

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

    /** The dialog's prefill: the share that sharing this dashboard again updates (API::getShareOfDashboard()). */
    public function getShareOfDashboard()
    {
        Piwik::checkUserIsNotAnonymous();
        Common::sendHeader('Cache-Control: no-store, no-cache, must-revalidate');
        Json::sendHeaderJSON();
        return json_encode(API::getInstance()->getShareOfDashboard(Common::getRequestVar('idDashboard', 0, 'int')));
    }

    /** Before an update: how many subscribers would stop receiving updates (API::getSharePreview()). */
    public function getSharePreview()
    {
        Piwik::checkUserIsNotAnonymous();
        Common::sendHeader('Cache-Control: no-store, no-cache, must-revalidate');

        $result = API::getInstance()->getSharePreview(
            Common::getRequestVar('idDashboard', 0, 'int'),
            Common::getRequestVar('targetLogins', '', 'string'),
            Common::getRequestVar('shareToAll', 0, 'int') === 1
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

    /** What the dashboard menu marks, in one request per page: the user's synced copies and the dashboards they share. */
    public function getMenuMarkers()
    {
        Piwik::checkUserIsNotAnonymous();
        Common::sendHeader('Cache-Control: no-store, no-cache, must-revalidate');
        Json::sendHeaderJSON();
        $api = API::getInstance();
        return json_encode(array('copies' => $api->getMyLinkedDashboards(), 'shared' => $api->getMySharedDashboardIds()));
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
                ? $this->renderConnectorInstaller($env, ['ok' => false, 'message' => $nonceError, 'html' => true])
                : $this->renderConnectorInstaller($env, null, true);
        }
        Nonce::discardNonce(ConnectorInstaller::NONCE);

        $result = ConnectorInstaller::run(
            ConnectorInstaller::usableFiles($env),
            static function (): void {
                (new \Piwik\Plugins\CorePluginsAdmin\PluginInstaller())->installOrUpdatePluginFromMarketplace(ConnectorInstaller::CONNECTOR);
            },
            static function (): void {
                PluginManager::getInstance()->activatePlugin(ConnectorInstaller::CONNECTOR);
            }
        );
        if ($result['ok']) {
            Url::redirectToUrl(ConnectorInstaller::CONNECTOR_URL);
        }

        // the snapshot is from before the click: read the situation the attempt left (downloaded but not activated)
        ConnectorInstaller::forgetEnvironment();

        return $this->renderConnectorInstaller(ConnectorInstaller::environment(), $result);
    }

    /**
     * @param array<string, bool> $env
     * @param array{ok: bool, message: string, html: bool}|null $result
     * @param bool $clickAgain the nonce no longer matched: a fresh button and a short note
     */
    private function renderConnectorInstaller(array $env, ?array $result, bool $clickAgain = false): string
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
        // <html lang> and piwik.language: setBasicVariablesView() does not set them on this page
        $view->language = ConnectorInstaller::pageLanguage();

        return $view->render();
    }
}
