<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\FeinwerkDashboardSharing\Dao;

use Piwik\Db;

/**
 * Several changes in the database, all or none.
 *
 * With plain SQL statements, not with the transaction methods of the database adapter: in Matomo for WordPress those open
 * a connection of their own, which fails there.
 *
 * It knows only its own transactions: never call it while other code has one open on Matomo's connection, MySQL would
 * commit that one.
 */
class Transaction
{
    /** @var bool */
    private static $open = false;

    /**
     * @template T
     * @param callable(): T $work the changes; whatever it throws takes them back and is passed on
     * @return T what $work returns
     */
    public static function run(callable $work)
    {
        if (self::$open) {
            // starting another one would commit it
            throw new \LogicException('A database transaction is already open.');
        }
        self::must('START TRANSACTION');
        self::$open = true;
        try {
            $result = $work();
            self::must('COMMIT');

            return $result;
        } catch (\Throwable $e) {
            try {
                Db::exec('ROLLBACK');
            } catch (\Throwable $lost) {
                // the connection is gone, and with it the changes: $e says why
            }
            throw $e;
        } finally {
            self::$open = false;
        }
    }

    /** Not every adapter throws when the database refuses a statement: Matomo's mysqli adapter answers -1, WordPress false. */
    private static function must(string $statement): void
    {
        $answer = Db::exec($statement);
        if ($answer === -1 || $answer === false) {
            throw new \RuntimeException('The database refused ' . $statement . '.');
        }
    }
}
