<?php
declare(strict_types=1);

return [
    'CREATE INDEX idx_plg_zip_remote_attachments_files_status_id ON plg_zip_remote_attachments_files(status,id)',
];
