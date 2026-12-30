<?php

return [
    'create' => <<<SQL
        id_invoice VARCHAR(200) NOT NULL PRIMARY KEY,
        code_hash CHAR(64) NOT NULL UNIQUE,
        expires_at DATETIME NOT NULL,
        redeemed_at DATETIME NULL,
        device_hash CHAR(64) NULL,
        token_hash CHAR(64) NULL,
        token_expires_at DATETIME NULL,
        created_at DATETIME NOT NULL,
        UNIQUE KEY uq_zeus_device_invoice (id_invoice),
        KEY idx_zeus_token_hash (token_hash)
        SQL,
];
