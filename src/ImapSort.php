<?php

namespace DirectoryTree\Imap;

class ImapSort
{
    /**
     * The sort criteria.
     *
     * @var array<int, ImapSortCriterion>
     */
    public array $criteria;

    /**
     * Define the sort criteria in order of precedence.
     */
    public function __construct(ImapSortCriterion $criterion, ImapSortCriterion ...$criteria)
    {
        $this->criteria = [$criterion, ...$criteria];
    }

    /**
     * Add a sort criterion.
     */
    public function add(ImapSortCriterion $criterion): static
    {
        $this->criteria[] = $criterion;

        return $this;
    }

    /**
     * Get the IMAP SORT criteria.
     */
    public function toImap(): string
    {
        return implode(' ', array_map(
            fn (ImapSortCriterion $criterion) => $criterion->toImap(),
            $this->criteria,
        ));
    }
}
