/**
 * 典礼暦 — standalone version: in-place navigation, day detail dialog, keyword search.
 * Markup and data: lib.php (served by index.php; ?ajax=calendar / ?ajax=search return { html }).
 *
 * Calendar: month nav, day clicks, 今日 and the date field update in place (no reload, no jump).
 * Detail:   choosing a day (day click, date field, search result) opens the <dialog> as a modal;
 *           Esc, × and a backdrop click close it.
 * Search:   results update while typing.
 * Without JS, or if a request fails, links and forms fall back to normal page loads.
 */
(() => {
  const root = document.querySelector("#lit-app");
  if (!root) return;
  root.classList.add("lit-js"); // hides the no-JS submit buttons

  /** Keep ?lit_… params in the address bar in sync, without adding history entries. */
  const syncUrl = (params) => {
    const url = new URL(location.href);
    Object.entries(params).forEach(([key, value]) => {
      if (value) url.searchParams.set(key, value);
      else url.searchParams.delete(key);
    });
    history.replaceState(history.state, "", url.pathname + url.search + url.hash);
  };

  const getHtml = async (endpoint, signal) => {
    const res = await fetch(endpoint, { signal, headers: { Accept: "application/json" } });
    if (!res.ok) throw new Error(`HTTP ${res.status}`);
    const { html } = await res.json();
    return String(html);
  };

  /* ------------------------------------------------------------------ Detail dialog */

  // The <dialog> is kept across calendar updates (only its body is replaced), so wire it once.
  const dialog = root.querySelector(".lit-detail");
  const canModal = dialog && typeof dialog.showModal === "function";

  const openDetail = () => {
    if (canModal && !dialog.open) dialog.showModal();
  };

  if (canModal) {
    // Rendered `open` (inline) when the page was loaded with ?lit_date — upgrade to a modal.
    // close() queues a "close" event; skip it so the URL keeps the date.
    let skipNextClose = false;
    if (dialog.open) {
      skipNextClose = true;
      dialog.close();
      dialog.showModal();
    }
    // Backdrop click: the click lands on the <dialog> itself, outside .lit-detail-inner.
    dialog.addEventListener("click", (e) => {
      if (e.target === dialog) dialog.close();
    });
    // Closed (×, Esc, backdrop): drop the date from the URL so a reload doesn't reopen it.
    dialog.addEventListener("close", () => {
      if (skipNextClose) {
        skipNextClose = false;
        return;
      }
      syncUrl({ lit_date: "" });
    });
  }

  /* ------------------------------------------------------------------ Calendar */

  const DATE_DEBOUNCE = 400; // typing a year fires a change per digit: 0002 → 0020 → 0202 → 2027
  let calController = null;
  let dateTimer = null;

  /** Replace everything except the date form (typing isn't interrupted), the dialog and the search block. */
  const swapCalendar = (cal, next, fromDateField) => {
    const oldForm = cal.querySelector(".lit-date-form");
    const newInput = next.querySelector(".lit-date-form input[name=lit_date]");
    if (oldForm && newInput && !fromDateField) oldForm.elements.lit_date.value = newInput.value;

    const oldNav = cal.querySelector(".lit-month-nav");
    const newNav = next.querySelector(".lit-month-nav");
    if (oldNav && newNav) oldNav.replaceWith(newNav);

    const oldBody = cal.querySelector(".lit-detail-body");
    const newBody = next.querySelector(".lit-detail-body");
    if (oldBody && newBody) oldBody.innerHTML = newBody.innerHTML;

    // Kept blocks stay in place; the grid/legend/source are appended after them.
    const kept = ".lit-toolbar, .lit-detail, .liturgy-search";
    [...cal.children].forEach((el) => !el.matches(kept) && el.remove());
    [...next.children].forEach((el) => !el.matches(kept) && cal.append(el));
    cal.dataset.month = next.dataset.month;
  };

  /** @returns {Promise<boolean>} true when the calendar was updated */
  const loadCalendar = async (params, { focusSelector = "", fallbackHref = "", fromDateField = false } = {}) => {
    const cal = root.querySelector(".liturgy-calendar");
    if (!cal) return false;
    const endpoint = new URL(cal.dataset.endpoint, location.href);
    if (params.month) endpoint.searchParams.set("month", params.month);
    if (params.date) endpoint.searchParams.set("date", params.date);

    if (calController) calController.abort();
    calController = new AbortController();
    cal.setAttribute("aria-busy", "true");

    try {
      const tpl = document.createElement("template");
      tpl.innerHTML = (await getHtml(endpoint, calController.signal)).trim();
      const next = tpl.content.querySelector(".liturgy-calendar");
      if (!next) throw new Error("Unexpected response");
      swapCalendar(cal, next, fromDateField);
      cal.removeAttribute("aria-busy");
      syncUrl({ lit_month: params.month, lit_date: params.date });

      // The clicked element was replaced — put focus back on its counterpart
      // (before opening the dialog, so closing it returns focus there).
      if (focusSelector) {
        const target = cal.querySelector(focusSelector) || cal.querySelector(".lit-month-title");
        if (target) {
          if (!target.matches("a, button, input")) target.setAttribute("tabindex", "-1");
          target.focus({ preventScroll: true });
        }
      }

      // A specific day was chosen → show its details. Month nav / 今日 only change the grid.
      if (params.date) openDetail();
      return true;
    } catch (err) {
      if (err.name === "AbortError") return false;
      cal.removeAttribute("aria-busy");
      if (fallbackHref) location.href = fallbackHref;
      return false;
    }
  };

  const loadDate = (input) => {
    const date = input.value;
    // Ignore incomplete values and intermediate years while typing.
    if (!/^\d{4}-\d{2}-\d{2}$/.test(date)) return;
    if ((input.min && date < input.min) || (input.max && date > input.max)) return;
    const fallback = new URL(input.form.action, location.href);
    fallback.searchParams.set("lit_date", date);
    loadCalendar({ date }, { fallbackHref: fallback.href, fromDateField: true });
  };

  /* ------------------------------------------------------------------ Search */

  const SEARCH_DEBOUNCE = 300;
  let searchController = null;
  let searchTimer = null;

  const runSearch = async (form) => {
    const box = form.closest(".liturgy-search");
    const output = box.querySelector(".lit-search-output");
    const q = form.elements.lit_q.value.trim();
    const all = form.elements.lit_all.checked;

    if (searchController) searchController.abort();
    syncUrl({ lit_q: q, lit_all: q && all ? "1" : "" });
    if (!q) {
      output.innerHTML = "";
      return;
    }

    const endpoint = new URL(box.dataset.endpoint, location.href);
    endpoint.searchParams.set("q", q);
    if (all) endpoint.searchParams.set("all", "1");

    searchController = new AbortController();
    box.setAttribute("aria-busy", "true");
    try {
      output.innerHTML = await getHtml(endpoint, searchController.signal);
      box.removeAttribute("aria-busy");
    } catch (err) {
      if (err.name === "AbortError") return;
      box.removeAttribute("aria-busy");
      form.submit(); // fall back to a normal page load
    }
  };

  /* ------------------------------------------------------------------ Events */

  root.addEventListener("click", (e) => {
    if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;

    // Calendar: month nav, day cells, 今日
    const navLink = e.target.closest(".liturgy-calendar a[data-lit-focus]");
    if (navLink) {
      e.preventDefault();
      clearTimeout(dateTimer);
      const params = new URL(navLink.href, location.href).searchParams;
      loadCalendar(
        { month: params.get("lit_month") || "", date: params.get("lit_date") || "" },
        { focusSelector: `[data-lit-focus="${CSS.escape(navLink.dataset.litFocus)}"]`, fallbackHref: navLink.href }
      );
      return;
    }

    // Search result → show that day (focus stays on the result, so closing the dialog returns there)
    const resultLink = e.target.closest(".lit-search-list a[data-lit-date]");
    if (resultLink) {
      e.preventDefault();
      const date = resultLink.dataset.litDate;
      loadCalendar({ month: date.slice(0, 7), date }, { fallbackHref: resultLink.href });
    }
  });

  root.addEventListener("change", (e) => {
    if (e.target.id === "lit-date") {
      clearTimeout(dateTimer);
      dateTimer = setTimeout(() => loadDate(e.target), DATE_DEBOUNCE);
    }
    if (e.target.name === "lit_all" && e.target.form) {
      clearTimeout(searchTimer);
      runSearch(e.target.form);
    }
  });

  root.addEventListener("input", (e) => {
    if (e.target.id !== "lit-q") return;
    clearTimeout(searchTimer);
    searchTimer = setTimeout(() => runSearch(e.target.form), SEARCH_DEBOUNCE);
  });

  root.addEventListener("submit", (e) => {
    const dateForm = e.target.closest(".lit-date-form");
    if (dateForm) {
      e.preventDefault();
      clearTimeout(dateTimer);
      loadDate(dateForm.elements.lit_date);
      return;
    }
    const searchForm = e.target.closest(".lit-search-form");
    if (searchForm) {
      e.preventDefault();
      clearTimeout(searchTimer);
      runSearch(searchForm);
    }
  });
})();
