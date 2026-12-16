// Design-Umschalter Standard/Warm. Läuft im <head>, damit beim Laden nichts aufblitzt (CSP: nur eigene Skripte).
(function () {
  var KEY = 'vialnote.look', root = document.documentElement;
  function get() { try { return localStorage.getItem(KEY) === 'warm' ? 'warm' : ''; } catch (e) { return ''; } }
  function apply(look) {
    if (look) root.setAttribute('data-look', look); else root.removeAttribute('data-look');
    var b = document.getElementById('lookBtn');
    if (b) { b.textContent = look ? 'Design: Warm' : 'Design: Klar'; b.setAttribute('aria-pressed', look ? 'true' : 'false'); }
  }
  apply(get());
  document.addEventListener('DOMContentLoaded', function () {
    var b = document.getElementById('lookBtn');
    if (!b) return;
    apply(get());
    b.addEventListener('click', function () {
      var next = get() ? '' : 'warm';
      try { localStorage.setItem(KEY, next); } catch (e) {}
      apply(next);
    });
  });
})();
