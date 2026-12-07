<?php

namespace Tetranyble\Kinship\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Str;
use RuntimeException;
use Tetranyble\Kinship\Audit\AuditLog;
use Tetranyble\Kinship\Audit\ResourceReference;
use Tetranyble\Kinship\Contracts\AuthorizationContextResolver;
use Tetranyble\Kinship\Contracts\Group;
use Tetranyble\Kinship\Models\Activity;
use Tetranyble\Kinship\Models\Role;
use Tetranyble\Kinship\Models\StructureModel;
use Tetranyble\Kinship\Support\WorkspaceConfiguration;
use Tetranyble\Kinship\Support\WorkspaceIsolation;

/** @extends Factory<Activity> */
class ActivityFactory extends Factory
{
    protected $model = Activity::class;

    public function definition(): array
    {
        return [
            'uuid' => (string) Str::ulid(),
            'workspace_id' => null,
            'subject_type' => null,
            'subject_id' => null,
            'actor_type' => null,
            'actor_id' => null,
            'unit_id' => null,
            'type' => 'model.updated',
            'outcome' => 'success',
            'description' => $this->faker->sentence(),
            'changes' => ['before' => [], 'after' => []],
            'meta' => [],
            'occurred_at' => now()->utc(),
        ];
    }

    public function forSubject(Model $subject): static
    {
        if (! $subject->exists || $subject->getKey() === null) {
            throw new RuntimeException('Activity fixtures require a persisted subject.');
        }
        $workspace = match (true) {
            method_exists($subject, 'auditWorkspace') => $subject->auditWorkspace(),
            $subject instanceof Role, $subject instanceof Group => app(WorkspaceIsolation::class)->scopeOf($subject),
            $subject instanceof StructureModel => $subject->getAttribute('workspace_id'),
            default => app(AuthorizationContextResolver::class)->resolve($subject)->workspaceScope(app(WorkspaceConfiguration::class)),
        };
        if ($workspace === null && ! method_exists($subject, 'auditWorkspace')) {
            throw new RuntimeException('Cannot resolve the activity fixture workspace.');
        }

        return $this->state([
            'workspace_id' => ResourceReference::storageWorkspace($workspace),
            'subject_type' => $subject->getMorphClass(),
            'subject_id' => (string) $subject->getKey(),
        ]);
    }

    public function performedBy(Model $actor): static
    {
        if (! $actor->exists || $actor->getKey() === null) {
            throw new RuntimeException('Activity fixtures require a persisted actor.');
        }

        return $this->state(['actor_type' => $actor->getMorphClass(), 'actor_id' => (string) $actor->getKey()]);
    }

    public function system(): static
    {
        return $this->state(['actor_type' => null, 'actor_id' => null]);
    }

    public function global(): static
    {
        return $this->state(['workspace_id' => null]);
    }

    public function allowed(): static
    {
        return $this->state(['outcome' => 'allowed']);
    }

    public function denied(): static
    {
        return $this->state(['outcome' => 'denied']);
    }

    public function configure(): static
    {
        return $this->afterMaking(function (Activity $activity): void {
            $activity->setAttribute('reference', ResourceReference::fromIdentity(
                $activity->getAttribute('workspace_id'),
                (string) $activity->getAttribute('subject_type'),
                $activity->getAttribute('subject_id'),
            ));
        });
    }

    /** Use the real append service, never disable model guards or write raw fixtures. */
    protected function store($results): void
    {
        if (! AuditLog::persistenceEnabled()) {
            throw new RuntimeException('Activity factory create() requires local activity persistence. Use make() for event-only tests.');
        }
        foreach ($results as $activity) {
            $subject = $this->resolveModel($activity->subject_type, $activity->subject_id);
            $actor = $this->resolveModel($activity->actor_type, $activity->actor_id, true);
            $uuid = app(AuditLog::class)->record(
                subject: $subject,
                workspace: $activity->workspace_id,
                type: $activity->type,
                actor: $actor,
                description: $activity->description,
                changes: $activity->changes ?? [],
                meta: $activity->meta ?? [],
                unitId: $activity->unit_id,
                outcome: $activity->outcome,
            );
            $saved = $activity->newQuery()->where('uuid', $uuid)->firstOrFail();
            $activity->setRawAttributes($saved->getAttributes(), true);
            $activity->setConnection($saved->getConnectionName());
            $activity->exists = true;
            $activity->wasRecentlyCreated = true;
        }
    }

    private function resolveModel(?string $type, ?string $id, bool $nullable = false): ?Model
    {
        if ($nullable && $type === null && $id === null) {
            return null;
        }
        $class = $type === null ? null : (Relation::getMorphedModel($type) ?? $type);
        if ($class === null || $id === null || ! is_a($class, Model::class, true)) {
            throw new RuntimeException('Activity fixtures require a valid model identity.');
        }

        return $class::query()->findOrFail($id);
    }
}
