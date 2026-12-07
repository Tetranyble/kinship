<?php

namespace Tetranyble\Kinship\Permissions;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Query\Builder;
use RuntimeException;
use Tetranyble\Kinship\Delegations\DelegationService;
use Tetranyble\Kinship\Models\Unit;
use Tetranyble\Kinship\Support\AuthorizationContext;
use Tetranyble\Kinship\Support\ControlPermissions;
use Tetranyble\Kinship\Support\KinshipModels;
use Tetranyble\Kinship\Support\WorkspaceConfiguration;

/** One recursive SQL statement, without application-side hierarchy reads. */
final class OrganizationGrantQuery
{
    public function __construct(private readonly WorkspaceConfiguration $workspaces) {}

    public function grants(Model $subject, AuthorizationContext $context, bool $includeDelegations = true, bool $respectIssuerRestrictions = true): ?Builder
    {
        $scope = $context->workspaceScope($this->workspaces);
        if ($scope === null) {
            return null;
        }
        $id = $subject->getKey();
        if (! is_int($id) && ! is_string($id)) {
            throw new RuntimeException('Kinship cannot resolve grants for an unpersisted subject.');
        }
        $rc = KinshipModels::role();
        $pc = KinshipModels::permission();
        $gc = KinshipModels::group();
        $r = new $rc;
        $p = new $pc;
        $g = new $gc;
        $u = new Unit;
        $db = $r->getConnection();
        if ($p->getConnection() !== $db || $g->getConnection() !== $db || $u->getConnection() !== $db) {
            throw new RuntimeException('Kinship organization grants require one database connection.');
        }
        if (! in_array($db->getDriverName(), ['sqlite', 'mysql', 'mariadb', 'pgsql'], true)) {
            throw new RuntimeException('Kinship organization grant compilation requires SQLite, MySQL 8+, MariaDB or PostgreSQL recursive CTE support.');
        }
        $grammar = $db->getQueryGrammar();
        $table = fn (string $key): string => $grammar->wrapTable((string) config('kinship.tables.'.$key, $key));
        $column = fn (string $key): string => $grammar->wrap((string) config('kinship.columns.'.$key.'_foreign_key', $key.'_id'));
        $roles = $grammar->wrapTable($r->getTable());
        $permissions = $grammar->wrapTable($p->getTable());
        $groups = $grammar->wrapTable($g->getTable());
        $units = $grammar->wrapTable($u->getTable());
        $rpk = $grammar->wrap($r->getKeyName());
        $ppk = $grammar->wrap($p->getKeyName());
        $gpk = $grammar->wrap($g->getKeyName());
        $rs = $grammar->wrap($this->workspaces->roleForeignKey());
        $gs = $grammar->wrap($this->workspaces->groupForeignKey());
        $rk = $column('role');
        $pk = $column('permission');
        $gk = $column('group');
        $uk = $column('user');
        $ra = $table('role_assignments');
        $ri = $table('role_inheritance');
        $ru = $table('role_user');
        $gu = $table('group_user');
        $gr = $table('group_role');
        $pu = $table('permission_user');
        $gp = $table('group_permission');
        $pr = $table('permission_role');
        $groupLive = in_array(SoftDeletes::class, class_uses_recursive($g), true) ? 'AND grp.deleted_at IS NULL' : '';
        $now = now()->utc()->format('Y-m-d H:i:s');
        $delegated = $includeDelegations && DelegationService::enabled();
        $appointments = (bool) config('kinship.organization.position_authorization', false);
        $positionSeed = '';
        $positionBindings = [];
        $positionFilter = '';
        $positionFilterBindings = [];
        if ($appointments) {
            $memberships = $table('memberships');
            $positions = $table('positions');
            $positionRole = $table('position_role');
            $positionFilterBindings = ControlPermissions::reserved();
            $placeholders = implode(', ', array_fill(0, count($positionFilterBindings), '?'));
            $positionFilter = "WHERE e.appointment = 0 OR LOWER(p.name) NOT IN ($placeholders)";
            $positionFilterBindings = array_map('strtolower', $positionFilterBindings);
        }
        $prefix = '';
        $bindings = [];
        $actor = '= ?';
        $actorBindings = [$id];
        $delegationCte = '';
        $tail = '';
        $tailBindings = [];
        if ($delegated) {
            $d = $table('delegations');
            $userClass = KinshipModels::user();
            $user = new $userClass;
            if ($user->getConnection() !== $db) {
                throw new RuntimeException('Kinship delegation requires one database connection.');
            }
            // Only SQL-verifiable workspace membership is supported for delegation.
            // The host's Eloquent global scopes (including soft deletes) are respected.
            $live = $user->newQuery()->select($user->getQualifiedKeyName().' as actor_id');
            if ($context->workspaceEnabled) {
                $live->where($user->qualifyColumn($this->workspaces->subjectForeignKey()), $scope);
            }
            $live = $live->toBase();
            $liveSql = $live->toSql();
            $userTable = $grammar->wrapTable($user->getTable());
            $userKey = $grammar->wrap($user->getKeyName());
            $controlMatch = in_array($db->getDriverName(), ['mysql', 'mariadb'], true)
                ? 'BINARY c.name = BINARY ?'
                : ($db->getDriverName() === 'sqlite' ? 'c.name COLLATE BINARY = ?' : 'c.name = ?');
            $prefix = <<<SQL
kinship_live_users AS ($liveSql), kinship_delegations AS (
    SELECT d.grantor_id, d.permission_id, d.unit_id, d.starts_at, d.expires_at
    FROM $d d
    JOIN kinship_live_users issuer ON issuer.actor_id = d.grantor_id
    JOIN kinship_live_users recipient ON recipient.actor_id = d.grantee_id
    JOIN $units u ON u.id = d.unit_id AND u.workspace_id = d.workspace_id
    WHERE d.workspace_id = ? AND d.grantee_id = ? AND d.grantor_id <> d.grantee_id
      AND d.revoked_at IS NULL AND d.expires_at > ?
), kinship_actors AS (
    SELECT $userKey AS actor_id FROM $userTable WHERE $userKey = ?
    UNION SELECT grantor_id FROM kinship_delegations
),
SQL;
            $bindings = [...$live->getBindings(), $scope, $id, $now, $id];
            $actor = 'IN (SELECT actor_id FROM kinship_actors)';
            $actorBindings = [];
            // Only base grants are joined: delegated permissions never become delegable.
            // First intersect the target permission with the requested window, then
            // intersect that result with the grantor's independent delegation authority.
            $reserved = ControlPermissions::reserved();
            $reservedPlaceholders = implode(', ', array_fill(0, count($reserved), '?'));
            $delegationCte = <<<SQL
, kinship_delegated_target AS (
    SELECT d.grantor_id, b.name, d.unit_id,
        CASE WHEN b.starts_at IS NULL OR b.starts_at < d.starts_at THEN d.starts_at ELSE b.starts_at END AS starts_at,
        CASE WHEN b.expires_at IS NULL OR b.expires_at > d.expires_at THEN d.expires_at ELSE b.expires_at END AS expires_at
    FROM kinship_delegations d
    JOIN kinship_base b ON b.subject_id = d.grantor_id AND b.permission_id = d.permission_id
        AND (b.unit_id IS NULL OR b.unit_id = d.unit_id)
    WHERE b.name NOT IN ($reservedPlaceholders)
)
SQL;
            $tail = <<<SQL
UNION ALL
SELECT d.name, d.unit_id,
    CASE WHEN c.starts_at IS NULL OR c.starts_at < d.starts_at THEN d.starts_at ELSE c.starts_at END,
    CASE WHEN c.expires_at IS NULL OR c.expires_at > d.expires_at THEN d.expires_at ELSE c.expires_at END
FROM kinship_delegated_target d
JOIN kinship_base c ON c.subject_id = d.grantor_id AND $controlMatch
    AND (c.unit_id IS NULL OR c.unit_id = d.unit_id)
SQL;
            $tailBindings = [...$reserved, $id, ControlPermissions::delegation()];
            if ($appointments && $respectIssuerRestrictions) {
                // Split the delegation window at each issuer restriction boundary. A restriction
                // on either the delegated permission or the delegation control suspends it.
                $restrictions = $table('permission_restrictions');
                $delegationCte .= <<<SQL
, kinship_candidates AS (
    SELECT DISTINCT d.grantor_id, d.name, d.unit_id,
        CASE WHEN c.starts_at IS NULL OR c.starts_at < d.starts_at THEN d.starts_at ELSE c.starts_at END AS starts_at,
        CASE WHEN c.expires_at IS NULL OR c.expires_at > d.expires_at THEN d.expires_at ELSE c.expires_at END AS expires_at
    FROM kinship_delegated_target d
    JOIN kinship_base c ON c.subject_id = d.grantor_id AND $controlMatch
        AND (c.unit_id IS NULL OR c.unit_id = d.unit_id)
), kinship_blocks AS (
    SELECT x.grantor_id, x.name, x.unit_id, x.starts_at, x.expires_at,
        b.starts_at AS block_start, b.expires_at AS block_end
    FROM kinship_candidates x
    JOIN $restrictions b ON b.$uk = x.grantor_id AND b.workspace_id = ?
        AND (b.unit_id IS NULL OR b.unit_id = x.unit_id)
        AND b.starts_at < x.expires_at AND (b.expires_at IS NULL OR b.expires_at > x.starts_at)
    JOIN $permissions p ON p.$ppk = b.$pk AND p.deleted_at IS NULL
    WHERE (p.name = x.name OR p.name = ?) AND x.starts_at < x.expires_at
), kinship_boundaries AS (
    SELECT grantor_id, name, unit_id, starts_at, expires_at, starts_at AS boundary FROM kinship_candidates WHERE starts_at < expires_at
    UNION SELECT grantor_id, name, unit_id, starts_at, expires_at, expires_at FROM kinship_candidates WHERE starts_at < expires_at
    UNION SELECT grantor_id, name, unit_id, starts_at, expires_at, block_start FROM kinship_blocks WHERE block_start > starts_at AND block_start < expires_at
    UNION SELECT grantor_id, name, unit_id, starts_at, expires_at, block_end FROM kinship_blocks WHERE block_end > starts_at AND block_end < expires_at
), kinship_segments AS (
    SELECT *, LEAD(boundary) OVER (PARTITION BY grantor_id, name, unit_id, starts_at, expires_at ORDER BY boundary) AS next_boundary
    FROM kinship_boundaries
)
SQL;
                $tail = <<<'SQL'
UNION ALL
SELECT s.name, s.unit_id, s.boundary, s.next_boundary FROM kinship_segments s
WHERE s.next_boundary IS NOT NULL AND NOT EXISTS (
    SELECT 1 FROM kinship_blocks b WHERE b.grantor_id = s.grantor_id AND b.name = s.name AND b.unit_id = s.unit_id
      AND b.starts_at = s.starts_at AND b.expires_at = s.expires_at
      AND b.block_start <= s.boundary AND (b.block_end IS NULL OR b.block_end > s.boundary)
)
SQL;
                $tailBindings = [...$reserved, ControlPermissions::delegation(), $scope, ControlPermissions::delegation(), $id];
            }
        }
        if ($appointments) {
            $positionSeed = <<<SQL
    UNION
    SELECT m.$uk, link.$rk, m.unit_id, link.include_descendants, m.starts_at, m.ends_at, 1
    FROM $memberships m
    JOIN $positions pos ON pos.id = m.position_id AND pos.workspace_id = m.workspace_id AND pos.unit_id = m.unit_id
    JOIN $positionRole link ON link.position_id = pos.id AND link.workspace_id = pos.workspace_id
    JOIN $units u ON u.id = m.unit_id AND u.workspace_id = m.workspace_id
    JOIN $roles r ON r.$rpk = link.$rk AND r.$rs = m.workspace_id AND r.deleted_at IS NULL
    WHERE m.workspace_id = ? AND m.$uk $actor AND m.status = 'active'
      AND (m.ends_at IS NULL OR m.ends_at > ?)
SQL;
            $positionBindings = [$scope, ...$actorBindings, $now];
        }
        // UNION (distinct) at recursive steps deduplicates diamond inheritance and terminates repeated nodes.
        // Carry the subject through both recursions: a grantor's authority cannot become the recipient's base authority.
        $sql = <<<SQL
WITH RECURSIVE $prefix kinship_scope_tree(subject_id, role_id, unit_id, include_descendants, starts_at, expires_at, appointment) AS (
    SELECT a.$uk, a.$rk, a.unit_id, a.include_descendants, a.starts_at, a.expires_at, 0
    FROM $ra a
    JOIN $units u ON u.id = a.unit_id AND u.workspace_id = a.workspace_id
    JOIN $roles r ON r.$rpk = a.$rk AND r.$rs = a.workspace_id AND r.deleted_at IS NULL
    WHERE a.workspace_id = ? AND a.$uk $actor
      AND (a.expires_at IS NULL OR a.expires_at > ?)
    $positionSeed
    UNION
    SELECT s.subject_id, s.role_id, child.id, s.include_descendants, s.starts_at, s.expires_at, s.appointment
    FROM kinship_scope_tree s
    JOIN $units child ON child.parent_id = s.unit_id AND child.workspace_id = ?
    WHERE s.include_descendants = TRUE
), kinship_roots(subject_id, role_id, unit_id, starts_at, expires_at, appointment) AS (
    SELECT subject_id, role_id, unit_id, starts_at, expires_at, appointment FROM kinship_scope_tree
    UNION
    SELECT a.$uk, r.$rpk, NULL, NULL, NULL, 0 FROM $ru a
    JOIN $roles r ON r.$rpk = a.$rk
    WHERE a.$uk $actor AND r.$rs = ? AND r.deleted_at IS NULL
    UNION
    SELECT a.$uk, r.$rpk, NULL, NULL, NULL, 0 FROM $gu a
    JOIN $groups grp ON grp.$gpk = a.$gk
    JOIN $gr link ON link.$gk = grp.$gpk
    JOIN $roles r ON r.$rpk = link.$rk
    WHERE a.$uk $actor AND grp.$gs = ? AND r.$rs = ? AND r.deleted_at IS NULL $groupLive
), kinship_effective(subject_id, role_id, unit_id, starts_at, expires_at, appointment) AS (
    SELECT subject_id, role_id, unit_id, starts_at, expires_at, appointment FROM kinship_roots
    UNION
    SELECT e.subject_id, child.$rpk, e.unit_id, e.starts_at, e.expires_at, e.appointment
    FROM kinship_effective e
    JOIN $ri edge ON edge.role_id = e.role_id AND edge.workspace_id = ?
    JOIN $roles child ON child.$rpk = edge.inherited_role_id AND child.$rs = edge.workspace_id AND child.deleted_at IS NULL
), kinship_base AS (
    SELECT e.subject_id AS subject_id, p.$ppk AS permission_id, p.name AS name, e.unit_id AS unit_id,
        e.starts_at AS starts_at, e.expires_at AS expires_at
    FROM kinship_effective e JOIN $pr link ON link.$rk = e.role_id
    JOIN $permissions p ON p.$ppk = link.$pk AND p.deleted_at IS NULL
    $positionFilter
    UNION ALL
    SELECT a.$uk, p.$ppk, p.name, NULL, NULL, NULL FROM $pu a
    JOIN $permissions p ON p.$ppk = a.$pk AND p.deleted_at IS NULL
    WHERE a.$uk $actor AND a.$rs = ?
    UNION ALL
    SELECT a.$uk, p.$ppk, p.name, NULL, NULL, NULL FROM $gu a
    JOIN $groups grp ON grp.$gpk = a.$gk
    JOIN $gp link ON link.$gk = grp.$gpk
    JOIN $permissions p ON p.$ppk = link.$pk AND p.deleted_at IS NULL
    WHERE a.$uk $actor AND grp.$gs = ? $groupLive
)$delegationCte
SELECT name, unit_id, starts_at, expires_at FROM kinship_base WHERE subject_id = ?
$tail
SQL;
        $alias = $grammar->wrapTable('kinship_structured');

        return $db->query()->fromRaw('('.$sql.') as '.$alias, [
            ...$bindings, $scope, ...$actorBindings, $now, ...$positionBindings, $scope,
            ...$actorBindings, $scope, ...$actorBindings, $scope, $scope,
            $scope, ...$positionFilterBindings, ...$actorBindings, $scope, ...$actorBindings, $scope,
            ...($delegated ? $tailBindings : [$id]),
        ])->select('name', 'unit_id', 'starts_at', 'expires_at')->useWritePdo();
    }
}
