<?php

namespace Utils;

use Doctrine\ORM\EntityManagerInterface;

/**
 * Gives the vutils services the host application's EntityManager.
 * The host plugs it in once at bootstrap, either the instance or a factory called on each use:
 *     \Utils\EntityManagerProvider::set(fn () => $entityManager);
 */
final class EntityManagerProvider
{
    private static ?\Closure $factory = null;

    public static function set(EntityManagerInterface|\Closure $entityManager): void
    {
        self::$factory = $entityManager instanceof \Closure ? $entityManager : fn () => $entityManager;
    }

    public static function get(): EntityManagerInterface
    {
        if (self::$factory === null) {
            throw new \LogicException('No EntityManager plugged in: call \Utils\EntityManagerProvider::set() in the application bootstrap.');
        }
        return (self::$factory)();
    }

    public static function isSet(): bool
    {
        return self::$factory !== null;
    }
}
