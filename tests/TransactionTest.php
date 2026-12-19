<?php

declare(strict_types=1);

namespace Horat1us\Yii\Queue\Tests;

use Horat1us\Yii\Queue\AfterCommit;
use Horat1us\Yii\Queue\Dispatcher;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use yii\base\InvalidCallException;
use yii\db\Connection;
use yii\log\Logger;

final class TransactionTest extends TestCase
{
    private Connection $db;
    private RecordingQueue $queue;
    private Dispatcher $dispatcher;

    protected function setUp(): void
    {
        $this->db = new Connection(['dsn' => 'sqlite::memory:']);
        $this->queue = new RecordingQueue();
        $this->dispatcher = new Dispatcher(['queue' => $this->queue, 'delay' => 10]);
    }

    public function testCommitDeduplicatesByValueAndCancelsOnlyPendingJobs(): void
    {
        $tx = $this->db->beginTransaction();
        foreach ([1, 2, 1, 3] as $id) {
            $this->dispatcher->push(new Job($id), $this->db);
        }
        self::assertTrue($this->dispatcher->cancel(new Job(2), $this->db));
        self::assertFalse($this->dispatcher->cancel(new Job(2), $this->db));
        self::assertSame([], $this->queue->ids);
        $tx->commit();
        self::assertSame([1, 3], $this->queue->ids);
        self::assertFalse($this->dispatcher->cancel(new Job(1), $this->db));
        $this->dispatcher->push(new Job(1), $this->db);
        self::assertSame([1, 3, 1], $this->queue->ids);
        self::assertSame([0, 0, 10], array_column($this->queue->options, 1));
    }

    public function testConnectionsHaveIndependentPendingJobs(): void
    {
        $other = new Connection(['dsn' => 'sqlite::memory:']);
        $first = $this->db->beginTransaction();
        $second = $other->beginTransaction();
        $this->dispatcher->push(new Job(1), $this->db);
        $this->dispatcher->push(new Job(1), $other);
        $first->rollBack();
        self::assertSame([], $this->queue->ids);
        $second->commit();
        self::assertSame([1], $this->queue->ids);
    }

    public function testRollbackDiscardsBothBuffersAndDetaches(): void
    {
        $tx = $this->db->beginTransaction();
        AfterCommit::hold(queue: $this->queue, db: $this->db);
        $this->queue->push(new Job(1));
        $this->dispatcher->push(new Job(2), $this->db);
        $tx->rollBack();
        $this->queue->push(new Job(3));
        self::assertSame([3], $this->queue->ids);
        $this->db->beginTransaction()->commit();
        self::assertSame([3], $this->queue->ids);
    }

    public function testNewTransactionDiscardsStaleDispatcherJobsAfterClose(): void
    {
        $this->db->beginTransaction();
        $this->dispatcher->push(new Job(1), $this->db);
        $this->db->close();
        $tx = $this->db->beginTransaction();
        $this->dispatcher->push(new Job(2), $this->db);
        $tx->commit();
        self::assertSame([2], $this->queue->ids);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testFailedCommitDoesNotHoldJobsInNextTransaction(bool $commit): void
    {
        $this->db->createCommand('PRAGMA foreign_keys = ON')->execute();
        $this->db->createCommand('CREATE TABLE parent (id INTEGER PRIMARY KEY)')->execute();
        $this->db->createCommand(
            'CREATE TABLE child (parent_id INTEGER REFERENCES parent(id) DEFERRABLE INITIALLY DEFERRED)',
        )->execute();

        $tx = $this->db->beginTransaction();
        AfterCommit::hold(queue: $this->queue, db: $this->db);
        $this->db->createCommand('INSERT INTO child VALUES (999)')->execute();
        self::assertNull($this->queue->push(new Job(1)));
        try {
            $tx->commit();
            self::fail('Expected the deferred foreign key check to fail');
        } catch (\PDOException $exception) {
            self::assertSame('23000', $exception->getCode());
            // SQLite leaves the PDO transaction open. Yii has already marked it inactive.
            $this->db->pdo->rollBack();
        }

        $next = $this->db->beginTransaction();
        $this->queue->push(new Job(2));
        if ($commit) {
            $next->commit();
        } else {
            $next->rollBack();
        }
        self::assertSame([2], $this->queue->ids);
    }

    public function testNewTransactionDiscardsStaleHoldAfterClose(): void
    {
        $this->db->beginTransaction();
        AfterCommit::hold(queue: $this->queue, db: $this->db);
        $this->queue->push(new Job(1));
        $this->db->close();

        $tx = $this->db->beginTransaction();
        self::assertNotNull($this->queue->push(new Job(2)));
        $tx->commit();
        self::assertSame([2], $this->queue->ids);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testEarlierCommitHandlerCanRunAnotherTransaction(bool $commit): void
    {
        $this->db->on(Connection::EVENT_COMMIT_TRANSACTION, function () use ($commit) {
            static $running = false;
            if ($running) {
                return;
            }
            $running = true;
            $other = $this->db->beginTransaction();
            if ($commit) {
                $other->commit();
            } else {
                $other->rollBack();
            }
            self::assertSame([], $this->queue->ids);
            $running = false;
        });

        $tx = $this->db->beginTransaction();
        AfterCommit::hold(queue: $this->queue, db: $this->db);
        $this->queue->push(new Job(1));
        $this->dispatcher->push(new Job(2), $this->db);
        $tx->commit();

        self::assertSame([1, 2], $this->queue->ids);
        self::assertNotNull($this->queue->push(new Job(3)));
        self::assertSame([1, 2, 3], $this->queue->ids);
    }

    public function testFinallyDetachesHoldWhenEarlierCommitHandlerThrows(): void
    {
        $this->db->on(Connection::EVENT_COMMIT_TRANSACTION, static function () {
            throw new \RuntimeException('Commit handler failed');
        });
        $tx = $this->db->beginTransaction();
        $hold = AfterCommit::hold(queue: $this->queue, db: $this->db);
        $this->queue->push(new Job(1));
        try {
            $tx->commit();
            self::fail('Expected the commit handler to throw');
        } catch (\RuntimeException $exception) {
            self::assertSame('Commit handler failed', $exception->getMessage());
        } finally {
            $hold->detach();
        }

        $this->queue->push(new Job(2));
        self::assertSame([2], $this->queue->ids);
    }

    public function testSavepointReleaseAndRollbackLeaveJobsForOuterCommit(): void
    {
        $outer = $this->db->beginTransaction();
        AfterCommit::hold(queue: $this->queue, db: $this->db);
        $inner = $this->db->beginTransaction();
        $this->dispatcher->push(new Job(1), $this->db);
        $this->queue->push(new Job(2));
        $inner->rollBack();
        $inner = $this->db->beginTransaction();
        $this->dispatcher->push(new Job(3), $this->db);
        $inner->commit();
        self::assertSame([], $this->queue->ids);
        $outer->commit();
        self::assertSame([2, 1, 3], $this->queue->ids);
    }

    public function testHoldPreservesOptionsAndRepeatedPushes(): void
    {
        $tx = $this->db->beginTransaction();
        AfterCommit::hold(queue: $this->queue, db: $this->db);
        self::assertNull($this->queue->ttr(45)->delay(7)->priority(3)->push(new Job(1)));
        self::assertNull($this->queue->push(new Job(1)));
        self::assertSame([], $this->queue->ids);
        $tx->commit();
        self::assertSame([1, 1], $this->queue->ids);
        self::assertSame([45, 7, 3], $this->queue->options[0]);
    }

    public function testDropAppliesToDispatcherBeforeHoldDetaches(): void
    {
        $tx = $this->db->beginTransaction();
        AfterCommit::hold([Job::class], $this->queue, $this->db);
        $this->dispatcher->push(new Job(1), $this->db);
        $tx->commit();
        $this->queue->push(new Job(2));
        self::assertSame([2], $this->queue->ids);
    }

    public function testPersistentDropEndsOnDetach(): void
    {
        $tx = $this->db->beginTransaction();
        $hold = AfterCommit::hold([Job::class], $this->queue, $this->db, dropUntilDetached: true);
        $tx->commit();
        self::assertNull($this->queue->push(new Job(1)));
        $hold->detach();
        $this->queue->push(new Job(2));
        self::assertSame([2], $this->queue->ids);
    }

    public function testHoldRequiresActiveTransaction(): void
    {
        $this->expectException(InvalidCallException::class);
        AfterCommit::hold(queue: $this->queue, db: $this->db);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testDispatcherLogsFailureAndContinues(bool $inTransaction): void
    {
        $offset = count(\Yii::getLogger()->messages);
        $this->queue->failOn = 1;
        $tx = $inTransaction ? $this->db->beginTransaction() : null;
        $this->dispatcher->push(new Job(1), $this->db);
        $this->dispatcher->push(new Job(2), $this->db);
        $tx?->commit();
        self::assertSame([2], $this->queue->ids);
        $messages = array_slice(\Yii::getLogger()->messages, $offset);
        $errors = array_filter($messages, static fn(array $entry)
            => $entry[1] === Logger::LEVEL_ERROR && $entry[2] === Dispatcher::class);
        self::assertCount(1, $errors);
        self::assertStringContainsString('Queue unavailable', reset($errors)[0]);
    }

    public function testHoldDetachesBeforeReplayFailurePropagates(): void
    {
        $this->queue->failOn = 1;
        $tx = $this->db->beginTransaction();
        AfterCommit::hold(queue: $this->queue, db: $this->db);
        $this->queue->push(new Job(1));
        try {
            $tx->commit();
            self::fail('Expected replay to fail');
        } catch (\RuntimeException $exception) {
            self::assertSame('Queue unavailable', $exception->getMessage());
        }
        self::assertFalse($tx->getIsActive());
        $this->queue->push(new Job(2));
        self::assertSame([2], $this->queue->ids);
    }
}
