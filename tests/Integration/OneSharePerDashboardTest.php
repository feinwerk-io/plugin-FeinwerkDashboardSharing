<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\FeinwerkDashboardSharing\tests\Integration;

use Piwik\Plugins\Dashboard\Model as DashboardModel;
use Piwik\Plugins\FeinwerkDashboardSharing\API;
use Piwik\Plugins\FeinwerkDashboardSharing\Dao\Sharing;
use Piwik\Plugins\FeinwerkDashboardSharing\SharingService;
use Piwik\Tests\Framework\Mock\FakeAccess;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;

/**
 * Peter, 2026-11-24: one share per dashboard (sharing again updates it), subscribers no longer among the recipients stop
 * receiving updates, writes that find nothing answer 404, reads never write (the clean-up of shares whose dashboard is
 * gone is a task).
 *
 * @group FeinwerkDashboardSharing
 */
class OneSharePerDashboardTest extends IntegrationTestCase
{
    use SharingFixture;

    /** @var API */
    private $api;

    public function setUp(): void
    {
        parent::setUp();
        (new Sharing())->install();
        $this->api = API::getInstance();

        FakeAccess::$superUser = false;
        FakeAccess::$identity = 'alice';
        FakeAccess::$idSitesView = array(1, 2);

        $this->createWebsites(3);
        // alice owns the shares: her website access is what bob and carol must have in common with her
        $this->createUser('alice', array(1));
        $this->createUser('bob', array(1));
        $this->createUser('carol', array(1));
    }

    public function test_sharingADashboardAgain_updatesItsShare_andEndsTheSubscriptionsOfDroppedRecipients()
    {
        $dashboards = new DashboardModel();
        $mine = (int) $dashboards->createNewDashboardForUser('alice', 'Team', '{}');
        $idShare = $this->api->shareDashboard($mine, 'Team', 'bob,carol');

        $bobsCopy = $this->subscribeAs('bob', $idShare);
        $carolsCopy = $this->subscribeAs('carol', $idShare);

        $this->assertSame(['idshare' => $idShare, 'subscribers' => 2, 'losingUpdates' => 1], $this->api->getSharePreview($mine, 'bob'));
        $this->assertSame(2, (new Sharing())->getSubscriberCount($idShare), 'the preview changes nothing');

        $this->assertSame($idShare, $this->api->shareDashboard($mine, 'Team KPIs', 'bob'));

        $shares = $this->api->getMyShares();
        $this->assertCount(1, $shares, 'no second share');
        $this->assertSame('Team KPIs', $shares[0]['name']);
        $this->assertSame(['bob'], $shares[0]['targets']);
        $this->assertSame(1, (int) $shares[0]['subscribers']);
        $this->assertNotFalse((new Sharing())->getLink('bob', $bobsCopy));
        $this->assertFalse((new Sharing())->getLink('carol', $carolsCopy), 'carol is no longer a recipient');
        $this->assertNotEmpty($dashboards->getLayoutForUser('carol', $carolsCopy), 'her copy stays as an ordinary dashboard');
    }

    public function test_aTargetTypedInAnotherCase_keepsItsSubscriber()
    {
        $sharing = new Sharing(static function (string $login): string {
            return ['Bob' => 'bob', 'bob' => 'bob', 'carol' => 'carol'][$login] ?? '';
        });
        $idShare = $sharing->createShare('alice', 4, 'Team', false, ['bob', 'carol'], '2026-11-24 10:00:00');
        $sharing->createLink('bob', 3, $idShare);
        $sharing->createLink('carol', 5, $idShare);

        $this->assertSame([['subscriber_login' => 'carol', 'iddashboard' => '5']], array_map(function ($row) {
            return ['subscriber_login' => $row['subscriber_login'], 'iddashboard' => (string) $row['iddashboard']];
        }, $sharing->getSubscribersLosingAccess($idShare, false, ['Bob'])));
        $this->assertSame(1, $sharing->updateShare($idShare, 'Team', false, ['Bob']));

        $this->assertNotFalse($sharing->getLink('bob', 3));
        $this->assertFalse($sharing->getLink('carol', 5));
        $this->assertSame(['Bob'], $sharing->getTargets($idShare));
    }

    public function test_sharingWithEveryone_keepsEverySubscriber()
    {
        $sharing = new Sharing();
        $idShare = $sharing->createShare('alice', 4, 'Team', false, ['bob'], '2026-11-24 10:00:00');
        $sharing->createLink('bob', 3, $idShare);

        $this->assertSame(0, $sharing->updateShare($idShare, 'Team', true, ['ignored']));
        $this->assertSame([], $sharing->getTargets($idShare));
        $this->assertSame('1', (string) $sharing->getShare($idShare)['share_to_all']);
        $this->assertNotFalse($sharing->getLink('bob', 3));
    }

    public function test_unshareDashboard_ofAnotherUsersShare_isNotFound_andChangesNothing()
    {
        $bobs = (int) (new DashboardModel())->createNewDashboardForUser('bob', 'B', '{}');
        $idShare = (new Sharing())->createShare('bob', $bobs, 'From bob', true, [], '2026-11-24 10:00:00');

        try {
            $this->api->unshareDashboard($idShare);
            $this->fail('another user\'s share must answer 404');
        } catch (\Exception $e) {
            $this->assertSame(404, $e->getCode());
        }
        $this->assertNotFalse((new Sharing())->getShare($idShare));
    }

    public function test_unsubscribe_ofAnOrdinaryDashboard_isNotFound_andDeletesNothing()
    {
        $dashboards = new DashboardModel();
        $own = (int) $dashboards->createNewDashboardForUser('alice', 'Mine', '{}');

        try {
            $this->api->unsubscribe($own);
            $this->fail('an ordinary dashboard must answer 404');
        } catch (\Exception $e) {
            $this->assertSame(404, $e->getCode());
        }
        $this->assertNotEmpty($dashboards->getLayoutForUser('alice', $own));
    }

    public function test_unsubscribe_dryRun_keepsTheCopy()
    {
        $dashboards = new DashboardModel();
        $bobs = (int) $dashboards->createNewDashboardForUser('bob', 'B', '{}');
        $idShare = (new Sharing())->createShare('bob', $bobs, 'From bob', true, [], '2026-11-24 10:00:00');
        $copy = (int) $this->api->subscribeToShare($idShare);

        $this->assertSame(['iddashboard' => $copy, 'action' => 'delete', 'dryRun' => true], $this->api->unsubscribe($copy, true));
        $this->assertNotFalse((new Sharing())->getLink('alice', $copy));

        $this->assertSame(['iddashboard' => $copy, 'action' => 'delete', 'dryRun' => false], $this->api->unsubscribe($copy));
        $this->assertFalse((new Sharing())->getLink('alice', $copy));
    }

    public function test_getMyShares_skipsAShareWhoseDashboardIsGone_andTheTaskDeletesIt()
    {
        $dashboards = new DashboardModel();
        $real = (int) $dashboards->createNewDashboardForUser('alice', 'Real dashboard', '{}');
        $sharing = new Sharing();
        $kept = $sharing->createShare('alice', $real, 'kept', true, [], '2026-06-16 10:00:00');
        $stale = $sharing->createShare('alice', 99999, 'stale', true, [], '2026-06-16 10:00:00');

        $this->assertSame([(int) $kept], array_map('intval', array_column($this->api->getMyShares(), 'idshare')));
        $this->assertNotFalse($sharing->getShare($stale), 'a read never writes');

        $this->assertSame(1, (new SharingService())->deleteSharesOfRemovedDashboards());
        $this->assertFalse($sharing->getShare($stale));
        $this->assertNotFalse($sharing->getShare($kept));
    }

    public function provideContainerConfig()
    {
        return array(
            'Piwik\Access' => new FakeAccess(),
        );
    }

    private function subscribeAs(string $login, int $idShare): int
    {
        $was = FakeAccess::$identity;
        FakeAccess::$identity = $login;
        try {
            return (int) $this->api->subscribeToShare($idShare);
        } finally {
            FakeAccess::$identity = $was;
        }
    }
}
