<?php

declare(strict_types=1);

namespace MatchBot\Client;

/**
 * @psalm-suppress PossiblyUnusedProperty - all unused for now as this is WIP
 */
readonly class RyftPaymentSession
{
    /**
     * Payment Session value object as retrieved from the Ryft API

     * @param array<string,mixed> $metadata
     * @param array<string,mixed> $rawData
     */
    public function __construct(
        public string $id,
        public string $currency,
        public int $amount,
        public array $metadata,
        public int $createdTimestamp,
        public array $rawData,
    ) {
    }
}
