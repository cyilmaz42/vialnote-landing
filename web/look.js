// Design-Umschalter Standard/Warm. Läuft im <head>, damit beim Laden nichts aufblitzt (CSP: nur eigene Skripte).
(function () {
  var KEY = 'vialnote.look', root = document.documentElement;
  function get() { try { return localStorage.getItem(KEY) === 'warm' ? 'warm' : ''; } catch (e) { return ''; } }
  function apply(look) {
    if (look) root.setAttribute('data-look', look); else root.removeAttribute('data-look');
    var b = document.getElementById('lookBtn');
    if (b) { b.textContent = look ? 'Design: Warm' : 'Design: Klar'; b.setAttribute('aria-pressed', look ? 'true' : 'false'); }
  }
  // App-Bilder und Rundgang gibt es je Design: f-heute.webp und f-heute-warm.webp. Die Uhr sieht in beiden gleich aus.
  function media(look) {
    document.querySelectorAll('img[src^="/img/f-"]:not([src*="f-watch"]),video[src^="/img/"]').forEach(function (m) {
      var klar = m.dataset.klar || (m.dataset.klar = m.getAttribute('src'));
      var src = look ? klar.replace(/\.(webp|mp4)/, '-warm.$1') : klar;
      if (m.getAttribute('src') === src) return;
      if (m.poster) m.poster = src.replace('.mp4', '.webp');
      if (m.paused && m.currentTime) m.autoplay = false; // angehaltenes Video bleibt angehalten
      m.src = src;
    });
  }
  apply(get());
  // Bilder schon beim Einlesen der Seite tauschen, sonst sieht man in Warm kurz die blauen.
  var seen = new MutationObserver(function () { media(get()); });
  if (get()) seen.observe(document.documentElement, { childList: true, subtree: true });
  document.addEventListener('DOMContentLoaded', function () {
    seen.disconnect();
    var b = document.getElementById('lookBtn');
    if (!b) return;
    apply(get()); media(get());
    b.addEventListener('click', function () {
      var next = get() ? '' : 'warm';
      try { localStorage.setItem(KEY, next); } catch (e) {}
      apply(next); media(next);
    });
  });
})();
