// Guided help assistant: deterministic, grounded links only. Not AI.
(function () {
  var root = document.querySelector(".chilly-chat");
  if (!root) return;
  var btn = root.querySelector(".chilly-chat-btn");
  var panel = root.querySelector(".chilly-chat-panel");
  var log = root.querySelector(".chilly-chat-log");
  var form = root.querySelector(".chilly-chat-form");
  var input = root.querySelector(".chilly-chat-input");
  function toggle(open) {
    panel.hidden = !open;
    btn.setAttribute("aria-expanded", open ? "true" : "false");
    if (open) input.focus();
  }
  btn.addEventListener("click", function () { toggle(panel.hidden); });
  root.querySelector(".chilly-chat-close").addEventListener("click", function () { toggle(false); btn.focus(); });
  document.addEventListener("keydown", function (e) { if (e.key === "Escape" && !panel.hidden) toggle(false); });
  function say(html) { var p = document.createElement("p"); p.innerHTML = html; log.appendChild(p); log.scrollTop = log.scrollHeight; }
  form.addEventListener("submit", function (e) {
    e.preventDefault();
    var q = input.value.trim().toLowerCase();
    if (!q) return;
    var user = document.createElement("p"); user.textContent = input.value; user.className = "chilly-chat-user";
    log.appendChild(user); input.value = "";
    if (/refund|return/.test(q)) say('See our <a href="/refund-policy/">refund policy</a>, or open a <a href="/support/">support</a> ticket.');
    else if (/privacy|terms|legal/.test(q)) say('Read <a href="/privacy-policy/">privacy</a> and <a href="/terms/">terms</a>.');
    else if (/login|account|sign/.test(q)) say('Use <a href="/my-account/">your account</a> to sign in.');
    else if (/price|plan|destination|country|data|esim/.test(q)) say('Browse live plans by <a href="/shop/">destination</a>. Price, speed, hotspot and validity are shown on each plan before checkout.');
    else say('I can point you to <a href="/shop/">plans</a>, <a href="/support/">support</a>, <a href="/refund-policy/">refunds</a> or <a href="/my-account/">your account</a>. For anything else, open a support ticket.');
  });
})();
