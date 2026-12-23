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
 * The form that creates a function in SQL or a procedural language, an internal or a C function, or a procedure.
 */
final class CreateFunction extends Website
{
    private const NULL_INPUT_STRICT = 'RETURNS NULL ON NULL INPUT';
    private const SECURITY_DEFINER = 'SECURITY DEFINER';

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
        $body->appendChild($h2);

        if ($this->message !== '') {
            $body->appendChild(WebsiteComponents::buildMessage($dom, $this->message));
        }

        $db = PhpPgAdminConnection::createFromServerSession(
            Logins::serverSession($serverId, Config::getServers()),
            $database,
        );

        // Posts to the URL of the page, which tells the kind of the routine and the schema.
        $form = $dom->createElement('form');
        $form->setAttribute('method', 'post');
        $form->appendChild(self::buildFormTable($dom, $db));
        $form->appendChild(self::buildButtons($dom));
        $body->appendChild($form);

        return $body;
    }

    #[\Override]
    protected function title(): string
    {
        return _('Functions');
    }

    /**
     * @return ?string The list of the functions, or null to show the form again with the message.
     */
    private function handlePostRequest(): ?string
    {
        $serverId = RequestParameter::getString('server') ?? '';
        [$database, $schema] = self::databaseAndSchema();
        $listUrl = 'functions.php?' . http_build_query([
            'database' => $database,
            'schema' => $schema,
            'server' => $serverId,
            'subject' => 'schema',
        ]);

        if (!is_null(RequestParameter::getString('cancel'))) {
            return $listUrl;
        }

        $isProcedure = self::isProcedure();
        $fixedLanguage = self::fixedLanguage();
        $name = RequestParameter::getString('formFunction') ?? '';
        $definition = RequestParameter::getString('formDefinition') ?? '';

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

        $signature = new Signature($schema, $name, arguments: RequestParameter::getString('formArguments') ?? '');
        $comment = RequestParameter::getString('formComment') ?? '';
        $isSecurityDefiner = RequestParameter::getString('formSecurity') === self::SECURITY_DEFINER;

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
                    returns: RequestParameter::getString('formReturns') ?? '',
                    implementation: self::implementationOfTheFunction($fixedLanguage, $definition),
                    options: new Options(
                        volatility: Volatility::tryFrom(RequestParameter::getString('formVolatility') ?? '')
                            ?? Volatility::Volatile,
                        isStrict: RequestParameter::getString('formNullInput') === self::NULL_INPUT_STRICT,
                        isSecurityDefiner: $isSecurityDefiner,
                        isWindow: !is_null(RequestParameter::getString('formWindow')),
                        executionCost: self::number('formCost'),
                        resultRows: self::number('formRows'),
                    ),
                    comment: $comment,
                );
            }
        } catch (\PDOException $e) {
            $this->message = ($isProcedure ? _('Procedure creation failed.') : _('Function creation failed.'))
                . ' - ' . $e->getMessage();

            return null;
        }

        Session::storeMessage($isProcedure ? _('Procedure created.') : _('Function created.'));

        return $listUrl;
    }

    private static function buildButtons(\DOMDocument $dom): \DOMElement
    {
        $p = $dom->createElement('p');

        // Cancel is a button like in the legacy form, and leads to the list without a message.
        foreach ([['create', _('Create')], ['cancel', _('Cancel')]] as $position => [$name, $value]) {
            if ($position > 0) {
                $p->appendChild($dom->createEntityReference('nbsp'));
            }

            $input = $dom->createElement('input');
            $input->setAttribute('type', 'submit');
            $input->setAttribute('name', $name);
            $input->setAttribute('value', $value);
            $p->appendChild($input);
        }

        return $p;
    }

    /**
     * The fields of the code: the definition, or the library and the symbol of a C function, or the symbol of an
     * internal one.
     *
     * @return list<\DOMElement>
     */
    private static function buildCodeRows(\DOMDocument $dom, ?string $fixedLanguage): array
    {
        $linkSymbolRow = self::buildInputRow($dom, 'formLinkSymbol', _('Link Symbol'));

        return match ($fixedLanguage) {
            'c' => [self::buildInputRow($dom, 'formObjectFile', _('Object File'), isRequired: true), $linkSymbolRow],
            'internal' => [$linkSymbolRow],
            default => [
                WebsiteComponents::buildTableRowForTextareaFormular($dom, [
                    'id' => 'formDefinition',
                    'label-text' => _('Definition'),
                    'value' => [
                        'cols' => 50,
                        'content' => RequestParameter::getString('formDefinition'),
                        'required' => true,
                        'rows' => 20,
                    ],
                ]),
            ],
        };
    }

    private static function buildFormTable(\DOMDocument $dom, ?PhpPgAdminConnection $db): \DOMElement
    {
        $isProcedure = self::isProcedure();
        $fixedLanguage = self::fixedLanguage();

        $rows = [
            self::buildInputRow($dom, 'formFunction', _('Name'), isRequired: true),
            self::buildInputRow($dom, 'formArguments', _('Arguments')),
        ];

        if (!$isProcedure) {
            $rows[] = self::buildReturnsRow($dom, $db?->getTypeNames() ?? []);
        }

        $rows[] = self::buildLanguageRow($dom, $fixedLanguage, $db);
        array_push($rows, ...self::buildCodeRows($dom, $fixedLanguage));
        $rows[] = WebsiteComponents::buildTableRowForTextareaFormular($dom, [
            'id' => 'formComment',
            'label-text' => _('Comment'),
            'value' => [
                'cols' => 50,
                'content' => RequestParameter::getString('formComment'),
                'rows' => 3,
            ],
        ]);

        if (!$isProcedure) {
            $rows[] = self::buildNumberRow($dom, 'formCost', _('Execution Cost'));
            $rows[] = self::buildNumberRow($dom, 'formRows', _('Result Rows'));
        }

        $rows[] = self::buildPropertiesRow($dom, $isProcedure, $fixedLanguage);

        $tBody = $dom->createElement('tbody');

        foreach ($rows as $row) {
            $tBody->appendChild($row);
        }

        $table = $dom->createElement('table');
        $table->appendChild($tBody);

        return $table;
    }

    /**
     * A row with a text field, which shows what was entered before.
     */
    private static function buildInputRow(
        \DOMDocument $dom,
        string $name,
        string $label,
        bool $isRequired = false,
    ): \DOMElement {
        $value = ['content' => RequestParameter::getString($name), 'required' => $isRequired];

        if ($name === 'formFunction') {
            $value['max-length'] = PhpPgAdminConnection::MAX_NAME_LENGTH;
        }

        return WebsiteComponents::buildTableRowForInputFormular($dom, [
            'id' => $name,
            'label-text' => $label,
            'value' => $value,
        ]);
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
            $th = $dom->createElement('th');
            $th->setAttribute('class', 'data left required');
            $th->appendChild($dom->createTextNode(_('Programming language')));
            $td = $dom->createElement('td');
            $td->setAttribute('class', 'data1');
            $td->appendChild($dom->createTextNode($fixedLanguage));
            $tr = $dom->createElement('tr');
            $tr->appendChild($th);
            $tr->appendChild($td);

            return $tr;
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
     * A row with a field for a number that is not negative, and may have decimals.
     */
    private static function buildNumberRow(\DOMDocument $dom, string $name, string $label): \DOMElement
    {
        $tr = WebsiteComponents::buildTableRowForInputFormular($dom, [
            'id' => $name,
            'label-text' => $label,
            'value' => [
                'content' => RequestParameter::getString($name),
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
     * The attributes as their keywords in CREATE FUNCTION, of which a procedure only takes the security.
     */
    private static function buildPropertiesRow(
        \DOMDocument $dom,
        bool $isProcedure,
        ?string $fixedLanguage,
    ): \DOMElement {
        // The names and the values of the selects, with the default of PostgreSQL first.
        $volatilities = [Volatility::Volatile->value, Volatility::Stable->value, Volatility::Immutable->value];
        $securitySelect = ['formSecurity', ['SECURITY INVOKER', self::SECURITY_DEFINER]];
        $selects = $isProcedure
            ? [$securitySelect]
            : [
                ['formVolatility', $volatilities],
                ['formNullInput', ['CALLED ON NULL INPUT', self::NULL_INPUT_STRICT]],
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

        foreach ($selects as [$name, $values]) {
            $td->appendChild(self::buildSelect($dom, $name, $values));
        }

        // Only these languages can implement a window function.
        if (!is_null($fixedLanguage)) {
            $checkbox = $dom->createElement('input');
            $checkbox->setAttribute('type', 'checkbox');
            $checkbox->setAttribute('name', 'formWindow');

            if (!is_null(RequestParameter::getString('formWindow'))) {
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
     * The field of the returned type, which suggests the types and takes SQL like "SETOF integer".
     *
     * @param list<string> $typeNames
     */
    private static function buildReturnsRow(\DOMDocument $dom, array $typeNames): \DOMElement
    {
        $tr = self::buildInputRow($dom, 'formReturns', _('Returns'), isRequired: true);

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
     * A select with the values as their text, which keeps the value that was posted, else has the first one selected.
     *
     * @param list<string> $values
     */
    private static function buildSelect(\DOMDocument $dom, string $name, array $values): \DOMElement
    {
        $postedValue = RequestParameter::getString($name);
        $select = $dom->createElement('select');
        $select->setAttribute('name', $name);
        $select->setAttribute('id', $name);

        foreach ($values as $value) {
            $option = $dom->createElement('option');
            $option->setAttribute('value', $value);
            $option->appendChild($dom->createTextNode($value));

            if ($value === $postedValue) {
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
        return RequestParameter::getString('formLanguage') ?? 'sql';
    }

    /**
     * @return array{string, string}
     */
    private static function databaseAndSchema(): array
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
        $linkSymbol = RequestParameter::getString('formLinkSymbol') ?? '';

        return match ($fixedLanguage) {
            'c' => new Implementation('c', $linkSymbol, RequestParameter::getString('formObjectFile') ?? ''),
            'internal' => new Implementation('internal', $linkSymbol),
            default => new Implementation(self::chosenLanguage(), $definition),
        };
    }

    private static function isProcedure(): bool
    {
        return RequestParameter::getString('kind') === 'procedure';
    }

    /**
     * Null for an empty field, which leaves the default of PostgreSQL.
     */
    private static function number(string $name): ?float
    {
        $value = RequestParameter::getString($name) ?? '';

        return is_numeric($value)
            ? (float)$value
            : null;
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
