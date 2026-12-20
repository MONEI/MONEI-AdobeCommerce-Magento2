import {execFileSync} from 'node:child_process';
import {expect, type Locator, type Page} from '@playwright/test';

/**
 * Read a required setting. Never print the value: most of these are credentials.
 */
export function requireEnv(name: string): string {
  // A pasted secret often ends in a newline, which turns a good password into a refusal.
  const value = (process.env[name] ?? '').trim();
  if (!value) {
    throw new Error(`${name} is not set. See tests/playwright/.env.example.`);
  }

  return value;
}

/**
 * Set an input's value without `fill`: the HTML report shows a `fill` value in the step title, and not an
 * `evaluate` argument. A trace still holds the value in its DOM snapshots, so a spec that calls this turns
 * trace off. The native setter and an input event also reach a React-controlled field.
 */
export async function fillSecret(field: Locator, value: string): Promise<void> {
  await field.evaluate((element, secret) => {
    const input = element as HTMLInputElement;
    Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value')!.set!.call(input, secret);
    input.dispatchEvent(new Event('input', {bubbles: true}));
    input.dispatchEvent(new Event('change', {bubbles: true}));
  }, value);
}

export async function loginAdmin(page: Page): Promise<void> {
  await page.goto(`/${requireEnv('MAGENTO_ADMIN_FRONTNAME')}/`);
  await page.locator('#username').fill(requireEnv('MAGENTO_ADMIN_USER'));
  await fillSecret(page.locator('#login'), requireEnv('MAGENTO_ADMIN_PASSWORD'));
  await page.locator('.action-login').click();
  await expect(page.locator('#menu-magento-backend-stores'), 'the admin accepted the credentials').toBeAttached({
    timeout: 60_000
  });
}

/**
 * Open Stores > Configuration > Sales > Payment Methods with the MONEI group expanded, at default scope.
 *
 * Through the menu links, not a typed URL: with "Add Secret Key to URLs" on, a typed admin URL lands on the
 * dashboard.
 */
export async function openMoneiConfig(page: Page): Promise<void> {
  await page.goto(`/${requireEnv('MAGENTO_ADMIN_FRONTNAME')}/`);
  await page.goto((await page.locator('a[href*="/system_config/"]').first().getAttribute('href'))!);
  await page.goto((await page.locator('a[href*="/section/payment/"]').first().getAttribute('href'))!);
  const mode = page.locator('select[id$="_monei_mode"]');
  await expect(mode).toBeAttached({timeout: 60_000});
  // Magento remembers per admin user whether a group is open.
  if (!(await mode.isVisible())) {
    await page.locator('a[id$="_monei-head"]').click();
  }
  await expect(mode).toBeVisible();
}

export async function saveConfig(page: Page): Promise<void> {
  await page.locator('#save').click();
  await expect(page.locator('.message-success')).toContainText('You saved the configuration', {timeout: 60_000});
}

/**
 * Run a PHP snippet in the Magento container of monei-magento-dev-env, after the Magento bootstrap, with `$om` set
 * to the object manager. The snippet echoes one JSON value; it must never echo a key or a secret.
 *
 * The container's environment carries MONEI_API_ENVIRONMENT=dev, as the PHP-FPM workers have it.
 */
export function magentoPhp<T>(snippet: string): T {
  const script = [
    '<?php',
    "require '/var/www/html/app/bootstrap.php';",
    '$om = \\Magento\\Framework\\App\\Bootstrap::create(BP, $_SERVER)->getObjectManager();',
    "$om->get(\\Magento\\Framework\\App\\State::class)->setAreaCode('adminhtml');",
    snippet
  ].join('\n');
  const output = execFileSync('bin/clinotty', ['php'], {
    cwd: requireEnv('MONEI_E2E_MAGENTO_DIR'),
    input: script,
    encoding: 'utf8',
    stdio: ['pipe', 'pipe', 'pipe'],
    timeout: 120_000
  });

  return JSON.parse(output.trim().split('\n').pop()!) as T;
}
