import 'bootstrap/js/dist/collapse';

// Clean Blog navbar: hide when scrolling down, show again when scrolling up.
window.addEventListener('DOMContentLoaded', () => {
    const mainNav = document.getElementById('mainNav');
    if (!mainNav) {
        return;
    }

    let scrollPos = 0;
    const headerHeight = mainNav.clientHeight;

    window.addEventListener('scroll', () => {
        const currentTop = document.body.getBoundingClientRect().top * -1;

        if (currentTop < scrollPos) {
            mainNav.classList.toggle('is-visible', currentTop > 0);
            if (currentTop <= 0) {
                mainNav.classList.remove('is-fixed');
            }
        } else {
            mainNav.classList.remove('is-visible');
            if (currentTop > headerHeight && !mainNav.classList.contains('is-fixed')) {
                mainNav.classList.add('is-fixed');
            }
        }

        scrollPos = currentTop;
    });
});
