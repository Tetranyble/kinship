<?php

// Framework-free contract and context checks. Not a substitute for Eloquent integration tests.

namespace Illuminate\Database\Eloquent {
    class Model
    {
        public function __construct(public $id = 101, public $workspace = 'bank') {}

        public function getKey()
        {
            return $this->id;
        }

        public function getMorphClass()
        {
            return static::class;
        }

        public function __get($key)
        {
            return $key === 'audit_ref' ? $this->getAuditRefAttribute() : null;
        }

        public static function saving($callback) {}

        public static function deleting($callback) {}

        public static function created($callback) {}

        public static function updated($callback) {}

        public static function deleted($callback) {}
    }
    class Builder {}
}

namespace {
    use Illuminate\Database\Eloquent\Model;
    use Tetranyble\Kinship\Audit\ResourceReference;
    use Tetranyble\Kinship\Concerns\LogsAuditChanges;
    use Tetranyble\Kinship\Contracts\Auditable;
    use Tetranyble\Kinship\Contracts\AuthorizationContextResolver;
    use Tetranyble\Kinship\Support\AuthorizationContext;
    use Tetranyble\Kinship\Support\WorkspaceConfiguration;

    foreach (['Contracts/Auditable', 'Contracts/AuthorizationContextResolver', 'Support/AuthorizationContext', 'Support/WorkspaceConfiguration', 'Audit/ResourceReference', 'Concerns/HasAuditTimeline', 'Concerns/LogsAuditChanges'] as $file) {
        require __DIR__.'/../src/'.$file.'.php';
    }
    function config($key, $default = null)
    {
        return $default;
    }
    function app($class)
    {
        return match ($class) {
            AuthorizationContextResolver::class => new class implements AuthorizationContextResolver
            {
                public function resolve(Model $subject): AuthorizationContext
                {
                    return new AuthorizationContext($subject->workspace !== 'global', $subject->workspace);
                }
            },
            WorkspaceConfiguration::class => new WorkspaceConfiguration(null, null, 'tenant_id', 'workspace_id', 'workspace_id', '__kinship_global__'),
        };
    }
    class Resource extends Model implements Auditable
    {
        use LogsAuditChanges;

        public function auditAttributes(): array
        {
            return ['title'];
        }
    }
    class OtherResource extends Resource {}
    class ExplicitResource extends Resource
    {
        public function auditWorkspace(): string
        {
            return 'custom';
        }

        public function auditActor(): ?Model
        {
            return new Model(42);
        }
    }
    class MissingContract extends Model
    {
        use LogsAuditChanges;

        public function auditAttributes(): array
        {
            return ['title'];
        }
    }
    function verify($name, $value)
    {
        if (! $value) {
            throw new RuntimeException($name);
        } echo "PASS: $name\n";
    }
    $resource = new Resource;
    Resource::bootLogsAuditChanges();
    verify('contract defaults satisfy interface', $resource instanceof Auditable && $resource->auditActor() === null && $resource->auditAttributes() === ['title']);
    verify('configured context resolver workspace reused', $resource->auditWorkspace() === 'bank');
    verify('property and method same stable reference', $resource->audit_ref === $resource->auditReference() && $resource->audit_ref === ResourceReference::for($resource, 'bank'));
    verify('activity reference alias matches accessor', $resource->activityReference() === $resource->audit_ref);
    verify('workspace separation', $resource->audit_ref !== (new Resource(101, 'other'))->audit_ref);
    verify('model separation', $resource->audit_ref !== (new OtherResource)->audit_ref);
    verify('single workspace default', (new Resource(101, 'global'))->auditWorkspace() === null);
    verify('explicit workspace argument compatible', $resource->auditReference('other') === ResourceReference::for($resource, 'other'));
    verify('custom model hooks', (new ExplicitResource)->auditWorkspace() === 'custom' && (new ExplicitResource)->auditActor()->getKey() === 42);
    verify('unsaved model property null', (new Resource(null))->audit_ref === null);
    try {
        (new Resource(101, null))->auditReference();
        throw new LogicException('expected unresolved workspace rejection');
    } catch (RuntimeException $e) {
        verify('unresolved workspace rejected', str_contains($e->getMessage(), 'workspace'));
    }
    try {
        MissingContract::bootLogsAuditChanges();
        throw new RuntimeException('expected missing contract rejection');
    } catch (LogicException $e) {
        verify('automatic trait requires contract', str_contains($e->getMessage(), 'Auditable'));
    }
}
