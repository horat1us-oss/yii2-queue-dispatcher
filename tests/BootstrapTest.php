<?php

declare(strict_types=1);

namespace Horat1us\Yii\Queue\Tests;

use Horat1us\Yii\Queue\Bootstrap;
use Horat1us\Yii\Queue\Dispatcher;
use PHPUnit\Framework\TestCase;
use yii\di\Container;

final class BootstrapTest extends TestCase
{
    private Container $original;

    protected function setUp(): void
    {
        $this->original = \Yii::$container;
        \Yii::$container = new Container();
    }

    protected function tearDown(): void
    {
        \Yii::$container = $this->original;
    }

    public function testRegistersLazySingleton(): void
    {
        (new Bootstrap())->bootstrap(null);

        self::assertFalse(\Yii::$container->hasSingleton(Dispatcher::class, true));
        $dispatcher = \Yii::$container->get(Dispatcher::class);
        self::assertSame($dispatcher, \Yii::$container->get(Dispatcher::class));
    }

    public function testPreservesConfiguredSingleton(): void
    {
        \Yii::$container->setSingleton(Dispatcher::class, ['delay' => 3]);
        (new Bootstrap())->bootstrap(null);

        self::assertSame(3, \Yii::$container->get(Dispatcher::class)->delay);
    }

    public function testPreservesNonSingletonDefinition(): void
    {
        \Yii::$container->set(Dispatcher::class, ['delay' => 5]);
        (new Bootstrap())->bootstrap(null);

        $dispatcher = \Yii::$container->get(Dispatcher::class);
        self::assertSame(5, $dispatcher->delay);
        self::assertNotSame($dispatcher, \Yii::$container->get(Dispatcher::class));
    }

    public function testComposerDeclaresExtensionBootstrap(): void
    {
        $package = json_decode(file_get_contents(__DIR__ . '/../composer.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('yii2-extension', $package['type']);
        self::assertSame(Bootstrap::class, $package['extra']['bootstrap']);
    }
}
