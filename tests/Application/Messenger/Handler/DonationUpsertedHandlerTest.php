<?php

declare(strict_types=1);

namespace MatchBot\Tests\Application\Messenger\Handler;

use MatchBot\Application\Messenger\DonationUpserted;
use MatchBot\Application\Messenger\Handler\DonationUpsertedHandler;
use MatchBot\Domain\DonationRepository;
use MatchBot\Domain\DonationStatus;
use MatchBot\Tests\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Prophecy\Prophecy\ObjectProphecy;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;

class DonationUpsertedHandlerTest extends TestCase
{
    use ProphecyTrait;

    /** @var ObjectProphecy<DonationRepository>  */
    private ObjectProphecy $donationRepositoryProphecy;

    #[\Override]
    public function setUp(): void
    {
        $this->donationRepositoryProphecy = $this->prophesize(DonationRepository::class);
    }

    public function testItPushesOneDonationToSf(): void
    {
        $message = self::someUpsertedMessage();

        $this->donationRepositoryProphecy->push($message)->shouldBeCalledOnce();

        $sut = new DonationUpsertedHandler(
            $this->donationRepositoryProphecy->reveal(),
            new NullLogger(),
            new MockClock(),
        );

        $sut->__invoke($message);
    }

    /**
     * We catch any \Throwable so should get an alarm while Messenger still `ack()`s the message.
     */
    public function testItLogsErrorIfDonationCannotBePushed(): void
    {
        $message = self::someUpsertedMessage();

        $this->donationRepositoryProphecy->push($message)
            ->willThrow(new \Exception('Failed to push to SF'));

        $loggerWithOneError = $this->prophesize(LoggerInterface::class);
        $loggerWithOneError->info(Argument::type('string'));
        $loggerWithOneError->error(Argument::type('string'))->shouldBeCalledOnce();

        $sut = new DonationUpsertedHandler(
            $this->donationRepositoryProphecy->reveal(),
            $loggerWithOneError->reveal(),
            new MockClock(),
        );

        $sut->__invoke($message);
    }

    public function testItDelaysForRemainingWindowWhenDonationIsSuccessfulAndRecent(): void
    {
        $donation = self::someDonation(collected: true);
        $message = DonationUpserted::fromDonation($donation);
        static::assertIsArray($message->jsonSnapshot);
        $message->jsonSnapshot[DonationUpserted::SNAPSHOT_TAKEN_AT] = '2026-12-01T15:00:00+00:00';

        $clock = new MockClock('2026-12-01T15:00:01+00:00'); // 1 second elapsed

        $this->donationRepositoryProphecy->push($message)->shouldBeCalledOnce();

        $sut = new DonationUpsertedHandler(
            $this->donationRepositoryProphecy->reveal(),
            new NullLogger(),
            $clock,
        );

        $sut->__invoke($message);

        // 3.0s required - 1.0s elapsed = 2.0s slept
        static::assertEquals(new \DateTimeImmutable('2026-12-01T15:00:03+00:00'), $clock->now());
    }

    public function testItDoesNotDelayWhenDonationIsSuccessfulAndAlreadyOlderThanThreeSeconds(): void
    {
        $donation = self::someDonation(collected: true);
        $message = DonationUpserted::fromDonation($donation);
        static::assertIsArray($message->jsonSnapshot);
        $message->jsonSnapshot[DonationUpserted::SNAPSHOT_TAKEN_AT] = '2026-12-01T15:00:00+00:00';

        $clock = new MockClock('2026-12-01T15:00:05+00:00'); // 5 seconds elapsed (backlog)

        $this->donationRepositoryProphecy->push($message)->shouldBeCalledOnce();

        $sut = new DonationUpsertedHandler(
            $this->donationRepositoryProphecy->reveal(),
            new NullLogger(),
            $clock,
        );

        $sut->__invoke($message);

        // No sleep occurred because 5s > 3s
        static::assertEquals(new \DateTimeImmutable('2026-12-01T15:00:05+00:00'), $clock->now());
    }

    public function testItDoesNotDelayWhenDonationIsNotSuccessful(): void
    {
        $donation = self::someDonation(collected: false); // Pending status
        static::assertSame(DonationStatus::Pending, $donation->getDonationStatus());

        $message = DonationUpserted::fromDonation($donation);
        static::assertIsArray($message->jsonSnapshot);
        $message->jsonSnapshot[DonationUpserted::SNAPSHOT_TAKEN_AT] = '2026-12-01T15:00:00+00:00';

        $clock = new MockClock('2026-12-01T15:00:00+00:00'); // 0 seconds elapsed

        $this->donationRepositoryProphecy->push($message)->shouldBeCalledOnce();

        $sut = new DonationUpsertedHandler(
            $this->donationRepositoryProphecy->reveal(),
            new NullLogger(),
            $clock,
        );

        $sut->__invoke($message);

        // No sleep occurred for non-successful donations
        static::assertEquals(new \DateTimeImmutable('2026-12-01T15:00:00+00:00'), $clock->now());
    }

    public function testItCapsDelayAtThreeSecondsIfClockSkewMakesTimestampInTheFuture(): void
    {
        $donation = self::someDonation(collected: true);
        $message = DonationUpserted::fromDonation($donation);
        static::assertIsArray($message->jsonSnapshot);
        $message->jsonSnapshot[DonationUpserted::SNAPSHOT_TAKEN_AT] = '2026-12-01T15:00:10+00:00'; // 10s in future

        $clock = new MockClock('2026-12-01T15:00:00+00:00');

        $this->donationRepositoryProphecy->push($message)->shouldBeCalledOnce();

        $sut = new DonationUpsertedHandler(
            $this->donationRepositoryProphecy->reveal(),
            new NullLogger(),
            $clock,
        );

        $sut->__invoke($message);

        // Slept capped at 3.0 seconds
        static::assertEquals(new \DateTimeImmutable('2026-12-01T15:00:03+00:00'), $clock->now());
    }

    public function testItDoesNotDelayWhenSnapshotIsNull(): void
    {
        $donation = self::someDonation();
        $message = DonationUpserted::fromDonation($donation);
        $message->jsonSnapshot = null;

        $clock = new MockClock('2026-12-01T15:00:00+00:00');

        $this->donationRepositoryProphecy->push($message)->shouldBeCalledOnce();

        $sut = new DonationUpsertedHandler(
            $this->donationRepositoryProphecy->reveal(),
            new NullLogger(),
            $clock,
        );

        $sut->__invoke($message);

        static::assertEquals(new \DateTimeImmutable('2026-12-01T15:00:00+00:00'), $clock->now());
    }
}
