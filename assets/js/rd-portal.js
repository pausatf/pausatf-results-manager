(() => {
    'use strict';

    document.querySelectorAll('.pausatf-rd-portal').forEach((portal) => {
        const filters = portal.querySelector('[data-filters]');
        if (!filters) {
            return;
        }
        const year = filters.querySelector('[data-year-filter]');
        const status = filters.querySelector('[data-status-filter]');
        const rows = Array.from(portal.querySelectorAll('.events-table tbody tr'));
        const pages = portal.querySelector('[data-pages]');
        const count = pages.querySelector('[data-count]');
        const prev = pages.querySelector('[data-prev]');
        const next = pages.querySelector('[data-next]');
        const region = portal.querySelector('.rd-scroll');
        const size = 10;
        let offset = 0;

        function updateScrollFocus() {
            if (region.scrollWidth > region.clientWidth) {
                region.tabIndex = 0;
            } else {
                region.removeAttribute('tabindex');
            }
        }

        function render() {
            let total = 0;
            rows.forEach((row) => {
                const match = (!year.value || year.value === row.dataset.year)
                    && (!status.value || status.value === row.dataset.status);
                row.hidden = !match || total < offset || total >= offset + size;
                if (match) {
                    total++;
                }
            });
            updateScrollFocus();
            // Retain focus on the current button when the first or last page is reached.
            prev.setAttribute('aria-disabled', String(offset === 0));
            next.setAttribute('aria-disabled', String(offset + size >= total));
            count.textContent = total ? count.dataset.range
                .replace('%1$s', String(offset + 1))
                .replace('%2$s', String(Math.min(offset + size, total)))
                .replace('%3$s', String(total)) : count.dataset.empty;
        }

        if ('ResizeObserver' in window) {
            const observer = new ResizeObserver(updateScrollFocus);
            observer.observe(region);
            observer.observe(region.querySelector('table'));
        } else {
            window.addEventListener('resize', updateScrollFocus);
        }
        filters.addEventListener('change', () => {
            offset = 0;
            render();
        });
        [prev, next].forEach((button) => {
            button.addEventListener('click', () => {
                if (button.getAttribute('aria-disabled') !== 'true') {
                    offset += button === next ? size : -size;
                    render();
                    // A short last page can leave its only row under the admin bar.
                    // Keep the focused control visible when returning to a long page.
                    const margin = Number.parseFloat(getComputedStyle(region).scrollMarginTop);
                    if (region.offsetHeight + pages.offsetHeight + margin <= window.innerHeight) {
                        region.scrollIntoView({ block: 'nearest' });
                    }
                    button.scrollIntoView({ block: 'nearest' });
                }
            });
        });
        render();
        filters.hidden = false;
        pages.hidden = false;
    });
})();
