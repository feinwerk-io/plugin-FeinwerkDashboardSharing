<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\FeinwerkDashboardSharing\tests\Unit;

use PHPUnit\Framework\TestCase;
use Piwik\Plugins\FeinwerkDashboardSharing\FeinwerkDashboardSharing;

/**
 * Every text the script shows reaches the browser: each FeinwerkDashboardSharing_* key used in the JavaScript is
 * registered as a client-side key and exists in en.json (the JS smoke test cannot see this: its _pk_translate returns
 * the key).
 *
 * @group FeinwerkDashboardSharing
 */
class ClientTranslationsTest extends TestCase
{
    public function test_every_key_the_script_uses_is_registered_and_translated(): void
    {
        $js = (string) file_get_contents(__DIR__ . '/../../javascripts/dashboardSharing.js');
        preg_match_all('/FeinwerkDashboardSharing_([A-Za-z0-9]+)/', $js, $m);
        $used = array_values(array_unique($m[1]));
        self::assertNotEmpty($used);

        $plugin = (new \ReflectionClass(FeinwerkDashboardSharing::class))->newInstanceWithoutConstructor();
        $registered = [];
        $plugin->getClientSideTranslationKeys($registered);
        $english = json_decode((string) file_get_contents(__DIR__ . '/../../lang/en.json'), true)['FeinwerkDashboardSharing'];

        foreach ($used as $key) {
            self::assertContains('FeinwerkDashboardSharing_' . $key, $registered, "$key is not registered client-side");
            self::assertArrayHasKey($key, $english, "$key is missing in en.json");
        }
    }
}
