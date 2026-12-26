<?php

namespace App\Support\Database;

use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Connectors\ConnectionFactory;

final class GuardedConnectionFactory extends ConnectionFactory
{
    public function __construct(Container $container, private readonly WorktreeDatabaseGuard $guard)
    {
        parent::__construct($container);
    }

    public function make(array $config, $name = null)
    {
        return parent::make($this->guard->validate($config), $name);
    }

    public function createConnector(array $config)
    {
        // Lazy PDOs may connect long after make(); recheck canonical paths now.
        return parent::createConnector($this->guard->validate($config));
    }
}
