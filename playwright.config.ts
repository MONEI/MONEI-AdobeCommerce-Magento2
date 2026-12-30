import {defineConfig, devices} from '@playwright/test';
import {config} from 'dotenv';

config({path: ['tests/playwright/.env', 'tests/playwright/.env.local'], quiet: true});

// The store is external - a running Magento behind an HTTPS tunnel - so there
// is no webServer block. See tests/playwright/.env.example.
//
// Baselines are only valid for the pinned render environment: Magento 2.4.8-p1
// with the bundled Luma theme, as installed by monei-magento-dev-env. A plugin's
// render depends on platform and theme versions, so an unpinned store turns
// every upstream release into a baseline break with no attributable cause.
// Regenerate baselines only from that environment, and bump this note when it
// changes.
const baseURL = process.env.MONEI_E2E_BASE_URL ?? 'https://magento.monei-dev-tunnel.com';

// Anchored to the file name: the path of a checkout can contain "webmcp-" too.
const WEBMCP_SPECS = /[\\/]webmcp-[^\\/]*\.spec\.ts$/;

export default defineConfig({
  testDir: './tests/playwright/specs',
  fullyParallel: false,
  forbidOnly: !!process.env.CI,
  // No retries - flaky tests are bugs. Tests must be deterministic.
  retries: 0,
  workers: 1,
  reporter: process.env.CI ? [['github'], ['html', {open: 'never'}]] : 'html',
  timeout: 90_000,
  // Single source of truth for screenshot baselines: macOS (darwin). CI runs on
  // Linux but compares against darwin baselines - the threshold and
  // maxDiffPixelRatio below absorb cross-platform font anti-aliasing drift.
  // Same convention as monei-js.
  snapshotPathTemplate: '{testDir}/{testFilePath}-snapshots/{arg}-{projectName}-darwin{ext}',
  expect: {
    timeout: 20_000,
    toHaveScreenshot: {
      threshold: 0.3,
      // Tight enough that a missing field or wrong colour still fails; loose
      // enough to absorb mac/linux anti-aliasing. Per-test overrides must carry
      // a comment justifying the bump.
      maxDiffPixelRatio: 0.1,
      animations: 'disabled'
    }
  },
  use: {
    baseURL,
    ignoreHTTPSErrors: true,
    trace: 'retain-on-failure',
    screenshot: 'only-on-failure',
    video: 'off'
  },
  projects: [
    {name: 'chromium', testIgnore: WEBMCP_SPECS, use: {...devices['Desktop Chrome']}},
    {name: 'mobile', testIgnore: WEBMCP_SPECS, use: {...devices['Pixel 5']}},
    // The MONEI checkout tools for browser agents (WebMCP): conformance with docs/checkout-tools-contract.md in
    // MONEI/monei-js. The flag turns on `document.modelContext`, which Chromium 159 and later carry.
    {
      name: 'webmcp',
      testMatch: WEBMCP_SPECS,
      retries: 0,
      // A checkout in developer mode, then a payment.
      timeout: 240_000,
      use: {
        ...devices['Desktop Chrome'],
        launchOptions: {args: ['--enable-experimental-web-platform-features']}
      }
    }
  ]
});
