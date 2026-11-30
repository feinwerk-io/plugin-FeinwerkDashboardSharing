<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\FeinwerkDashboardSharing\tests\Integration\Dao;

use Piwik\Plugins\Dashboard\Model as DashboardModel;
use Piwik\Plugins\FeinwerkDashboardSharing\Dao\Sharing;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;

/**
 * The reads for several shares at once (Peter, 2026-11-29: no query per share) answer exactly what the reads for one
 * share answer, on the real tables.
 *
 * @group FeinwerkDashboardSharing
 */
class BatchedReadsTest extends IntegrationTestCase
{
    public function test_theBatchedReads_answerWhatTheReadsPerShareAnswer()
    {
        $sharing = new Sharing(static function (string $login): string {
            return $login;
        });
        $sharing->install();
        $a = $sharing->createShare('alice', 4, 'A', false, ['carol', 'Bob', 'bob'], '2026-11-29 10:00:00');
        $b = $sharing->createShare('alice', 5, 'B', true, [], '2026-11-29 10:00:00');
        $c = $sharing->createShare('alice', 6, 'C', false, ['dora'], '2026-11-29 10:00:00');
        $sharing->createLink('bob', 3, $a);
        $sharing->createLink('carol', 7, $a);
        $sharing->createLink('bob', 8, $b);
        $sharing->createLink('Bob', 9, $c); // another user whose login differs only in case

        $ids = [$a, $b, $c, 999];
        $targets = $sharing->getTargetsForShares($ids);
        $counts = $sharing->getSubscriberCounts($ids);
        foreach ([$a, $b, $c] as $id) {
            $this->assertSame($sharing->getTargets($id), $targets[$id] ?? [], 'targets of ' . $id);
            $this->assertSame($sharing->getSubscriberCount($id), $counts[$id] ?? 0, 'subscribers of ' . $id);
        }
        $this->assertSame(['Bob', 'bob', 'carol'], $targets[$a], 'in a fixed order');
        $this->assertSame([], $sharing->getTargetsForShares([]));
        $this->assertSame([], $sharing->getSubscriberCounts([0, -1]));

        $subscribed = $sharing->getSubscribedShareIds('bob');
        sort($subscribed);
        $this->assertSame([(int) $a, (int) $b], $subscribed, 'bob, not Bob');
        foreach ([$a, $b, $c] as $id) {
            $this->assertSame($sharing->isSubscribed($id, 'bob'), in_array((int) $id, $subscribed, true), 'subscribed to ' . $id);
        }
    }

    public function test_droppedSubscribers_resolveEachTargetOnce_notOncePerSubscriber()
    {
        $calls = [];
        $sharing = new Sharing(static function (string $login) use (&$calls): string {
            $calls[] = $login;
            return strtolower($login);
        });
        $sharing->install();
        $id = $sharing->createShare('alice', 4, 'A', false, ['Bob', 'carol', 'Dora'], '2026-11-30 10:00:00');
        foreach (['bob' => 3, 'carol' => 5, 'erin' => 6, 'finn' => 7] as $login => $copy) {
            $sharing->createLink($login, $copy, $id);
        }

        $losing = $sharing->getSubscribersLosingAccess($id, false, ['Bob', 'Carol', 'Dora', 'Bob']);
        $this->assertSame(['erin', 'finn'], array_column($losing, 'subscriber_login'));
        $this->assertLessThanOrEqual(3, count($calls), 'each distinct target once: ' . implode(',', $calls));

        $calls = [];
        $this->assertSame(2, $sharing->updateShare($id, 'A', false, ['Bob', 'Carol', 'Dora']));
        $this->assertLessThanOrEqual(3, count($calls), 'the update too: ' . implode(',', $calls));
        $this->assertNotFalse($sharing->getLink('bob', 3));
        $this->assertFalse($sharing->getLink('erin', 6));
    }

    public function test_getDashboardKeysOf_listsTheDashboardsOfTheseLoginsOnly()
    {
        $dashboards = new DashboardModel();
        $dashboards->createNewDashboardForUser('alice', 'A1', '{}');
        $dashboards->createNewDashboardForUser('alice', 'A2', '{}');
        $dashboards->createNewDashboardForUser('bob', 'B1', '{}');
        $dashboards->createNewDashboardForUser('eve', 'E1', '{}');

        $keys = array_map(static function ($row) {
            return $row['login'] . '|' . (int) $row['iddashboard'];
        }, (new Sharing())->getDashboardKeysOf(['alice', 'bob', 'alice']));
        sort($keys);

        $this->assertSame(['alice|1', 'alice|2', 'bob|1'], $keys);
        $this->assertSame([], (new Sharing())->getDashboardKeysOf([]));
    }
}
