<?php

declare(strict_types=1);

namespace App;

use DateTimeImmutable;

final class ProjectTrendSchedule
{
    private const YEAR = '(?:[0-9]+年|一昨年|昨年|去年|今年|来年|再来年)';
    private const MONTH = '(?:[0-9]+月|先月|今月|来月|再来月)';
    private const MONTH_PART = '(?:[0-9]+日|第[0-9]+週|末日?)';
    private const WEEK = '(?:先週|今週|来週|再来週)';
    private const WEEKDAYS = ['月' => 0, '火' => 1, '水' => 2, '木' => 3, '金' => 4, '土' => 5, '日' => 6];
    private const RANGE_SEPARATOR = '(?:[〜～~－–—-]|から)';
    private const WEEKDAY_LABEL = '[（(]([月火水木金土日])(?:曜(?:日)?)?[）)]';
    private const DATE = '(?<![0-9])(?:' . self::YEAR . '?' . self::MONTH . self::MONTH_PART . '?'
        . '|' . self::YEAR . '(?:末|内)?|本?年内|月末|一昨日|昨日|今日|本日|明後日|明日'
        . '|' . self::WEEK . '(?:の?[月火水木金土日]曜(?:日)?)?'
        . '|[0-9]{4}[-/][0-9]+[-/][0-9]+|[0-9]+/[0-9]+|[0-9]+日(?!間))';
    private const CLOCK = '(?:(午前|午後)\s*)?([0-9]+)(?::([0-9:]*)|時(?!間)(?:([0-9]+)分|(半))?)';
    private const CLOCK_SPAN = self::CLOCK . '(?:\s*' . self::RANGE_SEPARATOR . '\s*' . self::CLOCK . ')?';
    private const ANNOTATION_CONTENT = '(?:[^（）()]++|[（(][^（）()]*[）)])*';
    private const DUE_LABEL = '(?:期限・予定|期限|期日|日程|日時|予定日?|納期|締切|リリース予定日?)';
    private const NO_RELEASE = 'リリース[はがもを]?(?:(?:なし|無し)(?:です|でした|(?!で))|ない|無い|しない|しません|しなかった|行わない|行いません|不可(?!欠))';

    /** @return array{start_date:string,end_date:string,timing:string}|null */
    public static function fromEvidence(string $evidence, DateTimeImmutable $source): ?array
    {
        return self::parse(self::normalize($evidence), $source, false);
    }

    private static function hasDeferral(string $text): bool
    {
        // 「見送らず実施」 and 「リリースなしで設定変更」 describe work going ahead.
        return preg_match('#見送(?!ら(?:ず|ない|なかった|ぬ)|りません)|' . self::NO_RELEASE . '#u', $text) === 1
            || self::rulesOutYearTarget($text);
    }

    /** Only a separate, dated notice like 「12/10便は見送り」 can refer to a previous release. */
    public static function onlyPastDeferrals(string $task, DateTimeImmutable $source, string $before): bool
    {
        if (!self::hasDeferral($task)) {
            return true;
        }
        $notice = '#(?:^|[。．.!！、,，;；（(])\h*(' . self::DATE . ')\h*'
            . '(' . self::WEEKDAY_LABEL . ')?\h*(?:の?(?:週次便|便|分|回))?\h*'
            . '(?:(?:の?リリース)?[はもを]\h*見送(?:り(?:ました)?|った)|[はもの]?\h*' . self::NO_RELEASE . ')'
            . '\h*(?=$|[。．.!！、,，;；）)])#uD';
        $remaining = preg_replace_callback($notice, static function (array $match) use ($source, $before): string {
            $period = self::period($match[1], $source);
            return $period !== null && $period[1]->format('Y-m-d') < $before
                && self::matchesWeekday($match[2] ?? '', $period[0]) ? '' : $match[0];
        }, self::normalize($task));
        if (self::hasDeferral($remaining)) {
            return false;
        }
        // A reason, status or another past release does not establish a separate current task.
        foreach (preg_split('/[。．.!！、,，;；]+/u', $remaining, -1, PREG_SPLIT_NO_EMPTY) as $clause) {
            $clause = trim($clause);
            if (preg_match('/^(?:理由|原因|経緯|背景|前回)/u', $clause)
                || !preg_match('/(?<!未)(?:する|します|行う|行います|リリース|公開|反映|適用|配信|移行|実施|変更)(?:予定|方針)?[\h）)]*$/uD', $clause)
            ) {
                continue;
            }
            if (preg_match('#^(' . self::DATE . ')(?:' . self::WEEKDAY_LABEL . ')?(?:便)?[にはも]#u', $clause, $date)) {
                $period = self::period($date[1], $source);
                if ($period === null || $period[1]->format('Y-m-d') < $before) {
                    continue;
                }
            }
            return true;
        }
        return false;
    }

    /** @return array{start_date:string,end_date:string,timing:string}|null */
    public static function fromDueCell(string $due, DateTimeImmutable $source): ?array
    {
        $due = trim(self::normalize($due));
        if (self::hasDeferral($due)) {
            return null;
        }
        // A date in an explanatory note cannot fill in an unspecified deadline.
        $primary = trim(preg_replace('#[（(]' . self::ANNOTATION_CONTENT . '[）)]#u', ' ', $due));
        if (self::isUnspecified($primary)) {
            return null;
        }
        // A parenthesized deadline may stand alone, e.g. 「期限：（12/17）」 or 「（12/17）まで」.
        if ($primary !== $due && !preg_match('#' . self::DATE . '#u', $primary) && !self::isParenthesizedDeadline($due)) {
            return null;
        }
        // Check both dates before removing an annotation. A weekday can be nested inside it.
        $pattern = '#\s*[（(]\s*(' . self::DATE . self::ANNOTATION_CONTENT . ')[）)]#u';
        if (!preg_match($pattern, $due, $annotation, PREG_OFFSET_CAPTURE)) {
            return self::parse($due, $source, true);
        }
        [$label, $offset] = $annotation[0];
        $inside = trim($annotation[1][0]);
        $before = substr($due, 0, $offset);
        $after = substr($due, $offset + strlen($label));
        $outside = self::appendLabel($before, $after);
        $outer = self::parse($outside, $source, true);
        $inner = self::parse($inside, $source, true);
        if ($outer === null || $inner === null) {
            return self::parse($due, $source, true);
        }
        if ($outer['start_date'] !== $inner['start_date'] || $outer['end_date'] !== $inner['end_date']) {
            // In 「12/17（年内最終便）」 the year qualifies the date. Keep the label and validate the whole cell.
            if (str_contains($inside, '年内') || (str_contains($outside, '年内') && self::isParenthesizedDeadline(trim($label)))) {
                [$year, $specific] = str_contains($inside, '年内') ? [$inner, $outer] : [$outer, $inner];
                if ($year['start_date'] <= $specific['start_date'] && $specific['end_date'] <= $year['end_date']) {
                    return self::parse($due, $source, true, ignoreYearTarget: true);
                }
            }
            return null;
        }
        $outerTimes = self::dueTimes($outside);
        $innerTimes = self::dueTimes($inside);
        if ($outerTimes !== [] && $innerTimes !== []) {
            if ($outerTimes !== $innerTimes) {
                return null;
            }
            $inside = trim(preg_replace('#' . self::CLOCK_SPAN . '#u', '', $inside));
        }
        // Keep the more detailed label, including any time, weekday or deadline.
        $span = self::DATE . '(?:\s*' . self::RANGE_SEPARATOR . '\s*' . self::DATE . ')?';
        if (preg_match('#^' . $span . '$#uD', $inside)) {
            return $outer;
        }
        $merged = preg_replace_callback('#' . $span . '#u', static fn () => $inside, $outside, 1);
        return self::parse($merged, $source, true);
    }

    private static function isUnspecified(string $primary): bool
    {
        // 「不明点の回答期限」 names the task. 「日程未定 → 12/17で確定」 records a subsequent decision.
        $missing = '(?:記載なし|記載無し|未記載|未定(?!事項|項目)|不明(?!点|事項|箇所)|該当なし)';
        return preg_match('#^\h*(?:' . self::DUE_LABEL . '\h*(?:は|の|:)?\h*)?' . $missing . '#u', $primary) === 1
            && !preg_match('#' . self::DATE . '\h*[にで]?\h*(?:確定|決定)(?:した|しました)?(?:$|[。！、\h])#u', $primary);
    }

    private static function isParenthesizedDeadline(string $due): bool
    {
        $date = self::DATE . '(?:\h*' . self::WEEKDAY_LABEL . ')?';
        $time = '(?:\h*' . self::CLOCK_SPAN . ')?';
        return preg_match('#^(?:' . self::DUE_LABEL . '\h*:?\h*)?[（(]\h*' . $date
            . '(?:\h*' . self::RANGE_SEPARATOR . '\h*' . $date . ')?' . $time . '\h*(?:まで)?[）)]'
            . $time . '\h*(?:まで|予定)?$#uD', $due) === 1;
    }

    private static function rulesOutYearTarget(string $text): bool
    {
        return preg_match('/年内\h*(?:の|に|での|には|は)?(?:実施|対応|作業|移行|公開|リリース|納品|完了)?(?:の?予定)?[はがもを]?\h*'
            . '(?:不可(?!欠)|対象外|できない|できません|しない|しません|行わない|見込めず|未定|不明|なし|無し)/u', $text) === 1;
    }

    private static function normalize(string $evidence): string
    {
        return strtr($evidence, [
            '０' => '0', '１' => '1', '２' => '2', '３' => '3', '４' => '4', '５' => '5',
            '６' => '6', '７' => '7', '８' => '8', '９' => '9', '：' => ':', '／' => '/',
        ]);
    }

    private static function appendLabel(string $date, string $label): string
    {
        return $date . (preg_match('/^[0-9]/', $label) ? ' ' : '') . $label;
    }

    /** @return array{start_date:string,end_date:string,timing:string}|null */
    private static function parse(string $evidence, DateTimeImmutable $source, bool $preserveDueText, bool $ignoreYearTarget = false): ?array
    {
        $source = $source->setTime(0, 0);
        // These references need context beyond one date or describe a recurring schedule.
        if (preg_match('/前年|翌年|同年|前月|翌月|同月|前日|翌日|同日|毎[年月週日]/u', $evidence)) {
            return null;
        }
        // Read the longest expression first. In particular, a year is part of the date, even if invalid.
        preg_match_all('#' . self::DATE . '#u', $evidence, $matches, PREG_OFFSET_CAPTURE);
        $dates = $matches[0];
        if ($ignoreYearTarget) {
            $dates = array_values(array_filter($dates, static fn (array $date): bool => !str_ends_with($date[0], '年内')));
        }
        $count = count($dates);
        if ($count !== 1 && $count !== 2) {
            return null;
        }
        [[$firstToken, $firstOffset]] = $dates;
        $prefix = substr($evidence, 0, $firstOffset);
        if (preg_match('#(?:[0-9][./-]|年|[〜～~－–—]|未定から)\s*$#u', $prefix)) {
            return null;
        }
        $first = self::period($firstToken, $source);
        if ($first === null) {
            return null;
        }
        [$start, $end] = $first;
        [$lastToken, $lastOffset] = $dates[$count - 1];
        $tail = substr($evidence, $lastOffset + strlen($lastToken));
        // 「週次便」 describes the release, while a trailing 「週」 leaves the date ambiguous.
        if (preg_match('#^\s*(?:' . self::RANGE_SEPARATOR . '|[/年月曜]|週(?!次)|度|の?(?:翌|末|初|上旬|中旬|下旬|第)|以降|以前|以後|より前|より後)#u', $tail)
            || (preg_match('#^[0-9]#', $tail) && !preg_match('#^[0-9]{1,2}[:時]#u', $tail))) {
            return null;
        }
        $rangeStartLabel = '';
        if ($count === 2) {
            $between = substr($evidence, $firstOffset + strlen($firstToken), $lastOffset - $firstOffset - strlen($firstToken));
            $timedRange = '#^(\s*(?:' . self::WEEKDAY_LABEL . '\s*)?(?:' . self::CLOCK . ')?)\s*' . self::RANGE_SEPARATOR . '\s*$#uD';
            if ($preserveDueText && preg_match($timedRange, $between, $parts)) {
                $rangeStartLabel = $parts[1];
            } elseif (!preg_match('#^\s*' . self::RANGE_SEPARATOR . '\s*$#uD', $between)) {
                return null;
            }
            $second = self::period($lastToken, $source, $start);
            if ($second === null || $second[0] < $start || $second[1] < $end) {
                return null;
            }
            $end = $second[1];
        }
        $format = $start->format('Y') === $end->format('Y') && $start->format('Y') === $source->format('Y') ? 'n/j' : 'Y/n/j';
        $timing = $start->format($format);
        if ($preserveDueText && $count === 1 && str_ends_with($firstToken, '年内')) {
            // Use the full year for expiry checks, but keep the target wording in the report.
            $timing = $start->format('Y年内');
        } elseif ($start != $end || trim($rangeStartLabel) !== '') {
            $timing = self::appendLabel($timing, $rangeStartLabel) . '〜' . $end->format($format);
        } elseif (!$preserveDueText) {
            $timing .= self::clockSuffix($tail);
        }
        if ($preserveDueText) {
            $times = self::dueTimes($evidence);
            if ($times === null || ($start == $end && count($times) === 2 && $times[1] < $times[0])
                || !self::matchesWeekday($rangeStartLabel, $start)
                || (($start == $end || $count === 2) && !self::matchesWeekday($tail, $end))
            ) {
                return null;
            }
            // A due cell may also specify a condition or deadline, e.g. 明日まで（期限）.
            $timing = $prefix . self::appendLabel($timing, $tail);
        }
        return ['start_date' => $start->format('Y-m-d'), 'end_date' => $end->format('Y-m-d'), 'timing' => $timing];
    }

    /** @return array{DateTimeImmutable,DateTimeImmutable}|null */
    private static function period(string $token, DateTimeImmutable $source, ?DateTimeImmutable $rangeStart = null): ?array
    {
        $days = ['一昨日' => -2, '昨日' => -1, '今日' => 0, '本日' => 0, '明日' => 1, '明後日' => 2];
        if (isset($days[$token])) {
            $day = $source->modify($days[$token] . ' days');
            return [$day, $day];
        }
        if (preg_match('#^(' . self::WEEK . ')(?:の?([月火水木金土日])曜日?)?$#uD', $token, $m)) {
            $week = ['先週' => -1, '今週' => 0, '来週' => 1, '再来週' => 2][$m[1]];
            $monday = $source->modify('monday this week')->modify("$week weeks");
            if (isset($m[2])) {
                $day = $monday->modify(self::WEEKDAYS[$m[2]] . ' days');
                return [$day, $day];
            }
            return [$monday, $monday->modify('+6 days')];
        }
        if (preg_match('#^([0-9]{1,2})/([0-9]{1,2})$#D', $token, $m)) {
            $month = (int) $m[1];
            return self::day(self::inferredYear($month, $rangeStart ?? $source), $month, (int) $m[2], $source);
        }
        if (preg_match('#^([0-9]{4})([-/])([0-9]{1,2})\2([0-9]{1,2})$#D', $token, $m)) {
            return self::day((int) $m[1], (int) $m[3], (int) $m[4], $source);
        }
        if (preg_match('#^([0-9]{1,2})日$#uD', $token, $m) && $rangeStart !== null) {
            return self::day((int) $rangeStart->format('Y'), (int) $rangeStart->format('n'), (int) $m[1], $source);
        }
        return self::japaneseMonthPeriod($token, $source, $rangeStart);
    }

    /** @return array{DateTimeImmutable,DateTimeImmutable}|null */
    private static function japaneseMonthPeriod(string $token, DateTimeImmutable $source, ?DateTimeImmutable $rangeStart): ?array
    {
        if ($token === '月末') {
            $token = '今月末';
        }
        if (str_ends_with($token, '年内')) {
            $token = in_array($token, ['年内', '本年内'], true) ? '今年' : substr($token, 0, -strlen('内'));
        }
        $pattern = '#^(?<year>' . self::YEAR . ')?(?<month>' . self::MONTH . ')?(?<part>' . self::MONTH_PART . ')?$#uD';
        if (!preg_match($pattern, $token, $m, PREG_UNMATCHED_AS_NULL)) {
            return null;
        }
        $years = ['一昨年' => -2, '昨年' => -1, '去年' => -1, '今年' => 0, '来年' => 1, '再来年' => 2];
        $year = (int) $source->format('Y');
        if (isset($years[$m['year'] ?? ''])) {
            $year += $years[$m['year']];
        } elseif ($m['year'] !== null) {
            if (!preg_match('#^[0-9]{4}年$#uD', $m['year']) || (int) $m['year'] < 1) {
                return null;
            }
            $year = (int) $m['year'];
        }
        if ($m['month'] === null) {
            if ($m['year'] === null || !in_array($m['part'], [null, '末'], true)) {
                return null;
            }
            $last = $source->setDate($year, 12, 31);
            return [$m['part'] === '末' ? $last : $source->setDate($year, 1, 1), $last];
        }
        $months = ['先月' => -1, '今月' => 0, '来月' => 1, '再来月' => 2];
        if (isset($months[$m['month']])) {
            if ($m['year'] !== null) {
                return null;
            }
            $first = $source->modify('first day of this month')->modify($months[$m['month']] . ' months');
        } else {
            $month = (int) $m['month'];
            if (!preg_match('#^[0-9]{1,2}月$#uD', $m['month']) || !checkdate($month, 1, $year)) {
                return null;
            }
            if ($m['year'] === null) {
                $year = self::inferredYear($month, $rangeStart ?? $source);
            }
            $first = $source->setDate($year, $month, 1);
        }
        $last = $first->modify('last day of this month');
        $part = $m['part'];
        if ($part === null || $part === '末' || $part === '末日') {
            return [$part === null ? $first : $last, $last];
        }
        if (str_starts_with($part, '第')) {
            if (!preg_match('#^第([1-5])週$#uD', $part, $week)) {
                return null;
            }
            $weekStart = $first->modify('+' . (((int) $week[1] - 1) * 7) . ' days');
            return $weekStart > $last ? null : [$weekStart, min($last, $weekStart->modify('+6 days'))];
        }
        return preg_match('#^[0-9]{1,2}日$#uD', $part)
            ? self::day((int) $first->format('Y'), (int) $first->format('n'), (int) $part, $source) : null;
    }

    private static function inferredYear(int $month, DateTimeImmutable $anchor): int
    {
        return (int) $anchor->format('Y') + ((int) $anchor->format('n') >= 10 && $month <= 3 ? 1 : 0);
    }

    /** @return array{DateTimeImmutable,DateTimeImmutable}|null */
    private static function day(int $year, int $month, int $day, DateTimeImmutable $source): ?array
    {
        if (!checkdate($month, $day, $year)) {
            return null;
        }
        $date = $source->setDate($year, $month, $day);
        return [$date, $date];
    }

    private static function matchesWeekday(string $label, DateTimeImmutable $date): bool
    {
        return !preg_match('#^\s*' . self::WEEKDAY_LABEL . '#u', $label, $match)
            || self::WEEKDAYS[$match[1]] === (int) $date->format('N') - 1;
    }

    /** @return list<int>|null Minutes since midnight, or null for invalid or ambiguous times. */
    private static function dueTimes(string $text): ?array
    {
        $count = preg_match_all('#' . self::CLOCK . '#u', $text, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        if ($count > 2 || ($count === 2 && !preg_match('#' . self::CLOCK . '\s*' . self::RANGE_SEPARATOR . '#u', $text))) {
            return null;
        }
        $times = [];
        foreach ($matches as $match) {
            $minutes = self::clockMinutes($match);
            if ($minutes === null) {
                return null;
            }
            $times[] = $minutes;
        }
        return $times;
    }

    private static function clockMinutes(array $m): ?int
    {
        $hour = (int) $m[2];
        $minute = $m[5] !== null ? 30 : (int) ($m[3] ?? $m[4] ?? 0);
        if (strlen($m[2]) > 2 || ($m[3] !== null && !preg_match('/^[0-9]{2}$/D', $m[3]))
            || strlen($m[4] ?? '') > 2 || $minute > 59 || $hour > 23 || ($m[1] !== null && $hour > 12)
        ) {
            return null;
        }
        if ($m[1] !== null) {
            $hour = $hour % 12 + ($m[1] === '午後' ? 12 : 0);
        }
        return $hour * 60 + $minute;
    }

    private static function clockSuffix(string $tail): string
    {
        // Only display a clock attached to this day; durations and clock intervals stay in the quoted text.
        $pattern = '#^\s*(?:の|に)?\s*' . self::CLOCK . '(?![0-9:間分半])#u';
        if (!preg_match($pattern, $tail, $m, PREG_UNMATCHED_AS_NULL)) {
            return '';
        }
        $afterTime = substr($tail, strlen($m[0]));
        if (preg_match('#^\s*' . self::RANGE_SEPARATOR . '|[0-9](?::[0-9]{2}|時(?!間))#u', $afterTime)) {
            return '';
        }
        $minutes = self::clockMinutes($m);
        return $minutes === null ? '' : sprintf(' %d:%02d', intdiv($minutes, 60), $minutes % 60);
    }
}
