(() => {
    'use strict';

    const product = document.querySelector('[data-kramkit-price-url]');
    const listing = document.querySelector('[data-kramkit-listing-url]');
    if (!product && !listing) {
        return;
    }

    const hyva = window.hyva;
    const batchSize = 50;
    const batchDelay = 50;
    const listingMargin = 300;

    function postPrice(url, signal, params) {
        return fetch(url, {
            method: 'POST',
            body: new URLSearchParams(params),
            credentials: 'same-origin',
            mode: 'same-origin',
            cache: 'no-store',
            headers: {'X-Requested-With': 'XMLHttpRequest'},
            signal
        }).then(response => response.ok ? response.json() : null).catch(() => null);
    }

    function setMessage(element, message) {
        element.textContent = typeof message === 'string' ? message : '';
        element.hidden = element.textContent === '';
    }

    function productView(element) {
        const {product: parent, attributeCount, kramkitPriceUrl: url} = element.dataset;
        const form = document.getElementById('product_addtocart_form');
        let variant = null;
        let readLumaVariant = () => null;

        // The themes render the price under different parents.
        const price = document.getElementById(`product-price-${parent}`);
        const anchor = price?.closest(hyva ? '.price-box' : '.product-info-price');
        anchor?.after(element);

        if (hyva) {
            window.addEventListener('configurable-selection-changed', ({detail}) => {
                if (String(detail?.productId) !== parent) {
                    return;
                }
                const selected = Object.values(detail.selectedValues || {}).filter(Boolean);
                variant = selected.length === Number(attributeCount) ? detail.productIndex : null;
                refreshPrice();
            });
            window.addEventListener(`update-qty-${parent}`, () => queueMicrotask(refreshPrice));
        }

        function quantityField() {
            return form?.elements.namedItem('qty');
        }

        function quantityChanged(event) {
            if (event.target === quantityField()) {
                refreshPrice();
            }
        }

        document.addEventListener('input', quantityChanged);
        document.addEventListener('change', quantityChanged);

        return {
            configureLuma($) {
                if (!form || !Number(attributeCount)) {
                    return;
                }
                readLumaVariant = () => {
                    const attributes = Array.from(form.elements).filter(field =>
                        field.name.startsWith('super_attribute[') && field.value && !field.disabled
                    );
                    if (attributes.length !== Number(attributeCount)) {
                        return null;
                    }
                    const swatches = form.querySelector('[data-role="swatch-options"]');
                    if (swatches) {
                        return $(swatches).data('mage-SwatchRenderer')?.getProductId();
                    }
                    return form.elements.namedItem('selected_configurable_option')?.value;
                };
                $(form).on('swatch.initialized configurable.initialized change', refreshPrice);
            },
            params() {
                const qty = (quantityField()?.value ?? '1').trim().replace(',', '.');
                if (!/^[0-9]{1,8}(?:\.[0-9]{1,4})?$/.test(qty) || Number(qty) <= 0) {
                    return null;
                }
                if (!Number(attributeCount)) {
                    return {product: parent, qty};
                }
                const child = hyva ? variant : readLumaVariant();
                return /^[1-9][0-9]{0,9}$/.test(child) ? {product: parent, qty, variant: String(child)} : null;
            },
            clear() {
                setMessage(element, null);
            },
            async load(params, signal) {
                const payload = await postPrice(url, signal, params);
                if (!signal.aborted && !document.hidden) {
                    setMessage(element, payload?.message);
                }
            }
        };
    }

    function listingView(element) {
        const eligible = new Set(element.dataset.products.split(','));
        return {
            params: () => ({qty: '1'}),
            load(params, signal) {
                const boxesByProduct = new Map();
                document.querySelectorAll('.products.wrapper [data-role="priceBox"][data-product-id]').forEach(box => {
                    const id = box.dataset.productId;
                    if (eligible.has(id) && box.closest('.product-item')) {
                        if (!boxesByProduct.has(id)) {
                            boxesByProduct.set(id, []);
                        }
                        boxesByProduct.get(id).push(box);
                    }
                });
                if (!boxesByProduct.size) {
                    return;
                }

                // Keep price results only while this view is active.
                const nearby = new Set();
                const pending = new Set();
                const resolved = new Map();
                const rendered = new Map();
                let observer;
                let inFlight;
                let batchTimer;
                let viewportTimer;

                function nearViewport(box) {
                    const {top, right, bottom, left} = box.getBoundingClientRect();
                    return bottom >= -listingMargin && top <= window.innerHeight + listingMargin
                        && right >= 0 && left <= window.innerWidth && box.getClientRects().length > 0;
                }

                function render(box, value) {
                    if (typeof value !== 'string' || value === '' || rendered.has(box)) {
                        return;
                    }
                    const message = document.createElement('p');
                    message.className = 'kramkit-unit-price';
                    setMessage(message, value);
                    box.after(message);
                    rendered.set(box, message);
                }

                function updateProximity(box, isNearby) {
                    if (!isNearby) {
                        nearby.delete(box);
                        return;
                    }
                    if (nearby.has(box)) {
                        return;
                    }
                    nearby.add(box);
                    const id = box.dataset.productId;
                    if (resolved.has(id)) {
                        render(box, resolved.get(id));
                    } else if (!inFlight?.has(id)) {
                        pending.add(id);
                    }
                }

                function scheduleBatch() {
                    if (pending.size && !inFlight && batchTimer === undefined) {
                        batchTimer = setTimeout(loadBatch, batchDelay);
                    }
                }

                async function loadBatch() {
                    batchTimer = undefined;
                    if (signal.aborted || document.hidden || viewportTimer !== undefined) {
                        return;
                    }
                    const ids = [];
                    for (const id of pending) {
                        pending.delete(id);
                        if (boxesByProduct.get(id).some(box => nearby.has(box))) {
                            ids.push(id);
                        }
                        if (ids.length === batchSize) {
                            break;
                        }
                    }
                    if (!ids.length) {
                        return;
                    }
                    inFlight = new Set(ids);
                    const payload = await postPrice(element.dataset.kramkitListingUrl, signal, {
                        ...params,
                        products: ids.join(',')
                    });
                    if (signal.aborted || document.hidden) {
                        return;
                    }
                    const messages = payload?.messages;
                    // Empty and failed results are terminal for these IDs until the view is reset.
                    ids.forEach(id => {
                        const value = messages && typeof messages === 'object' ? messages[id] : undefined;
                        resolved.set(id, value);
                        boxesByProduct.get(id).forEach(box => {
                            if (nearby.has(box)) {
                                render(box, value);
                            }
                        });
                    });
                    inFlight = undefined;
                    scheduleBatch();
                }

                function updateViewport() {
                    viewportTimer = undefined;
                    if (signal.aborted || document.hidden) {
                        return;
                    }
                    boxesByProduct.forEach(boxes => boxes.forEach(box => updateProximity(box, nearViewport(box))));
                    scheduleBatch();
                }

                function scheduleViewportUpdate() {
                    if (viewportTimer === undefined) {
                        viewportTimer = setTimeout(updateViewport, batchDelay);
                    }
                }

                signal.addEventListener('abort', () => {
                    if (observer) {
                        observer.disconnect();
                    } else {
                        window.removeEventListener('scroll', scheduleViewportUpdate, true);
                        window.removeEventListener('resize', scheduleViewportUpdate);
                        clearTimeout(viewportTimer);
                    }
                    clearTimeout(batchTimer);
                    rendered.forEach(message => message.remove());
                    rendered.clear();
                    resolved.clear();
                }, {once: true});

                if (typeof window.IntersectionObserver === 'function') {
                    observer = new window.IntersectionObserver(entries => {
                        if (signal.aborted || document.hidden) {
                            return;
                        }
                        entries.forEach(({target, isIntersecting}) =>
                            updateProximity(target, isIntersecting && target.getClientRects().length > 0)
                        );
                        scheduleBatch();
                    }, {rootMargin: `${listingMargin}px 0px`});
                    boxesByProduct.forEach(boxes => boxes.forEach(box => observer.observe(box)));
                } else {
                    window.addEventListener('scroll', scheduleViewportUpdate, {capture: true, passive: true});
                    window.addEventListener('resize', scheduleViewportUpdate);
                    updateViewport();
                }
            }
        };
    }

    const view = product ? productView(product) : listingView(listing);
    let getFormKey = () => hyva?.getFormKey();
    let buyerHint = null;
    let pageActive = true;
    let priceRequest;
    let requestKey;
    let timer;

    function clearPrice() {
        clearTimeout(timer);
        priceRequest?.abort();
        priceRequest = null;
        requestKey = null;
        view.clear?.();
    }

    function refreshPrice() {
        const params = buyerHint && pageActive && !document.hidden ? view.params() : null;
        const key = params && JSON.stringify(params);
        if (key === requestKey) {
            return;
        }
        clearPrice();
        if (!params) {
            return;
        }
        requestKey = key;
        timer = setTimeout(() => {
            if (!pageActive || document.hidden || JSON.stringify(view.params()) !== key) {
                refreshPrice();
                return;
            }
            const formKey = getFormKey();
            if (!formKey) {
                requestKey = null;
                return;
            }
            priceRequest = new AbortController();
            view.load({...params, form_key: formKey}, priceRequest.signal);
        }, product ? 180 : 0);
    }

    function customerChanged(customer) {
        // The section can outlive the session. Only the price endpoint authorizes an offer.
        const hint = customer?.firstname
            ? JSON.stringify([customer.firstname, customer.fullname, customer.websiteId, customer.data_id])
            : null;
        if (hint !== buyerHint) {
            buyerHint = hint;
            clearPrice();
        }
        refreshPrice();
    }

    window.addEventListener('pagehide', () => {
        pageActive = false;
        clearPrice();
    });
    window.addEventListener('pageshow', event => {
        pageActive = true;
        if (event.persisted) {
            clearPrice();
        }
        refreshPrice();
    });
    document.addEventListener('visibilitychange', () => document.hidden ? clearPrice() : refreshPrice());
    window.addEventListener('storage', event => {
        if (event.key !== 'mage-cache-storage' && event.key !== null) {
            return;
        }
        if (event.key === null || event.newValue === null) {
            customerChanged();
            return;
        }
        try {
            const previous = JSON.parse(event.oldValue || '{}')?.customer;
            const current = JSON.parse(event.newValue || '{}')?.customer;
            if (JSON.stringify(previous) !== JSON.stringify(current)) {
                customerChanged(current);
            }
        } catch (error) {
            customerChanged();
        }
    });

    if (hyva) {
        window.addEventListener('private-content-loaded', event => customerChanged(event.detail?.data?.customer));
        window.addEventListener('reload-customer-section-data', () => {
            if (hyva.getCookie && !hyva.getCookie('mage-cache-sessid')) {
                customerChanged();
            }
        }, true);
        const sections = window.Alpine?.store?.('privateContent');
        if (sections?.loaded) {
            customerChanged(sections.customer);
        }
    } else if (typeof window.require === 'function') {
        window.require(['jquery', 'Magento_Customer/js/customer-data', 'mage/cookies'], ($, customerData) => {
            getFormKey = () => $.mage.cookies.get('form_key');
            view.configureLuma?.($);
            const customer = customerData.get('customer');
            customerData.getInitCustomerData().done(() => {
                $(document).on('customer-data-invalidate', (event, sections) => {
                    if (sections.includes('customer')) {
                        customerChanged();
                    }
                });
                customer.subscribe(customerChanged);
                customerChanged(customer());
            });
        });
    }
})();
