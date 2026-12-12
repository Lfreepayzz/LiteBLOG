<?php
declare(strict_types=1);
require __DIR__.'/worker-bootstrap.php';
worker_require_server_version('Outbox workers');

$limit = max(1, min(500, (int)($argv[1] ?? 100)));
$processed = process_outbox_events($limit);
fwrite(STDOUT, "Processed {$processed} outbox events.\n");
