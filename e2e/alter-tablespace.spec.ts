import { test, expect } from '@playwright/test';
import { login, openInDetailFrame, pathOf, runningServerId } from './support/environment';

// Every database cluster has it, so the tests do not need to create a tablespace, which needs an empty directory on
// the database server.
const TABLESPACE = 'pg_default';

const COMMENT_FIELD = '#formComment';
const NAME_FIELD = '#formSpcname';

function alterTablespaceUrl(): string {
  return `alter_tablespace.php?${new URLSearchParams({ server: runningServerId(), tablespace: TABLESPACE })}`;
}

test('Alter Tablespace > posting the form runs no create first', async ({ page }) => {
  await login(page);
  const detail = await openInDetailFrame(page, alterTablespaceUrl());

  // A blank name passes the required check of the browser. Neither the create nor the alter handling reaches the
  // database with it, so pg_default stays as it is, but each of them answers with its own message.
  await detail.locator(NAME_FIELD).fill(' ');
  await detail.locator('input[name="alter"]').click();

  await expect(detail.locator('p.message')).toHaveText('Tablespace alteration failed.');
  // The alter page shows its form again, with the loaded name, as a tablespace needs one.
  await expect(detail.locator(NAME_FIELD)).toHaveValue(TABLESPACE);
});

test('Alter Tablespace > the form keeps the line break the entered comment starts with', async ({ page }) => {
  await login(page);
  const detail = await openInDetailFrame(page, alterTablespaceUrl());

  // A blank name lets the alter fail before it reaches the database, and the page shows the entered comment again.
  await detail.locator(NAME_FIELD).fill(' ');
  await detail.locator(COMMENT_FIELD).fill('\nEntered comment');
  await detail.locator('input[name="alter"]').click();

  await expect(detail.locator('p.message')).toHaveText('Tablespace alteration failed.');
  await expect(detail.locator(COMMENT_FIELD)).toHaveValue('\nEntered comment');
});

test('Alter Tablespace > Cancel leads back to the tablespaces without a message', async ({ page }) => {
  await login(page);
  const detail = await openInDetailFrame(page, alterTablespaceUrl());

  // A blank name keeps pg_default as it is, even if the form were carried out as an alter.
  await detail.locator(NAME_FIELD).fill(' ');
  await detail.locator(COMMENT_FIELD).fill('Entered comment');
  await detail.locator('input[name="cancel"]').click();

  await expect.poll(() => pathOf(detail)).toMatch(/^\/tablespaces\.php\?/);
  await expect(detail.locator('p.message')).toHaveCount(0);
});
