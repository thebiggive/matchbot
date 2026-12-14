<?php

declare(strict_types=1);

namespace MatchBot\Tests\Application\Commands;

use MatchBot\Application\Commands\CallFrequentTasks;
use MatchBot\Application\Commands\CancelDonationsWithExpiringReservations;
use MatchBot\Application\Commands\CancelStaleDonationFundTips;
use MatchBot\Application\Commands\DeleteOldTestData;
use MatchBot\Application\Commands\ExpireMatchFunds;
use MatchBot\Application\Commands\ExpirePendingMandates;
use MatchBot\Application\Commands\SendStatistics;
use MatchBot\Application\Commands\UpdateApproxCampaignStatus;
use MatchBot\Application\Commands\UpdateCampaignDonationStats;
use MatchBot\Tests\TestCase;
use Prophecy\Argument;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Lock\LockFactory;

class CallFrequentTasksTest extends TestCase
{
    public function testRunsAllSubcommandsSuccessfully(): void
    {
        $sendStatistics = $this->mockSubcommand(SendStatistics::class);
        $cancelDonationsWithExpiringReservations = $this->mockSubcommand(CancelDonationsWithExpiringReservations::class);
        $expireMatchFunds = $this->mockSubcommand(ExpireMatchFunds::class);
        $expirePendingMandates = $this->mockSubcommand(ExpirePendingMandates::class);
        $cancelStaleDonationFundTips = $this->mockSubcommand(CancelStaleDonationFundTips::class);
        $updateCampaignDonationStats = $this->mockSubcommand(UpdateCampaignDonationStats::class);
        $deleteOldTestFunds = $this->mockSubcommand(DeleteOldTestData::class);
        $updateApproxCampaignStatus = $this->mockSubcommand(UpdateApproxCampaignStatus::class);

        $command = new CallFrequentTasks(
            new LockFactory(new AlwaysAvailableLockStore()),
            new NullLogger(),
            $sendStatistics->reveal(),
            $cancelDonationsWithExpiringReservations->reveal(),
            $expireMatchFunds->reveal(),
            $expirePendingMandates->reveal(),
            $cancelStaleDonationFundTips->reveal(),
            $updateCampaignDonationStats->reveal(),
            $deleteOldTestFunds->reveal(),
            $updateApproxCampaignStatus->reveal(),
        );
        $command->setLockFactory(new LockFactory(new AlwaysAvailableLockStore()));
        $command->setLogger(new NullLogger());

        $tester = new CommandTester($command);
        $tester->execute([]);

        $this->assertSame(0, $tester->getStatusCode());
    }

    /**
     * @template T of \MatchBot\Application\Commands\LockingCommand
     * @param class-string<T> $class
     * @return \Prophecy\Prophecy\ObjectProphecy<T>
     */
    private function mockSubcommand(string $class): \Prophecy\Prophecy\ObjectProphecy
    {
        $prophecy = $this->prophesize($class);
        $prophecy->setLockFactory(Argument::type(LockFactory::class))->shouldBeCalled();
        $prophecy->setLogger(Argument::any())->shouldBeCalled();
        $prophecy->run(Argument::type(InputInterface::class), Argument::type(OutputInterface::class))->willReturn(0)->shouldBeCalledOnce();
        return $prophecy;
    }
}
