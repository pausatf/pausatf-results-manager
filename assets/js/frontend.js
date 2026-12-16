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

/**
 * Results Table Component
 * Handles sorting, filtering, and pagination of results tables
 */
class ResultsTable {
    #container;
    #table;
    #countDisplay;
    #sortDirection = 'asc';
    #currentFilters = {};
    #perPage = 50;
    #currentPage = 1;

    /**
     * @param {HTMLElement} container Container element
     */
    constructor(container) {
        this.#container = container;
        this.#table = container.querySelector('.pausatf-table');
        this.#countDisplay = container.querySelector('.pausatf-visible-count');

        if (this.#table) {
            this.#init();
        }
    }

    #init() {
        this.#bindFilters();
        if (this.#table.classList.contains('pausatf-sortable')) {
            this.#bindSorting();
        }
        this.#perPage = Number(this.#container.dataset.perPage) || 50;
        this.#container.querySelector('[data-action="show-more"]')?.addEventListener('click', () => {
            this.#currentPage++;
            this.#applyFilters();
        });
        this.#container.addEventListener('pausatf:results-updated', () => {
            this.#clearSort();
            this.#currentPage = 1;
            this.#applyFilters();
        });
        this.#applyFilters(false);
    }

    #bindFilters() {
        // Division filter
        const divisionFilter = this.#container.querySelector('[data-filter="division"]');
        if (divisionFilter) {
            divisionFilter.addEventListener('change', () => {
                this.#currentPage = 1;
                this.#currentFilters.division = divisionFilter.value.toLowerCase();
                this.#applyFilters();
            });
        }

        // Search filter with debounce
        const searchFilter = this.#container.querySelector('[data-filter="search"]');
        if (searchFilter) {
            const debouncedSearch = utils.debounce((value) => {
                this.#currentPage = 1;
                this.#currentFilters.search = value.toLowerCase();
                this.#applyFilters();
            }, 300);

            searchFilter.addEventListener('input', (e) => {
                debouncedSearch(e.target.value);
            });
        }
    }

    #applyFilters(announce = true) {
        const more = this.#container.querySelector('[data-action="show-more"]');
        const limit = more ? this.#currentPage * this.#perPage : Infinity;
        let matches = 0;

        this.#table.querySelectorAll('tbody tr').forEach((row) => {
            const rowDivision = (row.dataset.division || '').toLowerCase();
            const rowName = (row.dataset.name || '').toLowerCase();
            const rowClub = (row.dataset.club || '').toLowerCase();

            const matchesDivision =
                !this.#currentFilters.division || rowDivision === this.#currentFilters.division;

            const matchesSearch =
                !this.#currentFilters.search ||
                rowName.includes(this.#currentFilters.search) ||
                rowClub.includes(this.#currentFilters.search);

            const match = matchesDivision && matchesSearch;
            if (match) matches++;
            row.classList.toggle('hidden', !match || matches > limit);
        });

        const visibleCount = Math.min(matches, limit);
        if (more) more.hidden = matches <= limit;
        if (this.#countDisplay) {
            this.#countDisplay.textContent = String(visibleCount);
        }
        if (announce) this.#announce(`Showing ${visibleCount} results`);
    }

    #bindSorting() {
        this.#table.querySelectorAll('th.sortable').forEach((th) => {
            const button = document.createElement('button');
            button.type = 'button';
            button.textContent = th.textContent;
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
            this.#sortDirection = 'desc';
        } else {
            th.classList.add('sort-asc');
            th.setAttribute('aria-sort', 'ascending');
            this.#sortDirection = 'asc';
        }

        const column = th.cellIndex;
        const direction = isAsc ? -1 : 1;
        // Read and parse each cell once, outside the comparison loop.
        const tbody = this.#table.tBodies[0];
        if (!tbody) return;
        const entries = Array.from(tbody.rows, (row) => {
            const text = row.cells[column]?.textContent.trim() ?? '';
            let key = text;
            if (sortKey === 'place' || sortKey === 'points') {
                key = Number.parseFloat(text.replaceAll(',', ''));
            } else if (sortKey === 'time') {
                key = utils.parseTime(text);
            }
            return { row, key };
        });
        entries.sort(({ key: a }, { key: b }) => {
            if (Number.isNaN(a) || Number.isNaN(b)) {
                return Number.isNaN(a) - Number.isNaN(b);
            }
            return (typeof a === 'string' ? a.localeCompare(b) : a - b) * direction;
        });

        entries.forEach(({ row }) => tbody.appendChild(row));
        this.#applyFilters(false);
        this.#announce(`Table sorted by ${sortKey}, ${this.#sortDirection}ending`);
    }

    #announce(message) {
        let liveRegion = this.#container.querySelector('.pausatf-sr-announce');

        if (!liveRegion) {
            liveRegion = document.createElement('div');
            liveRegion.className = 'pausatf-sr-announce';
            liveRegion.setAttribute('role', 'status');
            liveRegion.setAttribute('aria-live', 'polite');
            liveRegion.style.cssText =
                'position:absolute;width:1px;height:1px;margin:-1px;overflow:hidden;clip:rect(0,0,0,0);';
            this.#container.appendChild(liveRegion);
        }

        liveRegion.textContent = message;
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

/**
 * AJAX Filter (for server-side filtering of large datasets)
 * Replaces the old jQuery-based pausatfAjaxFilter
 */
async function ajaxFilter(eventId, division, search) {
    const container = document.querySelector(`.pausatf-interactive-results[data-event-id="${eventId}"]`);
    if (!container) return;

    container.classList.add('loading');

    const apiBase = window.pausatfFrontend?.ajaxUrl || '/wp-admin/admin-ajax.php';
    const nonce = window.pausatfFrontend?.nonce || '';

    try {
        const formData = new FormData();
        formData.append('action', 'pausatf_filter_results');
        formData.append('nonce', nonce);
        formData.append('event_id', eventId);
        formData.append('division', division);
        formData.append('search', search);

        const response = await fetch(apiBase, {
            method: 'POST',
            body: formData,
        });

        const data = await response.json();

        if (data.success) {
            container.querySelector('tbody').innerHTML = data.data.html;
            container.dispatchEvent(new Event('pausatf:results-updated'));
        }
    } catch (error) {
        console.error('AJAX filter error:', error);
    } finally {
        container.classList.remove('loading');
    }
}

/**
 * Initialize all components when DOM is ready
 */
function init() {
    // Results Tables
    document.querySelectorAll('.pausatf-interactive-results').forEach((container) => new ResultsTable(container));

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
