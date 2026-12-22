/* Story 53: destination search dropdown (least live price), language and
   currency selectors. Data comes from window.chillyDestinations, derived
   server-side from published WooCommerce categories/products. */
(function () {
  "use strict";
  var RATES = { USD: 1, AED: 3.6725, EUR: 0.92, GBP: 0.79, INR: 83 };
  var SYMBOLS = { USD: "USD ", AED: "AED ", EUR: "EUR ", GBP: "GBP ", INR: "INR " };
  var I18N = {
    en: {}, // source strings
    ar: { "Destinations": "الوجهات", "How it works": "كيف يعمل", "Help centre": "مركز المساعدة", "Get eSIM": "احصل على eSIM", "Land connected. Skip the roaming bill.": "ابقَ متصلاً وتجنب فاتورة التجوال.", "Where are you travelling?": "إلى أين تسافر؟", "Search": "بحث", "from": "من", "Search your destination, pick a plan, install by QR code, and turn on data when you arrive.": "ابحث عن وجهتك واختر خطة وثبّت برمز QR.", "Travel eSIM, ready before you fly": "eSIM للسفر، جاهز قبل الطيران", "Instant QR delivery": "تسليم QR فوري", "Keep your number": "احتفظ برقمك", "Fine print before checkout": "الشروط قبل الدفع" },
    hi: { "Destinations": "गंतव्य", "How it works": "यह कैसे काम करता है", "Help centre": "सहायता केंद्र", "Get eSIM": "eSIM लें", "Land connected. Skip the roaming bill.": "जुड़े हुए उतरें। रोमिंग बिल छोड़ें।", "Where are you travelling?": "आप कहाँ यात्रा कर रहे हैं?", "Search": "खोजें", "from": "से", "Search your destination, pick a plan, install by QR code, and turn on data when you arrive.": "अपना गंतव्य खोजें, प्लान चुनें, QR कोड से इंस्टॉल करें।", "Travel eSIM, ready before you fly": "यात्रा eSIM, उड़ान से पहले तैयार", "Instant QR delivery": "तुरंत QR डिलीवरी", "Keep your number": "अपना नंबर रखें", "Fine print before checkout": "चेकआउट से पहले शर्तें" },
    es: { "Destinations": "Destinos", "How it works": "Cómo funciona", "Help centre": "Ayuda", "Get eSIM": "Obtener eSIM", "Land connected. Skip the roaming bill.": "Aterriza conectado. Evita el roaming.", "Where are you travelling?": "¿A dónde viajas?", "Search": "Buscar", "from": "desde", "Search your destination, pick a plan, install by QR code, and turn on data when you arrive.": "Busca tu destino, elige un plan e instala por QR.", "Travel eSIM, ready before you fly": "eSIM de viaje, listo antes de volar", "Instant QR delivery": "Entrega QR instantánea", "Keep your number": "Mantén tu número", "Fine print before checkout": "Letra pequeña antes de pagar" }
  };
  function store(k, v) { try { if (v === undefined) return localStorage.getItem(k); localStorage.setItem(k, v); } catch (e) { return null; } }
  var currency = store("chilly-currency"); if (!RATES[currency]) currency = "USD";
  var language = store("chilly-language"); if (!I18N[language]) language = "en";
  window.chillyFormatPrice = fmt; function fmt(usd) { return SYMBOLS[currency] + (usd * RATES[currency]).toFixed(2); }
  function fromLabel() { return (I18N[language]["from"] || "from") + " "; }

  function applyCurrency() {
    document.querySelectorAll("[data-chilly-price-usd]").forEach(function (el) {
      var v = parseFloat(el.getAttribute("data-chilly-price-usd"));
      if (isFinite(v)) el.textContent = fmt(v);
    });
    document.querySelectorAll(".chilly-currency-select").forEach(function (s) { s.value = currency; });
    document.documentElement.setAttribute("data-chilly-currency", currency);
  }
  function applyLanguage() {
    var dict = I18N[language] || {};
    document.documentElement.lang = language;
    document.documentElement.dir = language === "ar" ? "rtl" : "ltr";
    /* Story 96 (DEF-057): exclude the logo anchor and skip any
       element with child markup. A textContent rewrite of
       a.chilly-logo destroyed the header logo-mark and dot spans
       on load, leaving only the footer mark in the DOM
       (QA 51016674186 logoMarkCount 1 in all 4 views).
       Reviewer repair 7945112722: wp:navigation-link anchors wrap
       a span.wp-block-navigation-item__label, so the child-markup
       guard skips those anchors; the text-only label span is in
       the selector instead, so Destinations / How it works /
       Help centre still translate. Logo spans stay untouched. */
    document.querySelectorAll(".chilly-header a:not(.chilly-cart-link):not(.chilly-logo), .chilly-header .wp-block-navigation-item__label, .chilly-hero h1, .chilly-eyebrow, .chilly-hero-card > p, .chilly-chip, .chilly-cta h2").forEach(function (el) {
      if (el.children.length) return;
      if (!el.dataset.chillySource) el.dataset.chillySource = el.textContent.trim();
      var src = el.dataset.chillySource;
      el.textContent = dict[src] || src;
    });
    document.querySelectorAll(".chilly-search-input").forEach(function (i) {
      i.placeholder = dict["Where are you travelling?"] || "Where are you travelling?";
    });
    document.querySelectorAll(".chilly-search-btn").forEach(function (b) {
      b.textContent = dict["Search"] || "Search";
    });
    document.querySelectorAll(".chilly-language-select").forEach(function (s) { s.value = language; });
  }

  function destinations() { return Array.isArray(window.chillyDestinations) ? window.chillyDestinations : []; }
  /* Story 87 (DEF-048): bounded wrong-spelling suggestion.
     Only when no direct match: edit distance at most 2 (or one
     transposition) against live destination names, best first.
     A suggestion is labelled, never silently substituted. */
  function editDistance(a, b) {
    if (Math.abs(a.length - b.length) > 2) return 3;
    var prev = [], prevPrev = [], i, j;
    for (j = 0; j <= b.length; j++) prev[j] = j;
    for (i = 1; i <= a.length; i++) {
      var cur = [i];
      for (j = 1; j <= b.length; j++) {
        cur[j] = Math.min(prev[j] + 1, cur[j - 1] + 1,
          prev[j - 1] + (a[i - 1] === b[j - 1] ? 0 : 1));
        if (i > 1 && j > 1 && a[i - 1] === b[j - 2] && a[i - 2] === b[j - 1])
          cur[j] = Math.min(cur[j], prevPrev[j - 2] + 1);
      }
      prevPrev = prev; prev = cur;
    }
    return prev[b.length];
  }
  var lastSuggestion = false;
  function matches(q) {
    q = q.trim().toLowerCase();
    var all = destinations();
    lastSuggestion = false;
    if (!q) return all.slice(0, 8);
    var hit = all.filter(function (d) { return d.name.toLowerCase().indexOf(q) !== -1; });
    if (!hit.length && q.length >= 3) {
      var scored = all.map(function (d) {
        return { d: d, dist: editDistance(q, d.name.toLowerCase()) };
      }).filter(function (x) { return x.dist <= 2; });
      scored.sort(function (a, b) {
        return a.dist - b.dist || a.d.name.localeCompare(b.d.name);
      });
      if (scored.length) {
        lastSuggestion = true;
        return scored.slice(0, 3).map(function (x) { return x.d; });
      }
    }
    hit.sort(function (a, b) {
      var ae = a.name.toLowerCase() === q ? 0 : 1, be = b.name.toLowerCase() === q ? 0 : 1;
      return ae - be || a.name.localeCompare(b.name) || ((a.slug||a.url).length - (b.slug||b.url).length); // Story 29: plain country first
    });
    return hit.slice(0, 8);
  }

  document.querySelectorAll(".chilly-search").forEach(function (form) {
    var input = form.querySelector(".chilly-search-input");
    var box = form.querySelector(".chilly-search-dropdown");
    if (!input || !box) return;
    var active = -1;
    function close() { box.hidden = true; input.setAttribute("aria-expanded", "false"); active = -1; }
    function render() {
      var rows = matches(input.value);
      box.innerHTML = "";
      if (!destinations().length) {
        box.innerHTML = '<li class="chilly-search-empty" role="option" aria-disabled="true">Plans updating — try again shortly.</li>';
      } else if (!rows.length) {
        box.innerHTML = '<li class="chilly-search-empty" role="option" aria-disabled="true">No destination matches. Press Search for product results.</li>';
      } else {
        if (lastSuggestion) {
          var head = document.createElement("li");
          head.className = "chilly-search-suggest";
          head.setAttribute("role", "option");
          head.setAttribute("aria-disabled", "true");
          head.textContent = "Did you mean:";
          box.appendChild(head);
        }
        rows.forEach(function (d, i) {
          var li = document.createElement("li");
          li.className = "chilly-search-option"; li.setAttribute("role", "option");
          li.id = box.id + "-" + i; li.setAttribute("aria-selected", i === active ? "true" : "false");
          var a = document.createElement("a"); a.href = d.url; a.className = "chilly-search-link";
          var flag = document.createElement("span"); flag.className = "chilly-flag";
          flag.setAttribute("role", "img");
          flag.setAttribute("aria-label", d.code ? "Flag of " + d.name : "Regional or unknown destination, no country flag");
          flag.setAttribute("data-country-code", d.code || "");
          flag.textContent = d.flag ? d.flag + " " + d.code : "\u{1F310}";
          var name = document.createElement("span"); name.className = "chilly-search-name"; name.textContent = d.name;
          var meta = document.createElement("span"); meta.className = "chilly-search-meta";
          meta.textContent = d.plans + (d.plans === 1 ? " plan · " : " plans · ") + fromLabel() + fmt(d.minPriceUsd);
          meta.setAttribute("data-chilly-min-price-usd", String(d.minPriceUsd));
          a.appendChild(flag); a.appendChild(name); a.appendChild(meta); li.appendChild(a); box.appendChild(li);
        });
      }
      box.hidden = false; input.setAttribute("aria-expanded", "true");
    }
    input.addEventListener("focus", render);
    input.addEventListener("click", render);
    input.addEventListener("input", function () { active = -1; render(); });
    input.addEventListener("keydown", function (e) {
      var links = box.querySelectorAll(".chilly-search-link");
      if (e.key === "ArrowDown" || e.key === "ArrowUp") {
        e.preventDefault(); if (box.hidden) render();
        active = e.key === "ArrowDown" ? Math.min(active + 1, links.length - 1) : Math.max(active - 1, 0);
        box.querySelectorAll(".chilly-search-option").forEach(function (li, i) {
          li.setAttribute("aria-selected", i === active ? "true" : "false");
          li.classList.toggle("is-active", i === active);
        });
        if (links[active]) input.setAttribute("aria-activedescendant", box.id + "-" + active);
      } else if (e.key === "Enter" && active >= 0 && links[active]) {
        e.preventDefault(); window.location.href = links[active].href;
      } else if (e.key === "Escape") { close(); }
    });
    form.addEventListener("submit", function (e) {
      var rows = matches(input.value);
      /* Story 87 repair: a guessed suggestion never auto-redirects
         on submit. Only a direct match navigates; a suggestion
         stays labelled in the dropdown for the user to choose. */
      if (input.value.trim() && rows.length && !lastSuggestion) {
        e.preventDefault(); window.location.href = rows[0].url;
      } else if (lastSuggestion) {
        e.preventDefault(); render();
      }
    });
    document.addEventListener("click", function (e) { if (!form.contains(e.target)) close(); });
  });

  document.querySelectorAll(".chilly-currency-select").forEach(function (s) {
    s.addEventListener("change", function () {
      if (RATES[s.value]) { currency = s.value; store("chilly-currency", currency); applyCurrency(); }
    });
  });
  document.querySelectorAll(".chilly-language-select").forEach(function (s) {
    s.addEventListener("change", function () {
      if (I18N[s.value]) { language = s.value; store("chilly-language", language); applyLanguage(); }
    });
  });
  /* Story 56: destination list filter/sort. Reorders and narrows the
     existing live rows in place; never navigates (hero search does). */
  document.querySelectorAll(".chilly-dest-wrap").forEach(function (wrap) {
    var list = wrap.querySelector(".chilly-dest-list");
    var filter = wrap.querySelector(".chilly-dest-filter");
    var sort = wrap.querySelector(".chilly-dest-sort");
    var status = wrap.querySelector(".chilly-dest-status");
    var empty = wrap.querySelector(".chilly-dest-empty");
    if (!list || !filter || !sort) return;
    var rows = Array.prototype.slice.call(list.querySelectorAll("li[data-dest-name]"));
    function nameOf(li) { return li.getAttribute("data-dest-name") || ""; }
    function priceOf(li) {
      var v = parseFloat(li.getAttribute("data-dest-min-price-usd"));
      return isFinite(v) ? v : Infinity; // no live price sorts last
    }
    function plansOf(li) { return parseInt(li.getAttribute("data-dest-plans"), 10) || 0; }
    function apply() {
      var byName = function (a, b) { return nameOf(a).localeCompare(nameOf(b)); };
      var cmp = sort.value === "price"
        ? function (a, b) { return priceOf(a) - priceOf(b) || byName(a, b); }
        : sort.value === "plans"
          ? function (a, b) { return plansOf(b) - plansOf(a) || byName(a, b); }
          : byName;
      rows.slice().sort(cmp).forEach(function (li) { list.appendChild(li); });
      var q = filter.value.trim().toLowerCase(), shown = 0;
      rows.forEach(function (li) {
        li.hidden = !!q && nameOf(li).toLowerCase().indexOf(q) === -1;
        if (!li.hidden) shown++;
      });
      if (empty) empty.hidden = shown !== 0;
      if (status) status.textContent = (status.getAttribute("data-status-template") || "%1$s of %2$s destinations")
        .replace("%1$s", String(shown)).replace("%2$s", String(rows.length));
    }
    filter.addEventListener("input", apply);
    sort.addEventListener("change", apply);
  });

  applyCurrency(); applyLanguage();
})();
