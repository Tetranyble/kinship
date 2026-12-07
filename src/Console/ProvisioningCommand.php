<?php

namespace Tetranyble\Kinship\Console;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Console\Command;
use RuntimeException;
use Tetranyble\Kinship\Administration\ConsoleProvisioning;

abstract class ProvisioningCommand extends Command
{
    /**
     * @param  list<string>  $values
     */
    protected function executeMutation(ConsoleProvisioning $provisioning, bool $grant, string $target, string $identifier,
        string $kind, array $values, bool $all, ?string $unit = null, bool $descendants = false): int
    {
        if (app()->environment('production') && ! $this->option('force')) {
            $this->error('Trusted provisioning in production requires --force.');

            return self::FAILURE;
        }
        try {
            $count = $provisioning->mutate($grant, $target, $identifier, $kind, $values, $all,
                $this->option('workspace'), (bool) $this->option('global'), (string) $this->option('user-key'), $unit, $descendants);
        } catch (RuntimeException|\InvalidArgumentException|AuthorizationException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
        $this->info(($grant ? 'Granted' : 'Revoked').' selected '.$kind.' grants ('.$count.' selected, not necessarily changed).');

        return self::SUCCESS;
    }
}
