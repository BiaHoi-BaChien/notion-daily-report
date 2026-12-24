<?php

declare(strict_types=1);

namespace Tests;

use App\BriefContextBuilder;
use App\Logger;
use App\MeetingRunBudget;
use App\NotionClientInterface;
use App\PropertyExtractor;
use App\ReportBuilder;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class BriefContextBuilderTest extends TestCase
{
    private function builder(NotionClientInterface $notion): BriefContextBuilder
    {
        $tz = new DateTimeZone('Asia/Ho_Chi_Minh');
        return new BriefContextBuilder($notion, new PropertyExtractor($tz), $tz, new Logger(sys_get_temp_dir() . '/brief-test.log', $tz));
    }

    private function today(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-09-11', new DateTimeZone('Asia/Ho_Chi_Minh'));
    }

    private function config(): array
    {
        return [
            'meeting_notes' => ['name' => '議事録', 'role' => '案件確認', 'data_source_id' => 'meetings', 'title_property' => 'Name', 'date_property' => 'Created', 'project_property' => '関連Project'],
        ];
    }

    private function page(string $id, string $title, string $project = 'project-a'): array
    {
        return ['id' => $id, 'url' => 'https://www.notion.so/' . $id, 'properties' => [
            'Name' => ['type' => 'title', 'title' => [['plain_text' => $title]]],
            'Created' => ['type' => 'created_time', 'created_time' => '2026-09-10T00:00:00Z'],
            '関連Project' => ['type' => 'relation', 'relation' => $project === '' ? [] : [['id' => $project]]],
        ]];
    }

    private function todayItems(): array
    {
        return [['classification' => 'today', 'source_name' => 'ToDo', 'project_relation_ids' => ['project-a']]];
    }

    public function testIgnoresLegacyReadingConfig(): void
    {
        $notion = $this->createMock(NotionClientInterface::class);
        $notion->expects(self::never())->method('queryDataSource');
        $brief = $this->builder($notion)->load([
            'reading' => ['data_source_id' => 'books', 'status_property' => 'Status'],
        ], [], $this->today(), 'test');
        self::assertSame(['meetings' => [], 'meeting_points' => [], 'highlights' => []], $brief);
    }

    public function testMeetingsMatchProjectsAndFourteenLocalDaysAndKeepOnlyTaskTables(): void
    {
        $notion = $this->createMock(NotionClientInterface::class);
        $notion->expects(self::once())->method('queryDataSource')->with('meetings', [], self::callback(function (array $filter): bool {
            self::assertSame('2026-09-12T00:00:00+07:00', $filter['and'][0]['created_time']['before']);
            self::assertSame('project-a', $filter['and'][1]['relation']['contains']);
            return true;
        }), [['timestamp' => 'created_time', 'direction' => 'descending']], MeetingRunBudget::MAX_MEETINGS, self::isInstanceOf(MeetingRunBudget::class))->willReturn([
            $this->page('boundary', '朝会（2026年8月29日）'),
            $this->page('old', '2026年8月28日 朝会'),
            $this->page('future', '2026/09/12 朝会'),
            $this->page('wrong', '2026-09-10 別案件', project: 'other'),
            $this->page('unset', '2026-09-10 未設定', project: ''),
            $this->page('latest', '2026/09/11 朝会'),
            $this->page('fallback', '日付なしの会議'),
        ]);
        $read = [];
        $notion->method('retrieveBlockChildren')->willReturnCallback(static function (string $id, MeetingRunBudget $budget) use (&$read): array {
            $read[] = $id;
            return MeetingTableFixture::blocks([['9/15', '案件A', 'レビューする', '担当者']]);
        });
        $brief = $this->builder($notion)->load(['meeting_notes' => $this->config()['meeting_notes']], $this->todayItems(), $this->today(), 'test');
        self::assertSame(['latest', 'fallback', 'boundary'], array_keys($brief['meetings']));
        self::assertSame(['boundary', 'latest', 'fallback'], $read);
        self::assertSame('レビューする', $brief['meetings']['latest']['rows'][0]['task']);
        self::assertSame('登録日 2026-09-10', $brief['meetings']['fallback']['date_label']);
        self::assertArrayNotHasKey('content', $brief['meetings']['fallback']);
    }

    public function testNoProjectMeansNoMeetingQueryAndMeetingFailureIsReported(): void
    {
        $notion = $this->createMock(NotionClientInterface::class);
        $notion->expects(self::never())->method('queryDataSource');
        self::assertSame([], $this->builder($notion)->load(['meeting_notes' => $this->config()['meeting_notes']], [], $this->today(), 'test')['meetings']);
        $notion = $this->createMock(NotionClientInterface::class);
        $notion->expects(self::once())->method('queryDataSource')->willThrowException(new RuntimeException('unavailable'));
        $brief = $this->builder($notion)->load($this->config(), $this->todayItems(), $this->today(), 'test');
        self::assertSame('取得不可', $brief['meeting_error']);
        self::assertSame([], $brief['meetings']);
    }

    public function testValidatesSummaryLimitsTopicsDatesAndSourceIds(): void
    {
        $builder = $this->builder($this->createMock(NotionClientInterface::class));
        $brief = ['highlights' => [], 'meeting_points' => [], 'meetings' => [
            'latest' => ['date_label' => '2026-09-10', 'title' => '朝会', 'url' => 'https://www.notion.so/latest'],
        ]];
        $valid = ['highlights' => ['11時の進捗確認'], 'meeting_points' => [['source_id' => 'latest', 'kind' => 'followup', 'text' => '9月10日のレビュー提出']]];
        $result = $builder->applySummary(json_encode($valid), $brief, 'test');
        self::assertSame('完了確認が必要：9月10日のレビュー提出', $result['meeting_points'][0]['text']);
        self::assertSame($brief['meetings']['latest'], $result['meeting_points'][0]['source']);
        foreach ([
            'not json',
            '{"highlights":{},"meeting_points":{}}',
            json_encode(['highlights' => ['a', 'b', 'c'], 'meeting_points' => []]),
            json_encode(['highlights' => ['体重が減りました'], 'meeting_points' => []]),
            json_encode(['highlights' => ["行1\n行2"], 'meeting_points' => []]),
            json_encode(['highlights' => [], 'meeting_points' => [['source_id' => 'invented', 'kind' => 'decision', 'text' => '変更']]]),
            json_encode(['highlights' => [], 'meeting_points' => [['source_id' => 'latest', 'kind' => 'followup', 'text' => '本日中に対応']]]),
            json_encode(['highlights' => [], 'meeting_points' => array_fill(0, 3, $valid['meeting_points'][0])]),
            null,
        ] as $invalid) {
            $result = $builder->applySummary($invalid, $brief, 'test');
            self::assertSame([], $result['highlights']);
            self::assertSame([], $result['meeting_points']);
            self::assertArrayHasKey('meeting_error', $result);
        }
    }

    public function testSharedFormatsUseApprovedSectionsAndPreserveSourceLinks(): void
    {
        $builder = new ReportBuilder(new DateTimeZone('Asia/Ho_Chi_Minh'));
        $step = ['title' => '歩数', 'source_name' => '歩数', 'health_metric' => 'steps', 'date' => '2026-09-10', 'date_start' => '2026-09-10T00:00:00+07:00', 'date_has_time' => true, 'numbers' => ['steps' => 0], 'detail_url' => 'https://www.notion.so/steps-db'];
        $brief = [
            'highlights' => ['要点A', '要点B'], 'source_status' => ['各案件のタスク' => false],
            'meeting_points' => [['text' => '完了確認が必要：レビュー提出 & <試験>', 'source' => ['date_label' => '2026-09-10', 'url' => 'https://www.notion.so/meeting']]],
            'book' => ['title' => '本 & <試験>', 'url' => 'https://www.notion.so/book'],
        ];
        $brief['project_trends'] = [['project' => '案件A', 'timing' => '9/11', 'text' => 'レビュー提出 & <試験>', 'source' => ['date_label' => '2026-09-10', 'title' => '朝会', 'url' => 'https://www.notion.so/meeting']]];
        $items = $builder->classifyAndSort([$step], $this->today());
        foreach ([ReportBuilder::FORMAT_TEXT, ReportBuilder::FORMAT_SLACK, ReportBuilder::FORMAT_HTML] as $format) {
            $report = $builder->renderSchedule($items, $this->today(), $format, $brief);
            self::assertStringContainsString('本日期限：取得不可', $report);
            self::assertStringNotContainsString('本日期限のタスク', $report);
            self::assertStringContainsString('歩数：9月10日｜0歩', $report);
            self::assertStringNotContainsString('00:00', $report);
            foreach (['steps-db', 'meeting'] as $id) {
                self::assertStringContainsString('https://www.notion.so/' . $id, $report);
            }
            self::assertStringNotContainsString('今日の小さな楽しみ', $report);
            self::assertStringNotContainsString('https://www.notion.so/book', $report);
            self::assertStringNotContainsString('要点A', $report);
            self::assertStringContainsString('案件動向', $report);
            self::assertStringContainsString('以降の予定', $report);
            if ($format !== ReportBuilder::FORMAT_TEXT) {
                self::assertStringContainsString('レビュー提出 &amp; &lt;試験&gt;', $report);
            }
        }
        $blocks = $builder->renderNotionBlocks(null, $items, $this->today(), $brief);
        $json = json_encode($blocks, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        foreach (['steps-db', 'meeting'] as $id) {
            self::assertStringContainsString('"link":{"url":"https://www.notion.so/' . $id . '"}', $json);
        }
        self::assertStringNotContainsString('今日の小さな楽しみ', $json);
        self::assertStringNotContainsString('https://www.notion.so/book', $json);
        self::assertSame('本日期限：取得不可', $blocks[0]['callout']['children'][0]['bulleted_list_item']['rich_text'][0]['text']['content']);
        $step['detail_url'] = 'javascript:alert(1)';
        self::assertStringNotContainsString('javascript:', $builder->renderSchedule([$step], $this->today(), ReportBuilder::FORMAT_HTML));
    }

    public function testRecentMeetingsIncludeProjectsWithoutTodaysScheduleAndUseMeetingDates(): void
    {
        $notion = $this->createMock(NotionClientInterface::class);
        $sharedBudget = null;
        $notion->expects(self::once())->method('queryDataSource')->willReturnCallback(function ($id, $properties, $filter, $sorts, $maxResults, $budget) use (&$sharedBudget): array {
            self::assertSame('meetings', $id);
            self::assertSame('2026-08-29T00:00:00+07:00', $filter['and'][1]['created_time']['on_or_after']);
            self::assertStringNotContainsString('relation', json_encode($filter));
            self::assertSame([['timestamp' => 'created_time', 'direction' => 'descending']], $sorts);
            self::assertSame(MeetingRunBudget::MAX_MEETINGS, $maxResults);
            self::assertInstanceOf(MeetingRunBudget::class, $budget);
            $sharedBudget = $budget;
            return [$this->page('recent', '2026年9月10日 共有会', 'other-project'), $this->page('old', '2026年8月28日 朝会'), $this->page('future', '2026年9月12日 朝会')];
        });
        $notion->expects(self::once())->method('retrieveBlockChildren')->willReturnCallback(function (string $id, MeetingRunBudget $budget) use (&$sharedBudget): array {
            self::assertSame('recent', $id);
            self::assertSame($sharedBudget, $budget);
            return MeetingTableFixture::blocks([['9月11日', '案件B', 'リリース予定。', '記載なし']]);
        });
        $notion->expects(self::never())->method('retrievePage');
        $brief = $this->builder($notion)->loadRecentMeetings($this->config(), $this->today(), 'test');
        self::assertSame(['recent'], array_keys($brief['meetings']));
        self::assertSame('案件B', $brief['meetings']['recent']['rows'][0]['project']);
    }

    public function testSkipsAnOversizedMeetingBeforeBuildingTheModelPrompt(): void
    {
        $notion = $this->createMock(NotionClientInterface::class);
        $notion->method('queryDataSource')->willReturn([$this->page('oversized', '2026年9月10日 共有会')]);
        $notion->method('retrieveBlockChildren')->willReturn(MeetingTableFixture::blocks([
            ['9/12', '案件A', str_repeat('a', MeetingRunBudget::MAX_MEETING_BYTES + 1), '担当者'],
        ]));
        $notion->expects(self::never())->method('retrievePage');

        $brief = $this->builder($notion)->loadRecentMeetings($this->config(), $this->today(), 'test');

        self::assertSame([], $brief['meetings']);
        self::assertSame('議事録が処理上限を超えました。', $brief['project_trends_error']);
    }

    public function testOversizedNoteResponseDoesNotDiscardOtherMeetings(): void
    {
        $notion = $this->createStub(NotionClientInterface::class);
        $notion->method('queryDataSource')->willReturn([
            $this->page('large', '2026-09-10 共有会', ''), $this->page('small', '2026-09-10 朝会', ''),
        ]);
        $notion->method('retrieveBlockChildren')->willReturnCallback(static function (string $id): array {
            if ($id === 'large') {
                throw new \App\Exception\ResourceBudgetExceededException('single response byte');
            }
            return MeetingTableFixture::blocks([['9/12', '案件A', '確認する', '担当者']]);
        });
        $brief = $this->builder($notion)->loadRecentMeetings($this->config(), $this->today(), 'test');
        self::assertSame(['small'], array_keys($brief['meetings']));
        self::assertSame('budget', $brief['project_trends_partial']);
        self::assertSame('確認する', $brief['meetings']['small']['rows'][0]['task']);
    }

    public function testCommonMeetingHeadingsDoNotQualifyEvenWhenTheColumnsMatch(): void
    {
        foreach (['Decisions', '決定事項', 'ACTION ITEMS', 'アクション項目', 'Summary', '次のステップ'] as $heading) {
            $notion = $this->createMock(NotionClientInterface::class);
            $notion->method('queryDataSource')->willReturn([$this->page('note', '2026年9月10日 共有会')]);
            $notion->expects(self::never())->method('retrievePageMarkdown');
            $notion->expects(self::never())->method('retrievePage');
            $notion->method('retrieveBlockChildren')->willReturn([
                ['type' => 'heading_2', 'heading_2' => ['rich_text' => [['plain_text' => '案件A']]]],
                ['type' => 'heading_3', 'heading_3' => ['rich_text' => [['plain_text' => $heading]]]],
                ['type' => 'paragraph', 'paragraph' => ['rich_text' => [['plain_text' => '9月18日に納品予定。']]]],
                ...array_slice(MeetingTableFixture::blocks([['9/18', '案件A', '納品する', '田中']]), 1),
            ]);
            $brief = $this->builder($notion)->loadRecentMeetings($this->config(), $this->today(), 'test');
            self::assertSame(['meetings' => []], $brief, $heading);
        }
    }

    public function testPromptExcludesMeetingsWithoutTaskTablesAndAllNonTableContent(): void
    {
        $notion = $this->createMock(NotionClientInterface::class);
        $notion->method('queryDataSource')->willReturn([
            $this->page('without', '2026年9月10日 表なし'),
            $this->page('with', '2026年9月10日 表あり'),
        ]);
        $notion->expects(self::never())->method('retrievePage');
        $notion->method('retrieveBlockChildren')->willReturnCallback(static function (string $id): array {
            $blocks = [
                ['type' => 'unsupported'],
                ['type' => 'paragraph', 'paragraph' => ['rich_text' => [['plain_text' => str_repeat('本文', 4000)]]]],
                ['type' => 'to_do', 'to_do' => ['checked' => false, 'rich_text' => [['plain_text' => '9/15の予定']]]],
            ];
            if ($id === 'with') {
                array_push($blocks, ...MeetingTableFixture::blocks([['9/11', '案件B', 'レビュー', '田中']]));
            }
            return $blocks;
        });
        $brief = $this->builder($notion)->loadRecentMeetings($this->config(), $this->today(), 'test');
        self::assertSame(['with'], array_keys($brief['meetings']));
        self::assertArrayNotHasKey('project_trends_error', $brief);
        $input = json_decode(BriefContextBuilder::projectTrendsPrompt($brief['meetings'], $this->today()), true);
        self::assertSame(['report_date' => '2026-09-11', 'meeting_notes' => [[
            'source_id' => 'with', 'date' => '2026-09-10', 'rows' => [[
                'row_id' => 1, 'due' => '9/11', 'project' => '案件B', 'task' => 'レビュー', 'assignee' => '田中',
            ]],
        ]]], $input);
    }

    public function testProjectTrendsPromptHasAnExactAggregateCeiling(): void
    {
        $note = ['source_id' => 'note', 'date' => '2026-09-10', 'rows' => [['task' => 'bounded']],
            'content' => '本文', 'url' => 'https://www.notion.so/note'];
        $bounded = BriefContextBuilder::projectTrendsPrompt([$note], $this->today());
        self::assertStringContainsString('bounded', $bounded);
        self::assertStringNotContainsString('notion.so', $bounded);
        self::assertStringNotContainsString('本文', $bounded);

        $note['rows'][0]['task'] = str_repeat('a', MeetingRunBudget::MAX_PROMPT_BYTES);
        $this->expectException(\App\Exception\ResourceBudgetExceededException::class);
        BriefContextBuilder::projectTrendsPrompt([$note], $this->today());
    }

    private function trendBrief(array $rows): array
    {
        $notion = $this->createStub(NotionClientInterface::class);
        $notion->method('queryDataSource')->willReturn([$this->page('note', '2026年9月10日 共有会')]);
        $notion->method('retrieveBlockChildren')->willReturn(MeetingTableFixture::blocks($rows));
        return $this->builder($notion)->loadRecentMeetings($this->config(), $this->today(), 'test');
    }

    private function applyTrendSelections(array $brief, array $selections): array
    {
        $builder = $this->builder($this->createMock(NotionClientInterface::class));
        return $builder->applyProjectTrends(
            json_encode(['project_trends' => $selections], JSON_THROW_ON_ERROR),
            $brief,
            $this->today(),
            'test'
        );
    }

    public function testProjectTrendsKeepValidSelectionAndSourceWhenOtherSelectionsAreInvalidOrRepeated(): void
    {
        $task = 'リリース予定（承認待ち）。';
        $brief = $this->trendBrief([['9月11日', '案件A', $task, '担当者']]);
        $selection = ['source_id' => 'note', 'row_id' => 1];
        $result = $this->applyTrendSelections($brief, [
            $selection, ['source_id' => 'unknown', 'row_id' => 1], $selection,
        ]);
        self::assertArrayNotHasKey('project_trends_error', $result);
        self::assertCount(1, $result['project_trends']);
        $trend = $result['project_trends'][0];
        self::assertSame('案件A', $trend['project']);
        self::assertSame('9/11', $trend['timing']);
        self::assertSame('2026-09-11', $trend['start_date']);
        self::assertSame('2026-09-11', $trend['end_date']);
        self::assertSame($task, $trend['text']);
        self::assertSame($brief['meetings']['note'], $trend['source']);

        foreach ([
            ['source_id' => 'unknown', 'row_id' => 1],
            ['source_id' => 'note', 'row_id' => 0],
            ['source_id' => 'note', 'row_id' => 2],
            ['source_id' => 'note', 'row_id' => '1'],
            ['source_id' => 'note', 'evidence' => $task],
            $selection + ['task' => '書き換え'],
        ] as $invalid) {
            $result = $this->applyTrendSelections($brief, [$invalid]);
            self::assertSame([], $result['project_trends']);
            self::assertArrayHasKey('project_trends_error', $result);
        }
        $builder = $this->builder($this->createMock(NotionClientInterface::class));
        self::assertArrayHasKey('project_trends_error', $builder->applyProjectTrends(null, $brief, $this->today(), 'test'));
    }

    public function testProjectTrendsAllowTenTasksWithoutAFetchWarningAndRejectEleven(): void
    {
        $rows = $selections = [];
        foreach (range(1, 11) as $id) {
            $rows[] = ['9/12', '案件A', "資料{$id}をレビューする", '田中'];
            $selections[] = ['source_id' => 'note', 'row_id' => $id];
        }
        $brief = $this->trendBrief($rows);
        $result = $this->applyTrendSelections($brief, array_slice($selections, 0, 10));
        self::assertArrayNotHasKey('project_trends_error', $result);
        self::assertCount(10, $result['project_trends']);

        $renderer = new ReportBuilder($this->today()->getTimezone());
        $reports = [$renderer->renderNotionMarkdown($renderer->renderNotionBlocks(null, [], $this->today(), $result))];
        foreach ([ReportBuilder::FORMAT_TEXT, ReportBuilder::FORMAT_HTML, ReportBuilder::FORMAT_SLACK] as $format) {
            $reports[] = $renderer->renderSchedule([], $this->today(), $format, $result);
        }
        foreach ($reports as $report) {
            self::assertSame(10, substr_count($report, '出典：'));
            self::assertStringContainsString('資料10をレビューする', $report);
            self::assertStringNotContainsString('処理上限', $report);
        }

        $overLimit = $this->applyTrendSelections($brief, $selections);
        self::assertSame([], $overLimit['project_trends']);
        self::assertArrayHasKey('project_trends_error', $overLimit);
    }

    public function testProjectTrendsExcludeCanceledCompletedAndUndatedRowsEvenWhenSelected(): void
    {
        foreach ([
            ['9/18', '移行予定だったが中止。'],
            ['9/18（延期）', '移行する。'],
            ['9/18', '[x] 移行する。'],
            ['9/18', 'レビューを実施しました。'],
            ['9/18', 'レビューを完了しました。問題はありません。'],
            ['9/18', '作業を完了。次回は未定。'],
            ['9/18', '確認済み！ 結果は良好。'],
            ['9/18', '9/18までに完了した。結果は良好。'],
            ['9/18', '9/18までに対応。作業を完了。'],
            ['9/18', '田中に依頼した作業が完了。'],
            ['9/18', '確認する。作業は完了済み。'],
            ['9/18に実施しました。問題なし。', '移行する。'],
            ['レポートの提出後', '9/18の会議の資料をレビューする。'],
            ['記載なし', '9/18に納品。'],
            ['9/18または9/20', '移行する。'],
            ['9/10', '移行する。'],
            ['9/18', str_repeat('あ', 181)],
        ] as [$due, $task]) {
            $brief = $this->trendBrief([[$due, '案件A', $task, '9/25担当']]);
            $result = $this->applyTrendSelections($brief, [['source_id' => 'note', 'row_id' => 1]]);
            self::assertSame([], $result['project_trends'], $due . ' ' . $task);
            self::assertArrayNotHasKey('project_trends_error', $result);
        }
    }

    public function testCompletionDeadlinesAndUnfinishedTasksAreNotCompletionReports(): void
    {
        foreach ([
            ['12月15日までに完了', '影響調査を進める。'],
            ['12月15日', '影響調査が未完了'],
            ['12月15日', '12月15日までに完了'],
            ['12月15日', '12月15日までに調査を完了。結果を報告する。'],
            ['12月15日', '12月15日中に調査を完了。'],
            ['12月15日', '期限内に調査を完了。'],
            ['12月15日', '作業を完了する。レビューを依頼する。'],
        ] as [$due, $task]) {
            $brief = $this->trendBrief([[$due, '案件A', $task, '田中']]);
            $result = $this->applyTrendSelections($brief, [['source_id' => 'note', 'row_id' => 1]]);
            self::assertSame([$task], array_column($result['project_trends'], 'text'), $due . ' ' . $task);
        }
    }

    public function testProjectTrendsUseDueCellAloneAndPreserveConditions(): void
    {
        $brief = $this->trendBrief([
            ['明日まで（期限）', '案件A', '影響調査レポートを完成させる。', '田中'],
            ['来週', '案件B', '9月10日の指摘をレビューする。', '未定'],
            ['9月10日〜9月20日', '案件B', '移行を実施することを決定しました。', '記載なし'],
            ['9月18日 15:00', '案件C', '確認する。結果を共有する。', '担当者'],
        ]);
        $result = $this->applyTrendSelections($brief, array_map(
            static fn (int $id): array => ['source_id' => 'note', 'row_id' => $id], [1, 2, 3, 4]
        ));
        self::assertSame(['9/11まで（期限）', '9/14〜9/20', '9/10〜9/20', '9/18 15:00'], array_column($result['project_trends'], 'timing'));
        self::assertSame('9月10日の指摘をレビューする。', $result['project_trends'][1]['text']);
        self::assertSame('確認する。結果を共有する。', $result['project_trends'][3]['text']);
    }

    public function testProjectTrendsFilterTheConvertedReportDateAndKeepOvernightRanges(): void
    {
        $tokyo = static fn (string $start, ?string $end = null): array => [[
            'type' => 'mention', 'plain_text' => '@Tomorrow',
            'mention' => ['type' => 'date', 'date' => ['start' => $start, 'end' => $end, 'time_zone' => 'Asia/Tokyo']],
        ]];
        $brief = $this->trendBrief([
            [$tokyo('2026-09-11T00:30:00'), '案件A', '前日の予定', '田中'],
            [$tokyo('2026-09-11T00:30:00', '2026-09-11T03:00:00'), '案件B', '日をまたぐ作業', '田中'],
            [$tokyo('2026-09-11T02:00:00'), '案件C', '当日開始', '田中'],
            ['9/11 15:00〜9/11 11:00', '案件D', '時刻の逆転', '田中'],
        ]);
        $result = $this->applyTrendSelections($brief, array_map(
            static fn (int $id): array => ['source_id' => 'note', 'row_id' => $id], [1, 2, 3, 4]
        ));
        self::assertSame(['案件B', '案件C'], array_column($result['project_trends'], 'project'));
        self::assertSame(['9/10 22:30〜9/11 01:00', '9/11 00:00'], array_column($result['project_trends'], 'timing'));
    }

    private function selectDecemberTasks(array $rows, string $reportDate = '2026-12-14'): array
    {
        $tz = $this->today()->getTimezone();
        $page = $this->page('note', '2026年12月14日 共有会');
        $page['properties']['Created']['created_time'] = '2026-12-14T00:00:00Z';
        $notion = $this->createStub(NotionClientInterface::class);
        $notion->method('queryDataSource')->willReturn([$page]);
        $notion->method('retrieveBlockChildren')->willReturn(MeetingTableFixture::blocks($rows));
        $builder = $this->builder($notion);
        // Keep the same meeting snapshot when checking expiry, independently of the 14-day fetch window.
        $brief = $builder->loadRecentMeetings($this->config(), new DateTimeImmutable('2026-12-14', $tz), 'test');
        $selected = array_map(static fn (int $id): array => ['source_id' => 'note', 'row_id' => $id], range(1, count($rows)));
        $result = $builder->applyProjectTrends(json_encode(['project_trends' => $selected], JSON_THROW_ON_ERROR),
            $brief, new DateTimeImmutable($reportDate, $tz), 'test');
        self::assertArrayNotHasKey('project_trends_error', $result);
        return $result;
    }

    public function testUnspecifiedDeadlinesDoNotUseDatesFromExplanatoryNotes(): void
    {
        $brief = $this->selectDecemberTasks([
            ['記載なし（12/14の復旧関連）', '案件A', '復旧結果を確認する。', '担当者'],
            ['記載なし（12/18期限の3件）', '案件B', '対象を整理する。', '担当者'],
            ['12/18', '案件C', '資料を提出する。', '担当者'],
        ]);
        self::assertSame(['案件C'], array_column($brief['project_trends'], 'project'));
    }

    public function testReleaseKeepsItsHistoricalDeferralButExcludesCurrentOrUnclearDeferrals(): void
    {
        $due = '12/17 週次便の予定';
        $task = 'お届け先編集画面の修正をリリースする。12/10便は見送り。';
        $brief = $this->selectDecemberTasks([
            [$due, '案件A', $task, '担当者'],
            [$due, '案件B', '修正をリリースする。12/17便は見送り。', '担当者'],
            [$due, '案件C', '修正をリリースする。見送り。', '担当者'],
            [$due, '案件D', '12/10便は見送り。12/17便も見送り。', '担当者'],
            [$due, '案件E', '12/10便は見送り。今週のリリースなし。', '担当者'],
        ]);
        self::assertSame(['案件A'], array_column($brief['project_trends'], 'project'));
        $renderer = new ReportBuilder($this->today()->getTimezone());
        $date = new DateTimeImmutable('2026-12-14', $this->today()->getTimezone());
        $report = $renderer->renderNotionMarkdown($renderer->renderNotionBlocks(null, [], $date, $brief));
        self::assertStringContainsString($due . '｜' . $task, $report);
    }

    public function testPastDeferralRequiresASeparateCurrentTaskAndNoCurrentCancellation(): void
    {
        $brief = $this->selectDecemberTasks([
            ['12/17', '案件A', '12/10便は見送り。12/17もリリースしない。', '担当者'],
            ['12/17', '案件B', '12/10便は見送り。理由は承認待ち。', '担当者'],
            ['12/17', '案件C', '12/10便は見送り。', '担当者'],
            ['12/17', '案件D', '修正を公開する。12/14便は見送り。', '担当者'],
            ['12/17', '案件E', '修正を公開する。前回の便は見送り。', '担当者'],
        ]);
        self::assertSame([], array_column($brief['project_trends'], 'text'));
    }

    public function testNoReleaseCanReferToAPastDateOrDescribeHowToPerformAnotherTask(): void
    {
        $release = '12/10はリリースなし。12/17に修正版を公開する。';
        $configuration = 'リリースなしで設定変更を実施する。';
        $brief = $this->selectDecemberTasks([
            ['12/17', '案件A', $release, '担当者'],
            ['12/17', '案件B', $configuration, '担当者'],
            ['12/17', '案件C', '12/10はリリースなし。', '担当者'],
            ['12/17', '案件D', '12/17はリリースなし。', '担当者'],
            ['12/17', '案件E', '12/14はリリースなし。12/17に修正版を公開する。', '担当者'],
        ]);
        self::assertSame([$release, $configuration], array_column($brief['project_trends'], 'text'));
    }

    public function testNegatedDeferralsInEitherCellKeepOriginalTextAndDoNotOverrideRealDeferrals(): void
    {
        $task = '今回は見送らず、予定通りリリースする。';
        $due = '12/17（見送らず実施）';
        $brief = $this->selectDecemberTasks([
            ['12/17', '案件A', $task, '担当者'],
            [$due, '案件B', '修正版を公開する。', '担当者'],
            ['12/17（見送り）', '案件C', $task, '担当者'],
            ['12/17（リリースしない）', '案件D', 'リリースする。', '担当者'],
            [$due, '案件E', '12/17便は見送り。', '担当者'],
        ]);
        self::assertSame(['案件A', '案件B'], array_column($brief['project_trends'], 'project'));
        self::assertSame([$task, '修正版を公開する。'], array_column($brief['project_trends'], 'text'));
        self::assertSame(['12/17', $due], array_column($brief['project_trends'], 'timing'));
    }

    public function testYearEndTargetKeepsItsQualificationAndExpiresAfterTheTargetYear(): void
    {
        $due = '2026年内が目標（遅れる場合は年明け）';
        $rows = [[$due, '案件A', '移行を実施する。', '担当者']];
        $brief = $this->selectDecemberTasks($rows);
        self::assertSame([$due], array_column($brief['project_trends'], 'timing'));
        self::assertSame('2026-12-31', $brief['project_trends'][0]['end_date']);
        $renderer = new ReportBuilder($this->today()->getTimezone());
        $date = new DateTimeImmutable('2026-12-14', $this->today()->getTimezone());
        self::assertStringContainsString($due . '｜移行を実施する。', $renderer->renderSchedule([], $date, ReportBuilder::FORMAT_TEXT, $brief));
        self::assertSame([], $this->selectDecemberTasks($rows, '2027-01-01')['project_trends']);
    }
}
