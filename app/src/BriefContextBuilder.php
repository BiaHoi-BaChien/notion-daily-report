<?php

declare(strict_types=1);

namespace App;

use App\Exception\NotionApiException;
use App\Exception\OpenAIException;
use App\Exception\PropertyExtractionException;
use App\Exception\ResourceBudgetExceededException;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

final class BriefContextBuilder
{
    public function __construct(
        private readonly NotionClientInterface $notion,
        private readonly PropertyExtractor $extractor,
        private readonly DateTimeZone $timezone,
        private readonly Logger $logger
    ) {
    }

    public function load(array $config, array $items, DateTimeImmutable $today, string $runId): array
    {
        $today = $today->setTimezone($this->timezone)->setTime(0, 0);
        $brief = ['meetings' => [], 'meeting_points' => [], 'highlights' => []];
        $source = $config['meeting_notes'] ?? [];
        if (trim((string) ($source['data_source_id'] ?? '')) === '') {
            return $brief;
        }
        $budget = MeetingRunBudget::forProjectTrends();
        try {
            $brief['meetings'] = $this->meetings($source, $items, $today, false, $budget, $runId);
            if ($brief['meetings'] === [] && $budget->skippedMeetings() > 0) {
                $brief['meeting_error'] = '取得不可（議事録が処理上限を超えました）';
            }
        } catch (Throwable $exception) {
            $brief['meeting_error'] = '取得不可';
            $this->logger->error('brief_source_failed', [
                'run_id' => $runId,
                'source' => 'meeting_notes',
                'exception_class' => $exception::class,
            ]);
        }
        return $brief;
    }

    public function loadRecentMeetings(array $config, DateTimeImmutable $today, string $runId): array
    {
        $source = $config['meeting_notes'] ?? [];
        if (trim((string) ($source['data_source_id'] ?? '')) === '') {
            return ['meetings' => [], 'project_trends_error' => '議事録が未設定です。'];
        }
        // The project is specific to each table row, even when the meeting has a single relation.
        unset($source['project_property']);
        $budget = MeetingRunBudget::forProjectTrends();
        $meetings = [];
        try {
            $meetings = $this->meetings($source, [], $today->setTimezone($this->timezone)->setTime(0, 0), true, $budget, $runId);
            $brief = ['meetings' => $meetings];
            if ($budget->skippedMeetings() > 0 || $budget->failedMeetings() > 0) {
                $limited = $budget->skippedMeetings() > 0;
                if ($meetings === []) {
                    $brief['project_trends_error'] = $limited ? '議事録が処理上限を超えました。' : '議事録を取得できませんでした。';
                } else {
                    $brief['project_trends_partial'] = $limited ? 'budget' : 'source';
                }
            }
            return $brief;
        } catch (ResourceBudgetExceededException $exception) {
            $this->logger->error('project_trends_budget_exhausted', [
                'run_id' => $runId, 'resource' => $exception->resource(),
            ]);
            return ['meetings' => [], 'project_trends_error' => '議事録が処理上限を超えました。'];
        } catch (Throwable $exception) {
            $this->logger->error('project_trends_source_failed', ['run_id' => $runId, 'exception_class' => $exception::class]);
            return ['meetings' => [], 'project_trends_error' => '議事録を取得できませんでした。'];
        } finally {
            $this->logger->info('project_trends_fetch_complete', [
                'run_id' => $runId,
                'meeting_count' => count($meetings),
                'project_cache_hits' => 0, // Keep the existing log schema. Project names come from rows.
            ] + $budget->statistics());
        }
    }

    public static function projectTrendsPrompt(array $meetings, DateTimeImmutable $today): string
    {
        $prompt = json_encode([
            'report_date' => $today->format('Y-m-d'),
            'meeting_notes' => array_values(array_map(
                static fn (array $note): array => [
                    'source_id' => $note['source_id'],
                    'date' => $note['date'],
                    'rows' => $note['rows'],
                ],
                array_filter($meetings, static fn (array $note): bool => !empty($note['rows']))
            )),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        MeetingRunBudget::assertPromptWithinLimits($prompt);
        return $prompt;
    }

    private function meetings(
        array $source,
        array $items,
        DateTimeImmutable $today,
        bool $allProjects,
        MeetingRunBudget $budget,
        string $runId
    ): array
    {
        $projectIds = [];
        foreach ($items as $item) {
            if (($item['classification'] ?? '') === 'today'
                && in_array($item['source_name'] ?? '', ['ToDo', 'カレンダー', '各案件のタスク'], true)
            ) {
                array_push($projectIds, ...($item['project_relation_ids'] ?? []));
            }
        }
        $projectIds = array_values(array_unique($projectIds));
        if ($projectIds === [] && !$allProjects) {
            return [];
        }
        // The current date plus the preceding 13 local calendar days.
        $start = $today->setTime(0, 0)->modify('-13 days');
        $end = $today->setTime(0, 0)->modify('+1 day');
        $projectFilters = array_map(static fn (string $id): array => [
            'property' => $source['project_property'], 'relation' => ['contains' => $id],
        ], $projectIds);
        $conditions = [['timestamp' => 'created_time', 'created_time' => ['before' => $end->format(DATE_ATOM)]]];
        if ($allProjects) {
            $conditions[] = ['timestamp' => 'created_time', 'created_time' => ['on_or_after' => $start->format(DATE_ATOM)]];
        } else {
            $conditions[] = count($projectFilters) === 1 ? $projectFilters[0] : ['or' => $projectFilters];
        }
        $pages = $this->notion->queryDataSource(
            $source['data_source_id'],
            [],
            ['and' => $conditions],
            [['timestamp' => 'created_time', 'direction' => 'descending']],
            MeetingRunBudget::MAX_MEETINGS,
            $budget
        );
        $notes = [];
        foreach ($pages as $index => $page) {
            try {
                $budget->consumeMeeting();
                $note = $this->extractor->extract($page, $source);
                if (!$allProjects && array_intersect($projectIds, $note['project_relation_ids']) === []) {
                    continue;
                }
                $sourceDate = $this->sourceDate($note);
                if ($sourceDate['date'] < $start->format('Y-m-d') || $sourceDate['date'] >= $end->format('Y-m-d')) {
                    continue;
                }
                $id = (string) ($note['id'] ?? '');
                if ($id === '') {
                    throw new PropertyExtractionException('Meeting page ID is missing.');
                }
                $rows = MeetingTaskTable::read($this->notion, $id, $budget, $this->timezone);
                if ($rows === []) {
                    continue;
                }
                $meeting = [
                    'source_id' => $id,
                    'title' => $note['title'],
                    'date' => $sourceDate['date'],
                    'date_label' => $sourceDate['label'],
                    'url' => $note['url'],
                    'rows' => $rows,
                ];
                $budget->retainMeeting(json_encode($meeting, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
                $notes[$id] = $meeting;
            } catch (ResourceBudgetExceededException $exception) {
                if (in_array($exception->resource(), ['meeting byte', 'single response byte'], true)) {
                    $budget->recordSkippedMeeting();
                    $this->logger->info('project_trends_meeting_skipped', [
                        'run_id' => $runId, 'page_id' => $id, 'resource' => $exception->resource(),
                    ]);
                    continue;
                }
                if (!$allProjects || $notes === []) {
                    throw $exception;
                }
                $budget->recordSkippedMeeting(count($pages) - $index);
                $this->logger->error('project_trends_budget_exhausted', [
                    'run_id' => $runId, 'resource' => $exception->resource(), 'retained' => count($notes),
                ]);
                break;
            } catch (PropertyExtractionException | NotionApiException $exception) {
                if (!$allProjects) {
                    throw $exception;
                }
                $budget->recordFailedMeeting();
                $this->logger->error('project_trends_meeting_failed', [
                    'run_id' => $runId, 'page_id' => $page['id'] ?? null, 'exception_class' => $exception::class,
                ]);
                // Avoid repeating a transport or rate-limit error across all remaining pages.
                if ($exception instanceof NotionApiException) {
                    break;
                }
            }
        }
        uasort($notes, static fn (array $a, array $b): int => [$b['date'], $b['source_id']] <=> [$a['date'], $a['source_id']]);
        return $notes;
    }

    public function applyProjectTrends(?string $json, array $brief, DateTimeImmutable $today, string $runId): array
    {
        $brief['project_trends'] = [];
        if ($brief['meetings'] === []) {
            return $brief;
        }
        if ($json === null) {
            $brief['project_trends_error'] ??= '要約を取得できませんでした。';
            return $brief;
        }
        try {
            $summary = json_decode($json, false, 32, JSON_THROW_ON_ERROR);
            if (!$summary instanceof \stdClass || !is_array($summary->project_trends ?? null)
                || count($summary->project_trends) > OpenAIClientInterface::MAX_PROJECT_TRENDS
            ) {
                throw new OpenAIException('Invalid project trends structure.');
            }
            $trends = [];
            $invalidCount = 0;
            foreach ($summary->project_trends as $trend) {
                try {
                    $validated = $this->validateProjectTrend($trend, $brief['meetings'], $today);
                    if ($validated !== null) {
                        $trends[$validated['project'] . "\n" . $validated['timing'] . "\n" . $validated['text']] = $validated;
                    }
                } catch (Throwable $exception) {
                    $invalidCount++;
                    $this->logger->error('project_trend_invalid', ['run_id' => $runId, 'reason' => $exception->getMessage()]);
                }
            }
            if ($trends === [] && $invalidCount > 0) {
                $brief['project_trends_error'] = '要約の形式または出典を確認できませんでした。';
            }
            $brief['project_trends'] = array_values($trends);
        } catch (Throwable $exception) {
            $brief['project_trends_error'] = '要約の形式または出典を確認できませんでした。';
            $this->logger->error('project_trends_invalid', ['run_id' => $runId, 'exception_class' => $exception::class]);
        }
        return $brief;
    }

    private function validateProjectTrend(mixed $trend, array $meetings, DateTimeImmutable $today): ?array
    {
        if (!$trend instanceof \stdClass || !is_string($trend->source_id ?? null)
            || !is_int($trend->row_id ?? null) || $trend->row_id < 1 || count(get_object_vars($trend)) !== 2
        ) {
            throw new OpenAIException('Invalid project trend selection.');
        }
        $note = $meetings[$trend->source_id] ?? null;
        $row = $note['rows'][$trend->row_id - 1] ?? null;
        if ($row === null || $row['row_id'] !== $trend->row_id) {
            throw new OpenAIException('Selected task does not exist in its source.');
        }

        $project = $row['project'];
        $task = $row['task'];
        $due = $row['due'];
        foreach ([$project, $task, $due] as $text) {
            if (in_array($text, ['', '—', '-', '未定', '記載なし', '不明', '該当なし'], true)
                || preg_match('/[\r\n<>]|https?:\/\//u', $text) || preg_match_all('/./us', $text) > 180
            ) {
                return null;
            }
        }
        foreach ([$due, $task] as $text) {
            if (preg_match('/^\[x\]/iu', $text)
                || preg_match('/中止|キャンセル|取[り]?消[しす]|取り[止や]め|白紙|延期|実施済|完了済|予定だった|予定[はが]?な[いし]|実施しない/u', $text)
                || self::reportsCompletion($text)
            ) {
                return null;
            }
        }
        $source = DateTimeImmutable::createFromFormat('!Y-m-d', $note['date'], $this->timezone);
        if (!$source || $source->format('Y-m-d') !== $note['date']) {
            throw new OpenAIException('Invalid meeting date.');
        }
        $schedule = ProjectTrendSchedule::fromDueCell($due, $source);
        $reportDate = $today->setTimezone($this->timezone)->format('Y-m-d');
        if ($schedule === null || $schedule['end_date'] < $reportDate) {
            return null;
        }
        if (!ProjectTrendSchedule::onlyPastDeferrals($task, $source, min($reportDate, $schedule['start_date']))) {
            return null;
        }
        return ['project' => $project, 'text' => $task, 'source' => $note] + $schedule;
    }

    private static function reportsCompletion(string $text): bool
    {
        foreach (preg_split('/[。．.!！]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) as $sentence) {
            $sentence = trim($sentence);
            if (preg_match('/(?:済み|(?:完了|終了|実施|納品|リリース|公開|移行|開催|提出)(?:した|しました)|終わった|終わりました)\z/u', $sentence)) {
                return true;
            }
            // 「未完了」 and deadlines such as 「15日までに調査を完了」 describe outstanding work.
            if (preg_match('/(?<!未)完了\z/u', $sentence)
                && !preg_match('/(?:まで|迄|(?:日|週|月|年|午前|午後)中|(?:期限|期間|週|月|年|日)内)に/u', $sentence)
            ) {
                return true;
            }
        }
        return false;
    }

    private function sourceDate(array $note): array
    {
        if (preg_match('/(?<!\d)(\d{4})(?:年|[-\/])(\d{1,2})(?:月|[-\/])(\d{1,2})(?:日|(?!\d))/u', $note['title'], $m) === 1
            && checkdate((int) $m[2], (int) $m[3], (int) $m[1])
        ) {
            $date = sprintf('%04d-%02d-%02d', $m[1], $m[2], $m[3]);
            return ['date' => $date, 'label' => $date];
        }
        if ($note['date'] === null) {
            throw new PropertyExtractionException('Meeting source date is missing.');
        }
        return ['date' => $note['date'], 'label' => '登録日 ' . $note['date']];
    }

    public function applySummary(?string $json, array $brief, string $runId): array
    {
        if ($json === null) {
            if ($brief['meetings'] !== []) {
                $brief['meeting_error'] = '要約不可（AIが無効、未設定、または取得失敗）';
            }
            return $brief;
        }
        try {
            $summary = json_decode($json, false, 32, JSON_THROW_ON_ERROR);
            if (!$summary instanceof \stdClass || !is_array($summary->highlights ?? null)
                || count($summary->highlights) > 2
                || !is_array($summary->meeting_points ?? null) || count($summary->meeting_points) > 2
            ) {
                throw new OpenAIException('Invalid brief summary structure.');
            }
            $highlights = [];
            foreach ($summary->highlights as $text) {
                $text = $this->summaryText($text);
                if (preg_match('/体重|歩数|血圧|脈拍|mmHg|本日期限/u', $text)) {
                    throw new OpenAIException('Summary included an excluded topic.');
                }
                $highlights[] = $text;
            }
            $points = [];
            foreach ($summary->meeting_points as $point) {
                $id = $point->source_id ?? null;
                $kind = $point->kind ?? null;
                if (!$point instanceof \stdClass || !is_string($id) || !isset($brief['meetings'][$id]) || !in_array($kind, ['decision', 'followup'], true)) {
                    throw new OpenAIException('Invalid meeting summary source.');
                }
                $text = $this->summaryText($point->text ?? null);
                if (preg_match('/本日|今日|明日|昨日|未完了/u', $text)) {
                    throw new OpenAIException('Meeting summary has an ambiguous date or completion claim.');
                }
                $points[] = [
                    'text' => ($kind === 'followup' ? '完了確認が必要：' : '決定事項：') . $text,
                    'source' => $brief['meetings'][$id],
                ];
            }
            $brief['highlights'] = array_values(array_unique($highlights));
            $brief['meeting_points'] = $points;
        } catch (Throwable $exception) {
            if ($brief['meetings'] !== []) {
                $brief['meeting_error'] = '要約不可';
            }
            $this->logger->error('brief_summary_invalid', ['run_id' => $runId, 'exception_class' => $exception::class]);
        }
        return $brief;
    }

    private function summaryText(mixed $text): string
    {
        if (!is_string($text) || trim($text) === '' || preg_match('/[\r\n<>]|https?:\/\//u', $text)
            || preg_match_all('/./us', $text) > 180
        ) {
            throw new OpenAIException('Invalid brief summary text.');
        }
        return trim($text);
    }
}
