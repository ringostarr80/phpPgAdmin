import { test, expect, type Page } from '@playwright/test';
import {
  RUNNING_SERVER_DESC,
  browserTreeRow,
  expandBrowserTreeRow,
  login,
  runningServerId,
} from './support/environment';
import { executeSql } from './support/functions';

/** With an escape character, which XML does not allow. */
const DATABASE = 'ppa_e2e_\x1Btree_database';
const SHOWN_DATABASE = 'ppa_e2e_\uFFFDtree_database';

function serverParams(params: Record<string, string> = {}): string {
  return new URLSearchParams({ server: runningServerId(), ...params }).toString();
}

async function dropDatabase(page: Page): Promise<void> {
  await page.request.post(`/drop_db.php?${serverParams({ database: DATABASE })}`);
}

test.beforeEach(async ({ page }) => {
  await login(page);
  // Removes what an aborted run left behind.
  await dropDatabase(page);
  await page.request.post(`/create_db.php?${serverParams()}`, { form: { formName: DATABASE } });
});

test.afterEach(async ({ page }) => {
  await dropDatabase(page);
});

test('Browser tree > shows all databases when XML does not allow a name and a comment', async ({ page }) => {
  // With a noncharacter, which XML does not allow either.
  await executeSql(page, `COMMENT ON DATABASE "${DATABASE}" IS 'Tree \uFFFEcomment'`);

  // The tree from before has no node for the new database.
  await page.goto('/');
  await expandBrowserTreeRow(page, RUNNING_SERVER_DESC);

  await expect(browserTreeRow(page, 'postgres')).toBeVisible();
  const link = browserTreeRow(page, SHOWN_DATABASE).locator('a.webfx-tree-item-label');
  await expect(link).toHaveAttribute('title', 'Tree \uFFFDcomment');
  // The link leads to the database, so it keeps the exact name.
  await expect(link).toHaveAttribute(
    'href',
    `redirect.php?${new URLSearchParams({ database: DATABASE, server: runningServerId(), subject: 'database' })}`,
  );
});
