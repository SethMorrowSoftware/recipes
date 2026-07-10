// public_html/assets/js/shopping.js
// Shopping list interactions: add manual, toggle, remove, clear all,
// 🥕 Stock pantry (move checked → pantry), print.

import { apiFetch, toast } from './app.js';
import { setWindowContext } from './window-context.js';

const page = document.querySelector('[data-page="shopping"]');
if (page) {
  setWindowContext({ page: 'shopping' });

  const list      = page.querySelector('[data-js="list"]');
  const stockBtn  = page.querySelector('[data-js="stock-pantry"]');
  const stockN    = page.querySelector('[data-js="stock-count"]');
  const checkedN  = page.querySelector('[data-js="count-checked"]');
  const totalN    = page.querySelector('[data-js="count-total"]');
  const printBtn  = page.querySelector('[data-js="print-btn"]');
  const clearBtn  = page.querySelector('[data-js="clear-all"]');
  const addForm   = page.querySelector('[data-js="add-form"]');

  const countPill = page.querySelector('[data-js="count-pill"]');
  // Track previous total so we only reload to swap in the empty-state UI when
  // the list actually drained (vs. the page rendering with zero rows).
  let lastTotal = list ? list.querySelectorAll('.shop-row').length : 0;
  const recompute = () => {
    if (!list) return;
    const rows = list.querySelectorAll('.shop-row');
    const total = rows.length;
    let checked = 0;
    rows.forEach(r => { if (r.querySelector('.shop-check.checked')) checked++; });
    if (checkedN) checkedN.textContent = checked;
    if (totalN)   totalN.textContent   = total;
    if (stockBtn) {
      stockBtn.hidden = checked === 0;
      if (stockN) stockN.textContent = checked;
    }
    if (countPill) countPill.style.display = total === 0 ? 'none' : '';
    if (clearBtn) clearBtn.hidden = total === 0;
    if (total === 0 && lastTotal > 0) {
      // List just drained — reload so the server renders the empty state
      // (which also hides the print/clear buttons via PHP conditionals).
      lastTotal = 0;
      setTimeout(() => location.reload(), 250);
      return;
    }
    lastTotal = total;
  };

  // ---- add form ----------------------------------------------------------
  if (addForm) {
    addForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      const input = addForm.querySelector('input[name="name"]');
      const name = (input.value || '').trim();
      if (!name) return;
      try {
        await apiFetch('/api/shopping', {
          method: 'POST',
          body: JSON.stringify({ name, source: 'manual' }),
        });
        input.value = '';
        location.reload();
      } catch {}
    });
  }

  // ---- row actions -------------------------------------------------------
  if (list) {
    list.addEventListener('click', async (e) => {
      const row = e.target.closest('.shop-row');
      if (!row) return;
      const action = e.target.closest('[data-action]')?.dataset.action;
      if (!action) return;
      const id = row.dataset.id;

      if (action === 'toggle') {
        e.preventDefault();
        const check = row.querySelector('.shop-check');
        const name  = row.querySelector('.shop-name');
        const isChecked = check.classList.contains('checked');
        try {
          await apiFetch(`/api/shopping/${id}`, {
            method: 'PATCH',
            body: JSON.stringify({ checked: !isChecked }),
          });
          check.classList.toggle('checked', !isChecked);
          check.setAttribute('aria-pressed', !isChecked ? 'true' : 'false');
          if (name) name.classList.toggle('checked', !isChecked);
          recompute();
        } catch {}
        return;
      }
      if (action === 'remove') {
        e.preventDefault();
        try {
          await apiFetch(`/api/shopping/${id}`, { method: 'DELETE' });
          const group = row.closest('.shop-aisle-group');
          row.remove();
          // Drop the aisle header if that was its last item.
          if (group && !group.querySelector('.shop-row')) group.remove();
          recompute();
        } catch {}
      }
    });
  }

  // ---- stock pantry ------------------------------------------------------
  if (stockBtn) {
    stockBtn.addEventListener('click', async () => {
      stockBtn.disabled = true;
      try {
        const { data } = await apiFetch('/api/shopping/move-to-pantry', { method: 'POST' });
        const { added, moved } = data || {};
        let msg;
        if (!moved)              msg = 'No checked items to move.';
        else if (added === 0)    msg = `Moved ${moved} item${moved === 1 ? '' : 's'} off your list — already in pantry`;
        else if (added === moved)msg = `🥕 ${added} item${added === 1 ? '' : 's'} added to pantry`;
        else                     msg = `🥕 ${added} new to pantry, ${moved - added} already had`;
        toast(msg);
        location.reload();
      } catch {
        stockBtn.disabled = false;
      }
    });
  }

  // ---- clear all ---------------------------------------------------------
  if (clearBtn) {
    clearBtn.addEventListener('click', async () => {
      if (!confirm('Clear the entire shopping list?')) return;
      try {
        await apiFetch('/api/shopping', { method: 'DELETE' });
        location.reload();
      } catch {}
    });
  }

  // ---- print -------------------------------------------------------------
  if (printBtn) printBtn.addEventListener('click', () => window.print());
}

// Note: the "🛒 Add to shopping" detail-page action handler now lives in
// app.js (loaded on every page) so it works on the recipe detail view, which
// does not load this module.
