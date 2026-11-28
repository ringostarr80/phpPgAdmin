import { test, expect, type Page } from '@playwright/test';
import { login, runningServerId } from './support/environment';

const ROLE = 'ppa_e2e_cancelled_role';

function serverParams(): string {
  return new URLSearchParams({ server: runningServerId() }).toString();
}

/** Drops the role through the app, which leads to the roles with a message when there is none. */
async function dropRole(page: Page): Promise<void> {
  await page.request.post(`/drop_role.php?${serverParams()}`, { form: { rolename: ROLE } });
}

test.afterEach(async ({ page }) => {
  await dropRole(page);
});

test('Create Role > Cancel leads back to the roles without creating the entered role', async ({ page }) => {
  await login(page);
  // Removes what an aborted run left behind.
  await dropRole(page);
  await page.goto(`/create_role.php?${serverParams()}`);
  await page.locator('#name').fill(ROLE);
  await page.locator('input[name="cancel"]').click();

  await expect(page).toHaveURL(/\/roles\.php\?/);
  await expect(page.locator('p.message')).toHaveCount(0);
  await expect(page.getByRole('link', { name: ROLE, exact: true })).toHaveCount(0);
});
