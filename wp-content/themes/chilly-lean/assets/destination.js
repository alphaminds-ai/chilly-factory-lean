// Story 18/53: selection changes shown selected price, currency-aware.
(function(){document.querySelectorAll(".chilly-plan-row input[type=radio]").forEach(function(r){
r.addEventListener("change",function(){var out=document.querySelector(".chilly-selected-price");
if(out&&r.checked){var usd=r.getAttribute("data-price-usd");
if(usd!==null){out.setAttribute("data-chilly-price-usd",usd);
out.textContent=window.chillyFormatPrice?window.chillyFormatPrice(parseFloat(usd)):(r.getAttribute("data-price-label")||"");}
else{out.textContent=r.getAttribute("data-price-label")||"";}}});});})();
