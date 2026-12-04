<?php

namespace Utils\Http;

final class Response
{
    private function __construct(
        public readonly int $status,
        public readonly string $body,
        public readonly array $headers,
    ) {
    }

    public static function json(mixed $payload, int $status = 200): self
    {
        return new self($status, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), ['Content-Type' => 'application/json; charset=utf-8']);
    }

    public static function success(mixed $data = null, int $status = 200): self
    {
        return self::json(['success' => true, 'data' => $data], $status);
    }

    public static function failure(string|array $data, int $status): self
    {
        return self::json(['success' => false, 'data' => $data], $status);
    }

    public static function redirect(string $url, int $status = 302): self
    {
        return new self($status, '', ['Location' => $url]);
    }

    public static function raw(string $body, string $contentType, int $status = 200, array $headers = []): self
    {
        return new self($status, $body, ['Content-Type' => $contentType] + $headers);
    }

    public function header(string $name): ?string
    {
        return $this->headers[$name] ?? null;
    }

    public function decoded(): mixed
    {
        return json_decode($this->body, true);
    }

    public function send(): void
    {
        if (!headers_sent()) {
            http_response_code($this->status);
            foreach ($this->headers as $name => $value) {
                header($name . ': ' . $value);
            }
        }
        echo $this->body;
    }
}
