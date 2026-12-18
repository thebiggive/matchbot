<?php

namespace MatchBot\Tests\Domain;

use Doctrine\DBAL\Driver\PDO\Exception as PDOException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use MatchBot\Application\HttpModels\DonationCreate;
use MatchBot\Application\Matching\Adapter;
use MatchBot\Application\Matching\Allocator;
use MatchBot\Application\Matching\ReservationMode;
use MatchBot\Application\Notifier\StripeChatterInterface;
use Doctrine\ORM\EntityManagerInterface;
use MatchBot\Application\Settings;
use MatchBot\Client\RyftClient;
use MatchBot\Client\Stripe;
use MatchBot\Domain\Campaign;
use MatchBot\Domain\CampaignRepository;
use MatchBot\Domain\CampaignService;
use MatchBot\Domain\Country;
use MatchBot\Domain\DomainException\CharityAccountLacksNeededCapaiblities;
use MatchBot\Domain\DomainException\CouldNotCancelStripePaymentIntent;
use MatchBot\Domain\DomainException\MandateNotActive;
use MatchBot\Domain\DomainException\PaymentIntentNotSucceeded;
use MatchBot\Domain\Donation;
use MatchBot\Domain\DonationNotifier;
use MatchBot\Domain\DonationRepository;
use MatchBot\Domain\DonationSequenceNumber;
use MatchBot\Domain\DonationService;
use MatchBot\Domain\DonationStatus;
use MatchBot\Domain\DonorAccount;
use MatchBot\Domain\DonorAccountRepository;
use MatchBot\Domain\DonorName;
use MatchBot\Domain\EmailAddress;
use MatchBot\Domain\MandateCancellationType;
use MatchBot\Domain\Money;
use MatchBot\Domain\PaymentMethodType;
use MatchBot\Domain\PaymentServiceProvider;
use MatchBot\Domain\PersonId;
use MatchBot\Domain\RefundScope;
use MatchBot\Domain\RegularGivingNotifier;
use MatchBot\Domain\RyftAccountId;
use MatchBot\Domain\RyftPaymentSessionId;
use MatchBot\Domain\Salesforce18Id;
use MatchBot\Domain\StripeConfirmationTokenId;
use MatchBot\Domain\StripeCustomerId;
use MatchBot\Domain\StripePaymentMethodId;
use MatchBot\Tests\Application\DonationTestDataTrait;
use MatchBot\Tests\TestCase;
use MatchBot\Tests\TestLogger;
use Prophecy\Argument;
use Prophecy\Prophecy\ObjectProphecy;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Stripe\ConfirmationToken;
use Stripe\Exception\InvalidRequestException;
use Stripe\Exception\PermissionException;
use Stripe\PaymentIntent;
use Stripe\PaymentMethod;
use Stripe\Refund;
use Stripe\StripeObject;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\RoutableMessageBus;
use Symfony\Component\Notifier\Message\ChatMessage;
use Symfony\Component\RateLimiter\Exception\RateLimitExceededException;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

class DonationServiceTest extends TestCase
{
    use DonationTestDataTrait;

    private const string CUSTOMER_ID = 'cus_CUSTOMERID';
    public const string CAMPAIGN_ID = 'PROjECTIdXXXXxXXXX';
    private DonationService $sut;

    /** @var ObjectProphecy<Stripe> */
    private ObjectProphecy $stripeProphecy;

    /** @var ObjectProphecy<RyftClient> */
    private ObjectProphecy $ryftProphecy;

    /** @var ObjectProphecy<DonationRepository> */
    private ObjectProphecy $donationRepoProphecy;

    /** @var ObjectProphecy<RoutableMessageBus> */
    private ObjectProphecy $busProphecy;

    /** @var ObjectProphecy<StripeChatterInterface> */
    private ObjectProphecy $chatterProphecy;

    /** @var ObjectProphecy<DonorAccountRepository> */
    private ObjectProphecy $donorAccountRepoProphecy;

    /**
     * @var ObjectProphecy<EntityManagerInterface>
     */
    private ObjectProphecy $entityManagerProphecy;

    #[\Override]
    public function setUp(): void
    {
        $this->busProphecy = $this->prophesize(RoutableMessageBus::class);
        $this->chatterProphecy = $this->prophesize(StripeChatterInterface::class);
        $this->donorAccountRepoProphecy = $this->prophesize(DonorAccountRepository::class);
        $this->donationRepoProphecy = $this->prophesize(DonationRepository::class);
        $this->entityManagerProphecy = $this->prophesize(EntityManagerInterface::class);
        $this->ryftProphecy = $this->prophesize(RyftClient::class);
        $this->stripeProphecy = $this->prophesize(Stripe::class);

        $configurationProphecy = $this->prophesize(\Doctrine\ORM\Configuration::class);
        $config = $configurationProphecy->reveal();
        $configurationProphecy->getResultCache()->willReturn($this->createStub(CacheItemPoolInterface::class));

        $this->entityManagerProphecy->getConfiguration()->willReturn($config);
    }

    public function testIdentifiesCharityLackingCapabilities(): void
    {
        $campaignRepoProphecy = $this->prophesize(CampaignRepository::class);

        $this->sut = $this->getDonationService(withAlwaysCrashingEntityManager: false, campaignRepoProphecy: $campaignRepoProphecy);

        $donationCreate = $this->getDonationCreate();
        $donation = $this->getDonation();
        $campaignRepoProphecy->findOneBy(['salesforceId' => self::CAMPAIGN_ID])->willReturn($donation->getCampaign());
        $this->entityManagerProphecy->beginTransaction()->shouldBeCalled();
        $this->entityManagerProphecy->commit()->shouldBeCalled();
        $this->entityManagerProphecy->flush()->shouldBeCalled();


        $this->chatterProphecy->send(
            Argument::type(ChatMessage::class),
        )->will(
            /**
         * @param ChatMessage[] $args
         */
            function (array $args) {
                TestCase::assertStringContainsString('[test] Stripe Payment Intent create error', $args[0]->getSubject());
                TestCase::assertStringContainsString('[capabilities list]', $args[0]->getSubject());
                TestCase::assertStringContainsString('Charity Name [STRIPE-ACCOUNT-ID]', $args[0]->getSubject());
            }
        )
            ->shouldBeCalledOnce();

        $this->stripeProphecy->createPaymentIntent(Argument::any())
            ->willThrow(new PermissionException(DonationService::STRIPE_DESTINATION_ACCOUNT_NEEDS_CAPABILITIES_MESSAGE . " [capabilities list]"));

        $this->expectException(CharityAccountLacksNeededCapaiblities::class);

        $this->sut->createDonation($donationCreate, self::CUSTOMER_ID, PersonId::nil());
    }

    public function testInitialPersistRunsOutOfRetries(): void
    {
        $logger = new TestLogger();

        $campaignRepoProphecy = $this->prophesize(CampaignRepository::class);

        $this->sut = $this->getDonationService(withAlwaysCrashingEntityManager: true, logger: $logger, campaignRepoProphecy: $campaignRepoProphecy);

        $donationCreate = $this->getDonationCreate();
        $donation = $this->getDonation();
        $campaignRepoProphecy->findOneBy(['salesforceId' => self::CAMPAIGN_ID])
            ->willReturn($donation->getCampaign());

        $this->entityManagerProphecy->beginTransaction()->shouldBeCalled();
        $this->stripeProphecy->createPaymentIntent(Argument::any())
            ->willReturn($this->prophesize(\Stripe\PaymentIntent::class)->reveal());

        try {
            $this->sut->createDonation($donationCreate, self::CUSTOMER_ID, PersonId::nil());
            $this->fail('Should have thrown LockWaitTimeoutException');
        } catch (LockWaitTimeoutException) {
            // pass – in app context, final exception will be surfaced as an error to Slack etc.
        }

        $this->assertSame(
            <<<'EOF'
            warning: Error creating donation, will retry: An exception occurred in the driver: EXCEPTION_MESSAGE

            EOF,
            $logger->logString
        );
    }

    public function testRefusesToConfirmPreAuthedDonationForNonActiveMandate(): void
    {
        $mandate = self::someMandate();

        $mandate->activate(new \DateTimeImmutable('2024-09-01'));

        $stripeCustomerId = StripeCustomerId::of('cus_123');
        $donor = new DonorAccount(
            self::randomPersonId(),
            EmailAddress::of('example@email.com'),
            DonorName::of('first', 'last'),
            $stripeCustomerId,
            isOrganisation: false,
            organisationName: null,
        );
        $donor->setBillingPostcode('SW11AA');
        $donor->setBillingCountry(Country::GB());
        $donor->setRegularGivingPaymentMethod(StripePaymentMethodId::of('pm_paymentMethodID'));

        $donation = $mandate->createPreAuthorizedDonation(
            DonationSequenceNumber::of(2),
            $donor,
            TestCase::someCampaign(),
            ReservationMode::Reservation,
        );

        $this->donorAccountRepoProphecy->findByStripeIdOrNull($stripeCustomerId)->willReturn($donor);

        $mandate->cancel(
            reason: '',
            at: new \DateTimeImmutable(),
            type: MandateCancellationType::DonorRequestedCancellation
        );

        $this->expectException(MandateNotActive::class);
        $this->expectExceptionMessage("Not confirming donation as mandate is 'Cancelled', not Active");

        $confirmed = $this->getDonationService()->confirmPreAuthorized($donation);
        $this->assertTrue($confirmed);
    }

    /**
     * @param bool $withAlwaysCrashingEntityManager Whether to simulate EM always throwing a *retryable* exception
     * @param ObjectProphecy<CampaignRepository>|null $campaignRepoProphecy
     * @param ObjectProphecy<CampaignService>|null $campaignServiceProphecy
     * @param ObjectProphecy<Allocator>|null $allocatorProphecy
     */
    private function getDonationService(
        bool $withAlwaysCrashingEntityManager = false,
        ?LoggerInterface $logger = null,
        ?ObjectProphecy $campaignRepoProphecy = null,
        ?ObjectProphecy $campaignServiceProphecy = null,
        ?ObjectProphecy $allocatorProphecy = null,
        ?ClockInterface $clock = null,
    ): DonationService {
        if ($withAlwaysCrashingEntityManager) {
            /**
             * @psalm-suppress InternalClass Hard to simulate `final` exception otherwise
             */
            $this->entityManagerProphecy->persist(Argument::type(Donation::class))->willThrow(
                new LockWaitTimeoutException(new PDOException('EXCEPTION_MESSAGE'), null) // @phpstan-ignore new.internalClass
            );
        } else {
            // void. Tests may or may not call it.
            $this->entityManagerProphecy->persist(Argument::type(Donation::class));
        }

        $logger = $logger ?? new NullLogger();


        $campaignRepoProphecy ??= $this->prophesize(CampaignRepository::class);
        $campaignServiceProphecy ??= $this->prophesize(CampaignService::class);

        $redisProphecy = $this->prophesize(\Redis::class);
        $redisProphecy->exists(Argument::any())->willReturn(1);

        $allocator = $allocatorProphecy ? $allocatorProphecy->reveal() : $this->createStub(Allocator::class);

        $stubRateLimiter = new RateLimiterFactory(['id' => 'stub', 'policy' => 'no_limit'], new InMemoryStorage());
        return new DonationService(
            allocator: $allocator,
            donationRepository: $this->donationRepoProphecy->reveal(),
            campaignRepository: $campaignRepoProphecy->reveal(),
            logger: $logger,
            entityManager: $this->entityManagerProphecy->reveal(),
            stripe: $this->stripeProphecy->reveal(),
            matchingAdapter: $this->prophesize(Adapter::class)->reveal(),
            chatter: $this->chatterProphecy->reveal(),
            clock: $clock ?? new MockClock(new \DateTimeImmutable('2025-01-01')),
            creationRateLimiterFactory: $stubRateLimiter,
            donorAccountRepository: $this->donorAccountRepoProphecy->reveal(),
            bus: $this->busProphecy->reveal(),
            donationNotifier: $this->createStub(DonationNotifier::class),
            campaignService: $campaignServiceProphecy->reveal(),
            redis: $redisProphecy->reveal(),
            confirmRateLimitFactory: $stubRateLimiter,
            regularGivingNotifier: $this->createStub(RegularGivingNotifier::class),
            ryftClient: $this->ryftProphecy->reveal(),
            settings: Settings::stubSettings(),
        );
    }

    public function testRateLimitStopsTestingManyCardsInQuickSuccession(): void
    {
        $logger = new NullLogger();
        $rateLimiterFactory = new RateLimiterFactory(
            [
            'id' => 'stub',
            'policy' => 'token_bucket',
            'limit' => 5,
            'rate' => ['interval' => '30 minutes'],
            ],
            new InMemoryStorage()
        );

        $campaignRepoProphecy = $this->prophesize(CampaignRepository::class);
        $campaignServiceProphecy = $this->prophesize(CampaignService::class);

        $redisProphecy = $this->prophesize(\Redis::class);
        $redisProphecy->exists(Argument::any())->willReturn(0);
        $redisProphecy->set(Argument::cetera())->willReturn(true);

        $this->stripeProphecy->updatePaymentIntent(Argument::cetera())->shouldBeCalled();
        $this->entityManagerProphecy->flush()->shouldBeCalled();

        $sut = new DonationService(
            allocator: $this->createStub(Allocator::class),
            donationRepository: $this->donationRepoProphecy->reveal(),
            campaignRepository: $campaignRepoProphecy->reveal(),
            logger: $logger,
            entityManager: $this->entityManagerProphecy->reveal(),
            stripe: $this->stripeProphecy->reveal(),
            matchingAdapter: $this->prophesize(Adapter::class)->reveal(),
            chatter: $this->chatterProphecy->reveal(),
            clock: new MockClock(new \DateTimeImmutable('2025-01-01')),
            creationRateLimiterFactory: $rateLimiterFactory,
            donorAccountRepository: $this->donorAccountRepoProphecy->reveal(),
            bus: $this->busProphecy->reveal(),
            donationNotifier: $this->createStub(DonationNotifier::class),
            campaignService: $campaignServiceProphecy->reveal(),
            redis: $redisProphecy->reveal(),
            confirmRateLimitFactory: $rateLimiterFactory,
            regularGivingNotifier: $this->createStub(RegularGivingNotifier::class),
            ryftClient: $this->createStub(RyftClient::class),
            settings: Settings::stubSettings(),
        );


        $tokenId = StripeConfirmationTokenId::of('ctoken_confirmationtokenid');
        $confirmationToken = new ConfirmationToken('ctoken_confirmationtokenid');

        /** @psalm-suppress InvalidPropertyAssignmentValue - hard to create an object that fits the declared type in a test */
        $confirmationToken->payment_method_preview = StripeObject::constructFrom(
            ['card' => ['brand' => 'visa', 'country' => 'gb', 'fingerprint' => self::randomString()]]
        );
        $this->stripeProphecy->retrieveConfirmationToken($tokenId)->willReturn($confirmationToken);
        $this->stripeProphecy->retrievePaymentIntent('some-transaction-id', Argument::any())
            ->willReturn(new PaymentIntent());
        $this->stripeProphecy->confirmPaymentIntent('some-transaction-id', Argument::any())
            ->willReturn(PaymentIntent::constructFrom(['status' => PaymentIntent::STATUS_SUCCEEDED]));

        $this->expectException(RateLimitExceededException::class);

        for ($i = 0; $i < 6; $i++) {
            $donation = $this->someDonation();
            $donation->setTransactionId('some-transaction-id');
            $donation->setPspCustomerId('cus_somecustomerid');

            $sut->confirmOnSessionDonation(
                donation: $donation,
                tokenId: $tokenId,
                confirmationTokenSetupFutureUsage: 'on_session',
                ryftPaymentSessionId: null,
            );
        }
    }

    private function getDonationCreate(string $psp = 'stripe'): DonationCreate
    {
        return new DonationCreate(
            currencyCode: 'GBP',
            donationAmount: '1',
            projectId: self::CAMPAIGN_ID,
            psp: $psp,
            pspCustomerId: self::CUSTOMER_ID
        );
    }

    private function getDonation(): Donation
    {
        return Donation::fromApiModel(
            $this->getDonationCreate(),
            TestCase::someCampaign(stripeAccountId: 'STRIPE-ACCOUNT-ID'),
            PersonId::nil()
        );
    }

    /**
     * Not attempting to cover all possible variations here, just one example of confirming via the
     * \MatchBot\Domain\DonationService::confirmOnSessionDonation . Details of the fee calcuations are
     * tested directly against the Calculator class.
     *
     * @testWith ["succeeded", false]
     *           ["any_other_status", true]
     */
    public function testItConfirmsOnSessionUKVisaDonationChargingAppropriateFee(string $paymentIntentStatus, bool $shouldThrow): void
    {
        $confirmationTokenId = StripeConfirmationTokenId::of('ctoken_xyz');
        $paymentIntentId = 'payment_intent_id';

        $donation = TestCase::someDonation(amount: '15.00');
        $donation->setTransactionId($paymentIntentId);

        $this->entityManagerProphecy->flush()->shouldBeCalled();

        $this->stripeProphecy->retrieveConfirmationToken($confirmationTokenId)
            ->will(function () {
                $confirmationToken = new ConfirmationToken();
                /** @psalm-suppress InvalidPropertyAssignmentValue */
                $confirmationToken->payment_method_preview = new StripeObject();
                $confirmationToken->payment_method_preview['type'] = 'card';
                $confirmationToken->payment_method_preview['card'] = ['brand' => 'visa', 'country' => 'GB', 'fingerprint' => 'some-card-fingerprint'];
                $confirmationToken->payment_method_preview['pay_by_bank'] = null;

                return $confirmationToken;
            });

        // Gross fee is £0.65 because in the case of a UK visa card the fee is
        // 1.9% * the donation amount, plus 25p, plus 20% vat - and we round the net amount to pence
        // before adding VAT, then round it again after:
        $this->assertSame(
            65.0,
            round(round(15_00.0 * 1.9 / 100.0 + 25.0) * 1.2)
        );

        $this->stripeProphecy->updatePaymentIntent($paymentIntentId, [
            'metadata' => [
                'stripeFeeRechargeGross' => '0.65',
                'stripeFeeRechargeNet' => '0.54',
                'stripeFeeRechargeVat' => '0.11',
            ],
            'application_fee_amount' => '65',
        ])->shouldBeCalledOnce();

        $paymentIntent = new PaymentIntent($paymentIntentId);
        $paymentIntent->status = $paymentIntentStatus;
        $paymentIntent->setup_future_usage = PaymentIntent::SETUP_FUTURE_USAGE_ON_SESSION;

        $this->stripeProphecy->confirmPaymentIntent($paymentIntentId, [
            'confirmation_token' => $confirmationTokenId->stripeConfirmationTokenId,
            'return_url' => $donation->getReturnUrl(),
        ])
            ->willReturn($paymentIntent)
            ->shouldBeCalledOnce();

        $this->stripeProphecy->retrievePaymentIntent($paymentIntentId)
            ->willReturn($paymentIntent)
            ->shouldBeCalledOnce();

        if ($shouldThrow) {
            $this->expectException(PaymentIntentNotSucceeded::class);
        }

        // act
        $this->getDonationService()->confirmOnSessionDonation(
            $donation,
            $confirmationTokenId,
            ConfirmationToken::SETUP_FUTURE_USAGE_ON_SESSION,
            null,
        );

        $this->assertSame('0.65', $donation->getCharityFeeGross());
    }

    /**
     * @testWith ["card", false]
     *           ["pay_by_bank", true]
     */
    public function testItUnsetsPaymentAtStripeIfTypeChanges(string $currentPaymentMethodType, bool $shouldClearPaymentMethod): void
    {
        // given we have a donation
        $campaignRepoProphecy = $this->prophesize(CampaignRepository::class);

        $this->sut = $this->getDonationService(withAlwaysCrashingEntityManager: false, campaignRepoProphecy: $campaignRepoProphecy);

        $stripeConfirmationTokenId = StripeConfirmationTokenId::of('ctoken_xyz');
        $donation = TestCase::someDonation(amount: '15.00');
        $donation->setTransactionId('some-transaction-id');
        $donation->setPspCustomerId('cus_someCustomerID');

        // and a confirmation token for paying with a payment card
        $confirmationToken = new ConfirmationToken();
        /** @psalm-suppress InvalidPropertyAssignmentValue - hard to create an object that fits the declared type in a test */
        $confirmationToken->payment_method_preview = StripeObject::constructFrom(
            ['card' => ['brand' => 'visa', 'country' => 'gb', 'fingerprint' => self::randomString()]]
        );
        $this->stripeProphecy->retrieveConfirmationToken(Argument::any())->willReturn($confirmationToken);
        $paymentIntent = new PaymentIntent();
        $paymentIntent->payment_method = 'pm_paymentmethodid';
        $paymentIntent->setup_future_usage = null;
        $this->stripeProphecy->retrievePaymentIntent('some-transaction-id')->willReturn($paymentIntent);
        $this->stripeProphecy->confirmPaymentIntent(Argument::cetera())->will(function () use ($paymentIntent) {
            $paymentIntent->status = PaymentIntent::STATUS_SUCCEEDED;
            return $paymentIntent;
        });

        // with a current payment method of Pay By Bank
        $currentPaymentMethod = new PaymentMethod();
        $currentPaymentMethod->type = $currentPaymentMethodType;

        // When we confirm the donation
        $this->stripeProphecy->retrievePendingPaymentMethod(
            StripePaymentMethodId::of('pm_paymentmethodid')
        )->willReturn($currentPaymentMethod);
        $this->entityManagerProphecy->flush()->shouldBeCalled();

        $this->sut->confirmOnSessionDonation($donation, $stripeConfirmationTokenId, null, null);

        // then the existing payment method at stripe should be set to null before any futher update.
        if ($shouldClearPaymentMethod) {
            $this->stripeProphecy->updatePaymentIntent('some-transaction-id', ['payment_method' => null])
                ->shouldBeCalled();
        } else {
            $this->stripeProphecy->updatePaymentIntent('some-transaction-id', ['payment_method' => null])
                ->shouldNotBeCalled();
        }

        $this->stripeProphecy->updatePaymentIntent('some-transaction-id', Argument::type('array'))
            ->shouldBeCalled();
    }

    public function testBuildFromApiRequestSuccess(): void
    {
        $dummyCampaign = TestCase::someCampaign(sfId: Salesforce18Id::ofCampaign(self::CAMPAIGN_ID));

        $dummyCampaign->setCurrencyCode('GBP');
        $campaignRepoProphecy = $this->prophesize(CampaignRepository::class);
        // No change – campaign still has a charity without a Stripe Account ID.
        $campaignRepoProphecy->findOneBy(['salesforceId' => self::CAMPAIGN_ID])
            ->willReturn($dummyCampaign);


        $createPayload = new DonationCreate(
            currencyCode: 'GBP',
            donationAmount: '123',
            projectId: self::CAMPAIGN_ID,
            psp: 'stripe',
            pspMethodType: PaymentMethodType::Card,
        );

        $donation = $this->getDonationService(campaignRepoProphecy: $campaignRepoProphecy)
            ->buildFromAPIRequest($createPayload, PersonId::nil());

        $this->assertSame('GBP', $donation->currency()->isoCode());
        $this->assertSame('123', $donation->getAmount());
        $this->assertSame(12_300, $donation->getAmountFractionalIncTip());
    }

    public function testItPullsCampaignFromSFIfNotInRepo(): void
    {
        $campaignRepoProphecy = $this->prophesize(CampaignRepository::class);
        $campaignServiceProphecy = $this->prophesize(CampaignService::class);

        $dummyCampaign = TestCase::someCampaign(sfId: Salesforce18Id::ofCampaign(self::CAMPAIGN_ID));
        $dummyCampaign->setCurrencyCode('GBP');

        // No change – campaign still has a charity without a Stripe Account ID.
        $campaignRepoProphecy->findOneBy(['salesforceId' => self::CAMPAIGN_ID])
            ->willReturn(null);
        $campaignRepoProphecy->pullNewFromSf(Salesforce18Id::ofCampaign(self::CAMPAIGN_ID))
            ->willReturn($dummyCampaign);

        $campaignServiceProphecy->pullFundsAndUpdateStats(Argument::type(Campaign::class), true)->shouldBeCalled();

        $createPayload = new DonationCreate(
            currencyCode: 'GBP',
            donationAmount: '123',
            projectId: self::CAMPAIGN_ID,
            psp: 'stripe',
            pspMethodType: PaymentMethodType::Card,
        );

        $donation = $this->getDonationService(
            campaignRepoProphecy: $campaignRepoProphecy,
            campaignServiceProphecy: $campaignServiceProphecy
        )
            ->buildFromAPIRequest(
                $createPayload,
                PersonId::nil(),
            );

        $this->assertSame(self::CAMPAIGN_ID, $donation->getCampaign()->getSalesforceId());
    }

    public function testBuildFromApiRequestWithCurrencyMismatch(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('Currency CAD is invalid for campaign');

        $dummyCampaign = TestCase::someCampaign(sfId: Salesforce18Id::ofCampaign(self::CAMPAIGN_ID));

        $dummyCampaign->setCurrencyCode('USD');
        $campaignRepoProphecy = $this->prophesize(CampaignRepository::class);
        // No change – campaign still has a charity without a Stripe Account ID.
        $campaignRepoProphecy->findOneBy(Argument::type('array'))
            ->willReturn($dummyCampaign)
            ->shouldBeCalledOnce();

        $createPayload = new DonationCreate(
            currencyCode: 'CAD',
            donationAmount: '144.0',
            projectId: self::CAMPAIGN_ID,
            psp: 'stripe',
            pspMethodType: PaymentMethodType::Card,
        );

        $this->getDonationService(campaignRepoProphecy: $campaignRepoProphecy)
            ->buildFromAPIRequest($createPayload, PersonId::nil());
    }

    public function testTipRefundStripe(): void
    {
        $donation = $this->getTestDonation(collected: true);

        $this->busProphecy
            ->dispatch(Argument::type(Envelope::class), Argument::cetera())
            ->shouldNotBeCalled();

        $this->stripeProphecy->createRefund(
            'pi_externalId_123',
            PaymentMethodType::Card,
            EmailAddress::of('john.doe@example.com'),
            Money::fromNumericStringGBP('1.00'), // Trait helper's default has £1 tip.
            RefundScope::tip,
            Argument::type('string'),
        )
            ->willReturn(new Refund())
            ->shouldBeCalledOnce();

        $this->sut = $this->getDonationService();
        $this->sut->refund($donation, RefundScope::tip, '6f947a28-633b-4f90-b2d8-c088e74c54a7');
    }

    public function testFullRefundRyft(): void
    {
        $donationCreateResponse = $this->getDonationCreate('ryft');

        $donation = Donation::fromApiModel(
            $donationCreateResponse,
            TestCase::someCampaign(psp: PaymentServiceProvider::Ryft),
            PersonId::nil()
        );
        $donation->setRyftPaymentSessionId(RyftPaymentSessionId::of('ps_01FCTS1XMKH9FF43CAFA4CXT3P'));
        $donation->collectFromRyftPaymentSession(
            amount: Money::fromNumericStringGBP($donation->getAmount()),
            originalFeeFractional: Money::fromNumericStringGBP('0.10'),
            at: new \DateTimeImmutable('now'),
        );
        $totalPaid = $donation->getTotalPaidByDonor();
        \assert($totalPaid !== null);

        $this->busProphecy
            ->dispatch(Argument::type(Envelope::class), Argument::cetera())
            ->willReturnArgument()
            ->shouldBeCalledOnce();
        $this->entityManagerProphecy->flush()->shouldBeCalledOnce();
        $this->ryftProphecy->refundPayment(
            RyftAccountId::of('ac_aaaaaaaa-bbbb-aaaa-bbbb-aaaaaaaaaaaa'),
            'ps_01FCTS1XMKH9FF43CAFA4CXT3P',
            Money::fromNumericStringGBP($totalPaid),
            RefundScope::full,
        )
            ->shouldBeCalledOnce();

        $this->sut = $this->getDonationService();
        $this->sut->refund($donation, RefundScope::full, '6f947a28-633b-4f90-b2d8-c088e74c54a7');
    }

    public function testCancelStripeDonationReleasesMatchFundsAfterSuccessfulStripeCancel(): void
    {
        $campaign = TestCase::someCampaign();
        $campaign->setIsMatched(true);
        $donation = TestCase::someDonation(campaign: $campaign, transactionId: 'pi_test123');

        $this->stripeProphecy->cancelPaymentIntent('pi_test123')
            ->shouldBeCalledOnce();

        $allocatorProphecy = $this->prophesize(Allocator::class);
        $allocatorProphecy->releaseMatchFunds($donation)
            ->shouldBeCalledOnce();

        $this->entityManagerProphecy->flush()->shouldBeCalled();

        $this->sut = $this->getDonationService(allocatorProphecy: $allocatorProphecy);
        $this->sut->cancel($donation);

        $this->assertSame(DonationStatus::Cancelled, $donation->getDonationStatus());
    }

    public function testCancelStripeDonationDoesNotReleaseMatchFundsWhenStripeCancelFails(): void
    {
        $campaign = TestCase::someCampaign();
        $campaign->setIsMatched(true);
        $donation = TestCase::someDonation(campaign: $campaign, transactionId: 'pi_test123');

        $stripeErrorMessage = 'You cannot cancel this PaymentIntent because it has a status of succeeded. ' .
            'Only a PaymentIntent with one of the following statuses may be canceled: requires_payment_method, ' .
            'requires_capture, requires_reauthorization, requires_confirmation, requires_action, expired, processing.';
        $stripeException = new InvalidRequestException($stripeErrorMessage);

        $this->stripeProphecy->cancelPaymentIntent('pi_test123')
            ->shouldBeCalledOnce()
            ->willThrow($stripeException);

        $allocatorProphecy = $this->prophesize(Allocator::class);
        $allocatorProphecy->releaseMatchFunds(Argument::any())
            ->shouldNotBeCalled();

        $this->sut = $this->getDonationService(allocatorProphecy: $allocatorProphecy);

        $this->expectException(CouldNotCancelStripePaymentIntent::class);

        try {
            $this->sut->cancel($donation);
        } finally {
            $this->assertSame(DonationStatus::Pending, $donation->getDonationStatus());
        }
    }

    public function testCancelStripeDonationDoubleCancelReleasesFunds(): void
    {
        $campaign = TestCase::someCampaign();
        $campaign->setIsMatched(true);
        $donation = TestCase::someDonation(campaign: $campaign, transactionId: 'pi_test123');

        $stripeErrorMessage = 'You cannot cancel this PaymentIntent because it has a status of canceled. ' .
            'Only a PaymentIntent with one of the following statuses may be canceled: requires_payment_method, ' .
            'requires_capture, requires_reauthorization, requires_confirmation, requires_action, expired, processing.';
        $stripeException = new InvalidRequestException($stripeErrorMessage);

        $this->stripeProphecy->cancelPaymentIntent('pi_test123')
            ->shouldBeCalledOnce()
            ->willThrow($stripeException);

        $allocatorProphecy = $this->prophesize(Allocator::class);
        $allocatorProphecy->releaseMatchFunds($donation)
            ->shouldBeCalledOnce();

        $this->entityManagerProphecy->flush()->shouldBeCalled();

        $this->sut = $this->getDonationService(allocatorProphecy: $allocatorProphecy);
        $this->sut->cancel($donation);

        $this->assertSame(DonationStatus::Cancelled, $donation->getDonationStatus());
    }

    public function testReleaseMatchFundsInTransactionReleasesForPendingDonation(): void
    {
        $donation = TestCase::someDonation();
        $this->assertSame(DonationStatus::Pending, $donation->getDonationStatus());

        $this->entityManagerProphecy->wrapInTransaction(Argument::type(\Closure::class))
            ->will(/** @param list<\Closure> $args */ fn(array $args): mixed => $args[0]());
        $this->donationRepoProphecy->findAndLockOneByUUID($donation->getUuid())
            ->willReturn($donation);

        $allocatorProphecy = $this->prophesize(Allocator::class);
        $allocatorProphecy->releaseMatchFunds($donation)
            ->shouldBeCalledOnce();

        $this->entityManagerProphecy->flush()->shouldBeCalledOnce();

        $this->sut = $this->getDonationService(allocatorProphecy: $allocatorProphecy);
        $this->sut->releaseMatchFundsInTransaction($donation->getUuid());
    }

    public function testReleaseMatchFundsInTransactionReleasesForCancelledDonation(): void
    {
        $donation = TestCase::someDonation();
        $donation->cancel();
        $this->assertSame(DonationStatus::Cancelled, $donation->getDonationStatus());

        $this->entityManagerProphecy->wrapInTransaction(Argument::type(\Closure::class))
            ->will(/** @param list<\Closure> $args */ fn(array $args): mixed => $args[0]());
        $this->donationRepoProphecy->findAndLockOneByUUID($donation->getUuid())
            ->willReturn($donation);

        $allocatorProphecy = $this->prophesize(Allocator::class);
        $allocatorProphecy->releaseMatchFunds($donation)
            ->shouldBeCalledOnce();

        $this->entityManagerProphecy->flush()->shouldBeCalledOnce();

        $this->sut = $this->getDonationService(allocatorProphecy: $allocatorProphecy);
        $this->sut->releaseMatchFundsInTransaction($donation->getUuid());
    }

    public function testReleaseMatchFundsInTransactionReleasesForReversedDonation(): void
    {
        $donation = TestCase::someDonation();
        $donation->recordRefundAt(new \DateTimeImmutable());
        $this->assertSame(DonationStatus::Refunded, $donation->getDonationStatus());

        $this->entityManagerProphecy->wrapInTransaction(Argument::type(\Closure::class))
            ->will(/** @param list<\Closure> $args */ fn(array $args): mixed => $args[0]());
        $this->donationRepoProphecy->findAndLockOneByUUID($donation->getUuid())
            ->willReturn($donation);

        $allocatorProphecy = $this->prophesize(Allocator::class);
        $allocatorProphecy->releaseMatchFunds($donation)
            ->shouldBeCalledOnce();

        $this->entityManagerProphecy->flush()->shouldBeCalledOnce();

        $this->sut = $this->getDonationService(allocatorProphecy: $allocatorProphecy);
        $this->sut->releaseMatchFundsInTransaction($donation->getUuid());
    }

    public function testReleaseMatchFundsInTransactionRefusesToReleaseForCollectedDonation(): void
    {
        $donation = TestCase::someDonation();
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

        $this->entityManagerProphecy->wrapInTransaction(Argument::type(\Closure::class))
            ->will(/** @param list<\Closure> $args */ fn(array $args): mixed => $args[0]());
        $this->donationRepoProphecy->findAndLockOneByUUID($donation->getUuid())
            ->willReturn($donation);

        $allocatorProphecy = $this->prophesize(Allocator::class);
        $allocatorProphecy->releaseMatchFunds(Argument::any())
            ->shouldNotBeCalled();

        $this->entityManagerProphecy->flush()->shouldNotBeCalled();

        $logger = new TestLogger();
        $this->sut = $this->getDonationService(logger: $logger, allocatorProphecy: $allocatorProphecy);
        $this->sut->releaseMatchFundsInTransaction($donation->getUuid());

        $this->assertStringContainsString('Refusing to release match funds for donation', $logger->logString);
    }

    public function testReleaseMatchFundsInTransactionRefusesToReleaseForPaidDonation(): void
    {
        $donation = TestCase::someDonation();
        $donation->collectFromStripeCharge(
            chargeId: 'ch_123',
            totalPaidFractional: 10000,
            transferId: 'tr_123',
            cardBrand: null,
            cardCountry: null,
            originalFeeFractional: '100',
            chargeCreationTimestamp: (new \DateTimeImmutable())->getTimestamp(),
        );
        $donation->recordPayout('po_123', new \DateTimeImmutable());
        $this->assertSame(DonationStatus::Paid, $donation->getDonationStatus());

        $this->entityManagerProphecy->wrapInTransaction(Argument::type(\Closure::class))
            ->will(/** @param list<\Closure> $args */ fn(array $args): mixed => $args[0]());
        $this->donationRepoProphecy->findAndLockOneByUUID($donation->getUuid())
            ->willReturn($donation);

        $allocatorProphecy = $this->prophesize(Allocator::class);
        $allocatorProphecy->releaseMatchFunds(Argument::any())
            ->shouldNotBeCalled();

        $this->entityManagerProphecy->flush()->shouldNotBeCalled();

        $logger = new TestLogger();
        $this->sut = $this->getDonationService(logger: $logger, allocatorProphecy: $allocatorProphecy);
        $this->sut->releaseMatchFundsInTransaction($donation->getUuid());

        $this->assertStringContainsString('Refusing to release match funds for donation', $logger->logString);
    }

    public function testReleaseMatchFundsInTransactionRefusesToReleaseForPendingDonationWithActiveReservation(): void
    {
        $donation = TestCase::someDonation();
        $donation->reserveFundsUntil(new \DateTimeImmutable('2025-01-01 12:05:00'));
        $this->assertSame(DonationStatus::Pending, $donation->getDonationStatus());

        $this->entityManagerProphecy->wrapInTransaction(Argument::type(\Closure::class))
            ->will(/** @param list<\Closure> $args */ fn(array $args): mixed => $args[0]());
        $this->donationRepoProphecy->findAndLockOneByUUID($donation->getUuid())
            ->willReturn($donation);

        $allocatorProphecy = $this->prophesize(Allocator::class);
        $allocatorProphecy->releaseMatchFunds(Argument::any())
            ->shouldNotBeCalled();

        $this->entityManagerProphecy->flush()->shouldNotBeCalled();

        $logger = new TestLogger();
        $this->sut = $this->getDonationService(
            logger: $logger,
            allocatorProphecy: $allocatorProphecy,
            clock: new MockClock(new \DateTimeImmutable('2025-01-01 12:00:00')),
        );
        $this->sut->releaseMatchFundsInTransaction($donation->getUuid());

        $this->assertStringContainsString('Refusing to release match funds for donation', $logger->logString);
        $this->assertStringContainsString('reservation extended until', $logger->logString);
    }

    public function testReleaseMatchFundsInTransactionReleasesForPendingDonationWithExpiredReservation(): void
    {
        $donation = TestCase::someDonation();
        $donation->reserveFundsUntil(new \DateTimeImmutable('2025-01-01 11:55:00'));
        $this->assertSame(DonationStatus::Pending, $donation->getDonationStatus());

        $this->entityManagerProphecy->wrapInTransaction(Argument::type(\Closure::class))
            ->will(/** @param list<\Closure> $args */ fn(array $args): mixed => $args[0]());
        $this->donationRepoProphecy->findAndLockOneByUUID($donation->getUuid())
            ->willReturn($donation);

        $allocatorProphecy = $this->prophesize(Allocator::class);
        $allocatorProphecy->releaseMatchFunds($donation)
            ->shouldBeCalledOnce();

        $this->entityManagerProphecy->flush()->shouldBeCalledOnce();

        $this->sut = $this->getDonationService(
            allocatorProphecy: $allocatorProphecy,
            clock: new MockClock(new \DateTimeImmutable('2025-01-01 12:00:00')),
        );
        $this->sut->releaseMatchFundsInTransaction($donation->getUuid());
    }
}
