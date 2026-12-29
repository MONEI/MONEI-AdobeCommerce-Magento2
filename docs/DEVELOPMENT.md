# Development Guide

This document provides comprehensive information for developers working with the MONEI Payment module for Adobe Commerce (Magento 2).

## Local Development Setup

For local development, we recommend using [markshust/docker-magento](https://github.com/markshust/docker-magento) which provides a robust Docker setup for Magento 2 development.

1. First, set up docker-magento:

```bash
# Download the setup script
curl -s https://raw.githubusercontent.com/markshust/docker-magento/master/lib/onelinesetup | bash -s -- magento.test 2.4.6-p3 community
```

2. Clone the MONEI Payment module into the correct directory:

```bash
# Navigate to the module directory
cd src/app/code
mkdir -p Monei/MoneiPayment
git clone https://github.com/MONEI/MONEI-AdobeCommerce-Magento2.git MoneiPayment
cd MoneiPayment
```

3. Install module dependencies and enable it:

```bash
# Install MONEI SDK
bin/composer require monei/monei-php-sdk:^2.18.3

# Enable module and run setup
bin/magento module:enable Monei_MoneiPayment
bin/magento setup:upgrade
bin/magento setup:di:compile
bin/magento cache:flush
bin/magento cache:clean
```

4. The module should now be installed in your local Magento instance at https://magento.test

## Available Commands

For development, you can use the following commands:

```bash
# Code quality
bin/composer cs:lint                   # Run PHPCS code sniffer
bin/composer cs:fix                    # Fix coding standards with PHPCBF
bin/composer analyze                   # Run PHPStan static analysis
bin/composer format:check             # Check formatting with pretty-php
bin/composer format:fix               # Fix formatting with pretty-php
bin/composer fix:all                  # Run all fixers (cs:fix and format:fix)
bin/composer check:all               # Run all code quality checks (cs:lint, analyze, format:check)

# Frontend
yarn format                        # Format frontend code with prettier
yarn test:js                       # Run the checkout JS tests (jsdom, no store needed)

# Magento commands (using helper script)
bin/magento setup:di:compile      # Compile dependency injection
bin/magento setup:upgrade         # Run module upgrades
bin/magento cache:clean           # Clean caches
bin/magento cache:flush           # Flush all caches
bin/magento module:enable Monei_MoneiPayment  # Enable module
```

## Setting Up Cloudflare Tunnel for Payment Callbacks

MONEI sends payment callbacks to your store to update order statuses and process payments. During local development, your server isn't publicly accessible. Cloudflare Tunnel creates a secure tunnel to expose your local environment to the internet, allowing MONEI to send callbacks to your development environment.

### Step 1: Create a Cloudflare Tunnel

1. Log in to the [Cloudflare Zero Trust Dashboard](https://one.dash.cloudflare.com/)
2. Navigate to **Access > Tunnels**
3. Click **Create a tunnel**
4. Name your tunnel (e.g., `monei-magento`) and click **Save tunnel**
5. Copy the tunnel token that is displayed

### Step 2: Configure docker-magento

1. Create a `cloudflare.env` file in the `env` directory of your docker-magento installation:

```bash
# From your docker-magento root directory
mkdir -p env
echo "TUNNEL_TOKEN=your-tunnel-token-here" > env/cloudflare.env
```

2. Add the Cloudflare Tunnel section to your `compose.yaml` file:

```yaml
# Cloudflare tunnel
tunnel:
  container_name: cloudflared-tunnel
  image: cloudflare/cloudflared:latest
  command: tunnel run
  env_file: env/cloudflare.env
```

3. Restart the containers:

```bash
bin/restart
```

### Step 3: Configure Cloudflare Tunnel Service

1. Back in the Cloudflare Zero Trust Dashboard, configure the tunnel:

   - For Service Type, select **HTTPS** from the dropdown
   - For URL, enter your `app.container_name` and port: `monei-magento2-dev:8443`
   - Enable the **No TLS Verify** option (since local certificates are self-signed)

2. Set up a public hostname:
   - Enter a subdomain (e.g., `magento`)
   - Select your domain (e.g., `monei-dev-tunnel.com`)
   - Leave Path empty (optional)
   - Save the configuration

Your local environment will now be accessible at `https://magento.monei-dev-tunnel.com`

### Security Considerations

- **Important**: Do not leave instances with Cloudflare Tunnel enabled running long-term, as your instance is publicly available to the world. Turn off the tunnel container once testing is finished.

## MONEI Dev Environment

MONEI staff can use [MONEI/monei-magento-dev-env](https://github.com/MONEI/monei-magento-dev-env) (private). It is a Magento 2.4.8-p1 store with Luma, built on docker-magento, behind `https://magento.monei-dev-tunnel.com`. Follow its README. The Playwright screenshot baselines are valid only on this stack.

To send calls to MONEI's dev services, set these variables on the PHP-FPM service and in the cron environment. A PHP constant of the same name also works.

| Variable | Value | Effect |
| --- | --- | --- |
| `MONEI_API_ENVIRONMENT` | `dev` | The SDK and the agent shop registration call `https://api.monei-dev.com/v1`. |
| `MONEI_CONNECT_BASE_URL` | `https://oauth.monei-dev.com` | **Connect with MONEI** uses the dev broker. |

Without them, the module calls the production API and broker. A dev key does not work on the production API.

## Agent Sales Test

The agent shop contract that MONEI and the plugins share is `docs/plans/20261130-agent-shop-contract.md`. It is the only tracked file in `docs/plans/`. Code comments cite its sections.

`tests/playwright/specs/agent-connect.spec.ts` connects the store with MONEI on the dev broker, then sets **Sell through AI agents** to Yes, No and Yes again. It checks the agent shop profile at each step. It needs the dev environment above, so it skips when `CI` is set.

Set these variables in the shell that runs it. Do not write them to a file in the repository.

- `MAGENTO_ADMIN_USER`, `MAGENTO_ADMIN_PASSWORD`, `MAGENTO_ADMIN_FRONTNAME`: from the stack's `env/magento.env`.
- `MONEI_E2E_MAGENTO_DIR`: the monei-magento-dev-env checkout. The spec runs `bin/clinotty` there.
- `QA_EMAIL`, `QA_PASSWORD`: the dev dashboard QA user, for the Connect test only. Without them, the Connect test skips and the other tests use the stored keys. Each Connect makes new dev keys.

```bash
yarn test:e2e tests/playwright/specs/agent-connect.spec.ts --project=chromium
```

Never run it with `--trace`: a trace keeps the passwords in its DOM snapshots.

## Troubleshooting

If you encounter issues with the module:

1. Ensure your Magento and PHP versions meet the requirements
2. Check that the module is properly installed and enabled
3. Verify your MONEI API credentials are correct
4. Clear your Magento cache and run setup:upgrade again
5. Check the Magento logs for any error messages

### Common Issues

- **Payment form not loading**: Verify your API key is correctly set in the admin configuration
- **A MONEI method is missing at the checkout**: The method must be on in Magento and in MONEI, and MONEI must allow it in the country of the buyer. The store view needs an Account ID and an API key. Click **Refresh payment methods** in the MONEI settings, or run `bin/magento cache:flush` (`cache:clean` keeps the stored list). Failed calls are in `var/log/monei.log` with the prefix `[PaymentMethods]`
- **Webhook errors**: Check your server's firewall settings and ensure Cloudflare Tunnel is properly configured
- **Compilation errors**: Run `bin/magento setup:di:compile` and check the error log for detailed information
