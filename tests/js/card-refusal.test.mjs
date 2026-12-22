/**
 * What the buyer and the browser agent get when the card step refuses an order.
 *
 * Runs the real card renderer and the real checkout tools adapter in jsdom. Only Magento core, monei.js and the
 * HTTP requests are stand-ins.
 */
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {createRequire} from 'node:module';
import {test} from 'node:test';
import {JSDOM} from 'jsdom';

const require = createRequire(import.meta.url);
const JS_ROOT = new URL('../../view/frontend/web/js/', import.meta.url);
const MODULE_PREFIX = 'Monei_MoneiPayment/js/';
const CARD = 'monei_card';
const CARD_NUMBER_ERROR = 'The card number is not valid.';
const TOKEN_REQUEST_ERROR = 'There was an error processing your payment. Please try again.';
const CREATE_PAYMENT_URL = '/rest/V1/guest-checkout/1/createmoneipaymentinsite';

const CARD_FIELDS = {
  split: `<div id="monei-insite-card-number"></div><div id="monei-insite-card-expiry"></div>
    <div id="monei-insite-card-cvc"></div>`,
  single: '<div id="monei-insite-card-input"></div>'
};

const createObservable = (value) =>
  Object.assign((...args) => (args.length ? ([value] = args) : value), {subscribe() {}});

/** Open the payment step with the card method selected and every required field filled. */
const openCardCheckout = (layout) => {
  const dom = new JSDOM(
    `<div id="checkoutSteps"><div id="method_${CARD}">
      <input id="monei-insite-cardholder-name" value="Ana Garcia">
      ${CARD_FIELDS[layout]}
      <div id="monei-insite-card-error"></div>
      <div class="actions-toolbar"><button class="action checkout">Place Order</button></div>
    </div></div>`,
    {runScripts: 'outside-only', url: 'https://store.test/checkout/'}
  );
  const {window} = dom;
  // jsdom has no layout: getClientRects is always empty and innerText is not implemented.
  window.Element.prototype.getClientRects = () => [{}];
  Object.defineProperty(window.HTMLElement.prototype, 'innerText', {
    get() {
      return this.textContent;
    },
    set(text) {
      this.textContent = text;
    }
  });
  window.checkoutConfig = {
    moneiPaymentIsEnabled: true,
    payment: {[CARD]: {accountId: 'acc', cardInputLayout: layout, completeUrl: '', cancelOrderUrl: ''}}
  };

  const $ = require('jquery')(window);
  $.mage = {__: (text) => text};
  // A store request gets no answer until the test gives one.
  let answerRequest;
  const storeErrors = [];
  $.ajaxTransport('+*', () => ({send: (headers, complete) => (answerRequest = complete), abort() {}}));

  const renderFrame = (container) => (container.innerHTML = '<iframe></iframe>');
  const cardFrame = {
    submit: () => new Promise(() => {}),
    render: renderFrame,
    destroy() {},
    updateProps() {}
  };
  const createPart = () => ({render: renderFrame, destroy() {}});
  const createCard = (props) => Object.assign(cardFrame, {onChange: props.onChange});
  let adapter;
  let renderer;

  // As Magento's uiClass: the child gets the parent's members, `defaults` as its own, and _super.
  const createClass = (members) => ({
    members,
    extend(child) {
      const own = {...members, ...child.defaults, ...child};
      for (const [name, method] of Object.entries(child)) {
        if (typeof method === 'function' && typeof members[name] === 'function') {
          own[name] = function (...args) {
            return method.apply(Object.assign(this, {_super: members[name]}), args);
          };
        }
      }
      return createClass(own);
    }
  });

  const modules = {
    jquery: $,
    ko: {observable: createObservable, observableArray: createObservable},
    moneijs: {
      CardGroup: createCard,
      CardInput: createCard,
      CardNumber: createPart,
      CardExpiry: createPart,
      CardCvc: createPart,
      registerCheckoutTools: (registered) => (adapter = registered)
    },
    uiRegistry: {get: (matches) => (matches(renderer) ? renderer : undefined)},
    'mage/storage': {post: (url, data) => $.ajax({url: `/${url}`, type: 'POST', data})},
    'Magento_Checkout/js/model/full-screen-loader': {startLoader() {}, stopLoader() {}},
    'Magento_Checkout/js/model/payment-service': {getAvailablePaymentMethods: () => [{method: CARD}]},
    'Magento_Checkout/js/model/payment/additional-validators': {validate: () => true},
    'Magento_Checkout/js/model/quote': {
      paymentMethod: () => ({method: CARD}),
      totals: () => ({base_grand_total: 19.99, base_currency_code: 'EUR'}),
      getQuoteId: () => 1,
      isVirtual: () => true,
      setMoneiCardholderName() {}
    },
    'Magento_Checkout/js/model/step-navigator': {steps: () => [{code: 'payment', isVisible: () => true}]},
    'Magento_Checkout/js/model/totals': {isLoading: () => false},
    'Magento_Checkout/js/model/url-builder': {
      createUrl: (path, params) => `rest/V1${path.replace(':cartId', params.cartId)}`
    },
    'Magento_Checkout/js/view/payment/default': createClass({
      initialize() {},
      selectPaymentMethod: () => true,
      getCode: () => CARD,
      getTitle: () => 'Card',
      getPlaceOrderDeferredObject: () => $.Deferred().reject()
    }),
    'Magento_Customer/js/model/customer': {isLoggedIn: () => false},
    'Magento_Ui/js/model/messageList': {addErrorMessage: ({message}) => storeErrors.push(message)},
    'mage/translate': (text) => text,
    'Magento_Vault/js/view/payment/vault-enabler': class {
      setPaymentCode() {}
    }
  };
  const load = (name) => {
    // A Magento core module that these scenarios never call.
    if (!(name in modules) && !name.startsWith(MODULE_PREFIX)) {
      return {};
    }
    if (!(name in modules)) {
      const file = new URL(`${name.replace(MODULE_PREFIX, '')}.js`, JS_ROOT);
      const run = window.eval(`(function (define) {${readFileSync(file, 'utf8')}\n})`);
      run((deps, factory) => (modules[name] = factory(...deps.map(load))));
    }
    return modules[name];
  };

  const CardRenderer = load('Monei_MoneiPayment/js/view/payment/method-renderer/monei-card-method');
  renderer = Object.assign(Object.create(CardRenderer.members), {item: {method: CARD}});
  renderer.initialize();
  renderer.createMoneiPayment();
  renderer.isPlaceOrderActionAllowed(true);
  window.document.querySelector('button').addEventListener('click', (event) => renderer.confirmCardMonei({}, event));
  load('Monei_MoneiPayment/js/webmcp/checkout-tools')();

  const requests = [];
  $(window.document).on('ajaxSend', (event, xhr, settings) => requests.push(settings.url));
  return {
    // Copied out of the jsdom realm, or deepEqual refuses the prototype.
    placeOrder: async () => ({...(await adapter.placeOrder({method: 'card'}))}),
    cardFrame,
    isPlaceOrderLocked: () => !renderer.isPlaceOrderActionAllowed(),
    clickPlaceOrder: () => window.document.querySelector('button').click(),
    selectCardAgain: () => renderer.selectPaymentMethod(),
    requests,
    answerRequest: (status, text) => answerRequest(status, '', {text}, 'Content-Type: application/json'),
    storeErrors,
    // As Magento core does when the buyer changes the billing address.
    changeBillingAddress: () => renderer.isPlaceOrderActionAllowed(true),
    showBillingError: () =>
      window.document
        .getElementById(`method_${CARD}`)
        .insertAdjacentHTML('beforeend', '<div class="mage-error">This is a required field.</div>'),
    readCardError: () => window.document.getElementById('monei-insite-card-error').textContent
  };
};

const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

test('split layout: the buyer sees the error of a refused card', async () => {
  const {placeOrder, cardFrame, readCardError, requests} = openCardCheckout('split');
  // The frame reports the refusal to onChange too, with no isTouched, after submit() answered.
  cardFrame.submit = async () => {
    setTimeout(() => cardFrame.onChange({complete: false, error: CARD_NUMBER_ERROR}));
    return {error: CARD_NUMBER_ERROR};
  };

  const result = await placeOrder();

  assert.deepEqual(result, {status: 'error', message: CARD_NUMBER_ERROR});
  assert.equal(readCardError(), CARD_NUMBER_ERROR);
  assert.deepEqual(requests, []);
});

for (const layout of ['split', 'single']) {
  test(`${layout} layout: a field error while the token is pending is not a refusal`, async () => {
    const {placeOrder, cardFrame, showBillingError, requests} = openCardCheckout(layout);
    cardFrame.submit = async () => {
      showBillingError();
      cardFrame.onChange({isTouched: true, complete: false, error: CARD_NUMBER_ERROR});
      await wait(300);
      return {token: 'token'};
    };

    const result = await placeOrder();

    assert.deepEqual(result, {status: 'submitted'});
    assert.deepEqual(requests, [CREATE_PAYMENT_URL]);
  });
}

test('a failed token request is an error the buyer sees, and the next attempt starts clean', async () => {
  const {placeOrder, cardFrame, readCardError, requests} = openCardCheckout('split');
  cardFrame.submit = async () => {
    throw new Error('Network error');
  };

  const refused = await placeOrder();

  assert.deepEqual(refused, {status: 'error', message: TOKEN_REQUEST_ERROR});
  assert.equal(readCardError(), TOKEN_REQUEST_ERROR);

  cardFrame.submit = async () => {
    await wait(300);
    return {token: 'token'};
  };
  const retried = await placeOrder();

  assert.deepEqual(retried, {status: 'submitted'});
  assert.equal(readCardError(), '');
  assert.deepEqual(requests, [CREATE_PAYMENT_URL]);
});

test('a second place order while an attempt is running does not send a second payment', async () => {
  const {placeOrder, cardFrame, clickPlaceOrder, selectCardAgain, changeBillingAddress, requests} =
    openCardCheckout('split');
  cardFrame.submit = async () => {
    await wait(300);
    return {token: 'token'};
  };

  const attempt = placeOrder();
  clickPlaceOrder();
  selectCardAgain();
  clickPlaceOrder();

  assert.deepEqual(await attempt, {status: 'submitted'});
  // The store has not answered yet, and the card has its token.
  selectCardAgain();
  changeBillingAddress();
  clickPlaceOrder();
  // Longer than a token request: a second one would have reached the store.
  await wait(400);
  assert.deepEqual(requests, [CREATE_PAYMENT_URL]);
});

test('selecting the card again keeps the button locked while an attempt is running', async () => {
  const {placeOrder, cardFrame, selectCardAgain, isPlaceOrderLocked} = openCardCheckout('split');
  cardFrame.submit = async () => {
    await wait(300);
    return {token: 'token'};
  };

  const attempt = placeOrder();
  selectCardAgain();

  assert.equal(isPlaceOrderLocked(), true);
  await attempt;
});

const GENERIC_ERROR = 'An error occurred during the payment process';
const STORE_FAILURES = [
  {name: 'refused the payment', answer: [400, '{"message": "Refused"}'], errors: ['Refused']},
  {name: 'answered with an HTML error page', answer: [500, '<html></html>'], errors: [GENERIC_ERROR]},
  {name: 'answered without a payment id', answer: [200, '[]'], errors: [GENERIC_ERROR]},
  // getPlaceOrderDeferredObject rejects, and Magento core shows its error.
  {name: 'refused the order', answer: [200, '[{"id": "pay_1"}]'], errors: []}
];
for (const {name, answer, errors} of STORE_FAILURES) {
  test(`the buyer can place the order again after the store ${name}`, async () => {
    const {placeOrder, cardFrame, answerRequest, requests, storeErrors} = openCardCheckout('split');
    cardFrame.submit = async () => ({token: 'token'});
    await placeOrder();

    answerRequest(...answer);

    assert.deepEqual(storeErrors, errors);
    assert.deepEqual(await placeOrder(), {status: 'submitted'});
    assert.deepEqual(requests, [CREATE_PAYMENT_URL, CREATE_PAYMENT_URL]);
  });
}
