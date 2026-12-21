/**
 * PAUSATF Results Manager - Admin JavaScript
 */

(function($) {
    'use strict';

    const $features = $('.pausatf-features-form');
    if ($features.length) {
        const $boxes = $features.find('.pausatf-feature-checkbox');
        const $summary = $('#pausatf-feature-progress');
        const cards = new Map();
        $features.find('.pausatf-feature-card').each(function() {
            cards.set(this.dataset.feature, $(this));
        });

        function countLabel($scope) {
            return $summary.attr('data-format')
                .replace('%1$d', $scope.find('.pausatf-feature-card.enabled').length)
                .replace('%2$d', $scope.find('.pausatf-feature-card').length);
        }

        function refreshFeatures() {
            $boxes.each(function() {
                $(this).closest('.pausatf-feature-card')
                    .toggleClass('enabled', this.checked).toggleClass('disabled', !this.checked);
            });
            $features.find('.pausatf-feature-category').each(function() {
                $(this).find('.pausatf-category-count').text(countLabel($(this)));
            });
            $summary.text(countLabel($features));
        }

        $boxes.on('change', function() {
            const enabled = this.checked;
            const pending = [$(this).closest('.pausatf-feature-card')];
            while (pending.length) {
                const related = pending.pop().data(enabled ? 'dependencies' : 'dependents');
                related.forEach(function(id) {
                    const $card = cards.get(id);
                    const box = $card && $card.find('.pausatf-feature-checkbox')[0];
                    if (box && box.checked !== enabled) {
                        box.checked = enabled;
                        pending.push($card);
                    }
                });
            }
            refreshFeatures();
        });

        $features.find('.pausatf-bulk-actions').prop('hidden', false).on('click', 'button', function() {
            const action = this.id;
            $boxes.each(function() {
                this.checked = action === 'pausatf-reset-defaults'
                    ? $(this).closest('.pausatf-feature-card').attr('data-default') === '1'
                    : action === 'pausatf-enable-all';
            });
            refreshFeatures();
        });

        const $searchWrap = $features.find('.pausatf-jp-feature-search-wrap');
        const $searchInput = $('#pausatf-feature-search');
        if ($searchWrap.length && $searchInput.length) {
            $searchWrap.prop('hidden', false);
            $searchInput.on('keydown', function(event) {
                if (event.key === 'Enter') {
                    event.preventDefault();
                }
            });
            $searchInput.on('input', function() {
                const query = String(this.value || '').trim().toLowerCase();
                let totalVisible = 0;
                $features.find('.pausatf-feature-category').each(function() {
                    let visibleCount = 0;
                    $(this).find('.pausatf-feature-card').each(function() {
                        const text = String(this.textContent || '').toLowerCase();
                        const match = query === '' || text.includes(query);
                        this.hidden = !match;
                        if (match) {
                            visibleCount++;
                            totalVisible++;
                        }
                    });
                    this.hidden = query !== '' && visibleCount === 0;
                });
                if (query === '') {
                    $summary.text(countLabel($features));
                } else {
                    $summary.text(
                        countLabel($features) + ' (' + totalVisible + ')'
                    );
                }
            });
        }
    }

    // Each request checks one logged source. Ordinary POST forms work without JavaScript.
    const $forms = $('#pausatf-source-review .pausatf-source-form');
    const $page = $('#pausatf-check-page');
    const $progress = $('#pausatf-review-progress');
    const startLabel = $page.text().trim();
    let running = false;
    let stopping = false;
    let index = 0;

    // Make the table a keyboard stop only while there is content to scroll.
    const region = document.querySelector('.pausatf-review-scroll');
    if (region) {
        const updateFocus = () => {
            if (region.scrollWidth > region.clientWidth) {
                region.tabIndex = 0;
            } else {
                region.removeAttribute('tabindex');
            }
        };
        updateFocus();
        if ('ResizeObserver' in window) {
            const observer = new ResizeObserver(updateFocus);
            observer.observe(region);
            observer.observe(region.querySelector('table'));
        } else {
            window.addEventListener('resize', updateFocus);
        }
    }

    function checkSource($form, done) {
        const $result = $form.find('.pausatf-source-result');
        $result.text($progress.attr('data-working'));
        $.post(pausatfResults.ajaxUrl, {
            action: 'pausatf_reparse_all',
            _wpnonce: $page.attr('data-nonce'),
            pausatf_check_source: $form.find('[name="pausatf_check_source"]').val()
        }).done(function(response) {
            const data = response && response.data;
            const message = typeof data === 'string' ? data : data && data.message;
            const valid = typeof message === 'string' && message.length > 0;
            $result.text(valid ? message : $progress.attr('data-failed'));
            // A source can fail independently. Stop on session and request failures.
            done(valid && typeof data === 'object' && typeof data.success === 'boolean');
        }).fail(function() {
            $result.text($progress.attr('data-failed'));
            done(false);
        });
    }

    function setRunning(value) {
        running = value;
        if (!value) {
            $page.removeAttr('aria-disabled');
        }
        $forms.find('button').attr('aria-disabled', String(value));
    }

    function nextSource() {
        if (index === $forms.length || stopping) {
            const finished = index === $forms.length;
            if (finished) {
                index = 0;
            }
            $progress.text($progress.attr(finished ? 'data-done' : 'data-stopped'));
            $page.text(finished ? startLabel : $page.attr('data-continue'));
            setRunning(false);
            return;
        }
        $progress.text((index + 1) + ' / ' + $forms.length);
        checkSource($forms.eq(index), function(received) {
            if (!received) {
                $progress.text($progress.attr('data-failed'));
                $page.text($page.attr('data-continue'));
                setRunning(false);
                return;
            }
            index++;
            window.setTimeout(nextSource, 1000);
        });
    }

    if ($forms.length && window.pausatfResults && pausatfResults.ajaxUrl) {
        $page.prop('hidden', false).on('click', function() {
            if ($page.attr('aria-disabled') === 'true') {
                return;
            }
            if (running) {
                stopping = true;
                $page.attr('aria-disabled', 'true').text($page.attr('data-stopping'));
                return;
            }
            stopping = false;
            setRunning(true);
            $page.text($page.attr('data-stop'));
            nextSource();
        });

        $forms.on('submit', function(event) {
            event.preventDefault();
            if (running) {
                return;
            }
            setRunning(true);
            $page.attr('aria-disabled', 'true');
            checkSource($(this), function() {
                setRunning(false);
            });
        });
    }

    // File upload preview
    $('#results_file').on('change', function() {
        var file = this.files[0];
        if (file) {
            var $info = $(this).siblings('.file-info');
            if (!$info.length) {
                $info = $('<p class="file-info description"></p>');
                $(this).after($info);
            }
            $info.text(window.pausatfResults.selectedFile.replace('%1$s', () => file.name).replace('%2$s', () => formatBytes(file.size, window.pausatfResults.fileSizeUnits)));
        }
    });

    function formatBytes(bytes, sizes) {
        if (bytes === 0) return '0 ' + sizes[0];
        var k = 1024;
        var i = Math.floor(Math.log(bytes) / Math.log(k));
        return parseFloat((bytes / Math.pow(k, i)).toFixed(2)) + ' ' + sizes[i];
    }

})(jQuery);
