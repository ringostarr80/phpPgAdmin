import { test, expect, type Frame } from '@playwright/test';
import { ADD_NUMBERS, COUNT_TO, dropSchema, functionRow, openFunctions } from './support/functions';

/** A view that PostgreSQL only drops together with the function, as it needs it. */
const VIEW_OF_ADD_NUMBERS = 'CREATE VIEW three AS SELECT add_numbers(1, 2) AS three;';

/** Opens the page that asks whether to drop the function. */
async function askToDrop(detail: Frame, name: string): Promise<void> {
  await functionRow(detail, name).getByRole('link', { name: 'Drop', exact: true }).click();

  await expect(questions(detail)).toHaveText([`Are you sure you want to drop the function "${name}"?`]);
}

function questions(detail: Frame) {
  return detail.getByText(/^Are you sure you want to drop the function /);
}

async function dropCheckedFunctions(detail: Frame): Promise<void> {
  await detail.locator('select[name="action"]').selectOption({ label: 'Drop' });
  await detail.getByRole('button', { name: 'Execute', exact: true }).click();
}

test.afterEach(async ({ page }) => {
  await dropSchema(page);
});

test('Drop Function > the function is dropped after the confirmation', async ({ page }) => {
  const detail = await openFunctions(page, ADD_NUMBERS.sql + COUNT_TO.sql);

  await askToDrop(detail, ADD_NUMBERS.name);
  await detail.getByRole('button', { name: 'Drop', exact: true }).click();

  await expect(detail.locator('p.message')).toHaveText('Function dropped.');
  await expect(functionRow(detail, ADD_NUMBERS.name)).toHaveCount(0);
  await expect(functionRow(detail, COUNT_TO.name)).toHaveCount(1);
});

test('Drop Function > a function is dropped from its properties', async ({ page }) => {
  const detail = await openFunctions(page, ADD_NUMBERS.sql);
  await detail.getByRole('link', { name: ADD_NUMBERS.name, exact: true }).click();

  await detail.locator('ul.navlink').getByRole('link', { name: 'Drop', exact: true }).click();
  await expect(questions(detail)).toHaveText([`Are you sure you want to drop the function "${ADD_NUMBERS.name}"?`]);
  await detail.getByRole('button', { name: 'Drop', exact: true }).click();

  await expect(detail.locator('p.message')).toHaveText('Function dropped.');
  await expect(functionRow(detail, ADD_NUMBERS.name)).toHaveCount(0);
});

test('Drop Function > a procedure is dropped like a function', async ({ page }) => {
  const name = 'refresh (integer)';
  const detail = await openFunctions(page, `CREATE PROCEDURE refresh(a integer) LANGUAGE sql AS 'SELECT 1'`);

  await askToDrop(detail, name);
  await detail.getByRole('button', { name: 'Drop', exact: true }).click();

  await expect(detail.locator('p.message')).toHaveText('Function dropped.');
  await expect(functionRow(detail, name)).toHaveCount(0);
});

test('Drop Function > Cancel leads back to the list without dropping the function', async ({ page }) => {
  const detail = await openFunctions(page, ADD_NUMBERS.sql);

  await askToDrop(detail, ADD_NUMBERS.name);
  await detail.getByRole('link', { name: 'Cancel', exact: true }).click();

  await expect(functionRow(detail, ADD_NUMBERS.name)).toHaveCount(1);
  await expect(detail.locator('p.message')).toHaveCount(0);
});

test('Drop Function > the functions checked in the list are dropped after the confirmation', async ({ page }) => {
  const names = [ADD_NUMBERS.name, COUNT_TO.name];
  const detail = await openFunctions(page, ADD_NUMBERS.sql + COUNT_TO.sql);

  for (const name of names) {
    await functionRow(detail, name).getByRole('checkbox').check();
  }

  await dropCheckedFunctions(detail);
  await expect(questions(detail)).toHaveText(
    names.map((name) => `Are you sure you want to drop the function "${name}"?`),
  );
  await detail.getByRole('button', { name: 'Drop', exact: true }).click();

  for (const name of names) {
    await expect(detail.locator('p.message')).toContainText(`${name}: Function dropped.`);
  }

  await expect(detail.getByText('No functions found.', { exact: true })).toHaveCount(1);
});

test('Drop Function > without a checked function the list asks for one', async ({ page }) => {
  const detail = await openFunctions(page, ADD_NUMBERS.sql);

  await dropCheckedFunctions(detail);

  await expect(detail.locator('p.message')).toHaveText('You must specify at least one function to drop.');
  await expect(functionRow(detail, ADD_NUMBERS.name)).toHaveCount(1);
});

test('Drop Function > a function that a view needs stays without CASCADE', async ({ page }) => {
  const detail = await openFunctions(page, ADD_NUMBERS.sql + VIEW_OF_ADD_NUMBERS);

  await askToDrop(detail, ADD_NUMBERS.name);
  await detail.getByRole('button', { name: 'Drop', exact: true }).click();

  // With the error of PostgreSQL, whose text is in the language of the server.
  await expect(detail.locator('p.message')).toHaveText(/^Function drop failed\. - SQLSTATE\[2BP01\]: .*\bthree\b/s);
  await expect(functionRow(detail, ADD_NUMBERS.name)).toHaveCount(1);
});

test('Drop Function > CASCADE drops a function together with the view that needs it', async ({ page }) => {
  const detail = await openFunctions(page, ADD_NUMBERS.sql + VIEW_OF_ADD_NUMBERS);

  await askToDrop(detail, ADD_NUMBERS.name);
  await detail.getByLabel('CASCADE', { exact: true }).check();
  await detail.getByRole('button', { name: 'Drop', exact: true }).click();

  await expect(detail.locator('p.message')).toHaveText('Function dropped.');
  await expect(functionRow(detail, ADD_NUMBERS.name)).toHaveCount(0);
});
