<?php

declare(strict_types=1);

namespace PhpPgAdmin\Website;

use PhpPgAdmin\{Config, Session, TrailSubject, Website, WebsiteComponents};
use PhpPgAdmin\Application\Exceptions\SuperuserRequiredException;
use PhpPgAdmin\Database\PhpPgAdminConnection;
use PhpPgAdmin\DDD\ValueObjects\Routine;
use PhpPgAdmin\DDD\ValueObjects\Routine\{Attributes, Implementation, Signature, Volatility};
use PhpPgAdmin\Infrastructure\Http\RequestParameter;
use PhpPgAdmin\Infrastructure\Session\Logins;

/**
 * The form that alters a function or a procedure. PostgreSQL changes the arguments, the returned type and the language
 * only by creating the routine again, so the form shows them as text. What it does not show stays as it is, like
 * PARALLEL, LEAKPROOF and SET.
 */
final class AlterFunction extends CreateFunction
{
    #[\Override]
    protected function buildHtmlBody(\DOMDocument $dom): \DOMElement
    {
        $serverId = RequestParameter::getString('server') ?? '';
        [$database, $schema] = self::databaseAndSchema();

        $body = Website::buildHtmlBody($dom);

        $body->appendChild(WebsiteComponents::buildTopBar($dom, $database, $schema));
        $body->appendChild(WebsiteComponents::buildTrail($dom, [
            TrailSubject::Server,
            TrailSubject::Database,
            TrailSubject::Schema,
            TrailSubject::Function,
        ]));

        $db = self::connection($serverId, $database);
        $routine = self::routine($db);

        $body->appendChild(self::buildHeading(
            $dom,
            _('Alter'),
            !is_null($routine) && self::isProcedureRoutine($routine) ? 'pg.procedure.alter' : 'pg.function.alter',
            $serverId,
        ));

        if ($this->message !== '') {
            $body->appendChild(WebsiteComponents::buildMessage($dom, $this->message));
        }

        if (is_null($db) || is_null($routine)) {
            $p = $dom->createElement('p');
            $p->appendChild($dom->createTextNode(_('No functions found.')));
            $body->appendChild($p);

            return $body;
        }

        // Posts to the URL of the page, which tells the routine.
        $form = self::buildForm($dom, self::buildRoutineRows($dom, $db, $routine), 'alter', _('Alter'));
        $form->appendChild(self::buildVersionField($dom, $routine));
        $body->appendChild($form);

        return $body;
    }

    /**
     * The constructor inherited from the create page runs it in place of the create.
     *
     * @return ?string The properties of the routine, the list of the functions after a cancel, or null to show the form
     *  again with the message.
     */
    #[\Override]
    protected function handlePostRequest(): ?string
    {
        $serverId = RequestParameter::getString('server') ?? '';
        [$database, $schema] = self::databaseAndSchema();

        if (!is_null(RequestParameter::getString('cancel'))) {
            return 'functions.php?' . http_build_query([
                'database' => $database,
                'schema' => $schema,
                'server' => $serverId,
                'subject' => 'schema',
            ]);
        }

        $db = self::connection($serverId, $database);
        $routine = self::routine($db);

        // The page says that there is no such routine.
        if (is_null($db) || is_null($routine)) {
            return null;
        }

        $isProcedure = self::isProcedureRoutine($routine);
        $refusal = match (RequestParameter::getPostedString('formVersion')) {
            self::versionOf($routine) => null,
            // PHP drops all the fields of a form beyond post_max_size, which would look like a form without edits.
            null => _(
                'The fields of the form did not arrive. The form may be larger than PHP accepts (post_max_size).',
            ),
            // The unedited fields have the values from when the form was opened, which would undo what changed since.
            default => _('It was changed after this form was opened. Open the form again to see its current values.'),
        };

        if (!is_null($refusal)) {
            $this->message = ($isProcedure ? _('Procedure update failed.') : _('Function update failed.'))
                . ' - ' . $refusal;

            return null;
        }

        $implementation = self::enteredImplementation($routine);
        $name = self::enteredInAttribute('formFunction', $routine->Signature->Name);

        if ($name === '') {
            $this->message = $isProcedure
                ? _('You must give a name for your procedure.')
                : _('You must give a name for your function.');

            return null;
        }

        // The code of a C or internal function is in a library or PostgreSQL itself. PostgreSQL allows an empty
        // definition, so a routine that has one can keep it.
        if (
            is_null(self::fixedLanguageOf($routine))
            && $implementation->Source === ''
            && $routine->Implementation->Source !== ''
        ) {
            $this->message = $isProcedure
                ? _('You must give a definition for your procedure.')
                : _('You must give a definition for your function.');

            return null;
        }

        $signature = new Signature(
            self::enteredInAttribute('formSchema', $routine->Signature->Schema),
            $name,
            $routine->Signature->ArgumentTypes,
        );

        try {
            $db->alterRoutine(
                routine: $routine,
                signature: $signature,
                owner: self::enteredInAttribute('formOwner', $routine->Owner),
                implementation: $implementation,
                attributes: self::enteredAttributes($routine),
                comment: RequestParameter::getText('formComment') ?? $routine->Comment,
            );
        } catch (\PDOException | SuperuserRequiredException | \UnexpectedValueException $e) {
            $this->message = ($isProcedure ? _('Procedure update failed.') : _('Function update failed.'))
                . ' - ' . $e->getMessage();

            // The form does not show LEAKPROOF and SET, so the error of PostgreSQL alone would be a riddle.
            if ($e instanceof SuperuserRequiredException) {
                $this->message .= "\n" . _(
                    'Only superusers can change this code, as LEAKPROOF and some SET parameters are reserved for them.',
                );
            }

            return null;
        }

        // The browser tree shows the routine by its name, in the node of its schema.
        if ($signature->Name !== $routine->Signature->Name || $signature->Schema !== $routine->Signature->Schema) {
            Session::requestBrowserReload();
        }

        return 'functions.php?' . http_build_query([
            'action' => 'properties',
            'database' => $database,
            'function' => (string)$signature,
            'function_oid' => $routine->Oid,
            'message' => $isProcedure ? _('Procedure updated.') : _('Function updated.'),
            'schema' => $signature->Schema,
            'server' => $serverId,
            'subject' => 'function',
        ]);
    }

    /**
     * The rows of the fields, which show what was entered before, else the values of the routine.
     *
     * @return list<\DOMElement>
     */
    private static function buildRoutineRows(\DOMDocument $dom, PhpPgAdminConnection $db, Routine $routine): array
    {
        $isProcedure = self::isProcedureRoutine($routine);
        $implementation = $routine->Implementation;
        $attributes = $routine->Attributes;

        $rows = [
            self::buildSelectionRow(
                $dom,
                'formSchema',
                _('Schema'),
                self::withValue($db->getSchemaNames(), $routine->Signature->Schema),
                self::enteredInAttribute('formSchema', $routine->Signature->Schema),
            ),
            self::buildInputRow(
                $dom,
                'formFunction',
                _('Name'),
                self::entered('formFunction', $routine->Signature->Name),
                isRequired: true,
            ),
            self::buildTextRow($dom, _('Arguments'), $routine->Signature->Arguments),
        ];

        if (!$isProcedure) {
            $rows[] = self::buildTextRow($dom, _('Returns'), $routine->Returns, isRequired: true);
        }

        $rows[] = self::buildTextRow($dom, _('Programming language'), $implementation->Language, isRequired: true);
        array_push($rows, ...self::buildCodeRows(
            $dom,
            self::fixedLanguageOf($routine),
            definition: self::entered('formDefinition', $implementation->Source),
            linkSymbol: self::entered('formLinkSymbol', $implementation->Source),
            objectFile: self::entered('formObjectFile', $implementation->ObjectFile),
        ));
        $rows[] = self::buildCommentRow($dom, self::entered('formComment', $routine->Comment));

        if (!$isProcedure) {
            $rows[] = self::buildNumberRow(
                $dom,
                'formCost',
                _('Execution Cost'),
                self::entered('formCost', (string)$attributes->ExecutionCost),
            );

            // PostgreSQL estimates the rows of a function that returns a set, and has 0 for the others.
            if ($attributes->ResultRows > 0) {
                $rows[] = self::buildNumberRow(
                    $dom,
                    'formRows',
                    _('Result Rows'),
                    self::entered('formRows', (string)$attributes->ResultRows),
                );
            }
        }

        $rows[] = self::buildPropertiesRow(
            $dom,
            $isProcedure,
            volatility: self::entered('formVolatility', $attributes->Volatility->value),
            nullInput: self::entered(
                'formNullInput',
                $attributes->IsStrict ? self::NULL_INPUT_STRICT : self::NULL_INPUT_CALLED,
            ),
            security: self::entered(
                'formSecurity',
                $attributes->IsSecurityDefiner ? self::SECURITY_DEFINER : self::SECURITY_INVOKER,
            ),
            // PostgreSQL cannot change whether a function is a window function.
            isWindow: null,
        );
        $rows[] = self::buildSelectionRow(
            $dom,
            'formOwner',
            _('Owner'),
            self::withValue($db->getRoleNames(), $routine->Owner),
            self::enteredInAttribute('formOwner', $routine->Owner),
        );

        return $rows;
    }

    /**
     * @param list<string> $values Without the selected value when what was entered no longer exists.
     */
    private static function buildSelectionRow(
        \DOMDocument $dom,
        string $name,
        string $label,
        array $values,
        string $selectedValue,
    ): \DOMElement {
        return WebsiteComponents::buildTableRowForSelectionFormular($dom, [
            'id' => $name,
            'label-text' => $label,
            'value' => [
                'is-multiple' => false,
                'required' => true,
                'selected-values' => [$selectedValue],
                'values' => self::withValue($values, $selectedValue),
            ],
        ]);
    }

    /**
     * The hidden field with the version of the routine that the form shows. After a failed alter, the form still shows
     * what was entered, so the version stays the one from when the form was opened.
     */
    private static function buildVersionField(\DOMDocument $dom, Routine $routine): \DOMElement
    {
        $input = $dom->createElement('input');
        $input->setAttribute('type', 'hidden');
        $input->setAttribute('name', 'formVersion');
        $input->setAttribute('value', self::entered('formVersion', self::versionOf($routine)));

        return $input;
    }

    private static function connection(string $serverId, string $database): ?PhpPgAdminConnection
    {
        return PhpPgAdminConnection::createFromServerSession(
            Logins::serverSession($serverId, Config::getServers()),
            $database,
        );
    }

    /**
     * What was entered in the field, else the value of the routine, which the form shows at first.
     */
    private static function entered(string $name, string $value): string
    {
        return RequestParameter::getPostedString($name) ?? $value;
    }

    /**
     * The attributes that were chosen, else those of the routine. A procedure has none of them but the security.
     */
    private static function enteredAttributes(Routine $routine): Attributes
    {
        $attributes = $routine->Attributes;
        $isSecurityDefiner = match (RequestParameter::getPostedString('formSecurity')) {
            self::SECURITY_DEFINER => true,
            self::SECURITY_INVOKER => false,
            default => $attributes->IsSecurityDefiner,
        };

        if (self::isProcedureRoutine($routine)) {
            return new Attributes(
                volatility: $attributes->Volatility,
                isStrict: $attributes->IsStrict,
                isSecurityDefiner: $isSecurityDefiner,
                executionCost: $attributes->ExecutionCost,
                resultRows: $attributes->ResultRows,
            );
        }

        return new Attributes(
            volatility: Volatility::tryFrom(RequestParameter::getPostedString('formVolatility') ?? '')
                ?? $attributes->Volatility,
            isStrict: match (RequestParameter::getPostedString('formNullInput')) {
                self::NULL_INPUT_STRICT => true,
                self::NULL_INPUT_CALLED => false,
                default => $attributes->IsStrict,
            },
            isSecurityDefiner: $isSecurityDefiner,
            executionCost: self::number('formCost') ?? $attributes->ExecutionCost,
            resultRows: self::number('formRows') ?? $attributes->ResultRows,
        );
    }

    /**
     * Like entered(), for an input or a select, which have their values in attributes. Depending on the version of
     * libxml2, DOMDocument leaves the control characters out of an attribute, and browsers change its line breaks. A
     * value that differs from the one of the routine only in these was not edited, and taking it would rename the
     * routine or move it.
     */
    private static function enteredInAttribute(string $name, string $value): string
    {
        $entered = self::entered($name, $value);

        return self::withoutControlCharacters($entered) === self::withoutControlCharacters($value)
            ? $value
            : $entered;
    }

    /**
     * The code that was entered, else the one of the routine, in the language of the routine.
     */
    private static function enteredImplementation(Routine $routine): Implementation
    {
        $implementation = $routine->Implementation;
        $linkSymbol = self::enteredInAttribute('formLinkSymbol', $implementation->Source);

        return match (self::fixedLanguageOf($routine)) {
            'c' => new Implementation(
                'c',
                $linkSymbol,
                self::enteredInAttribute('formObjectFile', $implementation->ObjectFile),
            ),
            'internal' => new Implementation('internal', $linkSymbol),
            default => new Implementation(
                $implementation->Language,
                RequestParameter::getText('formDefinition') ?? $implementation->Source,
            ),
        };
    }

    /**
     * 'c' or 'internal' for a routine in these languages, which has its code in a library or PostgreSQL itself, null
     * for one in SQL or a procedural language, which has a definition.
     */
    private static function fixedLanguageOf(Routine $routine): ?string
    {
        $language = $routine->Implementation->Language;

        return in_array($language, ['c', 'internal'], true)
            ? $language
            : null;
    }

    /**
     * A procedure returns nothing, not even void.
     */
    private static function isProcedureRoutine(Routine $routine): bool
    {
        return $routine->Returns === '';
    }

    /**
     * The routine of the request, null if there is none with its OID or no login to the server.
     */
    private static function routine(?PhpPgAdminConnection $db): ?Routine
    {
        $oid = filter_var(RequestParameter::getString('function_oid') ?? '', FILTER_VALIDATE_INT);

        return $oid === false
            ? null
            : $db?->getRoutine($oid);
    }

    /**
     * Differs when anything about the routine that the page reads has changed. A change of something else, like a
     * privilege, does not matter, as an alter keeps it.
     */
    private static function versionOf(Routine $routine): string
    {
        return hash('sha256', serialize($routine));
    }

    /**
     * The values with the given one, which the form must offer, as a select without it selects the first value, and the
     * next post would take that. The schemas leave out those of the system, unless show_system is set, and the roles an
     * owner who no longer exists.
     *
     * @param list<string> $values
     * @return list<string>
     */
    private static function withValue(array $values, string $value): array
    {
        return in_array($value, $values, true)
            ? $values
            : [$value, ...$values];
    }

    /**
     * The text without its control characters but the tabs, which an attribute keeps.
     */
    private static function withoutControlCharacters(string $text): string
    {
        return preg_replace('/[\x01-\x08\x0A-\x1F]/', '', $text) ?? $text;
    }
}
