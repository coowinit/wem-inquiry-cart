/* WEM Inquiry Cart — front-end behavior. Real state always comes from WordPress. */
(function () {
  'use strict';
  if (typeof wemIC === 'undefined') return;

  const all = (selector, scope = document) => Array.from(scope.querySelectorAll(selector));
  const setNotice = (message, parent) => {
    const target = parent && parent.querySelector('[data-wic-notice], .wic-add-status');
    if (target) target.textContent = message || '';
  };
  // Cart-page notices survive item-list re-rendering and clear after four seconds.
  const cartNoticeTimers = new WeakMap();
  function showCartNotice(message, parent, kind = 'success') {
    const target = parent && parent.querySelector('[data-wic-notice]');
    if (!target) return;
    if (cartNoticeTimers.has(target)) clearTimeout(cartNoticeTimers.get(target));
    target.textContent = message || '';
    target.classList.toggle('is-success', !!message && kind === 'success');
    target.classList.toggle('is-error', !!message && kind === 'error');
    if (message) {
      cartNoticeTimers.set(target, setTimeout(() => {
        target.textContent = '';
        target.classList.remove('is-success', 'is-error');
        cartNoticeTimers.delete(target);
      }, 4000));
    } else {
      cartNoticeTimers.delete(target);
    }
  }
  // Optional consumers can read the last confirmed state or subscribe to changes.
  // No form plugin is required. Null means no valid state has been received yet.
  let quantities = null;
  window.wemICGetQuantity = id => quantities === null ? null : quantities[String(id)] ?? 0;
  let latestCartHtml = null;
  let pending = 0;
  let mutationDone = Promise.resolve();
  let viewRevision = 0;

  async function request(action, payload = {}) {
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), 15000);
    try {
      return await transport(action, payload, controller.signal);
    } finally { clearTimeout(timer); }
  }

  async function transport(action, payload, signal) {
    const params = new URLSearchParams({ action: 'wem_ic_' + action, nonce: wemIC.nonce });
    Object.keys(payload).forEach(key => params.append(key, String(payload[key])));
    const response = await fetch(wemIC.ajaxUrl, {
      method: 'POST', signal, credentials: 'same-origin',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
      body: params.toString(), cache: 'no-store'
    });
    let body;
    try { body = await response.json(); } catch (_) { throw new Error(wemIC.messages.error); }
    if (!response.ok || !body || !body.success) {
      const err = new Error(body?.data?.message || wemIC.messages.error);
      err.rejected = body?.success === false;
      throw err;
    }
    if (!body.data || typeof body.data.html !== 'string' || typeof body.data.count !== 'number') throw new Error(wemIC.messages.error);
    return body.data;
  }

  function updateViews(data) {
    if (!data) return;
    const count = data.count;
    if (data.quantities) quantities = Object.freeze({...data.quantities});
    all('[data-wic-count]').forEach(el => {
      el.textContent = count;
      const link = el.closest('[data-cart-label]');
      if (link) link.setAttribute('aria-label', link.dataset.cartLabel + ' (' + count + ')');
      el.hidden = count === 0;
    });
    if (typeof data.html === 'string') {
      latestCartHtml = data.html;
      all('[data-wic-items]').forEach(el => { el.innerHTML = latestCartHtml; });
    }
    if (typeof data.summary === 'string') all('[data-wic-summary]').forEach(el => { el.innerHTML = data.summary; });
    if (quantities) document.dispatchEvent(new CustomEvent('wem-ic:updated', {
      detail: {quantities, lineCount: data.line_count ?? Object.keys(quantities).length, totalQuantity: count}
    }));
  }

  async function refresh() {
    while (pending) await mutationDone;
    const revision = ++viewRevision;
    try {
      const data = await request('state');
      if (revision !== viewRevision || pending) return false;
      updateViews(data);
      return true;
    } catch (error) {
      if (revision === viewRevision) all('.wic-cart-ui').forEach(el => setNotice(error.message, el));
      return false;
    }
  }
  // Public refresh for other components after a server-side change.
  // Refresh reads server state, never fabricates an empty cart.
  window.wemICRefreshCart = refresh;

  // Keep a single ordered writer. Queued controls may be replaced by updateViews.
  function mutate(action, payload, control, context) {
    if (control.disabled) return Promise.resolve(false);
    control.disabled = true;
    control.setAttribute('aria-busy', 'true');
    pending++;
    ++viewRevision;
    const job = mutationDone.then(async () => {
      try {
        const data = await request(action, payload);
        updateViews(data);
        if (action === 'add') setNotice('', context);
        else showCartNotice(action === 'update' ? wemIC.messages.updated : wemIC.messages.removed, context);
        return data;
      } catch (error) {
        let message = error.message;
        if (!error.rejected) {
          message = wemIC.messages.uncertain || 'Update not confirmed. Check your cart before trying again.';
          // Only read back. A late write may have reached the server.
          try { updateViews(await request('state')); } catch (_) {}
        }
        if (action === 'add') setNotice(message, context);
        else showCartNotice(message, context, 'error');
        return false;
      } finally {
        pending--;
        control.disabled = false;
        control.removeAttribute('aria-busy');
      }
    });
    mutationDone = job.catch(() => false);
    return job;
  }

  document.addEventListener('click', async event => {
    const button = event.target.closest('[data-wic-add], [data-wic-update], [data-wic-remove]');
    if (!button) return;
    event.preventDefault();

    if (button.hasAttribute('data-wic-add')) {
      const wrap = button.closest('[data-wic-add-wrap]');
      const id = button.getAttribute('data-wic-add');
      const qty = button.getAttribute('data-wic-quantity') || '1';
      const success = await mutate('add', { product_id: id, quantity: qty }, button, wrap);
      if (success) {
        const icon = button.querySelector('.wic-add-button__icon img');
        const label = button.querySelector('.wic-add-button__text');
        button.classList.add('is-added');
        if (icon) icon.src = wemIC.iconAdded;
        const total = success.quantities?.[id];
        if (label) {
          button.dataset.wicOriginal ||= label.textContent;
          label.textContent = wemIC.messages.added + (total ? ' · Qty: ' + total : '');
        }
        clearTimeout(button._wicTimer);
        button._wicTimer = setTimeout(() => {
          button.classList.remove('is-added');
          if (icon) icon.src = wemIC.iconAdd;
          if (label) label.textContent = button.dataset.wicOriginal;
        }, 2000);
      }
      return;
    }

    const row = button.closest('[data-wic-row]');
    if (!row) return;
    const id = row.getAttribute('data-wic-row');
    const parent = button.closest('.wic-cart-ui');
    if (button.hasAttribute('data-wic-remove')) {
      await mutate('remove', { product_id: id }, button, parent);
    } else {
      const input = row.querySelector('[data-wic-qty]');
      const qty = input && input.value.trim();
      if (!/^[1-9][0-9]*$/.test(qty || '') || Number(qty) > wemIC.maxQty) {
        showCartNotice(wemIC.messages.invalid, parent, 'error');
        if (input) input.focus();
        return;
      }
      await mutate('update', { product_id: id, quantity: qty }, button, parent);
    }
  });

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', refresh);
  else refresh();
  // Restore when a page is brought back from the browser's back-forward cache.
  window.addEventListener('pageshow', event => { if (event.persisted) refresh(); });
  document.addEventListener('visibilitychange', () => { if (!document.hidden) refresh(); });
})();
