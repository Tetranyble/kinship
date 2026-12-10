<?php

namespace Illuminate\Database\Eloquent { class Model
{
    public function getKey()
    {
        return (int) ($GLOBALS['argv'][1] ?? 501);
    }
} trait SoftDeletes {} }

namespace Illuminate\Database\Query { class Builder
{
    public string $sql;

    public array $bindings;

    public function fromRaw($sql, $bindings)
    {
        $this->sql = $sql;
        $this->bindings = $bindings;

        return $this;
    }

    public function select(...$cols)
    {
        return $this;
    }

    public function useWritePdo()
    {
        return $this;
    }
} }

namespace Tetranyble\Kinship\Support {
    use Probe\Group;
    use Probe\Permission;
    use Probe\Role;
    use Probe\User;

    class WorkspaceConfiguration
    {
        public function roleForeignKey()
        {
            return 'workspace_id';
        }

        public function groupForeignKey()
        {
            return 'workspace_id';
        }

        public function subjectForeignKey()
        {
            return 'workspace_id';
        }
    }
    class AuthorizationContext
    {
        public bool $workspaceEnabled = true;

        public function workspaceScope($w)
        {
            return 'bank';
        }
    }
    class KinshipModels
    {
        public static function role()
        {
            return Role::class;
        }

        public static function permission()
        {
            return Permission::class;
        }

        public static function group()
        {
            return Group::class;
        }

        public static function user()
        {
            return User::class;
        }
    }
}

namespace Probe {
    use Illuminate\Database\Eloquent\SoftDeletes;
    use Illuminate\Database\Query\Builder;

    class Grammar
    {
        public function wrapTable($v)
        {
            return '"'.$v.'"';
        }

        public function wrap($v)
        {
            return '"'.$v.'"';
        }
    }
    class DB
    {
        public function getDriverName()
        {
            return 'sqlite';
        }

        public function getQueryGrammar()
        {
            return new Grammar;
        }

        public function query()
        {
            return new Builder;
        }
    }
    class Role
    {
        public function getConnection()
        {
            return $GLOBALS['db'];
        }

        public function getTable()
        {
            return 'roles';
        }

        public function getKeyName()
        {
            return 'id';
        }
    }
    class Permission extends Role
    {
        public function getTable()
        {
            return 'permissions';
        }
    }
    class Group extends Role
    {
        use SoftDeletes;

        public function getTable()
        {
            return 'groups';
        }
    }
    class User extends Role
    {
        public function getTable()
        {
            return 'users';
        }

        public function qualifyColumn($c)
        {
            return 'users.'.$c;
        }

        public function getQualifiedKeyName()
        {
            return 'users.id';
        }

        public function newQuery()
        {
            return new LiveUsers;
        }
    }
    class LiveUsers
    {
        public array $bindings = [];

        public function select($s)
        {
            return $this;
        }

        public function where($k, $v)
        {
            $this->bindings[] = $v;

            return $this;
        }

        public function toBase()
        {
            return $this;
        }

        public function toSql()
        {
            return 'select users.id as actor_id from users where users.deleted_at is null'.($this->bindings ? ' and users.workspace_id = ?' : '');
        }

        public function getBindings()
        {
            return $this->bindings;
        }
    }
    class Clock
    {
        public function utc()
        {
            return $this;
        }

        public function format($fmt)
        {
            return $GLOBALS['argv'][2] ?? '2026-12-06 12:00:00';
        }
    }
}

namespace Tetranyble\Kinship\Models {
    use Probe\Role;

    class Unit extends Role
    {
        public function getTable()
        {
            return 'units';
        }
    }}

namespace Tetranyble\Kinship\Roles {class RoleHierarchy
{
    public static function enabled()
    {
        return true;
    }
}}

namespace {
    use Illuminate\Database\Eloquent\Model;
    use Probe\Clock;
    use Probe\DB;
    use Tetranyble\Kinship\Permissions\OrganizationGrantQuery;
    use Tetranyble\Kinship\Support\AuthorizationContext;
    use Tetranyble\Kinship\Support\WorkspaceConfiguration;

    function config($key, $default = null)
    {
        if ($key === 'kinship.organization.position_authorization') {
            return ($GLOBALS['argv'][6] ?? '0') === '1';
        } if ($key === 'kinship.management.enabled') {
            return ($GLOBALS['argv'][5] ?? '0') === '1';
        } if ($key === 'kinship.management.prefix') {
            return 'airvend';
        }

        return $key === 'kinship.delegations.enabled' ? true : ($key === 'kinship.delegations.permission' ? ($GLOBALS['argv'][4] ?? $default) : $default);
    }
    function class_uses_recursive($class)
    {
        return class_uses($class);
    }
    function now()
    {
        return new Clock;
    }
    $db = new DB;
    require __DIR__.'/../src/Support/ManagementPermissions.php';
    require __DIR__.'/../src/Support/ControlPermissions.php';
    require __DIR__.'/../src/Delegations/DelegationService.php';
    require __DIR__.'/../src/Permissions/OrganizationGrantQuery.php';
    $q = (new OrganizationGrantQuery(new WorkspaceConfiguration))->grants(new Model, new AuthorizationContext, includeDelegations: ($argv[3] ?? '1') === '1');
    echo json_encode(['sql' => $q->sql, 'bindings' => $q->bindings], JSON_THROW_ON_ERROR);
}
