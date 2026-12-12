<?php
declare(strict_types=1);
require __DIR__.'/worker-bootstrap.php';
worker_require_server_version('Extension workers');

$limit=max(1,min(1000,(int)($argv[1]??100)));
echo 'Processed '.extension_process_jobs($limit)." extension jobs.\n";
