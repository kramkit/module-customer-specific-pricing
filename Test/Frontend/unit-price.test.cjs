const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const {test} = require('node:test');
const {runInNewContext} = require('node:vm');
const path = require('node:path');

const asset = readFileSync(path.join(__dirname, '../../view/frontend/web/js/unit-price.js'), 'utf8');
const buyer = {firstname: 'Zoë', fullname: 'Zoë Martin', websiteId: 1};

class Events {
    handlers = new Map();

    addEventListener(event, callback) {
        this.handlers.set(event, [...(this.handlers.get(event) || []), callback]);
    }

    removeEventListener(event, callback) {
        this.handlers.set(event, (this.handlers.get(event) || []).filter(handler => handler !== callback));
    }

    emit(event, payload = {}, ...args) {
        (this.handlers.get(event) || []).forEach(callback => callback(payload, ...args));
    }
}

function setup({theme = 'Hyva', attributes = 0, boxes, eligible, swatches, observe = false} = {}) {
    const window = new Events();
    window.location = {href: 'https://store.test/'};
    window.innerWidth = 1200;
    window.innerHeight = 800;
    const document = new Events();
    const product = {hidden: true, textContent: '', dataset: {
        kramkitPriceUrl: '/view', product: '100', attributeCount: String(attributes)
    }};
    const listing = boxes && {dataset: {
        kramkitListingUrl: '/listing', products: eligible
    }};
    const qty = {name: 'qty', value: '1'};
    const child = {name: 'selected_configurable_option', value: '200'};
    const options = Array.from({length: attributes}, (_, id) => ({name: `super_attribute[${id}]`, value: ''}));
    const form = {
        elements: Object.assign([qty, child, ...options], {
            namedItem: name => name === 'qty' ? qty : child
        }),
        querySelector: () => swatches
    };
    const requests = [];
    const timers = new Set();
    const observers = [];
    const lumaForm = new Events();
    let sessionBuyer = null;
    let sectionCustomer;
    let sectionChanged;
    let cacheSessionCookie = '1';
    let priceStatus = 200;
    let priceResponse = () => ({message: 'Your unit price is €5.'});

    document.querySelector = selector => selector.includes('listing') ? listing : listing ? null : product;
    document.querySelectorAll = () => boxes || [];
    document.getElementById = id => id === 'product_addtocart_form' ? form : null;
    document.createElement = () => ({remove() { this.removed = true; }});

    if (observe) {
        window.IntersectionObserver = class {
            targets = new Set();
            disconnected = false;

            constructor(callback, options) {
                this.options = options;
                this.notify = callback;
                observers.push(this);
            }

            observe(target) {
                this.targets.add(target);
            }

            disconnect() {
                this.disconnected = true;
                this.targets.clear();
            }
        };
    }

    if (theme === 'Hyva') {
        window.hyva = {
            getFormKey: () => 'csrf-key',
            getCookie: name => name === 'mage-cache-sessid' ? cacheSessionCookie : undefined
        };
    } else {
        const jquery = element => element === swatches ? {data: () => swatches} : {
            on: (events, callback) => events.split(' ').forEach(event => {
                const target = element === document ? document : lumaForm;
                target.addEventListener(event, callback);
            })
        };
        jquery.mage = {cookies: {get: () => 'csrf-key'}};
        window.require = (modules, callback) => callback(jquery, {
            get: () => Object.assign(() => sectionCustomer, {subscribe: callback => { sectionChanged = callback; }}),
            getInitCustomerData: () => ({done: callback => callback()})
        });
    }

    runInNewContext(asset, {
        window, document, URL, URLSearchParams, AbortController, queueMicrotask,
        setTimeout: callback => {
            timers.add(callback);
            return callback;
        },
        clearTimeout: callback => timers.delete(callback),
        fetch: async (url, options) => {
            requests.push({url: String(url), options});
            const status = priceStatus;
            const response = sessionBuyer?.firstname
                ? await priceResponse(options)
                : url === '/listing' ? {messages: {}} : {message: null};
            return {ok: status >= 200 && status < 300, json: () => Promise.resolve(response)};
        }
    });

    return {
        window, document, lumaForm, product, qty, options, requests, observers,
        customer(section, session = section) {
            sectionCustomer = section;
            sessionBuyer = session;
            if (theme === 'Hyva') {
                cacheSessionCookie = '1';
                window.emit('private-content-loaded', {detail: {data: {customer: section}}});
            } else {
                sectionChanged(section);
            }
        },
        setSession(session) { sessionBuyer = session; },
        respond(callback, status = 200) {
            priceResponse = callback;
            priceStatus = status;
        },
        invalidateCustomerSection() {
            if (theme === 'Hyva') {
                cacheSessionCookie = null;
                window.emit('reload-customer-section-data');
            } else {
                document.emit('customer-data-invalidate', {}, ['customer']);
            }
        },
        intersect(boxes, isIntersecting = true) {
            const observer = observers.at(-1);
            observer.notify(boxes.map(target => {
                assert.equal(observer.targets.has(target), true);
                return {target, isIntersecting};
            }));
        },
        async flush() {
            await new Promise(setImmediate);
            for (const timer of timers) {
                timers.delete(timer);
                timer();
            }
            await new Promise(setImmediate);
        }
    };
}

function selection(page, values, variant) {
    page.window.emit('configurable-selection-changed', {
        detail: {productId: 100, selectedValues: values, productIndex: variant}
    });
}

function params(request) {
    return Object.fromEntries(request.options.body);
}

function listingBox(id, visible = true, top = 0) {
    return {
        dataset: {productId: String(id)},
        closest: () => true,
        getClientRects: () => visible ? [1] : [],
        top,
        getBoundingClientRect() { return {top: this.top, bottom: this.top + 40, left: 0, right: 100}; },
        messages: [],
        after(message) { this.messages.push(message); }
    };
}

test('Hyvä sends zero guest requests and one private POST for a signed-in simple price', async () => {
    const page = setup();
    page.customer({});
    await page.flush();
    assert.equal(page.requests.length, 0);

    page.qty.value = '2,5';
    page.respond(() => ({message: 'Your unit price is €5. <b>Text</b>'}));
    page.customer(buyer);
    await page.flush();
    assert.deepEqual(page.requests.map(({url, options}) => [url, options.method]), [['/view', 'POST']]);
    assert.deepEqual(params(page.requests[0]), {product: '100', qty: '2.5', form_key: 'csrf-key'});
    assert.equal(page.requests[0].options.cache, 'no-store');
    assert.equal(page.product.textContent, 'Your unit price is €5. <b>Text</b>');
    assert.equal(page.product.hidden, false);

    page.document.emit('change', {target: page.qty});
    await page.flush();
    assert.equal(page.requests.length, 1);
    page.document.emit('input', {target: Object.assign(page.qty, {value: ''})});
    assert.equal(page.product.hidden, true);
    assert.equal(page.product.textContent, '');
});

test('Hyvä needs a full selection and clears responses on selection or account changes', async () => {
    const page = setup({attributes: 2});
    page.customer(buyer);
    selection(page, {99: '4'}, '200');
    await page.flush();
    assert.equal(page.requests.length, 0);

    let finish;
    page.respond(() => new Promise(resolve => { finish = resolve; }));
    selection(page, {99: '4', 104: '6'}, '200');
    await page.flush();
    assert.deepEqual(params(page.requests[0]), {product: '100', qty: '1', variant: '200', form_key: 'csrf-key'});
    selection(page, {99: '4', 104: '9'}, '201');
    assert.equal(page.requests[0].options.signal.aborted, true);
    finish({message: 'Stale price'});
    page.respond(() => ({message: 'Current variant price'}));
    await page.flush();
    assert.equal(page.product.textContent, 'Current variant price');

    page.window.emit('pagehide');
    assert.equal(page.product.textContent, '');
    page.setSession(null);
    page.window.emit('pageshow', {persisted: true});
    await page.flush();
    assert.equal(page.requests.length, 3);
    assert.equal(page.requests[2].options.method, 'POST');
    assert.equal(page.product.hidden, true);
    assert.equal(page.product.textContent, '');
    page.customer(buyer, null);
    await page.flush();
    assert.equal(page.requests.length, 3);
});

test('Hyvä coalesces rapid quantity input and does not post unchanged quantities twice', async () => {
    const page = setup();
    page.customer(buyer);
    [2, 3, 5].forEach(qty => {
        page.qty.value = String(qty);
        page.document.emit('input', {target: page.qty});
    });
    await page.flush();
    assert.deepEqual(page.requests.map(params), [{product: '100', qty: '5', form_key: 'csrf-key'}]);
    page.document.emit('change', {target: page.qty});
    page.window.emit('update-qty-100');
    await page.flush();
    assert.equal(page.requests.length, 1);
});

test('Luma reads Magento’s completed dropdown or swatch selection', async () => {
    for (const swatches of [undefined, {getProductId: () => '205'}]) {
        const page = setup({theme: 'Luma', attributes: 2, swatches});
        page.customer(buyer);
        page.options[0].value = '4';
        await page.flush();
        assert.equal(page.requests.length, 0);
        page.options[1].value = '6';
        page.lumaForm.emit('change');
        await page.flush();
        assert.equal(params(page.requests[0]).variant, swatches ? '205' : '200');

        page.options[1].value = '';
        page.lumaForm.emit('change');
        await page.flush();
        assert.equal(page.product.hidden, true);
        assert.equal(page.requests.length, 1);
    }
});

test('theme invalidation clears private prices and waits for a customer section', async () => {
    for (const theme of ['Hyva', 'Luma']) {
        const page = setup({theme});
        page.customer(buyer);
        await page.flush();
        assert.equal(page.product.hidden, false);

        page.invalidateCustomerSection();
        page.invalidateCustomerSection();
        page.qty.value = '2';
        page.document.emit('input', {target: page.qty});
        await page.flush();
        assert.equal(page.product.hidden, true);
        assert.equal(page.product.textContent, '');
        assert.equal(page.requests.length, 1);

        page.customer(buyer, null);
        await page.flush();
        assert.equal(page.product.hidden, true);
        assert.equal(page.requests.length, 2);
        page.customer(buyer, null);
        await page.flush();
        assert.equal(page.requests.length, 2);
    }
});

test('cross-tab customer storage changes clear prices and ignore unrelated section updates', async () => {
    const page = setup();
    const oldCustomer = {...buyer, data_id: 100};
    const newCustomer = {...buyer, data_id: 101};
    page.customer(oldCustomer);
    await page.flush();

    function updateStorage(previous, current) {
        page.window.emit('storage', {
            key: 'mage-cache-storage',
            oldValue: JSON.stringify(previous),
            newValue: JSON.stringify(current)
        });
    }

    updateStorage({customer: oldCustomer, cart: {}}, {customer: oldCustomer, cart: {summary_count: 1}});
    await page.flush();
    assert.equal(page.requests.length, 1);
    assert.equal(page.product.hidden, false);

    let finish;
    page.respond(() => new Promise(resolve => { finish = resolve; }));
    page.setSession(newCustomer);
    updateStorage({customer: oldCustomer}, {customer: newCustomer});
    await page.flush();
    assert.equal(page.requests.length, 2);
    assert.equal(page.product.hidden, true);

    page.setSession(null);
    page.window.emit('storage', {key: 'mage-cache-storage', newValue: null});
    assert.equal(page.requests[1].options.signal.aborted, true);
    finish({message: 'Stale account offer'});
    await page.flush();
    assert.equal(page.product.textContent, '');
    assert.equal(page.requests.length, 2);
});

test('the listing fallback batches nearby rendered products and checks again on scroll', async () => {
    const ids = Array.from({length: 52}, (_, index) => String(index + 1));
    const offscreen = listingBox('55', true, 2000);
    const boxes = [...ids.map(id => listingBox(id)), listingBox('1'), listingBox('53', false), listingBox('54'), offscreen];
    const page = setup({theme: 'Luma', boxes, eligible: [...ids, '53', '55'].join(',')});
    page.customer({});
    await page.flush();
    assert.equal(page.requests.length, 0);

    page.respond(() => ({messages: {1: 'Price for one', 52: 'Price for 52', 53: 'Hidden', 54: 'Ineligible'}}));
    page.customer(buyer);
    await page.flush();
    await page.flush();
    assert.deepEqual(page.requests.map(request => params(request)), [
        {qty: '1', form_key: 'csrf-key', products: ids.slice(0, 50).join(',')},
        {qty: '1', form_key: 'csrf-key', products: '51,52'}
    ]);
    assert.equal(boxes[0].messages[0].textContent, 'Price for one');
    assert.equal(boxes[51].messages[0].textContent, 'Price for 52');
    assert.equal(boxes[52].messages[0].textContent, 'Price for one');
    assert.equal(boxes[53].messages.length, 0);
    assert.equal(boxes[54].messages.length, 0);
    assert.equal(offscreen.messages.length, 0);

    page.respond(() => ({messages: {55: 'Price for 55'}}));
    offscreen.top = 850;
    page.window.emit('scroll');
    await page.flush();
    assert.equal(params(page.requests[2]).products, '55');
    assert.equal(offscreen.messages[0].textContent, 'Price for 55');

    page.customer({});
    assert.equal(boxes[52].messages[0].removed, true);
    assert.equal(boxes[51].messages[0].removed, true);
    assert.equal(offscreen.messages[0].removed, true);
    assert.equal(page.window.handlers.get('scroll').length, 0);
});

test('observed listings skip guest and offscreen prices and coalesce nearby product IDs', async () => {
    const [first, duplicate, second, brieflyVisible, offscreen, concealed, ineligible] = [
        listingBox(1), listingBox(1), listingBox(2), listingBox(3), listingBox(4), listingBox(5, false), listingBox(6)
    ];
    const page = setup({
        boxes: [first, duplicate, second, brieflyVisible, offscreen, concealed, ineligible],
        eligible: '1,2,3,4,5', observe: true
    });
    page.customer({});
    await page.flush();
    assert.equal(page.requests.length, 0);
    assert.equal(page.observers.length, 0);

    page.customer(buyer);
    await page.flush();
    assert.equal(page.requests.length, 0);
    assert.equal(page.observers[0].targets.has(ineligible), false);

    page.respond(() => ({messages: {1: 'Price for one'}}));
    page.intersect([first, brieflyVisible, concealed]);
    page.intersect([second]);
    page.intersect([brieflyVisible], false);
    await page.flush();
    assert.deepEqual(page.requests.map(params), [{qty: '1', form_key: 'csrf-key', products: '1,2'}]);
    assert.equal(first.messages[0].textContent, 'Price for one');
    assert.equal(offscreen.messages.length, 0);

    page.intersect([first, second], false);
    page.intersect([first, duplicate, second]);
    await page.flush();
    assert.equal(page.requests.length, 1);
    assert.equal(first.messages.length, 1);
    assert.equal(duplicate.messages[0].textContent, 'Price for one');
    assert.equal(second.messages.length, 0);
});

test('observed listings send a single POST for eligible cards and keep terminal results through repeated events', async t => {
    const cases = [
        {name: 'expired session', session: null},
        {name: 'HTTP failure', session: buyer, status: 503, response: () => ({messages: {1: 'Unavailable price'}})},
        {name: 'network failure', session: buyer, response: () => { throw new TypeError('Network unavailable'); }}
    ];
    for (const {name, session, status, response} of cases) {
        await t.test(name, async () => {
            const card = listingBox(1);
            const page = setup({boxes: [card], eligible: '1', observe: true});
            if (response) {
                page.respond(response, status);
            }
            page.customer(buyer, session);
            await page.flush();
            assert.equal(page.requests.length, 0);

            page.intersect([card]);
            await page.flush();
            assert.deepEqual(page.requests.map(({url, options}) => [url, options.method]), [['/listing', 'POST']]);
            assert.equal(card.messages.length, 0);

            page.customer(buyer, session);
            page.intersect([card], false);
            page.intersect([card]);
            await page.flush();
            assert.equal(page.requests.length, 1);
            assert.equal(card.messages.length, 0);
        });
    }
});

test('observed listings serialize batches and skip queued IDs that leave the viewport', async () => {
    const boxes = Array.from({length: 53}, (_, index) => listingBox(index + 1));
    const ids = boxes.map(box => box.dataset.productId);
    const page = setup({boxes, eligible: ids.join(','), observe: true});
    page.customer(buyer);
    await page.flush();

    let finishBatch;
    page.respond(() => new Promise(resolve => { finishBatch = resolve; }));
    page.intersect(boxes.slice(0, 51));
    await page.flush();
    assert.deepEqual(page.requests.map(request => params(request).products), [ids.slice(0, 50).join(',')]);

    page.intersect([boxes[50], boxes[0]], false);
    page.intersect([boxes[0], boxes[51], boxes[52]]);
    await page.flush();
    assert.equal(page.requests.length, 1);
    finishBatch({messages: {1: 'Price for one', 51: 'Not in this batch'}});
    page.respond(() => ({messages: {52: 'Price for 52'}}));
    await page.flush();
    assert.deepEqual(page.requests.map(request => params(request).products), [ids.slice(0, 50).join(','), '52,53']);
    assert.equal(boxes[0].messages[0].textContent, 'Price for one');
    assert.equal(boxes[50].messages.length, 0);
    assert.equal(boxes[51].messages[0].textContent, 'Price for 52');
});

test('listing prices and pending responses are discarded on hide and account section changes', async () => {
    const first = listingBox(1);
    const second = listingBox(2);
    const page = setup({boxes: [first, second], eligible: '1,2', observe: true});
    page.customer({...buyer, data_id: 100});
    await page.flush();
    page.respond(() => ({messages: {1: 'First account price'}}));
    page.intersect([first]);
    await page.flush();

    let finishBatch;
    page.respond(() => new Promise(resolve => { finishBatch = resolve; }));
    page.intersect([second]);
    await page.flush();
    page.document.hidden = true;
    page.document.emit('visibilitychange');
    assert.equal(first.messages[0].removed, true);
    assert.equal(page.observers[0].disconnected, true);
    assert.equal(page.requests[1].options.signal.aborted, true);
    finishBatch({messages: {2: 'Private stale response'}});
    await page.flush();
    assert.equal(second.messages.length, 0);

    page.document.hidden = false;
    page.document.emit('visibilitychange');
    await page.flush();
    page.respond(() => ({messages: {1: 'Fresh visible price'}}));
    page.intersect([first]);
    await page.flush();
    assert.equal(first.messages[1].textContent, 'Fresh visible price');

    page.customer({...buyer, data_id: 101});
    assert.equal(first.messages[1].removed, true);
    assert.equal(page.observers[1].disconnected, true);
    await page.flush();
    page.respond(() => ({messages: {1: 'New account price'}}));
    page.intersect([first]);
    await page.flush();
    assert.equal(first.messages[2].textContent, 'New account price');
    assert.deepEqual(page.requests.map(request => params(request).products), ['1', '2', '1', '1']);
});
