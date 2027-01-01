import { test, expect, type Page } from '@playwright/test';
import { login, openInDetailFrame, pathOf, runningServerId } from './support/environment';
import { executeSql } from './support/functions';

const ROLE = 'ppa_e2e_altered_role';
/** With an escape character, which a field loses, and a line break, which a browser posts as CRLF from a select. */
const MEMBER = 'ppa_e2e_\x1Bmember\nrole';

const MEMBERS_FIELD = 'select[name="members[]"]';

/** What the browser refuses to post: a number that is no integer, and a date without its other parts. */
const INVALID_VALUES = [
  { field: '#formConnLimit', text: '1.5', value: 'an invalid connection limit' },
  { field: '#formExpires', text: '12', value: 'a part of an expiry date' },
];

function serverParams(params: Record<string, string> = {}): string {
  return new URLSearchParams({ server: runningServerId(), ...params }).toString();
}

/** Drops the role through the app, which leads to the roles with a message when there is none. */
async function dropRole(page: Page, rolename: string = ROLE): Promise<void> {
  await page.request.post(`/drop_role.php?${serverParams({ rolename })}`);
}

test.afterEach(async ({ page }) => {
  await dropRole(page);
  await dropRole(page, MEMBER);
});

test('Alter Role > posting the form runs no create first', async ({ page }) => {
  await login(page);
  // Removes what an aborted run left behind.
  await dropRole(page);
  const detail = await openInDetailFrame(page, `create_role.php?${serverParams()}`);
  await detail.locator('#name').fill(ROLE);
  await detail.locator('input[name="create"]').click();
  await expect(detail.locator('p.message')).toHaveText('Role created.');

  await detail.goto(`/alter_role.php?${serverParams({ rolename: ROLE })}`);
  // The role is dropped while its form is open, as from another tab.
  await dropRole(page);
  await detail.locator('input[name="alter"]').click();

  // The alter of a role that is gone fails, so the page shows its form again. A create would lead to the roles.
  // Waits for the message, as a click in a frame does not wait for the page it leads to.
  await expect(detail.locator('p.message')).toHaveText('Role alter failed.');
  expect(pathOf(detail)).toMatch(/^\/alter_role\.php\?/);
  await detail.goto(`/roles.php?${serverParams()}`);
  await expect(detail.getByRole('link', { name: ROLE, exact: true })).toHaveCount(0);
});

test('Alter Role > Cancel leads back to the roles without altering the role', async ({ page }) => {
  await login(page);
  // Removes what an aborted run left behind.
  await dropRole(page);
  const created = await page.request.post(`/create_role.php?${serverParams()}`, {
    form: { formConnLimit: '3', name: ROLE },
  });
  expect(new URL(created.url()).searchParams.get('message')).toBe('Role created.');

  const detail = await openInDetailFrame(page, `alter_role.php?${serverParams({ rolename: ROLE })}`);
  await detail.locator('#formConnLimit').fill('7');
  await detail.locator('input[name="cancel"]').click();

  await expect.poll(() => pathOf(detail)).toMatch(/^\/roles\.php\?/);
  await expect(detail.locator('p.message')).toHaveCount(0);
  await detail.goto(`/alter_role.php?${serverParams({ rolename: ROLE })}`);
  await expect(detail.locator('#formConnLimit')).toHaveValue('3');
});

for (const { field, text, value } of INVALID_VALUES) {
  test(`Alter Role > Cancel leads back to the roles with ${value}`, async ({ page }) => {
    await login(page);
    // Removes what an aborted run left behind.
    await dropRole(page);
    // Without an expiry, as typing a part of a date over one leaves a whole date.
    const created = await page.request.post(`/create_role.php?${serverParams()}`, {
      form: { formConnLimit: '3', name: ROLE },
    });
    expect(new URL(created.url()).searchParams.get('message')).toBe('Role created.');

    const detail = await openInDetailFrame(page, `alter_role.php?${serverParams({ rolename: ROLE })}`);
    await detail.locator(field).clear();
    await detail.locator(field).pressSequentially(text);
    await detail.locator('input[name="alter"]').click();
    // The browser does not post the form, and moves the focus from the button back to the field.
    await expect(detail.locator(field)).toBeFocused();
    await detail.locator('input[name="cancel"]').click();

    await expect.poll(() => pathOf(detail)).toMatch(/^\/roles\.php\?/);
    await expect(detail.locator('p.message')).toHaveCount(0);
  });
}

test('Alter Role > a new connection limit keeps the seconds of the expiry', async ({ page }) => {
  await login(page);
  // Removes what an aborted run left behind.
  await dropRole(page);
  const created = await page.request.post(`/create_role.php?${serverParams()}`, {
    form: { formConnLimit: '3', formExpires: '2031-12-31T23:59:59', name: ROLE },
  });
  expect(new URL(created.url()).searchParams.get('message')).toBe('Role created.');

  const detail = await openInDetailFrame(page, `alter_role.php?${serverParams({ rolename: ROLE })}`);
  // The browser posts the field as it shows it.
  await expect(detail.locator('#formExpires')).toHaveValue('2031-12-31T23:59');
  await detail.locator('#formConnLimit').fill('7');
  await detail.locator('input[name="alter"]').click();
  await expect(detail.locator('p.message')).toHaveText('Role altered.');

  await detail.goto(`/roles.php?${serverParams({ action: 'properties', rolename: ROLE })}`);
  await expect(detail.getByRole('row', { name: 'Connection limit' })).toContainText('7');
  await expect(detail.getByRole('row', { name: 'Expires' })).toContainText('2031-12-31T23:59:59');
});

test('Alter Role > an expiry that the field cannot show stays until it is unchecked', async ({ page }) => {
  await login(page);
  // Removes what an aborted run left behind.
  await dropRole(page);
  const created = await page.request.post(`/create_role.php?${serverParams()}`, {
    form: { formConnLimit: '3', formExpires: '-infinity', name: ROLE },
  });
  expect(new URL(created.url()).searchParams.get('message')).toBe('Role created.');

  const detail = await openInDetailFrame(page, `alter_role.php?${serverParams({ rolename: ROLE })}`);
  await expect(detail.locator('#formExpires')).toHaveValue('');
  await expect(detail.getByLabel('-infinity')).toBeChecked();
  await detail.locator('#formConnLimit').fill('7');
  await detail.locator('input[name="alter"]').click();
  await expect(detail.locator('p.message')).toHaveText('Role altered.');

  await detail.goto(`/alter_role.php?${serverParams({ rolename: ROLE })}`);
  await expect(detail.locator('#formConnLimit')).toHaveValue('7');
  await detail.getByLabel('-infinity').uncheck();
  await detail.locator('input[name="alter"]').click();
  await expect(detail.locator('p.message')).toHaveText('Role altered.');

  await detail.goto(`/alter_role.php?${serverParams({ rolename: ROLE })}`);
  await expect(detail.locator('#formConnLimit')).toHaveValue('7');
  await expect(detail.getByLabel('-infinity')).toHaveCount(0);
});

test('Alter Role > the role gets none of the attributes in the URL', async ({ page }) => {
  await login(page);
  // Removes what an aborted run left behind.
  await dropRole(page);
  const created = await page.request.post(`/create_role.php?${serverParams()}`, {
    form: { formConnLimit: '3', name: ROLE },
  });
  expect(new URL(created.url()).searchParams.get('message')).toBe('Role created.');
  const checkboxes = ['formSuper', 'formCreateDB', 'formCreateRole', 'formInherits', 'formCanLogin'];
  const checked = Object.fromEntries(checkboxes.map((checkbox) => [checkbox, 'on']));

  // The form posts to the URL of the page, and the browser posts nothing for the unchecked checkboxes.
  const detail = await openInDetailFrame(page, `alter_role.php?${serverParams({ ...checked, rolename: ROLE })}`);
  await detail.locator('#formConnLimit').fill('7');
  await detail.locator('input[name="alter"]').click();
  await expect(detail.locator('p.message')).toHaveText('Role altered.');

  await detail.goto(`/alter_role.php?${serverParams({ rolename: ROLE })}`);
  await expect(detail.locator('#formConnLimit')).toHaveValue('7');

  for (const checkbox of checkboxes) {
    await expect(detail.locator(`#${checkbox}`)).not.toBeChecked();
  }
});

test('Alter Role > a corrected password saves what was entered before', async ({ page }) => {
  await login(page);
  // Removes what an aborted run left behind.
  await dropRole(page);
  await dropRole(page, MEMBER);
  const member = encodeURIComponent(MEMBER);

  for (const role of [{ name: MEMBER }, { formInherits: 'on', 'members[]': member, name: ROLE }]) {
    const created = await page.request.post(`/create_role.php?${serverParams()}`, {
      form: { formConnLimit: '3', ...role },
    });
    expect(new URL(created.url()).searchParams.get('message')).toBe('Role created.');
  }

  const expectEnteredValues = async (): Promise<void> => {
    await expect(detail.locator('#formConnLimit')).toHaveValue('7');
    await expect(detail.locator('#formExpires')).toHaveValue('2031-12-31T23:59');
    await expect(detail.locator('#formCreateDB')).toBeChecked();
    await expect(detail.locator('#formInherits')).not.toBeChecked();
    await expect(detail.locator(MEMBERS_FIELD)).toHaveValues([]);
  };

  const detail = await openInDetailFrame(page, `alter_role.php?${serverParams({ rolename: ROLE })}`);
  await detail.locator('#password').fill('Entered password');
  await detail.locator('#password_confirmation').fill('Mistyped password');
  await detail.locator('#formConnLimit').fill('7');
  await detail.locator('#formExpires').fill('2031-12-31T23:59');
  await detail.locator('#formCreateDB').check();
  await detail.locator('#formInherits').uncheck();
  await detail.locator(MEMBERS_FIELD).selectOption([]);
  await detail.locator('input[name="alter"]').click();
  await expect(detail.locator('p.message')).toHaveText('Password does not match confirmation.');
  await expectEnteredValues();

  await detail.locator('#password_confirmation').fill('Entered password');
  await detail.locator('input[name="alter"]').click();
  await expect(detail.locator('p.message')).toHaveText('Role altered.');

  await detail.goto(`/alter_role.php?${serverParams({ rolename: ROLE })}`);
  await expectEnteredValues();
});

test('Alter Role > a new connection limit keeps the members', async ({ page }) => {
  await login(page);
  // Removes what an aborted run left behind.
  await dropRole(page);
  await dropRole(page, MEMBER);
  // The values of the options are encoded, so they have all characters of the names.
  const member = encodeURIComponent(MEMBER);

  for (const role of [{ name: MEMBER }, { 'members[]': member, name: ROLE }]) {
    const created = await page.request.post(`/create_role.php?${serverParams()}`, {
      form: { formConnLimit: '3', ...role },
    });
    expect(new URL(created.url()).searchParams.get('message')).toBe('Role created.');
  }

  const detail = await openInDetailFrame(page, `alter_role.php?${serverParams({ rolename: ROLE })}`);
  await expect(detail.locator(MEMBERS_FIELD)).toHaveValues([member]);
  await detail.locator('#formConnLimit').fill('7');
  await detail.locator('input[name="alter"]').click();
  await expect(detail.locator('p.message')).toHaveText('Role altered.');

  await detail.goto(`/alter_role.php?${serverParams({ rolename: ROLE })}`);
  await expect(detail.locator('#formConnLimit')).toHaveValue('7');
  await expect(detail.locator(MEMBERS_FIELD)).toHaveValues([member]);
});

test('Alter Role > a form that was opened before somebody else altered the role is refused', async ({ page }) => {
  await login(page);
  // Removes what an aborted run left behind.
  await dropRole(page);
  await dropRole(page, MEMBER);
  const member = encodeURIComponent(MEMBER);

  for (const name of [MEMBER, ROLE]) {
    const created = await page.request.post(`/create_role.php?${serverParams()}`, {
      form: { formConnLimit: '3', name },
    });
    expect(new URL(created.url()).searchParams.get('message')).toBe('Role created.');
  }

  const alterRole = `alter_role.php?${serverParams({ rolename: ROLE })}`;
  const detail = await openInDetailFrame(page, alterRole);
  await detail.locator('#formConnLimit').fill('7');
  await executeSql(page, `ALTER ROLE ${ROLE} CREATEDB; GRANT ${ROLE} TO U&"ppa_e2e_\\001Bmember\\000Arole"`);
  await detail.locator('input[name="alter"]').click();

  await expect(detail.locator('p.message')).toHaveText(
    'Role alter failed. - It was changed after this form was opened. Open the form again to see its current values.',
  );
  // The form keeps what was entered, and what it showed when it was opened.
  await expect(detail.locator('#formConnLimit')).toHaveValue('7');
  await expect(detail.locator('#formCreateDB')).not.toBeChecked();
  await expect(detail.locator(MEMBERS_FIELD)).toHaveValues([]);

  await detail.goto(`/${alterRole}`);
  await expect(detail.locator('#formConnLimit')).toHaveValue('3');
  await expect(detail.locator('#formCreateDB')).toBeChecked();
  await expect(detail.locator(MEMBERS_FIELD)).toHaveValues([member]);

  // The form that was opened again has the new version.
  await detail.locator('#formConnLimit').fill('7');
  await detail.locator('input[name="alter"]').click();
  await expect(detail.locator('p.message')).toHaveText('Role altered.');
});
