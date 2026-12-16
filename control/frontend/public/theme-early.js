// Hell oder dunkel vor dem ersten Zeichnen: zuerst die gespeicherte Wahl, sonst die Einstellung des Systems.
(function () {
  var t = null;
  try { t = localStorage.getItem('bc-theme'); } catch (e) {}
  if (t !== 'light' && t !== 'dark') t = matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
  document.documentElement.setAttribute('data-theme', t);
})();
