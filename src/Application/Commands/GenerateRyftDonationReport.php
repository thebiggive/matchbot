<?php

declare(strict_types=1);

namespace MatchBot\Application\Commands;

use MatchBot\Application\Settings;
use MatchBot\Client\RyftClient;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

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
        private RyftClient $ryftClient,
        private LoggerInterface $log,
    ) {
        parent::__construct();
    }

    #[\Override]
    protected function doExecute(InputInterface $input, OutputInterface $output): int
    {
        // Get start & end timestamps for yesterday.
        $now = $this->clock->now()
            ->setTimezone(new \DateTimeZone(Settings::UK_TIMEZONE));

        $yesterdayStart = $now->modify('-1 day')
            ->setTime(0, 0, 0);
        $yesterdayEnd = $now->modify('-1 day')
            ->setTime(23, 59, 59);

        $ryftTransactions = $this->ryftClient->getTransactionsBetweenTimestamps($yesterdayStart, $yesterdayEnd);

        $this->log->info('Ryft Transactiosn Fetched:' . \Safe\json_encode($ryftTransactions));

        // Map Ryft transactions to rows we need to return.

        // Build CSV.

        // Email to an env var driven address, probably using Symfony Mailer directly. (Dev can use Mailtrap or personal email)

        return 0;
    }
}
