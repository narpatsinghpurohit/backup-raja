<?php

namespace App\Services\Validators;

use App\Services\Neo4j\Neo4jServer;

class Neo4jConnectionValidator implements ConnectionValidatorInterface
{
    public function validate(array $credentials): bool
    {
        app()->makeWith(Neo4jServer::class, ['credentials' => $credentials])->check();

        return true;
    }
}
