<?php

namespace Tetranyble\Kinship\Console;

use Tetranyble\Kinship\Administration\ConsoleProvisioning;

final class AdminCommand extends ProvisioningCommand
{
    protected $signature = 'kinship:admin
        {user : Existing user identifier}
        {--user-key=primary : primary, uuid, email or route}
        {--workspace= : Explicit workspace identifier}
        {--global : Explicit global scope}
        {--force : Allow trusted provisioning in production}';

    protected $description = 'Explicitly grant an existing user every active permission in the selected workspace';

    public function handle(ConsoleProvisioning $provisioning): int
    {
        return $this->executeMutation($provisioning, true, 'user', (string) $this->argument('user'), 'permission', [], true);
    }
}
