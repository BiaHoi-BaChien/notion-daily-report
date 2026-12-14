<?php

declare(strict_types=1);

namespace Tests;

final class MeetingTableFixture
{
    /** @param list<list<string|array>> $rows */
    public static function blocks(array $rows): array
    {
        $blocks = [
            ['id' => 'heading', 'type' => 'heading_2', 'heading_2' => [
                'rich_text' => [['plain_text' => 'タスクの期限・予定']],
            ]],
            ['id' => 'table', 'type' => 'table', 'has_children' => true,
                'table' => ['table_width' => 4, 'has_column_header' => true]],
        ];
        array_unshift($rows, ['期限・予定', 'プロジェクト名・案件名', 'タスク内容', '担当']);
        foreach ($rows as $index => $row) {
            $blocks[] = [
                'id' => 'row-' . $index, 'type' => 'table_row', 'parent' => ['block_id' => 'table'],
                'table_row' => ['cells' => array_map(
                    static fn (string|array $cell): array => is_array($cell) ? $cell : [['plain_text' => $cell]],
                    $row
                )],
            ];
        }
        return $blocks;
    }
}
