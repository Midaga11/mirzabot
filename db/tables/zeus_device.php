<?php

return [
    'create' => <<<SQL
        id_user VARCHAR(200) NOT NULL PRIMARY KEY,
        device_hash CHAR(64) NOT NULL,
        created_at DATETIME NOT NULL
        SQL,
];
