<?php

declare(strict_types=1);

namespace Tests;

use App\BriefContextBuilder;
use App\Logger;
use App\NotionClientInterface;
use App\PropertyExtractor;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

final class MeetingProjectAttributionTest extends TestCase
{
    public function testProjectAndTaskComeFromTheSelectedRowEvenWithConflictingMeetingMetadata(): void
    {
        $notion = $this->createMock(NotionClientInterface::class);
        $notion->method('queryDataSource')->willReturn([[
            'id' => 'meeting',
            'properties' => [
                'Name' => ['type' => 'title', 'title' => [['plain_text' => '案件C 共有会']]],
                'Created' => ['type' => 'created_time', 'created_time' => '2026-09-10T00:00:00Z'],
                'Project' => ['type' => 'relation', 'relation' => [['id' => 'other-project']]],
            ],
        ]]);
        $notion->expects(self::never())->method('retrievePage');
        $notion->method('retrieveBlockChildren')->willReturn(MeetingTableFixture::blocks([
            ['9/12', '案件A', 'レビューする', '佐藤'],
            ['9/14', '案件B（決済関連タスク）', 'レビューする', '田中'],
            ['9/14', '記載なし', '案件Cをテストする', '田中'],
            ['9/15', '未定', '確認する', '田中'],
            ['9/15', '', '確認する', '田中'],
        ]));

        $tz = new DateTimeZone('Asia/Ho_Chi_Minh');
        $today = new DateTimeImmutable('2026-09-11', $tz);
        $builder = new BriefContextBuilder($notion, new PropertyExtractor($tz), $tz, new Logger(sys_get_temp_dir() . '/brief-test.log', $tz));
        $brief = $builder->loadRecentMeetings(['meeting_notes' => [
            'data_source_id' => 'meetings', 'name' => '議事録', 'role' => '案件動向',
            'title_property' => 'Name', 'date_property' => 'Created', 'project_property' => 'Project',
        ]], $today, 'test');
        $selection = array_map(static fn (int $id): array => ['source_id' => 'meeting', 'row_id' => $id], [2, 1, 3, 4, 5]);
        $result = $builder->applyProjectTrends(json_encode(['project_trends' => $selection]), $brief, $today, 'test');

        self::assertSame(['案件B（決済関連タスク）', '案件A'], array_column($result['project_trends'], 'project'));
        self::assertSame(['9/14', '9/12'], array_column($result['project_trends'], 'timing'));
        self::assertSame(['レビューする', 'レビューする'], array_column($result['project_trends'], 'text'));
    }
}
