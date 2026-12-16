<?php
declare(strict_types=1);

return [
    'ALTER TABLE plg_firewall_events ADD COLUMN ip VARCHAR(45) NOT NULL DEFAULT \'\'',
    'ALTER TABLE plg_firewall_events ADD COLUMN detail VARCHAR(1024) NOT NULL DEFAULT \'\'',
];
