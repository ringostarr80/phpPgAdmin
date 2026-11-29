import { test, expect } from '@playwright/test';
import { login, runningServerId } from './support/environment';

const TABLESPACE = 'ppa_e2e_cancelled_tablespace';

function serverParams(): string {
  return new URLSearchParams({ server: runningServerId() }).toString();
}

test('Create Tablespace > Cancel leads back to the tablespaces without creating one', async ({ page }) => {
  await login(page);
  await page.goto(`/create_tablespace.php?${serverParams()}`);
  await page.locator('#formSpcname').fill(TABLESPACE);
  // The directory does not exist on the database server, so even a create that is carried out leaves no tablespace.
  await page.locator('#formLoc').fill('/ppa_e2e_missing/tablespace');
  await page.locator('input[name="cancel"]').click();

  await expect(page).toHaveURL(/\/tablespaces\.php\?/);
  await expect(page.locator('p.message')).toHaveCount(0);
  await expect(page.getByRole('link', { name: TABLESPACE, exact: true })).toHaveCount(0);
});
