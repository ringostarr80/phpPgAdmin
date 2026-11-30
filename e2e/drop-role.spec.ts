import { test, expect, type Page } from '@playwright/test';
import { login, runningServerId } from './support/environment';

const ROLE = 'ppa_e2e_kept_role';

function serverParams(params: Record<string, string> = {}): string {
  return new URLSearchParams({ server: runningServerId(), ...params }).toString();
}

/** Drops the role through the app, which leads to the roles with a message when there is none. */
async function dropRole(page: Page): Promise<void> {
  await page.request.post(`/drop_role.php?${serverParams()}`, { form: { rolename: ROLE } });
}

test.afterEach(async ({ page }) => {
  await dropRole(page);
});

test('Drop Role > Cancel leads back to the roles without dropping the role', async ({ page }) => {
  await login(page);
  // Removes what an aborted run left behind.
  await dropRole(page);
  const created = await page.request.post(`/create_role.php?${serverParams()}`, { form: { name: ROLE } });
  expect(new URL(created.url()).searchParams.get('message')).toBe('Role created.');

  await page.goto(`/drop_role.php?${serverParams({ rolename: ROLE })}`);
  await page.getByRole('link', { name: 'Cancel', exact: true }).click();

  await expect(page).toHaveURL(/\/roles\.php\?/);
  await expect(page.locator('p.message')).toHaveCount(0);
  await expect(page.getByRole('link', { name: ROLE, exact: true })).toHaveCount(1);
});
