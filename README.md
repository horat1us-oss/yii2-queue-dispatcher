# Yii2 Queue Dispatcher

[![Latest Stable Version](https://poser.pugx.org/horat1us/yii2-queue-dispatcher/version)](https://packagist.org/packages/horat1us/yii2-queue-dispatcher)
[![Total Downloads](https://poser.pugx.org/horat1us/yii2-queue-dispatcher/downloads)](https://packagist.org/packages/horat1us/yii2-queue-dispatcher)
[![Test & Lint](https://github.com/horat1us-oss/yii2-queue-dispatcher/actions/workflows/php.yml/badge.svg?branch=main)](https://github.com/horat1us-oss/yii2-queue-dispatcher/actions/workflows/php.yml)
[![codecov](https://codecov.io/gh/horat1us-oss/yii2-queue-dispatcher/branch/main/graph/badge.svg)](https://codecov.io/gh/horat1us-oss/yii2-queue-dispatcher)
[![License](https://poser.pugx.org/horat1us/yii2-queue-dispatcher/license)](https://packagist.org/packages/horat1us/yii2-queue-dispatcher)

Dispatch Yii2 jobs after the outermost database transaction commits. A worker can
then read the committed rows. Rolling back the transaction discards pending jobs.

## Installation

```sh
composer require horat1us/yii2-queue-dispatcher
```

Requires PHP 8.4+ with Yii2 and yii2-queue. Tested on PHP 8.4, PHP 8.5.

## Dispatch and cancel jobs

Register a singleton so callers share pending jobs. The default queue component
is `queue`. Pass the same database connection that owns the transaction.

```php
use Horat1us\Yii\Queue\Dispatcher;

Yii::$container->setSingleton(Dispatcher::class);
$dispatcher = Yii::$container->get(Dispatcher::class);

Yii::$app->db->transaction(function ($db) use ($dispatcher) {
    $dispatcher->push(new ExportJob(['id' => 42]), $db);
    $dispatcher->push(new ExportJob(['id' => 42]), $db); // One export on commit.

    $dispatcher->push(new ExportJob(['id' => 43]), $db);
    $dispatcher->cancel(new ExportJob(['id' => 43]), $db); // Returns true.
});
```

The dispatcher compares serialized jobs per connection. Cancellation returns
`false` if no matching job is pending. Outside a transaction each push goes
straight to the queue with the configured `delay` in seconds (default zero).
The dispatcher logs push exceptions through Yii and continues with later jobs.

## Hold direct queue pushes

Use `AfterCommit` when existing code pushes directly to a shared queue. Start
the hold inside an active transaction. Held pushes return `null`, retain their
delay, priority and time to run, and replay in order, including duplicates.

```php
use Horat1us\Yii\Queue\AfterCommit;

Yii::$app->db->transaction(function () {
    AfterCommit::hold(drop: [RefreshJob::class]);
    Yii::$app->queue->delay(30)->push(new ExportJob(['id' => 42]));
    Yii::$app->queue->push(new RefreshJob()); // Dropped.
});
```

The filter also applies to dispatcher jobs on the same queue. Normally the
hold detaches on commit or rollback. For later commit handlers, pass
`dropUntilDetached: true` and call `detach()` on the returned hold in a
`finally` block around the transaction. Detaching early discards held jobs.
A replay exception propagates after commit and stops the remaining replay.

## Transaction boundaries

- Yii2 emits no transaction event for a savepoint rollback. Jobs scheduled
  inside that savepoint still run if the outer transaction commits.
- Pending jobs live in memory. A crash between commit and enqueue can lose
  jobs. Use a transactional outbox if delivery must survive process failure.
- If a transaction ends without a Yii event, the dispatcher clears stale jobs
  on the next outer begin. Explicitly detach any hold before reusing the queue.

## Development

Run `composer update`, `composer lint` and `composer test`. The integration
tests use in-memory SQLite (PDO SQLite) and Yii's queue events and serializer.
Run `composer cover` with a coverage driver enabled to generate `coverage.xml`.

## License

[MIT](LICENSE)
