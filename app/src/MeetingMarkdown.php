<?php

declare(strict_types=1);

namespace App;

use App\Exception\PropertyExtractionException;

/** Convert Notion Markdown v2 to the plain source lines used for evidence checks. */
final class MeetingMarkdown
{
    public static function content(array $page, MeetingRunBudget $budget): string
    {
        if (($page['truncated'] ?? null) !== false) {
            throw new PropertyExtractionException('truncated_or_missing_flag');
        }
        if (($page['unknown_block_ids'] ?? null) !== []) {
            throw new PropertyExtractionException('unknown_blocks');
        }
        if (!empty($page['warnings']) || !is_string($page['markdown'] ?? null)) {
            throw new PropertyExtractionException('incomplete_markdown');
        }

        $text = $page['markdown'];
        // Keep URL-only references out of the model input and ineligible as verbatim evidence.
        $text = preg_replace('~<https?://[^>\s]+>~i', '&lt;URL&gt;', $text);
        // Leave ambiguous structures to the block reader. Never send raw XML attributes or transcripts.
        if (preg_match('~<(?:unknown|table|link-preview|custom-block|meeting-notes-section-transcript)\b|```~i', $text)) {
            throw new PropertyExtractionException('unsupported_markdown');
        }
        $text = preg_replace('~<(page|database|folder)\b[^>]*>[^<]*</\1>~i', '', $text);
        $text = preg_replace('~<br\s*/?>~i', "\n", $text);
        $text = preg_replace_callback('~<todo\b[^>]*\bchecked="(true|false)"[^>]*>(.*?)</todo>~is', static function (array $m): string {
            $prefix = strtolower($m[1]) === 'true' ? '[x] ' : '[ ] ';
            return "\n" . $prefix . preg_replace('/\R/u', "\n" . $prefix, trim($m[2])) . "\n";
        }, $text);
        $text = preg_replace('~</?(?:p|quote|toggle|li|ul|ol|columns?|callout|meeting-notes(?:-section-(?:notes|summary))?)\b[^>]*>~i', "\n", $text);
        $text = preg_replace_callback('~<h([1-4])\b[^>]*>~i', static fn (array $m): string =>
            "\n" . str_repeat('#', (int) $m[1]) . ' ', $text);
        $text = preg_replace('~</h[1-4]>~i', "\n", $text);
        $text = preg_replace('~</?(?:b|i|u|span|mention)\b[^>]*>~i', '', $text);
        if ($text === null || preg_match('~</?[a-z][^>]*>~i', $text)) {
            throw new PropertyExtractionException('unsupported_tag');
        }

        $lines = [];
        $bytes = 0;
        $checked = false;
        foreach (preg_split('/\R/u', $text) as $raw) {
            $line = trim($raw);
            if ($line === '') {
                $checked = false;
                continue;
            }
            $budget->assertActive();
            $line = preg_replace('/^(?:>\h*)+/u', '', $line);
            $line = preg_replace('/^(?:[-+*]|\d+[.)])\h+/u', '', $line, 1, $bullet);
            if ($bullet || str_starts_with($line, '#')) {
                $checked = false;
            }
            if (preg_match('/^\[([xX ])\]\h*/u', $line, $match)) {
                $checked = $match[1] !== ' ';
                $line = ($checked ? '' : '[ ] ') . substr($line, strlen($match[0]));
            }
            // A continuation line of a completed task must never become a new actionable item.
            $line = preg_replace('~!?\[([^\]]*)\]\((?:[^()\s]|\([^()]*\))*+\)~u', '$1', $line);
            if ($line === null || str_contains($line, '](')) {
                throw new PropertyExtractionException('unresolved_link');
            }
            $line = preg_replace('/(\*\*|__|`)(.+?)\1/u', '$2', $line);
            $line = html_entity_decode(trim($line), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $line = preg_replace('~https?://[^\s<>]+~iu', '<URL>', $line);
            if (str_ends_with($line, '\\')) {
                $line = rtrim(substr($line, 0, -1));
            }
            if ($line === '') {
                continue;
            }
            if ($checked || str_contains($line, '~~')) {
                $line = '[x] ' . $line;
            }
            $bytes += strlen($line) + ($lines === [] ? 0 : 1);
            $budget->assertMeetingBytes($bytes);
            $lines[] = $line;
        }
        return implode("\n", $lines);
    }
}
