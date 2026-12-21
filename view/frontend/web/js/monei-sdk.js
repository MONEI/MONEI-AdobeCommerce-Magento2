/**
 * The monei.js module the storefront requires as `moneijs`.
 *
 * With "WebMCP for browser agents" off, the head flag sets window.moneiWebMcpOff, and this module turns
 * WebMCP off before it hands monei.js to any caller, so before any MONEI component renders.
 *
 * php version 8.1
 * @author    Monei <support@monei.com>
 * @copyright 2023 Monei
 * @link      https://monei.com/
 */
define(['moneijsCdn'], function (monei) {
  'use strict';

  if (window.moneiWebMcpOff === true && typeof monei.disableWebMCP === 'function') {
    monei.disableWebMCP();
  }

  return monei;
});
