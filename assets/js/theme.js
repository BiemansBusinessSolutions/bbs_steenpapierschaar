// Theme before first paint (no flash). Loaded blocking in <head>; switching lives in rps.js.
(function () {
  var t = null;
  try { t = localStorage.getItem('bbs-theme'); } catch (e) {}
  if (t !== 'light' && t !== 'dark') t = window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
  document.documentElement.setAttribute('data-theme', t);
})();
