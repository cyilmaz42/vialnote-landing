// Vor dem ersten Zeichnen laden, damit das Design nicht flackert. Standard: dunkel.
document.documentElement.dataset.theme = localStorage.getItem('vn-theme') || 'dark';
if (localStorage.getItem('vn-rail') === '1') document.documentElement.classList.add('rail');
