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

Yii registers `Dispatcher` as a lazy singleton through the extension bootstrap.
Allow `yiisoft/yii2-composer` in your application's Composer `config.allow-plugins`
so Yii can discover the extension. Callers that resolve the same singleton share
pending jobs for deduplication and cancellation.

The default queue component is `queue`. Pass the same database connection that
owns the transaction.

```php
use Horat1us\Yii\Queue\Dispatcher;

$dispatcher = Yii::$container->get(Dispatcher::class);

Yii::$app->db->transaction(function ($db) use ($dispatcher) {
    $dispatcher->push(new ExportJob(['id' => 42]), $db);
    $dispatcher->push(new ExportJob(['id' => 42]), $db); // One export on commit.

    $dispatcher->push(new ExportJob(['id' => 43]), $db);
    $dispatcher->cancel(new ExportJob(['id' => 43]), $db); // Returns true.
});
```

Within a transaction, the dispatcher uses PHP's `serialize()` to compare jobs
per connection, regardless of the queue serializer. Different timestamps make
otherwise identical jobs distinct. A job containing a closure can throw during
serialization in `push()` or `cancel()`. Cancellation returns `false` when no
matching job is pending.

Outside a transaction each push goes straight to the queue with the configured
`delay` in seconds (default zero). For both immediate and after-commit pushes,
the dispatcher logs exceptions from queue resolution or delivery through Yii
and continues with later jobs.

### Configure the dispatcher

The extension preserves existing container definitions, including non-singletons.
To share one dispatcher with a custom delay, add this to your application config.

```php
'container' => [
    'singletons' => [
        \Horat1us\Yii\Queue\Dispatcher::class => ['delay' => 3],
    ],
],
```

Yii applies this configuration before loading extensions. An application bootstrap
can also call `Yii::$container->setSingleton(Dispatcher::class, ['delay' => 3])`
before any caller resolves the dispatcher. In scripts or tests outside a Yii
application, register it yourself with `Yii::$container->setSingleton(Dispatcher::class)`.

## Hold direct queue pushes

Use `AfterCommit` when existing code pushes directly to a shared queue. Start
the hold inside an active transaction. Held pushes return `null`, retain their
delay, priority and time to run, and replay in order, including duplicates.

```php
use Horat1us\Yii\Queue\AfterCommit;

$hold = null;
try {
    Yii::$app->db->transaction(function ($db) use (&$hold) {
        $hold = AfterCommit::hold(drop: [RefreshJob::class], db: $db);
        Yii::$app->queue->delay(30)->push(new ExportJob(['id' => 42]));
        Yii::$app->queue->push(new RefreshJob()); // Dropped.
    });
} finally {
    $hold?->detach();
}
```

The hold covers **every push to that queue instance**, including dispatcher
jobs and writes made on another connection. A rollback on the watched
connection discards all held jobs. Queue `EVENT_BEFORE_PUSH` handlers registered
before the hold run twice for replayed jobs, once at capture and again at replay.

Normally the hold detaches on outer commit or rollback. The example wraps the
outermost transaction in `try/finally` so cleanup also runs if commit fails
or an earlier handler throws before replay. An exception trace may retain
the commit event, so explicitly detach in this case.
Detaching early discards pending jobs. To keep filtering jobs from later commit
handlers, pass `dropUntilDetached: true` and keep the `finally` block.
A replay exception propagates after commit and stops the remaining replay.

## Transaction boundaries

- If an earlier commit handler starts another transaction on the same connection,
  the hold also captures pushes to the same queue during that transaction.
  Even if the second transaction rolls back, those jobs replay alongside the
  original jobs when the original commit event reaches the hold.
- Yii2 emits no transaction event for a savepoint rollback. Jobs scheduled
  inside that savepoint still run if the outer transaction commits.
- Pending jobs live in memory. A crash between commit and enqueue can lose
  jobs. Use a transactional outbox if delivery must survive process failure.
- A failed commit or closed connection can leave Yii without a commit or
  rollback event. Both classes discard stale jobs when the next outermost
  transaction begins on that connection. Until then, an attached hold still
  captures pushes, and those jobs will also be discarded. Call `detach()`
  before reusing the queue, as shown above.

## Development

Run `composer update`, `composer lint` and `composer test`. The integration
tests use in-memory SQLite (PDO SQLite) and Yii's queue events and serializer.
Run `composer cover` with a coverage driver enabled to generate `coverage.xml`.

## License

[MIT](LICENSE)
