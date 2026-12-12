<?php

declare(strict_types=1);

namespace App;

use App\Exception\ConfigException;
use App\Exception\OpenAIException;
use App\Exception\PropertyExtractionException;
use App\Exception\ResourceBudgetExceededException;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

final class DailyReportCommand
{
    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        private readonly array $config,
        private readonly NotionClientInterface $notionClient,
        private readonly PropertyExtractor $propertyExtractor,
        private readonly DateFilter $dateFilter,
        private readonly ReportBuilder $reportBuilder,
        private readonly Logger $logger,
        private readonly DateTimeZone $timezone,
        private readonly bool $writeErrors = true,
        private readonly ?SlackNotifierInterface $slackNotifier = null,
        private readonly ?OpenAIClientInterface $openAIClient = null,
        private readonly ?MailNotifierInterface $mailNotifier = null
    ) {
    }

    /**
     * @var array<string, ?string>
     */
    private array $pageTitleCache = [];

    private bool $previewNotion = false;

    /**
     * @param array<int, string> $argv
     */
    public function run(array $argv): int
    {
        $this->pageTitleCache = [];
        $this->previewNotion = in_array('--preview-notion', $argv, true);
        $startedAt = new DateTimeImmutable('now', $this->timezone);
        $startedAtFloat = microtime(true);
        $runId = uniqid('daily_report_', true);
        $this->logger->info('daily_report_start', [
            'run_id' => $runId,
            'started_at' => $startedAt->format(DATE_ATOM),
            'source_count' => count($this->config['sources']),
        ]);

        try {
            $today = $this->resolveToday($argv);
            if ($this->previewNotion && !$this->notionReportIsConfigured()) {
                throw new ConfigException('Notion preview requires a configured Notion report destination.');
            }
            $sources = $this->enabledSources();
            $items = [];
            $sourceStatus = [];
            $successfulSources = 0;
            $failedSources = 0;
            $fetchedCount = 0;
            $extractedCount = 0;
            $extractionErrorCount = 0;
            $filteredBeforeClassificationCount = 0;

            foreach ($sources as $source) {
                $sourceStartedAt = microtime(true);
                $this->logger->info('source_processing_start', [
                    'run_id' => $runId,
                    'source' => $source['name'] ?? null,
                    'data_source_id' => $source['data_source_id'] ?? null,
                    'date_property' => $source['date_property'] ?? null,
                    'lookback_days' => $source['lookback_days'] ?? null,
                    'lookahead_days' => $source['lookahead_days'] ?? null,
                ]);

                try {
                    $sourceItems = $this->processSource($source, $today, $runId);
                    $items = array_merge($items, $sourceItems['items']);
                    $fetchedCount += $sourceItems['fetched_count'];
                    $extractedCount += $sourceItems['extracted_count'];
                    $extractionErrorCount += $sourceItems['extraction_error_count'];
                    $filteredBeforeClassificationCount += $sourceItems['filtered_count'];
                    $successfulSources++;
                    $name = (string) $source['name'];
                    $sourceStatus[$name] = ($sourceStatus[$name] ?? true) && $sourceItems['extraction_error_count'] === 0;

                    $this->logger->info('source_processing_complete', [
                        'run_id' => $runId,
                        'source' => $source['name'] ?? null,
                        'data_source_id' => $source['data_source_id'] ?? null,
                        'fetched_count' => $sourceItems['fetched_count'],
                        'extracted_count' => $sourceItems['extracted_count'],
                        'extraction_error_count' => $sourceItems['extraction_error_count'],
                        'filtered_count' => $sourceItems['filtered_count'],
                        'duration_ms' => $this->durationMs($sourceStartedAt),
                    ]);
                } catch (Throwable $exception) {
                    $failedSources++;
                    $sourceStatus[(string) $source['name']] = false;
                    $this->logger->error('source_processing_failed', [
                        'run_id' => $runId,
                        'source' => $source['name'] ?? null,
                        'data_source_id' => $source['data_source_id'] ?? null,
                        'exception_class' => $exception::class,
                        'error' => $exception->getMessage(),
                        'duration_ms' => $this->durationMs($sourceStartedAt),
                    ]);
                }
            }

            if ($successfulSources === 0) {
                throw new ConfigException('All enabled sources failed.');
            }

            $classified = $this->reportBuilder->classifyAndSort($items, $today);
            $contextBuilder = new BriefContextBuilder(
                $this->notionClient, $this->propertyExtractor, $this->timezone, $this->logger, $this->pageTitleCache
            );
            $classified = $this->loadHealthComparisons($classified, $today, $runId);
            $brief = $this->buildReportBrief($contextBuilder, $today, $runId);
            $brief['source_status'] = $sourceStatus + ['各案件のタスク' => false];

            $this->logger->info('daily_report_filtered', [
                'run_id' => $runId,
                'source_count' => count($sources),
                'successful_source_count' => $successfulSources,
                'failed_source_count' => $failedSources,
                'fetched_count' => $fetchedCount,
                'extracted_count' => $extractedCount,
                'extraction_error_count' => $extractionErrorCount,
                'filtered_before_classification_count' => $filteredBeforeClassificationCount,
                'filtered_count' => count($classified),
                'classification_counts' => $this->classificationCounts($classified),
                'api_send_count' => $brief['api_send_count'],
            ]);

            $report = $this->reportBuilder->renderSchedule($classified, $today, ReportBuilder::FORMAT_TEXT, $brief);
            $slackReport = $this->reportBuilder->renderSchedule($classified, $today, ReportBuilder::FORMAT_SLACK, $brief);
            $mailHtmlReport = $this->reportBuilder->renderSchedule($classified, $today, ReportBuilder::FORMAT_HTML, $brief);
            $notionReportResult = $this->saveNotionReport(null, $classified, $today, $runId, $brief);
            $slackStatus = $this->previewNotion ? 'disabled' : $this->sendSlackReport($slackReport, $runId);
            $mailStatus = $this->previewNotion ? 'disabled' : $this->sendMailReport($mailHtmlReport, $report, $today, $runId);
            if ($this->previewNotion) {
                if ($notionReportResult['status'] !== 'sent') {
                    throw new ConfigException('Notion preview page creation failed. See the log for details.');
                }
                echo $notionReportResult['page_url'] . PHP_EOL;
            }

            $this->logger->info('daily_report_end', [
                'run_id' => $runId,
                'ended_at' => (new DateTimeImmutable('now', $this->timezone))->format(DATE_ATOM),
                'exit_code' => 0,
                'duration_ms' => $this->durationMs($startedAtFloat),
                'report_size_bytes' => strlen($report),
                'notion_report_status' => $notionReportResult['status'],
                'notion_report_page_id' => $notionReportResult['page_id'],
                'notion_report_page_url' => $notionReportResult['page_url'],
                'slack_status' => $slackStatus,
                'mail_status' => $mailStatus,
            ]);

            return 0;
        } catch (Throwable $exception) {
            $this->logger->error('daily_report_failed', [
                'run_id' => $runId,
                'ended_at' => (new DateTimeImmutable('now', $this->timezone))->format(DATE_ATOM),
                'exception_class' => $exception::class,
                'error' => $exception->getMessage(),
                'duration_ms' => $this->durationMs($startedAtFloat),
            ]);

            if ($this->writeErrors) {
                fwrite(STDERR, 'Fatal: ' . $exception->getMessage() . PHP_EOL);
            }
            return 1;
        }
    }

    /**
     * @param array<int, string> $argv
     */
    private function resolveToday(array $argv): DateTimeImmutable
    {
        $date = null;
        foreach ($argv as $arg) {
            if (str_starts_with($arg, '--date=')) {
                $date = substr($arg, 7);
                break;
            }
        }

        if ($date === null || $date === '') {
            return new DateTimeImmutable('today', $this->timezone);
        }

        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date, $this->timezone);
        if (!$parsed || $parsed->format('Y-m-d') !== $date) {
            throw new ConfigException('Invalid --date value. Expected YYYY-MM-DD.');
        }

        return $parsed;
    }

    private function notionReportIsConfigured(): bool
    {
        return (($this->config['notion_report']['enabled'] ?? false) === true || $this->previewNotion)
            && trim((string) ($this->config['notion_report']['data_source_id'] ?? '')) !== '';
    }

    private function buildReportBrief(BriefContextBuilder $builder, DateTimeImmutable $today, string $runId): array
    {
        $brief = $builder->loadRecentMeetings($this->config, $today, $runId);
        $brief['api_send_count'] = 0;
        $summary = null;
        if ($this->shouldSummarizeWithOpenAI($brief['meetings'])) {
            try {
                $prompt = BriefContextBuilder::projectTrendsPrompt($brief['meetings'], $today);
                $brief['api_send_count'] = 1;
                $this->logger->info('project_trends_summary_prepared', ['run_id' => $runId, 'meeting_count' => count($brief['meetings']), 'api_send_count' => 1]);
                $summary = $this->openAIClient->summarizeProjectTrends($prompt);
            } catch (ResourceBudgetExceededException $exception) {
                $brief['project_trends_error'] = '議事録が処理上限を超えました。';
                $this->logger->error('project_trends_budget_exhausted', [
                    'run_id' => $runId,
                    'resource' => $exception->resource(),
                ]);
            } catch (Throwable $exception) {
                $this->logger->error('project_trends_summary_failed', ['run_id' => $runId, 'exception_class' => $exception::class]);
            }
        }
        $brief = $builder->applyProjectTrends($summary, $brief, $today, $runId);
        $this->logger->info('project_trends_summary_complete', ['run_id' => $runId, 'trend_count' => count($brief['project_trends']), 'available' => !isset($brief['project_trends_error'])]);
        return $brief;
    }

    private function loadHealthComparisons(array $items, DateTimeImmutable $today, string $runId): array
    {
        foreach ($items as $index => $item) {
            $metric = $item['health_metric'] ?? '';
            if (!in_array($metric, ['weight', 'steps'], true)) {
                continue;
            }
            foreach ($this->enabledSources() as $source) {
                if (($source['health_metric'] ?? '') !== $metric) {
                    continue;
                }
                try {
                    $filter = $this->notionDateFilter($source, $today);
                    $cutoff = $metric === 'steps'
                        ? (new DateTimeImmutable($item['date'], $this->timezone))->setTime(0, 0)->format(DATE_ATOM)
                        : $item['date_start'];
                    $filter['and'][0]['date'] = ['before' => $cutoff];
                    $pages = $this->notionClient->queryDataSource($source['data_source_id'], $source['filter_property_ids'] ?? [], $filter, $this->notionSorts($source), 1);
                    if ($pages !== []) {
                        $previous = $this->propertyExtractor->extract($pages[0], $source);
                        $previousCutoff = $metric === 'steps' ? $previous['date'] : $previous['date_start'];
                        $isEarlier = $metric === 'steps' ? $previousCutoff < $item['date']
                            : $previousCutoff !== null && new DateTimeImmutable($previousCutoff) < new DateTimeImmutable($cutoff);
                        if ($previousCutoff !== null && $isEarlier && $this->hasCompleteHealthNumbers($previous, $source)) {
                            $items[$index]['previous_measurement'] = $previous;
                        }
                    }
                } catch (Throwable $exception) {
                    $this->logger->error('health_comparison_failed', ['run_id' => $runId, 'metric' => $metric, 'exception_class' => $exception::class]);
                }
                break;
            }
        }
        return $items;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function enabledSources(): array
    {
        $enabledSources = [];
        foreach ($this->config['sources'] as $source) {
            if (($source['enabled'] ?? true) !== false) {
                $enabledSources[] = $source;
            }
        }

        if ($enabledSources === []) {
            throw new ConfigException('No enabled source found.');
        }

        return $enabledSources;
    }

    /**
     * @param array<string, mixed> $source
     * @return array{
     *     items: array<int, array<string, mixed>>,
     *     fetched_count: int,
     *     extracted_count: int,
     *     extraction_error_count: int,
     *     filtered_count: int
     * }
     */
    private function processSource(array $source, DateTimeImmutable $today, string $runId): array
    {
        $this->validateSource($source);

        $filter = $this->notionDateFilter($source, $today);
        $pages = $this->notionClient->queryDataSource(
            (string) $source['data_source_id'],
            $source['filter_property_ids'] ?? [],
            $filter,
            $this->notionSorts($source),
            isset($source['latest_results']) ? (int) $source['latest_results'] : null
        );
        $this->logger->info('notion_fetch_complete', [
            'run_id' => $runId,
            'source' => $source['name'],
            'data_source_id' => $source['data_source_id'],
            'fetched_count' => count($pages),
            'date_filter' => $this->dateFilterForLog($filter),
        ]);

        $items = [];
        $extractedCount = 0;
        $extractionErrorCount = 0;
        foreach ($pages as $page) {
            try {
                $item = $this->propertyExtractor->extract($page, $source);
                $extractedCount++;

                if (($source['health_metric'] ?? null) !== null
                    && !$this->hasCompleteHealthNumbers($item, $source)
                ) {
                    continue;
                }

                $filteredItem = ($source['health_metric'] ?? null) === null
                    ? $this->dateFilter->filter([$item], $source, $today)
                    : [$item];
                if ($filteredItem !== []) {
                    $items[] = $filteredItem[0];
                }
            } catch (PropertyExtractionException $exception) {
                $extractionErrorCount++;
                $this->logger->error('property_extraction_failed', [
                    'run_id' => $runId,
                    'source' => $source['name'],
                    'page_id' => $page['id'] ?? null,
                    'exception_class' => $exception::class,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        $items = $this->resolveProjectRelationTitles($items, (string) $source['name'], $runId);
        $this->logger->info('source_filtered', [
            'run_id' => $runId,
            'source' => $source['name'],
            'data_source_id' => $source['data_source_id'],
            'extracted_count' => $extractedCount,
            'extraction_error_count' => $extractionErrorCount,
            'filtered_count' => count($items),
        ]);

        return [
            'items' => $items,
            'fetched_count' => count($pages),
            'extracted_count' => $extractedCount,
            'extraction_error_count' => $extractionErrorCount,
            'filtered_count' => count($items),
        ];
    }

    /**
     * @param array<string, mixed> $source
     * @return array<string, mixed>
     */
    private function notionDateFilter(array $source, DateTimeImmutable $today): array
    {
        if (($source['annual'] ?? false) === true) {
            return [];
        }

        $dateProperty = trim((string) ($source['date_property'] ?? ''));
        if ($dateProperty === '') {
            return [];
        }

        if (($source['health_metric'] ?? null) !== null) {
            $conditions = [[
                'property' => $dateProperty,
                'date' => [
                    'on_or_before' => $today->setTimezone($this->timezone)->format('Y-m-d'),
                ],
            ]];
            foreach (($source['number_properties'] ?? []) as $propertyName) {
                if (is_string($propertyName) && trim($propertyName) !== '') {
                    $conditions[] = [
                        'property' => $propertyName,
                        'number' => ['is_not_empty' => true],
                    ];
                }
            }

            return ['and' => $conditions];
        }

        $lookbackDays = max(0, (int) ($source['lookback_days'] ?? 0));
        $lookaheadDays = max(0, (int) ($source['lookahead_days'] ?? 0));
        $today = $today->setTimezone($this->timezone);
        $start = $today->modify(sprintf('-%d days', $lookbackDays))->format('Y-m-d');
        $end = $today->modify(sprintf('+%d days', $lookaheadDays))->format('Y-m-d');

        $conditions = [];
        if (($source['include_active_ranges'] ?? false) !== true) {
            $conditions[] = [
                'property' => $dateProperty,
                'date' => [
                    'on_or_after' => $start,
                ],
            ];
        }

        $conditions[] = [
            'property' => $dateProperty,
            'date' => [
                'on_or_before' => $end,
            ],
        ];

        return [
            'and' => $conditions,
        ];
    }

    /**
     * @param array<string, mixed> $source
     * @return array<int, array<string, string>>
     */
    private function notionSorts(array $source): array
    {
        if (($source['health_metric'] ?? null) === null) {
            return [];
        }

        return [
            [
                'property' => (string) $source['date_property'],
                'direction' => 'descending',
            ],
            [
                'timestamp' => 'created_time',
                'direction' => 'descending',
            ],
        ];
    }

    /**
     * @param array<string, mixed> $item
     * @param array<string, mixed> $source
     */
    private function hasCompleteHealthNumbers(array $item, array $source): bool
    {
        $numbers = $item['numbers'] ?? null;
        if (!is_array($numbers)) {
            return false;
        }

        foreach (array_keys($source['number_properties'] ?? []) as $key) {
            if (!is_string($key)
                || !array_key_exists($key, $numbers)
                || (!is_int($numbers[$key]) && !is_float($numbers[$key]))
            ) {
                return false;
            }
        }

        return $numbers !== [];
    }

    /**
     * @param array<int, array<string, mixed>> $items
     * @return array<int, array<string, mixed>>
     */
    private function resolveProjectRelationTitles(array $items, string $sourceName, string $runId): array
    {
        foreach ($items as $index => $item) {
            if (trim((string) ($item['project'] ?? '')) !== '') {
                continue;
            }

            $relationIds = $item['project_relation_ids'] ?? [];
            if (!is_array($relationIds) || $relationIds === []) {
                continue;
            }

            $titles = [];
            foreach ($relationIds as $relationId) {
                if (!is_string($relationId) || trim($relationId) === '') {
                    continue;
                }

                $title = $this->resolvePageTitle($relationId, $sourceName, (string) ($item['title'] ?? ''), $runId);
                if ($title !== null) {
                    $titles[] = $title;
                }
            }

            if ($titles !== []) {
                $items[$index]['project'] = implode('、', $titles);
            }
        }

        return $items;
    }

    private function resolvePageTitle(string $pageId, string $sourceName, string $itemTitle, string $runId): ?string
    {
        $pageId = trim($pageId);
        if ($pageId === '') {
            return null;
        }

        if (array_key_exists($pageId, $this->pageTitleCache)) {
            return $this->pageTitleCache[$pageId];
        }

        try {
            $page = $this->notionClient->retrievePage($pageId);
            $title = $this->extractPageTitle($page);
            $this->pageTitleCache[$pageId] = $title;
            return $title;
        } catch (Throwable $exception) {
            $this->logger->error('project_relation_resolution_failed', [
                'run_id' => $runId,
                'source' => $sourceName,
                'item_title' => $itemTitle,
                'relation_page_id' => $pageId,
                'exception_class' => $exception::class,
                'error' => $exception->getMessage(),
            ]);
            $this->pageTitleCache[$pageId] = null;
            return null;
        }
    }

    /**
     * @param array<string, mixed> $page
     */
    private function extractPageTitle(array $page): ?string
    {
        $properties = $page['properties'] ?? null;
        if (!is_array($properties)) {
            return null;
        }

        foreach ($properties as $property) {
            if (!is_array($property) || ($property['type'] ?? null) !== 'title') {
                continue;
            }

            $chunks = $property['title'] ?? [];
            if (!is_array($chunks)) {
                return null;
            }

            $title = '';
            foreach ($chunks as $chunk) {
                if (is_array($chunk)) {
                    $title .= (string) ($chunk['plain_text'] ?? '');
                }
            }

            $title = trim($title);
            return $title === '' ? null : $title;
        }

        return null;
    }

    /**
     * @param array<string, mixed> $source
     */
    private function validateSource(array $source): void
    {
        foreach (['name', 'role', 'data_source_id', 'date_property', 'lookback_days', 'lookahead_days', 'exclude_statuses'] as $key) {
            if (!array_key_exists($key, $source)) {
                throw new ConfigException(sprintf('Missing source key "%s".', $key));
            }
        }

        if (trim((string) $source['data_source_id']) === '') {
            throw new ConfigException(sprintf('Source "%s" is missing data_source_id.', $source['name']));
        }

        if (!is_array($source['exclude_statuses'])) {
            throw new ConfigException(sprintf('Source "%s" exclude_statuses must be an array.', $source['name']));
        }

        if (($source['health_metric'] ?? null) !== null) {
            $numberProperties = $source['number_properties'] ?? null;
            if (!is_array($numberProperties) || $numberProperties === []) {
                throw new ConfigException(sprintf('Source "%s" number_properties must not be empty.', $source['name']));
            }
            foreach ($numberProperties as $propertyName) {
                if (!is_string($propertyName) || trim($propertyName) === '') {
                    throw new ConfigException(sprintf('Source "%s" has an empty number property name.', $source['name']));
                }
            }
        }
    }

    private function sendSlackReport(string $report, string $runId): string
    {
        $skipStatus = $this->notificationSkipStatus(
            'slack',
            $this->slackNotifier,
            'slack_notification_skipped',
            'Slack notification is disabled.',
            'SLACK_WEBHOOK_URL is not configured.',
            $runId
        );
        if ($skipStatus !== null) {
            return $skipStatus;
        }

        try {
            $this->slackNotifier->send($report);
        } catch (Throwable $exception) {
            $this->logger->error('slack_notification_failed', [
                'run_id' => $runId,
                'exception_class' => $exception::class,
                'error' => $exception->getMessage(),
            ]);
            return 'failed';
        }

        $this->logger->info('slack_notification_sent', [
            'run_id' => $runId,
            'report_size_bytes' => strlen($report),
        ]);
        return 'sent';
    }

    /**
     * @param array<int, array<string, mixed>> $items
     */
    private function shouldSummarizeWithOpenAI(array $items): bool
    {
        return $items !== []
            && $this->isFeatureEnabled('openai')
            && $this->openAIClient !== null
            && $this->openAIClient->isConfigured();
    }

    /**
     * @param array<int, array<string, mixed>> $items
     * @return array{status: string, page_id: ?string, page_url: ?string}
     */
    private function saveNotionReport(?string $comment, array $items, DateTimeImmutable $today, string $runId, array $brief = []): array
    {
        $reportConfig = $this->config['notion_report'] ?? [];
        if (!is_array($reportConfig) || (($reportConfig['enabled'] ?? false) !== true && !$this->previewNotion)) {
            $this->logger->info('notion_report_skipped', [
                'run_id' => $runId,
                'reason' => 'Notion report creation is disabled.',
            ]);
            return ['status' => 'disabled', 'page_id' => null, 'page_url' => null];
        }

        $dataSourceId = trim((string) ($reportConfig['data_source_id'] ?? ''));
        if ($dataSourceId === '') {
            $this->logger->info('notion_report_skipped', [
                'run_id' => $runId,
                'reason' => 'REPORT_NOTION_DATA_SOURCE_ID is not configured.',
            ]);
            return ['status' => 'not_configured', 'page_id' => null, 'page_url' => null];
        }

        $title = sprintf('Notion Daily Report %s', $today->setTimezone($this->timezone)->format('Y-m-d')) . ($this->previewNotion ? '（確認用）' : '');
        $properties = $this->notionReportProperties($reportConfig, $title, $today, $runId);
        $children = $this->reportBuilder->renderNotionBlocks($comment, $items, $today, $brief);

        try {
            $page = $this->notionClient->createPage($dataSourceId, $properties, $children, $this->reportBuilder->renderNotionMarkdown($children));
        } catch (Throwable $exception) {
            $this->logger->error('notion_report_failed', [
                'run_id' => $runId,
                'data_source_id' => $dataSourceId,
                'block_count' => count($children),
                'exception_class' => $exception::class,
                'error' => $exception->getMessage(),
            ]);
            $this->sendNotionReportFailureMail($exception, $dataSourceId, count($children), $today, $runId);
            return ['status' => 'failed', 'page_id' => null, 'page_url' => null];
        }

        $pageId = isset($page['id']) && is_string($page['id']) ? $page['id'] : null;
        $pageUrl = isset($page['url']) && is_string($page['url']) ? $page['url'] : null;
        $this->logger->info('notion_report_created', [
            'run_id' => $runId,
            'data_source_id' => $dataSourceId,
            'page_id' => $pageId,
            'page_url' => $pageUrl,
            'block_count' => count($children),
        ]);

        return ['status' => 'sent', 'page_id' => $pageId, 'page_url' => $pageUrl];
    }

    /**
     * @param array<string, mixed> $reportConfig
     * @return array<string, mixed>
     */
    private function notionReportProperties(array $reportConfig, string $title, DateTimeImmutable $today, string $runId): array
    {
        $titleProperty = trim((string) ($reportConfig['title_property'] ?? 'Name'));
        if ($titleProperty === '') {
            $titleProperty = 'Name';
        }

        $dateProperty = trim((string) ($reportConfig['date_property'] ?? 'Date'));
        if ($dateProperty === '') {
            $dateProperty = 'Date';
        }

        $properties = [
            $titleProperty => [
                'title' => [
                    [
                        'type' => 'text',
                        'text' => [
                            'content' => $title,
                        ],
                    ],
                ],
            ],
            $dateProperty => [
                'date' => [
                    'start' => $today->setTimezone($this->timezone)->format('Y-m-d'),
                ],
            ],
        ];

        $runIdProperty = trim((string) ($reportConfig['run_id_property'] ?? ''));
        if ($runIdProperty !== '') {
            $properties[$runIdProperty] = [
                'rich_text' => [
                    [
                        'type' => 'text',
                        'text' => [
                            'content' => $runId,
                        ],
                    ],
                ],
            ];
        }

        return $properties;
    }

    private function sendNotionReportFailureMail(
        Throwable $reportException,
        string $dataSourceId,
        int $blockCount,
        DateTimeImmutable $today,
        string $runId
    ): void {
        if ($this->previewNotion || !$this->isFeatureEnabled('mail')) {
            $this->logger->info('notion_report_failure_mail_skipped', [
                'run_id' => $runId,
                'reason' => 'Mail notification is disabled.',
            ]);
            return;
        }

        if ($this->mailNotifier === null || !$this->mailNotifier->isConfigured()) {
            $this->logger->info('notion_report_failure_mail_skipped', [
                'run_id' => $runId,
                'reason' => 'SMTP_HOST, MAIL_FROM, or MAIL_TO is not configured.',
            ]);
            return;
        }

        $reportDate = $today->setTimezone($this->timezone)->format('Y-m-d');
        $subject = sprintf('Notion Daily Report failed %s', $reportDate);
        $body = implode(PHP_EOL, [
            sprintf('Notion Daily Report %s のNotionページ作成に失敗しました。', $reportDate),
            '',
            sprintf('run_id: %s', $runId),
            sprintf('exception_class: %s', $reportException::class),
            sprintf('error: %s', $reportException->getMessage()),
            sprintf('REPORT_NOTION_DATA_SOURCE_ID: %s', $dataSourceId),
            sprintf('notion_block_count: %d', $blockCount),
            '',
            '通常のmailレポート送信は継続します。',
        ]);

        try {
            $this->mailNotifier->send($subject, $body);
        } catch (Throwable $exception) {
            $this->logger->error('notion_report_failure_mail_failed', [
                'run_id' => $runId,
                'exception_class' => $exception::class,
                'error' => $exception->getMessage(),
            ]);
            return;
        }

        $this->logger->info('notion_report_failure_mail_sent', [
            'run_id' => $runId,
            'subject' => $subject,
            'report_size_bytes' => strlen($body),
        ]);
    }

    private function sendMailReport(string $htmlReport, string $plainReport, DateTimeImmutable $today, string $runId): string
    {
        $skipStatus = $this->notificationSkipStatus(
            'mail',
            $this->mailNotifier,
            'mail_notification_skipped',
            'Mail notification is disabled.',
            'SMTP_HOST, MAIL_FROM, or MAIL_TO is not configured.',
            $runId
        );
        if ($skipStatus !== null) {
            return $skipStatus;
        }

        $subject = sprintf('Notion Daily Report %s', $today->setTimezone($this->timezone)->format('Y-m-d'));
        try {
            $this->mailNotifier->send($subject, $htmlReport, $plainReport, true);
        } catch (Throwable $exception) {
            $this->logger->error('mail_notification_failed', [
                'run_id' => $runId,
                'exception_class' => $exception::class,
                'error' => $exception->getMessage(),
            ]);
            return 'failed';
        }

        $this->logger->info('mail_notification_sent', [
            'run_id' => $runId,
            'subject' => $subject,
            'report_size_bytes' => strlen($plainReport),
        ]);
        return 'sent';
    }

    private function notificationSkipStatus(
        string $feature,
        mixed $notifier,
        string $logMessage,
        string $disabledReason,
        string $notConfiguredReason,
        string $runId
    ): ?string {
        if (!$this->isFeatureEnabled($feature)) {
            $this->logger->info($logMessage, [
                'run_id' => $runId,
                'reason' => $disabledReason,
            ]);
            return 'disabled';
        }

        if ($notifier === null || !$notifier->isConfigured()) {
            $this->logger->info($logMessage, [
                'run_id' => $runId,
                'reason' => $notConfiguredReason,
            ]);
            return 'not_configured';
        }

        return null;
    }

    private function isFeatureEnabled(string $key): bool
    {
        $section = $this->config[$key] ?? [];
        if (!is_array($section) || !array_key_exists('enabled', $section)) {
            return true;
        }

        return $section['enabled'] === true;
    }

    private function durationMs(float $startedAt): int
    {
        return max(0, (int) round((microtime(true) - $startedAt) * 1000));
    }

    /**
     * @param array<int, array<string, mixed>> $items
     * @return array<string, int>
     */
    private function classificationCounts(array $items): array
    {
        $counts = [
            'overdue' => 0,
            'today' => 0,
            'upcoming' => 0,
            'recent_past' => 0,
        ];

        foreach ($items as $item) {
            $classification = (string) ($item['classification'] ?? '');
            if (!array_key_exists($classification, $counts)) {
                $counts[$classification] = 0;
            }

            $counts[$classification]++;
        }

        return $counts;
    }

    /**
     * @param array<string, mixed> $filter
     * @return array<string, mixed>
     */
    private function dateFilterForLog(array $filter): array
    {
        $conditions = $filter['and'] ?? null;
        if (!is_array($conditions)) {
            return [];
        }

        $result = [];
        foreach ($conditions as $condition) {
            if (!is_array($condition)) {
                continue;
            }

            $property = $condition['property'] ?? null;
            if (is_string($property)) {
                $result['property'] = $property;
            }

            $date = $condition['date'] ?? null;
            if (is_array($date)) {
                foreach (['on_or_after', 'on_or_before'] as $key) {
                    if (isset($date[$key]) && is_string($date[$key])) {
                        $result[$key] = $date[$key];
                    }
                }
            }
        }

        return $result;
    }
}
