<?php

namespace App\Portals\SsGe;

/** Ответ ss.ge, полученный руками сборщика: статус, JSON, начало тела и флаг проверки Cloudflare. */
final readonly class SsGeResponse
{
    public function __construct(
        public int $status,
        public mixed $json = null,
        public string $body = '',
        public bool $challenge = false,
    ) {}

    /** @param  array<mixed>  $result  result записи portal-requests */
    public static function fromResult(array $result): self
    {
        $json = $result['json'] ?? null;

        return new self(
            (int) ($result['http_status'] ?? 0),
            $json,
            is_string($result['body_snippet'] ?? null) ? $result['body_snippet'] : (is_array($json) ? (string) json_encode($json, JSON_UNESCAPED_UNICODE) : ''),
            ($result['challenge'] ?? false) === true,
        );
    }

    public function json(?string $key = null): mixed
    {
        return $key === null ? $this->json : data_get($this->json, $key);
    }

    public function successful(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }
}
