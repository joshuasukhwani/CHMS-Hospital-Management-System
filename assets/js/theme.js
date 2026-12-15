/* Applies the saved colour theme (or the system one) before the page paints. The switch is in app.js. */
(function () {
  var t = null;
  try { t = localStorage.getItem('chms-theme'); } catch (e) { /* storage blocked */ }
  if (t !== 'light' && t !== 'dark') t = window.matchMedia && matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
  document.documentElement.setAttribute('data-theme', t);
})();
