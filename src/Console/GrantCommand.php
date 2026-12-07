<?php

namespace Tetranyble\Kinship\Console;

use Tetranyble\Kinship\Administration\ConsoleProvisioning;

final class GrantCommand extends ProvisioningCommand
{
    protected $signature = 'kinship:grant
        {target : user, role or group}
        {identifier : User identifier or exact role/group name}
        {kind : permission, role, group or inherits}
        {values?* : Exact grant names}
        {--all : Select every active permission, including reserved controls}
        {--user-key=primary : primary, uuid, email or route}
        {--workspace= : Explicit workspace identifier}
        {--global : Explicit global scope}
        {--unit= : Unit slug for scoped user role grants}
        {--descendants : Include descendants of the selected unit}
        {--force : Allow trusted provisioning in production}';

    protected $description = 'Attach selected Kinship grants through trusted provisioning';

    public function handle(ConsoleProvisioning $provisioning): int
    {
        return $this->executeMutation($provisioning, true, (string) $this->argument('target'), (string) $this->argument('identifier'),
            (string) $this->argument('kind'), $this->argument('values'), (bool) $this->option('all'), $this->option('unit'), (bool) $this->option('descendants'));
    }
}
