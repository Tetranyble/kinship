<?php

namespace Tetranyble\Kinship\Tests\Fixtures;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Tetranyble\Kinship\Concerns\HasAuthorizationContext;
use Tetranyble\Kinship\Contracts\AuthorizableResource;
use Tetranyble\Kinship\Models\Unit;

class ContractRequisition extends ProtectedRequisition implements AuthorizableResource
{
    use HasAuthorizationContext;

    protected $fillable = ['unit_id', 'requested_by', 'reviewed_by'];

    /**
     * @var array<string, mixed>
     */
    protected $casts = ['reviewed_by' => 'array'];

    /** @return BelongsTo<Unit, $this> */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function authorizationActors(): array
    {
        return [
            'requested' => $this->getAttribute('requested_by'),
            'reviewed' => $this->getAttribute('reviewed_by'),
        ];
    }
}
