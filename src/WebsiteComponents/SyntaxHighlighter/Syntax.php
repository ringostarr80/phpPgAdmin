<?php

declare(strict_types=1);

namespace PhpPgAdmin\WebsiteComponents\SyntaxHighlighter;

/**
 * The syntax of a programming language of PostgreSQL, as far as SyntaxHighlighter marks it: the comments, the literals
 * and the keywords. The keywords are those of the legacy libraries/highlight.php.
 */
enum Syntax
{
    case Java;
    case Perl;
    case Php;
    case Python;
    case Ruby;
    case Sql;

    private const JAVA_KEYWORDS = [
        'abstract', 'boolean', 'break', 'byte', 'case', 'catch', 'char', 'class', 'const', 'continue', 'default', 'do',
        'double', 'else', 'extends', 'final', 'finally', 'float', 'for', 'goto', 'if', 'implements', 'import',
        'instanceof', 'int', 'interface', 'long', 'native', 'new', 'package', 'private', 'protected', 'public',
        'return', 'short', 'static', 'strictfp', 'super', 'switch', 'synchronized', 'this', 'throw', 'throws',
        'transient', 'try', 'void', 'volatile', 'while',
    ];

    private const PERL_KEYWORDS = [
        'ARGV', 'DATA', 'ENV', 'SIG', 'STDERR', 'STDIN', 'STDOUT', 'and', 'atan2', 'bind', 'binmode', 'bless', 'caller',
        'chdir', 'chmod', 'chomp', 'chop', 'chown', 'chr', 'chroot', 'class', 'close', 'closedir', 'cmp', 'connect',
        'continue', 'cos', 'crypt', 'dbmclose', 'dbmopen', 'defined', 'delete', 'die', 'do', 'dump', 'each', 'else',
        'elsif', 'endgrent', 'endhostent', 'endnetent', 'endprotent', 'endpwent', 'endservent', 'eof', 'eq', 'eval',
        'exec', 'exists', 'exit', 'exp', 'fcntl', 'fileno', 'flock', 'for', 'foreach', 'fork', 'format', 'formline',
        'ge', 'getc', 'getgrent', 'getgrid', 'getgrnam', 'gethostbyaddr', 'gethostbyname', 'gethostent', 'getlogin',
        'getnetbyaddr', 'getnetbyname', 'getnetent', 'getpeername', 'getpgrp', 'getppid', 'getpriority',
        'getprotobyname', 'getprotobynumber', 'getprotoent', 'getpwent', 'getpwnam', 'getpwuid', 'getservbyname',
        'getservbyport', 'getservent', 'getsockname', 'getsockopt', 'glob', 'gmtime', 'goto', 'grep', 'hex', 'if',
        'import', 'index', 'int', 'ioctl', 'join', 'keys', 'kill', 'last', 'lc', 'lcfirst', 'le', 'length', 'link',
        'listen', 'local', 'localtime', 'log', 'lstat', 'm', 'map', 'mkdir', 'msgctl', 'msgget', 'msgrcv', 'msgsnd',
        'my', 'ne', 'next', 'no', 'not', 'oct', 'open', 'opendir', 'or', 'ord', 'pack', 'package', 'pipe', 'pop', 'pos',
        'print', 'printf', 'push', 'q', 'qq', 'quotemeta', 'qw', 'qx', 'rand', 'read', 'readdir', 'readlink', 'recv',
        'redo', 'ref', 'refname', 'require', 'reset', 'return', 'reverse', 'rewinddir', 'rindex', 'rmdir', 's',
        'scalar', 'seek', 'seekdir', 'select', 'semctl', 'semget', 'semop', 'send', 'setgrent', 'sethostent',
        'setnetent', 'setpgrp', 'setpriority', 'setprotoent', 'setpwent', 'setservent', 'setsockopt', 'shift', 'shmctl',
        'shmget', 'shmread', 'shmwrite', 'shutdown', 'sin', 'sleep', 'socket', 'socketpair', 'sort', 'splice', 'split',
        'sprintf', 'sqrt', 'srand', 'stat', 'study', 'sub', 'substr', 'symlink', 'syscall', 'sysopen', 'sysread',
        'system', 'syswrite', 'tell', 'telldir', 'tie', 'tied', 'time', 'times', 'tr', 'truncate', 'uc', 'ucfirst',
        'umask', 'undef', 'unless', 'unlink', 'unpack', 'unshift', 'untie', 'until', 'use', 'utime', 'values', 'vec',
        'wait', 'waitpid', 'wantarray', 'warn', 'while', 'write', 'y',
    ];

    private const PHP_KEYWORDS = [
        '__CLASS__', '__FILE__', '__FUNCTION__', '__LINE__', 'and', 'array', 'as', 'break', 'case', 'cfunction',
        'class', 'const', 'continue', 'declare', 'default', 'die', 'do', 'echo', 'else', 'elseif', 'empty',
        'enddeclare', 'endfor', 'endforeach', 'endif', 'endswitch', 'endwhile', 'eval', 'exit', 'extends', 'for',
        'foreach', 'function', 'global', 'if', 'include', 'include_once', 'isset', 'list', 'new', 'old_function', 'or',
        'print', 'require', 'require_once', 'return', 'static', 'switch', 'unset', 'use', 'var', 'while', 'xor',
    ];

    private const PYTHON_KEYWORDS = [
        'and', 'assert', 'break', 'class', 'continue', 'def', 'del', 'elif', 'else', 'except', 'exec', 'finally', 'for',
        'from', 'global', 'if', 'import', 'in', 'is', 'lambda', 'not', 'or', 'pass', 'print', 'raise', 'return', 'try',
        'while', 'yield',
    ];

    private const RUBY_KEYWORDS = [
        'alias', 'and', 'begin', 'break', 'case', 'class', 'def', 'defined', 'do', 'else', 'elsif', 'end', 'ensure',
        'false', 'for', 'if', 'in', 'module', 'next', 'nil', 'not', 'or', 'redo', 'rescue', 'retry', 'return', 'self',
        'super', 'then', 'true', 'undef', 'unless', 'until', 'when', 'while', 'yield',
    ];

    private const SQL_KEYWORDS = [
        'abort', 'abs', 'absolute', 'access', 'action', 'ada', 'add', 'admin', 'after', 'aggregate', 'alias', 'all',
        'allocate', 'alter', 'analyse', 'analyze', 'and', 'any', 'are', 'array', 'as', 'asc', 'asensitive', 'assertion',
        'assignment', 'asymmetric', 'at', 'atomic', 'authorization', 'avg', 'backward', 'before', 'begin', 'between',
        'bigint', 'binary', 'bit', 'bit_length', 'bitvar', 'blob', 'boolean', 'both', 'breadth', 'by', 'c', 'cache',
        'call', 'called', 'cardinality', 'cascade', 'cascaded', 'case', 'cast', 'catalog', 'catalog_name', 'chain',
        'char', 'char_length', 'character', 'character_length', 'character_set_catalog', 'character_set_name',
        'character_set_schema', 'characteristics', 'check', 'checked', 'checkpoint', 'class', 'class_origin', 'clob',
        'close', 'cluster', 'coalesce', 'cobol', 'collate', 'collation', 'collation_catalog', 'collation_name',
        'collation_schema', 'column', 'column_name', 'command_function', 'command_function_code', 'comment', 'commit',
        'committed', 'completion', 'condition_number', 'connect', 'connection', 'connection_name', 'constraint',
        'constraint_catalog', 'constraint_name', 'constraint_schema', 'constraints', 'constructor', 'contains',
        'continue', 'conversion', 'convert', 'copy', 'corresponding', 'count', 'create', 'createdb', 'createuser',
        'cross', 'cube', 'current', 'current_date', 'current_path', 'current_role', 'current_time', 'current_timestamp',
        'current_user', 'cursor', 'cursor_name', 'cycle', 'data', 'database', 'date', 'datetime_interval_code',
        'datetime_interval_precision', 'day', 'deallocate', 'dec', 'decimal', 'declare', 'default', 'defaults',
        'deferrable', 'deferred', 'defined', 'definer', 'delete', 'delimiter', 'delimiters', 'depth', 'deref', 'desc',
        'describe', 'descriptor', 'destroy', 'destructor', 'deterministic', 'diagnostics', 'dictionary', 'disconnect',
        'dispatch', 'distinct', 'do', 'domain', 'double', 'drop', 'dynamic', 'dynamic_function',
        'dynamic_function_code', 'each', 'else', 'encoding', 'encrypted', 'end', 'equals', 'escape', 'every', 'except',
        'exception', 'excluding', 'exclusive', 'exec', 'execute', 'existing', 'exists', 'explain', 'external',
        'extract', 'false', 'fetch', 'final', 'first', 'float', 'for', 'force', 'foreign', 'fortran', 'forward',
        'found', 'free', 'freeze', 'from', 'full', 'function', 'g', 'general', 'generated', 'get', 'global', 'go',
        'goto', 'grant', 'granted', 'group', 'grouping', 'handler', 'having', 'hierarchy', 'hold', 'host', 'hour',
        'identity', 'if', 'ignore', 'ilike', 'immediate', 'immutable', 'implementation', 'implicit', 'in', 'including',
        'increment', 'index', 'indicator', 'infix', 'inherits', 'initialize', 'initially', 'inner', 'inout', 'input',
        'insensitive', 'insert', 'instance', 'instantiable', 'instead', 'int', 'integer', 'intersect', 'interval',
        'into', 'invoker', 'is', 'isnull', 'isolation', 'iterate', 'join', 'k', 'key', 'key_member', 'key_type',
        'lancompiler', 'language', 'large', 'last', 'lateral', 'leading', 'left', 'length', 'less', 'level', 'like',
        'limit', 'listen', 'load', 'local', 'localtime', 'localtimestamp', 'location', 'locator', 'lock', 'loop',
        'lower', 'm', 'map', 'match', 'max', 'maxvalue', 'message_length', 'message_octet_length', 'message_text',
        'method', 'min', 'minute', 'minvalue', 'mod', 'mode', 'modifies', 'modify', 'module', 'month', 'more', 'move',
        'mumps', 'name', 'names', 'national', 'natural', 'nchar', 'nclob', 'new', 'next', 'no', 'nocreatedb',
        'nocreateuser', 'none', 'not', 'nothing', 'notice', 'notify', 'notnull', 'null', 'nullable', 'nullif', 'number',
        'numeric', 'object', 'octet_length', 'of', 'off', 'offset', 'oids', 'old', 'on', 'only', 'open', 'operation',
        'operator', 'option', 'options', 'or', 'order', 'ordinality', 'out', 'outer', 'output', 'overlaps', 'overlay',
        'overriding', 'owner', 'pad', 'parameter', 'parameter_mode', 'parameter_name', 'parameter_ordinal_position',
        'parameter_specific_catalog', 'parameter_specific_name', 'parameter_specific_schema', 'parameters', 'partial',
        'pascal', 'password', 'path', 'pendant', 'placing', 'pli', 'position', 'postfix', 'precision', 'prefix',
        'preorder', 'prepare', 'preserve', 'primary', 'prior', 'privileges', 'procedural', 'procedure', 'public',
        'quote_ident', 'quote_literal', 'raise', 'read', 'reads', 'real', 'recheck', 'record', 'recursive', 'ref',
        'refcursor', 'references', 'referencing', 'reindex', 'relative', 'rename', 'repeatable', 'replace', 'reset',
        'restart', 'restrict', 'result', 'return', 'returned_length', 'returned_octet_length', 'returned_sqlstate',
        'returns', 'revoke', 'right', 'role', 'rollback', 'rollup', 'routine', 'routine_catalog', 'routine_name',
        'routine_schema', 'row', 'row_count', 'rows', 'rowtype', 'rule', 'savepoint', 'scale', 'schema', 'schema_name',
        'scope', 'scroll', 'search', 'second', 'section', 'security', 'select', 'self', 'sensitive', 'sequence',
        'serializable', 'server_name', 'session', 'session_user', 'set', 'setof', 'sets', 'share', 'show', 'similar',
        'simple', 'size', 'smallint', 'some', 'source', 'space', 'specific', 'specific_name', 'specifictype', 'sql',
        'sqlcode', 'sqlerror', 'sqlexception', 'sqlstate', 'sqlwarning', 'stable', 'start', 'state', 'statement',
        'static', 'statistics', 'stdin', 'stdout', 'storage', 'strict', 'structure', 'style', 'subclass_origin',
        'sublist', 'substring', 'sum', 'symmetric', 'sysid', 'system', 'system_user', 'table', 'table_name', 'temp',
        'template', 'temporary', 'terminate', 'text', 'than', 'then', 'time', 'timestamp', 'timezone_hour',
        'timezone_minute', 'to', 'toast', 'trailing', 'transaction', 'transaction_active', 'transactions_committed',
        'transactions_rolled_back', 'transform', 'transforms', 'translate', 'translation', 'treat', 'trigger',
        'trigger_catalog', 'trigger_name', 'trigger_schema', 'trim', 'true', 'truncate', 'trusted', 'type',
        'uncommitted', 'under', 'unencrypted', 'union', 'unique', 'unknown', 'unlisten', 'unnamed', 'unnest', 'until',
        'update', 'upper', 'usage', 'user', 'user_defined_type_catalog', 'user_defined_type_name',
        'user_defined_type_schema', 'using', 'vacuum', 'valid', 'validator', 'value', 'values', 'varchar', 'variable',
        'varying', 'verbose', 'version', 'view', 'volatile', 'when', 'whenever', 'where', 'with', 'without', 'work',
        'write', 'year', 'zone',
    ];

    /**
     * Literals in quotes, in which a backslash escapes the next character.
     */
    private const BACKSLASH_ESCAPED_LITERALS = <<<'REGEX'
        '(?:[^'\\]|\\.)*+'?|"(?:[^"\\]|\\.)*+"?
        REGEX;

    /**
     * The same, which end at the end of a line, as in Java.
     */
    private const BACKSLASH_ESCAPED_ONE_LINE_LITERALS = <<<'REGEX'
        '(?:[^'\\\n]|\\.)*+'?|"(?:[^"\\\n]|\\.)*+"?
        REGEX;

    private const BLOCK_COMMENT = '/\*.*?(?:\*/|\z)';

    /**
     * Literals in quotes, in which two quotes stand for one, as in SQL. The double quotes enclose names, which the
     * legacy highlighter marked as literals too.
     */
    private const DOUBLED_QUOTE_LITERALS = <<<'REGEX'
        '(?:[^']|'')*+'?|"(?:[^"]|"")*+"?
        REGEX;

    /**
     * The syntax of a programming language, null for one that it does not know. These are the names of the legacy
     * Postgres::$langmap, and plpython3u.
     */
    public static function ofProgrammingLanguage(string $language): ?self
    {
        return match ($language) {
            'java', 'javau', 'pljava', 'pljavau', 'plj', 'plju' => self::Java,
            'perl', 'perlu', 'plperl', 'plperlu' => self::Perl,
            'php', 'phpu', 'plphp', 'plphpu' => self::Php,
            'python', 'pythonu', 'plpython', 'plpythonu', 'plpython3u' => self::Python,
            'ruby', 'rubyu', 'plruby', 'plrubyu' => self::Ruby,
            'sql', 'plpgsql' => self::Sql,
            default => null,
        };
    }

    /**
     * Whether the keywords are keywords whatever case their letters have.
     */
    public function ignoresCase(): bool
    {
        return $this === self::Sql;
    }

    /**
     * @return non-empty-list<string> In lower case for a syntax that ignores the case.
     */
    public function keywords(): array
    {
        return match ($this) {
            self::Java => self::JAVA_KEYWORDS,
            self::Perl => self::PERL_KEYWORDS,
            self::Php => self::PHP_KEYWORDS,
            self::Python => self::PYTHON_KEYWORDS,
            self::Ruby => self::RUBY_KEYWORDS,
            self::Sql => self::SQL_KEYWORDS,
        };
    }

    /**
     * A regular expression that matches the comments, the literals and the words, in the groups comment, literal and
     * word. A comment or a literal that does not end goes on to the end of the code.
     */
    public function pattern(): string
    {
        [$comment, $literal] = match ($this) {
            self::Java => ['//[^\n]*+|' . self::BLOCK_COMMENT, self::BACKSLASH_ESCAPED_ONE_LINE_LITERALS],
            self::Perl, self::Python, self::Ruby => ['#[^\n]*+', self::BACKSLASH_ESCAPED_LITERALS],
            self::Php => ['(?://|#)[^\n]*+|' . self::BLOCK_COMMENT, self::BACKSLASH_ESCAPED_LITERALS],
            self::Sql => ['--[^\n]*+|' . self::BLOCK_COMMENT, self::DOUBLED_QUOTE_LITERALS],
        };

        // A word takes in the bytes of the characters beyond ASCII and the $ of the variables, so that no keyword is
        // found in the middle of a name.
        return '~(?<comment>' . $comment . ')|(?<literal>' . $literal . ')|(?<word>[\w$\x80-\xFF]++)~s';
    }
}
