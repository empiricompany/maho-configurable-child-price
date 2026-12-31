/**
 * SPDX-FileCopyrightText: 2026 Tony MageMEGA <https://magemega.com>
 * SPDX-License-Identifier: OSL-3.0
 */

(() => {
    'use strict';

    const modeSelectId = 'configurable_child_price_mode';
    const fieldIds = ['price', 'special_price', 'special_from_date', 'special_to_date'];
    const tableSelectors = ['#tiers_table', '#group_prices_table'];
    const labelIds = ['tier_price-label', 'group_price-label'];
    const lockedElements = new WeakMap();
    const labelStates = new WeakMap();

    const isChildModeActive = (select) => {
        const adminConfig = window.configurableChildPriceAdmin || {};
        return select.value === '1'
            || (select.value === '0' && Boolean(adminConfig.globalEnabled));
    };

    const createHiddenMirror = (element) => {
        if (!element.name) {
            return null;
        }

        if (element instanceof HTMLInputElement && (element.type === 'checkbox' || element.type === 'radio')) {
            if (!element.checked) {
                return null;
            }
            const hidden = document.createElement('input');
            hidden.type = 'hidden';
            hidden.name = element.name;
            hidden.value = element.value;
            return hidden;
        }

        if (element instanceof HTMLInputElement
            || element instanceof HTMLSelectElement
            || element instanceof HTMLTextAreaElement
        ) {
            const hidden = document.createElement('input');
            hidden.type = 'hidden';
            hidden.name = element.name;
            hidden.value = element.value;
            return hidden;
        }

        return null;
    };

    const setLocked = (element, locked) => {
        if (!(element instanceof HTMLInputElement
            || element instanceof HTMLSelectElement
            || element instanceof HTMLTextAreaElement
            || element instanceof HTMLButtonElement)
        ) {
            return;
        }
        if (element instanceof HTMLInputElement && element.type === 'hidden') {
            return;
        }

        if (!locked) {
            const state = lockedElements.get(element);
            if (!state) {
                return;
            }
            if (state.hidden && state.hidden.parentNode) {
                state.hidden.parentNode.removeChild(state.hidden);
            }
            element.disabled = state.originalDisabled;
            lockedElements.delete(element);
            return;
        }

        let state = lockedElements.get(element);
        if (!state) {
            state = { originalDisabled: element.disabled, hidden: null };
            lockedElements.set(element, state);
        }

        if (state.originalDisabled) {
            element.disabled = true;
            return;
        }

        element.disabled = true;
        if (!state.hidden) {
            const hidden = createHiddenMirror(element);
            if (hidden && element.parentNode) {
                element.parentNode.insertBefore(hidden, element.nextSibling);
                state.hidden = hidden;
            }
        }
    };

    const setLabelDisabled = (labelId, locked) => {
        const label = document.getElementById(labelId);
        if (!label) {
            return;
        }
        let state = labelStates.get(label);
        if (!state) {
            state = { originalDisabled: label.classList.contains('disabled') };
            labelStates.set(label, state);
        }
        label.classList.toggle('disabled', locked || state.originalDisabled);
    };

    const getTargetElements = () => {
        const elements = [];
        for (const id of fieldIds) {
            const element = document.getElementById(id);
            if (element) {
                elements.push(element);
            }
            const defaultCheckbox = document.getElementById(`${id}_default`);
            if (defaultCheckbox) {
                elements.push(defaultCheckbox);
            }
        }

        for (const selector of tableSelectors) {
            const table = document.querySelector(selector);
            if (!table) {
                continue;
            }
            table.querySelectorAll('input:not([type="hidden"]), select, textarea, button').forEach((element) => {
                if (!element.closest('tr.no-display, tr.template')) {
                    elements.push(element);
                }
            });
        }

        return elements;
    };

    const applyLock = () => {
        const select = document.getElementById(modeSelectId);
        if (!select) {
            return;
        }
        const locked = isChildModeActive(select);
        getTargetElements().forEach((element) => setLocked(element, locked));
        labelIds.forEach((labelId) => setLabelDisabled(labelId, locked));
    };

    const init = () => {
        const select = document.getElementById(modeSelectId);
        if (!select) {
            return;
        }
        applyLock();
        select.addEventListener('change', applyLock);
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
