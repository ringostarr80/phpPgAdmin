import { expect, type Frame, type Page } from '@playwright/test';
import { login, openInDetailFrame, runningServerId } from './environment';

export const DATABASE = 'postgres';
/** A schema of their own, so the tests find nothing but the functions they create. */
export const SCHEMA = 'ppa_e2e_functions';
/** The schema that a function moves to. */
export const OTHER_SCHEMA = 'ppa_e2e_functions_other';

/** The name of a function with the types of its arguments, as the list shows it, and the SQL that creates it. */
export const ADD_NUMBERS = {
  name: 'add_numbers (integer, integer)',
  sql: `CREATE FUNCTION add_numbers(a integer, b integer) RETURNS integer
      LANGUAGE sql IMMUTABLE STRICT SECURITY DEFINER COST 50
      AS 'SELECT a + b';
    COMMENT ON FUNCTION add_numbers(integer, integer) IS 'Adds <two> numbers';`,
};
export const COUNT_TO = {
  name: 'count_to (integer)',
  // The definition starts with a line break, like most do.
  sql: `CREATE FUNCTION count_to(maximum integer) RETURNS SETOF integer
      LANGUAGE plpgsql ROWS 20
      AS $$
BEGIN
  -- counts
  RETURN QUERY SELECT generate_series(1, maximum);
END$$;`,
};

export function schemaParams(params: Record<string, string> = {}): string {
  return new URLSearchParams({ database: DATABASE, schema: SCHEMA, server: runningServerId(), ...params }).toString();
}

/** Runs the SQL through the app, like the SQL window. */
async function executeSql(page: Page, query: string): Promise<void> {
  const params = new URLSearchParams({ database: DATABASE, server: runningServerId() });
  const response = await page.request.post(`/sql.php?${params}`, { form: { nohistory: '1', query } });

  // The page shows the error of PostgreSQL with the status of a success.
  expect(await response.text()).not.toContain('SQL error:');
}

/** Creates the schema with what the SQL creates in it, and removes what an aborted run left behind. */
async function createSchema(page: Page, sql: string): Promise<void> {
  await executeSql(
    page,
    `DROP SCHEMA IF EXISTS ${SCHEMA}, ${OTHER_SCHEMA} CASCADE; CREATE SCHEMA ${SCHEMA}; SET search_path TO ${SCHEMA};
      ${sql}`,
  );
}

export async function dropSchema(page: Page): Promise<void> {
  await executeSql(page, `DROP SCHEMA IF EXISTS ${SCHEMA}, ${OTHER_SCHEMA} CASCADE`);
}

/** Logs in and opens the list of the functions in the schema, which holds what the SQL creates. */
export async function openFunctions(page: Page, sql: string): Promise<Frame> {
  await login(page);
  await createSchema(page, sql);

  return openInDetailFrame(page, `functions.php?${schemaParams({ subject: 'schema' })}`);
}

/** The row of a function in the list. */
export function functionRow(frame: Frame, name: string) {
  return frame.locator('#multi_form tr').filter({ has: frame.getByRole('link', { name, exact: true }) });
}

/** What the forms that create and alter a function have fields for. */
export interface FunctionFields {
  /** The only argument, as the form that creates a function has a row for it. */
  argument?: { name: string; type: string };
  comment?: string;
  cost?: string;
  definition?: string;
  linkSymbol?: string;
  name?: string;
  nullInput?: 'CALLED ON NULL INPUT' | 'RETURNS NULL ON NULL INPUT';
  objectFile?: string;
  /** Like `integer` or `SETOF integer`. */
  returns?: string;
  rows?: string;
  schema?: string;
  security?: 'SECURITY DEFINER' | 'SECURITY INVOKER';
  volatility?: 'IMMUTABLE' | 'STABLE' | 'VOLATILE';
}

/** Fills the fields of the form that creates or alters a function, each one only when it is given. */
export async function fillFunctionForm(frame: Frame, fields: FunctionFields): Promise<void> {
  const texts: [string | undefined, string][] = [
    [fields.name, 'input[name="formFunction"]'],
    [fields.argument?.name, 'input[name="formArgName[]"]'],
    [fields.definition, 'textarea[name="formDefinition"]'],
    [fields.objectFile, 'input[name="formObjectFile"]'],
    [fields.linkSymbol, 'input[name="formLinkSymbol"]'],
    [fields.cost, 'input[name="formCost"]'],
    [fields.rows, 'input[name="formRows"]'],
    [fields.comment, 'textarea[name="formComment"]'],
  ];
  // The form has a field of its own for SETOF.
  const returns = fields.returns?.replace(/^SETOF /, '');
  const setOf = returns === fields.returns ? '' : 'SETOF';
  const options: [string | undefined, string][] = [
    [fields.schema, 'select[name="formFuncSchema"]'],
    [fields.argument?.type, 'select[name="formArgType[]"]'],
    [returns === undefined ? undefined : setOf, 'select[name="formSetOf"]'],
    [returns, 'select[name="formReturns"]'],
    [fields.volatility, 'select[name="formProperties[0]"]'],
    [fields.nullInput, 'select[name="formProperties[1]"]'],
    [fields.security, 'select[name="formProperties[2]"]'],
  ];

  for (const [value, selector] of texts) {
    if (value !== undefined) {
      await frame.locator(selector).fill(value);
    }
  }

  for (const [value, selector] of options) {
    if (value !== undefined) {
      await frame.locator(selector).selectOption(value);
    }
  }
}
