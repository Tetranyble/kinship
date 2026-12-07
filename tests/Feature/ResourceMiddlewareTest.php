<?php

namespace Tetranyble\Kinship\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tetranyble\Kinship\Models\Permission;
use Tetranyble\Kinship\Models\Role;
use Tetranyble\Kinship\Models\Unit;
use Tetranyble\Kinship\Models\UnitType;
use Tetranyble\Kinship\Repositories\Eloquents\UnitRepository;
use Tetranyble\Kinship\Tests\Fixtures\ContractRequisition;
use Tetranyble\Kinship\Tests\Fixtures\NestedRequisitionRouteResolver;
use Tetranyble\Kinship\Tests\Fixtures\OrganizationUser;
use Tetranyble\Kinship\Tests\Fixtures\ProtectedRequisition;
use Tetranyble\Kinship\Tests\Fixtures\RequisitionAuthorizationResolver;
use Tetranyble\Kinship\Tests\WorkspacePackageTestCase;

class ResourceMiddlewareTest extends WorkspacePackageTestCase
{
    use RefreshDatabase;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('kinship.organization.enabled', true);
        $app['config']->set('kinship.models.user', OrganizationUser::class);
        $app['config']->set('auth.providers.users.model', OrganizationUser::class);
        $app['config']->set('auth.guards.api', ['driver' => 'session', 'provider' => 'users']);
        $app['config']->set('kinship.segregation.enabled', true);
        $app['config']->set('kinship.segregation.duties', ['requisition.approve' => ['distinct_from' => ['requested']]]);
        $app['config']->set('kinship.middleware.resources', [ProtectedRequisition::class => RequisitionAuthorizationResolver::class]);
        // Simulate an existing published config that lacks the new aliases.
        $app['config']->set('kinship.middleware.aliases', []);
    }

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('protected_requisitions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('unit_id');
            $table->unsignedBigInteger('requested_by')->nullable();
            $table->json('reviewed_by')->nullable();
        });

        Route::bind('requisition', fn ($id) => ProtectedRequisition::query()->findOrFail($id));
        Route::bind('unit', fn ($uuid) => app(UnitRepository::class)->findByUuidOrFail($uuid));
        $edge = ['auth:api', SubstituteBindings::class];
        Route::post('/requisitions/{requisition}/approve', fn () => response()->json(['executed' => true]))
            ->middleware([...$edge, 'kinship.duty:requisition.approve,requisition']);
        Route::get('/requisitions/{requisition}', fn () => 'OK')
            ->middleware([...$edge, 'kinship.permission.at:requisition.view,requisition']);
        Route::get('/units/{unit}', fn () => 'OK')
            ->middleware([...$edge, 'kinship.permission.at:requisition.view,unit']);
        Route::get('/unbound/{requisition}', fn () => 'SHOULD NOT RUN')
            ->middleware(['auth:api', 'kinship.permission.at:requisition.view,requisition']);
        Route::get('/missing/{requisition}', fn () => 'SHOULD NOT RUN')
            ->middleware([...$edge, 'kinship.permission.at:requisition.view,other']);
        Route::get('/malformed/{requisition}', fn () => 'SHOULD NOT RUN')
            ->middleware([...$edge, 'kinship.permission.at:requisition.view,requisition,extra']);
        Route::get('/without-auth/{requisition}', fn () => 'SHOULD NOT RUN')
            ->middleware([SubstituteBindings::class, 'kinship.permission.at:requisition.view,requisition']);
    }

    public function test_authentication_precedes_resource_authorization(): void
    {
        $this->postJson('/requisitions/999/approve')->assertUnauthorized();
        $record = $this->record($this->unit('ikeja'), $this->user('maker'));
        $this->getJson('/without-auth/'.$record->id)->assertForbidden();
    }

    public function test_scoped_permission_is_checked_against_the_bound_resource(): void
    {
        $ikeja = $this->unit('ikeja');
        $lekki = $this->unit('lekki');
        $actor = $this->user('actor');
        $maker = $this->user('maker');
        $actor->assignRoleAt($this->role('viewer', 'requisition.view'), $ikeja);
        $allowed = $this->record($ikeja, $maker);
        $denied = $this->record($lekki, $maker);
        $this->actingAs($actor, 'api')->getJson('/requisitions/'.$allowed->id)->assertOk();
        $this->getJson('/requisitions/'.$denied->id.'?unit_id='.$ikeja->id)->assertForbidden();
        $this->getJson('/units/'.$ikeja->uuid)->assertOk();
        $this->getJson('/units/'.$lekki->uuid)->assertForbidden();
    }

    public function test_duty_middleware_denies_self_approval_even_with_spoofed_input(): void
    {
        $unit = $this->unit('ikeja');
        $actor = $this->user('actor');
        $maker = $this->user('maker');
        $actor->assignRoleAt($this->role('approver', 'requisition.approve'), $unit);
        $own = $this->record($unit, $actor);
        $other = $this->record($unit, $maker);
        $this->actingAs($actor, 'api')->postJson('/requisitions/'.$own->id.'/approve', ['requested_by' => $maker->id, 'performedBy' => ['requested' => $maker->id]])
            ->assertForbidden()->assertJson(['status' => false]);
        $this->postJson('/requisitions/'.$other->id.'/approve')->assertOk()->assertJson(['executed' => true]);
    }

    public function test_missing_history_or_disabled_segregation_denies(): void
    {
        $unit = $this->unit('ikeja');
        $actor = $this->user('actor');
        $actor->assignRoleAt($this->role('approver', 'requisition.approve'), $unit);
        $record = $this->record($unit, null);
        $this->actingAs($actor, 'api')->postJson('/requisitions/'.$record->id.'/approve')->assertForbidden();
        $other = $this->record($unit, $this->user('maker'));
        config(['kinship.segregation.enabled' => false]);
        $this->postJson('/requisitions/'.$other->id.'/approve')->assertForbidden();
    }

    public function test_global_permission_does_not_authorize_foreign_workspace_resource(): void
    {
        $actor = $this->user('actor');
        $actor->assignPermissions(Permission::firstOrCreate(['name' => 'requisition.view']));
        $record = $this->record($this->unit('foreign', 'b'), $this->user('maker'));
        $this->actingAs($actor, 'api')->getJson('/requisitions/'.$record->id)->assertForbidden();
    }

    public function test_missing_binding_resolver_and_bad_arguments_fail_closed(): void
    {
        $unit = $this->unit('ikeja');
        $actor = $this->user('actor');
        $actor->assignPermissions(Permission::firstOrCreate(['name' => 'requisition.view']));
        $record = $this->record($unit, $actor);
        $this->actingAs($actor, 'api')->getJson('/unbound/'.$record->id)->assertForbidden();
        $this->getJson('/missing/'.$record->id)->assertForbidden();
        $this->getJson('/malformed/'.$record->id)->assertForbidden();
        config(['kinship.middleware.resources' => []]);
        $this->getJson('/requisitions/'.$record->id)->assertForbidden();
    }

    public function test_legacy_conflict_is_denied_by_duty_middleware(): void
    {
        config(['kinship.segregation.conflicts' => [['requisition.create', 'requisition.approve']]]);
        $unit = $this->unit('ikeja');
        $actor = $this->user('actor');
        $actor->assignRoleAt($this->role('approver', 'requisition.approve'), $unit);
        $actor->assignPermissions(Permission::firstOrCreate(['name' => 'requisition.create']));
        $record = $this->record($unit, $this->user('maker'));
        $this->actingAs($actor, 'api')->postJson('/requisitions/'.$record->id.'/approve')->assertForbidden();
    }

    public function test_contract_resource_and_multiple_actors_share_http_and_programmatic_rules(): void
    {
        config(['kinship.segregation.duties' => ['requisition.approve' => ['distinct_from' => ['requested', 'reviewed']]]]);
        Route::bind('contractRecord', fn ($id) => ContractRequisition::query()->findOrFail($id));
        Route::post('/contract-requisitions/{contractRecord}/approve', fn () => 'OK')
            ->middleware(['auth:api', SubstituteBindings::class, 'kinship.duty:requisition.approve,contractRecord']);
        $unit = $this->unit('ikeja');
        $actor = $this->user('actor');
        $maker = $this->user('maker');
        $reviewer = $this->user('reviewer');
        $actor->assignRoleAt($this->role('approver', 'requisition.approve'), $unit);
        $record = ContractRequisition::create(['unit_id' => $unit->id, 'requested_by' => $maker->id, 'reviewed_by' => [$reviewer->id, $actor->id]]);
        $this->assertTrue($actor->hasPermissionFor('requisition.approve', $record));
        $this->assertFalse($actor->allowsDutyFor('requisition.approve', $record));
        $this->actingAs($actor, 'api')->postJson('/contract-requisitions/'.$record->id.'/approve')->assertForbidden();
        $record->update(['reviewed_by' => [$reviewer->id]]);
        $this->assertTrue($actor->allowsDutyFor('requisition.approve', $record));
        $actor->authorizeDutyFor('requisition.approve', $record);
        $this->postJson('/contract-requisitions/'.$record->id.'/approve')->assertOk();
        $record->update(['reviewed_by' => []]);
        $this->assertFalse($actor->allowsDutyFor('requisition.approve', $record));
        $this->postJson('/contract-requisitions/'.$record->id.'/approve')->assertForbidden();
    }

    public function test_raw_identifier_preserves_scalar_controller_arguments_and_scope(): void
    {
        config(['kinship.middleware.route_resources' => ['request' => ProtectedRequisition::class]]);
        Route::get('/raw-requests/{request}/environments/{environment}',
            fn (string $request, string $environment) => response()->json(compact('request', 'environment')))
            ->middleware(['auth:api', 'kinship.permission.at:requisition.view,request']);
        $actor = $this->user('actor');
        $unit = $this->unit('ikeja');
        $actor->assignRoleAt($this->role('viewer', 'requisition.view'), $unit);
        $record = $this->record($unit, $actor);
        $foreign = $this->record($this->unit('foreign', 'b'), $actor);

        $this->actingAs($actor, 'api')->getJson('/raw-requests/'.$record->id.'/environments/prod')
            ->assertOk()->assertJson(['request' => (string) $record->id, 'environment' => 'prod']);
        $this->getJson('/raw-requests/'.$foreign->id.'/environments/prod')->assertForbidden();
        $this->getJson('/raw-requests/999999/environments/prod')->assertForbidden();
        $this->getJson('/raw-requests/'.$record->id.'abc/environments/prod')->assertForbidden();
    }

    public function test_raw_uuid_uses_model_route_key_and_legacy_id_requires_explicit_mapping(): void
    {
        config(['kinship.middleware.route_resources' => [
            'unit' => Unit::class,
            'legacy-unit' => ['model' => Unit::class, 'key' => 'id'],
        ]]);
        Route::get('/raw-units/{unit}', fn (string $unit) => $unit)
            ->middleware(['auth:api', 'kinship.permission.at:requisition.view,unit']);
        Route::get('/legacy-units/{unit}', fn (string $unit) => $unit)
            ->middleware(['auth:api', 'kinship.permission.at:requisition.view,unit,legacy-unit']);
        $actor = $this->user('actor');
        $unit = $this->unit('ikeja');
        $actor->assignRoleAt($this->role('viewer', 'requisition.view'), $unit);
        $this->actingAs($actor, 'api')->getJson('/raw-units/'.$unit->uuid)->assertOk();
        $this->getJson('/raw-units/'.$unit->id)->assertForbidden();
        $this->getJson('/legacy-units/'.$unit->id)->assertOk();
        $this->getJson('/legacy-units/'.$unit->uuid)->assertForbidden();
    }

    public function test_raw_duty_uses_trusted_history(): void
    {
        config(['kinship.middleware.route_resources' => ['request' => ProtectedRequisition::class]]);
        Route::post('/raw-requests/{request}/approve', fn (string $request) => 'OK')
            ->middleware(['auth:api', 'kinship.duty:requisition.approve,request']);
        $actor = $this->user('actor');
        $unit = $this->unit('ikeja');
        $actor->assignRoleAt($this->role('approver', 'requisition.approve'), $unit);
        $own = $this->record($unit, $actor);
        $maker = $this->user('maker');
        $other = $this->record($unit, $maker);
        $this->actingAs($actor, 'api')->postJson('/raw-requests/'.$own->id.'/approve', ['requested_by' => $maker->id])->assertForbidden();
        $this->postJson('/raw-requests/'.$other->id.'/approve')->assertOk();
    }

    public function test_custom_raw_resolver_checks_parent_relationship(): void
    {
        config(['kinship.middleware.route_resources' => ['nested-requisition' => NestedRequisitionRouteResolver::class]]);
        Route::get('/raw-parents/{parentUnit}/requests/{request}', fn (string $parentUnit, string $request) => 'OK')
            ->middleware(['auth:api', 'kinship.permission.at:requisition.view,request,nested-requisition']);
        $actor = $this->user('actor');
        $unit = $this->unit('ikeja');
        $other = $this->unit('lekki');
        $actor->assignRoleAt($this->role('viewer', 'requisition.view'), $unit);
        $record = $this->record($unit, $actor);
        $this->actingAs($actor, 'api')->getJson('/raw-parents/'.$unit->id.'/requests/'.$record->id)->assertOk();
        $this->getJson('/raw-parents/'.$other->id.'/requests/'.$record->id.'?parentUnit='.$unit->id)->assertForbidden();
    }

    public function test_declarative_nested_resolution_accepts_all_binding_combinations(): void
    {
        config(['kinship.middleware.route_resources' => [
            'nested-unit' => [
                'model' => Unit::class,
                'parent' => ['parameter' => 'parentUnit', 'model' => Unit::class, 'relationship' => 'children'],
            ],
        ]]);
        Route::bind('parentUnit', fn ($uuid) => Unit::query()->where('uuid', $uuid)->firstOrFail());
        Route::bind('childUnit', fn ($uuid) => Unit::query()->where('uuid', $uuid)->firstOrFail());
        $actor = $this->user('actor');
        $parent = $this->unit('parent');
        $wrong = $this->unit('wrong');
        $child = $this->unit('child');
        $child->update(['parent_id' => $parent->id]);
        $actor->assignRoleAt($this->role('viewer', 'requisition.view'), $child);
        $this->actingAs($actor, 'api');
        foreach ([false, true] as $boundParent) {
            foreach ([false, true] as $boundChild) {
                $prefix = '/nested-'.(int) $boundParent.(int) $boundChild;
                $parentParam = $boundParent ? 'parentUnit' : 'rawParent';
                $childParam = $boundChild ? 'childUnit' : 'rawChild';
                $alias = 'nested-'.(int) $boundParent.(int) $boundChild;
                config(['kinship.middleware.route_resources.'.$alias => [
                    'model' => Unit::class,
                    'parent' => ['parameter' => $parentParam, 'model' => Unit::class, 'relationship' => 'children'],
                ]]);
                Route::get($prefix.'/{'.$parentParam.'}/{'.$childParam.'}', fn () => 'OK')
                    ->middleware(['auth:api', SubstituteBindings::class, 'kinship.permission.at:requisition.view,'.$childParam.','.$alias]);
                $this->getJson($prefix.'/'.$parent->uuid.'/'.$child->uuid)->assertOk();
                $this->getJson($prefix.'/'.$wrong->uuid.'/'.$child->uuid)->assertForbidden();
            }
        }
    }

    public function test_nested_scalar_route_requires_configured_parent_and_selected_keys(): void
    {
        config(['kinship.middleware.route_resources' => [
            'legacy-child' => [
                'model' => Unit::class, 'key' => 'id',
                'parent' => ['parameter' => 'rawParent', 'model' => Unit::class, 'key' => 'id', 'relationship' => 'children'],
            ],
        ]]);
        Route::get('/legacy-nested/{rawParent}/{rawChild}', fn (string $rawParent, string $rawChild) => response()->json(compact('rawParent', 'rawChild')))
            ->middleware(['auth:api', 'kinship.permission.at:requisition.view,rawChild,legacy-child']);
        Route::get('/missing-parent/{rawChild}', fn () => 'NOT OK')
            ->middleware(['auth:api', 'kinship.permission.at:requisition.view,rawChild,legacy-child']);
        $actor = $this->user('actor');
        $parent = $this->unit('parent');
        $child = $this->unit('child');
        $child->update(['parent_id' => $parent->id]);
        $actor->assignRoleAt($this->role('viewer', 'requisition.view'), $child);
        $this->actingAs($actor, 'api')->getJson('/legacy-nested/'.$parent->id.'/'.$child->id)->assertOk()
            ->assertJson(['rawParent' => (string) $parent->id, 'rawChild' => (string) $child->id]);
        $this->getJson('/legacy-nested/'.$parent->id.'/'.$child->uuid)->assertForbidden();
        $this->getJson('/missing-parent/'.$child->id.'?rawParent='.$parent->id)->assertForbidden();
    }

    public function test_route_local_model_selector_without_configuration(): void
    {
        config(['kinship.middleware.route_resources' => []]);
        Route::get('/local-units/{rawUnit}', fn (string $rawUnit) => response()->json(['identifier' => $rawUnit]))
            ->middleware(['auth:api', 'kinship.permission.at:requisition.view,rawUnit,'.Unit::class]);
        Route::post('/local-requests/{rawRequest}/approve', fn (string $rawRequest) => response()->json(['identifier' => $rawRequest]))
            ->middleware(['auth:api', 'kinship.duty:requisition.approve,rawRequest,'.ContractRequisition::class]);
        $actor = $this->user('actor');
        $maker = $this->user('maker');
        $unit = $this->unit('ikeja');
        $foreign = $this->unit('foreign', 'b');
        $actor->assignRoleAt($this->role('viewer', 'requisition.view'), $unit);
        $actor->assignRoleAt($this->role('approver', 'requisition.approve'), $unit);
        $other = $this->record($unit, $maker);
        $own = $this->record($unit, $actor);

        $this->actingAs($actor, 'api')->getJson('/local-units/'.$unit->uuid)
            ->assertOk()->assertJson(['identifier' => $unit->uuid]);
        $this->getJson('/local-units/'.$unit->id)->assertForbidden();
        $this->getJson('/local-units/'.$foreign->uuid)->assertForbidden();
        $this->postJson('/local-requests/'.$other->id.'/approve')->assertOk()
            ->assertJson(['identifier' => (string) $other->id]);
        $this->postJson('/local-requests/'.$own->id.'/approve')->assertForbidden();
    }

    private function unit(string $name, string $workspace = 'a'): Unit
    {
        $type = UnitType::firstOrCreate(['workspace_id' => $workspace, 'slug' => 'branch'], ['name' => 'Branch']);

        return Unit::create(['workspace_id' => $workspace, 'unit_type_id' => $type->id, 'name' => $name, 'slug' => $name]);
    }

    private function user(string $name): OrganizationUser
    {
        return OrganizationUser::create(['name' => $name, 'email' => $name.'@example.test', 'workspace_id' => 'a']);
    }

    private function role(string $name, string $permission): Role
    {
        return Role::create(['name' => $name, 'workspace_id' => 'a'])->givePermissionTo(Permission::firstOrCreate(['name' => $permission]));
    }

    private function record(Unit $unit, ?OrganizationUser $maker): ProtectedRequisition
    {
        return ProtectedRequisition::create(['unit_id' => $unit->id, 'requested_by' => $maker?->id]);
    }
}
