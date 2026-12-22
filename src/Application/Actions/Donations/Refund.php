<?php

declare(strict_types=1);

namespace MatchBot\Application\Actions\Donations;

use Doctrine\ORM\EntityManagerInterface;
use JetBrains\PhpStorm\Pure;
use Laminas\Diactoros\Response\JsonResponse;
use MatchBot\Application\Actions\Action;
use MatchBot\Client\BadRequestException;
use MatchBot\Domain\DomainException\DomainRecordNotFoundException;
use MatchBot\Domain\Donation;
use MatchBot\Domain\DonationRepository;
use MatchBot\Domain\DonationService;
use MatchBot\Domain\RefundScope;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\UuidInterface;
use Slim\Exception\HttpBadRequestException;
use Stripe\Exception\ApiErrorException;

/**
 * Apply a donor-authorised PUT action to update an existing donation. The purpose
 * of the update can be to cancel the donation, add more details to it, or
 * confirm it if no further method info is needed (e.g. `customer_balance`
 * settlements).
 */
class Refund extends Action
{
    #[Pure]
    public function __construct(
        private DonationRepository $donationRepository,
        private DonationService $donationService,
        private EntityManagerInterface $em,
        LoggerInterface $logger,
    ) {
        parent::__construct($logger);
    }

    /**
     * @param array<string, mixed> $args
     * @return Response
     * @throws DomainRecordNotFoundException on missing donation
     * @throws HttpBadRequestException on unsuitable donation, unsupported refund scope etc.
     * @throws ApiErrorException if Stripe Payment Intent confirm() fails, other than because of a
     *                           missing payment method.
     */
    #[\Override]
    protected function action(Request $request, Response $response, array $args): Response
    {
        $donationUUID = $this->argToUuid($args, 'donationId');

        try {
            /** @var array<string, mixed> $requestBody */
            $requestBody = json_decode(
                $request->getBody()->getContents(),
                true,
                512,
                \JSON_THROW_ON_ERROR
            );
        } catch (\JsonException) {
            throw new HttpBadRequestException($request, 'Cannot parse request body as JSON');
        }

        $requestedScope = $requestBody['scope'] ?? null;
        if (!is_string($requestedScope) || !in_array($requestedScope, ['tip', 'full'], true)) {
            throw new HttpBadRequestException($request, 'Refund scope must be tip or full');
        }

        $refundScope = $requestedScope;

        $sfUsername = $requestBody['username'] ?? 'unspecified user'; // @todo BG2-3481 - make username required after SF prod deploy.
        if (!\is_string($sfUsername)) {
            throw new HttpBadRequestException($request, 'Username must be supplied');
        }

        $isPledgerDonation = $requestBody['isPledgerDonation'] ?? false;
        if (!\is_bool($isPledgerDonation)) { // @todo BG2-3481 - make isPledgerDonation required after SF prod deploy.
            throw new HttpBadRequestException($request, 'isPledgerDonation must be supplied');
        }

        /** @var array{Donation, RefundScope::full|RefundScope::tip, UuidInterface, non-falsy-string} $refundRequest */
        $refundRequest = $this->em->wrapInTransaction(function () use ($isPledgerDonation, $sfUsername, $refundScope, $request, $donationUUID) {
            $donation = $this->donationRepository->findAndLockOneByUUID($donationUUID);
            if (!$donation) {
                throw new DomainRecordNotFoundException('Donation not found');
            }

            if (!$donation->getDonationStatus()->isSuccessful()) {
                throw new HttpBadRequestException($request, 'Donation status is not successful');
            }

            if ($donation->getRefundRequestId() !== null) {
                throw new HttpBadRequestException(
                    $request,
                    'A refund request is already in progress; reconcile it with Stripe before retrying',
                );
            }

            if ($donation->getDonationStatus()->isReversed()) {
                throw new HttpBadRequestException($request, 'Donation is already refunded or similar');
            }

            $scope = RefundScope::from($refundScope);
            if ($scope === RefundScope::tip && $donation->getTipAmountFractional() === 0) {
                throw new HttpBadRequestException($request, 'Donation has no tip');
            }

            $refundRequestId = $donation->requestRefund($scope, new \DateTimeImmutable(), $sfUsername, $isPledgerDonation);

            return [$donation, $scope, $refundRequestId, sprintf("Refund (%s) processed for %s", $refundScope, $donation->__toString())];
        });

        [$donation, $scope, $refundRequestId, $summary] = $refundRequest;

        // The request claim is committed before the provider call. If its result is uncertain, it remains pending
        // until a correlated webhook or an operator has reconciled the request with Stripe.
        try {
            $this->donationService->refund($donation, $scope, $refundRequestId->toString());
        } catch (BadRequestException $matchbotException) {
            throw new HttpBadRequestException($request, $matchbotException->getMessage());
        }

        return new JsonResponse(['message' => $summary], 200);
    }
}
