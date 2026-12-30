import {expect, type Frame, type Page} from '@playwright/test';
import {magentoPhp, requireEnv} from './admin';
import {GUEST} from './checkout';

/**
 * Store fixture and tool helpers of the WebMCP checkout tools spec.
 *
 * The fixture adds a 19.99 product and its own product tax class: 21 % in Spain, on the shipping too. Every row and
 * setting is put back after. The carts and the test orders stay. The original settings are kept in the store until they
 * are put back, so the run after an interrupted one restores them too.
 *
 * The orders of a run get their own number prefix. MONEI refuses an order number that is already paid, and stores that
 * share one test account count from the same 000000001.
 */

export const PRODUCT_NAME = 'WebMCP e2e product';
export const TERMS_LABEL = 'I accept the WebMCP e2e terms';

const FIXTURE_CODE = 'webmcp-e2e';

export type StoreFixture = {
  productPath: string;
  productTaxClassId: number;
};

/** Encode a value for a PHP snippet, so no quote or `$` in it is read as code. */
function toPhp(value: unknown): string {
  return `json_decode(base64_decode('${Buffer.from(JSON.stringify(value)).toString('base64')}'), true)`;
}

const CLEAN_CONFIG_CACHE = `
$om->get(\\Magento\\Framework\\App\\Cache\\Manager::class)->clean(['config', 'layout', 'block_html', 'full_page']);`;

/** The condition for the order number settings of store 1, the default store view. */
const ORDER_SEQUENCE = `
$orderSequence = 'meta_id = (SELECT meta_id FROM ' . $db->getTableName('sales_sequence_meta')
    . " WHERE entity_type = 'order' AND store_id = 1) AND is_active = 1";`;

/** The key of the table rate and its price: a rate of the store itself never matches, or stops the fixture. */
const TABLE_RATE = {
  website_id: 1,
  dest_country_id: 'ES',
  dest_region_id: 0,
  dest_zip: GUEST.postcode,
  condition_name: 'package_qty',
  condition_value: 0,
  price: 9
};

const REMOVE_FIXTURE_ROWS = `
$db = $om->get(\\Magento\\Framework\\App\\ResourceConnection::class)->getConnection();
$code = ${toPhp(FIXTURE_CODE)};
$om->get(\\Magento\\Framework\\Registry::class)->register('isSecureArea', true);
$products = $om->get(\\Magento\\Catalog\\Api\\ProductRepositoryInterface::class);
try {
    $products->deleteById($code);
} catch (\\Magento\\Framework\\Exception\\NoSuchEntityException $e) {
    // Nothing is left of an earlier run.
}
$db->delete('tax_calculation_rule', ['code = ?' => $code]);
$db->delete('tax_calculation_rate', ['code = ?' => $code]);
$db->delete('tax_class', ['class_name = ?' => $code]);
$db->delete('checkout_agreement', ['name = ?' => $code]);
$tableRate = ${toPhp(TABLE_RATE)};
$db->delete('shipping_tablerate', array_combine(
    array_map(static fn ($column) => $column . ' = ?', array_keys($tableRate)),
    array_values($tableRate)
));
$flags = $om->get(\\Magento\\Framework\\FlagManager::class);`;

/**
 * Stop before the first write when the settings do not name one store, or when that store takes live payments.
 */
export function assertOwnTestStore(): void {
  const baseUrl = requireEnv('MONEI_E2E_BASE_URL').replace(/\/$/, '');
  const store = magentoPhp<{baseUrl: string; host: string; isTestMode: boolean}>(`
$config = $om->get(\\Monei\\MoneiPayment\\Api\\Config\\MoneiPaymentModuleConfigInterface::class);
echo json_encode([
    'baseUrl' => $om->get(\\Magento\\Store\\Model\\StoreManagerInterface::class)->getStore(1)->getBaseUrl(),
    'host' => gethostname(),
    'isTestMode' => $config->getMode(1) === 1,
]);`);
  console.log(
    `Store under test: ${baseUrl}, writes to container ${store.host} of ${process.env.MONEI_E2E_MAGENTO_DIR}`
  );
  expect(store.baseUrl.replace(/\/$/, ''), 'MONEI_E2E_MAGENTO_DIR is the store at MONEI_E2E_BASE_URL').toBe(baseUrl);
  expect(store.isTestMode, 'the store is in MONEI test mode').toBe(true);
}

/**
 * Add the product, its tax and the 9.00 table rate, and save the settings a test can change.
 */
export function addStoreFixture(configPaths: string[]): StoreFixture {
  return magentoPhp<StoreFixture>(`${REMOVE_FIXTURE_ROWS}
${ORDER_SEQUENCE}
if (!$flags->getFlagData($code)) {
    $flags->saveFlag($code, [
        'configRows' => $db->fetchAll($db->select()->from('core_config_data', ['path', 'value'])
            ->where('scope = ?', 'default')->where('path IN (?)', ${toPhp(configPaths)})),
        'orderPrefix' => $db->fetchOne(
            $db->select()->from('sales_sequence_profile', 'prefix')->where($orderSequence)
        ),
    ]);
}
$db->insert('shipping_tablerate', $tableRate);
$db->update('sales_sequence_profile', ['prefix' => ${toPhp(`E2E${Date.now()}-`)}], $orderSequence);

$db->insert('tax_class', ['class_name' => $code, 'class_type' => 'PRODUCT']);
$taxClassId = (int) $db->lastInsertId();
$rate = $om->create(\\Magento\\Tax\\Model\\Calculation\\Rate::class)->setData([
    'code' => $code, 'tax_country_id' => 'ES', 'tax_region_id' => 0, 'tax_postcode' => '*', 'rate' => 21,
])->save();
$guestTaxClassId = (int) $om->get(\\Magento\\Customer\\Api\\GroupRepositoryInterface::class)->getById(0)->getTaxClassId();
$om->create(\\Magento\\Tax\\Model\\Calculation\\Rule::class)->setData([
    'code' => $code, 'priority' => 0, 'position' => 0, 'calculate_subtotal' => 0,
    'customer_tax_class_ids' => [$guestTaxClassId], 'product_tax_class_ids' => [$taxClassId],
    'tax_rate_ids' => [(int) $rate->getId()],
])->save();

$om->create(\\Magento\\CheckoutAgreements\\Model\\Agreement::class)->setData([
    'name' => $code, 'content' => 'e2e', 'checkbox_text' => ${toPhp(TERMS_LABEL)}, 'is_active' => 1, 'is_html' => 0,
    'mode' => \\Magento\\CheckoutAgreements\\Model\\AgreementModeOptions::MODE_MANUAL, 'stores' => [0],
])->save();

$product = $om->create(\\Magento\\Catalog\\Model\\Product::class);
$product->setData([
    'sku' => $code, 'name' => ${toPhp(PRODUCT_NAME)}, 'type_id' => 'simple', 'price' => 19.99, 'weight' => 1,
    'attribute_set_id' => $product->getDefaultAttributeSetId(), 'status' => 1, 'visibility' => 4,
    'website_ids' => [1], 'tax_class_id' => $taxClassId, 'url_key' => $code,
    'stock_data' => ['use_config_manage_stock' => 1, 'qty' => 1000, 'is_in_stock' => 1],
]);
$productId = (int) $products->save($product)->getId();
// The indexers can be on "Update by Schedule", and then only cron would make the product salable.
$indexers = $om->get(\\Magento\\Framework\\Indexer\\IndexerRegistry::class);
foreach (['cataloginventory_stock', 'catalog_product_price'] as $indexer) {
    $indexers->get($indexer)->reindexRow($productId);
}
echo json_encode([
    'productPath' => '/catalog/product/view/id/' . $productId,
    'productTaxClassId' => $taxClassId,
]);`);
}

/** Remove what addStoreFixture added, also when it failed halfway, and put the settings back. */
export function removeStoreFixture(configPaths: string[]): void {
  magentoPhp(`${REMOVE_FIXTURE_ROWS}${ORDER_SEQUENCE}
$original = $flags->getFlagData($code);
if ($original) {
    $db->update('sales_sequence_profile', ['prefix' => $original['orderPrefix']], $orderSequence);
    $db->delete('core_config_data', ['scope = ?' => 'default', 'path IN (?)' => ${toPhp(configPaths)}]);
    foreach ($original['configRows'] as $row) {
        $db->insert('core_config_data', ['scope' => 'default', 'scope_id' => 0] + $row);
    }
    $flags->deleteFlag($code);
}${CLEAN_CONFIG_CACHE}
echo 'true';`);
}

/** Write settings at default scope. A null removes the row, so the module's own default applies. */
export function setConfig(values: Record<string, string | null>): void {
  magentoPhp(`
$writer = $om->get(\\Magento\\Framework\\App\\Config\\Storage\\WriterInterface::class);
foreach (${toPhp(values)} as $path => $value) {
    $value === null ? $writer->delete($path) : $writer->save($path, $value);
}${CLEAN_CONFIG_CACHE}
echo 'true';`);
}

export function countOrders(): number {
  return magentoPhp<number>(`
$db = $om->get(\\Magento\\Framework\\App\\ResourceConnection::class)->getConnection();
echo json_encode((int) $db->fetchOne('SELECT COUNT(*) FROM sales_order'));`);
}

export type PaidOrder = {
  state: string;
  status: string;
  grandTotal: string;
  payment: {status: string; amount: number; currency: string};
};

/** Read an order of the store and its payment at MONEI. */
export function readOrder(incrementId: string): PaidOrder {
  return magentoPhp<PaidOrder>(`
$order = $om->create(\\Magento\\Sales\\Model\\Order::class)->loadByIncrementId(${toPhp(incrementId)});
$payment = $om->get(\\Monei\\MoneiPayment\\Api\\Service\\GetPaymentInterface::class)
    ->execute((string) $order->getData('monei_payment_id'));
echo json_encode([
    'state' => $order->getState(),
    'status' => $order->getStatus(),
    'grandTotal' => $order->getBaseGrandTotal(),
    'payment' => [
        'status' => $payment->getStatus(), 'amount' => $payment->getAmount(), 'currency' => $payment->getCurrency(),
    ],
]);`);
}

/**
 * Collect every `console.warn` from monei.js, filled while the page runs. A warning means that the adapter returned a
 * shape the contract refuses. Every monei.js warning starts with `[MONEI]`.
 */
export function collectMoneiWarnings(page: Page): string[] {
  const warnings: string[] = [];
  page.on('console', (message) => {
    if (message.type() === 'warning' && message.text().startsWith('[MONEI]')) {
      warnings.push(message.text());
    }
  });

  return warnings;
}

/** Names of the tools this document registered. */
export function listToolNames(target: Page | Frame): Promise<string[]> {
  return target.evaluate(async () => {
    const modelContext = (document as any).modelContext;
    return modelContext ? (await modelContext.getTools()).map((tool: {name: string}) => tool.name) : [];
  });
}

export async function waitForTool(target: Page | Frame, name: string): Promise<void> {
  await expect.poll(() => listToolNames(target), {timeout: 60_000}).toContain(name);
}

/**
 * Call a tool as the browser does and parse its JSON answer. Chromium takes the input as an object and returns the
 * result as a JSON string.
 */
export async function callTool(target: Page | Frame, name: string, input: object = {}): Promise<any> {
  const text = await target.evaluate(
    async ({toolName, toolInput}) => {
      const modelContext = (document as any).modelContext;
      const tool = (await modelContext.getTools()).find((entry: {name: string}) => entry.name === toolName);
      if (!tool) {
        throw new Error(`No tool ${toolName}`);
      }
      return JSON.parse(await modelContext.executeTool(tool, toolInput)).content[0].text as string;
    },
    {toolName: name, toolInput: input}
  );

  return JSON.parse(text);
}

/** The MONEI card frame with this title, once it has registered the tool: then its field accepts input. */
export async function findToolFrame(page: Page, frameTitle: string, toolName: string): Promise<Frame> {
  const element = await page.locator(`iframe[title="${frameTitle}"]`).elementHandle();
  const frame = (await element!.contentFrame())!;
  // The empty document of a new frame has no permission for tools.
  await frame.waitForURL((url) => url.protocol === 'https:');
  await waitForTool(frame, toolName);

  return frame;
}

/**
 * Keep the module's adapter in `window.moneiTestAdapter`, so a test can call it directly.
 *
 * Magento loads monei.js as an AMD module, so there is no `window.monei` to wrap before the page runs. The
 * module's component gives the same adapter each time it runs: run it once more with the public
 * `registerCheckoutTools` wrapped. The tools that are already registered stay.
 */
export function keepCheckoutAdapter(page: Page): Promise<void> {
  return page.evaluate(
    () =>
      new Promise<void>((resolve, reject) => {
        (window as any).require(
          ['moneijs', 'Monei_MoneiPayment/js/webmcp/checkout-tools'],
          (monei: any, initCheckoutTools: () => void) => {
            const register = monei.registerCheckoutTools;
            monei.registerCheckoutTools = (adapter: object) => {
              (window as any).moneiTestAdapter = adapter;
            };
            initCheckoutTools();
            monei.registerCheckoutTools = register;
            resolve();
          },
          reject
        );
      })
  );
}

/** Call `placeOrder` of the kept adapter as monei.js does: a settled summary read, then the submit. */
export function placeOrderWithAdapter(page: Page, method: string): Promise<{status: string; message?: string}> {
  return page.evaluate(async (expectedMethod) => {
    const adapter = (window as any).moneiTestAdapter;
    await adapter.getCheckout();
    return adapter.placeOrder({method: expectedMethod});
  }, method);
}
