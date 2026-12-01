<?php

declare(strict_types=1);

namespace MatchBot\Tests\Application\Messenger\Handler;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\UnitOfWork;
use MatchBot\Application\Messenger\Handler\MandateUpsertedHandler;
use MatchBot\Application\Messenger\MandateUpserted;
use MatchBot\Client\BadRequestException;
use MatchBot\Client\Mandate as MandateClient;
use MatchBot\Domain\DonationRepository;
use MatchBot\Domain\DonorAccount;
use MatchBot\Domain\DonorName;
use MatchBot\Domain\EmailAddress;
use MatchBot\Domain\Salesforce18Id;
use MatchBot\Domain\StripeCustomerId;
use MatchBot\Tests\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Prophecy\Prophecy\ObjectProphecy;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\RoutableMessageBus;

class MandateUpsertedHandlerTest extends TestCase
{
    use ProphecyTrait;

    /** @var ObjectProphecy<MandateClient> */
    private ObjectProphecy $mandateClientProphecy;

    /** @var ObjectProphecy<RoutableMessageBus> */
    private ObjectProphecy $busProphecy;

    /** @var ObjectProphecy<DonationRepository> */
    private ObjectProphecy $donationRepositoryProphecy;

    /** @var ObjectProphecy<EntityManagerInterface> */
    private ObjectProphecy $entityManagerProphecy;

    #[\Override]
    public function setUp(): void
    {
        $this->mandateClientProphecy = $this->prophesize(MandateClient::class);
        $this->busProphecy = $this->prophesize(RoutableMessageBus::class);
        $this->donationRepositoryProphecy = $this->prophesize(DonationRepository::class);
        $this->entityManagerProphecy = $this->prophesize(EntityManagerInterface::class);

        $unitOfWork = $this->prophesize(UnitOfWork::class);
        $unitOfWork->getIdentityMap()->willReturn([]);
        $this->entityManagerProphecy->getUnitOfWork()->willReturn($unitOfWork->reveal());
    }

    private function createMandateMessage(
        string $status = 'Active',
        string $snapshotTime = '2026-12-01T15:00:00+00:00'
    ): MandateUpserted {
        $mandate = TestCase::someMandate();
        $donor = new DonorAccount(
            $mandate->donorId(),
            EmailAddress::of('test@example.com'),
            DonorName::of('Test', 'Donor'),
            StripeCustomerId::of('cus_123'),
            null,
            false,
        );

        $message = MandateUpserted::fromMandate($mandate, $donor);
        $message->jsonSnapshot['status'] = $status;
        $message->jsonSnapshot[MandateUpserted::SNAPSHOT_TAKEN_AT] = $snapshotTime;

        return $message;
    }

    public function testItDelaysForRemainingWindowWhenMandateIsActiveAndRecent(): void
    {
        $message = $this->createMandateMessage(status: 'Active', snapshotTime: '2026-12-01T15:00:00+00:00');
        $clock = new MockClock('2026-12-01T15:00:01+00:00'); // 1 second elapsed

        $sfId = Salesforce18Id::ofRegularGivingMandate('a051r00001ABCDE123');
        $this->mandateClientProphecy->createOrUpdate($message)->willReturn($sfId)->shouldBeCalledOnce();

        $query = $this->prophesize(\Doctrine\ORM\Query::class);
        $query->setParameter(Argument::type('string'), Argument::any())->willReturn($query->reveal());
        $query->execute()->willReturn(1);
        $this->entityManagerProphecy->createQuery(Argument::type('string'))->willReturn($query->reveal());
        $this->donationRepositoryProphecy->findAllForMandate(Argument::any())->willReturn([]);

        $sut = new MandateUpsertedHandler(
            new NullLogger(),
            $this->mandateClientProphecy->reveal(),
            $this->busProphecy->reveal(),
            $this->donationRepositoryProphecy->reveal(),
            $this->entityManagerProphecy->reveal(),
            $clock,
        );

        $sut->__invoke($message);

        // 3.0s required - 1.0s elapsed = 2.0s slept
        static::assertEquals(new \DateTimeImmutable('2026-12-01T15:00:03+00:00'), $clock->now());
    }

    public function testItDelaysForRemainingWindowWhenMandateIsCancelledAndRecent(): void
    {
        $message = $this->createMandateMessage(status: 'Cancelled', snapshotTime: '2026-12-01T15:00:00+00:00');
        $clock = new MockClock('2026-12-01T15:00:02+00:00'); // 2 seconds elapsed

        $sfId = Salesforce18Id::ofRegularGivingMandate('a051r00001ABCDE123');
        $this->mandateClientProphecy->createOrUpdate($message)->willReturn($sfId)->shouldBeCalledOnce();

        $query = $this->prophesize(\Doctrine\ORM\Query::class);
        $query->setParameter(Argument::type('string'), Argument::any())->willReturn($query->reveal());
        $query->execute()->willReturn(1);
        $this->entityManagerProphecy->createQuery(Argument::type('string'))->willReturn($query->reveal());
        $this->donationRepositoryProphecy->findAllForMandate(Argument::any())->willReturn([]);

        $sut = new MandateUpsertedHandler(
            new NullLogger(),
            $this->mandateClientProphecy->reveal(),
            $this->busProphecy->reveal(),
            $this->donationRepositoryProphecy->reveal(),
            $this->entityManagerProphecy->reveal(),
            $clock,
        );

        $sut->__invoke($message);

        // 6.0s required - 2.0s elapsed = 4.0s slept
        static::assertEquals(new \DateTimeImmutable('2026-12-01T15:00:06+00:00'), $clock->now());
    }

    public function testItDoesNotDelayWhenMandateIsActiveAndAlreadyOlderThanThreeSeconds(): void
    {
        $message = $this->createMandateMessage(status: 'Active', snapshotTime: '2026-12-01T15:00:00+00:00');
        $clock = new MockClock('2026-12-01T15:00:05+00:00'); // 5 seconds elapsed (backlog)

        $sfId = Salesforce18Id::ofRegularGivingMandate('a051r00001ABCDE123');
        $this->mandateClientProphecy->createOrUpdate($message)->willReturn($sfId)->shouldBeCalledOnce();

        $query = $this->prophesize(\Doctrine\ORM\Query::class);
        $query->setParameter(Argument::type('string'), Argument::any())->willReturn($query->reveal());
        $query->execute()->willReturn(1);
        $this->entityManagerProphecy->createQuery(Argument::type('string'))->willReturn($query->reveal());
        $this->donationRepositoryProphecy->findAllForMandate(Argument::any())->willReturn([]);

        $sut = new MandateUpsertedHandler(
            new NullLogger(),
            $this->mandateClientProphecy->reveal(),
            $this->busProphecy->reveal(),
            $this->donationRepositoryProphecy->reveal(),
            $this->entityManagerProphecy->reveal(),
            $clock,
        );

        $sut->__invoke($message);

        // No sleep occurred because 5s > 3s
        static::assertEquals(new \DateTimeImmutable('2026-12-01T15:00:05+00:00'), $clock->now());
    }

    public function testItDoesNotDelayWhenMandateIsPending(): void
    {
        $message = $this->createMandateMessage(status: 'Pending', snapshotTime: '2026-12-01T15:00:00+00:00');
        $clock = new MockClock('2026-12-01T15:00:00+00:00');

        $sfId = Salesforce18Id::ofRegularGivingMandate('a051r00001ABCDE123');
        $this->mandateClientProphecy->createOrUpdate($message)->willReturn($sfId)->shouldBeCalledOnce();

        $query = $this->prophesize(\Doctrine\ORM\Query::class);
        $query->setParameter(Argument::type('string'), Argument::any())->willReturn($query->reveal());
        $query->execute()->willReturn(1);
        $this->entityManagerProphecy->createQuery(Argument::type('string'))->willReturn($query->reveal());
        $this->donationRepositoryProphecy->findAllForMandate(Argument::any())->willReturn([]);

        $sut = new MandateUpsertedHandler(
            new NullLogger(),
            $this->mandateClientProphecy->reveal(),
            $this->busProphecy->reveal(),
            $this->donationRepositoryProphecy->reveal(),
            $this->entityManagerProphecy->reveal(),
            $clock,
        );

        $sut->__invoke($message);

        // No sleep occurred for Pending
        static::assertEquals(new \DateTimeImmutable('2026-12-01T15:00:00+00:00'), $clock->now());
    }

    public function testItCapsDelayAtRequiredSecondsWhenTimestampIsInFuture(): void
    {
        $message = $this->createMandateMessage(status: 'Active', snapshotTime: '2026-12-01T15:00:10+00:00'); // 10s future
        $clock = new MockClock('2026-12-01T15:00:00+00:00');

        $sfId = Salesforce18Id::ofRegularGivingMandate('a051r00001ABCDE123');
        $this->mandateClientProphecy->createOrUpdate($message)->willReturn($sfId)->shouldBeCalledOnce();

        $query = $this->prophesize(\Doctrine\ORM\Query::class);
        $query->setParameter(Argument::type('string'), Argument::any())->willReturn($query->reveal());
        $query->execute()->willReturn(1);
        $this->entityManagerProphecy->createQuery(Argument::type('string'))->willReturn($query->reveal());
        $this->donationRepositoryProphecy->findAllForMandate(Argument::any())->willReturn([]);

        $sut = new MandateUpsertedHandler(
            new NullLogger(),
            $this->mandateClientProphecy->reveal(),
            $this->busProphecy->reveal(),
            $this->donationRepositoryProphecy->reveal(),
            $this->entityManagerProphecy->reveal(),
            $clock,
        );

        $sut->__invoke($message);

        // Sleep capped at 3.0s
        static::assertEquals(new \DateTimeImmutable('2026-12-01T15:00:03+00:00'), $clock->now());
    }

    public function testItLogsErrorWhenClientThrowsBadRequest(): void
    {
        $message = $this->createMandateMessage();
        $this->mandateClientProphecy->createOrUpdate($message)
            ->willThrow(new BadRequestException('Invalid data'));

        $logger = $this->prophesize(LoggerInterface::class);
        $logger->info(Argument::type('string'));
        $logger->error(Argument::type('string'))->shouldBeCalledOnce();

        $sut = new MandateUpsertedHandler(
            $logger->reveal(),
            $this->mandateClientProphecy->reveal(),
            $this->busProphecy->reveal(),
            $this->donationRepositoryProphecy->reveal(),
            $this->entityManagerProphecy->reveal(),
            new MockClock(),
        );

        $sut->__invoke($message);
    }
}
