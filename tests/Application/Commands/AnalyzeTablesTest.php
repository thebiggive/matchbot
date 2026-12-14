<?php

declare(strict_types=1);

namespace MatchBot\Tests\Application\Commands;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Result;
use Doctrine\ORM\EntityManagerInterface;
use MatchBot\Application\Commands\AnalyzeTables;
use MatchBot\Tests\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

class AnalyzeTablesTest extends TestCase
{
    public function testAnalyzeTablesExecutesQueryForEachTable(): void
    {
        $connectionProphecy = $this->prophesize(Connection::class);

        foreach (AnalyzeTables::TABLES as $table) {
            $resultProphecy = $this->prophesize(Result::class);
            $resultProphecy->fetchAllAssociative()->willReturn([
                [
                    'Table' => "matchbot.{$table}",
                    'Op' => 'analyze',
                    'Msg_type' => 'status',
                    'Msg_text' => 'OK',
                ],
            ]);

            $connectionProphecy->executeQuery("ANALYZE TABLE `{$table}`")
                ->willReturn($resultProphecy->reveal())
                ->shouldBeCalledOnce();
        }

        $emProphecy = $this->prophesize(EntityManagerInterface::class);
        $emProphecy->getConnection()->willReturn($connectionProphecy->reveal());

        $command = new AnalyzeTables($emProphecy->reveal());
        $command->setLockFactory(new LockFactory(new AlwaysAvailableLockStore()));
        $command->setLogger(new NullLogger());

        $commandTester = new CommandTester($command);
        $commandTester->execute([]);

        $display = $commandTester->getDisplay();

        $this->assertStringContainsString('matchbot:analyze-tables starting!', $display);
        foreach (AnalyzeTables::TABLES as $table) {
            $this->assertStringContainsString("Analyzing table {$table}...", $display);
            $this->assertStringContainsString("matchbot.{$table}: [status] OK", $display);
        }
        $this->assertStringContainsString('Analyzed 6 tables.', $display);
        $this->assertStringContainsString('matchbot:analyze-tables complete!', $display);
        $this->assertSame(0, $commandTester->getStatusCode());
    }

    public function testLockPreventsConcurrentRun(): void
    {
        $emProphecy = $this->prophesize(EntityManagerInterface::class);
        $emProphecy->getConnection()->shouldNotBeCalled();

        $store = new InMemoryStore();
        $lockFactory = new LockFactory($store);
        $preLock = $lockFactory->createLock('matchbot:analyze-tables');
        $preLock->acquire();

        $command = new AnalyzeTables($emProphecy->reveal());
        $command->setLockFactory($lockFactory);
        $command->setLogger(new NullLogger());

        $commandTester = new CommandTester($command);
        $commandTester->execute([]);

        $this->assertStringContainsString(
            'matchbot:analyze-tables did nothing as another instance had the lock.',
            $commandTester->getDisplay()
        );
        $this->assertSame(0, $commandTester->getStatusCode());
    }
}
