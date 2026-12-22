import { test, expect, type Frame } from '@playwright/test';
import { RUNNING_SERVER_DESC, pathOf, runningServerId, testUsername } from './support/environment';
import {
  ADD_NUMBERS,
  COUNT_TO,
  DATABASE,
  SCHEMA,
  dropSchema,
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

async function expectPropertiesOfAddNumbers(detail: Frame): Promise<void> {
  await expectProperties(detail);
  await expect(signatureCells(detail, 'add_numbers')).toHaveText([
    'add_numbers',
    'a integer, b integer',
    'integer',
    'sql',
  ]);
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
  await expect(detail.getByText(/^\s*IMMUTABLE\s*RETURNS NULL ON NULL INPUT\s*SECURITY DEFINER\s*$/)).toHaveCount(1);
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
    await expect(headings.locator('xpath=following-sibling::tr[1]').locator('td')).toHaveText(cells);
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
  await detail.locator('input[name="formFunction"]').fill('add_one');
  await detail.locator('select[name="formReturns"]').selectOption('integer');
  await detail.locator('input[name="formArgName[]"]').fill('a');
  await detail.locator('select[name="formArgType[]"]').selectOption('integer');
  await detail.locator('textarea[name="formDefinition"]').fill('SELECT a + 1');
  await detail.getByRole('button', { name: 'Create', exact: true }).click();

  await expect(detail.locator('p.message')).toHaveText('Function created.');
  await expect(functionRow(detail, 'add_one (integer)')).toHaveCount(1);
});

test('Functions > an altered function shows its new definition', async ({ page }) => {
  const detail = await openFunctions(page, ADD_NUMBERS.sql);

  await functionRow(detail, ADD_NUMBERS.name).getByRole('link', { name: 'Alter', exact: true }).click();
  const definition = detail.locator('textarea[name="formDefinition"]');
  await expect(definition).toHaveValue('SELECT a + b');
  await definition.fill('SELECT b + a');
  await detail.getByRole('button', { name: 'Alter', exact: true }).click();

  await expect(detail.locator('p.message')).toHaveText('Function updated.');
  await expectPropertiesOfAddNumbers(detail);
  await expect(detail.locator('pre').filter({ hasText: 'SELECT b + a' })).toHaveCount(1);
});

for (const link of ['Create SQL/PL function', 'Alter']) {
  test(`Functions > Cancel leads back to the list (${link})`, async ({ page }) => {
    const detail = await openFunctions(page, ADD_NUMBERS.sql);

    await detail.getByRole('link', { name: link, exact: true }).click();
    await detail.getByRole('button', { name: 'Cancel', exact: true }).click();

    await expect(functionRow(detail, ADD_NUMBERS.name)).toHaveCount(1);
    await expect(detail.locator('p.message')).toHaveCount(0);
  });
}
