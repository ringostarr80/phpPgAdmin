import { test, expect, type Frame, type Page } from '@playwright/test';
import { login, openInDetailFrame, pathOf, runningServerId } from './support/environment';
import { executeSql } from './support/functions';

/** With an escape character, which a field loses, and a line break, which a browser removes from a text field. */
const DATABASE = 'ppa_e2e_\x1Balter\ndatabase';
const RENAMED_DATABASE = 'ppa_e2e_renamed_database';
/** With a line break as well, which a browser posts as CRLF from a select. */
const OWNER = 'ppa_e2e_\x1Bdatabase\nowner';

const COMMENT_FIELD = '#dbcomment';
const NAME_FIELD = '#newname';
const OWNER_FIELD = '#owner';

function serverParams(params: Record<string, string> = {}): string {
  return new URLSearchParams({ server: runningServerId(), ...params }).toString();
}

function openAlterDb(page: Page, database: string): Promise<Frame> {
  return openInDetailFrame(page, `alter_db.php?${serverParams({ database })}`);
}

/** The databases before the owner, as PostgreSQL refuses to drop a role that owns one. */
async function dropDatabasesAndOwner(page: Page): Promise<void> {
  for (const database of [DATABASE, RENAMED_DATABASE]) {
    await page.request.post(`/drop_db.php?${serverParams({ database })}`);
  }

  await page.request.post(`/drop_role.php?${serverParams({ rolename: OWNER })}`);
}

/** Sends the form, and waits for the list of the databases, to which a successful alter leads. */
async function alter(detail: Frame): Promise<void> {
  await detail.getByRole('button', { name: 'Alter' }).click();
  await expect.poll(() => pathOf(detail)).toMatch(/^\/all_db\.php\?/);
}

test.beforeEach(async ({ page }) => {
  await login(page);
  // Removes what an aborted run left behind.
  await dropDatabasesAndOwner(page);
  await page.request.post(`/create_db.php?${serverParams()}`, { form: { formName: DATABASE } });
});

test.afterEach(async ({ page }) => {
  await dropDatabasesAndOwner(page);
});

test('Alter Database > a new comment does not rename the database', async ({ page }) => {
  const detail = await openAlterDb(page, DATABASE);
  await detail.locator(COMMENT_FIELD).fill('Entered comment');
  await alter(detail);

  // Only a database that still has the name shows the comment.
  const altered = await openAlterDb(page, DATABASE);
  await expect(altered.locator(COMMENT_FIELD)).toHaveValue('Entered comment');
});

test('Alter Database > a new comment keeps line feeds as line breaks', async ({ page }) => {
  const detail = await openAlterDb(page, DATABASE);
  await detail.locator(COMMENT_FIELD).fill('Entered\ncomment');
  await alter(detail);

  // The browser posts the line breaks of a textarea as CRLF, which the page does not show.
  await executeSql(
    page,
    `DO $$ BEGIN
      IF NOT EXISTS (SELECT FROM pg_catalog.pg_database WHERE datname = E'ppa_e2e_\\x1Balter\\ndatabase'
          AND pg_catalog.shobj_description(oid, 'pg_database') = E'Entered\\ncomment') THEN
        RAISE EXCEPTION 'The database has another comment';
      END IF;
    END $$`,
  );
});

test('Alter Database > a new comment keeps the owner', async ({ page }) => {
  // The values of the options are encoded, so they have all characters of the names.
  const owner = encodeURIComponent(OWNER);
  await page.request.post(`/create_role.php?${serverParams()}`, { form: { formConnLimit: '-1', name: OWNER } });

  const detail = await openAlterDb(page, DATABASE);
  await detail.locator(OWNER_FIELD).selectOption(owner);
  await alter(detail);

  const owned = await openAlterDb(page, DATABASE);
  await expect(owned.locator(OWNER_FIELD)).toHaveValue(owner);
  await owned.locator(COMMENT_FIELD).fill('Entered comment');
  await alter(owned);

  const altered = await openAlterDb(page, DATABASE);
  await expect(altered.locator(COMMENT_FIELD)).toHaveValue('Entered comment');
  await expect(altered.locator(OWNER_FIELD)).toHaveValue(owner);
});

test('Alter Database > an edited name renames the database', async ({ page }) => {
  const detail = await openAlterDb(page, DATABASE);
  await detail.locator(COMMENT_FIELD).fill('Entered comment');
  await detail.locator(NAME_FIELD).fill(RENAMED_DATABASE);
  await alter(detail);

  const renamed = await openAlterDb(page, RENAMED_DATABASE);
  await expect(renamed.locator(COMMENT_FIELD)).toHaveValue('Entered comment');
});
