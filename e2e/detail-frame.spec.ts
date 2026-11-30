import { test, expect } from '@playwright/test';
import { LOGIN_FORM_SELECTOR, detailFrame, login, runningServerId, testUsername } from './support/environment';

/** The frames with the page in the detail frame, where a page that was opened on its own reloads itself. */
function framesWith(page: string): string {
  return `/index.php?${new URLSearchParams({ detail: page })}`;
}

test('Detail Frame > a page opened on its own reloads itself inside the frames', async ({ page }) => {
  await login(page);
  const roles = `roles.php?${new URLSearchParams({ server: runningServerId(), subject: 'server' })}`;

  await page.goto(`/${roles}`);

  await expect(page).toHaveURL(framesWith(roles));
  await expect(page.locator('iframe#browser')).toHaveAttribute('src', 'browser.php');
  await expect(page.locator('iframe#detail')).toHaveAttribute('src', roles);
  await expect(detailFrame(page).getByRole('link', { name: testUsername(), exact: true })).toHaveCount(1);
});

test('Detail Frame > the SQL window opened on its own stays in its window', async ({ page }) => {
  await login(page);
  const sql = `/sqledit.php?${new URLSearchParams({ action: 'sql', server: runningServerId() })}`;

  await page.goto(sql);

  await expect(page.locator('textarea[name="query"]')).toHaveCount(1);
  await expect(page.locator('iframe')).toHaveCount(0);
  await expect(page).toHaveURL(sql);
});

test('Detail Frame > a page stays in the window that another one opened', async ({ page }) => {
  const detail = await login(page);
  // The SQL window then leads to the login form, which is a page of the detail frame.
  await page.request.get(`/server-logout.php?${new URLSearchParams({ id: runningServerId() })}`);

  const popup = page.waitForEvent('popup');
  await detail.locator('#toplink_sql').click();
  const sqlWindow = await popup;

  await expect(sqlWindow.locator(LOGIN_FORM_SELECTOR)).toHaveCount(1);
  await expect(sqlWindow.locator('iframe')).toHaveCount(0);
  await expect(sqlWindow).toHaveURL(/\/login\.php\?/);
});

test('Detail Frame > the logout opened on its own leads to the servers inside the frames', async ({ page }) => {
  await login(page);

  await page.goto(`/server-logout.php?${new URLSearchParams({ id: runningServerId() })}`);

  // Not to itself inside the frames, from where it would lead back to the frames within the frames.
  await expect(page).toHaveURL(framesWith('servers.php'));
  await expect(page.locator('iframe#detail')).toHaveAttribute('src', 'servers.php');
});
