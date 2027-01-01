/* Farbmodus sofort setzen, damit beim Laden nichts aufblitzt. Im Panel steht das im Seitenkopf. */
(function () {
    'use strict';
    var saved = 'auto';
    try { saved = localStorage.getItem('sernuvio-theme') || 'auto'; } catch (error) { /* ohne Speicher: automatisch */ }
    var dark = saved === 'dark' || (saved === 'auto' && window.matchMedia('(prefers-color-scheme: dark)').matches);
    document.documentElement.setAttribute('data-bs-theme', dark ? 'dark' : 'light');
})();
