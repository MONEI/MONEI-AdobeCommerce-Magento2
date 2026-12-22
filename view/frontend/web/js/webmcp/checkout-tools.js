/**
 * MONEI checkout tools for browser agents (WebMCP) on the Magento checkout.
 *
 * Contract v1: docs/checkout-tools-contract.md in MONEI/monei-js. monei.js owns the tools, validates every
 * answer and refuses saved cards, wallets and non-MONEI methods before it calls placeOrder. This module only
 * reads and drives the checkout. Amounts come from the quote totals the payment is created from, converted as
 * the module converts them (MoneiAmount::toMinorUnits), so the summary equals the charge.
 *
 * Loaded on the checkout page only while "WebMCP for browser agents" is on.
 *
 * php version 8.1
 * @author    Monei <support@monei.com>
 * @copyright 2023 Monei
 * @link      https://monei.com/
 */
define([
  'jquery',
  'uiRegistry',
  'Magento_Checkout/js/model/quote',
  'Magento_Checkout/js/model/totals',
  'Magento_Checkout/js/model/payment-service',
  'Magento_Checkout/js/model/step-navigator',
  'Monei_MoneiPayment/js/webmcp/totals-requests',
  'moneijs'
], function ($, registry, quote, totals, paymentService, stepNavigator, totalsRequests, monei) {
  'use strict';

  // getCheckout waits at most 10 s for settled totals, placeOrder at most 15 s for a clear reaction.
  // monei.js stops at 20 s.
  var SETTLE_TIMEOUT_MS = 10000;
  var REACTION_TIMEOUT_MS = 15000;
  var POLL_MS = 100;

  var BUSY_MESSAGE = 'The store checkout is busy. Try again in a moment.';
  var METHOD_CHANGED_MESSAGE = 'The payment method selected on the page changed. Read the summary again.';
  var SAVED_CARD_MESSAGE = 'A saved card is selected on the page. The buyer must confirm it.';
  var NOT_SHOWN_MESSAGE = 'This payment method is not shown on the store checkout.';
  var NOT_SELECTED_MESSAGE = 'The store did not select this payment method. Read the page.';
  var NO_BUTTON_MESSAGE = 'The place order button is not available. Read the page.';
  var PAYMENT_STEP_MESSAGE = 'The payment step of the store checkout is not open. Complete the shipping step first.';
  var RECALCULATING_MESSAGE = 'The store checkout is still recalculating. Reload the page.';
  var CARD_REFUSED_MESSAGE = 'The card step refused the order. Read the card fields on the page.';
  var NO_REACTION_RESULT = {
    status: 'unknown',
    message: 'No clear reaction from the store. Read the page and do not submit again.'
  };

  var VAULT_PREFIX = 'monei_cc_vault_';
  var REDIRECT_GATEWAY = 'monei';
  var CARD_GATEWAY = 'monei_card';
  // Split layout, then single layout: the field the card renderer marks when the card frame refuses the card.
  var CARD_REFUSED_MARK = '#monei-insite-card-number.is-invalid, #monei-insite-card-input.is-invalid';
  var WALLET_GATEWAY = 'monei_google_apple';
  var STEPS_ROOT = '#checkoutSteps';

  // Store requests that mean the order went to the store: the redirect methods save the payment information
  // and leave, the embedded card creates the MONEI payment once the card frame returned a token.
  var SUBMIT_URL = /\/payment-information|\/createmoneipaymentinsite/;

  // Magento payment method code -> contract payment methods and flow. The wallet gateway stands for the one
  // wallet its renderer shows (readGatewayMethods). The "other payment methods" gateway opens the MONEI
  // payment page with every method, so it stands for card only when the card gateway is not offered.
  var GATEWAYS = {
    monei_card: {methods: ['card'], flow: 'embedded'},
    monei_bizum: {methods: ['bizum'], flow: 'embedded'},
    monei_google_apple: {methods: ['applePay', 'googlePay'], flow: 'click'},
    monei_paypal: {methods: ['paypal'], flow: 'click'},
    monei_mbway_redirect: {methods: ['mbway'], flow: 'redirect'},
    monei_multibanco_redirect: {methods: ['multibanco'], flow: 'redirect'},
    monei: {methods: ['card'], flow: 'redirect'}
  };

  var WALLET_GATEWAY = 'monei_google_apple';

  /**
   * The methods a gateway stands for on this page. The wallet renderer (monei-google-apple-method.js) shows
   * Apple Pay where the browser can pay with it, else Google Pay, and hides itself when that wallet is off.
   * @param {string} gateway - Magento payment method code
   * @return {string[]} Contract payment methods, empty when the renderer shows nothing
   */
  var readGatewayMethods = function (gateway) {
    if (gateway !== WALLET_GATEWAY) {
      return GATEWAYS[gateway].methods;
    }
    var config = (window.checkoutConfig.payment || {})[WALLET_GATEWAY] || {};
    var isApplePaySupported = Boolean(window.ApplePaySession && window.ApplePaySession.canMakePayments());

    if (isApplePaySupported) {
      return config.isEnabledApplePay ? ['applePay'] : [];
    }
    return config.isEnabledGooglePay ? ['googlePay'] : [];
  };

  var toMoneiAmount = function (value) {
    return Math.round(Number(value || 0) * 100);
  };

  var readAvailableGateways = function () {
    var codes = paymentService.getAvailablePaymentMethods().map(function (method) {
      return method.method;
    });

    return codes.filter(function (code) {
      if (!GATEWAYS.hasOwnProperty(code) || readGatewayMethods(code).length === 0) {
        return false;
      }
      return code !== REDIRECT_GATEWAY || codes.indexOf(CARD_GATEWAY) === -1;
    });
  };

  var findGatewayFor = function (method) {
    var gateways = readAvailableGateways();

    for (var i = 0; i < gateways.length; i++) {
      if (readGatewayMethods(gateways[i]).indexOf(method) !== -1) {
        return gateways[i];
      }
    }
    return null;
  };

  /**
   * @return {{gateway: ?string, method: ?string, isSavedCard: boolean}} The payment method of the quote
   */
  var readSelection = function () {
    var code = quote.paymentMethod() ? quote.paymentMethod().method : null;

    if (code && code.indexOf(VAULT_PREFIX) === 0) {
      return {gateway: code, method: findGatewayFor('card') ? 'card' : null, isSavedCard: true};
    }
    if (!code || readAvailableGateways().indexOf(code) === -1) {
      return {gateway: code, method: null, isSavedCard: false};
    }
    return {gateway: code, method: readGatewayMethods(code)[0], isSavedCard: false};
  };

  var findRenderer = function (gateway) {
    return (
      registry.get(function (component) {
        return Boolean(
          component &&
            component.item &&
            component.item.method === gateway &&
            typeof component.selectPaymentMethod === 'function'
        );
      }) || null
    );
  };

  var isRendererBusy = function (renderer) {
    return Boolean(
      renderer && typeof renderer.isPlaceOrderActionAllowed === 'function' && !renderer.isPlaceOrderActionAllowed()
    );
  };

  var isRecalculating = function () {
    return totals.isLoading() || totalsRequests.hasPending();
  };

  var isPaymentStepOpen = function () {
    return stepNavigator.steps().some(function (step) {
      return step.code === 'payment' && step.isVisible();
    });
  };

  var isVisible = function (element) {
    return element.getClientRects().length > 0;
  };

  var isRequired = function (field) {
    return (
      field.required ||
      field.getAttribute('aria-required') === 'true' ||
      field.classList.contains('required-entry') ||
      /required['"]?\s*:\s*true/.test(field.getAttribute('data-validate') || '') ||
      $(field).closest('.field').is('._required, .required')
    );
  };

  var isEmpty = function (field) {
    return field.type === 'checkbox' ? !field.checked : !String(field.value).trim();
  };

  var readLabel = function (field) {
    var label = field.id ? document.querySelector('label[for="' + CSS.escape(field.id) + '"]') : null;
    var text = (label || $(field).closest('.field').find('label').get(0) || {}).textContent || '';

    text = text.replace(/\s+/g, ' ').trim();
    return text || field.getAttribute('aria-label') || field.placeholder || field.name || field.id;
  };

  /**
   * Required fields with no value, touched or not, in the open checkout step: the address fields at the
   * shipping step; at the payment step the open billing form, the MONEI cardholder name of the selected card
   * and the terms checkboxes. Radios are left out: the shipping method is checked apart and the payment
   * method is reported apart.
   *
   * @return {Array<{field: string, label: string}>} Missing fields
   */
  var findMissingFields = function () {
    var root = document.querySelector(STEPS_ROOT) || document;
    var missing = Array.prototype.filter
      .call(root.querySelectorAll('input, select, textarea'), function (field) {
        return (
          field.type !== 'radio' &&
          field.type !== 'hidden' &&
          !field.disabled &&
          isVisible(field) &&
          isRequired(field) &&
          isEmpty(field)
        );
      })
      .map(function (field) {
        return {field: field.name || field.id, label: readLabel(field)};
      });

    // The totals get the shipping and its tax only when the shipping step is saved.
    if (!isPaymentStepOpen() && !quote.isVirtual()) {
      if (!quote.shippingMethod()) {
        missing.push({field: 'shipping_method', label: 'Shipping method'});
      }
      missing.push({field: 'shipping_step', label: 'Shipping step: click Next'});
    }
    return missing;
  };

  var describeMissingFields = function (missing) {
    return (
      'Fill these fields first: ' +
      missing
        .map(function (entry) {
          return entry.label;
        })
        .join(', ') +
      '.'
    );
  };

  /**
   * @return {Promise<void>} Resolves once the store is not recalculating, rejects after the timeout
   */
  var waitForSettledTotals = function () {
    var startedAt = Date.now();

    return new Promise(function (resolve, reject) {
      var check = function () {
        if (!isRecalculating()) {
          resolve();
        } else if (Date.now() - startedAt >= SETTLE_TIMEOUT_MS) {
          reject(new Error(RECALCULATING_MESSAGE));
        } else {
          setTimeout(check, POLL_MS);
        }
      };

      check();
    });
  };

  var buildStoreCheckout = function () {
    var quoteTotals = quote.totals();
    var selection = readSelection();
    var paymentMethods = [];

    readAvailableGateways().forEach(function (gateway) {
      readGatewayMethods(gateway).forEach(function (method) {
        paymentMethods.push({method: method, flow: GATEWAYS[gateway].flow});
      });
    });

    return {
      currency: quoteTotals.base_currency_code,
      amountTotal: toMoneiAmount(quoteTotals.base_grand_total),
      amountShipping: toMoneiAmount(quoteTotals.base_shipping_incl_tax),
      amountTax: toMoneiAmount(quoteTotals.base_tax_amount),
      lineItems: (quoteTotals.items || []).map(function (item) {
        return {
          name: String(item.name),
          quantity: Number(item.qty),
          amountTotal: toMoneiAmount(item.base_row_total_incl_tax)
        };
      }),
      paymentMethods: paymentMethods,
      selectedPaymentMethod: selection.method,
      isSavedCardSelected: selection.isSavedCard,
      testMode: Boolean(window.checkoutConfig.isMoneiTestMode),
      missing: findMissingFields()
    };
  };

  var findPlaceOrderButton = function (gateway) {
    var method = document.getElementById('method_' + gateway);

    return method ? method.querySelector('.actions-toolbar button.action.checkout') : null;
  };

  /**
   * Why the page must not be submitted for `expected`, read in the same tick as the click: the buyer can
   * change the page while monei.js reads the summary.
   *
   * @param {{method: string}} expected - What monei.js validated
   * @return {?string} The reason, or null when the click may go ahead
   */
  var findPlaceOrderProblem = function (expected) {
    var selection = readSelection();
    var renderer;
    var button;
    var missing;

    if (!isPaymentStepOpen()) {
      return PAYMENT_STEP_MESSAGE;
    }
    if (selection.isSavedCard) {
      return SAVED_CARD_MESSAGE;
    }
    if (selection.method !== expected.method) {
      return METHOD_CHANGED_MESSAGE;
    }
    renderer = findRenderer(selection.gateway);
    if (isRecalculating() || isRendererBusy(renderer)) {
      return BUSY_MESSAGE;
    }
    missing = findMissingFields();
    if (missing.length) {
      return describeMissingFields(missing);
    }
    button = findPlaceOrderButton(selection.gateway);
    if (!button || button.disabled || !isVisible(button)) {
      return NO_BUTTON_MESSAGE;
    }
    return null;
  };

  var readVisibleErrors = function (root) {
    return Array.prototype.filter
      .call(root.querySelectorAll('.mage-error, .message.error, .field-error'), function (element) {
        return isVisible(element) && element.textContent.trim() !== '';
      })
      .map(function (element) {
        return element.textContent.replace(/\s+/g, ' ').trim();
      });
  };

  /**
   * Click the place order button and resolve with the first reaction.
   *
   * A store request that submits the order: `submitted`, whatever the store answers later (its error then
   * shows on the page). Before that request, an error the checkout or the card step shows means the store
   * got nothing: `error`. A navigation: `submitted`.
   *
   * @param {string} gateway - The selected payment method code
   * @param {HTMLElement} button - The place order button
   * @return {Promise<Object>} PlaceOrderResult
   */
  var clickPlaceOrder = function (gateway, button) {
    var root = document.getElementById('method_' + gateway) || document;
    var cardError = root.querySelector('#monei-insite-card-error');
    var errorsBefore = readVisibleErrors(root);
    var startedAt = Date.now();

    // An error left by an earlier attempt must not read as this one's.
    if (cardError) {
      cardError.innerText = '';
    }
    root.querySelectorAll(CARD_REFUSED_MARK).forEach(function (field) {
      field.classList.remove('is-invalid');
    });

    return new Promise(function (resolve) {
      var isSubmitted = false;
      var poller;
      var settle = function (result) {
        clearInterval(poller);
        $(document).off('ajaxSend', onAjaxSend);
        window.removeEventListener('beforeunload', onLeave);
        window.removeEventListener('pagehide', onLeave);
        resolve(result);
      };
      var onAjaxSend = function (event, xhr, settings) {
        if (settings && settings.type && settings.type.toUpperCase() !== 'GET' && SUBMIT_URL.test(settings.url)) {
          isSubmitted = true;
        }
      };
      var onLeave = function () {
        settle({status: 'submitted'});
      };
      var readNewError = function () {
        var errors = readVisibleErrors(root).filter(function (text) {
          return errorsBefore.indexOf(text) === -1;
        });
        var cardText = cardError ? cardError.innerText.trim() : '';

        return errors[0] || cardText || null;
      };
      // The error text cannot tell a refusal: it can equal the one of the attempt before, and the card frame can
      // clear it at once. The unlocked button cannot either: selecting the method again unlocks it while the card
      // frame still makes the token. The renderer marks the card field when the card frame refuses. The single
      // layout also marks it on a validation error while the buyer edits the card.
      var isCardRefused = function () {
        return gateway === CARD_GATEWAY && root.querySelector(CARD_REFUSED_MARK) !== null;
      };
      var checkReaction = function () {
        var error;

        if (isSubmitted) {
          settle({status: 'submitted'});
          return;
        }
        error = readNewError();
        if (!error && isCardRefused()) {
          error = CARD_REFUSED_MESSAGE;
        }
        if (error) {
          settle({status: 'error', message: error});
        } else if (Date.now() - startedAt >= REACTION_TIMEOUT_MS) {
          settle(NO_REACTION_RESULT);
        }
      };

      $(document).on('ajaxSend', onAjaxSend);
      window.addEventListener('beforeunload', onLeave);
      window.addEventListener('pagehide', onLeave);
      button.click();
      // The renderer unlocks its button in the same click when its own checks fail, before it asks the card frame.
      if (!isSubmitted && gateway === CARD_GATEWAY && !isRendererBusy(findRenderer(gateway))) {
        settle({status: 'error', message: readVisibleErrors(root)[0] || CARD_REFUSED_MESSAGE});
        return;
      }
      poller = setInterval(checkReaction, POLL_MS);
    });
  };

  var adapter = {
    version: 1,

    getCheckout: function () {
      return waitForSettledTotals().then(buildStoreCheckout);
    },

    selectPaymentMethod: function (method) {
      var current = readSelection();
      var gateway = findGatewayFor(method);
      var renderer = gateway ? findRenderer(gateway) : null;

      if (isRecalculating() || (current.method && isRendererBusy(findRenderer(current.gateway)))) {
        return Promise.resolve({error: BUSY_MESSAGE});
      }
      if (!renderer) {
        return Promise.resolve({error: NOT_SHOWN_MESSAGE});
      }
      // The renderer's own select, as the buyer's click: the embedded methods render their MONEI component.
      renderer.selectPaymentMethod();
      return Promise.resolve(
        quote.paymentMethod() && quote.paymentMethod().method === gateway ? {ok: true} : {error: NOT_SELECTED_MESSAGE}
      );
    },

    placeOrder: function (expected) {
      var problem = findPlaceOrderProblem(expected);
      var gateway;

      if (problem) {
        return Promise.resolve({status: 'error', message: problem});
      }
      gateway = readSelection().gateway;
      return clickPlaceOrder(gateway, findPlaceOrderButton(gateway));
    }
  };

  return function () {
    if (
      !window.checkoutConfig ||
      !window.checkoutConfig.moneiPaymentIsEnabled ||
      typeof monei.registerCheckoutTools !== 'function'
    ) {
      return;
    }
    monei.registerCheckoutTools(adapter);
  };
});
