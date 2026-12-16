<?php
declare(strict_types=1);

return [
    'ALTER TABLE plg_firewall_events ADD COLUMN method VARCHAR(8) NOT NULL DEFAULT \'\'',
    'ALTER TABLE plg_firewall_events ADD COLUMN path VARCHAR(255) NOT NULL DEFAULT \'\'',
    'ALTER TABLE plg_firewall_events ADD COLUMN rule_group INT NOT NULL DEFAULT 0',
    'ALTER TABLE plg_firewall_events ADD COLUMN status INT NOT NULL DEFAULT 0',
    'ALTER TABLE plg_firewall_events ADD COLUMN hits INT NOT NULL DEFAULT 1',
    'CREATE INDEX plg_firewall_events_seen ON plg_firewall_events (seen)',
];
