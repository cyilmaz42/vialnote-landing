// Vor dem ersten Zeichnen laden, damit das Design nicht flackert. Standard: dunkel.
document.documentElement.dataset.theme = localStorage.getItem('vn-theme') || 'dark';
