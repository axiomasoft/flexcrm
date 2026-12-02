<?php

declare(strict_types=1);

$config = require dirname(__DIR__, 3).'/modules/messenger/Messenger/config/chatom.php';
$config['plugins']['disabled'] = [];

return $config;
