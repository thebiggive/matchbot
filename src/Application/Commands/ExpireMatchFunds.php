<?php

declare(strict_types=1);

namespace MatchBot\Application\Commands;

use MatchBot\Client\Stripe;
use MatchBot\Domain\DonationRepository;
use MatchBot\Domain\DonationService;
use MatchBot\Domain\DonationStatus;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\Exception\LockConflictedException;

/**
 * Expire match funding allocations, by hard-deleting `FundingWithdrawals` for donations that have been
 * Pending for more than the reservation time and releasing funds with the real-time adapter.
 *
 * Donations may still be completed after the expiry time but will not receive match funds.
 */
#[AsCommand(
    name: 'matchbot:expire-match-funds',
    description: 'Frees up match funding from stale Pending donations'
)]
class ExpireMatchFunds extends LockingCommand
{
    public function __construct(
        private DonationRepository $donationRepository,
        private DonationService $donationService,
        private Stripe $stripe,
    ) {
        parent::__construct();
    }

    #[\Override]
    protected function doExecute(InputInterface $input, OutputInterface $output): int
    {
        $toRelease = $this->donationRepository->findWithExpiredMatching(new \DateTimeImmutable('now'));

        foreach ($toRelease as $donationUUID) {
            try {
                $this->donationService->releaseMatchFundsInTransaction($donationUUID);
                $this->updateStripeMetadata($donationUUID);
            } catch (LockConflictedException $conflictedException) {
                // It's OK, we won't release the funds now on this donation which seems to be in the process of being
                // confirmed. Either it will be confirmed right now, or we can try again to release funds when this runs
                // again next minute if the confirmation fails.
            }
        }

        $numberExpired = count($toRelease);
        $output->writeln("Released $numberExpired donations' matching");

        return 0;
    }

    private function updateStripeMetadata(\Ramsey\Uuid\UuidInterface $donationUUID): void
    {
        $donation = $this->donationRepository->findOneByUUID($donationUUID); // non locking, DB work is done.
        $paymentIntentId = $donation?->getTransactionId();
        if ($paymentIntentId !== null) {
            \assert($donation !== null);
            if ($donation->getDonationStatus() !== DonationStatus::Pending) {
                return;
            }
            if ($donation->fundsReservedUntil !== null && $donation->fundsReservedUntil >= new \DateTimeImmutable('now')) {
                return;
            }
            $this->stripe->updatePaymentIntent(
                $paymentIntentId,
                [
                    'metadata' => [
                        // Should always now be 0.00, but we read the same way as original calls for safety.
                        'matchedAmount' => $donation->getFundingWithdrawalTotal(),
                        'matchingExpiredAt' => (new \DateTimeImmutable('now'))->format('Y-m-d H:i:s'),
                    ],
                ]
            );
        }
    }
}
