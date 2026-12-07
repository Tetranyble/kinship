<?php

// Minimal boundary doubles; exercises the real middleware, not the Laravel router or duty engine.

namespace Illuminate\Database\Eloquent {
    class Model
    {
        public bool $exists = true;

        public function __construct(public int $id = 1) {}

        public function getKey(): int
        {
            return $this->id;
        }

        public function getKeyName(): string
        {
            return 'id';
        }

        public function is($model): bool
        {
            return $model instanceof static && $this->id === $model->id;
        }

        public function qualifyColumn($key): string
        {
            return $key;
        }

        public function getKeyType(): string
        {
            return 'int';
        }

        public function getRouteKeyName(): string
        {
            return 'id';
        }

        public function getAttribute($key): mixed
        {
            return $this->$key ?? null;
        }

        public function resolveRouteBinding($value, $key = null): ?self
        {
            return null;
        }

        public function relationLoaded($key): bool
        {
            return isset($this->$key);
        }

        public function isRelation($key): bool
        {
            return method_exists($this, $key);
        }

        public function getRelationValue($key): mixed
        {
            return $this->$key ?? null;
        }
    }
}

namespace Illuminate\Database\Eloquent\Relations {
    class Relation
    {
        private mixed $value = null;

        public function __construct(private int $owner) {}

        public function getRelated(): \LookupRecord
        {
            return new \LookupRecord;
        }

        public function where($key, $value): self
        {
            $this->value = $value;

            return $this;
        }

        public function first(): ?\LookupRecord
        {
            $child = $this->getRelated();

            return $this->owner === 2 && ($this->value === $child->uuid || (string) $this->value === '1') ? $child : null;
        }
    }
}

namespace Illuminate\Http {
    class Request
    {
        public function __construct(private mixed $actor, private array $route, public array $input = []) {}

        public function user(): mixed
        {
            return $this->actor;
        }

        public function route($key): mixed
        {
            return $this->route[$key] ?? null;
        }

        public function expectsJson(): bool
        {
            return true;
        }
    }
}

namespace Tetranyble\Kinship\Models {
    use Illuminate\Database\Eloquent\Model;

    class Unit extends Model {}
}

namespace Tetranyble\Kinship\Support {
    class KinshipModels
    {
        public static function user(): string
        {
            return \Actor::class;
        }
    }
}

namespace Tetranyble\Kinship\Duties {
    class DutyGuard
    {
        public static function enabled(): bool
        {
            return \config('kinship.segregation.enabled', false);
        }
    }
}

namespace {
    use Illuminate\Database\Eloquent\Model;
    use Illuminate\Database\Eloquent\Relations\Relation;
    use Illuminate\Http\Request;
    use Tetranyble\Kinship\Concerns\HasAuthorizationContext;
    use Tetranyble\Kinship\Concerns\ResolvesRouteResource;
    use Tetranyble\Kinship\Contracts\AuthorizableResource;
    use Tetranyble\Kinship\Contracts\ResourceAuthorizationResolver;
    use Tetranyble\Kinship\Contracts\RouteResourceResolver;
    use Tetranyble\Kinship\Duties\DutyRules;
    use Tetranyble\Kinship\Http\Middleware\DutyMiddleware;
    use Tetranyble\Kinship\Http\Middleware\ScopedPermissionMiddleware;
    use Tetranyble\Kinship\Models\Unit;
    use Tetranyble\Kinship\Support\ResourceAuthorizationContext;

    foreach (['Audit/AuditLog', 'Contracts/AuthorizableResource', 'Concerns/HasAuthorizationContext', 'Resources/ResourceContextResolver', 'Contracts/RouteResourceResolver', 'Concerns/ResolvesRouteResource', 'Resources/RouteResourceLocator', 'Duties/DutyRules', 'Contracts/ResourceAuthorizationResolver', 'Support/ResourceAuthorizationContext', 'Http/Middleware/ResolvesAuthenticatedUser', 'Http/Middleware/ResourceAuthorizationMiddleware', 'Http/Middleware/ScopedPermissionMiddleware', 'Http/Middleware/DutyMiddleware'] as $file) {
        require __DIR__.'/../src/'.$file.'.php';
    }
    class Actor extends Model
    {
        public int $checks = 0;

        public function hasPermissionAt(string $permission, Unit $scope): bool
        {
            $this->checks++;

            return $permission === 'requisition.view' && $scope->id === 2;
        }

        public function allowsDuty(string $permission, Unit $scope, array $performedBy): bool
        {
            $this->checks++;

            return $permission === 'requisition.approve' && $scope->id === 2
                && (new DutyRules([], ['requisition.approve' => ['distinct_from' => ['requested']]]))->distinct($permission, $this->id, $performedBy);
        }
    }
    class Record extends Model
    {
        public function __construct(public Unit $unit, public array $history)
        {
            parent::__construct();
        }
    }
    class Resolver implements ResourceAuthorizationResolver
    {
        public function resolve(Model $resource): ?ResourceAuthorizationContext
        {
            return $resource instanceof Record ? new ResourceAuthorizationContext($resource->unit, $resource->history) : null;
        }
    }
    class NativeRecord extends Record implements AuthorizableResource
    {
        use HasAuthorizationContext;

        public function authorizationActors(): array
        {
            return $this->history;
        }
    }
    class CustomRecord extends Record implements AuthorizableResource
    {
        public function authorizationContext(): ?ResourceAuthorizationContext
        {
            return new ResourceAuthorizationContext($this->unit, $this->history);
        }
    }
    class LookupRecord extends NativeRecord
    {
        public string $uuid = '01ARZ3NDEKTSV4RRFFQ69G5FAV';

        public static int $lookups = 0;

        public function __construct()
        {
            parent::__construct(new Unit(2), ['requested' => 6]);
        }

        public function getRouteKeyName(): string
        {
            return 'uuid';
        }

        public function resolveRouteBinding($value, $key = null): ?Model
        {
            self::$lookups++;

            return $this;
        }
    }
    class NestedResolver implements RouteResourceResolver
    {
        public function resolve(Request $request, Model $actor, string $parameter, int|string $identifier): ?Model
        {
            return $request->route('parent') === '2' && $identifier === '1' && $actor->id === 5 ? new LookupRecord : null;
        }
    }
    class ParentRecord extends Model
    {
        public function resolveRouteBinding($value, $key = null): ?Model
        {
            return new self((int) $value);
        }

        public function children(): Relation
        {
            return new Relation($this->id);
        }
    }
    class TraitResolver implements RouteResourceResolver
    {
        use ResolvesRouteResource;

        public function resolve(Request $request, Model $actor, string $parameter, int|string $identifier): ?Model
        {
            return $this->resolveWithin($request, 'parent', $identifier, fn ($parent, $child) => (string) $parent === '2' && $child === (new LookupRecord)->uuid ? new LookupRecord : null);
        }
    }
    class DenyResolver implements ResourceAuthorizationResolver
    {
        public function resolve(Model $resource): ?ResourceAuthorizationContext
        {
            return null;
        }
    }
    $GLOBALS['settings'] = ['kinship.organization.enabled' => true, 'kinship.segregation.enabled' => true, 'kinship.middleware.resources' => [Record::class => Resolver::class]];
    function config($key, $default = null)
    {
        return $GLOBALS['settings'][$key] ?? $default;
    }
    function app($class)
    {
        return new $class;
    }
    function response()
    {
        return new class
        {
            public function json($payload, $code)
            {
                return $code;
            }
        };
    }
    function check(string $label, bool $passed): void
    {
        if (! $passed) {
            throw new RuntimeException($label);
        }
        echo "PASS: $label\n";
    }
    $actor = new Actor(5);
    $unit = new Unit(2);
    $other = new Unit(3);
    $record = new Record($unit, ['requested' => 6]);
    $own = new Record($unit, ['requested' => 5]);
    $edge = new ScopedPermissionMiddleware;
    $duty = new DutyMiddleware;
    $next = fn ($request) => 200;
    $request = fn ($value, $input = []) => new Request($actor, ['requisition' => $value], $input);
    check('unauthenticated denied', $edge->handle(new Request(null, ['requisition' => $record]), $next, 'requisition.view', 'requisition') === 403 && $actor->checks === 0);
    check('bound resource allowed', $edge->handle($request($record), $next, 'requisition.view', 'requisition') === 200);
    check('wrong scope ignores input', $edge->handle($request(new Record($other, []), ['unit_id' => 2]), $next, 'requisition.view', 'requisition') === 403);
    check('direct unit allowed', $edge->handle($request($unit), $next, 'requisition.view', 'requisition') === 200);
    check('unbound ID denied', $edge->handle($request(1), $next, 'requisition.view', 'requisition') === 403);
    check('missing parameter denied', $edge->handle($request($record), $next, 'requisition.view', 'missing') === 403);
    check('extra arguments denied', $edge->handle($request($record), $next, 'requisition.view', 'requisition', 'extra') === 403);
    check('wildcard denied', $edge->handle($request($record), $next, '*', 'requisition') === 403);
    check('unregistered model denied', $edge->handle($request(new Model), $next, 'requisition.view', 'requisition') === 403);
    $unsaved = new Record($unit, []);
    $unsaved->exists = false;
    check('unsaved resource denied', $edge->handle($request($unsaved), $next, 'requisition.view', 'requisition') === 403);
    $unsavedUnit = new Unit(2);
    $unsavedUnit->exists = false;
    check('unsaved unit denied', $edge->handle($request(new Record($unsavedUnit, [])), $next, 'requisition.view', 'requisition') === 403);
    check('duty allowed with trusted history', $duty->handle($request($record), $next, 'requisition.approve', 'requisition') === 200);
    check('self-approval denies spoofed input', $duty->handle($request($own, ['performedBy' => ['requested' => 6]]), $next, 'requisition.approve', 'requisition') === 403);
    check('missing history denied by duty actor', $duty->handle($request(new Record($unit, [])), $next, 'requisition.approve', 'requisition') === 403);
    $native = new NativeRecord($unit, ['requested' => [6, 7]]);
    check('contract and trait resolve without registration', $edge->handle($request($native), $next, 'requisition.view', 'requisition') === 200);
    check('trait multi-actor duty allowed', $duty->handle($request($native), $next, 'requisition.approve', 'requisition') === 200);
    check('trait multi-actor duty denied', $duty->handle($request(new NativeRecord($unit, ['requested' => [6, '5', 7]])), $next, 'requisition.approve', 'requisition') === 403);
    check('custom contract implementation', $edge->handle($request(new CustomRecord($unit, [])), $next, 'requisition.view', 'requisition') === 200);
    $GLOBALS['settings']['kinship.middleware.resources'][NativeRecord::class] = DenyResolver::class;
    check('configured denial does not fall back to trait', $edge->handle($request($native), $next, 'requisition.view', 'requisition') === 403);
    $uuid = (new LookupRecord)->uuid;
    check('explicit class resolves scalar without configuration', $edge->handle($request($uuid), $next, 'requisition.view', 'requisition', LookupRecord::class) === 200);
    check('explicit class preserves original scalar', $edge->handle($request($uuid), fn ($req) => $req->route('requisition'), 'requisition.view', 'requisition', LookupRecord::class) === $uuid);
    check('explicit class duty resolves scalar', $duty->handle($request($uuid), $next, 'requisition.approve', 'requisition', LookupRecord::class) === 200);
    check('explicit class rejects integer fallback', $edge->handle($request('1'), $next, 'requisition.view', 'requisition', LookupRecord::class) === 403);
    $lookups = LookupRecord::$lookups;
    check('explicit class reuses matching bound model', $edge->handle($request(new LookupRecord), $next, 'requisition.view', 'requisition', LookupRecord::class) === 200 && LookupRecord::$lookups === $lookups);
    check('explicit class rejects mismatched bound model', $edge->handle($request($record), $next, 'requisition.view', 'requisition', LookupRecord::class) === 403);
    check('non-model class is not a valid selector', $edge->handle($request($uuid), $next, 'requisition.view', 'requisition', NestedResolver::class) === 403);
    check('client cannot supply model selector', $edge->handle($request($uuid, ['model' => LookupRecord::class]), $next, 'requisition.view', 'requisition') === 403);
    $GLOBALS['settings']['kinship.middleware.route_resources'] = [LookupRecord::class => ['model' => LookupRecord::class, 'key' => 'id']];
    check('exact configured alias retains precedence', $edge->handle($request('1'), $next, 'requisition.view', 'requisition', LookupRecord::class) === 200);
    $GLOBALS['settings']['kinship.middleware.route_resources'] = [
        'requisition' => LookupRecord::class,
        'legacy' => ['model' => LookupRecord::class, 'key' => 'id'],
        'nested' => NestedResolver::class,
    ];
    $uuid = (new LookupRecord)->uuid;
    check('raw ULID uses model route key', $edge->handle($request($uuid), $next, 'requisition.view', 'requisition') === 200);
    check('controller retains original scalar', $edge->handle($request($uuid), fn ($req) => $req->route('requisition'), 'requisition.view', 'requisition') === $uuid);
    check('no implicit fallback to integer key', $edge->handle($request('1'), $next, 'requisition.view', 'requisition') === 403);
    check('explicit legacy key allowed', $edge->handle($request('1'), $next, 'requisition.view', 'requisition', 'legacy') === 200);
    $lookups = LookupRecord::$lookups;
    check('malformed integer rejected before lookup', $edge->handle($request('1abc'), $next, 'requisition.view', 'requisition', 'legacy') === 403 && LookupRecord::$lookups === $lookups);
    check('coerced UUID rejected', $edge->handle($request(strtolower($uuid)), $next, 'requisition.view', 'requisition') === 403);
    check('raw duty uses persisted history', $duty->handle($request($uuid, ['requested_by' => 5]), $next, 'requisition.approve', 'requisition') === 200);
    check('unknown explicit alias denies bound model', $edge->handle($request($record), $next, 'requisition.view', 'requisition', 'unknown') === 403);
    check('explicit model alias rejects wrong bound type', $edge->handle($request($record), $next, 'requisition.view', 'requisition', 'legacy') === 403);
    check('custom nested resolver allowed', $edge->handle(new Request($actor, ['parent' => '2', 'requisition' => '1']), $next, 'requisition.view', 'requisition', 'nested') === 200);
    check('custom resolver denial is final', $edge->handle(new Request($actor, ['parent' => '3', 'requisition' => '1'], ['parent' => '2']), $next, 'requisition.view', 'requisition', 'nested') === 403);
    check('custom scalar resolver cannot be bypassed with bound model', $edge->handle($request(new LookupRecord), $next, 'requisition.view', 'requisition', 'nested') === 403);
    check('missing route ignores supplied body identifier', $edge->handle($request(null, ['requisition' => $uuid]), $next, 'requisition.view', 'requisition') === 403);
    $GLOBALS['settings']['kinship.middleware.route_resources']['requisition'] = [
        'model' => LookupRecord::class,
        'parent' => ['parameter' => 'parent', 'model' => ParentRecord::class, 'relationship' => 'children'],
    ];
    $nestedRequest = fn ($parent, $child) => new Request($actor, ['parent' => $parent, 'requisition' => $child]);
    foreach (['raw' => '2', 'bound' => new ParentRecord(2)] as $parentMode => $parent) {
        foreach (['raw' => $uuid, 'bound' => new LookupRecord] as $childMode => $child) {
            check("nested $parentMode parent / $childMode child", $edge->handle($nestedRequest($parent, $child), $next, 'requisition.view', 'requisition') === 200);
            check("nested $parentMode parent / $childMode child preserves route", $edge->handle($nestedRequest($parent, $child), fn ($req) => $req->route('requisition'), 'requisition.view', 'requisition') === $child);
        }
    }
    check('nested wrong bound parent denied', $edge->handle($nestedRequest(new ParentRecord(3), new LookupRecord), $next, 'requisition.view', 'requisition') === 403);
    check('nested missing parent denied even with bound child', $edge->handle($nestedRequest(null, new LookupRecord), $next, 'requisition.view', 'requisition') === 403);
    check('nested wrong parent class denied', $edge->handle($nestedRequest(new Model(2), $uuid), $next, 'requisition.view', 'requisition') === 403);
    check('nested wrong child class denied', $edge->handle($nestedRequest('2', $record), $next, 'requisition.view', 'requisition') === 403);
    check('nested no implicit integer fallback', $edge->handle($nestedRequest('2', '1'), $next, 'requisition.view', 'requisition') === 403);
    $GLOBALS['settings']['kinship.middleware.route_resources']['requisition']['key'] = 'id';
    check('nested explicit integer key', $edge->handle($nestedRequest('2', '1'), $next, 'requisition.view', 'requisition') === 200);
    check('nested duty uses trusted context', $duty->handle($nestedRequest('2', '1'), $next, 'requisition.approve', 'requisition') === 200);
    $GLOBALS['settings']['kinship.middleware.route_resources']['requisition'] = TraitResolver::class;
    check('custom trait raw parent and child', $edge->handle($nestedRequest('2', $uuid), $next, 'requisition.view', 'requisition') === 200);
    check('custom trait bound parent and child', $edge->handle($nestedRequest(new ParentRecord(2), new LookupRecord), $next, 'requisition.view', 'requisition') === 200);
    check('custom trait wrong parent denied with bound child', $edge->handle($nestedRequest(new ParentRecord(3), new LookupRecord), $next, 'requisition.view', 'requisition') === 403);
    $wrongChild = new LookupRecord;
    $wrongChild->id = 9;
    check('custom resolver different bound identity denied', $edge->handle($nestedRequest('2', $wrongChild), $next, 'requisition.view', 'requisition') === 403);
    $GLOBALS['settings']['kinship.middleware.route_resources']['requisition'] = LookupRecord::class;
    check('configured standalone bound model reused', $edge->handle($request(new LookupRecord), $next, 'requisition.view', 'requisition') === 200);
    check('configured standalone wrong bound model denied', $edge->handle($request($record), $next, 'requisition.view', 'requisition') === 403);
    unset($GLOBALS['settings']['kinship.middleware.route_resources']['requisition']);
    $GLOBALS['settings']['kinship.segregation.enabled'] = false;
    check('disabled duty denied', $duty->handle($request($record), $next, 'requisition.approve', 'requisition') === 403);
    $GLOBALS['settings']['kinship.organization.enabled'] = false;
    check('disabled scope denied', $edge->handle($request($record), $next, 'requisition.view', 'requisition') === 403);
    echo "65 middleware boundary assertions passed\n";
}
