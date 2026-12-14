<?php

declare(strict_types=1);

namespace App;

use DateTimeImmutable;
use DateTimeZone;

final class MeetingTaskTable
{
    private const HEADING = 'タスクの期限・予定';
    private const HEADING_TYPES = ['heading_1', 'heading_2', 'heading_3', 'heading_4'];
    private const COLUMNS = ['期限・予定', 'プロジェクト名・案件名', 'タスク内容', '担当'];

    /** @return list<array{row_id:int,due:string,project:string,task:string,assignee:string}> */
    public static function read(NotionClientInterface $notion, string $pageId, MeetingRunBudget $budget, DateTimeZone $timezone): array
    {
        $rows = [];
        $bytes = 0;
        $header = true;
        foreach (self::tableRows($notion, $pageId, $budget) as $cells) {
            if (!is_array($cells) || !array_is_list($cells) || count($cells) !== count(self::COLUMNS)
                || !array_all($cells, static fn (mixed $cell): bool => is_array($cell))
            ) {
                if ($header) {
                    return [];
                }
                continue;
            }
            if ($header) {
                if (array_map(self::plainText(...), $cells) !== self::COLUMNS) {
                    return [];
                }
                $header = false;
                continue;
            }
            $task = self::plainText($cells[2]);
            if (in_array($task, ['', '—', '該当なし'], true)) {
                continue;
            }
            $row = [
                'row_id' => count($rows) + 1,
                'due' => self::dueText($cells[0], $timezone),
                'project' => self::plainText($cells[1]),
                'task' => $task,
                'assignee' => self::plainText($cells[3]),
            ];
            $bytes += strlen(json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            $budget->assertMeetingBytes($bytes);
            $rows[] = $row;
        }
        return $rows;
    }

    /** @return \Generator<int, list<array>> */
    private static function tableRows(NotionClientInterface $notion, string $pageId, MeetingRunBudget $budget): \Generator
    {
        // A flattened stream can contain nested sections. Match the heading and table under the same parent.
        $sections = [];
        $tableId = null;
        $descendInto = static function (array $block) use (&$tableId): BlockTraversal {
            $type = $block['type'] ?? '';
            if ($type === 'table') {
                return $tableId === $block['id'] ? BlockTraversal::FinishAfterChildren : BlockTraversal::SkipChildren;
            }
            return in_array($type, self::HEADING_TYPES, true) || in_array($type, ['column_list', 'column', 'callout', 'toggle'], true)
                ? BlockTraversal::ReadChildren : BlockTraversal::SkipChildren;
        };
        foreach ($notion->retrieveBlockChildren($pageId, $budget, $descendInto) as $block) {
            $budget->assertActive();
            $type = $block['type'] ?? '';
            $parent = $block['parent']['block_id'] ?? $block['parent']['page_id'] ?? null;
            if ($tableId !== null) {
                if ($type !== 'table_row' || ($parent !== null && $parent !== $tableId)) {
                    return;
                }
                yield $block['table_row']['cells'] ?? [];
                continue;
            }
            $parent ??= $pageId;
            if (in_array($type, self::HEADING_TYPES, true)) {
                unset($sections[$parent]);
                if (self::plainText($block[$type]['rich_text'] ?? []) === self::HEADING) {
                    // An empty toggle still owns only its children, never a following sibling table.
                    $toggle = $block[$type]['is_toggleable'] ?? $block['has_children'] ?? false;
                    if (!$toggle) {
                        $sections[$parent] = true;
                    } elseif (isset($block['id'])) {
                        $sections[$block['id']] = true;
                    }
                }
            } elseif ($type === 'table' && isset($sections[$parent])) {
                if (($block['has_children'] ?? true) === false) {
                    return;
                }
                $tableId = $block['id'] ?? '';
            }
        }
    }

    private static function plainText(array $chunks): string
    {
        $text = '';
        foreach ($chunks as $chunk) {
            $text .= $chunk['plain_text'] ?? $chunk['text']['content'] ?? '';
        }
        // A URL may span multiple rich-text chunks. Only keep the visible label of a named link.
        $text = preg_replace('~<https?://[^>\s]+>|https?://[^\s<>]+~iu', '<URL>', $text);
        return trim(preg_replace('/\R/u', ' ', $text));
    }

    private static function dueText(array $chunks, DateTimeZone $timezone): string
    {
        // The displayed @Today / @Tomorrow label may change as the note ages.
        foreach ($chunks as $index => $chunk) {
            $mention = $chunk['mention'] ?? [];
            if (($mention['type'] ?? '') !== 'date') {
                continue;
            }
            $date = $mention['date'] ?? [];
            $zone = $date['time_zone'] ?? null;
            $start = self::dateText($date['start'] ?? '', $zone, $timezone);
            $end = isset($date['end']) ? self::dateText($date['end'], $zone, $timezone) : null;
            if ($start === '' || $end === '') {
                return '';
            }
            $chunks[$index]['plain_text'] = $end === null ? $start : $start . '〜' . $end;
        }
        // A clock after a date mention may span several rich-text fragments.
        $text = preg_replace('/(\d{4}-\d{2}-\d{2})(?=[0-9０-９]{1,2}[:：時])/u', '$1 ', self::plainText($chunks));
        return str_ireplace(['@Today', '@Tomorrow', '@Yesterday'], ['今日', '明日', '昨日'], $text);
    }

    private static function dateText(string $value, ?string $zone, DateTimeZone $reportZone): string
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) {
            return $value;
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?(?:Z|[+-]\d{2}:?\d{2})?$/D', $value)) {
            return '';
        }
        try {
            // An explicit offset in the timestamp takes precedence over the named source zone.
            $sourceZone = $zone === null ? $reportZone : new DateTimeZone($zone);
            $date = new DateTimeImmutable($value, $sourceZone);
            if (DateTimeImmutable::getLastErrors() !== false) {
                return '';
            }
            return $date->setTimezone($reportZone)->format('Y-m-d H:i');
        } catch (\DateException) {
            return '';
        }
    }
}
