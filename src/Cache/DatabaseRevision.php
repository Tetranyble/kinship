<?php

namespace Tetranyble\Kinship\Cache;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use RuntimeException;
use Tetranyble\Kinship\Contracts\AuthorizationContextResolver;
use Tetranyble\Kinship\Contracts\WorkspaceResolver;
use Tetranyble\Kinship\Permissions\DatabasePermissionGrantSource;
use Tetranyble\Kinship\Support\AuthorizationContext;
use Tetranyble\Kinship\Support\KinshipModels;
use Tetranyble\Kinship\Support\LiveAuthorizationSubject;
use Tetranyble\Kinship\Support\WorkspaceConfiguration;
use Tetranyble\Kinship\Workspace\ModelAuthorizationContextResolver;
use Tetranyble\Kinship\Workspace\ModelWorkspaceResolver;

/** Database is the source of cache generations. Redis is only a disposable snapshot store. */
final class DatabaseRevision
{
    public static function enabled(): bool
    {
        return config('kinship.cache.consistency', 'strict') === 'revision';
    }

    public function connection(): Connection
    {
        return (new (KinshipModels::role()))->getConnection();
    }

    public function table(): string
    {
        return (string) config('kinship.tables.authorization_revision', 'authorization_revision');
    }

    /**
     * All built-in grant tables plus the host identity table. Custom grant sources must use live mode.
     *
     * @return list<string>
     */
    public function tables(): array
    {
        $db = $this->connection();
        $tables = [];
        foreach ([KinshipModels::role(), KinshipModels::permission(), KinshipModels::group(), KinshipModels::user()] as $class) {
            $model = new $class;
            if ($model->getConnection() !== $db) {
                throw new RuntimeException('Revision caching requires a shared grant and identity connection.');
            }
            $tables[] = $model->getTable();
        }
        $keys = ['role_user', 'permission_user', 'permission_role', 'group_user', 'group_role', 'group_permission'];
        if (config('kinship.organization.enabled', false)) {
            $keys = [...$keys, 'unit_types', 'units', 'positions', 'memberships', 'role_assignments', 'role_inheritance', 'delegations', 'position_role', 'permission_restrictions'];
        }
        foreach ($keys as $key) {
            $tables[] = (string) config('kinship.tables.'.$key, $key);
        }
        // Workspace deletions can cascade into host-owned identities on MySQL.
        if (app(WorkspaceConfiguration::class)->enabledFor()) {
            $workspace = new (KinshipModels::workspace());
            if ($workspace->getConnection() !== $db) {
                throw new RuntimeException('Revision caching requires a shared workspace connection.');
            }
            $tables[] = $workspace->getTable();
        }
        $tables = array_values(array_unique($tables));
        sort($tables);
        if (in_array($this->table(), $tables, true)) {
            throw new RuntimeException('Revision table cannot be a grant table.');
        }

        return $tables;
    }

    /**
     * @param  list<string>  $tables
     */
    private function fingerprint(array $tables): string
    {
        return hash('sha256', json_encode([$this->connection()->getDriverName(), $this->connection()->getDatabaseName(), $this->connection()->getTablePrefix(), $this->table(), $tables], JSON_THROW_ON_ERROR));
    }

    private function quote(string $name): string
    {
        // Grammar::wrap does not add the table prefix to trigger names.
        return $this->connection()->getQueryGrammar()->wrap($name);
    }

    /**
     * @return list<string>
     */
    private function names(string $table): array
    {
        $prefix = $this->connection()->getTablePrefix();

        return RevisionTriggerSql::names($prefix.$table, $prefix.$this->table());
    }

    public function install(): void
    {
        $db = $this->connection();
        $tables = $this->tables();
        $grammar = $db->getQueryGrammar();
        $revision = $grammar->wrapTable($this->table());
        foreach ($tables as $table) {
            if (! $db->getSchemaBuilder()->hasTable($table)) {
                throw new RuntimeException('Revision migration requires existing table: '.$table);
            }
        }
        // No usable generation exists until all trigger creation statements succeed.
        foreach ($tables as $table) {
            foreach (RevisionTriggerSql::create($db->getDriverName(), $grammar->wrapTable($table), $revision, $this->names($table), $this->quote(...)) as $sql) {
                $db->unprepared($sql);
            }
        }
        $db->table($this->table())->insert(['id' => 1, 'installation' => (string) Str::ulid(), 'revision' => 0, 'fingerprint' => $this->fingerprint($tables), 'watched_tables' => json_encode($tables, JSON_THROW_ON_ERROR)]);
    }

    public function uninstall(): void
    {
        $db = $this->connection();
        $row = $db->table($this->table())->where('id', 1)->first();
        $tables = $row === null ? $this->tables() : json_decode($row->watched_tables, true, 512, JSON_THROW_ON_ERROR);
        foreach ($tables as $table) {
            if (! $db->getSchemaBuilder()->hasTable($table)) {
                continue;
            }
            foreach (RevisionTriggerSql::drop($db->getDriverName(), $db->getQueryGrammar()->wrapTable($table), $this->names($table), $this->quote(...)) as $sql) {
                $db->unprepared($sql);
            }
        }
    }

    /**
     * One lightweight primary query. Missing/mismatched revision never authorizes cached data.
     *
     * @return array<string, string>
     */
    public function versions(Model $subject, AuthorizationContext $context, WorkspaceConfiguration $workspaces): array
    {
        if (config('kinship.permission_sources') !== [DatabasePermissionGrantSource::class]
            || get_class(app(AuthorizationContextResolver::class)) !== ModelAuthorizationContextResolver::class
            || get_class(app(WorkspaceResolver::class)) !== ModelWorkspaceResolver::class
            || $subject->getConnection() !== $this->connection() || ! $subject->exists || $subject->getKey() === null) {
            throw new RuntimeException('Revision caching does not support this authorization source/context.');
        }
        $db = $this->connection();
        if ($db->transactionLevel() !== 0) {
            throw new RuntimeException('Revision caching is not used inside transactions.');
        }
        $row = $db->table($this->table())->where('id', 1)->where('fingerprint', $this->fingerprint($this->tables()))
            ->whereExists(LiveAuthorizationSubject::query($subject, $context, $workspaces))->useWritePdo()->first(['installation', 'revision']);
        if ($row === null || ! is_string($row->installation) || ! preg_match('/^[0-9]+$/D', (string) $row->revision)) {
            throw new RuntimeException('Revision cache is not installed or subject is no longer live.');
        }
        // Prevent reusing snapshots after changing authorization semantics or mappings.
        $settings = hash('sha256', serialize([config('kinship.models'), config('kinship.tables'), config('kinship.columns'), config('kinship.workspace'), config('kinship.permission_sources'), config('kinship.organization.enabled'), config('kinship.organization.position_authorization'), config('kinship.delegations'), config('kinship.management'), config('kinship.administration')]));

        return ['database_revision' => $row->installation.':'.$row->revision.':'.$settings];
    }
}
