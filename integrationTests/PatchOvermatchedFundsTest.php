<?php

declare(strict_types=1);

namespace MatchBot\IntegrationTests;

use Doctrine\ORM\EntityManagerInterface;
use MatchBot\Application\Assertion;
use MatchBot\Application\Commands\PatchOvermatchedFunds;
use MatchBot\Application\HttpModels\DonationCreate;
use MatchBot\Application\Matching\Adapter;
use MatchBot\Application\Matching\Allocator;
use MatchBot\Application\Matching\OvermatchedFundsPatcher;
use MatchBot\Application\RealTimeMatchingStorage;
use MatchBot\Domain\Campaign;
use MatchBot\Domain\CampaignFunding;
use MatchBot\Domain\CampaignFundingRepository;
use MatchBot\Domain\CampaignRepository;
use MatchBot\Domain\Donation;
use MatchBot\Domain\DonationRepository;
use MatchBot\Domain\FundingWithdrawal;
use MatchBot\Domain\FundType;
use MatchBot\Domain\PaymentMethodType;
use MatchBot\Domain\PersonId;
use MatchBot\Tests\Application\Commands\AlwaysAvailableLockStore;
use Prophecy\Argument;
use Prophecy\Prophecy\ObjectProphecy;
use Psr\Log\NullLogger;
use Random\Randomizer;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\RoutableMessageBus;

class PatchOvermatchedFundsTest extends IntegrationTest
{
    private Campaign $campaign;
    private CampaignFunding $targetFunding;
    private CampaignFunding $siblingFunding;
    /** @var ObjectProphecy<RoutableMessageBus> */
    private ObjectProphecy $messageBusProphecy;

    #[\Override]
    public function setUp(): void
    {
        parent::setUp();

        [$this->campaign, $this->targetFunding, $this->siblingFunding] = $this->prepareCampaignWithFunds();

        $this->messageBusProphecy = $this->prophesize(RoutableMessageBus::class);
        $this->messageBusProphecy->dispatch(Argument::type(Envelope::class), Argument::cetera())
            ->willReturnArgument();
    }

    public function testDryRunDoesNotModifyBalances(): void
    {
        $targetId = $this->targetFunding->getId();
        \assert(is_int($targetId));

        $this->prepareDonation($this->campaign, $this->targetFunding, 100);

        $matchingAdapter = $this->getService(Adapter::class);
        $targetBalanceBefore = $matchingAdapter->getAmountAvailable($this->targetFunding);
        $siblingBalanceBefore = $matchingAdapter->getAmountAvailable($this->siblingFunding);

        $output = $this->runCommand([
            '--dry-run' => true,
            '--funding-id' => (string) $targetId,
            '--amount' => '20.00',
        ]);

        $this->assertSame($targetBalanceBefore, $matchingAdapter->getAmountAvailable($this->targetFunding));
        $this->assertSame($siblingBalanceBefore, $matchingAdapter->getAmountAvailable($this->siblingFunding));

        $display = $output->fetch();
        $this->assertStringContainsString('MAT-509 Overmatched Funds Dry-Run Audit', $display);
        $this->assertStringContainsString((string) $targetId, $display);
        $this->assertStringContainsString('Dry-run audit complete', $display);
    }

    public function testExecuteRedistributesCandidateDonationToSiblingFund(): void
    {
        $targetId = $this->targetFunding->getId();
        $siblingId = $this->siblingFunding->getId();
        \assert(is_int($targetId));
        \assert(is_int($siblingId));

        $donation = $this->prepareDonation($this->campaign, $this->targetFunding, 100);

        $matchingAdapter = $this->getService(Adapter::class);

        // Before: target has 100 available, sibling has 200 available.
        // Candidate donation has 100 withdrawal on target fund.
        $this->assertSame('100.00', $matchingAdapter->getAmountAvailable($this->targetFunding));
        $this->assertSame('200.00', $matchingAdapter->getAmountAvailable($this->siblingFunding));
        $this->assertSame('100.00', $donation->getFundingWithdrawalTotal());

        // Execute patch deducting £20 from target fund.
        $output = $this->runCommand([
            '--execute' => true,
            '--funding-id' => (string) $targetId,
            '--amount' => '20.00',
        ]);

        $display = $output->fetch();
        $this->assertStringContainsString('MAT-509 Executing Overmatched Funds Patch', $display);
        $this->assertStringContainsString('Successfully patched CampaignFunding ID ' . $targetId, $display);

        // Verify updated donation matching total is preserved (100.00)
        $updatedDonation = $this->getService(DonationRepository::class)->find($donation->getId());
        Assertion::notNull($updatedDonation);
        $this->assertSame('100.00', $updatedDonation->getFundingWithdrawalTotal());

        // Verify Redis flag is set
        $storage = $this->getService(RealTimeMatchingStorage::class);
        $this->assertSame('1', $storage->get(sprintf('patch-mat-509-funding-%d-applied', $targetId)));

        // Running a second time skips already patched fund
        $output2 = $this->runCommand([
            '--execute' => true,
            '--funding-id' => (string) $targetId,
            '--amount' => '20.00',
        ]);
        $display2 = $output2->fetch();
        $this->assertStringContainsString('already been patched. Skipping.', $display2);
    }

    /**
     * @psalm-return array{0: Campaign, 1: CampaignFunding, 2: CampaignFunding}
     */
    private function prepareCampaignWithFunds(): array
    {
        ['campaignId' => $campaignId] = $this->addCampaignAndCharityToDB(
            campaignSfId: $this->randomString(),
            campaignOpen: true,
        );

        $campaign = $this->getService(CampaignRepository::class)->find($campaignId);
        Assertion::notNull($campaign);

        ['campaignFundingId' => $targetFundingId] = $this->addFunding(
            campaignId: $campaignId,
            amountInPounds: 200,
            fundType: FundType::Pledge,
        );
        ['campaignFundingId' => $siblingFundingId] = $this->addFunding(
            campaignId: $campaignId,
            amountInPounds: 200,
            fundType: FundType::ChampionFund,
        );

        $targetFunding = $this->getService(CampaignFundingRepository::class)->find($targetFundingId);
        $siblingFunding = $this->getService(CampaignFundingRepository::class)->find($siblingFundingId);
        Assertion::notNull($targetFunding);
        Assertion::notNull($siblingFunding);

        return [$campaign, $targetFunding, $siblingFunding];
    }

    private function prepareDonation(
        Campaign $campaign,
        CampaignFunding $funding,
        int $amount,
    ): Donation {
        $donation = Donation::fromApiModel(new DonationCreate(
            currencyCode: 'GBP',
            donationAmount: (string)$amount,
            projectId: 'projectid012345678',
            psp: 'stripe',
            pspMethodType: PaymentMethodType::Card,
        ), $campaign, PersonId::nil());
        $randomizer = new Randomizer();

        $donation->setTransactionId('pi_' . $this->randomString());
        $donation->setSalesforceId(substr('006' . $this->randomString(), 0, 18));
        $donation->collectFromStripeCharge(
            chargeId: 'chg' . $randomizer->getBytesFromString('0123456789abcdef', 10),
            totalPaidFractional: (int)((float)$amount * 100.0),
            transferId: 'tsf' . $randomizer->getBytesFromString('0123456789abcdef', 10),
            cardBrand: null,
            cardCountry: null,
            originalFeeFractional: '0',
            chargeCreationTimestamp: time(),
        );

        $withdrawal = new FundingWithdrawal($funding, $donation, (string)$amount);
        $donation->addFundingWithdrawal($withdrawal);

        $matchingAdapter = $this->getService(Adapter::class);
        $matchingAdapter->subtractAmount($funding, (string) $amount, null);

        $em = $this->getService(EntityManagerInterface::class);
        $em->persist($withdrawal);
        $em->persist($donation);
        $em->flush();

        return $donation;
    }

    /**
     * @param array<string, mixed> $inputArgs
     */
    private function runCommand(array $inputArgs): BufferedOutput
    {
        $output = new BufferedOutput();
        $patcher = new OvermatchedFundsPatcher(
            $this->getService(CampaignFundingRepository::class),
            $this->getService(DonationRepository::class),
            $this->getService(Allocator::class),
            $this->getService(Adapter::class),
            $this->getService(EntityManagerInterface::class),
            $this->getService(RealTimeMatchingStorage::class),
            new NullLogger(),
            $this->messageBusProphecy->reveal(),
        );

        $command = new PatchOvermatchedFunds(
            $this->getService(CampaignFundingRepository::class),
            $patcher,
            new NullLogger(),
        );
        $command->setLockFactory(new LockFactory(new AlwaysAvailableLockStore()));
        $command->setLogger(new NullLogger());

        $input = new ArrayInput($inputArgs);
        $command->run($input, $output);

        return $output;
    }
}
