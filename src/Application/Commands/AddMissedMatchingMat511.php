<?php

namespace MatchBot\Application\Commands;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use MatchBot\Application\Assertion;
use MatchBot\Application\Environment;
use MatchBot\Application\Messenger\DonationMatchingShouldBeChecked;
use MatchBot\Domain\FundRepository;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\RoutableMessageBus;

#[AsCommand(
    name: 'matchbot:add-missed-matching',
    description: 'Where possible, restore match funding erenously removed from donations due to race condition bug MAT-511'
)]
class AddMissedMatchingMat511 extends LockingCommand
{
    public function __construct(
        private Connection $connection,
        private RoutableMessageBus $bus,
        private \Redis $redis,
    ) {
        parent::__construct();
    }

    #[\Override]
    protected function doExecute(InputInterface $input, OutputInterface $output): int
    {
        $afterCC2026 = new \DateTimeImmutable('2026-12-08');

        // we should note have released funding for Collected (or paid) donations.
        // (and we we don't collect donations that have had funding released when the donor expects the donation to be matched.
        // so the following gives the UUIDs of affected donations:

        /** @var string[] $uuids */
        $uuids = $this->connection->executeQuery(<<<'SQL'
                SELECT Donation.uuid 
                FROM FundingWithdrawal 
                JOIN Donation ON FundingWithdrawal.donation_id = Donation.id 
                WHERE releasedAt IS NOT NULL
                AND Donation.createdAt >= '2026-12-01 12:00:00' 
                AND Donation.expectedMatchAmount_amountInPence > 0 
                AND Donation.donationStatus IN ('Collected', 'Paid')
                GROUP BY Donation.id
                ORDER BY Donation.paymentCard_country, Donation.id
                LIMIT 100
                SQL
        )->fetchFirstColumn();

        Assertion::allUuid($uuids);

        $jobId = Uuid::uuid4();
        $uuidChunks = array_chunk($uuids, 10);
        $totalChunks = count($uuidChunks);

        if ($totalChunks > 0) {
            $this->redis->setex('retro-match-' . $jobId->toString() . '-remainingChunks', 60 * 60 * 24 * 7, (string) $totalChunks);

            foreach ($uuidChunks as $chunkUuids) {
                $this->bus->dispatch(new Envelope(new DonationMatchingShouldBeChecked(
                    donationUuids: $chunkUuids,
                    retroMatchJobUuid: $jobId->toString(),
                    includesCampaignsClosedSince: $afterCC2026,
                )));
            }
        }

        return 0;
    }
}
