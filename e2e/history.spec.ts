import { test, expect, type Page } from '@playwright/test';
import { login, RUNNING_SERVER_DESC, runningServerId } from './support/environment';

/** With an escape character, which a field loses, and a line break, which a browser posts as CRLF. */
const DATABASE = 'ppa_e2e_\x1Bhistory\ndatabase';
const QUERIES = ['SELECT 1', 'SELECT 2', 'SELECT 3'];

function serverParams(params: Record<string, string> = {}): string {
  return new URLSearchParams({ server: runningServerId(), ...params }).toString();
}

/** The queries that the page lists, in their order. */
function queries(page: Page) {
  return page.locator('tbody tr[class^="data"] td:first-child');
}

async function dropDatabase(page: Page): Promise<void> {
  await page.request.post(`/drop_db.php?${serverParams()}`, { form: { database: DATABASE } });
}

test('History > the server list only has the servers the user is logged in to', async ({ page }) => {
  await login(page);

  await page.goto(`/history.php?${new URLSearchParams({ server: runningServerId() })}`);

  // The test configuration also has the Not Running Server, which nobody can log in to.
  await expect(page.locator('#server option')).toHaveText([`${RUNNING_SERVER_DESC} (${runningServerId()})`]);
});

// Like the legacy page, the window takes the name of its server, under which js/topbar.js opens the History link.
test('History > the window takes the name of its server', async ({ page }) => {
  await login(page);

  await page.goto(`/history.php?${new URLSearchParams({ server: runningServerId() })}`);

  expect(await page.evaluate(() => window.name)).toBe(`history:${runningServerId()}`);
});

test('History > in the detail frame the page keeps the name of the frame', async ({ page }) => {
  // The login leads the detail frame to all_db.php, which has the top bar.
  const detail = await login(page);

  // js/topbar.js leaves the link to the browser when the popup is blocked. Without a target, it opens in the frame.
  await detail.locator('body').evaluate(() => {
    window.open = () => null;
  });
  await detail.locator('#toplink_history').click();

  await expect(detail.locator('script[src="js/history.js"]')).toHaveCount(1);
  // The links of the other pages open in the frame by its name, e.g. those of the browser tree.
  expect(await detail.locator('body').evaluate(() => window.name)).toBe('detail');
});

test.describe('with queries in the history', () => {
  test.beforeEach(async ({ page }) => {
    await login(page);
    // Removes what an aborted run left behind.
    await dropDatabase(page);
    await page.request.post(`/create_db.php?${serverParams()}`, { form: { formName: DATABASE } });

    for (const query of QUERIES) {
      await page.request.post(`/sql.php?${serverParams({ database: DATABASE })}`, { form: { query } });
    }

    await page.goto(`/history.php?${serverParams({ database: DATABASE })}`);
    await expect(queries(page)).toHaveText(QUERIES);
  });

  test.afterEach(async ({ page }) => {
    await dropDatabase(page);
  });

  test('History > the page shows the history of exactly the chosen database', async ({ page }) => {
    await page.goto(`/history.php?${serverParams()}`);
    await expect(page.getByText('Please, select a database.')).toBeVisible();

    // The values of the options are encoded, so they have all characters of the names.
    await page.locator('#database').selectOption(encodeURIComponent(DATABASE));

    await expect(queries(page)).toHaveText(QUERIES);
    expect(new URL(page.url()).searchParams.get('database')).toBe(DATABASE);
    await expect(page.locator('#database')).toHaveValue(encodeURIComponent(DATABASE));
  });

  test('History > a query is only deleted after the confirmation', async ({ page }) => {
    await page.getByRole('row', { name: QUERIES[1] }).getByRole('link', { name: 'Delete' }).click();
    await expect(page.locator('pre')).toHaveText(QUERIES[1]);
    await page.getByRole('button', { name: 'No' }).click();
    await expect(queries(page)).toHaveText(QUERIES);

    await page.getByRole('row', { name: QUERIES[1] }).getByRole('link', { name: 'Delete' }).click();
    await page.getByRole('button', { name: 'Yes' }).click();

    await expect(queries(page)).toHaveText([QUERIES[0], QUERIES[2]]);
  });

  test('History > the history is only cleared after the confirmation', async ({ page }) => {
    await page.getByRole('link', { name: 'Clear history' }).click();
    await page.getByRole('button', { name: 'No' }).click();
    await expect(queries(page)).toHaveText(QUERIES);

    await page.getByRole('link', { name: 'Clear history' }).click();
    await page.getByRole('button', { name: 'Yes' }).click();

    await expect(page.getByText('No history.')).toBeVisible();
    // The page leads back to the history of the database, not to the one of a similar name.
    expect(new URL(page.url()).searchParams.get('database')).toBe(DATABASE);
  });

  // The forms post to the URL of their page, so the answer in it comes along with the one of the button.
  test('History > a yes in the URL does not delete a query when the answer is no', async ({ page }) => {
    await page.getByRole('row', { name: QUERIES[1] }).getByRole('link', { name: 'Delete' }).click();
    await expect(page.locator('pre')).toHaveText(QUERIES[1]);
    await page.goto(`${page.url()}&yes=Yes`);
    await page.getByRole('button', { name: 'No' }).click();

    await expect(queries(page)).toHaveText(QUERIES);
  });

  test('History > a yes in the URL does not clear the history when the answer is no', async ({ page }) => {
    await page.getByRole('link', { name: 'Clear history' }).click();
    await expect(page.getByText('Really clear history?')).toBeVisible();
    await page.goto(`${page.url()}&yes=Yes`);
    await page.getByRole('button', { name: 'No' }).click();

    await expect(queries(page)).toHaveText(QUERIES);
  });
});
