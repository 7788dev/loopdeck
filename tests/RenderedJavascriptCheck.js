'use strict';
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const assert = require('node:assert/strict');
const pages = JSON.parse(fs.readFileSync(process.argv[2], 'utf8'));
const version = fs.readFileSync(path.join(__dirname, '../VERSION'), 'utf8').trim();
const shellPages = ['index/console/index.html', 'admin/system/index.html'];
for (const name of shellPages) assert.ok(pages[name], `Missing rendered navigation shell: ${name}`);
let count = 0;
for (const page of ['admin/system/data/kms.html']) {
    if (pages[page]) require('./RedemptionFormInteraction.js')(pages[page]);
}
require('./AccountPageLifecycleTest.js').rendered(pages);
for (const [file, html] of Object.entries(pages)) {
    const needsTables = /(?:console\/(?:netease|bilibili|agentrouter|anyrouter)\/info|admin\/system\/(?:data\/(?:accounts|kms|notices|users)|task\/list))\.html$/.test(file);
    const needsPicker = /(?:console\/(?:netease|bilibili)\/info|admin\/system\/data\/users)\.html$/.test(file);
    if (/^(?:index\/console\/|admin\/system\/|populated\/console\/|permanent\/console\/)/.test(file)) {
        assert.equal(html.includes('/plugins/datatables/jquery.dataTables.min.js'), needsTables,
            `${file}: DataTables must load only for a table page`);
        assert.equal(html.includes('/plugins/flatpickr/flatpickr.min.js'), needsPicker,
            `${file}: date picker must load only where it is used`);
        assert.equal(html.includes('/static/js/jquery.slimscroll.min.js'), /(?:^index\/|^permanent\/)console\/index\.html$/.test(file),
            `${file}: notice scrolling must load only for the user dashboard`);
        const needsClipboard = ['admin/system/data/kms.html', 'admin/system/set/cron.html'].includes(file);
        assert.equal(html.includes('/static/js/clipboard.min.js'), needsClipboard,
            `${file}: clipboard must load for redemption-code and monitor-address copying`);
        if (needsClipboard) {
            const loaded = html.indexOf('/static/js/clipboard.min.js');
            assert.ok(html.indexOf('x.initClipboard()', loaded) > loaded,
                `${file}: clipboard handlers must initialize after the page dependency loads`);
        }
        assert.ok(!html.includes('/plugins/bootstrap-notify/'), `${file}: unused notification plugin remains`);
    }

    for (const match of html.matchAll(/<(?:script|link|img)\b[^>]*\b(?:src|href)=["'](\/static\/[^"']+)["']/gi)) {
        const url = new URL(match[1].replace(/&amp;/g, '&'), 'http://fixture.local');
        assert.ok(fs.existsSync(path.join(__dirname, '../public', decodeURIComponent(url.pathname))),
            `${file}: missing local asset ${url.pathname}`);
    }

    const themeStyles = [...html.matchAll(/<link\b[^>]*\bhref=["']([^"']+)["']/gi)]
        .map(match => new URL(match[1].replace(/&amp;/g, '&'), 'http://fixture.local'))
        .filter(url => url.pathname === '/static/ruoyi/css/ruoyi-loopdeck.css');
    if (shellPages.includes(file)) {
        assert.equal(themeStyles.length, 1, `${file}: shared visual styles missing or duplicated`);
    }
    for (const url of themeStyles) assert.equal(url.searchParams.get('v'), version, `${file}: stale theme styles can survive an upgrade`);
    const urls = [...html.matchAll(/<script\b[^>]*\bsrc=["']([^"']+)["']/gi)]
        .map(match => new URL(match[1].replace(/&amp;/g, '&'), 'http://fixture.local'))
        .filter(url => url.pathname === '/static/js/app.min.js');
    if (shellPages.includes(file)) assert.equal(urls.length, 1, `${file}: navigation script missing or loaded twice`);
    for (const url of urls) {
        assert.equal(url.searchParams.get('v'), version,
            `${file}: cached navigation script can survive an application upgrade`);
    }
    for (const match of html.matchAll(/<script\b([^>]*)>([\s\S]*?)<\/script>/gi)) {
        if (/\btype=["'](?:application\/ld\+json|application\/json|text\/template)/i.test(match[1])) continue;
        try { new vm.Script(match[2], {filename: file}); count++; }
        catch (error) { console.error(error.stack); process.exitCode = 1; }
    }
}
if (!process.exitCode) console.log(`Parsed ${count} rendered script blocks`);
