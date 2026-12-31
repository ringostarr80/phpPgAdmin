<?php

declare(strict_types=1);

namespace PhpPgAdmin\Website;

use Locr\Lib\HTTP\StatusCode;
use PhpPgAdmin\{Config, Session, TrailSubject, Website, WebsiteComponents};
use PhpPgAdmin\Database\PhpPgAdminConnection;
use PhpPgAdmin\DDD\ValueObjects\Routine\{Implementation, Options, Signature, Volatility};
use PhpPgAdmin\Infrastructure\Http\RequestParameter;
use PhpPgAdmin\Infrastructure\Session\Logins;

/**
 * The form that creates a function in SQL or a procedural language, an internal or a C function, or a procedure. The
 * parts of the form take their values, so that a form that alters a routine can build on them.
 */
class CreateFunction extends Website
{
    protected const NULL_INPUT_CALLED = 'CALLED ON NULL INPUT';
    protected const NULL_INPUT_STRICT = 'RETURNS NULL ON NULL INPUT';
    protected const SECURITY_DEFINER = 'SECURITY DEFINER';
    protected const SECURITY_INVOKER = 'SECURITY INVOKER';

    public function __construct()
    {
        parent::__construct();

        if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST') {
            self::redirectTo($this->handlePostRequest());
        }
    }

    #[\Override]
    protected function buildHtmlBody(\DOMDocument $dom): \DOMElement
    {
        $serverId = RequestParameter::getString('server') ?? '';
        [$database, $schema] = self::databaseAndSchema();

        $body = parent::buildHtmlBody($dom);

        $body->appendChild(WebsiteComponents::buildTopBar($dom, $database, $schema));
        $body->appendChild(
            WebsiteComponents::buildTrail($dom, [TrailSubject::Server, TrailSubject::Database, TrailSubject::Schema]),
        );

        [$title, $helpPage] = self::titleAndHelpPage();
        $body->appendChild(self::buildHeading($dom, $title, $helpPage, $serverId));

        if ($this->message !== '') {
            $body->appendChild(WebsiteComponents::buildMessage($dom, $this->message));
        }

        $db = PhpPgAdminConnection::createFromServerSession(
            Logins::serverSession($serverId, Config::getServers()),
            $database,
        );

        // Posts to the URL of the page, which tells the kind of the routine and the schema.
        $body->appendChild(self::buildForm($dom, self::buildRows($dom, $db, $schema), 'create', _('Create')));

        return $body;
    }

    #[\Override]
    protected function title(): string
    {
        return _('Functions');
    }

    /**
     * The constructor runs it for a posted form. It is protected, so a page that inherits the constructor runs its own.
     *
     * @return ?string The list of the functions, or null to show the form again with the message.
     */
    protected function handlePostRequest(): ?string
    {
        $serverId = RequestParameter::getString('server') ?? '';
        [$database, $schema] = self::databaseAndSchema();
        $listUrl = 'functions.php?' . http_build_query([
            'database' => $database,
            'schema' => $schema,
            'server' => $serverId,
            'subject' => 'schema',
        ]);

        if (!is_null(RequestParameter::getPostedString('cancel'))) {
            return $listUrl;
        }

        $isProcedure = self::isProcedure();
        $fixedLanguage = self::fixedLanguage();
        $name = RequestParameter::getPostedString('formFunction') ?? '';
        $definition = RequestParameter::getText('formDefinition') ?? '';

        if ($name === '') {
            $this->message = $isProcedure
                ? _('You must give a name for your procedure.')
                : _('You must give a name for your function.');

            return null;
        }

        // The code of a C or internal function is in a library or PostgreSQL itself.
        if (is_null($fixedLanguage) && $definition === '') {
            $this->message = $isProcedure
                ? _('You must give a definition for your procedure.')
                : _('You must give a definition for your function.');

            return null;
        }

        $db = PhpPgAdminConnection::createFromServerSession(
            Logins::serverSession($serverId, Config::getServers()),
            $database,
        );

        if (is_null($db)) {
            return null;
        }

        $signature = new Signature($schema, $name, arguments: RequestParameter::getPostedString('formArguments') ?? '');
        $comment = RequestParameter::getText('formComment') ?? '';
        $isSecurityDefiner = RequestParameter::getPostedString('formSecurity') === self::SECURITY_DEFINER;

        try {
            if ($isProcedure) {
                $db->createProcedure(
                    signature: $signature,
                    implementation: new Implementation(self::chosenLanguage(), $definition),
                    isSecurityDefiner: $isSecurityDefiner,
                    comment: $comment,
                );
            } else {
                $db->createFunction(
                    signature: $signature,
                    returns: RequestParameter::getPostedString('formReturns') ?? '',
                    implementation: self::implementationOfTheFunction($fixedLanguage, $definition),
                    options: new Options(
                        volatility: Volatility::tryFrom(RequestParameter::getPostedString('formVolatility') ?? '')
                            ?? Volatility::Volatile,
                        isStrict: RequestParameter::getPostedString('formNullInput') === self::NULL_INPUT_STRICT,
                        isSecurityDefiner: $isSecurityDefiner,
                        isWindow: !is_null(RequestParameter::getPostedString('formWindow')),
                        executionCost: self::number('formCost'),
                        resultRows: self::number('formRows'),
                    ),
                    comment: $comment,
                );
            }
        } catch (\PDOException | \UnexpectedValueException $e) {
            $this->message = ($isProcedure ? _('Procedure creation failed.') : _('Function creation failed.'))
                . ' - ' . $e->getMessage();

            return null;
        }

        Session::storeMessage($isProcedure ? _('Procedure created.') : _('Function created.'));

        return $listUrl;
    }

    /**
     * The fields of the code: the definition, or the library and the symbol of a C function, or the symbol of an
     * internal one.
     *
     * @return list<\DOMElement>
     */
    protected static function buildCodeRows(
        \DOMDocument $dom,
        ?string $fixedLanguage,
        ?string $definition,
        ?string $linkSymbol,
        ?string $objectFile,
    ): array {
        $linkSymbolRow = self::buildInputRow($dom, 'formLinkSymbol', _('Link Symbol'), $linkSymbol);

        return match ($fixedLanguage) {
            'c' => [
                self::buildInputRow($dom, 'formObjectFile', _('Object File'), $objectFile, isRequired: true),
                $linkSymbolRow,
            ],
            'internal' => [$linkSymbolRow],
            default => [
                WebsiteComponents::buildTableRowForTextareaFormular($dom, [
                    'id' => 'formDefinition',
                    'label-text' => _('Definition'),
                    'value' => [
                        'cols' => 50,
                        'content' => $definition,
                        'required' => true,
                        'rows' => 20,
                    ],
                ]),
            ],
        };
    }

    protected static function buildCommentRow(\DOMDocument $dom, ?string $comment): \DOMElement
    {
        return WebsiteComponents::buildTableRowForTextareaFormular($dom, [
            'id' => 'formComment',
            'label-text' => _('Comment'),
            'value' => [
                'cols' => 50,
                'content' => $comment,
                'rows' => 3,
            ],
        ]);
    }

    /**
     * The form with the rows of its fields, and the buttons that submit or cancel it.
     *
     * @param list<\DOMElement> $rows
     */
    protected static function buildForm(
        \DOMDocument $dom,
        array $rows,
        string $submitName,
        string $submitValue,
    ): \DOMElement {
        $tBody = $dom->createElement('tbody');

        foreach ($rows as $row) {
            $tBody->appendChild($row);
        }

        $table = $dom->createElement('table');
        $table->appendChild($tBody);

        $form = $dom->createElement('form');
        $form->setAttribute('method', 'post');
        $form->appendChild($table);
        $form->appendChild(self::buildButtons($dom, $submitName, $submitValue));

        return $form;
    }

    protected static function buildHeading(
        \DOMDocument $dom,
        string $title,
        string $helpPage,
        string $serverId,
    ): \DOMElement {
        $h2 = $dom->createElement('h2');
        $h2->appendChild($dom->createTextNode($title));
        $h2->appendChild(WebsiteComponents::buildHelpLink(
            dom: $dom,
            url: 'help.php',
            urlParams: [
                'help' => $helpPage,
                'server' => $serverId,
            ],
        ));

        return $h2;
    }

    /**
     * A row with a text field, which shows the value.
     */
    protected static function buildInputRow(
        \DOMDocument $dom,
        string $name,
        string $label,
        ?string $value,
        bool $isRequired = false,
    ): \DOMElement {
        $fieldValue = ['content' => $value, 'required' => $isRequired];

        if ($name === 'formFunction') {
            $fieldValue['max-length'] = PhpPgAdminConnection::MAX_NAME_LENGTH;
        }

        return WebsiteComponents::buildTableRowForInputFormular($dom, [
            'id' => $name,
            'label-text' => $label,
            'value' => $fieldValue,
        ]);
    }

    /**
     * A row with a field for a number that is not negative, and may have decimals.
     */
    protected static function buildNumberRow(
        \DOMDocument $dom,
        string $name,
        string $label,
        ?string $value,
    ): \DOMElement {
        $tr = WebsiteComponents::buildTableRowForInputFormular($dom, [
            'id' => $name,
            'label-text' => $label,
            'value' => [
                'content' => $value,
                'type' => 'number',
            ],
        ]);

        foreach ($tr->getElementsByTagName('input') as $input) {
            $input->setAttribute('min', '0');
            $input->setAttribute('step', 'any');
        }

        return $tr;
    }

    /**
     * The attributes as their keywords in CREATE FUNCTION, of which a procedure only takes the security. Each select
     * has the value selected that is given, else the first one.
     *
     * @param ?bool $isWindow Whether the checkbox for WINDOW is checked, null for a form without it.
     */
    protected static function buildPropertiesRow(
        \DOMDocument $dom,
        bool $isProcedure,
        ?string $volatility,
        ?string $nullInput,
        ?string $security,
        ?bool $isWindow,
    ): \DOMElement {
        // The names, the values and the selected value of the selects, with the default of PostgreSQL first.
        $volatilities = [Volatility::Volatile->value, Volatility::Stable->value, Volatility::Immutable->value];
        $securitySelect = ['formSecurity', [self::SECURITY_INVOKER, self::SECURITY_DEFINER], $security];
        $selects = $isProcedure
            ? [$securitySelect]
            : [
                ['formVolatility', $volatilities, $volatility],
                ['formNullInput', [self::NULL_INPUT_CALLED, self::NULL_INPUT_STRICT], $nullInput],
                $securitySelect,
            ];

        $th = $dom->createElement('th');
        $th->setAttribute('class', 'data left');
        $label = $dom->createElement('label');
        $label->setAttribute('for', $selects[0][0]);
        $label->appendChild($dom->createTextNode(_('Properties')));
        $th->appendChild($label);

        $td = $dom->createElement('td');
        $td->setAttribute('class', 'data1');

        foreach ($selects as [$name, $values, $selectedValue]) {
            $td->appendChild(self::buildSelect($dom, $name, $values, $selectedValue));
        }

        if (!is_null($isWindow)) {
            $checkbox = $dom->createElement('input');
            $checkbox->setAttribute('type', 'checkbox');
            $checkbox->setAttribute('name', 'formWindow');

            if ($isWindow) {
                $checkbox->setAttribute('checked', 'checked');
            }

            $windowLabel = $dom->createElement('label');
            $windowLabel->appendChild($checkbox);
            $windowLabel->appendChild($dom->createTextNode('WINDOW'));
            $td->appendChild($windowLabel);
        }

        $tr = $dom->createElement('tr');
        $tr->appendChild($th);
        $tr->appendChild($td);

        return $tr;
    }

    /**
     * A row with a text that the form cannot change.
     */
    protected static function buildTextRow(
        \DOMDocument $dom,
        string $label,
        string $text,
        bool $isRequired = false,
    ): \DOMElement {
        $th = $dom->createElement('th');
        $th->setAttribute('class', $isRequired ? 'data left required' : 'data left');
        $th->appendChild($dom->createTextNode($label));
        $td = $dom->createElement('td');
        $td->setAttribute('class', 'data1');
        $td->appendChild($dom->createTextNode($text));
        $tr = $dom->createElement('tr');
        $tr->appendChild($th);
        $tr->appendChild($td);

        return $tr;
    }

    /**
     * @return array{string, string}
     */
    protected static function databaseAndSchema(): array
    {
        $database = RequestParameter::getString('database') ?? '';
        $schema = RequestParameter::getString('schema') ?? '';

        foreach (['database' => $database, 'schema' => $schema] as $name => $value) {
            if ($value === '') {
                throw new \InvalidArgumentException(
                    "Missing required parameter: {$name}",
                    StatusCode::BadRequest->value,
                );
            }
        }

        return [$database, $schema];
    }

    /**
     * Null for an empty field, which leaves the default of PostgreSQL.
     */
    protected static function number(string $name): ?float
    {
        $value = RequestParameter::getPostedString($name) ?? '';

        return is_numeric($value)
            ? (float)$value
            : null;
    }

    private static function buildButtons(\DOMDocument $dom, string $submitName, string $submitValue): \DOMElement
    {
        $p = $dom->createElement('p');

        // Cancel is a button like in the legacy form, and leads to the list without a message.
        foreach ([[$submitName, $submitValue], ['cancel', _('Cancel')]] as $position => [$name, $value]) {
            if ($position > 0) {
                $p->appendChild($dom->createEntityReference('nbsp'));
            }

            $input = $dom->createElement('input');
            $input->setAttribute('type', 'submit');
            $input->setAttribute('name', $name);
            $input->setAttribute('value', $value);

            // Otherwise, the browser would refuse to cancel while a field has an invalid number.
            if ($name === 'cancel') {
                $input->setAttribute('formnovalidate', 'formnovalidate');
            }

            $p->appendChild($input);
        }

        return $p;
    }

    /**
     * The language of a C or internal function as text, else the SQL and procedural languages to choose from.
     */
    private static function buildLanguageRow(
        \DOMDocument $dom,
        ?string $fixedLanguage,
        ?PhpPgAdminConnection $db,
    ): \DOMElement {
        if (!is_null($fixedLanguage)) {
            return self::buildTextRow($dom, _('Programming language'), $fixedLanguage, isRequired: true);
        }

        $languageNames = [];

        foreach ($db?->getLanguages(all: true) ?? [] as $language) {
            if (!in_array($language->Name, ['c', 'internal'], true)) {
                $languageNames[] = $language->Name;
            }
        }

        return WebsiteComponents::buildTableRowForSelectionFormular($dom, [
            'id' => 'formLanguage',
            'label-text' => _('Programming language'),
            'value' => [
                'is-multiple' => false,
                'required' => true,
                'selected-values' => [self::chosenLanguage()],
                'values' => $languageNames,
            ],
        ]);
    }

    /**
     * The field of the returned type, which suggests the types and takes SQL like "SETOF integer".
     *
     * @param list<string> $typeNames
     */
    private static function buildReturnsRow(\DOMDocument $dom, array $typeNames): \DOMElement
    {
        $tr = self::buildInputRow(
            $dom,
            'formReturns',
            _('Returns'),
            RequestParameter::getPostedString('formReturns'),
            isRequired: true,
        );

        $dataList = $dom->createElement('datalist');
        $dataList->setAttribute('id', 'types');

        foreach ($typeNames as $typeName) {
            $option = $dom->createElement('option');
            $option->setAttribute('value', $typeName);
            $dataList->appendChild($option);
        }

        foreach ($tr->getElementsByTagName('input') as $input) {
            $input->setAttribute('list', 'types');
        }

        foreach ($tr->getElementsByTagName('td') as $td) {
            $td->appendChild($dataList);
        }

        return $tr;
    }

    /**
     * The rows of the fields, which show what was entered before.
     *
     * @return list<\DOMElement>
     */
    private static function buildRows(\DOMDocument $dom, ?PhpPgAdminConnection $db, string $schema): array
    {
        $isProcedure = self::isProcedure();
        $fixedLanguage = self::fixedLanguage();

        $rows = [
            self::buildInputRow(
                $dom,
                'formFunction',
                _('Name'),
                RequestParameter::getPostedString('formFunction'),
                isRequired: true,
            ),
            self::buildInputRow(
                $dom,
                'formArguments',
                _('Arguments'),
                RequestParameter::getPostedString('formArguments'),
            ),
        ];

        if (!$isProcedure) {
            $rows[] = self::buildReturnsRow($dom, $db?->getTypeNames($schema) ?? []);
        }

        $rows[] = self::buildLanguageRow($dom, $fixedLanguage, $db);
        array_push($rows, ...self::buildCodeRows(
            $dom,
            $fixedLanguage,
            definition: RequestParameter::getPostedString('formDefinition'),
            linkSymbol: RequestParameter::getPostedString('formLinkSymbol'),
            objectFile: RequestParameter::getPostedString('formObjectFile'),
        ));
        $rows[] = self::buildCommentRow($dom, RequestParameter::getPostedString('formComment'));

        if (!$isProcedure) {
            $rows[] = self::buildNumberRow(
                $dom,
                'formCost',
                _('Execution Cost'),
                RequestParameter::getPostedString('formCost'),
            );
            $rows[] = self::buildNumberRow(
                $dom,
                'formRows',
                _('Result Rows'),
                RequestParameter::getPostedString('formRows'),
            );
        }

        $rows[] = self::buildPropertiesRow(
            $dom,
            $isProcedure,
            volatility: RequestParameter::getPostedString('formVolatility'),
            nullInput: RequestParameter::getPostedString('formNullInput'),
            security: RequestParameter::getPostedString('formSecurity'),
            // Only these languages can implement a window function.
            isWindow: is_null($fixedLanguage) ? null : !is_null(RequestParameter::getPostedString('formWindow')),
        );

        return $rows;
    }

    /**
     * A select with the values as their text, which has the value selected that is given, else the first one.
     *
     * @param list<string> $values
     */
    private static function buildSelect(
        \DOMDocument $dom,
        string $name,
        array $values,
        ?string $selectedValue,
    ): \DOMElement {
        $select = $dom->createElement('select');
        $select->setAttribute('name', $name);
        $select->setAttribute('id', $name);

        foreach ($values as $value) {
            $option = $dom->createElement('option');
            $option->setAttribute('value', $value);
            $option->appendChild($dom->createTextNode($value));

            if ($value === $selectedValue) {
                $option->setAttribute('selected', 'selected');
            }

            $select->appendChild($option);
        }

        return $select;
    }

    /**
     * The language that was chosen, SQL at first like in the legacy form.
     */
    private static function chosenLanguage(): string
    {
        return rawurldecode(RequestParameter::getPostedString('formLanguage') ?? 'sql');
    }

    /**
     * 'c' or 'internal' for the forms of these languages, null for the form of the SQL and procedural languages, which
     * procedures have too. The list leads to the form of C functions with "C".
     */
    private static function fixedLanguage(): ?string
    {
        if (self::isProcedure()) {
            return null;
        }

        $language = strtolower(RequestParameter::getString('language') ?? '');

        return in_array($language, ['c', 'internal'], true)
            ? $language
            : null;
    }

    private static function implementationOfTheFunction(?string $fixedLanguage, string $definition): Implementation
    {
        $linkSymbol = RequestParameter::getPostedString('formLinkSymbol') ?? '';

        return match ($fixedLanguage) {
            'c' => new Implementation('c', $linkSymbol, RequestParameter::getPostedString('formObjectFile') ?? ''),
            'internal' => new Implementation('internal', $linkSymbol),
            default => new Implementation(self::chosenLanguage(), $definition),
        };
    }

    private static function isProcedure(): bool
    {
        return RequestParameter::getString('kind') === 'procedure';
    }

    /**
     * @return array{string, string}
     */
    private static function titleAndHelpPage(): array
    {
        if (self::isProcedure()) {
            return [_('Create procedure'), 'pg.procedure.create'];
        }

        return match (self::fixedLanguage()) {
            'c' => [_('Create C function'), 'pg.function.create.c'],
            'internal' => [_('Create internal function'), 'pg.function.create.internal'],
            default => [_('Create SQL/PL function'), 'pg.function.create.pl'],
        };
    }
}
