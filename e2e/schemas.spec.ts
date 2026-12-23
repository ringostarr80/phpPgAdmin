import { test, expect, type Page } from '@playwright/test';
import { RUNNING_SERVER_DESC, browserTreeRow, expandBrowserTreeRow, runningServerId } from './support/environment';
import { ADD_NUMBERS, DATABASE, SCHEMA, dropSchema, openFunctions } from './support/functions';

/** The labels of the nodes right below a node of the browser tree, found by its label. */
function childLabels(page: Page, label: string) {
  return browserTreeRow(page, label).locator(
    'xpath=../div[starts-with(@class, "webfx-tree-children")]/div[@class="webfx-tree-item"]'
      + '/div[starts-with(@class, "webfx-tree-row")]/*[contains(@class, "webfx-tree-item-label")]',
  );
}

test.afterEach(async ({ page }) => {
  await dropSchema(page);
});

test('Schemas > the node of a schema in the browser tree has a node for each section', async ({ page }) => {
  await openFunctions(page, ADD_NUMBERS.sql);

  // The schema node is loaded by schemas.php?action=subtree.
  for (const label of [RUNNING_SERVER_DESC, DATABASE, 'Schemas', SCHEMA]) {
    await expandBrowserTreeRow(page, label);
  }

  // The test server has show_advanced on.
  await expect(childLabels(page, SCHEMA)).toHaveText([
    'Tables',
    'Views',
    'Sequences',
    'Functions',
    'Full Text Search',
    'Domains',
    'Aggregates',
    'Types',
    'Operators',
    'Op Classes',
    'Conversions',
  ]);

  const functionsRow = browserTreeRow(page, 'Functions');
  await expect(functionsRow.locator('img.webfx-tree-icon')).toHaveAttribute('src', /\/Functions\.png$/);

  const href = await functionsRow.locator('a.webfx-tree-item-label').getAttribute('href');
  const url = new URL(href ?? '', 'http://localhost/');
  expect(url.pathname).toBe('/functions.php');
  expect(Object.fromEntries(url.searchParams)).toEqual({
    database: DATABASE,
    schema: SCHEMA,
    server: runningServerId(),
    subject: 'schema',
  });

  // The node of a section loads its own nodes from the page of the section.
  await expandBrowserTreeRow(page, 'Functions');
  await expect(browserTreeRow(page, ADD_NUMBERS.name)).toBeVisible();
});
