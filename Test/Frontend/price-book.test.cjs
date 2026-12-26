'use strict';

const { test } = require('node:test');
const assert = require('node:assert/strict');
const path = require('node:path');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync(path.join(__dirname, '../../view/frontend/web/js/price-book.js'), 'utf8');

test('remove private markup before navigation and refresh restored pages only', () => {
    const events = {};
    let content = ['private price', 'account form key'];
    let reloads = 0;
    vm.runInNewContext(source, {
        window: {
            addEventListener(name, listener) { events[name] = listener; },
            location: { reload() { reloads += 1; } }
        },
        document: {
            querySelector(selector) {
                assert.equal(selector, '.kramkit-my-prices');
                return { replaceChildren() { content = []; } };
            }
        }
    });
    events.pageshow({ persisted: false });
    assert.equal(reloads, 0);
    assert.equal(content.length, 2);
    events.pagehide({ persisted: true });
    assert.deepEqual(content, []);
    events.pageshow({ persisted: true });
    assert.equal(reloads, 1);
});
