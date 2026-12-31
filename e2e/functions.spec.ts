import { test, expect, type Frame, type Page } from '@playwright/test';
import { RUNNING_SERVER_DESC, pathOf, runningServerId, testUsername } from './support/environment';
import {
  ADD_NUMBERS,
  COUNT_TO,
  DATABASE,
  OTHER_SCHEMA,
  SCHEMA,
  dropSchema,
  executeSql,
  fillFunctionForm,
  functionRow,
  openFunctions,
  schemaParams,
} from './support/functions';

const NUMBERS_TABLE = 'numbers';

function searchParams(href: string | null): Record<string, string> {
  return Object.fromEntries(new URL(href ?? '', 'http://localhost/').searchParams);
}

function crumbLabels(frame: Frame) {
  return frame.locator('div.trail td.crumb span.label');
}

/** The cells with the name, the arguments, the returned type and the language of the function. */
function signatureCells(frame: Frame, functionName: string) {
  return frame
    .locator('tr')
    .filter({ has: frame.locator('td:first-child', { hasText: new RegExp(`^${functionName}$`) }) })
    .locator('td');
}

/** The properties of a function show the tabs of the function, with the one of its definition active. */
async function expectProperties(detail: Frame): Promise<void> {
  await expect(detail.locator('table.tabs td.active span.label')).toHaveText(['Definition']);
}

/** The cells with where the code of a function comes from, for a function in C or internal. */
function linkSymbolCells(frame: Frame) {
  return frame
    .locator('tr')
    .filter({ has: frame.getByText('Link Symbol', { exact: true }) })
    .locator('xpath=following-sibling::tr[1]')
    .locator('td');
}

/** The volatility, the behaviour with null arguments and the security of the function, as the properties show them. */
async function expectAttributes(frame: Frame, attributes: [string, string, string]): Promise<void> {
  await expect(frame.getByText(new RegExp(`^\\s*${attributes.join('\\s*')}\\s*$`))).toHaveCount(1);
}

async function expectPropertiesOfAddNumbers(detail: Frame): Promise<void> {
  await expectProperties(detail);
  await expect(signatureCells(detail, 'add_numbers')).toHaveText([
    'add_numbers',
    'a integer, b integer',
    'integer',
    'sql',
  ]);
}

/**
 * The browser posts the line breaks of a textarea as CRLF, which the pages do not show. The SQL fails unless
 * add_numbers has the definition and the comment, both written like in E'…'.
 */
async function expectStoredTexts(page: Page, definition: string, comment: string): Promise<void> {
  await executeSql(
    page,
    `DO $$ BEGIN
      IF NOT EXISTS (SELECT FROM pg_catalog.pg_proc WHERE pronamespace = '${SCHEMA}'::regnamespace
          AND proname = 'add_numbers' AND prosrc = E'${definition}'
          AND pg_catalog.obj_description(oid, 'pg_proc') = E'${comment}') THEN
        RAISE EXCEPTION 'add_numbers has another definition or comment';
      END IF;
    END $$`,
  );
}

test.afterEach(async ({ page }) => {
  await dropSchema(page);
});

test('Functions > lists the functions of the schema', async ({ page }) => {
  const detail = await openFunctions(page, COUNT_TO.sql + ADD_NUMBERS.sql);

  await expect(page).toHaveTitle('phpPgAdmin - Functions');
  await expect(detail.locator('#multi_form th.data')).toHaveText([
    'Function',
    'Returns',
    'Owner',
    'Programming language',
    'Actions',
    'Comment',
    'Actions on multiple lines',
  ]);
  // Sorted by their names. The first cell holds the checkbox. The returned type as PostgreSQL writes it.
  await expect(detail.locator('#multi_form tr:is(.data1, .data2) > td')).toHaveText([
    ...['', ADD_NUMBERS.name, 'integer', testUsername(), 'sql', 'Alter', 'Drop', 'Privileges', 'Adds <two> numbers'],
    ...['', COUNT_TO.name, 'SETOF integer', testUsername(), 'plpgsql', 'Alter', 'Drop', 'Privileges', ''],
  ]);
});

test('Functions > a schema without functions has a note instead of the list', async ({ page }) => {
  const detail = await openFunctions(page, '');

  await expect(detail.getByText('No functions found.', { exact: true })).toHaveCount(1);
  await expect(detail.locator('#multi_form')).toHaveCount(0);
  await expect(detail.locator('ul.navlink a')).toHaveText([
    'Create SQL/PL function',
    'Create internal function',
    'Create C function',
    'Create procedure',
  ]);
});

test('Functions > the trail leads to the schema', async ({ page }) => {
  const detail = await openFunctions(page, '');

  await expect(crumbLabels(detail)).toHaveText(['phpPgAdmin', RUNNING_SERVER_DESC, DATABASE, SCHEMA]);
  const crumb = detail.locator('div.trail td.crumb').last();
  expect(searchParams(await crumb.locator('a[title="Schema"]').getAttribute('href'))).toEqual({
    database: DATABASE,
    schema: SCHEMA,
    server: runningServerId(),
    subject: 'schema',
  });
  expect(searchParams(await crumb.locator('a.help').getAttribute('href'))).toEqual({
    help: 'pg.schema',
    server: runningServerId(),
  });
});

test('Functions > the schema tabs have the functions tab active', async ({ page }) => {
  const detail = await openFunctions(page, '');

  // show_advanced is on in the test configuration, which shows the tabs from the aggregates to the conversions.
  await expect(detail.locator('table.tabs td.tab span.label')).toHaveText([
    'Tables',
    'Views',
    'Sequences',
    'Functions',
    'Full Text Search',
    'Domains',
    'Aggregates',
    'Types',
    'Operators',
    'Op Classes',
    'Conversions',
    'Privileges',
    'Export',
  ]);
  await expect(detail.locator('table.tabs td.tab.active span.label')).toHaveText(['Functions']);
});

test('Functions > the schema crumb leads back to the functions tab', async ({ page }) => {
  const detail = await openFunctions(page, ADD_NUMBERS.sql);

  // The crumb links redirect.php, which opens the schema tab that was used last.
  await detail.locator('div.trail a[title="Schema"]').click();

  await expect.poll(() => pathOf(detail)).toMatch(/^\/redirect\.php\?/);
  await expect(detail.locator('table.tabs td.tab.active span.label')).toHaveText(['Functions']);
  await expect(functionRow(detail, ADD_NUMBERS.name)).toHaveCount(1);
  // The links are the same as on functions.php itself, although redirect.php runs libraries/lib.inc.php first.
  const link = detail.getByRole('link', { name: ADD_NUMBERS.name, exact: true });
  expect(searchParams(await link.getAttribute('href'))).toEqual({
    action: 'properties',
    database: DATABASE,
    function: ADD_NUMBERS.name,
    function_oid: expect.stringMatching(/^\d+$/),
    schema: SCHEMA,
    server: runningServerId(),
    subject: 'function',
  });
});

test('Functions > a function in the list leads to its properties and back', async ({ page }) => {
  const detail = await openFunctions(page, ADD_NUMBERS.sql);

  await detail.getByRole('link', { name: ADD_NUMBERS.name, exact: true }).click();

  await expectPropertiesOfAddNumbers(detail);
  await expect(crumbLabels(detail)).toHaveText([
    'phpPgAdmin',
    RUNNING_SERVER_DESC,
    DATABASE,
    SCHEMA,
    ADD_NUMBERS.name,
  ]);

  await detail.getByRole('link', { name: 'Show all functions', exact: true }).click();

  await expect(functionRow(detail, ADD_NUMBERS.name)).toHaveCount(1);
});

test('Functions > the properties show the attributes of the function', async ({ page }) => {
  const detail = await openFunctions(page, ADD_NUMBERS.sql);
  await detail.getByRole('link', { name: ADD_NUMBERS.name, exact: true }).click();

  await expectPropertiesOfAddNumbers(detail);
  await expect(detail.locator('p.comment')).toHaveText('Adds <two> numbers');
  await expect(detail.getByText('Execution Cost: 50', { exact: true })).toHaveCount(1);
  await expect(detail.getByText('Result Rows: 0', { exact: true })).toHaveCount(1);
  await expectAttributes(detail, ['IMMUTABLE', 'RETURNS NULL ON NULL INPUT', 'SECURITY DEFINER']);
  await expect(detail.getByText(`Owner: ${testUsername()}`, { exact: true })).toHaveCount(1);
  await expect(detail.locator('ul.navlink a')).toHaveText(['Show all functions', 'Alter', 'Drop']);
});

test('Functions > the properties highlight the definition and number its lines', async ({ page }) => {
  const detail = await openFunctions(page, COUNT_TO.sql);
  await detail.getByRole('link', { name: COUNT_TO.name, exact: true }).click();

  const definition = detail.locator('pre').filter({ hasText: 'generate_series' });
  // The text as it is, while toHaveText() would ignore how the lines break and indent. With the line break that it
  // starts with, so that each line is beside its number.
  await expect(definition).toHaveJSProperty(
    'textContent',
    '\nBEGIN\n  -- counts\n  RETURN QUERY SELECT generate_series(1, maximum);\nEND',
  );
  await expect(definition.locator('span.keyword')).toHaveText(['BEGIN', 'RETURN', 'SELECT', 'END']);
  await expect(definition.locator('span.comment')).toHaveText(['-- counts']);
  await expect(detail.locator('pre').filter({ hasText: /^1\s/ })).toHaveJSProperty('textContent', '1\n2\n3\n4\n5');
});

// Functions that PostgreSQL finds in a library or in itself, so they have no definition.
for (const { cells, language, sql, title } of [
  {
    cells: ['$libdir/plpgsql', 'plpgsql_call_handler'],
    language: 'c',
    sql: `CREATE FUNCTION outside() RETURNS language_handler LANGUAGE c AS '$libdir/plpgsql', 'plpgsql_call_handler'`,
    title: ['Object File', 'Link Symbol'],
  },
  {
    cells: ['int4pl'],
    language: 'internal',
    sql: `CREATE FUNCTION outside(integer, integer) RETURNS integer LANGUAGE internal AS 'int4pl'`,
    title: ['Link Symbol'],
  },
]) {
  test(`Functions > the properties show where the code of a function comes from (${language})`, async ({ page }) => {
    const detail = await openFunctions(page, sql);
    await detail.getByRole('link', { name: /^outside \(/ }).click();

    await expect(signatureCells(detail, 'outside').last()).toHaveText(language);
    const headings = detail.locator('tr').filter({ has: detail.getByText('Link Symbol', { exact: true }) });
    await expect(headings.locator('th')).toHaveText(title);
    await expect(linkSymbolCells(detail)).toHaveText(cells);
    await expect(detail.locator('th').filter({ hasText: /^Definition$/ })).toHaveCount(0);
  });
}

test('Functions > the tabs of the properties lead to the privileges of the function', async ({ page }) => {
  const detail = await openFunctions(page, ADD_NUMBERS.sql);
  await detail.getByRole('link', { name: ADD_NUMBERS.name, exact: true }).click();
  await expect(detail.locator('table.tabs span.label')).toHaveText(['Definition', 'Privileges']);

  await detail.locator('table.tabs').getByRole('link', { name: 'Privileges' }).click();

  await expect(detail.getByRole('heading', { name: 'Privileges' })).toHaveCount(1);
  await expect(crumbLabels(detail).last()).toHaveText(ADD_NUMBERS.name);
});

test('Functions > the privileges of a function lead to its properties', async ({ page }) => {
  const detail = await openFunctions(page, ADD_NUMBERS.sql);
  await functionRow(detail, ADD_NUMBERS.name).getByRole('link', { name: 'Privileges', exact: true }).click();
  await expect(detail.getByRole('heading', { name: 'Privileges' })).toHaveCount(1);

  await detail.locator('div.trail a[title="Function"]').click();

  await expectPropertiesOfAddNumbers(detail);
});

test('Functions > a function found by the search leads to its properties', async ({ page }) => {
  const detail = await openFunctions(page, ADD_NUMBERS.sql);
  await detail.goto(`/database.php?${schemaParams({ action: 'find', filter: 'FUNCTION', term: 'add_numbers' })}`);

  await detail.getByRole('link', { name: /^add_numbers/ }).click();

  await expectPropertiesOfAddNumbers(detail);
});

test('Functions > a trigger leads to the properties of its function', async ({ page }) => {
  const detail = await openFunctions(
    page,
    `CREATE TABLE ${NUMBERS_TABLE} (n integer);
      CREATE FUNCTION check_number() RETURNS trigger LANGUAGE plpgsql AS 'BEGIN RETURN NEW; END';
      CREATE TRIGGER check_number BEFORE INSERT ON ${NUMBERS_TABLE} FOR EACH ROW EXECUTE FUNCTION check_number()`,
  );
  await detail.goto(`/triggers.php?${schemaParams({ subject: 'table', table: NUMBERS_TABLE })}`);

  await detail.getByRole('link', { name: 'check_number ()', exact: true }).click();

  await expectProperties(detail);
  await expect(signatureCells(detail, 'check_number')).toHaveText(['check_number', '', 'trigger', 'plpgsql']);
});

test('Functions > tree lists the functions of the schema', async ({ page }) => {
  await openFunctions(page, ADD_NUMBERS.sql);

  // The schema node of the browser tree loads this URL when the Functions node is expanded.
  const response = await page.request.get(`/functions.php?${schemaParams({ action: 'tree', subject: 'schema' })}`);

  expect(response.status()).toBe(200);
  expect(response.headers()['content-type']).toContain('text/xml');

  const [node, ...otherNodes] = (await response.text()).match(/<tree [^>]*>/g) ?? [];
  expect(otherNodes).toHaveLength(0);
  expect(node).toContain(`text="${ADD_NUMBERS.name}"`);
  expect(node).toContain('tooltip="Adds &lt;two&gt; numbers"');
  expect(node).toContain('icon="images/themes/default/Function.png"');

  const action = /action="([^"]*)"/.exec(node)?.[1].replaceAll('&amp;', '&') ?? null;
  expect(searchParams(action)).toEqual({
    action: 'properties',
    database: DATABASE,
    function: ADD_NUMBERS.name,
    function_oid: expect.stringMatching(/^\d+$/),
    schema: SCHEMA,
    server: runningServerId(),
    subject: 'function',
  });
});

test('Functions > tree has a note for a schema without functions', async ({ page }) => {
  await openFunctions(page, '');

  const response = await page.request.get(`/functions.php?${schemaParams({ action: 'tree', subject: 'schema' })}`);

  expect((await response.text()).match(/<tree [^>]*>/g)).toEqual([expect.stringContaining('text="No objects found."')]);
});

test('Functions > a new function is created and listed', async ({ page }) => {
  const detail = await openFunctions(page, '');

  await detail.getByRole('link', { name: 'Create SQL/PL function', exact: true }).click();
  await fillFunctionForm(detail, {
    arguments: 'a integer',
    definition: 'SELECT a + 1',
    name: 'add_one',
    returns: 'integer',
  });
  await detail.getByRole('button', { name: 'Create', exact: true }).click();

  await expect(detail.locator('p.message')).toHaveText('Function created.');
  await expect(functionRow(detail, 'add_one (integer)')).toHaveCount(1);
});

test('Functions > a new function has the returned type, attributes, cost, rows and comment of the form', async ({
  page,
}) => {
  const detail = await openFunctions(page, '');

  await detail.getByRole('link', { name: 'Create SQL/PL function', exact: true }).click();
  await fillFunctionForm(detail, {
    arguments: 'maximum integer',
    comment: 'Counts <up>',
    cost: '5',
    definition: 'SELECT generate_series(1, maximum)',
    name: 'count_up',
    nullInput: 'RETURNS NULL ON NULL INPUT',
    returns: 'SETOF integer',
    rows: '20',
    security: 'SECURITY DEFINER',
    volatility: 'IMMUTABLE',
  });
  await detail.getByRole('button', { name: 'Create', exact: true }).click();
  await expect(detail.locator('p.message')).toHaveText('Function created.');
  await detail.getByRole('link', { name: 'count_up (integer)', exact: true }).click();

  await expect(signatureCells(detail, 'count_up')).toHaveText(['count_up', 'maximum integer', 'SETOF integer', 'sql']);
  await expect(detail.locator('p.comment')).toHaveText('Counts <up>');
  await expect(detail.getByText('Execution Cost: 5', { exact: true })).toHaveCount(1);
  await expect(detail.getByText('Result Rows: 20', { exact: true })).toHaveCount(1);
  await expectAttributes(detail, ['IMMUTABLE', 'RETURNS NULL ON NULL INPUT', 'SECURITY DEFINER']);
});

test('Functions > a new internal function has the link symbol of the form', async ({ page }) => {
  const detail = await openFunctions(page, '');

  await detail.getByRole('link', { name: 'Create internal function', exact: true }).click();
  await fillFunctionForm(detail, {
    arguments: 'value text',
    linkSymbol: 'textlen',
    name: 'text_length',
    returns: 'integer',
  });
  await detail.getByRole('button', { name: 'Create', exact: true }).click();
  await expect(detail.locator('p.message')).toHaveText('Function created.');
  await detail.getByRole('link', { name: 'text_length (text)', exact: true }).click();

  await expect(signatureCells(detail, 'text_length').last()).toHaveText('internal');
  await expect(linkSymbolCells(detail)).toHaveText(['textlen']);
});

test('Functions > a new function has the default values of its arguments and returns a table', async ({ page }) => {
  const detail = await openFunctions(page, '');

  await detail.getByRole('link', { name: 'Create SQL/PL function', exact: true }).click();
  await fillFunctionForm(detail, {
    arguments: 'a integer, b integer DEFAULT 2',
    definition: 'SELECT a + b',
    name: 'add_numbers',
    returns: 'TABLE(total integer)',
  });
  await detail.getByRole('button', { name: 'Create', exact: true }).click();
  await expect(detail.locator('p.message')).toHaveText('Function created.');
  await detail.getByRole('link', { name: 'add_numbers (integer, integer)', exact: true }).click();

  await expect(signatureCells(detail, 'add_numbers')).toHaveText([
    'add_numbers',
    'a integer, b integer DEFAULT 2',
    'TABLE(total integer)',
    'sql',
  ]);
});

test('Functions > a new function in SQL takes a body in standard SQL', async ({ page }) => {
  const detail = await openFunctions(page, '');

  await detail.getByRole('link', { name: 'Create SQL/PL function', exact: true }).click();
  await fillFunctionForm(detail, {
    arguments: 'a integer',
    definition: 'RETURN a + 1',
    name: 'add_one',
    returns: 'integer',
  });
  await detail.getByRole('button', { name: 'Create', exact: true }).click();
  await expect(detail.locator('p.message')).toHaveText('Function created.');
  await detail.getByRole('link', { name: 'add_one (integer)', exact: true }).click();

  // PostgreSQL keeps the body parsed, and writes it back with parentheses, without the statement around it.
  await expect(detail.locator('pre').filter({ hasText: 'RETURN (a + 1)' })).toHaveCount(1);
  await expect(detail.locator('pre').filter({ hasText: 'CREATE OR REPLACE' })).toHaveCount(0);
});

test('Functions > a new C function has the object file and the link symbol of the form', async ({ page }) => {
  const detail = await openFunctions(page, '');

  await detail.getByRole('link', { name: 'Create C function', exact: true }).click();
  await fillFunctionForm(detail, {
    linkSymbol: 'plpgsql_call_handler',
    name: 'outside',
    objectFile: '$libdir/plpgsql',
    returns: 'language_handler',
  });
  await detail.getByRole('button', { name: 'Create', exact: true }).click();
  await expect(detail.locator('p.message')).toHaveText('Function created.');
  await detail.getByRole('link', { name: 'outside ()', exact: true }).click();

  await expect(signatureCells(detail, 'outside').last()).toHaveText('c');
  await expect(linkSymbolCells(detail)).toHaveText(['$libdir/plpgsql', 'plpgsql_call_handler']);
});

test('Functions > a new window function is called with OVER', async ({ page }) => {
  const detail = await openFunctions(page, '');

  await detail.getByRole('link', { name: 'Create internal function', exact: true }).click();
  await fillFunctionForm(detail, { linkSymbol: 'window_row_number', name: 'row_count', returns: 'bigint' });
  await detail.getByRole('checkbox', { name: 'WINDOW', exact: true }).check();
  await detail.getByRole('button', { name: 'Create', exact: true }).click();
  await expect(detail.locator('p.message')).toHaveText('Function created.');

  // PostgreSQL rejects OVER for a function that is not a window function.
  await executeSql(page, `SELECT ${SCHEMA}.row_count() OVER () FROM generate_series(1, 2)`);
});

test('Functions > a new procedure is created and listed', async ({ page }) => {
  const detail = await openFunctions(page, '');

  await detail.getByRole('link', { name: 'Create procedure', exact: true }).click();
  // A procedure returns nothing.
  await expect(detail.locator('input[name="formReturns"]')).toHaveCount(0);
  await fillFunctionForm(detail, {
    arguments: 'a integer, b integer DEFAULT 2',
    comment: 'Does <nothing>',
    definition: 'SELECT a + b',
    name: 'add_numbers',
  });
  await detail.getByRole('button', { name: 'Create', exact: true }).click();

  await expect(detail.locator('p.message')).toHaveText('Procedure created.');
  await expect(functionRow(detail, 'add_numbers (integer, integer)').locator('td.comment_cell')).toHaveText(
    'Does <nothing>',
  );
});

for (const { fields, message } of [
  { fields: { definition: 'SELECT 1', returns: 'integer' }, message: 'You must give a name for your function.' },
  { fields: { name: 'one', returns: 'integer' }, message: 'You must give a definition for your function.' },
  {
    fields: { definition: 'SELECT missing_column', name: 'one', returns: 'integer' },
    message: /^Function creation failed\./,
  },
]) {
  test(`Functions > a function is not created, and the form keeps what was entered (${message})`, async ({
    page,
  }) => {
    const detail = await openFunctions(page, '');

    await detail.getByRole('link', { name: 'Create SQL/PL function', exact: true }).click();
    await fillFunctionForm(detail, { ...fields, arguments: 'a integer' });
    await detail.getByRole('button', { name: 'Create', exact: true }).click();

    await expect(detail.locator('p.message')).toHaveText(message);
    await expect(detail.locator('input[name="formFunction"]')).toHaveValue(fields.name ?? '');
    await expect(detail.locator('textarea[name="formDefinition"]')).toHaveValue(fields.definition ?? '');
    await detail.getByRole('button', { name: 'Cancel', exact: true }).click();
    await expect(detail.getByText('No functions found.', { exact: true })).toHaveCount(1);
  });
}

test('Functions > an altered function shows its new definition', async ({ page }) => {
  const detail = await openFunctions(page, ADD_NUMBERS.sql);

  await functionRow(detail, ADD_NUMBERS.name).getByRole('link', { name: 'Alter', exact: true }).click();
  await expect(detail.locator('textarea[name="formDefinition"]')).toHaveValue('SELECT a + b');
  await fillFunctionForm(detail, { definition: 'SELECT b + a' });
  await detail.getByRole('button', { name: 'Alter', exact: true }).click();

  await expect(detail.locator('p.message')).toHaveText('Function updated.');
  await expectPropertiesOfAddNumbers(detail);
  await expect(detail.locator('pre').filter({ hasText: 'SELECT b + a' })).toHaveCount(1);
});

test('Functions > an altered function has the new name, attributes, cost and comment', async ({ page }) => {
  const detail = await openFunctions(page, ADD_NUMBERS.sql);

  await functionRow(detail, ADD_NUMBERS.name).getByRole('link', { name: 'Alter', exact: true }).click();
  await fillFunctionForm(detail, {
    comment: 'Adds numbers',
    cost: '10',
    name: 'sum_numbers',
    nullInput: 'CALLED ON NULL INPUT',
    security: 'SECURITY INVOKER',
    volatility: 'STABLE',
  });
  await detail.getByRole('button', { name: 'Alter', exact: true }).click();

  await expect(detail.locator('p.message')).toHaveText('Function updated.');
  await expect(signatureCells(detail, 'sum_numbers')).toHaveText([
    'sum_numbers',
    'a integer, b integer',
    'integer',
    'sql',
  ]);
  await expect(detail.locator('p.comment')).toHaveText('Adds numbers');
  await expect(detail.getByText('Execution Cost: 10', { exact: true })).toHaveCount(1);
  await expectAttributes(detail, ['STABLE', 'CALLED ON NULL INPUT', 'SECURITY INVOKER']);
  await detail.getByRole('link', { name: 'Show all functions', exact: true }).click();
  await expect(functionRow(detail, 'sum_numbers (integer, integer)')).toHaveCount(1);
});

test('Functions > a function moved to another schema is listed there', async ({ page }) => {
  const detail = await openFunctions(page, `${ADD_NUMBERS.sql} CREATE SCHEMA "${OTHER_SCHEMA}";`);

  await functionRow(detail, ADD_NUMBERS.name).getByRole('link', { name: 'Alter', exact: true }).click();
  await fillFunctionForm(detail, { schema: OTHER_SCHEMA });
  await detail.getByRole('button', { name: 'Alter', exact: true }).click();

  await expect(detail.locator('p.message')).toHaveText('Function updated.');
  // Whether the page has the escape character of the name depends on the version of libxml2 that PHP uses.
  await expect(crumbLabels(detail).nth(3)).toHaveText(new RegExp(`^\\s*${SCHEMA}_.?other\\sschema\\s*$`));
  await detail.getByRole('link', { name: 'Show all functions', exact: true }).click();
  await expect(functionRow(detail, ADD_NUMBERS.name)).toHaveCount(1);
  expect(searchParams(detail.url())).toMatchObject({ schema: OTHER_SCHEMA });
});

test('Functions > a function is not altered, and the form keeps what was entered', async ({ page }) => {
  const detail = await openFunctions(page, ADD_NUMBERS.sql);

  await functionRow(detail, ADD_NUMBERS.name).getByRole('link', { name: 'Alter', exact: true }).click();
  await fillFunctionForm(detail, { definition: 'SELECT missing_column', name: 'sum_numbers' });
  await detail.getByRole('button', { name: 'Alter', exact: true }).click();

  await expect(detail.locator('p.message')).toHaveText(/^Function update failed\./);
  await expect(detail.locator('input[name="formFunction"]')).toHaveValue('sum_numbers');
  await expect(detail.locator('textarea[name="formDefinition"]')).toHaveValue('SELECT missing_column');
  await detail.getByRole('button', { name: 'Cancel', exact: true }).click();
  await expect(functionRow(detail, ADD_NUMBERS.name)).toHaveCount(1);
});

test('Functions > a function that changed after the form was opened is not altered', async ({ page }) => {
  const detail = await openFunctions(page, ADD_NUMBERS.sql);

  await functionRow(detail, ADD_NUMBERS.name).getByRole('link', { name: 'Alter', exact: true }).click();
  await fillFunctionForm(detail, { comment: 'Adds numbers' });
  await executeSql(
    page,
    `CREATE OR REPLACE FUNCTION ${SCHEMA}.add_numbers(a integer, b integer) RETURNS integer
      LANGUAGE sql AS 'SELECT b + a'`,
  );
  await detail.getByRole('button', { name: 'Alter', exact: true }).click();

  await expect(detail.locator('p.message')).toHaveText(
    'Function update failed. - It was changed after this form was opened.' +
      ' Open the form again to see its current values.',
  );
  await expect(detail.locator('textarea[name="formComment"]')).toHaveValue('Adds numbers');
  await expectStoredTexts(page, 'SELECT b + a', 'Adds <two> numbers');
});

test('Functions > an altered function keeps the default values of its arguments and returns a table', async ({
  page,
}) => {
  const detail = await openFunctions(
    page,
    `CREATE FUNCTION add_numbers(a integer, b integer DEFAULT 2) RETURNS TABLE(total integer)
      LANGUAGE sql AS 'SELECT a + b';`,
  );

  await functionRow(detail, ADD_NUMBERS.name).getByRole('link', { name: 'Alter', exact: true }).click();
  await fillFunctionForm(detail, { definition: 'SELECT b + a' });
  await detail.getByRole('button', { name: 'Alter', exact: true }).click();

  await expect(detail.locator('p.message')).toHaveText('Function updated.');
  await expect(signatureCells(detail, 'add_numbers')).toHaveText([
    'add_numbers',
    'a integer, b integer DEFAULT 2',
    'TABLE(total integer)',
    'sql',
  ]);
  await expect(detail.locator('pre').filter({ hasText: 'SELECT b + a' })).toHaveCount(1);
});

test('Functions > an altered function keeps what the form does not show', async ({ page }) => {
  const detail = await openFunctions(
    page,
    `CREATE FUNCTION add_numbers(a integer, b integer) RETURNS integer
      LANGUAGE sql PARALLEL SAFE SET search_path = pg_catalog AS 'SELECT a + b';`,
  );

  await functionRow(detail, ADD_NUMBERS.name).getByRole('link', { name: 'Alter', exact: true }).click();
  await fillFunctionForm(detail, { definition: 'SELECT b + a' });
  await detail.getByRole('button', { name: 'Alter', exact: true }).click();
  await expect(detail.locator('p.message')).toHaveText('Function updated.');

  // The properties show neither PARALLEL nor SET. The SQL fails unless the function still has them.
  await executeSql(
    page,
    `DO $$ BEGIN
      IF NOT EXISTS (SELECT FROM pg_catalog.pg_proc WHERE pronamespace = '${SCHEMA}'::regnamespace
          AND proname = 'add_numbers' AND proparallel = 's' AND proconfig = '{search_path=pg_catalog}') THEN
        RAISE EXCEPTION 'add_numbers lost PARALLEL SAFE or its setting';
      END IF;
    END $$`,
  );
});

test('Functions > an altered function keeps the control characters of its definition and comment', async ({ page }) => {
  const detail = await openFunctions(
    page,
    `CREATE FUNCTION add_numbers(a integer, b integer) RETURNS integer
      LANGUAGE sql AS E'SELECT a /* \\x1B[1m \\x0B \\u0092 */\\f+ b';
    COMMENT ON FUNCTION add_numbers(integer, integer) IS E'Adds \\x1B[1mtwo\\f \\u0092numbers';`,
  );

  await functionRow(detail, ADD_NUMBERS.name).getByRole('link', { name: 'Alter', exact: true }).click();
  await fillFunctionForm(detail, { cost: '10' });
  await detail.getByRole('button', { name: 'Alter', exact: true }).click();
  await expect(detail.locator('p.message')).toHaveText('Function updated.');

  // The properties do not show the control characters. The SQL fails unless the function still has them.
  await executeSql(
    page,
    `DO $$ BEGIN
      IF NOT EXISTS (SELECT FROM pg_catalog.pg_proc WHERE pronamespace = '${SCHEMA}'::regnamespace
          AND proname = 'add_numbers' AND procost = 10
          AND prosrc = E'SELECT a /* \\x1B[1m \\x0B \\u0092 */\\f+ b'
          AND pg_catalog.obj_description(oid, 'pg_proc') = E'Adds \\x1B[1mtwo\\f \\u0092numbers') THEN
        RAISE EXCEPTION 'add_numbers lost control characters';
      END IF;
    END $$`,
  );
});

test('Functions > an altered function keeps the control characters of its name', async ({ page }) => {
  const detail = await openFunctions(
    page,
    'CREATE FUNCTION U&"add\\001B_\\0092\\000Aone"(a integer) RETURNS integer LANGUAGE sql AS $$SELECT a + 1$$;',
  );

  // The only function of the list. Whether the page has the escape character of its name depends on the version of
  // libxml2 that PHP uses.
  await detail.getByRole('link', { name: 'Alter', exact: true }).click();
  // The field cannot have the line break.
  await expect(detail.locator('input[name="formFunction"]')).toHaveValue(/^add.?_\u0092one$/);
  await fillFunctionForm(detail, { cost: '10' });
  await detail.getByRole('button', { name: 'Alter', exact: true }).click();
  await expect(detail.locator('p.message')).toHaveText('Function updated.');

  // The SQL fails unless the function still has them.
  await executeSql(
    page,
    `DO $$ BEGIN
      IF NOT EXISTS (SELECT FROM pg_catalog.pg_proc WHERE pronamespace = '${SCHEMA}'::regnamespace
          AND proname = E'add\\x1B_\\u0092\\none' AND procost = 10) THEN
        RAISE EXCEPTION 'The function lost the control characters of its name';
      END IF;
    END $$`,
  );
});

test('Functions > the definition and the comment of a function keep line feeds as line breaks', async ({ page }) => {
  const detail = await openFunctions(page, '');

  await detail.getByRole('link', { name: 'Create SQL/PL function', exact: true }).click();
  await fillFunctionForm(detail, {
    arguments: 'a integer, b integer',
    comment: 'Adds\ntwo numbers',
    definition: 'SELECT a\n  + b',
    name: 'add_numbers',
    returns: 'integer',
  });
  await detail.getByRole('button', { name: 'Create', exact: true }).click();
  await expect(detail.locator('p.message')).toHaveText('Function created.');
  await expectStoredTexts(page, 'SELECT a\\n  + b', 'Adds\\ntwo numbers');

  await functionRow(detail, ADD_NUMBERS.name).getByRole('link', { name: 'Alter', exact: true }).click();
  await fillFunctionForm(detail, { comment: 'Adds\nboth numbers', definition: 'SELECT b\n  + a' });
  await detail.getByRole('button', { name: 'Alter', exact: true }).click();
  await expect(detail.locator('p.message')).toHaveText('Function updated.');
  await expectStoredTexts(page, 'SELECT b\\n  + a', 'Adds\\nboth numbers');
});

test('Functions > an altered window function is still called with OVER', async ({ page }) => {
  const detail = await openFunctions(
    page,
    `CREATE FUNCTION row_count() RETURNS bigint LANGUAGE internal WINDOW AS 'window_row_number';`,
  );

  await functionRow(detail, 'row_count ()').getByRole('link', { name: 'Alter', exact: true }).click();
  // PostgreSQL cannot change whether a function is a window function.
  await expect(detail.getByRole('checkbox', { name: 'WINDOW', exact: true })).toHaveCount(0);
  await fillFunctionForm(detail, { linkSymbol: 'window_rank' });
  await detail.getByRole('button', { name: 'Alter', exact: true }).click();

  await expect(detail.locator('p.message')).toHaveText('Function updated.');
  await expect(linkSymbolCells(detail)).toHaveText(['window_rank']);
  // PostgreSQL rejects OVER for a function that is not a window function.
  await executeSql(page, `SELECT ${SCHEMA}.row_count() OVER () FROM generate_series(1, 2)`);
});

test('Functions > an altered function in SQL takes a body in standard SQL', async ({ page }) => {
  const detail = await openFunctions(
    page,
    'CREATE FUNCTION add_one(a integer) RETURNS integer LANGUAGE sql RETURN a + 1;',
  );

  await functionRow(detail, 'add_one (integer)').getByRole('link', { name: 'Alter', exact: true }).click();
  // PostgreSQL keeps the body parsed, and writes it back with parentheses.
  await expect(detail.locator('textarea[name="formDefinition"]')).toHaveValue('RETURN (a + 1)');
  await fillFunctionForm(detail, { definition: 'RETURN a + 2' });
  await detail.getByRole('button', { name: 'Alter', exact: true }).click();

  await expect(detail.locator('p.message')).toHaveText('Function updated.');
  await expect(detail.locator('pre').filter({ hasText: 'RETURN (a + 2)' })).toHaveCount(1);
});

test('Functions > an altered procedure has the new name and security', async ({ page }) => {
  const detail = await openFunctions(page, `CREATE PROCEDURE do_nothing(a integer) LANGUAGE sql AS 'SELECT a';`);

  await functionRow(detail, 'do_nothing (integer)').getByRole('link', { name: 'Alter', exact: true }).click();
  // A procedure returns nothing, and has no attributes but the security.
  await expect(detail.locator('select[name="formVolatility"]')).toHaveCount(0);
  await fillFunctionForm(detail, { name: 'still_nothing', security: 'SECURITY DEFINER' });
  await detail.getByRole('button', { name: 'Alter', exact: true }).click();

  await expect(detail.locator('p.message')).toHaveText('Procedure updated.');
  await expect(signatureCells(detail, 'still_nothing')).toHaveText(['still_nothing', 'IN a integer', '', 'sql']);
  await expectAttributes(detail, ['VOLATILE', 'CALLED ON NULL INPUT', 'SECURITY DEFINER']);
});

for (const link of ['Create SQL/PL function', 'Create procedure', 'Alter']) {
  test(`Functions > Cancel leads back to the list (${link})`, async ({ page }) => {
    const detail = await openFunctions(page, ADD_NUMBERS.sql);

    await detail.getByRole('link', { name: link, exact: true }).click();
    await detail.getByRole('button', { name: 'Cancel', exact: true }).click();

    await expect(functionRow(detail, ADD_NUMBERS.name)).toHaveCount(1);
    await expect(detail.locator('p.message')).toHaveCount(0);
  });
}

for (const link of ['Create SQL/PL function', 'Alter']) {
  test(`Functions > Cancel leads back to the list with a cost that is no valid number (${link})`, async ({ page }) => {
    const detail = await openFunctions(page, ADD_NUMBERS.sql);

    await detail.getByRole('link', { name: link, exact: true }).click();
    await detail.locator('input[name="formCost"]').fill('-1');
    await detail.getByRole('button', { name: 'Cancel', exact: true }).click();

    await expect(functionRow(detail, ADD_NUMBERS.name)).toHaveCount(1);
  });
}
