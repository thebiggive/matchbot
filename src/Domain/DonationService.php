<?php

namespace MatchBot\Domain;

use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\DBAL\Exception\ServerException as DBALServerException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Exception\ORMException;
use GuzzleHttp\Exception\ClientException;
use MatchBot\Application\Actions\RegularGivingMandate\MandateCollectionRepeatedlyFailed;
use MatchBot\Application\Assertion;
use MatchBot\Application\Environment;
use MatchBot\Application\Matching\Adapter as MatchingAdapter;
use MatchBot\Application\Matching\Allocator;
use MatchBot\Application\Matching\DbErrorPreventedMatch;
use MatchBot\Application\Matching\ReservationMode;
use MatchBot\Application\Messenger\DonationUpserted;
use MatchBot\Application\Notifier\StripeChatterInterface;
use MatchBot\Application\Settings;
use MatchBot\Client\BadRequestException;
use MatchBot\Client\NotFoundException;
use MatchBot\Client\RyftClient;
use MatchBot\Client\Stripe;
use MatchBot\Application\HttpModels\DonationCreate;
use MatchBot\Domain\DomainException\CampaignNotOpen;
use MatchBot\Domain\DomainException\CharityAccountLacksNeededCapaiblities;
use MatchBot\Domain\DomainException\CouldNotCancelStripePaymentIntent;
use MatchBot\Domain\DomainException\CouldNotMakeStripePaymentIntent;
use MatchBot\Domain\DomainException\CouldNotRetrievePaymentMethod;
use MatchBot\Domain\DomainException\DomainRecordNotFoundException;
use MatchBot\Domain\DomainException\DonationAlreadyFinalised;
use MatchBot\Domain\DomainException\DonationCreateModelLoadFailure;
use MatchBot\Domain\DomainException\MandateNotActive;
use MatchBot\Domain\DomainException\NoDonorAccountException;
use MatchBot\Domain\DomainException\PaymentIntentNotSucceeded;
use MatchBot\Domain\DomainException\RegularGivingCollectionEndPassed;
use MatchBot\Domain\DomainException\RegularGivingDonationTooOldToCollect;
use MatchBot\Domain\DomainException\StripeAccountIdNotSetForAccount;
use MatchBot\Domain\DomainException\WrongCampaignType;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Ramsey\Uuid\UuidInterface;
use Random\Randomizer;
use Stripe\Card;
use Stripe\Charge;
use Stripe\ConfirmationToken;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\CardException;
use Stripe\Exception\InvalidRequestException;
use Stripe\PaymentIntent;
use Stripe\StripeObject;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Messenger\RoutableMessageBus;
use Symfony\Component\Notifier\ChatterInterface;
use Symfony\Component\Notifier\Exception\TransportExceptionInterface;
use Symfony\Component\Notifier\Message\ChatMessage;
use Symfony\Component\RateLimiter\Exception\RateLimitExceededException;
use Symfony\Component\RateLimiter\RateLimiterFactory;

class DonationService
{
    private const int MAX_RETRY_COUNT = 3;
    /**
     * Message excerpts that we expect to see sometimes from stripe on InvalidRequestExceptions. An exception
     * containing any of these strings should not generate an alarm.
     */
    public const array EXPECTED_STRIPE_INVALID_REQUEST_MESSAGES = [
        'The provided PaymentMethod has failed authentication',
        'You must collect the security code (CVC) for this card from the cardholder before you can use it',

        // When a donation is cancelled we update it to cancelled in the DB, which stops it being confirmed later. But
        // we can still get this error if the cancellation is too late to stop us attempting to confirm.
        // phpcs:ignore
        'This PaymentIntent\'s payment_method could not be updated because it has a status of canceled. You may only update the payment_method of a PaymentIntent with one of the following statuses: requires_payment_method, requires_confirmation, requires_action.',
        'The confirmation token has already been used to confirm a previous PaymentIntent',
        'This PaymentIntent\'s radar_options could not be updated because it has a status of canceled.',
        'This PaymentIntent\'s amount could not be updated because it has a status of canceled.',
        // phpcs:ignore
        'The parameter application_fee_amount cannot be updated on a PaymentIntent after a capture has already been made.',

        // people attempting to abuse the system may send donation confirmation requests with non-matching stripe customer IDs. We can't stop them, will just return an error to client:
        'does not match the expected customer',
    ];

    public const string STRIPE_DESTINATION_ACCOUNT_NEEDS_CAPABILITIES_MESSAGE = 'Your destination account needs to have at least one of the following capabilities enabled';


    /**
     * Previously donations were genereated from API requests in a separate class. That code has now been
     * consolidated into this class, but this closure is retained to allow donations to be set for test scenarios.
     * @var \Closure():Donation|null
     */
    private ?\Closure $fakeDonationProviderForTestUseOnly = null;

    private ReservationMode $reservationsMode;

    public function __construct(
        private Allocator $allocator,
        private DonationRepository $donationRepository,
        private CampaignRepository $campaignRepository,
        private LoggerInterface $logger,
        private EntityManagerInterface $entityManager,
        private Stripe $stripe,
        private MatchingAdapter $matchingAdapter,
        private StripeChatterInterface|ChatterInterface $chatter,
        private ClockInterface $clock,
        private RateLimiterFactory $creationRateLimiterFactory,
        private DonorAccountRepository $donorAccountRepository,
        private RoutableMessageBus $bus,
        private DonationNotifier $donationNotifier,
        private CampaignService $campaignService,
        private \Redis $redis,
        private RateLimiterFactory $confirmRateLimitFactory,
        private RegularGivingNotifier $regularGivingNotifier,
        private RyftClient $ryftClient,
        Settings $settings,
    ) {
        $this->reservationsMode = $settings->enableNoReservationsMode ? ReservationMode::NoReservation : ReservationMode::Reservation;
    }

    /**
     * Creates a new pending ad-hoc donation.
     *
     * @param DonationCreate $donationData Details of the desired donation, as sent from the browser
     * @param string $pspCustomerId The Stripe customer ID of the donor
     * @param PersonId $donorId
     *
     * @throws CampaignNotOpen
     * @throws CharityAccountLacksNeededCapaiblities
     * @throws CouldNotMakeStripePaymentIntent
     * @throws DBALServerException
     * @throws DonationCreateModelLoadFailure
     * @throws ORMException
     * @throws StripeAccountIdNotSetForAccount
     * @throws TransportExceptionInterface
     * @throws RateLimitExceededException
     * @throws WrongCampaignType
     * @throws \MatchBot\Client\NotFoundException
     * @throws DbErrorPreventedMatch
     */
    public function createDonation(DonationCreate $donationData, string $pspCustomerId, PersonId $donorId): Donation
    {
        try {
            return $this->doCreateDonation($pspCustomerId, $donationData, $donorId);
        } catch (RetryableException $exception) {
            /**
             * See notes on {@see self::enrollNewDonation} for EM side effect details.
             */
            $this->logger->warning("Error creating donation, will retry: " . $exception->getMessage());
            return $this->doCreateDonation($pspCustomerId, $donationData, $donorId);
        }
    }


    /**
     * @param DonationCreate $donationData
     * @return Donation
     * @throws \UnexpectedValueException if inputs invalid, including projectId being unrecognised
     * @throws NotFoundException
     */
    public function buildFromAPIRequest(DonationCreate $donationData, PersonId $donorId): Donation
    {
        // can't work out why one test (testSuccessWithMatchedCampaignAndInitialCampaignDuplicateError)
        // is failing if we don't pass useFake false here - the verison on develop seems to also return a
        // donation object passed in from the test case on the second invocation.

        if ($this->fakeDonationProviderForTestUseOnly) {
            return $this->fakeDonationProviderForTestUseOnly->__invoke();
        }

        if (!in_array($donationData->psp, \array_map(fn($psp) => $psp->value, PaymentServiceProvider::cases()), true)) {
            throw new \UnexpectedValueException(sprintf(
                'PSP %s is invalid',
                $donationData->psp,
            ));
        }

        $campaign = $this->campaignRepository->findOneBy(['salesforceId' => $donationData->projectId->value]);

        if (!$campaign) {
            // Fetch data for as-yet-unknown campaigns on-demand
            $this->logger->info("Loading unknown campaign ID {$donationData->projectId} on-demand");
            try {
                $campaign = $this->campaignRepository->pullNewFromSf($donationData->projectId);
            } catch (ClientException $exception) {
                $this->logger->error("Pull error for campaign ID {$donationData->projectId}: {$exception->getMessage()}");
                throw new \UnexpectedValueException('Campaign does not exist');
            }

            if ($this->clock->now() > new \DateTimeImmutable("Wed Apr 16 10:00:00 AM BST 2025")) {
                $this->logger->warning("Unexpected individual campaign {$campaign->getSalesforceId()} pulled from SF - should have been prewarmed");
            }

            // pullNewFromSf() does an initial flush for Campaign. This one flushes stats.
            $this->campaignService->pullFundsAndUpdateStats(campaign: $campaign, flush: true);

            // Because this case of campaigns being set up individually is relatively rare,
            // it is the one place outside of `UpdateCampaigns` where we clear the whole
            // result cache. It's currently the only user-invoked or single item place where
            // we do so.
            $this->entityManager->getConfiguration()->getResultCache()?->clear();
        }

        if ($donationData->currencyCode !== $campaign->getCurrencyCode()) {
            throw new \UnexpectedValueException(sprintf(
                'Currency %s is invalid for campaign',
                $donationData->currencyCode,
            ));
        }

        return Donation::fromApiModel($donationData, $campaign, $donorId);
    }

    /**
     * @param \Closure $retryable The action to be executed and then retried if necessary
     * @param string $actionName The name of the action, used in logs.
     * @throws ORMException|DBALServerException if they're occurring when max retry count reached.
     */
    private function runWithPossibleRetry(
        \Closure $retryable,
        string $actionName
    ): void {
        $retryCount = 0;
        while ($retryCount < self::MAX_RETRY_COUNT) {
            try {
                $retryable();
                if ($retryCount > 0) {
                    $this->logger->error(
                        "$actionName SUCCEEDED after $retryCount retry - retry process is not useless. " .
                        "See MAT-388. See info logs for original exception"
                    );
                }
                return;
            } catch (RetryableException $exception) {
                $retryCount++;
                $this->logger->info(
                    sprintf(
                        $actionName . ' error: %s. Retrying %d of %d.',
                        $exception->getMessage(),
                        $retryCount,
                        self::MAX_RETRY_COUNT,
                    )
                );

                $seconds = (new Randomizer())->getFloat(0.1, 1.1);
                $this->clock->sleep($seconds);

                if ($retryCount === self::MAX_RETRY_COUNT) {
                    $this->logger->error(
                        sprintf(
                            $actionName . ' error: %s. Giving up after %d retries.',
                            $exception->getMessage(),
                            self::MAX_RETRY_COUNT,
                        )
                    );

                    throw $exception;
                }
            }
        }
    }

    /**
     * Finalized a donation, instructing stripe to attempt to take payment immediately for a donor
     * making an immediate, online donation.
     *
     * @param null|'on_session'|'off_session' $confirmationTokenSetupFutureUsage
     * @throws ApiErrorException
     * @throws RegularGivingDonationTooOldToCollect
     * @throws PaymentIntentNotSucceeded
     * @throws RateLimitExceededException
     * @return \Stripe\PaymentIntent|null payment intent for stripe, null for ryft.
     */
    public function confirmOnSessionDonation(
        Donation $donation,
        ?StripeConfirmationTokenId $tokenId,
        ?string $confirmationTokenSetupFutureUsage,
        ?string $ryftPaymentSessionId,
    ): ?\Stripe\PaymentIntent {
        $psp = $donation->paymentServiceProvider();
        Assertion::notNull($psp, 'Donation must have a payment service provider');
        $confirmationToken = null;
        if ($psp === PaymentServiceProvider::Stripe) {
            Assertion::notNull($tokenId);
            $confirmationToken = $this->stripe->retrieveConfirmationToken($tokenId);

            /**
             * phpstan is newly reporting a variable type issue here, hard to see at a glance exactly what the issue
             * is as the type involved is rather complicated.
             *
             * @var StripeObject&object{
             *     card: null|object{country: string, brand: string, fingerprint: string},
             *     pay_by_bank: null|StripeObject
             * } $paymentMethodPreview
             */
            $paymentMethodPreview = $confirmationToken->payment_method_preview; // @phpstan-ignore varTag.type

            $this->limitNewPaymentCardUsageRate($paymentMethodPreview, $donation);
            $card = null;
        } elseif ($psp === PaymentServiceProvider::Ryft) {
            Assertion::notNull($ryftPaymentSessionId, 'Ryft payment session ID must be set for Ryft PSP');

            $ryftAccountId = $donation->getCampaign()->getCharity()->getRyftAccountId();
            Assertion::notNull($ryftAccountId, 'Ryft account ID must be set for Ryft PSP');
            $paymentSession = $this->ryftClient->fetchPaymentSession(
                $ryftAccountId,
                $ryftPaymentSessionId
            );

            $countryCode = $paymentSession['paymentMethod']['card']['binDetails']['issuerCountry'] ?? null;

            if ($countryCode === null) {
                $this->logger->warning("Null country on card for donation {$donation->getUuid()}");
            }

            $country = \is_string($countryCode) ? Country::fromAlpha2($countryCode) : null;

            $card = new PaymentCard(
                CardBrand::from(strtolower($paymentSession['paymentMethod']['card']['scheme'])),
                $country,
            );
        } else {
            throw new \InvalidArgumentException('Unsupported payment service provider: ' . $psp->name);
        }

        $this->updateDonationFeesFromConfirmationTokenOrCard($donation, $confirmationToken, $card);

        if ($psp === PaymentServiceProvider::Ryft) {
            /** @var array{amount: int, id: string, paymentMethod: array{card: array{scheme: string, binDetails?: array{issuerCountry: string}}}} $paymentSession */
            \assert(isset($ryftAccountId)); // @phpstan-ignore isset.variable (psalm still needs this)

            // The session amount is independent of the fee and should match the donor's fixed payment amount.
            // Fee calculation above may legitimately change after the session was created.
            Assertion::same($paymentSession['amount'], $donation->getAmountFractionalIncTip());

            $donationWasPreviouslyCollected = $donation->getDonationStatus() === DonationStatus::Collected;

            $capture = $this->ryftClient->capturePayment(
                $ryftAccountId,
                $paymentSession,
                Money::fromPence($donation->getAmountToDeductFractional(), $donation->currency()),
            );

            if ($capture['paymentMethodId'] !== null) {
                $donation->setTransactionId($capture['paymentMethodId']);
            }

            $donation->collectFromRyftPaymentSession(
                amount: Money::fromPence($capture['amount'], Currency::fromIsoCode($capture['currency'])),
                originalFeeFractional: Money::fromPence($capture['platformFee'], Currency::fromIsoCode($capture['currency'])),
                at: $this->clock->now(),
            );


            // We believe having expected match funds is impossible at this stage
            //  as we are collecting synchronously for Ryft and we
            // called Donation#assertIsReadyToConfirm earlier in this thread. So if we get an alarm from here
            // it's a new bug or we misunderstood.
            $this->logErrorIfExpectedMatchFundsMissing($donation);

            $this->notifyDonationSuccesIfRequired($donation, $donationWasPreviouslyCollected);
        }

        // We flush now to make sure the actual fees we're charging are recorded. If there's any DB error at this point
        // we prefer to crash without collecting the donation over collecting the donation without a proper record
        // or what we're charging.
        $this->entityManager->flush();

        $paymentIntentId = $donation->getTransactionId();

        Assertion::false(
            $donation->getDonationStatus() === DonationStatus::PreAuthorized,
            'A pre-authed donation would not be on-session'
        );
        // following line has no mutation coverage but I think its fine to delete anyway given new assertion above.
        $donation->checkPreAuthDateAllowsCollectionAt($this->clock->now());

        if ($psp === PaymentServiceProvider::Stripe) {
            \assert(isset($paymentMethodPreview));
            \assert(isset($paymentIntentId));
            \assert(isset($tokenId));
            $paymentIntent = $this->stripe->retrievePaymentIntent($paymentIntentId);

            // Check if PaymentIntent has a payment_method of a different type
            /** @var string|null $paymentMethodId */
            $paymentMethodId = $paymentIntent->payment_method ?? null;

            if ($paymentMethodId !== null) {
                $paymentIntent = $this->updatePaymentMethodFromStripe(
                    donation: $donation,
                    paymentMethodId: $paymentMethodId,
                    paymentMethodPreview: $paymentMethodPreview,
                    paymentIntentId: $paymentIntentId,
                    paymentIntent: $paymentIntent
                );
            }

            if ($confirmationTokenSetupFutureUsage === null && $paymentIntent->setup_future_usage !== null) {
                $paymentIntentId = $this->replacePaymentIntent($donation, $paymentIntentId);
            }

            $updatedIntent = $this->stripe->confirmPaymentIntent(
                $paymentIntentId, // May have changed just above, if setup_future_usage did.
                [
                    'confirmation_token' => $tokenId->stripeConfirmationTokenId,
                    'return_url' => $donation->getReturnUrl(),
                ]
            );

            $this->throwIfUnsuccessful($updatedIntent);
        }

        return $updatedIntent ?? null;
    }

    /**
     * @throws \UnexpectedValueException if PSP unexpected or scope not supported for PSP.
     * @throws \LogicException if refund amount reported back is out of sync.
     * @throws \Exception if refund fails.
     */
    public function refund(Donation $donation, RefundScope $scope, string $refundRequestId): void
    {
        switch ($scope) {
            case RefundScope::tip:
                $amountToRefund = Money::fromNumericString($donation->getTipAmount(), $donation->currency());
                break;
            case RefundScope::full:
                $totalPaid = $donation->getTotalPaidByDonor();
                \assert($totalPaid !== null, 'Total paid must be set for full refund');
                $amountToRefund = Money::fromNumericString($totalPaid, $donation->currency());
                break;
            default:
                throw new \LogicException('Unexpected refund scope');
        }

        if ($donation->getPsp() === PaymentServiceProvider::Stripe->value) {
            $paymentIntentId = $donation->getTransactionId();
            \assert(isset($paymentIntentId));
            $paymentMethodType = $donation->getPaymentMethodType();
            \assert($paymentMethodType !== null, 'Payment method type must be set for refund');
            // Psalm is insisting on return value use in CI and disallowing suppressing the same thing on local.
            $_refund = $this->stripe->createRefund(
                paymentIntentId: $paymentIntentId,
                paymentMethodType: $paymentMethodType,
                donorEmailAddress: $donation->getDonorEmailAddress(),
                amount: $amountToRefund,
                // Scope passed to add metadata hint to help with any investigations. Does not change $amount.
                scope: $scope,
                refundRequestId: $refundRequestId,
            );

            // For Stripe we rely on payment intent hooks in StripePaymentsUpdate to set the new donation status, once
            // the refund's fully processed.

            return;
        }

        if ($donation->getPsp() === PaymentServiceProvider::Ryft->value) {
            $ryftAccountId = $donation->getCampaign()->getCharity()->getRyftAccountId();
            Assertion::notNull($ryftAccountId, 'Ryft account ID must be set for Ryft PSP');
            Assertion::notNull($donation->ryftPaymentSessionId, 'Ryft session ID must be set');

            try {
                $this->ryftClient->refundPayment(
                    $ryftAccountId,
                    $donation->ryftPaymentSessionId,
                    $amountToRefund,
                    // Scope passed to add free-text `reason` to help with any investigations. Does not change $amount.
                    $scope,
                );
            } catch (BadRequestException $exception) {
                // Ryft uses this exception only for locally rejected refund scopes, before sending a request.
                if ($donation->getRefundRequestId()?->toString() === $refundRequestId) {
                    $donation->completeRefundRequest(\Ramsey\Uuid\Uuid::fromString($refundRequestId));
                    $this->entityManager->flush();
                }

                throw $exception;
            }

            // No Ryft webhooks yet. Any `RyftClient::refundPayment()` that didn't throw either succeeded or probably will async.
            $donation->recordRefundAt($this->clock->now());
            $donation->completeRefundRequest(\Ramsey\Uuid\Uuid::fromString($refundRequestId));
            $this->entityManager->flush();
            $this->bus->dispatch(DonationUpserted::fromDonationEnveloped($donation));

            return;
        }

        throw new \UnexpectedValueException('Unsupported PSP for refunds');
    }

    public function updateRyftPaymentSession(Donation $donation): void
    {
        $paymentSessionId = $donation->ryftPaymentSessionId;
        if ($paymentSessionId === null) {
            $this->logger->warning(sprintf(
                'Cannot update Ryft payment session for donation %s: no payment session ID is recorded',
                $donation->getUuid(),
            ));
            return;
        }

        $ryftAccountId = $donation->getCampaign()->getCharity()->getRyftAccountId();
        Assertion::notNull($ryftAccountId, 'Ryft account ID must be set for Ryft PSP');

        $currentSession = $this->ryftClient->fetchPaymentSession($ryftAccountId, $paymentSessionId);
        $amount = $donation->getAmountFractionalIncTip();
        if ($currentSession['amount'] === $amount) {
            return;
        }

        $this->ryftClient->updatePaymentSession(
            ryftAccountId: $ryftAccountId,
            ryftPaymentSessionId: $paymentSessionId,
            amount: Money::fromPence($amount, $donation->currency()),
        );
    }

    /**
     * Trigger collection of funds from a pre-authorized donation associated with a regular giving mandate.
     *
     * Where a charge fails ({@see PaymentIntentNotSucceeded}), emails the donor. They can typically amend payment
     * details for a week to remedy it. If the charge fails after that week the mandate will be cancelled.
     *
     * Returns success or failure; won't throw when a card exception is new and remediation is still possible.
     *
     * @throws RegularGivingCollectionEndPassed|MandateNotActive|MandateCollectionRepeatedlyFailed
     */
    #[\NoDiscard]
    public function confirmPreAuthorized(Donation $donation): bool
    {
        $stripeAccountId = $donation->getPspCustomerId();
        Assertion::notNull($stripeAccountId);
        $donorAccount = $this->donorAccountRepository->findByStripeIdOrNull($stripeAccountId);

        if ($donorAccount === null) {
            throw new NoDonorAccountException("Donor account not found for donation $donation");
        }

        $mandate = $donation->getMandate();
        \assert($mandate !== null, 'Mandate must be set for regular giving donation');
        $currentMandateStatus = $mandate->getStatus();
        if ($currentMandateStatus !== MandateStatus::Active) {
            throw new MandateNotActive(
                "Not confirming donation as mandate is '{$currentMandateStatus->name}', not Active"
            );
        }

        $donation->checkPreAuthDateAllowsCollectionAt($this->clock->now());

        $campaign = $donation->getCampaign();
        if ($campaign->regularGivingCollectionIsEndedAt($this->clock->now())) {
            $collectionEnd = $campaign->getRegularGivingCollectionEnd();
            Assertion::notNull($collectionEnd);

            $donation->cancel();
            $mandate->campaignEnded();

            throw new RegularGivingCollectionEndPassed(
                "Cannot confirm a donation now, " .
                "regular giving collections for campaign {$campaign->getSalesforceId()} ended " .
                "at {$collectionEnd->format('Y-m-d')}"
            );
        }

        $paymentMethod = $donorAccount->getRegularGivingPaymentMethod();

        if ($paymentMethod === null) {
            throw new \MatchBot\Domain\NoRegularGivingPaymentMethod(
                "Cannot confirm donation {$donation->getUuid()} for " .
                "{$donorAccount->stripeCustomerId->stripeCustomerId}, no payment method"
            );
        }

        try {
            $this->confirmDonationWithSavedPaymentMethod(donation: $donation, paymentMethodId: $paymentMethod, offSession: true);
        } catch (PaymentIntentNotSucceeded $exception) {
            $this->regularGivingNotifier->notifyCollectionFailed($donation, $this->clock->now());
            $this->logger->warning('PaymentIntentNotSucceeded for donation ' . $donation->getUuid()->toString() . ', will notify donor: ' . $exception->getMessage());

            if ($donation->getPreAuthorizationDate() < $this->clock->now()->modify("-1 week")) {
                throw new MandateCollectionRepeatedlyFailed();
            }

            return false;
        }

        return true;
    }

    /**
     * Does multiple things required when a new donation is added to the system including:
     * - Checking that the campaign is open
     * - Allocating match funds to the donation
     * - Creating Stripe Payment intent
     *
     * On retryable database errors, the passed `$donation` will be detached from the EM on the assumption that
     * callers will use a new one. The exception is re-thrown when this happens.
     *
     * @param bool $attemptMatching Whether to use match funds. Match funds will be withdrawn based on
     *                              availability or donation amount, which ever is smaller.
     *
     * @throws CampaignNotOpen
     * @throws CharityAccountLacksNeededCapaiblities
     * @throws CouldNotMakeStripePaymentIntent
     * @throws DBALServerException
     * @throws ORMException
     * @throws StripeAccountIdNotSetForAccount
     * @throws WrongCampaignType
     * @throws NotFoundException
     */
    public function enrollNewDonation(Donation $donation, bool $attemptMatching, bool $dispatchUpdateMessage = true): void
    {
        $campaign = $donation->getCampaign();

        $campaign->checkIsReadyToAcceptDonation($donation, $this->clock->now());

        // Handling txn ourselves because Doctrine closes EM on errors. We want to only remove the new Donation from
        // tracking instead so that a retry can work.
        $this->entityManager->beginTransaction();

        // Must persist before Stripe work to have ID available. No retries at this level as it's cleaner to begin
        // again with a fresh donation.
        $this->entityManager->persist($donation);
        $this->entityManager->flush();

        if ($campaign->isMatched() && $attemptMatching) {
            try {
                $this->attemptFundingAllocation($donation);
            } catch (RetryableException) { // here
                $this->attemptFundingAllocation($donation);
            }
        }

        // There's potential that funding withdrawls could be lost without the donor knowing, so we take a copy of the total
        // here for them and we won't allow the donation to be confirmed if the total does not match the expectation later,
        // e.g. in case of a front end bug that stops them seeing the notification that the withdrawls expired.
        $donation->setExpectedMatchAmount($donation->getFundingWithdrawalTotalAsObject());

        $fiveMinutes = new \DateInterval('PT5M');

        $donation->reserveFundsUntil($this->clock->now()->add($fiveMinutes));

        $this->entityManager->commit();

        // Regular Giving enrolls donations with `DonationStatus::PreAuthorized`, which get Payment Intents later instead.
        if ($donation->getPsp() === PaymentServiceProvider::Stripe->value && $donation->getDonationStatus() === DonationStatus::Pending) {
            $this->loadCampaignsStripeId($campaign);
            $this->createAndAssociatePaymentIntent($donation);
        }

        if ($dispatchUpdateMessage) {
            $this->bus->dispatch(DonationUpserted::fromDonationEnveloped($donation));
        }
    }

    private function doUpdateDonationFees(
        Donation $donation,
    ): void {
        $updatedIntentData = [
            // only setting things that may need to be updated at this point.
            'metadata' => [
                'stripeFeeRechargeGross' => $donation->getCharityFeeGross(),
                'stripeFeeRechargeNet' => $donation->getCharityFee(),
                'stripeFeeRechargeVat' => $donation->getCharityFeeVat(),
            ],

            // See https://stripe.com/docs/connect/destination-charges#application-fee
            // Update the fee amount in case the final charge was from
            // e.g. a Non EU / Amex card where fees are varied.
            'application_fee_amount' => $donation->getAmountToDeductFractional(),
            // Note that `on_behalf_of` is set up on create and is *not allowed* on update.
        ];

        $paymentIntentId = $donation->getTransactionId();
        if ($paymentIntentId !== null) {
            $this->stripe->updatePaymentIntent($paymentIntentId, $updatedIntentData);
        }
    }

    private function updateDonationFeesFromConfirmationTokenOrCard(
        Donation $donation,
        ?ConfirmationToken $confirmationToken,
        ?PaymentCard $paymentCard,
    ): void {
        /**
         *  phpstan is newly reporting a variable type issue here, hard to see at a glance exactly what the issue
         *  is as the type involved is rather complicated.
         * @var StripeObject&object{
         *     card: null|object{country: string, brand: string, fingerprint: string},
         *     pay_by_bank: null|StripeObject
         * } $paymentMethodPreview
         */
        $paymentMethodPreview = $confirmationToken?->payment_method_preview; // @phpstan-ignore varTag.type

        if ($paymentCard !== null) {
            $card = $paymentCard;
        } elseif ($paymentMethodPreview->card !== null) {
            $cardBrand = CardBrand::fromNameOrNull($paymentMethodPreview->card->brand) ?? throw new \Exception('Missing card brand');
            $cardCountry = Country::fromAlpha2OrNull($paymentMethodPreview->card->country) ?? throw new \Exception('Missing card country');

            $this->logger->info(sprintf(
                'Donation UUID %s has card brand %s and country %s',
                $donation->getUuid(),
                $cardBrand->value,
                $cardCountry,
            ));

            $card = new PaymentCard($cardBrand, $cardCountry);
        } else {
            // if we had a ctoken at all we're not using Donation Funds so must be using Pay By Bank, which
            // has no card / default fees.
            \assert($paymentMethodPreview->pay_by_bank !== null, 'Pay by bank must be set when no card is present');
            $card = null;
        }
        $donation->setPaymentCard($card);

        $this->doUpdateDonationFees(
            donation: $donation,
        );
    }

    /**
     * Creates a payment intent at Stripe and records the PI ID against the donation.
     * @throws RegularGivingDonationTooOldToCollect
     */
    public function createAndAssociatePaymentIntent(Donation $donation): void
    {
        Assertion::same($donation->getPsp(), PaymentServiceProvider::Stripe->value);

        $now = $this->clock->now();

        $donation->checkPreAuthDateAllowsCollectionAt($now);

        try {
            $intent = $this->stripe->createPaymentIntent($donation->createStripePaymentIntentPayload());
        } catch (ApiErrorException $exception) {
            $message = $exception->getMessage();

            $accountLacksCapabilities = str_contains(
                $message,
                self::STRIPE_DESTINATION_ACCOUNT_NEEDS_CAPABILITIES_MESSAGE
            );

            $failureMessage = sprintf(
                'Stripe Payment Intent create error on %s, %s [%s]: %s. Charity: %s [%s].',
                $donation->getUuid(),
                $exception->getStripeCode() ?? 'unknown',
                get_class($exception),
                $message,
                $donation->getCampaign()->getCharity()->getName(),
                $donation->getCampaign()->getCharity()->getStripeAccountId() ?? 'unknown',
            );

            $level = $accountLacksCapabilities ? LogLevel::WARNING : LogLevel::ERROR;
            $this->logger->log($level, $failureMessage);

            if ($accountLacksCapabilities) {
                $env = getenv('APP_ENV');
                \assert(is_string($env));
                $failureMessageWithContext = sprintf(
                    '[%s] %s',
                    $env,
                    $failureMessage,
                );
                $this->chatter->send(new ChatMessage($failureMessageWithContext));

                throw new CharityAccountLacksNeededCapaiblities();
            }

            throw new CouldNotMakeStripePaymentIntent();
        }

        $donation->setTransactionId($intent->id);

        // @todo-MAT-388: remove runWithPossibleRetry if we determine its not useful and unwrap body of function below
        $this->runWithPossibleRetry(
            function () use ($donation) {
                $this->entityManager->persist($donation);
                $this->entityManager->flush();
            },
            'Donation Create persist after stripe work'
        );
    }

    /**
     * Sets donation to cancelled in matchbot db, releases match funds, cancels payment in stripe, and updates
     * salesforce.
     *
     * Call this from inside a transaction and with a locked donation to avoid double releasing funds associated with
     * the donation.
     * @throws CouldNotCancelStripePaymentIntent
     * @throws DonationAlreadyFinalised
     */
    public function cancel(Donation $donation): void
    {
        if ($donation->getDonationStatus() === DonationStatus::Cancelled) {
            $this->logger->info("Donation ID {$donation->getUuid()} was already Cancelled");

            return;
        }

        if ($donation->getDonationStatus()->isSuccessful()) {
            // If a donor uses browser back before loading the thank you page, it is possible for them to get
            // a Cancel dialog and send a cancellation attempt to this endpoint after finishing the donation.

            throw new DonationAlreadyFinalised(
                "Donation ID {$donation->getUuid()} could not be cancelled as {$donation->getDonationStatus()->value}"
            );
        }

        $transactionId = $donation->getTransactionId();
        if ($donation->getPsp() === PaymentServiceProvider::Stripe->value && $transactionId !== null) {
            try {
                $this->stripe->cancelPaymentIntent($transactionId);
            } catch (ApiErrorException $exception) {
                /**
                 * As per the notes in {@see Allocator::releaseMatchFunds()}, we
                 * occasionally see double-cancels from the frontend. If Stripe tell us the
                 * Cancelled Donation's PI is canceled [note US spelling doesn't match our internal
                 * status], in all CC21 checks this seemed to be the situation.
                 *
                 * Instead of panicking in this scenario, our best available option is to log only a
                 * notice – we can still easily find these in the logs on-demand if we need to
                 * investigate proactively – and return 200 OK to the frontend.
                 */
                $doubleCancelMessage = 'You cannot cancel this PaymentIntent because it has a status of canceled.';
                $returnError = !str_starts_with($exception->getMessage(), $doubleCancelMessage);
                $stripeErrorLogLevel = $returnError ? LogLevel::ERROR : LogLevel::NOTICE;

                // We use the same log message, but reduce the severity in the case where we have detected
                // that it's unlikely to be a serious issue.
                $this->logger->log(
                    $stripeErrorLogLevel,
                    'Stripe Payment Intent cancel error: ' .
                    get_class($exception) . ': ' . $exception->getMessage()
                );

                if ($returnError) {
                    throw new CouldNotCancelStripePaymentIntent(previous: $exception);
                } // Else likely double-send -> fall through to normal return the donation as-is.
            }
        }

        $this->logger->info("Cancelled donation UUID {$donation->getUuid()}");

        $donation->cancel();

        // Save & flush early to reduce chance of lock conflicts.
        $this->save($donation);

        if ($donation->getCampaign()->isMatched()) {
            $this->allocator->releaseMatchFunds($donation);
        }
    }

    /**
     * Save donation in all cases. Also send updated donation data to Salesforce, *if* we know
     * enough to do so successfully.
     *
     * Assumes it will be called only after starting a transaction pre-donation-select.
     *
     * @param Donation $donation
     */
    public function save(Donation $donation): void
    {
        // SF push and the corresponding DB persist only happens when names are already set.
        // There could be other data we need to save before that point, e.g. comms
        // preferences, so to be safe we persist here first.
        $this->entityManager->persist($donation);
        $this->entityManager->flush();

        if (!$donation->hasEnoughDataForSalesforce()) {
            return;
        }

        $this->bus->dispatch(DonationUpserted::fromDonationEnveloped($donation));
    }

    /**
     * InvalidRequestException can have various possible messages. If it's one we've seen before that we don't believe
     * indicates a bug or failure in matchbot then we just send an error message to the client. If it's something we
     * haven't seen before or didn't expect then we will also generate an alarm for Big Give devs to deal with.
     * @param InvalidRequestException $exception
     * @return bool
     */
    public static function errorMessageFromStripeIsExpected(InvalidRequestException $exception): bool
    {
        $exceptionMessage = $exception->getMessage();

        foreach (DonationService::EXPECTED_STRIPE_INVALID_REQUEST_MESSAGES as $expectedMessage) {
            if (str_contains($exceptionMessage, $expectedMessage)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Within a transaction, loads a donation from the DB and then releases any funding matched to it.
     *
     * If the matching for the donation has already been released (e.g. by another process after the donationId
     * was found but before we lock the donation here) then this should be a no-op because Donation::fundingWithdrawals
     * are eagerly loaded with the donation so will be empty.
     *
     * @throws LockConflictedException in case there is another process trying to deal with this donation right now,
     * e.g. to confirm it.
     */
    public function releaseMatchFundsInTransaction(UuidInterface $donationId): void
    {
        $this->entityManager->wrapInTransaction(function () use ($donationId) {
            $donation = $this->donationRepository->findAndLockOneByUUID($donationId);
            Assertion::notNull($donation);

            if (
                !in_array($donation->getDonationStatus(), [DonationStatus::Pending, DonationStatus::Cancelled], true)
                && !$donation->getDonationStatus()->isReversed()
            ) {
                $this->logger->info(sprintf(
                    'Refusing to release match funds for donation %s with status %s',
                    $donationId->toString(),
                    $donation->getDonationStatus()->value,
                ));
                return;
            }

            if ($donation->getDonationStatus() === DonationStatus::Pending) {
                if ($donation->fundsReservedUntil !== null && $donation->fundsReservedUntil >= $this->clock->now()) {
                    $this->logger->info(sprintf(
                        'Refusing to release match funds for donation %s: reservation extended until %s',
                        $donationId->toString(),
                        $donation->fundsReservedUntil->format(\DateTimeInterface::ATOM),
                    ));
                    return;
                }
            }

            $this->allocator->releaseMatchFunds($donation);

            $this->entityManager->flush();
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function donationAsApiModel(UuidInterface $donationUUID): array
    {
        $donation = $this->donationRepository->findOneByUUID($donationUUID);

        if (!$donation) {
            throw new DomainRecordNotFoundException('Donation not found');
        }

        return $donation->toFrontEndApiModel();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function findAllCompleteForCustomerAsAPIModels(StripeCustomerId $stripeCustomerId): array
    {
        $donations = $this->donationRepository->findAllCompleteForCustomer($stripeCustomerId);

        return array_map(fn(Donation $donation) => $donation->toFrontEndApiModel(), $donations);
    }

    /**
     * @throws PaymentIntentNotSucceeded
     * @throws CouldNotRetrievePaymentMethod
     */
    public function confirmDonationWithSavedPaymentMethod(
        Donation $donation,
        StripePaymentMethodId $paymentMethodId,
        bool $offSession,
    ): void {
        $paymentIntentId = $donation->getTransactionId();

        $this->updateDonationFeesFromPaymentMethodId($donation, $paymentMethodId);
        // We flush now to make sure the actual fees we're charging are recorded. If there's any DB error at this point
        // we prefer to crash without collecting the donation over collecting the donation without a proper record
        // or what we're charging.
        $this->entityManager->flush();

        Assertion::notNull($paymentIntentId);
        try {
            $paymentIntent = $this->stripe->confirmPaymentIntent(
                $paymentIntentId,
                [
                    'payment_method' => $paymentMethodId->stripePaymentMethodId,
                    'return_url' => $donation->getReturnUrl(),
                    'off_session' => $offSession,
                ]
            );
        } catch (CardException $exception) {
            $this->logger->info('CardException during confirmDonationWithSavedPaymentMethod: ' . $exception->getMessage());
            $paymentIntent = $this->stripe->retrievePaymentIntent($paymentIntentId);
            throw new PaymentIntentNotSucceeded($paymentIntent, "CardException: " . $exception->getMessage());
        }

        $this->logger->info("PaymentIntent: {$paymentIntent->toJSON()}");

        if ($paymentIntent->status !== PaymentIntent::STATUS_SUCCEEDED) {
            throw new PaymentIntentNotSucceeded(
                $paymentIntent,
                "Payment Intent not succeded, status is {$paymentIntent->status}",
            );
        }
    }

    /**
     * For use when we have confirmed a donation and need to update it synchronously before further processing -
     * i.e. to know whether to go on to start a regular giving agreement if it was sucessful.
     */
    public function queryStripeToUpdateDonationStatus(Donation $donation): void
    {
        $paymentIntentID = $donation->getTransactionId();
        if ($paymentIntentID === null) {
            return;
        }

        $paymentIntent = $this->stripe->retrievePaymentIntent($paymentIntentID);

        if ($paymentIntent->status !== PaymentIntent::STATUS_SUCCEEDED) {
            return;
        }

        $charge = $paymentIntent->latest_charge;
        if ($charge === null) {
            return;
        }

        $charge = $this->stripe->retrieveCharge((string) $charge);

        if ($charge->status !== Charge::STATUS_SUCCEEDED) {
            return;
        }

        $this->updateDonationStatusFromSuccessfulCharge($charge, $donation);
    }

    /**
     * Sets donation status, if necessary, and also additional metadata after a charge. Expected to be called multiple
     * times per donation safely, e.g. once with less info immediately upon charge.succeeded and later when there's
     * additional info about original Stripe fees on charge.updated.
     */
    public function updateDonationStatusFromSuccessfulCharge(Charge $charge, Donation $donation): void
    {
        $startingOriginalPspFee = $donation->getOriginalPspFee();
        $uuid = $donation->getUuid()->toString();
        $this->logger->info(sprintf('Updating donation %s with starting original fee %s', $uuid, $startingOriginalPspFee));
        $this->logger->info('updating donation from charge: ' . $charge->toJSON());

        $donationWasPreviouslyCollected = $donation->getDonationStatus() === DonationStatus::Collected;

        /**
         * @psalm-suppress MixedMethodCall
         * @var array<string, mixed>|Card|null $card
         */
        $card = $charge->payment_method_details?->toArray()['card'] ?? null;
        if (is_array($card)) {
            /** @var Card $card */
            $card = (object)$card; // @phpstan-ignore varTag.nativeType
        }

        $cardBrand = CardBrand::fromNameOrNull($card?->brand);
        $cardCountry = Country::fromAlpha2OrNull($card?->country);

        $balanceTransaction = $charge->balance_transaction;

        // as we didn't ask Stripe for a full B.T. object they will only give us the ID or null -- may be null
        // for the original async charge success, and then populated later when we handle a charge updated event.
        Assertion::nullOrString($balanceTransaction);

        /** @var numeric-string|null $originalFeeFractional In pence or similar, if known */
        $originalFeeFractional = null;
        if (\is_string($balanceTransaction)) {
            $originalFeeFractional = (string) $this->getOriginalFeeFractional(
                $balanceTransaction,
                $donation->currency()->isoCode(),
            );
            $this->logger->info(sprintf(
                'Donation %s: Retrieved original PSP fee %s from balance transaction %s',
                $uuid,
                $originalFeeFractional,
                $balanceTransaction,
            ));
        } else {
            // Before MAT-468 we (incorrectly) tried to pass `collectFromStripeCharge()` the earlier Original
            // PSP Fee which is in pounds. Rather than convert twice and add more scope for bugs, we now leave it
            // null if unknown and skip setting nulls.
            $this->logger->info("Donation $uuid: Keeping starting/placeholder original PSP fee as no balance transaction ID yet");
        }

        $donation->collectFromStripeCharge(
            chargeId: $charge->id,
            totalPaidFractional: $charge->amount,
            transferId: $charge->transfer ?? null,
            cardBrand: $cardBrand,
            cardCountry: $cardCountry,
            originalFeeFractional: $originalFeeFractional,
            chargeCreationTimestamp: $charge->created,
        );

        $this->logErrorIfExpectedMatchFundsMissing($donation);

        $this->notifyDonationSuccesIfRequired($donation, $donationWasPreviouslyCollected);
    }

    private function getOriginalFeeFractional(string $balanceTransactionId, string $expectedCurrencyCode): int
    {
        $txn = $this->stripe->retrieveBalanceTransaction($balanceTransactionId);

        /**
         * @var list<StripeObject&object{amount: int, application?: string, currency: string, description: string, type: string}> $feeDetails
         * @link https://docs.stripe.com/api/balance_transactions/object#balance_transaction_object-fee_details
         * @phpstan-ignore varTag.type
         */
        $feeDetails = $txn->fee_details;
        // Even with zero tax, the Stripe API now (at least sometimes) includes a 'tax' line; and the order of the
        // line items is not guaranteed. May be that it gets added on charge.updated after some time.
        $primaryFeeDetails = array_values(array_filter($feeDetails, static fn($fee) => $fee->type === 'stripe_fee'));

        if (count($primaryFeeDetails) === 0) {
            $this->logger->error(sprintf(
                'Stripe getOriginalFeeFractional: No stripe_fee. All lines: %s',
                json_encode($txn->fee_details, \JSON_THROW_ON_ERROR),
            ));
            return 0;
        }

        if ($primaryFeeDetails[0]->currency !== strtolower($expectedCurrencyCode)) {
            // `fee` should presumably still be in parent account's currency, so don't bail out.
            $this->logger->error(sprintf(
                'StripeChargeUpdate::getFee: Unexpected fee currency %s',
                $primaryFeeDetails[0]->currency,
            ));
        }

        // Because the tax line is either omitted or zero, these should always match.
        \assert($primaryFeeDetails[0]->amount === $txn->fee);

        return $txn->fee;
    }

    public function attemptFundingAllocation(Donation $donation): void
    {
        try {
            $this->allocator->allocateMatchFunds($donation);
        } catch (\Throwable $throwable) {
            $this->logger->info(sprintf('Releasing allocated funds after match error for UUID %s', $donation->getUuid()));
            $this->matchingAdapter->releaseNewlyAllocatedFunds($donation->getId());
            throw $throwable;
        }
    }

    /**
     * Checks that a campaign has a Stripe Account ID and if not attempts to find one in SF.
     *
     * @throws StripeAccountIdNotSetForAccount
     * @todo consider if any of this method is required - or if we do or can ensure that Stripe Account ID is always
     * set in matchbot before the donation is attempted.
     */
    private function loadCampaignsStripeId(Campaign $campaign): void
    {
        $stripeAccountId = $campaign->getCharity()->getStripeAccountId();
        if ($stripeAccountId === null || $stripeAccountId === '') {
            // Try re-pulling in case charity has very recently onboarded with for Stripe.
            $this->campaignRepository->updateFromSf($campaign);

            // If still empty, error out
            $stripeAccountId = $campaign->getCharity()->getStripeAccountId();
            if ($stripeAccountId === null || $stripeAccountId === '') {
                $this->logger->error(sprintf(
                    'Stripe Payment Intent create error: Stripe Account ID not set for Account %s',
                    $campaign->getCharity()->getSalesforceId(),
                ));
                throw new StripeAccountIdNotSetForAccount();
            }
        }
    }

    private function shouldInviteRegistration(Donation $donation): bool
    {
        $donorId = $donation->getDonorId();
        if (!$donorId) {
            // must be an old donation
            return false;
        }

        // In most cases if there is already a donor account then identity wouldn't have sent us a token so
        // we wouldn't be able to invite registration here anway. But we need this check in case there is a recent
        // token from just before the donor registered their account very recently.

        // Identity sends key info for MB DonorAccount iff a password was set via \Messages\Person, so
        // we can use record existence to decide whether to send a register link.
        return $this->donorAccountRepository->findByPersonId($donorId) === null;
    }

    /**
     * @param null|\Closure():Donation $fakeDonationProviderForTestUseOnly = null;
     */
    public function setFakeDonationProviderForTestUseOnly(?\Closure $fakeDonationProviderForTestUseOnly): void
    {
        Assertion::true(Environment::current() === Environment::Test);
        $this->fakeDonationProviderForTestUseOnly = $fakeDonationProviderForTestUseOnly;
    }

    /**
     * @param string $pspCustomerId
     * @param DonationCreate $donationData
     * @param PersonId $donorId
     * @return Donation
     * @throws CampaignNotOpen
     * @throws CharityAccountLacksNeededCapaiblities
     * @throws CouldNotMakeStripePaymentIntent
     * @throws DBALServerException
     * @throws DonationCreateModelLoadFailure
     * @throws NotFoundException
     * @throws ORMException
     * @throws StripeAccountIdNotSetForAccount
     * @throws WrongCampaignType
     */
    public function doCreateDonation(string $pspCustomerId, DonationCreate $donationData, PersonId $donorId): Donation
    {
        $this->creationRateLimiterFactory->create(key: $pspCustomerId)->consume()->ensureAccepted();

        try {
            $donation = $this->buildFromAPIRequest($donationData, $donorId);
        } catch (\UnexpectedValueException $e) {
            $message = 'Donation Create data initial model load';
            $this->logger->warning($message . ': ' . $e->getMessage());

            throw new DonationCreateModelLoadFailure(previous: $e);
        }

        if ($pspCustomerId !== $donation->getPspCustomerId()?->stripeCustomerId && $donation->getPsp() === 'stripe') {
            throw new \UnexpectedValueException(sprintf(
                'Route customer ID %s did not match %s in donation body',
                $pspCustomerId,
                $donation->getPspCustomerId()->stripeCustomerId ?? 'null'
            ));
        }

        if (!$donation->getCampaign()->isOpen($this->clock->now())) {
            throw new CampaignNotOpen("Campaign {$donation->getCampaign()->getSalesforceId()} is not open");
        }

        $this->enrollNewDonation($donation, attemptMatching: true);

        return $donation;
    }

    /**
     * For use only with saved methods, because they'll only be attached to Customers reliably in that case and
     * we use https://docs.stripe.com/api/payment_methods/customer
     *
     * @throws CouldNotRetrievePaymentMethod if e.g. the method ID doesn't meet the condition above.
     */
    private function updateDonationFeesFromPaymentMethodId(Donation $donation, StripePaymentMethodId $paymentMethodId): void
    {
        $customerId = $donation->getPspCustomerId();
        Assertion::notNull($customerId);

        try {
            $paymentMethod = $this->stripe->retrievePaymentMethod($customerId, $paymentMethodId);
        } catch (ApiErrorException $exception) {
            throw new CouldNotRetrievePaymentMethod(previous: $exception);
        }
        $card = $paymentMethod->card;
        Assertion::notNull($card);

        $cardBrand = CardBrand::fromNameOrNull($card->brand) ?? throw new \Exception('Missing card brand');
        $cardCountry = Country::fromAlpha2OrNull($card->country) ?? throw new \Exception('Missing card country');

        $donation->setPaymentCard(new PaymentCard($cardBrand, $cardCountry));

        $this->doUpdateDonationFees(
            donation: $donation,
        );
    }

    /** @param StripeObject&object{
     *     card: null|object{country: string, brand: string, fingerprint: string},
     *     pay_by_bank: null|StripeObject
     * } $paymentMethodPreview
     * @param Donation $donation
     *
     * @throws RateLimitExceededException if there are attempts to confirm with two many different cards from the same account
     * in a short time period.
     * @return void
     */
    private function limitNewPaymentCardUsageRate(StripeObject $paymentMethodPreview, Donation $donation): void
    {
        $card = $paymentMethodPreview->card;

        if ($card) {
            if ($card->fingerprint && $this->redis->exists('card-fingerprint-' . $card->fingerprint) === 0) {
                $stripeCustomerId = $donation->getPspCustomerId()?->stripeCustomerId;
                \assert(\is_string($stripeCustomerId));

                try {
                    $this->confirmRateLimitFactory->create($stripeCustomerId)->consume(1)->ensureAccepted();
                } catch (RateLimitExceededException $e) {
                    $this->logger->warning($e->__toString());
                    throw $e;
                }

                /** @psalm-suppress InvalidNamedArgument - confused about why I'm getting error 'Parameter $options does not exist on function Redis::set (see https://psalm.dev/238)'
                 * - it seems to exist according to the phpstorm stub.
                 */
                $this->redis->set(
                    key: 'card-fingerprint-' . $card->fingerprint,
                    value: 'value-not-used',
                    options: ['EX' => 60 * 60 * 2] // keep card fingerprint for two hours - attempting to use it again after that will count towards limit.
                );
            }
        }
    }

    /**
     * Replaces $transactionId on the Donation too – which e.g. Confirm should flush shortly.
     * It's not allowed to un-set future usage on a payment intent by Stripe's API, but the donor
     * is allowed to change their mind about saving a 2nd card.
     *
     * @throws RegularGivingDonationTooOldToCollect
     */
    private function replacePaymentIntent(Donation $donation, string $paymentIntentId): string
    {
        $this->logger->info(sprintf(
            'Donation UUID %s: Replacing payment intent %s in order to respect newly null setup choice',
            $donation->getUuid(),
            $paymentIntentId,
        ));

        $this->createAndAssociatePaymentIntent($donation);

        $paymentIntentId = $donation->getTransactionId();
        \assert($paymentIntentId !== null, 'Payment intent ID must be set for donation');

        $this->logger->info(sprintf(
            'Donation UUID %s: New payment intent ID %s associated',
            $donation->getUuid(),
            $paymentIntentId,
        ));

        return $paymentIntentId;
    }

    /**
     * @param StripeObject&object{
     * card: null|object{country: string, brand: string, fingerprint: string},
     * pay_by_bank: null|StripeObject
     * } $paymentMethodPreview $paymentMethodPreview
     * /
     */
    public function updatePaymentMethodFromStripe(Donation $donation, string $paymentMethodId, StripeObject $paymentMethodPreview, string $paymentIntentId, PaymentIntent $paymentIntent): PaymentIntent
    {
        // Based on new confirmation token
        $newPaymentMethodType = $paymentMethodPreview->card !== null ? 'card' : 'pay_by_bank';

        $paymentMethod = null;
        try {
            $paymentMethod = $this->stripe->retrievePendingPaymentMethod(
                StripePaymentMethodId::of($paymentMethodId),
            );
        } catch (ApiErrorException $exception) {
            $this->logger->error(sprintf(
                'Donation UUID %s: Could not retrieve payment method %s: %s',
                $donation->getUuid(),
                $paymentMethodId,
                $exception->getMessage()
            ));
        }

        $currentPaymentMethodType = $paymentMethod?->type;

        if ($currentPaymentMethodType !== null && $currentPaymentMethodType !== $newPaymentMethodType) {
            $this->logger->info(sprintf(
                'Donation UUID %s: Unsetting payment_method from PaymentIntent %s due to type change from %s to %s',
                $donation->getUuid(),
                $paymentIntentId,
                $currentPaymentMethodType,
                $newPaymentMethodType
            ));

            // Unset the payment_method to allow confirming with a different type. We used the new preview for
            // `application_fee_amount` update above so don't need to repeat that.
            $this->stripe->updatePaymentIntent($paymentIntentId, ['payment_method' => null]);

            $paymentIntent = $this->stripe->retrievePaymentIntent($paymentIntentId);
        }
        return $paymentIntent;
    }

    /**
     * @throws PaymentIntentNotSucceeded
     */
    public function throwIfUnsuccessful(PaymentIntent $intent): void
    {
        if ($intent->status !== PaymentIntent::STATUS_SUCCEEDED) {
            throw new PaymentIntentNotSucceeded(
                $intent,
                "Payment Intent not succeded, status is {$intent->status}",
            );
        }
    }

    private function notifyDonationSuccesIfRequired(Donation $donation, bool $donationWasPreviouslyCollected): void
    {
        $showAccountExistsForEmail = $this->donorAccountRepository->accountExistsMatchingEmailWithDonation($donation);

        if (!$donation->isRegularGiving() && !$donationWasPreviouslyCollected) {
            // Regular giving donors get an email confirming the setup of the mandate, but not an email for
            // each individual donation.
            $this->donationNotifier->notifyDonorOfDonationSuccess(
                donation: $donation,
                sendRegisterUri: $this->shouldInviteRegistration($donation) && !$showAccountExistsForEmail,
                showAccountExistsForEmail: $showAccountExistsForEmail,
            );
        }
    }

    public function logErrorIfExpectedMatchFundsMissing(Donation $donation): void
    {
        if (!$donation->hasExpectedMatchingReserved($this->reservationsMode)) {
            $this->logger->error("Donation {$donation->getUuid()} collected without full match funds expected by donor. Expected {$donation->expectedMatchAmount->format()}, actual {$donation->matchedAmount()->format()}");
        }
    }
}
