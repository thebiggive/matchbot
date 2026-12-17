<?php

declare(strict_types=1);

namespace MatchBot\Application\Commands;

use MatchBot\Application\Settings;
use MatchBot\Client\RyftClient;
use MatchBot\Client\RyftPaymentSession;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;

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
        private MailerInterface $mailer,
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

        // temporarily including donations up to now instead of just from Yesterday for testing.
        $yesterdayEnd = $now; // ;->setTime(0, 0, 0);

        // on my local this is coming back empty even if I change $yesterdayEnd to $now and run the command after making
        // a ryft donation. Not sure if that's a code issue or something specific to the local env.
        $ryftTransactions = $this->ryftClient->getTransactionsBetweenTimestamps($yesterdayStart, $yesterdayEnd);

        $dummyTransaction = new RyftPaymentSession(
            id: 'ryft-dummy-001',
            currency: 'EUR',
            amount: 250,
            metadata: ['dummy' => 'This is a dummy transaction hard-coded in PHP so we can check the rest of the command works', 'matched' => true],
            createdTimestamp: 0,
            rawData: []
        );

        \array_unshift($ryftTransactions, $dummyTransaction);

        $csvFileName = tempnam(sys_get_temp_dir(), 'ryft-csv-');

        if (! \is_string($csvFileName)) {
            throw new \Exception('Unable to create temp file for ryft donation CSV');
        }

        $output->writeln($csvFileName);

        $stream = fopen($csvFileName, 'w');

        if (! \is_resource($stream)) {
            throw new \Exception('Unable to open temp file for ryft donation CSV: ');
        }

        fputcsv($stream, ['created', 'ryft id', 'currency', 'amount', 'metadata']);

        foreach ($ryftTransactions as $transaction) {
            fputcsv(
                $stream,
                [
                    $this->formatTimestamp($transaction->createdTimestamp),
                    $transaction->id,
                    $transaction->currency,
                    $transaction->amount / 100,
                    \json_encode($transaction->metadata),
                ]
            );
        }

        fclose($stream);

        $count = count($ryftTransactions);

        $email = new Email()
            ->to('tech@biggive.org')
            ->subject("Ryft Transaction Export to {$yesterdayEnd->format('cd/m/y H:i')}, {$count} transactions")
            ->text('Please find the Ryft transaction CSV attached')
            ->attachFromPath(path: $csvFileName, name: "ryft-transactions-to{$yesterdayEnd->format('c')}.csv");

        $this->mailer->send($email);

        $this->log->info("Emailed {$count} transactions to CSV file {$csvFileName}");

        return 0;
    }


    private function formatTimestamp(int $timestamp): string
    {
        return \DateTimeImmutable::createFromTimestamp($timestamp)
            ->setTimezone(new \DateTimeZone(Settings::UK_TIMEZONE))
            ->format('c');
    }
}
