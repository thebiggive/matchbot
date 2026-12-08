<?php

declare(strict_types=1);

namespace MatchBot\Tests\Application\Matching;

use Doctrine\ORM\EntityManagerInterface;
use MatchBot\Application\Matching\Adapter;
use MatchBot\Application\Matching\Allocator;
use MatchBot\Application\Matching\OvermatchedFundsPatcher;
use MatchBot\Domain\CampaignFunding;
use MatchBot\Domain\CampaignFundingRepository;
use MatchBot\Domain\Currency;
use MatchBot\Domain\Donation;
use MatchBot\Domain\DonationRepository;
use MatchBot\Domain\DonationStatus;
use MatchBot\Domain\Fund;
use MatchBot\Domain\FundingWithdrawal;
use MatchBot\Domain\FundType;
use MatchBot\Domain\Money;
use MatchBot\Tests\TestCase;
use Prophecy\Argument;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\RoutableMessageBus;

class OvermatchedFundsPatcherTest extends TestCase
{
    public function testInspectFundingWithCandidateDonationAndSiblings(): void
    {
        $storage = new ArrayMatchingStorage();

        $fundTarget = new Fund(
            currencyCode: 'GBP',
            name: 'Pledge Fund Target',
            slug: null,
            salesforceId: null,
            fundType: FundType::Pledge,
        );
        $targetFunding = new CampaignFunding(
            fund: $fundTarget,
            amount: '100.00',
            amountAvailable: '100.00',
        );
        $targetFunding->setId(53520);

        $fundSibling = new Fund(
            currencyCode: 'GBP',
            name: 'Champion Fund Sibling',
            slug: null,
            salesforceId: null,
            fundType: FundType::ChampionFund,
        );
        $siblingFunding = new CampaignFunding(
            fund: $fundSibling,
            amount: '200.00',
            amountAvailable: '50.00',
        );
        $siblingFunding->setId(53521);

        $campaign = TestCase::someCampaign();
        $targetFunding->addCampaign($campaign);
        $siblingFunding->addCampaign($campaign);

        $donation = TestCase::someDonation(amount: '50.00', campaign: $campaign, collected: true);
        $withdrawal = new FundingWithdrawal($targetFunding, $donation, '20.00');
        $donation->addFundingWithdrawal($withdrawal);

        $fundingRepoProphecy = $this->prophesize(CampaignFundingRepository::class);
        $fundingRepoProphecy->getAllFundingsForCampaign($campaign)->willReturn([$targetFunding, $siblingFunding]);

        $donationRepoProphecy = $this->prophesize(DonationRepository::class);
        $donationRepoProphecy->findLatestMatchedDonationWithFundingWithdrawal($targetFunding)->willReturn($donation);

        $adapterProphecy = $this->prophesize(Adapter::class);
        $adapterProphecy->getAmountAvailable($targetFunding)->willReturn('100.00');
        $adapterProphecy->getAmountAvailable($siblingFunding)->willReturn('50.00');

        $allocatorProphecy = $this->prophesize(Allocator::class);
        $emProphecy = $this->prophesize(EntityManagerInterface::class);
        $busProphecy = $this->prophesize(RoutableMessageBus::class);

        $patcher = new OvermatchedFundsPatcher(
            $fundingRepoProphecy->reveal(),
            $donationRepoProphecy->reveal(),
            $allocatorProphecy->reveal(),
            $adapterProphecy->reveal(),
            $emProphecy->reveal(),
            $storage,
            new NullLogger(),
            $busProphecy->reveal(),
        );

        $inspection = $patcher->inspectFunding($targetFunding, '20.00');

        $this->assertSame(53520, $inspection['fundingId']);
        $this->assertSame('GBP', $inspection['currency']);
        $this->assertSame('100.00', $inspection['dbAmountAvailable']);
        $this->assertSame('100.00', $inspection['redisAmountAvailable']);
        $this->assertSame('20.00', $inspection['discrepancy']);
        $this->assertFalse($inspection['alreadyApplied']);
        $this->assertNotNull($inspection['candidateDonation']);
        $this->assertSame($donation->getUuid()->toString(), $inspection['candidateDonation']['uuid']);
        $this->assertSame('20.00', $inspection['candidateDonation']['withdrawalOnTarget']);
        $this->assertCount(1, $inspection['siblingFundings']);
        $this->assertSame(53521, $inspection['siblingFundings'][0]['id']);
        $this->assertSame('50.00', $inspection['totalSiblingAvailable']);
        $this->assertSame('redistribute', $inspection['strategy']);
        $this->assertTrue($inspection['canPatch']);
    }

    public function testInspectFundingWithoutCandidateDonation(): void
    {
        $storage = new ArrayMatchingStorage();

        $fundTarget = new Fund(
            currencyCode: 'GBP',
            name: 'Pledge Fund Target',
            slug: null,
            salesforceId: null,
            fundType: FundType::Pledge,
        );
        $targetFunding = new CampaignFunding(
            fund: $fundTarget,
            amount: '100.00',
            amountAvailable: '10.00',
        );
        $targetFunding->setId(57503);

        $fundingRepoProphecy = $this->prophesize(CampaignFundingRepository::class);
        $donationRepoProphecy = $this->prophesize(DonationRepository::class);
        $donationRepoProphecy->findLatestMatchedDonationWithFundingWithdrawal($targetFunding)->willReturn(null);

        $adapterProphecy = $this->prophesize(Adapter::class);
        $adapterProphecy->getAmountAvailable($targetFunding)->willReturn('10.00');

        $allocatorProphecy = $this->prophesize(Allocator::class);
        $emProphecy = $this->prophesize(EntityManagerInterface::class);
        $busProphecy = $this->prophesize(RoutableMessageBus::class);

        $patcher = new OvermatchedFundsPatcher(
            $fundingRepoProphecy->reveal(),
            $donationRepoProphecy->reveal(),
            $allocatorProphecy->reveal(),
            $adapterProphecy->reveal(),
            $emProphecy->reveal(),
            $storage,
            new NullLogger(),
            $busProphecy->reveal(),
        );

        // When available is >= discrepancy (e.g. discrepancy = 5.00)
        $inspectionSufficient = $patcher->inspectFunding($targetFunding, '5.00');
        $this->assertSame('direct_subtract', $inspectionSufficient['strategy']);
        $this->assertTrue($inspectionSufficient['canPatch']);

        // When available is < discrepancy (e.g. discrepancy = 15.00)
        $inspectionInsufficient = $patcher->inspectFunding($targetFunding, '15.00');
        $this->assertSame('blocked', $inspectionInsufficient['strategy']);
        $this->assertFalse($inspectionInsufficient['canPatch']);
    }

    public function testPatchFundingWithCandidateDonationRedistribution(): void
    {
        $storage = new ArrayMatchingStorage();

        $fundTarget = new Fund(
            currencyCode: 'GBP',
            name: 'Pledge Fund Target',
            slug: null,
            salesforceId: null,
            fundType: FundType::Pledge,
        );
        $targetFunding = new CampaignFunding(
            fund: $fundTarget,
            amount: '100.00',
            amountAvailable: '100.00',
        );
        $targetFunding->setId(53520);

        $fundSibling = new Fund(
            currencyCode: 'GBP',
            name: 'Champion Fund Sibling',
            slug: null,
            salesforceId: null,
            fundType: FundType::ChampionFund,
        );
        $siblingFunding = new CampaignFunding(
            fund: $fundSibling,
            amount: '200.00',
            amountAvailable: '50.00',
        );
        $siblingFunding->setId(53521);

        $campaign = TestCase::someCampaign();
        $targetFunding->addCampaign($campaign);
        $siblingFunding->addCampaign($campaign);

        $donation = TestCase::someDonation(amount: '50.00', campaign: $campaign, collected: true);
        $withdrawal = new FundingWithdrawal($targetFunding, $donation, '20.00');
        $donation->addFundingWithdrawal($withdrawal);

        $fundingRepoProphecy = $this->prophesize(CampaignFundingRepository::class);
        $fundingRepoProphecy->getAllFundingsForCampaign($campaign)->willReturn([$targetFunding, $siblingFunding]);

        $donationRepoProphecy = $this->prophesize(DonationRepository::class);
        $donationRepoProphecy->findLatestMatchedDonationWithFundingWithdrawal($targetFunding)->willReturn($donation);

        $adapterProphecy = $this->prophesize(Adapter::class);
        $adapterProphecy->subtractAmount($targetFunding, '20.00', null, Argument::type('string'))->willReturn('80.00')->shouldBeCalledOnce();

        $allocatorProphecy = $this->prophesize(Allocator::class);
        $allocatorProphecy->releaseMatchFunds($donation)->shouldBeCalledOnce();
        $allocatorProphecy->allocateMatchFunds($donation)->willReturn('20.00')->shouldBeCalledOnce();

        $emProphecy = $this->prophesize(EntityManagerInterface::class);
        $emProphecy->flush()->shouldBeCalled();
        $emProphecy->refresh($targetFunding)->shouldBeCalledOnce();
        $emProphecy->refresh($siblingFunding)->shouldBeCalledOnce();

        $busProphecy = $this->prophesize(RoutableMessageBus::class);
        $busProphecy->dispatch(Argument::type(Envelope::class))->willReturn(new Envelope(new \stdClass()))->shouldBeCalledOnce();

        $patcher = new OvermatchedFundsPatcher(
            $fundingRepoProphecy->reveal(),
            $donationRepoProphecy->reveal(),
            $allocatorProphecy->reveal(),
            $adapterProphecy->reveal(),
            $emProphecy->reveal(),
            $storage,
            new NullLogger(),
            $busProphecy->reveal(),
        );

        $result = $patcher->patchFunding($targetFunding, '20.00');

        $this->assertSame(53520, $result['fundingId']);
        $this->assertSame('success', $result['status']);
        $this->assertSame('redistribute', $result['strategy']);
        $this->assertSame('80.00', $result['newAvailableBalance'] ?? null);
        $this->assertSame('20.00', $result['amountMatchedAfter'] ?? null);
        $this->assertSame('1', $storage->get($patcher->getRedisFlagKey(53520)));
    }

    public function testPatchFundingDirectSubtractFallback(): void
    {
        $storage = new ArrayMatchingStorage();

        $fundTarget = new Fund(
            currencyCode: 'GBP',
            name: 'Pledge Fund Target',
            slug: null,
            salesforceId: null,
            fundType: FundType::Pledge,
        );
        $targetFunding = new CampaignFunding(
            fund: $fundTarget,
            amount: '100.00',
            amountAvailable: '50.00',
        );
        $targetFunding->setId(58320);

        $fundingRepoProphecy = $this->prophesize(CampaignFundingRepository::class);
        $donationRepoProphecy = $this->prophesize(DonationRepository::class);
        $donationRepoProphecy->findLatestMatchedDonationWithFundingWithdrawal($targetFunding)->willReturn(null);

        $adapterProphecy = $this->prophesize(Adapter::class);
        $adapterProphecy->getAmountAvailable($targetFunding)->willReturn('50.00');
        $adapterProphecy->subtractAmount($targetFunding, '10.00', null, Argument::type('string'))->willReturn('40.00')->shouldBeCalledOnce();

        $allocatorProphecy = $this->prophesize(Allocator::class);
        $allocatorProphecy->releaseMatchFunds(Argument::any())->shouldNotBeCalled();
        $allocatorProphecy->allocateMatchFunds(Argument::any())->shouldNotBeCalled();

        $emProphecy = $this->prophesize(EntityManagerInterface::class);
        $emProphecy->flush()->shouldBeCalledOnce();

        $busProphecy = $this->prophesize(RoutableMessageBus::class);

        $patcher = new OvermatchedFundsPatcher(
            $fundingRepoProphecy->reveal(),
            $donationRepoProphecy->reveal(),
            $allocatorProphecy->reveal(),
            $adapterProphecy->reveal(),
            $emProphecy->reveal(),
            $storage,
            new NullLogger(),
            $busProphecy->reveal(),
        );

        $result = $patcher->patchFunding($targetFunding, '10.00');

        $this->assertSame(58320, $result['fundingId']);
        $this->assertSame('success', $result['status']);
        $this->assertSame('direct_subtract', $result['strategy']);
        $this->assertSame('40.00', $result['newAvailableBalance'] ?? null);
        $this->assertSame('1', $storage->get($patcher->getRedisFlagKey(58320)));
    }

    public function testPatchFundingFailsWhenNoCandidateAndInsufficientBalance(): void
    {
        $storage = new ArrayMatchingStorage();

        $fundTarget = new Fund(
            currencyCode: 'GBP',
            name: 'Pledge Fund Target',
            slug: null,
            salesforceId: null,
            fundType: FundType::Pledge,
        );
        $targetFunding = new CampaignFunding(
            fund: $fundTarget,
            amount: '100.00',
            amountAvailable: '5.00',
        );
        $targetFunding->setId(58320);

        $fundingRepoProphecy = $this->prophesize(CampaignFundingRepository::class);
        $donationRepoProphecy = $this->prophesize(DonationRepository::class);
        $donationRepoProphecy->findLatestMatchedDonationWithFundingWithdrawal($targetFunding)->willReturn(null);

        $adapterProphecy = $this->prophesize(Adapter::class);
        $adapterProphecy->getAmountAvailable($targetFunding)->willReturn('5.00');
        $adapterProphecy->subtractAmount(Argument::any(), Argument::any(), Argument::any(), Argument::any())->shouldNotBeCalled();

        $allocatorProphecy = $this->prophesize(Allocator::class);
        $emProphecy = $this->prophesize(EntityManagerInterface::class);
        $busProphecy = $this->prophesize(RoutableMessageBus::class);

        $patcher = new OvermatchedFundsPatcher(
            $fundingRepoProphecy->reveal(),
            $donationRepoProphecy->reveal(),
            $allocatorProphecy->reveal(),
            $adapterProphecy->reveal(),
            $emProphecy->reveal(),
            $storage,
            new NullLogger(),
            $busProphecy->reveal(),
        );

        $result = $patcher->patchFunding($targetFunding, '25.00');

        $this->assertSame(58320, $result['fundingId']);
        $this->assertSame('failed', $result['status']);
        $this->assertFalse($patcher->isAlreadyApplied(58320));
    }

    public function testPatchFundingSkipsWhenAlreadyApplied(): void
    {
        $storage = new ArrayMatchingStorage();

        $fundTarget = new Fund(
            currencyCode: 'GBP',
            name: 'Pledge Fund Target',
            slug: null,
            salesforceId: null,
            fundType: FundType::Pledge,
        );
        $targetFunding = new CampaignFunding(
            fund: $fundTarget,
            amount: '100.00',
            amountAvailable: '100.00',
        );
        $targetFunding->setId(53520);

        $fundingRepoProphecy = $this->prophesize(CampaignFundingRepository::class);
        $donationRepoProphecy = $this->prophesize(DonationRepository::class);
        $adapterProphecy = $this->prophesize(Adapter::class);
        $allocatorProphecy = $this->prophesize(Allocator::class);
        $emProphecy = $this->prophesize(EntityManagerInterface::class);
        $busProphecy = $this->prophesize(RoutableMessageBus::class);

        $patcher = new OvermatchedFundsPatcher(
            $fundingRepoProphecy->reveal(),
            $donationRepoProphecy->reveal(),
            $allocatorProphecy->reveal(),
            $adapterProphecy->reveal(),
            $emProphecy->reveal(),
            $storage,
            new NullLogger(),
            $busProphecy->reveal(),
        );

        $patcher->markApplied(53520);

        $result = $patcher->patchFunding($targetFunding, '20.00');

        $this->assertSame(53520, $result['fundingId']);
        $this->assertSame('already_applied', $result['status']);
    }
}
