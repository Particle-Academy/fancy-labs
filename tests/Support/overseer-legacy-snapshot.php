<?php

declare(strict_types=1);

use FancyChat\Contract\Projection;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$state = Projection::project([[
    'seq' => 1,
    'type' => 'message.created',
    'actor' => ['kind' => 'agent', 'id' => 'example-agent'],
    'data' => ['message' => [
        'id' => 'stored-message',
        'role' => 'assistant',
        'parts' => [['id' => 'words', 'kind' => 'text', 'format' => 'plain', 'text' => 'A stored answer.']],
    ]],
]])['state'];

echo json_encode(['empty' => Projection::emptyState(), 'populated' => $state], JSON_THROW_ON_ERROR);
