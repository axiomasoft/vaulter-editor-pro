<?php

declare(strict_types=1);

return [
    'approvals' => [
        // Set to 'assignee' to expose approval binding and outcome routes.
        'http' => 'disabled',
    ],
    'pins' => [
        // Protect active pins during pruning and mark indefinite pins keep_forever.
        'enforce_retention' => true,
    ],
    'anchors' => [
        // Maximum JSON encoded payload size in bytes for selector_payload.
        'max_selector_bytes' => 16384,
        // Maximum JSON nesting depth for selector_payload.
        'max_selector_depth' => 16,
        // Maximum quote text byte length stored per anchor.
        'max_quote_bytes' => 4096,
    ],
];
