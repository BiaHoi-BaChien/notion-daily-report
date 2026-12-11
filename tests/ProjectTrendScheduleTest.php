<?php

declare(strict_types=1);

namespace Tests;

use App\ProjectTrendSchedule;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProjectTrendScheduleTest extends TestCase
{
    #[DataProvider('supportedExpressions')]
    public function testUsesOnlyTheScheduleInThePassage(string $text, string $start, string $end, string $timing): void
    {
        self::assertSame(
            ['start_date' => $start, 'end_date' => $end, 'timing' => $timing],
            ProjectTrendSchedule::fromEvidence($text, new DateTimeImmutable('2026-12-11T16:00:00+07:00'))
        );
    }

    public static function supportedExpressions(): array
    {
        return [
            'explicit past year stays in the past' => ['案件Aは2025年12月18日に公開', '2025-12-18', '2025-12-18', '2025/12/18'],
            'ISO date' => ['案件Aは2026-12-18に公開', '2026-12-18', '2026-12-18', '12/18'],
            'relative to the meeting, not the report' => ['案件Aは明日公開', '2026-12-12', '2026-12-12', '12/12'],
            'calendar week starts Monday' => ['案件Aは来週レビュー', '2026-12-14', '2026-12-20', '12/14〜12/20'],
            'weekday in a relative week' => ['案件Aは再来週の月曜日に公開', '2026-12-21', '2026-12-21', '12/21'],
            'month week bounded by month end' => ['案件Aは来月第５週にレビュー', '2027-01-29', '2027-01-31', '2027/1/29〜2027/1/31'],
            'month end' => ['案件Aは2月末にレビュー', '2027-02-28', '2027-02-28', '2027/2/28'],
            'relative year with absolute month' => ['案件Aは来年4月2日公開', '2027-04-02', '2027-04-02', '2027/4/2'],
            'short range end' => ['案件Aは12月18日〜20日に移行', '2026-12-18', '2026-12-20', '12/18〜12/20'],
            'year boundary' => ['案件Aは12/30から1/3まで移行', '2026-12-30', '2027-01-03', '2026/12/30〜2027/1/3'],
            'single date with ordinary prose kara' => ['顧客から依頼を受け、12月18日に納品', '2026-12-18', '2026-12-18', '12/18'],
            'duration is not a clock' => ['案件Aは12月18日に2時間のレビュー', '2026-12-18', '2026-12-18', '12/18'],
            'PM half hour' => ['案件Aは12月18日 午後3時半に開始', '2026-12-18', '2026-12-18', '12/18 15:30'],
            'midnight' => ['案件Aは12/18の午前12時05分に開始', '2026-12-18', '2026-12-18', '12/18 0:05'],
            '24-hour clock' => ['案件Aは12/18 11:00に開始', '2026-12-18', '2026-12-18', '12/18 11:00'],
            'separate time belongs to another remark' => ['10時の会議で合意し、案件Aは12/18に公開', '2026-12-18', '2026-12-18', '12/18'],
            'two possible clock times stay in the passage' => ['案件Aは12月18日9時または11時に公開', '2026-12-18', '2026-12-18', '12/18'],
        ];
    }

    #[DataProvider('ambiguousExpressions')]
    public function testAbstainsOnAmbiguousOrIncompleteDates(string $text): void
    {
        self::assertNull(ProjectTrendSchedule::fromEvidence($text, new DateTimeImmutable('2026-12-11')));
    }

    public static function ambiguousExpressions(): array
    {
        return [
            ['12月18日にレビューし、12月21日に納品'],
            ['12月18日〜未定の期間で実施'],
            ['12月31日から12月18日まで実施'],
            ['2026年2月29日にレビュー'],
            ['2026/02/30にレビュー'],
            ['2026-02/18にレビュー'],
            ['25年12月18日にレビュー'],
            ['来週末にレビュー'],
            ['今月上旬にレビュー'],
            ['明日以降にレビュー'],
            ['2月第5週にレビュー'],
            ['18日にレビュー'],
            ['未定〜12月18日までの期間で移行'],
            ['12月18日の翌日にレビュー'],
            ['12月18日の前日にレビュー'],
            ['去年の12月18日にレビュー'],
            ['毎月末にレビュー'],
            ['12月0018日に公開'],
        ];
    }
}
