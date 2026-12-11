<?php

declare(strict_types=1);

namespace App;

use App\Exception\ResourceBudgetExceededException;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\StreamInterface;

final class MeetingResponseBuffer
{
    public const MAX_BYTES = 512 * 1024;

    /** Guzzle writes decoded chunks here before the response reaches json_decode(). */
    public static function sink(MeetingRunBudget $budget): StreamInterface
    {
        $buffer = Utils::streamFor();
        return FnStream::decorate($buffer, [
            'write' => static function (string $chunk) use ($buffer, $budget): int {
                $bytes = strlen($chunk);
                $budget->consumeResponseBytes($bytes);
                if ($buffer->tell() + $bytes > self::MAX_BYTES) {
                    throw new ResourceBudgetExceededException('single response byte');
                }
                return $buffer->write($chunk);
            },
        ]);
    }
}
