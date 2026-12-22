<?php

namespace MatchBot\Client;

use MatchBot\Domain\EmailAddress;
use MatchBot\Domain\Money;
use MatchBot\Domain\PaymentMethodType;
use MatchBot\Domain\RefundScope;
use MatchBot\Domain\RegularGivingService;
use MatchBot\Domain\StripeConfirmationTokenId;
use MatchBot\Domain\StripeCustomerId;
use MatchBot\Domain\StripePaymentMethodId;
use Stripe\BalanceTransaction;
use Stripe\Charge;
use Stripe\ConfirmationToken;
use Stripe\Customer;
use Stripe\CustomerSession;
use Stripe\PaymentIntent;
use Stripe\PaymentMethod;
use Stripe\Refund;
use Stripe\SetupIntent;
use Stripe\StripeClient;

/**
 * Connects to a real Stripe service, either in test mode or production mode.
 *
 */
class LiveStripeClient implements Stripe
{
    public const array SESSION_COMPONENTS = [
        'payment_element' => [
            'enabled' => true,
            'features' => [
                'payment_method_redisplay' => 'enabled',

                // include both recently added cards where donor ticked box to have card saved, and older cards
                // where we didn't ask them.
                'payment_method_allow_redisplay_filters' => ['always', 'unspecified'],

                'payment_method_redisplay_limit' => 3, // Keep default 3; 10 is max stripe allows.
                // default value – need to ensure it stays off to avoid breaking Regular Giving by mistake,
                // since the list can include `off_session` saved cards that may be mandate-linked.
                'payment_method_remove' => 'disabled',
                'payment_method_save' => 'enabled',
                'payment_method_save_usage' => 'on_session',
            ],
        ]
    ];

    public function __construct(private StripeClient $stripeClient)
    {
    }

    #[\Override]
    public function cancelPaymentIntent(string $paymentIntentId): void
    {
        $this->stripeClient->paymentIntents->cancel($paymentIntentId);
    }

    /**
     * @psalm-suppress InvalidArgument (see comment inside function)
     */
    #[\Override]
    public function updatePaymentIntent(string $paymentIntentId, array $updateData): void
    {
        // see https://github.com/stripe/stripe-php/issues/1854 "The doctype regarding metadata is wrong"
        // @phpstan-ignore argument.type
        $this->stripeClient->paymentIntents->update($paymentIntentId, $updateData);
    }

    #[\Override]
    public function confirmPaymentIntent(string $paymentIntentId, array $params): PaymentIntent
    {
        return $this->stripeClient->paymentIntents->confirm($paymentIntentId, $params);
    }

    #[\Override]
    public function retrievePaymentIntent(string $paymentIntentId): PaymentIntent
    {
        return $this->stripeClient->paymentIntents->retrieve($paymentIntentId);
    }

    #[\Override]
    public function retrieveConfirmationToken(StripeConfirmationTokenId $confirmationTokenId): ConfirmationToken
    {
        return $this->stripeClient->confirmationTokens->retrieve($confirmationTokenId->stripeConfirmationTokenId);
    }

    #[\Override]
    public function retrieveCharge(string $chargeId): Charge
    {
        return $this->stripeClient->charges->retrieve($chargeId);
    }

    /**
     * @return \Generator<int, Refund>
     * @mago-expect analysis:mixed-assignment
     */
    #[\Override]
    public function retrieveRefundsForCharge(string $chargeId): \Generator
    {
        $refunds = $this->stripeClient->refunds->all(['charge' => $chargeId, 'limit' => 100]);
        foreach ($refunds->autoPagingIterator() as $refund) {
            /** @psalm-suppress RedundantConditionGivenDocblockType */
            \assert($refund instanceof Refund);
            yield $refund;
        }
    }

    #[\Override]
    public function createPaymentIntent(array $createPayload): PaymentIntent
    {
        return $this->stripeClient->paymentIntents->create($createPayload);
    }

    /**
     * @link https://docs.stripe.com/api/refunds/create
     */
    #[\Override]
    public function createRefund(
        string $paymentIntentId,
        PaymentMethodType $paymentMethodType,
        EmailAddress|null $donorEmailAddress,
        Money $amount,
        RefundScope $scope,
        string $refundRequestId,
    ): Refund {
        $refundData = [
            'amount' => $amount->amountInPence(),
            'metadata' => [
                'refundScope' => $scope->value, // 'tip' or 'full'.
                'matchbotRefundRequestId' => $refundRequestId,
            ],
            'payment_intent' => $paymentIntentId,
            'refund_application_fee' => true,
            'reverse_transfer' => true,
        ];

        if ($donorEmailAddress !== null && $paymentMethodType === PaymentMethodType::CustomerBalance) {
            // used for customer_balance (bank transfers / donation funds) and causes request
            // to bail with 'unknown parameter' otherwise.
            $refundData['instructions_email'] = $donorEmailAddress->email;
        }

        $refund = $this->stripeClient->refunds->create($refundData, [
            'idempotency_key' => 'matchbot-refund-' . $refundRequestId,
        ]);

        if ($refund->amount !== $amount->amountInPence()) {
            throw new \LogicException(sprintf(
                "Refunded pence amount %d was not expected %d",
                $refund->amount,
                $amount->amountInPence(),
            ));
        }

        return $refund;
    }

    #[\Override]
    public function createSetupIntent(StripeCustomerId $stripeCustomerId): SetupIntent
    {
        return $this->stripeClient->setupIntents->create([
            'customer' => $stripeCustomerId->stripeCustomerId,
                'automatic_payment_methods' => ['enabled' => true],
            ]);
    }

    #[\Override]
    public function createCustomerSession(StripeCustomerId $stripeCustomerId): CustomerSession
    {
        return $this->stripeClient->customerSessions->create([
            'customer' => $stripeCustomerId->stripeCustomerId,
            'components' => self::SESSION_COMPONENTS,
        ]);
    }

    #[\Override]
    public function createRegularGivingCustomerSession(StripeCustomerId $stripeCustomerId): CustomerSession
    {
        $components = self::SESSION_COMPONENTS;
        /**
         * For Regular Giving, `payment_method_save` is not optional.
         * {@see RegularGivingService::setupNewMandate()} which enables off-session reuse.
         */
        $components['payment_element']['features']['payment_method_save'] = 'disabled';
        unset($components['payment_element']['features']['payment_method_save_usage']);

        $components['payment_element']['features']['payment_method_redisplay'] = 'disabled'; // Ensure method's not removed during non-RG checkout
        unset($components['payment_element']['features']['payment_method_allow_redisplay_filters']);
        unset($components['payment_element']['features']['payment_method_redisplay_limit']);

        return $this->stripeClient->customerSessions->create([
            'customer' => $stripeCustomerId->stripeCustomerId,
            'components' => $components,
        ]);
    }

    #[\Override]
    public function retrieveBalanceTransaction(string $id): BalanceTransaction
    {
        return $this->stripeClient->balanceTransactions->retrieve($id);
    }

    #[\Override]
    public function retrievePaymentMethod(StripeCustomerId $customerId, StripePaymentMethodId $methodId): PaymentMethod
    {
        return $this->stripeClient->customers->retrievePaymentMethod(
            $customerId->stripeCustomerId,
            $methodId->stripePaymentMethodId
        );
    }

    #[\Override]
    public function retrievePendingPaymentMethod(StripePaymentMethodId $methodId): PaymentMethod
    {
        return $this->stripeClient->paymentMethods->retrieve($methodId->stripePaymentMethodId);
    }

    #[\Override]
    public function detatchPaymentMethod(StripePaymentMethodId $paymentMethodId): void
    {
        $this->stripeClient->paymentMethods->detach($paymentMethodId->stripePaymentMethodId);
    }

    #[\Override]
    public function deleteCustomer(StripeCustomerId $getStripeCustomerId): void
    {
        $this->stripeClient->customers->delete($getStripeCustomerId->stripeCustomerId);
    }

    #[\Override]
    public function retrieveCustomer(StripeCustomerId $stripeCustomerId, array $params): Customer
    {
        return $this->stripeClient->customers->retrieve($stripeCustomerId->stripeCustomerId, $params);
    }

    #[\Override]
    public function refundCustomerBalance(StripeCustomerId $stripeCustomerId, Money $money): void
    {
        // see https://docs.stripe.com/payments/customer-balance/refunding#create-return-dashboard--api
        $this->stripeClient->refunds->create([
            'amount' => $money->amountInPence(),
            'currency' => $money->currency->isoCode('lower'),
            'customer' => $stripeCustomerId->stripeCustomerId,
            'origin' => \Stripe\PaymentMethod::TYPE_CUSTOMER_BALANCE,
        ]);
    }
}
