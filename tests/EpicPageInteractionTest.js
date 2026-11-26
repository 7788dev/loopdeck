'use strict';

const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const assert = require('node:assert/strict');
const source = fs.readFileSync(path.join(__dirname, '../public/static/js/epic.js'), 'utf8');

function environment(attributes) {
    const state = {
        attributes: Object.assign({'data-epic-stale': '1', 'data-epic-has-data': '0'}, attributes),
        nodes: {
            loading: {hidden: false},
            list: {html: '', cleared: false},
            empty: {hidden: true},
            updated: {text: '等待首次同步'},
            error: {text: '', hidden: true},
            refresh: {disabled: false, loading: false},
        },
        requests: [], events: new Map(), notices: [], timers: new Map(),
    };
    // The loading skeleton is hidden only when the server already rendered cards.
    state.nodes.loading.hidden = state.attributes['data-epic-has-data'] === '1';

    function node(key) {
        return {
            prop(name, value) {
                if (value === undefined) return state.nodes[key][name];
                state.nodes[key][name] = value;
                return this;
            },
            text(value) {
                if (value === undefined) return state.nodes[key].text;
                state.nodes[key].text = value;
                return this;
            },
            html(value) {
                if (value === undefined) return state.nodes[key].html;
                state.nodes[key].html = value;
                state.nodes[key].cleared = false;
                return this;
            },
            empty() { state.nodes[key].html = ''; state.nodes[key].cleared = true; return this; },
            addClass() { state.nodes.refresh.loading = true; return this; },
            removeClass() { state.nodes.refresh.loading = false; return this; },
        };
    }

    const page = {
        length: 1,
        data(key, value) {
            state.pageData ||= {};
            if (value === undefined) return state.pageData[key];
            state.pageData[key] = value;
            return this;
        },
        removeData(key) { delete state.pageData[key]; return this; },
        attr(name, value) {
            if (value === undefined) return state.attributes[name];
            state.attributes[name] = String(value);
            return this;
        },
        removeAttr(name) { delete state.attributes[name]; return this; },
        closest() { return page; },
        find(selector) {
            if (selector === '[data-epic-loading]') return node('loading');
            if (selector === '[data-epic-list]') return node('list');
            if (selector === '[data-epic-empty]') return node('empty');
            if (selector === '[data-epic-updated]') return node('updated');
            if (selector === '[data-epic-error]') return node('error');
            if (selector === '[data-epic-refresh]') return node('refresh');
            throw new Error('Unexpected Epic selector ' + selector);
        },
    };
    page[0] = page;
    const document = {};
    const documentChain = {
        off(namespace) {
            assert.equal(namespace, '.ldEpic', 'The Epic script must only dispose its own handlers');
            state.events.clear();
            return this;
        },
        on(name, maybeSelector, maybeHandler) {
            const handler = typeof maybeSelector === 'function' ? maybeSelector : maybeHandler;
            const selector = typeof maybeSelector === 'function' ? null : maybeSelector;
            state.events.set(name, {selector, handler});
            return this;
        },
    };
    const $ = target => target === document ? documentChain
        : target === '[data-epic-page]' ? page : target;
    $.contains = (container, element) => container === document && element === page;
    $.ajax = options => {
        const callbacks = {};
        const request = {options, callbacks, aborted: false};
        state.requests.push(request);
        return {
            done(fn) { callbacks.done = fn; return this; },
            fail(fn) { callbacks.fail = fn; return this; },
            always(fn) { callbacks.always = fn; return this; },
            abort() {
                request.aborted = true;
                callbacks.fail?.();
                callbacks.always?.();
            },
        };
    };

    let nextTimer = 0;
    const context = vm.createContext({
        jQuery: $, $, document,
        x: {notify(message, type) { state.notices.push({message, type}); }},
        window: {
            setTimeout(fn, delay) { state.timers.set(++nextTimer, {fn, delay}); return nextTimer; },
            clearTimeout(id) { state.timers.delete(id); },
        },
    });
    vm.runInContext(source, context);
    return {
        state, page,
        click(target) { state.events.get('click.ldEpic').handler.call(target || page, {}); },
        navigation() { state.events.get('pjax:end.ldEpic').handler(); },
        beforeReplace() { state.events.get('pjax:beforeReplace.ldEpic').handler(); },
        remount() { vm.runInContext(source, context); },
    };
}

// A PJAX entry executes the page script before it fires pjax:end.
{
    const app = environment();
    app.navigation();
    assert.equal(app.state.requests.length, 1, 'Entering Epic via PJAX sent two catalog requests');
    app.beforeReplace();
    assert.equal(app.state.requests[0].aborted, true, 'Leaving Epic kept its previous request alive');
    app.state.requests[0].callbacks.done({code: 1, data: {count: 1, html: 'outdated'}});
    assert.equal(app.state.nodes.list.html, '', 'An old catalog response updated the departing page');
}

// A page with no local snapshot must fetch asynchronously and leave the
// navigation path immediately.
{
    const app = environment();
    assert.equal(app.state.requests.length, 1, 'An empty Epic page did not start its async load');
    assert.equal(app.state.requests[0].options.url, '/index/ajax/epic/act/weeklygames');
    assert.equal(app.state.requests[0].options.data.refresh, undefined);
    assert.equal(app.state.nodes.loading.hidden, false, 'The loading skeleton was hidden during the first fetch');
    app.state.requests[0].callbacks.done({code: 1, data: {
        count: 1, html: '<div class="row"><a class="epic-card">fixture</a></div>',
        updated_label: '11-24 10:30', refreshing: false, error: '',
    }});
    app.state.requests[0].callbacks.always();
    assert.equal(app.state.nodes.list.html.includes('epic-card'), true, 'The async catalog did not replace the card list');
    assert.equal(app.state.nodes.loading.hidden, true, 'The loading skeleton remained after rendering cards');
    assert.equal(app.state.nodes.empty.hidden, true, 'The empty state stayed visible with cards rendered');
    assert.equal(app.state.attributes['data-epic-has-data'], '1');
    assert.equal(app.state.attributes['data-epic-stale'], '0');
    assert.equal(app.state.nodes.updated.text, '11-24 10:30');
    app.navigation();
    assert.equal(app.state.requests.length, 1, 'A ready Epic page reloaded on PJAX navigation');
}

// Fresh server-rendered cards must not trigger a network request at all.
{
    const app = environment({'data-epic-stale': '0', 'data-epic-has-data': '1'});
    assert.equal(app.state.requests.length, 0, 'A fresh Epic page requested the catalog again');
    assert.equal(app.state.nodes.loading.hidden, true);
}

// A failed first load must replace the skeleton with a usable empty/error state.
{
    const app = environment();
    app.state.requests[0].callbacks.done({code: 0, message: '暂时无法连接 Epic 商店', data: {count: 0, error: '暂时无法连接 Epic 商店'}});
    app.state.requests[0].callbacks.always();
    assert.equal(app.state.nodes.loading.hidden, true, 'The skeleton stayed after a failed first load');
    assert.equal(app.state.nodes.empty.hidden, false, 'A failed first load did not show the empty state');
    assert.equal(app.state.nodes.error.text, '暂时无法连接 Epic 商店');
    assert.equal(app.state.nodes.error.hidden, false);
    assert.equal(app.state.attributes['data-epic-has-data'], '0');
    assert.equal(app.state.attributes['data-epic-stale'], '0');
}

// Manual refresh must force the upstream check and restore the button even
// when the request fails.
{
    const app = environment({'data-epic-stale': '0', 'data-epic-has-data': '1'});
    app.click();
    assert.equal(app.state.requests.length, 1, 'Manual refresh did not send a request');
    assert.equal(app.state.requests[0].options.data.refresh, 1);
    assert.equal(app.state.nodes.refresh.disabled, true);
    assert.equal(app.state.nodes.refresh.loading, true);
    app.state.requests[0].callbacks.fail();
    app.state.requests[0].callbacks.always();
    assert.equal(app.state.nodes.refresh.disabled, false);
    assert.equal(app.state.nodes.refresh.loading, false);
    assert.equal(app.state.notices.at(-1).type, 'warning');
}

// Remounting the same page over PJAX must leave exactly one handler per event,
// and the stale flag must prevent duplicate automatic requests.
{
    const app = environment();
    app.remount();
    app.remount();
    assert.equal(app.state.requests.length, 1, 'Epic remount requested the catalog twice');
}

// A busy shared refresh schedules one retry. Navigation must neither bring it
// forward nor leave its timer running after the Epic page is replaced.
{
    const app = environment();
    const response = app.state.requests[0].callbacks;
    response.done({code: 1, data: {count: 0, refreshing: true}});
    response.always();
    app.remount();
    app.navigation();
    assert.equal(app.state.requests.length, 1);
    assert.equal(app.state.timers.size, 1);
    app.beforeReplace();
    assert.equal(app.state.timers.size, 0);
}

// PJAX snapshots DOM attributes but does not clone jQuery data. A saved
// disabled refresh button must work again after a cached history restore.
{
    const app = environment({'data-epic-stale': '0', 'data-epic-has-data': '1'});
    app.click();
    assert.equal(app.state.nodes.refresh.disabled, true);
    app.beforeReplace();
    app.navigation();
    assert.equal(app.state.nodes.refresh.disabled, false);
    const requestsBeforeClick = app.state.requests.length;
    app.click();
    assert.equal(app.state.requests.length, requestsBeforeClick + 1);
    assert.deepEqual(app.state.notices, []);
}

console.log('Epic page async loading, empty states and PJAX lifecycle passed');
