<?php

namespace Utils\Http;

use RuntimeException;

class HttpException extends RuntimeException
{
    public function __construct(public readonly int $status, string $message, public readonly mixed $data = null)
    {
        parent::__construct($message, $status);
    }

    public static function badRequest(string $message = 'Requête invalide'): self
    {
        return new self(400, $message);
    }

    public static function forbidden(string $message = 'Accès refusé'): self
    {
        return new self(403, $message);
    }

    public static function notFound(string $message = 'Introuvable'): self
    {
        return new self(404, $message);
    }

    public static function conflict(string $message): self
    {
        return new self(409, $message);
    }

    public static function unprocessable(string $message): self
    {
        return new self(422, $message);
    }
}
