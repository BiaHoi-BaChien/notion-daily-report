<?php

declare(strict_types=1);

namespace Tests;

use App\Exception\ResourceBudgetExceededException;
use App\MeetingRunBudget;
use PHPUnit\Framework\TestCase;

final class MeetingRunBudgetTest extends TestCase
{
    public function testEnforcesBlockAndNestingLimitsAcrossConsumers(): void
    {
        $blockBudget = new MeetingRunBudget(maxBlocks: 1);
        $blockBudget->consumeBlock(1);
        try {
            $blockBudget->consumeBlock(1);
            self::fail('A second block should exceed the shared block budget.');
        } catch (ResourceBudgetExceededException $exception) {
            self::assertSame('block', $exception->resource());
        }

        $depthBudget = new MeetingRunBudget(maxNestingDepth: 1);
        $this->expectException(ResourceBudgetExceededException::class);
        $depthBudget->consumeBlock(2);
    }

    public function testEnforcesIndividualAndAggregateRetentionLimits(): void
    {
        $budget = new MeetingRunBudget(maxMeetingBytes: 5, maxRetainedBytes: 7, maxEstimatedTokens: 100);
        self::assertSame(1, MeetingRunBudget::estimateTokens('abcd'));
        self::assertSame(2, MeetingRunBudget::estimateTokens('abcd案'));
        $budget->retainMeeting('1234');
        try {
            $budget->retainMeeting('123456');
            self::fail('The per-note ceiling should be enforced first.');
        } catch (ResourceBudgetExceededException $exception) {
            self::assertSame('meeting byte', $exception->resource());
        }

        $this->expectException(ResourceBudgetExceededException::class);
        $budget->retainMeeting('5678');
    }

    public function testEnforcesElapsedTimeBeforeFurtherWork(): void
    {
        $now = 10.0;
        $budget = new MeetingRunBudget(maxElapsedSeconds: 2.0, clock: static function () use (&$now): float {
            return $now;
        });
        $budget->consumeMeeting();
        $now = 12.0;

        $this->expectException(ResourceBudgetExceededException::class);
        $budget->consumeRequest();
    }

    public function testPromptTokenCeilingAppliesBelowTheByteCeiling(): void
    {
        $atLimit = str_repeat('é', MeetingRunBudget::MAX_ESTIMATED_TOKENS);
        MeetingRunBudget::assertPromptWithinLimits($atLimit);

        $overLimit = $atLimit . 'é';
        self::assertLessThan(MeetingRunBudget::MAX_PROMPT_BYTES, strlen($overLimit));
        $this->expectException(ResourceBudgetExceededException::class);
        $this->expectExceptionMessage('prompt estimated token');
        MeetingRunBudget::assertPromptWithinLimits($overLimit);
    }
}
