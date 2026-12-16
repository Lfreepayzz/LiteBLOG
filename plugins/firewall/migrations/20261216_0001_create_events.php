<?php
declare(strict_types=1);

return [
    'CREATE TABLE plg_firewall_events (slot INT NOT NULL PRIMARY KEY,seen BIGINT NOT NULL,rule_name VARCHAR(32) NOT NULL,source_hash CHAR(16) NOT NULL,decision VARCHAR(16) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4',
];
