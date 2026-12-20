<?php

declare(strict_types=1);

namespace Horat1us\Yii\Queue;

use yii\base\BootstrapInterface;

/**
 * Registers Dispatcher as a singleton unless the application already defines it.
 */
final class Bootstrap implements BootstrapInterface
{
    public function bootstrap($app): void
    {
        if (!\Yii::$container->has(Dispatcher::class)) {
            \Yii::$container->setSingleton(Dispatcher::class);
        }
    }
}
