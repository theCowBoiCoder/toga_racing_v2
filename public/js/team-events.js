(() => {
    const menu = document.querySelector('.menu');
    menu?.addEventListener('click', () => {
        const open = document.querySelector('.header nav').classList.toggle('open');
        menu.setAttribute('aria-expanded', String(open));
    });
})();
