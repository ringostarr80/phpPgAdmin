import { test, expect } from '@playwright/test';
import { login, openInDetailFrame, runningServerId } from './support/environment';

const COMMENT_FIELD = '#db-comment';
const NAME_FIELD = '#db-name';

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
