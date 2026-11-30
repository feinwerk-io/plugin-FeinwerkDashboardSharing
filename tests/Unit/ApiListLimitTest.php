<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\FeinwerkDashboardSharing\tests\Unit;

use PHPUnit\Framework\TestCase;
use Piwik\Plugins\FeinwerkDashboardSharing\API;

/**
 * Matomo cuts a top-level list to 100 rows for an HTTP API request (module=API) without filter_limit. Callers of the list
 * methods must be told, and the plugin's own script must not load its lists that way.
 *
 * @group FeinwerkDashboardSharing
 */
class ApiListLimitTest extends TestCase
{
    public function test_everyListMethod_namesTheRowLimit()
    {
        $lists = [];
        foreach ((new \ReflectionClass(API::class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            $doc = (string) $method->getDocComment();
            if ($method->getDeclaringClass()->getName() !== API::class || !preg_match('/@return (array<array\{|string\[\])/', $doc)) {
                continue;
            }
            $lists[] = $method->getName();
            $this->assertMatchesRegularExpression('/filter_limit=-1/', $doc, $method->getName() . ' says how to get every row');
            $this->assertStringContainsString('filter_offset', $doc, $method->getName() . ' says how to page');
        }
        sort($lists);

        $this->assertSame(['getAvailableShares', 'getMyLinkedDashboards', 'getMyShares', 'getShareableUsers'], $lists);
    }

    public function test_theScriptLoadsItsLists_throughTheController()
    {
        $script = (string) file_get_contents(__DIR__ . '/../../javascripts/dashboardSharing.js');

        preg_match_all("/addParams\\((?:window\\.\\$\\.extend\\()?\\{ module: '([^']+)'/", $script, $modules);
        $this->assertSame(['FeinwerkDashboardSharing'], array_values(array_unique($modules[1])));
        $this->assertDoesNotMatchRegularExpression("/module=API|module: 'API'|AjaxHelper\\.fetch/", $script);
    }
}
