<?php
declare(strict_types=1);
require __DIR__.'/worker-bootstrap.php';
worker_require_server_version('Notification workers');

$limit=max(1,min(500,(int)($argv[1]??100)));
$processed=process_notification_outbox($limit);
fwrite(STDOUT,"Processed {$processed} notification batches.\n");
