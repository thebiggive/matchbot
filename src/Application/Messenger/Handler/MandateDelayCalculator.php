<?php

declare(strict_types=1);

namespace MatchBot\Application\Messenger\Handler;

class MandateDelayCalculator
{
    /**
     * @param array<string, mixed> $jsonSnapshot
     */
    public static function requiredDelaySeconds(array $jsonSnapshot): float
    {
        $status = $jsonSnapshot['status'] ?? null;
        if (!is_string($status)) {
            return 0.0;
        }

        return match (strtolower($status)) {
            'active' => 3.0,
            'cancelled' => 6.0,
            default => 0.0,
        };
    }
}
