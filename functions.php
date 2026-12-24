<?php

declare(strict_types=1);

use PhpPgAdmin\Api\Functions\Tree;
use PhpPgAdmin\Infrastructure\Http\RequestParameter;
use PhpPgAdmin\Website\AlterFunction;
use PhpPgAdmin\Website\CreateFunction;
use PhpPgAdmin\Website\FunctionProperties;
use PhpPgAdmin\Website\Functions;

require_once __DIR__ . DIRECTORY_SEPARATOR . 'autoload.php';

$action = RequestParameter::getString('action') ?? '';

// The browser tree loads the Functions node of a schema from here (see PhpPgAdmin\Api\Schemas\Tree).
if ($action === 'tree') {
    $tree = new Tree();
    $tree->outputXmlTree();

    exit;
}

// The forms post to their own URLs. A post of a legacy form to save_create or save_edit, whose fields the forms cannot
// read, shows the list.
$website = match ($action) {
    'create' => new CreateFunction(),
    'edit' => new AlterFunction(),
    'properties' => new FunctionProperties(),
    default => new Functions(),
};
echo $website->buildHtmlString();
