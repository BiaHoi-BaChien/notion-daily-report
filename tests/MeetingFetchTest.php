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

    private function fetch(array $responses, array $scheduleTitles = []): array
    {
        $this->history = [];
        $mock = new MockHandler(array_map(static fn ($data) => $data instanceof Response ? $data
            : new Response(200, [], json_encode($data, JSON_THROW_ON_ERROR)), $responses));
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($this->history));
        $client = new NotionClient('test', '2026-03-11', 20, new Client(['handler' => $stack]));
        $builder = new BriefContextBuilder($client, new PropertyExtractor($this->tz), $this->tz,
            new Logger($this->log, $this->tz), $scheduleTitles);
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

    public function testFifteenMeetingsNeedNineteenRequestsThenSixteen(): void
    {
        $projects = array_merge(array_fill(0, 9, 'a'), array_fill(0, 5, 'b'), ['c']);
        $first = $second = [$this->listing($projects)];
        foreach ($projects as $index => $project) {
            $first[] = $second[] = $this->markdown("## 議事録\n- 共有内容 " . $index);
            if (in_array($index, [0, 9, 14], true)) {
                $first[] = ['properties' => ['Name' => ['type' => 'title', 'title' => [['plain_text' => '案件' . $project]]]]];
            }
        }
        [$cold, $stats] = $this->fetch($first);
        self::assertCount(15, $cold['meetings']);
        self::assertSame(19, $stats['request_count']);
        self::assertSame(3, $stats['requests']['project']);
        self::assertSame(12, $stats['project_cache_hits']);
        self::assertStringNotContainsString('共有内容', file_get_contents($this->cache) . file_get_contents($this->log));
        self::assertSame(['a', 'b', 'c'], array_keys(json_decode(file_get_contents($this->cache), true)));
        [$warm, $stats] = $this->fetch($second);
        self::assertSame($cold, $warm);
        self::assertSame(16, $stats['request_count']);
        self::assertSame(['list' => 1, 'markdown' => 15, 'blocks' => 0, 'project' => 0, 'database' => 0], $stats['requests']);
        self::assertSame(15, $stats['project_cache_hits']);
        $request = $this->history[1]['request'];
        self::assertSame('GET', $request->getMethod());
        self::assertSame('/v1/pages/note-0/markdown', $request->getUri()->getPath());
        parse_str($request->getUri()->getQuery(), $query);
        self::assertSame('v2', $query['markdown_version']);
        self::assertSame('false', $query['include_transcript']);
        self::assertFalse($this->history[1]['options']['allow_redirects']);
    }

    public function testDecisionAfterMeetingHeadingAppearsInTheReportWithItsMeetingRelativeDate(): void
    {
        $this->today = new DateTimeImmutable('2026-12-13', $this->tz);
        $line = '来週の月曜にスプリントプランニングを行う。';
        [$brief, , $builder] = $this->fetch([
            $this->listing(['a']),
            $this->markdown("## アクション項目\n\n- [ ] 準備する。\n\n## Decisions\n\n- $line"),
        ], ['a' => '案件A']);

        $brief = $builder->applyProjectTrends(json_encode(['project_trends' => [
            ['source_id' => 'note-0', 'evidence' => $line],
        ]], JSON_THROW_ON_ERROR), $brief, $this->today, 'test');

        self::assertCount(1, $brief['project_trends']);
        $trend = $brief['project_trends'][0];
        self::assertSame('案件A', $trend['project']);
        self::assertSame('2026-12-14', $trend['start_date']);
        self::assertSame($brief['meetings']['note-0'], $trend['source']);
        $renderer = new ReportBuilder($this->tz);
        $report = $renderer->renderNotionMarkdown($renderer->renderNotionBlocks(null, [], $this->today, $brief));
        self::assertStringContainsString('12/14｜' . $line, $report);
        self::assertStringNotContainsString('今日以降の予定は見つかりませんでした。', $report);
    }

    public function testMarkdownAndBlockFallbackPreserveTheSameProjectHeadingLevels(): void
    {
        $line = '12月14日にリリース予定。';
        [$brief, , $builder] = $this->fetch([
            $this->listing(['a', 'a']),
            $this->markdown("<h2>別プロジェクト</h2><h3>Decisions</h3><p>$line</p>"),
            ['truncated' => true],
            ['results' => [
                ['id' => 'project', 'type' => 'heading_2', 'heading_2' => ['rich_text' => [['plain_text' => '別プロジェクト']]]],
                ['id' => 'section', 'type' => 'heading_3', 'heading_3' => ['rich_text' => [['plain_text' => 'Decisions']]]],
                ['id' => 'event', 'type' => 'paragraph', 'paragraph' => ['rich_text' => [['plain_text' => $line]]]],
            ]],
        ], ['a' => '案件A']);

        foreach (['note-0', 'note-1'] as $id) {
            self::assertSame("## 別プロジェクト\n### Decisions\n$line", $brief['meetings'][$id]['content']);
        }
        $result = $builder->applyProjectTrends(json_encode(['project_trends' => [
            ['source_id' => 'note-0', 'evidence' => $line],
            ['source_id' => 'note-1', 'evidence' => $line],
        ]], JSON_THROW_ON_ERROR), $brief, $this->today, 'test');
        self::assertSame([], $result['project_trends']);
        self::assertArrayNotHasKey('project_trends_error', $result);
    }

    public function testNewScheduleTitleOverridesCacheAndExpiredOrDamagedEntriesAreIgnored(): void
    {
        file_put_contents($this->cache, json_encode([
            'a' => ['name' => 'Old', 'expires' => time() + 100],
            'b' => ['name' => 'Expired', 'expires' => time() - 1],
        ]));
        [$brief, $stats] = $this->fetch([$this->listing(['a', 'b']), $this->markdown('内容A'), $this->markdown('内容B'),
            ['properties' => ['Name' => ['type' => 'title', 'title' => [['plain_text' => 'New B']]]]],
        ], ['a' => 'New A']);
        self::assertSame(1, $stats['requests']['project']);
        self::assertSame('New A', $brief['meetings']['note-0']['sole_project']);
        $cached = new ProjectNameCache($this->cache);
        self::assertSame('New A', $cached->get('a'));
        self::assertSame('New B', $cached->get('b'));
        file_put_contents($this->cache, '{invalid');
        self::assertNull((new ProjectNameCache($this->cache))->get('a'));
    }

    public function testIncompleteMarkdownIsReplacedWithBlocksOnlyForAffectedPages(): void
    {
        $list = [$this->listing([null, null, null, null, null]), $this->markdown('完全')];
        foreach ([['truncated' => true], ['unknown_block_ids' => ['unread']], ['warnings' => [['code' => 'unsupported_tag']]],
            ['markdown' => '<unknown url="private" />']] as $partial) {
            $list[] = $partial + $this->markdown('途中');
            $list[] = ['results' => [['id' => 'row', 'type' => 'paragraph', 'paragraph' => ['rich_text' => [['plain_text' => '復元']]]]]];
        }
        [$brief, $stats] = $this->fetch($list);
        self::assertSame(5, $stats['requests']['markdown']);
        self::assertSame(4, $stats['requests']['blocks']);
        self::assertCount(5, $brief['meetings']);
        self::assertArrayNotHasKey('project_trends_partial', $brief);
        self::assertSame('完全', $brief['meetings']['note-0']['content']);
        self::assertSame('復元', $brief['meetings']['note-1']['content']);
        self::assertStringNotContainsString('途中', BriefContextBuilder::projectTrendsPrompt($brief['meetings'], $this->today));
    }

    public function testRequestCapDuringFallbackPreservesCompletedNotesAndWarnsAcrossChannels(): void
    {
        $line = '案件Aは12月15日に納品予定。';
        $responses = [$this->listing([null, null, null]), $this->markdown($line), ['truncated' => true]];
        for ($i = 0; $i < 61; $i++) {
            $responses[] = ['results' => [['id' => 'p' . $i, 'type' => 'paragraph', 'paragraph' => ['rich_text' => [['plain_text' => '不完全']]]]],
                'has_more' => true, 'next_cursor' => 'cursor-' . $i];
        }
        [$brief, $stats, $builder] = $this->fetch($responses);
        self::assertSame(64, $stats['request_count']);
        self::assertSame(61, $stats['requests']['blocks']);
        self::assertSame(['note-0'], array_keys($brief['meetings']));
        self::assertSame('budget', $brief['project_trends_partial']);
        self::assertSame(2, $stats['skipped_meetings']);
        self::assertStringContainsString('project_trends_budget_exhausted', file_get_contents($this->log));
        $brief = $builder->applyProjectTrends(json_encode(['project_trends' => [
            ['source_id' => 'note-0', 'evidence' => $line],
        ]]), $brief, $this->today, 'test');
        $renderer = new ReportBuilder($this->tz);
        $reports = [$renderer->renderNotionMarkdown($renderer->renderNotionBlocks(null, [], $this->today, $brief))];
        foreach ([ReportBuilder::FORMAT_TEXT, ReportBuilder::FORMAT_HTML, ReportBuilder::FORMAT_SLACK] as $format) {
            $reports[] = $renderer->renderSchedule([], $this->today, $format, $brief);
        }
        foreach ($reports as $report) {
            self::assertStringContainsString($line, $report);
            self::assertStringContainsString('処理上限', $report);
            self::assertStringNotContainsString('不完全', $report);
        }
    }

    public function testUnavailableFallbackDoesNotDiscardOtherNotesOrUseTruncatedText(): void
    {
        [$brief, $stats] = $this->fetch([
            $this->listing([null, null]),
            ['markdown' => '不完全', 'truncated' => true],
            ['results' => [['id' => 'u', 'type' => 'unsupported']]],
            $this->markdown('完全な本文'),
        ]);
        self::assertSame(1, $stats['failed_meetings']);
        self::assertSame('source', $brief['project_trends_partial']);
        self::assertSame(['note-1'], array_keys($brief['meetings']));
    }

    public function testNoCompletedMeetingWhenTheFirstPageExceedsTheLimit(): void
    {
        [$brief, $stats] = $this->fetch([$this->listing(['a']), $this->markdown(str_repeat('a', 16001))]);
        self::assertSame([], $brief['meetings']);
        self::assertSame(2, $stats['request_count']);
        self::assertSame(1, $stats['skipped_meetings']);
        self::assertSame('議事録が処理上限を超えました。', $brief['project_trends_error']);
    }

    public function testRateLimitStopsReadsWithoutRequestingTheSameContentAgain(): void
    {
        [$brief, $stats] = $this->fetch([
            $this->listing([null, null, null]),
            $this->markdown('有効な本文'),
            new Response(429, [], '{}'),
        ]);
        self::assertSame(['note-0'], array_keys($brief['meetings']));
        self::assertSame('source', $brief['project_trends_partial']);
        self::assertSame(3, $stats['request_count']);
        self::assertSame(0, $stats['requests']['blocks']);
    }

    public function testUnreadableProjectIsNotPersistedAndNextRunCanResolveIt(): void
    {
        $responses = [$this->listing(['p']), $this->markdown('本文')];
        [$first] = $this->fetch([...$responses, new Response(404, [], '{}')]);
        self::assertNull($first['meetings']['note-0']['sole_project']);
        [$next, $stats] = $this->fetch([...$responses,
            ['properties' => ['Name' => ['type' => 'title', 'title' => [['plain_text' => '案件P']]]]],
        ]);
        self::assertSame(1, $stats['requests']['project']);
        self::assertSame('案件P', $next['meetings']['note-0']['sole_project']);
    }

    public function testRawLinksDoNotTriggerBlockRequestsOrExposeTheTarget(): void
    {
        [$brief, $stats] = $this->fetch([$this->listing([null]),
            $this->markdown("資料 <https://example.com/private>\n- https://example.com/private\n- 明日15:00に納品予定。"),
        ]);
        self::assertSame(0, $stats['requests']['blocks']);
        self::assertSame("資料 <URL>\n<URL>\n明日15:00に納品予定。", $brief['meetings']['note-0']['content']);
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
