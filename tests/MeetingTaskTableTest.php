<?php

declare(strict_types=1);

namespace Tests;

use App\MeetingRunBudget;
use App\MeetingTaskTable;
use App\NotionClient;
use App\NotionClientInterface;
use App\ProjectTrendSchedule;
use DateTimeImmutable;
use DateTimeZone;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MeetingTaskTableTest extends TestCase
{
    private function read(array $blocks): array
    {
        $notion = $this->createStub(NotionClientInterface::class);
        $notion->method('retrieveBlockChildren')->willReturn($blocks);
        return MeetingTaskTable::read($notion, 'page', new MeetingRunBudget(), new DateTimeZone('Asia/Ho_Chi_Minh'));
    }

    public static function missingTables(): array
    {
        [$heading, $table, $header, $row] = MeetingTableFixture::blocks([['12/15', '案件A', '確認する', '田中']]);
        $other = ['type' => 'heading_3', 'heading_3' => ['rich_text' => [['plain_text' => 'タスクの期限・予定（旧）']]]];
        $otherH4 = ['type' => 'heading_4', 'heading_4' => ['rich_text' => [['plain_text' => '過去の予定']]]];
        $emptyToggle = $heading;
        $emptyToggle['heading_2']['is_toggleable'] = true;
        $emptyToggle['has_children'] = false;
        $paragraph = ['type' => 'paragraph', 'paragraph' => $heading['heading_2']];
        $wrongHeader = $header;
        $wrongHeader['table_row']['cells'][1] = [['plain_text' => '別項目']];
        return [
            'no heading' => [[$table, $header, $row]],
            'title in a paragraph' => [[$paragraph, $table, $header, $row]],
            'similar heading' => [[$other, $table, $header, $row]],
            'heading only' => [[$heading, $paragraph]],
            'intervening new heading' => [[$heading, $other, $table, $header, $row]],
            'intervening heading 4' => [[$heading, $otherH4, $table, $header, $row]],
            'sibling after empty toggle heading' => [[$emptyToggle, $table, $header, $row]],
            'only raw rows' => [[$heading, $header, $row]],
            'other parent' => [[$heading + ['parent' => ['block_id' => 'nested']], $table, $header, $row]],
            'other table rows' => [[$heading, $table, $header, array_replace($row, ['parent' => ['block_id' => 'other']])]],
            'wrong columns' => [[$heading, $table, $wrongHeader, $row]],
            'no header' => [[$heading, $table, $row]],
            'header only' => [[$heading, $table, $header]],
            'missing cells' => [MeetingTableFixture::blocks([['12/15', '案件A', '確認する']])],
            'empty template' => [MeetingTableFixture::blocks([['—', '—', '該当なし', '—']])],
        ];
    }

    #[DataProvider('missingTables')]
    public function testNeverUsesContentOutsideTheSpecifiedTable(array $blocks): void
    {
        self::assertSame([], $this->read($blocks));
    }

    public function testHeadingFourStartsATaskTableSection(): void
    {
        $blocks = MeetingTableFixture::blocks([['12/15', '案件A', 'レビュー', '田中']]);
        $blocks[0] = ['id' => 'heading', 'type' => 'heading_4', 'heading_4' => $blocks[0]['heading_2']];
        self::assertSame(['レビュー'], array_column($this->read($blocks), 'task'));
    }

    public function testToggleHeadingOwnsTheTableAndMalformedRowsDoNotShiftColumns(): void
    {
        $blocks = MeetingTableFixture::blocks([
            ['12/15', '確認する', '田中'],
            ['12/16', '案件B', '資料を送る', '佐藤'],
        ]);
        $blocks[0]['has_children'] = true;
        $blocks[1]['parent'] = ['block_id' => 'heading'];
        self::assertSame([[
            'row_id' => 1, 'due' => '12/16', 'project' => '案件B', 'task' => '資料を送る', 'assignee' => '佐藤',
        ]], $this->read($blocks));
        $blocks[1]['parent'] = ['page_id' => 'page'];
        self::assertSame([], $this->read($blocks));
    }

    public function testUsesStructuredMentionDateAndKeepsEachTaskInOneRow(): void
    {
        $date = static fn (string $start, ?string $end = null): array => [
            'type' => 'mention', 'plain_text' => '@Tomorrow',
            'mention' => ['type' => 'date', 'date' => ['start' => $start, 'end' => $end]],
        ];
        $blocks = MeetingTableFixture::blocks([
            [[$date('2026-12-15'), ['plain_text' => 'まで（期限）']], "案件A\n（影響調査）",
                [['text' => ['content' => '調査']], ['plain_text' => "レポートを\n完成させる。"]], '担当者'],
            [[$date('2026-12-14', '2026-12-16')], '案件B', '移行', '田中'],
            [[$date('2026-12-14T23:00:00.000Z')], '案件C', '確認', '記載なし'],
            ['@Tomorrowまで', '案件D', '納品', '田中'],
        ]);
        $blocks[0]['heading_2']['rich_text'] = [['plain_text' => ' タスクの'], ['plain_text' => '期限・予定 ']];
        $blocks[2]['table_row']['cells'][1] = [['plain_text' => 'プロジェクト名'], ['plain_text' => '・案件名']];
        $rows = $this->read([...$blocks, ...MeetingTableFixture::blocks([['12/20', '別の表', '対象外', '田中']])]);
        self::assertSame([1, 2, 3, 4], array_column($rows, 'row_id'));
        self::assertSame(['2026-12-15まで（期限）', '2026-12-14〜2026-12-16', '2026-12-15 06:00', '明日まで'], array_column($rows, 'due'));
        self::assertSame('案件A （影響調査）', $rows[0]['project']);
        self::assertSame('調査レポートを 完成させる。', $rows[0]['task']);
    }

    public function testMentionImmediatelyFollowedByTimeRemainsADateAndTime(): void
    {
        $mention = ['type' => 'mention', 'plain_text' => '@Tomorrow',
            'mention' => ['type' => 'date', 'date' => ['start' => '2026-12-15']]];
        $rows = $this->read(MeetingTableFixture::blocks([
            [[$mention, ['plain_text' => '15:00まで']], '案件A', '確認', '田中'],
            [[$mention, ['text' => ['content' => '15時まで']]], '案件B', '移行', '田中'],
            [[$mention, ['plain_text' => '１'], ['plain_text' => '５：３０まで']], '案件C', '共有', '田中'],
            [[$mention, ['plain_text' => ' 09:00まで']], '案件D', '通知', '田中'],
        ]));
        $source = new DateTimeImmutable('2026-12-14');
        self::assertSame(['12/15 15:00まで', '12/15 15時まで', '12/15 15:30まで', '12/15 09:00まで'],
            array_map(static fn (array $row) => ProjectTrendSchedule::fromDueCell($row['due'], $source)['timing'] ?? null, $rows));
    }

    public function testNamedTimeZoneAppliesToBothEndpointsWithoutChangingAllDayDates(): void
    {
        $date = static fn (string $start, ?string $end = null, string $zone = 'Asia/Tokyo'): array => [[
            'type' => 'mention', 'mention' => ['type' => 'date', 'date' => [
                'start' => $start, 'end' => $end, 'time_zone' => $zone,
            ]],
        ]];
        $rows = $this->read(MeetingTableFixture::blocks([
            [$date('2026-12-15T00:30:00'), '案件A', '確認', '田中'],
            [$date('2026-12-15T00:30:00', '2026-12-15T03:00:00'), '案件B', '移行', '田中'],
            [$date('2026-12-15'), '案件C', '共有', '田中'],
            [$date('2026-12-15T00:30:00', null, 'Invalid/Zone'), '案件D', '通知', '田中'],
            [$date('2026-12-15T00:30:00+08:00'), '案件E', '確認', '田中'],
        ]));
        self::assertSame(['2026-12-14 22:30', '2026-12-14 22:30〜2026-12-15 01:00',
            '2026-12-15', '', '2026-12-14 23:30'], array_column($rows, 'due'));
    }

    public function testReadsOnlyTargetTableChildrenAcrossNestedPaginatedNotionResponses(): void
    {
        [$heading, $table, $header, $row] = MeetingTableFixture::blocks([['12/15', '案件A', '確認する', '担当者']]);
        $pages = [
            ['results' => [
                ['id' => 'notes', 'type' => 'bulleted_list_item', 'has_children' => true],
                ['id' => 'unrelated', 'type' => 'table', 'has_children' => true],
                ['id' => 'section', 'type' => 'toggle', 'has_children' => true],
            ], 'has_more' => true, 'next_cursor' => 'unneeded-root-page'],
            ['results' => [$heading], 'has_more' => true, 'next_cursor' => 'section-next'],
            ['results' => [$table], 'has_more' => true, 'next_cursor' => 'unneeded-section-page'],
            ['results' => [$header], 'has_more' => true, 'next_cursor' => 'rows-next'],
            ['results' => [$row]],
        ];
        $history = [];
        $handler = HandlerStack::create(new MockHandler(array_map(
            static fn (array $page): Response => new Response(200, [], json_encode($page)), $pages
        )));
        $handler->push(Middleware::history($history));
        $notion = new NotionClient('test', '2026-03-11', 20, new Client(['handler' => $handler]));
        $rows = MeetingTaskTable::read($notion, 'meeting', new MeetingRunBudget(maxRequests: 5), new DateTimeZone('Asia/Saigon'));
        self::assertSame(['確認する'], array_column($rows, 'task'));
        self::assertSame([
            '/v1/blocks/meeting/children', '/v1/blocks/section/children', '/v1/blocks/section/children',
            '/v1/blocks/table/children', '/v1/blocks/table/children',
        ], array_map(static fn (array $entry): string => $entry['request']->getUri()->getPath(), $history));
    }
}
