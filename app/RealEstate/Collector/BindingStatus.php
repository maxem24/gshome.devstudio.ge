<?php

namespace App\RealEstate\Collector;

/** Связка агента со сборщиком (GET collector-bindings/{agent_ref}). */
final readonly class BindingStatus
{
    public function __construct(
        public bool $bound,
        public ?string $name = null,
        public bool $online = false,
        public ?string $version = null,
        public bool $portalsReady = false,
    ) {}

    /** @param  array<mixed>  $json */
    public static function fromJson(array $json): self
    {
        $c = is_array($json['collector'] ?? null) ? $json['collector'] : [];

        return new self(
            ($json['bound'] ?? false) === true,
            is_string($c['name'] ?? null) ? $c['name'] : null,
            ($c['online'] ?? false) === true,
            is_string($c['version'] ?? null) ? $c['version'] : null,
            ($c['portals_ready'] ?? false) === true,
        );
    }
}
