<?php

namespace Tetranyble\Kinship\Contracts;

use Illuminate\Database\Eloquent\Model;

/** A model's explicit, trusted activity metadata and attribute allowlist. */
interface Auditable
{
    public function auditWorkspace(): ?string;

    /** @return list<string> */
    public function auditAttributes(): array;

    public function auditActor(): ?Model;
}
