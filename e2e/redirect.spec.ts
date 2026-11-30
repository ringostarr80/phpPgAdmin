import { test, expect, type Frame, type Page } from '@playwright/test';
import { login, openInDetailFrame, pathOf, runningServerId } from './support/environment';

function serverParams(): string {
  return `${new URLSearchParams({ server: runningServerId() })}`;
}

/** Like the links to a server, e.g. in the browser tree. */
async function openServer(page: Page): Promise<Frame> {
  return openInDetailFrame(page, `redirect.php?${serverParams()}&subject=server`);
}

/** Like the first link of the trail. */
async function openRoot(page: Page): Promise<Frame> {
  return openInDetailFrame(page, 'redirect.php?subject=root');
}

test('Redirect > a link to a server opens the tab of the server that was used last', async ({ page }) => {
  await login(page);
  const server = await openServer(page);
  await expect.poll(() => pathOf(server)).toBe(`/all_db.php?${serverParams()}`);

  await server.goto(`/roles.php?${serverParams()}`);
  // Has tabs of its own, none of which is one of the server.
  await page.goto(`/sqledit.php?${serverParams()}&action=sql`);
  const serverAgain = await openServer(page);

  await expect.poll(() => pathOf(serverAgain)).toBe(`/roles.php?${serverParams()}`);
  await expect(serverAgain.locator('table.tabs td.tab.active span.label')).toHaveText(['Roles']);
});

test('Redirect > a link to the root opens the tab of the root that was used last', async ({ page }) => {
  const root = await openRoot(page);
  await expect.poll(() => pathOf(root)).toBe('/intro.php');

  await root.goto('/servers.php');
  const rootAgain = await openRoot(page);

  await expect.poll(() => pathOf(rootAgain)).toBe('/servers.php');
  await expect(rootAgain.locator('table.tabs td.tab.active span.label')).toHaveText(['Servers']);
});
