<?php

declare(strict_types=1);

namespace MatchBot\Tests\Application\Persistence;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Doctrine\ORM\Events;
use MatchBot\Application\Messenger\MandateUpserted;
use MatchBot\Application\Persistence\RegularGivingMandateEventSubscriber;
use MatchBot\Domain\DonorAccount;
use MatchBot\Domain\DonorAccountRepository;
use MatchBot\Domain\DonorName;
use MatchBot\Domain\EmailAddress;
use MatchBot\Domain\MandateCancellationType;
use MatchBot\Domain\MandateStatus;
use MatchBot\Domain\StripeCustomerId;
use MatchBot\Tests\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Prophecy\Prophecy\ObjectProphecy;
use Psr\Container\ContainerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\RoutableMessageBus;

class RegularGivingMandateEventSubscriberTest extends TestCase
{
    use ProphecyTrait;

    /** @var ObjectProphecy<ContainerInterface> */
    private ObjectProphecy $containerProphecy;

    /** @var ObjectProphecy<DonorAccountRepository> */
    private ObjectProphecy $donorRepositoryProphecy;

    /** @var ObjectProphecy<RoutableMessageBus> */
    private ObjectProphecy $busProphecy;

    /** @var ObjectProphecy<EntityManagerInterface> */
    private ObjectProphecy $entityManagerProphecy;

    #[\Override]
    public function setUp(): void
    {
        $this->containerProphecy = $this->prophesize(ContainerInterface::class);
        $this->donorRepositoryProphecy = $this->prophesize(DonorAccountRepository::class);
        $this->busProphecy = $this->prophesize(RoutableMessageBus::class);
        $this->entityManagerProphecy = $this->prophesize(EntityManagerInterface::class);

        $this->containerProphecy->get(DonorAccountRepository::class)
            ->willReturn($this->donorRepositoryProphecy->reveal());
        $this->containerProphecy->get(RoutableMessageBus::class)
            ->willReturn($this->busProphecy->reveal());
    }

    public function testSubscribedEvents(): void
    {
        $sut = new RegularGivingMandateEventSubscriber($this->containerProphecy->reveal());

        static::assertSame([Events::postPersist, Events::postUpdate], $sut->getSubscribedEvents());
    }

    public function testPostPersistDispatchesMandateUpsertedWithoutDelayStamps(): void
    {
        $mandate = TestCase::someMandate();
        $mandate->activate(new \DateTimeImmutable());
        static::assertSame(MandateStatus::Active, $mandate->getStatus());

        $donor = new DonorAccount(
            $mandate->donorId(),
            EmailAddress::of('test@example.com'),
            DonorName::of('Test', 'Donor'),
            StripeCustomerId::of('cus_123'),
            null,
            false,
        );

        $this->donorRepositoryProphecy->findByPersonId($mandate->donorId())->willReturn($donor);

        $this->busProphecy->dispatch(Argument::that(function (Envelope $envelope) use ($mandate): bool {
            $message = $envelope->getMessage();
            if (!$message instanceof MandateUpserted) {
                return false;
            }

            // Verify no DelayStamps or other stamps are added
            return $envelope->all() === [] && $message->uuid === $mandate->getUuid()->toString();
        }))->shouldBeCalledOnce()->willReturn(new Envelope(MandateUpserted::fromMandate($mandate, $donor)));

        $sut = new RegularGivingMandateEventSubscriber($this->containerProphecy->reveal());
        $args = new PostPersistEventArgs($mandate, $this->entityManagerProphecy->reveal());

        $sut->postPersist($args);
    }

    public function testPostUpdateDispatchesMandateUpsertedWithoutDelayStampsWhenCancelled(): void
    {
        $mandate = TestCase::someMandate();
        $mandate->cancel('donor request', new \DateTimeImmutable(), MandateCancellationType::DonorRequestedCancellation);
        static::assertSame(MandateStatus::Cancelled, $mandate->getStatus());

        $donor = new DonorAccount(
            $mandate->donorId(),
            EmailAddress::of('test@example.com'),
            DonorName::of('Test', 'Donor'),
            StripeCustomerId::of('cus_123'),
            null,
            false,
        );

        $this->donorRepositoryProphecy->findByPersonId($mandate->donorId())->willReturn($donor);

        $this->busProphecy->dispatch(Argument::that(function (Envelope $envelope) use ($mandate): bool {
            $message = $envelope->getMessage();
            if (!$message instanceof MandateUpserted) {
                return false;
            }

            return $envelope->all() === [] && $message->uuid === $mandate->getUuid()->toString();
        }))->shouldBeCalledOnce()->willReturn(new Envelope(MandateUpserted::fromMandate($mandate, $donor)));

        $sut = new RegularGivingMandateEventSubscriber($this->containerProphecy->reveal());
        $args = new PostUpdateEventArgs($mandate, $this->entityManagerProphecy->reveal());

        $sut->postUpdate($args);
    }

    public function testItIgnoresOtherEntities(): void
    {
        $otherEntity = new \stdClass();
        $this->busProphecy->dispatch(Argument::any())->shouldNotBeCalled();

        $sut = new RegularGivingMandateEventSubscriber($this->containerProphecy->reveal());
        $args = new PostPersistEventArgs($otherEntity, $this->entityManagerProphecy->reveal());

        $sut->postPersist($args);
    }
}
