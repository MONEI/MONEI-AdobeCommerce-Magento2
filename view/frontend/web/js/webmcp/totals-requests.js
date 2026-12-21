/**
 * Counts the checkout requests that change or set the quote totals, for the MONEI checkout tools.
 *
 * Its own module with jQuery as the only dependency, so the count starts when the page requests the checkout
 * tools, not later when monei.js has loaded. A save sent before that is not counted.
 *
 * php version 8.1
 * @author    Monei <support@monei.com>
 * @copyright 2023 Monei
 * @link      https://monei.com/
 */
define(['jquery'], function ($) {
  'use strict';

  // The shipping step save, the billing address save and a coupon apply or cancel change the totals, and the
  // payment information read after them sets them. They set the totals loading flag late or never, and the
  // checkout loader can be hidden early by a late stop of the step before, so count the requests themselves.
  var TOTALS_CHANGE_URL = /\/shipping-information|\/billing-address|\/coupons(\/|\?|$)/;
  var TOTALS_READ_URL = /\/payment-information/;
  var pendingCount = 0;

  var isTotalsRequest = function (options) {
    var method = String(options.type || 'GET').toUpperCase();

    return TOTALS_CHANGE_URL.test(options.url) || (method === 'GET' && TOTALS_READ_URL.test(options.url));
  };

  // A prefilter sees the requests sent with global: false too (the coupon and payment information ones). The
  // count drops before the request's own callbacks set the totals or send the next request, but they run in the
  // same tick and the settle check runs in a later timer.
  $.ajaxPrefilter(function (options, originalOptions, xhr) {
    if (isTotalsRequest(options)) {
      pendingCount++;
      xhr.always(function () {
        pendingCount = Math.max(0, pendingCount - 1);
      });
    }
  });

  return {
    hasPending: function () {
      return pendingCount > 0;
    }
  };
});
