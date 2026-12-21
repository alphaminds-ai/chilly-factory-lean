// Story 18: selection changes shown selected price. No purchase path.
(function(){document.querySelectorAll(".chilly-plan-row input[type=radio]").forEach(function(r){
r.addEventListener("change",function(){var out=document.querySelector(".chilly-selected-price");
if(out&&r.checked){out.textContent=r.getAttribute("data-price-label")||"";}});});})();
