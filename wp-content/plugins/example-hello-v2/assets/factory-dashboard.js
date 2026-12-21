document.querySelectorAll('[data-factory-view]').forEach(function(b){
 b.addEventListener('click',function(){
  document.querySelectorAll('[data-factory-view]').forEach(function(x){x.setAttribute('aria-pressed',x===b?'true':'false');});
  document.querySelectorAll('[data-factory-panel]').forEach(function(p){p.hidden=p.dataset.factoryPanel!==b.dataset.factoryView;});
 });
});
