<?php

namespace MatchBot\Application\Messenger\Handler;

use MatchBot\Application\Assertion;
use MatchBot\Application\Messenger\DonationUpserted;
use MatchBot\Domain\DonationRepository;
use MatchBot\Domain\DonationStatus;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Sends donations to Salesforce.
 */
#[AsMessageHandler]
readonly class DonationUpsertedHandler
{
    private const float REQUIRED_DELAY_SECONDS = 3.0;

    public function __construct(
        private DonationRepository $donationRepository,
        private LoggerInterface $logger,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(DonationUpserted $message): void
    {
        $donationUUID = $message->uuid;

        Assertion::uuid($donationUUID, 'Expected donationUUID to be a valid UUID');

        $jsonSnapshot = $message->jsonSnapshot;

        // @phpstan-ignore cast.string
        $messageDate = (string)($jsonSnapshot[DonationUpserted::SNAPSHOT_TAKEN_AT] ?? 'unknown date');

        $this->logger->info("DUH invoked for UUID: $donationUUID, handling message from $messageDate");

        $this->delayIfNecessary($jsonSnapshot, $donationUUID);

        try {
            $this->donationRepository->push($message);
        } catch (\Throwable $exception) {
            $this->logger->error(sprintf(
                "DUH: Exception %s on attempt to push donation %s: %s with message from %s. Trace: %s",
                get_class($exception),
                $donationUUID,
                $exception->getMessage(),
                $messageDate,
                $exception->getTraceAsString(),
            ));
        }

        $this->logger->info("DUH: Donation (maybe) pushed for UUID: " . $donationUUID);
    }

    /**
     * @param array<mixed>|null $jsonSnapshot
     */
    private function delayIfNecessary(?array $jsonSnapshot, string $donationUUID): void
    {
        if ($jsonSnapshot === null) {
            return;
        }

        $status = $jsonSnapshot['status'] ?? null;
        $isSuccessful = ($status instanceof DonationStatus && $status->isSuccessful())
            || (is_string($status) && (DonationStatus::tryFrom($status)?->isSuccessful() ?? false));

        if (!$isSuccessful) {
            return;
        }

        $snapshotTakenAt = $jsonSnapshot[DonationUpserted::SNAPSHOT_TAKEN_AT] ?? null;
        if (!is_string($snapshotTakenAt)) {
            return;
        }

        try {
            $snapshotTime = new \DateTimeImmutable($snapshotTakenAt);
        } catch (\Throwable) {
            return;
        }

        $now = $this->clock->now();
        $elapsedSeconds = (float) $now->format('U.u') - (float) $snapshotTime->format('U.u');
        $remainingSeconds = self::REQUIRED_DELAY_SECONDS - $elapsedSeconds;

        if ($remainingSeconds > 0) {
            $sleepDuration = min(self::REQUIRED_DELAY_SECONDS, $remainingSeconds);
            $this->logger->info(sprintf(
                "DUH: Waiting %0.2fs before pushing donation %s",
                $sleepDuration,
                $donationUUID,
            ));
            $this->clock->sleep($sleepDuration);
        }
    }
}
