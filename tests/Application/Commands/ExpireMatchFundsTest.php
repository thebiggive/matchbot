<?php

declare(strict_types=1);

namespace MatchBot\Tests\Application\Commands;

use MatchBot\Application\Commands\ExpireMatchFunds;
use MatchBot\Client\Stripe;
use MatchBot\Client\StubStripeClient;
use MatchBot\Domain\Donation;
use MatchBot\Domain\DonationRepository;
use MatchBot\Domain\DonationService;
use MatchBot\Domain\DonationStatus;
use MatchBot\Tests\TestCase;
use Prophecy\Argument;
use Prophecy\Prophecy\ObjectProphecy;
use Psr\Log\NullLogger;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Lock\LockFactory;

class ExpireMatchFundsTest extends TestCase
{
    public function testNoExpiries(): void
    {
        $donationRepoProphecy = $this->prophesize(DonationRepository::class);
        $donationRepoProphecy->findWithExpiredMatching(Argument::type(\DateTimeImmutable::class))
            ->willReturn([])
            ->shouldBeCalledOnce();

        $donationServiceProphecy = $this->prophesize(DonationService::class);
        $donationServiceProphecy->releaseMatchFundsInTransaction(Argument::type(Donation::class))->shouldNotBeCalled();

        $commandTester = new CommandTester($this->getCommand($donationRepoProphecy, $donationServiceProphecy));
        $commandTester->execute([]);

        $expectedOutputLines = [
            'matchbot:expire-match-funds starting!',
            "Released 0 donations' matching",
            'matchbot:expire-match-funds complete!',
        ];
        $this->assertSame(implode("\n", $expectedOutputLines) . "\n", $commandTester->getDisplay());
        $this->assertSame(0, $commandTester->getStatusCode());
    }

    public function testTwoExpiries(): void
    {
        $donationRepoProphecy = $this->prophesize(DonationRepository::class);
        $donationRepoProphecy->findWithExpiredMatching(Argument::type(\DateTimeImmutable::class))->willReturn([
            Uuid::uuid4(),
            Uuid::uuid4(),
        ]);
        // Stripe is stubbed here anyway, not checking the metadata sync in this test for now -> ok to return null.
        $donationRepoProphecy->findOneByUUID(Argument::type(UuidInterface::class))->willReturn(null);

        $donationServiceProphecy = $this->prophesize(DonationService::class);
        $donationServiceProphecy->releaseMatchFundsInTransaction(Argument::type(UuidInterface::class))
            ->shouldBeCalledTimes(2);

        $commandTester = new CommandTester($this->getCommand($donationRepoProphecy, $donationServiceProphecy));
        $commandTester->execute([]);

        $expectedOutputLines = [
            'matchbot:expire-match-funds starting!',
            "Released 2 donations' matching",
            'matchbot:expire-match-funds complete!',
        ];
        $this->assertSame(implode("\n", $expectedOutputLines) . "\n", $commandTester->getDisplay());
        $this->assertSame(0, $commandTester->getStatusCode());
    }

    public function testUpdatesStripeMetadataForPendingDonation(): void
    {
        $donation = TestCase::someDonation(transactionId: 'pi_test123');
        $this->assertSame(DonationStatus::Pending, $donation->getDonationStatus());

        $donationRepoProphecy = $this->prophesize(DonationRepository::class);
        $donationRepoProphecy->findWithExpiredMatching(Argument::type(\DateTimeImmutable::class))->willReturn([
            $donation->getUuid(),
        ]);
        $donationRepoProphecy->findOneByUUID($donation->getUuid())->willReturn($donation);

        $donationServiceProphecy = $this->prophesize(DonationService::class);
        $donationServiceProphecy->releaseMatchFundsInTransaction($donation->getUuid())
            ->shouldBeCalledOnce();

        $stripeProphecy = $this->prophesize(Stripe::class);
        $stripeProphecy->updatePaymentIntent('pi_test123', Argument::type('array'))
            ->shouldBeCalledOnce();

        $commandTester = new CommandTester($this->getCommand($donationRepoProphecy, $donationServiceProphecy, $stripeProphecy->reveal()));
        $commandTester->execute([]);

        $this->assertSame(0, $commandTester->getStatusCode());
    }

    public function testSkipsStripeMetadataUpdateForCollectedDonation(): void
    {
        $donation = TestCase::someDonation(transactionId: 'pi_test123');
        $donation->collectFromStripeCharge(
            chargeId: 'ch_123',
            totalPaidFractional: 10000,
            transferId: 'tr_123',
            cardBrand: null,
            cardCountry: null,
            originalFeeFractional: '100',
            chargeCreationTimestamp: (new \DateTimeImmutable())->getTimestamp(),
        );
        $this->assertSame(DonationStatus::Collected, $donation->getDonationStatus());

        $donationRepoProphecy = $this->prophesize(DonationRepository::class);
        $donationRepoProphecy->findWithExpiredMatching(Argument::type(\DateTimeImmutable::class))->willReturn([
            $donation->getUuid(),
        ]);
        $donationRepoProphecy->findOneByUUID($donation->getUuid())->willReturn($donation);

        $donationServiceProphecy = $this->prophesize(DonationService::class);
        $donationServiceProphecy->releaseMatchFundsInTransaction($donation->getUuid())
            ->shouldBeCalledOnce();

        $stripeProphecy = $this->prophesize(Stripe::class);
        $stripeProphecy->updatePaymentIntent(Argument::any(), Argument::any())
            ->shouldNotBeCalled();

        $commandTester = new CommandTester($this->getCommand($donationRepoProphecy, $donationServiceProphecy, $stripeProphecy->reveal()));
        $commandTester->execute([]);

        $this->assertSame(0, $commandTester->getStatusCode());
    }

    public function testSkipsStripeMetadataUpdateForPendingDonationWithActiveReservation(): void
    {
        $donation = TestCase::someDonation(transactionId: 'pi_test123');
        $donation->reserveFundsUntil((new \DateTimeImmutable('now'))->modify('+5 minutes'));
        $this->assertSame(DonationStatus::Pending, $donation->getDonationStatus());

        $donationRepoProphecy = $this->prophesize(DonationRepository::class);
        $donationRepoProphecy->findWithExpiredMatching(Argument::type(\DateTimeImmutable::class))->willReturn([
            $donation->getUuid(),
        ]);
        $donationRepoProphecy->findOneByUUID($donation->getUuid())->willReturn($donation);

        $donationServiceProphecy = $this->prophesize(DonationService::class);
        $donationServiceProphecy->releaseMatchFundsInTransaction($donation->getUuid())
            ->shouldBeCalledOnce();

        $stripeProphecy = $this->prophesize(Stripe::class);
        $stripeProphecy->updatePaymentIntent(Argument::any(), Argument::any())
            ->shouldNotBeCalled();

        $commandTester = new CommandTester($this->getCommand($donationRepoProphecy, $donationServiceProphecy, $stripeProphecy->reveal()));
        $commandTester->execute([]);

        $this->assertSame(0, $commandTester->getStatusCode());
    }

    /**
     * @param ObjectProphecy<DonationRepository> $donationRepoProphecy
     * @param ObjectProphecy<DonationService> $donationServiceProphecy
     * @return ExpireMatchFunds
     */
    private function getCommand(
        ObjectProphecy $donationRepoProphecy,
        ObjectProphecy $donationServiceProphecy,
        ?Stripe $stripe = null,
    ): ExpireMatchFunds {
        $command = new ExpireMatchFunds(
            $donationRepoProphecy->reveal(),
            $donationServiceProphecy->reveal(),
            $stripe ?? new StubStripeClient(),
        );
        $command->setLockFactory(new LockFactory(new AlwaysAvailableLockStore()));
        $command->setLogger(new NullLogger());

        return $command;
    }
}
