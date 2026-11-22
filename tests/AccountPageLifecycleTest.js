'use strict';

const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const assert = require('node:assert/strict');

function accountScripts(platform) {
    const source = fs.readFileSync(path.join(__dirname, `../app/index/view/console/${platform}/info.html`), 'utf8');
    return [...source.matchAll(/<script\b[^>]*>([\s\S]*?)<\/script>/gi)]
        .map(match => match[1]).join('\n')
        .replace(/\{(?:if\b[^}]*|else\b[^}]*|\/if)\}/g, '')
        .replace(/\{(?:\$|:)[^}]*\}/g, '42');
}

// Keep one document and JavaScript global scope across page mounts, as PJAX does.
// Namespace cleanup must retain unrelated document handlers.
for (const order of [['netease', 'bilibili'], ['bilibili', 'netease']]) {
    let handlers = [];
    const requests = [];
    const document = {};
    const events = {
        off(names) {
            for (const name of names.split(/\s+/)) {
                const [type, namespace] = name.split('.');
                handlers = handlers.filter(handler => (type && handler.type !== type)
                    || (namespace && !handler.namespaces.includes(namespace)));
            }
            return this;
        },
        on(name, selector, callback) {
            if (typeof selector === 'function') { callback = selector; selector = null; }
            const [type, ...namespaces] = name.split('.');
            handlers.push({type, namespaces, selector, callback});
            return this;
        },
    };
    const $ = value => value === document ? events : value;
    const context = vm.createContext({$, jQuery: $, document, window: {innerWidth: 390, innerHeight: 667},
        x: {taskSwitch: (url, task, userId) => requests.push({url, task, userId})},
        layer: {open() {}, confirm() {}}});
    let unrelated = 0;
    events.on('change.unrelated', '[data-task-toggle]', () => { unrelated++; });
    const dispatch = (type, target = {}) => {
        for (const handler of [...handlers]) {
            if (handler.type === type && (!handler.selector || target.matches?.(handler.selector))) {
                handler.callback.call(target, {});
            }
        }
    };
    for (const platform of [...order, ...order]) {
        dispatch('pjax:beforeReplace');
        const beforeMount = requests.length;
        const task = platform === 'netease' ? 'daka_new' : 'coinadd';
        const target = {matches: selector => selector === '[data-task-toggle]',
            attr: name => name === 'data-task-toggle' ? task : '42'};
        dispatch('change', target);
        assert.equal(requests.length, beforeMount, 'An unmounted account page still handles task switches');
        vm.runInContext(accountScripts(platform), context);
        // Remounting a cached page must also leave exactly one handler.
        vm.runInContext(accountScripts(platform), context);
        dispatch('change', target);
        assert.equal(requests.length, beforeMount + 1,
            `${order.join(' -> ')}: one task switch submitted more than one request`);
        assert.equal(requests.at(-1).url, `/index/ajax/${platform}/set`);
        assert.equal(requests.at(-1).task, task);
    }
    assert.equal(unrelated, 8, 'Account cleanup removed unrelated document events');
}
console.log('Cross-platform account page mount, disposal and remount interactions passed');

// Full responses originally ran the page scripts outside the PJAX container.
// Replay only scripts that actually entered the container's history snapshot.
module.exports.rendered = function (pages) {
    const inlineScripts = html => [...html.matchAll(/<script\b([^>]*)>([\s\S]*?)<\/script>/gi)]
        .filter(match => !/\bsrc=|\btype=["'](?:application\/json|text\/template)/i.test(match[1]))
        .map(match => match[2]);
    for (const platform of ['netease', 'bilibili']) {
        const html = pages[`populated/console/${platform}/info.html`];
        assert.ok(html, `Missing rendered ${platform} account fixture`);
        const script = inlineScripts(html).find(source => source.includes('function ajax_set_zt'));
        assert.ok(script, `Missing rendered ${platform} task handlers`);
        let handlers = [];
        const requests = [];
        const body = {children: []};
        const container = {
            children: [],
            appendChild(node) {
                if (node.parentNode) {
                    node.parentNode.children = node.parentNode.children.filter(child => child !== node);
                }
                node.parentNode = this;
                this.children.push(node);
            },
        };
        const marker = html.indexOf('data-loopdeck-page-scripts');
        if (marker !== -1) {
            body.children.push({parentNode: body, scripts: inlineScripts(html.slice(marker))
                .filter(source => !source.includes('x.mountPageScripts()'))});
        }
        const document = {
            getElementById: id => id === 'pjax-container' ? container : null,
            querySelectorAll: selector => selector === '[data-loopdeck-page-scripts]'
                ? [...body.children, ...container.children] : [],
        };
        const events = {
            off(name) {
                const [type, namespace] = name.split('.');
                handlers = handlers.filter(handler => (type && handler.type !== type)
                    || (namespace && handler.namespace !== namespace));
                return this;
            },
            on(name, selector, callback) {
                if (typeof selector === 'function') {callback = selector; selector = null;}
                const [type, namespace] = name.split('.');
                handlers.push({type, namespace, selector, callback});
                return this;
            },
        };
        const chain = {length: 0, each() {return this;}, removeClass() {return this;}};
        const $ = value => value === document ? events : value?.attr ? value : chain;
        $.fn = {};
        const context = vm.createContext({$, jQuery: $, document,
            window: {innerWidth: 390, innerHeight: 667, location: {href: 'http://fixture/account'}},
            layer: {open() {}, confirm() {}}, setTimeout() {}});
        vm.runInContext(fs.readFileSync(path.join(__dirname, '../public/static/js/app.min.js'), 'utf8'), context);
        context.x.taskSwitch = (url, task, userId) => requests.push({url, task, userId});
        vm.runInContext(script, context);
        for (const mount of inlineScripts(html).filter(source => source.includes('x.mountPageScripts()'))) {
            vm.runInContext(mount, context);
        }
        const snapshot = container.children.map(node => ({...node, parentNode: null}));
        const task = platform === 'netease' ? 'daka_new' : 'coinadd';
        const target = {attr: name => name === 'data-task-toggle' ? task : '42'};
        const dispatch = (type, element) => {
            for (const handler of [...handlers]) {
                if (handler.type === type && (!handler.selector || handler.selector === '[data-task-toggle]')) {
                    handler.callback.call(element, {});
                }
            }
        };
        dispatch('change', target);
        assert.equal(requests.length, 1, `${platform}: initial full response did not mount task controls`);
        for (let round = 1; round <= 2; round++) {
            dispatch('pjax:beforeReplace');
            container.children = [];
            dispatch('change', target);
            assert.equal(requests.length, round, `${platform}: disposed controls remained active`);
            for (const cached of snapshot) {
                const restored = {...cached, parentNode: null};
                container.appendChild(restored);
                for (const source of restored.scripts) vm.runInContext(source, context);
            }
            dispatch('change', target);
            assert.equal(requests.length, round + 1,
                `${platform}: browser history restored the full-page HTML without task handlers`);
            assert.equal(requests.at(-1).url, `/index/ajax/${platform}/set`);
        }
    }
    console.log('Rendered direct-entry account history restoration passed');
};
