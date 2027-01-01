import { test, expect, type Page } from '@playwright/test';
import { login, openInDetailFrame, pathOf, runningServerId } from './support/environment';

const ROLE = 'ppa_e2e_cancelled_role';

/** What the browser refuses to post: a number that is no integer, and a date without its other parts. */
const INVALID_VALUES = [
  { field: '#formConnLimit', text: '1.5', value: 'an invalid connection limit' },
  { field: '#formExpires', text: '12', value: 'a part of an expiry date' },
];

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
  const detail = await openInDetailFrame(page, `create_role.php?${serverParams()}`);
  await detail.locator('#name').fill(ROLE);
  await detail.locator('input[name="cancel"]').click();

  await expect.poll(() => pathOf(detail)).toMatch(/^\/roles\.php\?/);
  await expect(detail.locator('p.message')).toHaveCount(0);
  await expect(detail.getByRole('link', { name: ROLE, exact: true })).toHaveCount(0);
});

for (const { field, text, value } of INVALID_VALUES) {
  test(`Create Role > Cancel leads back to the roles with ${value}`, async ({ page }) => {
    await login(page);
    // Removes what an aborted run left behind.
    await dropRole(page);
    const detail = await openInDetailFrame(page, `create_role.php?${serverParams()}`);
    await detail.locator('#name').fill(ROLE);
    await detail.locator(field).clear();
    await detail.locator(field).pressSequentially(text);
    await detail.locator('input[name="create"]').click();
    // The browser does not post the form, and moves the focus from the button back to the field.
    await expect(detail.locator(field)).toBeFocused();
    await detail.locator('input[name="cancel"]').click();

    await expect.poll(() => pathOf(detail)).toMatch(/^\/roles\.php\?/);
    await expect(detail.locator('p.message')).toHaveCount(0);
    await expect(detail.getByRole('link', { name: ROLE, exact: true })).toHaveCount(0);
  });
}
