<?php

namespace Utils\Http;

use Attribute;

#[Attribute(Attribute::TARGET_METHOD)]
final class Action
{
    public readonly bool $csrf;

    public function __construct(
        public readonly string $method = 'POST',
        public readonly Access $access = Access::Admin,
        public readonly array $roles = [],
        ?bool $csrf = null,
    ) {
        $this->csrf = $csrf ?? $method !== 'GET';
    }
}
