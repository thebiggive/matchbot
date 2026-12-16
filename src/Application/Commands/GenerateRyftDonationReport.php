<?php

declare(strict_types=1);

namespace MatchBot\Application\Commands;

use Doctrine\ORM\EntityManagerInterface;
use MatchBot\Application\Settings;
use MatchBot\Client\RyftClient;
use MatchBot\Domain\DonationRepository;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\RoutableMessageBus;
use Symfony\Component\Messenger\Stamp\BusNameStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;

/**
 * Will send for the past calendar day always, and (separately) for the period up to yesterday every 4 weeks.
 */
#[AsCommand(
    name: 'matchbot:generate-ryft-donation-report',
    description: 'Emails a CSV of donations for appropriate date ranges to Big Give tech team'
)]
class GenerateRyftDonationReport extends LockingCommand
{
    public function __construct(
        private ClockInterface $clock,
        private DonationRepository $donationRepository,
        private EntityManagerInterface $entityManager,
        private RoutableMessageBus $bus,
        private RyftClient $ryftClient,
    ) {
        parent::__construct();
    }

    #[\Override]
    protected function doExecute(InputInterface $input, OutputInterface $output): int
    {
        // Get start & end timestamps for yesterday.
        $timezone = new \DateTimeZone(Settings::UK_TIMEZONE);
        $yesterdayStartTimestamp = $this->clock->now()
            ->setTimezone($timezone)
            ->modify('-1 day')
            ->setTime(0, 0, 0)
            ->getTimestamp();
        $yesterdayEndTimestamp = $this->clock->now()
            ->setTimezone($timezone)
            ->modify('-1 day')
            ->setTime(23, 59, 59)
            ->getTimestamp();

        // Query Ryft for all transactions for yesterday. https://developer.ryftpay.com/documentation/api/reference/openapi/payments/paymentsessiongetbetweentimestamps
        // TODO next implement Ryft fn
        $ryftTransactions = $this->ryftClient->getTransactionsBetweenTimestamps($yesterdayStartTimestamp, $yesterdayEndTimestamp);

        // Map Ryft transactions to rows we need to return.

        // Build CSV.

        // Email to an env var driven address, probably using Symfony Mailer directly. (Dev can use Mailtrap or personal email)

        return 0;
    }
}
