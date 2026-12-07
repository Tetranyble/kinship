<?php

namespace Tetranyble\Kinship\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;
use Tetranyble\Kinship\Audit\AuditLog;
use Tetranyble\Kinship\Audit\ResourceReference;
use Tetranyble\Kinship\Contracts\AuthorizationContextResolver;
use Tetranyble\Kinship\Models\Activity;
use Tetranyble\Kinship\Support\WorkspaceConfiguration;

/** Manual activity tracking for any Eloquent model; no RBAC trait required. */
trait HasAuditTimeline
{
    public function auditWorkspace(): ?string
    {
        $context = app(AuthorizationContextResolver::class)->resolve($this);
        $workspace = $context->workspaceScope(app(WorkspaceConfiguration::class));

        if ($workspace === null) {
            throw new RuntimeException('Kinship cannot resolve the activity subject workspace.');
        }

        return ResourceReference::storageWorkspace($workspace);
    }

    public function auditActor(): ?Model
    {
        $guard = config('kinship.audit.actor_guard');
        if ($guard === null) {
            return null;
        }
        if (! is_string($guard) || $guard === '') {
            throw new RuntimeException('Kinship audit.actor_guard must be null or a non-empty guard name.');
        }
        $actor = auth()->guard($guard)->user();
        if ($actor !== null && ! $actor instanceof Model) {
            throw new RuntimeException('The configured audit guard must return an Eloquent model.');
        }

        return $actor;
    }

    public function auditReference(?string $workspace = null): string
    {
        return ResourceReference::for($this, $workspace ?? $this->auditWorkspace());
    }

    /** Same resource identity, without requiring callers to compute the hash. */
    public function activityReference(?string $workspace = null): string
    {
        return $this->auditReference($workspace);
    }

    /** Eloquent virtual attribute: opt into serialization with append('audit_ref'). */
    public function getAuditRefAttribute(): ?string
    {
        return $this->getKey() === null ? null : $this->auditReference();
    }

    /** @return Builder<Activity> Trusted query; caller must authorize reads. */
    public function auditTimeline(?string $workspace = null): Builder
    {
        $workspace ??= $this->auditWorkspace();

        return app(AuditLog::class)->timeline($workspace, $this->auditReference($workspace));
    }

    /** @return Builder<Activity> */
    public function activityTimeline(?string $workspace = null): Builder
    {
        return $this->auditTimeline($workspace);
    }

    /**
     * @param  array<string, mixed>  $changes
     * @param  array<string, mixed>  $meta
     */
    public function recordActivity(string $type, ?Model $actor = null,
        ?string $description = null, array $changes = [], array $meta = [], ?string $workspace = null): ?string
    {
        if (! AuditLog::enabled()) {
            return null;
        }

        return $this->recordAudit($workspace ?? $this->auditWorkspace(), $type, $actor ?? $this->auditActor(),
            $description, $changes, $meta);
    }

    /**
     * Existing explicit-workspace API; trusted callers supply the correct workspace and actor.
     *
     * @param  array<string, mixed>  $changes
     * @param  array<string, mixed>  $meta
     */
    public function recordAudit(?string $workspace, string $type, ?Model $actor = null,
        ?string $description = null, array $changes = [], array $meta = []): ?string
    {
        return app(AuditLog::class)->record($this, $workspace, $type, $actor, $description, $changes, $meta);
    }
}
