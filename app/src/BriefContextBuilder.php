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
    private const MEETING_SECTION_TITLES = [
        'meeting notes', 'decisions', 'action items', 'summary', 'open questions', 'next steps',
        '議事録', '決定事項', 'アクション項目', 'アクションアイテム', '要約', '概要', '未解決事項', '次のステップ', '今後の予定',
    ];

    private ProjectNameCache $projectNames;
    private array $unresolvedProjects = [];
    private int $cacheHits = 0;

    public function __construct(
        private readonly NotionClientInterface $notion,
        private readonly PropertyExtractor $extractor,
        private readonly DateTimeZone $timezone,
        private readonly Logger $logger,
        private readonly array $scheduleTitles = []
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
        $budget = MeetingRunBudget::forProjectTrends();
        $this->projectNames = new ProjectNameCache($source['project_cache_path'] ?? null);
        $this->unresolvedProjects = [];
        $this->cacheHits = 0;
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
            if (!$this->projectNames->save()) {
                $this->logger->error('project_trends_cache_write_failed', ['run_id' => $runId]);
            }
            $this->logger->info('project_trends_fetch_complete', [
                'run_id' => $runId,
                'meeting_count' => count($meetings),
                'project_cache_hits' => $this->cacheHits,
            ] + $budget->statistics());
        }
    }

    public static function projectTrendsPrompt(array $meetings, DateTimeImmutable $today): string
    {
        $prompt = json_encode([
            'report_date' => $today->format('Y-m-d'),
            'meeting_notes' => array_values(array_map(
                static fn (array $note): array => array_diff_key($note, ['url' => true]),
                $meetings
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
                $content = $allProjects
                    ? $this->recentMeetingContent($id, $budget, $runId)
                    : $this->meetingContent($id, false, $budget);
                if ($content === '') {
                    continue;
                }
                $meeting = [
                    'source_id' => $id,
                    'title' => $note['title'],
                    'date' => $sourceDate['date'],
                    'date_label' => $sourceDate['label'],
                    'url' => $note['url'],
                    'content' => $content,
                ];
                if ($allProjects) {
                    $property = $page['properties'][$source['project_property'] ?? ''] ?? [];
                    $meeting += $this->meetingProjects($note, is_array($property) ? $property : [], $budget);
                }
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

    private function recentMeetingContent(string $id, MeetingRunBudget $budget, string $runId): string
    {
        $page = $this->notion->retrievePageMarkdown($id, $budget);
        try {
            return MeetingMarkdown::content($page, $budget);
        } catch (PropertyExtractionException $exception) {
            $this->logger->info('project_trends_markdown_fallback', [
                'run_id' => $runId, 'page_id' => $id, 'reason' => $exception->getMessage(),
            ]);
            return $this->meetingContent($id, true, $budget);
        }
    }

    private function meetingContent(string $id, bool $forProjectTrends, MeetingRunBudget $budget): string
    {
        $lines = [];
        $contentBytes = 0;
        foreach ($this->notion->retrieveBlockChildren($id, $budget) as $block) {
            $budget->assertActive();
            $type = $block['type'] ?? '';
            if ($type === 'unsupported') {
                throw new PropertyExtractionException('Unsupported meeting content.');
            }
            $content = $block[$type] ?? [];
            $cells = $type === 'table_row' ? ($content['cells'] ?? []) : [$content['rich_text'] ?? []];
            $text = implode(' | ', array_map(static fn (array $chunks): string =>
                implode('', array_map(static fn (array $chunk): string =>
                    (string) ($chunk['plain_text'] ?? $chunk['text']['content'] ?? ''), $chunks
                )), $cells
            ));
            if ($text !== '') {
                $prefix = $type === 'to_do' ? (($content['checked'] ?? false) ? '[x] ' : '[ ] ') : '';
                if ($forProjectTrends && preg_match('/^heading_([1-3])$/', $type, $heading)) {
                    $prefix = str_repeat('#', (int) $heading[1]) . ' ';
                }
                if ($forProjectTrends && $prefix === '[x] ') {
                    $text = preg_replace('/\R/u', "\n[x] ", $text);
                }
                $line = $prefix . $text;
                $contentBytes += strlen($line) + ($lines === [] ? 0 : 1);
                $budget->assertMeetingBytes($contentBytes);
                $lines[] = $line;
            }
        }
        return implode("\n", $lines);
    }

    private function meetingProjects(array $note, array $property, MeetingRunBudget $budget): array
    {
        $type = $property['type'] ?? '';
        $names = [];
        $single = false;
        if ($type === 'relation' && is_array($property['relation'] ?? null)) {
            $names = $this->relatedProjectNames($note['project_relation_ids'], $budget);
            // The API may include only the first page of relations, or a title may be unreadable.
            $single = count($property['relation']) === 1 && ($property['has_more'] ?? false) === false;
        } elseif ($type === 'multi_select' && is_array($property['multi_select'] ?? null)) {
            foreach ($property['multi_select'] as $option) {
                $name = $option['name'] ?? null;
                if (is_string($name) && trim($name) !== '') {
                    $names[] = trim($name);
                }
            }
            $single = count($property['multi_select']) === 1;
        } elseif ($note['project'] !== null) {
            $names[] = $note['project'];
            $single = in_array($type, ['select', 'status'], true);
        }
        return [
            'projects' => array_values(array_unique($names)),
            'sole_project' => $single && count($names) === 1 ? $names[0] : null,
        ];
    }

    private function relatedProjectNames(array $relationIds, MeetingRunBudget $budget): array
    {
        $names = [];
        foreach ($relationIds as $id) {
            if (isset($this->unresolvedProjects[$id])) {
                continue;
            }
            if (isset($this->scheduleTitles[$id])) {
                $this->projectNames->put($id, $this->scheduleTitles[$id]);
            }
            $cached = $this->projectNames->get($id);
            if ($cached !== null) {
                $this->cacheHits++;
                $names[] = $cached;
                continue;
            }
            try {
                $page = $this->notion->retrievePage($id, $budget);
            } catch (ResourceBudgetExceededException $exception) {
                throw $exception;
            } catch (Throwable $exception) {
                $this->unresolvedProjects[$id] = true;
                $this->logger->error('project_trends_project_failed', ['page_id' => $id, 'exception_class' => $exception::class]);
                continue;
            }
            foreach ($page['properties'] ?? [] as $property) {
                if (($property['type'] ?? '') === 'title') {
                    $title = trim(implode('', array_map(static fn (array $chunk): string => (string) ($chunk['plain_text'] ?? $chunk['text']['content'] ?? ''), $property['title'] ?? [])));
                    if ($title !== '') {
                        $this->projectNames->put($id, $title);
                        $names[] = $title;
                        continue 2;
                    }
                }
            }
            $this->unresolvedProjects[$id] = true;
        }
        return $names;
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
            if (!$summary instanceof \stdClass || !is_array($summary->project_trends ?? null) || count($summary->project_trends) > 5) {
                throw new OpenAIException('Invalid project trends structure.');
            }
            $trends = [];
            $invalidCount = 0;
            foreach ($summary->project_trends as $trend) {
                try {
                    $validated = $this->validateProjectTrend($trend, $brief['meetings'], $today);
                    if ($validated !== null) {
                        $trends[$validated['project'] . '\n' . $validated['timing'] . '\n' . $validated['text']] = $validated;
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
            || !isset($meetings[$trend->source_id]) || count(get_object_vars($trend)) !== 2
        ) {
            throw new OpenAIException('Invalid project trend selection.');
        }
        $note = $meetings[$trend->source_id];
        $evidence = $this->summaryText($trend->evidence ?? null);
        $lines = array_map('trim', preg_split('/\R/u', $note['content']));
        $positions = array_keys($lines, $evidence, true);
        if ($positions === []) {
            throw new OpenAIException('Selected line does not exist in its source.');
        }
        // A repeated line can occur under different project headings in the same note.
        if (count($positions) !== 1) {
            return null;
        }
        $line = $lines[$positions[0]];
        if (preg_match('/^\[x\]|[。！？!?]\s*\S|[;；|｜]/iu', $line)
            || preg_match('/中止|キャンセル|取[り]?消[しす]|取り[止や]め|見送[りるっ]|白紙|延期|実施済|完了済|予定だった|予定[はが]?な[いし]|実施しない/u', $line)
            || preg_match('/(?:完了|済み|(?:完了|終了|実施|納品|リリース|公開|移行|開催|提出)(?:した|しました)|終わった|終わりました)[。！]?\z/u', $line)
        ) {
            return null;
        }

        $project = $this->trendProject($lines, $positions[0], $note);
        if ($project === null) {
            return null;
        }
        $source = DateTimeImmutable::createFromFormat('!Y-m-d', $note['date'], $this->timezone);
        if (!$source || $source->format('Y-m-d') !== $note['date']) {
            throw new OpenAIException('Invalid meeting date.');
        }
        $schedule = ProjectTrendSchedule::fromEvidence($line, $source);
        if ($schedule === null || $schedule['end_date'] < $today->setTimezone($this->timezone)->format('Y-m-d')) {
            return null;
        }
        return ['project' => $project, 'text' => $line, 'source' => $note] + $schedule;
    }

    private function trendProject(array $lines, int $position, array $note): ?string
    {
        $body = preg_replace('/^(?:\[\s*\]|[-*・])\s*/u', '', $lines[$position]);
        $projects = $note['projects'] ?? [];
        $mentioned = array_values(array_filter($projects, static fn (string $name): bool => str_contains($body, $name)));
        if (count($mentioned) > 1) {
            return null;
        }
        $name = $mentioned[0] ?? null;
        if ($name !== null) {
            $literal = preg_quote($name, '/');
            if (preg_match('/^(?:【' . $literal . '】|' . $literal . '\s*(?:では|は|が|[：:]))/u', $body, $label)) {
                return str_contains(substr($body, strlen($label[0])), '案件') ? null : $name;
            }
        }
        // Without project metadata, accept identifiers such as 案件A, not arbitrary sentence subjects.
        $identifier = '案件[A-Za-z0-9Ａ-Ｚａ-ｚ０-９_-]+';
        if (preg_match('/^(?:【(' . $identifier . ')】|(' . $identifier . ')\s*(?:では|は|が|[：:]))/u', $body, $label)) {
            $explicit = $label[1] !== '' ? $label[1] : $label[2];
            return $projects === [] && substr_count($body, '案件') === 1 ? $explicit : null;
        }
        // A colon introduces an explicit label in any script. A clock such as 明日15:00 has no label.
        $withoutClocks = preg_replace('/[0-9０-９]{1,2}[：:][0-9０-９]{2}(?![\p{N}年月日])/u', '', $body);
        if (str_contains($body, '案件') || preg_match('/^(?:【|[^、。，,！？!?;；:：]+[：:])/u', $withoutClocks)
            || preg_match('/^(?:[A-Za-z][\w-]*|[\p{Katakana}ー]+)\s*(?:では|は|が)/u', $body)
        ) {
            return null;
        }
        $context = $note['sole_project'] ?? null;
        $previous = $lines[$position - 1] ?? '';
        if (self::isMeetingSectionHeading($previous)) {
            if ($context === null) {
                return null;
            }
            $previous = self::parentProjectHeading($lines, $position - 1);
        }
        foreach ($projects as $name) {
            if (in_array($previous, [$name, '【' . $name . '】', $name . '：', $name . ':'], true)
                || preg_match('/^#{1,6}\s+' . preg_quote($name, '/') . '$/u', $previous)
            ) {
                return $mentioned === [] || $mentioned[0] === $name ? $name : null;
            }
        }
        if (preg_match('/^(?:#{1,6}\s+|【|.*[：:]$|' . $identifier . '$)/u', $previous)) {
            return null;
        }
        return $mentioned === [] || $mentioned[0] === $context ? $context : null;
    }

    private static function isMeetingSectionHeading(string $heading): bool
    {
        // Match the entire title so a project qualifier still prevents implicit attribution.
        $title = preg_replace('/^#{1,6}\h+|\h*[：:]$/u', '', $heading);
        $title = preg_replace('/^【(.+)】$/u', '$1', $title);
        return in_array(strtolower($title), self::MEETING_SECTION_TITLES, true);
    }

    private static function parentProjectHeading(array $lines, int $section): string
    {
        // Only enclosing headings apply. A previous sibling belongs to a different section.
        $level = strspn($lines[$section], '#') ?: 7;
        for ($i = $section - 1; $i >= 0 && $level > 1; --$i) {
            if (!preg_match('/^(#{1,6})\h+/u', $lines[$i], $match) || strlen($match[1]) >= $level) {
                continue;
            }
            if (!self::isMeetingSectionHeading($lines[$i])) {
                return $lines[$i];
            }
            $level = strlen($match[1]);
        }
        return '';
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
