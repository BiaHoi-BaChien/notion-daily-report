<?php

declare(strict_types=1);

namespace Tests;

use App\Exception\ResourceBudgetExceededException;
use App\MeetingResponseBuffer;
use App\MeetingRunBudget;
use App\NotionClient;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

final class MeetingResponseBufferTest extends TestCase
{
    public function testPartialWritesAtLimitPreserveCompletedResponse(): void
    {
        $sink = MeetingResponseBuffer::sink(new MeetingRunBudget());
        $part = str_repeat('a', intdiv(MeetingResponseBuffer::MAX_BYTES, 2));
        self::assertSame(strlen($part), $sink->write($part));
        self::assertSame(strlen($part), $sink->write($part));
        try {
            $sink->write('a');
            self::fail('The first excess byte should be rejected.');
        } catch (ResourceBudgetExceededException $exception) {
            self::assertSame('single response byte', $exception->resource());
        }
        self::assertSame($part . $part, (string) $sink);
    }

    public function testRelatedPageReadsShareResponseAllowance(): void
    {
        $page = '{"id":"project"}';
        $body = str_pad($page, MeetingResponseBuffer::MAX_BYTES);
        $fullResponses = intdiv(MeetingRunBudget::MAX_RESPONSE_BYTES, strlen($body));
        $mock = new MockHandler(array_fill(0, $fullResponses + 1, new Response(200, [], $body)));
        $notion = new NotionClient('test-token', '2026-03-11', 20, new Client(['handler' => $mock]));
        $budget = new MeetingRunBudget();
        for ($i = 0; $i < $fullResponses; $i++) {
            self::assertSame(['id' => 'project'], $notion->retrievePage('project', $budget));
        }
        $this->expectException(ResourceBudgetExceededException::class);
        $this->expectExceptionMessage('response byte');
        $notion->retrievePage('project', $budget);
    }
}
