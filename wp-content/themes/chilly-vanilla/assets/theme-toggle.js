(function () {
  "use strict";
  function current() {
    return document.documentElement.getAttribute("data-theme") === "dark" ? "dark" : "light";
  }
  function paint() {
    var dark = current() === "dark";
    document.querySelectorAll(".chilly-theme-toggle").forEach(function (btn) {
      btn.setAttribute("aria-pressed", dark ? "true" : "false");
      btn.setAttribute("aria-label", dark ? "Switch to light mode" : "Switch to dark mode");
      btn.textContent = dark ? "\u2600" : "\u263E";
    });
  }
  document.addEventListener("DOMContentLoaded", function () {
    paint();
    document.querySelectorAll(".chilly-theme-toggle").forEach(function (btn) {
      btn.addEventListener("click", function () {
        var next = current() === "dark" ? "light" : "dark";
        document.documentElement.setAttribute("data-theme", next);
        try { localStorage.setItem("chilly-theme", next); } catch (e) { /* private mode */ }
        paint();
      });
    });
    // Destination filter and sort (presentation only, data already rendered).
    document.querySelectorAll("[data-all-destinations]").forEach(function (wrap) {
      var filter = wrap.querySelector(".chilly-dest-filter");
      var sort = wrap.querySelector(".chilly-dest-sort");
      var list = wrap.querySelector(".chilly-dest-list");
      var status = wrap.querySelector(".chilly-dest-status");
      var empty = wrap.querySelector(".chilly-dest-empty");
      if (!list) { return; }
      function apply() {
        var q = filter ? filter.value.trim().toLowerCase() : "";
        var items = Array.prototype.slice.call(list.children);
        items.sort(function (a, b) {
          if (sort && sort.value === "price") {
            return (parseFloat(a.dataset.destMinPriceUsd || "999999") - parseFloat(b.dataset.destMinPriceUsd || "999999"));
          }
          if (sort && sort.value === "plans") {
            return (parseInt(b.dataset.destPlans || "0", 10) - parseInt(a.dataset.destPlans || "0", 10));
          }
          return (a.dataset.destName || "").localeCompare(b.dataset.destName || "");
        });
        var shown = 0;
        items.forEach(function (li) {
          var match = !q || (li.dataset.destName || "").toLowerCase().indexOf(q) !== -1;
          li.hidden = !match;
          if (match) { shown += 1; }
          list.appendChild(li);
        });
        if (status) {
          var tpl = status.getAttribute("data-status-template") || "%1$s of %2$s destinations";
          status.textContent = tpl.replace("%1$s", String(shown)).replace("%2$s", String(items.length));
        }
        if (empty) { empty.hidden = shown !== 0; }
      }
      if (filter) { filter.addEventListener("input", apply); }
      if (sort) { sort.addEventListener("change", apply); }
      var params = new URLSearchParams(window.location.search);
      var wanted = params.get("chilly_destination") || params.get("q") || "";
      if (filter && wanted) { filter.value = wanted; apply(); }
    });
    // Plan type toggle: All, Unlimited, Fixed. Counts are rendered by
    // the plugin from published plans; this only shows and hides cards.
    document.querySelectorAll("[data-plan-picker]").forEach(function (wrap) {
      var buttons = wrap.querySelectorAll("[data-plan-filter]");
      var cards = wrap.querySelectorAll(".chilly-plan-card");
      var empty = wrap.querySelector(".chilly-plan-empty");
      buttons.forEach(function (btn) {
        btn.addEventListener("click", function () {
          var want = btn.getAttribute("data-plan-filter");
          buttons.forEach(function (b) { b.setAttribute("aria-pressed", b === btn ? "true" : "false"); });
          var shown = 0;
          cards.forEach(function (card) {
            var match = want === "all" || card.getAttribute("data-plan-type") === want;
            card.hidden = !match;
            if (match) { shown += 1; }
          });
          if (empty) { empty.hidden = shown !== 0; }
        });
      });
    });
  });
})();
