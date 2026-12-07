<?php

namespace Tetranyble\Kinship\Repositories\Concerns;

use Illuminate\Database\Eloquent\Builder;

/**
 * Adds a repository-owned search query for the repository's model.
 *
 * @template TModel of \Illuminate\Database\Eloquent\Model
 */
trait Searchable
{
    /**
     * Start a fresh query and constrain it using every word in the search term.
     * Each word must match at least one searchable column.
     *
     * @param  array<int, string>  $additionalColumns
     * @return Builder<TModel>
     */
    public function search(?string $terms = null, array $additionalColumns = []): Builder
    {
        $columns = array_values(array_unique([
            ...$this->searchableColumns(),
            ...$additionalColumns,
        ]));

        $query = $this->query();

        if ($terms === null || $terms === '' || $columns === []) {
            return $query;
        }

        $words = array_filter(explode(' ', trim($terms)));

        return $query->where(function (Builder $query) use ($words, $columns): void {
            foreach ($words as $word) {
                $query->where(function (Builder $query) use ($word, $columns): void {
                    foreach ($columns as $column) {
                        $query->orWhere($column, 'like', '%'.$word.'%');
                    }
                });
            }
        });
    }

    /** @return array<int, string> */
    protected function searchableColumns(): array
    {
        return $this->searchableColumns;
    }
}
