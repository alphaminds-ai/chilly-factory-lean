/* Story 116 repair: vanilla purchase flow (plugin gap, DESIGN.md
   section 9). Plan selection, days selector for one-day plans,
   travellers 1-10, selected price with breakdown, browser-only
   dry-run cart and checkout panels. Total = unit x days x
   travellers. No order, payment or provisioning is created. */
(function () {
  "use strict";
  var CART_KEY = "chilly-dryrun-cart";
  function fmt(usd) {
    return window.chillyFormatPrice
      ? window.chillyFormatPrice(usd)
      : "USD " + usd.toFixed(2);
  }
  function clampTravellers(v) {
    var n = parseInt(v, 10);
    return Math.max(1, Math.min(10, isFinite(n) ? n : 1));
  }
  function lineTotal(unitUsd, days, travellers) {
    return unitUsd * days * clampTravellers(travellers);
  }
  window.chillyCartMath = {
    clampTravellers: clampTravellers,
    lineTotal: lineTotal,
  };
  function loadCart() {
    try {
      var items = JSON.parse(localStorage.getItem(CART_KEY) || "[]");
      return Array.isArray(items)
        ? items
            .filter(function (i) {
              return i && isFinite(i.unitUsd) && isFinite(i.days) && i.title;
            })
            .map(function (i) {
              i.travellers = clampTravellers(i.travellers);
              return i;
            })
        : [];
    } catch (e) {
      return [];
    }
  }
  function saveCart(items) {
    try {
      localStorage.setItem(CART_KEY, JSON.stringify(items));
    } catch (e) { /* private mode: cart simply does not persist */ }
    updateBadge(items);
  }
  function updateBadge(items) {
    items = items || loadCart();
    var count = items.reduce(function (sum, i) {
      return sum + clampTravellers(i.travellers);
    }, 0);
    document.querySelectorAll(".chilly-cart-count").forEach(function (el) {
      el.textContent = String(count);
      el.hidden = count === 0;
    });
  }

  /* Destination and single-product plan picker forms. */
  document.querySelectorAll(".chilly-plan-form").forEach(function (form) {
    var rows = Array.prototype.slice.call(
      form.querySelectorAll(".chilly-plan-row"));
    var out = form.querySelector(".chilly-selected-price");
    var breakdown = form.querySelector(".chilly-price-breakdown");
    var selector = form.querySelector(".chilly-days-selector");
    var note = form.querySelector(".chilly-added-note");
    var addBtn = form.querySelector(".chilly-add-to-cart");
    function checked() {
      return form.querySelector(".chilly-plan-row input:checked");
    }
    function stepper(name, max) {
      var input = form.querySelector(".chilly-" + name + "-input");
      function value() {
        var n = parseInt(input && input.value, 10);
        if (!isFinite(n)) n = 1;
        n = Math.max(1, Math.min(max, n));
        if (input) input.value = String(n);
        return n;
      }
      if (input) input.addEventListener("change", render);
      [["minus", -1], ["plus", 1]].forEach(function (pair) {
        var btn = form.querySelector(".chilly-" + name + "-" + pair[0]);
        if (btn) {
          btn.addEventListener("click", function () {
            if (input) input.value = String(value() + pair[1]);
            render();
          });
        }
      });
      return value;
    }
    var days = stepper("days", 30);
    var travellers = stepper("travellers", 10);
    function render() {
      var r = checked();
      if (!r || !out) return;
      if (r.closest(".chilly-plan-row").hidden) {
        /* Zero-result filter: no invisible plan can be added. */
        out.textContent = "—";
        out.removeAttribute("data-chilly-price-usd");
        if (breakdown) breakdown.textContent = "";
        if (selector) selector.hidden = true;
        if (addBtn) addBtn.disabled = true;
        return;
      }
      if (addBtn) addBtn.disabled = false;
      var unit = parseFloat(r.getAttribute("data-price-usd"));
      if (!isFinite(unit)) {
        out.textContent = r.getAttribute("data-price-label") || "";
        return;
      }
      var oneDay = r.getAttribute("data-one-day") === "1";
      if (selector) selector.hidden = !oneDay;
      var d = oneDay ? days() : 1;
      var t = travellers();
      var total = lineTotal(unit, d, t);
      out.setAttribute("data-chilly-price-usd", String(total));
      out.textContent = fmt(total);
      if (breakdown) {
        var parts = [fmt(unit)];
        if (oneDay) parts.push(d + (d === 1 ? " day" : " days"));
        if (t > 1 || !oneDay) {
          parts.push(t + (t === 1 ? " traveller" : " travellers"));
        }
        breakdown.textContent = parts.length > 1
          ? "(" + parts.join(" × ") + " = " + fmt(total) + ")"
          : "";
      }
    }
    rows.forEach(function (row) {
      var r = row.querySelector("input[type=radio]");
      if (r) r.addEventListener("change", render);
      row.addEventListener("click", function (event) {
        if (event.target.closest("a, details, summary")) return;
        if (r && !r.checked) {
          r.checked = true;
          r.dispatchEvent(new Event("change", { bubbles: true }));
        }
      });
    });
    /* All, Unlimited and Fixed toggle: counts are rendered by the
       plugin from the same classification as the cards. */
    var wrap = form.closest("[data-plan-picker]") || form;
    var toggleBtns = wrap.querySelectorAll("[data-plan-filter]");
    var noMatch = form.querySelector(".chilly-no-matching-plans");
    toggleBtns.forEach(function (btn) {
      btn.addEventListener("click", function () {
        var filter = btn.getAttribute("data-plan-filter");
        toggleBtns.forEach(function (b) {
          b.setAttribute("aria-pressed", b === btn ? "true" : "false");
        });
        var visible = 0;
        rows.forEach(function (row) {
          var show = filter === "all"
            || row.getAttribute("data-plan-type") === filter;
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
    if (addBtn) {
      addBtn.addEventListener("click", function () {
        var r = checked();
        if (!r || r.closest(".chilly-plan-row").hidden) return;
        var unit = parseFloat(r.getAttribute("data-price-usd")) || 0;
        var oneDay = r.getAttribute("data-one-day") === "1";
        var items = loadCart().filter(function (i) {
          return String(i.id) !== String(r.value);
        });
        items.push({
          id: r.value,
          title: r.getAttribute("data-plan-title") || "",
          destination: r.getAttribute("data-destination") || "",
          finePrint: r.getAttribute("data-fine-print") || "",
          unitUsd: unit,
          days: oneDay ? days() : 1,
          travellers: travellers(),
          oneDay: oneDay,
        });
        saveCart(items);
        if (note) note.textContent = "Added to cart.";
      });
    }
    render();
  });

  /* Cart and checkout dry-run panels. */
  document.querySelectorAll("[data-dryrun-panel]").forEach(function (panel) {
    var box = panel.querySelector(".chilly-cart-items");
    var empty = panel.querySelector(".chilly-cart-empty");
    var totalEl = panel.querySelector(".chilly-cart-total");
    function renderCart() {
      var items = loadCart();
      box.textContent = "";
      var grand = 0;
      items.forEach(function (item, idx) {
        var line = lineTotal(item.unitUsd, item.days, item.travellers);
        grand += line;
        var row = document.createElement("div");
        row.className = "chilly-cart-item";
        var main = document.createElement("span");
        main.className = "chilly-cart-item-main";
        main.textContent = item.title
          + (item.destination ? " — " + item.destination : "");
        var maths = document.createElement("span");
        maths.className = "chilly-cart-item-maths";
        maths.textContent = fmt(item.unitUsd)
          + (item.oneDay === false
            ? ""
            : " × " + item.days + (item.days === 1 ? " day" : " days"))
          + " × " + item.travellers
          + (item.travellers === 1 ? " traveller" : " travellers")
          + " = " + fmt(line);
        row.appendChild(main);
        row.appendChild(maths);
        var fine = document.createElement("span");
        fine.className = "chilly-cart-fine";
        fine.textContent = item.finePrint
          || "Plan fine print was not saved with this cart item — "
            + "check the plan before checkout.";
        row.appendChild(fine);
        if (panel.getAttribute("data-dryrun-panel") === "cart") {
          [["minus", "−", -1], ["plus", "+", 1]].forEach(function (pair) {
            var qb = document.createElement("button");
            qb.type = "button";
            qb.textContent = pair[1];
            qb.className = "chilly-cart-qty-btn chilly-cart-qty-" + pair[0];
            qb.setAttribute("aria-label",
              (pair[2] < 0 ? "Remove one traveller from "
                           : "Add one traveller to ") + item.title);
            qb.addEventListener("click", function () {
              var next = loadCart();
              if (next[idx]) {
                next[idx].travellers =
                  clampTravellers(next[idx].travellers + pair[2]);
                saveCart(next);
                renderCart();
              }
            });
            row.appendChild(qb);
          });
          var rm = document.createElement("button");
          rm.type = "button";
          rm.className = "chilly-cart-remove";
          rm.textContent = "Remove";
          rm.setAttribute("aria-label", "Remove " + item.title);
          rm.addEventListener("click", function () {
            var next = loadCart();
            next.splice(idx, 1);
            saveCart(next);
            renderCart();
          });
          row.appendChild(rm);
        }
        box.appendChild(row);
      });
      if (empty) empty.hidden = items.length !== 0;
      if (totalEl) totalEl.textContent = fmt(grand);
      updateBadge(items);
    }
    var termsBox = panel.querySelector('input[name="chilly_terms_accept"]');
    var termsNote = panel.querySelector(".chilly-terms-note");
    if (termsBox && termsNote) {
      termsBox.addEventListener("change", function () {
        termsNote.setAttribute("data-terms-state",
          termsBox.checked ? "ticked" : "unticked");
        termsNote.textContent = termsBox.checked
          ? "Terms accepted. Payment stays disabled on this "
            + "dry-run staging site."
          : "Tick the box to confirm you accept the terms. Payment "
            + "stays disabled on this dry-run staging site either way.";
      });
    }
    var clear = panel.querySelector(".chilly-clear-cart");
    if (clear) {
      clear.addEventListener("click", function () {
        saveCart([]);
        renderCart();
      });
    }
    panel._chillyRenderCart = renderCart;
    renderCart();
  });
  updateBadge();
})();
