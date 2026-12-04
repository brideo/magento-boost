/**
 * UpturnStudio_Boost
 *
 * Browser logs capture (developer mode only - the block that loads this file renders nothing
 * otherwise). Plain ES2017, no RequireJS/jQuery/Alpine, no inline code: works on Luma, Blank,
 * Breeze and Hyvä and under a strict CSP (script-src 'self', connect-src 'self').
 *
 * Captures uncaught errors, unhandled promise rejections, failed script/style/image loads,
 * CSP violations and console.error/console.warn, de-duplicates them per page and sends them in
 * batches with navigator.sendBeacon (text/plain, so no CORS preflight) to /boost/browserlogs,
 * which writes var/log/browser.log for the browser-logs MCP tool.
 */
(function () {
    'use strict';

    var script = document.currentScript;
    if (!script || window.__boostBrowserLogger) {
        return;
    }
    window.__boostBrowserLogger = true;

    var endpoint = script.getAttribute('data-endpoint');
    var token = script.getAttribute('data-token');
    var MAX_PER_PAGE = 50;
    var MAX_LENGTH = 4000;
    var queue = [];
    var seen = {};
    var sent = 0;
    var timer = null;
    var sending = false;

    function truncate(value) {
        value = value === undefined || value === null ? '' : String(value);
        return value.length > MAX_LENGTH ? value.slice(0, MAX_LENGTH) + '…' : value;
    }

    function stringify(arg) {
        if (arg instanceof Error) {
            return arg.name + ': ' + arg.message;
        }
        if (typeof arg === 'string') {
            return arg;
        }
        try {
            return JSON.stringify(arg);
        } catch (e) {
            return String(arg);
        }
    }

    function record(entry) {
        if (sending || !endpoint) {
            return;
        }
        var key = [entry.level, entry.message, entry.source, entry.line].join('|');
        if (seen[key]) {
            seen[key].count++;
            return;
        }
        if (sent + queue.length >= MAX_PER_PAGE) {
            return;
        }
        entry.message = truncate(entry.message);
        entry.stack = truncate(entry.stack);
        entry.time = new Date().toISOString();
        entry.count = 1;
        seen[key] = entry;
        queue.push(entry);
        schedule();
    }

    function schedule() {
        if (timer === null) {
            timer = setTimeout(flush, 1000);
        }
    }

    function flush() {
        timer = null;
        if (!queue.length) {
            return;
        }
        var batch = queue.splice(0, queue.length);
        sent += batch.length;
        var body = JSON.stringify({
            token: token,
            page: location.href,
            ua: navigator.userAgent,
            entries: batch
        });
        sending = true;
        try {
            var ok = false;
            if (navigator.sendBeacon) {
                ok = navigator.sendBeacon(endpoint, new Blob([body], {type: 'text/plain'}));
            }
            if (!ok && window.fetch) {
                fetch(endpoint, {
                    method: 'POST',
                    body: body,
                    keepalive: true,
                    credentials: 'omit',
                    headers: {'Content-Type': 'text/plain'}
                }).catch(function () {});
            }
        } catch (e) {
            // never let the logger itself break the page
        } finally {
            sending = false;
        }
    }

    window.addEventListener('error', function (event) {
        var target = event.target;
        if (target && target !== window && (target.src || target.href)) {
            record({
                level: 'error',
                type: 'resource',
                message: 'Failed to load ' + (target.tagName || 'resource').toLowerCase() + ': ' + (target.src || target.href),
                source: target.src || target.href
            });
            return;
        }
        record({
            level: 'error',
            type: 'uncaught',
            message: event.message || (event.error && stringify(event.error)) || 'Script error',
            source: event.filename,
            line: event.lineno,
            column: event.colno,
            stack: event.error && event.error.stack
        });
    }, true);

    window.addEventListener('unhandledrejection', function (event) {
        var reason = event.reason;
        record({
            level: 'error',
            type: 'unhandledrejection',
            message: 'Unhandled promise rejection: ' + stringify(reason),
            stack: reason && reason.stack
        });
    });

    document.addEventListener('securitypolicyviolation', function (event) {
        record({
            level: event.disposition === 'report' ? 'warn' : 'error',
            type: 'csp',
            message: 'CSP ' + (event.disposition || 'enforce') + ': ' + event.violatedDirective + ' blocked ' + (event.blockedURI || 'inline'),
            source: event.sourceFile,
            line: event.lineNumber,
            column: event.columnNumber
        });
    });

    ['error', 'warn'].forEach(function (level) {
        var original = console[level];
        if (typeof original !== 'function') {
            return;
        }
        console[level] = function () {
            var args = Array.prototype.slice.call(arguments);
            var error = args.filter(function (a) { return a instanceof Error; })[0];
            record({
                level: level,
                type: 'console',
                message: args.map(stringify).join(' '),
                stack: error ? error.stack : ''
            });
            return original.apply(console, arguments);
        };
    });

    // Luma: RequireJS load/define errors go to requirejs.onError, not window.onerror.
    function hookRequire() {
        if (window.requirejs && !window.requirejs.__boostHooked) {
            var previous = window.requirejs.onError;
            window.requirejs.onError = function (err) {
                record({
                    level: 'error',
                    type: 'requirejs',
                    message: 'RequireJS ' + (err.requireType || 'error') + ': ' + err.message,
                    stack: err.stack
                });
                if (typeof previous === 'function') {
                    return previous.apply(this, arguments);
                }
                throw err;
            };
            window.requirejs.__boostHooked = true;
        }
    }
    hookRequire();
    document.addEventListener('DOMContentLoaded', hookRequire);

    window.addEventListener('pagehide', flush);
    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'hidden') {
            flush();
        }
    });
}());
