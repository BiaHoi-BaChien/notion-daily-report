<?php

declare(strict_types=1);

namespace App;

interface NotionClientInterface
{
    /**
     * @param array<int, string> $filterPropertyIds
     * @param array<string, mixed> $filter
     * @param array<int, array<string, string>> $sorts
     * @param MeetingRunBudget|null $budget Shared accounting for every request made by this operation.
     * @return array<int, array<string, mixed>>
     */
    public function queryDataSource(
        string $dataSourceId,
        array $filterPropertyIds = [],
        array $filter = [],
        array $sorts = [],
        ?int $maxResults = null,
        ?MeetingRunBudget $budget = null
    ): array;

    /**
     * @param MeetingRunBudget|null $budget Shared accounting for the related-page request.
     * @return array<string, mixed>
     */
    public function retrievePage(string $pageId, ?MeetingRunBudget $budget = null): array;

    /** @return array<string, mixed> Notion page_markdown response, including completeness flags. */
    public function retrievePageMarkdown(string $pageId, MeetingRunBudget $budget): array;

    /**
     * @param MeetingRunBudget|null $budget Shared request, block, nesting, and elapsed-time accounting.
     * @param (callable(array<string, mixed>): (BlockTraversal|bool))|null $descendInto Called after yielding each parent.
     *        True reads the children and false skips them.
     *        FinishAfterChildren reads that subtree and stops traversal at every ancestor.
     * @return iterable<int, array<string, mixed>> Flattened blocks, iterated on demand when a budget is supplied.
     */
    public function retrieveBlockChildren(
        string $blockId,
        ?MeetingRunBudget $budget = null,
        ?callable $descendInto = null
    ): iterable;

    /**
     * @param array<string, mixed> $properties
     * @param array<int, array<string, mixed>> $children
     * @return array<string, mixed>
     */
    public function createPage(string $dataSourceId, array $properties, array $children = [], ?string $markdown = null): array;
}
