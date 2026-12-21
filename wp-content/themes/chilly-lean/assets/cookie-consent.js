/* Story 60: cookie consent. No optional tracking loads from here;
   future optional scripts must wait for chillyConsent()==="accepted"
   or the chilly:consent event. Choice cookie is strictly necessary. */
(function () {
  "use strict";
  var NAME = "chilly_cookie_consent";
  function read() {
    var m = document.cookie.match(/(?:^|;\s*)chilly_cookie_consent=(accepted|rejected)(?:;|$)/);
    return m ? m[1] : null;
  }
  window.chillyConsent = read;
  function status(choice) {
    document.querySelectorAll("[data-cookie-status]").forEach(function (el) {
      el.textContent = choice === "accepted" ? "Optional cookies: accepted."
        : choice === "rejected" ? "Optional cookies: rejected."
        : "You have not chosen yet. Optional cookies are off until you accept.";
    });
  }
  function show(open, focus) {
    var banner = document.querySelector("[data-cookie-consent]");
    if (banner) banner.hidden = !open;
    if (open && focus && banner) {
      var first = banner.querySelector("[data-cookie-choice]");
      if (first) first.focus({ preventScroll: true });
    }
  }
  function choose(choice) {
    if (choice !== "accepted" && choice !== "rejected") return;
    var secure = location.protocol === "https:" ? "; Secure" : "";
    document.cookie = NAME + "=" + choice + "; Max-Age=" + 180 * 86400 +
      "; Path=/; SameSite=Lax" + secure;
    if (choice === "rejected") {
      /* Server clears the HttpOnly affiliate cookie on next request. */
      document.cookie = "chilly_ref=; Max-Age=0; Path=/; SameSite=Lax" + secure;
    }
    show(false); status(choice);
    document.dispatchEvent(new CustomEvent("chilly:consent", { detail: choice }));
    /* Accepting on an affiliate link: reload once so the server,
       now seeing consent, can set the attribution cookie. */
    if (choice === "accepted" && /[?&]ref=/.test(location.search)) location.reload();
  }
  document.querySelectorAll("[data-cookie-choice]").forEach(function (btn) {
    btn.addEventListener("click", function () { choose(btn.dataset.cookieChoice); });
  });
  document.querySelectorAll("[data-cookie-settings]").forEach(function (btn) {
    btn.addEventListener("click", function () { show(true, true); });
  });
  status(read());
  if (!read()) show(true);
})();
