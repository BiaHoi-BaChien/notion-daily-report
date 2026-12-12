<?php

declare(strict_types=1);

namespace App;

use App\Exception\ResourceBudgetExceededException;
use Closure;
use InvalidArgumentException;

final class MeetingRunBudget
{
    public const MAX_MEETINGS = 20;
    public const MAX_REQUESTS = 64;
    public const MAX_BLOCKS = 1200;
    public const MAX_NESTING_DEPTH = 8;
    public const MAX_MEETING_BYTES = 16000;
    public const MAX_RETAINED_BYTES = 96000;
    public const MAX_ESTIMATED_TOKENS = 32000;
    public const MAX_PROMPT_BYTES = 100000;
    public const MAX_ELAPSED_SECONDS = 30.0;
    public const MAX_RESPONSE_BYTES = 4 * 1024 * 1024;

    private readonly Closure $clock;
    private readonly float $startedAt;
    private array $requests = ['list' => 0, 'markdown' => 0, 'blocks' => 0, 'project' => 0, 'database' => 0];
    private int $responseBytes = 0;
    private int $meetings = 0;
    private int $blocks = 0;
    private int $retainedBytes = 0;
    private int $estimatedTokens = 0;
    private int $skippedMeetings = 0;
    private int $failedMeetings = 0;

    public function __construct(
        private readonly int $maxRequests = self::MAX_REQUESTS,
        private readonly int $maxMeetings = self::MAX_MEETINGS,
        private readonly int $maxBlocks = self::MAX_BLOCKS,
        private readonly int $maxNestingDepth = self::MAX_NESTING_DEPTH,
        private readonly int $maxMeetingBytes = self::MAX_MEETING_BYTES,
        private readonly int $maxRetainedBytes = self::MAX_RETAINED_BYTES,
        private readonly int $maxEstimatedTokens = self::MAX_ESTIMATED_TOKENS,
        private readonly float $maxElapsedSeconds = self::MAX_ELAPSED_SECONDS,
        ?Closure $clock = null
    ) {
        foreach ([
            $maxRequests,
            $maxMeetings,
            $maxBlocks,
            $maxNestingDepth,
            $maxMeetingBytes,
            $maxRetainedBytes,
            $maxEstimatedTokens,
        ] as $limit) {
            if ($limit <= 0) {
                throw new InvalidArgumentException('Meeting run budget limits must be positive.');
            }
        }
        if ($maxElapsedSeconds <= 0) {
            throw new InvalidArgumentException('Meeting run elapsed-time budget must be positive.');
        }

        $this->clock = $clock ?? static fn (): float => hrtime(true) / 1e9;
        $this->startedAt = ($this->clock)();
    }

    public static function forProjectTrends(): self
    {
        return new self();
    }

    public function consumeRequest(string $kind = 'other'): void
    {
        $this->assertActive();
        if (array_sum($this->requests) >= $this->maxRequests) {
            $this->exceeded('request');
        }
        $this->requests[$kind] = ($this->requests[$kind] ?? 0) + 1;
    }

    public function statistics(): array
    {
        return [
            'request_count' => array_sum($this->requests),
            'requests' => $this->requests,
            'response_bytes' => $this->responseBytes,
            'skipped_meetings' => $this->skippedMeetings,
            'failed_meetings' => $this->failedMeetings,
        ];
    }

    public function consumeMeeting(): void
    {
        $this->assertActive();
        if ($this->meetings >= $this->maxMeetings) {
            $this->exceeded('meeting');
        }
        $this->meetings++;
    }

    public function consumeResponseBytes(int $bytes): void
    {
        $this->assertActive();
        $this->responseBytes += $bytes;
        if ($this->responseBytes > self::MAX_RESPONSE_BYTES) {
            $this->exceeded('response byte');
        }
    }

    public function consumeBlock(int $depth): void
    {
        $this->assertNestingDepth($depth);
        if ($this->blocks >= $this->maxBlocks) {
            $this->exceeded('block');
        }
        $this->blocks++;
    }

    public function assertNestingDepth(int $depth): void
    {
        $this->assertActive();
        if ($depth > $this->maxNestingDepth) {
            $this->exceeded('nesting depth');
        }
    }

    public function assertMeetingBytes(int $bytes): void
    {
        $this->assertActive();
        if ($bytes > $this->maxMeetingBytes) {
            $this->exceeded('meeting byte');
        }
    }

    public function retainMeeting(string $serializedMeeting): void
    {
        $bytes = strlen($serializedMeeting);
        $this->assertMeetingBytes($bytes);

        $tokens = self::estimateTokens($serializedMeeting);
        if ($this->retainedBytes + $bytes > $this->maxRetainedBytes) {
            $this->exceeded('retained byte');
        }
        if ($this->estimatedTokens + $tokens > $this->maxEstimatedTokens) {
            $this->exceeded('estimated token');
        }

        $this->retainedBytes += $bytes;
        $this->estimatedTokens += $tokens;
    }

    public function recordSkippedMeeting(int $count = 1): void
    {
        $this->skippedMeetings += $count;
    }

    public function recordFailedMeeting(): void
    {
        $this->failedMeetings++;
    }

    public function failedMeetings(): int
    {
        return $this->failedMeetings;
    }

    public function skippedMeetings(): int
    {
        return $this->skippedMeetings;
    }

    public function requestTimeoutSeconds(): float
    {
        $remaining = $this->maxElapsedSeconds - (($this->clock)() - $this->startedAt);
        if ($remaining <= 0) {
            $this->exceeded('elapsed time');
        }
        return max(0.001, $remaining);
    }

    public function assertActive(): void
    {
        if (($this->clock)() - $this->startedAt >= $this->maxElapsedSeconds) {
            $this->exceeded('elapsed time');
        }
    }

    public static function assertPromptWithinLimits(string $prompt): void
    {
        if (strlen($prompt) > self::MAX_PROMPT_BYTES) {
            throw new ResourceBudgetExceededException('prompt byte');
        }
        if (self::estimateTokens($prompt) > self::MAX_ESTIMATED_TOKENS) {
            throw new ResourceBudgetExceededException('prompt estimated token');
        }
    }

    public static function estimateTokens(string $value): int
    {
        if ($value === '') {
            return 0;
        }
        $asciiCharacters = preg_match_all('/[\x00-\x7f]/', $value);
        $nonAsciiCharacters = preg_match_all('/[^\x00-\x7f]/u', $value);
        if ($asciiCharacters === false || $nonAsciiCharacters === false) {
            return strlen($value);
        }
        return intdiv($asciiCharacters + 3, 4) + $nonAsciiCharacters;
    }

    private function exceeded(string $resource): never
    {
        throw new ResourceBudgetExceededException($resource);
    }
}
