<?php

declare(strict_types=1);

namespace MatchBot\Tests\Application\Commands;

use Doctrine\ORM\EntityManagerInterface;
use MatchBot\Application\Commands\CancelDonationsWithExpiringReservations;
use MatchBot\Client\Stripe;
use MatchBot\Domain\CampaignFunding;
use MatchBot\Domain\DomainException\CouldNotCancelStripePaymentIntent;
use MatchBot\Domain\Donation;
use MatchBot\Domain\DonationRepository;
use MatchBot\Domain\DonationService;
use MatchBot\Domain\Fund;
use MatchBot\Domain\FundingWithdrawal;
use MatchBot\Domain\FundType;
use MatchBot\Tests\TestCase;
use Prophecy\Argument;
use Prophecy\Prophecy\ObjectProphecy;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Stripe\PaymentIntent;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Lock\LockFactory;

class CancelDonationsWithExpiringReservationsTest extends TestCase
{
    private const string NOW = '2026-01-01T12:23:30';

    public function testCancelsDonationAtMaximumReservationTime(): void
    {
        $donation = $this->donationWithReservationAtMaximum();
        $donationRepository = $this->prophesize(DonationRepository::class);
        $donationRepository->findWithMatchingReservationAboutToExpire(
            Argument::type(\DateTimeImmutable::class),
            Argument::type(\DateInterval::class),
        )->willReturn([$donation->getUuid()])->shouldBeCalledOnce();
        $donationRepository->findAndLockOneByUUID($donation->getUuid())->willReturn($donation)->shouldBeCalledOnce();

        $donationService = $this->prophesize(DonationService::class);
        $donationService->cancel($donation)->shouldBeCalledOnce();

        $commandTester = new CommandTester($this->getCommand($donationRepository, $donationService));
        $commandTester->execute([]);

        $this->assertSame(0, $commandTester->getStatusCode());
        $this->assertStringContainsString('Cancelled 1 donations with expiring reservations', $commandTester->getDisplay());
    }

    public function testSkipsDonationThatHasNotBeenConfirmed(): void
    {
        $donation = $this->donationWithReservationAtMaximum();
        $donationRepository = $this->prophesize(DonationRepository::class);
        $donationRepository->findWithMatchingReservationAboutToExpire(
            Argument::type(\DateTimeImmutable::class),
            Argument::type(\DateInterval::class),
        )->willReturn([$donation->getUuid()]);
        $donationRepository->findAndLockOneByUUID($donation->getUuid())->willReturn($donation);

        $donationService = $this->prophesize(DonationService::class);
        $donationService->cancel(Argument::any())->shouldNotBeCalled();

        $commandTester = new CommandTester($this->getCommand(
            $donationRepository,
            $donationService,
            paymentIntentStatus: PaymentIntent::STATUS_REQUIRES_PAYMENT_METHOD,
        ));
        $commandTester->execute([]);

        $this->assertSame(0, $commandTester->getStatusCode());
        $this->assertStringContainsString('Cancelled 0 donations with expiring reservations', $commandTester->getDisplay());
        $this->assertEquals(new \DateTimeImmutable('2026-01-01T12:25:00'), $donation->fundsReservedUntil);
    }

    public function testLeavesReservationToExpireWithWarningWhenPaymentAlreadySucceeded(): void
    {
        $donation = $this->donationWithReservationAtMaximum();
        $donationRepository = $this->prophesize(DonationRepository::class);
        $donationRepository->findWithMatchingReservationAboutToExpire(
            Argument::type(\DateTimeImmutable::class),
            Argument::type(\DateInterval::class),
        )->willReturn([$donation->getUuid()]);
        $donationRepository->findAndLockOneByUUID($donation->getUuid())->willReturn($donation);

        $donationService = $this->prophesize(DonationService::class);
        $donationService->cancel(Argument::any())->shouldNotBeCalled();

        $logger = $this->prophesize(LoggerInterface::class);
        $logger->warning(Argument::containingString('payment intent pi_test123 has status succeeded'))
            ->shouldBeCalledOnce();
        $logger->error(Argument::any())->shouldNotBeCalled();

        $commandTester = new CommandTester($this->getCommand(
            $donationRepository,
            $donationService,
            $logger,
            paymentIntentStatus: PaymentIntent::STATUS_SUCCEEDED,
        ));
        $commandTester->execute([]);

        $this->assertSame(0, $commandTester->getStatusCode());
        $this->assertStringContainsString('Cancelled 0 donations with expiring reservations', $commandTester->getDisplay());
        // Not extended, so ExpireMatchFunds will release the matching as normal.
        $this->assertEquals(new \DateTimeImmutable('2026-01-01T12:25:00'), $donation->fundsReservedUntil);
    }

    public function testSkipsDonationWhoseReservationHasNotReachedMaximum(): void
    {
        $donation = $this->donationWithReservationAtMaximum(reservationAtMaximum: false);
        $donationRepository = $this->prophesize(DonationRepository::class);
        $donationRepository->findWithMatchingReservationAboutToExpire(
            Argument::type(\DateTimeImmutable::class),
            Argument::type(\DateInterval::class),
        )->willReturn([$donation->getUuid()])->shouldBeCalledOnce();
        $donationRepository->findAndLockOneByUUID($donation->getUuid())->willReturn($donation)->shouldBeCalledOnce();

        $donationService = $this->prophesize(DonationService::class);
        $donationService->cancel(Argument::any())->shouldNotBeCalled();

        $commandTester = new CommandTester($this->getCommand($donationRepository, $donationService));
        $commandTester->execute([]);

        $this->assertSame(0, $commandTester->getStatusCode());
        $this->assertStringContainsString('Cancelled 0 donations with expiring reservations', $commandTester->getDisplay());
    }

    public function testContinuesWhenStripeCancellationFails(): void
    {
        $donation = $this->donationWithReservationAtMaximum();
        $donationRepository = $this->prophesize(DonationRepository::class);
        $donationRepository->findWithMatchingReservationAboutToExpire(
            Argument::type(\DateTimeImmutable::class),
            Argument::type(\DateInterval::class),
        )->willReturn([$donation->getUuid()])->shouldBeCalledOnce();
        $donationRepository->findAndLockOneByUUID($donation->getUuid())->willReturn($donation)->shouldBeCalledOnce();

        $donationService = $this->prophesize(DonationService::class);
        $donationService->cancel($donation)
            ->willThrow(new CouldNotCancelStripePaymentIntent('Stripe cancellation failed'))
            ->shouldBeCalledOnce();

        $logger = $this->prophesize(LoggerInterface::class);
        $logger->error(Argument::type('string'))->shouldBeCalledOnce();

        $commandTester = new CommandTester($this->getCommand($donationRepository, $donationService, $logger));
        $commandTester->execute([]);

        $this->assertSame(0, $commandTester->getStatusCode());
        $this->assertStringContainsString('Cancelled 0 donations with expiring reservations', $commandTester->getDisplay());
    }

    /**
     * @param ObjectProphecy<DonationRepository> $donationRepository
     * @param ObjectProphecy<DonationService> $donationService
     * @param ObjectProphecy<LoggerInterface>|null $logger
     */
    private function getCommand(
        ObjectProphecy $donationRepository,
        ObjectProphecy $donationService,
        ?ObjectProphecy $logger = null,
        string $paymentIntentStatus = PaymentIntent::STATUS_REQUIRES_ACTION,
    ): CancelDonationsWithExpiringReservations {
        $stripe = $this->prophesize(Stripe::class);
        $stripe->retrievePaymentIntent('pi_test123')
            ->willReturn(PaymentIntent::constructFrom(['id' => 'pi_test123', 'status' => $paymentIntentStatus]));

        $entityManager = $this->prophesize(EntityManagerInterface::class);
        $entityManager->wrapInTransaction(Argument::type(\Closure::class))
            ->will(/** @param list<\Closure> $args */ fn(array $args): mixed => $args[0]());

        $command = new CancelDonationsWithExpiringReservations(
            $donationRepository->reveal(),
            $donationService->reveal(),
            $stripe->reveal(),
            $entityManager->reveal(),
            new MockClock(self::NOW),
            $logger?->reveal() ?? new NullLogger(),
        );
        $command->setLockFactory(new LockFactory(new AlwaysAvailableLockStore()));
        $command->setLogger(new NullLogger());

        return $command;
    }

    private function donationWithReservationAtMaximum(bool $reservationAtMaximum = true): Donation
    {
        $donation = self::someDonation(
            transactionId: 'pi_test123',
            createdAt: new \DateTimeImmutable('2026-01-01T12:00:00'),
        );
        $donation->reserveFundsUntil(new \DateTimeImmutable(
            $reservationAtMaximum ? '2026-01-01T12:25:00' : '2026-01-01T12:24:00'
        ));
        $fund = new Fund('GBP', 'Test fund', null, null, FundType::Pledge);
        $campaignFunding = new CampaignFunding($fund, '10.00', '10.00');
        $donation->addFundingWithdrawal(new FundingWithdrawal($campaignFunding, $donation, '1.00'));

        return $donation;
    }
}
