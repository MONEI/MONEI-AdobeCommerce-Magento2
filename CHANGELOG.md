# Changelog

## <small>2.9.4 (2026-12-29)</small>

* fix: keep an order on hold when its payment succeeds or is reported again (#125) ([0b3442b](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/0b3442b)), closes [#125](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/issues/125)

## <small>2.9.3 (2026-12-29)</small>

* fix: read the payment details on the admin order page with the API key of the order's store (#124) ([0fe900f](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/0fe900f)), closes [#124](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/issues/124)

## <small>2.9.2 (2026-12-29)</small>

* fix: refund, capture and cancel in the admin with the API key of the order's store (#123) ([ec2cef0](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/ec2cef0)), closes [#123](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/issues/123)
* fix: show why MONEI refused a refund (#122) ([cfb6ece](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/cfb6ece)), closes [#122](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/issues/122)

## <small>2.9.1 (2026-12-29)</small>

* fix: give the cart back on the complete page only for the canceled order of the payment (#118) ([5184b14](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/5184b14)), closes [#118](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/issues/118)
* fix: keep an order that a payment holds, and capture an authorization that arrives after a cancel (#117) ([e800e73](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/e800e73)), closes [#117](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/issues/117)
* fix: no error 500 when MONEI refuses a redirect payment (#116) ([21a2534](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/21a2534)), closes [#116](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/issues/116)
* fix: show the texts of all status codes in MONEI's public docs (#119) ([214e04b](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/214e04b)), closes [#119](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/issues/119)
* fix: translate the texts of all status codes (#121) ([938a260](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/938a260)), closes [#121](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/issues/121)
* fix(deps): require monei-php-sdk 2.21.4, which reads answers with new values (#120) ([926afac](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/926afac)), closes [#120](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/issues/120)

## 2.9.0 (2026-12-29)

* feat: store the MONEI payment methods list and check the API key format (#115) ([9097865](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/9097865)), closes [#115](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/issues/115)

## <small>2.8.1 (2026-12-22)</small>

* fix: one place order attempt at a time for the card, and an error for every store failure (#114) ([5fd9dfe](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/5fd9dfe)), closes [#114](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/issues/114)
* fix: show the card error in the split layout and report refusals exactly (#113) ([263ca2c](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/263ca2c)), closes [#113](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/issues/113)

## 2.8.0 (2026-12-22)

* fix: monei_place_order reports a refused card as error, not unknown (#112) ([28078a1](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/28078a1)), closes [#112](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/issues/112)
* feat: WebMCP checkout tools for browser agents, and cent rounding at every payment site (#111) ([8c219d7](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/8c219d7)), closes [#111](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/issues/111)

## <small>2.7.2 (2026-12-21)</small>

* fix: send the agent feed without echo and exit (#110) ([f0ef1e2](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/f0ef1e2)), closes [#110](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/issues/110)

## <small>2.7.1 (2026-12-21)</small>

* fix: drop the monei.js v1 script from the redirect template (#109) ([5148471](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/5148471)), closes [#109](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/issues/109)

## 2.7.0 (2026-12-20)

* feat: sell through AI agents (#108) ([77cb41d](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/77cb41d)), closes [#108](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/issues/108)
* chore: stop tracking internal plans (#107) ([43d1470](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/43d1470)), closes [#107](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/issues/107)

## <small>2.6.2 (2026-11-27)</small>

* fix(deps): require monei-php-sdk 2.18.3 for Connect on MONEI's demo store (#106) ([a05186c](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/a05186c)), closes [#106](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/issues/106)

## <small>2.6.1 (2026-11-26)</small>

* fix: let the pending-orders cron sync authorized orders with MONEI (#105) ([6eac806](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/6eac806)), closes [#105](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/issues/105)
* test: cover v1 callbacks of manual-key stores (#104) ([5566116](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/5566116)), closes [#104](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/issues/104)

## 2.6.0 (2026-11-25)

* feat: connect with MONEI (#103) ([8fac376](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/8fac376)), closes [#103](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/issues/103)

## <small>2.5.5 (2026-11-07)</small>

- fix: keep the express shipping method the shopper picks on the order (#102) ([b463389](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/b463389)), closes [#102](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/issues/102)

## <small>2.5.4 (2026-11-07)</small>

- fix: let MONEI confirm express payments from the store (#101) ([fc3de67](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/fc3de67)), closes [#101](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/issues/101)

## <small>2.5.3 (2026-11-07)</small>

- fix: charge the express shipping option the shopper picks (#100) ([e4f445f](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/e4f445f)), closes [#100](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/issues/100)

## <small>2.5.2 (2026-11-07)</small>

- fix: place PayPal express orders whose payer has only a country (#99) ([655c85b](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/655c85b)), closes [#99](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/issues/99)

## <small>2.5.1 (2026-11-07)</small>

- fix: keep paid order totals when the webhook and the redirect arrive together (#98) ([91b4e1c](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/91b4e1c)), closes [#98](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/issues/98)

## 2.5.0 (2026-11-06)

- feat: link buyers to MONEI customers and erase them with the Magento customer (#97) ([b42554e](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/b42554e)), closes [#97](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/issues/97)

## <small>2.4.4 (2026-10-22)</small>

- fix(deps): require monei-php-sdk 2.13 for bundled Guzzle security fixes (#96) ([54ec319](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/54ec319)), closes [#96](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/issues/96)

## <small>2.4.3 (2026-10-21)</small>

- fix: verify payment amount and currency before settling orders (#95) ([de3bb16](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/de3bb16)), closes [#95](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/issues/95)

## <small>2.4.2 (2026-09-14)</small>

- fix: centre the express OR line in the mini cart ([72e4ed0](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/72e4ed0))

## <small>2.4.1 (2026-09-14)</small>

- fix: skip the express shortcut in the MSRP popup ([becc1d2](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/becc1d2))

## 2.4.0 (2026-09-12)

- fix: product-page express adds once per selection and opens with the cart's total ([4a260a0](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/4a260a0))
- feat: express checkout on the product page ([0184871](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/0184871))
- feat!: express checkout on the cart, mini cart and product page only ([7e302bc](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/7e302bc))
- ci: build the release zip with git archive and export-ignore ([70f3f57](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/70f3f57))

## <small>2.3.1 (2026-09-11)</small>

- fix: express payment allows only the method its order is placed under ([cb86f81](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/cb86f81))
- feat: PayPal in express checkout, express styled after WooCommerce ([62f5b3e](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/62f5b3e))
- ci: pass release zip exclusions on one line so they all apply ([c4bd884](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/c4bd884))

## 2.3.0 (2026-09-11)

- ci: authenticate to repo.magento.com ([5c086bb](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/5c086bb))
- ci: keep tests, docs and analysis config out of the release zip ([3a727ae](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/3a727ae))
- ci: run PHPStan; read-only token, no persisted checkout credentials ([ad3b855](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/ad3b855))
- ci: run PHPUnit and phpcs on every PR without a Magento installation ([0541cd5](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/0541cd5))
- refactor: size the split card frames from style.base, drop the clip ([6163dee](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/6163dee)), closes [MONEI/monei-js#782](https://github.com/MONEI/monei-js/issues/782)
- fix: address review findings on express and CardGroup ([7dbb9b8](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/7dbb9b8))
- fix: express endpoints exchange JSON strings, not arrays ([49a1cd4](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/49a1cd4))
- fix: give CardGroup fields a height ([ba6eab7](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/ba6eab7))
- fix: split card fields match the theme's input; deterministic screenshots ([7efa3f1](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/7efa3f1)), closes [MONEI/monei-js#781](https://github.com/MONEI/monei-js/issues/781)
- fix: stop publishing MONEI API key to the browser ([8058351](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/8058351))
- test: PayPal renders; the suite measured the wrong iframe ([729e2a9](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/729e2a9))
- test: record the pinned render environment for screenshot baselines ([74f8e14](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/74f8e14))
- test: visual regression for checkout payment-method rendering ([7996c92](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/7996c92))
- feat: express checkout configuration ([1cbd92b](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/1cbd92b))
- feat: express on checkout, and server-consistent amounts everywhere ([c8930a3](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/c8930a3))
- feat: express order placement ([5200996](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/5200996))
- feat: express shipping options for the wallet sheet ([d0733c8](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/d0733c8))
- feat: mount express checkout on product, cart and mini cart ([211bf6f](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/211bf6f))
- feat: split card fields as the default layout ([0a532d6](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/0a532d6))
- feat: upgrade to monei.js v3 ([e455910](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/e455910))
- docs: add express checkout, CardGroup and monei.js v3 plan ([4aed128](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/4aed128))
- docs: add express guards and amount cross-check from WooCommerce parity ([e141618](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/e141618))
- docs: record wallet first-option and virtual-cart behaviour in plan ([e7a2e50](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/e7a2e50))
- docs: validate address before CreatePayment, and cover the address scenario in e2e ([b32e7e7](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/b32e7e7))

## <small>2.2.4 (2026-01-23)</small>

- fix: handle race condition when order cancelled but payment succeeds ([7f28ee8](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/7f28ee8))
- fix: update tests for cancelled order restoration feature ([318f273](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/318f273))
- fix: URL encode paymentId in redirect ([85d6e2c](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/85d6e2c))
- chore: remove unused .mcp.json configuration file ([1370c6e](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/1370c6e))

## <small>2.2.3 (2025-09-17)</small>

- fix: remove cache plugins that interfere with Varnish tests ([aea34cb](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/aea34cb))
- fix: resolve checkout API HmacInterface error and code style fixes ([ad783c5](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/ad783c5))
- chore: update CHANGELOG for 2.2.2 PHP 8.4 compatibility fixes ([3305efa](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/3305efa))

## <small>2.2.2 (2025-09-16)</small>

- fix: correct Apple Pay domain verification return type and improve pre-commit hook ([4b992ba](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/4b992ba))
- fix: add explicit nullable types for PHP 8.4 compatibility ([fecb993](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/fecb993))
- fix: PHP 8.4 compatibility - explicit nullable types in JsonValidator ([eff422e](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/eff422e))
- fix: add Monolog 3.x compatibility for Adobe Commerce submission ([69d58f6](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/69d58f6))
- fix: include Magento and PHP versions in user agent ([f58df89](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/f58df89))
- fix: remove non-existent class dependencies ([3527383](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/3527383))

## <small>2.2.1 (2025-05-19)</small>

- fix: cast history comment to string for consistency in PaymentProcessor. Fixes #83 ([baadfd9](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/baadfd9)), closes [#83](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/issues/83)
- chore: remove monei-module-monei-payment.zip file ([2a04ec4](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/2a04ec4))
- chore: update .prettierignore and README for monei-php-sdk version change ([0267324](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/0267324))
- chore: update README to reflect new MONEI PHP SDK version requirement ([1479d59](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/1479d59))

## 2.2.0 (2025-03-25)

- refactor: Enhance InvoiceServiceTest with comprehensive exception handling tests ([3de3626](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/3de3626))
- refactor: Enhance LockManagerTest and PaymentDTOTest for improved clarity and functionality ([afea584](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/afea584))
- refactor: Improve InvoiceServiceTest structure and coverage ([c3de47b](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/c3de47b))
- refactor: Revise ApiExceptionHandlerTest for enhanced clarity and functionality ([f4f1eeb](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/f4f1eeb))
- refactor: Update CSRF validation in Callback controller and improve unit tests ([131bd94](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/131bd94))
- feat: Add comprehensive payment processing tests in PaymentProcessorAdditionalTest ([3c30835](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/3c30835))
- feat: Add testing guidelines document for improved test practices ([db3f0cd](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/db3f0cd))
- feat: Add tests for CSRF validation and exception handling in Callback ([776fb7a](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/776fb7a))
- feat: Add tests for handling invalid and unsupported payment methods ([304999c](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/304999c))
- feat: Add tests for handling validation errors and specific payment methods ([978e756](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/978e756))
- feat: Enhance CallbackTest with comprehensive payment validation scenarios ([f406e0a](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/f406e0a))
- feat: Enhance InvoiceServiceTest with new scenarios and guidelines ([292f5f4](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/292f5f4))
- feat: Refactor payment tests for improved clarity and functionality ([ea7640b](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/ea7640b))
- style: Update monei-payment.css for improved layout and spacing ([77454f2](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/77454f2))
- chore: Remove license badge from README for simplification ([a1ba12d](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/a1ba12d))
- chore: Update README to clarify installation steps and commands ([14f29c1](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/14f29c1))
- chore: Update README to simplify manual installation instructions ([1993180](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/1993180))

## <small>2.1.2 (2025-03-18)</small>

- chore: Update code quality tools and documentation ([0d74922](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/0d74922))
- chore: Update README.md installation instructions for clarity ([62ba8c0](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/62ba8c0))

## <small>2.1.1 (2025-03-18)</small>

- refactor: Remove outdated media queries from monei-payment.css ([f016b91](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/f016b91))
- chore: Update Adobe Listing documentation to include simplified Apple Pay integration ([30b292b](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/30b292b))

## 2.1.0 (2025-03-18)

- feat: Enhance Apple Pay domain verification with store ID support ([f507cac](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/f507cac))
- chore: Enhance README.md with one-line installation command ([4faa048](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/4faa048))
- chore: Revise Adobe Listing documentation for clarity and detail ([30fe67b](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/30fe67b))
- chore: Revise Adobe Listing documentation for enhanced clarity and detail ([a4659b9](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/a4659b9))
- chore: Revise Adobe Listing documentation for improved clarity and detail ([eb8aa25](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/eb8aa25))
- chore: Update Adobe Listing documentation to enhance feature descriptions ([d7bf8cf](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/d7bf8cf))
- chore: Update README.md with additional installation instructions ([593340f](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/593340f))

## <small>2.0.1 (2025-03-18)</small>

- chore: Add area parameter to PaymentMethod for asset handling ([6f752a0](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/6f752a0))
- chore: Enhance README.md with installation instructions and Bitnami support ([25961e1](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/25961e1))
- chore: Update GitHub workflow exclusions ([3c17e49](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/3c17e49))
- chore: Update README.md for command clarity ([ede6f1e](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/ede6f1e))

## 2.0.0 (2025-03-18)

- chore: Clean up configuration and remove Magento stubs ([c118ff6](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/c118ff6))
- chore: Clean up project structure and remove build-related files ([7d0cf90](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/7d0cf90))
- chore: Enhance payment methods handling and update configuration ([71b7288](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/71b7288))
- chore: Refactor project scripts and remove obsolete magento.sh file ([8b74780](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/8b74780))
- chore: Refine GitHub workflow exclusions ([4cdac35](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/4cdac35))
- chore: Remove Apple Pay notice block and related configuration ([c6bc2a9](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/c6bc2a9))
- chore: Remove bin.sh script and update command references ([021fb5e](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/021fb5e))
- chore: Remove Magento stubs file ([285964c](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/285964c))
- chore: Remove obsolete files and update configuration for improved development workflow ([fcdb601](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/fcdb601))
- chore: Remove obsolete PGP signature file to clean up the repository ([274a32b](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/274a32b))
- chore: Remove PHPUnit bootstrap and configuration files ([6729e65](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/6729e65))
- chore: Update code structure and improve logging across various components ([33d1308](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/33d1308))
- chore: Update Composer dependencies and configuration ([f718b31](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/f718b31))
- chore: Update configuration and ignore files for improved development workflow ([84371e9](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/84371e9))
- chore: Update documentation and configuration for Monei payment module ([5bf174c](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/5bf174c))
- chore: Update documentation for Monei payment module scripts ([7f09032](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/7f09032))
- chore: Update Magento command instructions and enhance Monei payment method integration ([e39f26e](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/e39f26e))
- chore: Update Magento configuration and translation files for improved clarity ([5331ec6](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/5331ec6))
- chore: Update package dependencies and GitHub workflow exclusions ([58fe92a](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/58fe92a))
- chore: Update project configuration and dependencies ([9fa258c](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/9fa258c))
- chore: Update project configuration and remove obsolete files ([cac0d03](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/cac0d03))
- chore: Update README for Monei payment module with new development setup and command usage ([576a7f9](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/576a7f9))
- chore: Update release-it configuration for module output type ([da2a3ab](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/da2a3ab))
- chore: Update release-it configuration for module versioning ([add1087](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/add1087))
- refactor: Add deprecated constant for backward compatibility with Monei payment status ([e104ed8](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/e104ed8))
- refactor: Clean up Popup and AccountId classes for improved code structure ([676bfb8](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/676bfb8))
- refactor: Consolidate payment data providers and simplify payment processing ([dc81bdc](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/dc81bdc))
- refactor: Enhance checkout services with improved URL generation and logging ([3a941c5](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/3a941c5))
- refactor: Enhance error handling and user experience in Monei payment module ([c9f9b8f](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/c9f9b8f))
- refactor: Enhance Monei payment vault handling and update documentation ([081be6c](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/081be6c))
- refactor: Enhance Monei payment webhook and callback processing ([025b0cf](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/025b0cf))
- refactor: Enhance order history notification and status management for Monei payments ([26f0d7c](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/26f0d7c))
- refactor: Enhance payment info block and vault payment tokenization with comprehensive logging ([e60121a](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/e60121a))
- refactor: Enhance payment processing and callback handling with unified interfaces ([2e5e835](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/2e5e835))
- refactor: Enhance payment processing with robust order lookup and error handling ([0ae0bc4](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/0ae0bc4))
- refactor: Enhance PHPStan configuration and add static analysis tools ([e2ec613](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/e2ec613))
- refactor: Implement common payment handler utility across Monei payment methods ([a593241](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/a593241))
- refactor: Improve code documentation and formatting across multiple files ([da353f6](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/da353f6))
- refactor: Improve code readability in Monei redirect method ([1a68226](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/1a68226))
- refactor: Improve code style and documentation in Monei payment module ([2591a4d](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/2591a4d))
- refactor: Improve data sanitization in Logger with safer key handling ([f07c552](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/f07c552))
- refactor: Improve error handling and logging in Capture and Refund gateway commands ([f4bdd2b](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/f4bdd2b))
- refactor: Improve error handling and prevent duplicate payments in checkout ([30a48ab](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/30a48ab))
- refactor: Improve logging and error handling in Monei payment services ([77a9b2e](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/77a9b2e))
- refactor: Improve order cancellation process and parameter handling ([56314cc](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/56314cc))
- refactor: Improve order history entry notification for Monei payments ([471da6a](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/471da6a))
- refactor: Improve order processing logic in Cron job ([ff54446](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/ff54446))
- refactor: Improve payment amount handling and add payment validation logic ([db5fb1a](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/db5fb1a))
- refactor: Improve payment capture and processing with enhanced logging and error handling ([de3db33](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/de3db33))
- refactor: Improve payment processing and logging with targeted optimizations ([d1e4a30](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/d1e4a30))
- refactor: Improve payment refund handling and admin payment info display ([1d88972](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/1d88972))
- refactor: Improve readability of data-bind attributes in payment templates ([bef6c74](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/bef6c74))
- refactor: Improve VaultRedirectTest and AbstractServiceTest for better clarity and functionality ([eae7d80](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/eae7d80))
- refactor: Modernize guest payment creation and SDK integration ([9109fb3](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/9109fb3))
- refactor: Modernize Monei payment service classes with SDK integration ([14fc303](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/14fc303))
- refactor: Modernize payment processing and lock management infrastructure ([d329bda](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/d329bda))
- refactor: Optimize import statements and code formatting across multiple files ([f328659](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/f328659))
- refactor: Optimize order lookup and callback signature verification ([4499767](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/4499767))
- refactor: Optimize PHPStan configuration and remove deprecated CaptureService ([d0f3b7b](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/d0f3b7b))
- refactor: Remove author and package annotations from various files ([2d6d006](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/2d6d006))
- refactor: Remove CLAUDE.md and enhance command output handling ([cee5d0c](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/cee5d0c))
- refactor: Remove invoice email capture plugin for Monei payments ([08559d5](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/08559d5))
- refactor: Remove issuing bank display from Monei payment info template ([4a5c771](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/4a5c771))
- refactor: Remove language configuration from Monei payment module ([bfa829a](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/bfa829a))
- refactor: Remove logging of payment info in Monei payment module ([5ac824a](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/5ac824a))
- refactor: Remove OrderPaymentUpdateHistoryAfterCapture plugin and update di.xml configuration ([b562611](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/b562611))
- refactor: Remove redundant logging in payment services ([71548eb](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/71548eb))
- refactor: Remove supported cards section from Monei payment template ([e08aa3d](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/e08aa3d))
- refactor: Remove VSCode configuration and documentation files ([8bef283](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/8bef283))
- refactor: Rename and update payment method code mapping service ([301c657](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/301c657))
- refactor: Rename and update service classes for payment method handling ([3da87cd](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/3da87cd))
- refactor: Reorder authorization code display in admin payment info template ([30dcac0](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/30dcac0))
- refactor: Simplify API error handling with direct parameter translation ([fa99c6b](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/fa99c6b))
- refactor: Simplify callback and signature verification services ([6161300](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/6161300))
- refactor: Simplify CreateLoggedMoneiPaymentInSite service and update DI configuration ([6eb64ed](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/6eb64ed))
- refactor: Simplify error handling in Payment Callback ([83b55f1](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/83b55f1))
- refactor: Simplify logging in Logger class by removing sensitive data handling ([d056468](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/d056468))
- refactor: Simplify logging in Monei payment info retrieval ([6833d44](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/6833d44))
- refactor: Simplify Monei payment info template by removing unnecessary details ([8a84459](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/8a84459))
- refactor: Simplify payment data handling across Monei services ([9007c27](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/9007c27))
- refactor: Simplify payment processing logic in Complete.php and enhance loading script ([fab6133](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/fab6133))
- refactor: Standardize API service classes with enhanced error handling and logging ([082d96f](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/082d96f))
- refactor: Standardize function syntax in Monei payment scripts ([0a7a790](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/0a7a790))
- refactor: Standardize import order and improve code organization ([7c5d321](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/7c5d321))
- refactor: Standardize JSON style configuration for Monei payment methods ([f0dfd21](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/f0dfd21))
- refactor: Standardize logging format across payment-related classes ([afeb796](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/afeb796))
- refactor: Standardize Monei payment status constants and references ([617ad1d](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/617ad1d))
- refactor: Standardize payment information handling and add tokenization support ([71a73a7](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/71a73a7))
- refactor: Standardize payment service interfaces and implementation ([f87f198](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/f87f198))
- refactor: Standardize payment status handling and remove deprecated author tags ([274f93d](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/274f93d))
- refactor: Update @inheritDoc annotations in payment module ([160a5ea](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/160a5ea))
- refactor: Update composer scripts and enhance README documentation ([260ce83](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/260ce83))
- refactor: Update Gateway Command classes to improve type safety and return handling ([152f9ee](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/152f9ee))
- refactor: Update import and dependency injection for Monei payment services ([d56ec4d](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/d56ec4d))
- refactor: Update import and type hints for OrderFactory in payment processing ([076ab86](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/076ab86))
- refactor: Update import statements to use Monei SDK models ([0006228](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/0006228))
- refactor: Update logger import and namespace across multiple services ([c20c5e9](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/c20c5e9))
- refactor: Update Monei payment method code and improve order processing ([38060de](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/38060de))
- refactor: Update Monei payment method handling and templates ([269f6ae](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/269f6ae))
- refactor: Update Monei payment service classes and logger usage ([d5d3f89](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/d5d3f89))
- refactor: Update MONEI SDK payment methods retrieval and API key handling ([c59663c](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/c59663c))
- refactor: Update OrderStatusAfterRefund plugin with MoneiPaymentModuleConfig ([0a47ba7](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/0a47ba7))
- refactor: Update payment routing logic in Complete.php to use payment status ([cc610fb](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/cc610fb))
- refactor: Update project documentation and improve code quality guidelines ([14959e8](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/14959e8))
- refactor: Update service interfaces to use MONEI SDK objects ([d80e2e0](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/d80e2e0))
- refactor: Update VSCode configuration and development tools ([3069125](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/3069125))
- feat: Add available payment methods list to CheckoutConfigProvider and update frontend integration ([d5473d2](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/d5473d2))
- feat: Add configurable email sending for order and invoice ([199b0c5](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/199b0c5))
- feat: Add customer email and name display in Monei payment info template ([4045b30](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/4045b30))
- feat: Add direct payment ID storage on order for improved compatibility ([0dc342b](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/0dc342b))
- feat: Add Discover payment method icon SVG ([56f58fa](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/56f58fa))
- feat: Add dynamic log level configuration for Monei payment operations ([882d114](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/882d114))
- feat: Add localization support for multiple languages in payment module ([4dd193e](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/4dd193e))
- feat: Add new payment-related translations for en_US and es_ES ([df5bec1](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/df5bec1))
- feat: Add new Spanish translations for payment methods and order processing ([b278977](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/b278977))
- feat: Add order status label and configuration plugins ([45795be](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/45795be))
- feat: Add unit tests for payment processing and refund functionalities ([ff1d14b](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/ff1d14b))
- feat: Enhance Apple Pay verification tests with Curl integration ([9b0d900](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/9b0d900))
- feat: Enhance CLI helper and command handling for Monei Payment Module ([3cf9559](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/3cf9559))
- feat: Enhance CLI testing commands and add PHPUnit configuration retrieval ([1ef3ea0](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/1ef3ea0))
- feat: Enhance coverage report display in CLI commands ([9e27ba2](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/9e27ba2))
- feat: Enhance Monei payment method icons and card handling ([9f8cd75](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/9f8cd75))
- feat: Enhance order status label handling for frontend and admin areas ([1ae02fc](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/1ae02fc))
- feat: Enhance payment error handling and introduce new constants ([1d8c911](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/1d8c911))
- feat: Enhance tokenization interface and refund handling ([8e80e0d](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/8e80e0d))
- feat: Implement Apple Pay verification file retrieval using Curl ([66738f8](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/66738f8))
- feat: Implement caching for payment methods in GetPaymentMethods API ([3aa3140](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/3aa3140))
- feat: Implement caching for payment retrieval in GetPayment API ([8a01d1c](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/8a01d1c))
- feat: Implement JSON validation for Monei payment method configurations ([f631922](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/f631922))
- feat: Improve error handling and logging in Monei payment capture process ([622382a](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/622382a))
- feat: Improve logging and debugging in Monei payment module ([b5c0c68](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/b5c0c68))
- feat: Integrate PayPal payment method into Monei module ([c56c4bc](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/c56c4bc))
- feat: Integrate Prettier for code formatting and enhance VS Code settings ([a0c7558](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/a0c7558))
- feat: Introduce loading page and update payment handling for Monei ([cdd5d8d](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/cdd5d8d))
- feat: Introduce new CLI commands and enhance README documentation ([8d76d6b](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/8d76d6b))
- feat: Remove caching mechanism from GetPayment API ([92ce37f](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/92ce37f))
- feat: Update localization files for payment-related messages ([e50a89c](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/e50a89c))
- feat: Update Monei payment module configuration and localization ([741c7c3](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/741c7c3))
- feat: Update payment action labels and configuration ([ce085ce](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/ce085ce))
- feat: Update project documentation and enhance unit test coverage ([d1afbe6](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/d1afbe6))
- fix: Add missing closing parenthesis in OrderInvoiceEmailSent plugin ([c00c4f3](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/c00c4f3))
- fix: Add missing import for Payment Status in Refund command ([ce73947](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/ce73947))
- fix: Adjust payment method icon dimensions for consistency ([d4a46c1](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/d4a46c1))
- fix: Enhance error handling and redirect logic in payment scripts ([8b7acf2](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/8b7acf2))
- fix: Enhance MBWAY payment handling in Complete controller ([9822d38](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/9822d38))
- fix: Ensure snake_case conversion handles non-string keys in AbstractApiService ([7ea4a99](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/7ea4a99))
- fix: Improve error handling and logging in payment methods ([1c727c5](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/1c727c5))
- fix: Improve error handling in VaultRedirect and update request error messages ([6089552](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/6089552))
- fix: Improve error logging in payment method scripts ([0d7dfdb](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/0d7dfdb))
- fix: Retrieve Monei payment ID from payment's additional information ([b4df102](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/b4df102))
- fix: Update button translation binding in Monei card vault template ([257f87c](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/257f87c))
- fix: Update Logger Handler to include missing File driver import ([5a66f11](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/5a66f11))
- fix: Update Monei payment templates and add Knockout dependency ([ec4bdb0](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/ec4bdb0))
- fix: Update payment handling and loading script logic ([015026c](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/015026c))
- test: Add unit tests for various components in Monei payment module ([a8b0111](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/a8b0111))
- test: Enhance unit tests for Monei payment module components ([f0b703d](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/f0b703d))
- test: Fix skipped tests and ensure all API services are properly tested ([3557a67](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/3557a67))
- Revert payment logic ([db18b69](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/commit/db18b69))

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [1.4.2] - Current

Initial release with changelog.
