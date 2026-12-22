// Story 62: help topic filter. Deterministic, links only, not AI.
// Every topic is rendered by the server; this only hides non-matches,
// so with no script the full list stays usable.
(function () {
  // Every typed word must appear in the topic text (title, summary,
  // keywords). Empty search matches everything.
  function matches(text, query) {
    var words = String(query || "").trim().toLowerCase().split(/\s+/).filter(Boolean);
    var hay = String(text || "").toLowerCase();
    return words.every(function (w) { return hay.indexOf(w) !== -1; });
  }
  if (typeof window !== "undefined") window.chillyHelpSearch = { matches: matches };
  var root = document.querySelector("[data-help-search]");
  if (!root) return;
  var input = root.querySelector(".chilly-help-input");
  var clear = root.querySelector("[data-help-clear]");
  var count = root.querySelector("[data-help-count]");
  var empty = root.querySelector("[data-help-empty]");
  var items = Array.prototype.slice.call(root.querySelectorAll("[data-help-topic]"));
  function apply() {
    var shown = 0;
    items.forEach(function (item) {
      var show = matches(item.getAttribute("data-search"), input.value);
      item.hidden = !show;
      if (show) shown++;
    });
    clear.hidden = input.value === "";
    empty.hidden = shown !== 0;
    count.textContent = shown === 1 ? "1 help topic" : shown + " help topics";
  }
  input.addEventListener("input", apply);
  input.addEventListener("keydown", function (e) {
    if (e.key === "Escape" && input.value !== "") { input.value = ""; apply(); }
  });
  clear.addEventListener("click", function () { input.value = ""; apply(); input.focus(); });
  apply();
})();
