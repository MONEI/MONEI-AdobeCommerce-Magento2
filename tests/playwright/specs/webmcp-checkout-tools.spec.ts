import {expect, test, type Page} from '@playwright/test';
import {GUEST, addProductToCart, reachPaymentStep, selectMethod} from '../helpers/checkout';
import {
  PRODUCT_NAME,
  TERMS_LABEL,
  addStoreFixture,
  assertOwnTestStore,
  callTool,
  collectMoneiWarnings,
  countOrders,
  findToolFrame,
  keepCheckoutAdapter,
  listToolNames,
  placeOrderWithAdapter,
  readOrder,
  removeStoreFixture,
  setConfig,
  waitForTool,
  type StoreFixture
} from '../helpers/webmcp';

/**
 * WebMCP checkout tools on the Magento checkout: the nine conformance scenarios of docs/checkout-tools-contract.md in
 * MONEI/monei-js, by their exact names, with the multi-step recipes. Two more rows cover the card step of 2.8.1.
 *
 * Expected on an HTTPS store: 11 passed, 0 skipped. On a store that is not HTTPS, the two tests that pay skip (3D
 * Secure): 9 passed, 2 skipped. The MONEI test account must offer card, Bizum and Google Pay.
 *
 * It runs against the released monei.js, or the build in MONEI_JS_LOCAL. Every test fails on a `console.warn` from
 * monei.js. Settings: see tests/playwright/.env.example.
 */

// The MONEI test card that has no 3D Secure challenge of its own.
const CARD = {number: '4444444444444414', expiry: '1234', cvc: '123'};

// The second host is the one of the dev API.
const PAYMENT_PAGE = /^https:\/\/secure\.monei(-dev)?\.com\/payments\//;
const CARD_FRAME = 'iframe[title="monei_card_input"], iframe[title="monei_card_number"]';

const FLAT_RATE = 'flatrate_flatrate';
const TABLE_RATE = 'tablerate_bestway';

/** The settings each test starts from. The shipping tax class is added when the fixture has made it. */
const BASE_CONFIG = {
  'payment/monei/active': '1',
  'payment/monei/webmcp_enabled': '1',
  'payment/monei_card/active': '1',
  'payment/monei_card/card_input_layout': 'split',
  'payment/monei_bizum/active': '1',
  'payment/monei_google_apple/active': '1',
  'payment/checkmo/active': '1',
  'checkout/options/enable_agreements': '0',
  'tax/calculation/price_includes_tax': '0',
  'tax/calculation/shipping_includes_tax': '0',
  'tax/calculation/based_on': 'shipping',
  'carriers/flatrate/active': '1',
  'carriers/flatrate/type': 'O',
  'carriers/flatrate/price': '7',
  'carriers/tablerate/active': '1',
  'carriers/tablerate/condition_name': 'package_qty'
};
const SHIPPING_TAX_CLASS = 'tax/classes/shipping_tax_class';
const CONFIG_PATHS = [...Object.keys(BASE_CONFIG), SHIPPING_TAX_CLASS];

// With the embedded card off, the method that opens the MONEI payment page stands for the card.
const REDIRECT_CARD = {'payment/monei_card/active': '0'};

const HTTPS_SKIP_REASON = 'The store is not HTTPS: 3D Secure returns to an https origin.';
const isHttpsStore = (process.env.MONEI_E2E_BASE_URL ?? '').startsWith('https://');

let isOwnStore = false;
let fixture: StoreFixture;
let warnings: string[];

const isPaymentInformationUrl = (url: URL) => /\/V1\/guest-carts\/[^/]+\/payment-information$/.test(url.pathname);
const isShippingInformationUrl = (url: URL) => url.pathname.endsWith('/shipping-information');
const isCreatePaymentUrl = (url: URL) => url.pathname.endsWith('/createmoneipaymentinsite');

/** The POST requests to an endpoint, filled while the page runs. */
function watchPosts(page: Page, isMatch: (url: URL) => boolean): string[] {
  const requests: string[] = [];
  page.on('request', (request) => {
    if (request.method() === 'POST' && isMatch(new URL(request.url()))) {
      requests.push(request.url());
    }
  });

  return requests;
}

/** Drive a guest cart with the fixture product and the 7.00 rate to the payment step. */
async function openPaymentStep(page: Page): Promise<void> {
  await addProductToCart(page, fixture.productPath);
  await reachPaymentStep(page, FLAT_RATE);
  await waitForTool(page, 'monei_place_order');
  // The step opens before its methods are drawn, and the tools report only the methods on the page.
  await expect(page.locator('#monei_bizum')).toBeVisible({timeout: 30_000});
}

async function selectEmbeddedCard(page: Page): Promise<void> {
  await selectMethod(page, 'monei_card');
  await expect(page.locator(CARD_FRAME)).toBeVisible({timeout: 60_000});
}

const fillCardholderName = (page: Page) =>
  page.locator('#monei-insite-cardholder-name').fill(`${GUEST.firstname} ${GUEST.lastname}`);

/** The frames of the split card layout and the tool that fills each one. */
const CARD_PARTS = [
  {frame: 'monei_card_number', tool: 'fill_card_number', input: {number: CARD.number}},
  {frame: 'monei_card_expiry', tool: 'fill_card_expiry', input: {expiry: CARD.expiry}},
  {frame: 'monei_card_cvc', tool: 'fill_card_cvc', input: {cvc: CARD.cvc}}
];

async function fillSplitCard(page: Page): Promise<void> {
  for (const {frame, tool, input} of CARD_PARTS) {
    await callTool(await findToolFrame(page, frame, tool), tool, input);
  }
}

/**
 * Wait for the success page and check the order in the store and its payment at MONEI.
 *
 * The MONEI account can ask for 3D Secure with any test card, so this completes the challenge simulator when it shows.
 * An early click can land before the simulator listens, so it clicks until the page leaves the checkout.
 */
async function expectPaidOrder(page: Page): Promise<void> {
  await expect(async () => {
    const challenge = page.frames().find((frame) => PAYMENT_PAGE.test(frame.url()));
    await challenge?.getByRole('button', {name: 'Complete'}).click({timeout: 2000});
    expect(page.url()).toContain('/checkout/onepage/success');
  }).toPass({timeout: 120_000, intervals: [1000]});
  const incrementId = (await page.locator('.checkout-success p > span').first().innerText()).trim();
  test.info().annotations.push({type: 'paid order', description: incrementId});
  // 19.99 + 4.20 tax, 7.00 shipping + 1.47 tax. Truncated instead of rounded, 32.66 is 3265.
  expect(readOrder(incrementId)).toEqual({
    state: 'processing',
    status: 'monei_succeeded',
    grandTotal: '32.6600',
    payment: {status: 'SUCCEEDED', amount: 3266, currency: 'EUR'}
  });
}

const readSummary = (page: Page) => callTool(page, 'monei_get_checkout_summary');

test.beforeAll(() => {
  assertOwnTestStore();
  isOwnStore = true;
  fixture = addStoreFixture(CONFIG_PATHS);
});

test.afterAll(() => {
  if (isOwnStore) {
    removeStoreFixture(CONFIG_PATHS);
  }
});

test.beforeEach(async ({page}) => {
  setConfig({...BASE_CONFIG, [SHIPPING_TAX_CLASS]: String(fixture.productTaxClassId)});
  warnings = collectMoneiWarnings(page);
  const localMoneiJs = process.env.MONEI_JS_LOCAL?.trim();
  if (localMoneiJs) {
    await page.route('**/v3/monei.js*', (route) =>
      route.fulfill({path: localMoneiJs, contentType: 'application/javascript'})
    );
  }
});

test.afterEach(() => {
  expect(warnings, 'console.warn from monei.js').toEqual([]);
});

// Bug: the summary differs from what the module charges, so an agent confirms one amount and the buyer pays another.
test('summary totals equal the MONEI amount', async ({page}) => {
  await openPaymentStep(page);

  // 19.99 + 4.20 tax, 7.00 shipping + 1.47 tax. Truncated instead of rounded, 32.66 is 3265.
  expect(await readSummary(page)).toMatchObject({
    currency: 'EUR',
    amountTotal: 3266,
    amountShipping: 847,
    amountTax: 567,
    lineItems: [{name: PRODUCT_NAME, quantity: 1, amountTotal: 2419}],
    testMode: true
  });
});

// Bug: the agent selects another method than asked, or the summary offers a wallet that the page does not show.
test('select_payment_method selects Bizum', async ({page}) => {
  await openPaymentStep(page);
  const flows = (await readSummary(page)).paymentMethods.map((entry: {method: string; flow: string}) => [
    entry.method,
    entry.flow
  ]);
  expect(flows).toContainEqual(['card', 'embedded']);
  expect(flows).toContainEqual(['bizum', 'embedded']);
  // One Magento method for both wallets. Chromium has no Apple Pay, so the page shows Google Pay.
  expect(flows).toContainEqual(['googlePay', 'click']);
  expect(flows).not.toContainEqual(['applePay', 'click']);

  expect(await callTool(page, 'monei_select_payment_method', {method: 'bizum'})).toHaveProperty('selected', 'bizum');
  expect((await readSummary(page)).selectedPaymentMethod).toBe('bizum');
  await expect(page.locator('#monei_bizum')).toBeChecked();
});

// Bug: an untouched empty field of the payment step is not reported, so the agent submits and the store refuses it.
test('place_order with an untouched empty required field returns not_ready', async ({page}) => {
  setConfig({'checkout/options/enable_agreements': '1'});
  await openPaymentStep(page);
  await selectMethod(page, 'monei_card');

  expect(await callTool(page, 'monei_place_order')).toMatchObject({
    status: 'not_ready',
    missing: [
      {field: 'monei-insite-cardholder-name', label: 'Name on card'},
      {field: expect.stringMatching(/^agreement\[\d+]$/), label: TERMS_LABEL}
    ]
  });
});

// Bug: the adapter finds no button for a redirect method, or its order never reaches the MONEI payment page.
test('place_order on a redirect method opens the MONEI payment page', async ({page}) => {
  setConfig(REDIRECT_CARD);
  await openPaymentStep(page);
  await selectMethod(page, 'monei');

  expect((await callTool(page, 'monei_place_order')).status).toBe('submitted');
  await page.waitForURL(PAYMENT_PAGE, {timeout: 60_000});
});

// Bug: a failed submit locks the agent out (the in-flight flag stays set), or the retry never reaches the store.
test('place_order works again after a refused submit', async ({page}) => {
  setConfig(REDIRECT_CARD);
  await openPaymentStep(page);
  await selectMethod(page, 'monei');
  const ordersBefore = countOrders();
  let blockedCount = 0;
  await page.route(isPaymentInformationUrl, (route) => {
    if (route.request().method() !== 'POST' || blockedCount > 0) {
      return route.continue();
    }
    blockedCount++;
    return route.abort();
  });

  expect((await callTool(page, 'monei_place_order')).status).toBe('submitted');
  await expect(page.locator('.payment-method._active .message.error')).toBeVisible();
  expect(blockedCount).toBe(1);
  expect(countOrders()).toBe(ordersBefore);

  expect((await callTool(page, 'monei_place_order')).status).toBe('submitted');
  await page.waitForURL(PAYMENT_PAGE, {timeout: 60_000});
});

// Bug: the card an agent fills never becomes a paid order, or MONEI charges another amount than the summary.
test('place_order after fill_card pays the test order', async ({page}) => {
  test.skip(!isHttpsStore, HTTPS_SKIP_REASON);
  setConfig({'payment/monei_card/card_input_layout': 'single'});
  await openPaymentStep(page);
  await expect(page.locator('#monei_card')).toBeVisible({timeout: 30_000});
  expect(await callTool(page, 'monei_select_payment_method', {method: 'card'})).toHaveProperty('selected', 'card');
  await callTool(await findToolFrame(page, 'monei_card_input', 'fill_card'), 'fill_card', CARD);
  await fillCardholderName(page);

  expect(await readSummary(page)).toMatchObject({amountTotal: 3266, selectedPaymentMethod: 'card', missing: []});
  expect((await callTool(page, 'monei_place_order')).status).toBe('submitted');
  await expectPaidOrder(page);
});

// Bug: the opt-out leaks the tools, the origin-trial token or `tools` in the card frame. The first load, with no
// setting row as on a store upgraded from an older module, shows that each one is there when the setting is on.
test('setting off: no checkout tools, no origin-trial meta, no tools in the card frame allow attribute', async ({
  page
}) => {
  const originTrialMeta = page.locator('meta[http-equiv="origin-trial"]');
  const cardFrame = page.locator(CARD_FRAME);
  setConfig({'payment/monei/webmcp_enabled': null});
  await openPaymentStep(page);
  await selectEmbeddedCard(page);
  await expect(cardFrame).toHaveAttribute('allow', /tools/);
  await expect(originTrialMeta).toHaveCount(1);

  setConfig({'payment/monei/webmcp_enabled': '0'});
  await page.reload();
  await selectEmbeddedCard(page);
  await expect(cardFrame).not.toHaveAttribute('allow', /tools/);
  await expect(originTrialMeta).toHaveCount(0);
  expect((await listToolNames(page)).filter((name) => name.startsWith('monei_'))).toEqual([]);
});

// Bug: the summary answers with the old total while the store saves the new shipping method.
test('summary during a shipping change waits for the new total', async ({page}) => {
  await openPaymentStep(page);
  expect((await readSummary(page)).amountTotal).toBe(3266);

  await page.locator('.opc-progress-bar-item').first().click();
  await page.locator(`input[value="${TABLE_RATE}"]`).check();
  let release = () => {};
  const released = new Promise<void>((resolve) => (release = resolve));
  const held = new Promise<void>((markHeld) =>
    page.route(isShippingInformationUrl, async (route) => {
      markHeld();
      await released;
      await route.continue();
    })
  );
  await page.locator('button.continue').click();
  await held;

  let isAnswered = false;
  const summary = readSummary(page).then((answer) => {
    isAnswered = true;
    return answer;
  });
  await page.waitForTimeout(1000);
  expect(isAnswered).toBe(false);

  release();
  // 19.99 + 4.20 tax, 9.00 shipping + 1.89 tax.
  expect((await summary).amountTotal).toBe(3508);
});

// Bug: the adapter clicks for a method that the buyer changed after monei.js validated the summary.
test('place_order refuses when the live method differs from the validated one', async ({page}) => {
  setConfig(REDIRECT_CARD);
  const orderRequests = watchPosts(page, isPaymentInformationUrl);
  await openPaymentStep(page);
  await keepCheckoutAdapter(page);
  await selectMethod(page, 'checkmo');
  const ordersBefore = countOrders();

  // The message pins the recheck: without it, the adapter finds no MONEI button for checkmo and also sends nothing.
  expect(await placeOrderWithAdapter(page, 'card')).toEqual({
    status: 'error',
    message: 'The payment method selected on the page changed. Read the summary again.'
  });
  await page.waitForTimeout(1000);
  expect(orderRequests).toEqual([]);
  expect(countOrders()).toBe(ordersBefore);
});

// Bug: a card that its own frame refuses reads as `unknown`, "do not submit again", so the agent stops although the
// store got nothing (https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/pull/112, and /pull/113 in this layout).
test('place_order with an empty card returns error, and pays after the card is filled', async ({page}) => {
  test.skip(!isHttpsStore, HTTPS_SKIP_REASON);
  const createRequests = watchPosts(page, isCreatePaymentUrl);
  await openPaymentStep(page);
  await selectEmbeddedCard(page);
  await fillCardholderName(page);
  await Promise.all(CARD_PARTS.map(({frame, tool}) => findToolFrame(page, frame, tool)));

  expect((await callTool(page, 'monei_place_order')).status).toBe('error');
  await expect(page.locator('#monei-insite-card-error')).not.toBeEmpty();
  expect(createRequests).toEqual([]);

  await fillSplitCard(page);
  expect((await callTool(page, 'monei_place_order')).status).toBe('submitted');
  await expectPaidOrder(page);
});

// Bug: a second submit while a card order runs sends a second payment, from the agent or from a buyer who selects the
// card again and presses Enter; or a store failure leaves the button locked
// (https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/pull/114).
test('place_order sends one card payment at a time, and works again after a store failure', async ({page}) => {
  const createRequests = watchPosts(page, isCreatePaymentUrl);
  await openPaymentStep(page);
  await keepCheckoutAdapter(page);
  await selectEmbeddedCard(page);
  await fillCardholderName(page);
  await fillSplitCard(page);
  let release = () => {};
  const released = new Promise<void>((resolve) => (release = resolve));
  await page.route(isCreatePaymentUrl, async (route) => {
    await released;
    await route.fulfill({status: 500, contentType: 'text/html', body: '<h1>Error</h1>'});
  });

  expect((await callTool(page, 'monei_place_order')).status).toBe('submitted');
  expect(await placeOrderWithAdapter(page, 'card')).toEqual({
    status: 'error',
    message: 'The store checkout is busy. Try again in a moment.'
  });
  // The DOM click of the Enter key: the locked button only takes no pointer.
  await page.evaluate(() => {
    document.querySelector<HTMLElement>('#monei_card')!.click();
    document.querySelector<HTMLElement>('.payment-method._active button.checkout')!.click();
  });
  await page.waitForTimeout(1000);
  expect(createRequests).toHaveLength(1);

  release();
  await expect(page.locator('.messages .message.error:visible')).toBeVisible();
  expect((await callTool(page, 'monei_place_order')).status).toBe('submitted');
  await expect.poll(() => createRequests.length).toBe(2);
});
