<?php

declare(strict_types=1);

namespace MatchBot\Tests\Monolog\Handler;

use MatchBot\Monolog\Handler\SlackHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Notifier\Bridge\Slack\SlackOptions;
use Symfony\Component\Notifier\Bridge\Slack\SlackSentMessage;
use Symfony\Component\Notifier\ChatterInterface;
use Symfony\Component\Notifier\Message\ChatMessage;
use Symfony\Component\Notifier\Message\MessageInterface;
use Symfony\Component\Notifier\Message\SentMessage;

class SlackHandlerTest extends TestCase
{
    public function testFullExceptionTraceIsSentAsAThreadReply(): void
    {
        $sentMessages = [];
        $parentMessage = new ChatMessage('Parent alert');
        $slackSentMessage = new SlackSentMessage($parentMessage, 'slack://alarms', 'C123', '123.456');
        $chatter = $this->createMock(ChatterInterface::class);
        $chatter->expects($this->exactly(2))
            ->method('send')
            ->willReturnCallback(function (MessageInterface $message) use (&$sentMessages, $slackSentMessage): ?SentMessage {
                $sentMessages[] = $message;

                return count($sentMessages) === 1 ? $slackSentMessage : null;
            });

        $exception = new \RuntimeException('Something failed');
        $handler = new SlackHandler($chatter, $this->createMock(LoggerInterface::class));
        /**
         * @psalm-suppress InvalidArgument - not clear why Psalm thinks this is invalid, not critical to find out
         * for at test.
         */
        $handler->handle([
            'level' => Logger::ERROR,
            'level_name' => 'ERROR',
            'message' => 'An operation failed',
            'context' => ['exception' => $exception],
            'channel' => 'test',
            'datetime' => new \DateTimeImmutable(),
            'extra' => [],
        ]);

        self::assertCount(2, $sentMessages);
        $traceReply = $sentMessages[1];
        self::assertInstanceOf(ChatMessage::class, $traceReply);
        self::assertStringContainsString('RuntimeException: Something failed', $traceReply->getSubject());
        self::assertInstanceOf(SlackOptions::class, $traceReply->getOptions());
        self::assertSame('123.456', $traceReply->getOptions()?->toArray()['thread_ts']);
    }

    public function testLongMessageIsSentInFullAsAThreadReply(): void
    {
        $sentMessages = [];
        $parentMessage = new ChatMessage('Parent alert');
        $slackSentMessage = new SlackSentMessage($parentMessage, 'slack://alarms', 'C123', '123.456');
        $chatter = $this->createMock(ChatterInterface::class);
        $chatter->expects($this->exactly(2))
            ->method('send')
            ->willReturnCallback(function (MessageInterface $message) use (&$sentMessages, $slackSentMessage): ?SentMessage {
                $sentMessages[] = $message;

                return count($sentMessages) === 1 ? $slackSentMessage : null;
            });

        $message = implode("\n", array_map(static fn (int $line): string => "Stack frame $line", range(1, 12)));
        $handler = new SlackHandler($chatter, $this->createMock(LoggerInterface::class));

        /**
         * @psalm-suppress InvalidArgument - not clear why Psalm thinks this is invalid, not critical to find out
         * for at test.
         */
        $handler->handle([
            'level' => Logger::ERROR,
            'level_name' => 'ERROR',
            'message' => $message,
            'context' => [],
            'channel' => 'test',
            'datetime' => new \DateTimeImmutable(),
            'extra' => [],
        ]);

        self::assertCount(2, $sentMessages);
        $firstSentMessage = $sentMessages[0];
        self::assertSame(
            "Stack frame 1\nStack frame 2\nStack frame 3\n",
            $firstSentMessage->getOptions()?->toArray()['blocks'][1]['text']['text'] ?? null,
        );
        self::assertStringContainsString('Stack frame 12', $sentMessages[1]->getSubject());
    }

    public function testShortMessageWithoutExceptionDoesNotCreateThreadReply(): void
    {
        $chatter = $this->createMock(ChatterInterface::class);
        $chatter->expects($this->once())
            ->method('send')
            ->willReturn(new SlackSentMessage(new ChatMessage('Parent alert'), 'slack://alarms', 'C123', '123.456'));

        $handler = new SlackHandler($chatter, $this->createMock(LoggerInterface::class));

        /**
         * @psalm-suppress InvalidArgument - not clear why Psalm thinks this is invalid, not critical to find out
         * for at test.
         */
        $handler->handle([
            'level' => Logger::ERROR,
            'level_name' => 'ERROR',
            'message' => 'An operation failed',
            'context' => [],
            'channel' => 'test',
            'datetime' => new \DateTimeImmutable(),
            'extra' => [],
        ]);
    }
}
