<?php

declare(strict_types=1);

namespace Tests;

use App\BriefContextBuilder;
use App\Logger;
use App\MeetingMarkdown;
use App\MeetingRunBudget;
use App\NotionClient;
use App\ProjectNameCache;
use App\PropertyExtractor;
use App\ReportBuilder;
use DateTimeImmutable;
use DateTimeZone;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

final class MeetingFetchTest extends TestCase
{
    private string $cache;
    private string $log;
    private DateTimeZone $tz;
    private DateTimeImmutable $today;
    private array $history = [];

    protected function setUp(): void
    {
        $this->cache = tempnam(sys_get_temp_dir(), 'project-names-');
        $this->log = tempnam(sys_get_temp_dir(), 'fetch-log-');
        $this->tz = new DateTimeZone('Asia/Ho_Chi_Minh');
        $this->today = new DateTimeImmutable('2026-12-12', $this->tz);
    }

    protected function tearDown(): void
    {
        unlink($this->cache);
        unlink($this->log);
    }

    private function listing(array $projects): array
    {
        $pages = [];
        foreach ($projects as $i => $project) {
            $pages[] = ['id' => 'note-' . $i, 'properties' => [
                'Name' => ['type' => 'title', 'title' => [['plain_text' => '定例会']]],
                'Created' => ['type' => 'created_time', 'created_time' => '2026-12-11T01:00:00Z'],
                'Project' => ['type' => 'relation', 'relation' => $project === null ? [] : [['id' => $project]]],
            ]];
        }
        return ['results' => $pages, 'has_more' => false];
    }

    private function markdown(string $text): array
    {
        return ['markdown' => $text, 'truncated' => false, 'unknown_block_ids' => []];
    }

    private function table(string $task, string $due = '12月15日', string $project = '案件A'): array
    {
        [$heading, $table, $header, $row] = MeetingTableFixture::blocks([[$due, $project, $task, '担当者']]);
        return [['results' => [$heading, $table]], ['results' => [$header, $row]]];
    }

    private function fetch(array $responses): array
    {
        $this->history = [];
        $mock = new MockHandler(array_map(static fn ($data) => $data instanceof Response ? $data
            : new Response(200, [], json_encode($data, JSON_THROW_ON_ERROR)), $responses));
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($this->history));
        $client = new NotionClient('test', '2026-03-11', 20, new Client(['handler' => $stack]));
        $builder = new BriefContextBuilder($client, new PropertyExtractor($this->tz), $this->tz,
            new Logger($this->log, $this->tz));
        $brief = $builder->loadRecentMeetings(['meeting_notes' => [
            'data_source_id' => 'notes', 'name' => '議事録', 'role' => '案件動向',
            'date_property' => 'Created', 'title_property' => 'Name', 'project_property' => 'Project',
            'project_cache_path' => $this->cache,
        ]], $this->today, 'test');
        $log = file($this->log);
        $event = json_decode(end($log), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('project_trends_fetch_complete', $event['message']);
        self::assertSame(count($this->history), $event['context']['request_count']);
        return [$brief, $event['context'], $builder];
    }

    public function testFifteenMeetingsNeedOnlyListingAndTwoBlockRequestsEach(): void
    {
        $projects = array_merge(array_fill(0, 9, 'a'), array_fill(0, 5, 'b'), ['c']);
        $responses = [$this->listing($projects)];
        foreach ($projects as $index => $project) {
            array_push($responses, ...$this->table('共有内容 ' . $index, '12月15日', '案件' . $project));
        }
        [$brief, $stats] = $this->fetch($responses);
        self::assertCount(15, $brief['meetings']);
        self::assertSame(31, $stats['request_count']);
        self::assertSame(['list' => 1, 'markdown' => 0, 'blocks' => 30, 'project' => 0, 'database' => 0], $stats['requests']);
        self::assertSame(0, $stats['project_cache_hits']);
        self::assertSame('', file_get_contents($this->cache));
        self::assertStringNotContainsString('共有内容', file_get_contents($this->log));
        self::assertSame('GET', $this->history[1]['request']->getMethod());
        self::assertSame('/v1/blocks/note-0/children', $this->history[1]['request']->getUri()->getPath());
        self::assertSame('/v1/blocks/table/children', $this->history[2]['request']->getUri()->getPath());
        self::assertFalse($this->history[1]['options']['allow_redirects']);
    }

    public function testOnlyTaskTableAfterDecisionsIsReportedWithItsMeetingRelativeDate(): void
    {
        $this->today = new DateTimeImmutable('2026-12-13', $this->tz);
        $task = 'スプリントプランニングを行う。';
        $decisions = [
            ['id' => 'section', 'type' => 'heading_2', 'heading_2' => ['rich_text' => [['plain_text' => 'Decisions']]]],
            ['id' => 'event', 'type' => 'paragraph', 'paragraph' => ['rich_text' => [['plain_text' => '12月14日にリリース予定。']]]],
        ];
        [$root, $rows] = $this->table($task, '来週の月曜');
        [$brief, $stats, $builder] = $this->fetch([
            $this->listing(['a', 'a']),
            ['results' => $decisions],
            ['results' => [...$decisions, ...$root['results']]],
            $rows,
        ]);
        self::assertSame(['note-1'], array_keys($brief['meetings']));
        self::assertSame(4, $stats['request_count']);
        self::assertSame(0, $stats['skipped_meetings']);
        self::assertArrayNotHasKey('project_trends_partial', $brief);
        self::assertStringNotContainsString('リリース', BriefContextBuilder::projectTrendsPrompt($brief['meetings'], $this->today));

        $brief = $builder->applyProjectTrends(json_encode(['project_trends' => [
            ['source_id' => 'note-1', 'row_id' => 1],
        ]], JSON_THROW_ON_ERROR), $brief, $this->today, 'test');

        self::assertCount(1, $brief['project_trends']);
        $trend = $brief['project_trends'][0];
        self::assertSame('案件A', $trend['project']);
        self::assertSame('2026-12-14', $trend['start_date']);
        self::assertSame($brief['meetings']['note-1'], $trend['source']);
        $renderer = new ReportBuilder($this->tz);
        $report = $renderer->renderNotionMarkdown($renderer->renderNotionBlocks(null, [], $this->today, $brief));
        self::assertStringContainsString('12/14｜' . $task, $report);
        self::assertStringNotContainsString('リリース', $report);
    }

    public function testProjectCacheIgnoresExpiredAndDamagedEntries(): void
    {
        file_put_contents($this->cache, json_encode([
            'a' => ['name' => 'Old', 'expires' => time() + 100],
            'b' => ['name' => 'Expired', 'expires' => time() - 1],
        ]));
        $cached = new ProjectNameCache($this->cache);
        self::assertSame('Old', $cached->get('a'));
        self::assertNull($cached->get('b'));
        $cached->put('a', 'New A');
        self::assertTrue($cached->save());
        self::assertSame('New A', (new ProjectNameCache($this->cache))->get('a'));
        file_put_contents($this->cache, '{invalid');
        self::assertNull((new ProjectNameCache($this->cache))->get('a'));
    }

    public function testRequestCapDuringTablePaginationPreservesCompletedNotesAndWarnsAcrossChannels(): void
    {
        $task = '納品予定。';
        [$root, $rows] = $this->table('不完全');
        $responses = [$this->listing([null, null, null]), ...$this->table($task), $root];
        for ($i = 0; $i < 60; $i++) {
            $responses[] = ['results' => $i === 0 ? $rows['results'] : [],
                'has_more' => true, 'next_cursor' => 'cursor-' . $i];
        }
        [$brief, $stats, $builder] = $this->fetch($responses);
        self::assertSame(64, $stats['request_count']);
        self::assertSame(63, $stats['requests']['blocks']);
        self::assertSame(['note-0'], array_keys($brief['meetings']));
        self::assertSame('budget', $brief['project_trends_partial']);
        self::assertSame(2, $stats['skipped_meetings']);
        self::assertStringContainsString('project_trends_budget_exhausted', file_get_contents($this->log));
        self::assertStringNotContainsString('不完全', BriefContextBuilder::projectTrendsPrompt($brief['meetings'], $this->today));
        $brief = $builder->applyProjectTrends(json_encode(['project_trends' => [
            ['source_id' => 'note-0', 'row_id' => 1],
        ]]), $brief, $this->today, 'test');
        $renderer = new ReportBuilder($this->tz);
        $reports = [$renderer->renderNotionMarkdown($renderer->renderNotionBlocks(null, [], $this->today, $brief))];
        foreach ([ReportBuilder::FORMAT_TEXT, ReportBuilder::FORMAT_HTML, ReportBuilder::FORMAT_SLACK] as $format) {
            $reports[] = $renderer->renderSchedule([], $this->today, $format, $brief);
        }
        foreach ($reports as $report) {
            self::assertStringContainsString($task, $report);
            self::assertStringContainsString('処理上限', $report);
            self::assertStringNotContainsString('不完全', $report);
        }
    }

    public function testInvalidMeetingPropertiesDoNotDiscardOtherTables(): void
    {
        $listing = $this->listing([null, null]);
        unset($listing['results'][0]['properties']['Created']);
        [$brief, $stats] = $this->fetch([$listing, ...$this->table('完全なタスク')]);
        self::assertSame(1, $stats['failed_meetings']);
        self::assertSame('source', $brief['project_trends_partial']);
        self::assertSame(['note-1'], array_keys($brief['meetings']));
        self::assertSame('/v1/blocks/note-1/children', $this->history[1]['request']->getUri()->getPath());
    }

    public function testNoCompletedMeetingWhenTheFirstTableExceedsTheLimit(): void
    {
        [$brief, $stats] = $this->fetch([$this->listing(['a']), ...$this->table(str_repeat('a', 16001))]);
        self::assertSame([], $brief['meetings']);
        self::assertSame(3, $stats['request_count']);
        self::assertSame(1, $stats['skipped_meetings']);
        self::assertSame('議事録が処理上限を超えました。', $brief['project_trends_error']);
    }

    public function testRateLimitStopsReadsWithoutRequestingTheSameContentAgain(): void
    {
        [$brief, $stats] = $this->fetch([
            $this->listing([null, null, null]),
            ...$this->table('有効なタスク'),
            new Response(429, [], '{}'),
        ]);
        self::assertSame(['note-0'], array_keys($brief['meetings']));
        self::assertSame('source', $brief['project_trends_partial']);
        self::assertSame(4, $stats['request_count']);
        self::assertSame(3, $stats['requests']['blocks']);
        self::assertSame('/v1/blocks/note-1/children', $this->history[3]['request']->getUri()->getPath());
    }

    public function testTaskTableDoesNotSendRawUrlsOrRichTextLinkTargets(): void
    {
        [$heading, $table, $header, $row] = MeetingTableFixture::blocks([[
            '明日', '案件A',
            [['plain_text' => '資料', 'href' => 'https://example.com/hidden'],
             ['plain_text' => 'を共有 https://example.'], ['plain_text' => 'com/private']],
            '田中 HTTP://example.com/profile',
        ]]);
        [$brief] = $this->fetch([
            $this->listing(['a']), ['results' => [$heading, $table]], ['results' => [$header, $row]],
        ]);
        $prompt = BriefContextBuilder::projectTrendsPrompt($brief['meetings'], $this->today);
        self::assertStringNotContainsString('example.com', $prompt);
        self::assertStringContainsString('資料を共有 <URL>', $prompt);
        self::assertStringContainsString('田中 <URL>', $prompt);
    }

    public function testMarkdownHidesRawLinkTargets(): void
    {
        $text = "資料 <https://example.com/private>\n- https://example.com/private\n- 明日15:00に納品予定。";
        self::assertSame("資料 <URL>\n<URL>\n明日15:00に納品予定。",
            MeetingMarkdown::content($this->markdown($text), new MeetingRunBudget()));
    }

    public function testMarkdownPreservesEvidenceAndMarksCompletedContinuations(): void
    {
        $text = <<<'MD'
<toggle heading="h2">
**案件A**

- [x] 済み\
  明日10:00に納品予定。
- [ ] [資料](https://example.com/view)を明日提出予定。
<todo checked="true" color="blue">
準備
明日打ち合わせ予定。
</todo>
<page url="https://example.com/other">子ページ</page>
</toggle>
MD;
        self::assertSame("案件A\n[x] 済み\n[x] 明日10:00に納品予定。\n[ ] 資料を明日提出予定。\n[x] 準備\n[x] 明日打ち合わせ予定。",
            MeetingMarkdown::content($this->markdown($text), new MeetingRunBudget()));
    }
}
