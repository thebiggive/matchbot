<?php

declare(strict_types=1);

namespace MatchBot\Application\Commands;

use MatchBot\Application\Matching\OvermatchedFundsPatcher;
use MatchBot\Domain\CampaignFundingRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'matchbot:patch-overmatched-funds-mat-509',
    description: 'Data patch to adjust over-credited CampaignFundings and redistribute candidate donation matching (MAT-509)'
)]
class PatchOvermatchedFunds extends LockingCommand
{
    public function __construct(
        private CampaignFundingRepository $campaignFundingRepository,
        private OvermatchedFundsPatcher $patcher,
        private LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $this->addOption(
            'dry-run',
            null,
            InputOption::VALUE_NONE,
            'Inspect balances and candidate donations without making changes (default if --execute is omitted)'
        );
        $this->addOption(
            'execute',
            null,
            InputOption::VALUE_NONE,
            'Execute the live patch on targeted funding IDs'
        );
        $this->addOption(
            'funding-id',
            null,
            InputOption::VALUE_REQUIRED,
            'Target only a specific CampaignFunding ID'
        );
        $this->addOption(
            'amount',
            null,
            InputOption::VALUE_REQUIRED,
            'Specify or override the discrepancy amount for targeted funding ID'
        );
    }

    #[\Override]
    protected function doExecute(InputInterface $input, OutputInterface $output): int
    {
        $discrepancies = OvermatchedFundsPatcher::DEFAULT_FUNDING_DISCREPANCIES;

        /** @psalm-suppress MixedAssignment */
        $fundingIdOption = $input->getOption('funding-id');
        /** @psalm-suppress MixedAssignment */
        $amountOption = $input->getOption('amount');

        if (is_numeric($fundingIdOption)) {
            $targetId = (int) $fundingIdOption;
            $amount = (is_string($amountOption) && is_numeric($amountOption))
                ? $amountOption
                : ($discrepancies[$targetId] ?? '0.00');
            $discrepancies = [$targetId => $amount];
        }

        $isExecute = (bool) $input->getOption('execute') && !(bool) $input->getOption('dry-run');

        if (!$isExecute) {
            return $this->runDryRun($discrepancies, $output);
        }

        return $this->runExecute($discrepancies, $output);
    }

    /**
     * @param array<int, numeric-string> $discrepancies
     */
    private function runDryRun(array $discrepancies, OutputInterface $output): int
    {
        $this->logger->info('Running MAT-509 patch in dry-run mode');
        $output->writeln('<info>=== MAT-509 Overmatched Funds Dry-Run Audit ===</info>');
        $output->writeln('Inspecting balances and candidate donations without modifying database or Redis...');
        $output->writeln('');

        $summaryTable = new Table($output);
        $summaryTable->setHeaders([
            'Funding ID',
            'Currency',
            'DB Available',
            'Redis Available',
            'Discrepancy',
            'Patched in Redis?',
            'Candidate Donation UUID',
            'Sibling Funds Avail',
            'Strategy',
            'Ready to Patch?',
        ]);

        foreach ($discrepancies as $fundingId => $discrepancy) {
            $funding = $this->campaignFundingRepository->find($fundingId);
            if ($funding === null) {
                $summaryTable->addRow([
                    $fundingId,
                    'N/A',
                    'N/A',
                    'N/A',
                    $discrepancy,
                    $this->patcher->isAlreadyApplied($fundingId) ? 'YES' : 'NO',
                    'NOT FOUND IN DB',
                    'N/A',
                    'skip',
                    'NO',
                ]);
                continue;
            }

            $inspection = $this->patcher->inspectFunding($funding, $discrepancy);

            $candidateUuid = $inspection['candidateDonation'] !== null
                ? $inspection['candidateDonation']['uuid'] . ' (matched £' . $inspection['candidateDonation']['matchedTotal'] . ')'
                : 'None found';

            $summaryTable->addRow([
                $fundingId,
                $inspection['currency'],
                '£' . $inspection['dbAmountAvailable'],
                '£' . $inspection['redisAmountAvailable'],
                '£' . $inspection['discrepancy'],
                $inspection['alreadyApplied'] ? 'YES' : 'NO',
                $candidateUuid,
                '£' . $inspection['totalSiblingAvailable'],
                $inspection['strategy'],
                $inspection['canPatch'] ? '<info>YES</info>' : '<error>NO</error>',
            ]);
        }

        $summaryTable->render();
        $output->writeln('');
        $output->writeln('Dry-run audit complete. Pass <comment>--execute</comment> to apply changes.');

        return 0;
    }

    /**
     * @param array<int, numeric-string> $discrepancies
     */
    private function runExecute(array $discrepancies, OutputInterface $output): int
    {
        $output->writeln('<info>=== MAT-509 Executing Overmatched Funds Patch ===</info>');
        $hasErrors = false;

        foreach ($discrepancies as $fundingId => $discrepancy) {
            if ($this->patcher->isAlreadyApplied($fundingId)) {
                $output->writeln(sprintf('<comment>CampaignFunding ID %d has already been patched. Skipping.</comment>', $fundingId));
                continue;
            }

            $funding = $this->campaignFundingRepository->find($fundingId);
            if ($funding === null) {
                $output->writeln(sprintf('<error>CampaignFunding ID %d not found in database. Skipping.</error>', $fundingId));
                continue;
            }

            if (bccomp($discrepancy, '0.00', 2) <= 0) {
                $output->writeln(sprintf(
                    '<error>CampaignFunding ID %d has discrepancy £%s (<= 0). Set a positive discrepancy to patch.</error>',
                    $fundingId,
                    $discrepancy
                ));
                $hasErrors = true;
                continue;
            }

            $result = $this->patcher->patchFunding($funding, $discrepancy);

            if ($result['status'] === 'success') {
                $output->writeln(sprintf('<info>✔ %s</info>', $result['message']));
            } elseif ($result['status'] === 'already_applied') {
                $output->writeln(sprintf('<comment>ℹ %s</comment>', $result['message']));
            } else {
                $output->writeln(sprintf('<error>✖ %s</error>', $result['message']));
                $hasErrors = true;
            }
        }

        $output->writeln('');
        if ($hasErrors) {
            $output->writeln('<error>Patch execution completed with one or more errors or warnings. Please check logs.</error>');
            return 1;
        }

        $output->writeln('<info>Patch execution completed successfully.</info>');
        return 0;
    }
}
