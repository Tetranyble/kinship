# Resource authorization and impersonation

## Resource-aware HTTP authorization

Authentication belongs to the consuming application. Kinship only authorizes the principal established by the request's authentication strategy. Put these opt-in route middleware after authentication, any workspace/impersonation context setup, and route model binding. The package registers aliases but deliberately does not change the host application's global middleware priority or pick an authentication guard.

### Route aliases

| Alias | Semantics |
| --- | --- |
| `kinship.permission.at:permission,parameter` | Check one scoped permission using `hasPermissionAt`. |
| `kinship.duty:permission,parameter` | Check scoped entitlement, incompatible entitlements and configured actor history using `allowsDuty`. |

The first two parameters are mandatory; an optional third parameter selects a registered lookup alias or an explicit Eloquent model class. All are declared by the server in route definitions. The second is the **route parameter name**, not a unit ID or request property. The parameter must resolve to a persisted Eloquent model, either through normal Laravel binding or the opt-in scalar route resource locator described below. Missing authentication, missing binding without a configured or explicitly declared scalar lookup, an unknown resource mapping, missing unit, or a denied check prevents the controller from running. There is no fallback to a workspace-wide check when resource resolution fails. A normal authentication middleware returns 401 for unauthenticated JSON requests; Kinship's existing denial format is 403. Missing resources normally return 404 from model binding. Misconfigured resolver classes are configuration errors, not grants.

The aliases are also supplied for older published configurations when `middleware.register_aliases` is enabled. Applications can override the aliases explicitly or disable automatic registration altogether.

### Application configuration and resolver

Enable `organization.enabled`. For duty routes also enable `segregation.enabled` and configure `segregation.duties` / `segregation.conflicts`. A duty route denies access when segregation is disabled. Map the exact bound model class to a resolver in `config/kinship.php`:

```php
'middleware' => [
    // Preserve existing aliases and other options.
    'resources' => [
        \App\Models\Requisition::class => \App\Authorization\RequisitionAuthorizationResolver::class,
    ],
],
'segregation' => [
    'enabled' => true,
    'conflicts' => [],
    'duties' => [
        'requisition.approve' => ['distinct_from' => ['requested']],
    ],
],
```

```php
namespace App\Authorization;

use App\Models\Requisition;
use Illuminate\Database\Eloquent\Model;
use Tetranyble\Kinship\Contracts\ResourceAuthorizationResolver;
use Tetranyble\Kinship\Models\Unit;
use Tetranyble\Kinship\Support\ResourceAuthorizationContext;

final class RequisitionAuthorizationResolver implements ResourceAuthorizationResolver
{
    public function resolve(Model $resource): ?ResourceAuthorizationContext
    {
        if (! $resource instanceof Requisition) {
            return null;
        }

        // Load the canonical unit associated with this persisted resource.
        $unit = $resource->unit;
        if (! $unit instanceof Unit) {
            return null;
        }

        // If the resource also has its own tenant/workspace ID, verify that it
        // agrees with the resolved unit before returning this context.
        $requester = $resource->user_id;

        return new ResourceAuthorizationContext(
            scope: $unit,
            performedBy: is_int($requester) || is_string($requester)
                ? ['requested' => $requester]
                : [],
        );
    }
}
```

A resolver is trusted application code. It must use persisted resource relationships and immutable/trusted history, verify any additional tenant boundary, and never read client-submitted `unit_id`, `requested_by` or `performedBy` to determine authority. Missing configured history fails closed in the duty guard. No reflection-based field-path or client-selected resolver is used. Kinship `Unit` models are supported directly without registering an adapter; they carry no history by default.

### Route placement

In an API route group which already includes Laravel's `SubstituteBindings` middleware:

```php
Route::middleware('auth:api')->group(function () {
    Route::get('/requisitions/{requisition}', [RequisitionController::class, 'show'])
        ->middleware('kinship.permission.at:requisition.view,requisition');

    Route::post('/requisitions/{requisition}/approve', RequisitionApprovalController::class)
        ->middleware('kinship.duty:requisition.approve,requisition');

    Route::post('/units/{unit}/requisitions', [RequisitionController::class, 'store'])
        ->middleware('kinship.permission.at:requisition.create,unit');
});
```

Use typed controller parameters for implicit model binding, explicitly register `Route::model()`/`Route::bind()`, or configure the scalar route resource locator below. For a custom group without bindings, include `Illuminate\Routing\Middleware\SubstituteBindings::class` after authentication and before Kinship. Configure Laravel's middleware priority in the host if custom middleware ordering would otherwise violate this sequence. Do not register these as global middleware. For impersonation routes, establish and validate the intended actor before Kinship runs. Neither middleware authenticates a user or selects a different guard.

### Administrative and delegation routes

Use `kinship.permission.at` to check the configured administrative/delegation control permission at a bound unit as an early filter (for example `kinship.permission.at:airvend.roles.manage,unit`). The protected action must still call `assignRoleToAt` / `revokeRoleFromAt` or `delegatePermissionAt` / `revokeDelegation`. Those APIs authorize the complete requested mutation, including independent authority, target role, temporal restrictions and SoD. A control permission check alone does not authorize the mutation. Do not expose trusted provisioning APIs directly to untrusted requests.

### Concurrency and business rules

`kinship.duty` is an early authoritative check, not a substitute for atomic business authorization. A resource can change between route binding and the database write. For maker/checker actions, reload and lock the resource inside the transaction and call `authorizeDuty` using its current persisted unit and actor history before changing state. Retain workflow-state, approval limit, resource ownership and other business invariants inside the host policy/domain transaction. Do not hold a database transaction around the entire HTTP middleware pipeline simply to avoid a recheck.

`kinship.permission.at` uses the existing compiled permission path; `kinship.duty` retains the authoritative full-grant path. The middleware itself does not change the SQL collector, compiler, snapshot format or cache policy. Resource loading may require additional application queries. Collection/list endpoints must additionally restrict the underlying query to authorized resource scopes; this middleware does not automatically filter lists.

### Verification

`php benchmarks/check-resource-middleware.php` runs the actual middleware classes against minimal stand-ins for Laravel request/model and actor methods. It is a plumbing smoke check, not an integration or security certification. `vendor/bin/phpunit --filter ResourceMiddlewareTest` exercises the real Laravel route stack, model binding, authentication, scoped grants and duty rules. Run the full `composer check` matrix before release.

### Resource contracts

A model can implement `Tetranyble\Kinship\Contracts\AuthorizableResource` with its own
`authorizationContext(): ?ResourceAuthorizationContext` or use the
`Tetranyble\Kinship\Concerns\HasAuthorizationContext` trait. The default trait reads
an Eloquent `unit` relationship; override `authorizationScope(): ?Unit` for indirect
relationships and `authorizationActors(): array` for trusted persisted duty history.

```php
class Requisition extends Model implements AuthorizableResource
{
    use HasAuthorizationContext;

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    public function authorizationActors(): array
    {
        return [
            'requested' => $this->requested_by,
            'reviewed' => $this->reviews()->pluck('user_id')->values()->all(),
            'verified' => $this->verifications()->pluck('user_id')->values()->all(),
        ];
    }
}
```

Configure `distinct_from` using the duty keys, e.g. `['requested', 'reviewed', 'verified']`.
A required duty accepts a scalar integer/string ID or a nonempty list of integer/string
IDs. The current actor must differ from every ID in the list. Missing, null, empty,
associative or malformed required history denies. Numeric strings and integers with
the same string representation match; use canonical IDs. Duplicates are harmless.
Optional, unconfigured history is not checked. The resource must supply complete
history for the relevant business operation; do not collapse repeated actions using
`pluck('user_id', 'action')` or accept client-provided actor lists.

The shared `ResourceContextResolver` uses exact configured external resolvers first,
then the model contract, then the native Unit fallback. A selected provider returning
null denies without fallback. Unsaved resources and scopes deny. The trait alone
without implementing the contract does not opt the model in.

The middleware aliases are unchanged. After authentication and resource location,
`kinship.duty:requisition.approve,requisition` resolves the same context as the new
non-HTTP user APIs:

```php
$user->hasPermissionFor('requisition.view', $requisition);
$user->allowsDutyFor('requisition.approve', $requisition);
$user->authorizeDutyFor('requisition.approve', $requisition);
```

`hasPermissionFor` checks only scoped entitlement, not maker/checker duties.
`authorizeDutyFor` throws AuthorizationException on denial. Resource resolution
may query relationships. Do not reuse stale resource history: reload the resource
and relevant relationships and recheck in the protected transaction when necessary.
Multi-actor comparison scans the required history once, O(number of actors), without
building unnecessary hash sets for a single lookup. The ordinary permission hash
sets, SQL grant contract, CTEs, compiler and snapshot remain unchanged.

### Scalar route parameters

A controller may continue to accept `string $request` and `string $environment`.
Kinship locates the resource for authorization without changing the original route
parameter or enabling Laravel binding. Configure the lookup independently from
`middleware.resources` (which still maps model classes to authorization contexts):

```php
'middleware' => [
    'route_resources' => [
        'request' => \App\Models\Request::class,
        'legacy-request' => ['model' => \App\Models\Request::class, 'key' => 'id'],
        'nested-environment' => \App\Authorization\EnvironmentRouteResolver::class,
    ],
],
```

`kinship.permission.at:request.view,request` uses the `request` entry for a scalar
parameter. The model's `getRouteKeyName()` determines the default lookup column;
`resolveRouteBinding($identifier, $key)` performs the actual lookup, preserving
Eloquent global scopes and host model overrides. UUID/ULID route keys do not
implicitly fall back to integer primary keys. For explicitly legacy routes use
`kinship.permission.at:request.view,request,legacy-request`. Each selected key
must be unique within the lookup query. The returned attribute must exactly match
the supplied identifier (integer/string representations of the same value match).
Invalid integer primary keys are rejected before lookup. Custom formats or nonunique keys outside a relationship require an application resolver. Never register untrusted
input as the model class, lookup column or resolver alias.

#### Route-local model selection

Standalone resources do not need a global `route_resources` mapping. The third
middleware argument may be a model class directly:

```php
Route::get('requests/{request}', [RequestController::class, 'show'])
    ->middleware([
        'auth:api',
        'kinship.permission.at:request.view,request,'.Request::class,
    ]);
```

The same syntax works with `kinship.duty`. An explicit third argument first selects an exact registered
alias, then falls back to an Eloquent model class; unknown values deny access.
A bound model must match the selected class. An explicitly selected class is a
standalone lookup, not an implicit parent-constrained lookup. Use a configured
nested alias or custom resolver when those constraints are needed. The default
route key remains the only scalar lookup column unless an explicit configured
mapping overrides it. Never construct the third argument from client input.
No additional trait method is required; the `AuthorizableResource` contract is unchanged.

Custom lookup logic implements `Contracts\RouteResourceResolver`:

```php
public function resolve(
    \Illuminate\Http\Request $request,
    \Illuminate\Database\Eloquent\Model $actor,
    string $parameter,
    int|string $identifier,
): ?\Illuminate\Database\Eloquent\Model;
```

A custom resolver should use the same trusted repository/relationship lookup as
the protected operation, including tenant and nested parent constraints. Return
null for missing or inaccessible records. For an environment under a change
request, use both persisted parent and child identities; do not authorize a child
solely from a client-supplied parent ID. Use an explicit alias such as
`kinship.permission.at:request.view,environment,nested-environment` when custom
lookup rules must be enforced. A selected custom resolver also handles bound models by receiving their configured
route key value; its result must match the bound model identity. Configured model
mappings check the bound model type. Unconfigured bound models retain the original
behavior; the host is responsible for correct binding scopes. Unknown aliases, missing identifiers and null resolver
results deny with 403; operational database exceptions are not swallowed.

The normal model authorization context is still mandatory (contract, configured
context resolver, or native Unit). The grant and duty engines enforce the resolved
unit workspace; the application must additionally ensure any resource-level tenant
or parent relationships are correct. The locator validates declaratively configured parent relationships, but does not
infer undeclared relationships or replace resource-level tenant authorization. No request body fallback, class-name guessing,
implicit binding or new cache is introduced. The controller's route values remain
unchanged. It may perform a second lookup; share application repository rules to
avoid discrepancies. Recheck mutable resource state inside the business transaction
as described above.

### Optional nested resolution

```php
'route_resources' => [
    'request' => \App\Models\Request::class,
    'environment' => [
        'model' => \App\Models\ChangeEnvironment::class,
        'parent' => [
            'parameter' => 'request',
            'model' => \App\Models\Request::class,
            'relationship' => 'environments',
        ],
    ],
],
```

Use `kinship.permission.at:request.view,environment` or the duty equivalent.
Parent and child independently use their route key or the explicitly configured
`key`. Each can be a persisted model or scalar identifier. The locator queries
through the declared Eloquent relationship even when the child was already bound;
this prevents bypassing parent constraints through model binding. Missing or
mismatched parents, invalid configuration and unmatched children deny access.
Omit `parent` for standalone resources. Nested lookups use the relationship query,
not a child's custom `resolveRouteBinding` override; use a custom resolver for
more complex rules, custom child binding, or deeper ancestry. Each configured
relationship must enforce the host's tenancy constraints. Route parameters are
never rewritten. The host must use the same lookup rules for subsequent reads or
writes, and recheck mutable authorization context in the business transaction.

Custom resolver classes can optionally use `Concerns\ResolvesRouteResource`:

```php
use Tetranyble\Kinship\Concerns\ResolvesRouteResource;

// Within a RouteResourceResolver implementation:
use ResolvesRouteResource;

// Inside resolve():
return $this->resolveWithin(
    request: $request,
    parent: 'request',
    identifier: $identifier,
    resolver: fn ($parent, $child) => $this->repository->findForRequest($parent, $child),
);
```

`routeIdentifier()` normalizes scalar or persisted bound route parameters, and
`resolveWithin()` invokes the supplied lookup only when the parent is present.
The optional `parentKey` specifies which attribute to read from a bound parent;
it does not convert a scalar identifier between ID and UUID. The callback is
responsible for parent membership and tenant constraints. No additional model
trait is needed beyond `HasAuthorizationContext` and the resource contract.

## User impersonation

Kinship supports user impersonation separately from role assumption:

| Capability | Identity returned by `Auth::user()` | Authorization |
| --- | --- | --- |
| `assumeRole()` / `actAs()` | Original user | Selected role context |
| `impersonate()` | Target user | Target user's own access |

Impersonation is intended for an authorized support or administrative user who
needs to reproduce another user's dashboard experience. The target does not
authenticate, so a login-locked account can be inspected without clearing its
lock, changing its password, or bypassing MFA credentials.

### Enable the feature

Impersonation is disabled by default. Publish the configuration and enable it:

```php
// config/kinship.php
'impersonation' => [
    'enabled' => true,
    'ability' => 'kinship.impersonate',
    'require_reason' => true,
    'ttl' => 1800,
    // Keep the remaining published defaults.
],
```

Add the optional interaction trait to the application's user model:

```php
use Tetranyble\Kinship\Concerns\InteractsWithImpersonation;

class User extends Authenticatable
{
    use InteractsWithImpersonation;
}
```

The service API is also available directly through
`Tetranyble\Kinship\Impersonation\ImpersonationManager`.

### Authorize the switch

The default authorizer delegates to a Laravel Gate. Kinship deliberately does
not infer privileged role names:

```php
use App\Models\User;
use Illuminate\Support\Facades\Gate;

Gate::define(
    'kinship.impersonate',
    function (User $actor, User $target): bool {
        return $actor->hasPermission('support.impersonate')
            && $actor->hasRecentMfaConfirmation()
            && $target->isLoginLocked()
            && ! $target->isComplianceSuspended();
    },
);
```

The Gate is evaluated before authentication changes. It should distinguish a
recoverable login lock from deletion, fraud restrictions, compliance holds, or
other protected states. Applications can replace the
`ImpersonationAuthorizer` binding when a Gate is not the right integration.

### Start and stop

Require a support reference or reason from the actor:

```php
$actor = auth()->user();
$actor->impersonate($target, 'Ticket SUP-1234');

auth()->user();               // target user
auth()->user()->impersonator(); // original support user
auth()->user()->isImpersonating();

auth()->user()->stopImpersonating();
auth()->user();               // restored support user
```

Kinship stores only model types, identifiers, guard, reason, and timestamps in
the server-side session. It regenerates the session ID at both transitions,
rejects self and nested impersonation, requires a stateful guard, and restores
the original actor without copying permissions between users. By default the
actor and target must use the same user model type.

Starting impersonation clears assumed-role session state for the target. The
target therefore receives only their own ordinary roles, direct permissions,
and application grant sources.

### Out-of-the-box middleware

`ValidateImpersonationSession` is registered as
`kinship.impersonation.valid`, but it is not attached to any route by default.
Place it explicitly after Laravel's stateful authentication middleware so the
integration is visible during route review:

```php
Route::middleware(['auth:web', 'kinship.impersonation.valid'])
    ->group(function (): void {
        // Routes available during support impersonation.
    });
```

`auto_middleware=true` remains available as an explicit opt-in when an
application intentionally wants the configured middleware on an entire group.
The default is `false`.

Do not edit or replace the application's existing authentication, MFA, account
lock, or authorization middleware. Create a dedicated middleware for the
impersonation layer by extending Kinship's middleware:

```php
namespace App\Http\Middleware;

use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Tetranyble\Kinship\Http\Middleware\ValidateImpersonationSession;
use Tetranyble\Kinship\Impersonation\ImpersonationState;

final class ValidateSupportImpersonation extends ValidateImpersonationSession
{
    protected function allowsImpersonatedRequest(
        Request $request,
        Authenticatable $actor,
        Authenticatable $target,
        ImpersonationState $state,
    ): bool {
        return $actor instanceof User
            && $target instanceof User
            && $actor->hasRecentMfaConfirmation()
            && $actor->isOnSupportShift()
            && $target->isLoginLocked()
            && ! $target->isComplianceSuspended();
    }
}
```

Configure the subclass:

```php
'impersonation' => [
    'middleware' => App\Http\Middleware\ValidateSupportImpersonation::class,
    // ...
],
```

This is a new application class, not a modification to an existing middleware.
The configured class must extend Kinship's middleware. The protected
`allowsImpersonatedRequest()` hook runs on every impersonated request. Returning
`false` restores the actor and rejects the request. Override
`conditionDenied()` or `invalid()` only when the application needs a different
response format.

The Gate is the start-time authorization boundary; the middleware is the
continuous boundary. Use both. A condition such as recent MFA can expire after
the switch and will terminate the impersonation on the next request.

### Stateless authentication

Stateless impersonation is possible, but it is token-provider-specific. A
session guard can switch identities and later restore the actor; a stateless
guard cannot. Sanctum, Passport, and JWT implementations also have different
token issuance, claims, revocation, and rotation rules.

Kinship therefore does not mint a generic impersonation token. The
application's token layer must issue a short-lived, impersonation-specific
credential containing both actor and target identifiers, the guard, reason,
issued-at time, expiry, and a unique token identifier. Its authentication layer
must validate that credential and authenticate the target before an
impersonation middleware runs. Revocation, audit persistence, and restrictions
on sensitive actions remain mandatory.

Kinship provides `authorizeStateless()` and the
`StatelessImpersonationTokenBroker` contract. The following controller shows
every dependency explicitly; `$tokens` is the package contract injected through
the constructor:

```php
namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Tetranyble\Kinship\Contracts\StatelessImpersonationTokenBroker;
use Tetranyble\Kinship\Impersonation\ImpersonationManager;
use Tetranyble\Kinship\Impersonation\StatelessImpersonationCredential;

final readonly class StartStatelessImpersonationController
{
    public function __construct(
        private StatelessImpersonationTokenBroker $tokens,
    ) {}

    public function store(
        Request $request,
        User $target,
    ): StatelessImpersonationCredential
    {
        $actor = $request->user('api');
        abort_unless($actor instanceof Authenticatable, 401);

        $grant = app(ImpersonationManager::class)->authorizeStateless(
            actor: $actor,   // Support/admin user
            target: $target, // Customer being impersonated
            reason: (string) $request->input('reason'),
            guard: 'api',
        );

        return $this->tokens->issueImpersonationToken(
            subject: $target,
            grant: $grant,
        );
    }
}
```

The returned state has a unique `id` suitable for a `jti` claim and revocation
key. Calling this method does not issue a credential, change `Auth::user()`, or
write session data.

The host supplies one concrete broker for its token provider. The contract is:

```php
namespace App\Auth;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Tetranyble\Kinship\Contracts\StatelessImpersonationTokenBroker;
use Tetranyble\Kinship\Impersonation\ImpersonationState;
use Tetranyble\Kinship\Impersonation\StatelessImpersonationCredential;

final class JwtImpersonationTokenBroker implements StatelessImpersonationTokenBroker
{
    public function issueImpersonationToken(
        Authenticatable $subject,
        ImpersonationState $grant,
    ): StatelessImpersonationCredential {
        // Sign a provider token with subject=$subject->getAuthIdentifier(),
        // token_type=impersonation, and kinship=$grant->toArray().
        // Return that token and $grant->expiresAt in the credential DTO.
        throw new \LogicException('Implement with the application token provider.');
    }

    public function resolve(Request $request): ?ImpersonationState
    {
        // Ask the provider to verify the request token, then verify issuer,
        // audience, type=impersonation, and jti revocation. Return null on any
        // failure; otherwise pass the protected kinship claims to fromArray().
        throw new \LogicException('Implement with the application token provider.');
    }

    public function revoke(string $grantId): void
    {
        // Persist this jti in the provider's revocation store until expiry.
        throw new \LogicException('Implement with the application token provider.');
    }
}
```

These three methods are intentionally implemented by the application because
their internals differ for Sanctum, Passport, and each JWT library. There is no
unshown Kinship token service.

The package stateless middleware uses that broker automatically. Extend it only
to add application conditions:

```php
namespace App\Http\Middleware;

use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Tetranyble\Kinship\Http\Middleware\ValidateStatelessImpersonation;
use Tetranyble\Kinship\Impersonation\ImpersonationState;

final class ValidateApiImpersonation extends ValidateStatelessImpersonation
{
    protected function allowsImpersonatedRequest(
        Request $request,
        Authenticatable $actor,
        Authenticatable $target,
        ImpersonationState $state,
    ): bool {
        return $actor instanceof User
            && $target instanceof User
            && $actor->hasRecentMfaConfirmation()
            && ! $target->isComplianceSuspended();
    }
}
```

Configure and explicitly place this separate API middleware:

```php
// config/kinship.php
'stateless_broker' => App\Auth\JwtImpersonationTokenBroker::class,
'stateless_middleware' => App\Http\Middleware\ValidateApiImpersonation::class,

// routes/api.php
Route::middleware(['auth:api', 'kinship.impersonation.stateless'])
    ->group(function (): void {
        // Stateless support routes.
    });
```

`auth:api` must first authenticate the target from the verified impersonation
credential. Kinship then verifies that the authenticated target matches the
signed grant, resolves both participants, checks expiry, and exposes the state
as `$request->attributes->get('kinship.impersonation')`. The stateless alias is
never placed in the `web` group or attached automatically.

#### Required application implementation

The host application must provide all of the following:

1. A token issuer that authenticates the support actor, calls
   `authorizeStateless()`, makes the target the token subject, and signs the full
   Kinship grant as protected claims.
2. A dedicated token type, short lifetime, issuer, audience, and key policy. Do
   not issue an ordinary unrestricted target-user token.
3. An `auth:api` integration that verifies the credential and authenticates its
   target subject before Kinship's stateless middleware runs.
4. A `StatelessImpersonationTokenBroker` implementation that issues, resolves,
   and revokes the provider credential. A middleware subclass is optional and
   overrides `allowsImpersonatedRequest()` for current MFA, account,
   support-shift, compliance, or route conditions.
5. Persistent audit records for issuance, use, denial, and revocation, always
   retaining actor ID, target ID, reason, guard, grant ID, and timestamps.
6. A stop endpoint that revokes the grant ID and makes the client discard the
   credential.

Do not exchange a normal support token for an unrestricted ordinary target-user
token. That loses the actor identity and makes reliable audit and revocation
impossible. Kinship's built-in `impersonate()` flow remains intentionally
limited to stateful guards. To end a stateless impersonation, revoke its `jti`
in the application token provider and discard the client credential; there is
no actor session to restore.

If an existing middleware intentionally rejects every locked identity, leave
its implementation unchanged. Put the support experience in a separately
composed route group that uses the new impersonation middleware instead of the
ordinary login-lock middleware. Both groups can continue to share all other
authentication and authorization middleware. Do not clear `locked_at` merely
to let support enter the account.

### Auditing

Kinship dispatches synchronous `UserImpersonationStarted` and
`UserImpersonationStopped` events. Each event exposes the original actor, target,
guard, required reason, start time, and expiry through `ImpersonationState`.
Applications should persist these events in their audit system and include both
identities when auditing actions performed during the session. Stateless token
adapters must record grant issuance and revocation themselves because
`authorizeStateless()` authorizes a grant but cannot know whether token issuance
ultimately succeeded.

The dashboard should also show an unmissable impersonation banner and a stop
control outside the target user's ordinary navigation permissions.

### Security boundaries

- Impersonation never changes account lock, password, MFA, or suspension data.
- Locked targets are allowed only when the application Gate and middleware allow
  them.
- Session impersonation rejects stateless guards; stateless integrations use the
  separate provider-specific middleware and grant flow.
- Expired sessions restore the actor and reject the in-flight request.
- If the original actor no longer exists, Kinship logs out instead of leaving an
  unrestorable target session.
- Sensitive payments, withdrawals, credential changes, and compliance actions
  should have application middleware or policies that deny them during an
  impersonation session.
