(function ($) {
    'use strict';

    var endpoint = '/index/ajax/epic/act/weeklygames';

    function currentPage() {
        return $('[data-epic-page]');
    }

    function hasData(page) {
        return page.attr('data-epic-has-data') === '1';
    }

    function showLoading(page, visible) {
        page.find('[data-epic-loading]').prop('hidden', !visible);
    }

    function showUpdated(page, label) {
        if (!label) return;
        page.find('[data-epic-updated]').text(label);
    }

    function showError(page, message) {
        page.find('[data-epic-error]').text(message || '').prop('hidden', !message);
    }

    function stopRetry(state) {
        if (state.timer !== null) {
            window.clearTimeout(state.timer);
            state.timer = null;
        }
    }

    function showEmpty(page, message) {
        showLoading(page, false);
        page.find('[data-epic-list]').empty();
        page.find('[data-epic-empty]').prop('hidden', false);
        page.attr('data-epic-has-data', '0').attr('data-epic-stale', '0');
        showError(page, message);
    }

    function showGames(page, data) {
        showLoading(page, false);
        page.find('[data-epic-list]').html(String(data.html || ''));
        page.find('[data-epic-empty]').prop('hidden', true);
        page.attr('data-epic-has-data', '1').attr('data-epic-stale', '0');
        showError(page, '');
        showUpdated(page, data.updated_label);
    }

    function request(page, force) {
        var state = page.data('ldEpic');
        if (!state || state.xhr) return;

        var hadData = hasData(page);
        var button = page.find('[data-epic-refresh]');

        stopRetry(state);
        if (!hadData) {
            showLoading(page, true);
            page.find('[data-epic-empty]').prop('hidden', true);
        }
        if (force) {
            button.addClass('is-loading').prop('disabled', true);
        }

        var xhr = $.ajax({
            url: endpoint,
            type: 'GET',
            data: force ? {refresh: 1} : {},
            dataType: 'json',
            cache: false,
            timeout: 30000
        });
        state.xhr = xhr;
        xhr.done(function (result) {
            if (state.xhr !== xhr) return;
            var data = (result && result.data) || {};
            var failed = !result || (Number(result.code) === 0 && !data.count);

            if (data.refreshing && !data.count) {
                // Another visitor is already refreshing the shared snapshot.
                if (force || state.retries >= 2) {
                    showEmpty(page, '数据正在更新，请稍后点击刷新重试。');
                    return;
                }
                state.retries++;
                showLoading(page, true);
                state.timer = window.setTimeout(function () {
                    state.timer = null;
                    if ($.contains(document, page[0])) request(page, force);
                }, 4000);
                return;
            }

            state.retries = 0;
            if (data.count > 0 && data.html) {
                showGames(page, data);
                if (force) {
                    var warning = failed || data.stale || data.error;
                    x.notify(warning
                        ? (data.error || '数据正在更新，请稍后刷新')
                        : '周免信息已更新', warning ? 'warning' : 'success');
                }
                return;
            }

            showEmpty(page, failed
                ? (result && (result.message || data.error)) || '暂时无法连接 Epic 商店，请稍后重试。'
                : data.error || '');
            showUpdated(page, data.updated_label);
            if (force && failed) {
                x.notify('周免信息暂时无法获取，请稍后重试', 'warning');
            }
        }).fail(function () {
            if (state.xhr !== xhr) return;
            state.retries = 0;
            if (hadData) {
                page.attr('data-epic-stale', '0');
                if (force) x.notify('周免信息更新失败，请稍后重试', 'warning');
            } else {
                showEmpty(page, '暂时无法连接 Epic 商店，请检查站点网络后重试。');
                if (force) x.notify('周免信息获取失败，请稍后重试', 'warning');
            }
        }).always(function () {
            if (state.xhr !== xhr) return;
            state.xhr = null;
            button.removeClass('is-loading').prop('disabled', false);
        });
    }

    function init() {
        var page = currentPage();
        if (!page.length || page.data('ldEpic')) return;
        // PJAX copies the DOM into history, including the disabled button.
        // jQuery data belongs to this mount and is absent from a history clone.
        page.data('ldEpic', {xhr: null, timer: null, retries: 0});
        page.find('[data-epic-refresh]').removeClass('is-loading').prop('disabled', false);
        if (page.attr('data-epic-stale') === '1') {
            request(page, false);
        }
    }

    $(document).off('.ldEpic');
    $(document).on('click.ldEpic', '[data-epic-refresh], [data-epic-retry]', function () {
        request($(this).closest('[data-epic-page]'), true);
    });
    $(document).on('pjax:beforeReplace.ldEpic', function () {
        var page = currentPage();
        var state = page.data('ldEpic');
        if (!state) return;
        stopRetry(state);
        var xhr = state.xhr;
        state.xhr = null;
        page.removeData('ldEpic');
        if (xhr) xhr.abort();
    });
    $(document).on('pjax:end.ldEpic', init);
    init();
})(jQuery);
