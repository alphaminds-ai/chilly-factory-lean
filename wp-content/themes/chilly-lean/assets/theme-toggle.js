/* Chilly Lean light/dark toggle. Persisted, follows system first visit. */
(function () {
  "use strict";
  var KEY = "chilly-theme";
  function current() {
    return document.documentElement.getAttribute("data-theme") === "dark"
      ? "dark" : "light";
  }
  function sync(btn) {
    var dark = current() === "dark";
    btn.setAttribute("aria-pressed", dark ? "true" : "false");
    btn.setAttribute("aria-label", dark ? "Switch to light mode" : "Switch to dark mode");
    btn.textContent = dark ? "☀" : "☾";
  }
  document.querySelectorAll(".chilly-theme-toggle").forEach(function (btn) {
    sync(btn);
    btn.addEventListener("click", function () {
      var next = current() === "dark" ? "light" : "dark";
      document.documentElement.setAttribute("data-theme", next);
      try { localStorage.setItem(KEY, next); } catch (e) { /* private mode */ }
      document.querySelectorAll(".chilly-theme-toggle").forEach(sync);
    });
  });
})();
