/* Destination autocomplete: debounced, abortable, keyboard and
   touch safe. Text nodes only, never markup from the API. */
(function () {
  "use strict";
  document.querySelectorAll(".chilly-search").forEach(function (form) {
    var input = form.querySelector(".chilly-search-input");
    var list = form.querySelector(".chilly-autocomplete");
    var status = form.querySelector(".chilly-autocomplete-status");
    if (!input || !list) return;
    var items = [], active = -1, timer = null, controller = null;
    function close() {
      list.hidden = true; items = []; active = -1;
      input.setAttribute("aria-expanded", "false");
      input.removeAttribute("aria-activedescendant");
    }
    function render(results, query) {
      list.textContent = ""; items = results; active = -1;
      if (!results.length) {
        var empty = document.createElement("li");
        empty.className = "chilly-autocomplete-empty";
        empty.textContent = "No destinations match. Check the spelling or browse all destinations.";
        list.appendChild(empty);
      }
      results.forEach(function (item, index) {
        var li = document.createElement("li");
        li.id = list.id + "-option-" + index;
        li.setAttribute("role", "option");
        li.setAttribute("aria-selected", "false");
        var name = document.createElement("span");
        name.textContent = (item.suggestion ? "Did you mean: " : "")
          + item.name + (item.code ? " (" + item.code + ")" : "");
        if (item.code && /^[A-Z]{2}$/.test(item.code)) {
          var flag = document.createElement("span");
          flag.className = "chilly-flag";
          flag.setAttribute("data-country-code", item.code);
          flag.setAttribute("aria-label", "Flag of " + item.name);
          flag.textContent = String.fromCodePoint(
            0x1F1E6 + item.code.charCodeAt(0) - 65,
            0x1F1E6 + item.code.charCodeAt(1) - 65);
          li.appendChild(flag);
        }
        var meta = document.createElement("span");
        meta.className = "chilly-autocomplete-meta";
        meta.textContent = item.plans + " plans · from USD " +
          Number(item.min_price).toFixed(2);
        var link = document.createElement("a"); link.className = "chilly-search-link"; link.href = item.url; link.appendChild(name); li.appendChild(link); li.appendChild(meta);
        li.addEventListener("mousedown", function (event) {
          event.preventDefault(); location.href = item.url;
        });
        li.addEventListener("touchend", function (event) {
          event.preventDefault(); location.href = item.url;
        }, { passive: false });
        list.appendChild(li);
      });
      list.hidden = false;
      input.setAttribute("aria-expanded", "true");
      if (status) status.textContent = results.length +
        " suggestions for " + query;
    }
    function move(delta) {
      if (!items.length) return;
      active = active < 0 ? (delta > 0 ? 0 : items.length - 1)
        : (active + delta + items.length) % items.length;
      Array.prototype.forEach.call(list.children, function (li, index) {
        li.setAttribute("aria-selected", index === active ? "true" : "false");
        li.classList.toggle("is-active", index === active);
      });
      input.setAttribute("aria-activedescendant",
        list.id + "-option-" + active);
    }
    input.addEventListener("input", function () {
      var query = input.value.trim().slice(0, 80);
      clearTimeout(timer);
      if (controller) controller.abort();
      if (query.length < 2) { close(); return; }
      timer = setTimeout(function () {
        controller = new AbortController();
        fetch("/wp-json/chilly/v1/autocomplete?q=" +
          encodeURIComponent(query) + "&currency=USD",
          { signal: controller.signal, headers: { Accept: "application/json" } })
          .then(function (r) { return r.ok ? r.json() : { results: [] }; })
          .then(function (data) {
            if (input.value.trim() === query) render(data.results || [], query);
          })
          .catch(function (error) {
            if (error.name !== "AbortError") close();
          });
      }, 180);
    });
    input.addEventListener("keydown", function (event) {
      if (event.key === "ArrowDown") { event.preventDefault(); move(1); }
      else if (event.key === "ArrowUp") { event.preventDefault(); move(-1); }
      else if (event.key === "Escape") { close(); }
      else if (event.key === "Enter" && active >= 0 && items[active]) {
        event.preventDefault(); location.href = items[active].url;
      }
    });
    document.addEventListener("click", function (event) {
      if (!form.contains(event.target)) close();
    });
  });
})();
