document.addEventListener('click',function(event){
  const link=event.target.closest('a[data-editor-close]');
  if(!link)return;
  if(window.history.length>1){
    event.preventDefault();
    window.history.back();
  }
});
