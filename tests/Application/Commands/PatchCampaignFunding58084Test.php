<?php

declare(strict_types=1);

namespace MatchBot\Tests\Application\Commands;

use Doctrine\ORM\EntityManagerInterface;
use MatchBot\Application\Commands\PatchCampaignFunding58084;
use MatchBot\Application\Matching\Adapter;
use MatchBot\Domain\CampaignFunding;
use MatchBot\Domain\CampaignFundingRepository;
use MatchBot\Domain\Fund;
use MatchBot\Domain\FundType;
use MatchBot\Tests\Application\Matching\ArrayMatchingStorage;
use MatchBot\Tests\TestCase;
use Prophecy\Argument;
use Prophecy\Prophecy\ObjectProphecy;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Lock\LockFactory;

class PatchCampaignFunding58084Test extends TestCase
{
    public function testWhenAlreadyAppliedDoesNothing(): void
    {
        $storage = new ArrayMatchingStorage();
        $storage->set(PatchCampaignFunding58084::REDIS_FLAG_KEY, '1', []);

        $repoProphecy = $this->prophesize(CampaignFundingRepository::class);
        $repoProphecy->find(Argument::any())->shouldNotBeCalled();

        $adapterProphecy = $this->prophesize(Adapter::class);
        $adapterProphecy->subtractAmount(Argument::any(), Argument::any(), Argument::any(), Argument::any())->shouldNotBeCalled();

        $emProphecy = $this->prophesize(EntityManagerInterface::class);
        $emProphecy->flush()->shouldNotBeCalled();

        $command = new PatchCampaignFunding58084(
            $repoProphecy->reveal(),
            $adapterProphecy->reveal(),
            $emProphecy->reveal(),
            $storage,
            new NullLogger()
        );
        $command->setLockFactory(new LockFactory(new AlwaysAvailableLockStore()));
        $command->setLogger(new NullLogger());

        $tester = new CommandTester($command);
        $tester->execute([]);

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertStringContainsString('Patch for CampaignFunding 58084 has already been applied.', $tester->getDisplay());
    }

    public function testWhenFundingNotFoundSkips(): void
    {
        $storage = new ArrayMatchingStorage();

        $repoProphecy = $this->prophesize(CampaignFundingRepository::class);
        $repoProphecy->find(58084)->willReturn(null)->shouldBeCalledOnce();

        $adapterProphecy = $this->prophesize(Adapter::class);
        $adapterProphecy->subtractAmount(Argument::any(), Argument::any(), Argument::any(), Argument::any())->shouldNotBeCalled();

        $emProphecy = $this->prophesize(EntityManagerInterface::class);
        $emProphecy->flush()->shouldNotBeCalled();

        $command = new PatchCampaignFunding58084(
            $repoProphecy->reveal(),
            $adapterProphecy->reveal(),
            $emProphecy->reveal(),
            $storage,
            new NullLogger()
        );
        $command->setLockFactory(new LockFactory(new AlwaysAvailableLockStore()));
        $command->setLogger(new NullLogger());

        $tester = new CommandTester($command);
        $tester->execute([]);

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertStringContainsString('CampaignFunding 58084 not found (likely not in this environment). Skipping.', $tester->getDisplay());
    }

    public function testSuccessfulPatch(): void
    {
        $storage = new ArrayMatchingStorage();

        $fund = new Fund(
            currencyCode: 'GBP',
            name: 'Test Champion Fund',
            slug: null,
            salesforceId: null,
            fundType: FundType::ChampionFund,
        );
        $campaignFunding = new CampaignFunding(
            fund: $fund,
            amount: '10000',
            amountAvailable: '10000',
        );
        $campaignFunding->setId(58084);

        $repoProphecy = $this->prophesize(CampaignFundingRepository::class);
        $repoProphecy->find(58084)->willReturn($campaignFunding)->shouldBeCalledOnce();

        $adapterProphecy = $this->prophesize(Adapter::class);
        $adapterProphecy->getAmountAvailable($campaignFunding)->willReturn('10000.00')->shouldBeCalledOnce();
        $adapterProphecy->subtractAmount(
            $campaignFunding,
            '5000',
            null,
            'One-time patch to use £5,000 incorrectly returned funds'
        )->willReturn('5000.00')->shouldBeCalledOnce();

        $emProphecy = $this->prophesize(EntityManagerInterface::class);
        $emProphecy->flush()->shouldBeCalledOnce();

        $command = new PatchCampaignFunding58084(
            $repoProphecy->reveal(),
            $adapterProphecy->reveal(),
            $emProphecy->reveal(),
            $storage,
            new NullLogger()
        );
        $command->setLockFactory(new LockFactory(new AlwaysAvailableLockStore()));
        $command->setLogger(new NullLogger());

        $tester = new CommandTester($command);
        $tester->execute([]);

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertStringContainsString('Successfully patched CampaignFunding ID 58084. Subtracted £5000. New available balance is £5000.00.', $tester->getDisplay());
        $this->assertSame('1', $storage->get(PatchCampaignFunding58084::REDIS_FLAG_KEY));
    }
}
