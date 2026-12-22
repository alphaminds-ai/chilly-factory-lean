/* Chrome language dictionary. Configurable scope from server
 * options; only header chrome strings translate here. Full page
 * translation needs the translation layer decision. Arabic sets
 * right-to-left direction. Currency: only verified currencies
 * are enabled server-side, so no price is ever relabelled. */
(function () {
  "use strict";
  var dict = {
    es: { "Destinations": "Destinos", "How it works": "Cómo funciona",
      "Help centre": "Ayuda", "Login": "Iniciar sesión", "Cart": "Carrito",
      "Get eSIM": "Obtener eSIM" },
    ar: { "Destinations": "الوجهات", "How it works": "كيف يعمل",
      "Help centre": "المساعدة", "Login": "تسجيل الدخول", "Cart": "السلة",
      "Get eSIM": "احصل على eSIM" },
    hi: { "Destinations": "गंतव्य", "How it works": "यह कैसे काम करता है",
      "Help centre": "सहायता", "Login": "लॉगिन", "Cart": "कार्ट",
      "Get eSIM": "eSIM लें" }
  };
  function apply(lang) {
    document.documentElement.lang = lang;
    document.documentElement.dir = lang === "ar" ? "rtl" : "ltr";
    document.querySelectorAll(".chilly-header a").forEach(function (a) {
      if (!a.dataset.chillyEn) { a.dataset.chillyEn = a.textContent.trim(); }
      var en = a.dataset.chillyEn;
      if (dict[lang] && dict[lang][en]) { a.textContent = dict[lang][en]; }
      else if (lang === "en") { a.textContent = en; }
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
