/* Chrome language dictionary. Configurable scope from server
 * options; only header chrome strings translate here. Full page
 * translation needs the translation layer decision. Arabic sets
 * right-to-left direction. Currency: only verified currencies
 * are enabled server-side, so no price is ever relabelled. */
(function () {
  "use strict";
  var dict = {
    es: { "Login": "Iniciar sesión", "Cart": "Carrito" },
    ar: { "Login": "تسجيل الدخول", "Cart": "السلة" },
    hi: { "Login": "लॉगिन", "Cart": "कार्ट" }
  };
  function apply(lang) {
    document.documentElement.lang = lang;
    document.documentElement.dir = lang === "ar" ? "rtl" : "ltr";
    document.querySelectorAll(".chilly-header a").forEach(function (a) {
      if (a.closest(".chilly-logo")) { return; }
      var label = a.querySelector(".wp-block-navigation-item__label");
      if (!a.dataset.chillyEn) {
        a.dataset.chillyEn = (label ? label.textContent : a.textContent)
          .trim().replace(/\s*\d+$/, "");
      }
      var en = a.dataset.chillyEn;
      var host = label || a;
      var node = [...host.childNodes].find(function (n) { return n.nodeType === 3 && n.textContent.trim(); });
      if (!node) { return; }
      if (dict[lang] && dict[lang][en]) { node.textContent = dict[lang][en] + " "; }
      else if (lang === "en") { node.textContent = en + " "; }
    });
    document.querySelectorAll(".chilly-language-select").forEach(function (s) { s.value = lang; });
  }
  var saved = localStorage.getItem("chilly-language") || "en";
  apply(saved);
  document.addEventListener("change", function (e) {
    if (e.target.classList.contains("chilly-language-select")) {
      localStorage.setItem("chilly-language", e.target.value);
      apply(e.target.value);
    }
    if (e.target.classList.contains("chilly-currency-select")) {
      localStorage.setItem("chilly-currency", e.target.value);
      document.documentElement.setAttribute("data-chilly-currency", e.target.value);
    }
  });
  var cur = localStorage.getItem("chilly-currency");
  if (cur) {
    document.querySelectorAll(".chilly-currency-select option").forEach(function (o) {
      if (o.value === cur && !o.disabled) {
        document.documentElement.setAttribute("data-chilly-currency", cur);
      }
    });
  }

})();
