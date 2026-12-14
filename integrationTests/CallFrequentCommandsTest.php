<?php

namespace MatchBot\IntegrationTests;

use Aws\CloudWatch\CloudWatchClient;
use MatchBot\Application\Commands\CallFrequentTasks;
use MatchBot\Application\Commands\CancelDonationsWithExpiringReservations;
use MatchBot\Application\Commands\CancelStaleDonationFundTips;
use MatchBot\Application\Commands\DeleteOldTestData;
use MatchBot\Application\Commands\ExpireMatchFunds;
use MatchBot\Application\Commands\ExpirePendingMandates;
use MatchBot\Application\Commands\SendStatistics;
use MatchBot\Application\Commands\UpdateApproxCampaignStatus;
use MatchBot\Application\Commands\UpdateCampaignDonationStats;
use MatchBot\Application\Environment;
use MatchBot\Domain\DonationRepository;
use MatchBot\Tests\Application\Commands\AlwaysAvailableLockStore;
use Prophecy\Argument;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Lock\LockFactory;

class CallFrequentCommandsTest extends IntegrationTest
{
    public function testTick(): void
    {
        // arrange
        $lockFactory = new LockFactory(new AlwaysAvailableLockStore());
        $output = new BufferedOutput();

        $mockCloudWatchClient = $this->getMockCloudWatchClient();
        $this->getContainer()->set(CloudWatchClient::class, $mockCloudWatchClient);

        $application = $this->buildMinimalApp($lockFactory);

        $command = $this->getServiceByName(CallFrequentTasks::class);
        \assert($command instanceof CallFrequentTasks);
        $command->setApplication($application);
        $command->setLockFactory($lockFactory);

        // pre-run same command to make sure any donations ready to expire are expired before the main test
        // so that we always see "Released 0 donations' matching" in the output on the next run (unless expiration
        // happens to become due between the next to lines but that's very unlikely)
        $command->run(new ArrayInput([]), new NullOutput());

        // act
        $command->run(new ArrayInput([]), $output);

        // assert
        $expectedOutput = implode(\PHP_EOL, [
            'matchbot:tick starting!',
            'matchbot:send-statistics starting!',
            'Sent 2 metrics to CloudWatch',
            'matchbot:send-statistics complete!',
            'matchbot:cancel-donations-with-expiring-reservations starting!',
            'Cancelled 0 donations with expiring reservations',
            'matchbot:cancel-donations-with-expiring-reservations complete!',
            'matchbot:expire-match-funds starting!',
            'Released 0 donations\' matching',
            'matchbot:expire-match-funds complete!',
            'matchbot:expire-pending-mandates starting!',
            'matchbot:expire-pending-mandates complete!',
            'matchbot:cancel-stale-donation-fund-tips starting!',
            'matchbot:cancel-stale-donation-fund-tips complete!',
            'matchbot:update-campaign-donation-stats starting!',
            'Updated statistics for 0 of 0 campaigns with recent donations',
            'Updated statistics for 0 of 0 campaigns with no recent stats',
            'matchbot:update-campaign-donation-stats complete!',
            'matchbot:delete-old-test-funds starting!',
            'matchbot:delete-old-test-funds complete!',
            'matchbot:update-approx-campaign-status starting!',
            'matchbot:update-approx-campaign-status complete!',
            'matchbot:tick complete!',
            '',
        ]);
        $this->assertSame($expectedOutput, $output->fetch());
    }

    /**
     * For now, copy just the parts of `matchbot-cli.php` needed to test this command. Might be interesting
     * to explore putting `Application` in the general DI at some point instead.
     */
    private function buildMinimalApp(LockFactory $lockFactory): Application
    {
        $app = new Application();

        $commands = [
            $this->getService(SendStatistics::class),
            $this->getService(DeleteOldTestData::class),
            $this->getService(CancelDonationsWithExpiringReservations::class),
            $this->getService(ExpireMatchFunds::class),
            $this->getService(CancelStaleDonationFundTips::class),
            $this->getService(ExpirePendingMandates::class),
            $this->getService(UpdateCampaignDonationStats::class),
            $this->getService(UpdateApproxCampaignStatus::class),
        ];

        foreach ($commands as $command) {
            $command->setLockFactory($lockFactory);
            $app->addCommand($command);
        }

        return $app;
    }

    private function getMockCloudWatchClient(): CloudWatchClient
    {
        $cloudWatchClientProphecy = $this->prophesize(CloudWatchClient::class);
        $cloudWatchClientProphecy->putMetricData(Argument::type('array'))->shouldBeCalled();

        return $cloudWatchClientProphecy->reveal();
    }
}
