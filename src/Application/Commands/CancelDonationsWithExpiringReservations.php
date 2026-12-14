<?php

declare(strict_types=1);

namespace MatchBot\Application\Commands;

use Doctrine\ORM\EntityManagerInterface;
use MatchBot\Client\Stripe;
use MatchBot\Domain\DomainException\CouldNotCancelStripePaymentIntent;
use MatchBot\Domain\DomainException\DonationAlreadyFinalised;
use MatchBot\Domain\DonationRepository;
use MatchBot\Domain\DonationService;
use MatchBot\Domain\DonationStatus;
use MatchBot\Domain\PaymentServiceProvider;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Stripe\Exception\ApiErrorException;
use Stripe\PaymentIntent;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\Exception\LockConflictedException;

/**
 * Once a donor has confirmed a matched donation, Stripe may still be waiting for them to complete a 3DS challenge
 * or bank authorisation. If they complete that after their match funds have been released we would take their money
 * without the matching they were promised, so shortly before the (maximum length) reservation ends we cancel the
 * payment intent instead.
 *
 * Donations that have not been confirmed can't be paid without going through our Confirm action, which checks the
 * matching, so they are left alone - the donor may choose to continue without matching.
 *
 * Payment intents that are already processing (or succeeded but not yet recorded by us) can no longer be cancelled.
 * We deliberately don't extend their reservation, as that could hold match funds indefinitely for a donation that
 * is never collected. Instead we log a warning for visibility and let the matching be released as normal; if the
 * payment then does succeed DonationService::logErrorIfExpectedMatchFundsMissing raises an alarm so it can be fixed
 * manually, e.g. by refunding the donation or finding additional match funds.
 */
#[AsCommand(
    name: 'matchbot:cancel-donations-with-expiring-reservations',
    description: 'Cancels donations whose matching reservation is about to reach its maximum duration',
)]
class CancelDonationsWithExpiringReservations extends LockingCommand
{
    private const string LEAD_TIME = 'PT2M';

    public function __construct(
        private DonationRepository $donationRepository,
        private DonationService $donationService,
        private Stripe $stripe,
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    #[\Override]
    protected function doExecute(InputInterface $input, OutputInterface $output): int
    {
        $now = $this->clock->now();
        $leadTime = new \DateInterval(self::LEAD_TIME);
        $donationsToCancel = $this->donationRepository->findWithMatchingReservationAboutToExpire($now, $leadTime);
        $cancelledCount = 0;

        foreach ($donationsToCancel as $donationUuid) {
            try {
                $cancelled = $this->entityManager->wrapInTransaction(function () use ($donationUuid, $leadTime): bool {
                    $donation = $this->donationRepository->findAndLockOneByUUID($donationUuid);
                    if ($donation === null) {
                        return false;
                    }

                    $reservationEnd = $donation->fundsReservedUntil;
                    $now = $this->clock->now();
                    $paymentIntentId = $donation->getTransactionId();
                    if (
                        $donation->getDonationStatus() !== DonationStatus::Pending
                        || $donation->getPsp() !== PaymentServiceProvider::Stripe->value
                        || $donation->getMandate() !== null
                        || !$donation->reservationHasReachedMaximum()
                        || $reservationEnd === null
                        || $reservationEnd >= $now->add($leadTime)
                        || count($donation->getFundingWithdrawals()) === 0
                        || $paymentIntentId === null
                    ) {
                        return false;
                    }

                    $paymentIntentStatus = $this->stripe->retrievePaymentIntent($paymentIntentId)->status;

                    switch ($paymentIntentStatus) {
                        case PaymentIntent::STATUS_REQUIRES_ACTION:
                            // Confirmed, waiting for 3DS or similar. Cancel so the donor can't pay unmatched.
                            $this->donationService->cancel($donation);
                            return true;
                        case PaymentIntent::STATUS_PROCESSING:
                        case PaymentIntent::STATUS_REQUIRES_CAPTURE:
                        case PaymentIntent::STATUS_SUCCEEDED:
                            // Too late to cancel. Matching will be released as normal; if the payment then
                            // succeeds we get an alarm on collection that the expected matching is missing.
                            $this->logger->warning(sprintf(
                                'Cannot cancel donation %s as payment intent %s has status %s; its matching ' .
                                'reservation will expire and it may be collected without expected matching',
                                $donationUuid->toString(),
                                $paymentIntentId,
                                $paymentIntentStatus,
                            ));
                            return false;
                        default:
                            // Not confirmed (or already cancelled); can't be paid without our Confirm action.
                            return false;
                    }
                });

                if ($cancelled) {
                    ++$cancelledCount;
                }
            } catch (
                ApiErrorException | CouldNotCancelStripePaymentIntent | DonationAlreadyFinalised | LockConflictedException $exception
            ) {
                $this->logger->error("Could not cancel donation {$donationUuid->toString()}: {$exception}");
            }
        }

        $output->writeln("Cancelled $cancelledCount donations with expiring reservations");

        return 0;
    }
}
