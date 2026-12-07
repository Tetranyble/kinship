<?php

namespace Tetranyble\Kinship\Repositories\Eloquents;

use Illuminate\Database\Eloquent\Builder;
use Tetranyble\Kinship\Models\Membership;
use Tetranyble\Kinship\Repositories\Concerns\WorkspaceScoped;
use Tetranyble\Kinship\Repositories\Contracts\BaseRepository;

/** @extends BaseRepository<Membership> */
class MembershipRepository extends BaseRepository
{
    /** @use WorkspaceScoped<Membership> */
    use WorkspaceScoped;

    public function __construct()
    {
        parent::__construct(new Membership);
    }

    protected function workspaceColumn(): string
    {
        return 'workspace_id';
    }

    /**
     * @return Builder<Membership>
     */
    public function activeAt(int|string|null $workspace, ?\DateTimeInterface $at = null): Builder
    {
        $query = $this->forWorkspace($workspace);

        return $query->getModel()->scopeActive($query, $at);
    }
}
