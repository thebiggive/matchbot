<?php

declare(strict_types=1);

namespace MatchBot\IntegrationTests;

use Doctrine\ORM\EntityManagerInterface;
use GuzzleHttp\Psr7\ServerRequest;
use MatchBot\Application\Auth\SalesforceAuthMiddleware;
use MatchBot\Client\Stripe;
use MatchBot\Domain\DonationRepository;
use MatchBot\Domain\Money;
use MatchBot\Domain\RefundScope;
use MatchBot\Tests\TestCase;
use Prophecy\Argument;
use Ramsey\Uuid\Uuid;
use Slim\Exception\HttpBadRequestException;

class RefundDonationTest extends IntegrationTest
{
    public function testDonationCannotBeRefundedTwiceInQuickSuccession(): void
    {
        $campaign = $this->createCampaign(withUniqueSalesforceId: true);
        $donation = TestCase::someDonation(
            amount: '100',
            collected: true,
            transactionId: 'pi_' . bin2hex(random_bytes(12)),
            campaign: $campaign,
        );

        $this->em->persist($campaign->getCharity());
        $this->em->persist($campaign);
        $this->em->persist($donation);
        $this->em->flush();

        $totalRefunded = Money::zero();
        $refundRequestId = null;
        $stripe = $this->prophesize(Stripe::class);
        $stripe->createRefund(
            Argument::any(),
            Argument::any(),
            Argument::any(),
            Argument::any(),
            Argument::any(),
            Argument::any(),
        )
            ->shouldBeCalledOnce()
            ->will(function (array $args) use (&$totalRefunded, &$refundRequestId): \Stripe\Refund {
                \assert($args[3] instanceof Money);
                $totalRefunded = $totalRefunded->plus($args[3]);
                $refundRequestId = $args[5];

                return new \Stripe\Refund();
            });
        $this->getContainer()->set(Stripe::class, $stripe->reveal());

        $body = '{"scope":"full"}';
        $requestUri = '/v1/donations/' . $donation->getUuid()->toString() . '/refund';

        for ($requestNumber = 0; $requestNumber < 2; $requestNumber++) {
            // A new entity manager state per request mirrors separate web requests.
            $this->getService(EntityManagerInterface::class)->clear();

            $request = new ServerRequest(
                method: 'POST',
                uri: $requestUri,
                headers: [
                    SalesforceAuthMiddleware::HEADER_NAME => TestCase::getSalesforceAuthValue($body),
                ],
                body: $body,
            );

            if ($requestNumber === 1) {
                try {
                    $this->getApp()->handle($request);
                    $this->fail('The second refund request should be rejected');
                } catch (HttpBadRequestException $exception) {
                    $this->assertSame(400, $exception->getCode());
                }

                continue;
            }

            $response = $this->getApp()->handle($request);
            $this->assertSame(200, $response->getStatusCode());
        }

        $this->assertIsString($refundRequestId);
        $this->assertTrue(Uuid::isValid($refundRequestId));
        $persistedDonation = $this->getService(DonationRepository::class)->findOneByUUID($donation->getUuid());
        $this->assertNotNull($persistedDonation);
        $this->assertSame($refundRequestId, $persistedDonation->getRefundRequestId()?->toString());
        $this->assertSame(RefundScope::full, $persistedDonation->getRefundRequestScope());
        $this->assertNotNull($persistedDonation->getRefundRequestedAt());

        $this->assertFalse(
            $totalRefunded->moreThan(Money::fromPoundsGBP(100)),
            'Total refunds must not exceed the amount paid by the donor; Stripe was asked to refund ' . $totalRefunded->format(),
        );
    }
}
