<?php

namespace MatchBot\Client;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\RequestOptions;
use MatchBot\Application\Assertion;
use MatchBot\Application\Environment;
use MatchBot\Domain\Donation as DonationModel;
use MatchBot\Domain\Money;
use MatchBot\Domain\RefundScope;
use MatchBot\Domain\RyftAccountId;
use MatchBot\Domain\RyftPaymentSessionId;
use Psr\Log\LoggerInterface;

/**
 * Using custom client just to call the functions of the Ryft HTTP API that are useful to us
 * rather than the Ryft PHP SDK as that doesn't seem to add any real value - it isn't usable
 * without referring in detail to documentation provided separately.
 */
class RyftClient
{
    private string $apiPrefix;

    public function __construct(
        private string $publicKey, // @phpstan-ignore property.onlyWritten
        private string $secretKey,
        private Client $client,
        Environment $environment,
        private LoggerInterface $log,
    ) {
        $this->apiPrefix = match ($environment) {
            Environment::Production => 'https://api.ryftpay.com/v1/',
            Environment::Staging, Environment::Local, Environment::Regression => 'https://sandbox-api.ryftpay.com/v1/',
            Environment::Test => 'https://placeholder-for-ryft-api-in-test.biggive.org/v1/'
        };
    }

    /**
     * @param RyftAccountId $ryftAccountId Ryft sub-account ID of the charity that will receive the payment
     *
     *
     * @return array{id: RyftPaymentSessionId, clientSecret: string} . Note that the Client Secret must not
     * be logged or saved - it is only for sending to the client.
     *
     * See https://api-reference.ryftpay.com/#tag/Payments/operation/paymentSessionCreate
     */
    public function createPaymentSession(RyftAccountId $ryftAccountId, Money $amount, DonationModel $donation): array
    {
        $request = new Request(
            method: 'POST',
            uri: $this->apiPrefix . 'payment-sessions',
            headers: $this->headers($ryftAccountId),
            body: json_encode(
                [
                    'amount' => $amount->amountInPence(),
                    'currency' => $amount->currency->isoCode(),
                    'captureFlow' => 'Manual', // allows setting platform fee when we capture from matchbot code later.
                    'metadata' => [
                        'donationId' => $donation->getUuid(),
                        'tipAmount' => $donation->getTipAmount(),
                    ]
                ],
                \JSON_THROW_ON_ERROR
            )
        );

        $response = $this->client->send($request);

        $responseContents = $response->getBody()->getContents();

        $response = json_decode($responseContents, associative: true, flags: \JSON_THROW_ON_ERROR);
        Assertion::isArray($response);
        $clientSecret = $response['clientSecret'];
        $id = $response['id'];

        \assert(\is_string($clientSecret));
        \assert(\is_string($id));

        return [
            'id' => RyftPaymentSessionId::of($id),
            'clientSecret' => $clientSecret
        ];
    }

    /**
     * See https://api-reference.ryftpay.com/#tag/Payments/operation/paymentSessionGet
     *
     * @return array{
     *     id: string,
     *     amount: int,
     *     paymentMethod: array{
     *       card: array{
     *          scheme: string,
     *          binDetails: array{issuerCountry: string|null}
     *       }
     *     }
     * }
     */
    public function fetchPaymentSession(RyftAccountId $ryftAccountId, string $ryftPaymentSessionId): array
    {
        $request = new Request(
            method: 'GET',
            uri: $this->apiPrefix . 'payment-sessions/' . $ryftPaymentSessionId,
            headers: $this->headers($ryftAccountId),
        );

        $response = $this->client->send($request);

        $responseContents = $response->getBody()->getContents();
        $decodedResponse = json_decode($responseContents, associative: true, flags: \JSON_THROW_ON_ERROR);
        Assertion::isArray($decodedResponse);
        /** @var array{
         *     id: string,
         *     amount: int,
         *     paymentMethod: array{
         *       card: array{
         *          scheme: string,
         *          binDetails: array{issuerCountry: string}
         *       }
         *     },
         * } $responseData */
        $responseData = $decodedResponse;

        return $responseData;
    }

    /**
     * Updates a payment session before payment has been approved.
     *
     * See https://developer.ryftpay.com/documentation/api/reference/openapi/payments/paymentsessionupdate
     */
    public function updatePaymentSession(
        RyftAccountId $ryftAccountId,
        string $ryftPaymentSessionId,
        Money $amount,
    ): void {
        $request = new Request(
            method: 'PATCH',
            uri: $this->apiPrefix . 'payment-sessions/' . $ryftPaymentSessionId,
            headers: $this->headers($ryftAccountId),
            body: json_encode(
                ['amount' => $amount->amountInPence()],
                flags: \JSON_THROW_ON_ERROR,
            ),
        );

        $response = $this->client->send($request);
        $decodedResponse = json_decode(
            $response->getBody()->getContents(),
            associative: true,
            flags: \JSON_THROW_ON_ERROR,
        );
        Assertion::isArray($decodedResponse);
    }

    /**
     * see https://api-reference.ryftpay.com/#tag/Payments/operation/paymentSessionCaptureById
     *
     * @param array{id: string, ...} $paymentSession
     * @return array{
     *     id: string,
     *     amount: int,
     *     platformFee: int,
     *     currency: string,
     *     status: string,
     *     paymentMethod: array{tokenizedDetails: null|array{id: string}},
     *     paymentMethodId: null|string
     * }
     */
    public function capturePayment(RyftAccountId $ryftAccountId, array $paymentSession, Money $platformFee): array
    {
        $request = new Request(
            method: 'POST',
            uri: $this->apiPrefix . 'payment-sessions/' . $paymentSession['id'] . '/captures',
            headers: $this->headers($ryftAccountId),
            body: json_encode(
                [
                    // amount not set here, to capture full amount
                    'platformFee' => $platformFee->amountInPence(),
                ],
                flags: \JSON_THROW_ON_ERROR,
            ),
        );

        try {
            $response = $this->client->send($request);
        } catch (ClientException $clientException) {
            $message = $clientException->getResponse()->getBody()->getContents();
            throw new \Exception('Could not capture Ryft payment' . $message);
        } catch (GuzzleException $clientException) {
            $message = 'Failed to capture Ryft payment: ' . $clientException->getMessage();
            throw new \Exception('Could not capture Ryft payment' . $message);
        }

        $responseContents = $response->getBody()->getContents();
        $decodedResponse = json_decode($responseContents, associative: true, flags: \JSON_THROW_ON_ERROR);
        Assertion::isArray($decodedResponse);

        /** @var array{
         *     id: string,
         *     amount: int,
         *     platformFee: int,
         *     currency: string,
         *     status: string,
         *     paymentMethod: array{
         *       tokenizedDetails: null|array{id: string},
         *     },
         * } $responseData */
        $responseData = $decodedResponse;

        $responseData['paymentMethodId'] = $responseData['paymentMethod']['tokenizedDetails']['id'] ?? null;

        $this->log->info(sprintf(
            'Captured Ryft payment of %.2f for payment session %s, used payment method id %s',
            $responseData['amount'],
            $responseData['id'],
            $responseData['paymentMethodId'] ?? '[none]',
        ));

        $status = $responseData['status'];
        if ($status !== 'Succeeded') {
            throw new \Exception('Could not capture Ryft payment');
        }

        return $responseData;
    }

    /**
     * @link https://api-reference.ryftpay.com/#tag/Payments/operation/paymentSessionCreateRefund
     * @throws BadRequestException on unsupported scope (tip refund).
     */
    public function refundPayment(
        RyftAccountId $ryftAccountId,
        string $paymentSessionId,
        Money $amount,
        RefundScope $scope,
    ): void {
        if ($scope === RefundScope::tip) {
            throw new BadRequestException('Tip refunds are not supported for Ryft yet');
        }

        $reason = "Big Give {$scope->value} refund";
        $request = new Request(
            method: 'POST',
            uri: $this->apiPrefix . 'payment-sessions/' . $paymentSessionId . '/refunds',
            headers: $this->headers($ryftAccountId),
            body: json_encode(
                [
                    'amount' => $amount->amountInPence(),
                    'reason' => $reason,
                    'refundPlatformFee' => true,
                ],
                flags: \JSON_THROW_ON_ERROR,
            ),
        );

        try {
            $response = $this->client->send($request);
        } catch (\GuzzleHttp\Exception\BadResponseException $ex) {
            $response = $ex->getResponse();
            $rawBody = (string) $response->getBody();

            $this->log->info('Ryft refund failed with full response body: ' . $rawBody, [
                'paymentSessionId' => $paymentSessionId,
                'statusCode' => $response->getStatusCode(),
            ]);

            throw new \Exception('Could not refund Ryft payment (a): ' . $rawBody, previous: $ex);
        } catch (GuzzleException $e) {
            $this->log->info('Ryft refund failed without response: ' . $e->getMessage(), [
                'paymentSessionId' => $paymentSessionId,
            ]);

            throw new \Exception('Could not refund Ryft payment (b): ' . $e->getMessage(), previous: $e);
        }

        $responseContents = $response->getBody()->getContents();
        /** @var array<string, mixed> $decodedResponse */
        $decodedResponse = json_decode($responseContents, associative: true, flags: \JSON_THROW_ON_ERROR);
        /** @var array{id: string, refundedAmount: int, status: 'Pending'|'Failed'|'Succeeded'} $responseData */
        $responseData = $decodedResponse;

        $this->log->info('Full Ryft refund response JSON: ' . $responseContents);

        // Cannot synchronously cross check amounts, which are only set when refund is fully processed.
        // No hook support for now so assume success for async processed ones – anything which is not status 'Failed'.
        if ($responseData['status'] === 'Failed') {
            throw new \Exception(sprintf('Ryft refund failed for payment session %s', $responseData['id']));
        }

        Assertion::inArray($responseData['status'], ['Succeeded', 'Pending']);

        $this->log->info(sprintf(
            'Refunded Ryft payment for payment session %s, status %s',
            $responseData['id'],
            $responseData['status'], // Pending for async.
        ));
    }

    /**
     * @return array<string,string>
     */
    private function headers(RyftAccountId|null $ryftAccountId): array
    {
        return [
            'Authorization' => $this->secretKey,
            ...($ryftAccountId ? ['Account' => $ryftAccountId->ryftAccountId] : []),
        ];
    }

    /**
     * Returns a list of all Ryft payment sessions created between the given DateTimes
     *
     * See https://developer.ryftpay.com/documentation/api/reference/openapi/payments/paymentsessiongetbetweentimestamps
     *
     * @return list<RyftPaymentSession>
     *
     */
    public function getTransactionsBetweenTimestamps(\DateTimeImmutable $from, \DateTimeImmutable $to)
    {
        $request = new Request(
            method: 'GET',
            uri: $this->apiPrefix . 'payment-sessions/',
            headers: $this->headers(null),
        );

        try {
            $response = $this->client->send($request, [RequestOptions::QUERY => [
                'startTimestamp' => $from->getTimestamp(),
                'endTimestamp' => $to->getTimestamp(),
                'ascending' => 'true',
                'limit' => 50, // max allowed
                'startsAfter' => null // todo - use this to requested paginated results.
            ]]);
        } catch (\GuzzleHttp\Exception\BadResponseException $ex) {
            $this->log->error("Error getting transactions from Ryft for period starting {$from->format('c')}: " .
            $ex->getResponse()->getBody()->getContents());

            throw $ex;
        }

        $responseContents = $response->getBody()->getContents();

//        echo "\n\n\n";
//        \var_dump($response->getHeaders());
//        echo $responseContents;
//        echo "\n\n\n";
        
        /** @var array<string, mixed> $decodedResponse */
        $decodedResponse = json_decode($responseContents, associative: true, flags: \JSON_THROW_ON_ERROR);

        /**
         * list of properties on item selected by us from Ryft docs - more are available but will be
         * ignored for now.
         *
         * @var array{
         *     items: list<array{
         *     id: string,
         *     currency: string,
         *     amount: integer,
         *     metadata: array<string, mixed>,
         *     createdTimestamp: integer,
         * }>, paginationToken: string} $responseData
         */
        $responseData = $decodedResponse;

        return array_map(
            fn(array $item) => new RyftPaymentSession(
                id: $item['id'],
                currency: $item['currency'],
                amount: $item['amount'],
                metadata: $item['metadata'],
                createdTimestamp: $item['createdTimestamp'],
                rawData: $item,
            ),
            $responseData['items']
        );
    }
}
