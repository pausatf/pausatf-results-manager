/**
 * PAUSATF Results Manager Frontend JavaScript
 *
 * Modern ES2024 implementation without jQuery dependency.
 * Uses native DOM APIs, async/await, and module patterns.
 *
 * @package PAUSATF\Results
 * @since 3.0.0
 */

/**
 * Utility functions
 */
const utils = {
    /**
     * Debounce function execution
     * @param {Function} func Function to debounce
     * @param {number} wait Wait time in ms
     * @returns {Function} Debounced function
     */
    debounce(func, wait = 300) {
        let timeout;
        return function executedFunction(...args) {
            clearTimeout(timeout);
            timeout = setTimeout(() => func.apply(this, args), wait);
        };
    },

    /**
     * Throttle function execution
     * @param {Function} func Function to throttle
     * @param {number} limit Time limit in ms
     * @returns {Function} Throttled function
     */
    throttle(func, limit = 100) {
        let inThrottle;
        return function executedFunction(...args) {
            if (!inThrottle) {
                func.apply(this, args);
                inThrottle = true;
                setTimeout(() => (inThrottle = false), limit);
            }
        };
    },

    /**
     * Format time from seconds to HH:MM:SS or MM:SS
     * @param {number} seconds Time in seconds
     * @returns {string} Formatted time
     */
    formatTime(seconds) {
        if (seconds == null || Number.isNaN(Number(seconds))) return '--:--';

        const hours = Math.floor(seconds / 3600);
        const minutes = Math.floor((seconds % 3600) / 60);
        const secs = Math.floor(seconds % 60);

        if (hours > 0) {
            return `${hours}:${String(minutes).padStart(2, '0')}:${String(secs).padStart(2, '0')}`;
        }
        return `${minutes}:${String(secs).padStart(2, '0')}`;
    },

    /**
     * Parse seconds or a clock time
     * @param {string} time Time string (HH:MM:SS or MM:SS)
     * @returns {number} Seconds
     */
    parseTime(time) {
        if (!time || !/^\d+(?::\d+){0,2}(?:\.\d+)?$/.test(time)) return Number.NaN;

        const parts = time.split(':').map(Number);
        return parts.reduce((seconds, part) => seconds * 60 + part, 0);
    },

    /**
     * Fetch with timeout and error handling
     * @param {string} url URL to fetch
     * @param {RequestInit} options Fetch options
     * @param {number} timeout Timeout in ms
     * @returns {Promise<Response>}
     */
    async fetchWithTimeout(url, options = {}, timeout = 10000) {
        const controller = new AbortController();
        const id = setTimeout(() => controller.abort(), timeout);

        try {
            const response = await fetch(url, {
                ...options,
                signal: controller.signal,
            });
            clearTimeout(id);
            return response;
        } catch (error) {
            clearTimeout(id);
            if (error.name === 'AbortError') {
                throw new Error('Request timed out');
            }
            throw error;
        }
    },
};

function observeTableOverflow(region, table) {
    const update = () => {
        if (table.scrollWidth > region.clientWidth) {
            region.tabIndex = 0;
        } else {
            region.removeAttribute('tabindex');
        }
    };
    update();
    if ('ResizeObserver' in window) {
        const observer = new ResizeObserver(update);
        observer.observe(region);
        observer.observe(table);
    } else {
        window.addEventListener('resize', update);
    }
}

/**
 * Results Table Component
 * Handles sorting, filtering, and pagination of results tables
 */
class ResultsTable {
    #container;
    #table;
    #countDisplay;
    #perPage = 50;
    #currentPage = 1;
    #originalOrder = new WeakMap();

    /**
     * @param {HTMLElement} container Container element
     */
    constructor(container) {
        this.#container = container;
        this.#table = container.querySelector('.pausatf-table');
        this.#countDisplay = container.querySelector('.pausatf-visible-count');

        const region = container.querySelector('.pausatf-table-scroll');
        if (region && this.#table) observeTableOverflow(region, this.#table);

        // Never sort or filter a single server page as though it were the whole event.
        if (container.dataset.paged === '1') {
            const pages = container.querySelector('.pausatf-pagination');
            if (pages) {
                container.querySelectorAll('[data-filter]').forEach((field) => {
                    field.addEventListener('input', () => { pages.hidden = true; });
                });
            }
        } else if (this.#table) {
            this.#init();
        }
    }

    #init() {
        const form = this.#container.querySelector('form');
        form?.addEventListener('submit', (event) => {
            event.preventDefault();
            this.#refresh();
        });
        this.#bindFilters();
        if (this.#table.classList.contains('pausatf-sortable')) {
            this.#bindSorting();
        }
        this.#perPage = Number(this.#container.dataset.perPage) || 50;
        this.#container.querySelector('[data-action="show-more"]')?.addEventListener('click', () => {
            const next = this.#currentPage * this.#perPage;
            this.#currentPage++;
            this.#applyFilters();
            const first = this.#table.querySelectorAll('tbody tr:not(.hidden)')[next];
            if (first) {
                first.tabIndex = -1;
                first.focus();
            }
        });
        this.#container.addEventListener('pausatf:results-updated', () => {
            this.#clearSort();
            this.#currentPage = 1;
            this.#applyFilters();
        });
        this.#applyFilters();
    }

    #refresh() {
        cancelTableRefresh(this.#container);
        if (this.#container.dataset.remote === '1') {
            void refreshRows(
                this.#container,
                this.#container.querySelector('[data-filter="division"]')?.value ?? '',
                this.#container.querySelector('[data-filter="search"]')?.value.trim() ?? ''
            );
            return;
        }
        this.#currentPage = 1;
        this.#applyFilters();
    }

    #bindFilters() {
        const refresh = () => this.#refresh();
        this.#container.querySelector('[data-filter="division"]')?.addEventListener('change', refresh);
        const search = this.#container.querySelector('[data-filter="search"]');
        search?.addEventListener('input', () => {
            cancelTableRefresh(this.#container);
            scheduledTables.set(this.#container, setTimeout(refresh, 300));
        });
    }

    #applyFilters() {
        const local = this.#container.dataset.remote !== '1';
        const division = local && this.#container.querySelector('[data-filter="division"]')?.value.toLowerCase();
        const search = local && this.#container.querySelector('[data-filter="search"]')?.value.trim().toLowerCase();
        const more = this.#container.querySelector('[data-action="show-more"]');
        const limit = more ? this.#currentPage * this.#perPage : Infinity;
        let matches = 0;

        this.#table.querySelectorAll('tbody tr').forEach((row) => {
            const rowDivision = (row.dataset.division || '').toLowerCase();
            const rowName = (row.dataset.name || '').toLowerCase();
            const rowClub = (row.dataset.club || '').toLowerCase();

            const matchesDivision =
                !division || rowDivision === division;

            const matchesSearch =
                !search ||
                rowName.includes(search) ||
                rowClub.includes(search);

            const match = matchesDivision && matchesSearch;
            if (match) matches++;
            row.classList.toggle('hidden', !match || matches > limit);
        });

        const visibleCount = Math.min(matches, limit);
        if (more) more.hidden = matches <= limit;
        if (this.#countDisplay) {
            this.#countDisplay.textContent = String(visibleCount);
        }
    }

    #bindSorting() {
        this.#table.querySelectorAll('th.sortable').forEach((th) => {
            const button = document.createElement('button');
            button.type = 'button';
            button.textContent = th.textContent.trim();
            th.replaceChildren(button);
            th.addEventListener('click', () => this.#handleSort(th));
        });
    }

    #clearSort() {
        this.#table.querySelectorAll('th[aria-sort]').forEach((header) => {
            header.classList.remove('sort-asc', 'sort-desc');
            header.removeAttribute('aria-sort');
        });
    }

    #handleSort(th) {
        const sortKey = th.dataset.sort;
        const isAsc = th.classList.contains('sort-asc');

        this.#clearSort();

        // Toggle sort direction
        if (isAsc) {
            th.classList.add('sort-desc');
            th.setAttribute('aria-sort', 'descending');
        } else {
            th.classList.add('sort-asc');
            th.setAttribute('aria-sort', 'ascending');
        }

        const column = th.cellIndex;
        const direction = isAsc ? -1 : 1;
        // Read and parse each cell once, outside the comparison loop.
        const tbody = this.#table.tBodies[0];
        if (!tbody) return;
        const entries = Array.from(tbody.rows, (row, index) => {
            if (!this.#originalOrder.has(row)) this.#originalOrder.set(row, index);
            const cell = row.cells[column];
            const text = cell?.dataset.value ?? cell?.textContent.trim() ?? '';
            let key = text;
            if (sortKey === 'place' || sortKey === 'points') {
                key = Number.parseFloat(text.replaceAll(',', ''));
            } else if (sortKey === 'time') {
                key = utils.parseTime(text);
            }
            return { row, key, index: this.#originalOrder.get(row) };
        });
        entries.sort(({ key: a, index: left }, { key: b, index: right }) => {
            if (Number.isNaN(a) || Number.isNaN(b)) {
                return Number.isNaN(a) - Number.isNaN(b) || left - right;
            }
            return (typeof a === 'string' ? a.localeCompare(b) : a - b) * direction || left - right;
        });

        entries.forEach(({ row }) => tbody.appendChild(row));
        this.#applyFilters();
    }
}

/**
 * Athlete Search Component
 * Async search with autocomplete
 */
class AthleteSearch {
    #input;
    #dropdown;
    #club;
    #status;
    #messages;
    #timer;
    #request;
    #active = -1;
    static #sequence = 0;

    constructor(input) {
        const config = window.pausatfFrontend;
        if (config?.searchUrl === '') return;
        this.#input = input;
        this.#club = input.form?.querySelector('input[name="club_search"]');
        this.#messages = config?.searchMessages ?? {};
        this.#dropdown = document.createElement('div');
        this.#dropdown.id = 'pausatf-suggestions-' + ++AthleteSearch.#sequence;
        this.#dropdown.className = 'pausatf-athlete-search-dropdown';
        this.#dropdown.setAttribute('role', 'listbox');
        this.#dropdown.setAttribute('aria-label', this.#messages.label ?? 'Athlete suggestions');
        this.#dropdown.hidden = true;
        this.#status = document.createElement('div');
        this.#status.setAttribute('role', 'status');
        // Keep controls in place when blur collapses the suggestions during a click.
        if (input.form?.closest('.pausatf-search')) {
            input.form.append(this.#dropdown, this.#status);
        } else {
            input.after(this.#dropdown, this.#status);
        }
        input.setAttribute('role', 'combobox');
        input.setAttribute('aria-controls', this.#dropdown.id);
        input.setAttribute('aria-autocomplete', 'list');
        input.setAttribute('aria-expanded', 'false');
        input.setAttribute('autocomplete', 'off');
        const schedule = (event) => {
            this.#close();
            const value = input.value.trim();
            const length = Array.from(value).length;
            if (event.isComposing || length < 2 || length > 255) return;
            if (this.#club && Array.from(this.#club.value.trim()).length > 100) return;
            this.#timer = setTimeout(() => this.#search(value), 300);
        };
        input.addEventListener('compositionstart', () => this.#close());
        input.addEventListener('compositionend', schedule);
        input.addEventListener('input', schedule);
        input.addEventListener('keydown', (event) => this.#handleKeydown(event));
        input.addEventListener('blur', () => this.#close());
        this.#club?.addEventListener('input', () => this.#close());
        input.form?.addEventListener('reset', () => this.#close());
    }

    async #search(query) {
        const controller = new AbortController();
        this.#request = controller;
        const config = window.pausatfFrontend;
        try {
            const base = config?.apiBase ?? '/wp-json/pausatf/v1';
            const url = new URL(config?.searchUrl ?? base + '/athletes/search', window.location.href);
            if (url.origin !== window.location.origin) throw new Error('Unexpected REST origin');
            url.searchParams.set('q', query);
            const club = this.#club?.value.trim();
            if (club) url.searchParams.set('club', club);
            const response = await fetch(url, {
                signal: controller.signal,
                mode: 'same-origin',
                credentials: 'omit',
                cache: 'no-store',
            });
            if (!response.ok) throw new Error('Search failed');
            const data = await response.json();
            if (controller.signal.aborted) return;
            const rows = Array.isArray(data) ? data : data?.athletes;
            if (!Array.isArray(rows)) throw new Error('Invalid response');
            this.#showResults(rows);
        } catch {
            if (!controller.signal.aborted) {
                this.#status.textContent = this.#messages.failed ?? 'Suggestions unavailable.';
            }
        }
    }

    #showResults(rows) {
        for (const athlete of rows.slice(0, 50)) {
            const name = athlete?.athlete_name ?? athlete?.name;
            if (typeof name !== 'string' || !name.trim()) continue;
            const option = document.createElement('div');
            option.id = this.#dropdown.id + '-' + this.#dropdown.childElementCount;
            option.className = 'pausatf-athlete-option';
            option.setAttribute('role', 'option');
            option.setAttribute('aria-selected', 'false');
            option.dataset.id = String(athlete.athlete_id ?? athlete.id ?? '');
            option.dataset.name = name;
            const label = document.createElement('span');
            label.className = 'pausatf-athlete-name';
            label.textContent = name;
            option.append(label);
            const count = Number(athlete.event_count);
            if (Number.isSafeInteger(count) && count > 0) {
                const meta = document.createElement('span');
                meta.className = 'pausatf-athlete-meta';
                meta.textContent = ' (' + (this.#messages.events ?? 'Events') + ' ' + count + ')';
                option.append(meta);
            }
            option.addEventListener('mousedown', (event) => event.preventDefault());
            option.addEventListener('click', () => this.#selectAthlete(option));
            this.#dropdown.append(option);
        }
        const available = this.#dropdown.childElementCount > 0;
        this.#dropdown.hidden = !available;
        this.#input.setAttribute('aria-expanded', String(available));
        this.#status.textContent = available
            ? (this.#messages.available ?? 'Suggestions available.')
            : (this.#messages.empty ?? 'No athletes found.');
    }

    #close() {
        clearTimeout(this.#timer);
        this.#request?.abort();
        this.#active = -1;
        this.#input.removeAttribute('aria-activedescendant');
        this.#input.setAttribute('aria-expanded', 'false');
        this.#dropdown.hidden = true;
        this.#dropdown.replaceChildren();
        this.#status.textContent = '';
    }

    #selectAthlete(option) {
        const { id, name } = option.dataset;
        this.#input.value = name;
        this.#close();
        this.#input.dispatchEvent(new CustomEvent('athlete-selected', {
            bubbles: true,
            detail: { id, name },
        }));
    }

    #handleKeydown(event) {
        if (event.isComposing) return;
        if (event.key === 'Escape') {
            if (!this.#dropdown.hidden) event.preventDefault();
            this.#close();
            return;
        }
        if (this.#dropdown.hidden) return;
        const options = this.#dropdown.children;
        const current = options[this.#active];
        if (event.key === 'Enter' && current) {
            event.preventDefault();
            this.#selectAthlete(current);
        } else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            current?.setAttribute('aria-selected', 'false');
            const up = event.key === 'ArrowUp';
            this.#active = this.#active < 0
                ? (up ? options.length - 1 : 0)
                : (this.#active + (up ? -1 : 1) + options.length) % options.length;
            const option = options[this.#active];
            option.setAttribute('aria-selected', 'true');
            this.#input.setAttribute('aria-activedescendant', option.id);
            option.scrollIntoView({ block: 'nearest' });
        }
    }
}

const pendingTables = new WeakMap();
const scheduledTables = new WeakMap();

function cancelTableRefresh(container) {
    clearTimeout(scheduledTables.get(container));
    scheduledTables.delete(container);
    pendingTables.get(container)?.abort();
}

function resultRow(result) {
    const row = document.createElement('tr');
    row.dataset.division = result.division ?? '';
    row.dataset.name = result.athlete_name ?? '';
    row.dataset.club = result.club ?? '';
    for (const field of ['place', 'athlete_name', 'athlete_age', 'division', 'time_display', 'points_label', 'club']) {
        const cell = row.insertCell();
        const text = result[field] ?? '-';
        if (field === 'athlete_name') {
            const name = document.createElement('strong');
            name.textContent = text;
            cell.append(name);
        } else {
            cell.textContent = text;
        }
        if (field === 'points_label') cell.dataset.value = result.points ?? '';
    }
    return row;
}

// Server pages require a new whole-event query, including when an import
// has increased the field beyond the original table's local limit.
function openTablePage(container, division, search) {
    const key = container.dataset.queryKey;
    if (!key) throw new Error('Missing results form');
    const url = new URL(window.location.href);
    for (const field of ['sort', 'order', 'page']) url.searchParams.delete(key + '[' + field + ']');
    url.searchParams.set(key + '[division]', division);
    url.searchParams.set(key + '[q]', search);
    window.location.assign(url);
}

async function refreshRows(container, division, search) {
    division = container.dataset.division || division;
    if (container.dataset.paged === '1') {
        openTablePage(container, division, search);
        return;
    }
    const config = window.pausatfFrontend;
    const error = container.querySelector('.pausatf-filter-error');
    if (error) error.textContent = '';
    cancelTableRefresh(container);
    const controller = new AbortController();
    pendingTables.set(container, controller);
    container.classList.add('loading');
    container.setAttribute('aria-busy', 'true');
    try {
        const url = new URL(config?.ajaxUrl || '/wp-admin/admin-ajax.php', window.location.href);
        if (url.origin !== window.location.origin) throw new Error('Unexpected AJAX origin');
        const body = new FormData();
        body.append('action', 'pausatf_filter_results');
        body.append('nonce', config?.nonce ?? '');
        body.append('event_id', container.dataset.eventId);
        body.append('division', division);
        body.append('search', search);
        body.append('format', 'rows');
        const response = await fetch(url, {
            method: 'POST', mode: 'same-origin', signal: controller.signal, body,
        });
        if (!response.ok) throw new Error('Results unavailable');
        const { success, data } = await response.json();
        if (controller.signal.aborted) return;
        if (!success || !Array.isArray(data?.rows)) throw new Error('Invalid results');
        if (data.has_more) {
            openTablePage(container, division, search);
            return;
        }
        const rows = data.rows.map(resultRow);
        container.querySelector('tbody').replaceChildren(...rows);
        container.dataset.remote = '1';
        const select = container.querySelector('[data-filter="division"]');
        const query = container.querySelector('[data-filter="search"]');
        if (select) select.value = division;
        if (query) query.value = search;
        const total = container.querySelector('.pausatf-total-count');
        if (total) total.textContent = String(rows.length);
        container.dispatchEvent(new Event('pausatf:results-updated'));
    } catch {
        if (!controller.signal.aborted && error) {
            error.textContent = config?.filterError ?? 'Could not refresh results.';
        }
    } finally {
        if (pendingTables.get(container) === controller) {
            pendingTables.delete(container);
            container.classList.remove('loading');
            container.removeAttribute('aria-busy');
        }
    }
}

/** Preserve the existing three-argument public entry point. */
async function ajaxFilter(eventId, division = '', search = '') {
    const container = Array.from(document.querySelectorAll('.pausatf-interactive-results'))
        .find((element) => element.dataset.eventId === String(eventId));
    if (!container) return;
    await refreshRows(container, division, search);
}

/**
 * Initialize all components when DOM is ready
 */
function init() {
    // Results Tables
    document.querySelectorAll('.pausatf-interactive-results').forEach((container) => new ResultsTable(container));

    document.querySelectorAll('.pausatf-athlete-profile .pausatf-results-table').forEach((region) => {
        const table = region.querySelector('.pausatf-table');
        if (table) observeTableOverflow(region, table);
    });

    // Athlete Search
    document.querySelectorAll('.pausatf-athlete-search').forEach((input) => new AthleteSearch(input));

    // Print functionality
    document.querySelectorAll('.pausatf-print-results').forEach((button) => {
        button.addEventListener('click', () => window.print());
    });

    // Share functionality
    document.querySelectorAll('.pausatf-share-results').forEach((button) => {
        button.addEventListener('click', async () => {
            const url = window.location.href;
            const title = document.title;

            if (navigator.share) {
                try {
                    await navigator.share({ title, url });
                } catch (e) {
                    // User cancelled
                }
            } else {
                await navigator.clipboard.writeText(url);
                const originalText = button.textContent;
                button.textContent = 'Link copied!';
                setTimeout(() => {
                    button.textContent = originalText;
                }, 2000);
            }
        });
    });
}

// Initialize on DOM ready
if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
} else {
    init();
}

// Expose for backwards compatibility with old jQuery-based API
window.pausatfAjaxFilter = ajaxFilter;

// Export for module usage
export { ResultsTable, AthleteSearch, ajaxFilter, utils };
