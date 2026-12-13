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

    public function testMeetingsMatchProjectsAndFourteenLocalDaysAndPreserveCompletionEvidence(): void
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
            return $id === 'fallback'
                ? [['type' => 'table_row', 'table_row' => ['cells' => [[['plain_text' => '検証環境']], [['plain_text' => '変更あり']]]]]]
                : [['type' => 'to_do', 'to_do' => ['checked' => $id === 'latest', 'rich_text' => [['plain_text' => 'レビューする']]]]];
        });
        $brief = $this->builder($notion)->load(['meeting_notes' => $this->config()['meeting_notes']], $this->todayItems(), $this->today(), 'test');
        self::assertSame(['latest', 'fallback', 'boundary'], array_keys($brief['meetings']));
        self::assertSame(['boundary', 'latest', 'fallback'], $read);
        self::assertSame('[x] レビューする', $brief['meetings']['latest']['content']);
        self::assertSame('[ ] レビューする', $brief['meetings']['boundary']['content']);
        self::assertSame('登録日 2026-09-10', $brief['meetings']['fallback']['date_label']);
        self::assertSame('検証環境 | 変更あり', $brief['meetings']['fallback']['content']);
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
            return [['type' => 'paragraph', 'paragraph' => ['rich_text' => [['plain_text' => '案件Bは9月11日にリリース予定。']]]]];
        });
        $notion->method('retrievePage')->willReturnCallback(function (string $id, MeetingRunBudget $budget) use (&$sharedBudget): array {
            self::assertSame('other-project', $id);
            self::assertSame($sharedBudget, $budget);
            return ['properties' => ['Name' => ['type' => 'title', 'title' => [['plain_text' => '案件B']]]]];
        });
        $brief = $this->builder($notion)->loadRecentMeetings($this->config(), $this->today(), 'test');
        self::assertSame(['recent'], array_keys($brief['meetings']));
        self::assertSame(['案件B'], $brief['meetings']['recent']['projects']);
    }

    public function testSkipsAnOversizedMeetingBeforeBuildingTheModelPrompt(): void
    {
        $notion = $this->createMock(NotionClientInterface::class);
        $notion->method('queryDataSource')->willReturn([$this->page('oversized', '2026年9月10日 共有会')]);
        $notion->method('retrieveBlockChildren')->willReturn([[
            'type' => 'paragraph',
            'paragraph' => ['rich_text' => [['plain_text' => str_repeat('a', MeetingRunBudget::MAX_MEETING_BYTES + 1)]]],
        ]]);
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
            return [['type' => 'paragraph', 'paragraph' => ['rich_text' => [['plain_text' => '通常の本文']]]]];
        });
        $brief = $this->builder($notion)->loadRecentMeetings($this->config(), $this->today(), 'test');
        self::assertSame(['small'], array_keys($brief['meetings']));
        self::assertSame('通常の本文', $brief['meetings']['small']['content']);
    }

    public function testProjectTrendsPromptHasAnExactAggregateCeiling(): void
    {
        $bounded = BriefContextBuilder::projectTrendsPrompt([
            'note' => ['source_id' => 'note', 'content' => 'bounded', 'url' => 'https://www.notion.so/note'],
        ], $this->today());
        self::assertStringContainsString('bounded', $bounded);
        self::assertStringNotContainsString('notion.so', $bounded);

        $this->expectException(\App\Exception\ResourceBudgetExceededException::class);
        BriefContextBuilder::projectTrendsPrompt([
            'note' => ['source_id' => 'note', 'content' => str_repeat('a', MeetingRunBudget::MAX_PROMPT_BYTES)],
        ], $this->today());
    }

    private function trendBrief(array $lines, array $projects = ['案件A']): array
    {
        return ['meetings' => ['note' => [
            'title' => '共有会', 'date' => '2026-09-10', 'date_label' => '2026-09-10',
            'content' => implode("\n", $lines), 'projects' => $projects, 'url' => 'https://www.notion.so/note',
            'sole_project' => count($projects) === 1 ? $projects[0] : null,
        ]]];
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

    public function testCompletedTodoRemainsCompletedWhenItsSecondLineIsSelected(): void
    {
        $notion = $this->createMock(NotionClientInterface::class);
        $notion->method('queryDataSource')->willReturn([$this->page('note', '2026年9月10日 朝会', '')]);
        $notion->method('retrieveBlockChildren')->with('note')->willReturn([
            ['type' => 'to_do', 'to_do' => [
                'checked' => true,
                'rich_text' => [['plain_text' => "リリース準備\n案件Aは9月18日に動作確認予定。"]],
            ]],
        ]);
        $brief = $this->builder($notion)->loadRecentMeetings($this->config(), $this->today(), 'test');
        $lines = explode("\n", $brief['meetings']['note']['content']);
        self::assertCount(2, $lines);
        $result = $this->applyTrendSelections($brief, [['source_id' => 'note', 'evidence' => $lines[1]]]);
        self::assertSame([], $result['project_trends']);
        self::assertArrayNotHasKey('project_trends_error', $result);
    }

    public function testProjectTrendsKeepValidSelectionAndSourceWhenOtherSelectionsAreInvalidOrRepeated(): void
    {
        $line = '案件Aは9月11日にリリース予定（承認待ち）。';
        $brief = $this->trendBrief([$line], ['案件A', '案件B']);
        $selection = ['source_id' => 'note', 'evidence' => $line];
        $result = $this->applyTrendSelections($brief, [
            $selection, ['source_id' => 'unknown', 'evidence' => $line], $selection,
        ]);
        self::assertArrayNotHasKey('project_trends_error', $result);
        self::assertCount(1, $result['project_trends']);
        $trend = $result['project_trends'][0];
        self::assertSame('案件A', $trend['project']);
        self::assertSame('9/11', $trend['timing']);
        self::assertSame('2026-09-11', $trend['start_date']);
        self::assertSame('2026-09-11', $trend['end_date']);
        self::assertSame($line, $trend['text']);
        self::assertSame($brief['meetings']['note'], $trend['source']);

        $missing = $this->applyTrendSelections($brief, [['source_id' => 'note', 'evidence' => '別の議事録の予定。']]);
        self::assertSame([], $missing['project_trends']);
        self::assertArrayHasKey('project_trends_error', $missing);
        self::assertArrayHasKey('project_trends_error', $this->applyTrendSelections($brief, array_fill(0, 6, $selection)));

        $builder = $this->builder($this->createMock(NotionClientInterface::class));
        self::assertArrayHasKey('project_trends_error', $builder->applyProjectTrends(null, $brief, $this->today(), 'test'));
    }

    public function testProjectTrendsUseTheWholeLineAndOmitCanceledAndAmbiguousEvents(): void
    {
        $canceled = '案件Aは9月18日に移行予定だったが中止。';
        $combined = '案件Aは9月16日に設計レビュー、案件Bは9月18日に移行予定。';
        $brief = $this->trendBrief([$canceled, $combined], ['案件A', '案件B']);
        foreach ([$canceled, '案件Aは9月18日に移行予定', $combined, '案件Bは9月18日に移行予定。'] as $evidence) {
            $result = $this->applyTrendSelections($brief, [['source_id' => 'note', 'evidence' => $evidence]]);
            self::assertSame([], $result['project_trends'], $evidence);
        }
    }

    public function testProjectTrendsDeriveDatesFromTheSourceLine(): void
    {
        $cases = [
            ['案件Aは顧客から依頼を受け、9月18日に納品予定。', '2026-09-18', '2026-09-18', '9/18'],
            ['案件Aは9月18日に2時間のレビューを実施予定。', '2026-09-18', '2026-09-18', '9/18'],
            ['案件Aは来週レビュー予定。', '2026-09-14', '2026-09-20', '9/14〜9/20'],
            ['案件Aは9月18日〜9月20日に移行予定。', '2026-09-18', '2026-09-20', '9/18〜9/20'],
        ];
        foreach ($cases as [$line, $start, $end, $timing]) {
            $result = $this->applyTrendSelections($this->trendBrief([$line]), [['source_id' => 'note', 'evidence' => $line]]);
            self::assertCount(1, $result['project_trends'], $line);
            $trend = $result['project_trends'][0];
            self::assertSame([$start, $end, $timing], [$trend['start_date'], $trend['end_date'], $trend['timing']], $line);
        }

        $past = '案件Aは2025年9月18日に移行。';
        $result = $this->applyTrendSelections($this->trendBrief([$past]), [['source_id' => 'note', 'evidence' => $past]]);
        self::assertSame([], $result['project_trends']);
    }

    public function testProjectTrendsResolveProjectContextWithoutRewritingTheAction(): void
    {
        $line = '9月18日に納品予定。';
        foreach ([
            [$this->trendBrief([$line], ['案件A']), '案件A'],
            [$this->trendBrief(['案件A', '9月16日にレビュー予定。', '案件B', $line], ['案件A', '案件B']), '案件B'],
        ] as [$brief, $expectedProject]) {
            $result = $this->applyTrendSelections($brief, [['source_id' => 'note', 'evidence' => $line]]);
            self::assertCount(1, $result['project_trends']);
            self::assertSame($expectedProject, $result['project_trends'][0]['project']);
            self::assertSame($line, $result['project_trends'][0]['text']);
        }

        $ambiguous = $this->trendBrief([$line], ['案件A', '案件B']);
        self::assertSame([], $this->applyTrendSelections($ambiguous, [['source_id' => 'note', 'evidence' => $line]])['project_trends']);
    }

    public function testMeetingSectionsAllowOnlyAnUnambiguousProjectForAnUnlabelledEvent(): void
    {
        $line = '9月18日に納品予定。';
        $selection = [['source_id' => 'note', 'evidence' => $line]];
        foreach (['# 決定事項', '### ACTION ITEMS', '## アクション項目', '## Summary', '【決定事項】', '次のステップ：'] as $heading) {
            $result = $this->applyTrendSelections($this->trendBrief([$heading, $line]), $selection);
            self::assertSame(['案件A'], array_column($result['project_trends'], 'project'), $heading);
        }

        foreach ([[], ['案件A', '案件B'], ['案件A', 'Decisions']] as $projects) {
            $brief = $this->trendBrief(['## Decisions', $line], $projects);
            self::assertSame([], $this->applyTrendSelections($brief, $selection)['project_trends']);
        }
    }

    public function testNestedMeetingSectionsRespectTheirParentProjectAndIgnoreEarlierSiblings(): void
    {
        $line = '9月18日に納品予定。';
        $selection = [['source_id' => 'note', 'evidence' => $line]];
        $conflict = $this->trendBrief(['## 案件B', '補足', '### Decisions', $line]);
        self::assertSame([], $this->applyTrendSelections($conflict, $selection)['project_trends']);

        $sameProject = $this->trendBrief(['## 案件A', '### 別の話題', '### 決定事項', $line]);
        $result = $this->applyTrendSelections($sameProject, $selection);
        self::assertSame(['案件A'], array_column($result['project_trends'], 'project'));
    }

    public function testProjectTrendsSkipConflictingLabelsAndDuplicateLines(): void
    {
        $event = '9月18日に納品予定。';
        $anotherProject = '案件Aは内容を確認、案件Bは9月18日に納品予定。';
        $foreignLabel = '【別案件】9月18日に納品予定。';
        foreach ([
            [[$anotherProject], ['案件A'], $anotherProject],
            [[$foreignLabel], ['案件A'], $foreignLabel],
            [['## Decisions', $foreignLabel], ['案件A'], $foreignLabel],
            [['## 別プロジェクト', $event], ['案件A'], $event],
            [['## Decisions（別プロジェクト）', $event], ['案件A'], $event],
            [['案件B', $event], ['案件A'], $event],
            [['案件A', $event, '案件B', $event], ['案件A', '案件B'], $event],
            [['[x] ' . $event], ['案件A'], '[x] ' . $event],
        ] as [$lines, $projects, $selected]) {
            $result = $this->applyTrendSelections($this->trendBrief($lines, $projects), [['source_id' => 'note', 'evidence' => $selected]]);
            self::assertSame([], $result['project_trends'], $selected);
        }
    }

    public function testJapaneseProjectLabelsDetermineWhetherASoleRelationCanBeUsed(): void
    {
        $event = '9月18日に納品予定。';
        foreach (['：', ':'] as $colon) {
            $foreignLine = 'ベータ' . $colon . $event;
            $qualifiedLabel = 'ベータ（移行）' . $colon . $event;
            $knownLine = 'アルファ' . $colon . $event;
            $clockLine = '明日15' . $colon . '00に納品予定。';
            $brief = $this->trendBrief([$foreignLine, 'ベータ' . $colon, $event, $knownLine, $qualifiedLabel, $clockLine], ['アルファ']);
            $result = $this->applyTrendSelections($brief, [
                ['source_id' => 'note', 'evidence' => $foreignLine],
                ['source_id' => 'note', 'evidence' => $event],
                ['source_id' => 'note', 'evidence' => $knownLine],
                ['source_id' => 'note', 'evidence' => $qualifiedLabel],
                ['source_id' => 'note', 'evidence' => $clockLine],
            ]);
            self::assertSame([$knownLine, $clockLine], array_column($result['project_trends'], 'text'));
            self::assertSame(['アルファ', 'アルファ'], array_column($result['project_trends'], 'project'));
        }
    }

    public function testARecordedDecisionCanDescribeAFutureAction(): void
    {
        $planned = '案件Aは9月18日にリリースすることにした。';
        $decided = '案件Aは9月19日に移行することを決定しました。';
        $finished = '案件Aは9月11日にレビューを実施しました。';
        $brief = $this->trendBrief([$planned, $decided, $finished]);
        $brief['meetings']['note']['date'] = '2026-09-11';
        $result = $this->applyTrendSelections($brief, [
            ['source_id' => 'note', 'evidence' => $planned],
            ['source_id' => 'note', 'evidence' => $decided],
            ['source_id' => 'note', 'evidence' => $finished],
        ]);
        self::assertSame([$planned, $decided], array_column($result['project_trends'], 'text'));
        self::assertSame(['2026-09-18', '2026-09-19'], array_column($result['project_trends'], 'start_date'));
    }
}
