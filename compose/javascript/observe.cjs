// Copyright (c)  MageLens
// SPDX-License-Identifier: Elastic-2.0
// License: see LICENSE in the repository root.

// Capture once per page, before application code can wrap these methods.
exports.capture = function capture (root, hoistedFetch) {
    let fetch = root.fetch;
    if (hoistedFetch && root.WorkerGlobalScope) {
        fetch = root.WorkerGlobalScope.prototype.fetch;
    } else if (hoistedFetch) {
        // A classic function declaration replaces window.fetch before the first
        // statement. Borrow a clean fetch and bind it to the original page.
        const frame = root.document.createElement('iframe');
        frame.hidden = true;
        root.document.documentElement.appendChild(frame);
        try {
            fetch = frame.contentWindow.fetch;
        } finally {
            frame.remove();
        }
    }
    return {
        fetch: fetch.bind(root),
        queueMicrotask: root.queueMicrotask.bind(root),
        stringify: root.JSON.stringify,
        values: root.Object.values
    };
};

// Runs in the page, independent of the test runner. Send counters only, never page data.
exports.observe = function observe (file, token) {
    const { Array, crypto, Uint8Array, Object, Proxy, Error, console } = globalThis;
    const { transport, [file]: data } = globalThis.__markolens__;
    if (!data || data.observed) return;
    data.observed = true;
    const id = Array.from(crypto.getRandomValues(new Uint8Array(16)), x => x.toString(16).padStart(2, '0')).join('');
    let pending = false;
    async function upload (body) {
        const send = keepalive => transport.fetch('/__markolens/javascript', {
            method: 'POST', credentials: 'omit', referrerPolicy: 'no-referrer', mode: 'same-origin',
            headers: { 'X-MarkoLens': token }, body, keepalive
        });
        if (body.length >= 60000) return send(false);
        try {
            return await send(true);
        } catch {
            // In-flight requests share the keepalive quota. Retry the same cumulative
            // snapshot once so even a lost response cannot cause double counting.
            return send(false);
        }
    }
    async function flush () {
        pending = false;
        const counters = [...transport.values(data.s), ...transport.values(data.f), ...transport.values(data.b).flat()];
        const body = transport.stringify({ file, id, counters });
        try {
            const response = await upload(body);
            if (!response.ok) throw new Error('MarkoLens rejected JavaScript coverage');
        } catch (error) {
            console.error('MarkoLens coverage upload failed', error);
        }
    }
    // Batch synchronous bursts. Cumulative snapshots may arrive out of order.
    function watch (counters) {
        return new Proxy(counters, {
            set (target, key, value) {
                target[key] = value;
                if (!pending) {
                    pending = true;
                    transport.queueMicrotask(flush);
                }
                return true;
            }
        });
    }
    data.s = watch(data.s);
    data.f = watch(data.f);
    for (const key of Object.keys(data.b)) data.b[key] = watch(data.b[key]);
    flush();
};
