/* Story 18/53/54: plan selection, Unlimited/Fixed toggle, days selector
   for one-day plans, and a clear browser-only dry-run cart/checkout.
   No order, payment or provisioning: products stay not purchasable. */
(function () {
  "use strict";
  var CART_KEY = "chilly-dryrun-cart";
  function fmt(usd) {
    return window.chillyFormatPrice ? window.chillyFormatPrice(usd) : "USD " + usd.toFixed(2);
  }
  function loadCart() {
    try {
      var items = JSON.parse(localStorage.getItem(CART_KEY) || "[]");
      return Array.isArray(items) ? items.filter(function (i) {
        return i && isFinite(i.unitUsd) && isFinite(i.days) && i.title;
      }) : [];
    } catch (e) { return []; }
  }
  function saveCart(items) {
    try { localStorage.setItem(CART_KEY, JSON.stringify(items)); } catch (e) {}
    updateBadge(items);
  }
  function updateBadge(items) {
    items = items || loadCart();
    document.querySelectorAll(".chilly-cart-count").forEach(function (el) {
      el.textContent = String(items.length);
      el.hidden = items.length === 0;
    });
  }

  /* Destination plan picker */
  var form = document.querySelector(".chilly-plan-form");
  if (form) {
    var rows = Array.prototype.slice.call(form.querySelectorAll(".chilly-plan-row"));
    var out = form.querySelector(".chilly-selected-price");
    var breakdown = form.querySelector(".chilly-price-breakdown");
    var selector = form.querySelector(".chilly-days-selector");
    var daysInput = form.querySelector(".chilly-days-input");
    var note = form.querySelector(".chilly-added-note");
    function checked() { return form.querySelector(".chilly-plan-row input:checked"); }
    function days() {
      var n = parseInt(daysInput && daysInput.value, 10);
      if (!isFinite(n)) n = 1;
      n = Math.max(1, Math.min(30, n));
      if (daysInput) daysInput.value = String(n);
      return n;
    }
    function render() {
      var r = checked();
      if (!r || !out) return;
      var addBtn0 = form.querySelector(".chilly-add-to-cart");
      if (r.closest(".chilly-plan-row").hidden) {
        // Zero-result filter: no invisible plan can be added.
        out.textContent = "—";
        out.removeAttribute("data-chilly-price-usd");
        if (breakdown) breakdown.textContent = "";
        if (selector) selector.hidden = true;
        if (addBtn0) addBtn0.disabled = true;
        return;
      }
      if (addBtn0) addBtn0.disabled = false;
      var unit = parseFloat(r.getAttribute("data-price-usd"));
      if (!isFinite(unit)) { out.textContent = r.getAttribute("data-price-label") || ""; return; }
      var oneDay = r.getAttribute("data-one-day") === "1";
      if (selector) selector.hidden = !oneDay;
      var d = oneDay ? days() : 1;
      var total = unit * d; // d is clamped days for one-day plans, else 1
      out.setAttribute("data-chilly-price-usd", String(total));
      out.textContent = fmt(total);
      if (breakdown) {
        breakdown.textContent = oneDay
          ? "(" + fmt(unit) + " × " + d + (d === 1 ? " day" : " days") + " = " + fmt(total) + ")"
          : "";
      }
    }
    rows.forEach(function (row) {
      var r = row.querySelector("input[type=radio]");
      if (r) r.addEventListener("change", render);
    });
    if (daysInput) daysInput.addEventListener("change", render);
    var minus = form.querySelector(".chilly-days-minus");
    var plus = form.querySelector(".chilly-days-plus");
    if (minus) minus.addEventListener("click", function () {
      daysInput.value = String(Math.max(1, days() - 1)); render();
    });
    if (plus) plus.addEventListener("click", function () {
      daysInput.value = String(Math.min(30, days() + 1)); render();
    });
    /* Unlimited / Fixed data toggle, counts derived server-side. */
    var toggleBtns = document.querySelectorAll(".chilly-data-toggle-btn");
    var noMatch = form.querySelector(".chilly-no-matching-plans");
    toggleBtns.forEach(function (btn) {
      btn.addEventListener("click", function () {
        var filter = btn.getAttribute("data-filter");
        toggleBtns.forEach(function (b) {
          b.setAttribute("aria-pressed", b === btn ? "true" : "false");
        });
        var visible = 0;
        rows.forEach(function (row) {
          var show = filter === "all" || row.getAttribute("data-plan-type") === filter;
          row.hidden = !show;
          if (show) visible++;
        });
        if (noMatch) noMatch.hidden = visible !== 0;
        var r = checked();
        if (r && r.closest(".chilly-plan-row").hidden) {
          var first = rows.filter(function (row) { return !row.hidden; })[0];
          if (first) first.querySelector("input[type=radio]").checked = true;
        }
        render();
      });
    });
    var addBtn = form.querySelector(".chilly-add-to-cart");
    if (addBtn) addBtn.addEventListener("click", function () {
      var r = checked();
      if (!r || r.closest(".chilly-plan-row").hidden) return;
      var unit = parseFloat(r.getAttribute("data-price-usd")) || 0;
      var d = r.getAttribute("data-one-day") === "1" ? days() : 1;
      var items = loadCart().filter(function (i) { return i.id !== r.value; });
      items.push({
        id: r.value,
        title: r.getAttribute("data-plan-title") || "",
        destination: r.getAttribute("data-destination") || "",
        finePrint: r.getAttribute("data-fine-print") || "",
        unitUsd: unit, days: d
      });
      saveCart(items);
      if (note) note.textContent = "Added to cart.";
    });
    render();
  }

  /* Cart / checkout dry-run panels */
  document.querySelectorAll("[data-dryrun-panel]").forEach(function (panel) {
    var box = panel.querySelector(".chilly-cart-items");
    var empty = panel.querySelector(".chilly-cart-empty");
    var totalEl = panel.querySelector(".chilly-cart-total");
    function renderCart() {
      var items = loadCart();
      box.textContent = "";
      var grand = 0;
      items.forEach(function (item, idx) {
        var line = item.unitUsd * item.days;
        grand += line;
        var row = document.createElement("div");
        row.className = "chilly-cart-item";
        var main = document.createElement("span");
        main.className = "chilly-cart-item-main";
        main.textContent = item.title + (item.destination ? " — " + item.destination : "");
        var maths = document.createElement("span");
        maths.className = "chilly-cart-item-maths";
        maths.textContent = fmt(item.unitUsd) + " × " + item.days +
          (item.days === 1 ? " day" : " days") + " = " + fmt(line);
        row.appendChild(main); row.appendChild(maths);
        /* Story 30: repeat plan fine print in cart and checkout. */
        var fine = document.createElement("span");
        fine.className = "chilly-cart-fine";
        fine.textContent = item.finePrint ||
          "Plan fine print was not saved with this cart item — check the plan before checkout.";
        row.appendChild(fine);
        if (panel.getAttribute("data-dryrun-panel") === "cart") {
          var rm = document.createElement("button");
          rm.type = "button"; rm.className = "chilly-cart-remove";
          rm.textContent = "Remove";
          rm.setAttribute("aria-label", "Remove " + item.title);
          rm.addEventListener("click", function () {
            var next = loadCart(); next.splice(idx, 1); saveCart(next); renderCart();
          });
          row.appendChild(rm);
        }
        box.appendChild(row);
      });
      if (empty) empty.hidden = items.length !== 0;
      if (totalEl) totalEl.textContent = fmt(grand);
      updateBadge(items);
    }
    var clear = panel.querySelector(".chilly-clear-cart");
    if (clear) clear.addEventListener("click", function () {
      saveCart([]); renderCart();
    });
    panel._chillyRenderCart = renderCart;
    renderCart();
  });

  /* Currency switch re-renders breakdown and cart totals. */
  document.querySelectorAll(".chilly-currency-select").forEach(function (s) {
    s.addEventListener("change", function () {
      var r = document.querySelector(".chilly-plan-row input:checked");
      if (r) r.dispatchEvent(new Event("change"));
      document.querySelectorAll("[data-dryrun-panel]").forEach(function (p) {
        if (p._chillyRenderCart) p._chillyRenderCart();
      });
    });
  });
  updateBadge();
})();
