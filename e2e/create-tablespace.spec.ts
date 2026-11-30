import { test, expect } from '@playwright/test';
import { login, openInDetailFrame, pathOf, runningServerId } from './support/environment';

const TABLESPACE = 'ppa_e2e_cancelled_tablespace';

function serverParams(): string {
  return new URLSearchParams({ server: runningServerId() }).toString();
}

test('Create Tablespace > Cancel leads back to the tablespaces without creating one', async ({ page }) => {
  await login(page);
  const detail = await openInDetailFrame(page, `create_tablespace.php?${serverParams()}`);
  await detail.locator('#formSpcname').fill(TABLESPACE);
  // The directory does not exist on the database server, so even a create that is carried out leaves no tablespace.
  await detail.locator('#formLoc').fill('/ppa_e2e_missing/tablespace');
  await detail.locator('input[name="cancel"]').click();

  await expect.poll(() => pathOf(detail)).toMatch(/^\/tablespaces\.php\?/);
  await expect(detail.locator('p.message')).toHaveCount(0);
  await expect(detail.getByRole('link', { name: TABLESPACE, exact: true })).toHaveCount(0);
});
