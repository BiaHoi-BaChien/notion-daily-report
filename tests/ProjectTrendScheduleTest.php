<?php

declare(strict_types=1);

namespace Tests;

use App\ProjectTrendSchedule;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProjectTrendScheduleTest extends TestCase
{
    public function testSupplementaryDatesDoNotSupplyAMissingDeadline(): void
    {
        $source = new DateTimeImmutable('2026-12-14');
        foreach ([
            '記載なし（12/14の復旧関連）',
            '記載なし（12/18期限の3件）',
            '期限の記載なし (対象は12/18分)',
            '日程未定（2026-12-18）',
            '未定 ※12/18の会議で調整',
            '不明（明日確認）',
            '追って連絡（12/18の案件）',
            '調整中（参考：12/18打ち合わせ）',
            '承認後（審査は12/17）',
            '日程未定 → 12/17に再確認',
            '日程未定 → 12/17は未確定',
            '日程未定 → 12/17で確定予定',
            'リリース予定（参考：12/17の会議）',
            'リリース予定（12/17の会議）',
            '（12/17）25:00まで',
            '（12/17）15:00〜11:00',
            '年内の実施は不可。日程は未定。',
            '年内の作業は不可。日程は未定。',
            '年内には対応できない',
            '12/17（来年内の最終便）',
            '年内（12/17の復旧関連）',
        ] as $due) {
            self::assertNull(ProjectTrendSchedule::fromDueCell($due, $source), $due);
        }
        foreach (['12/18（時刻未定）', '12/18（担当者の記載なし）', '12/18 期限要確認', '（12/17）まで'] as $due) {
            self::assertSame($due, ProjectTrendSchedule::fromDueCell($due, $source)['timing'] ?? null, $due);
        }
        self::assertSame('2026-12-17', ProjectTrendSchedule::fromDueCell('期限：（12/17）', $source)['end_date']);
    }

    #[DataProvider('explicitDeadlines')]
    public function testExplicitDeadlineKeepsItsDateAndContext(string $due, string $label): void
    {
        self::assertSame([
            'start_date' => '2026-12-17', 'end_date' => '2026-12-17', 'timing' => $label,
        ], ProjectTrendSchedule::fromDueCell($due, new DateTimeImmutable('2026-12-14')));
    }

    public static function explicitDeadlines(): array
    {
        return [
            ['12/17（年内最終便）', '12/17（年内最終便）'],
            ['年内最終便（12/17）', '年内最終便（12/17）'],
            ['12/17（年内最終便）15:00', '12/17（年内最終便）15:00'],
            ['（12/17）15:00まで', '（12/17）15:00まで'],
            ['期限：（2026-12-17）午後3時まで', '期限:（12/17）午後3時まで'],
            ['リリース予定（12/17）', 'リリース予定（12/17）'],
            ['日程未定 → 12/17で確定', '日程未定 → 12/17で確定'],
            ['不明点の回答期限：12/17', '不明点の回答期限:12/17'],
        ];
    }

    public function testOnlyClearlyDatedPastDeferralsWithASeparateTaskAreIgnored(): void
    {
        $source = new DateTimeImmutable('2026-12-14');
        foreach ([
            '修正を公開する。12/10便は見送り。' => true,
            '公開（12/10の週次便は見送り）' => true,
            '１２月１０日便を見送った。今回は公開する。' => true,
            '2026-12-10便は見送り、今週の便でリリースする。' => true,
            '12/10（木）便は見送り。12/17にリリース予定。' => true,
            '12/10便は見送り。12/17はリリースなしで設定のみ変更。' => true,
            '12/10はリリースなしでした。修正を公開する。' => true,
            '今回は見送らない。予定どおりリリースする。' => true,
            '12/10便は見送り。理由はテストが未実施。' => false,
            '12/10便は見送り。12/11に公開。' => false,
            '12/10便は見送り。今回もリリースを行わない。' => false,
            '12/10便は見送り。今回もリリース無し。' => false,
            '12/10はリリースなしでした。' => false,
            '12/10便は見送り。' => false,
            '12/10便は見送り（承認待ち）' => false,
            '公開。12/10に見送りを決定。' => false,
            '公開。12/10便は見送り。今回も見送り。' => false,
            '公開。12/14便は見送り。' => false,
            '公開。12/15便は見送り。' => false,
            '公開。11/31便は見送り。' => false,
        ] as $task => $expected) {
            self::assertSame($expected, ProjectTrendSchedule::onlyPastDeferrals($task, $source, '2026-12-14'), $task);
        }
    }

    public function testYearTargetsKeepTheYearAndQualifiersWithoutExpandingTheLabel(): void
    {
        $source = new DateTimeImmutable('2026-12-14');
        foreach ([
            ['2026年内が目標（遅れる場合は年明け）', 2026, '2026年内が目標（遅れる場合は年明け）'],
            ['２０２６年内に実施', 2026, '2026年内に実施'],
            ['年内に提出予定', 2026, '2026年内に提出予定'],
            ['本年内が目標', 2026, '2026年内が目標'],
            ['来年内が目標', 2027, '2027年内が目標'],
            ['2025年内', 2025, '2025年内'],
        ] as [$due, $year, $label]) {
            self::assertSame([
                'start_date' => "$year-01-01", 'end_date' => "$year-12-31", 'timing' => $label,
            ], ProjectTrendSchedule::fromDueCell($due, $source), $due);
        }
        self::assertSame('12/31まで', ProjectTrendSchedule::fromDueCell('2026年末まで', $source)['timing']);
    }

    public function testDueCellResolvesMatchingAnnotationsAndRetainsTimingConditions(): void
    {
        $source = new DateTimeImmutable('2026-12-14T16:00:00+07:00');
        foreach ([
            '明日（2026/12/15）まで' => '12/15まで',
            '明日（12/15 15:00）まで' => '12/15 15:00まで',
            '明日（12/15（火））まで' => '12/15（火）まで',
            '12/15（明日）まで' => '12/15まで',
            '12/15（明日）15:00まで' => '12/15 15:00まで',
            '明日（2026-12-15）まで' => '12/15まで',
            '明日（2026-12-15（火） 15:00）まで（仮）' => '12/15（火） 15:00まで（仮）',
            '明日 午後3時（１２／１５ １５：００）まで' => '12/15 午後3時まで',
            '明日（12/15 9:00〜11:00）予定' => '12/15 9:00〜11:00予定',
            '明日 9:00〜11:00（12/15 09:00〜11:00）' => '12/15 9:00〜11:00',
            '本日中（12月14日）' => '12/14中',
            '来週（12/21〜12/27）' => '12/21〜12/27',
            '12/16(水)〜12/18(金)' => '12/16(水)〜12/18(金)',
            '2026-12-17 週次便の予定' => '12/17 週次便の予定',
            '12/17 週次リリース' => '12/17 週次リリース',
            '12/17 週' => null,
            '2026-12-16 09:00〜2026-12-16 11:00' => '12/16 09:00〜12/16 11:00',
            '2026-12-16 09:00〜2026-12-18 11:00まで' => '12/16 09:00〜12/18 11:00まで',
            '明日（12/16）' => null,
            '明日（2026-12-16 15:00）まで' => null,
            '明日（12/15（月））まで' => null,
            '12/15（明後日）まで' => null,
            '明日 15:00（12/15 16:00）まで' => null,
            '明日（12/15 15:00）午前11時まで' => null,
            '明日（12/15 15:60）まで' => null,
            '来週（12/21〜12/25）' => null,
            '12/15と12/18' => null,
        ] as $cell => $expected) {
            self::assertSame($expected, ProjectTrendSchedule::fromDueCell($cell, $source)['timing'] ?? null, $cell);
        }
    }

    public function testDueCellValidatesClockRangesWithinEachDay(): void
    {
        $source = new DateTimeImmutable('2026-12-14');
        foreach ([
            '12/15 09:00〜11:00' => '12/15 09:00〜11:00',
            '12/15 23:30〜12/16 01:00' => '12/15 23:30〜12/16 01:00',
            '明日15時〜明後日11時' => '12/15 15時〜12/16 11時',
            '明日15:00〜明後日11:00' => '12/15 15:00〜12/16 11:00',
            '明日 午後3時半〜午後4時' => '12/15 午後3時半〜午後4時',
            '明日 2時間の予定' => '12/15 2時間の予定',
            '12/15 15:00〜12/15 11:00' => null,
            '12/15 15:00〜11:00' => null,
            '12/15 15:01〜15:00' => null,
            '12/15 午後3時半〜午後3時' => null,
            '明日15時〜明日11時' => null,
            '12/15 25:00' => null,
            '12/15 12:60' => null,
            '12/15 15:0' => null,
            '12/15 25:00〜12/16 11:00' => null,
            '12/15 15:00〜12/16 11:90' => null,
            '12/15 15:00〜24:00' => null,
            '12/15 午後13時' => null,
            '12/15 15時60分' => null,
            '12/15 11:00または15:00' => null,
        ] as $cell => $expected) {
            self::assertSame($expected, ProjectTrendSchedule::fromDueCell($cell, $source)['timing'] ?? null, $cell);
        }
    }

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
