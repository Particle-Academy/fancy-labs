<?php

declare(strict_types=1);
use LabHashChain\Connection;

$file = dirname(__DIR__, 2).'/lanes/hash-chain/host/Connection.php';
require $file;
$owned = 'flabs_hash_chain_0123456789abcdef';
Connection::assertName($owned, $owned);
$refused = 0;
foreach ([[$owned, 'flabs'], [$owned, 'postgres'], [$owned, 'flabs_hash_chain_fedcba9876543210'], ['flabs', 'flabs'], [$owned.'suffix', $owned.'suffix']] as [$expected, $actual]) {
    try {
        Connection::assertName($expected, $actual);
    } catch (RuntimeException) {
        $refused++;
    }
}
if ($refused !== 5) {
    throw new RuntimeException('An unowned database passed the exact-name guard.');
}
foreach (['flabs', 'postgres', 'flabs_hash_chain_fedcba9876543210'] as $other) {
    try {
        Connection::open(['backend' => 'pgsql', 'database' => $other, 'limits' => []],
            ['database' => $owned, 'host' => '127.0.0.1', 'port' => 0, 'username' => 'unit', 'password' => 'unit']);
        throw new RuntimeException('A job changed the privately retained database identity.');
    } catch (RuntimeException $error) {
        if ($error->getMessage() !== 'The hash-chain connection is not its exact owned throwaway database.') {
            throw $error;
        }
        $refused++;
    }
}
echo json_encode(['ok' => true, 'unowned_database_names_refused' => $refused], JSON_THROW_ON_ERROR)."\n";
