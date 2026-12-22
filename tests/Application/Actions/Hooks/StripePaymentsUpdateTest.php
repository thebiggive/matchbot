<?php

declare(strict_types=1);

namespace MatchBot\Tests\Application\Actions\Hooks;

use DI\Container;
use Doctrine\ORM\EntityManagerInterface;
use MatchBot\Application\Actions\ActionPayload;
use MatchBot\Application\Email\EmailMessage;
use MatchBot\Application\Messenger\EmailRequest;
use MatchBot\Application\Notifier\StripeChatterInterface;
use MatchBot\Application\Settings;
use MatchBot\Client\Stripe as MatchBotStripe;
use MatchBot\Domain\CampaignFundingRepository;
use MatchBot\Domain\CampaignRepository;
use MatchBot\Domain\Currency;
use MatchBot\Domain\Donation;
use MatchBot\Domain\DonationRepository;
use MatchBot\Domain\DonationService;
use MatchBot\Domain\DonationStatus;
use MatchBot\Domain\DonorAccountRepository;
use MatchBot\Domain\EmailVerificationTokenRepository;
use MatchBot\Domain\FundRepository;
use MatchBot\Domain\Money;
use MatchBot\Domain\RefundScope;
use MatchBot\Domain\RegularGivingMandateRepository;
use MatchBot\Tests\Application\MakesDonationClient;
use MatchBot\Tests\Domain\InMemoryDonationRepository;
use MatchBot\Tests\TestCase;
use Prophecy\Argument;
use Prophecy\Prophecy\ObjectProphecy;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Ramsey\Uuid\Uuid;
use Stripe\BalanceTransaction;
use Stripe\Charge;
use Stripe\Service\BalanceTransactionService;
use Stripe\StripeClient;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Notifier\Bridge\Slack\Block\SlackHeaderBlock;
use Symfony\Component\Notifier\Bridge\Slack\Block\SlackSectionBlock;
use Symfony\Component\Notifier\Bridge\Slack\SlackOptions;
use Symfony\Component\Notifier\Message\ChatMessage;

class StripePaymentsUpdateTest extends StripeTest
{
    use MakesDonationClient;

    private const string DONATION_UUID = '5cacc86a-b405-11ef-a4a5-9fcdb7039df1';

    private InMemoryDonationRepository $donationRepository;

    /** @var ObjectProphecy<MessageBusInterface> */
    private $busProphecy;

    #[\Override]
    public function setUp(): void
    {
        parent::setUp();
        $container = $this->getContainer();
        $container->set(EntityManagerInterface::class, $this->prophesizeEM()->reveal());
        $container->set(CampaignRepository::class, $this->createStub(CampaignRepository::class));
        $container->set(
            RegularGivingMandateRepository::class,
            $this->createStub(RegularGivingMandateRepository::class),
        );
        $container->set(FundRepository::class, $this->createStub(FundRepository::class));
        $container->set(
            CampaignFundingRepository::class,
            $this->prophesize(CampaignFundingRepository::class)->reveal(),
        );

        $this->donationRepository = new InMemoryDonationRepository();
        $container->set(DonationRepository::class, $this->donationRepository);

        $this->busProphecy = $this->prophesize(MessageBusInterface::class);
        // Fallback for e.g. DonationUpserted calls which we don't explicitly assert anything about.
        $this->busProphecy
            ->dispatch(Argument::type(Envelope::class))
            ->will(
                /**
                 * @param Envelope[] $args
                 */
                function (array $args): Envelope {
                    return $args[0];
                },
            );
        $container->set(MessageBusInterface::class, $this->busProphecy->reveal());
    }

    public function testUnsupportedAction(): void
    {
        $app = $this->getAppInstance();
        $container = $this->getContainer();

        // Payout Object events, return a 204 No Content no-op for now.
        $body = $this->getStripeHookMock('po_created');
        $webhookSecret = $this->getValidWebhookSecret($container);
        $time = (string) time();

        $request = $this->createRequest('POST', '/hooks/stripe', $body)
            ->withHeader('Stripe-Signature', $this->generateSignature($time, $body, $webhookSecret));

        $response = $app->handle($request);

        $this->assertSame(204, $response->getStatusCode());
    }

    public function testSuccessWithUnrecognisedTransactionId(): void
    {
        $app = $this->getAppInstance();
        $container = $this->getContainer();

        $body = $this->getStripeHookMock('ch_succeeded_invalid_id');
        $webhookSecret = $this->getValidWebhookSecret($container);
        $time = (string) time();

        $container->set(EntityManagerInterface::class, $this->prophesizeEM()->reveal());

        $request = $this->createRequest('POST', '/hooks/stripe', $body)
            ->withHeader('Stripe-Signature', $this->generateSignature($time, $body, $webhookSecret));

        $response = $app->handle($request);

        $this->assertSame(204, $response->getStatusCode());
    }

    public function testMissingSignature(): void
    {
        $app = $this->getAppInstance();
        $container = $this->getContainer();

        $body = $this->getStripeHookMock('ch_succeeded');

        $container->set(EntityManagerInterface::class, $this->prophesizeEM()->reveal());

        $request = $this->createRequest('POST', '/hooks/stripe', $body)
            ->withHeader('Stripe-Signature', '');

        $response = $app->handle($request);

        $expectedPayload = new ActionPayload(400, ['error' => [
            'type' => 'BAD_REQUEST',
            'description' => 'Invalid Signature',
        ]]);
        $expectedSerialised = json_encode($expectedPayload, JSON_PRETTY_PRINT);

        $payload = (string) $response->getBody();

        $this->assertSame($expectedSerialised, $payload);
        $this->assertSame(400, $response->getStatusCode());
    }

    /**
     * @psalm-suppress UndefinedPropertyAssignment
     * supressing deprecation notices for now on setting properties dynamically w.r.t Stripe
     * balance txns. Risk is low doing this in test code, and may get mutation tests working again.
     */
    public function testSuccessfulPayment(): void
    {
        // Amounts set to match Stripe mocks' current values
        $donation = $this->getTestDonation(amount: '6.00', tipAmount: '0.00', collected: false);
        $donation->setTransactionId('pi_externalId_123');
        $this->donationRepository->store($donation);

        $balanceTxnResponse = $this->getStripeHookMock('ApiResponse/bt_success');
        $stripeBalanceTransactionProphecy = $this->prophesize(BalanceTransactionService::class);
        $stripeBalanceTransactionProphecy->retrieve('txn_00000000000000')
            ->shouldBeCalledTimes(2)
            ->willReturn(BalanceTransaction::constructFrom((array) json_decode(
                $balanceTxnResponse,
                associative: true,
            )));
        $stripeClientProphecy = $this->prophesize(StripeClient::class);
        $stripeClientMock = $stripeClientProphecy->reveal();
        @( $stripeClientMock->balanceTransactions = $stripeBalanceTransactionProphecy->reveal() );

        $campaign = $donation->getCampaign();
        $charity = $campaign->getCharity();
        $emailAddress = $donation->getDonorEmailAddress();
        \assert($emailAddress !== null);
        $expectedEmail = EmailMessage::donorDonationSuccess($emailAddress, [
            'campaignName' => $campaign->getCampaignName(),
            'campaignThankYouMessage' => $campaign->getThankYouMessage(),
            'charityName' => $charity->getName(),
            'charityRegistrationAuthority' => $charity->getRegulatorName(),
            'charityNumber' => $charity->getRegulatorNumber(),
            'charityIsExempt' => $charity->isExempt(),
            'createAccountUri' => null,
            'accountAlreadyExistsForEmail' => false,
            'currencyCode' => $donation->currency()->isoCode(),
            'donationAmount' => (float) $donation->getAmount(),
            'donationDatetime' => '2025-03-18T14:30:01+00:00',
            'donorFirstName' => $donation->getDonorFirstName(),
            'donorLastName' => $donation->getDonorLastName(),
            'donorGreetingName' => $donation->getDonorFirstName() === ''
                ? $donation->getDonorLastName()
                : $donation->getDonorFirstName(),
            'giftAidAmountClaimed' => (float) $donation->getGiftAidValue(),
            'tipGiftAidAmountClaimed' => $donation->getTipGiftAidValue()->toMajorUnitFloat(),
            'matchedAmount' => $donation->matchedAmount()->toMajorUnitFloat(),
            'paymentMethodType' => 'card',
            'statementReference' => $charity->getStatementDescriptor(),
            'tipAmount' => (float) $donation->getTipAmount(),
            // `totalPaidByDonor` is £0 in this test because we didn't actually collect from Stripe charge and set it.
            // Use donation's overall amount £6 instead.
            'totalChargedAmount' => (float) $donation->getAmount(),
            'totalCharityValueAmount' => (float) $donation->totalCharityValueAmount(),
            'transactionId' => $donation->getReferenceCode(),
            'referenceCode' => $donation->getReferenceCode(),
            'charityLogoUri' => $charity->getLogoUri()?->__toString(),
            'charityWebsite' => $charity->getWebsiteUri()?->__toString(),
            'charityPhoneNumber' => $charity->getPhoneNumber(),
            'charityEmailAddress' => $charity->getEmailAddress()?->email,
        ]);
        $this->thenThisRequestShouldBeSentToMailer($expectedEmail);

        $container = $this->getContainer();
        $container->set(EntityManagerInterface::class, $this->prophesizeEM()->reveal());
        $container->set(
            EmailVerificationTokenRepository::class,
            $this->createStub(EmailVerificationTokenRepository::class),
        );
        $container->set(StripeClient::class, $stripeClientMock);
        $container->set(MessageBusInterface::class, $this->busProphecy->reveal());
        $container->set(ClockInterface::class, new MockClock());

        $chargeSucceededData = $this->getWebhookData('ch_succeeded');
        /** @psalm-suppress MixedArrayAssignment */
        $chargeSucceededData['data']['object']['amount'] = $donation->getAmountFractionalIncTip();

        $chargeUpdatedData = $this->getWebhookData('ch_updated');

        $succeededResponse = $this->sendWebhook($chargeSucceededData);
        $updatedResponse = $this->sendWebhook($chargeUpdatedData);

        $this->assertSame(200, $succeededResponse->getStatusCode());
        $this->assertSame('ch_externalId_123', $donation->getChargeId());
        $this->assertSame('tr_id_from_test_donation', $donation->getTransferId());
        $this->assertSame(DonationStatus::Collected, $donation->getDonationStatus());
        $this->assertSame('0.37', $donation->getOriginalPspFee());
        $this->assertSame(200, $updatedResponse->getStatusCode());
    }

    public function testDisputeLostBehavesLikeRefund(): void
    {
        $app = $this->getAppInstance();
        $container = $this->getContainer();

        $body = $this->getStripeHookMock('ch_dispute_closed_lost');
        $donation = $this->getTestDonation();
        $donation->setTransactionId('pi_externalId_123');
        $this->donationRepository->store($donation);
        $webhookSecret = $this->getValidWebhookSecret($container);
        $time = (string) time();

        $donationServiceProphecy = $this->prophesize(DonationService::class);
        $donationServiceProphecy->releaseMatchFundsInTransaction($donation->getUuid())
            ->shouldBeCalledOnce();

        $container->set(EntityManagerInterface::class, $this->prophesizeEM()->reveal());
        $container->set(DonationService::class, $donationServiceProphecy->reveal());

        $request = self::createRequest('POST', '/hooks/stripe', $body)
            ->withHeader('Stripe-Signature', self::generateSignature($time, $body, $webhookSecret));

        $response = $app->handle($request);

        $this->assertSame('ch_externalId_123', $donation->getChargeId());
        $this->assertSame(DonationStatus::Refunded, $donation->getDonationStatus());
        $this->assertSame('1.00', $donation->getTipAmount());
        $this->assertSame(200, $response->getStatusCode());
    }

    public function testDisputeWonMakesNoSubstantiveChanges(): void
    {
        $app = $this->getAppInstance();
        $container = $this->getContainer();

        $body = $this->getStripeHookMock('ch_dispute_closed_won');
        $donation = $this->getTestDonation();
        $donation->setTransactionId('pi_externalId_123');
        $webhookSecret = $this->getValidWebhookSecret($container);
        $time = (string) time();

        // The donation isn't even looked up in the actual action, because there are
        // never any data changes to make in the "won" case.
        // not using in memory repository because its hard to assert a negative with it.
        $donationRepoProphecy = $this->prophesize(DonationRepository::class);
        $donationRepoProphecy->findAndLockOneBy(['transactionId' => 'pi_externalId_123'])
            ->shouldNotBeCalled();

        $container->set(EntityManagerInterface::class, $this->prophesizeEM()->reveal());

        $request = self::createRequest('POST', '/hooks/stripe', $body)
            ->withHeader('Stripe-Signature', self::generateSignature($time, $body, $webhookSecret));

        $response = $app->handle($request);

        // No change to any donation data. Return 204 for no change. Will log
        // info to help in case of any confusion.
        $this->assertSame('ch_externalId_123', $donation->getChargeId());
        $this->assertSame(DonationStatus::Collected, $donation->getDonationStatus());
        $this->assertSame('1.00', $donation->getTipAmount());
        $this->assertSame(204, $response->getStatusCode());
    }

    public function testDisputeLostWithUnrecognisedTransactionId(): void
    {
        $app = $this->getAppInstance();
        $container = $this->getContainer();

        $body = $this->getStripeHookMock('ch_dispute_closed_lost_unknown_pi');
        $webhookSecret = $this->getValidWebhookSecret($container);
        $time = (string) time();

        $container->set(EntityManagerInterface::class, $this->prophesizeEM()->reveal());

        $request = $this->createRequest('POST', '/hooks/stripe', $body)
            ->withHeader('Stripe-Signature', $this->generateSignature($time, $body, $webhookSecret));

        $response = $app->handle($request);

        $this->assertSame(204, $response->getStatusCode());
    }

    public function testDisputeLostWithAmountUnexpectedlyHighIsStillProcessedButAlertsSlack(): void
    {
        // arrange (plus assert some donation repo & chatter method call counts)
        $app = $this->getAppInstance();
        $container = $this->getContainer();

        $body = $this->getStripeHookMock('ch_dispute_closed_lost_higher_amount');
        $donation = $this->getTestDonation(uuid: Uuid::fromString(self::DONATION_UUID));
        $donation->setTransactionId('pi_externalId_123');
        $this->donationRepository->store($donation);
        $webhookSecret = $this->getValidWebhookSecret($container);
        $time = (string) time();

        $chatterProphecy = $this->prophesize(StripeChatterInterface::class);

        $options = new SlackOptions()->block(new SlackHeaderBlock('[test] Over-refund detected'))
            ->block(new SlackSectionBlock()->text(
                'Over-refund detected for donation '
                . self::DONATION_UUID
                . ' based on '
                . 'charge.dispute.closed (lost) hook. Donation inc. tip was 124.45 GBP and refund or dispute was '
                . '124.46 GBP',
            ))
            ->iconEmoji(':o');
        $expectedMessage = new ChatMessage('Over-refund detected')->options($options);

        $chatterProphecy->send($expectedMessage)->shouldBeCalledOnce();

        $donationServiceProphecy = $this->prophesize(DonationService::class);
        $donationServiceProphecy->releaseMatchFundsInTransaction($donation->getUuid())
            ->shouldBeCalledOnce();

        $container->set(EntityManagerInterface::class, $this->prophesizeEM()->reveal());
        $container->set(StripeChatterInterface::class, $chatterProphecy->reveal());
        $container->set(DonationService::class, $donationServiceProphecy->reveal());

        // act
        $request = self::createRequest('POST', '/hooks/stripe', $body)
            ->withHeader('Stripe-Signature', self::generateSignature($time, $body, $webhookSecret));

        $response = $app->handle($request);

        // assert
        $this->assertSame('ch_externalId_123', $donation->getChargeId());
        $this->assertSame(DonationStatus::Refunded, $donation->getDonationStatus());
        $this->assertSame('1.00', $donation->getTipAmount());
        $this->assertSame(200, $response->getStatusCode());
    }

    public function testDisputeLostWithAmountTooLowIsSkipped(): void
    {
        $app = $this->getAppInstance();
        $container = $this->getContainer();

        $body = $this->getStripeHookMock('ch_dispute_closed_lost_unexpected_amount');
        $donation = $this->getTestDonation();
        $donation->setTransactionId('pi_externalId_123');
        $this->donationRepository->store($donation);
        $webhookSecret = $this->getValidWebhookSecret($container);
        $time = (string) time();

        $entityManagerProphecy = $this->prophesizeEM();
        $entityManagerProphecy->beginTransaction()->shouldBeCalledOnce();
        $entityManagerProphecy->persist(Argument::type(Donation::class))->shouldNotBeCalled();
        $container->set(EntityManagerInterface::class, $entityManagerProphecy->reveal());

        $request = self::createRequest('POST', '/hooks/stripe', $body)
            ->withHeader('Stripe-Signature', self::generateSignature($time, $body, $webhookSecret));

        $response = $app->handle($request);

        // No change to any donation data. Return 204 for no change. Will also log
        // an error so we can investigate.
        $this->assertSame('ch_externalId_123', $donation->getChargeId());
        $this->assertSame(DonationStatus::Collected, $donation->getDonationStatus());
        $this->assertSame('1.00', $donation->getTipAmount());
        $this->assertSame(204, $response->getStatusCode());
    }

    public function testSuccessfulFullRefund(): void
    {
        // arrange (plus assert a couple of donation repo method call counts)
        $app = $this->getAppInstance();
        $container = $this->getContainer();

        $donation = $this->getTestDonation(uuid: Uuid::fromString(self::DONATION_UUID));
        $this->setChargeIdOnDonation($donation, 'ch_externalId_123');
        $refundRequestId = $donation->requestRefund(RefundScope::full, new \DateTimeImmutable());
        $webhookData = $this->getWebhookData('ch_refunded');
        \assert(is_array($webhookData['data']));
        \assert(is_array($webhookData['data']['object']));
        \assert(is_array($webhookData['data']['object']['refunds']));
        \assert(is_array($webhookData['data']['object']['refunds']['data']));

        /**
         * @psalm-suppress MixedArrayAssignment
         */
        $webhookData['data']['object']['refunds']['data'][0]['metadata']['matchbotRefundRequestId'] = $refundRequestId->toString();
        $body = json_encode($webhookData, JSON_THROW_ON_ERROR);
        $webhookSecret = $this->getValidWebhookSecret($container);
        $time = (string) time();

        $chatterProphecy = $this->prophesize(StripeChatterInterface::class);

        // Double-check that the normal success case isn't messaging Slack.
        $chatterProphecy->send(Argument::cetera())->shouldNotBeCalled();

        $this->donationRepository->store($donation);

        $donationServiceProphecy = $this->prophesize(DonationService::class);
        $donationServiceProphecy->releaseMatchFundsInTransaction($donation->getUuid())
            ->shouldBeCalledOnce();

        $entityManagerProphecy = $this->prophesizeEM();

        $container->set(EntityManagerInterface::class, $entityManagerProphecy->reveal());
        $container->set(StripeChatterInterface::class, $chatterProphecy->reveal());
        $container->set(DonationService::class, $donationServiceProphecy->reveal());

        // act
        $request = self::createRequest('POST', '/hooks/stripe', $body)
            ->withHeader('Stripe-Signature', self::generateSignature($time, $body, $webhookSecret));

        $response = $app->handle($request);

        // assert
        $this->assertSame('ch_externalId_123', $donation->getChargeId());
        $this->assertSame(DonationStatus::Refunded, $donation->getDonationStatus());
        $this->assertNull($donation->getRefundRequestId());
        $this->assertSame('1.00', $donation->getTipAmount());
        $this->assertSame(200, $response->getStatusCode());
    }

    public function testFailedRefundClearsMatchingPendingRequest(): void
    {
        $donation = $this->getTestDonation(uuid: Uuid::fromString(self::DONATION_UUID));
        $refundRequestId = $donation->requestRefund(RefundScope::full, new \DateTimeImmutable());
        $this->donationRepository->store($donation);

        $container = $this->getContainer();
        $entityManagerProphecy = $this->prophesizeEM();
        $entityManagerProphecy->beginTransaction()->shouldBeCalledOnce();
        $entityManagerProphecy->persist(Argument::type(Donation::class))->shouldBeCalledOnce();
        $entityManagerProphecy->flush()->shouldBeCalledOnce();
        $entityManagerProphecy->commit()->shouldBeCalledOnce();
        $container->set(EntityManagerInterface::class, $entityManagerProphecy->reveal());

        $response = $this->sendWebhook([
            'created' => time(),
            'livemode' => false,
            'id' => 'evt_refund_failed',
            'type' => 'refund.failed',
            'object' => 'event',
            'request' => null,
            'pending_webhooks' => 1,
            'api_version' => '2022-08-01',
            'data' => [
                'object' => [
                    'id' => 're_failed',
                    'object' => 'refund',
                    'amount' => 12445,
                    'currency' => 'gbp',
                    'payment_intent' => 'pi_externalId_123',
                    'status' => 'failed',
                    'metadata' => ['matchbotRefundRequestId' => $refundRequestId->toString()],
                ],
            ],
        ]);

        $this->assertSame(204, $response->getStatusCode());
        $this->assertNull($donation->getRefundRequestId());
    }

    /**
     * Verifies that:
     * * Slack gets a warning with the correct details
     * * The donation record is updated with the new status, and
     * * Match funds are released.
     */
    public function testOverRefundSendsSlackNoticeAndUpdatesRecord(): void
    {
        // arrange
        $app = $this->getAppInstance();
        $container = $this->getContainer();

        $body = $this->getStripeHookMock('ch_over_refunded');
        $donation = $this->getTestDonation(uuid: Uuid::fromString(self::DONATION_UUID));
        $this->setChargeIdOnDonation($donation, 'ch_externalId_123');
        $this->donationRepository->store($donation);

        $webhookSecret = $this->getValidWebhookSecret($container);
        $time = (string) time();

        $chatterProphecy = $this->prophesize(StripeChatterInterface::class);

        $options = new SlackOptions()->block(new SlackHeaderBlock('[test] Over-refund detected'))
            ->block(new SlackSectionBlock()->text(
                'Over-refund detected for donation '
                . self::DONATION_UUID
                . ' based on '
                . 'charge.refunded hook. Donation inc. tip was 124.45 GBP and refund or dispute was 134.45 GBP',
            ))
            ->iconEmoji(':o');
        $expectedMessage = new ChatMessage('Over-refund detected')->options($options);

        $donationServiceProphecy = $this->prophesize(DonationService::class);
        $donationServiceProphecy->releaseMatchFundsInTransaction($donation->getUuid())
            ->shouldBeCalledOnce();

        $entityManagerProphecy = $this->prophesizeEM();

        $container->set(EntityManagerInterface::class, $entityManagerProphecy->reveal());
        $container->set(StripeChatterInterface::class, $chatterProphecy->reveal());
        $container->set(DonationService::class, $donationServiceProphecy->reveal());

        // act
        $request = self::createRequest('POST', '/hooks/stripe', $body)
            ->withHeader('Stripe-Signature', self::generateSignature($time, $body, $webhookSecret));

        $response = $app->handle($request);

        // assert

        // We expect a Slack notice about the unusual over-refund.
        $chatterProphecy->send($expectedMessage)->shouldBeCalledOnce();

        $this->assertSame('ch_externalId_123', $donation->getChargeId());
        $this->assertSame(DonationStatus::Refunded, $donation->getDonationStatus());
        $this->assertSame('1.00', $donation->getTipAmount());
        $this->assertSame(200, $response->getStatusCode());
    }

    public function testSuccessfulTipRefund(): void
    {
        $app = $this->getAppInstance();
        $container = $this->getContainer();
        $webhookSecret = $this->getValidWebhookSecret($container);

        $body = $this->getStripeHookMock('ch_tip_refunded');
        $donation = $this->getTestDonation();
        $this->setChargeIdOnDonation($donation, 'ch_externalId_123');
        $this->donationRepository->store($donation);
        $time = (string) time();

        $entityManagerProphecy = $this->prophesizeEM();
        $entityManagerProphecy->beginTransaction()->shouldBeCalledOnce();
        $entityManagerProphecy->persist(Argument::type(Donation::class))->shouldBeCalledOnce();
        $entityManagerProphecy->flush()->shouldBeCalledTimes(2);
        $entityManagerProphecy->commit()->shouldBeCalledOnce();

        $container->set(EntityManagerInterface::class, $entityManagerProphecy->reveal());

        $request = self::createRequest('POST', '/hooks/stripe', $body)
            ->withHeader('Stripe-Signature', self::generateSignature($time, $body, $webhookSecret));

        $response = $app->handle($request);

        $this->assertSame('ch_externalId_123', $donation->getChargeId());
        $this->assertSame(DonationStatus::Collected, $donation->getDonationStatus());
        $this->assertSame('0.00', $donation->getTipAmount());
        $this->assertSame(200, $response->getStatusCode());
    }

    public function testTipRefundCompletesPendingRequestWhenWebhookOmitsRefunds(): void
    {
        $container = $this->getContainer();
        $webhookData = $this->getWebhookData('ch_tip_refunded');
        /** @psalm-suppress MixedArrayAccess */
        unset($webhookData['data']['object']['refunds']);

        $donation = $this->getTestDonation();
        $this->setChargeIdOnDonation($donation, 'ch_externalId_123');
        $refundRequestId = $donation->requestRefund(RefundScope::tip, new \DateTimeImmutable());
        $this->donationRepository->store($donation);

        $stripeProphecy = $this->prophesize(MatchBotStripe::class);
        $stripeProphecy->retrieveCharge('ch_externalId_123')
            ->shouldBeCalledOnce()
            ->willReturn(Charge::constructFrom([
                'id' => 'ch_externalId_123',
                'refunds' => [
                    'data' => [[
                        'id' => 're_tip_refund',
                        'metadata' => ['matchbotRefundRequestId' => $refundRequestId->toString()],
                    ]],
                ],
            ]));
        $container->set(MatchBotStripe::class, $stripeProphecy->reveal());

        $entityManagerProphecy = $this->prophesizeEM();
        $entityManagerProphecy->beginTransaction()->shouldBeCalledOnce();
        $entityManagerProphecy->persist(Argument::type(Donation::class))->shouldBeCalledOnce();
        $entityManagerProphecy->flush()->shouldBeCalledTimes(2);
        $entityManagerProphecy->commit()->shouldBeCalledOnce();
        $container->set(EntityManagerInterface::class, $entityManagerProphecy->reveal());

        $response = $this->sendWebhook($webhookData);

        $this->assertNull($donation->getRefundRequestId());
        $this->assertSame('0.00', $donation->getTipAmount());
        $this->assertSame(200, $response->getStatusCode());
    }

    public function testSuccessfulFullRefundFollowingTipRefund(): void
    {
        // arrange
        $app = $this->getAppInstance();
        $container = $this->getContainer();

        $webhookData = $this->getWebhookData('ch_refunded');
        \assert(is_array($webhookData['data']));
        $webhookData['data']['previous_attributes'] = [
            'amount_refunded' => 100,
        ];
        $body = json_encode($webhookData, \JSON_THROW_ON_ERROR);

        $donation = $this->getTestDonation(uuid: Uuid::fromString(self::DONATION_UUID));
        $this->setChargeIdOnDonation($donation, 'ch_externalId_123');
        $donation->setTipRefunded(new \DateTimeImmutable(), Money::fromPence(100, Currency::GBP));
        $this->donationRepository->store($donation);

        $webhookSecret = $this->getValidWebhookSecret($container);
        $time = (string) time();

        $chatterProphecy = $this->prophesize(StripeChatterInterface::class);
        $chatterProphecy->send(Argument::cetera())->shouldNotBeCalled();

        $donationServiceProphecy = $this->prophesize(DonationService::class);
        $donationServiceProphecy->releaseMatchFundsInTransaction($donation->getUuid())
            ->shouldBeCalledOnce();

        $entityManagerProphecy = $this->prophesizeEM();

        $container->set(EntityManagerInterface::class, $entityManagerProphecy->reveal());
        $container->set(StripeChatterInterface::class, $chatterProphecy->reveal());
        $container->set(DonationService::class, $donationServiceProphecy->reveal());

        // act
        $request = self::createRequest('POST', '/hooks/stripe', $body)
            ->withHeader('Stripe-Signature', self::generateSignature($time, $body, $webhookSecret));

        $response = $app->handle($request);

        // assert
        $this->assertSame('ch_externalId_123', $donation->getChargeId());
        $this->assertSame(DonationStatus::Refunded, $donation->getDonationStatus());
        $this->assertSame('0.00', $donation->getTipAmount());
        $this->assertSame(200, $response->getStatusCode());
    }

    public function testUnsupportedOriginalChargeStatusIsSkipped(): void
    {
        // arrange
        $container = $this->getContainer();
        $body = $this->getStripeHookMock('ch_refunded_but_original_failed');
        $container->set(EntityManagerInterface::class, $this->prophesizeEM()->reveal());

        // act
        /** @var array<string, mixed> $bodyArray */
        $bodyArray = json_decode($body, true, 512, \JSON_THROW_ON_ERROR);
        $response = $this->sendWebhook($bodyArray);

        // assert
        $expectedPayload = new ActionPayload(400, ['error' => [
            'type' => 'BAD_REQUEST',
            'description' => 'Unsupported Status "failed"',
        ]]);
        $expectedSerialised = json_encode($expectedPayload, JSON_PRETTY_PRINT);

        $payload = (string) $response->getBody();

        $this->assertSame($expectedSerialised, $payload);
        $this->assertSame(400, $response->getStatusCode());
    }

    public function testUnsupportedRefundAmount(): void
    {
        $app = $this->getAppInstance();
        $container = $this->getContainer();

        $body = $this->getStripeHookMock('ch_unsupported_partial_refund');
        $donation = $this->getTestDonation();
        $this->setChargeIdOnDonation($donation, 'ch_externalId_123');
        $this->donationRepository->store($donation);
        $webhookSecret = $this->getValidWebhookSecret($container);
        $time = (string) time();

        $container->set(EntityManagerInterface::class, $this->prophesizeEM()->reveal());

        $request = self::createRequest('POST', '/hooks/stripe', $body)
            ->withHeader('Stripe-Signature', self::generateSignature($time, $body, $webhookSecret));

        $response = $app->handle($request);

        // No change to any donation data. Return 204 for no change. Will also log
        // an error so we can investigate.
        $this->assertSame('ch_externalId_123', $donation->getChargeId());
        $this->assertSame(DonationStatus::Collected, $donation->getDonationStatus());
        $this->assertSame('1.00', $donation->getTipAmount());
        $this->assertSame(204, $response->getStatusCode());
    }

    private function getValidWebhookSecret(ContainerInterface $container): string
    {
        $settings = $container->get(Settings::class);
        return $settings->stripe['accountWebhookSecret'];
    }

    #[\Override]
    public function getContainer(): Container
    {
        $container = parent::getContainer();
        \assert($container instanceof Container);
        $container->set(DonorAccountRepository::class, $this->createStub(DonorAccountRepository::class));

        $container->set(LockFactory::class, new LockFactory(new InMemoryStore()));
        $container->set(ClockInterface::class, new MockClock());
        $container->set(\Symfony\Component\Clock\ClockInterface::class, new MockClock());

        return $container;
    }

    public function setChargeIdOnDonation(Donation $donation, string $chargeId): void
    {
        $donation->collectFromStripeCharge(
            $chargeId,
            (int) ( (float) $donation->getTotalPaidByDonor() * 100.0 ),
            '-',
            null,
            null,
            '0',
            0,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function getWebhookData(string $mockName): array
    {
        /** @var array<string, mixed> $mock */
        $mock = json_decode(
            $this->getStripeHookMock($mockName),
            associative: true,
            flags: \JSON_THROW_ON_ERROR,
        );

        return $mock;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function sendWebhook(array $data): ResponseInterface
    {
        $app = $this->getAppInstance();
        $container = $this->getContainer();
        $webhookSecret = $this->getValidWebhookSecret($container);
        $time = (string) time();

        $request = self::createRequest('POST', '/hooks/stripe', $body = json_encode($data, \JSON_THROW_ON_ERROR))
            ->withHeader('Stripe-Signature', self::generateSignature($time, $body, $webhookSecret));

        return $app->handle($request);
    }

    /**
     * Only donation success does this directly from MatchBot, as far as this test's remit goes. Refund emails are via Salesforce -> Mailer.
     */
    private function thenThisRequestShouldBeSentToMailer(EmailMessage $emailMessage): void
    {
        $this->busProphecy
            ->dispatch(Argument::that(function (mixed $arg) use ($emailMessage): bool {
                if (!$arg instanceof Envelope) {
                    return false;
                }
                $message = $arg->getMessage();
                if (!$message instanceof EmailRequest) {
                    return false;
                }

                TestCase::assertEquals($message->emailMessage, $emailMessage);

                return true;
            }))
            ->shouldBeCalled()
            ->will(
                /**
                 * @param Envelope[] $args
                 */
                function (array $args): Envelope {
                    return $args[0];
                },
            );
    }
}
