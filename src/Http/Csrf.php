<?php

namespace Utils\Http;

final class Csrf
{
    public const ADMIN = 'vittadmin_csrf';
    public const SITE = 'site_csrf';

    public static function token(string $key): string
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            throw new \LogicException('Session inactive : jeton CSRF impossible');
        }
        if (empty($_SESSION[$key]) || !is_string($_SESSION[$key])) {
            $_SESSION[$key] = bin2hex(random_bytes(32));
        }
        return $_SESSION[$key];
    }

    public static function isValid(string $key, ?string $token): bool
    {
        $expected = $_SESSION[$key] ?? null;
        return is_string($expected) && $expected !== '' && is_string($token) && $token !== '' && hash_equals($expected, $token);
    }
}
