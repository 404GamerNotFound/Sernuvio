/* Demo interactions only. Never transfer form values or contact a backend. */
(function () {
    'use strict';
    var theme = 'auto';
    try { theme = localStorage.getItem('sernuvio-demo-theme') || 'auto'; } catch (e) {}
    function applyTheme() {
        document.documentElement.setAttribute('data-bs-theme', theme === 'dark' ||
            (theme === 'auto' && window.matchMedia('(prefers-color-scheme: dark)').matches) ? 'dark' : 'light');
    }
    applyTheme();
    var themeButton = document.getElementById('demo-theme');
    if (themeButton) themeButton.addEventListener('click', function () {
        theme = document.documentElement.getAttribute('data-bs-theme') === 'dark' ? 'light' : 'dark';
        try { localStorage.setItem('sernuvio-demo-theme', theme); } catch (e) {}
        applyTheme();
    });
    var feedback = document.getElementById('demo-feedback');
    function simulate(label) {
        if (!feedback) return;
        feedback.textContent = (label ? label + ' — ' : '') + feedback.dataset.message;
        feedback.classList.remove('d-none');
        feedback.scrollIntoView({block: 'nearest', behavior: 'smooth'});
    }
    document.addEventListener('submit', function (event) {
        event.preventDefault();
        var modal = event.target.closest('.modal');
        if (modal && window.bootstrap) bootstrap.Modal.getOrCreateInstance(modal).hide();
        simulate(event.submitter ? event.submitter.textContent.trim() : '');
    });
    document.addEventListener('click', function (event) {
        var button = event.target.closest('[data-demo-action]');
        if (button) { event.preventDefault(); simulate(button.textContent.trim()); }
    });
    var filter = document.getElementById('demo-search');
    if (filter) filter.addEventListener('input', function () {
        var term = filter.value.toLowerCase();
        document.querySelectorAll('[data-demo-search-row]').forEach(function (row) {
            row.classList.toggle('d-none', !row.textContent.toLowerCase().includes(term));
        });
    });
})();
