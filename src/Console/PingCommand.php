<?php

declare(strict_types=1);

namespace Beziworld\Gls\Console;

use Beziworld\Gls\Exceptions\GlsException;
use Beziworld\Gls\GlsManager;
use Illuminate\Console\Command;

/**
 * Verifies the ADE credentials of a connection: logs in and reads the services allowed for the account.
 */
final class PingCommand extends Command
{
    /** @var string */
    protected $signature = 'gls:ping {--connection= : Connection name; the default connection when omitted}';

    /** @var string */
    protected $description = 'Check the GLS ADE credentials and connection with a read-only request';

    public function handle(GlsManager $manager): int
    {
        $name = is_string($option = $this->option('connection')) && $option !== '' ? $option : $manager->getDefaultConnection();

        try {
            $client = $manager->connection($name);
            $services = $client->allowedServices();
        } catch (GlsException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->components->info(sprintf(
            'Connected to GLS ADE (%s, connection "%s"): allowed services %s.',
            $client->config()->sandbox ? 'sandbox' : 'production',
            $name,
            $services->ade !== null && $services->ade !== '' ? $services->ade : 'none',
        ));

        return self::SUCCESS;
    }
}
