<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\FeinwerkDashboardSharing\tests\Unit;

use PHPUnit\Framework\TestCase;
use Piwik\Plugins\Dashboard\Model as DashboardModel;
use Piwik\Plugins\FeinwerkDashboardSharing\API;
use Piwik\Plugins\FeinwerkDashboardSharing\Dao\Sharing;
use Piwik\Plugins\FeinwerkDashboardSharing\ShareAccess;
use Piwik\Plugins\FeinwerkDashboardSharing\SharingService;

/**
 * Peter, 2026-11-29 ("beides wie empfohlen umsetzen"): the lists read their details for all shares at once, not once
 * per share (house rule: no queries inside loops). The DAO is mocked; a call to a per-share method fails the test.
 *
 * @group FeinwerkDashboardSharing
 */
class BatchedQueriesTest extends TestCase
{
    public function test_getMyShares_readsTargetsAndSubscribersOnceForAllShares()
    {
        $sharing = $this->dao();
        $sharing->method('getSharesByOwner')->willReturn([
            ['idshare' => '9', 'iddashboard' => '4', 'owner_login' => 'alice', 'name' => 'A', 'share_to_all' => '0', 'ts_created' => 't9'],
            ['idshare' => '7', 'iddashboard' => '5', 'owner_login' => 'alice', 'name' => 'B', 'share_to_all' => '1', 'ts_created' => 't7'],
            ['idshare' => '3', 'iddashboard' => '99', 'owner_login' => 'alice', 'name' => 'Gone', 'share_to_all' => '1', 'ts_created' => 't3'],
        ]);
        $sharing->expects($this->once())->method('getTargetsForShares')->with([9, 7])->willReturn([9 => ['bob', 'carol']]);
        $sharing->expects($this->once())->method('getSubscriberCounts')->with([9, 7])->willReturn([7 => 4]);

        $shares = $this->api($sharing)->getMyShares();

        $this->assertSame([9, 7], array_column($shares, 'idshare'));
        $this->assertSame([['bob', 'carol'], []], array_column($shares, 'targets'), 'a share to everyone has no targets');
        $this->assertSame([0, 4], array_column($shares, 'subscribers'));
    }

    public function test_getMyShares_withoutShares_asksNothingMore()
    {
        $sharing = $this->dao();
        $sharing->method('getSharesByOwner')->willReturn([]);
        $sharing->expects($this->never())->method('getTargetsForShares');
        $sharing->expects($this->never())->method('getSubscriberCounts');

        $this->assertSame([], $this->api($sharing)->getMyShares());
    }

    public function test_getAvailableShares_readsSubscriptionsAndDashboardsOnceForAllShares()
    {
        $sharing = $this->dao();
        $sharing->method('getSharesAvailableTo')->willReturn([
            ['idshare' => '9', 'owner_login' => 'bob', 'iddashboard' => '4', 'name' => 'Subscribed', 'share_to_all' => '1', 'ts_created' => 't9'],
            ['idshare' => '8', 'owner_login' => 'bob', 'iddashboard' => '5', 'name' => 'Open', 'share_to_all' => '1', 'ts_created' => 't8'],
            ['idshare' => '7', 'owner_login' => 'eve', 'iddashboard' => '2', 'name' => 'Not visible', 'share_to_all' => '1', 'ts_created' => 't7'],
            ['idshare' => '6', 'owner_login' => 'Carol', 'iddashboard' => '3', 'name' => 'Source gone', 'share_to_all' => '1', 'ts_created' => 't6'],
            ['idshare' => '5', 'owner_login' => 'Carol', 'iddashboard' => '1', 'name' => 'Owner in another case', 'share_to_all' => '1', 'ts_created' => 't5'],
        ]);
        $sharing->expects($this->once())->method('getSubscribedShareIds')->with('alice')->willReturn([9]);
        $sharing->expects($this->once())->method('getDashboardKeysOf')->with(['bob', 'Carol'])->willReturn([
            ['login' => 'bob', 'iddashboard' => '4'], ['login' => 'bob', 'iddashboard' => '5'], ['login' => 'carol', 'iddashboard' => '1'],
        ]);

        $shares = $this->api($sharing, ['bob', 'Carol'])->getAvailableShares();

        $this->assertSame([8, 5], array_column($shares, 'idshare'));
    }

    private function dao()
    {
        $sharing = $this->createMock(Sharing::class);
        foreach (['getTargets', 'getSubscriberCount', 'isSubscribed', 'getLinkForShare'] as $perShare) {
            $sharing->expects($this->never())->method($perShare);
        }

        return $sharing;
    }

    private function api($sharing, array $visibleOwners = []): API
    {
        $dashboards = $this->createMock(DashboardModel::class);
        $dashboards->expects($this->never())->method('getLayoutForUser');
        $dashboards->method('getAllDashboardsForUser')->willReturn([['iddashboard' => '4'], ['iddashboard' => '5']]);
        $access = $this->createMock(ShareAccess::class);
        $access->method('isVisibleToCurrentUser')->willReturnCallback(function ($owner) use ($visibleOwners) {
            return in_array($owner, $visibleOwners, true);
        });

        return new class ($sharing, $this->createMock(SharingService::class), $dashboards, $access) extends API {
            protected function checkAndGetLogin(): string
            {
                return 'alice';
            }
        };
    }
}
