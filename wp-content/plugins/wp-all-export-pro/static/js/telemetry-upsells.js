/* Notice impressions: fixed ids only. No links, text, forms or queries are read. */
(function (config) {
    'use strict';
    if (!config) return;
    const seen = new Set();
    const pending = new Set();
    let timer;
    function visible(node) {
        if (node.hasAttribute(config.marker)) node = node.nextElementSibling || node.parentElement;
        if (!node || !node.getClientRects().length) return false;
        for (let parent = node; parent; parent = parent.parentElement) {
            const style = window.getComputedStyle(parent);
            if (style.display === 'none' || style.visibility === 'hidden' || style.visibility === 'collapse' || style.opacity === '0') return false;
        }
        return true;
    }
    function scan() {
        timer = null;
        const ids = Object.keys(config.selectors).filter(id => !seen.has(id) && !pending.has(id)
            && Array.from(document.querySelectorAll(config.selectors[id])).some(visible));
        if (!ids.length) return;
        const body = new URLSearchParams({ action: config.action, nonce: config.nonce, screen: config.screen });
        ids.forEach(id => { pending.add(id); body.append('notices[]', id); });
        fetch(config.endpoint, { method: 'POST', credentials: 'same-origin', keepalive: true, body })
            .then(response => response.json()).then(result => {
                if (result.success) ids.forEach(id => seen.add(id));
            }).catch(() => {}).finally(() => { ids.forEach(id => pending.delete(id)); });
    }
    function schedule() {
        if (!timer) timer = setTimeout(scan, 100);
    }
    function start() {
        schedule();
        new MutationObserver(schedule).observe(document.body, { subtree: true, childList: true, attributes: true, attributeFilter: ['style', 'class', 'hidden'] });
        window.addEventListener('resize', schedule);
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
    else start();
})(window.wpaeUpsells);
