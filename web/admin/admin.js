document.querySelectorAll('form[data-confirm]').forEach(f => f.addEventListener('submit', e => { if (!confirm(f.dataset.confirm)) e.preventDefault(); }));
document.querySelectorAll('[data-autosubmit]').forEach(s => s.addEventListener('change', () => s.form.submit()));
document.querySelectorAll('[data-copy]').forEach(b => b.addEventListener('click', async () => {
  await navigator.clipboard.writeText(document.getElementById(b.dataset.copy).value);
  b.textContent = 'Kopiert ✓';
}));
// Änderungen im Textfeld in den mailto-Link übernehmen
const to = document.getElementById('m-mailto');
if (to) {
  const upd = () => to.href = 'mailto:' + encodeURIComponent(to.dataset.to) + '?subject=' + encodeURIComponent(document.getElementById('m-subject').value) + '&body=' + encodeURIComponent(document.getElementById('m-body').value);
  ['m-subject', 'm-body'].forEach(id => document.getElementById(id).addEventListener('input', upd));
}
