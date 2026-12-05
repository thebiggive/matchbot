<?php

declare(strict_types=1);

namespace MatchBot\Application\Actions\Donations;

use Doctrine\ORM\EntityManagerInterface;
use Laminas\Diactoros\Response\JsonResponse;
use MatchBot\Application\Actions\Action;
use MatchBot\Application\Settings;
use MatchBot\Client\NotFoundException;
use MatchBot\Domain\Donation;
use MatchBot\Domain\DonationRepository;
use MatchBot\Domain\DonationStatus;
use MatchBot\Domain\Money;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Records that the donor no longer expects any match funds to be used for their donation.
 * This allows matchbot to safely confirm the donation even if match funds have expired.
 */
class RemoveMatchingExpecation extends Action
{
    private bool $enableNoReservationsMode;

    public function __construct(
        LoggerInterface $logger,
        private DonationRepository $donationRepository,
        private EntityManagerInterface $entityManager,
        Settings $settings,
    ) {
        parent::__construct($logger);
        $this->enableNoReservationsMode = $settings->enableNoReservationsMode;
    }

    /**
     * @inheritDoc
     */
    #[\Override]
    protected function action(Request $request, Response $response, array $args): Response
    {
        \assert(isset($args['donationId']));

        $result = $this->entityManager->wrapInTransaction(function () use ($args, $response): Donation|Response {
            $donation = $this->donationRepository->findAndLockOneByUUID(Uuid::fromString($args['donationId']));
            if (!$donation) {
                throw new NotFoundException();
            }

            if ($donation->getDonationStatus() !== DonationStatus::Pending) {
                return $this->validationError(
                    $response,
                    sprintf(
                        'Cannot remove matching expectation for donation %s in status %s',
                        $donation->getUuid()->toString(),
                        $donation->getDonationStatus()->value
                    ),
                    'Cannot remove matching expectation for non-pending donation'
                );
            }

            $donation->setExpectedMatchAmount(Money::zero($donation->currency()));

            $this->entityManager->flush();

            $this->logger->info(
                sprintf(
                    'Removed matching expectation for donation %s',
                    $donation->getUuid()->toString()
                )
            );

            return $donation;
        });

        if ($result instanceof Response) {
            return $result;
        }

        return new JsonResponse([
            'status' => 'success',
            'donation' => $result->toFrontEndApiModel($this->enableNoReservationsMode),
        ]);
    }
}
