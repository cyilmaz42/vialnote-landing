// Vor dem ersten Zeichnen laden, damit das Design nicht flackert.
document.documentElement.dataset.theme = localStorage.getItem('vn-theme') || (matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light');
