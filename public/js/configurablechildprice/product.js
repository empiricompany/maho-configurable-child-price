// SPDX-FileCopyrightText: 2026 Tony MageMEGA <https://magemega.com>
// SPDX-License-Identifier: OSL-3.0

(function () {
    'use strict';

    const getSettings = (configInstance) => {
        const settings = configInstance.settings || [];
        if (Array.isArray(settings)) {
            return settings;
        }
        if (typeof settings[Symbol.iterator] === 'function') {
            return Array.from(settings);
        }
        return Object.values(settings);
    };

    const findSelectedChildId = (configInstance) => {
        const settings = getSettings(configInstance);
        if (!settings.length) {
            return null;
        }

        let intersection = null;
        for (const element of settings) {
            const selectedValue = element ? String(element.value || '') : '';
            if (!selectedValue) {
                return null;
            }

            const attributeId = element.config?.id
                ?? element.attributeId
                ?? (String(element.id || '').match(/\d+/) || [null])[0];
            const options = attributeId !== null
                ? configInstance.config?.attributes?.[attributeId]?.options
                : null;
            if (!Array.isArray(options)) {
                return null;
            }

            const option = options.find((candidate) => String(candidate.id) === selectedValue);
            if (!option) {
                return null;
            }

            const products = Array.isArray(option.allowedProducts)
                ? option.allowedProducts
                : (Array.isArray(option.products) ? option.products : []);
            const productIds = new Set(products.map((productId) => String(productId)));
            if (intersection === null) {
                intersection = productIds;
            } else {
                intersection = new Set([...intersection].filter((productId) => productIds.has(productId)));
            }
            if (!intersection.size) {
                return null;
            }
        }

        if (intersection === null || intersection.size !== 1) {
            return null;
        }
        return [...intersection][0];
    };

    const resolveSelection = (config, configInstance) => {
        const childId = findSelectedChildId(configInstance);
        if (childId !== null && config.childPrices && config.childPrices[childId]) {
            return {
                id: childId,
                entry: config.childPrices[childId],
                isFrom: false,
            };
        }
        if (config.fromPrice) {
            return {
                id: null,
                entry: config.fromPrice,
                isFrom: true,
            };
        }
        return { id: null, entry: null, isFrom: true };
    };

    const findPriceBoxes = (productId) => {
        const boxes = [];
        for (const suffix of ['', '_clone']) {
            const ids = [
                `product-price-${productId}${suffix}`,
                `old-price-${productId}${suffix}`,
                `price-excluding-tax-${productId}${suffix}`,
                `price-including-tax-${productId}${suffix}`,
            ];
            for (const id of ids) {
                const element = document.getElementById(id);
                const box = element ? element.closest('.price-box') : null;
                if (box && !boxes.some((entry) => entry.box === box)) {
                    boxes.push({ box, suffix });
                    break;
                }
            }
        }
        if (boxes.length) {
            return boxes;
        }

        const fallback = document.querySelector('.product-shop .price-info .price-box');
        return fallback ? [{ box: fallback, suffix: '' }] : [];
    };

    const updateTierPrices = (selection, config, boxes) => {
        const priceInfo = boxes[0]?.box.closest('.price-info')
            || document.querySelector('.product-shop .price-info');
        if (!priceInfo) {
            return;
        }
        const priceBox = priceInfo.querySelector('.price-box') || boxes[0]?.box || null;
        const existingTiers = Array.from(priceInfo.querySelectorAll('.tier-prices'));
        const tierHtml = !selection.isFrom && selection.entry && typeof selection.entry.tierHtml === 'string'
            ? selection.entry.tierHtml.trim()
            : '';

        if (!tierHtml) {
            existingTiers.forEach((tier) => tier.remove());
            return;
        }

        const template = document.createElement('template');
        template.innerHTML = tierHtml;
        const newTier = template.content.firstElementChild;
        if (!newTier) {
            existingTiers.forEach((tier) => tier.remove());
            return;
        }

        if (existingTiers.length) {
            existingTiers[0].replaceWith(newTier);
            existingTiers.slice(1).forEach((tier) => tier.remove());
        } else if (priceBox) {
            priceBox.insertAdjacentElement('afterend', newTier);
        }
    };

    const findQtyInputs = () => Array.from(document.querySelectorAll('#product_addtocart_form input[name="qty"]'));

    const formatQtyNumber = (value) => String(Math.round(value * 10000) / 10000);
    const qtyInputStates = new WeakMap();

    let preferredQty = null;
    let fallbackQty = 1;
    let qtyTrackingInitialized = false;
    let qtyInputListenerAttached = false;

    const rememberTypedQty = (event) => {
        const target = event.target;
        if (!(target instanceof Element)
            || !target.matches('#product_addtocart_form input[name="qty"]')
        ) {
            return;
        }
        const value = parseFloat(target.value);
        preferredQty = Number.isFinite(value) && value > 0 ? value : null;
    };

    const ensureQtyTracking = () => {
        if (!qtyTrackingInitialized) {
            const first = findQtyInputs()[0];
            const initial = first ? parseFloat(first.value) : NaN;
            fallbackQty = Number.isFinite(initial) && initial > 0 ? initial : 1;
            preferredQty = fallbackQty;
            qtyTrackingInitialized = true;
        }
        if (!qtyInputListenerAttached) {
            document.addEventListener('input', rememberTypedQty);
            document.addEventListener('change', rememberTypedQty);
            qtyInputListenerAttached = true;
        }
    };

    const findQtyIncrementsNotice = () => {
        const existing = document.querySelector('.configurablechildprice-qty-increments');
        if (existing) {
            return existing;
        }
        const serverNotice = document.querySelector('#product_addtocart_form .add-to-cart-wrapper .product-pricing');
        if (serverNotice) {
            serverNotice.classList.add('configurablechildprice-qty-increments');
            return serverNotice;
        }
        const anchor = document.querySelector('#product_addtocart_form .add-to-cart');
        if (!anchor || !anchor.parentElement) {
            return null;
        }
        const notice = document.createElement('div');
        notice.className = 'product-pricing configurablechildprice-qty-increments';
        notice.hidden = true;
        anchor.parentElement.insertBefore(notice, anchor);
        return notice;
    };

    const rememberQtyInputState = (input) => {
        if (qtyInputStates.has(input)) {
            return qtyInputStates.get(input);
        }
        const state = {
            step: input.getAttribute('step'),
            min: input.getAttribute('min'),
            data: input.getAttribute('data-qty-increments'),
        };
        qtyInputStates.set(input, state);
        return state;
    };

    const restoreQtyInputState = (input) => {
        const state = rememberQtyInputState(input);
        for (const [attribute, value] of [['step', state.step], ['min', state.min], ['data-qty-increments', state.data]]) {
            if (value === null) {
                input.removeAttribute(attribute);
            } else {
                input.setAttribute(attribute, value);
            }
        }
    };

    const updateQtyIncrements = (selection, config) => {
        ensureQtyTracking();
        const inputs = findQtyInputs();
        const notice = findQtyIncrementsNotice();
        const increments = !selection.isFrom && selection.entry
            ? parseFloat(selection.entry.qtyIncrements)
            : NaN;

        if (!Number.isFinite(increments) || increments <= 0) {
            const restoredQty = formatQtyNumber(preferredQty ?? fallbackQty);
            inputs.forEach((input) => {
                restoreQtyInputState(input);
                input.value = restoredQty;
            });
            if (notice) {
                notice.textContent = '';
                notice.hidden = true;
            }
            return;
        }

        const formattedIncrements = formatQtyNumber(increments);
        const baseQty = preferredQty ?? fallbackQty;
        const multiple = Math.ceil((baseQty / increments) - 0.000000001) * increments;
        const adjustedQty = Math.max(increments, multiple);

        inputs.forEach((input) => {
            rememberQtyInputState(input);
            input.setAttribute('step', formattedIncrements);
            input.setAttribute('min', formattedIncrements);
            input.setAttribute('data-qty-increments', formattedIncrements);
            input.value = formatQtyNumber(adjustedQty);
        });

        if (notice) {
            const labels = config.labels || {};
            const template = labels.qtyIncrements || 'This product is available for purchase in increments of %s only.';
            notice.textContent = template.replace('%s', formattedIncrements);
            notice.hidden = false;
        }
    };

    const PRICE_HISTORY_NOTICE_CLASS = 'price-history-notice';

    const removePriceHistoryNotice = (box) => {
        const parent = box.parentElement;
        if (!parent) {
            return;
        }
        for (const child of Array.from(parent.children)) {
            if (child.classList && child.classList.contains(PRICE_HISTORY_NOTICE_CLASS)) {
                child.remove();
            }
        }
    };

    const updatePriceBoxes = (config, selection) => {
        const boxes = findPriceBoxes(config.productId);
        const priceHtml = selection.entry && typeof selection.entry.priceHtml === 'string'
            ? selection.entry.priceHtml.trim()
            : '';
        if (priceHtml) {
            const hasMainBox = boxes.some((entry) => entry.suffix === '');
            boxes.forEach(({ box, suffix }, index) => {
                const template = document.createElement('template');
                template.innerHTML = priceHtml;
                const newBox = template.content.querySelector('.price-box') || template.content.firstElementChild;
                if (!newBox) {
                    return;
                }
                const newNotice = template.content.querySelector(`.${PRICE_HISTORY_NOTICE_CLASS}`);
                if (suffix) {
                    if (newBox.id) {
                        newBox.id += suffix;
                    }
                    newBox.querySelectorAll('[id]').forEach((element) => {
                        element.id += suffix;
                    });
                }
                removePriceHistoryNotice(box);
                box.replaceWith(newBox);
                if (newNotice && (suffix === '' || (!hasMainBox && index === 0))) {
                    newBox.insertAdjacentElement('afterend', newNotice);
                }
            });
        }
        updateTierPrices(selection, config, findPriceBoxes(config.productId));
    };

    const isOptionConfigEntry = (value) => value !== null
        && typeof value === 'object'
        && ('priceValue' in value || 'type' in value);

    const formatOptionAmount = (amount) => {
        if (typeof optionsPrice !== 'undefined' && optionsPrice && typeof optionsPrice.formatPrice === 'function') {
            return optionsPrice.formatPrice(Math.abs(amount));
        }
        return Math.abs(amount).toFixed(2);
    };

    const formatOptionPriceLabel = (entry, labels = {}) => {
        const showBoth = typeof optionsPrice !== 'undefined' && optionsPrice && Boolean(optionsPrice.showBothPrices);
        const showIncludeTax = typeof optionsPrice !== 'undefined' && optionsPrice && Boolean(optionsPrice.showIncludeTax);
        const rawPercent = parseFloat(entry.priceValue);
        const sign = Number.isFinite(rawPercent) && rawPercent < 0 ? '-' : '+';
        const withSign = (amount) => `${sign}${formatOptionAmount(amount)}`;
        if (showBoth) {
            let text = withSign(entry.excludeTax);
            if (parseFloat(entry.includeTax) !== parseFloat(entry.excludeTax)) {
                const inclLabel = String(labels.inclTax || 'Incl. Tax').replace(/:\s*$/, '');
                text += ` (${withSign(entry.includeTax)} ${inclLabel})`;
            }
            return text;
        }
        return withSign(showIncludeTax ? entry.includeTax : entry.excludeTax);
    };

    const updatePriceNotice = (notice, entry) => {
        if (!notice) {
            return;
        }
        const showBoth = typeof optionsPrice !== 'undefined' && optionsPrice && Boolean(optionsPrice.showBothPrices);
        const showIncludeTax = typeof optionsPrice !== 'undefined' && optionsPrice && Boolean(optionsPrice.showIncludeTax);
        const priceSpans = notice.querySelectorAll('.price');
        if (!priceSpans.length) {
            const amount = showIncludeTax ? entry.includeTax : entry.excludeTax;
            notice.textContent = `${amount < 0 ? '-' : '+'}${formatOptionAmount(amount)}`;
            return;
        }
        if (showBoth && priceSpans.length >= 2) {
            priceSpans[0].textContent = formatOptionAmount(entry.excludeTax);
            priceSpans[1].textContent = formatOptionAmount(entry.includeTax);
            return;
        }
        const amount = showIncludeTax ? entry.includeTax : entry.excludeTax;
        priceSpans.forEach((span) => {
            span.textContent = formatOptionAmount(amount);
        });
    };

    const updateOptionPriceNotice = (optionId, valueId, entry, single) => {
        const selector = `.product-custom-option[name^="options[${optionId}]"]`;
        for (const element of document.querySelectorAll(selector)) {
            if (!single && (element.type === 'checkbox' || element.type === 'radio')) {
                if (String(element.value) !== String(valueId)) {
                    continue;
                }
                if (element.hasAttribute('price')) {
                    element.setAttribute('price', String(entry.price));
                }
                const label = element.labels?.[0] || (element.id ? document.querySelector(`label[for="${CSS.escape(element.id)}"]`) : null);
                const notice = (label || element.closest('li') || element.parentElement)?.querySelector('.price-notice');
                updatePriceNotice(notice, entry);
                continue;
            }
            if (!single && (element.type === 'select-one' || element.type === 'select-multiple')) {
                if (!element.options) {
                    continue;
                }
                const labels = window.spConfig?.config?.labels || {};
                for (const option of element.options) {
                    if (String(option.value) !== String(valueId)) {
                        continue;
                    }
                    option.setAttribute('price', String(entry.price));
                    if (!option.dataset.configurableChildPriceTitle) {
                        const text = option.textContent || '';
                        const match = text.match(/^(.*)\s[+-][^()]*(?:\([^)]*\))?$/);
                        option.dataset.configurableChildPriceTitle = match ? match[1] : text;
                    }
                    option.textContent = `${option.dataset.configurableChildPriceTitle} ${formatOptionPriceLabel(entry, labels)}`;
                }
                continue;
            }
            const notice = element.closest('dd')?.previousElementSibling?.querySelector('.price-notice');
            updatePriceNotice(notice, entry);
        }
    };

    const updatePercentEntry = (entry, basePrice) => {
        if (!entry || typeof entry !== 'object' || entry.type !== 'percent') {
            return false;
        }
        const percent = parseFloat(entry.priceValue) || 0;
        const previousPrice = parseFloat(entry.price) || 0;
        const previousExclude = parseFloat(entry.excludeTax) || 0;
        const previousInclude = parseFloat(entry.includeTax) || 0;
        const newPrice = Math.round((basePrice * percent / 100) * 10000) / 10000;
        const excludeRatio = previousPrice !== 0 ? previousExclude / previousPrice : 1;
        const includeRatio = previousPrice !== 0 ? previousInclude / previousPrice : 1;
        entry.price = newPrice;
        entry.excludeTax = Math.round((newPrice * excludeRatio) * 10000) / 10000;
        entry.includeTax = Math.round((newPrice * includeRatio) * 10000) / 10000;
        return true;
    };

    const syncCustomOptionPrices = (basePrice) => {
        if (typeof window.opConfig === 'undefined' || !window.opConfig || !window.opConfig.config) {
            return;
        }
        for (const [optionId, optionConfig] of Object.entries(window.opConfig.config)) {
            if (!optionConfig || typeof optionConfig !== 'object') {
                continue;
            }
            if (isOptionConfigEntry(optionConfig)) {
                if (updatePercentEntry(optionConfig, basePrice)) {
                    updateOptionPriceNotice(optionId, null, optionConfig, true);
                }
                continue;
            }
            for (const [valueId, entry] of Object.entries(optionConfig)) {
                if (!isOptionConfigEntry(entry) || !updatePercentEntry(entry, basePrice)) {
                    continue;
                }
                updateOptionPriceNotice(optionId, valueId, entry, false);
            }
        }
    };

    const notifyProductFormChanged = () => {
        const form = document.getElementById('product_addtocart_form');
        if (!form || typeof Event !== 'function') {
            return;
        }
        form.dispatchEvent(new Event('change', { bubbles: true }));
    };

    const patchProductConfig = () => {
        if (typeof Product === 'undefined' || !Product.Config) {
            return false;
        }
        const proto = Product.Config.prototype;
        if (proto.__configurableChildPricePatched) {
            return true;
        }

        const originalReloadPrice = proto.reloadPrice;
        proto.reloadPrice = function () {
            const config = this.config || {};
            if (config.disablePriceReload || !config.childPrices) {
                return originalReloadPrice ? originalReloadPrice.apply(this, arguments) : 0;
            }
            if (typeof optionsPrice === 'undefined' || !optionsPrice) {
                return 0;
            }

            const selection = resolveSelection(config, this);
            if (!selection.entry) {
                return 0;
            }

            const price = parseFloat(selection.entry.price) || 0;
            const oldPrice = parseFloat(selection.entry.oldPrice) || 0;

            optionsPrice.changePrice('config', { price: 0, oldPrice: 0 });
            optionsPrice.productPrice = price;
            optionsPrice.productOldPrice = oldPrice;
            optionsPrice.tierPrices = [];
            optionsPrice.tierPricesInclTax = [];

            syncCustomOptionPrices(price);
            if (typeof window.opConfig !== 'undefined' && window.opConfig
                && typeof window.opConfig.reloadPrice === 'function'
            ) {
                window.opConfig.reloadPrice();
            }

            updatePriceBoxes(config, selection);
            updateQtyIncrements(selection, config);
            optionsPrice.reload();
            notifyProductFormChanged();

            return price;
        };
        Object.defineProperty(proto, '__configurableChildPricePatched', { value: true });
        return true;
    };

    const availabilityTemplates = new WeakMap();

    const captureAvailabilityTemplates = () => {
        document.querySelectorAll('p.availability').forEach((el) => {
            if (!availabilityTemplates.has(el)) {
                availabilityTemplates.set(el, el.cloneNode(true));
            }
        });
    };

    const availabilityText = (template, inStock, labels) => {
        const configuredText = inStock ? labels.inStock : labels.outOfStock;
        if (configuredText) {
            return configuredText;
        }
        const originalInStock = template.classList.contains('in-stock');
        if (originalInStock === inStock) {
            const originalValue = template.querySelector('.value') || template.querySelector('span');
            if (originalValue && originalValue.textContent.trim()) {
                return originalValue.textContent.trim();
            }
            if (!template.querySelector('span') && template.textContent.trim()) {
                return template.textContent.trim();
            }
        }
        if (typeof Translator !== 'undefined' && typeof Translator.translate === 'function') {
            const translated = Translator.translate(inStock ? 'In Stock' : 'Out of Stock');
            if (translated) {
                return translated;
            }
        }
        return inStock ? 'In stock' : 'Out of stock';
    };

    const updateAvailabilityElements = (elements, inStock, labels) => {
        elements.forEach((el) => {
            if (!(el instanceof Element)) {
                return;
            }
            let template = availabilityTemplates.get(el);
            if (!template) {
                template = el.cloneNode(true);
                availabilityTemplates.set(el, template);
            }
            const restored = template.cloneNode(true);
            let target = restored.querySelector('.value');
            if (!target) {
                const spans = restored.querySelectorAll('span');
                if (spans.length) {
                    target = spans[spans.length - 1];
                }
            }
            const text = availabilityText(template, inStock, labels);
            if (target) {
                target.textContent = text;
            } else {
                restored.textContent = text;
            }
            el.replaceChildren(...Array.from(restored.childNodes));
        });
    };

    const patchConfigurableSwatches = () => {
        if (typeof Product === 'undefined' || !Product.ConfigurableSwatches) {
            return false;
        }
        const proto = Product.ConfigurableSwatches.prototype;
        if (proto.__configurableChildPriceStockPatched) {
            return true;
        }

        const originalSetStockStatus = proto.setStockStatus;
        proto.setStockStatus = function (inStock) {
            const labels = this?.productConfig?.config?.labels
                || window.spConfig?.config?.labels
                || {};
            captureAvailabilityTemplates();
            const result = originalSetStockStatus ? originalSetStockStatus.apply(this, arguments) : undefined;
            const elements = this?._E?.availability
                ? Array.from(this._E.availability)
                : Array.from(document.querySelectorAll('p.availability'));
            updateAvailabilityElements(elements, Boolean(inStock), labels);
            return result;
        };
        Object.defineProperty(proto, '__configurableChildPriceStockPatched', { value: true });
        return true;
    };

    const refreshConfig = () => {
        if (window.spConfig && window.spConfig.config && window.spConfig.config.childPrices
            && typeof window.spConfig.reloadPrice === 'function'
        ) {
            window.spConfig.reloadPrice();
        }
    };

    const init = () => {
        patchProductConfig();
        captureAvailabilityTemplates();
        patchConfigurableSwatches();
        refreshConfig();
    };

    if (patchProductConfig() && window.spConfig) {
        captureAvailabilityTemplates();
        patchConfigurableSwatches();
        refreshConfig();
    } else if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
