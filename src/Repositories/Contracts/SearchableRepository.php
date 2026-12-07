<?php

namespace Tetranyble\Kinship\Repositories\Contracts;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * @template TModel of Model
 */
interface SearchableRepository
{
    /**
     * Start a fresh query constrained by the supplied search terms.
     *
     * @param  array<int, string>  $additionalColumns
     * @return Builder<TModel>
     */
    public function search(?string $terms = null, array $additionalColumns = []): Builder;
}
