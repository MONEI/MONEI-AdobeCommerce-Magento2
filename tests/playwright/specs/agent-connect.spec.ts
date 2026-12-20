import {expect, test, type Page} from '@playwright/test';
import {fillSecret, loginAdmin, magentoPhp, openMoneiConfig, requireEnv, saveConfig} from '../helpers/admin';

/**
 * Connect with MONEI on the dev broker, then "Sell through AI agents" on, off and on again.
 *
 * It runs only against the monei-magento-dev-env stack behind the dev tunnel, with MONEI_API_ENVIRONMENT=dev and
 * MONEI_CONNECT_BASE_URL=https://oauth.monei-dev.com, so CI skips it. Each Connect makes a new pair of dev keys
 * on the e2e account: without QA_EMAIL and QA_PASSWORD the Connect test skips and the others use the stored keys.
 * The end state (keys stored, AgentShop registered) is what the agent e2e of agent-checkout-service needs.
 *
 * Settings (environment, never a file in the repo):
 * - MAGENTO_ADMIN_USER, MAGENTO_ADMIN_PASSWORD, MAGENTO_ADMIN_FRONTNAME: as in the stack's env/magento.env;
 * - MONEI_E2E_MAGENTO_DIR: the monei-magento-dev-env checkout, for `bin/clinotty php`;
 * - QA_EMAIL, QA_PASSWORD: the dev dashboard QA user (dashboards repo .env.local), for the Connect test only.
 *
 * Never run it with `--trace`: a trace keeps the passwords in its DOM snapshots.
 */

const SETTINGS = ['MAGENTO_ADMIN_USER', 'MAGENTO_ADMIN_PASSWORD', 'MAGENTO_ADMIN_FRONTNAME', 'MONEI_E2E_MAGENTO_DIR'];

// The ROW e2e account of the agent e2e, picked by ID: two accounts can share a name.
const ACCOUNT_ID = '012c2a62';
const TEST_ACCOUNT_ID = '089b553f';

const AGENT_TOGGLE = 'select[id$="_monei_agent_enabled"]';

type Registration = {
  agentShopId: string | null;
  profileUrl: string | null;
  installPrefix: string | null;
  enabled: boolean;
  httpStatus: number | null;
  pending: boolean;
  reconnect: boolean;
  duplicateOf: string | null;
};

// Named fields only: the state also holds the signing secret.
function readRegistration(): Registration {
  return magentoPhp<Registration>(`
$state = $om->get(\\Monei\\MoneiPayment\\Service\\Agent\\AgentRegistration::class)->state('default', 0, 'test');
echo json_encode([
    'agentShopId' => $state['agentShopId'] ?? null,
    'profileUrl' => $state['profileUrl'] ?? null,
    'installPrefix' => $state['installPrefix'] ?? null,
    'enabled' => !empty($state['enabled']),
    'httpStatus' => $state['httpStatus'] ?? null,
    'pending' => !empty($state['pending']),
    'reconnect' => !empty($state['reconnect']),
    'duplicateOf' => $state['duplicateOf'] ?? null,
]);`);
}

async function saveAgentToggle(page: Page, value: '0' | '1'): Promise<void> {
  await openMoneiConfig(page);
  await page.locator(AGENT_TOGGLE).selectOption(value);
  await saveConfig(page);
}

async function profileStatus(page: Page, url: string): Promise<number> {
  return (await page.request.get(url, {maxRedirects: 0})).status();
}

test.describe.configure({mode: 'serial'});
// A trace keeps every action's arguments, and the password is one of them.
test.use({trace: 'off'});

test.beforeEach(({}, testInfo) => {
  test.skip(!!process.env.CI, 'Needs the monei-magento-dev-env stack behind the dev tunnel.');
  test.skip(testInfo.project.name !== 'chromium', 'One run is enough: the admin has no mobile layout to check.');
  const missing = SETTINGS.filter((name) => !process.env[name]?.trim());
  test.skip(missing.length > 0, `Set ${missing.join(', ')} to run it.`);
  test.setTimeout(240_000);
});

test('Connect in test mode stores a scoped key of the e2e account', async ({page}) => {
  // Without them the other tests still run on the keys of an earlier Connect, and no new keys are made.
  test.skip(
    !process.env.QA_EMAIL?.trim() || !process.env.QA_PASSWORD?.trim(),
    'Set QA_EMAIL and QA_PASSWORD to Connect.'
  );
  await loginAdmin(page);
  await openMoneiConfig(page);
  await expect(page.locator('select[id$="_monei_mode"]'), 'the scope is in test mode').toHaveValue('1');

  const [broker] = await Promise.all([
    page.context().waitForEvent('page'),
    page.locator('#monei-connect-button').click()
  ]);
  await expect(broker).toHaveURL(/^https:\/\/dashboard\.monei-dev\.com\/login/, {timeout: 60_000});
  // The real form: the sign-in's reCAPTCHA check needs a token that only the page can make.
  await broker.locator('input[name="email"]').fill(requireEnv('QA_EMAIL'));
  await fillSecret(broker.locator('input[name="password"]'), requireEnv('QA_PASSWORD'));
  await broker.locator('form button[type="submit"]').click();

  const connect = broker.getByTestId('integration-consent-connect');
  const refusal = broker.getByTestId('oauth-consent-error').or(broker.getByTestId('integration-consent-empty'));
  await expect(connect.or(refusal), 'the broker answered the consent request').toBeVisible({timeout: 90_000});
  if (await refusal.count()) {
    throw new Error(`The broker offers no keys: ${await refusal.first().innerText()}`);
  }

  await broker.getByTestId('integration-consent-account').click();
  await broker.getByRole('option').filter({hasText: ACCOUNT_ID}).click();
  await expect(broker.getByTestId('integration-consent')).toContainText(ACCOUNT_ID);
  await expect(broker.getByTestId('integration-consent-modes')).toContainText('Test keys: yes.');
  await connect.click();

  await expect(broker.locator('h1')).toHaveText('MONEI is connected', {timeout: 60_000});
  await expect(broker.locator('body')).toContainText('Test: connected.');

  // A page loaded before the Connect would save the old keys back: load it again.
  await openMoneiConfig(page);
  await expect(page.locator('tr[id$="_monei_connect"]')).toContainText('MONEI connected.');
  const stored = magentoPhp<{accountId: string; isScopedKey: boolean}>(`
$connect = $om->get(\\Monei\\MoneiPayment\\Service\\Connect\\ConnectService::class);
$config = $om->get(\\Magento\\Framework\\App\\Config\\ScopeConfigInterface::class);
echo json_encode([
    'accountId' => (string) $config->getValue($connect::path('test', 'account_id')),
    'isScopedKey' => strpos($connect->apiKeys('default', 0)['test'], 'mk_') === 0,
]);`);
  expect(stored.accountId.startsWith(TEST_ACCOUNT_ID), 'the test account of the e2e account').toBe(true);
  expect(stored.isScopedKey, 'a scoped mk_ key').toBe(true);
});

test('the scoped key works on the dev API', async () => {
  // The same read as the key check of a Connect, through the module's own client for the default store view.
  const probe = magentoPhp<{apiBaseUrl: string; status: number}>(`
$client = $om->get(\\Monei\\MoneiPayment\\Service\\Api\\MoneiApiClient::class);
try {
    $client->getMoneiSdk(1)->paymentMethods->getAllowed();
    $status = 200;
} catch (\\Monei\\ApiException $e) {
    $status = (int) $e->getCode();
}
echo json_encode(['apiBaseUrl' => $client->apiBaseUrl(), 'status' => $status]);`);

  expect(probe).toEqual({apiBaseUrl: 'https://api.monei-dev.com/v1', status: 200});
});

test('the agent toggle registers, deregisters and registers again', async ({page}) => {
  await loginAdmin(page);

  await saveAgentToggle(page, '1');
  const registered = readRegistration();
  expect(registered).toMatchObject({enabled: true, pending: false, reconnect: false, duplicateOf: null});
  expect(registered.agentShopId).toMatch(/^[\da-f]{8}(?:-[\da-f]{4}){3}-[\da-f]{12}$/i);
  const profileUrl = registered.profileUrl!;
  expect(profileUrl).toMatch(/^https:\/\//);
  expect(await profileStatus(page, profileUrl), 'the profile is public').toBe(200);

  await saveAgentToggle(page, '0');
  expect(readRegistration()).toMatchObject({enabled: false, pending: false});
  await expect.poll(() => profileStatus(page, profileUrl), {message: 'the profile is gone', timeout: 60_000}).toBe(404);

  // Left on: the agent e2e runs against this registration.
  await saveAgentToggle(page, '1');
  const again = readRegistration();
  expect(again).toMatchObject({enabled: true, pending: false, reconnect: false, duplicateOf: null});
  await expect.poll(() => profileStatus(page, again.profileUrl!), {timeout: 60_000}).toBe(200);

  for (const [type, value] of Object.entries({
    agentShopId: again.agentShopId,
    profileUrl: again.profileUrl,
    installPrefix: again.installPrefix
  })) {
    test.info().annotations.push({type, description: String(value)});
  }
});
