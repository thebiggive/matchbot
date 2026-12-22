<?php

namespace MatchBot\Client;

use MatchBot\Domain\EmailAddress;
use MatchBot\Domain\Money;
use MatchBot\Domain\PaymentMethodType;
use MatchBot\Domain\RefundScope;
use MatchBot\Domain\StripeConfirmationTokenId;
use MatchBot\Domain\StripeCustomerId;
use MatchBot\Domain\StripePaymentMethodId;
use Stripe\BalanceTransaction;
use Stripe\Charge;
use Stripe\Collection;
use Stripe\ConfirmationToken;
use Stripe\Customer;
use Stripe\CustomerSession;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\InvalidRequestException;
use Stripe\PaymentIntent;
use Stripe\PaymentMethod;
use Stripe\Refund;
use Stripe\SetupIntent;

/**
 * Abstraction for talking to stripe, either with a real HTTP connection or an imaginary version of stripe for use in
 * load tests or any other tests. This interface should generally be used in all other code in preference to
 * directly relying on \Stripe\StripeClient.
 *
 * As well as allowing load tests this should also make writing unit tests a lot easier, as the functions in this
 * interface should suit what we can easily mock using e.g. Prophecy much better than the API of Stripe's library.
 */
interface Stripe
{
    /**
     * @throws ApiErrorException
     */
    public function cancelPaymentIntent(string $paymentIntentId): void;

    /**
     * @throws ApiErrorException
     * @param array{amount?: int, currency?: string, metadata?: array<string, mixed>, application_fee_amount?: int, payment_method?: null} $updateData
     */
    public function updatePaymentIntent(string $paymentIntentId, array $updateData): void;

    /**
     * @param array{confirmation_token?: string, off_session?: bool, payment_method?: string, return_url?: string} $params
     * @throws ApiErrorException
     */
    public function confirmPaymentIntent(string $paymentIntentId, array $params): PaymentIntent;

    /**
     * @throws ApiErrorException
     */
    public function retrievePaymentIntent(string $paymentIntentId): PaymentIntent;

    /**
     * @param array{
     *     amount: int,
     *     currency: string
     * } $createPayload
     * @throws ApiErrorException
     * @throws InvalidRequestException - e.g. if the CVC wasn't collected, presumably due to bots accessing the system.
     */
    public function createPaymentIntent(array $createPayload): PaymentIntent;

    public function createRefund(
        string $paymentIntentId,
        PaymentMethodType $paymentMethodType,
        EmailAddress|null $donorEmailAddress,
        Money $amount,
        RefundScope $scope,
        string $refundRequestId,
    ): Refund;

    public function createCustomerSession(StripeCustomerId $stripeCustomerId): CustomerSession;

    /**
     * Creates a customer session that will save the given payment method for off-session use.
     */
    public function createRegularGivingCustomerSession(StripeCustomerId $stripeCustomerId): CustomerSession;

    public function retrieveConfirmationToken(StripeConfirmationTokenId $confirmationTokenId): ConfirmationToken;

    public function retrieveCharge(string $chargeId): Charge;

    /**
     * @return iterable<Refund>
     */
    public function retrieveRefundsForCharge(string $chargeId): iterable;

    public function retrieveBalanceTransaction(string $id): BalanceTransaction;

    public function createSetupIntent(StripeCustomerId $stripeCustomerId): SetupIntent;

    /**
     * Gets a specific Customer's Payment Method which must be attached. Generally for saved methods.
     * @link https://docs.stripe.com/api/payment_methods/customer
     * @throws InvalidRequestException
     */
    public function retrievePaymentMethod(StripeCustomerId $customerId, StripePaymentMethodId $methodId): PaymentMethod;

    /**
     * Gets a Payment Method that is not necessarily attached to a Customer yet.
     * @link https://docs.stripe.com/api/payment_methods/retrieve
     * @throws ApiErrorException
     */
    public function retrievePendingPaymentMethod(StripePaymentMethodId $methodId): PaymentMethod;

    /**
     * @throws ApiErrorException
     */
    public function detatchPaymentMethod(StripePaymentMethodId $paymentMethodId): void;

    /**
     * Deletes a given customer from Stripe. (removing their credit card details and prevent operations, although
     * not erasing all data)
     *
     * See https://docs.stripe.com/api/customers/delete
     */
    public function deleteCustomer(StripeCustomerId $getStripeCustomerId): void;

    /**
     * @param array{expand?: array<array-key, string>} $params
     */
    public function retrieveCustomer(StripeCustomerId $stripeCustomerId, array $params): Customer;

    public function refundCustomerBalance(StripeCustomerId $stripeCustomerId, Money $money): void;
}
