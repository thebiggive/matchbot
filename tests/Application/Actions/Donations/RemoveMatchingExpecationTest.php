<?php

declare(strict_types=1);

namespace MatchBot\Tests\Application\Actions\Donations;

use Doctrine\ORM\EntityManagerInterface;
use GuzzleHttp\Psr7\ServerRequest;
use MatchBot\Application\Actions\Donations\RemoveMatchingExpecation;
use MatchBot\Application\Settings;
use MatchBot\Client\NotFoundException;
use MatchBot\Domain\Donation;
use MatchBot\Domain\DonationRepository;
use MatchBot\Domain\DonationStatus;
use MatchBot\Domain\Money;
use MatchBot\Tests\TestCase;
use Prophecy\Argument;
use Psr\Log\NullLogger;
use Ramsey\Uuid\Uuid;
use Laminas\Diactoros\Response;

class RemoveMatchingExpecationTest extends TestCase
{
    public function testSuccessForPendingDonation(): void
    {
        $donation = self::someDonation();
        $this->assertSame(DonationStatus::Pending, $donation->getDonationStatus());
        $donation->setExpectedMatchAmount(Money::fromNumericStringGBP('10.00'));

        $donationRepositoryProphecy = $this->prophesize(DonationRepository::class);
        $donationRepositoryProphecy->findAndLockOneByUUID($donation->getUuid())->willReturn($donation);

        $entityManagerProphecy = $this->prophesize(EntityManagerInterface::class);
        $entityManagerProphecy->wrapInTransaction(Argument::type(\Closure::class))
            ->will(/** @param list<\Closure> $args */ fn(array $args): mixed => $args[0]());
        $entityManagerProphecy->flush()->shouldBeCalledOnce();

        $settings = Settings::fromEnvVars(getenv());

        $sut = new RemoveMatchingExpecation(
            new NullLogger(),
            $donationRepositoryProphecy->reveal(),
            $entityManagerProphecy->reveal(),
            $settings,
        );

        $response = $sut->__invoke(
            new ServerRequest('POST', '/uri-not-relevant'),
            new Response(),
            ['donationId' => $donation->getUuid()->toString()]
        );

        $this->assertSame(200, $response->getStatusCode());
        /** @var array{status: string, donation: array{matchedAmount: int|float}} $body */
        $body = \json_decode((string)$response->getBody(), true);
        $this->assertSame('success', $body['status']);
        $this->assertEquals(0, $body['donation']['matchedAmount']);
    }

    public function testRejectsForCollectedDonation(): void
    {
        $donation = self::someDonation();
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

        $donationRepositoryProphecy = $this->prophesize(DonationRepository::class);
        $donationRepositoryProphecy->findAndLockOneByUUID($donation->getUuid())->willReturn($donation);

        $entityManagerProphecy = $this->prophesize(EntityManagerInterface::class);
        $entityManagerProphecy->wrapInTransaction(Argument::type(\Closure::class))
            ->will(/** @param list<\Closure> $args */ fn(array $args): mixed => $args[0]());
        $entityManagerProphecy->flush()->shouldNotBeCalled();

        $settings = Settings::fromEnvVars(getenv());

        $sut = new RemoveMatchingExpecation(
            new NullLogger(),
            $donationRepositoryProphecy->reveal(),
            $entityManagerProphecy->reveal(),
            $settings,
        );

        $response = $sut->__invoke(
            new ServerRequest('POST', '/uri-not-relevant'),
            new Response(),
            ['donationId' => $donation->getUuid()->toString()]
        );

        $this->assertSame(400, $response->getStatusCode());
        /** @var array{error: array{description: string}} $body */
        $body = \json_decode((string)$response->getBody(), true);
        $this->assertSame('Cannot remove matching expectation for non-pending donation', $body['error']['description']);
    }

    public function testRejectsForCancelledDonation(): void
    {
        $donation = self::someDonation();
        $donation->cancel();
        $this->assertSame(DonationStatus::Cancelled, $donation->getDonationStatus());

        $donationRepositoryProphecy = $this->prophesize(DonationRepository::class);
        $donationRepositoryProphecy->findAndLockOneByUUID($donation->getUuid())->willReturn($donation);

        $entityManagerProphecy = $this->prophesize(EntityManagerInterface::class);
        $entityManagerProphecy->wrapInTransaction(Argument::type(\Closure::class))
            ->will(/** @param list<\Closure> $args */ fn(array $args): mixed => $args[0]());
        $entityManagerProphecy->flush()->shouldNotBeCalled();

        $settings = Settings::fromEnvVars(getenv());

        $sut = new RemoveMatchingExpecation(
            new NullLogger(),
            $donationRepositoryProphecy->reveal(),
            $entityManagerProphecy->reveal(),
            $settings,
        );

        $response = $sut->__invoke(
            new ServerRequest('POST', '/uri-not-relevant'),
            new Response(),
            ['donationId' => $donation->getUuid()->toString()]
        );

        $this->assertSame(400, $response->getStatusCode());
        /** @var array{error: array{description: string}} $body */
        $body = \json_decode((string)$response->getBody(), true);
        $this->assertSame('Cannot remove matching expectation for non-pending donation', $body['error']['description']);
    }

    public function testNotFound(): void
    {
        $donationId = Uuid::uuid4();

        $donationRepositoryProphecy = $this->prophesize(DonationRepository::class);
        $donationRepositoryProphecy->findAndLockOneByUUID($donationId)->willReturn(null);

        $entityManagerProphecy = $this->prophesize(EntityManagerInterface::class);
        $entityManagerProphecy->wrapInTransaction(Argument::type(\Closure::class))
            ->will(/** @param list<\Closure> $args */ fn(array $args): mixed => $args[0]());

        $settings = Settings::fromEnvVars(getenv());

        $sut = new RemoveMatchingExpecation(
            new NullLogger(),
            $donationRepositoryProphecy->reveal(),
            $entityManagerProphecy->reveal(),
            $settings,
        );

        $this->expectException(NotFoundException::class);

        $sut->__invoke(
            new ServerRequest('POST', '/uri-not-relevant'),
            new Response(),
            ['donationId' => $donationId->toString()]
        );
    }
}
