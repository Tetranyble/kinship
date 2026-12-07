<?php

namespace Tetranyble\Kinship\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use RuntimeException;
use Tetranyble\Kinship\Contracts\Workspace;
use Tetranyble\Kinship\Support\WorkspaceConfiguration;

/** @template TModel of \Tetranyble\Kinship\Models\StructureModel @extends Factory<TModel> */
abstract class StructureFactory extends Factory
{
    public function forWorkspace(Workspace|int|string|null $workspace): static
    {
        $identifier = $workspace instanceof Workspace ? $workspace->getWorkspaceIdentifier() : $workspace;

        return $this->state(fn (): array => ['workspace_id' => $this->scope($identifier)]);
    }

    protected function scope(int|string|null $identifier): string
    {
        $configuration = app(WorkspaceConfiguration::class);
        $enabled = $configuration->enabledFor();
        if (! $enabled && $identifier !== null && $identifier !== $configuration->globalScopeValue) {
            throw new RuntimeException('Use global organizational fixtures when workspaces are disabled.');
        }

        return $configuration->scopeValue($identifier, $enabled)
            ?? throw new RuntimeException('Provide an explicit workspace for organizational fixtures.');
    }

    protected function namedAttributes(): array
    {
        return [
            'name' => $this->faker->words(3, true),
            'slug' => $this->faker->unique()->slug(3),
            'description' => $this->faker->sentence(),
        ];
    }
}
