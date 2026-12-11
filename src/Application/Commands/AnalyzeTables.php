<?php

declare(strict_types=1);

namespace MatchBot\Application\Commands;

use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'matchbot:analyze-tables',
    description: 'Runs ANALYZE TABLE to recalculate InnoDB statistics for tables with automatic recalculation disabled',
)]
class AnalyzeTables extends LockingCommand
{
    /**
     * The tables with STATS_AUTO_RECALC=0 from migrations Version20261204161810 and Version20261211140557.
     */
    public const array TABLES = [
        'Campaign',
        'CampaignStatistics',
        'Charity',
        'Donation',
        'FundingWithdrawal',
        'MetaCampaign',
    ];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
        parent::__construct();
    }

    #[\Override]
    protected function doExecute(InputInterface $input, OutputInterface $output): int
    {
        $connection = $this->entityManager->getConnection();

        foreach (self::TABLES as $table) {
            $output->writeln("Analyzing table {$table}...");

            /** @var list<array{Table?: string, Op?: string, Msg_type?: string, Msg_text?: string}> $results */
            $results = $connection->executeQuery("ANALYZE TABLE `{$table}`")->fetchAllAssociative();

            foreach ($results as $result) {
                $output->writeln(sprintf(
                    '%s: [%s] %s',
                    $result['Table'] ?? $table,
                    $result['Msg_type'] ?? 'status',
                    $result['Msg_text'] ?? 'OK',
                ));
            }
        }

        $output->writeln(sprintf('Analyzed %d tables.', count(self::TABLES)));

        return 0;
    }
}
