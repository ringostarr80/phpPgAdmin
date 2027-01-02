import { test, expect, type Page } from '@playwright/test';
import { login, openInDetailFrame, pathOf, runningServerId } from './support/environment';
import { executeSql } from './support/functions';

const CREATED_DATABASE = 'ppa_e2e_created_database';
/** With an escape character, which an attribute loses, and a line break, which a browser posts as CRLF from a select. */
const TEMPLATE = 'ppa_e2e_\x1Btemplate\n100%25+database';

const COMMENT_FIELD = '#db-comment';
const NAME_FIELD = '#db-name';
const TEMPLATE_FIELD = '#db-template';

function serverParams(params: Record<string, string> = {}): string {
  return new URLSearchParams({ server: runningServerId(), ...params }).toString();
}

async function dropDatabases(page: Page): Promise<void> {
  for (const database of [CREATED_DATABASE, TEMPLATE]) {
    await page.request.post(`/drop_db.php?${serverParams({ database })}`);
  }
}

test('Create Database > the form keeps the line break the entered comment starts with', async ({ page }) => {
  await login(page);
  const detail = await openInDetailFrame(page, `create_db.php?${new URLSearchParams({ server: runningServerId() })}`);

  // Without a name the create fails before it reaches the database, and the page shows the entered comment again.
  await detail.locator(COMMENT_FIELD).fill('\nEntered comment');
  await detail.locator('input[type="submit"]').click();

  await expect(detail.locator('p.message')).toHaveText('You must give a name for your database.');
  await expect(detail.locator(COMMENT_FIELD)).toHaveValue('\nEntered comment');
});

test('Create Database > a create that PostgreSQL rejects shows its error and keeps the entered name', async ({ page }) => {
  await login(page);
  const detail = await openInDetailFrame(page, `create_db.php?${new URLSearchParams({ server: runningServerId() })}`);

  // initdb creates this database in every cluster, so PostgreSQL does not create another one with its name.
  await detail.locator(NAME_FIELD).fill('postgres');
  await detail.locator('input[type="submit"]').click();

  await expect(detail.locator('p.message')).toHaveText('Database creation failed.');
  // The error names the database in every language.
  await expect(detail.locator('pre.error')).toContainText('postgres');
  await expect(detail.locator(NAME_FIELD)).toHaveValue('postgres');
});

test.describe('with a template of its own', () => {
  test.beforeEach(async ({ page }) => {
    await login(page);
    // Removes what an aborted run left behind.
    await dropDatabases(page);
    await page.request.post(`/create_db.php?${serverParams()}`, { form: { formName: TEMPLATE } });
    await executeSql(page, 'CREATE SCHEMA ppa_e2e_of_the_template', TEMPLATE);
  });

  test.afterEach(async ({ page }) => {
    await dropDatabases(page);
  });

  test('Create Database > the new database is a copy of exactly the chosen template', async ({ page }) => {
    const detail = await openInDetailFrame(page, `create_db.php?${serverParams()}`);

    await detail.locator(NAME_FIELD).fill(CREATED_DATABASE);
    // The values of the options are encoded, so they have all characters of the names.
    await detail.locator(TEMPLATE_FIELD).selectOption(encodeURIComponent(TEMPLATE));
    await detail.locator('input[type="submit"]').click();
    await expect.poll(() => pathOf(detail)).toMatch(/^\/all_db\.php\?/);

    // Only a copy of the template has its schema, so dropping it fails in any other database.
    await executeSql(page, 'DROP SCHEMA ppa_e2e_of_the_template', CREATED_DATABASE);
  });
});
