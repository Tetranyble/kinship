<?php

namespace Tetranyble\Kinship\Database\Factories;

use Illuminate\Database\Eloquent\Model;
use RuntimeException;
use Tetranyble\Kinship\Contracts\AuthorizationContextResolver;
use Tetranyble\Kinship\Models\Membership;
use Tetranyble\Kinship\Models\Position;
use Tetranyble\Kinship\Models\Unit;
use Tetranyble\Kinship\Support\KinshipModels;
use Tetranyble\Kinship\Support\WorkspaceConfiguration;

/** @extends StructureFactory<Membership> */
class MembershipFactory extends StructureFactory
{
    protected $model = Membership::class;

    public function definition(): array
    {
        return [
            'workspace_id' => fn () => $this->scope(null),
            (string) config('kinship.columns.user_foreign_key', 'user_id') => fn () => throw new RuntimeException('Provide an existing user with forUser() or for($user, \'user\').'),
            'unit_id' => fn (array $attributes) => Unit::factory()->forWorkspace($attributes['workspace_id'])->create()->getKey(),
            'position_id' => null,
            'reports_to_id' => null,
            'is_primary' => null,
            'status' => 'active',
            'starts_at' => now()->subDay(),
            'ends_at' => null,
        ];
    }

    public function forUser(Model $user): static
    {
        $class = KinshipModels::user();
        if (! $user instanceof $class || ! $user->exists || $user->getKey() === null) {
            throw new RuntimeException('Provide a persisted configured Kinship user.');
        }

        return $this->state([
            (string) config('kinship.columns.user_foreign_key', 'user_id') => $user->getKey(),
            'workspace_id' => app(AuthorizationContextResolver::class)->resolve($user)->workspaceScope(app(WorkspaceConfiguration::class)),
        ]);
    }

    public function forUnit(Unit $unit): static
    {
        return $this->state(['workspace_id' => $unit->workspace_id, 'unit_id' => $unit->getKey()]);
    }

    public function forPosition(Position $position): static
    {
        return $this->state(['workspace_id' => $position->workspace_id, 'unit_id' => $position->unit_id, 'position_id' => $position->getKey()]);
    }

    public function reportsTo(Membership $supervisor): static
    {
        return $this->state(['reports_to_id' => $supervisor->getKey()]);
    }

    public function primary(): static
    {
        return $this->state(['is_primary' => true]);
    }

    public function active(): static
    {
        return $this->state(fn () => ['status' => 'active', 'starts_at' => now()->subDay(), 'ends_at' => null]);
    }

    public function inactive(): static
    {
        return $this->suspended();
    }

    public function suspended(): static
    {
        return $this->state(['status' => 'suspended', 'is_primary' => null]);
    }

    public function ended(): static
    {
        return $this->state(fn () => ['status' => 'ended', 'starts_at' => now()->subDays(2), 'ends_at' => now()->subDay(), 'is_primary' => null]);
    }

    public function expired(): static
    {
        return $this->state(fn () => ['status' => 'active', 'starts_at' => now()->subDays(2), 'ends_at' => now()->subDay(), 'is_primary' => null]);
    }

    public function future(): static
    {
        return $this->state(fn () => ['status' => 'active', 'starts_at' => now()->addDay(), 'ends_at' => null, 'is_primary' => null]);
    }
}
