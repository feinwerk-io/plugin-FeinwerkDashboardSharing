<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\FeinwerkDashboardSharing;

use Piwik\Piwik;
use Piwik\Session\SessionNamespace;

/**
 * The share whose link the user has just opened: kept in their session until the next reporting page takes it, once.
 */
class LinkedShare
{
    private const SESSION_NAMESPACE = 'FeinwerkDashboardSharing.link';

    /** Seconds after which a share that no page has taken is forgotten: nobody expects the dialog any more by then. */
    private const MAX_AGE = 600;

    public static function remember(int $idShare): void
    {
        $session = new SessionNamespace(self::SESSION_NAMESPACE);
        if ($idShare > 0) {
            $session->__set('idShare', $idShare);
            $session->__set('since', time());
        } else {
            unset($session->idShare);
        }
    }

    /** The share, 0 for none. A page is never lost over it: without a usable session there is none. */
    public static function take(): int
    {
        try {
            if (Piwik::isUserIsAnonymous()) {
                return 0; // no session for visitors of a public dashboard
            }
            $session = new SessionNamespace(self::SESSION_NAMESPACE);
            // read only if it is there: reading a value that is not set would add it as null
            $idShare = isset($session->idShare) ? (int) $session->idShare : 0;
            if ($idShare <= 0) {
                return 0;
            }
            $age = time() - (isset($session->since) ? (int) $session->since : 0);
            unset($session->idShare, $session->since);

            return $age <= self::MAX_AGE ? $idShare : 0;
        } catch (\Exception $e) {
            return 0;
        }
    }
}
