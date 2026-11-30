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
use Piwik\Plugins\FeinwerkDashboardSharing\LoginMatch;
use Piwik\Plugins\FeinwerkDashboardSharing\SharingService;

/**
 * Peter, 2026-11-24 ("alle punkte wie empfohlen umsetzen"): a dashboard has one share. Sharing it again updates that
 * share instead of adding a second one; subscribers who are no longer among the recipients stop receiving updates (their
 * copy stays). Writes that find nothing answer 404 and say what changed; reads never write. DAO, service and dashboard
 * model are mocked, so no database is needed.
 *
 * @group FeinwerkDashboardSharing
 */
class OneSharePerDashboardTest extends TestCase
{
    /** @var array<string, array> calls of the mocked DAO by method */
    private $calls = [];

    // ---- shareDashboard: one share per dashboard ----------------------------------------------------------------------

    public function test_shareDashboard_ofADashboardWithoutShare_createsOne()
    {
        $api = $this->api([['idshare' => 3, 'iddashboard' => 9, 'owner_login' => 'alice']]);

        $this->assertSame(11, $api->shareDashboard(4, 'Team', 'bob'));
        $this->assertCount(1, $this->calls['createShare'] ?? []);
        $this->assertArrayNotHasKey('updateShare', $this->calls);
    }

    public function test_shareDashboard_again_updatesTheNewestShareOfThatDashboard()
    {
        // what earlier versions could leave: two shares of dashboard 4 (newest first, as the DAO returns them)
        $api = $this->api([
            ['idshare' => 7, 'iddashboard' => 4, 'owner_login' => 'alice'],
            ['idshare' => 5, 'iddashboard' => 4, 'owner_login' => 'alice'],
            ['idshare' => 3, 'iddashboard' => 9, 'owner_login' => 'alice'],
        ]);

        $this->assertSame(7, $api->shareDashboard(4, '  New name ', ' bob , carol '));
        $this->assertArrayNotHasKey('createShare', $this->calls);
        $this->assertSame([[7, 'New name', false, ['bob', 'carol']]], $this->calls['updateShare']);
    }

    public function test_shareDashboard_again_toEveryone_storesNoTargets()
    {
        $api = $this->api([['idshare' => 7, 'iddashboard' => 4, 'owner_login' => 'alice']]);

        $api->shareDashboard(4, 'Team', 'bob', true);

        $this->assertSame([[7, 'Team', true, []]], $this->calls['updateShare']);
    }

    // ---- getShareOfDashboard: what the dialog shows and what an update changes ----------------------------------------

    public function test_getShareOfDashboard_returnsTheShareAnUpdateChanges()
    {
        $api = $this->api([
            ['idshare' => 7, 'iddashboard' => 4, 'owner_login' => 'alice', 'name' => 'Team', 'share_to_all' => '0', 'ts_created' => '2026-11-20 08:30:00'],
            ['idshare' => 5, 'iddashboard' => 4, 'owner_login' => 'alice', 'name' => 'Old', 'share_to_all' => '1', 'ts_created' => '2026-11-01 08:30:00'],
        ], ['Bob', 'carol'], 2);

        $this->assertSame(
            ['idshare' => 7, 'iddashboard' => 4, 'name' => 'Team', 'share_to_all' => 0, 'targets' => ['Bob', 'carol'], 'subscribers' => 2],
            $api->getShareOfDashboard(4)
        );
    }

    public function test_getShareOfDashboard_ofAnUnsharedDashboard_hasNoId()
    {
        $api = $this->api([]);

        $this->assertSame(
            ['idshare' => null, 'iddashboard' => 4, 'name' => '', 'share_to_all' => 0, 'targets' => [], 'subscribers' => 0],
            $api->getShareOfDashboard(4)
        );
    }

    // ---- getSharePreview: rule 6, a write that drops subscribers can be looked at first -------------------------------

    public function test_getSharePreview_countsTheSubscribersAnUpdateWouldDrop()
    {
        $api = $this->api([['idshare' => 7, 'iddashboard' => 4, 'owner_login' => 'alice']], [], 3, 2);

        $this->assertSame(['idshare' => 7, 'subscribers' => 3, 'losingUpdates' => 2], $api->getSharePreview(4, 'bob'));
        $this->assertSame([[7, false, ['bob']]], $this->calls['getSubscribersLosingAccess']);
        $this->assertArrayNotHasKey('updateShare', $this->calls, 'a preview changes nothing');
    }

    public function test_getSharePreview_ofAnUnsharedDashboard_wouldCreateAShare()
    {
        $api = $this->api([]);

        $this->assertSame(['idshare' => null, 'subscribers' => 0, 'losingUpdates' => 0], $api->getSharePreview(4, 'bob'));
        $this->assertArrayNotHasKey('createShare', $this->calls);
    }

    public function test_getSharePreview_validatesLikeShareDashboard()
    {
        $this->expectExceptionCode(400);

        $this->api([])->getSharePreview(4, ' , ');
    }

    // ---- unshareDashboard: an unknown id is an error, the result says what changed ------------------------------------

    public function test_unshareDashboard_ofAnUnknownShare_isNotFound()
    {
        $api = $this->api([], [], 0, 0, false);

        try {
            $api->unshareDashboard(42);
            $this->fail('an unknown share must not be a silent no-op');
        } catch (\Exception $e) {
            $this->assertSame(404, $e->getCode());
            $this->assertStringContainsString('idShare 42', $e->getMessage());
            $this->assertStringContainsString('getMyShares', $e->getMessage());
        }
        $this->assertArrayNotHasKey('deleteShare', $this->calls);
    }

    public function test_unshareDashboard_ofAnotherUsersShare_looksLikeAnUnknownOne()
    {
        $api = $this->api([], [], 0, 0, ['idshare' => 42, 'owner_login' => 'bob', 'iddashboard' => 4]);

        $this->expectExceptionCode(404);
        $this->expectExceptionMessage('idShare 42');

        $api->unshareDashboard(42);
    }

    public function test_unshareDashboard_saysHowManyCopiesStopSyncing()
    {
        $api = $this->api([], [], 3, 0, ['idshare' => 42, 'owner_login' => 'alice', 'iddashboard' => 4]);

        $this->assertSame(['idshare' => 42, 'subscribers' => 3], $api->unshareDashboard(42));
        $this->assertSame([[42]], $this->calls['deleteShare']);
    }

    // ---- unsubscribe: an id that is no synced copy is an error; a dry run first ---------------------------------------

    public function test_unsubscribe_ofADashboardThatIsNoSyncedCopy_isNotFound()
    {
        $service = $this->createMock(SharingService::class);
        $service->expects($this->never())->method('unsubscribe');
        $api = $this->api([], [], 0, 0, false, false, $service);

        try {
            $api->unsubscribe(5);
            $this->fail('a dashboard that is no synced copy must not be a silent no-op');
        } catch (\Exception $e) {
            $this->assertSame(404, $e->getCode());
            $this->assertStringContainsString('idDashboard 5', $e->getMessage());
            $this->assertStringContainsString('getMyLinkedDashboards', $e->getMessage());
        }
    }

    public function test_unsubscribe_dryRun_changesNothing()
    {
        $service = $this->createMock(SharingService::class);
        $service->expects($this->never())->method('unsubscribe');
        $api = $this->api([], [], 0, 0, false, ['idshare' => 7], $service);

        $this->assertSame(['iddashboard' => 5, 'action' => 'delete', 'dryRun' => true], $api->unsubscribe(5, true));
    }

    public function test_unsubscribe_ofACopyAtId1_resetsInsteadOfDeleting()
    {
        $service = $this->createMock(SharingService::class);
        $service->expects($this->once())->method('unsubscribe')->with('alice', 1);
        $api = $this->api([], [], 0, 0, false, ['idshare' => 7], $service);

        $this->assertSame(['iddashboard' => 1, 'action' => 'reset', 'dryRun' => false], $api->unsubscribe(1));
    }

    public function test_unsubscribe_deletesTheCopy()
    {
        $service = $this->createMock(SharingService::class);
        $service->expects($this->once())->method('unsubscribe')->with('alice', 5);
        $api = $this->api([], [], 0, 0, false, ['idshare' => 7], $service);

        $this->assertSame(['iddashboard' => 5, 'action' => 'delete', 'dryRun' => false], $api->unsubscribe(5));
    }

    // ---- getMyShares: a read never writes ----------------------------------------------------------------------------

    public function test_getMyShares_skipsAShareWhoseDashboardIsGone_withoutDeletingIt()
    {
        $api = $this->api([
            ['idshare' => 7, 'iddashboard' => 4, 'owner_login' => 'alice', 'name' => 'Live', 'share_to_all' => '1', 'ts_created' => '2026-11-20 08:30:00'],
            ['idshare' => 5, 'iddashboard' => 99, 'owner_login' => 'alice', 'name' => 'Dead', 'share_to_all' => '1', 'ts_created' => '2026-11-01 08:30:00'],
        ], [], 0, 0, false, false, null, [4]);

        $this->assertSame([7], array_column($api->getMyShares(), 'idshare'));
        $this->assertArrayNotHasKey('deleteShare', $this->calls);
    }

    // ---- AI and MCP rules 3 and 4: errors name parameter, value and where valid values come from; lists say when ------

    public function test_aDashboardThatIsNotYours_isNamedInTheError()
    {
        $api = $this->api([], [], 0, 0, false, false, null, []);

        try {
            $api->shareDashboard(42, 'Team', 'bob');
            $this->fail('another user\'s dashboard must answer 404');
        } catch (\Exception $e) {
            $this->assertSame(404, $e->getCode());
            $this->assertStringContainsString('idDashboard 42', $e->getMessage());
            $this->assertStringContainsString('Dashboard.getDashboards', $e->getMessage());
        }
    }

    public function test_aShareWithoutRecipients_namesBothParameters()
    {
        try {
            $this->api([])->shareDashboard(4, 'Team', ' , ');
            $this->fail('a share without recipients must answer 400');
        } catch (\Exception $e) {
            $this->assertSame(400, $e->getCode());
            $this->assertStringContainsString('targetLogins', $e->getMessage());
            $this->assertStringContainsString('shareToAll', $e->getMessage());
        }
    }

    public function test_getMyShares_saysWhenEachShareWasCreated()
    {
        $api = $this->api([
            ['idshare' => 7, 'iddashboard' => 4, 'owner_login' => 'alice', 'name' => 'Live', 'share_to_all' => '1', 'ts_created' => '2026-11-20 08:30:00'],
        ]);

        $this->assertSame('2026-11-20 08:30:00', $api->getMyShares()[0]['created']);
    }

    // ---- the clean-up that getMyShares did as a side effect, now a scheduled task --------------------------------------

    public function test_deleteSharesOfRemovedDashboards_deletesOnlySharesWhoseSourceIsGone()
    {
        $deleted = [];
        $sharing = $this->createMock(Sharing::class);
        $sharing->method('getAllDashboardKeys')->willReturnCallback(function () use (&$order) {
            $order[] = 'dashboards';
            return [
            ['login' => 'alice', 'iddashboard' => '4'],
            ['login' => 'Bob', 'iddashboard' => '2'],   // another case than the share's owner: kept (a doubt keeps a share)
            ['login' => 'alice', 'iddashboard' => '7'],
        ];
        });
        $sharing->method('deleteShare')->willReturnCallback(function ($id) use (&$deleted) {
            $deleted[] = $id;
        });

        $order = [];
        $sharing->method('getAllShares')->willReturnCallback(function () use (&$order) {
            $order[] = 'shares';
            return [
                ['idshare' => 7, 'iddashboard' => 4, 'owner_login' => 'alice'],
                ['idshare' => 5, 'iddashboard' => 99, 'owner_login' => 'alice'],
                ['idshare' => 3, 'iddashboard' => 2, 'owner_login' => 'bob'],
            ];
        });

        $this->assertSame(1, (new SharingService($sharing, $this->createMock(DashboardModel::class)))->deleteSharesOfRemovedDashboards());
        // shares first, dashboards second: a share made between the two reads has its dashboard in the second one
        $this->assertSame(['shares', 'dashboards'], $order);
        $this->assertSame([5], $deleted);
    }

    // ---- who keeps receiving updates after an update -----------------------------------------------------------------

    public function test_staysTargeted_matchesTargetsAsMatomoResolvesThem()
    {
        $canonical = static function (string $login): string {
            return ['Bob' => 'bob', 'bob' => 'bob', 'carol' => 'carol'][$login] ?? '';
        };

        $this->assertTrue(LoginMatch::staysTargeted('bob', false, ['Bob'], $canonical), 'a target typed in another case still counts');
        $this->assertTrue(LoginMatch::staysTargeted('carol', false, ['bob', 'carol'], $canonical));
        $this->assertFalse(LoginMatch::staysTargeted('carol', false, ['bob'], $canonical));
        $this->assertTrue(LoginMatch::staysTargeted('carol', true, [], $canonical), 'a share to everyone keeps every subscriber');
    }

    /**
     * @param array      $sharesByOwner rows of alice's shares, newest first
     * @param string[]   $targets       targets of every share
     * @param int        $subscribers   subscriber count of every share
     * @param int        $losing        subscribers an update would drop
     * @param array|false $share        what getShare() finds
     * @param array|false $link         what getLink() finds
     * @param int[]|null $liveDashboards alice's dashboards that exist (null: every one)
     */
    private function api(
        array $sharesByOwner,
        array $targets = [],
        int $subscribers = 0,
        int $losing = 0,
        $share = false,
        $link = false,
        ?SharingService $service = null,
        ?array $liveDashboards = null
    ): API {
        $this->calls = [];
        $record = function (string $method) {
            return function () use ($method) {
                $this->calls[$method][] = func_get_args();
                return null;
            };
        };

        $sharing = $this->createMock(Sharing::class);
        $sharing->method('getSharesByOwner')->willReturn($sharesByOwner);
        $sharing->method('getTargets')->willReturn($targets);
        $sharing->method('getSubscriberCount')->willReturn($subscribers);
        $sharing->method('getShare')->willReturn($share);
        $sharing->method('getLink')->willReturn($link);
        $sharing->method('createShare')->willReturnCallback(function () {
            $this->calls['createShare'][] = func_get_args();
            return 11;
        });
        $sharing->method('updateShare')->willReturnCallback(function () {
            $this->calls['updateShare'][] = func_get_args();
            return 0;
        });
        $sharing->method('getSubscribersLosingAccess')->willReturnCallback(function () use ($losing) {
            $this->calls['getSubscribersLosingAccess'][] = func_get_args();
            return array_fill(0, $losing, ['subscriber_login' => 'x', 'iddashboard' => 1]);
        });
        $sharing->method('deleteShare')->willReturnCallback($record('deleteShare'));

        $dashboards = $this->createMock(DashboardModel::class);
        $dashboards->method('getLayoutForUser')->willReturnCallback(function ($login, $id) use ($liveDashboards) {
            return $liveDashboards === null || in_array((int) $id, $liveDashboards, true) ? [['layout' => '{}']] : [];
        });
        $live = $liveDashboards ?? array_merge([4], array_map('intval', array_column($sharesByOwner, 'iddashboard')));
        $dashboards->method('getAllDashboardsForUser')->willReturn(array_map(function ($id) {
            return ['iddashboard' => (string) $id, 'name' => 'D' . $id, 'layout' => '{}'];
        }, $live));

        return new class ($sharing, $service ?: $this->createMock(SharingService::class), $dashboards) extends API {
            protected function checkAndGetLogin(): string
            {
                return 'alice';
            }
        };
    }
}
