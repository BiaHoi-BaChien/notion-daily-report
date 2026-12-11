<?php

declare(strict_types=1);

namespace Tests;

use App\BriefContextBuilder;
use App\Logger;
use App\NotionClientInterface;
use App\PropertyExtractor;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class MeetingProjectAttributionTest extends TestCase
{
    public static function projectProperties(): array
    {
        $alpha = ['id' => 'alpha'];
        $beta = ['id' => 'beta'];
        $missing = ['id' => 'unavailable'];
        $relation = static fn (array $entries): array => ['type' => 'relation', 'relation' => $entries];
        $options = static fn (array $entries): array => ['type' => 'multi_select', 'multi_select' => $entries];

        return [
            'single relation' => [$relation([$alpha]), ['案件A'], '案件A'],
            'two relations' => [$relation([$alpha, $beta]), ['案件A', '案件B'], null],
            'one unreadable title' => [$relation([$alpha, $missing]), ['案件A'], null],
            'unreadable only relation' => [$relation([$missing]), [], null],
            'missing id among relations' => [$relation([$alpha, []]), ['案件A'], null],
            'truncated relations' => [$relation([$alpha]) + ['has_more' => true], ['案件A'], null],
            'two pages with the same title' => [$relation([$alpha, ['id' => 'other-alpha']]), ['案件A'], null],
            'single option' => [$options([['name' => '案件A']]), ['案件A'], '案件A'],
            'multiple options' => [$options([['name' => '案件A'], ['name' => '案件B']]), ['案件A', '案件B'], null],
            'select' => [['type' => 'select', 'select' => ['name' => '案件A']], ['案件A'], '案件A'],
            'free text' => [['type' => 'rich_text', 'rich_text' => [['plain_text' => '案件A・案件B']]], ['案件A・案件B'], null],
            'unconfigured project' => [[], [], null],
        ];
    }

    #[DataProvider('projectProperties')]
    public function testRecentMeetingKeepsKnownNamesAndSourceCardinality(array $project, array $names, ?string $sole): void
    {
        $notion = $this->createStub(NotionClientInterface::class);
        $notion->method('queryDataSource')->willReturn([[
            'id' => 'meeting',
            'properties' => [
                'Name' => ['type' => 'title', 'title' => [['plain_text' => '議事録']]],
                'Created' => ['type' => 'created_time', 'created_time' => '2026-09-10T00:00:00Z'],
                'Project' => $project,
            ],
        ]]);
        $notion->method('retrieveBlockChildren')->willReturn([[
            'type' => 'paragraph', 'paragraph' => ['rich_text' => [['plain_text' => 'レビューを実施する']]],
        ]]);
        $notion->method('retrievePage')->willReturnCallback(static function (string $id): array {
            $name = match ($id) {
                'alpha', 'other-alpha' => '案件A',
                'beta' => '案件B',
                default => throw new RuntimeException('Project is unavailable.'),
            };
            return ['properties' => ['Name' => ['type' => 'title', 'title' => [['plain_text' => $name]]]]];
        });

        $tz = new DateTimeZone('Asia/Ho_Chi_Minh');
        $builder = new BriefContextBuilder($notion, new PropertyExtractor($tz), $tz, new Logger(sys_get_temp_dir() . '/brief-test.log', $tz));
        $brief = $builder->loadRecentMeetings(['meeting_notes' => [
            'data_source_id' => 'meetings', 'name' => '議事録', 'role' => '案件確認',
            'title_property' => 'Name', 'date_property' => 'Created', 'project_property' => 'Project',
        ]], new DateTimeImmutable('2026-09-11', $tz), 'test');

        self::assertSame($names, $brief['meetings']['meeting']['projects']);
        self::assertSame($sole, $brief['meetings']['meeting']['sole_project']);
    }
}
