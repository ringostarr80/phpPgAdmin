<?php

declare(strict_types=1);

namespace PhpPgAdmin;

enum TrailSubject: string
{
    case Database = 'database';
    case Function = 'function';
    case Role = 'role';
    case Schema = 'schema';
    case Server = 'server';
    case Tablespace = 'tablespace';
}
