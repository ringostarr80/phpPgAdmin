<?php

declare(strict_types=1);

use PhpPgAdmin\Website\DropFunction;

require_once __DIR__ . DIRECTORY_SEPARATOR . 'autoload.php';

$website = new DropFunction();
echo $website->buildHtmlString();
