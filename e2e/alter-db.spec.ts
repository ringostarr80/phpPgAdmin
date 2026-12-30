import { test, expect, type Frame, type Page } from '@playwright/test';
import { login, openInDetailFrame, pathOf, runningServerId } from './support/environment';

/** With an escape character, which a field loses, and a line break, which a browser removes from a text field. */
const DATABASE = 'ppa_e2e_\x1Balter\ndatabase';
const RENAMED_DATABASE = 'ppa_e2e_renamed_database';

const COMMENT_FIELD = '#dbcomment';
const NAME_FIELD = '#newname';

function serverParams(params: Record<string, string> = {}): string {
  return new URLSearchParams({ server: runningServerId(), ...params }).toString();
}

function openAlterDb(page: Page, database: string): Promise<Frame> {
  return openInDetailFrame(page, `alter_db.php?${serverParams({ database })}`);
}

async function dropDatabases(page: Page): Promise<void> {
  for (const database of [DATABASE, RENAMED_DATABASE]) {
    await page.request.post(`/drop_db.php?${serverParams({ database })}`);
  }
}

/** Sends the form, and waits for the list of the databases, to which a successful alter leads. */
async function alter(detail: Frame): Promise<void> {
  await detail.getByRole('button', { name: 'Alter' }).click();
  await expect.poll(() => pathOf(detail)).toMatch(/^\/all_db\.php\?/);
}

test.beforeEach(async ({ page }) => {
  await login(page);
  // Removes what an aborted run left behind.
  await dropDatabases(page);
  await page.request.post(`/create_db.php?${serverParams()}`, { form: { formName: DATABASE } });
});

test.afterEach(async ({ page }) => {
  await dropDatabases(page);
});

test('Alter Database > a new comment does not rename the database', async ({ page }) => {
  const detail = await openAlterDb(page, DATABASE);
  await detail.locator(COMMENT_FIELD).fill('Entered comment');
  await alter(detail);

  // Only a database that still has the name shows the comment.
  const altered = await openAlterDb(page, DATABASE);
  await expect(altered.locator(COMMENT_FIELD)).toHaveValue('Entered comment');
});

test('Alter Database > an edited name renames the database', async ({ page }) => {
  const detail = await openAlterDb(page, DATABASE);
  await detail.locator(COMMENT_FIELD).fill('Entered comment');
  await detail.locator(NAME_FIELD).fill(RENAMED_DATABASE);
  await alter(detail);

  const renamed = await openAlterDb(page, RENAMED_DATABASE);
  await expect(renamed.locator(COMMENT_FIELD)).toHaveValue('Entered comment');
});
