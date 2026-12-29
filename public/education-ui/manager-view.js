// The standalone RSVP manager shares the Education portal's per-account choice.
(() => {
    const key = `education-view:${document.currentScript.dataset.user}`;
    const root = document.documentElement;
    let classic = false;
    try { classic = localStorage.getItem(key) === 'classic'; } catch {}
    root.classList.toggle('edu-modern', !classic);
    document.addEventListener('DOMContentLoaded', () => {
        const toggle = document.querySelector('.manager-view-toggle');
        toggle.setAttribute('aria-checked', String(classic));
        toggle.addEventListener('click', () => {
            classic = !classic;
            root.classList.toggle('edu-modern', !classic);
            toggle.setAttribute('aria-checked', String(classic));
            try { localStorage.setItem(key, classic ? 'classic' : 'modern'); } catch {}
        });
    });
})();
