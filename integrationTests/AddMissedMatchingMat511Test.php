<?php

namespace MatchBot\IntegrationTests;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use MatchBot\Application\Assertion;
use MatchBot\Application\Commands\AddMissedMatchingMat511;
use MatchBot\Application\HttpModels\DonationCreate;
use MatchBot\Application\Matching\Adapter;
use MatchBot\Application\Matching\Allocator;
use MatchBot\Application\Messenger\DonationMatchingShouldBeChecked;
use MatchBot\Application\Messenger\Handler\DonationMatchCheckHandler;
use MatchBot\Domain\Campaign;
use MatchBot\Domain\CampaignFundingRepository;
use MatchBot\Domain\CampaignRepository;
use MatchBot\Domain\Donation;
use MatchBot\Domain\DonationRepository;
use MatchBot\Domain\FundType;
use MatchBot\Domain\Money;
use MatchBot\Domain\PaymentMethodType;
use MatchBot\Domain\PersonId;
use MatchBot\Tests\Application\Commands\AlwaysAvailableLockStore;
use Prophecy\Argument;
use Prophecy\Prophecy\ObjectProphecy;
use Psr\Log\NullLogger;
use Random\Randomizer;
use Stripe\PaymentIntent;
use Stripe\Service\PaymentIntentService;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\RoutableMessageBus;

/**
 * Covers the one-off MAT-511 repair command, which re-queues donations that had their match funding released
 * in error after they were collected.
 */
class AddMissedMatchingMat511Test extends IntegrationTest
{
    private Campaign $campaign;

    /** @var ObjectProphecy<RoutableMessageBus> */
    private ObjectProphecy $messageBusProphecy;

    /** @var list<DonationMatchingShouldBeChecked> */
    public array $dispatchedMessages = [];

    /** @var ObjectProphecy<PaymentIntentService> */
    private ObjectProphecy $stripePaymentIntentsProphecy;

    #[\Override]
    public function setUp(): void
    {
        parent::setUp();

        $this->stripePaymentIntentsProphecy = $this->setUpFakeStripeClient();
        $this->campaign = $this->prepareCampaignWithFunding(amountInPounds: 10_000);

        $this->dispatchedMessages = [];
        $test = $this;
        $this->messageBusProphecy = $this->prophesize(RoutableMessageBus::class);
        $this->messageBusProphecy->dispatch(Argument::type(Envelope::class), Argument::cetera())
            ->will(function (array $args) use ($test): Envelope {
                /** @var Envelope $envelope */
                $envelope = $args[0];
                $message = $envelope->getMessage();
                \assert($message instanceof DonationMatchingShouldBeChecked);
                $test->dispatchedMessages[] = $message;

                return $envelope;
            });
    }

    public function testRestoresMatchingForCollectedDonationWhoseMatchingWasReleasedInError(): void
    {
        // arrange
        $donation = $this->prepareDonation(amountInPounds: 100, expectedMatchInPounds: 100);
        $this->allocateMatching($donation);
        $this->collect($donation);
        $this->releaseMatchingInError($donation);
        $this->assertSame('0.00', $donation->getFundingWithdrawalTotal());

        // act
        $this->runCommand();

        // assert - the command queued exactly this donation, as the final message of its job.
        $queuedUuids = $this->queuedUuids();
        $this->assertContains($donation->getUuid()->toString(), $queuedUuids);
        $finalMessages = array_filter($this->dispatchedMessages, static fn($m) => $m->areFinalDonations);
        $this->assertCount(1, $finalMessages);

        // assert - redistribution would touch more funds than we want before campaign close, so it's skipped.
        foreach ($this->dispatchedMessages as $queuedMessage) {
            $this->assertFalse($queuedMessage->redistributeFunds);
        }

        // assert - Stripe metadata is brought back in line with the restored matching.
        $this->stripePaymentIntentsProphecy->update(
            $donation->getTransactionId(),
            ['metadata' => ['matchedAmount' => '100.00']],
        )->shouldBeCalledOnce()->willReturn(new PaymentIntent());

        // act - run the real handler that would normally be invoked by the queue consumer
        $this->handleQueuedMessages();

        // assert - matching has been restored as new withdrawals, and the released ones are retained for audit.
        $em = $this->getService(EntityManagerInterface::class);
        $em->clear();
        $reloaded = $this->getService(DonationRepository::class)->find($donation->getId());
        Assertion::notNull($reloaded);

        $this->assertSame('100.00', $reloaded->getFundingWithdrawalTotal());
        $this->assertCount(1, $reloaded->getFundingWithdrawals());
        $this->assertCount(2, $reloaded->getFundingWithdrawalsIncludingReleased());
    }

    public function testRunningCommandAndHandlerTwiceDoesNotDoubleMatch(): void
    {
        $donation = $this->prepareDonation(amountInPounds: 100, expectedMatchInPounds: 100);
        $this->allocateMatching($donation);
        $this->collect($donation);
        $this->releaseMatchingInError($donation);

        // Only the first run allocates anything, so only that run updates Stripe.
        $this->stripePaymentIntentsProphecy->update(Argument::cetera())
            ->shouldBeCalledOnce()->willReturn(new PaymentIntent());

        $this->runCommand();
        $this->handleQueuedMessages();

        $this->dispatchedMessages = [];
        $this->runCommand();
        $this->handleQueuedMessages();

        $em = $this->getService(EntityManagerInterface::class);
        $em->clear();
        $reloaded = $this->getService(DonationRepository::class)->find($donation->getId());
        Assertion::notNull($reloaded);

        $this->assertSame('100.00', $reloaded->getFundingWithdrawalTotal());
    }

    public function testOnlyQueuesDonationsThatLostMatchingInError(): void
    {
        // The donation we do want to repair.
        $affected = $this->prepareDonation(amountInPounds: 100, expectedMatchInPounds: 100);
        $this->allocateMatching($affected);
        $this->collect($affected);
        $this->releaseMatchingInError($affected);

        // Collected, but its matching is intact, so nothing to restore.
        $stillMatched = $this->prepareDonation(amountInPounds: 100, expectedMatchInPounds: 100);
        $this->allocateMatching($stillMatched);
        $this->collect($stillMatched);

        // Pending donation with released matching is the normal result of expiry; must not be re-matched.
        $expiredPending = $this->prepareDonation(amountInPounds: 100, expectedMatchInPounds: 100);
        $this->allocateMatching($expiredPending);
        $this->releaseMatchingInError($expiredPending);

        // Collected donation where the donor never expected matching.
        $noMatchExpected = $this->prepareDonation(amountInPounds: 100, expectedMatchInPounds: 0);
        $this->allocateMatching($noMatchExpected);
        $this->collect($noMatchExpected);
        $this->releaseMatchingInError($noMatchExpected);

        $this->runCommand();

        $queuedUuids = $this->queuedUuids();
        $this->assertContains($affected->getUuid()->toString(), $queuedUuids);
        $this->assertNotContains($stillMatched->getUuid()->toString(), $queuedUuids);
        $this->assertNotContains($expiredPending->getUuid()->toString(), $queuedUuids);
        $this->assertNotContains($noMatchExpected->getUuid()->toString(), $queuedUuids);
    }

    public function testDoesNotDispatchAnythingWhenNoDonationsAreAffected(): void
    {
        $stillMatched = $this->prepareDonation(amountInPounds: 100, expectedMatchInPounds: 100);
        $this->allocateMatching($stillMatched);
        $this->collect($stillMatched);

        $this->runCommand();

        $this->assertNotContains($stillMatched->getUuid()->toString(), $this->queuedUuids());
    }

    /**
     * @return list<string>
     */
    private function queuedUuids(): array
    {
        $uuids = [];
        foreach ($this->dispatchedMessages as $message) {
            array_push($uuids, ...$message->donationUuids);
        }

        return $uuids;
    }

    private function runCommand(): void
    {
        $command = new AddMissedMatchingMat511(
            connection: $this->getService(Connection::class),
            bus: $this->messageBusProphecy->reveal(),
        );
        $command->setLockFactory(new LockFactory(new AlwaysAvailableLockStore()));
        $command->setLogger(new NullLogger());

        $exitCode = $command->run(new ArrayInput([]), new BufferedOutput());
        $this->assertSame(0, $exitCode);
    }

    private function handleQueuedMessages(): void
    {
        $handler = $this->getService(DonationMatchCheckHandler::class);
        foreach ($this->dispatchedMessages as $message) {
            $handler($message);
        }
    }

    private function prepareDonation(int $amountInPounds, int $expectedMatchInPounds): Donation
    {
        $donation = Donation::fromApiModel(new DonationCreate(
            currencyCode: 'GBP',
            donationAmount: (string) $amountInPounds,
            projectId: 'projectid012345678',
            psp: 'stripe',
            pspMethodType: PaymentMethodType::Card,
        ), $this->campaign, PersonId::nil());

        $donation->setTransactionId('pi_' . $this->randomString());
        $donation->setSalesforceId(substr('006' . $this->randomString(), 0, 18));
        $donation->setExpectedMatchAmount(Money::fromPoundsGBP($expectedMatchInPounds));

        $em = $this->getService(EntityManagerInterface::class);
        $em->persist($donation);
        $em->flush();

        return $donation;
    }

    private function allocateMatching(Donation $donation): void
    {
        $this->getService(Allocator::class)->allocateMatchFunds($donation);
        $this->getService(EntityManagerInterface::class)->flush();
    }

    private function collect(Donation $donation): void
    {
        $randomizer = new Randomizer();
        $donation->collectFromStripeCharge(
            chargeId: 'chg' . $randomizer->getBytesFromString('0123456789abcdef', 10),
            totalPaidFractional: (int) ((float) $donation->getAmount() * 100.0),
            transferId: 'tsf' . $randomizer->getBytesFromString('0123456789abcdef', 10),
            cardBrand: null,
            cardCountry: null,
            originalFeeFractional: '0',
            chargeCreationTimestamp: time(),
        );

        $this->getService(EntityManagerInterface::class)->flush();
    }

    /**
     * Reproduces the production fault: matching released through the Allocator regardless of donation status.
     */
    private function releaseMatchingInError(Donation $donation): void
    {
        $em = $this->getService(EntityManagerInterface::class);
        $em->wrapInTransaction(function () use ($donation) {
            /** @psalm-suppress InternalMethod */
            $this->getService(Allocator::class)->releaseMatchFunds($donation);
        });
        $em->flush();
    }

    private function prepareCampaignWithFunding(int $amountInPounds): Campaign
    {
        ['campaignId' => $campaignId] = $this->addCampaignAndCharityToDB(
            campaignSfId: $this->randomString(),
            campaignOpen: true,
        );

        $campaign = $this->getService(CampaignRepository::class)->find($campaignId);
        Assertion::notNull($campaign);

        ['campaignFundingId' => $campaignFundingId] = $this->addFunding(
            campaignId: $campaignId,
            amountInPounds: $amountInPounds,
            fundType: FundType::ChampionFund,
        );

        $campaignFunding = $this->getService(CampaignFundingRepository::class)->find($campaignFundingId);
        Assertion::notNull($campaignFunding);
        $this->getService(Adapter::class)->addAmount(
            $campaignFunding,
            (string) $amountInPounds,
            null,
            'AddMissedMatchingMat511Test::prepareCampaignWithFunding',
        );

        return $campaign;
    }
}
