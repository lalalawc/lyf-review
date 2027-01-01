/* lyf-fast-checkout v8 (2027-01-01)
 * Single source of truth for product-card quantity + add-to-cart.
 * Previously duplicated by an inline <script> in templates/index.json
 * (custom_liquid_PzLX9W); that inline copy is removed, do not re-add it.
 *
 * Behaviour (all templates: home / collection / product recommendations / cart):
 * - Quantity pill starts at 0. Clicking "add" adds every card on the page
 *   whose quantity is > 0 (merged per variant, capped at 99); if none is
 *   selected, the clicked card is added once. Existing cart items are kept
 *   (/cart/add.js appends, it does not replace the cart).
 * - Trigger is `click` only. The old `pointerdown` trigger fired on touch
 *   scroll/drag starting on the button (mis-tap) and blocked keyboard use
 *   (Enter/Space produce click, not pointerdown). Click fixes both.
 * - One global busy lock: while an add request is in flight every add
 *   button and quantity control on the page is disabled, so a second card
 *   cannot start a parallel add. The lock is released on error and on
 *   pageshow (bfcache restore); on success it stays locked while the
 *   browser navigates to /cart.
 * - Perf (2027-01-01, measured from VM): add.js ~0.96s, /cart page
 *   ~0.8s, /checkout 302 ~0.71s; cold first add spiked 5.1s. Success
 *   path no longer reads/parses the response body, and the mutation
 *   observer ignores DOM churn without new product cards. Destination
 *   stays /cart (buyer can delete/edit there, per store rule); direct
 *   /checkout would save one page load but removes that edit step.
 * - Multi-item add is SEQUENTIAL per variant (GPT 6791bc P2-4): one
 *   sold-out/over-limit item no longer fails the whole batch; failed
 *   products are named to the buyer, succeeded ones are in the cart.
 *   Sold-out cards (disabled native button / 품절) are pre-marked.
 * - Success goes to /cart (fresh server render: items, free-shipping
 *   progress and the PCCC notice are all current). It deliberately does
 *   not open the cart drawer, whose contents are rendered at page load
 *   and would be stale after a raw /cart/add.js call.
 */
(function () {
  'use strict';
  if (window.__lyfFastCheckoutV8) return;
  window.__lyfFastCheckoutV8 = true;

  var busy = false;
  var MAX_QTY = 99;

  function clampQty(v) {
    v = parseInt(v, 10);
    if (isNaN(v) || v < 0) return 0;
    return Math.min(MAX_QTY, v);
  }

  function allButtons() {
    return Array.prototype.slice.call(document.querySelectorAll('button.lyf-add-v4'));
  }

  function selectedCount() {
    return allButtons().filter(function (b) {
      return b._lyfInp && clampQty(b._lyfInp.value) > 0;
    }).length;
  }

  function updateLabels() {
    if (busy) return;
    var n = selectedCount();
    allButtons().forEach(function (b) {
      b.textContent = n >= 2 ? '선택한 ' + n + '개 모두 추가'
        : n === 1 ? '선택한 상품 추가'
        : (b.dataset.lyfOrig || '추가');
    });
  }

  function setBusy(on, clickedBtn) {
    busy = on;
    allButtons().forEach(function (b) {
      b.disabled = on;
      b.classList.toggle('lyf-busy', on);
      if (b._lyfInp) b._lyfInp.disabled = on;
      if (b._lyfMinus) b._lyfMinus.disabled = on;
      if (b._lyfPlus) b._lyfPlus.disabled = on;
      if (b !== clickedBtn) b.removeAttribute('aria-busy');
    });
    if (clickedBtn) {
      if (on) {
        clickedBtn.setAttribute('aria-busy', 'true');
        clickedBtn.textContent = '추가 중…';
      } else {
        clickedBtn.removeAttribute('aria-busy');
      }
    }
    if (!on) updateLabels();
  }

  function injectStyle() {
    if (document.getElementById('lyf-fast-checkout-style')) return;
    var s = document.createElement('style');
    s.id = 'lyf-fast-checkout-style';
    s.textContent = '.lyf-busy{opacity:.55!important;pointer-events:none!important}';
    document.head.appendChild(s);
  }

  function init() {
    injectStyle();
    document.querySelectorAll('quick-add-component form[action="/cart/add"]').forEach(function (f) {
      var card = f.closest('product-card');
      if (!card || card.dataset.lyfV4) return;
      var qa = f.closest('quick-add-component');
      var btn = f.querySelector('button[name="add"]');
      var price = card.querySelector('product-price');
      var idInp = f.querySelector('input[name="id"]');
      var gal = card.querySelector('.card-gallery');
      if (!qa || !btn || !price || !idInp || !gal) return;
      card.dataset.lyfV4 = '1';
      gal.style.position = 'relative';

      var w = document.createElement('span');
      w.className = 'lyf-qty-v4';
      w.style.cssText = 'display:inline-flex;width:104px;max-width:104px;height:36px;min-height:36px;max-height:36px;align-items:center;justify-content:space-between;border:0;border-radius:999px;background:#fff;position:absolute;right:8px;bottom:8px;z-index:6;box-shadow:none;box-sizing:border-box';
      w.innerHTML = '<button type="button" data-lyf-delta="-1" aria-label="수량 줄이기" style="width:28px;height:34px;border:0;background:none;font-size:16px;cursor:pointer;color:#222;padding:0">-</button>'
        + '<input type="text" inputmode="numeric" pattern="[0-9]*" value="0" min="0" max="99" aria-label="수량" style="width:32px;height:34px;border:0;text-align:center;color:#222;background:transparent;appearance:textfield;padding:0;margin:0">'
        + '<button type="button" data-lyf-delta="1" aria-label="수량 늘리기" style="width:28px;height:34px;border:0;background:none;font-size:16px;cursor:pointer;color:#222;padding:0">+</button>';
      var minus = w.children[0];
      var inp = w.querySelector('input');
      var plus = w.children[2];

      function sync(v) {
        inp.value = String(clampQty(v));
        updateLabels();
      }
      minus.addEventListener('click', function (e) {
        e.preventDefault(); e.stopPropagation();
        if (!busy) sync(clampQty(inp.value) - 1);
      }, true);
      plus.addEventListener('click', function (e) {
        e.preventDefault(); e.stopPropagation();
        if (!busy) sync(clampQty(inp.value) + 1);
      }, true);
      inp.addEventListener('input', function () { if (!busy) updateLabels(); });
      inp.addEventListener('change', function () { if (!busy) sync(inp.value); });
      w.addEventListener('click', function (e) { e.stopPropagation(); });
      gal.appendChild(w);
      qa.style.opacity = '1';

      var wrap = btn.closest('add-to-cart-component') || btn;
      wrap.style.cssText = 'display:block;width:100%;margin-top:6px;position:relative;z-index:3';
      btn.removeAttribute('form');
      btn.type = 'button';
      btn.classList.add('lyf-add-v4');
      btn.dataset.lyfId = idInp.value;
      var titleEl = card.querySelector('a[href*="/products/"], h3, .card__heading, [class*="title"]');
      btn.dataset.lyfName = titleEl ? (titleEl.textContent || '').trim().slice(0, 60) : '';
      if (btn.disabled || /품절|sold\s*out/i.test(btn.textContent || '')) {
        btn.dataset.lyfSoldOut = '1';
      }
      if (!btn.dataset.lyfOrig) btn.dataset.lyfOrig = (btn.textContent || '').trim() || '추가';
      btn._lyfInp = inp;
      btn._lyfMinus = minus;
      btn._lyfPlus = plus;
      btn._lyfIdInput = idInp;
      btn.style.cssText = 'width:100%!important;display:flex!important;align-items:center;justify-content:center;gap:6px;padding:10px 12px;border-radius:999px;cursor:pointer;position:relative!important;inset:auto!important;opacity:1!important;height:auto!important;pointer-events:auto!important;background:#222;color:#fff;border:0;font-size:15px';
      price.parentNode.insertBefore(wrap, price.nextSibling);
      if (busy) { // card rendered mid-request: join the lock
        btn.disabled = true; btn.classList.add('lyf-busy');
        inp.disabled = true; minus.disabled = true; plus.disabled = true;
      }
    });
    updateLabels();
  }

  function collectItems(clickedBtn) {
    var items = [];
    var seen = {};
    allButtons().forEach(function (b) {
      // Re-read the variant id at click time: a variant switch may have
      // updated the form's hidden input after init captured it.
      if (b._lyfIdInput && b._lyfIdInput.value) b.dataset.lyfId = b._lyfIdInput.value;
      var q = b._lyfInp ? clampQty(b._lyfInp.value) : 0;
      var id = Number(b.dataset.lyfId);
      if (q > 0 && id) {
        if (seen[id]) {
          seen[id].quantity = Math.min(MAX_QTY, seen[id].quantity + q);
        } else {
          var it = { id: id, quantity: q, _name: b.dataset.lyfName || ('#' + id),
                     _soldOut: !!b.dataset.lyfSoldOut };
          seen[id] = it;
          items.push(it);
        }
      }
    });
    if (!items.length) {
      if (clickedBtn._lyfIdInput && clickedBtn._lyfIdInput.value) {
        clickedBtn.dataset.lyfId = clickedBtn._lyfIdInput.value;
      }
      var cid = Number(clickedBtn.dataset.lyfId);
      if (!cid) return null;
      items = [{ id: cid, quantity: 1,
                 _name: clickedBtn.dataset.lyfName || ('#' + cid),
                 _soldOut: !!clickedBtn.dataset.lyfSoldOut }];
    }
    return items;
  }

  function addOne(item) {
    if (item._soldOut) {
      return Promise.reject(new Error('품절된 상품입니다'));
    }
    return fetch('/cart/add.js', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
      body: JSON.stringify({ items: [{ id: item.id, quantity: item.quantity }] })
    }).then(function (r) {
      if (r.ok) {
        if (r.body && r.body.cancel) r.body.cancel().catch(function () {});
        return item;
      }
      return r.text().then(function (txt) {
        var data = null;
        try { data = txt ? JSON.parse(txt) : null; } catch (err) { /* non-JSON */ }
        throw new Error((data && (data.description || data.message)) || ('HTTP ' + r.status));
      });
    });
  }

  function go(btn) {
    if (busy) return;
    var items = collectItems(btn);
    if (!items) {
      alert('상품 정보를 확인하지 못했습니다. 페이지를 새로고침한 뒤 다시 시도해 주세요.');
      return;
    }
    setBusy(true, btn);
    var t0 = (window.performance && performance.now) ? performance.now() : 0;
    var added = [], failed = [];
    // Sequential per-item add (P2-4): identify exactly which product
    // failed (sold out / over stock limit) instead of losing the batch.
    var chain = Promise.resolve();
    items.forEach(function (item) {
      chain = chain.then(function () {
        return addOne(item).then(
          function () { added.push(item); },
          function (err) { failed.push({ item: item, message: err.message || '' }); });
      });
    });
    chain.then(function () {
      try { sessionStorage.setItem('lyf-add-ms', String(Math.round(((window.performance && performance.now) ? performance.now() : 0) - t0))); } catch (err) {}
      if (!failed.length) {
        allButtons().forEach(function (b) { if (b._lyfInp) b._lyfInp.value = '0'; });
        window.location.href = '/cart';
        return;
      }
      var failText = failed.map(function (f) {
        return '- ' + f.item._name + (f.message ? ' (' + f.message + ')' : '');
      }).join('\n');
      if (!added.length) {
        setBusy(false, btn);
        alert('장바구니에 담지 못했습니다:\n' + failText + '\n수량을 확인한 뒤 다시 시도해 주세요.');
        return;
      }
      // Partial success: name the failures, keep their quantities for
      // retry, reset added ones, then show the cart with what landed.
      alert('일부 상품만 담겼습니다. 담지 못한 상품:\n' + failText);
      allButtons().forEach(function (b) {
        var id = Number(b.dataset.lyfId);
        var wasAdded = added.some(function (a) { return a.id === id; });
        if (wasAdded && b._lyfInp) b._lyfInp.value = '0';
      });
      window.location.href = '/cart';
    });
  }

  // Click only -- no pointerdown (see header). Capture phase so the
  // theme's quick-add handlers never also fire for this button.
  document.addEventListener('click', function (e) {
    var btn = e.target.closest ? e.target.closest('button.lyf-add-v4') : null;
    if (!btn) return;
    e.preventDefault();
    e.stopPropagation();
    e.stopImmediatePropagation();
    if (busy || btn.disabled) return;
    if (typeof e.button === 'number' && e.button !== 0) return; // right/middle click
    go(btn);
  }, true);

  document.addEventListener('submit', function (e) {
    // GPT 8e483a2 #4: only block forms this script actually enhanced
    // (lyf-add-v4 button present). Unenhanced cards keep native quick-add.
    if (e.target.querySelector && e.target.querySelector('button.lyf-add-v4')
        && e.target.closest && e.target.closest('quick-add-component')) {
      e.preventDefault();
      e.stopPropagation();
    }
  }, true);

  // Returning via bfcache after a successful add: release the lock and
  // restore labels (quantities were already reset to 0).
  window.addEventListener('pageshow', function (e) {
    if (e.persisted && busy) setBusy(false, null);
  });

  var scheduled = false;
  function scheduleInit() {
    if (scheduled) return;
    scheduled = true;
    var run = function () { scheduled = false; init(); };
    if (window.requestAnimationFrame) window.requestAnimationFrame(run);
    else setTimeout(run, 50);
  }

  function start() {
    init();
    if (document.body) {
      // Only re-scan when a new product card actually appears; drawer /
      // header DOM churn previously re-ran init() over every card.
      new MutationObserver(function (muts) {
        for (var i = 0; i < muts.length; i++) {
          var nodes = muts[i].addedNodes;
          for (var j = 0; j < nodes.length; j++) {
            var n = nodes[j];
            if (n.nodeType === 1 && (n.matches('product-card,quick-add-component') ||
                (n.querySelector && n.querySelector('product-card,quick-add-component')))) {
              scheduleInit(); return;
            }
          }
        }
      }).observe(document.body, { childList: true, subtree: true });
    }
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
  else start();
})();
