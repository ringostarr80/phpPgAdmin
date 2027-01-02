<?php

declare(strict_types=1);

namespace PhpPgAdmin\Database;

use PhpPgAdmin\Application\DTO\{
    Language as DTOLanguage,
    Role as DTORole,
    Routine as DTORoutine,
    Tablespace as DTOTablespace,
};
use PhpPgAdmin\Application\Exceptions\SuperuserRequiredException;
use PhpPgAdmin\Config;
use PhpPgAdmin\DDD\Entities\ServerSession;
use PhpPgAdmin\DDD\ValueObjects\{Language, Role, Routine, Tablespace};
use PhpPgAdmin\DDD\ValueObjects\Role\Memberships;
use PhpPgAdmin\DDD\ValueObjects\Routine\{Attributes, Implementation, Options, Signature};
use PhpPgAdmin\DDD\ValueObjects\Server\SslMode;
use PhpPgAdmin\Enums\RevokeType;

final class PhpPgAdminConnection extends \PDO
{
    /**
     * Map of database encoding names to HTTP encoding names. If a
     * database encoding does not appear in this list, then its HTTP
     * encoding name is the same as its database encoding name.
     */
    public const CODEMAP = [
        'BIG5' => 'BIG5',
        'EUC_CN' => 'GB2312',
        'EUC_JP' => 'EUC-JP',
        'EUC_KR' => 'EUC-KR',
        'EUC_TW' => 'EUC-TW',
        'GB18030' => 'GB18030',
        'GBK' => 'GB2312',
        'ISO_8859_5' => 'ISO-8859-5',
        'ISO_8859_6' => 'ISO-8859-6',
        'ISO_8859_7' => 'ISO-8859-7',
        'ISO_8859_8' => 'ISO-8859-8',
        'JOHAB' => 'CP1361',
        'KOI8' => 'KOI8-R',
        'LATIN1' => 'ISO-8859-1',
        'LATIN2' => 'ISO-8859-2',
        'LATIN3' => 'ISO-8859-3',
        'LATIN4' => 'ISO-8859-4',
        'LATIN5' => 'ISO-8859-9',
        'LATIN6' => 'ISO-8859-10',
        'LATIN7' => 'ISO-8859-13',
        'LATIN8' => 'ISO-8859-14',
        'LATIN9' => 'ISO-8859-15',
        'LATIN10' => 'ISO-8859-16',
        'SJIS' => 'SHIFT_JIS',
        'SQL_ASCII' => 'US-ASCII',
        'UHC' => 'WIN949',
        'UTF8' => 'UTF-8',
        'WIN866' => 'CP866',
        'WIN874' => 'CP874',
        'WIN1250' => 'CP1250',
        'WIN1251' => 'CP1251',
        'WIN1252' => 'CP1252',
        'WIN1256' => 'CP1256',
        'WIN1258' => 'CP1258',
    ];
    public const MAX_NAME_LENGTH = 63;

    /**
     * The largest number of the type real, in which PostgreSQL stores the cost and the rows of a function.
     */
    private const MAX_REAL = 3.402_823_5e38;

    /**
     * As JSON, a date is in ISO 8601 with every DateStyle.
     */
    private const SELECT_ROLES = "SELECT rolname, rolsuper, rolcreatedb, rolcreaterole, rolinherit, rolcanlogin,
        rolconnlimit, pg_catalog.to_json(rolvaliduntil) OPERATOR(pg_catalog.#>>) '{}' AS rolvaliduntil, rolconfig
        FROM pg_catalog.pg_roles";

    /**
     * The SQLSTATE of a statement that the user may not run (insufficient_privilege).
     */
    private const SQLSTATE_INSUFFICIENT_PRIVILEGE = '42501';

    /**
     * The start of a body in standard SQL: RETURN or BEGIN ATOMIC, with the whitespace and the comments before and
     * between the keywords. As in PostgreSQL, a comment can have others in it. The possessive quantifiers keep each
     * comment whole, so that a keyword in it does not count.
     */
    private const START_OF_STANDARD_SQL = '~^'
        . '(?<gap>(?:\s++|--[^\r\n]*+|(?<comment>/\*(?:[^*/]++|\*(?!/)|/(?!\*)|(?&comment))*+\*/))*+)'
        . '(?:RETURN|BEGIN(?&gap)ATOMIC)\b~i';

    /**
     * @throws \InvalidArgumentException For a database with a name that PDO would change, see buildDsn().
     */
    public static function create(
        string $host,
        int $port,
        string $sslmode,
        string $user,
        #[\SensitiveParameter] string $password,
        string $database,
    ): self {
        $dsn = self::buildDsn($host, $port, $sslmode, $database);
        $pdo = new self(dsn: $dsn, username: $user, password: $password);
        $pdo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_ASSOC);

        return $pdo;
    }

    /**
     * @param ?string $database Pages about objects inside a database (languages, schemas, …) need a connection to that
     *                          database, the server-wide objects can be read from any database. Without one, it
     *                          connects to the default database of the server, like the legacy pages and the login.
     */
    public static function createFromServerSession(?ServerSession $serverSession, ?string $database = null): ?self
    {
        if ($serverSession === null) {
            return null;
        }

        $connection = self::create(
            host: (string)$serverSession->Host,
            port: $serverSession->Port->Value,
            sslmode: $serverSession->SslMode->value,
            user: (string)$serverSession->Username,
            password: (string)$serverSession->Password,
            database: $database ?? (string)$serverSession->DefaultDb,
        );

        $connection->exec("SET client_encoding TO 'UTF-8'");
        $connection->exec("SET bytea_output TO escape");

        return $connection;
    }

    public function alterDatabase(
        string $dbName,
        string $newName,
        ?string $newOwner = null,
        ?string $comment = null,
    ): void {
        $this->beginTransaction();

        // The caller reports the error, the rollback keeps the connection out of the aborted transaction.
        try {
            if ($dbName !== $newName) {
                $this->alterDatabaseRename($dbName, $newName);
                $dbName = $newName;
            }

            // A comment of null removes the comment.
            if (is_null($comment) || !self::differOnlyInLineBreaks($comment, $this->getDatabaseComment($dbName))) {
                $this->setDatabaseComment($dbName, $comment);
            }

            // At the end, as the user may no longer make the other changes to a database that belongs to another role.
            if (!is_null($newOwner) && $newOwner !== '') {
                $this->alterDatabaseOwner($dbName, $newOwner);
            }
        } catch (\Throwable $e) {
            $this->rollBack();

            throw $e;
        }

        $this->commit();
    }

    /**
     * Alters the routine in one transaction, all of it or nothing. Only what differs from the routine changes, so what
     * the form does not show stays as it is, like PARALLEL, LEAKPROOF and SET.
     *
     * @param Routine $routine As getRoutine() gives it.
     * @param Signature $signature The new schema and name. The arguments cannot change.
     * @param Implementation $implementation The new code, in the language of the routine, which cannot change.
     * @param Attributes $attributes Of a procedure, only the security can change, as it has none of the others.
     * @throws \InvalidArgumentException For code in another language.
     * @throws SuperuserRequiredException For new code that PostgreSQL refuses, when the routine has something that only
     *  a superuser may set.
     * @throws \UnexpectedValueException For new code, when the code of the routine changed since it was read, and for a
     *  new cost or new rows that PostgreSQL cannot store.
     */
    public function alterRoutine(
        Routine $routine,
        Signature $signature,
        string $owner,
        Implementation $implementation,
        Attributes $attributes,
        string $comment = '',
    ): void {
        if ($implementation->Language !== $routine->Implementation->Language) {
            throw new \InvalidArgumentException(
                "The language of {$routine->Signature} cannot change to {$implementation->Language}.",
            );
        }

        $this->beginTransaction();

        // The caller reports the error, the rollback keeps the connection out of the aborted transaction.
        try {
            $this->alterRoutineCode($routine, $implementation);
            $this->alterRoutineAttributes($routine, $attributes);

            if (!self::differOnlyInLineBreaks($comment, $routine->Comment)) {
                $this->setRoutineComment($routine, $comment);
            }

            // The statements before name the routine by its old schema and name.
            $this->moveRoutine($routine, $signature);

            // At the end, as the user may no longer make the other changes to a routine that belongs to another role.
            if ($owner !== $routine->Owner) {
                $identity = self::qualifiedName($signature) . "({$routine->Signature->IdentityArguments})";
                $escapedOwner = self::escapeIdentifier($owner);
                $this->exec('ALTER ' . self::kindOf($routine) . " {$identity} OWNER TO \"{$escapedOwner}\"");
            }
        } catch (\Throwable $e) {
            $this->rollBack();

            throw $e;
        }

        $this->commit();
    }

    /**
     * Sets nothing but the password, like the legacy Postgres::changePassword(). PostgreSQL lets every role do that
     * for itself, while updateRole() sets all the attributes, and only a superuser may set SUPERUSER or NOSUPERUSER.
     */
    public function changePassword(string $rolename, #[\SensitiveParameter] string $password): void
    {
        $escapedRolename = self::escapeIdentifier($rolename);
        $quotedEncryptedPassword = $this->quote($this->encryptPassword($rolename, $password));

        $this->exec("ALTER ROLE \"{$escapedRolename}\" WITH ENCRYPTED PASSWORD {$quotedEncryptedPassword}");
    }

    public function createDatabase(
        string $database,
        string $encoding,
        string $tablespace = '',
        string $comment = '',
        string $template = 'template1',
        string $lcCollate = '',
        string $lcCType = '',
    ): void {
        $escapedDatabase = self::escapeIdentifier($database);
        $escapedTemplate = self::escapeIdentifier($template);
        $sql = "CREATE DATABASE \"{$escapedDatabase}\" WITH TEMPLATE = \"{$escapedTemplate}\"";

        if ($encoding !== '') {
            if (!in_array(needle: $encoding, haystack: array_keys(self::CODEMAP), strict: true)) {
                throw new \InvalidArgumentException("Invalid encoding: {$encoding}");
            }

            $sql .= " ENCODING = '{$encoding}'";
        }

        $availableCollations = $this->getAvailableCollations();

        if ($lcCollate !== '') {
            if (!in_array(needle: $lcCollate, haystack: $availableCollations, strict: true)) {
                throw new \InvalidArgumentException("Invalid LC_COLLATE: {$lcCollate}");
            }

            $sql .= ' LC_COLLATE = ' . $this->quote($lcCollate);
        }

        if ($lcCType !== '') {
            if (!in_array(needle: $lcCType, haystack: $availableCollations, strict: true)) {
                throw new \InvalidArgumentException("Invalid LC_CTYPE: {$lcCType}");
            }

            $sql .= ' LC_CTYPE = ' . $this->quote($lcCType);
        }

        if ($tablespace !== '') {
            $escapedTablespace = self::escapeIdentifier($tablespace);
            $sql .= " TABLESPACE \"{$escapedTablespace}\"";
        }

        $this->exec($sql);

        if ($comment !== '') {
            $this->setDatabaseComment($database, $comment);
        }
    }

    /**
     * Creates the function with its comment, both or neither.
     *
     * @param Signature $signature The schema, the name and the arguments, which are SQL like "a integer, b integer
     *                             DEFAULT 2".
     * @param string $returns The returned type as SQL, like "SETOF integer" or "TABLE(x integer)". Empty leaves it to
     *                        the output arguments.
     * @throws \UnexpectedValueException For a cost or rows that PostgreSQL cannot store, and when it is not clear which
     *  function is the new one, to set its comment.
     */
    public function createFunction(
        Signature $signature,
        string $returns,
        Implementation $implementation,
        Options $options,
        string $comment = '',
    ): void {
        $statement = 'CREATE FUNCTION ' . self::qualifiedName($signature) . "({$signature->Arguments})";

        if ($returns !== '') {
            $statement .= " RETURNS {$returns}";
        }

        $statement .= ' LANGUAGE "' . self::escapeIdentifier($implementation->Language) . '"';

        if ($options->IsWindow) {
            $statement .= ' WINDOW';
        }

        $statement .= ' ' . $options->Volatility->value;
        $statement .= $options->IsStrict
            ? ' STRICT'
            : ' CALLED ON NULL INPUT';
        $statement .= $options->IsSecurityDefiner
            ? ' SECURITY DEFINER'
            : ' SECURITY INVOKER';

        if (!is_null($options->ExecutionCost)) {
            $statement .= ' ' . self::buildEstimate('COST', $options->ExecutionCost);
        }

        if (!is_null($options->ResultRows)) {
            $statement .= ' ' . self::buildEstimate('ROWS', $options->ResultRows);
        }

        $this->createRoutine($statement, $signature, $implementation, $comment);
    }

    /**
     * Creates the procedure with its comment, both or neither.
     *
     * @param Signature $signature The schema, the name and the arguments, which are SQL like
     *                             "a integer, b integer DEFAULT 2".
     * @param bool $isSecurityDefiner Whether it runs with the privileges of its owner instead of those of its caller.
     * @throws \UnexpectedValueException When it is not clear which procedure is the new one, to set its comment.
     */
    public function createProcedure(
        Signature $signature,
        Implementation $implementation,
        bool $isSecurityDefiner = false,
        string $comment = '',
    ): void {
        $statement = 'CREATE PROCEDURE ' . self::qualifiedName($signature) . "({$signature->Arguments})";
        $statement .= ' LANGUAGE "' . self::escapeIdentifier($implementation->Language) . '"';
        $statement .= $isSecurityDefiner
            ? ' SECURITY DEFINER'
            : ' SECURITY INVOKER';
        $this->createRoutine($statement, $signature, $implementation, $comment);
    }

    /**
     * @param ?array<string> $memberOf Roles to which the new role will be immediately added as a new member
     * @param ?array<string> $members Roles which are automatically added as members of the new role
     * @param ?array<string> $adminMembers Roles which are automatically added as admin members of the new role
     */
    public function createRole(
        Role $role,
        #[\SensitiveParameter] string $password,
        ?array $memberOf = null,
        ?array $members = null,
        ?array $adminMembers = null,
    ): void {
        $escapedRolename = self::escapeIdentifier($role->Name);
        $sql = "CREATE ROLE \"{$escapedRolename}\"";

        if ($password !== '') {
            $escapedEncryptedPassword = self::escapeIdentifier($this->encryptPassword($role->Name, $password));
            $sql .= " WITH ENCRYPTED PASSWORD '{$escapedEncryptedPassword}'";
        }

        $sql .= $role->IsSuperuser
            ? ' SUPERUSER'
            : ' NOSUPERUSER';
        $sql .= $role->CanCreateDb
            ? ' CREATEDB'
            : ' NOCREATEDB';
        $sql .= $role->CanCreateRole
            ? ' CREATEROLE'
            : ' NOCREATEROLE';
        $sql .= $role->CanInheritRights
            ? ' INHERIT'
            : ' NOINHERIT';
        $sql .= $role->CanLogin
            ? ' LOGIN'
            : ' NOLOGIN';

        $sql .= " CONNECTION LIMIT {$role->ConnectionLimit}";

        $sql .= ' VALID UNTIL ' . $this->quote((string)($role->Expires ?? 'infinity'));

        if (is_array($memberOf) && !empty($memberOf)) {
            $sql .= ' IN ROLE "' . join('", "', array_map(self::escapeIdentifier(...), $memberOf)) . '"';
        }

        if (is_array($members) && !empty($members)) {
            $sql .= ' ROLE "' . join('", "', array_map(self::escapeIdentifier(...), $members)) . '"';
        }

        if (is_array($adminMembers) && !empty($adminMembers)) {
            $sql .= ' ADMIN "' . join('", "', array_map(self::escapeIdentifier(...), $adminMembers)) . '"';
        }

        $this->exec($sql);
    }

    public function createTablespace(Tablespace $tablespace): void
    {
        $escapedName = self::escapeIdentifier((string)$tablespace->Name);
        $sql = "CREATE TABLESPACE \"{$escapedName}\"";

        if ((string)$tablespace->Owner !== '') {
            $escapedOwner = self::escapeIdentifier((string)$tablespace->Owner);
            $sql .= " OWNER \"{$escapedOwner}\"";
        }

        $sql .= ' LOCATION ' . $this->quote((string)$tablespace->Location);

        $this->exec($sql);

        if ((string)$tablespace->Comment === '') {
            return;
        }

        $this->setCommentForTablespace((string)$tablespace->Name, (string)$tablespace->Comment);
    }

    public function dropDatabase(string $database): void
    {
        $escapedDatabase = self::escapeIdentifier($database);
        $statement = "DROP DATABASE \"{$escapedDatabase}\"";

        $this->exec($statement);
    }

    public function dropRole(string $rolename): void
    {
        $escapedRolename = self::escapeIdentifier($rolename);

        $statement = "DROP ROLE \"{$escapedRolename}\"";

        $this->exec($statement);
    }

    /**
     * One statement drops all of them or none, also when they depend on each other.
     *
     * @param non-empty-array<Routine> $routines
     * @param bool $cascade Also drops what depends on them, like the triggers that call a function.
     */
    public function dropRoutines(array $routines, bool $cascade = false): void
    {
        // Unlike DROP FUNCTION, it drops procedures too.
        $statement = 'DROP ROUTINE ' . implode(', ', array_map(self::identify(...), $routines));

        if ($cascade) {
            $statement .= ' CASCADE';
        }

        $this->exec($statement);
    }

    public function dropTablespace(string $tablespace): void
    {
        $escapedTablespace = self::escapeIdentifier($tablespace);

        $statement = "DROP TABLESPACE \"{$escapedTablespace}\"";

        $this->exec($statement);
    }

    /**
     * @return array<string>
     */
    public function getAvailableCollations(): array
    {
        // LIKE would look for its operator in the search path, where another user could have created one.
        $query = "SELECT collname
            FROM pg_catalog.pg_collation
            WHERE collname OPERATOR(pg_catalog.~~) '%.%'
            ORDER BY collname";
        $statement = $this->prepare($query);
        $statement->execute();

        $collations = [];

        while ($row = $statement->fetch()) {
            if (is_array($row) && isset($row['collname']) && is_string($row['collname'])) {
                $collations[] = $row['collname'];
            }
        }

        return $collations;
    }

    public function getDatabaseComment(string $database): string
    {
        $sql = "SELECT description
            FROM pg_catalog.pg_database
                JOIN pg_catalog.pg_shdescription ON (
                    oid OPERATOR(pg_catalog.=) objoid
                    AND classoid OPERATOR(pg_catalog.=) 'pg_catalog.pg_database'::pg_catalog.regclass
                )
            WHERE pg_database.datname OPERATOR(pg_catalog.=) :database";
        $sqlParams = ['database' => $database];
        $statement = $this->prepare($sql);
        $statement->execute($sqlParams);

        $result = $statement->fetch();

        if ($result === false) { // no comment found
            return '';
        }

        if (!is_array($result)) {
            throw new \PDOException('Failed to fetch database comment.');
        }

        if (isset($result['description']) && is_string($result['description'])) {
            return $result['description'];
        }

        return '';
    }

    /**
     * @return ?string The name of the owner, or null for a database that does not exist.
     */
    public function getDatabaseOwner(string $database): ?string
    {
        // Any role can own a database, also one that cannot log in, which pg_user leaves out.
        $sql = "SELECT pg_catalog.pg_get_userbyid(datdba)
            FROM pg_catalog.pg_database
            WHERE datname OPERATOR(pg_catalog.=) :database";
        $sqlParams = [
            'database' => $database,
        ];
        $statement = $this->prepare($sql);
        $statement->execute($sqlParams);

        // No row comes back for a database that does not exist.
        $owner = $statement->fetchColumn();

        return is_string($owner)
            ? $owner
            : null;
    }

    /**
     * @return array<array{
     *  'datname': string,
     *  'datowner': string,
     *  'datencoding': string,
     *  'datcollate': string,
     *  'datctype': string,
     *  'tablespace': string,
     *  'dbsize': int,
     *  'datcomment': string
     * }> The list of databases.
     */
    public function getDatabases(): array
    {
        $whereClause = Config::showSystem()
            ? 'pdb.datallowconn'
            : 'NOT pdb.datistemplate';

        if (Config::ownedOnly() && !$this->isSuperUser()) {
            // Without a user, pg_has_role() checks the user of the connection.
            $whereClause .= " AND pg_catalog.pg_has_role(pr.rolname, 'USAGE')";
        }

        $orderBy = "pdb.datname";

        $sql = "
            SELECT pdb.datname AS datname, pr.rolname AS datowner,
                pg_catalog.pg_encoding_to_char(encoding) AS datencoding, pdb.datcollate, pdb.datctype,
                (SELECT description
                    FROM pg_catalog.pg_shdescription pd
                    WHERE pdb.oid OPERATOR(pg_catalog.=) pd.objoid
                        AND pd.classoid OPERATOR(pg_catalog.=) 'pg_catalog.pg_database'::pg_catalog.regclass
                ) AS datcomment,
                (SELECT spcname
                    FROM pg_catalog.pg_tablespace pt
                    WHERE pt.oid OPERATOR(pg_catalog.=) pdb.dattablespace
                ) AS tablespace,
                CASE WHEN pg_catalog.has_database_privilege(current_user, pdb.oid, 'CONNECT')
                    THEN pg_catalog.pg_database_size(pdb.oid)
                    ELSE -1 -- set this magic value, which we will convert to no access later
                END AS dbsize
            FROM pg_catalog.pg_database pdb
                LEFT JOIN pg_catalog.pg_roles pr ON (pdb.datdba OPERATOR(pg_catalog.=) pr.oid)
            WHERE {$whereClause}
            ORDER BY {$orderBy}";

        $statement = $this->prepare($sql);
        $statement->execute();

        $result = [];
        $requiredFields = [
            'datname',
            'datowner',
            'datencoding',
            'datcollate',
            'datctype',
            'tablespace',
            'dbsize',
        ];

        while ($row = $statement->fetch()) {
            if (!is_array($row)) {
                continue;
            }

            foreach ($requiredFields as $field) {
                if (!isset($row[$field])) {
                    continue 2;
                }
            }

            if (
                !is_string($row['datname']) ||
                !is_string($row['datowner']) ||
                !is_string($row['datencoding']) ||
                !is_string($row['datcollate']) ||
                !is_string($row['datctype']) ||
                !is_string($row['tablespace']) ||
                !is_int($row['dbsize'])
            ) {
                continue;
            }

            $result[] = [
                'datcollate' => $row['datcollate'],
                'datcomment' => isset($row['datcomment']) && is_string($row['datcomment'])
                    ? $row['datcomment']
                    : '',
                'datctype' => $row['datctype'],
                'datencoding' => $row['datencoding'],
                'datname' => $row['datname'],
                'datowner' => $row['datowner'],
                'dbsize' => $row['dbsize'],
                'tablespace' => $row['tablespace'],
            ];
        }

        return $result;
    }

    /**
     * The languages of the connected database, sorted by name.
     *
     * @param bool $all Also the built-in languages (c, internal, sql), regardless of show_system.
     * @return array<Language>
     */
    public function getLanguages(bool $all = false): array
    {
        $sql = 'SELECT lanname, lanpltrusted, lanplcallfoid::pg_catalog.regproc AS lanplcallf
            FROM pg_catalog.pg_language';

        if (!Config::showSystem() && !$all) {
            $sql .= ' WHERE lanispl';
        }

        $sql .= ' ORDER BY lanname';

        $statement = $this->prepare($sql);
        $statement->execute();

        $languages = [];

        while ($row = $statement->fetch()) {
            if (!is_array($row)) {
                continue;
            }

            $languages[] = DTOLanguage::createFromDbArray($row);
        }

        return $languages;
    }

    /**
     * Returns all role names which the role belongs to
     *
     * @return array<string>
     */
    public function getMemberOf(string $rolename): array
    {
        $sql = "SELECT rolname FROM pg_catalog.pg_roles R, pg_catalog.pg_auth_members M
			WHERE R.oid OPERATOR(pg_catalog.=) M.roleid
				AND member OPERATOR(pg_catalog.=) ANY (
					SELECT oid FROM pg_catalog.pg_roles
					WHERE rolname OPERATOR(pg_catalog.=) :rolename
                )
			ORDER BY rolname";
        $sqlParams = [
            'rolename' => $rolename,
        ];
        $statement = $this->prepare($sql);
        $statement->execute($sqlParams);

        $rolenames = [];

        while ($row = $statement->fetch()) {
            if (is_array($row) && isset($row['rolname']) && is_string($row['rolname'])) {
                $rolenames[] = $row['rolname'];
            }
        }

        return $rolenames;
    }

    /**
     * Returns all role names that are members of a role
     *
     * @return array<string>
     */
    public function getMembers(string $rolename, bool $onlyAdminMembers = false): array
    {
        $adminOption = $onlyAdminMembers
            ? 't'
            : 'f';

        $sql = "SELECT rolname FROM pg_catalog.pg_roles R, pg_catalog.pg_auth_members M
			WHERE R.oid OPERATOR(pg_catalog.=) M.member AND admin_option OPERATOR(pg_catalog.=) :admin_option
				AND roleid OPERATOR(pg_catalog.=) ANY (
                    SELECT oid FROM pg_catalog.pg_roles
					WHERE rolname OPERATOR(pg_catalog.=) :rolename
                )
			ORDER BY rolname";
        $sqlParams = [
            'admin_option' => $adminOption,
            'rolename' => $rolename,
        ];
        $statement = $this->prepare($sql);
        $statement->execute($sqlParams);

        $rolenames = [];

        while ($row = $statement->fetch()) {
            if (is_array($row) && isset($row['rolname']) && is_string($row['rolname'])) {
                $rolenames[] = $row['rolname'];
            }
        }

        return $rolenames;
    }

    /**
     * @return Memberships Without any roles for a role that does not exist.
     */
    public function getMemberships(string $rolename): Memberships
    {
        return new Memberships(
            memberOf: $this->getMemberOf($rolename),
            members: $this->getMembers($rolename),
            adminMembers: $this->getMembers($rolename, onlyAdminMembers: true),
        );
    }

    public function getRole(string $rolename): ?Role
    {
        $sql = self::SELECT_ROLES . ' WHERE rolname OPERATOR(pg_catalog.=) :rolename';
        $sqlParams = [
            'rolename' => $rolename,
        ];

        $statement = $this->prepare($sql);
        $statement->execute($sqlParams);

        $row = $statement->fetch();

        if (!is_array($row)) {
            return null;
        }

        return DTORole::createFromDbArray($row);
    }

    /**
     * The roles of the server, sorted by name, for the choices of a form.
     *
     * @return list<string>
     */
    public function getRoleNames(): array
    {
        $statement = $this->prepare('SELECT rolname FROM pg_catalog.pg_roles ORDER BY rolname');
        $statement->execute();

        $roleNames = [];

        // fetchColumn() gives false after the last row.
        while (is_string($roleName = $statement->fetchColumn())) {
            $roleNames[] = $roleName;
        }

        return $roleNames;
    }

    /**
     * @return array<Role>
     */
    public function getRoles(string $excludeRolename = ''): array
    {
        $sql = self::SELECT_ROLES;
        $sqlParams = [];

        if ($excludeRolename !== '') {
            $sql .= ' WHERE rolname OPERATOR(pg_catalog.<>) :excludeRolename';
            $sqlParams['excludeRolename'] = $excludeRolename;
        }

        $sql .= ' ORDER BY rolname';
        $statement = $this->prepare($sql);
        $statement->execute($sqlParams);

        $result = [];

        while ($row = $statement->fetch()) {
            if (!is_array($row)) {
                continue;
            }

            $result[] = DTORole::createFromDbArray($row);
        }

        return $result;
    }

    /**
     * The routine with its code as alterRoutine() takes it: what a body in standard SQL names without a schema is found
     * in the schema of the routine first, like in the code of a new routine.
     *
     * @return ?Routine Null for a routine that does not exist, and for an aggregate.
     */
    public function getRoutine(int $oid): ?Routine
    {
        $routine = $this->selectRoutines('p.oid OPERATOR(pg_catalog.=) :oid', ['oid' => $oid])[0] ?? null;

        // Any other code is text, which PostgreSQL gives back as it was entered. Before PostgreSQL 14, so is code that
        // looks like such a body.
        return !is_null($routine)
            && self::isInStandardSql($routine->Implementation)
            && $this->hasBodiesInStandardSql()
            ? $routine->withImplementation($this->selectImplementationForItsSchema($routine))
            : $routine;
    }

    /**
     * The functions, window functions and procedures of a schema, sorted by name. Aggregates have a page of their own.
     * Unlike with getRoutine(), a body in standard SQL is as the search path of the connection has it.
     *
     * @return list<Routine>
     */
    public function getRoutines(string $schema): array
    {
        return $this->selectRoutines('n.nspname OPERATOR(pg_catalog.=) :schema', ['schema' => $schema]);
    }

    /**
     * The schemas of the connected database, sorted by name, for the choices of a form. Like the legacy
     * Postgres::getSchemas(), without the schemas of the system unless show_system is set. Never with the schemas of
     * TOAST and the temporary ones, also those of the other sessions, as PostgreSQL moves nothing into them.
     *
     * @return list<string>
     */
    public function getSchemaNames(): array
    {
        // Without its schema, an operator could be one that another user created for exactly these types.
        $whereClause = Config::showSystem()
            ? "nspname OPERATOR(pg_catalog.!~) '^pg_(toast|(toast_)?temp_[0-9]+)$'"
            : "nspname OPERATOR(pg_catalog.!~) '^pg_' AND nspname OPERATOR(pg_catalog.<>) 'information_schema'";
        $statement = $this->prepare(
            "SELECT nspname FROM pg_catalog.pg_namespace WHERE {$whereClause} ORDER BY nspname",
        );
        $statement->execute();

        $schemaNames = [];

        // fetchColumn() gives false after the last row.
        while (is_string($schemaName = $statement->fetchColumn())) {
            $schemaNames[] = $schemaName;
        }

        return $schemaNames;
    }

    /**
     * Like the legacy Postgres::getSearchPath(), it leaves out the schemas that do not exist, and the ones that
     * PostgreSQL searches without them being in the search path (pg_catalog, pg_temp).
     *
     * @return array<string> The names of the schemas, in the order of the search path.
     */
    public function getSearchPath(): array
    {
        // unnest() gives every name as it is, the text of the array would quote a name with a comma or a quote.
        $sql = 'SELECT schema_name
            FROM pg_catalog.unnest(pg_catalog.current_schemas(false))
                WITH ORDINALITY AS search_path(schema_name, position)
            ORDER BY position';
        $statement = $this->prepare($sql);
        $statement->execute();

        $schemas = [];

        // fetchColumn() gives false after the last row.
        while (is_string($schema = $statement->fetchColumn())) {
            $schemas[] = $schema;
        }

        return $schemas;
    }

    public function getTablespace(string $tablespace): ?Tablespace
    {
        $sql = "SELECT spcname, pg_catalog.pg_get_userbyid(spcowner) AS spcowner,
                pg_catalog.pg_tablespace_location(oid) AS spclocation,
                (
                    SELECT description
                    FROM pg_catalog.pg_shdescription pd
                    WHERE pg_tablespace.oid OPERATOR(pg_catalog.=) pd.objoid
                        AND pd.classoid OPERATOR(pg_catalog.=) 'pg_catalog.pg_tablespace'::pg_catalog.regclass
                ) AS spccomment
                FROM pg_catalog.pg_tablespace WHERE spcname OPERATOR(pg_catalog.=) :tablespace";
        $sqlParams = [
            'tablespace' => $tablespace,
        ];

        $statement = $this->prepare($sql);
        $statement->execute($sqlParams);

        $row = $statement->fetch();

        if (!is_array($row)) {
            return null;
        }

        return DTOTablespace::createFromDbArray($row);
    }

    /**
     * @return array<Tablespace>
     */
    public function getTablespaces(bool $all = false): array
    {
        $sql = "SELECT spcname,
            pg_catalog.pg_get_userbyid(spcowner) AS spcowner,
            pg_catalog.pg_tablespace_location(oid) AS spclocation,
            (
                SELECT description
                FROM pg_catalog.pg_shdescription pd
                WHERE pg_tablespace.oid OPERATOR(pg_catalog.=) pd.objoid
                    AND pd.classoid OPERATOR(pg_catalog.=) 'pg_catalog.pg_tablespace'::pg_catalog.regclass
            ) AS spccomment
            FROM pg_catalog.pg_tablespace";

        if (!Config::showSystem() && !$all) {
            $sql .= ' WHERE spcname OPERATOR(pg_catalog.!~~) $$pg\_%$$';
        }

        $sql .= " ORDER BY spcname";

        $statement = $this->prepare($sql);
        $statement->execute();

        $result = [];
        $requiredFields = [
            'spcname',
            'spcowner',
            'spclocation',
        ];

        while ($row = $statement->fetch()) {
            if (!is_array($row)) {
                continue;
            }

            foreach ($requiredFields as $field) {
                if (!isset($row[$field])) {
                    continue 2;
                }
            }

            if (!is_string($row['spcname']) || !is_string($row['spcowner']) || !is_string($row['spclocation'])) {
                continue;
            }

            $result[] = DTOTablespace::createFromDbArray($row);
        }

        return $result;
    }

    /**
     * The types that the arguments and the result of a function can have, as SQL writes them, for the suggestions of
     * a form. Without the arrays, as [] makes one of any type, and without the row types of the system catalogs.
     *
     * @param string $schema The schema of the function. A type has its schema in the name unless creating a function in
     *                       this schema finds it without.
     * @return list<string>
     */
    public function getTypeNames(string $schema): array
    {
        // Without its schema, an operator could be one that another user created in the schema of the function.
        $sql = "SELECT pg_catalog.format_type(t.oid, NULL) AS type_name
            FROM pg_catalog.pg_type t
                JOIN pg_catalog.pg_namespace n ON n.oid OPERATOR(pg_catalog.=) t.typnamespace
            WHERE t.typcategory OPERATOR(pg_catalog.<>) 'A'
                AND n.nspname OPERATOR(pg_catalog.<>) 'information_schema'
                AND (
                    n.nspname OPERATOR(pg_catalog.=) 'pg_catalog' AND t.typrelid OPERATOR(pg_catalog.=) 0
                    OR n.nspname OPERATOR(pg_catalog.!~) '^pg_'
                )
            ORDER BY type_name";
        $typeNames = [];
        $this->beginTransaction();

        try {
            // The same search path as in createRoutine(), so that each name leads to its type there.
            $this->searchSchemaFirst($schema);
            $statement = $this->prepare($sql);
            $statement->execute();

            // fetchColumn() gives false after the last row.
            while (is_string($typeName = $statement->fetchColumn())) {
                $typeNames[] = $typeName;
            }
        } finally {
            // Brings back the search path. There is nothing to commit.
            $this->rollBack();
        }

        return $typeNames;
    }

    /**
     * Determines whether or not a user is a super user
     *
     * @param string $username The username of the user
     * @return bool true if is a super user, false otherwise.
     */
    public function isSuperUser(string $username = ''): bool
    {
        if ($username === '') {
            $statement = $this->query("SHOW is_superuser");

            if ($statement !== false) {
                $isSuperUserColumn = $statement->fetchColumn();

                return $isSuperUserColumn === 'on';
            }
        }

        $sql = "SELECT usesuper FROM pg_catalog.pg_user WHERE usename OPERATOR(pg_catalog.=) :username";
        $statement = $this->prepare($sql);
        $statement->execute(['username' => $username]);

        $rows = $statement->fetchAll();

        if (empty($rows)) {
            return false;
        }

        foreach ($rows as $row) {
            if (is_array($row) && isset($row['usesuper']) && is_bool($row['usesuper'])) {
                return $row['usesuper'];
            }
        }

        return false;
    }

    public function setCommentForTablespace(string $tablespaceName, string $comment): void
    {
        $escapedTablespaceName = self::escapeIdentifier($tablespaceName);
        $sql = "COMMENT ON TABLESPACE \"{$escapedTablespaceName}\" IS ";
        $sql .= $comment !== ''
            ? $this->quote($comment)
            : 'NULL';

        $this->exec($sql);
    }

    /**
     * @param array<string> $newMemberOf Roles to which the new role will be immediately added as a new member
     * @param array<string> $newMembers Roles which are automatically added as members of the new role
     * @param array<string> $newAdminMembers Roles which are automatically added as admin members of the new role
     */
    public function updateRole(
        Role $role,
        #[\SensitiveParameter] ?string $password = null,
        array $newMemberOf = [],
        array $newMembers = [],
        array $newAdminMembers = [],
    ): void {
        $escapedRolename = self::escapeIdentifier($role->Name);
        $sql = "ALTER ROLE \"{$escapedRolename}\"";

        if (!is_null($password) && $password !== '') {
            $escapedEncryptedPassword = self::escapeIdentifier($this->encryptPassword($role->Name, $password));
            $sql .= " WITH ENCRYPTED PASSWORD '{$escapedEncryptedPassword}'";
        }

        $sql .= $role->IsSuperuser
            ? ' SUPERUSER'
            : ' NOSUPERUSER';
        $sql .= $role->CanCreateDb
            ? ' CREATEDB'
            : ' NOCREATEDB';
        $sql .= $role->CanCreateRole
            ? ' CREATEROLE'
            : ' NOCREATEROLE';
        $sql .= $role->CanInheritRights
            ? ' INHERIT'
            : ' NOINHERIT';
        $sql .= $role->CanLogin
            ? ' LOGIN'
            : ' NOLOGIN';

        $sql .= " CONNECTION LIMIT {$role->ConnectionLimit}";

        $sql .= ' VALID UNTIL ' . $this->quote((string)($role->Expires ?? 'infinity'));

        $this->beginTransaction();

        // A failed grant or revoke must not leave the role partly altered.
        try {
            $this->exec($sql);

            $this->tryAlterMemberOf($newMemberOf, $role->Name);
            $this->tryAlterMembers($newMembers, $newAdminMembers, $role->Name);
        } catch (\Throwable $e) {
            $this->rollBack();

            throw $e;
        }

        $this->commit();
    }

    public function updateTablespace(Tablespace $tablespace, string $oldTablespaceName): void
    {
        $this->beginTransaction();

        $escapedTablespaceName = self::escapeIdentifier((string)$oldTablespaceName);
        $escapedNewTablespaceName = self::escapeIdentifier((string)$tablespace->Name);
        $escapedTablespaceOwner = self::escapeIdentifier((string)$tablespace->Owner);

        // PDO throws when a statement fails, which would leave the connection in the aborted transaction.
        try {
            // Read before the rename, which takes the old name away.
            $storedComment = (string)$this->getTablespace($oldTablespaceName)?->Comment;

            if ($oldTablespaceName !== (string)$tablespace->Name) {
                $this->exec("ALTER TABLESPACE \"{$escapedTablespaceName}\" RENAME TO \"{$escapedNewTablespaceName}\"");
            }

            if (!self::differOnlyInLineBreaks((string)$tablespace->Comment, $storedComment)) {
                $this->setCommentForTablespace((string)$tablespace->Name, (string)$tablespace->Comment);
            }

            // Last, as the user may no longer make the other changes to a tablespace that belongs to another role.
            $this->exec("ALTER TABLESPACE \"{$escapedNewTablespaceName}\" OWNER TO \"{$escapedTablespaceOwner}\"");
        } catch (\Throwable $e) {
            $this->rollBack();

            throw $e;
        }

        $this->commit();
    }

    /**
     * @param string $database Without one, PostgreSQL connects to the database named like the user, which most roles
     *                         do not have.
     */
    public static function loginDataIsValid(
        string $host,
        int $port,
        SslMode $sslmode,
        string $user,
        #[\SensitiveParameter] string $password,
        string $database,
    ): bool {
        try {
            $dsn = self::buildDsn($host, $port, $sslmode->value, $database);
            new \PDO(dsn: $dsn, username: $user, password: $password);

            return true;
        } catch (\InvalidArgumentException | \PDOException $e) {
            error_log($e->getMessage());

            return false;
        }
    }

    private function alterDatabaseOwner(string $dbName, string $newOwner): void
    {
        $escapedDbName = self::escapeIdentifier($dbName);
        $escapedNewOwner = self::escapeIdentifier($newOwner);
        $statement = "ALTER DATABASE \"{$escapedDbName}\" OWNER TO \"{$escapedNewOwner}\"";

        $this->exec($statement);
    }

    private function alterDatabaseRename(string $oldName, string $newName): void
    {
        $escapedOldName = self::escapeIdentifier($oldName);
        $escapedNewName = self::escapeIdentifier($newName);
        $statement = "ALTER DATABASE \"{$escapedOldName}\" RENAME TO \"{$escapedNewName}\"";

        $this->exec($statement);
    }

    /**
     * Sets the attributes that differ from those of the routine.
     */
    private function alterRoutineAttributes(Routine $routine, Attributes $attributes): void
    {
        $current = $routine->Attributes;
        $changes = [];

        if ($attributes->Volatility !== $current->Volatility) {
            $changes[] = $attributes->Volatility->value;
        }

        if ($attributes->IsStrict !== $current->IsStrict) {
            $changes[] = $attributes->IsStrict
                ? 'STRICT'
                : 'CALLED ON NULL INPUT';
        }

        if ($attributes->IsSecurityDefiner !== $current->IsSecurityDefiner) {
            $changes[] = $attributes->IsSecurityDefiner
                ? 'SECURITY DEFINER'
                : 'SECURITY INVOKER';
        }

        if ($attributes->ExecutionCost !== $current->ExecutionCost) {
            $changes[] = self::buildEstimate('COST', $attributes->ExecutionCost);
        }

        if ($attributes->ResultRows !== $current->ResultRows) {
            $changes[] = self::buildEstimate('ROWS', $attributes->ResultRows);
        }

        if ($changes === []) {
            return;
        }

        $this->exec('ALTER ' . self::identifyWithKind($routine) . ' ' . implode(' ', $changes));
    }

    /**
     * Replaces the code of the routine, where it differs. CREATE OR REPLACE sets all the attributes, so the statement
     * takes the ones that the routine has from the definition that PostgreSQL writes for it.
     */
    private function alterRoutineCode(Routine $routine, Implementation $implementation): void
    {
        $code = $routine->Implementation;

        if (
            self::differOnlyInLineBreaks($implementation->Source, $code->Source)
            && $implementation->ObjectFile === $code->ObjectFile
        ) {
            return;
        }

        $estimates = $this->selectEstimates($routine);
        $extensionNames = $this->selectNamesOfExtensions($routine);
        // PostgreSQL answers no more queries in the transaction after it refused the code.
        $isReservedForSuperusers = $this->isReservedForSuperusers($routine);
        $attributes = $routine->Attributes;

        // The definition would have Infinity for them, which is no number in SQL.
        if (is_infinite($attributes->ExecutionCost) || is_infinite($attributes->ResultRows)) {
            $finiteEstimates = $attributes->ResultRows > 0
                ? 'COST 1 ROWS 1'
                : 'COST 1';
            $this->exec('ALTER ' . self::identifyWithKind($routine) . " {$finiteEstimates}");
        }

        // PostgreSQL writes the definition for the search path of the moment, without the schemas that it finds itself.
        // With another one, the names could mean other types, tables and functions. The code has them for this one.
        $searchPath = $this->searchSchemaFirst($routine->Signature->Schema);

        try {
            $this->execWithCode($this->selectDefinitionHead($routine), $implementation);
        } catch (\PDOException $e) {
            throw $isReservedForSuperusers && $e->getCode() === self::SQLSTATE_INSUFFICIENT_PRIVILEGE
                ? new SuperuserRequiredException($e->getMessage(), previous: $e)
                : $e;
        }

        // The other statements name the types of the arguments as they were read, with the search path from before.
        $this->setSearchPath($searchPath);

        if ($estimates !== '') {
            $this->exec('ALTER ' . self::identifyWithKind($routine) . " {$estimates}");
        }

        // CREATE OR REPLACE removes them, and the definition that PostgreSQL writes does not have them.
        foreach ($extensionNames as $extensionName) {
            $escapedName = self::escapeIdentifier($extensionName);
            $this->exec('ALTER ' . self::identifyWithKind($routine) . " DEPENDS ON EXTENSION \"{$escapedName}\"");
        }
    }

    /**
     * The AS clause with the code, or with the library and the symbol of a C function.
     */
    private function buildAsClause(Implementation $implementation): string
    {
        if ($implementation->Language === 'c') {
            $body = 'AS ' . $this->quote($implementation->ObjectFile);

            // Without the symbol, PostgreSQL takes the name of the function.
            if ($implementation->Source !== '') {
                $body .= ', ' . $this->quote($implementation->Source);
            }

            return $body;
        }

        return 'AS ' . $this->quote($implementation->Source);
    }

    /**
     * Runs the statement and sets the comment, both or neither. The caller reports the error, the rollback keeps the
     * connection out of the aborted transaction.
     *
     * @param string $head The statement without the code at its end.
     * @throws \UnexpectedValueException When it is not clear which routine is the new one, which gets the comment.
     */
    private function createRoutine(
        string $head,
        Signature $signature,
        Implementation $implementation,
        string $comment,
    ): void {
        $this->beginTransaction();

        try {
            $this->searchSchemaFirst($signature->Schema);
            $oldRoutines = $this->selectRoutinesByName($signature);
            $this->execWithCode($head, $implementation);

            if ($comment !== '') {
                // COMMENT ON needs the arguments without their default values, which PostgreSQL knows by now.
                $newRoutines = array_diff_key($this->selectRoutinesByName($signature), $oldRoutines);

                // An event trigger can rename the new routine or create another one, and so can other users meanwhile.
                if (count($newRoutines) !== 1) {
                    throw new \UnexpectedValueException(
                        "Cannot tell which routine \"{$signature->Name}\" is the new one, to set its comment.",
                    );
                }

                foreach ($newRoutines as $routine) {
                    $this->setRoutineComment($routine, $comment);
                }
            }
        } catch (\Throwable $e) {
            $this->rollBack();

            throw $e;
        }

        $this->commit();
    }

    /**
     * Hashes the password with the method that the server sets in password_encryption, like libpq's
     * PQencryptPasswordConn() does, so the password does not reach the server in plain text.
     */
    private function encryptPassword(string $username, #[\SensitiveParameter] string $password): string
    {
        $statement = $this->query(
            "SELECT pg_catalog.current_setting('password_encryption'), COALESCE((
                SELECT setting FROM pg_catalog.pg_settings WHERE name OPERATOR(pg_catalog.=) 'scram_iterations'
            ), "
            // Before PostgreSQL 16, the server had no scram_iterations, and libpq took 4096.
            . "'4096')::integer",
        );
        $settings = $statement !== false
            ? $statement->fetch(\PDO::FETCH_NUM)
            : false;

        if (is_array($settings) && $settings[0] === 'scram-sha-256' && is_int($settings[1])) {
            return ScramSha256::secret($password, $settings[1]);
        }

        // Otherwise it is md5, or before PostgreSQL 10, on or off, and libpq hashes with MD5 for all of them.
        return self::md5Password($username, $password);
    }

    /**
     * Runs the statement that creates or replaces a routine.
     *
     * @param string $head The statement without the code at its end.
     */
    private function execWithCode(string $head, Implementation $implementation): void
    {
        if (!self::isInStandardSql($implementation)) {
            $this->exec("{$head} {$this->buildAsClause($implementation)}");

            return;
        }

        // PostgreSQL parses such a body with the statement. As a string, it would be no valid SQL. Without quotes, more
        // commands can follow it, also in the code of a function that another user created. exec() would run them with
        // the privileges of the current user, while PostgreSQL prepares only a single command.
        $statement = $this->prepare(
            Placeholders::escape("{$head} {$implementation->Source}"),
            [\PDO::ATTR_EMULATE_PREPARES => false],
        );
        $statement->execute();
    }

    /**
     * Grants membership in a role
     *
     * @param $role The name of the target role
     * @param $rolename The name of the role that will belong to the target role
     * @param list<string> $options Further options of the grant, see selectMemberOptions()
     */
    private function grantRole(
        string $role,
        string $rolename,
        bool $onlyAdminOption = false,
        array $options = [],
    ): void {
        $escapedRole = self::escapeIdentifier($role);
        $escapedRolename = self::escapeIdentifier($rolename);

        $sql = "GRANT \"{$escapedRole}\" TO \"{$escapedRolename}\"";

        if ($onlyAdminOption) {
            $options[] = 'ADMIN OPTION';
        }

        if ($options !== []) {
            $sql .= ' WITH ' . implode(', ', $options);
        }

        $this->exec($sql);
    }

    /**
     * Tells whether the server knows bodies in standard SQL, which came with PostgreSQL 14.
     */
    private function hasBodiesInStandardSql(): bool
    {
        // The name of the function, or NULL if there is none. Without its schema, the type could be another one that
        // the search path finds first.
        $statement = $this->prepare(
            "SELECT pg_catalog.to_regprocedure('pg_catalog.pg_get_function_sqlbody(pg_catalog.oid)')",
        );
        $statement->execute();

        return is_string($statement->fetchColumn());
    }

    /**
     * Tells whether a member can have several grants of the same role, one from each grantor, which came with
     * PostgreSQL 16.
     */
    private function hasGrantsPerGrantor(): bool
    {
        // No row for an older server.
        $statement = $this->prepare(
            "SELECT 1 WHERE pg_catalog.current_setting('server_version_num')::integer OPERATOR(pg_catalog.>=) 160000",
        );
        $statement->execute();

        return is_int($statement->fetchColumn());
    }

    /**
     * Tells whether the routine has something that only a superuser may set: LEAKPROOF, or a SET for a parameter that
     * not every user may set. PostgreSQL checks this again when it replaces the code, even if nothing of it changes.
     */
    private function isReservedForSuperusers(Routine $routine): bool
    {
        // PostgreSQL does not list the parameters that the user may not see or that no loaded library defines, and
        // refuses a SET for them too. Without its schema, an operator could be one that another user created.
        $statement = $this->prepare(
            "SELECT p.proname
            FROM pg_catalog.pg_proc p
            WHERE p.oid OPERATOR(pg_catalog.=) :oid AND (p.proleakproof OR EXISTS (
                SELECT 1
                FROM pg_catalog.unnest(p.proconfig) c (setting)
                    LEFT JOIN pg_catalog.pg_settings s
                        ON s.name OPERATOR(pg_catalog.=) pg_catalog.split_part(c.setting, '=', 1)
                WHERE COALESCE(s.context, '') OPERATOR(pg_catalog.<>) 'user'
            ))",
        );
        $statement->execute(['oid' => $routine->Oid]);

        // The name, or no row if every user may set all of it.
        return is_string($statement->fetchColumn());
    }

    /**
     * Tells whether the schema has a routine with the name and the types of the arguments of this one, which PostgreSQL
     * does not move there then. It can also be an aggregate function.
     */
    private function isNameTaken(Routine $routine, string $schema): bool
    {
        // The name, or no row if it is free. Without its schema, an operator could be one that another user created.
        $statement = $this->prepare(
            'SELECT p.proname
            FROM pg_catalog.pg_proc p
                JOIN pg_catalog.pg_namespace n ON n.oid OPERATOR(pg_catalog.=) p.pronamespace
                JOIN pg_catalog.pg_proc r ON r.proname OPERATOR(pg_catalog.=) p.proname
                    AND r.proargtypes OPERATOR(pg_catalog.=) p.proargtypes
            WHERE r.oid OPERATOR(pg_catalog.=) :oid AND n.nspname OPERATOR(pg_catalog.=) :schema',
        );
        $statement->execute(['oid' => $routine->Oid, 'schema' => $schema]);

        return is_string($statement->fetchColumn());
    }

    /**
     * Renames the routine and moves it to the schema of the signature, where they differ.
     */
    private function moveRoutine(Routine $routine, Signature $signature): void
    {
        $current = $routine->Signature;
        $arguments = $current->IdentityArguments;
        $kind = self::kindOf($routine);
        $steps = [];

        // Each statement changes only one of them.
        if ($signature->Schema !== $current->Schema && $signature->Name !== $current->Name) {
            $name = $current->Name;

            if ($this->isNameTaken($routine, $signature->Schema)) {
                // Another routine may also have the new name in the old schema. No other routine has the OID.
                $name = "phppgadmin_{$routine->Oid}";
                $steps[] = new Signature($current->Schema, $name);
            }

            // Moves it before it gets the new name, as PostgreSQL asks for the privilege to create in the schema to
            // rename a routine there, but not to move it away.
            $steps[] = new Signature($signature->Schema, $name);
        }

        $steps[] = $signature;

        foreach ($steps as $step) {
            $identity = self::qualifiedName($current) . "({$arguments})";

            if ($step->Name !== $current->Name) {
                $escapedName = self::escapeIdentifier($step->Name);
                $this->exec("ALTER {$kind} {$identity} RENAME TO \"{$escapedName}\"");
            }

            if ($step->Schema !== $current->Schema) {
                $escapedSchema = self::escapeIdentifier($step->Schema);
                $this->exec("ALTER {$kind} {$identity} SET SCHEMA \"{$escapedSchema}\"");
            }

            $current = $step;
        }
    }

    /**
     * Revokes membership in a role
     *
     * @param string $role The name of the target role
     * @param string $rolename The name of the role that will not belong to the target role
     * @param string|null $grantor The role whose grant is revoked, or NULL to name none, see selectGrantors()
     */
    private function revokeRole(
        string $role,
        string $rolename,
        ?string $grantor,
        bool $onlyAdminOption = false,
        RevokeType $type = RevokeType::Restrict,
    ): void {
        $escapedRole = self::escapeIdentifier($role);
        $escapedRolename = self::escapeIdentifier($rolename);

        $sql = "REVOKE ";

        if ($onlyAdminOption) {
            $sql .= 'ADMIN OPTION FOR ';
        }

        $sql .= "\"{$escapedRole}\" FROM \"{$escapedRolename}\"";

        if (!is_null($grantor)) {
            $escapedGrantor = self::escapeIdentifier($grantor);
            $sql .= " GRANTED BY \"{$escapedGrantor}\"";
        }

        $sql .= " {$type->value}";

        $this->exec($sql);
    }

    /**
     * Puts the schema first in the search path until the end of the transaction, like the legacy pages did for the
     * whole page. So the types and the code of a routine can name what is in its schema without the schema.
     *
     * @return string The search path from before.
     */
    private function searchSchemaFirst(string $schema): string
    {
        $statement = $this->prepare("SELECT pg_catalog.current_setting('search_path')");
        $statement->execute();
        $searchPath = (string)$statement->fetchColumn();
        $quotedSchema = '"' . self::escapeIdentifier($schema) . '"';

        $this->setSearchPath($searchPath === '' ? $quotedSchema : "{$quotedSchema}, {$searchPath}");

        return $searchPath;
    }

    /**
     * The definition that PostgreSQL writes for the routine, without the code at its end: CREATE OR REPLACE with the
     * arguments, the result, the language and all the attributes.
     *
     * @throws \UnexpectedValueException When the routine no longer has the code that it had when it was read.
     */
    private function selectDefinitionHead(Routine $routine): string
    {
        $statement = $this->prepare('SELECT pg_catalog.pg_get_functiondef(:oid)');
        $statement->execute(['oid' => $routine->Oid]);
        $definition = $statement->fetchColumn();

        // The code comes last, on a line of its own. PostgreSQL writes a body in standard SQL as it is, and any other
        // code in dollar quotes, after the library of a C function.
        $implementation = $routine->Implementation;
        $library = $implementation->ObjectFile !== ''
            ? $this->quote($implementation->ObjectFile) . ', '
            : '';
        $tag = strtolower(self::kindOf($routine));
        $codes = ['AS ' . $library . self::quoteInDollars($implementation->Source, $tag), $implementation->Source];

        foreach ($codes as $code) {
            if (is_string($definition) && str_ends_with($definition, "\n{$code}\n")) {
                return substr($definition, 0, -strlen($code) - 1);
            }
        }

        throw new \UnexpectedValueException("The code of {$routine->Signature} changed since it was read.");
    }

    /**
     * The clauses that set the cost and the rows of the function to what they are. The definition that PostgreSQL
     * writes has only six digits of them. For Infinity, they have a number that PostgreSQL stores as Infinity.
     *
     * @return string Empty for a procedure, which has neither.
     */
    private function selectEstimates(Routine $routine): string
    {
        // As double precision, they have all their digits even where the server shows fewer digits of a real. Without
        // its schema, an operator could be one that another user created for exactly these types.
        $statement = $this->prepare(
            "SELECT pg_catalog.concat(
                'COST ', LEAST(procost::double precision, 1e39),
                CASE WHEN prorows OPERATOR(pg_catalog.>) 0
                    THEN pg_catalog.concat(' ROWS ', LEAST(prorows::double precision, 1e39))
                END
            )
            FROM pg_catalog.pg_proc
            WHERE oid OPERATOR(pg_catalog.=) :oid AND prokind OPERATOR(pg_catalog.<>) 'p'",
        );
        $statement->execute(['oid' => $routine->Oid]);

        return (string)$statement->fetchColumn();
    }

    /**
     * Since PostgreSQL 16, a REVOKE that does not name the grantor leaves the grants of other roles as they are, with
     * no more than a warning. Before, a membership has only one grant, and a REVOKE removes it whoever granted it.
     *
     * @param bool|null $adminOption Only the grants with the admin option or only those without it, all by default.
     * @return list<string|null> The roles whose grants make the member one of the role, or only NULL before
     *                           PostgreSQL 16, for a REVOKE without a grantor. Those without the admin option come
     *                           first, as the member can have granted the role to itself with its admin option.
     */
    private function selectGrantors(string $role, string $member, ?bool $adminOption = null): array
    {
        if (!$this->hasGrantsPerGrantor()) {
            return [null];
        }

        $statement = $this->prepare(
            'SELECT g.rolname
            FROM pg_catalog.pg_auth_members a
                JOIN pg_catalog.pg_roles r ON r.oid OPERATOR(pg_catalog.=) a.roleid
                JOIN pg_catalog.pg_roles m ON m.oid OPERATOR(pg_catalog.=) a.member
                JOIN pg_catalog.pg_roles g ON g.oid OPERATOR(pg_catalog.=) a.grantor
            WHERE r.rolname OPERATOR(pg_catalog.=) :role AND m.rolname OPERATOR(pg_catalog.=) :member
                AND a.admin_option OPERATOR(pg_catalog.=) COALESCE(:admin_option, a.admin_option)
            ORDER BY a.admin_option',
        );
        $statement->execute([
            'admin_option' => match ($adminOption) {
                true => 't',
                false => 'f',
                null => null,
            },
            'member' => $member,
            'role' => $role,
        ]);

        $grantors = [];

        // fetchColumn() gives false after the last row.
        while (is_string($grantor = $statement->fetchColumn())) {
            $grantors[] = $grantor;
        }

        return $grantors;
    }

    /**
     * Since PostgreSQL 16, a grant says whether the member inherits the privileges of the role and whether it can use
     * SET ROLE. With several grants, it is enough that one of them allows it.
     *
     * @return array<list<string>> What the grants of each member allow together, by its name and as the options of a
     *                             GRANT. Empty before PostgreSQL 16, which does not know these options.
     */
    private function selectMemberOptions(string $role): array
    {
        if (!$this->hasGrantsPerGrantor()) {
            return [];
        }

        $statement = $this->prepare(
            'SELECT m.rolname, pg_catalog.bool_or(a.inherit_option) AS inherit_option,
                pg_catalog.bool_or(a.set_option) AS set_option
            FROM pg_catalog.pg_auth_members a
                JOIN pg_catalog.pg_roles r ON r.oid OPERATOR(pg_catalog.=) a.roleid
                JOIN pg_catalog.pg_roles m ON m.oid OPERATOR(pg_catalog.=) a.member
            WHERE r.rolname OPERATOR(pg_catalog.=) :role
            GROUP BY m.rolname',
        );
        $statement->execute(['role' => $role]);

        $options = [];

        while ($row = $statement->fetch()) {
            if (!is_array($row) || !isset($row['rolname']) || !is_string($row['rolname'])) {
                continue;
            }

            $options[$row['rolname']] = [
                'INHERIT ' . ($row['inherit_option'] === true ? 'TRUE' : 'FALSE'),
                'SET ' . ($row['set_option'] === true ? 'TRUE' : 'FALSE'),
            ];
        }

        return $options;
    }

    /**
     * The body in standard SQL as PostgreSQL writes it with the schema of the routine first in the search path.
     */
    private function selectImplementationForItsSchema(Routine $routine): Implementation
    {
        $this->beginTransaction();

        try {
            $this->searchSchemaFirst($routine->Signature->Schema);
            $statement = $this->prepare('SELECT pg_catalog.pg_get_function_sqlbody(:oid)');
            $statement->execute(['oid' => $routine->Oid]);
            $body = $statement->fetchColumn();
        } finally {
            // Brings back the search path. There is nothing to commit.
            $this->rollBack();
        }

        // There is none for text that only looks like such a body, and when another user dropped the routine meanwhile.
        return is_string($body)
            ? new Implementation($routine->Implementation->Language, $body)
            : $routine->Implementation;
    }

    /**
     * The extensions that the routine depends on (DEPENDS ON EXTENSION), so that dropping one of them drops it too.
     *
     * @return list<string>
     */
    private function selectNamesOfExtensions(Routine $routine): array
    {
        // Without its schema, an operator could be one that another user created for exactly these types.
        $statement = $this->prepare(
            "SELECT e.extname
            FROM pg_catalog.pg_depend d
                JOIN pg_catalog.pg_extension e ON e.oid OPERATOR(pg_catalog.=) d.refobjid
            WHERE d.classid OPERATOR(pg_catalog.=) 'pg_catalog.pg_proc'::pg_catalog.regclass
                AND d.objid OPERATOR(pg_catalog.=) :oid
                AND d.refclassid OPERATOR(pg_catalog.=) 'pg_catalog.pg_extension'::pg_catalog.regclass
                AND d.deptype OPERATOR(pg_catalog.=) 'x'
            ORDER BY e.extname",
        );
        $statement->execute(['oid' => $routine->Oid]);

        $extensionNames = [];

        // fetchColumn() gives false after the last row.
        while (is_string($extensionName = $statement->fetchColumn())) {
            $extensionNames[] = $extensionName;
        }

        return $extensionNames;
    }

    /**
     * @param literal-string $condition With the schema of each operator.
     * @param array<string, int|string> $sqlParams The values for the placeholders in the condition.
     * @return list<Routine>
     */
    private function selectRoutines(string $condition, array $sqlParams): array
    {
        // Creating a routine runs this with the schema of the routine first in the search path, even before a
        // pg_catalog that the search path has. Without its schema, an operator could be one that another user created
        // there, also the one that CASE takes to compare a value. Before PostgreSQL 14, this goes for the operators in
        // obj_description() too, so the comment comes from pg_description.
        //
        // PostgreSQL stores a body in standard SQL (RETURN or BEGIN ATOMIC) parsed, with prosrc empty, and writes it
        // back as SQL. For the other bodies, pg_get_function_sqlbody() is NULL.
        $source = $this->hasBodiesInStandardSql()
            ? 'COALESCE(pg_catalog.pg_get_function_sqlbody(p.oid), p.prosrc)'
            : 'p.prosrc';
        $sql = "SELECT p.oid::bigint AS oid, n.nspname, p.proname, l.lanname, p.probin,
                p.proisstrict, p.prosecdef, p.procost, p.prorows,
                pg_catalog.oidvectortypes(p.proargtypes) AS argument_types,
                pg_catalog.pg_get_function_arguments(p.oid) AS arguments,
                COALESCE((
                    SELECT pg_catalog.string_agg(
                        pg_catalog.concat('IN ', pg_catalog.format_type(a.type, NULL)), ', ' ORDER BY a.position
                    )
                    FROM pg_catalog.unnest(p.proargtypes) WITH ORDINALITY a (type, position)
                ), '') AS identity_arguments,
                pg_catalog.pg_get_function_result(p.oid) AS returns,
                pg_catalog.pg_get_userbyid(p.proowner) AS owner,
                d.description AS comment,
                {$source} AS source,
                CASE
                    WHEN p.provolatile OPERATOR(pg_catalog.=) 'i' THEN 'IMMUTABLE'
                    WHEN p.provolatile OPERATOR(pg_catalog.=) 's' THEN 'STABLE'
                    ELSE 'VOLATILE'
                END AS volatility
            FROM pg_catalog.pg_proc p
                JOIN pg_catalog.pg_namespace n ON n.oid OPERATOR(pg_catalog.=) p.pronamespace
                JOIN pg_catalog.pg_language l ON l.oid OPERATOR(pg_catalog.=) p.prolang
                LEFT JOIN pg_catalog.pg_description d ON d.objoid OPERATOR(pg_catalog.=) p.oid
                    AND d.classoid OPERATOR(pg_catalog.=) 'pg_catalog.pg_proc'::pg_catalog.regclass
                    AND d.objsubid OPERATOR(pg_catalog.=) 0
            WHERE p.prokind OPERATOR(pg_catalog.<>) 'a' AND {$condition}
            ORDER BY p.proname, argument_types";
        $statement = $this->prepare($sql);
        $statement->execute($sqlParams);

        $routines = [];

        while ($row = $statement->fetch()) {
            if (is_array($row)) {
                $routines[] = DTORoutine::createFromDbArray($row);
            }
        }

        return $routines;
    }

    /**
     * @return array<int, Routine> The routines with the name of the signature in its schema, by their OIDs.
     */
    private function selectRoutinesByName(Signature $signature): array
    {
        $routines = $this->selectRoutines(
            'n.nspname OPERATOR(pg_catalog.=) :schema AND p.proname OPERATOR(pg_catalog.=) :name',
            ['name' => $signature->Name, 'schema' => $signature->Schema],
        );
        $routinesByOid = [];

        foreach ($routines as $routine) {
            $routinesByOid[$routine->Oid] = $routine;
        }

        return $routinesByOid;
    }

    private function setDatabaseComment(string $database, ?string $comment = null): void
    {
        $escapedDatabase = self::escapeIdentifier($database);
        $statement = "COMMENT ON DATABASE \"{$escapedDatabase}\" IS ";
        $statement .= !is_null($comment)
            ? $this->quote($comment)
            : 'NULL';

        $this->exec($statement);
    }

    private function setRoutineComment(Routine $routine, string $comment): void
    {
        $this->exec('COMMENT ON ' . self::identifyWithKind($routine) . ' IS ' . $this->quote($comment));
    }

    /**
     * Sets the search path until the end of the transaction.
     */
    private function setSearchPath(string $searchPath): void
    {
        $statement = $this->prepare("SELECT pg_catalog.set_config('search_path', :search_path, true)");
        $statement->execute(['search_path' => $searchPath]);
    }

    /**
     * @param array<string> $newMemberOf Roles to which the new role will be immediately added as a new member
     */
    private function tryAlterMemberOf(array $newMemberOf, string $roleName): void
    {
        $oldMemberOf = $this->getMemberOf($roleName);
        $memberOfToAdd = array_diff($newMemberOf, $oldMemberOf);
        $memberOfToRemove = array_diff($oldMemberOf, $newMemberOf);

        foreach ($memberOfToAdd as $addMember) {
            $this->grantRole($addMember, $roleName);
        }

        foreach ($memberOfToRemove as $removeMember) {
            foreach ($this->selectGrantors($removeMember, $roleName) as $grantor) {
                // CASCADE would also remove the members that the role added with its admin option, without a word, as
                // the form does not show them.
                $this->revokeRole($removeMember, $roleName, $grantor, type: RevokeType::Restrict);
            }
        }
    }

    /**
     * Revokes first and then grants what is missing. Since PostgreSQL 16, the grants that an admin member made go with
     * its admin option, also those to roles that are given again. And an admin member without its admin option is still
     * a member. A second grant could give it privileges that the first one withholds, e.g. with INHERIT FALSE. For the
     * same reason, a role that is granted again keeps the options that it had.
     *
     * @param array<string> $newMembers Roles which are automatically added as members of the new role
     * @param array<string> $newAdminMembers Roles which are automatically added as admin members of the new role
     */
    private function tryAlterMembers(array $newMembers, array $newAdminMembers, string $roleName): void
    {
        // The revokes below remove the grants that have them.
        $memberOptions = $this->selectMemberOptions($roleName);

        $oldAdminMembers = $this->getMembers($roleName, onlyAdminMembers: true);

        // First, as these roles lose only the admin option. The next loop removes those that are not given as members.
        foreach (array_diff($oldAdminMembers, $newAdminMembers) as $removeMember) {
            foreach ($this->selectGrantors($roleName, $removeMember, adminOption: true) as $grantor) {
                $this->revokeRole($roleName, $removeMember, $grantor, onlyAdminOption: true, type: RevokeType::Cascade);
            }
        }

        foreach (array_diff($this->getMembers($roleName), $newMembers) as $removeMember) {
            // The member keeps a grant with the admin option, which the list of the admin members shows.
            foreach ($this->selectGrantors($roleName, $removeMember, adminOption: false) as $grantor) {
                $this->revokeRole($roleName, $removeMember, $grantor, type: RevokeType::Cascade);
            }
        }

        foreach (array_diff($newMembers, $this->getMembers($roleName)) as $addMember) {
            $this->grantRole($roleName, $addMember, options: $memberOptions[$addMember] ?? []);
        }

        $keptAdminMembers = $this->getMembers($roleName, onlyAdminMembers: true);

        foreach (array_diff($newAdminMembers, $keptAdminMembers) as $addMember) {
            $this->grantRole($roleName, $addMember, onlyAdminOption: true, options: $memberOptions[$addMember] ?? []);
        }
    }

    /**
     * @throws \InvalidArgumentException For a name with a semicolon or a null byte. PDO replaces the one with a blank,
     *                                   even in quotes, and ends the DSN at the other, so it could open the database of
     *                                   another name.
     */
    private static function buildDsn(string $host, int $port, string $sslmode, string $database): string
    {
        if (strpbrk($database, ";\0") !== false) {
            throw new \InvalidArgumentException('Cannot open a database with a semicolon or a null byte in its name.');
        }

        // In quotes, as libpq would otherwise end the name at the first whitespace. The equals sign is escaped for PDO,
        // which leaves out the user or the password when it finds "user=" or "password=" in the DSN, even in quotes.
        $quotedDatabase = "'" . addcslashes($database, "'\\=") . "'";

        return "pgsql:host={$host};port={$port};sslmode={$sslmode};dbname={$quotedDatabase}";
    }

    /**
     * PostgreSQL takes a larger number too, but stores it as Infinity, and then writes a definition of the function
     * that it does not take itself.
     *
     * @param 'COST'|'ROWS' $keyword
     * @throws \UnexpectedValueException For a number that is too large.
     */
    private static function buildEstimate(string $keyword, float $estimate): string
    {
        if ($estimate > self::MAX_REAL) {
            throw new \UnexpectedValueException("{$keyword} must be at most " . self::MAX_REAL . '.');
        }

        return "{$keyword} {$estimate}";
    }

    /**
     * Browsers post every line break of a textarea as CRLF, whatever line breaks it had when the page showed it. A
     * comment that differs from the stored one only in its line breaks was not edited, and writing it would change the
     * stored line breaks.
     */
    private static function differOnlyInLineBreaks(string $comment, string $storedComment): bool
    {
        // CRLF first, as "\r" would otherwise turn it into two line breaks.
        $lineBreaks = ["\r\n", "\r"];

        return str_replace($lineBreaks, "\n", $comment) === str_replace($lineBreaks, "\n", $storedComment);
    }

    /**
     * The name with the types of the input arguments, which tells the routine from the others with its name.
     */
    private static function identify(Routine $routine): string
    {
        // The types are SQL that PostgreSQL wrote, with the names in them quoted.
        return self::qualifiedName($routine->Signature) . "({$routine->Signature->IdentityArguments})";
    }

    /**
     * The routine as ALTER and COMMENT ON name it.
     */
    private static function identifyWithKind(Routine $routine): string
    {
        return self::kindOf($routine) . ' ' . self::identify($routine);
    }

    /**
     * Tells whether the code is a body in standard SQL, which has no quotes in the statement that creates the routine.
     */
    private static function isInStandardSql(Implementation $implementation): bool
    {
        return $implementation->Language === 'sql'
            && preg_match(self::START_OF_STANDARD_SQL, $implementation->Source) === 1;
    }

    /**
     * The kind of the routine, as the keyword for it in a statement.
     *
     * @return 'FUNCTION'|'PROCEDURE'
     */
    private static function kindOf(Routine $routine): string
    {
        return $routine->Returns === ''
            ? 'PROCEDURE'
            : 'FUNCTION';
    }

    private static function qualifiedName(Signature $signature): string
    {
        $escapedSchema = self::escapeIdentifier($signature->Schema);
        $escapedName = self::escapeIdentifier($signature->Name);

        return "\"{$escapedSchema}\".\"{$escapedName}\"";
    }

    /**
     * Quotes the code like pg_get_functiondef() does: in dollars, with a tag that the code does not contain.
     */
    private static function quoteInDollars(string $code, string $tag): string
    {
        $delimiter = "\${$tag}";

        while (str_contains($code, $delimiter)) {
            $delimiter .= 'x';
        }

        return "{$delimiter}\${$code}{$delimiter}\$";
    }

    /**
     * The hash that PostgreSQL stores for a password with MD5, salted with the name of the role.
     */
    private static function md5Password(string $username, #[\SensitiveParameter] string $password): string
    {
        return 'md5' . md5($password . $username);
    }

    /**
     * From PHP 8.4 on, there is a native escapeIdentifier function.
     *
     * @see https://www.php.net/manual/en/pdo-pgsql.escapeidentifier.php
     */
    private static function escapeIdentifier(string $identifier): string
    {
        return str_replace('"', '""', $identifier);
    }
}
