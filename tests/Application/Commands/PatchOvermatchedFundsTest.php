<?php

declare(strict_types=1);

namespace MatchBot\Tests\Application\Commands;

use MatchBot\Application\Commands\PatchOvermatchedFunds;
use MatchBot\Application\Matching\OvermatchedFundsPatcher;
use MatchBot\Domain\CampaignFunding;
use MatchBot\Domain\CampaignFundingRepository;
use MatchBot\Domain\Fund;
use MatchBot\Domain\FundType;
use MatchBot\Tests\Application\Matching\ArrayMatchingStorage;
use MatchBot\Tests\TestCase;
use Prophecy\Argument;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Lock\LockFactory;

class PatchOvermatchedFundsTest extends TestCase
{
    public function testDryRunDefaultOutputsAuditTable(): void
    {
        $fund = new Fund(
            currencyCode: 'GBP',
            name: 'Pledge Fund 53520',
            slug: null,
            salesforceId: null,
            fundType: FundType::Pledge,
        );
        $campaignFunding = new CampaignFunding(
            fund: $fund,
            amount: '100.00',
            amountAvailable: '100.00',
        );
        $campaignFunding->setId(53520);

        $repoProphecy = $this->prophesize(CampaignFundingRepository::class);
        $repoProphecy->find(53520)->willReturn($campaignFunding);
        // For other IDs in the default map, return null
        $repoProphecy->find(Argument::not(53520))->willReturn(null);

        $patcherProphecy = $this->prophesize(OvermatchedFundsPatcher::class);
        $patcherProphecy->isAlreadyApplied(Argument::type('int'))->willReturn(false);
        $patcherProphecy->inspectFunding($campaignFunding, Argument::type('string'))->willReturn([
            'fundingId' => 53520,
            'currency' => 'GBP',
            'dbAmountAvailable' => '100.00',
            'redisAmountAvailable' => '100.00',
            'discrepancy' => '0.00',
            'alreadyApplied' => false,
            'candidateDonation' => null,
            'siblingFundings' => [],
            'totalSiblingAvailable' => '0.00',
            'canPatch' => true,
            'strategy' => 'direct_subtract',
        ]);
        $patcherProphecy->patchFunding(Argument::any(), Argument::any())->shouldNotBeCalled();

        $command = new PatchOvermatchedFunds(
            $repoProphecy->reveal(),
            $patcherProphecy->reveal(),
            new NullLogger(),
        );
        $command->setLockFactory(new LockFactory(new AlwaysAvailableLockStore()));
        $command->setLogger(new NullLogger());

        $tester = new CommandTester($command);
        $tester->execute(['--dry-run' => true]);

        $this->assertSame(0, $tester->getStatusCode());
        $display = $tester->getDisplay();
        $this->assertStringContainsString('MAT-509 Overmatched Funds Dry-Run Audit', $display);
        $this->assertStringContainsString('53520', $display);
        $this->assertStringContainsString('Dry-run audit complete', $display);
    }

    public function testExecuteSingleFundingWithAmount(): void
    {
        $fund = new Fund(
            currencyCode: 'GBP',
            name: 'Pledge Fund 53520',
            slug: null,
            salesforceId: null,
            fundType: FundType::Pledge,
        );
        $campaignFunding = new CampaignFunding(
            fund: $fund,
            amount: '100.00',
            amountAvailable: '100.00',
        );
        $campaignFunding->setId(53520);

        $repoProphecy = $this->prophesize(CampaignFundingRepository::class);
        $repoProphecy->find(53520)->willReturn($campaignFunding)->shouldBeCalledOnce();

        $patcherProphecy = $this->prophesize(OvermatchedFundsPatcher::class);
        $patcherProphecy->isAlreadyApplied(53520)->willReturn(false)->shouldBeCalledOnce();
        $patcherProphecy->patchFunding($campaignFunding, '25.00')->willReturn([
            'fundingId' => 53520,
            'status' => 'success',
            'strategy' => 'redistribute',
            'message' => 'Successfully patched CampaignFunding ID 53520.',
            'newAvailableBalance' => '75.00',
        ])->shouldBeCalledOnce();

        $command = new PatchOvermatchedFunds(
            $repoProphecy->reveal(),
            $patcherProphecy->reveal(),
            new NullLogger(),
        );
        $command->setLockFactory(new LockFactory(new AlwaysAvailableLockStore()));
        $command->setLogger(new NullLogger());

        $tester = new CommandTester($command);
        $tester->execute([
            '--execute' => true,
            '--funding-id' => '53520',
            '--amount' => '25.00',
        ]);

        $this->assertSame(0, $tester->getStatusCode());
        $display = $tester->getDisplay();
        $this->assertStringContainsString('MAT-509 Executing Overmatched Funds Patch', $display);
        $this->assertStringContainsString('Successfully patched CampaignFunding ID 53520', $display);
    }

    public function testExecuteSingleFundingWithDefaultAmount(): void
    {
        $fund = new Fund(
            currencyCode: 'GBP',
            name: 'Pledge Fund 57503',
            slug: null,
            salesforceId: null,
            fundType: FundType::Pledge,
        );
        $campaignFunding = new CampaignFunding(
            fund: $fund,
            amount: '50.00',
            amountAvailable: '50.00',
        );
        $campaignFunding->setId(57503);

        $repoProphecy = $this->prophesize(CampaignFundingRepository::class);
        $repoProphecy->find(57503)->willReturn($campaignFunding)->shouldBeCalledOnce();

        $defaultAmount = OvermatchedFundsPatcher::DEFAULT_FUNDING_DISCREPANCIES[57503];

        $patcherProphecy = $this->prophesize(OvermatchedFundsPatcher::class);
        $patcherProphecy->isAlreadyApplied(57503)->willReturn(false)->shouldBeCalledOnce();
        $patcherProphecy->patchFunding($campaignFunding, $defaultAmount)->willReturn([
            'fundingId' => 57503,
            'status' => 'success',
            'strategy' => 'direct_subtract',
            'message' => 'Successfully patched CampaignFunding ID 57503.',
            'newAvailableBalance' => '25.00',
        ])->shouldBeCalledOnce();

        $command = new PatchOvermatchedFunds(
            $repoProphecy->reveal(),
            $patcherProphecy->reveal(),
            new NullLogger(),
        );
        $command->setLockFactory(new LockFactory(new AlwaysAvailableLockStore()));
        $command->setLogger(new NullLogger());

        $tester = new CommandTester($command);
        $tester->execute([
            '--execute' => true,
            '--funding-id' => '57503',
        ]);

        $this->assertSame(0, $tester->getStatusCode());
        $display = $tester->getDisplay();
        $this->assertStringContainsString('Successfully patched CampaignFunding ID 57503', $display);
    }

    public function testExecuteSkipsWhenAlreadyApplied(): void
    {
        $repoProphecy = $this->prophesize(CampaignFundingRepository::class);
        $patcherProphecy = $this->prophesize(OvermatchedFundsPatcher::class);
        $patcherProphecy->isAlreadyApplied(53520)->willReturn(true)->shouldBeCalledOnce();
        $patcherProphecy->patchFunding(Argument::any(), Argument::any())->shouldNotBeCalled();

        $command = new PatchOvermatchedFunds(
            $repoProphecy->reveal(),
            $patcherProphecy->reveal(),
            new NullLogger(),
        );
        $command->setLockFactory(new LockFactory(new AlwaysAvailableLockStore()));
        $command->setLogger(new NullLogger());

        $tester = new CommandTester($command);
        $tester->execute([
            '--execute' => true,
            '--funding-id' => '53520',
            '--amount' => '10.00',
        ]);

        $this->assertSame(0, $tester->getStatusCode());
        $display = $tester->getDisplay();
        $this->assertStringContainsString('CampaignFunding ID 53520 has already been patched. Skipping.', $display);
    }

    public function testExecuteSkipsWhenNotFoundInDatabase(): void
    {
        $repoProphecy = $this->prophesize(CampaignFundingRepository::class);
        $repoProphecy->find(99999)->willReturn(null)->shouldBeCalledOnce();

        $patcherProphecy = $this->prophesize(OvermatchedFundsPatcher::class);
        $patcherProphecy->isAlreadyApplied(99999)->willReturn(false)->shouldBeCalledOnce();
        $patcherProphecy->patchFunding(Argument::any(), Argument::any())->shouldNotBeCalled();

        $command = new PatchOvermatchedFunds(
            $repoProphecy->reveal(),
            $patcherProphecy->reveal(),
            new NullLogger(),
        );
        $command->setLockFactory(new LockFactory(new AlwaysAvailableLockStore()));
        $command->setLogger(new NullLogger());

        $tester = new CommandTester($command);
        $tester->execute([
            '--execute' => true,
            '--funding-id' => '99999',
            '--amount' => '10.00',
        ]);

        $this->assertSame(0, $tester->getStatusCode());
        $display = $tester->getDisplay();
        $this->assertStringContainsString('CampaignFunding ID 99999 not found in database. Skipping.', $display);
    }

    public function testExecuteFailsWhenDiscrepancyIsZero(): void
    {
        $fund = new Fund(
            currencyCode: 'GBP',
            name: 'Pledge Fund 53520',
            slug: null,
            salesforceId: null,
            fundType: FundType::Pledge,
        );
        $campaignFunding = new CampaignFunding(
            fund: $fund,
            amount: '100.00',
            amountAvailable: '100.00',
        );
        $campaignFunding->setId(53520);

        $repoProphecy = $this->prophesize(CampaignFundingRepository::class);
        $repoProphecy->find(53520)->willReturn($campaignFunding)->shouldBeCalledOnce();

        $patcherProphecy = $this->prophesize(OvermatchedFundsPatcher::class);
        $patcherProphecy->isAlreadyApplied(53520)->willReturn(false)->shouldBeCalledOnce();
        $patcherProphecy->patchFunding(Argument::any(), Argument::any())->shouldNotBeCalled();

        $command = new PatchOvermatchedFunds(
            $repoProphecy->reveal(),
            $patcherProphecy->reveal(),
            new NullLogger(),
        );
        $command->setLockFactory(new LockFactory(new AlwaysAvailableLockStore()));
        $command->setLogger(new NullLogger());

        $tester = new CommandTester($command);
        $tester->execute([
            '--execute' => true,
            '--funding-id' => '53520',
            '--amount' => '0.00',
        ]);

        $this->assertSame(1, $tester->getStatusCode());
        $display = $tester->getDisplay();
        $this->assertStringContainsString('has discrepancy £0.00 (<= 0)', $display);
    }
}
