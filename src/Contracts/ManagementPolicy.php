<?php

namespace Tetranyble\Kinship\Contracts;

use Illuminate\Database\Eloquent\Model;

/** Optional host restrictions. Cannot override Kinship's built-in denials. */
interface ManagementPolicy
{
    /**
     * @param  list<Model>  $targets
     * @param  array<string, mixed>  $attributes
     */
    public function allows(Model $actor, string $action, array $targets, array $attributes): bool;
}
