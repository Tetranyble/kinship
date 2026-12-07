<?php

namespace Tetranyble\Kinship\Events;

/** Immutable activity snapshot emitted after the subject transaction commits, if any. */
final readonly class ActivityOccurred
{
    /**
     * @param  array<string, mixed>  $changes
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        public string $uuid,
        public ?string $workspaceId,
        public string $reference,
        public string $subjectType,
        public string $subjectId,
        public ?string $unitId,
        public string $type,
        public string $outcome,
        public ?string $description,
        public array $changes,
        public array $meta,
        public string $occurredAt,
        public bool $persisted,
        public ?string $actorId = null,
        public ?string $actorType = null,
    ) {}

    /**
     * Explicit mapping for external stores; no live models or generic event attributes.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'uuid' => $this->uuid,
            'workspace_id' => $this->workspaceId,
            'reference' => $this->reference,
            'subject_type' => $this->subjectType,
            'subject_id' => $this->subjectId,
            'actor_id' => $this->actorId,
            'actor_type' => $this->actorType,
            'unit_id' => $this->unitId,
            'type' => $this->type,
            'outcome' => $this->outcome,
            'description' => $this->description,
            'changes' => $this->changes,
            'meta' => $this->meta,
            'occurred_at' => $this->occurredAt,
        ];
    }
}
