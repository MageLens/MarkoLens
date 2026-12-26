// Copyright (c)  MageLens
// SPDX-License-Identifier: Elastic-2.0
// License: see LICENSE in the repository root.

// Runs in the page, independent of the test runner. Send counters only, never page data.
module.exports = function observe (file, token) {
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
        const counters = [...Object.values(data.s), ...Object.values(data.f), ...Object.values(data.b).flat()];
        const body = JSON.stringify({ file, id, counters });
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
