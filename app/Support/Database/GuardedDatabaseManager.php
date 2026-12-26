<?php

namespace App\Support\Database;

use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Database\DatabaseManager;

use function Illuminate\Support\enum_value;

final class GuardedDatabaseManager extends DatabaseManager
{
    public function __construct($app, ConnectionFactory $factory, private readonly WorktreeDatabaseGuard $guard)
    {
        parent::__construct($app, $factory);
    }

    public function connection($name = null)
    {
        [$database] = $this->parseConnectionName(enum_value($name) ?: $this->getDefaultConnection());
        $this->guard->validate($this->configuration($database));
        $connection = parent::connection($name);
        $this->guard->validate($connection->getConfig());

        return $connection;
    }

    protected function makeConnection($name)
    {
        // Covers custom named/driver extensions which bypass ConnectionFactory.
        $this->guard->validate($this->configuration($name));

        return parent::makeConnection($name);
    }
}
