<?php

namespace Utils\Http;

final class Request
{
    public function __construct(
        public readonly string $method,
        public readonly array $query = [],
        public readonly array $body = [],
        public readonly array $headers = [],
        public readonly array $files = [],
        public readonly string $rawBody = '',
    ) {
    }

    public static function fromGlobals(): self
    {
        $headers = [];
        foreach ($_SERVER as $name => $value) {
            if (str_starts_with($name, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr($name, 5)))] = $value;
            }
        }
        if (isset($_SERVER['CONTENT_TYPE'])) {
            $headers['content-type'] = $_SERVER['CONTENT_TYPE'];
        }
        $rawBody = (string) file_get_contents('php://input');
        $body = $_POST;
        if (str_contains($headers['content-type'] ?? '', 'application/json') && $rawBody !== '') {
            $decoded = json_decode($rawBody, true);
            $body = is_array($decoded) ? $decoded : [];
        }
        return new self(strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET'), $_GET, $body, $headers, $_FILES, $rawBody);
    }

    public function header(string $name): ?string
    {
        $value = $this->headers[strtolower($name)] ?? null;
        return is_string($value) ? $value : null;
    }

    public function input(): array
    {
        return $this->method === 'GET' ? $this->query : $this->body + $this->query;
    }
}
