<?php

declare(strict_types=1);

namespace App;

interface OpenAIClientInterface
{
    public const MAX_PROJECT_TRENDS = 10;

    public function isConfigured(): bool;

    public function summarize(string $schedule): string;

    public function summarizeProjectTrends(string $meetings): string;
}
