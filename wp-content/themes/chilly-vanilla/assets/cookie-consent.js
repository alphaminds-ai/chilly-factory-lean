/* Cookie consent: optional cookies off until accepted. */
(function () {
  "use strict";
  var NAME = "chilly_cookie_consent";
  function read() {
    var m = document.cookie.match(/(?:^|;\s*)chilly_cookie_consent=(accepted|rejected)(?:;|$)/);
    return m ? m[1] : null;
  }
  window.chillyConsent = read;
  function show(open) {
    var b = document.querySelector("[data-cookie-consent]");
    if (b) b.hidden = !open;
  }
  function choose(choice) {
    if (choice !== "accepted" && choice !== "rejected") return;
    var secure = location.protocol === "https:" ? "; Secure" : "";
    document.cookie = NAME + "=" + choice + "; Max-Age=" + 180 * 86400 +
      "; Path=/; SameSite=Lax" + secure;
    if (choice === "rejected") {
      document.cookie = "chilly_ref=; Max-Age=0; Path=/; SameSite=Lax" + secure;
    }
    show(false);
    var st=document.querySelector("[data-cookie-status]");
    if(st)st.textContent="Current choice: "+choice+".";
    document.dispatchEvent(new CustomEvent("chilly:consent", { detail: choice }));
    if (choice === "accepted" && /[?&]ref=/.test(location.search)) location.reload();
  }
  document.querySelectorAll("[data-cookie-choice]").forEach(function (btn) {
    btn.addEventListener("click", function () { choose(btn.dataset.cookieChoice); });
  });
  var st=document.querySelector("[data-cookie-status]");
  if(st)st.textContent="Current choice: "+(read()||"rejected")+".";
  document.querySelectorAll("[data-cookie-settings]").forEach(function(b){b.addEventListener("click",function(){show(true);});});
  if (!read()) show(true);
})();
